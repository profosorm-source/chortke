<?php

namespace App\Models;

use Core\Model;

class Notification extends Model

{
    protected array $fillable = [
        'user_id', 'type', 'title', 'message', 'data',
        'action_url', 'action_text', 'priority',
        'is_read', 'is_archived', 'expires_at',
        'scheduled_at', 'channel',
        // 🛡️ FIX-T29-12a (دور ۱۰): image_url/group_key به fillable برگشتند —
        // ستون‌ها با مایگریشن 2026_11_26_0001 واقعی شدند؛ FIX-X219 آن‌روز درست
        // بود (ستون نبود)، ولی سرویس‌ها مقدار می‌فرستادند و بی‌صدا drop می‌شد
        // (تصویر اعلان و گروه‌بندی getGroupedForUser کار نمی‌کرد).
        'image_url', 'group_key', 'send_failed_at',
    ];

    protected static string $table = 'notifications';

    public function __construct(\Core\Database $db) {
        parent::__construct($db);
    }

    // ─── انواع نوتیفیکیشن ────────────────────────────────────────────────────
    public const TYPE_SYSTEM     = 'system';
    public const TYPE_DEPOSIT    = 'deposit';
    public const TYPE_WITHDRAWAL = 'withdrawal';
    public const TYPE_TASK       = 'task';
    public const TYPE_KYC        = 'kyc';
    public const TYPE_LOTTERY    = 'lottery';
    public const TYPE_REFERRAL   = 'referral';
    public const TYPE_SECURITY   = 'security';
    public const TYPE_INVESTMENT = 'investment';
    public const TYPE_INFO       = 'info';
    public const TYPE_MARKETING  = 'marketing';

    // ─── کانال‌های ارسال ──────────────────────────────────────────────────────
    public const CHANNEL_IN_APP = 'in_app';
    public const CHANNEL_PUSH   = 'push';
    public const CHANNEL_EMAIL  = 'email';
    public const CHANNEL_SMS    = 'sms';

    // ─── اولویت‌ها ────────────────────────────────────────────────────────────
    public const PRIORITY_LOW    = 'low';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH   = 'high';
    public const PRIORITY_URGENT = 'urgent';

    /**
     * ایجاد نوتیفیکیشن
     */
    /** @param array<string, mixed> $data */
    public function create(array $data): int|false
    {
        $now = date('Y-m-d H:i:s');
        $rawIdempotencyKey = $data['idempotency_key'] ?? null;
        $idempotencyKey = is_string($rawIdempotencyKey) || is_int($rawIdempotencyKey)
            ? trim((string)$rawIdempotencyKey)
            : '';
        $hasIdempotencyKey = $idempotencyKey !== '';
        if ($hasIdempotencyKey) {
            $idempotencyKey = mb_substr($idempotencyKey, 0, 128);
        }

        $columns = '(user_id, type, title, message, data, action_url, action_text,
                  priority, is_read, is_archived, expires_at, channel, ad_id, campaign_id, image_url, group_key, '
            . ($hasIdempotencyKey ? 'idempotency_key, ' : '')
            . 'created_at, scheduled_at)';
        // FIX-T29-12a: با افزودن image_url/group_key تراز شد —
        // ۸? (تا priority) + 0,0 (is_read/is_archived) + ۶? (expires_at..group_key)
        // + [idempotency_key] + ۲? (created_at, scheduled_at).
        $placeholders = 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, '
            . ($hasIdempotencyKey ? '?, ' : '')
            . '?, ?)';
        $upsert = $hasIdempotencyKey ? ' ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)' : '';

        // 🛡️ FIX-H17: ستون scheduled_at هرگز INSERT نمی‌شد → هم تعویقِ DND
        // (resolveScheduledTime تا پایان «مزاحم نشوید») و هم ارسال زمان‌بندی‌شدهٔ
        // ادمین عملاً بی‌اثر بود؛ چون getPendingScheduled/markStaleScheduledAsFailed
        // فقط ردیف‌های scheduled_at‌دار را می‌بینند. حالا اگر فرستنده مقدار داد
        // ذخیره می‌شود، وگرنه NULL (رفتار قبلی برای نوتیف‌های فوری).
        $stmt = $this->db->query(
            "INSERT INTO notifications {$columns} {$placeholders}{$upsert}",
            [
                $data['user_id']      ?? null,
                $data['type']         ?? self::TYPE_SYSTEM,
                $data['title']        ?? '',
                $data['message']      ?? '',
                isset($data['data'])
                    ? (is_array($data['data']) ? json_encode($data['data'], JSON_UNESCAPED_UNICODE) : $data['data'])
                    : null,
                $data['action_url']   ?? null,
                $data['action_text']  ?? null,
                $data['priority']     ?? self::PRIORITY_NORMAL,
                $data['expires_at']   ?? null,
                $data['channel']      ?? self::CHANNEL_IN_APP,
                $data['ad_id']        ?? null,
                $data['campaign_id']  ?? null,
                // 🛡️ FIX-T29-12a (دور ۱۰): image_url/group_key اکنون واقعاً ذخیره
                // می‌شوند (مایگریشن 2026_11_26_0001) — قبلاً سرویس‌ها می‌فرستادند
                // و اینجا بی‌صدا حذف می‌شد.
                $data['image_url']    ?? null,
                $data['group_key']    ?? null,
                ...($hasIdempotencyKey ? [$idempotencyKey] : []),
                $now,
                $data['scheduled_at'] ?? null,
            ]
        );

        $id = (int)$this->db->lastInsertId();
        return $id > 0 ? $id : false;
    }

