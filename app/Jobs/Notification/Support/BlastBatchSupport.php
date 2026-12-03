<?php

declare(strict_types=1);

namespace App\Jobs\Notification\Support;

use App\Models\Notification;
use App\Services\Notification\NotificationPolicyService;
use App\Contracts\LoggerInterface;
use App\Services\Notification\NotificationTracker;
use Core\Queue;
use App\Contracts\OutboxServiceInterface;
use Core\Cache;
use Core\Database;

/**
 * BlastBatchSupport — موتور مشترک بچ‌های blast (کد تکراری T29-19a)
 *
 * 🛡️ FIX-T29-19a (دور ۱۲): منطقِ batch مشترکِ SendToAllNotificationJob و
 * SendToSegmentNotificationJob (~۳۰۰ خط تکرارِ حرف‌به‌حرف — پنج‌شناسهٔ
 * یکسان، شش متد کاملاً یکسان و سه متد با تفاوتِ فقط نامِ رویدادِ لاگ)
 * به این کلاسextract شد. تفاوت‌های واقعی فقط «scope» بود:
 *   'all'     → رویدادهای notif.all_* / notification.all_users_fcm / notif:all_fcm:
 *   'segment' → رویدادهای notif.segment_* / notification.segment_fcm / notif:seg_fcm:
 * هر job هنوز مالکِ handle خودش است (claim/blastKey/segment-query) و به این
 * موتور delegate می‌کند — قرارداد عمومی و لاگ‌های عملیاتی بدون تغییر.
 */
final class BlastBatchSupport
{
    private Database $db;
    private NotificationPolicyService $policyService;
    private LoggerInterface $logger;
    private NotificationTracker $tracker;
    private Queue $queue;
    private OutboxServiceInterface $outbox;
    private Cache $cache;

    /** @var 'all'|'segment' */
    private string $scope;

    /** برچسب job برای زمینهٔ لاگ (static::class سابق) */
    private string $jobLabel;

    private const SCOPE_LOG = [
        'all'     => 'all',
        'segment' => 'segment',
    ];
    private const SCOPE_OUTBOX_EVENT = [
        'all'     => 'notification.all_users_fcm',
        'segment' => 'notification.segment_fcm',
    ];
    private const SCOPE_QUEUE_KEY = [
        'all'     => 'notif:all_fcm:',
        'segment' => 'notif:seg_fcm:',
    ];

    /**
     * @param 'all'|'segment' $scope
     */
    public function __construct(
        Database $db,
        NotificationPolicyService $policyService,
        LoggerInterface $logger,
        NotificationTracker $tracker,
        Queue $queue,
        OutboxServiceInterface $outbox,
        Cache $cache,
        string $scope,
        string $jobLabel
    ) {
        $this->db = $db;
        $this->policyService = $policyService;
        $this->logger = $logger;
        $this->tracker = $tracker;
        $this->queue = $queue;
        $this->outbox = $outbox;
        $this->cache = $cache;
        if (!isset(self::SCOPE_LOG[$scope])) {
            throw new \InvalidArgumentException("BlastBatchSupport: scope نامعتبر «{$scope}» (all|segment)");
        }
        $this->scope = $scope;
        $this->jobLabel = $jobLabel;
    }

    // ─────────────────────────────────────────────────────────────────
    // پیشرفت پایدار blast (notification_blast_progress) — fail-open
    // ─────────────────────────────────────────────────────────────────

