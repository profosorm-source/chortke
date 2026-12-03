<?php

namespace App\Jobs\Notification;

use App\Contracts\JobInterface;
use App\Models\Notification;
use App\Services\Notification\NotificationPolicyService;
use App\Contracts\LoggerInterface;
use App\Services\Notification\NotificationTracker;
use Core\Queue;
use App\Contracts\OutboxServiceInterface;

class SendToAdminsNotificationJob implements JobInterface
{
    public function __construct(
        private Notification $model,
        private NotificationPolicyService $policyService,
        private LoggerInterface $logger,
        private NotificationTracker $tracker,
        private Queue $queue,
        private OutboxServiceInterface $outbox,
        private \Core\Cache $cache
    ) {}

    /** @param array<string, mixed> $data */
    /** @param array<string, mixed> $data */
public function handle(string $type, string $title, string $message, ?array $data = null, string $priority = 'normal'): int
    {

        $type = trim(str_value($type));
        $type = str_value(preg_replace('/[^A-Za-z0-9_]/', '', $type));
        if ($type === '') {
            $type = 'system';
        }

        $title = mb_substr(trim(strip_tags(str_value($title))), 0, 255);
        $message = mb_substr(trim(strip_tags(str_value($message))), 0, 1200);

        $adminIds = $this->model->getAdminUsersIds();
        if (empty($adminIds)) {
            return 0;
        }

        // 1. Prefetch preferences for all admins in a single database request
        $this->policyService->prefetchPreferences($adminIds);

        $actionUrl = $data['action_url'] ?? null;
        $actionText = $data['action_text'] ?? null;

        // Sanitize values
        $title = $this->sanitizeNotificationText($title);
        $message = $this->sanitizeNotificationText($message);
        $actionUrl = $this->sanitizeUrl($actionUrl === null ? null : str_value($actionUrl));
        $actionText = $this->sanitizeNotificationText($actionText === null ? null : str_value($actionText));
        $groupKey = $this->sanitizeNotificationText($type);

        // 🛡️ FIX-R18-M10: entry dedupe gate (SETNX) — دوبار dispatch اعلان ادمین‌ها
        // = اعلان مضاعف + فن‌فروشی FCM دوبرابر. Cache::add فقط برای نخستین فراخوان true است.
        //
        // 🛡️ FIX-T29-25 (راند ۲ اصلاح بخش ۲۹): سبد زمانی «ساعت» وارد کلید شد
        // (buildClaimKey). کلیدِ فقط-محتوایی یعنی هشدار متن-ثابت
        // (HandleRateLimitExceeded، AlertAdminOnCriticalFeatureChange و امثال آن)
        // فقط «یک‌بار در کل عمر سیستم» ثبت می‌شد: claim کش بعد از ۶۰۰ ثانیه
        // می‌میرد ولی کلید idempotency_key در DB همیشگی است و INSERT دوباره را با
        // ON DUPLICATE KEY UPDATE بی‌اثر می‌کرد؛ درحالی‌که خروجی جاب همان را
        // «ارسال‌شده» گزارش می‌داد. با سبد ساعت: درون ساعت dedupe (ضد طوفان)،
        // بعد از ساعت ثبت تازه. همین سبد در event_id پیلود FCM هم جاری است تا
        // پنجرهٔ dedupe کانال پوش با in-app هم‌خوان بماند.
        $claimKey = $this->buildClaimKey($type, $title, $message, $data, $priority);
        try {
            $claimed = $this->cache->add($claimKey, 1, 600);
        } catch (\Throwable $cacheEx) {
            // Cache در دسترس نیست → fail-open (رفتار پیش از فیکس) + لاگ.
            $this->logger->warning('notif.bulk_claim_cache_failed', ['error' => $cacheEx->getMessage()]);
            $claimed = true;
        }
        if (!$claimed) {
            $this->logger->warning('notif.bulk_dedupe_skip', ['job' => static::class, 'claim_key' => $claimKey]);
            return 0;
        }

        // FIX-R18-M10: event_id در خودِ payload اعلان — هم JSON اعلان in-app و هم
        // پیلود FCM → NotificationDispatcher claim-dedupe (notif_sent:{channel}:{event_id}:{user}) فعال می‌شود.
        $data = array_merge(is_array($data) ? $data : [], ['event_id' => $claimKey]);

        $inAppRecords = [];
        $pushAdminIds = [];
        $allowedAdminIds = [];

        foreach ($adminIds as $adminId) {
            $adminId = (int)$adminId;

            // Rate Limit Check
            // 🛡️ FIX-EV-6 (بازبینی مجدد ایونت‌ها): rate-limit 60ثانیه‌ای DB-based صرفاً drop می‌کرد؛
            // در طوفان تقلب چندکاربره، همهٔ هشدارهای high جز یکی در دقیقه ساکتاً از دست می‌رفت.
            // priority=high معاف شد (دقیقاً کلاسی که نباید گم شود)؛ بقیه محدود می‌مانند.
            if ($priority !== 'high' && !$this->checkRateLimit($adminId)) {
                $this->logger->info('notif.admin_rate_limited', ['user_id' => $adminId, 'type' => $type]);
                continue;
            }

            $allowedAdminIds[] = $adminId;

            // In-app check
            if ($this->policyService->canSendInApp($adminId, $type)) {
                $scheduledAt = $this->policyService->resolveScheduledTime($adminId, $priority, null, $type);
                
                $inAppRecords[] = [
                    'user_id' => $adminId,
                    'scheduled_at' => $scheduledAt,
                ];
            }

            // Push check
            if ($this->policyService->canSendPush($adminId, $type)) {
                $pushAdminIds[] = $adminId;
            }
        }

        $insertedCount = 0;

        // 2. Perform BULK INSERT for all allowed in-app notifications
        if (!empty($inAppRecords)) {
            try {
                $now = date('Y-m-d H:i:s');
                $placeholders = [];
                $params = [];
                $dataJson = $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;
                $rawIdempotencyKey = is_array($data) ? ($data['event_id'] ?? null) : null;
                $idempotencyKey = is_string($rawIdempotencyKey) || is_int($rawIdempotencyKey)
                    ? mb_substr(trim((string)$rawIdempotencyKey), 0, 128)
                    : null;

                foreach ($inAppRecords as $record) {
                    // 🛡️ FIX-T29-12a (دور ۱۰): group_key به INSERT برگشت — ستون با
                    // مایگریشن 2026_11_26_0001 واقعی شد (FIX-X219 منسوخ).
                    $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?' . ($idempotencyKey !== null ? ', ?' : '') . ')';
                    $params[] = $record['user_id'];
                    $params[] = $type;
                    $params[] = $title;
                    $params[] = $message;
                    $params[] = $dataJson;
                    $params[] = $actionUrl;
                    $params[] = $actionText;
                    $params[] = $priority;
                    $params[] = null; // expires_at
                    $params[] = $now; // created_at
                    $params[] = $record['scheduled_at'];
                    $params[] = Notification::CHANNEL_IN_APP;
                    $params[] = $groupKey; // group_key (FIX-T29-12a) — هم‌تراز ترتیب ستون‌ها
                    if ($idempotencyKey !== null) {
                        // 🛡️ FIX-T29-15e (دور ۱۶ — بازبینی عمیق): ترتیب bind جابه‌جا بود —
                        // ستون‌ها «..., channel, group_key, idempotency_key» ولی پارامترها
                        // «channel, idempotencyKey, groupKey» نوشته می‌شدند ⇒ idempotency_key
                        // مقدارِ type می‌گرفت و group_key مقدارِ کلید claim. نتیجه: ایندکس
                        // یکتای (idempotency_key, user_id, channel) روی «type» برخورد می‌کرد و
                        // هشدارِ «متفاوتِ» دومِ همان نوع برای همان ادمین با ON DUPLICATE
                        // silently drop می‌شد (از دست رفتن هشدار امنیتی!) — اکنون هم‌تراز
                        // BlastBatchSupport::bulkInsert: group_key اول، idempotency_key آخر.
                        $params[] = $idempotencyKey;
                    }
                }

                $sql = "INSERT INTO notifications 
                        (user_id, type, title, message, data, action_url, action_text, priority, is_read, is_archived, expires_at, created_at, scheduled_at, channel, group_key" . ($idempotencyKey !== null ? ', idempotency_key' : '') . ")
                        VALUES " . implode(', ', $placeholders);

                if ($idempotencyKey !== null) {
                    $sql .= ' ON DUPLICATE KEY UPDATE id = id';
                }

                // 🛡️ FIX-T29-25: شمارش صادق — rowCountِ خودِ INSERT، نه count()
                // ردیف‌های «تلاش‌شده». با ON DUPLICATE KEY UPDATE id = id، تکراری
                // بدون تغییر می‌ماند (affected = 0) و فقط درجِ واقعی ۱ می‌شمارد؛
                // درنتیجه خروجی جاب = تعداد ردیف واقعاً ثبت‌شده و «ارسال‌شدهٔ
                // گزارش‌شده ولی ثبت‌نشده» (اثر T29-25) از بین می‌رود.
                $stmt = $this->model->getDb()->query($sql, $params);
                $insertedCount = max(0, (int)$stmt->rowCount());
            } catch (\Throwable $e) {
                $this->logger->error('notif.admins_bulk_insert_failed', ['error' => $e->getMessage()]);
                throw $e;
            }
        }