    /**
     * آخرین نوتیفیکیشن‌های کاربر
     */
    /** @return list<\stdClass> */
    public function getLatestForUser(int $userId, int $limit = 10): array
    {
        $limit = max(1, min(200, $limit));

        $stmt = $this->db->prepare(
            "SELECT *
             FROM notifications
             WHERE user_id     = ?
               AND is_deleted  = 0
               AND is_archived = 0
               AND (expires_at  IS NULL OR expires_at  >  NOW())
               /* FIX-H17: نوتیفِ زمان‌بندی‌شده تا سررسید (وقتی کرون markAsSent می‌زند) «تحویل‌شده» نیست */
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())
             ORDER BY id DESC
             LIMIT ?"
        );
        $stmt->bindValue(1, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * نوتیفیکیشن‌های کاربر با فیلتر، مرتب‌سازی اولویت و pagination
     */
    /** @return list<\stdClass> */
    public function getUserNotifications(
        int  $userId,
        bool $onlyUnread = false,
        int  $limit      = 20,
        int  $offset     = 0
    ): array {
        $limit  = max(1, min(200, $limit));
        $offset = max(0, $offset);

        $sql    = "SELECT *
                   FROM notifications
                   WHERE user_id     = ?
                     AND is_deleted  = 0
                     AND is_archived = 0
                     AND (expires_at  IS NULL OR expires_at  >  NOW())
                     /* FIX-H17: نوتیفِ زمان‌بندی‌شدهٔ آینده تا سررسید در لیست کاربر دیده نمی‌شود */
                     AND (scheduled_at IS NULL OR scheduled_at <= NOW())";
        $params = [$userId];

        if ($onlyUnread) {
            $sql .= " AND is_read = 0";
        }

        $sql .= " ORDER BY
                    CASE priority
                      WHEN 'urgent' THEN 4
                      WHEN 'high'   THEN 3
                      WHEN 'normal' THEN 2
                      WHEN 'low'    THEN 1
                      ELSE 0
                    END DESC,
                    created_at DESC
                  LIMIT ? OFFSET ?";

        $stmt = $this->db->prepare($sql);
        $index = 1;
        foreach ($params as $val) {
            $stmt->bindValue($index++, $val);
        }
        $stmt->bindValue($index++, $limit, \PDO::PARAM_INT);
        $stmt->bindValue($index++, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @return list<\stdClass> */
    public function getNewNotificationsAfterId(int $userId, int $lastId, int $limit = 20): array
    {
        $limit = max(1, min(200, $limit));

        $stmt = $this->db->prepare(
            "SELECT *
             FROM notifications
             WHERE user_id     = ?
               AND id          > ?
               AND (expires_at  IS NULL OR expires_at  >  NOW())
               /* FIX-H17: polling هم نوتیفِ زمان‌بندی‌شدهٔ آینده را برنمی‌گرداند */
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())
               /* 🛡️ FIX-T29-12b (دور ۱۰): polling نباید حذف‌شده/بایگانی‌شده را
                  برگرداند — سند T29-12: «اعلان حذف‌شده در polling دوباره ظاهر
                  می‌شود»؛ last_id کلاینت پس از حذف، آن را برای همیشه دور می‌زد
                  ولی هر reset لیست، ردیف حذف‌شده را زنده برمی‌گرداند. */
               AND is_deleted  = 0
               AND is_archived = 0
             ORDER BY id ASC
             LIMIT ?"
        );
        $stmt->bindValue(1, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $lastId, \PDO::PARAM_INT);
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * تعداد کل (برای pagination)
     */
    public function countUserNotifications(int $userId, bool $onlyUnread = false): int
    {
        $sql    = "SELECT COUNT(*) AS total
                   FROM notifications
                   WHERE user_id     = ?
                     AND is_deleted  = 0
                     AND is_archived = 0
                     AND (expires_at  IS NULL OR expires_at  >  NOW())
                     /* FIX-H17: هم‌خوان با کوئری لیست — شمارش صفحه‌بندی بدون ردیف‌های آینده */
                     AND (scheduled_at IS NULL OR scheduled_at <= NOW())";
        $params = [$userId];

        if ($onlyUnread) {
            $sql .= " AND is_read = 0";
        }

        /** @var object{total: int} $row */
        $row = $this->db->query($sql, $params)->fetch(\PDO::FETCH_OBJ);
        return (int)($row->total ?? 0);
    }

    /**
     * تعداد خوانده‌نشده
     */
    public function countUnread(int $userId): int
    {
        /** @var object{total: int} $row */
        $row = $this->db->query(
            "SELECT COUNT(*) AS total
             FROM notifications
             WHERE user_id     = ?
               AND is_read     = 0
               AND is_deleted  = 0
               AND is_archived = 0
               AND (expires_at  IS NULL OR expires_at  >  NOW())
               /* FIX-H17 گیتِ شمارندهٔ نخوانده: بجِ unread نوتیفِ زمان‌بندی‌شدهٔ آینده را نمی‌شمارد؛
                  در سررسید، کرونِ Kernel::notification_scheduled با markAsSent + invalidateUnreadCache بج را تازه می‌کند.
                  (کامنتِ بلاکی — normalizeSql خط‌کامنتِ «--» را با شکستن خطوط می‌بلعد) */
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())",
            [$userId]
        )->fetch(\PDO::FETCH_OBJ);

        return (int)($row->total ?? 0);
    }

    /** alias */
    public function getUnreadCount(int $userId): int
    {
        return $this->countUnread($userId);
    }

    /**
     * علامت خواندن یک نوتیفیکیشن
     */
    public function markAsRead(int $id, int $userId): bool
    {
        $now  = date('Y-m-d H:i:s');
        // 🛡️ FIX-T29-18d (دور ۱۲): idempotent — قبلاً رویداد دوباره روی اعلانِ از
        // قبل خوانده‌شده rowCount=0 → false → پیام «خطا» در UI ادمین. حالا: فقط
        // ردیفِ خوانده‌نشده آپدیت می‌شود؛ اگر صفر بود و ردیف متعلق به همان کاربر
        // موجود/حذف‌نشده بود، «از قبل خوانده‌شده» = موفقِ بی‌اثر (نه خطا).
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_read = 1, read_at = ?
             WHERE id = ? AND user_id = ? AND is_read = 0",
            [$now, $id, $userId]
        );
        if ($stmt->rowCount() > 0) {
            return true;
        }
        $row = $this->db->selectOne(
            "SELECT id FROM notifications WHERE id = ? AND user_id = ? AND is_deleted = 0",
            [$id, $userId]
        );
        return $row !== null;
    }

    /**
     * علامت خواندن همه → bool
     */
    public function markAllAsRead(int $userId): bool
    {
        $now  = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_read = 1, read_at = ?
             WHERE user_id = ? AND is_read = 0
               /* 🛡️ FIX-T29-17d (دور ۱۲ — هم‌ارز دید): «همه را خوانده‌شده کن» فقط
                  اعلان‌های «قابل‌دیدن» را می‌سوزاند — اعلان زمان‌بندی‌شدهٔ آینده که
                  کاربر هنوز نمی‌بیند نباید پیش از انتشار خوانده‌شده شود. */
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())",
            [$now, $userId]
        );
        return true;
    }

    /**
     * تعداد رکوردهای markAllAsRead
     */
    public function markAllAsReadCount(int $userId): int
    {
        $now  = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_read = 1, read_at = ?
             WHERE user_id = ? AND is_read = 0
               /* 🛡️ FIX-T29-17d (دور ۱۲ — هم‌ارز دید): همان قراردادِ markAllAsRead. */
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())",
            [$now, $userId]
        );
        return $stmt->rowCount();
    }

    /**
     * ثبت کلیک (analytics) — ستون‌کردن clicked_at برای محاسبه CTR
     */
    public function recordClick(int $id, int $userId): bool
    {
        $stmt = $this->db->query(
            "UPDATE notifications
             SET clicked_at = NOW()
             /* 🛡️ FIX-T29-17c (دور ۱۲): کلیکِ اعلان حذف‌شده دیگر ثبت نمی‌شود —
                CTR آگهی‌ها قبلاً از رویدادهای stale ردیف‌های حذف‌شده آلوده می‌شد. */
             WHERE id = ? AND user_id = ? AND clicked_at IS NULL AND is_deleted = 0",
            [$id, $userId]
        );
        return (bool)$stmt->rowCount();
    }

    /**
     * 🛡️ FIX-T29-10a (دور ۹ — G1 تحویلِ ثبت‌شده): آخرین زمان ردیف deliver
     * برای همان (ad_id, user_id) از ad_delivery_events — مدرکِ این‌که FCM/push
     * واقعاً تحویل شده (durable ledger جاب). کدهای SQL در مدل (قرارداد
     * NoRawSqlInBusinessMethods).
     *
     * @return string|null مقدار created_at یا null وقتی هیچ deliver ثبت‌نشده
     */
    public function lastNotificationAdDeliveredAt(int $adId, int $userId): ?string
    {
        try {
            $row = $this->db()->selectOne(
                "SELECT created_at FROM ad_delivery_events
                 WHERE ad_id = ? AND user_id = ? AND event_type = 'deliver' AND ad_type = 'notification'
                 ORDER BY id DESC LIMIT 1",
                [$adId, $userId]
            );
            $value = is_object($row) && isset($row->created_at) ? (string)$row->created_at : null;
            return $value !== '' ? $value : null;
        } catch (\Throwable $e) {
            return null; // fail-closed مالی: بدون مدرکِ تحویل، پاداش نمی‌دهیم
        }
    }
    /**
     * ثبت رویداد نمایش نوتیف روی گوشی (از سمت اپ)
     */
    public function recordShown(int $id, int $userId, ?string $source = null): bool
    {
        $stmt = $this->db->query(
            "UPDATE notifications
             SET shown_at = COALESCE(shown_at, NOW()),
                 engagement_source = COALESCE(engagement_source, ?)
             WHERE id = ? AND user_id = ? AND is_deleted = 0",
            [$source, $id, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * ثبت رویداد باز شدن/شروع خواندن نوتیف
     */
    public function recordOpened(int $id, int $userId, ?string $source = null): bool
    {
        $stmt = $this->db->query(
            "UPDATE notifications
             SET opened_at = COALESCE(opened_at, NOW()),
                 is_read = 1,
                 read_at = COALESCE(read_at, NOW()),
                 engagement_source = COALESCE(engagement_source, ?)
             WHERE id = ? AND user_id = ? AND is_deleted = 0",
            [$source, $id, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * ثبت رویداد بسته شدن نوتیف (خروج) + محاسبه‌ی مدت خواندن
     * @param int|null $durationSec اگر اپ بفرستد، از آن استفاده می‌شود؛ وگرنه از opened_at محاسبه می‌شود
     */
    public function recordClosed(int $id, int $userId, ?int $durationSec = null): bool
    {
        if ($durationSec !== null) {
            $durationSec = max(0, $durationSec);
            $stmt = $this->db->query(
                "UPDATE notifications
                 SET closed_at = COALESCE(closed_at, NOW()),
                     read_duration_sec = COALESCE(read_duration_sec, ?)
                 WHERE id = ? AND user_id = ? AND is_deleted = 0",
                [$durationSec, $id, $userId]
            );
            return $stmt->rowCount() > 0;
        }

        $stmt = $this->db->query(
            "UPDATE notifications
             SET closed_at = COALESCE(closed_at, NOW()),
                 read_duration_sec = COALESCE(read_duration_sec,
                     TIMESTAMPDIFF(SECOND, COALESCE(opened_at, shown_at, NOW()), NOW()))
             WHERE id = ? AND user_id = ? AND is_deleted = 0",
            [$id, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * ثبت رویداد بسته شدن بدون تعامل (dismiss)
     */
    public function recordDismissed(int $id, int $userId): bool
    {
        $stmt = $this->db->query(
            "UPDATE notifications
             SET dismissed_at = COALESCE(dismissed_at, NOW()),
                 closed_at = COALESCE(closed_at, NOW())
             WHERE id = ? AND user_id = ? AND is_deleted = 0",
            [$id, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * آمار engagement یک کمپین تبلیغاتی (ads.id) — برای تبلیغ‌دهنده
     * «زود/دیر بستن» با percentiles از مدتِ خواندن و میانگین مدت محاسبه می‌شود.
     * @return array<string, mixed>|null
     */
    public function getAdAnalytics(int $adId, int $days = 30): ?array
    {
        $days = max(1, min(365, $days));

        $sql = "SELECT
                    COUNT(*)                                                            AS sent,
                    SUM(is_read = 1)                                                    AS read_count,
                    SUM(is_read = 0 AND shown_at IS NOT NULL)                           AS seen_not_read,
                    SUM(clicked_at IS NOT NULL)                                         AS clicked,
                    SUM(dismissed_at IS NOT NULL)                                       AS dismissed,
                    SUM(shown_at IS NOT NULL)                                           AS shown,
                    SUM(read_duration_sec IS NOT NULL)                                  AS with_duration,
                    ROUND(SUM(is_read = 1) / NULLIF(COUNT(*), 0) * 100, 1)              AS read_rate,
                    ROUND(SUM(clicked_at IS NOT NULL) / NULLIF(COUNT(*), 0) * 100, 1)   AS ctr,
                    ROUND(AVG(read_duration_sec), 1)                                    AS avg_duration_sec,
                    ROUND(AVG(CASE WHEN read_duration_sec IS NOT NULL
                        THEN read_duration_sec END), 1)                                  AS avg_read_sec,
                    MAX(read_duration_sec)                                              AS max_duration_sec,
                    MIN(read_duration_sec)                                              AS min_duration_sec,
                    ROUND(AVG(CASE WHEN read_at IS NOT NULL
                        THEN TIMESTAMPDIFF(SECOND, created_at, read_at) END), 1)        AS avg_time_to_read_sec,
                    COUNT(DISTINCT user_id)                                             AS unique_users,
                    SUM(read_duration_sec IS NOT NULL AND read_duration_sec < 5)        AS fast_close,
                    SUM(read_duration_sec IS NOT NULL AND read_duration_sec BETWEEN 5 AND 30) AS medium_close,
                    SUM(read_duration_sec IS NOT NULL AND read_duration_sec > 30)       AS deep_read
                 FROM notifications
                 WHERE ad_id = ?
                   AND is_deleted = 0
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)";
        $row = $this->db->fetch($sql, [$adId, $days]);
        if (!$row) {
            return null;
        }
        $stats = (array)$row;

        // برچسب‌های تفسیری برای سادگی مصرفِ فرانت
        $total = (int)($stats['sent'] ?? 0);
        $stats['fast_close_rate'] = $total > 0 ? round(((int)($stats['fast_close'] ?? 0) / $total) * 100, 1) : 0;
        $stats['deep_read_rate']  = $total > 0 ? round(((int)($stats['deep_read'] ?? 0) / $total) * 100, 1) : 0;
        $stats['dismissed_rate']  = $total > 0 ? round(((int)($stats['dismissed'] ?? 0) / $total) * 100, 1) : 0;

        return $stats;
    }

    /**
     * لیست نوتیف‌های یک کمپین تبلیغاتی (برای جدول جزئیات تبلیغ‌دهنده)
     * @return list<\stdClass>
     */
    public function getAdNotifications(int $adId, int $limit = 100, int $offset = 0): array
    {
        $limit  = max(1, min(500, $limit));
        $offset = max(0, $offset);

        $stmt = $this->db->prepare(
            "SELECT id, user_id, title, is_read, read_at, clicked_at,
                    shown_at, opened_at, closed_at, dismissed_at, read_duration_sec, created_at
             FROM notifications
             WHERE ad_id = ? AND is_deleted = 0
             ORDER BY created_at DESC
             LIMIT ? OFFSET ?"
        );
        $stmt->bindValue(1, $adId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ) ?: [];
    }

    /**
     * آیا نوتیف به یک تبلیغ تعلق دارد؟
     */
    public function belongsToAd(int $notificationId, int $adId, int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM notifications
             WHERE id = ? AND ad_id = ? AND user_id = ? AND is_deleted = 0
             LIMIT 1"
        );
        $stmt->execute([$notificationId, $adId, $userId]);
        return $stmt->fetch() !== false;
    }

    /**
     * آرشیو کردن
     */
    public function archive(int $notificationId, int $userId): bool
    {
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_archived = 1
             WHERE id = ? AND user_id = ?",
            [$notificationId, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * حذف منطقی (soft delete)
     */
    public function softDelete(int $notificationId, int $userId): bool
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_deleted = 1,
                 deleted_at = ?,
                 is_archived = 1,
                 archived_at = COALESCE(archived_at, ?),
                 updated_at = ?
             WHERE id = ? AND user_id = ?",
            [$now, $now, $now, $notificationId, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * بازیابی نوتیفیکیشن حذف‌شده
     */
    public function restore(int $notificationId, int $userId): bool
    {
        $now  = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_deleted = 0, deleted_at = NULL, updated_at = ?
             WHERE id = ? AND user_id = ?",
            [$now, $notificationId, $userId]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * آرشیو کردن منقضی‌شده‌ها (cron)
     */
    public function archiveExpired(): int
    {
        $now  = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications
             SET is_archived = 1, archived_at = ?, updated_at = ?
             WHERE is_archived = 0
               AND is_deleted  = 0
               AND expires_at  IS NOT NULL
               AND expires_at  < ?",
            [$now, $now, $now]
        );
        return $stmt->rowCount();
    }

    /** alias backward-compat */
    public function deleteExpired(): int
    {
        return $this->archiveExpired();
    }

    /**
     * حذف فیزیکی نوتیفیکیشن‌های آرشیو‌شده‌ی قدیمی (cron, Section 8.7).
     * فقط رکوردهایی که هم archived و هم بیشتر از $days روز قدیمی‌اند پاک می‌شوند.
     * در batchهای کوچک برای جلوگیری از قفل طولانی.
     */
    public function purgeArchivedOlderThan(int $days = 90, int $batch = 1000): int
    {
        $days  = max(7, min(3650, $days));
        $batch = max(100, min(10000, $batch));

        $totalDeleted = 0;
        $safety = 0;
        while ($safety++ < 1000) {
            $stmt = $this->db->query(
                "DELETE FROM notifications
                 WHERE is_archived = 1
                   AND archived_at IS NOT NULL
                   AND archived_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                 LIMIT " . (int)$batch,
                [$days]
            );
            $deleted = $stmt->rowCount();
            if ($deleted <= 0) {
                break;
            }
            $totalDeleted += $deleted;
            if ($deleted < $batch) {
                break;
            }
        }
        return $totalDeleted;
    }

    /**
     * علامت‌گذاری sent برای زمانبندی‌شده‌هایی که خیلی قدیمی مانده‌اند ولی sent نشده‌اند
     * (poison-message detection برای scheduled notifications).
     */
    public function markStaleScheduledAsFailed(int $olderThanHours = 48): int
    {
        $olderThanHours = max(1, min(24 * 30, $olderThanHours));
        // 🛡️ FIX-T29-12d (دور ۱۰): اعلانِ زمان‌بندی‌شدهٔ هرگز-ارسال‌شده دیگر
        // «ارسال‌شده» جا زده نمی‌شود — سند T29-12: قبلاً sent_at=NOW() و
        // is_archived=1 می‌گذاشت؛ آمار ارسال را جعل و ردیف را از دید کاربر
        // حذف می‌کرد (بایگانی «موفق»). اکنون: send_failed_at (مایگریشن
        // 2026_11_26_0001) نشانهٔ شکست است؛ sent_at خالی می‌ماند و ردیف
        // بایگانیِ جعلی نمی‌گیرد. getPendingScheduled هم send_failed_at را
        // کنار می‌گذارد تا اسکن تکراری نشود.
        $stmt = $this->db->query(
            "UPDATE notifications
             SET send_failed_at = NOW(), updated_at = NOW()
             WHERE scheduled_at IS NOT NULL
               AND sent_at IS NULL
               AND send_failed_at IS NULL
               AND is_deleted = 0
               AND scheduled_at < DATE_SUB(NOW(), INTERVAL ? HOUR)",
            [$olderThanHours]
        );
        return $stmt->rowCount();
    }

    /**
     * نوتیفیکیشن‌های زمان‌بندی‌شده آماده ارسال (cron)
     */
    /** @return list<\stdClass> */
    public function getPendingScheduled(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $stmt = $this->db->prepare(
            "SELECT *
             FROM notifications
             WHERE scheduled_at IS NOT NULL
               AND scheduled_at <= NOW()
               AND sent_at      IS NULL
               AND is_deleted   = 0
               /* 🛡️ FIX-T29-17b (دور ۱۲): ردیف آرشیوشده دوباره ارسال نمی‌شود —
                  اعلان آینده‌ای که کاربر آرشیو کرده نباید بعد از رسیدن زمانش
                  «زنده» شود. */
               AND is_archived  = 0
               /* 🛡️ FIX-T29-12d (دور ۱۰): ردیف‌های شکست‌خوردهٔ markStaleScheduledAsFailed
                  (send_failed_at ست‌شده) دیگر برای همیشه اسکن/ارسال نمی‌شوند. */
               AND send_failed_at IS NULL
             ORDER BY
               CASE priority WHEN 'urgent' THEN 4 WHEN 'high' THEN 3 WHEN 'normal' THEN 2 ELSE 1 END DESC,
               scheduled_at ASC
             LIMIT ?"
        );
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * علامت‌گذاری به‌عنوان ارسال‌شده
     */
    public function markAsSent(int $id): bool
    {
        $now  = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications SET sent_at = ?, updated_at = ? WHERE id = ?",
            [$now, $now, $id]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * FIX-CMD143/CMD144 (یافته‌های ۱۴۳ و ۱۴۴): claim اتمیک تحویلِ نوتیف زمان‌بندی‌شده.
     * قبلاً کرون ابتدا markAsSent (UPDATE بدون گارد) می‌زد و بعد کش را باطل می‌کرد —
     * دو تیک هم‌پوشان هر دو fetch مشترک می‌گرفتند و ترتیبِ «علامت قبل از اثر جانبی»
     * رقابت‌پذیر بود. اکنون علامت‌گذاری خودش claim اتمیک است (فقط اگر sent_at خالی باشد؛
     * rowCount=1 یعنی مالکیت این تیک است) و اثر جانبی (بطلان کش) فقط بعد از claim
     * موفق انجام می‌شود.
     */
    public function claimAsSent(int $id): bool
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->db->query(
            "UPDATE notifications SET sent_at = ?, updated_at = ? WHERE id = ? AND sent_at IS NULL",
            [$now, $now, $id]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * دریافت بر اساس نوع
     */
    /** @return list<\stdClass> */
    public function getByType(int $userId, string $type, int $limit = 10): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->db->prepare(
            "SELECT *
             FROM notifications
             WHERE user_id     = ?
               AND type        = ?
               AND is_archived = 0
               AND is_deleted  = 0
               AND (expires_at IS NULL OR expires_at > NOW())
               /* 🛡️ FIX-T29-17d (دور ۱۲): اعلان زمان‌بندی‌شدهٔ آینده مخفی —
                  تا وقتی scheduled_at نرسیده، «موجود» نیست. */
               AND (scheduled_at IS NULL OR scheduled_at <= NOW())
             ORDER BY created_at DESC
             LIMIT ?"
        );
        $stmt->bindValue(1, $userId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $type);
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * آمار تجمیعی per-type برای analytics ادمین
     */
    /** @return list<\stdClass> */
    public function getAdminStatsByType(int $days = 30): array
    {
        return $this->db->query(
            "SELECT
                type,
                COUNT(*)                                                            AS total_sent,
                SUM(is_read = 1)                                                    AS total_read,
                SUM(clicked_at IS NOT NULL)                                         AS total_clicked,
                ROUND(AVG(is_read) * 100, 1)                                        AS read_rate,
                ROUND(SUM(clicked_at IS NOT NULL) / NULLIF(COUNT(*), 0) * 100, 1)   AS ctr,
                AVG(CASE WHEN read_at IS NOT NULL
                    THEN TIMESTAMPDIFF(SECOND, created_at, read_at) END)            AS avg_time_to_read_sec
             FROM notifications
             WHERE is_deleted  = 0
               AND channel     = 'in_app'
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY type
             ORDER BY total_sent DESC",
            [$days]
        )->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * آمار روزانه (sent/read/click per day)
     */
    /** @return list<\stdClass> */
    public function getDailyStats(int $days = 30): array
    {
        return $this->db->query(
            "SELECT
                DATE(created_at)                                                    AS date,
                COUNT(*)                                                            AS sent,
                SUM(is_read = 1)                                                    AS read_count,
                SUM(clicked_at IS NOT NULL)                                         AS click_count,
                ROUND(AVG(is_read) * 100, 1)                                        AS read_rate
             FROM notifications
             WHERE is_deleted  = 0
               AND channel     = 'in_app'
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY DATE(created_at)
             ORDER BY date DESC",
            [$days]
        )->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * آمار per-segment (KYC / level / status)
     */
    /** @return list<\stdClass> */
    public function getStatsBySegment(int $days = 30): array
    {
        return $this->db->query(
            "SELECT
                u.kyc_status,
                u.level_slug                                                        AS level,
                u.status                                                            AS user_status,
                COUNT(n.id)                                                         AS total_sent,
                SUM(n.is_read = 1)                                                  AS total_read,
                ROUND(AVG(n.is_read) * 100, 1)                                      AS read_rate,
                ROUND(SUM(n.clicked_at IS NOT NULL) / NULLIF(COUNT(n.id), 0) * 100, 1) AS ctr
             FROM notifications n
             JOIN users u ON u.id = n.user_id
             WHERE n.is_deleted  = 0
               AND n.channel     = 'in_app'
               AND n.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
               AND u.deleted_at  IS NULL
             GROUP BY u.kyc_status, u.level_slug, u.status
             ORDER BY total_sent DESC",
            [$days]
        )->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * notification fatigue — کاربران با انباشت بالای نوتیف نخوانده
     */
    /** @return list<\stdClass> */
    public function getHighUnreadUsers(int $threshold = 20, int $limit = 50): array
    {
        $stmt = $this->db->prepare(
            "SELECT user_id, COUNT(*) AS unread_count
             FROM notifications
             WHERE is_read    = 0
               AND is_deleted = 0
               AND is_archived = 0
               AND channel    = 'in_app'
             GROUP BY user_id
             HAVING unread_count >= ?
             ORDER BY unread_count DESC
             LIMIT ?"
        );
        $stmt->bindValue(1, $threshold, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * گروه‌بندی نوتیفیکیشن‌ها — فقط در لایه نمایش
     * هر رکورد مستقل باقی می‌ماند
     */
    /** @return array<int, array{latest: object, count: int, unread: int, ids: list<int>}> */
    public function getGroupedForUser(int $userId, int $limit = 20): array
    {
        $notifications = $this->getUserNotifications($userId, false, $limit);
        $groups        = [];

        foreach ($notifications as $notif) {
            $key = $notif->group_key ?? ('single_' . $notif->id);

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'latest' => $notif,
                    'count'  => 1,
                    'unread' => (int)!$notif->is_read,
                    'ids'    => [$notif->id],
                ];
            } else {
                $groups[$key]['count']++;
                if (!$notif->is_read) {
                    $groups[$key]['unread']++;
                }
                $groups[$key]['ids'][] = $notif->id;
            }
        }

        return array_values($groups);
    }

    // ─── ادغام شده از NotificationModel ──────────────────────────────────────

    /** @return list<\stdClass> */
    public function getActiveChannelsBySeverity(string $severity): array
    {
        return $this->db->table('notification_channels')
            ->where('is_active', '=', 1)
            ->whereJsonContains('alert_levels', $severity)
            ->get();
    }

    /**
     * F-A2-03: سابقهٔ ارسال، «آدیت تحویل» است نه مخزن محتوا. جدول زندهٔ
     * notification_history (سازنده: 2026_06_10_0029، alert_id: 2026_09_06_0002)
     * فقط channel_id/user_id/status/error_message/sent_at/alert_id دارد و
     * هیچ‌گاه notification_type/title/message نداشته → INSERT قبلی با 42S22
     * می‌ترکید و تاریخچه هرگز ثبت نمی‌شد. متن هشدار خودش روی کانال ارسال شده
     * است؛ برای تحویل ناموفق، بدنه به‌عنوان error_message نگه داشته می‌شود.
     * امضای ۵-پارامتری بخشی از قرارداد است (LogNotificationAdapter::sendAlert
     * + پین ExternalProviderHttpContractTest) و دست‌نخورده می‌ماند.
     */
    public function logHistory(int $channelId, string $type, string $title, string $message, string $status): bool
    {
        $payload = [
            'channel_id' => $channelId,
            'status' => $status,
            'sent_at' => $status === 'sent' ? date('Y-m-d H:i:s') : null,
        ];
        if ($status !== 'sent') {
            $payload['error_message'] = $message;
        }

        return (bool)$this->db->table('notification_history')->insert($payload);
    }

    public function getChannel(int $channelId): ?\stdClass
    {
        return $this->db->table('notification_channels')
            ->where('id', '=', $channelId)
            ->first();
    }

    /** @return array<string, mixed>|null */
    public function getOverviewStats(int $days): ?array
    {
        $sql = "SELECT
                    COUNT(*)                                                             AS total_sent,
                    SUM(is_read = 1)                                                     AS total_read,
                    SUM(clicked_at IS NOT NULL)                                          AS total_clicked,
                    COUNT(DISTINCT user_id)                                              AS unique_users,
                    ROUND(AVG(is_read) * 100, 1)                                         AS read_rate,
                    ROUND(SUM(clicked_at IS NOT NULL) / NULLIF(COUNT(*), 0) * 100, 1)    AS ctr,
                    AVG(CASE WHEN read_at IS NOT NULL
                        THEN TIMESTAMPDIFF(SECOND, created_at, read_at) END)             AS avg_time_to_read_sec,
                    SUM(is_read = 0 AND is_archived = 0 AND is_deleted = 0)              AS unread_backlog
                 FROM notifications
                 WHERE is_deleted  = 0
                   AND channel     = 'in_app'
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)";
        
        $row = $this->db->fetch($sql, [$days]);
        return $row ? (array)$row : null;
    }

    /** @return array<string, mixed>|null */
    public function getFunnelStats(int $days): ?array
    {
        $sql = "SELECT
                    COUNT(*)                                            AS sent,
                    SUM(is_read = 1)                                    AS opened,
                    SUM(clicked_at IS NOT NULL)                         AS clicked,
                    ROUND(AVG(is_read) * 100, 1)                        AS open_rate,
                    ROUND(SUM(clicked_at IS NOT NULL) / NULLIF(SUM(is_read), 0) * 100, 1) AS click_after_read_rate,
                    ROUND(SUM(clicked_at IS NOT NULL) / NULLIF(COUNT(*), 0) * 100, 1)     AS overall_ctr
                 FROM notifications
                 WHERE is_deleted  = 0
                   AND channel     = 'in_app'
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)";
        
        $row = $this->db->fetch($sql, [$days]);
        return $row ? (array)$row : null;
    }

    /** @return array<string, mixed>|null */
    public function getFatigueSummary(int $threshold): ?array
    {
        $sql = "SELECT
                    COUNT(DISTINCT user_id)                                     AS affected_users,
                    AVG(unread_cnt)                                             AS avg_unread_per_user,
                    MAX(unread_cnt)                                             AS max_unread
                 FROM (
                     SELECT user_id, COUNT(*) AS unread_cnt
                     FROM notifications
                     WHERE is_read    = 0
                       AND is_deleted = 0
                       AND is_archived = 0
                       AND channel    = 'in_app'
                     GROUP BY user_id
                     HAVING unread_cnt >= ?
                 ) t";
        
        $row = $this->db->fetch($sql, [$threshold]);
        return $row ? (array)$row : null;
    }

    /** @return list<\stdClass> */
    public function getChannelStats(int $days): array
    {
        $sql = "SELECT
                    channel,
                    COUNT(*)                                                            AS total_sent,
                    SUM(CASE WHEN channel = 'in_app' THEN is_read ELSE 0 END)          AS total_read,
                    ROUND(AVG(CASE WHEN channel = 'in_app' THEN is_read END) * 100, 1) AS read_rate
                 FROM notifications
                 WHERE is_deleted  = 0
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                 GROUP BY channel
                 ORDER BY total_sent DESC";
        
        return $this->db->fetchAll($sql, [$days]);
    }

    /** @return list<\stdClass> */
    public function getTopEngagedUsers(int $days, int $limit): array
    {
        $sql = "SELECT
                    n.user_id,
                    u.email,
                    u.full_name,
                    COUNT(n.id)                                                     AS total_received,
                    SUM(n.is_read = 1)                                              AS total_read,
                    SUM(n.clicked_at IS NOT NULL)                                   AS total_clicked,
                    ROUND(AVG(n.is_read) * 100, 1)                                  AS read_rate
                 FROM notifications n
                 JOIN users u ON u.id = n.user_id
                 WHERE n.is_deleted  = 0
                   AND n.channel     = 'in_app'
                   AND n.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                   AND u.deleted_at  IS NULL
                 GROUP BY n.user_id
                 HAVING total_received >= 5
                 ORDER BY read_rate DESC, total_clicked DESC
                 LIMIT ?";
        
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $days, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ) ?: [];
    }

    /** @return list<\stdClass> */
    public function getLeastEngagedUsers(int $days, int $limit): array
    {
        $sql = "SELECT
                    n.user_id,
                    u.email,
                    COUNT(n.id)                             AS total_received,
                    SUM(n.is_read = 1)                      AS total_read,
                    ROUND(AVG(n.is_read) * 100, 1)          AS read_rate
                 FROM notifications n
                 JOIN users u ON u.id = n.user_id
                 WHERE n.is_deleted  = 0
                   AND n.channel     = 'in_app'
                   AND n.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                   AND u.deleted_at  IS NULL
                 GROUP BY n.user_id
                 HAVING total_received >= 5
                 ORDER BY read_rate ASC, total_received DESC
                 LIMIT ?";
        
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $days, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ) ?: [];
    }

    /** @return list<\stdClass> */
    public function getDailyAggregationData(string $date): array
    {
        $sql = "SELECT
                    type,
                    channel,
                    COUNT(*)                                AS sent,
                    SUM(is_read = 1)                        AS read_count,
                    SUM(clicked_at IS NOT NULL)             AS click_count,
                    COUNT(DISTINCT user_id)                 AS unique_users,
                    SUM(ad_id IS NOT NULL)                  AS ad_sent,
                    SUM(ad_id IS NOT NULL AND is_read = 1)  AS ad_read,
                    SUM(ad_id IS NOT NULL AND clicked_at IS NOT NULL) AS ad_click
                 FROM notifications
                 /* 🛡️ FIX-T29-17e (دور ۱۲): بازهٔ نیمه‌باز روی خودِ created_at —
                    اعمال تابع تاریخ روی ستون، ایندکس را بی‌اثر می‌کرد
                    (full scan روزانه روی کل جدول). */
                 WHERE created_at >= ?
                   AND created_at <  DATE_ADD(?, INTERVAL 1 DAY)
                   AND is_deleted = 0
                 GROUP BY type, channel";

        return $this->db->fetchAll($sql, [$date, $date]);
    }

    public function updateBatchAnalytics(string $date, \stdClass $row): bool
    {
        $sql = "INSERT INTO notification_analytics
                    (date, type, channel, sent, read_count, click_count, unique_users,
                     ad_sent, ad_read, ad_click, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    sent         = VALUES(sent),
                    read_count   = VALUES(read_count),
                    click_count  = VALUES(click_count),
                    unique_users = VALUES(unique_users),
                    ad_sent      = VALUES(ad_sent),
                    ad_read      = VALUES(ad_read),
                    ad_click     = VALUES(ad_click),
                    updated_at   = NOW()";
        
        return (bool)$this->db->query($sql, [
            $date,
            $row->type,
            $row->channel,
            $row->sent,
            $row->read_count,
            $row->click_count,
            $row->unique_users,
            $row->ad_sent ?? 0,
            $row->ad_read ?? 0,
            $row->ad_click ?? 0,
        ]);
    }

    /**
     * متد اجراکننده‌ی کرون ساعتیِ aggregation ادمین (NotificationService::runBatchAggregation).
     * برای «دیروز» (تاریخِ کامل) تجمیع می‌کند تا داده‌ی روزِ جاری که هنوز ناتمام است،
     * aggregation نشود و آمار دقیق باشد.
     * @return array{sent: int, updated: int}
     */
    public function aggregateDailyAnalytics(): array
    {
        $date = date('Y-m-d', strtotime('-1 day'));
        $rows = $this->getDailyAggregationData($date);

        $updated = 0;
        $sent = 0;
        foreach ($rows as $row) {
            $sent += (int)$row->sent;
            if ($this->updateBatchAnalytics($date, $row)) {
                $updated++;
            }
        }

        return ['sent' => $sent, 'updated' => $updated];
    }

    /** @param array<string, mixed> $params
     *  @return list<\stdClass>
     */
    public function getUsersByFilter(string $sql, array $params): array
    {
        return $this->db->fetchAll($sql, $params);
    }

    public function getTemplateFromDb(string $key): ?\stdClass
    {
        try {
            // 🛡️ FIX-T29-17j (دور ۱۴): is_active — قبلاً override غیرفعال‌شده
            // (is_active=0) هم بی‌چون‌وچرا بر قالب پیش‌فرض غالب می‌شد؛ اکنون
            // فقط ردیفِ فعال برگردانده می‌شود و غیرفعال با لاگ info به
            // قالب پیش‌فرض برمی‌گردد (سند T29-17: «getTemplateFromDb
            // is_active را نمی‌سنجد»).
            $row = $this->db->table('notification_templates')
                ->where('slug', '=', $key)
                ->where('is_active', '=', 1)
                ->first();
            if ($row) {
                return (object)[
                    'title' => $row->title,
                    'message' => $row->body,
                    'variables' => null,
                ];
            }
            return null;
        } catch (\Throwable $e) {
            if (\function_exists('logger')) {
                logger()->warning('notification.templates_table_missing_or_failed', [
                    'key' => $key,
                    'error' => $e->getMessage()
                ]);
            }
            return null;
        }
    }

    public function saveTemplateOverride(string $key, string $title, string $message): bool
    {
        try {
            // 🛡️ FIX-T29-15c (دور ۱۵ — کشف ساگای زنده): وجود ردیف را «بدون گیت
            // is_active» بسنج — getTemplateFromDb پس از 17j فقط ردیف فعال را
            // برمی‌گرداند، پس ردیفِ غیرفعال دیده نمی‌شد → INSERT روی slug یکتا
            // می‌ترکید و UPDATE هم is_active را بازنمی‌نوشت؛ یعنی ویرایش ادمین
            // هیچ‌وقت override غیرفعال‌شده را دوباره فعال نمی‌کرد (یک‌طرفه).
            $row = $this->db->selectOne("SELECT id FROM notification_templates WHERE slug = ?", [$key]);
            if ($row) {
                return (bool)$this->db->table('notification_templates')
                    ->where('slug', '=', $key)
                    ->update([
                        'title'     => $title,
                        'body'      => $message,
                        // 🛡️ FIX-T29-15c: ذخیرهٔ ادمین = فعال‌سازی مجدد
                        'is_active' => 1,
                        'updated_at' => date('Y-m-d H:i:s')
                    ]);
            }

            return (bool)$this->db->table('notification_templates')->insert([
                'slug' => $key,
                'title' => $title,
                'body' => $message,
                'is_active' => 1
            ]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function deleteTemplateOverride(string $key): bool
    {
        try {
            return (bool)$this->db->table('notification_templates')
                ->where('slug', '=', $key)
                ->delete();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return list<\stdClass> */
    public function getActiveUsersIds(): array
    {
        $rows = $this->db->table('users')
            ->select('id')
            ->whereNull('deleted_at')
            ->where('status', '=', 'active')
            ->get();

        return array_column($rows, 'id');
    }

    /** @return iterable<list<int>> */
    public function getActiveUsersIdsInBatches(int $batchSize = 200): iterable
    {
        if ($batchSize <= 0) {
            throw new \InvalidArgumentException('Batch size must be positive');
        }

        // 🛡️ FIX-T29-12c (دور ۱۰ — پیمایش پایدار): OFFSET حذف شد و cursor کلیدی
        // (id > lastId ORDER BY id) نشست؛ سند T29-12: «بدون ORDER BY … ممکن است
        // کاربری جا بیفتد یا تکرار شود» — با OFFSET، هر تغییر وضعیت/درج بین
        // گام‌ها (مثلاً فعال‌شدن یا حذف کاربر) پنجره را جابه‌جا می‌کرد و
        // broadcast یا کاربر را جا می‌انداخت/دوبار می‌فرستاد.
        $lastId = 0;
        while (true) {
            $rows = $this->db->table('users')
                ->select('id')
                ->whereNull('deleted_at')
                ->where('status', '=', 'active')
                ->where('id', '>', $lastId)
                ->orderBy('id', 'ASC')
                ->limit($batchSize)
                ->get();

            if (empty($rows)) {
                break;
            }

            yield array_column($rows, 'id');
            $lastId = (int)end($rows)->id;
            if (count($rows) < $batchSize) {
                break;
            }
        }
    }

    /** @return list<int> */
    public function getAdminUsersIds(): array
    {
        // FIX-R36-W3 (F-A19b-06): فیلتر role='admin' کاربران super_admin را جا
        // می‌انداخت (enum زنده: user/support/admin/super_admin) — برخلاف intent
        // FIX-EV-9 که DisputeListener همان گپ را برای هشدار نزاع بست و کامنتش
        // ادعای هم‌ترازی با همین متد داشت. اکنون هر دو نقش مدیریتی هدف‌اند.
        $rows = $this->db->table('users')
            ->select('id')
            ->whereNull('deleted_at')
            ->whereIn('role', ['admin', 'super_admin'])
            ->get();

        return array_column($rows, 'id');
    }

    /**
     * پردازش سگمنت کاربران به صورت تکه‌تکه (🚀 BUG-04 Fix)
     * برای جلوگیری از Memory OOM در تعداد کاربران بالا (مثلاً ۱۰۰ هزار نفر)
     */
    /** @param array<string, mixed> $filters */
    public function chunkUsersBySegment(string $segment, int $chunkSize, callable $callback, array $filters = []): void
    {
        $sql = "SELECT id FROM users WHERE deleted_at IS NULL";
        $params = [];

        switch ($segment) {
            case 'all':
                $sql .= " AND status = 'active'";
                break;
            case 'kyc_verified':
                $sql .= " AND status = 'active' AND kyc_status = 'verified'";
                break;
            case 'kyc_pending':
                $sql .= " AND status = 'active' AND kyc_status = 'pending'";
                break;
            case 'kyc_none':
                $sql .= " AND status = 'active' AND (kyc_status IS NULL OR kyc_status IN ('', 'none', 'unverified'))";
                break;
            case 'level_silver':
                $sql .= " AND status = 'active' AND level_slug = 'silver'";
                break;
            case 'level_gold':
                $sql .= " AND status = 'active' AND level_slug = 'gold'";
                break;
            case 'level_vip':
                $sql .= " AND status = 'active' AND level_slug = 'vip'";
                break;
            case 'new_users':
                $sql .= " AND status = 'active' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
                break;
            case 'inactive':
                $sql .= " AND status = 'active' AND (last_login IS NULL OR last_login < DATE_SUB(NOW(), INTERVAL 60 DAY))";
                break;
            case 'custom':
                // 🛡️ FIX-R36-W3 (MINOR بازبین R7 — بازسازی): شاخهٔ سفارشی fail-closed شد و
                // به وایت‌لیستِ بستهٔ buildSegmentQuery (SendToSegmentNotificationJob)
                // هم‌تراز گردید. قبلاً: (الف) فیلترها بدون وایت‌لیستِ مقدار اعمال می‌شدند
                // (هر رشته‌ای bind می‌شد و صرفاً «هیچ‌وقت مطابق نمی‌شد»)، (ب) با فراخوانی
                // custom بدون هیچ فیلتر معتبری، کوئری به «همهٔ کاربران حتی غیرفعال»
                // سقوط می‌کرد (fail-open) — در حالی که مسیر جاب ارسال همان حالت را
                // مسدود (blocked) می‌کند؛ دو حل‌کنندهٔ سگمنت با هم ناسازگار بودند.
                // اکنون: کلیدها/مقادیر هم‌تراز مسیر ارسال (role/status/kyc_status/level/
                // registered_after) و نبودِ فیلتر معتبر ⇒ بازگرداندن هیچ ردیفی.
                if (isset($filters['role']) && is_string($filters['role']) && in_array($filters['role'], ['user', 'admin', 'super_admin', 'support'], true)) {
                    $sql .= " AND role = ?";
                    $params[] = $filters['role'];
                }
                if (isset($filters['status']) && is_string($filters['status']) && in_array($filters['status'], ['active', 'inactive', 'suspended', 'locked', 'locked_2fa', 'banned'], true)) {
                    $sql .= " AND status = ?";
                    $params[] = $filters['status'];
                }
                if (isset($filters['kyc_status']) && is_string($filters['kyc_status']) && in_array($filters['kyc_status'], ['unverified', 'pending', 'under_review', 'verified', 'rejected', 'expired'], true)) {
                    $sql .= " AND kyc_status = ?";
                    $params[] = $filters['kyc_status'];
                }
                if (isset($filters['level']) && is_string($filters['level']) && preg_match('/^[a-z_]{1,30}$/', $filters['level']) === 1) {
                    // FIX-R36-W2-F1 (F-A18-01): ستون شبح `level` → ستون واقعی level_slug
                    $sql .= " AND level_slug = ?";
                    $params[] = $filters['level'];
                }
                if (isset($filters['registered_after']) && is_string($filters['registered_after']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $filters['registered_after']) === 1) {
                    $sql .= " AND created_at >= ?";
                    $params[] = $filters['registered_after'];
                }
                if (empty($params)) {
                    // بدون فیلتر معتبر ⇒ fail-closed (هم‌تراز buildSegmentQuery: return null)
                    // — سازنده هرگز ناخواسته blast/فهرست «همهٔ کاربران» نمی‌گیرد.
                    return;
                }
                break;
            default:
                $sql .= " AND status = 'active'";
        }

        // 🛡️ FIX-T29-12c (دور ۱۰ — پیمایش پایدار): همان cursor کلیدیِ
        // getActiveUsersIdsInBatches — «AND id > lastId ORDER BY id ASC LIMIT ?».
        // سند T29-12: OFFSET بین گام‌ها با تغییر/درج کاربر پنجره را جابه‌جا
        // می‌کرد (جاافتادن/تکرار گیرنده در broadcast سگمنتی).
        $lastId = 0;
        while (true) {
            $chunkSql    = $sql . " AND id > ? ORDER BY id ASC LIMIT ?";
            $chunkParams = array_merge($params, [$lastId, $chunkSize]);

            $rows = $this->db->fetchAll($chunkSql, $chunkParams);

            if (empty($rows)) {
                break;
            }

            $callback(array_column($rows, 'id'));

            $lastId = (int)end($rows)->id;
            if (count($rows) < $chunkSize) {
                break;
            }
        }
    }
}
