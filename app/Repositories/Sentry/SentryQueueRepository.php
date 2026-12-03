<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use Core\Queue;
use App\Contracts\LoggerInterface;
use App\Contracts\Sentry\SentryQueueRepositoryInterface;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Failed Jobs و Outbox DLQ — تمام
 * متدها عیناً و byte-identical از App\Models\SentryModel منتقل شده‌اند (شامل
 * الگوی سه‌فازی retry با claim اتمیک FIX-S31-24).
 *
 * Consumers: DashboardService، SentryAdminController
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryQueueRepository implements SentryQueueRepositoryInterface
{
    private Database $db;
    private LoggerInterface $logger;
    private Queue $queue;

    /** 🛡️ T32-4: Queue برای push خارج از تراکنش در retryFailedJob لازم است. */
    public function __construct(Database $db, LoggerInterface $logger, Queue $queue) {
        $this->db = $db;
        $this->logger = $logger;
        $this->queue = $queue;
    }

    public function getFailedJobsSummary(): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN failed_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END) AS recent_24h,
                MIN(failed_at) AS oldest_failed_at
             FROM failed_jobs"
        );
    }

    /** @return SentryRows */
    public function getFailedJobQueueCounts(int $limit = 10): array
    {
        return $this->db->fetchAll(
            "SELECT queue, COUNT(*) AS count
             FROM failed_jobs
             GROUP BY queue
             ORDER BY count DESC
             LIMIT ?",
            [$limit]
        );
    }

    public function getFailedJobsCount(?string $queue = null): int
    {
        $sql = "SELECT COUNT(*) AS c FROM failed_jobs";
        $params = [];
        if ($queue !== null && $queue !== '') {
            $sql .= " WHERE queue = ?";
            $params[] = $queue;
        }

        return (int)$this->db->fetchColumn($sql, $params);
    }

    public function getOutboxDLQSummary(): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN updated_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END) AS recent_24h,
                MIN(updated_at) AS oldest_failed_at
             FROM outbox_events
             WHERE status IN ('failed', 'dlq')"
        );
    }

    /** @return SentryRows */
    public function getOutboxDLQList(int $limit, int $offset): array
    {
        // 🛡️ FIX-S31RR2-E3: tie-breaker روی id برای پایداری صفحه‌بندی (REVIEW-E2 class)
        return $this->db->fetchAll(
            "SELECT * FROM outbox_events
             WHERE status IN ('failed', 'dlq')
             ORDER BY updated_at DESC, id DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        );
    }

    /**
     * 🛡️ FIX-OUTBOX-DLQ-MANAGEMENT (ممیزی outbox ۲۰۲۶-۰۸-۲۸):
     * رویدادهای DLQ قبلاً وضعیت پایانی بدون بازگشت بودند — هیچ مسیر ادمینی
     * برای retry/حذف وجود نداشت (OutboxPublisher فقط status IN ('pending','failed')
     * برمی‌دارد). این دو متد چرخه بازیابی را کامل می‌کنند.
     */
    public function retryOutboxEvent(int $id): bool
    {
        $affected = $this->db->execute(
            "UPDATE outbox_events
             SET status = 'pending', attempts = 0, available_at = NOW(), last_error = NULL, updated_at = NOW()
             WHERE id = ? AND status IN ('failed', 'dlq')",
            [$id]
        );
        return (int)$affected > 0;
    }

    public function deleteOutboxEvent(int $id): bool
    {
        $affected = $this->db->execute(
            "DELETE FROM outbox_events WHERE id = ? AND status IN ('failed', 'dlq')",
            [$id]
        );
        return (int)$affected > 0;
    }

    /**
     * 🛡️ FIX-EVENT-FAILURES-VISIBILITY (ممیزی outbox ۲۰۲۶-۰۸-۲۸):
     * جدول event_failures توسط EventDispatcher روی هر خطای listener نوشته
     * می‌شود ولی هیچ UI/route ای آن را نمی‌خواند — خطاهای listener کاملاً
     * نامرئی بودند. این متدها صفحه مشاهده/حذف را ممکن می‌کنند.
     *
     * @return array<int, object>
     */
    public function getEventFailuresPaged(int $limit, int $offset): array
    {
        // 🛡️ FIX-S31RR2-E4: tie-breaker روی id برای پایداری صفحه‌بندی (REVIEW-E2 class)
        $rows = $this->db->fetchAll(
            "SELECT * FROM event_failures ORDER BY failed_at DESC, id DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        );
        return is_array($rows) ? $rows : [];
    }

    public function countEventFailures(): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM event_failures"
        );
    }

    public function deleteEventFailure(int $id): bool
    {
        $affected = $this->db->execute(
            "DELETE FROM event_failures WHERE id = ?",
            [$id]
        );
        return (int)$affected > 0;
    }

    /** @return SentryRows */
    public function getFailedJobsPaged(int $limit, int $offset, ?string $queue = null): array
    {
        $query = "SELECT * FROM failed_jobs WHERE 1=1";
        $params = [];
        if ($queue !== null && $queue !== '') {
            $query .= " AND queue = ?";
            $params[] = $queue;
        }
        // 🛡️ FIX-S31RR2-E2: tie-breaker روی id برای پایداری صفحه‌بندی (REVIEW-E2 class)
        $query .= " ORDER BY failed_at DESC, id DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll($query, $params);
    }

    public function getFailedJobById(int $id): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT * FROM failed_jobs WHERE id = ?",
            [$id]
        );
    }

    public function retryFailedJob(int $id): bool
    {
        // ردیف رزروشده توسط ورکر DLQ (status='processing') نباید هم‌زمان توسط ادمین
        // requeue شود — وگرنه همان جاب دو بار در صف قرار می‌گیرد (اجرای مضاعف).
        $job = $this->getFailedJobById($id);
        if (!$job) {
            return false;
        }
        if (is_string($job->status ?? null) && $job->status === 'processing') {
            return false;
        }

        /**
         * 🛡️ FIX-S31-24: صف تراکنشی نیست — push قبلاً «داخل» تراکنش DB انجام
         * می‌شد؛ اگر rollback می‌شد (مثلاً حذف ۰ ردیف affected)، جاب هم در صف
         * مانده بود و هم در failed_jobs ⇒ اجرای دوباره/تکراری جاب مالی.
         * اکنون همان الگوی سه‌فازیِ اثبات‌شدهٔ core/Queue::requeueEligibleFailedJobs
         * (FIX-C05) اعمال می‌شود:
         *   فاز ۱ — claim اتمیک با اجاره: status='requeueing' + lease ۲ دقیقه، commit.
         *   فاز ۲ — push به صف «خارج از تراکنش».
         *   فاز ۳ — پس از تأیید push، حذف ردیف؛ در شکست push، claim به 'retrying'
         *           برمی‌گردد تا زمان‌بند backoff دوباره برش بگیرد.
         */
        $claimedId = 0;
        $payload = null;
        $jobValues = [];
        try {
            $this->db->beginTransaction();
            // FIX-R36-W3 (F-A19a-03): خواندنِ قفل‌شده داخل تراکنش — پنجرهٔ TOCTOU
            // بین «بررسی status بیرون tx» و «claim داخل tx» بسته شد (اگر ورکر DLQ
            // ردیف را در این فاصله claim کرده باشد، خواندن FOR UPDATE گارددار
            // هیچ ردیفی برنمی‌گرداند و requeue انجام نمی‌شود).
            $job = $this->db->fetch(
                "SELECT * FROM failed_jobs WHERE id = ? AND (status IS NULL OR status NOT IN ('processing','requeueing')) FOR UPDATE",
                [$id]
            );
            if (!$job) {
                $this->db->rollback();
                return false;
            }

            $jobValues = get_object_vars($job);
            $rawPayload = $jobValues['payload'] ?? null;
            if (!is_string($rawPayload)) {
                $this->db->rollback();
                return false;
            }
            $decodedPayload = json_decode($rawPayload, true);
            if (!is_array($decodedPayload) || !is_string($decodedPayload['job'] ?? null) || $decodedPayload['job'] === '') {
                $this->db->rollback();
                return false;
            }

            // FIX-C127 (یافتهٔ ۱۲۷): allowlist مشترک قبل از push — یکسان با مسیر
            // اصلاح‌شدهٔ dlq:retry و FailedJob::retry؛ کلاس خارج از allowlist
            // (مثلاً payload دستکاری‌شده) هرگز وارد صف زنده نمی‌شود.
            $jobClass = (string)$decodedPayload['job'];
            if (!\App\Services\QueueWorker::isJobAllowed($jobClass)) {
                $this->db->rollback();
                return false;
            }

            // FIX-C05-1/S31-24: claim پایدارِ «کوتاه و جدا» قبل از write خارجی
            $this->db->execute(
                "UPDATE failed_jobs SET status = 'requeueing', next_retry_at = DATE_ADD(NOW(), INTERVAL 2 MINUTE) WHERE id = ?",
                [$id]
            );
            $claimedId = $id;
            $payload = $decodedPayload;
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            return false;
        }

        // ─── فاز ۲: enqueue خارجی — خارج از هر تراکنش DB ───
        $pushOk = false;
        try {
            $pushOk = $this->queue->push(
                (string)$payload['job'],
                (array)($payload['data'] ?? []),
                (string)($jobValues['queue'] ?? 'default')
            );
        } catch (\Throwable $pushError) {
            $pushOk = false;
        }

        if (!$pushOk) {
            // FIX-C05-2: claim را آزاد کن تا زمان‌بند backoff دوباره برش بگیرد
            try {
                $this->db->execute(
                    "UPDATE failed_jobs SET status = 'retrying', next_retry_at = NULL WHERE id = ? AND status = 'requeueing'",
                    [$claimedId]
                );
            } catch (\Throwable) {
            }
            return false;
        }

        // ─── فاز ۳: پس از تأیید enqueue، ردیف DLQ با گارد status حذف می‌شود ───
        try {
            $deleted = $this->db->execute(
                "DELETE FROM failed_jobs WHERE id = ? AND (status IS NULL OR status NOT IN ('processing'))",
                [$claimedId]
            );
            return !(is_int($deleted) && $deleted === 0);
        } catch (\Throwable $e) {
            // enqueue موفق بوده ولی حذف ردیف شکست خورده — حداقل یک duplicate
            // محدود (at-least-once استاندارد)؛ لاگ و true (صف داده شده است).
            $this->logger->warning('sentry.failed_job.row_delete_failed', ['failed_job_id' => $claimedId]);
            return true;
        }
    }

    /**
     * 🛡️ FIX-S31-24: forget بدون گاردِ وضعیت رکوردِ «در حال retry/claim» را حذف
     * می‌کرد — ردپای جاب در حال requeue (ادمین + زمان‌بند هم‌زمان) از بین می‌رفت و
     * پایشِ اجرای مضاعف غیرممکن می‌شد. حذف فقط برای ردیف‌های رهاشده/عادی مجاز است.
     */
    public function forgetFailedJob(int $id): bool
    {
        $deleted = $this->db->execute(
            "DELETE FROM failed_jobs WHERE id = ? AND (status IS NULL OR status NOT IN ('processing', 'requeueing'))",
            [$id]
        );
        return is_int($deleted) && $deleted > 0;
    }
}
