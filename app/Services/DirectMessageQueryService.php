<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DirectMessage;
use Core\Redis;
use App\Services\Settings\AppSettings;
use App\Contracts\LoggerInterface;

/**
 * DirectMessageQueryService - CQRS Query Side
 */
class DirectMessageQueryService
{


    private DirectMessage $directMessageModel;
    private AppSettings $appSettings;
    private Redis $redis;
    private LoggerInterface $logger;

    private const TYPING_PREFIX = 'typing:';
    private const UNREAD_PREFIX = 'unread:';
    // Unused constant removed - no longer needed

    public function __construct(
        Redis $redis,
        LoggerInterface $logger,
        DirectMessage $directMessageModel,
        AppSettings $appSettings
    ) {
        $this->redis = $redis;
        $this->logger = $logger;
        $this->directMessageModel = $directMessageModel;
        $this->appSettings = $appSettings;
    }

    /** @return list<array<string, mixed>> */
    public function getConversation(
        int $userId,
        int $otherUserId,
        int $limit = 50,
        int $offset = 0
    ): array {
        $messages = $this->directMessageModel->getConversation($userId, $otherUserId, $limit, $offset);

        $lastSeenKey = "last_seen:{$userId}:{$otherUserId}";
        $currentTime = time();
        // 🛡️ FIX-S30-24 (R77): best-effort — قطعی Redis نباید باز کردن مکالمه را بشکند
        try {
            $this->redis->setex($lastSeenKey, 60, (string)$currentTime);
        } catch (\Throwable $lastSeenError) {
            // last_seen اختیاری است
        }
        // 🛡️ FIX-S30-35 (R76): presence کاربر-محور — کلید مستقیم dm:presence:{uid}
        // (بدون SCAN؛ هم‌راستا با نکتهٔ هزینهٔ S30-26). بهترین‌حالتی — شکست نمی‌شکند.
        try {
            $this->redis->setex("dm:presence:{$userId}", 300, (string)$currentTime);
        } catch (\Throwable $presenceError) {
            // presence اختیاری است
        }

        return array_map(function($msg) {
            $msgContent = $msg->message;
            if ($msg->is_encrypted) {
                try {
                    // FIX-T30R2 (یکسان‌سازی FIX-CH33): متن خام ذخیره و رمز می‌شود؛
                    // escape در مرز خروجی است (ویو e()، JS textContent) — اینجا decode
                    // خالص انجام می‌شود و دوباره-escape/decode وجود ندارد.
                    $msgContent = $this->decryptMessage($msg->message);
                } catch (\Throwable $e) {
                    $msgContent = '[رمزگشایی ناموفق]';
                }
            }
            $attachments = !empty($msg->attachments) ? (is_string($msg->attachments) ? (array)(json_decode($msg->attachments, true) ?? []) : $msg->attachments) : [];
            return [
                'id' => $msg->id,
                'sender_id' => $msg->sender_id,
                'sender_name' => $msg->sender_name,
                'message' => $msgContent,
                'is_encrypted' => (bool)$msg->is_encrypted,
                'attachment_count' => $msg->attachment_count,
                // اصلاح کلیدی معماری کلاینت موبایل (Mobile DM Attachment Rendering Guard):
                // ارسال لیست کامل مشخصات و مسیر پیوست‌ها به همراه تعداد آن‌ها جهت رندر بی‌نقص تصاویر و اسناد در محیط گفتگوهای اپلیکیشن
                'attachments' => is_array($attachments) ? $attachments : [],
                'created_at' => $msg->created_at,
                'read_at' => $msg->read_at
            ];
        }, array_reverse($messages));
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): پیام‌های تازهٔ مکالمه بعد از cursor — برای پولینگ زندهٔ چت.
     * همان شکل خروجی getConversation + کلید time (فرمت‌شدهٔ سرور با format_time)
     * تا JS بدون منطق تاریخِ جدا، هم‌شکلِ رندر PHP رندر کند.
     * متن پیام خام برگردانده می‌شود (قرارداد FIX-CH33) — escape در مرز خروجی:
     * ویوی وب e() می‌زند و JS با textContent می‌نویسد (CSP-safe).
     * @return list<array<string, mixed>>
     */
    public function getConversationAfter(int $userId, int $otherUserId, int $afterId, int $limit = 50): array
    {
        $messages = $this->directMessageModel->getConversationAfter($userId, $otherUserId, $afterId, $limit);

        // presence/last_seen — همان best-effortِ getConversation تا کاربری که چت را
        // باز نگه داشته، بعد از انقضای TTL ۳۰۰ثانیه‌ای «آفلاین» دیده نشود.
        $currentTime = time();
        try {
            $this->redis->setex("last_seen:{$userId}:{$otherUserId}", 60, (string)$currentTime);
        } catch (\Throwable $lastSeenError) {
            // last_seen اختیاری است
        }
        try {
            $this->redis->setex("dm:presence:{$userId}", 300, (string)$currentTime);
        } catch (\Throwable $presenceError) {
            // presence اختیاری است
        }

        return array_map(function ($msg) {
            $msgContent = $msg->message;
            if ($msg->is_encrypted) {
                try {
                    // متن خام ذخیره و رمز می‌شود (قرارداد جدید FIX-CH33) — escape در خروجی
                    $msgContent = $this->decryptMessage($msg->message);
                } catch (\Throwable $e) {
                    $msgContent = '[رمزگشایی ناموفق]';
                }
            }
            $attachments = !empty($msg->attachments) ? (is_string($msg->attachments) ? (array)(json_decode($msg->attachments, true) ?? []) : $msg->attachments) : [];
            return [
                'id' => (int)$msg->id,
                'sender_id' => (int)$msg->sender_id,
                'message' => $msgContent,
                'is_encrypted' => (bool)$msg->is_encrypted,
                'attachments' => is_array($attachments) ? array_map(static function ($a) {
                    return [
                        'id' => (int)($a['id'] ?? 0),
                        'filename' => (string)($a['filename'] ?? ''),
                        'size' => (int)($a['size'] ?? 0),
                    ];
                }, $attachments) : [],
                'created_at' => $msg->created_at,
                'time' => format_time($msg->created_at),
                'read_at' => $msg->read_at,
            ];
        }, $messages);
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): receipt زندهٔ خوانده‌شدن — بالاترین id پیام ارسالیِ خوانده‌شده
     */
    public function getMaxReadSentId(int $userId, int $otherUserId): int
    {
        return $this->directMessageModel->getMaxReadSentId($userId, $otherUserId);
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): id پیام‌های حذف‌شدهٔ مکالمه — همگام‌سازی حذف در پولینگ
     * @return list<int>
     */
    public function getDeletedMessageIds(int $userId, int $otherUserId): array
    {
        return $this->directMessageModel->getDeletedMessageIds($userId, $otherUserId);
    }

