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
 * SendToSegmentNotificationJob
 *
 * ارسال اعلان به بخش خاصی از کاربران (VIP، کاربران جدید، و...)
 * از همان الگوی bulk-insert + cache-invalidation + push مشابه SendToAdminsNotificationJob استفاده می‌کند.
 *
 * FIX-A6-F4 (Audit Task 6-a): blast اکنون «بچ‌های مستقل با cursor پایدار» است
 * (قرارداد همان SendToAllNotificationJob): پیشرفت در جدول
 * notification_blast_progress (مایگریشن 2026_09_25_0003) ذخیره می‌شود؛ retry
 * از last_user_id ادامه می‌یابد و فقط blastِ «completed» dedup می‌شود —
 * قبلاً claim ده‌دقیقه‌ای کش باعث می‌شد blastِ نیمه‌کاره در retry دوباره
 * dedup شود و کاربرانِ باقی‌مانده هرگز پردازش نشوند.
 *
 * 🛡️ FIX-T29-19a (دور ۱۲): منطق batch (progress + processBatch + bulkInsert +
 * dispatchPush + sanitizeها) به موتور مشترک BlastBatchSupport با scope='segment'
 * منتقل شد؛ این جاب handle (claim/blastQuery/سگمنت) و buildSegmentQuery را
 * نگه می‌دارد — تکرارِ ~۳۰۰ خطی حذف شد.
 */
class SendToSegmentNotificationJob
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
            'segment', static::class
        );
    }

        /** @param array<string, mixed> $data */
    /** @param array<string, mixed> $filters */
    /** @return array<string, mixed> */
/** @param array<string, mixed> $data */
/** @param array<string, mixed> $filters */
/**
 * @param array<string, mixed>|null $data
 * @param array<string, mixed> $filters
 * @return array<string, mixed>
 */