        // 3. Perform BULK CACHE INVALIDATION
        if (!empty($allowedAdminIds)) {
            try {
                $this->tracker->invalidateUnreadCacheBulk($allowedAdminIds);
            } catch (\Throwable $e) {
                $this->logger->error('notif.admins_bulk_cache_invalidation_failed', ['error' => $e->getMessage()]);
                throw $e;
            }
        }

        // 4. Perform BULK FCM PUSH DISPATCH
        if (!empty($pushAdminIds)) {
            try {
                $fcmPayload = [
                    'channel' => 'fcm',
                    'user_ids' => $pushAdminIds,
                    'title' => $title,
                    'message' => $message,
                    'data' => $data,
                    'action_url' => $actionUrl,
                ];

                // Outbox-First
                try {
                    // 🛡️ FIX-OUTBOX-JOB-CONTRACT (P0 — pre-existing): دادهٔ جاب باید زیر کلید
                    // «data» باشد (قرارداد شاخهٔ job در OutboxPublisher)؛ زیر «notification»
                    // بود → send() بدون آرگومان → TypeError → DLQ و پوش ادمین‌ها هرگز ارسال نمی‌شد.
                    $this->outbox->record('notification', 0, 'notification.admins_fcm', [
                        'job' => \App\Jobs\ProcessNotificationJob::class,
                        'data' => $fcmPayload,
                    ]);
                } catch (\Throwable $outboxErr) {
                    // Fallback: queue مستقیم
                    $this->queue->pushUnique(
                        \App\Jobs\ProcessNotificationJob::class,
                        $fcmPayload,
                        'notif:admins_fcm:' . md5($title . implode(',', $pushAdminIds)),
                        null, 0, 86400
                    );
                }
            } catch (\Throwable $e) {
                $this->logger->error('notif.admins_bulk_push_failed', ['error' => $e->getMessage()]);
                throw $e;
            }
        }