    /** 🛡️ FIX-N12 (R78): total واقعی مکالمات */
    public function countConversations(int $userId): int
    {
        return $this->directMessageModel->countConversations($userId);
    }

    /** 🛡️ FIX-R77-O1 (R78): پیوست + پیام مالکیتش (گیت دانلود) */
    public function getAttachmentWithMessage(int $attachmentId): ?\stdClass
    {
        return $this->directMessageModel->getAttachmentWithMessage($attachmentId);
    }

    /**
     * 🛡️ FIX-R77-O1 (R78): پیوست‌های پیام‌های مکالمه
     * @param list<int> $messageIds
     * @return list<\stdClass>
     */
    public function getAttachmentsForMessages(array $messageIds): array
    {
        return $this->directMessageModel->getAttachmentsForMessages($messageIds);
    }

    /** @return list<array<string, mixed>> */
    public function getConversations(int $userId, int $limit = 20, int $offset = 0): array
    {
        $conversations = $this->directMessageModel->getConversations($userId, $limit, $offset);

        return array_map(function($conv) {
            $lastMessage = $conv->last_message ?? '';
            $isEncrypted = (bool)($conv->is_encrypted ?? false);

            if ($isEncrypted) {
                $lastMessage = '[پیام رمزشده]';
            } else {
                $lastMessage = mb_substr($lastMessage, 0, 50) . (mb_strlen((string)$lastMessage) > 50 ? '...' : '');
            }

            $avatar = $conv->avatar ?? null;
            $avatarThumb = $avatar ? (str_contains($avatar, 'http') ? $avatar : url('uploads/avatars/thumb_' . basename($avatar))) : null;
            $avatarFull = $avatar ? (str_contains($avatar, 'http') ? $avatar : url('uploads/avatars/' . basename($avatar))) : null;

            return [
                'user_id' => $conv->user_id,
                'full_name' => $conv->full_name,
                // اصلاح کلیدی معماری موبایل (Mobile Texture OOM & Image Optimization Guard):
                // ارسال هم‌زمان نسخه بهینه‌شده (Thumbnail) و اصلی آواتار جهت جلوگیری از کرش مموری کارت گرافیک در لیست گفتگوهای موبایل (Flutter/React Native)
                'avatar' => $avatarFull,
                'avatar_thumb' => $avatarThumb,
                'last_message' => $lastMessage,
                'is_encrypted' => $isEncrypted,
                'last_message_at' => $conv->last_message_at,
                'unread_count' => (int)($conv->unread_count ?? 0)
            ];
        }, $conversations);
    }

