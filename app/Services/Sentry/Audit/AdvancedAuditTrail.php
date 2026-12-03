<?php

declare(strict_types=1);

namespace App\Services\Sentry\Audit;

use App\Models\SentryModel;
use Core\Logger;
use App\Services\AuditTrail;
use Core\Session;

/**
 * 📋 AdvancedAuditTrail - سیستم پیشرفته Audit Trail
 */
class AdvancedAuditTrail
{
    /** @var array<string, mixed> */
    private array $config = [
        'retention_days' => 90,
        'batch_size' => 100,
        'enable_compression' => true,
        // Bound one retention run; never let a cron invocation drain an unbounded table.
        'archive_max_batches' => 10,
    ];

    private SentryModel $model;
    private Logger $logger;
    private AuditTrail $auditTrail;
    private Session $session;
    private \Core\PathResolver $paths;
    /** @param array<string, mixed> $config */
    public function __construct(
        SentryModel $model,
        Logger $logger,
        AuditTrail $auditTrail,
        Session $session,
        \Core\PathResolver $paths,
        array $config = []
    ) {        $this->model = $model;
        $this->logger = $logger;
        $this->auditTrail = $auditTrail;
        $this->session = $session;
        $this->paths = $paths;

        $this->config = array_merge($this->config, $config);
    }

