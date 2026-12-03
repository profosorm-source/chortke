<?php

declare(strict_types=1);

namespace App\Jobs\Notification;

use App\Services\Notification\NotificationPolicyService;
use App\Contracts\LoggerInterface;
use App\Services\Notification\NotificationTracker;
use Core\Queue;
use App\Contracts\OutboxServiceInterface;
use Core\Cache;
use Core\Database;
use App\Jobs\Notification\Support\BlastBatchSupport;

/**
 * SendToAllNotificationJob
 *
 * ارسال اعلان همگانی به تمام کاربران فعال.
 * از همان الگوی bulk-insert + cache-invalidation + push مشابه SendToAdminsNotificationJob استفاده می‌کند.
 *
 * FIX-A6-F4 (Audit Task 6-a): blast اکنون «بچ‌های مستقل با cursor پایدار» است.
 * قبلاً فقط یک claim ده‌دقیقه‌ای کش (FIX-R18-M10) پیش از حلقه گرفته می‌شد و
 * پیشرفت هیچ‌جا durable نبود؛ شکست نیمهٔ راه → retry → claim موجود →
 * dedup فوری → کاربرانِ باقی‌مانده هرگز پردازش نمی‌شدند. اکنون پیشرفت در جدول
 * notification_blast_progress (مایگریشن 2026_09_25_0003) ذخیره می‌شود:
 *   * retry → از last_user_id ادامه می‌یابد (نه از صفر، نه dedup)
 *   * اتمام موفق → status='completed' → اجرای دوبارهٔ همان payload = dedup پایدار
 *   * شکست → claim کش آزاد + status='failed' → retry فوری از cursor
 * درج هر batch هم با کلید idempotency خودِ blast اتمیک است (FIX-A6-F3) تا
 * تکرارِ یک batch به‌خاطر شکست بعد از INSERT و قبل از آپدیت cursor، ردیف
 * مضاعف نسازد.
 *
 * 🛡️ FIX-T29-19a (دور ۱۲): منطق batch (progress + processBatch + bulkInsert +
 * dispatchPush + sanitizeها — ۱۱ متد) به موتور مشترک BlastBatchSupport extract
 * شد؛ این جاب فقط handle (claim/blastKey/کوئری کاربران) را نگه می‌دارد و بقیه
 * را با scope='all' delegate می‌کند — تکرارِ حرف‌به‌حرفِ ~۳۰۰ خطی با
 * SendToSegmentNotificationJob حذف شد.
 */
class SendToAllNotificationJob
{
    private Database $db;
    private LoggerInterface $logger;
    private Cache $cache;
    private BlastBatchSupport $blast;

    private const BATCH_SIZE = 500;

