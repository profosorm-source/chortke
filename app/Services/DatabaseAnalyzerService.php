<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database;
use App\Contracts\LoggerInterface;

/**
 * DatabaseAnalyzerService - Specialized DBA and Query Analysis tools
 *
 * Extracted from PerformanceOptimizationService to adhere to SRP.
 * Focuses strictly on database health, indexing, and EXPLAIN analysis.
 */
class DatabaseAnalyzerService
{

    private float $slowQueryThreshold = 1.0;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;

    /** 🛡️ FIX-S31RR2-R: وضعیت آخرین پروبِ SHOW ENGINE INNODB STATUS (fail-visible). */
    private string $innodbStatusProbeStatus = 'unknown';
    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger
    ) {        $this->db = $db;
        $this->logger = $logger;


        $this->slowQueryThreshold = float_value(config('logging.performance.slow_query_threshold', 1.0));
    }

    /** @return list<array<string, mixed>> */
    public function getIndexRecommendations(string $table): array
    {
        try {
            $result = $this->db->query(
                "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
                 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_NAME = ? AND TABLE_SCHEMA = DATABASE()",
                [$table]
            )->fetchAll();

            $recommendations = [];
            foreach ($result as $col) {
                $columnName = $col->COLUMN_NAME;
                if (strpos($columnName, '_id') !== false) {
                    $recommendations[] = ['column' => $columnName, 'reason' => 'Foreign key', 'suggestion' => "ALTER TABLE `{$table}` ADD INDEX idx_{$columnName} (`{$columnName}`);"];
                }
                if (in_array($columnName, ['status', 'state', 'active'], true)) {
                    $recommendations[] = ['column' => $columnName, 'reason' => 'Status column', 'suggestion' => "ALTER TABLE `{$table}` ADD INDEX idx_{$columnName} (`{$columnName}`);"];
                }
                if (in_array($columnName, ['created_at', 'updated_at'], true)) {
                    $recommendations[] = ['column' => $columnName, 'reason' => 'Timestamp', 'suggestion' => "ALTER TABLE `{$table}` ADD INDEX idx_{$columnName} (`{$columnName}`);"];
                }
            }
            return $recommendations;
        } catch (\Exception $e) {
            $this->logger->error('performance.index_recommendations.failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /** @return array<string, mixed> */
    public function getConnectionStats(): array
    {
        try {
            $status = $this->db->query("SHOW STATUS LIKE 'Threads%'")->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            $stats = [];
            if (is_array($status) && count($status) > 0) {
                foreach ($status as $row) {
                    $name = $row['Variable_name'] ?? null;
                    if (is_string($name)) $stats[$name] = $row['Value'] ?? null;
                }
            }
            return $stats;
        } catch (\Exception $e) {
            $this->logger->error('performance.connection_stats.failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function getCachingRecommendations(): array
    {
        return [
            ['entity' => 'Search Results', 'ttl' => 300, 'reason' => 'Frequently searched', 'cache_key' => 'search:{module}:{hash}'],
            ['entity' => 'User Profiles', 'ttl' => 900, 'reason' => 'Accessed frequently', 'cache_key' => 'profile:user:{user_id}'],
            ['entity' => 'Settings', 'ttl' => 3600, 'reason' => 'Admin settings rarely change', 'cache_key' => 'setting:{setting_key}'],
            ['entity' => 'Statistics', 'ttl' => 600, 'reason' => 'Expensive aggregation queries', 'cache_key' => 'stat:{type}:{period}'],
            ['entity' => 'Categories/Taxonomies', 'ttl' => 86400, 'reason' => 'Static data', 'cache_key' => 'taxonomy:{type}']
        ];
    }

    /**
     * P2-8 FIX (P2 queue — subbatch-2 audit): ANALYZE/OPTIMIZE قبلاً روی «همهٔ»
     * جدول‌های دیتابیس اجرا می‌شد (۲۶۰+ جدول، از جمله جدول‌های حجیم مالی و
     * جدول‌های حساس به قفل) — OPTIMIZE جدول را قفل/بازسازی می‌کند و روی
     * production می‌تواند outage بسازد. اکنون فقط جدول‌های allowlist‌شده در
     * config (db_maintenance.analyze_optimize_allowlist) پردازش می‌شوند و
     * نام هر جدول هم مجدداً در INFORMATION_SCHEMA صحه‌گذاری می‌شود.
     */
    private const DEFAULT_MAINTENANCE_ALLOWLIST = [
        'score_events',
        'user_scores',
        'outbox_events',
        'user_sessions',
        'notifications',
        'audit_trail',
        'security_logs',
    ];

    /** @return array<string, mixed> */
    public function optimizeDatabase(): array
    {
        try {
            $allowlist = config('db_maintenance.analyze_optimize_allowlist', self::DEFAULT_MAINTENANCE_ALLOWLIST);
            $allowlist = is_array($allowlist) ? $allowlist : self::DEFAULT_MAINTENANCE_ALLOWLIST;
            $allowlist = array_values(array_filter(array_map(
                static fn ($t) => preg_match('/^[A-Za-z0-9_]+$/', (string)$t) === 1 ? (string)$t : '',
                $allowlist
            )));

            if ($allowlist === []) {
                $this->logger->warning('performance.optimization.no_allowlist', []);
                return ['ok' => true, 'optimized_tables' => [], 'count' => 0];
            }

            $placeholders = implode(',', array_fill(0, count($allowlist), '?'));
            $rows = $this->db->query(
                "SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
                $allowlist
            )->fetchAll();

            $results = [];
            foreach ($rows as $table) {
                $tableName = (string)$table->TABLE_NAME;
                $this->db->query("ANALYZE TABLE `{$tableName}`");
                $this->db->query("OPTIMIZE TABLE `{$tableName}`");
                $results[] = $tableName;
            }

            $this->logger->info('performance.database_optimized', ['tables' => count($results)]);
            return ['ok' => true, 'optimized_tables' => $results, 'count' => count($results)];
        } catch (\Exception $e) {
            $this->logger->error('performance.optimization.failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** @return list<array<string, mixed>> */
    public function getTableStats(): array
    {
        try {
            // FIX-QA2-VIEWLABEL (بچ فاز-۲ سئو، ۲۰۲۶-۱۱-۰۲ — بستن مورد معوق):
            // TABLE_TYPE هم برگردانده می‌شود تا VIEWها در نمایش «? rows ?»
            // نچاپند و به‌جایش برچسب‌دار شوند (آرایشی؛ healthCheck از قبل فقط
            // BASE TABLE را بررسی می‌کند). شمارش کل ردیف‌ها دست‌نخورده ماند تا
            // متریک مونیتورینگ (تعداد جدول) معنای قبلی خود را حفظ کند.
            $stats = $this->db->query(
                "SELECT TABLE_NAME, TABLE_TYPE, TABLE_ROWS as row_count,
                        ROUND(((data_length + index_length) / 1024 / 1024), 2) as size_mb
                 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY data_length DESC"
            )->fetchAll();

            return array_map(function ($stat) {
                return [
                    'table' => $stat->TABLE_NAME,
                    'type'  => (string)($stat->TABLE_TYPE ?? 'BASE TABLE'),
                    'rows'  => $stat->row_count,
                    'size_mb' => $stat->size_mb,
                ];
            }, $stats);
        } catch (\Exception $e) {
            $this->logger->error('performance.table_stats.failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>
     */
    public function executeWithAnalysis(string $sql, array $params = [], bool $analyze = true): array
    {
        $startTime = microtime(true);
        $stmt = $this->db->query($sql, $params);
        $results = $stmt->fetchAll(\PDO::FETCH_OBJ);
        $executionTime = microtime(true) - $startTime;

        $analysis = null;
        if ($analyze && $executionTime > $this->slowQueryThreshold) {
            $analysis = $this->analyzeQuery($sql);
        }

        return [
            'results' => $results,
            'execution_time' => $executionTime,
            'is_slow' => $executionTime > $this->slowQueryThreshold,
            'analysis' => $analysis,
        ];
    }

    /** @return array<string, mixed> */
    public function analyzeQuery(string $sql): array
    {
        try {
            if (!preg_match('/^\s*SELECT\s+/i', trim((string)$sql))) {
                return ['error' => 'EXPLAIN only works with SELECT queries', 'explain' => [], 'issues' => [], 'suggestions' => [], 'needs_optimization' => false];
            }

            // FIX-CMD024 (یافتهٔ ۰۲۴): پیش از EXPLAIN، ورودی چند‌دستوری رد می‌شود —
            // سمیکالنِ انتهایی (ترمیناتور تک‌دستور) مجاز است؛ هر سمیکالنِ دیگری که
            // بعد از حذف کامنت‌ها/لیترال‌ها باقی بماند یعنی دستور دوم (ترفند کامنت
            // مثل «; -- » هم پوشش داده می‌شود).
            $clean = trim((string)$sql);
            if ($clean !== '' && str_ends_with($clean, ';')) {
                $clean = rtrim(substr($clean, 0, -1), " \t\n\r\0\x0B");
            }
            if (str_contains($this->stripSqlCommentsAndLiterals($clean), ';')) {
                return [
                    'error' => 'multi_statement_rejected',
                    'message' => 'Only a single SELECT statement can be analyzed.',
                    'explain' => [], 'issues' => [], 'suggestions' => [], 'needs_optimization' => false,
                ];
            }

            // FIX-CMD024: گیت allowlist جدول — نام جدول‌ها از FROM/JOIN استخراج و
            // هر یک باید BASE TABLEِ موجود در دیتابیس جاری باشد؛ EXPLAIN روی
            // ورودی با جدول ناشناس/غیرواقعی fail-closed رد می‌شود.
            if (preg_match_all('/\b(?:FROM|JOIN)\s+`?(?:[A-Za-z0-9_]+`?\s*\.\s*`?)?([A-Za-z0-9_]+)`?/i', $clean, $tableMatches) === 1 && $tableMatches[1] !== []) {
                $tables = array_values(array_unique(array_map('strtolower', $tableMatches[1])));
                foreach ($tables as $tableName) {
                    $exists = $this->db->fetch(
                        "SELECT 1 FROM information_schema.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND TABLE_TYPE = 'BASE TABLE'",
                        [$tableName]
                    );
                    if (!$exists) {
                        return [
                            'error' => 'unknown_table',
                            'message' => "Table '{$tableName}' is not an existing base table in the current database.",
                            'explain' => [], 'issues' => [], 'suggestions' => [], 'needs_optimization' => false,
                        ];
                    }
                }
            }

            $stmt = $this->db->query('EXPLAIN ' . $clean);
            $explain = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            $issues = [];
            $suggestions = [];

            foreach ($explain as $row) {
                if (isset($row['type']) && $row['type'] === 'ALL') {
                    $issues[] = "Full table scan on table: {$row['table']}";
                    $suggestions[] = "Consider adding index on: {$row['table']}";
                }
                if (isset($row['Extra']) && strpos($row['Extra'], 'Using filesort') !== false) {
                    $issues[] = "Using filesort (expensive sorting)";
                    $suggestions[] = "Add index to support ORDER BY";
                }
                if (isset($row['Extra']) && strpos($row['Extra'], 'Using temporary') !== false) {
                    $issues[] = "Using temporary table";
                    $suggestions[] = "Optimize query to avoid temporary tables";
                }
                if (isset($row['rows']) && $row['rows'] > 10000) {
                    $issues[] = "Examining too many rows: {$row['rows']}";
                    $suggestions[] = "Add more specific WHERE clauses or indexes";
                }
            }

            return ['explain' => $explain, 'issues' => $issues, 'suggestions' => $suggestions, 'needs_optimization' => !empty($issues)];
        } catch (\Throwable $e) {
            return ['error' => 'analysis_failed', 'message' => $e->getMessage()];
        }
    }

    /**
     * FIX-CMD024: حذف بی‌خطر لیترال‌های رشته‌ای/کوتیشن‌دار و کامنت‌های SQL برای
     * تشخیص سمیکالنِ جداکنندهٔ دستورها — خروجی فقط برای آنالیز ساختاری است و
     * هرگز اجرا نمی‌شود.
     */
    private function stripSqlCommentsAndLiterals(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $i = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        while ($i < $len) {
            $c = $sql[$i];
            $c2 = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($inLineComment) {
                if ($c === "\n") { $inLineComment = false; $out .= $c; }
                $i++;
                continue;
            }
            if ($inBlockComment) {
                if ($c === '*' && $c2 === '/') { $inBlockComment = false; $i += 2; } else { $i++; }
                continue;
            }
            if ($inSingle) {
                if ($c === '\\') { $i += 2; continue; }
                if ($c === "'") { $inSingle = false; }
                $i++;
                continue;
            }
            if ($inDouble) {
                if ($c === '\\') { $i += 2; continue; }
                if ($c === '"') { $inDouble = false; }
                $i++;
                continue;
            }
            if ($inBacktick) {
                if ($c === '`') { $inBacktick = false; }
                $i++;
                continue;
            }
            if ($c === "'") { $inSingle = true; $out .= "''"; $i++; continue; }
            if ($c === '"') { $inDouble = true; $out .= '""'; $i++; continue; }
            if ($c === '`') { $inBacktick = true; $out .= '``'; $i++; continue; }
            if ($c === '-' && $c2 === '-') { $inLineComment = true; $i += 2; continue; }
            if ($c === '#') { $inLineComment = true; $i++; continue; }
            if ($c === '/' && $c2 === '*') { $inBlockComment = true; $i += 2; continue; }
            $out .= $c;
            $i++;
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function suggestIndexes(string $table): array
    {
        try {
            $columns = $this->db->query(
                "SELECT COLUMN_NAME, COLUMN_KEY, DATA_TYPE
                 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                [$table]
            )->fetchAll();

            $suggestions = [];
            foreach ($columns as $col) {
                $name = $col->COLUMN_NAME;
                if (in_array($name, ['created_at', 'updated_at', 'deleted_at', 'last_seen'], true)) {
                    $suggestions[] = [
                        'column' => $name,
                        'reason' => 'Timestamp/indexed audit field',
                        'suggestion' => "ALTER TABLE `{$table}` ADD INDEX idx_{$name} (`{$name}`);",
                    ];
                }

                if (strpos($name, '_id') !== false || $name === 'user_id' || $name === 'account_id') {
                    $suggestions[] = [
                        'column' => $name,
                        'reason' => 'Foreign key or lookup field',
                        'suggestion' => "ALTER TABLE `{$table}` ADD INDEX idx_{$name} (`{$name}`);",
                    ];
                }

                if (in_array($name, ['status', 'state', 'active'], true)) {
                    $suggestions[] = [
                        'column' => $name,
                        'reason' => 'Frequently filtered status field',
                        'suggestion' => "ALTER TABLE `{$table}` ADD INDEX idx_{$name} (`{$name}`);",
                    ];
                }
            }

            return array_values($suggestions);
        } catch (\Throwable $e) {
            $this->logger->error('performance.suggest_indexes.failed', ['table' => $table, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Get recent slow queries from performance_schema or slow query log.
     */
    /** @return list<array<string, mixed>> */
    public function getSlowQueries(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));

        try {
            // Optional observability probe: use PDO directly so missing
            // performance_schema grants do not get logged as application DB errors.
            $pdo = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT DIGEST_TEXT AS sql_text,
                        COUNT_STAR AS query_count,
                        ROUND(AVG_TIMER_WAIT / 1000000000, 2) AS avg_time_ms,
                        ROUND(MAX_TIMER_WAIT / 1000000000, 2) AS max_time_ms
                 FROM performance_schema.events_statements_summary_by_digest
                 WHERE DIGEST_TEXT IS NOT NULL
                   AND AVG_TIMER_WAIT > 1000000000
                 ORDER BY AVG_TIMER_WAIT DESC
                 LIMIT :limit"
            );
            $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if ($rows !== []) {
                return $rows;
            }
        } catch (\Throwable) {
            // performance_schema can be unavailable or restricted for app DB users.
        }

        // FIX-R15E: when performance_schema is unavailable or disabled, report
        // no slow queries instead of a synthetic placeholder row that made
        // /status/api permanently show slow_queries=1 (phantom signal).
        return [];
    }

    /**
     * Check for recent InnoDB deadlocks.
     */
    /** @return array<int, array<string, mixed>> */
    public function getDeadlockInfo(): array
    {
        try {
            // Optional privileged probe; use PDO directly to avoid noisy DB error logs
            // when PROCESS privilege is not granted to the application user.
            $stmt = $this->db->getPdo()->query("SHOW ENGINE INNODB STATUS");
            if ($stmt === false) {
                // 🛡️ FIX-S31RR2-R: وضعیت پروب «fail-visible» — پیش‌تر هر شکستِ
                // بی‌صدا به [] سقوط می‌کرد و پایش deadlock عملاً در استقرارِ
                // بدونِ GRANT PROCESS (PRIVILEGE سراسری است، ALL ON db.* کافی نیست)
                // همیشه صفر می‌ماند بدون هیچ نشانی برای ادمین.
                $this->innodbStatusProbeStatus = 'unavailable';
                return [];
            }
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if (empty($rows)) {
                $this->innodbStatusProbeStatus = 'unavailable';
                return [];
            }

            $status = (string)($rows[0]['Status'] ?? $rows[0]['status'] ?? '');
            $deadlocks = [];

            // Parse "LATEST DETECTED DEADLOCK" section
            if (preg_match('/LATEST DETECTED DEADLOCK\n-+\n(.*?)(?:
-+
|\z)/s', $status, $m)) {
                $deadlockTime = '';
                if (preg_match('/(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})/', $m[1], $tm)) {
                    $deadlockTime = $tm[1];
                }
                $deadlocks[] = [
                    'detected_at' => $deadlockTime ?: 'unknown',
                    'summary' => substr(explode("
", trim($m[1]))[4] ?? '', 0, 200),
                ];
            }
            $this->innodbStatusProbeStatus = 'ok';
            return $deadlocks;
        } catch (\Throwable $e) {
            $this->innodbStatusProbeStatus = $this->isProcessPrivilegeDenied($e) ? 'denied' : 'unavailable';
            return [];
        }
    }

    /**
     * 🛡️ FIX-S31RR2-R (هم‌درس N2/لبهٔ S31-03 — اثبات‌شده روی استک مرجع): مُهرِ
     * زمانی LATEST DETECTED DEADLOCK همیشه با «ساعتِ سیستمِ» DB سرِریز می‌شود
     * (آزمون زنده: حتی وقتی هر دو تراکنشِ deadlock دارِ session time_zone=+03:30
     * بودند، مهرِ UTC چاپ شد)، ولی PHP رشته را با timezone خودش (مثلاً
     * Asia/Tehran) تفسیر می‌کند ⇒ انحرافِ ۳.۵ ساعته ⇒ پنجرهٔ تازگیِ ۹۰۰ثانیه‌ایِ
     * deadlock هرگز match نمی‌شد (fresh_deadlocks همیشه ۰ = رفعِ REVIEW-N2 بی‌اثر).
     * راه‌حل: «ساعتِ دیوارِ سیستمِ DB» نمونه‌برداری می‌شود (SET time_zone=SYSTEM
     * → SELECT NOW() → بازیابی tz جلسه)؛ مقایسهٔ مهر با همین نمونه هر دو را با
     * همان خطای تفسیرِ PHP می‌خواند ⇒ خطا حذف می‌شود و نتیجه دقیق است —
     * مستقل از tz سیستم DB و tz PHP.
     */
    public function getSystemClockNow(): ?string
    {
        try {
            $pdo = $this->db->getPdo();
            $saved = $pdo->query("SELECT @@session.time_zone")->fetchColumn();
            if (!is_string($saved) || $saved === '') {
                return null;
            }
            // توجه: PDO::exec برای SET صفر برمی‌گرداند (موفقیت، بدون ردیفِ اثرگرفته)
            if ($pdo->exec("SET SESSION time_zone = 'SYSTEM'") === false) {
                return null;
            }
            try {
                $now = $pdo->query("SELECT NOW()")->fetchColumn();
            } finally {
                // بازیابی tz جلسهٔ اپ — قفلِ سه‌مرحله‌ای هرگز جلسهٔ مشترک را آلوده نمی‌کند
                try { $pdo->exec("SET SESSION time_zone = " . $pdo->quote($saved)); } catch (\Throwable) {}
            }
            return is_string($now) && $now !== '' ? $now : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 🛡️ FIX-S31RR2-R: وضعیت آخرین پروبِ INNODB STATUS — 'unknown' (هنوز پروب
     * نشده)، 'ok' (خوانده شد)، 'denied' (PRIVILEGE PROCESS ندارد — سیگنال
     * deadlock برای readiness نامرئی است)، 'unavailable' (خطای دیگر/فقط در
     * استقرارهای خاص).
     */
    public function getInnodbStatusProbeStatus(): string
    {
        return $this->innodbStatusProbeStatus;
    }

    /** @param \Throwable $e */
    private function isProcessPrivilegeDenied(\Throwable $e): bool
    {
        if ($e instanceof \PDOException) {
            $driverCode = isset($e->errorInfo[1]) && is_int($e->errorInfo[1]) ? $e->errorInfo[1] : 0;
            if ($driverCode === 1227) {
                return true;
            }
            $sqlState = (string)$e->getCode();
            if ($sqlState === '42000' && str_contains($e->getMessage(), 'PROCESS')) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    public function healthCheck(): array
    {
        $issues = [];
        $recommendations = [];
        try {
            // FIX-PRE-4 (health): «SHOW TABLES» در MySQL/MariaDB VIEWها را هم
            // برمی‌گرداند؛ VIEW هیچ‌گاه PRIMARY KEY ندارد → روی هر schemaٔ سالمِ
            // دارای VIEW (اینجا: tasks، task_stats_view، v_fraud_*) healthCheck
            // «healthy=false» با issues/توصیه‌های کاذبِ «no primary key» صادر
            // می‌کرد و db:analyze health روی دیتابیسِ تازه‌مهاجرت‌شده «NEEDS
            // ATTENTION» چاپ می‌کرد. فقط TABLEهای پایه (BASE TABLE) بررسی می‌شوند.
            $tables = $this->db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN) ?: [];
            if (is_array($tables) && count($tables) > 0) {
                foreach ($tables as $table) {
                    $tableName = is_string($table) ? $table : '';
                    if ($tableName === '') continue;
                    $keys = $this->db->query("SHOW KEYS FROM `{$tableName}` WHERE Key_name = 'PRIMARY'")->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                    if (empty($keys)) {
                        $issues[] = "Table `{$tableName}` has no primary key";
                        $recommendations[] = "Add primary key to `{$tableName}`";
                    }
                }
            }
            // FIX-PRE-4 (ادامه): همان فیلتر TABLE_TYPE برای جدول‌های بزرگ و MyISAM —
            // VIEWها در شمارش نیفتند و گزارش موتور/ایندکس فقط برای TABLE پایه معنا دارد.
            $largeTables = $this->db->query("SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_ROWS > 10000")->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($largeTables as $tableInfo) {
                $indexes = $this->db->query("SHOW INDEXES FROM `{$tableInfo['TABLE_NAME']}`")->fetchAll(\PDO::FETCH_ASSOC);
                if (count($indexes) <= 1) {
                    $issues[] = "Large table `{$tableInfo['TABLE_NAME']}` ({$tableInfo['TABLE_ROWS']} rows) has minimal indexing";
                }
            }
            $myisamTables = $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE = 'MyISAM'")->fetchAll(\PDO::FETCH_COLUMN);
            if (!empty($myisamTables)) {
                $issues[] = "Found MyISAM tables: " . implode(', ', $myisamTables);
            }
        } catch (\Throwable $e) {
            $issues[] = "Health check failed: " . $e->getMessage();
        }
        return ['healthy' => empty($issues), 'issues' => $issues, 'recommendations' => $recommendations, 'checked_at' => date('Y-m-d H:i:s')];
    }
}