    /**
     * 📝 Record Event
     *
     * FIX-R36-W3 (F-A10-13) — design note (describe-only per audit): integrity of
     * live audit_trail rows currently rests on export-time SHA-256 sidecars (AU4)
     * and checksummed archive batches (FIX-S27B-F12); an in-place UPDATE of a live
     * row is undetectable. A per-record tamper-evidence chain would be:
     *   record_hash = HMAC(chain_key, prev_hash || canonical_json(payload))
     * written on every insert (new nullable columns record_hash/prev_hash — a
     * schema decision), verified asynchronously by a cron sweep, with the chain
     * key held outside the app DB (env/secret store) and periodic anchor
     * checkpoints exported off-host. Deliberately NOT implemented in this P3
     * surgical wave: it needs a schema migration + key-management decision +
     * backfill policy for existing rows. Export/archive integrity (AU4 +
     * FIX-S27B-F12) remains the active tamper-evidence layer today.
     */
    /** @param array<string, mixed> $context */
    public function record(string $event, ?int $userId = null, array $context = [], ?int $actorId = null, string $category = 'general'): void
    {
        try {
            $enrichedContext = $this->enrichContext($context);
            if ($actorId === null) {
                $actorId = $this->detectActor();
            }

            $this->auditTrail->record($event, $userId, array_merge($enrichedContext, ['category' => $category]), $actorId);
        } catch (\Throwable $e) {
            $this->logger->error('sentry.advanced_audit.record.failed', ['channel' => 'sentry', 'event' => $event, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 🔍 Advanced Search
     */
    /** @param array<string, mixed> $filters
     *  @return array<string, mixed> */
    public function search(array $filters): array
    {
        // AU3: Explicit whitelist of permitted filter vectors to fully defeat arbitrary SQL Injection fields
        $allowedKeys = ['user_id', 'event', 'category', 'date_from', 'date_to', 'ip_address', 'context_search', 'page', 'per_page'];
        $filters = array_intersect_key($filters, array_flip($allowedKeys));

        // FIX-CFG070 (یافتهٔ ۰۷۰): ساخت WHERE از رشته‌های فراخوان به مخزن منتقل شد.
        // قبلاً همین‌جا رشتهٔ WHERE ساخته و به getAuditCount/searchAuditRecords
        // پاس می‌شد (امضای «string $where» = دروازهٔ SQL برای هر مصرف‌کنندهٔ آینده).
        // اکنون فقط فیلترهای ساخت‌یافته پاس می‌شوند و مخزن با قطعات SQL ثابت +
        // پارامترسازی + allowlist کلیدها می‌سازد (نگاشت به قطعات همان نگاشت قبلی است).
        $page = (int)(is_numeric($filters['page'] ?? null) ? $filters['page'] : 1);
        $perPage = (int)(is_numeric($filters['per_page'] ?? null) ? $filters['per_page'] : 50);
        // 🛡️ FIX-R31R2 (پایین — دفاع در سرویس): per_page=0 قبلاً ⇒ تقسیم بر صفر
        // در ceil($total/$perPage) و page=0/منفی ⇒ OFFSET منفی ⇒ خطای SQL.
        // کنترلرها clamp می‌کنند ولی سرویس API عمومی است — خودش باید
        // خود-دفاع کند (هم‌الگوی searchAuditRecords در مخزن).
        $perPage = min(500, max(1, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        unset($filters['page'], $filters['per_page']);

        $total = $this->model->getAuditCount($filters);
        $records = $this->model->searchAuditRecords($filters, $perPage, $offset);

        return [
            'records' => $records,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => ceil($total / $perPage),
        ];
    }

    /**
     * 📊 Generate Compliance Report
     */
    /** @return array<string, mixed> */
    public function generateComplianceReport(string $startDate, string $endDate, string $type = 'full'): array
    {
        $report = [
            'period' => ['start' => $startDate, 'end' => $endDate],
            'generated_at' => date('Y-m-d H:i:s'),
            'type' => $type,
        ];

        $report['summary'] = $this->getReportSummary($startDate, $endDate);
        $report['by_category'] = $this->model->getAuditEventsByCategory($startDate, $endDate);
        $report['critical_events'] = $this->getCriticalEvents($startDate, $endDate);

        if ($type === 'full' || $type === 'user_activity') {
            $report['user_activity'] = $this->model->getAuditUserActivity($startDate, $endDate);
        }

        if ($type === 'full' || $type === 'access_patterns') {
            $report['access_patterns'] = $this->model->getAuditAccessPatterns($startDate, $endDate);
        }

        if ($type === 'full' || $type === 'security') {
            $report['failed_operations'] = $this->model->getAuditFailedOperations($startDate, $endDate);
        }

        return $report;
    }

    /**
     * 💾 Export to CSV
     */
    /** @param array<string, mixed> $filters */
    public function exportToCSV(array $filters, string $filename): string
    {
        // AU1: Sanitize input to block directory traversal & restrict path disclosure
        $filename = basename($filename);
        $filename = preg_replace('/[^A-Za-z0-9_\-\.]/', '', $filename);
        if (empty($filename)) {
            $filename = 'audit_export_' . date('YmdHis') . '.csv';
        }
        if (!str_ends_with(strtolower((string)$filename), '.csv')) {
            $filename .= '.csv';
        }

        $path = $this->paths->storage('exports/' . $filename);
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true);

        $csv = fopen($path, 'w');
        if ($csv === false) {
            throw new \RuntimeException('Unable to open audit export file for writing.');
        }
        // 🛡️ FIX-S31R3 (یافتهٔ تست مرورگر واقعی): PHP 8.4 پارامتر $escape را
        // بدون مقدار explicit Deprecated می‌کند و هشدار به استریم CSV نشت می‌کرد
        // (نمایش در فایل خروجی ادمین). مقدار '\' = همان رفتار بایت-به-بایت قدیمی
        // (سازگاری checksum sha256 — الگوی AnalyticsExporter/ExportService).
        fputcsv($csv, ['ID', 'Event', 'Category', 'User', 'Actor', 'IP Address', 'Created At', 'Context'], ',', '"', '\\');

        // AU2: Execute incremental retrieval batches to suppress OOM overflows under 10,000 record loads
        $page = 1;
        $perPage = 500;
        $totalLimit = 10000;
        $fetchedCount = 0;

        do {
            $batchFilters = array_merge($filters, ['page' => $page, 'per_page' => $perPage]);
            $data = $this->search($batchFilters);

            if (empty($data['records'])) {
                break;
            }

            /** @var list<\stdClass> $records */
            $records = $data['records'];
            foreach ($records as $record) {
                // FIX-R15C (H-20): audit_trail ستون category ندارد — category درون
                // context JSON است (همان مپینگ فیلتر search). قبلاً $record->category
                // undefined property warning + ستون خالی می‌داد.
                $ctxRaw = json_decode((string)$record->context, true);
                $category = is_array($ctxRaw) ? str_value($ctxRaw['category'] ?? '') : '';
                $row = array_map([$this, 'csvSafeValue'], [
                    $record->id,
                    $record->event,
                    $category,
                    $record->user_email ?? '-',
                    $record->actor_email ?? '-',
                    $record->ip_address ?? '-',
                    $record->created_at,
                    $record->context
                ]);
                // 🛡️ FIX-S31R3: $escape صریح — همان دلیل سربرگ بالا (Deprecated PHP 8.4).
                fputcsv($csv, $row, ',', '"', '\\');
                $fetchedCount++;
            }

            $page++;
            $hasMore = $fetchedCount < $data['total'] && $fetchedCount < $totalLimit && count($records) === $perPage;
        } while ($hasMore);

        fclose($csv);

        // AU4: Compute SHA-256 integrity checksums on output export resources
        // 🛡️ FIX-R31R2 (پایین): خواندن برگشتی به‌صورت chunk های ۱ مگابایتی
        // (hash_init + fread + hash_update) — قبلاً کل فایل تا ۱۰k رکورد با
        // file_get_contents یکجا در حافظه بار می‌شد. عدد نتیجه با روش قبلی
        // بیت‌به‌بیت یکسان است (هش دقیقاً روی بایت‌های فایل نهایی محاسبه می‌شود
        // — fputcsv ممکن است مقادیر را quote کند، پس هشِ رجی-محور معتبر نبود).
        $hashCtx = hash_init('sha256');
        $reader = fopen($path, 'rb');
        if ($reader === false) {
            throw new \RuntimeException("Unable to re-open audit export for checksum: {$path}");
        }
        while (($chunk = fread($reader, 1048576)) !== false) {
            if ($chunk === '') {
                break;
            }
            hash_update($hashCtx, $chunk);
        }
        fclose($reader);
        $checksum = hash_final($hashCtx);
        file_put_contents($path . '.sha256', $checksum);

        return $path;
    }

    /**
     * 🛡️ FIX-R31R2 (RV-10 — تکمیل رفع ناقص): استریم دانلود + پاکسازی کپسوله در
     * لایهٔ سرویس. قبلاً unlink فقط در SentryAdminController::exportAudit بود و
     * exportToCSV خودش فقط فایل می‌ساخت ⇒ هر فراخوان‌کنندهٔ آینده (مثلاً کرون)
     * بدون آن بلوک، CSV پُرPII را برای همیشه در storage/exports می‌گذاشت.
     * حالا ساخت + استریم + حذفِ تضمینی (finally) در یک واحد است.
     *
     * @param array<string, mixed> $filters
     */
    public function streamExportToClient(array $filters, string $filename): void
    {
        $path = $this->exportToCSV($filters, $filename);
        $safeName = basename($path);
        try {
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $safeName . '"');
            $size = @filesize($path);
            if ($size !== false && $size !== 0) {
                header('Content-Length: ' . (string)$size);
            }
            readfile($path);
        } finally {
            // فایل خروجی پس از استریم حذف می‌شود — فایل موقتِ همین دانلود است؛
            // CSV حاوی ایمیل/IP/context کاربران است (checksum AU4 پیش از حذف
            // معتبر و در سمت این درخواست محاسبه/ارسال شده است).
            @unlink($path);
            @unlink($path . '.sha256');
        }
        exit;
    }

    private function csvSafeValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            $text = (string)$value;
        } else {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
            $text = is_string($encoded) ? $encoded : '';
        }

        return preg_match('/^[=+\-@]/', $text) === 1 ? "'{$text}" : $text;
    }

    /**
     * 🗑️ Data Retention
     *
     * FIX-S27B-F12: ساختار قبلی fail-open بود — آرشیو در try/catch بی‌صدا
     * بلعیده می‌شد و سپس deleteOldAuditRecords(cutoff) بی‌قید و شرط صدا زده
     * می‌شد؛ اگر روزی حذف فیزیکی فعال می‌شد، شکست آرشیو (disk full/permission)
     * = حذفِ بی‌آرشیو می‌شد (همان کلاس S26A-F1). همچنین آرشیو فقط LIMIT 1000
     * اولین بچ را می‌گرفت ولی «Archived N records» لاگ می‌کرد.
     * اکنون fail-closed (الگوی FIX-S26-P1-1): حذف فقط id-محور و فقط پس از
     * آرشیوِ کاملِ همان batch؛ شکست هر مرحله = صفر حذف و خروج 0.
     */
    public function cleanupOldRecords(): int
    {
        try {
            $retentionDays = int_value($this->config['retention_days'], 90);
            // 🛡️ FIX-R31R2 (مهاجر نه‌فعال): کف سنی حذف (AUDIT_DELETE_MIN_AGE_DAYS=30
            // در SentryModel) پابرجاست؛ اگر retention_days < 30 پیکربندی شود،
            // deleteAuditRecordsByIds همهٔ ردیف‌های batch را رد می‌کند ⇒ mismatch
            // throw — ولی فایل آرشیو قبلاً نوشته شده ⇒ هر اجرای کرون همان ردیف‌ها
            // را در فایلِ زمان‌دار جدید آرشیو می‌کرد (انباشت دیسک). کلمپ مؤثر +
            // warning یک‌بار-در-اجر؛ رفتار پیش‌فرض (90 روز) دست‌نخورده.
            $effectiveDays = max(30, $retentionDays);
            if ($effectiveDays !== $retentionDays) {
                $this->logger->warning('sentry.audit.retention_below_min_age_clamped', [
                    'configured' => $retentionDays,
                    'effective'  => $effectiveDays,
                    'min_age'    => 30,
                ]);
            }
            $cutoffTimestamp = strtotime('-' . $effectiveDays . ' days');
            if ($cutoffTimestamp === false) {
                throw new \RuntimeException('Unable to calculate audit retention cutoff.');
            }
            $cutoffDate = date('Y-m-d', $cutoffTimestamp);

            // fail-closed: بدون آرشیو فعال، حذفی در کار نیست (retention بدون
            // archive = حذف کورکورانه — دقیقاً الگویی که باید نباشد).
            if (empty($this->config['enable_compression'])) {
                $this->logger->error('sentry.audit.cleanup_skipped_archive_disabled', ['cutoff' => $cutoffDate]);
                return 0;
            }

            return $this->archiveOldRecords($cutoffDate);
        } catch (\Throwable $e) {
            // fail-closed: شکست آرشیو/حذف = صفر حذف (داده سر جایش می‌ماند)
            $this->logger->error('Cleanup failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * آرشیو batch‌به‌batch تا خالی شدن + حذف id-محور همان batch.
     *
     * FIX-S27B-F12: هر batch در فایل زمان‌دار مستقل (بدون بازنویسی فایلِ
     * هم‌روز) با checksum SHA-256 نوشته می‌شود و فقط پس از موفقیت نوشتن،
     * دقیقاً همان idهای آرشیوشده حذف می‌شوند. خروجی = تعداد واقعی حذف‌شده.
     *
     * @throws \RuntimeException روی هر شکست نوشتن/حذف (fail-closed)
     */
    private function archiveOldRecords(string $cutoffDate): int
    {
        $deletedTotal = 0;
        $batchNo = 0;
        $maxBatches = max(1, int_value($this->config['archive_max_batches'] ?? 10));

        while (true) {
            if ($batchNo >= $maxBatches) {
                $this->logger->warning('sentry.audit.archive_batch_limit_reached', [
                    'max_batches' => $maxBatches,
                    'deleted' => $deletedTotal,
                ]);
                break;
            }

            $oldRecords = $this->model->getOldAuditRecords($cutoffDate);
            if ($oldRecords === []) {
                break;
            }

            $batchIds = [];
            foreach ($oldRecords as $record) {
                $id = (int)($record->id ?? 0);
                if ($id > 0) {
                    $batchIds[] = $id;
                }
            }
            if ($batchIds === []) {
                // ردیف بدون id — حذف کورکورانه ممنوع؛ چرخه را با خطا می‌بندیم
                throw new \RuntimeException('Audit retention batch contained rows without usable id.');
            }
            $batchNo++;

            $archiveFile = 'audit_archive_' . date('Y-m-d') . '_' . sprintf('%04d', $batchNo) . '_' . bin2hex(random_bytes(4)) . '.json.gz';
            $archivePath = $this->paths->storage('archives/' . $archiveFile);

            $json = (string)json_encode($oldRecords, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $compressed = gzencode($json, 9);
            if ($compressed === false) {
                throw new \RuntimeException('Audit archive compression failed.');
            }

            if (!is_dir(dirname($archivePath))) {
                mkdir(dirname($archivePath), 0755, true);
            }
            if (file_put_contents($archivePath, $compressed) === false) {
                throw new \RuntimeException("Unable to write audit archive: {$archivePath}");
            }

            // AU4: checksum SHA-256 از payload فشردهٔ همین batch
            $checksum = hash('sha256', $compressed ?: '');
            if (file_put_contents($archivePath . '.sha256', $checksum . "\n") === false) {
                throw new \RuntimeException("Unable to write audit archive checksum: {$archivePath}.sha256");
            }

            // حذف فقط id-محور و فقط ردیف‌هایی که همین حالا آرشیو + checksum شدند
            $deleted = $this->model->deleteAuditRecordsByIds($batchIds);
            if ($deleted !== count($batchIds)) {
                throw new \RuntimeException("Audit retention mismatch: archived " . count($batchIds) . " but deleted {$deleted}.");
            }
            $deletedTotal += $deleted;

            if (count($oldRecords) < 1000) {
                break; // آخرین بچ جزئی
            }
        }

        if ($deletedTotal > 0) {
            $this->logger->info("Archived and removed {$deletedTotal} old audit records in {$batchNo} batch(es) with checksum validation");
        }
        return $deletedTotal;
    }

    /** @return array<string, mixed> */
    public function compareChanges(int $recordId1, int $recordId2): array
    {
        $record1 = $this->model->getAuditRecordById($recordId1);
        $record2 = $this->model->getAuditRecordById($recordId2);

        if (!$record1 || !$record2) return ['error' => 'Records not found'];

        $context1Raw = json_decode((string)$record1->context, true);
        $context2Raw = json_decode((string)$record2->context, true);
        $context1 = is_array($context1Raw) ? $context1Raw : [];
        $context2 = is_array($context2Raw) ? $context2Raw : [];

        return [
            'record1' => ['id' => $record1->id, 'event' => $record1->event, 'created_at' => $record1->created_at],
            'record2' => ['id' => $record2->id, 'event' => $record2->event, 'created_at' => $record2->created_at],
            'changes' => $this->arrayDiff($context1, $context2),
        ];
    }

    /** @return list<\stdClass> */
    public function getActivityTimeline(int $userId, int $days = 30): array
    {
        return $this->model->getActivityTimeline($userId, $days);
    }

    /** @param array<string, mixed> $context
     *  @return array<string, mixed> */
    private function enrichContext(array $context): array
    {
        return array_merge($context, [
            // AU5: Defeat sequential microtime identifier collisions under mass parallelism by injecting random byte suffixes
            '_timestamp' => sprintf('%0.6f', microtime(true)) . '-' . bin2hex(random_bytes(4)),
            '_server_time' => date('Y-m-d H:i:s'),
            '_request_id' => app()->request->header('x-request-id') ?? bin2hex(random_bytes(8)),
        ]);
    }

    private function detectActor(): ?int
    {
        try {
            $uid = $this->session->get('user_id');
            return $uid !== null && is_numeric($uid) ? (int)$uid : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $old
     *  @param array<string, mixed> $new
     *  @return array<string, mixed> */
    private function arrayDiff(array $old, array $new): array
    {
        $changes = [];
        foreach ((array)$new as $key => $value) {
            if (!isset($old[$key])) $changes[$key] = ['added' => $value];
            elseif ($old[$key] !== $value) $changes[$key] = ['from' => $old[$key], 'to' => $value];
        }
        foreach ((array)$old as $key => $value) {
            if (!isset($new[$key])) $changes[$key] = ['removed' => $value];
        }
        return $changes;
    }

    /** @return array<string, mixed> */
    private function getReportSummary(string $start, string $end): array
    {
        $stats = $this->model->getAuditReportSummary($start, $end);
        return [
            'total_events' => (int)($stats->total_events ?? 0),
            'unique_users' => (int)($stats->unique_users ?? 0),
            'unique_categories' => (int)($stats->unique_categories ?? 0),
        ];
    }

    /** @return list<\stdClass> */
    private function getCriticalEvents(string $start, string $end): array
    {
        // 🛡️ FIX-S31-14: نام‌های واقعیِ ثبت‌شده در دفتر (جستجوی سراسری کد) —
        // قبلاً شش نام خیالی (user.deleted، admin.role_changed، security.breach،
        // payment.failed، data.exported، admin.impersonate) فیلتر می‌شد که هیچ
        // کدی ثبت نمی‌کرد ⇒ critical_events گزارش انطباق همیشه خالی بود.
        $criticalEvents = [
            'account.deleted',
            'role_granted',
            'role_revoked',
            'admin.user_banned',
            'admin.user_warned',
            'fraud.user_suspended',
            'fraud.user_unsuspended',
            'fraud.flags_cleared',
            'system.solvency_alert',
            'oauth.facebook.ip_mismatch_blocked',
            'oauth.google.ip_mismatch_blocked',
        ];
        return $this->model->getAuditCriticalEvents($criticalEvents, $start, $end);
    }
}