    public function __construct(
        Database $db,
        NotificationPolicyService $policyService,
        LoggerInterface $logger,
        NotificationTracker $tracker,
        Queue $queue,
        OutboxServiceInterface $outbox,
        Cache $cache
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->cache = $cache;
        // FIX-T29-19a: موتور مشترک — قرارداد امضای سازنده برای DI بی‌تغییر ماند.
        $this->blast = new BlastBatchSupport(
            $db, $policyService, $logger, $tracker, $queue, $outbox, $cache,
            'all', static::class
        );
    }

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
/** @param array<string, mixed> $data */
/**
 * @param array<string, mixed>|null $data
 * @return array<string, mixed>
 */
public function handle(
        string  $title,
        string  $message,
        string  $type       = 'system',
        ?string $actionUrl  = null,
        ?string $actionText = null,
        string  $priority   = 'normal',
        ?array  $data       = null,
        ?string $scheduledAt = null
    ): array {
        $type    = $this->blast->sanitizeType($type);
        $title   = mb_substr(trim(strip_tags($title)), 0, 255);
        $message = mb_substr(trim(strip_tags($message)), 0, 1200);
        // 🛡️ FIX-S17-7: action_url مشابه SendToAdminsNotificationJob ضدعفونی می‌شود —
        // قبلاً بدون sanitizeUrl درج می‌شد (مثلاً javascript: در اعلان in-app).
        $actionUrl = $this->blast->sanitizeUrl($actionUrl);

        // 🛡️ FIX-R18-M10: entry dedupe gate — این جاب‌ها sync و بدون idempotency اجرا
        // می‌شدند؛ دوبار کلیک ادمین = اعلان همگانی مضاعف + فن‌فروشی FCM دوبرابر.
        // Cache::add دلالت SETNX دارد: فقط نخستین فراخوان true برمی‌گردد.
        // FIX-A6-F4: این claim فقط «قفل اجرای هم‌زمان» است (نه سابقهٔ اتمام)؛
        // منبع حقیقتِ اتمام/cursor ردیف پایدار notification_blast_progress است.
        //
        // 🛡️ FIX-T29-05 (راند ۳ اصلاح بخش ۲۹): «سبد ساعت» در کلید claim و blast —
        // همان الگوی buildClaimKey دور ۲ (SendToAdminsNotificationJob). کلیدِ
        // فقط-محتوایی + ردیف completedِ بدون-TTL یعنی ارسال مجدد همان متن
        // (مثلاً «تعمیرات امشب» در هفتهٔ بعد) برای همیشه deduped=true و بی‌اثر
        // می‌ماند — اطلاع‌رسانی عمومی ناقص و غیرقابل‌تکرار (حکم سند: بالا).
        // با سبد ساعت، سه قرارداد حفظ می‌شود: ① دوبار-کلیک/دوبار-dispatch درون
        // ساعت ⇒ همان claimKey ⇒ claim ۶۰۰ثانیه‌ای و progress یکسان (R18-M10)؛
        // ② retry نیمه‌کاره درون ساعت ⇒ همان blastKey ⇒ resume از cursor (A6-F4)؛
        // ③ ساعتِ بعد ⇒ کلید تازه ⇒ ارسال مجدد همان محتوا ممکن می‌شود (هدف T29-05).
        $claimKey = 'bulk_notif_' . hash('sha256', static::class . '|' . md5((string)json_encode([
            'title' => $title, 'message' => $message, 'type' => $type,
            'action_url' => $actionUrl, 'action_text' => $actionText,
            'priority' => $priority, 'data' => $data, 'scheduled_at' => $scheduledAt,
            'time_bucket' => date('YmdH'),
        ], JSON_UNESCAPED_UNICODE)));
        $blastKey = substr($claimKey, strlen('bulk_notif_'));

        // FIX-A6-F4: وضعیت پایدار blast — completed ⇒ dedup (اتمام‌شده)؛
        // running/failed ⇒ resume از cursor.
        $progress = $this->blast->loadBlastProgress($blastKey);
        if ($progress !== null && (string)$progress->status === 'completed') {
            $this->logger->info('notif.bulk_already_completed', [
                'job' => static::class, 'blast_key' => $blastKey,
                'total_sent' => (int)$progress->total_sent,
            ]);
            return [
                'sent' => 0, 'batches' => 0, 'deduped' => true,
                'total_sent' => (int)$progress->total_sent,
            ];
        }

        try {
            $claimed = $this->cache->add($claimKey, 1, 600);
        } catch (\Throwable $cacheEx) {
            // Cache در دسترس نیست → fail-open (رفتار پیش از فیکس) + لاگ.
            $this->logger->warning('notif.bulk_claim_cache_failed', ['error' => $cacheEx->getMessage()]);
            $claimed = true;
        }
        if (!$claimed) {
            $this->logger->warning('notif.bulk_dedupe_skip', ['job' => static::class, 'claim_key' => $claimKey]);
            return ['sent' => 0, 'batches' => 0, 'deduped' => true];
        }

        // FIX-R18-M10: event_id در خودِ payload اعلان — هم JSON اعلان in-app و هم
        // پیلود FCM → NotificationDispatcher claim-dedupe (notif_sent:{channel}:{event_id}:{user}) فعال می‌شود.
        $data = array_merge(is_array($data) ? $data : [], ['event_id' => $claimKey]);

        $resumed = $progress !== null;
        $lastId  = $resumed ? max(0, (int)$progress->last_user_id) : 0;
        $totalSent  = $resumed ? max(0, (int)$progress->total_sent) : 0;
        $batchCount = $resumed ? max(0, (int)$progress->batches_done) : 0;

        if ($resumed) {
            $this->logger->warning('notif.bulk_resume_from_cursor', [
                'job' => static::class, 'blast_key' => $blastKey,
                'resume_from_user_id' => $lastId,
                'batches_done_before' => $batchCount,
                'total_sent_before' => $totalSent,
            ]);
            $this->blast->markBlastStatus($blastKey, 'running');
        } else {
            $this->blast->initBlastProgress($blastKey);
        }

        try {
            // FIX-R36-W3 (F-A18-04): صفحه‌بندی cursor-based (id > lastId) به‌جای
            // LIMIT/OFFSET — درج/حذف کاربر حین اجرای blast دیگر باعث پرش یا تکرار
            // کاربر نمی‌شود (الگوی KycTimeoutJob).
            // FIX-A6-F4: cursor پس از هر batch به‌صورت پایدار ثبت می‌شود.
            while (true) {
                $userIds = $this->db->fetchAll(
                    "SELECT id FROM users WHERE deleted_at IS NULL AND id > ? ORDER BY id ASC LIMIT ?",
                    [$lastId, self::BATCH_SIZE]
                );
                if (empty($userIds)) break;

                $ids = array_map(fn($row) => (int) (is_object($row) ? $row->id : $row['id']), $userIds);
                $sentInBatch = $this->blast->processBatch($ids, $type, $title, $message, $data, $actionUrl, $actionText, $priority, $scheduledAt);
                $lastId = max($ids);
                $batchCount++;
                $totalSent += $sentInBatch;
                $this->blast->advanceBlastProgress($blastKey, $lastId, $sentInBatch);
            }

            $this->blast->completeBlastProgress($blastKey, $lastId, $batchCount, $totalSent);
        } catch (\Throwable $e) {
            // FIX-A6-F4: شکست → claim کش آزاد می‌شود تا retry (فوری یا بعد از backoff)
            // دوباره dedup نشود؛ cursor پایدار سر جای خودش مانده و ادامه از آنجا می‌رود.
            try { $this->cache->forget($claimKey); } catch (\Throwable $ignore) {}
            $this->blast->markBlastStatus($blastKey, 'failed');
            throw $e;
        }

        return [
            'sent' => $totalSent - ($resumed ? max(0, (int)$progress->total_sent) : 0),
            'batches' => $batchCount,
            'total_sent' => $totalSent,
            'resumed' => $resumed,
        ];
    }

    // 🛡️ FIX-S17-7 (پین رفلکشن تست S17JobsCommandsHardening): پیاده‌سازی به
    // موتور مشترک رفت (FIX-T29-19a دور ۱۲) — این delegate نازک قرارداد امنیتی
    // «sanitizeUrl روی خودِ job» را برای مصرف‌کنندهٔ رفلکسی حفظ می‌کند.
    private function sanitizeUrl(?string $url): ?string
    {
        return $this->blast->sanitizeUrl($url);
    }
}