    /** @return array<string, mixed>|null */
    public function getUserInfo(int $userId, ?int $requesterId = null): ?array
    {
        $user = $this->directMessageModel->getUserInfo($userId);

        usleep(random_int(10000, 50000));

        if (!$user) {
            return null;
        }

        // FIX-R36-W3 (F-A12-15): گارد حریم خصوصی در خود سرویس (دفاع-در-عمق) —
        // قبلاً username/full_name/avatar «هر» userId دلخواه بدون رابطهٔ گفتگو
        // برگردانده می‌شد (تنها caller زنده MessageController::show خودش gate دارد؛
        // اکنون سرویس هم برای غریبه‌ها پروفایل ماسک‌شده می‌دهد).
        $related = ($requesterId !== null)
            && (($requesterId === $userId)
                || $this->directMessageModel->hasConversation($requesterId, $userId));
        if (!$related) {
            return [
                'id' => $user->id,
                'username' => null,
                'full_name' => 'کاربر',
                'avatar' => null,
                'is_online' => false,
                'is_blocked' => false,
            ];
        }

        $isOnline = false;
        if ($requesterId && $requesterId !== $userId) {
            if ($this->directMessageModel->hasConversation($requesterId, $userId)) {
                $isOnline = $this->isUserOnline($userId); // 🛡️ FIX-S30-35 (R76): users ستون is_online ندارد — presence واقعی Redis
            }
        } elseif ($requesterId === $userId) {
            $isOnline = $this->isUserOnline($userId); // 🛡️ FIX-S30-35 (R76): users ستون is_online ندارد — presence واقعی Redis
        }

        $isBlocked = false;
        if ($requesterId !== null) {
            $isBlocked = $this->isBlocked($userId, $requesterId) || $this->isBlocked($requesterId, $userId);
        }

        return [
            'id' => $user->id,
            'username' => $user->username,
            'full_name' => $user->full_name,
            'avatar' => $user->avatar,
            'is_online' => $isOnline,
            'is_blocked' => $isBlocked
        ];
    }

