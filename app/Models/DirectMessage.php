<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;

/**
 * DirectMessage Model
 */
class DirectMessage extends Model
{
    protected static string $table = 'direct_messages';

    // F-A2-06: جدول direct_messages ستون attachments ندارد — پیوست‌ها قراردادی
    // در message_attachments ذخیره می‌شوند (DirectMessage::addAttachments) →
    // کلید شبح از fillable حذف شد تا مسیر آیندهٔ mass-assignment با 42S22 نترکد.
    protected array $fillable = ['sender_id', 'recipient_id', 'message', 'is_read', 'read_at', 'created_at'];

    public function createMessage(int $senderId, int $recipientId, string $message, bool $isEncrypted): ?int
    {
        $id = $this->db->table(static::$table)->insert([
            'sender_id' => $senderId,
            'recipient_id' => $recipientId,
            'message' => $message,
            'is_encrypted' => $isEncrypted ? 1 : 0,
            'created_at' => date('Y-m-d H:i:s')
        ]);

        return $id ? (int)$id : null;
    }

    /**
     * FIX-S26-P1-2: قرارداد کانونی پیوست (name/path/size/mime_type — همان
     * قراردادی که DirectMessageCommandService اعتبارسنجی می‌کند) به ستون‌های
     * جدول message_attachments نگاشت می‌شود. قبلاً اینجا کلیدهای filename/
     * file_path/... مستقیم از آرایه خوانده می‌شد که با قرارداد اعتبارسنجی
     * ناسازگار بود (کلیدهای ناموجود = مقدار null/خطا در درج).
     *
     * @param list<array<string, mixed>> $attachments
     */
    public function addAttachments(int $messageId, array $attachments): void
    {
        foreach ($attachments as $attachment) {
            $this->db->table('message_attachments')->insert([
                'message_id' => $messageId,
                'filename'   => str_value($attachment['name'] ?? ''),
                'file_path'  => str_value($attachment['path'] ?? ''),
                'file_size'  => int_value($attachment['size'] ?? 0),
                'mime_type'  => str_value($attachment['mime_type'] ?? ''),
                'created_at' => date('Y-m-d H:i:s')
            ]);
        }
    }

    public function updateConversation(int $senderId, int $recipientId, int $messageId): void
    {
        $sql = "INSERT INTO user_conversations (user1_id, user2_id, last_message_id, updated_at)
                VALUES (LEAST(?, ?), GREATEST(?, ?), ?, NOW())
                ON DUPLICATE KEY UPDATE last_message_id = ?, updated_at = NOW()";

        $this->db->query($sql, [$senderId, $recipientId, $senderId, $recipientId, $messageId, $messageId]);
    }

    /** @return list<\stdClass> */
    public function getConversation(int $userId, int $otherUserId, int $limit = 50, int $offset = 0): array
    {
        $messages = $this->db->table(static::$table . ' as dm')
            ->select('dm.*', 'u.full_name as sender_name')
            ->selectRaw('COUNT(da.id) as attachment_count')
            ->join('users as u', 'dm.sender_id', '=', 'u.id')
            ->leftJoin('message_attachments as da', 'dm.id', '=', 'da.message_id')
            ->whereNull('dm.deleted_by') /* 🛡️ FIX-S30-38 (R78): پیام حذف‌شده برای «هر دو» طرف مخفی است — قبلاً فقط از دید خودِ فرستنده فیلتر می‌شد و گیرنده پیام حذف‌شده را می‌دید */
            ->where(function ($q) use ($userId, $otherUserId) {
                $q->where(function ($sub1) use ($userId, $otherUserId) {
                    $sub1->where('dm.sender_id', '=', $userId)
                         ->where('dm.recipient_id', '=', $otherUserId);
                })->orWhere(function ($sub2) use ($userId, $otherUserId) {
                    $sub2->where('dm.sender_id', '=', $otherUserId)
                         ->where('dm.recipient_id', '=', $userId);
                });
            })
            ->groupBy('dm.id')
            ->orderBy('dm.created_at', 'DESC')
            ->orderBy('dm.id', 'DESC') /* 🛡️ FIX-T30-39: ترتیب پایدار پیام‌های هم‌ثانیه */
            ->limit($limit)
            ->offset($offset)
            ->get();

        // 🛡️ FIX-CH28: hydrate پیوست‌ها از جدول کانونی message_attachments —
        // قبلاً COUNT درست می‌آمد ولی $msg->attachments هرگز hydrate نمی‌شد
        // (ستونی به این نام وجود ندارد) ⇒ ردیف پیوست یتیم/بی‌مصرف می‌ماند.
        // فقط metadata امن (id/name/size/mime) — مسیر خام storage expose نمی‌شود.
        if (!empty($messages)) {
            $ids = array_map(static fn($m): int => (int)$m->id, $messages);
            $idList = implode(',', array_map('intval', $ids)); // int-cast — امن برای IN
            $attRows = $this->db->fetchAll(
                "SELECT id, message_id, filename, file_size, mime_type
                 FROM message_attachments
                 WHERE message_id IN ({$idList})
                 ORDER BY id ASC"
            );
            $byMessage = [];
            foreach ($attRows as $att) {
                $byMessage[(int)$att->message_id][] = [
                    'id' => (int)$att->id,
                    'filename' => (string)$att->filename,
                    'size' => (int)$att->file_size,
                    'mime_type' => (string)$att->mime_type,
                ];
            }
            foreach ($messages as $m) {
                $m->attachments = $byMessage[(int)$m->id] ?? [];
            }
        }

        return $messages;
    }