        return $insertedCount;
    
    }

    /**
     * 🛡️ FIX-T29-25 — کلید claim/یدمپوتنسی اعلان ادمین‌ها با سبد زمانی «ساعت».
     * جداسازی در متد برای تست‌پذیری: همان محتوا در دو ساعتِ مختلف = دو کلید
     * متفاوت (ثبت تازه)؛ درون یک ساعت = کلید واحد (ضد طوفان). $timeBucket
     * اختیاری است تا تست بتواند سبد را صریح بدهد.
     * @param array<string, mixed>|null $data
     */
    private function buildClaimKey(string $type, string $title, string $message, ?array $data, string $priority, ?string $timeBucket = null): string
    {
        return 'bulk_notif_' . hash('sha256', static::class . '|' . md5((string)json_encode([
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $data,
            'priority' => $priority,
            'time_bucket' => $timeBucket ?? date('YmdH'),
        ], JSON_UNESCAPED_UNICODE)));
    }

    /**
     * Sanitize notification text: strip tags, trim, limit length.
     * FIX-R36-W3 (F-A18-08): ترتیب قبلی strip_tags → html_entity_decode بود؛
     * ورودی دوبار-انکودشده (&amp;lt;img src=x onerror=…&amp;gt;) از strip_tags
     * سالم می‌گذشت و در decode به تگ زندهٔ <img …> تبدیل می‌شد (دفاع در عمق؛
     * نماها escape می‌کنند). ترتیب درست: decode → strip → trim → truncate.
     */
    private function sanitizeNotificationText(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags($text);
        $text = trim((string)$text);
        return mb_substr($text, 0, 1000);
    }

    /**
     * Sanitize URL: validate and ensure http/https scheme.
     */
    private function sanitizeUrl(?string $url): ?string
    {
        // FIX-T29-11d (دور ۹): قرارداد واحد NotificationUrlSanitizer — چهار
        // پیاده‌سازی ناهماهنگ (مسیر نسبی در SendNotificationJob مجاز، در broadcastها null)
        // به یک سرویس مهاجرت کردند؛ allowlist دامنه هم اینجا اعمال می‌شود.
        return \App\Services\Notification\NotificationUrlSanitizer::sanitize($url);
    }

    /**
     * Rate-limit admin notifications to prevent alert storms.
     * Uses model's cache for storing last-sent timestamps.
     */
    private function checkRateLimit(int $adminId): bool
    {
        try {
            $cacheKey = 'notif_admin_rate:' . $adminId;
            $db = $this->model->getDb();
            
            // Check last notification time from a lightweight approach
            // Allow at most 1 notification every 60 seconds per admin
            $lastSent = $db->fetchColumn(
                "SELECT MAX(created_at) FROM notifications 
                 WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)",
                [$adminId]
            );
            
            return $lastSent === false || $lastSent === null;
        } catch (\Throwable $e) {
            // Fail-open: if we can't check rate limit, allow the notification
            $this->logger->warning('notif.admin_rate_limit_check_failed', [
                'admin_id' => $adminId,
                'error'    => $e->getMessage(),
            ]);
            return true;
        }
    }
}