public function handle(
        string  $segment,
        string  $title,
        string  $message,
        string  $type        = 'system',
        ?string $actionUrl   = null,
        ?string $actionText  = null,
        string  $priority    = 'normal',
        ?array  $data        = null,
        ?string $scheduledAt = null,
        array   $filters     = []
    ): array {
        $type    = $this->blast->sanitizeType($type);
        $title   = mb_substr(trim(strip_tags($title)), 0, 255);
        $message = mb_substr(trim(strip_tags($message)), 0, 1200);
        // 🛡️ FIX-S17-7: action_url مشابه SendToAdminsNotificationJob ضدعفونی می‌شود —
        // قبلاً بدون sanitizeUrl درج می‌شد (مثلاً javascript: در اعلان in-app).
        $actionUrl = $this->blast->sanitizeUrl($actionUrl);

        // 🛡️ FIX-R18-M10: entry dedupe gate (SETNX) — همان قرارداد SendToAll؛
        // دوبار dispatch/کلیک نباید اعلان سگمنت مضاعف بسازد.
        // FIX-A6-F4: این claim فقط «قفل اجرای هم‌زمان» است؛ منبع حقیقتِ اتمام/
        // cursor ردیف پایدار notification_blast_progress است.
        //
        // 🛡️ FIX-T29-05 (راند ۳ اصلاح بخش ۲۹): «سبد ساعت» در کلید claim و blast —
        // قرینهٔ SendToAll و همان الگوی buildClaimKey دور ۲. کلیدِ فقط-محتوایی +
        // completed بدون-TTL یعنی ارسال مجدد همان متن سگمنت برای همیشه deduped
        // می‌ماند. با سبد ساعت: درون ساعت دوبار-dispatch ⇒ همان claimKey ⇒ claim
        // ۶۰۰ثانیه‌ای (R18-M10) و retry نیمه‌کاره ⇒ همان blastKey ⇒ resume از
        // cursor (A6-F4)؛ ساعتِ بعد ⇒ کلید تازه ⇒ ارسال مجدد ممکن (هدف T29-05).
        $claimKey = 'bulk_notif_' . hash('sha256', static::class . '|' . md5((string)json_encode([
            'segment' => $segment, 'title' => $title, 'message' => $message, 'type' => $type,
            'action_url' => $actionUrl, 'action_text' => $actionText,
            'priority' => $priority, 'data' => $data, 'scheduled_at' => $scheduledAt,
            'filters' => $filters,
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
                'segment' => $segment, 'total_sent' => (int)$progress->total_sent,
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
            return ['sent' => 0, 'batches' => 0, 'segment' => $segment, 'deduped' => true];
        }

        // FIX-R18-M10: event_id در خودِ payload اعلان — هم JSON اعلان in-app و هم
        // پیلود FCM → NotificationDispatcher claim-dedupe فعال می‌شود.
        $data = array_merge(is_array($data) ? $data : [], ['event_id' => $claimKey]);

        // 🛡️ FIX-S17-6: کوئری و bind مرتب هم‌تراز — قبلاً فیلترهای سفارشی به ترتیب
        // SQL ساخته ولی به ترتیب array_values($filters) بسته می‌شدند (mis-binding)
        // و سگمنت ناشناخته به کوئری «همهٔ کاربران» سقوط می‌کرد (fail-open).
        $segmentQuery = $this->buildSegmentQuery($segment, $filters);
        if ($segmentQuery === null) {
            $this->logger->warning('notification.segment_unknown', ['segment' => mb_substr($segment, 0, 50)]);
            return ['sent' => 0, 'batches' => 0, 'segment' => $segment, 'blocked' => true];
        }
        [$segmentSql, $segmentBindings] = $segmentQuery;

        $resumed = $progress !== null;
        $lastId  = $resumed ? max(0, (int)$progress->last_user_id) : 0;
        $totalSent  = $resumed ? max(0, (int)$progress->total_sent) : 0;
        $batchCount = $resumed ? max(0, (int)$progress->batches_done) : 0;

        if ($resumed) {
            $this->logger->warning('notif.bulk_resume_from_cursor', [
                'job' => static::class, 'blast_key' => $blastKey,
                'segment' => mb_substr($segment, 0, 50),
                'resume_from_user_id' => $lastId,
                'batches_done_before' => $batchCount,
                'total_sent_before' => $totalSent,
            ]);
            $this->blast->markBlastStatus($blastKey, 'running');
        } else {
            $this->blast->initBlastProgress($blastKey);
        }

        try {
            // FIX-R36-W3 (F-A18-04): cursor-based (id > lastId) به‌جای LIMIT/OFFSET —
            // درج/حذف کاربر حین blast دیگر پرش/تکرار نمی‌سازد. همهٔ شاخه‌های
            // buildSegmentQuery از base یکسان «SELECT id FROM users WHERE deleted_at
            // IS NULL» + AND می‌سازند پس افزودن «AND id > ?» بی‌خطر است.
            // FIX-A6-F4: cursor پس از هر batch به‌صورت پایدار ثبت می‌شود.
            while (true) {
                $userIds = $this->db->fetchAll(
                    $segmentSql . " AND id > ? ORDER BY id ASC LIMIT ?",
                    array_merge($segmentBindings, [$lastId, self::BATCH_SIZE])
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
            // FIX-A6-F4: شکست → claim کش آزاد می‌شود تا retry دوباره dedup نشود؛
            // cursor پایدار سر جای خودش مانده و ادامه از آنجا می‌رود.
            try { $this->cache->forget($claimKey); } catch (\Throwable $ignore) {}
            $this->blast->markBlastStatus($blastKey, 'failed');
            throw $e;
        }

        return [
            'sent' => $totalSent - ($resumed ? max(0, (int)$progress->total_sent) : 0),
            'batches' => $batchCount,
            'segment' => $segment,
            'total_sent' => $totalSent,
            'resumed' => $resumed,
        ];
    }

    /**
     * 🛡️ FIX-S17-6: بازگشت [sql, bindings] با bind هم‌ترازِ ترتیب ساخت SQL.
     * سگمنت ناشناخته یا سگمنت سفارشی بدون هیچ فیلتر معتبری ⇒ null (fail-closed،
     * به‌جای سقوط به «همهٔ کاربران»).
     *
     * 🛡️ FIX-R36-W2-F1 (F-A18-01): قرارداد سگمنت با اسکیمای واقعی users هم‌تراز شد —
     *  - ستون شبح last_login_at → ستون واقعی last_login (۴۲S22 → ۵۰۰ در مسیر ادمین).
     *  - فیلتر شبح level_id/level → ستون واقعی level_slug (سطح از جدول user_levels
     *    با slugهای bronze/silver/gold/vip/platinum/diamond می‌آید؛ role='vip' وجود ندارد —
     *    enum نقش فقط user/admin/super_admin/support است).
     *  - کلیدهای دراپ‌داون ادمین (GetAvailableSegments) حالا واقعاً پشتیبانی می‌شوند:
     *    kyc_verified/kyc_pending/kyc_none/level_silver/level_gold/level_vip.
     *  - وایت‌لیست سفارشی هم‌تراز فرم ادمین: status/kyc_status/level/role/registered_after
     *    (مقادیر با enumهای واقعی ستون‌ها وایت‌لیست می‌شوند؛ کلید ناشناخته = fail-closed).
     * @param array<string, mixed> $filters
     * @return array{0:string,1:list<mixed>}|null
     */
    private function buildSegmentQuery(string $segment, array $filters): ?array
    {
        $base = "SELECT id FROM users WHERE deleted_at IS NULL";
        // سطحِ خریداری‌شده منقضی‌شده دیگر «سطح فعلی» نیست (سطح auto بدون انقضا).
        $activeLevel = " AND (level_type = 'auto' OR level_expires_at IS NULL OR level_expires_at > NOW())";

        switch ($segment) {
            case 'all':
                return [$base, []];
            case 'vip':
            case 'level_vip':
                return [$base . $activeLevel . " AND level_slug = 'vip'", []];
            case 'verified':
            case 'kyc_verified':
                return [$base . " AND kyc_status = 'verified'", []];
            case 'kyc_pending':
                return [$base . " AND kyc_status = 'pending'", []];
            case 'kyc_none':
                return [$base . " AND (kyc_status IS NULL OR kyc_status IN ('', 'none', 'unverified'))", []];
            case 'new_users':
                // هم‌تراز برچسب دراپ‌داون ادمین: «کاربران جدید (۳۰ روز اخیر)»
                return [$base . " AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", []];
            case 'active':
                return [$base . " AND last_login >= DATE_SUB(NOW(), INTERVAL 30 DAY)", []];
            case 'inactive':
                // هم‌تراز برچسب دراپ‌داون ادمین: «کاربران غیرفعال (۶۰+ روز)»
                return [$base . " AND (last_login IS NULL OR last_login < DATE_SUB(NOW(), INTERVAL 60 DAY))", []];
            case 'level_silver':
                return [$base . $activeLevel . " AND level_slug = 'silver'", []];
            case 'level_gold':
                return [$base . $activeLevel . " AND level_slug = 'gold'", []];
            case 'admins':
                return [$base . " AND role IN ('admin', 'super_admin')", []];
        }

        // سگمنت سفارشی — فقط کلیدهای وایت‌لیست؛ bindings دقیقاً هم‌تراز با ساخت SQL
        $extra = '';
        $bindings = [];
        if (isset($filters['role']) && is_string($filters['role']) && in_array($filters['role'], ['user', 'admin', 'super_admin', 'support'], true)) {
            $extra .= " AND role = ?";
            $bindings[] = $filters['role'];
        }
        if (isset($filters['status']) && is_string($filters['status']) && in_array($filters['status'], ['active', 'inactive', 'suspended', 'locked', 'locked_2fa', 'banned'], true)) {
            $extra .= " AND status = ?";
            $bindings[] = $filters['status'];
        }
        // 🛡️ FIX-KYC-ENUM (MINOR بازبین R-KYC): وایت‌لیست kyc_status با حل‌کنندهٔ مدل
        // (Notification::chunkUsersBySegment — ۶ مقدار دامنهٔ users.kyc_status شامل
        // under_review/expired) هم‌تراز شد؛ قبلاً ۴ مقدار بود و اگر UI بعداً
        // under_review/expired می‌داد، فیلتر بی‌صدا کنار گذاشته می‌شد.
        if (isset($filters['kyc_status']) && is_string($filters['kyc_status']) && in_array($filters['kyc_status'], ['unverified', 'pending', 'under_review', 'verified', 'rejected', 'expired'], true)) {
            $extra .= " AND kyc_status = ?";
            $bindings[] = $filters['kyc_status'];
        }
        if (isset($filters['level']) && is_string($filters['level']) && preg_match('/^[a-z_]{1,30}$/', $filters['level']) === 1) {
            $extra .= " AND level_slug = ?";
            $bindings[] = $filters['level'];
        }
        if (isset($filters['registered_after']) && is_string($filters['registered_after']) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $filters['registered_after']) === 1) {
            $extra .= " AND created_at >= ?";
            $bindings[] = $filters['registered_after'];
        }
        if ($extra === '') {
            // بدون فیلتر معتبر، ارسال سفارشی = blast به همهٔ کاربران — مسدود
            return null;
        }
        return [$base . $extra, $bindings];
    }

    // 🛡️ FIX-S17-7 (پین رفلکشن تست S17JobsCommandsHardening): پیاده‌سازی به
    // موتور مشترک رفت (FIX-T29-19a دور ۱۲) — delegate نازک برای قرارداد امنیتی.
    private function sanitizeUrl(?string $url): ?string
    {
        return $this->blast->sanitizeUrl($url);
    }
}