    /** @return list<\stdClass> */
    /** 🛡️ FIX-N12 (R78): total واقعی مکالمات — نه شمار ردیف صفحهٔ جاری */
    public function countConversations(int $userId): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM user_conversations WHERE user1_id = ? OR user2_id = ?",
            [$userId, $userId]
        );
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): پیام‌های مکالمه بعد از شناسهٔ مبنایی (cursor) —
     * پولینگ زندهٔ چت. همان فیلترهای getConversation (پیام حذف‌شده برای هر دو
     * طرف مخفی) با ترتیب صعودی id؛ cursor-based تا پنجرهٔ «پیام‌های جدید» با
     * آمدن پیام تازه جابه‌جا نشود (نقص کلاسیک offset-based).
     * @return list<\stdClass>
     */
    public function getConversationAfter(int $userId, int $otherUserId, int $afterId, int $limit = 50): array
    {
        $messages = $this->db->table(static::$table . ' as dm')
            ->select('dm.*', 'u.full_name as sender_name')
            ->join('users as u', 'dm.sender_id', '=', 'u.id')
            ->whereNull('dm.deleted_by')
            ->where('dm.id', '>', max(0, $afterId))
            ->where(function ($q) use ($userId, $otherUserId) {
                $q->where(function ($sub1) use ($userId, $otherUserId) {
                    $sub1->where('dm.sender_id', '=', $userId)
                         ->where('dm.recipient_id', '=', $otherUserId);
                })->orWhere(function ($sub2) use ($userId, $otherUserId) {
                    $sub2->where('dm.sender_id', '=', $otherUserId)
                         ->where('dm.recipient_id', '=', $userId);
                });
            })
            ->orderBy('dm.id', 'ASC')
            ->limit(max(1, $limit))
            ->get();

        // hydrate پیوست‌ها — همان قرارداد metadata امنِ getConversation
        // (id/name/size/mime؛ مسیر خام storage expose نمی‌شود).
        if (!empty($messages)) {
            $ids = array_map(static fn($m): int => (int)$m->id, $messages);
            $idList = implode(',', array_map('intval', $ids)); // int-cast — امن برای IN
            $attRows = $this->db->fetchAll(
                "SELECT id, message_id, filename, file_size, mime_type
                 FROM message_attachments
                 WHERE message_id IN ({$idList})
                 ORDER BY id ASC"
            );
            $byMessage = [];
            foreach ($attRows as $att) {
                $byMessage[(int)$att->message_id][] = [
                    'id' => (int)$att->id,
                    'filename' => (string)$att->filename,
                    'size' => (int)$att->file_size,
                    'mime_type' => (string)$att->mime_type,
                ];
            }
            foreach ($messages as $m) {
                $m->attachments = $byMessage[(int)$m->id] ?? [];
            }
        }

        return $messages;
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): بالاترین id پیامِ ارسالیِ کاربر که خوانده شده —
     * receipt زندهٔ «تیک خوانده‌شدن» در پولینگ چت.
     */
    public function getMaxReadSentId(int $userId, int $otherUserId): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COALESCE(MAX(id), 0) FROM direct_messages
             WHERE sender_id = ? AND recipient_id = ? AND read_at IS NOT NULL AND deleted_by IS NULL",
            [$userId, $otherUserId]
        );
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): id پیام‌های حذف‌شدهٔ (نرم) مکالمه — همگام‌سازی حذف در
     * پولینگ: کلاینت گره‌های DOMِ همین idها را برمی‌دارد (پیام حذف‌شده برای هر دو
     * طرف مخفی است — قرارداد FIX-S30-38). کوئری کوچک/ایندکس‌دار؛ حجم = تعداد
     * حذف‌های همان مکالمه.
     * @return list<int>
     */
    public function getDeletedMessageIds(int $userId, int $otherUserId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT id FROM direct_messages
             WHERE deleted_by IS NOT NULL
               AND ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
             ORDER BY id ASC",
            [$userId, $otherUserId, $otherUserId, $userId]
        ) ?: [];
        return array_map(static fn($r): int => (int)$r->id, $rows);
    }

    /**
     * 🛡️ FIX-R77-O1 (R78): پیوست + پیام مالکیتش — یک کوئری برای گیت دانلود
     * (کنترلر SQL نمی‌نویسد؛ طبق قاعدهٔ NoRawSqlInBusinessMethods)
     */
    public function getAttachmentWithMessage(int $attachmentId): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT ma.id, ma.file_path, ma.filename, ma.mime_type, ma.file_size,
                    dm.sender_id, dm.recipient_id, dm.deleted_at
             FROM message_attachments ma
             JOIN direct_messages dm ON dm.id = ma.message_id
             WHERE ma.id = ?",
            [$attachmentId]
        ); /* 🛡️ FIX-T30-13: dm.deleted_at — گارد دانلود پیوست پیام حذف‌شده بدون این ستون کد مرده بود */
    }

    /**
     * 🛡️ FIX-R77-O1 (R78): پیوست‌های پیام‌های یک مکالمه — گروه‌بندی بر اساس message_id
     * @param list<int> $messageIds
     * @return list<\stdClass>
     */
    public function getAttachmentsForMessages(array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $ids = array_map('intval', $messageIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        return $this->db->fetchAll(
            "SELECT ma.id, ma.message_id, ma.filename, ma.file_path, ma.file_size, ma.mime_type
             FROM message_attachments ma
             WHERE ma.message_id IN ({$placeholders})
             ORDER BY ma.id ASC",
            $ids
        ) ?: [];
    }

    /** @return list<\stdClass> */
    public function getConversations(int $userId, int $limit = 20, int $offset = 0): array
    {
        $limit = max(1, min((int)$limit, 100));
        $offset = max(0, (int)$offset);

        $sql = "SELECT 
                    CASE 
                        WHEN uc.user1_id = ? THEN uc.user2_id 
                        ELSE uc.user1_id 
                    END as user_id,
                    u.full_name,
                    u.avatar,
                    -- 🛡️ FIX-T30-12: پیامِ حذف‌شده در پیش‌نمایش متن جانشین دارد و پیام‌های
                    -- حذف‌شده در شمارش خوانده‌نشده نمی‌آیند (قبلاً متن حذف‌شده دیده و
                    -- شمارش فانتسمی می‌ماند).
                    CASE WHEN dm.deleted_at IS NOT NULL THEN '[پیام حذف‌شده]' ELSE dm.message END as last_message,
                    dm.is_encrypted,
                    uc.updated_at as last_message_at,
                    COALESCE(unread.cnt, 0) as unread_count
                FROM user_conversations uc
                JOIN users u ON u.id = CASE WHEN uc.user1_id = ? THEN uc.user2_id ELSE uc.user1_id END
                LEFT JOIN direct_messages dm ON dm.id = uc.last_message_id
                LEFT JOIN (
                    SELECT sender_id, COUNT(*) as cnt 
                    FROM direct_messages 
                    WHERE recipient_id = ? AND read_at IS NULL AND deleted_at IS NULL
                    GROUP BY sender_id
                ) unread ON unread.sender_id = u.id
                WHERE uc.user1_id = ? OR uc.user2_id = ?
                ORDER BY uc.updated_at DESC
                LIMIT ? OFFSET ?";

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(3, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(4, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(5, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(6, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(7, $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    public function getUserInfo(int $userId): ?\stdClass
    {
        return $this->db->table('users')
            ->select('id', 'username', 'full_name', 'avatar', 'status')
            ->where('id', '=', $userId)
            ->where('status', '=', 'active')
            ->first();
    }

    public function findMessageById(int $messageId): ?\stdClass
    {
        return $this->db->table(static::$table)
            ->where('id', '=', $messageId)
            ->first();
    }

    public function softDeleteMessage(int $messageId, int $userId): bool
    {
        return (bool)$this->db->table(static::$table)
            ->where('id', '=', $messageId)
            ->where('sender_id', '=', $userId)
            ->update([
                'deleted_by' => $userId,
                'deleted_at' => date('Y-m-d H:i:s')
            ]);
    }

    public function addReaction(int $messageId, int $userId, string $emoji): bool
    {
        $sql = "INSERT INTO message_reactions (message_id, user_id, emoji, created_at)
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE emoji = ?";

        return (bool)$this->db->query($sql, [$messageId, $userId, $emoji, $emoji]);
    }

    // 🛡️ FIX-S30-36 (R78): markAsRead مدل حذف شد — متد مرده بود؛ مسیر زنده
    // DirectMessageCommandService::markAsRead است (is_read + read_at + شمارندهٔ Redis).

    public function isBlocked(int $userId, int $blockedUserId): bool
    {
        return (bool)$this->db->table('user_blocks')
            ->where('blocker_id', '=', $blockedUserId)
            ->where('blocked_id', '=', $userId)
            ->first();
    }

    public function hasConversation(int $userId, int $otherUserId): bool
    {
        $user1 = min($userId, $otherUserId);
        $user2 = max($userId, $otherUserId);
        
        return (bool)$this->db->table('user_conversations')
            ->where('user1_id', '=', $user1)
            ->where('user2_id', '=', $user2)
            ->first();
    }

    public function countUnread(int $userId, ?int $fromUserId = null): int
    {
        $query = $this->db->table(static::$table)
            ->where('recipient_id', '=', $userId)
            ->whereNull('read_at')
            ->whereNull('deleted_at'); // 🛡️ FIX-T30-12: پیام حذف‌شده ناخوانده حساب نمی‌شود (منبع recount)

        if ($fromUserId !== null) {
            $query->where('sender_id', '=', $fromUserId);
        }

        return $query->count();
    }
}