    /**
     * 🛡️ FIX-S30-35 (R76): نشانگر آنلاین از presence واقعی Redis — users ستون is_online
     * ندارد و خواندن $user->is_online همیشه false بود (نشانگر مرده). TTL کلید = ۵ دقیقه.
     */
    private function isUserOnline(int $userId): bool
    {
        try {
            return (bool)$this->redis->get("dm:presence:{$userId}");
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return list<int>
     * 🛡️ FIX-S30-24 (R77): با $fromUserId مستقیماً یک کلید GET می‌شود (بدون
     * SCAN) — پولینگ ۳ثانیه‌ای هر کاربر آنلاین دیگر keyspace را SCAN نمی‌کند.
     * بدون پارامتر، رفتار legacy (SCAN) برای کلاینت‌های قدیمی حفظ می‌شود.
     */
    public function getTypingUsers(int $userId, ?int $fromUserId = null): array
    {
        if ($fromUserId !== null && $fromUserId > 0) {
            try {
                if ($this->redis->get(self::TYPING_PREFIX . $userId . ':' . $fromUserId) === '1'
                    && $this->directMessageModel->hasConversation($userId, $fromUserId)) {
                    return [$fromUserId];
                }
                return [];
            } catch (\Throwable $directError) {
                return [];
            }
        }

        try {
            $pattern = self::TYPING_PREFIX . $userId . ':*';
            $keys = $this->redis->scanKeys($pattern, 10, 10);
        } catch (\Throwable $scanError) {
            return [];
        }

        $typingUsers = [];
        foreach ($keys as $key) {
            $otherUserId = (int)explode(':', $key)[2];

            if ($this->redis->get($key) === '1') {
                $hasConversation = $this->directMessageModel->hasConversation($userId, $otherUserId);
                if ($hasConversation) {
                    $typingUsers[] = $otherUserId;
                }
            }
        }

        return $typingUsers;
    }

    public function hasConversation(int $userId, int $otherUserId): bool
    {
        return $this->directMessageModel->hasConversation($userId, $otherUserId);
    }

    public function getUnreadCount(int $userId, ?int $fromUserId = null): int
    {
        $redisAvailable = false;
        try {
            $redisAvailable = $this->redis->isAvailable();
        } catch (\Throwable $e) {
            $this->logger->warning('directmessagequery.operation_failed', ['error' => $e->getMessage()]);
        }

        if ($fromUserId) {
            if ($redisAvailable) {
                try {
                    $key = self::UNREAD_PREFIX . $userId . ':' . $fromUserId;
                    $cached = $this->redis->get($key);
                    // 🛡️ FIX-T30-15: کلیدِ موجود = شمارندهٔ سریع؛ کلیدِ ناموجود (انقضا/پاک‌شدن
                    // Redis) ≠ صفر — DB منبع حقیقت است و عدد کاذب برنمی‌گردد.
                    if ($cached !== null && $cached !== false && $cached !== '') {
                        return int_value($cached);
                    }
                } catch (\Exception $e) {
                    $this->logger->warning('unread.redis.failed', ['error' => $e->getMessage()]);
                }
            }
            return $this->directMessageModel->countUnread($userId, $fromUserId);
        }

        static $cache = [];
        if (isset($cache[$userId])) {
            return $cache[$userId];
        }

        if ($redisAvailable) {
            $pattern = self::UNREAD_PREFIX . $userId . ':*';
            try {
                $keys = $this->redis->scanKeys($pattern, 100, 50);

                $total = 0;
                foreach ($keys as $key) {
                    $total += int_value($this->redis->get($key) ?? 0);
                }

                // 🛡️ FIX-T30-15: کلیدهای ناموجود (انقضا/پاک‌شدن Redis) ⇒ جمعِ «صفرِ
                // کاذب» نه — DB منبع حقیقت است (اگر واقعاً صفر باشد، خروجی همان است).
                if ($keys === [] || $total <= 0) {
                    $dbCount = $this->directMessageModel->countUnread($userId);
                    if ($dbCount > 0) {
                        $cache[$userId] = $dbCount;
                        return $dbCount;
                    }
                }

                $cache[$userId] = $total;
                return $total;
            } catch (\Exception $e) {
                $this->logger->warning('unread.redis.failed', ['error' => $e->getMessage()]);
            }
        }

        $count = $this->directMessageModel->countUnread($userId);
        $cache[$userId] = $count;
        return $count;
    }

    private function decryptMessage(string $encrypted): string
    {
        try {
            $encryptionKey = $this->appSettings->get('dm_encryption_key');
            if (!$encryptionKey) {
                $this->logger->critical('dm.encryption.key.missing', ['error' => 'Settings key dm_encryption_key is missing']);
                throw new \RuntimeException('تنظیمات کلید رمزنگاری پیام‌ها یافت نشد.');
            }

            $decoded = base64_decode($encrypted, true);
            if ($decoded === false) {
                return '[خطا در دیکریپت]';
            }
            $nonce = mb_substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, '8bit');
            $ciphertext = mb_substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, null, '8bit');

            if (!is_string($encryptionKey)) return '[خطا در دیکریپت]';
            $decodedKey = base64_decode($encryptionKey, true);
            if ($decodedKey === false || strlen($decodedKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return '[خطا در دیکریپت]';
            $decrypted = sodium_crypto_secretbox_open($ciphertext, $nonce, $decodedKey);
            return $decrypted !== false ? $decrypted : '[خطا در دیکریپت]';
        } catch (\Exception $e) {
            $this->logger->error('message.decrypt.failed', ['error' => $e->getMessage()]);
            return '[خطا در دیکریپت]';
        }
    }

    private function isBlocked(int $userId, int $blockedUserId): bool
    {
        return $this->directMessageModel->isBlocked($userId, $blockedUserId);
    }
}