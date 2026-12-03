<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database;
use App\Contracts\LoggerInterface;

/**
 * MaintenanceService — مدیر چرخه حیات داده‌ها و سلامت دیتابیس
 * 
 * این سرویس به عنوان ارکستراتور، تمام عملیات‌های آرشیو‌سازی (Archival) 
 * و پاکسازی رکوردهای زائد و منقضی (Data Retention / GDPR) را مدیریت می‌کند.
 */
class MaintenanceService
{
    private BackupService $backupService;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private \App\Models\SystemLog $systemLog;
    private \App\Models\SecurityLog $securityLog;
    private \App\Models\PerformanceLog $performanceLog;
    private \App\Services\Shared\IdempotencyService $idempotencyService;
    private \Core\PathResolver $paths;
    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        BackupService $backupService,
        \App\Models\SystemLog $systemLog,
        \App\Models\SecurityLog $securityLog,
        \App\Models\PerformanceLog $performanceLog,
        \App\Services\Shared\IdempotencyService $idempotencyService,
        \Core\PathResolver $paths
    )
    {        $this->db = $db;
        $this->logger = $logger;

        
        $this->backupService = $backupService;
        $this->systemLog = $systemLog;
        $this->securityLog = $securityLog;
        $this->performanceLog = $performanceLog;
        $this->idempotencyService = $idempotencyService;
        $this->paths = $paths;
    }

    /**
     * اجرای روتین روزانه پاکسازی و آرشیو
     */
    /**
     * @return array<string, mixed>
     */
    public function runDailyMaintenance(): array
    {
        $this->logger->info('maintenance.daily.started');
        
        $results = [
            'retention' => $this->executeDataRetention(),
            'archival' => $this->executeArchival(),
            'backup_cleanup' => $this->backupService->cleanupOldBackups(30),
            'system_cleanup' => $this->executeSystemCleanup(),
        ];

        $this->logger->info('maintenance.daily.completed', $results);
        
        return $results;
    }

    // ====================================================================================
    // 1. Data Retention Strategy (GDPR & Junk Cleanup)
    // ====================================================================================

    /**
     * حذف لاگ‌های قدیمی، سشن‌های منقضی شده و درخواست‌های حذف اکانت (GDPR)
     */
    /**
     * @return array<string, mixed>
     */
    private function executeDataRetention(): array
    {
        $deletedSessions = 0;
        $deletedLogs = 0;
        $deletedAccounts = 0;

        try {
            // 1. پاکسازی سشن‌های منقضی‌شده (قدیمی‌تر از 30 روز)
            $stmt = $this->db->query("DELETE FROM user_sessions WHERE last_activity < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            $deletedSessions = $stmt->rowCount();

            // 2. پاکسازی لاگ‌های فعالیت زائد (قدیمی‌تر از 90 روز)
            $stmt = $this->db->query("DELETE FROM activity_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)");
            $deletedLogs = $stmt->rowCount();

            // 3. پاکسازی اکانت‌هایی که درخواست GDPR Deletion داده‌اند و 30 روز گذشته است
            // (فرض بر وجود جدولی یا فیلدی به نام deleted_at)
            // $stmt = $this->db->query("DELETE FROM users WHERE deleted_at IS NOT NULL AND deleted_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            // $deletedAccounts = $stmt->rowCount();

            return [
                'status' => 'success',
                'cleared_sessions' => $deletedSessions,
                'cleared_logs' => $deletedLogs,
                'deleted_accounts' => $deletedAccounts,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('maintenance.retention.failed', ['error' => $e->getMessage()]);
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    // ====================================================================================
    // 2. Archival Strategy (Cold Storage for heavy tables)
    // ====================================================================================

    /**
     * انتقال تراکنش‌های قدیمی (مالی/امتیازی) به جداول Archive جهت سبک ماندن جداول اصلی
     */
    /**
     * @return array<string, mixed>
     */
    private function executeArchival(): array
    {
        $archivedCount = 0;
        $batchLimit = max(100, min(10000, int_value(config('maintenance.archive_batch_limit', 5000))));

        if (config('maintenance.transaction_archival_enabled', false) !== true) {
            $this->logger->warning('maintenance.archival.disabled_no_reader', [
                'reason' => 'transactions_archive has no application reader',
            ]);
            return [
                'status' => 'disabled',
                'archived_records' => 0,
                'batch_limit' => $batchLimit,
                'reason' => 'Transaction archival is disabled until application readers are available.',
            ];
        }
        
        try {
            // اطمینان از وجود جدول Archive
            $this->db->query(
                "CREATE TABLE IF NOT EXISTS transactions_archive LIKE transactions"
            );

            // 🛡️ FIX-R36-W3 (F-A11-22): drift اسکیما قبل از انتقال کشف/ترمیم
            // می‌شود — قبلاً CREATE ... LIKE فقط بار اول شکل می‌گرفت و بعد از هر
            // ALTER روی transactions، کوئری INSERT ... SELECT * با column-count
            // mismatch «همیشه» شکست می‌خورد و تراکنش‌های >۱ سال هرگز آرشیو
            // نمی‌شدند (شکست دائمی جاب). اکنون: ستون‌های مشترک صریح می‌شوند؛
            // ستون‌های جدیدِ سمتِ source به آرشیو اضافه می‌شوند (self-heal افزودنی)؛
            // ستونِ آرشیویِ حذف‌شده از source = شکست صریح fail-closed (خوددرمانی
            // حذف/تغییرنام ستونِ مالی تصمیم اپراتور است).
            $this->syncArchiveColumns('transactions', 'transactions_archive');
            $archiveColumns = $this->getTableColumnNames('transactions_archive');
            if ($archiveColumns === []) {
                throw new \Core\Exceptions\InfrastructureException('ستون‌های جدول آرشیو تراکنش قابل تعیین نیست.');
            }
            $columnList = implode(', ', array_map(
                static fn(string $c): string => '`' . $c . '`',
                $archiveColumns
            ));

            $this->db->beginTransaction();

            // انتخاب batch کوچک با ترتیب پایدار برای جلوگیری از lock طولانی و full-table move.
            $ids = $this->db->fetchAll(
                "SELECT id
                 FROM transactions
                 WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 YEAR)
                 ORDER BY created_at ASC, id ASC
                 LIMIT {$batchLimit}",
            ) ?: [];

            $ids = array_values(array_filter(array_map(
                static fn($row): int => (int)($row->id ?? 0),
                $ids
            ), static fn(int $id): bool => $id > 0));

            if (empty($ids)) {
                $this->db->commit();
                return [
                    'status' => 'success',
                    'archived_records' => 0,
                    'batch_limit' => $batchLimit,
                    'message' => 'No eligible transactions to archive.',
                ];
            }

            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            // 1. انتقال تراکنش‌های قدیمی‌تر از 1 سال به آرشیو — فقط batch انتخاب‌شده.
            // FIX-R36-W3 (F-A11-22): فهرست ستون‌های صریح (نه SELECT *) تا دریفت
            // آینده همگام‌شده/کشف‌شده بماند.
            $insertStmt = $this->db->query(
                "INSERT INTO transactions_archive ({$columnList})
                 SELECT {$columnList} FROM transactions
                 WHERE id IN ({$placeholders})",
                $ids
            );
            $archivedCount = $insertStmt->rowCount();

            // Never delete from the source unless every selected row is now
            // observable in the archive. This remains fail-closed if a driver
            // reports an unexpected INSERT row count.
            $archiveCount = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM transactions_archive WHERE id IN ({$placeholders})",
                $ids
            );
            if ($archivedCount !== count($ids) || $archiveCount !== count($ids)) {
                throw new \RuntimeException(sprintf(
                    'Archival verification failed: selected=%d inserted=%d archived=%d.',
                    count($ids),
                    $archivedCount,
                    $archiveCount
                ));
            }

            // 2. حذف همان batch از جدول اصلی.
            $stmt = $this->db->query(
                "DELETE FROM transactions WHERE id IN ({$placeholders})",
                $ids
            );
            $deletedFromMain = $stmt->rowCount();

            $this->db->commit();

            return [
                'status' => 'success',
                'archived_records' => $deletedFromMain,
                'inserted_archive_records' => $archivedCount,
                'batch_limit' => $batchLimit,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('maintenance.archival.failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation' => 'maintenance.executeArchival',
                'batch_limit' => $batchLimit,
            ]);
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    /**
     * 🛡️ FIX-R36-W3 (F-A11-22): همگام‌سازی ستون‌های جدول آرشیو با جدول منبع.
     *  - ستون مفقود در آرشیو (دریفت افزودنی پس از ALTER سمت منبع) →
     *    ALTER TABLE ADD COLUMN با COLUMN_TYPE همان منبع (NULL-safe).
     *  - ستون موجود در آرشیو که از منبع حذف/تغییرنام شده → شکست صریح
     *    (fail-closed؛ نیاز به تصمیم اپراتور — خوددرمانیِ حذفِ ستون ممنوع).
     * @throws \Core\Exceptions\InfrastructureException
     */
    private function syncArchiveColumns(string $sourceTable, string $archiveTable): void
    {
        $sourceColumns = $this->getTableColumns($sourceTable);
        $archiveColumns = $this->getTableColumns($archiveTable);
        if ($sourceColumns === [] || $archiveColumns === []) {
            throw new \Core\Exceptions\InfrastructureException("خواندن ستون‌های {$sourceTable}/{$archiveTable} از INFORMATION_SCHEMA ناموفق بود.");
        }

        foreach ($sourceColumns as $name => $meta) {
            if (!isset($archiveColumns[$name])) {
                // دریفت افزودنی: ستون جدید سمت منبع — به آرشیو اضافه می‌شود
                $this->db->query(
                    "ALTER TABLE `{$archiveTable}` ADD COLUMN `{$name}` " . str_value($meta['COLUMN_TYPE']) . " NULL"
                );
                $this->logger->info('maintenance.archival.archive_column_added', [
                    'table' => $archiveTable, 'column' => $name,
                ]);
            }
        }

        foreach (array_keys($archiveColumns) as $archiveName) {
            if (!isset($sourceColumns[$archiveName])) {
                throw new \Core\Exceptions\InfrastructureException(
                    "دریفت اسکیما: ستون `{$archiveName}` در آرشیو `{$archiveTable}` هست اما در `{$sourceTable}` نیست — همگام‌سازی دستی لازم است."
                );
            }
        }
    }

    /** @return array<string, array<string, mixed>> name => meta */
    private function getTableColumns(string $table): array
    {
        $rows = $this->db->fetchAll(
            "SELECT COLUMN_NAME, COLUMN_TYPE
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
            [$table]
        ) ?: [];
        $columns = [];
        foreach ($rows as $row) {
            $name = str_value($row->COLUMN_NAME ?? '');
            if ($name !== '' && preg_match('/^[A-Za-z0-9_]+$/', $name) === 1) {
                $columns[$name] = [
                    'COLUMN_TYPE' => str_value($row->COLUMN_TYPE ?? ''),
                ];
            }
        }
        return $columns;
    }

    /** @return list<string> */
    private function getTableColumnNames(string $table): array
    {
        return array_keys($this->getTableColumns($table));
    }

    // ====================================================================================
    // 3. System Cleanup (لاگ‌ها، outbox، failed_jobs، audit_trail، search_projections، idempotency)
    // ====================================================================================

    /**
     * پاکسازی سیستمی — یکپارچه‌سازیِ منطقِ SystemCleanupJob (که هرگز زمان‌بندی نشده بود) داخل همین ارکستراتور.
     * لاگ‌ها از طریق مدل‌های DAL مالکِ همان جدول پاک می‌شوند تا SQL خامِ تکراری حذف شود و خلأ نگهداریِ
     * جداول system_logs / security_logs / performance_logs (که قبلاً هرگز هرس نمی‌شدند) برطرف شود.
     *
     * @return array<string, mixed>
     */
    private function executeSystemCleanup(): array
    {
        $logRetentionDays   = max(1, int_value(config('maintenance.log_retention_days', 90)));
        $opsRetentionDays   = max(1, int_value(config('maintenance.ops_retention_days', 30)));
        $auditRetentionDays = max(1, int_value(config('maintenance.audit_retention_days', 180)));

        try {
            // 1) لاگ‌ها از طریق مدل‌های DAL (chunked)
            $systemLogsDeleted      = $this->systemLog->deleteOlderThanChunked($logRetentionDays);
            $securityLogsDeleted    = $this->securityLog->deleteOlderThanChunked($logRetentionDays);
            $performanceLogsDeleted = $this->performanceLog->deleteOlderThanChunked($logRetentionDays);

            $opsThreshold = date('Y-m-d H:i:s', (strtotime("-{$opsRetentionDays} days") ?: time()));

            // 2) رویدادهای outbox پردازش‌شده (وضعیت published)
            $outboxProcessedDeleted = (int) $this->db->execute(
                "DELETE FROM outbox_events WHERE status = 'published' AND updated_at < ?",
                [$opsThreshold]
            );

            // 3) رویدادهای outbox شکست‌خورده/DLQ
            $outboxDlqDeleted = (int) $this->db->execute(
                "DELETE FROM outbox_events WHERE status IN ('dlq', 'failed') AND updated_at < ?",
                [$opsThreshold]
            );

            // 4) failed_jobs
            $failedJobsDeleted = (int) $this->db->execute(
                "DELETE FROM failed_jobs WHERE failed_at < ?",
                [$opsThreshold]
            );

            // 5) audit_trail: آرشیو به JSONL سپس حذف
            $auditDeleted = $this->archiveAndPruneAuditTrail($auditRetentionDays);

            // 6) search_projections یتیم
            $orphanedSearchDeleted = $this->cleanOrphanedSearchProjections();

            // 7) کلیدهای idempotency منقضی
            $idempotencyDeleted = 0;
            try {
                $idempotencyDeleted = $this->idempotencyService->cleanup(false);
            } catch (\Throwable $e) {
                $this->logger->warning('maintenance.system_cleanup.idempotency_failed', ['error' => $e->getMessage()]);
            }

            // 8) 🛡️ FIX-R36-W3 (F-A10-15): نگهداری جدول تشخیصی fraud_calculation_logs
            // — قبلاً هر checkAction یک ردیف می‌نوشت و هیچ جاروبی پاکش نمی‌کرد
            // (رشد بی‌کران). پیش‌فرض ۳۰ روز (config-محور؛ خواننده‌ای برای این
            // جدول در کد زنده نیست — فقط ادا/آنالیز).
            $fraudCalcRetentionDays = max(7, int_value(config('maintenance.fraud_calc_log_retention_days', 30)));
            $fraudCalcThreshold = date('Y-m-d H:i:s', (strtotime("-{$fraudCalcRetentionDays} days") ?: time()));
            $fraudCalculationLogsDeleted = (int) $this->db->execute(
                "DELETE FROM fraud_calculation_logs WHERE created_at < ?",
                [$fraudCalcThreshold]
            );

            $result = [
                'status' => 'success',
                'system_logs_deleted' => $systemLogsDeleted,
                'security_logs_deleted' => $securityLogsDeleted,
                'performance_logs_deleted' => $performanceLogsDeleted,
                'outbox_processed_deleted' => $outboxProcessedDeleted,
                'outbox_dlq_deleted' => $outboxDlqDeleted,
                'failed_jobs_deleted' => $failedJobsDeleted,
                'audit_deleted' => $auditDeleted,
                'orphaned_search_deleted' => $orphanedSearchDeleted,
                'idempotency_deleted' => $idempotencyDeleted,
                'fraud_calculation_logs_deleted' => $fraudCalculationLogsDeleted,
            ];

            $this->logger->info('maintenance.system_cleanup.completed', $result);
            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('maintenance.system_cleanup.failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation' => 'maintenance.executeSystemCleanup',
            ]);
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    /**
     * آرشیو batch رکوردهای قدیمیِ audit_trail در فایل JSONL و سپس حذف آن‌ها از جدول.
     */
    private function archiveAndPruneAuditTrail(int $auditRetentionDays): int
    {
        $auditThreshold = date('Y-m-d H:i:s', (strtotime("-{$auditRetentionDays} days") ?: time()));

        $rows = $this->db->fetchAll(
            "SELECT * FROM audit_trail WHERE created_at < ? ORDER BY created_at ASC LIMIT 5000",
            [$auditThreshold]
        ) ?: [];

        // P2-2 FIX (P2 queue — subbatch-2 audit): حذف audit فقط پس از آرشیو موفق.
        // قبلاً (۱) اگر fopen شکست می‌خورد، DELETE همچنان اجرا می‌شد = تخریب audit
        // بدون آرشیو؛ (۲) DELETE بدون LIMIT بود یعنی حتی در موفقیتِ آرشیو، رکوردهای
        // ۵۰۰۰+ (فراتر از LIMIT واکشی) بدون آرشیو حذف می‌شدند. اکنون: fail-closed +
        // DELETE هم‌سقف با بچِ آرشیو‌شده.
        if (!empty($rows)) {
            $archiveFile = $this->paths->storage('logs/audit_archive_' . date('Y-m') . '.jsonl');
            $handle = @fopen($archiveFile, 'a');
            if (!$handle) {
                $this->logger->error('maintenance.audit_archive_unwritable', [
                    'rows_pending' => count($rows),
                ]);
                return 0; // fail-closed: بدون آرشیو موفق، حذف ممنوع
            }
            // 🛡️ FIX-R36-W3 (F-A11-23): فایل آرشیو حاوی دادهٔ ممیزی/PII است —
            // با umask پیش‌فرض (0644) روی هاست اشتراکی خوانا می‌ماند؛ الگوی
            // بکاپ ۰۶۰۰ (BackupService) اعمال می‌شود (idempotent، هر بار).
            @chmod($archiveFile, 0600);
            $archiveOk = true;
            foreach ($rows as $row) {
                if (@fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n") === false) {
                    $archiveOk = false;
                    break;
                }
            }
            fclose($handle);
            if (!$archiveOk) {
                $this->logger->error('maintenance.audit_archive_write_failed', [
                    'rows_pending' => count($rows),
                ]);
                return 0; // fail-closed: آرشیو ناقص = حذف ممنوع
            }
        }

        // 🛡️ FIX-S26A-F1: حذف «دقیقاً» همان idهایی که آرشیو شدند — نه بازهٔ
        // created_at (که بین واکشی و حذف می‌تواند رکوردهای تازه/آرشیو‌نشده را
        // قربانی کند). بدنهٔ SQL هم بدون «created_at» است تا رگرسیون پیدا باشد.
        $archivedIds = [];
        foreach ($rows as $row) {
            $id = (int)($row->id ?? 0);
            if ($id > 0) {
                $archivedIds[] = $id;
            }
        }
        if (empty($archivedIds)) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($archivedIds), '?'));
        return (int) $this->db->execute(
            "DELETE FROM audit_trail WHERE id IN ({$placeholders})",
            $archivedIds
        );
    }

    /**
     * حذف پروجکشن‌های جستجوی یتیم (رکوردهایی که موجودیت اصلی‌شان حذف شده است).
     *
     * 🛡️ FIX (S-M review round 8-e): نقشهٔ قبلی فقط ۳ نوع (user/ad/task) را
     * می‌پوشاند در حالی که نویسنده‌های واقعی پروجکشن
     * (SearchProjectionListener + BackfillSearchProjectionJob) ۲۱ نوعِ
     * entity_type می‌نویسند → پروجکشن‌های یتیمِ ۱۸ نوع بقیه هرگز پاک
     * نمی‌شدند. نقشهٔ زیر از union نوع‌های هر دو نویسنده ساخته شده و برای
     * هر نوع، جدولِ منبعِ واقعی را target می‌کند.
     *
     * نکتهٔ direct_message: نویسنده شناسه را per-owner کدگذاری می‌کند
     * (entity_id = message_id*10+1 | message_id*10+2 — برای UNIQUE(entity_type,
     * entity_id))؛ بنابراین شرط یتیم‌بودن با FLOOR(entity_id/10) به id اصلی
     * برمی‌گردد.
     */
    private function cleanOrphanedSearchProjections(): int
    {
        $entityTables = [
            // انواع میراثی (Backfill قدیم + AccountDeletionService)
            'user'           => 'users',
            'ad'             => 'ads',
            'task'           => 'ads',
            // انواع نویسندهٔ فعلی (SearchProjectionListener + BackfillSearchProjectionJob)
            'transaction'    => 'transactions',
            'withdrawal'     => 'withdrawals',
            'manual_deposit' => 'manual_deposits',
            'content'        => 'content_submissions',
            'vitrine'        => 'vitrine_listings',
            'ticket'         => 'tickets',
            'ticket_message' => 'ticket_messages',
            'direct_message' => 'direct_messages',
            'influencer'     => 'influencer_profiles',
            'prediction'     => 'prediction_games',
            'lottery'        => 'lottery_rounds',
            'investment'     => 'investments',
            'bank_card'      => 'bank_cards',
            'kyc'            => 'kyc_verifications',
            'escrow'         => 'escrow_transactions',
            'social_task'    => 'social_task_executions',
            'crypto_deposit' => 'crypto_deposits',
            'coupon'         => 'coupons',
        ];

        $deleted = 0;
        foreach ($entityTables as $entityType => $table) {
            if ($entityType === 'direct_message') {
                // entity_id کدگذاری‌شده per-owner: dm.id*10+1 یا dm.id*10+2
                $deleted += (int) $this->db->execute(
                    "DELETE sp FROM search_projections sp
                     LEFT JOIN {$table} t ON t.id = FLOOR(sp.entity_id / 10)
                     WHERE sp.entity_type = ? AND t.id IS NULL",
                    [$entityType]
                );
                continue;
            }

            $deleted += (int) $this->db->execute(
                "DELETE sp FROM search_projections sp
                 LEFT JOIN {$table} t ON sp.entity_id = t.id AND sp.entity_type = ?
                 WHERE sp.entity_type = ? AND t.id IS NULL",
                [$entityType, $entityType]
            );
        }

        return $deleted;
    }
}