    public function loadBlastProgress(string $blastKey): ?\stdClass
    {
        try {
            $row = $this->db->selectOne(
                "SELECT blast_key, last_user_id, batches_done, total_sent, status
                 FROM notification_blast_progress WHERE blast_key = ?",
                [$blastKey]
            );
            return $row instanceof \stdClass ? $row : null;
        } catch (\Throwable $e) {
            $this->logger->warning('notif.blast_progress_unavailable', [
                'job' => $this->jobLabel, 'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function initBlastProgress(string $blastKey): void
    {
        try {
            // INSERT IGNORE: امن در برابر رقابت دو ورکر (claim کش هم پوشش می‌دهد).
            $this->db->execute(
                "INSERT IGNORE INTO notification_blast_progress (blast_key, last_user_id, batches_done, total_sent, status)
                 VALUES (?, 0, 0, 0, 'running')",
                [$blastKey]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('notif.blast_progress_init_failed', ['error' => $e->getMessage()]);
        }
    }

    public function advanceBlastProgress(string $blastKey, int $lastUserId, int $sentInBatch): void
    {
        try {
            $this->db->execute(
                "UPDATE notification_blast_progress
                 SET last_user_id = GREATEST(last_user_id, ?),
                     batches_done = batches_done + 1,
                     total_sent   = total_sent + ?,
                     status       = 'running'
                 WHERE blast_key = ?",
                [$lastUserId, max(0, $sentInBatch), $blastKey]
            );
        } catch (\Throwable $e) {
            // cursor فقط بهینه‌ساز resume است؛ شکست ثبتش نباید blast را بشکند.
            $this->logger->warning('notif.blast_progress_advance_failed', ['error' => $e->getMessage()]);
        }
    }

    public function completeBlastProgress(string $blastKey, int $lastUserId, int $batches, int $totalSent): void
    {
        try {
            $this->db->execute(
                "UPDATE notification_blast_progress
                 SET status = 'completed', last_user_id = GREATEST(last_user_id, ?),
                     batches_done = GREATEST(batches_done, ?), total_sent = GREATEST(total_sent, ?)
                 WHERE blast_key = ?",
                [$lastUserId, $batches, $totalSent, $blastKey]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('notif.blast_progress_complete_failed', ['error' => $e->getMessage()]);
        }
    }

    /** @param 'running'|'completed'|'failed' $status */
    public function markBlastStatus(string $blastKey, string $status): void
    {
        try {
            $this->db->execute(
                "UPDATE notification_blast_progress SET status = ? WHERE blast_key = ?",
                [$status, $blastKey]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('notif.blast_progress_status_failed', ['status' => $status, 'error' => $e->getMessage()]);
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // پاک‌سازی ورودی‌ها
    // ─────────────────────────────────────────────────────────────────

    /**
     * 🛡️ FIX-S17-7: ضدعفونی URL — فقط http/https مطلق (هم‌سنگ نسخهٔ SendToAdmins).
     */
    public function sanitizeUrl(?string $url): ?string
    {
        // FIX-T29-11d (دور ۹): قرارداد واحد NotificationUrlSanitizer
        return \App\Services\Notification\NotificationUrlSanitizer::sanitize($url);
    }

    public function sanitizeType(string $type): string
    {
        $type = trim((string)$type);
        $type = (string)preg_replace('/[^A-Za-z0-9_]/', '', $type);
        return $type !== '' ? $type : 'system';
    }

    // ─────────────────────────────────────────────────────────────────
    // پردازش batch
    // ─────────────────────────────────────────────────────────────────

    /**
     * @param list<int> $userIds
     * @param array<string, mixed>|null $data
     */
    public function processBatch(
        array $userIds, string $type, string $title, string $message,
        ?array $data, ?string $actionUrl, ?string $actionText, string $priority, ?string $scheduledAt
    ): int {
        $scopeLog = self::SCOPE_LOG[$this->scope];

        $this->policyService->prefetchPreferences($userIds);

        $inAppRecords = [];
        $pushUserIds  = [];
        $allowedIds   = [];

        // FIX-R36-W3 (F-A18-04): چک نرخ دسته‌ای — یک SELECT به‌ازای هر batch
        // به‌جای SELECT به‌ازای هر کاربر (N+1 روی blast). fail-open مثل قبل.
        $recent = $this->recentlyNotifiedUserIds($userIds);

        // 🛡️ FIX-T29-05 (راند ۳ اصلاح بخش ۲۹): اسکیپ ۶۰ثانیه‌ای broadcast حذف شد.
        // کاربران اخیراً-notify-شده (یعنی فعال/آنلاین) از run کنار گذاشته نمی‌شوند؛
        // دفاع ضد اسپم همان run با claim کش ۶۰۰ثانیه‌ای + idempotency_key یکتا در
        // bulkInsert + claim-dedupe دیسپچر برقرار است. skip ها فقط گزارش می‌شوند.
        $recentIds = array_flip($recent);
        $skippedRecent = array_values(array_filter($userIds, fn($u) => isset($recentIds[$u])));
        if ($skippedRecent !== []) {
            $this->logger->info("notif.{$scopeLog}_batch_recent_notified_skipped", [
                'skipped_user_ids' => array_slice(array_map('intval', $skippedRecent), 0, 50),
                'skipped_count'    => count($skippedRecent),
                'note'             => 'اطلاع‌رسانی شده‌ها؛ run ادامه دارد',
            ]);
        }

        foreach ($userIds as $uid) {
            $allowedIds[] = $uid; // FIX-T29-05: همهٔ کاربرانِ run پردازش می‌شوند

            if ($this->policyService->canSendInApp($uid, $type)) {
                $sched = $this->policyService->resolveScheduledTime($uid, $priority, $scheduledAt, $type);
                $inAppRecords[] = ['user_id' => $uid, 'scheduled_at' => $sched];
            }
            if ($this->policyService->canSendPush($uid, $type)) {
                $pushUserIds[] = $uid;
            }
        }

        $inserted = 0;
        if (!empty($inAppRecords)) {
            $inserted = $this->bulkInsert($inAppRecords, $type, $title, $message, $data, $actionUrl, $actionText, $priority);
        }

        if (!empty($allowedIds)) {
            try { $this->tracker->invalidateUnreadCacheBulk($allowedIds); } catch (\Throwable $e) {
                $this->logger->warning("notif.{$scopeLog}_bulk_cache_failed", ['error' => $e->getMessage()]);
            }
        }

        if (!empty($pushUserIds)) {
            $this->dispatchPush($pushUserIds, $title, $message, $data, $actionUrl);
        }

        return $inserted;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param array<string, mixed>|null $data
     */
    public function bulkInsert(array $records, string $type, string $title, string $message, ?array $data, ?string $actionUrl, ?string $actionText, string $priority): int
    {
        $now = date('Y-m-d H:i:s');
        // FIX-A6-F3: کلید idempotency blast — از event_id payload (همان claimKey)
        // استخراج می‌شود و در ستون یگانه (idempotency_key, user_id, channel) می‌نشیند؛
        // تکرارِ batch (شکست بعد از INSERT، قبل از ثبت cursor) ردیف مضاعف نمی‌سازد.
        $idempotencyKey = is_array($data) ? ($data['event_id'] ?? null) : null;
        $idempotencyKey = (is_string($idempotencyKey) || is_int($idempotencyKey))
            ? mb_substr(trim((string)$idempotencyKey), 0, 128)
            : null;
        $dataJson = $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;
        // 🛡️ FIX-T29-12a (دور ۱۰): group_key = هویت blast — همهٔ ردیف‌های یک
        // broadcast در گروهِ UI (getGroupedForUser) کنار هم می‌نشینند.
        $groupKey = $idempotencyKey !== null
            ? 'blast_' . $idempotencyKey
            : 'blast_' . substr(hash('sha256', $type . '|' . $title . '|' . $message), 0, 24);
        $placeholders = [];
        $params       = [];

        foreach ($records as $r) {
            if ($idempotencyKey !== null) {
                $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?)'; // FIX-T29-12a: +group_key
                $params[] = $r['user_id'];
                $params[] = $type;
                $params[] = $title;
                $params[] = $message;
                $params[] = $dataJson;
                $params[] = $actionUrl;
                $params[] = $actionText;
                $params[] = $priority;
                $params[] = null;
                $params[] = $now;
                $params[] = $r['scheduled_at'];
                $params[] = Notification::CHANNEL_IN_APP;
                $params[] = $groupKey; // FIX-T29-12a: group_key (بعد از channel، پیش از idempotency)
                $params[] = $idempotencyKey;
            } else {
                $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?)'; // FIX-T29-12a: +group_key
                $params[] = $r['user_id'];
                $params[] = $type;
                $params[] = $title;
                $params[] = $message;
                $params[] = $dataJson;
                $params[] = $actionUrl;
                $params[] = $actionText;
                $params[] = $priority;
                $params[] = null;
                $params[] = $now;
                $params[] = $r['scheduled_at'];
                $params[] = Notification::CHANNEL_IN_APP;
                $params[] = $groupKey; // FIX-T29-12a: group_key (پایان شاخهٔ بدون idempotency)
            }
        }

        $sql = "INSERT INTO notifications
                (user_id, type, title, message, data, action_url, action_text, priority, is_read, is_archived, expires_at, created_at, scheduled_at, channel, group_key" . ($idempotencyKey !== null ? ", idempotency_key" : "") . ")
                VALUES " . implode(', ', $placeholders);

        if ($idempotencyKey !== null) {
            // FIX-A6-F3: UPSERT بدون‌اثر روی تکراری‌ها — rowCount = تعداد ردیف‌های واقعاً جدید.
            $sql .= " ON DUPLICATE KEY UPDATE id = id";
        }

        return $this->db->execute($sql, $params);
    }

    /**
     * @param list<int> $userIds
     * @param array<string, mixed>|null $data
     */
    public function dispatchPush(array $userIds, string $title, string $message, ?array $data, ?string $actionUrl): void
    {
        $outboxEvent = self::SCOPE_OUTBOX_EVENT[$this->scope];
        try {
            // 🛡️ FIX-OUTBOX-JOB-CONTRACT (P0 — pre-existing): دادهٔ جاب زیر کلید «data»
            // (قرارداد شاخهٔ job در OutboxPublisher)؛ قبلاً زیر «notification» بود →
            // send() بدون آرگومان → TypeError → DLQ؛ پوش FCM هرگز ارسال نمی‌شد.
            //
            // FIX-A6-F5 (Audit Task 6-a): false از record() = قطعیِ ثبت outbox است،
            // نه موفقیت — throw می‌شود تا fallback صف همیشه فعال شود.
            $recorded = $this->outbox->record('notification', 0, $outboxEvent, [
                'job'          => \App\Jobs\ProcessNotificationJob::class,
                'data'         => [
                    'channel'    => 'fcm',
                    'user_ids'   => $userIds,
                    'title'      => $title,
                    'message'    => $message,
                    'data'       => $data,
                    'action_url' => $actionUrl,
                ],
            ]);
            if (!$recorded) {
                throw new \RuntimeException('OutboxService::record returned false for ' . $outboxEvent . '.');
            }
        } catch (\Throwable $e) {
            $this->logger->warning('notif.' . self::SCOPE_LOG[$this->scope] . '_fcm_outbox_failed_fallback_queue', ['error' => $e->getMessage()]);
            $this->queue->pushUnique(
                \App\Jobs\ProcessNotificationJob::class,
                ['channel' => 'fcm', 'user_ids' => $userIds, 'title' => $title, 'message' => $message, 'data' => $data, 'action_url' => $actionUrl],
                self::SCOPE_QUEUE_KEY[$this->scope] . md5($title . implode(',', array_slice($userIds, 0, 3))),
                null, 0, 86400
            );
        }
    }

    /**
     * FIX-R36-W3 (F-A18-04): جایگزین checkRate تک‌کاربره — یک کوئری به‌ازای هر
     * batch؛ خروجی = کاربرانی که در ۶۰ ثانیه اخیر نوتیفیکیشن داشته‌اند (فقط گزارش).
     *
     * @param list<int> $userIds
     * @return list<int>
     */
    public function recentlyNotifiedUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        try {
            $ph = implode(',', array_fill(0, count($userIds), '?'));
            $rows = $this->db->fetchAll(
                "SELECT DISTINCT user_id FROM notifications
                 WHERE user_id IN ({$ph}) AND created_at > DATE_SUB(NOW(), INTERVAL 60 SECOND)",
                $userIds
            );
            $recent = [];
            foreach ($rows as $row) {
                $recent[] = is_object($row) ? (int)$row->user_id : (int)$row['user_id'];
            }
            return $recent;
        } catch (\Throwable $e) {
            // fail-open — همان قرارداد checkRate قبلی
            $this->logger->warning('notif.' . self::SCOPE_LOG[$this->scope] . '_rate_check_failed', ['error' => $e->getMessage()]);
            return [];
        }
    }
}
