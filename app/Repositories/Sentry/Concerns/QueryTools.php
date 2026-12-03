<?php

declare(strict_types=1);

namespace App\Repositories\Sentry\Concerns;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): ابزارهای کوئری اشتراکی مخزن‌های Sentry — عیناً و
 * byte-identical از App\Models\SentryModel (FIX-CFG073 / FIX-X206 / FIX-X207) به این
 * trait منتقل شد.
 *
 * قرارداد کلاس میزبان (properties the consuming class owns): کلاسی که این trait را
 * استفاده می‌کند باید این دو پراپرتی را تعریف و در constructor مقداردهی کند:
 *   private \Core\Database $db;
 *   private \App\Contracts\LoggerInterface $logger;
 */
trait QueryTools
{
    /**
     * FIX-CFG073 (یافتهٔ ۰۷۳): سفیدلیست (جدول، شرط WHERE) برای شمارش — همان جفت‌های
     * ثابتی که LogController استفاده می‌کند. هر رشتهٔ WHERE خارج از این نقشه
     * fail-closed رد می‌شود (قبلاً هر رشتهٔ دلخواهِ فراخوان مستقیم در SQL جاسوئی می‌شد).
     */
    private const COUNTABLE_TABLES = [
        'sentry_issues' => ['1=1', "level IN ('critical','fatal')"],
        'system_alerts' => ['1=1', 'is_active = 1'],
        'performance_logs' => ['1=1', "metric = 'request_duration_ms' AND CAST(value AS DECIMAL(14,3)) > 1000 AND created_at >= NOW() - INTERVAL 1 DAY"],
    ];

    /**
     * FIX-CFG073: سفیدلیست (جدول، ستون‌های عددی) برای میانگین‌گیری.
     */
    private const AVG_TABLE_COLUMNS = [
        'performance_logs' => ['duration_ms', 'duration', 'value'],
    ];

    /**
     * 🔧 FIX-S31-43: escape کاراکترهای wildcard برای LIKE — % و _ و بک‌اسلشِ
     * ورودی کاربر باید به شکل literal تفسیر شوند (هم‌خانواده با ESCAPE '\\\\'
     * در buildAuditWhere). بدون این، جست‌وجوی «100%» همهٔ ردیف‌ها را می‌گرفت.
     */
    private function escapeLike(string $value): string
    {
        $escaped = str_replace('\\', '\\\\', $value);
        $escaped = str_replace('%', '\\%', $escaped);
        return str_replace('_', '\\_', $escaped);
    }

    /**
     * آخرین اجرای cron job (heartbeat)
     */
    public function getLastCronRun(): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT created_at FROM activity_logs WHERE action = 'cron' ORDER BY id DESC LIMIT 1"
        );
    }

    // --- BUGFIX-CTRL-RAW-SQL-2026-06: Methods moved from LogController ---

    public function checkTableExists(string $table): bool
    {
        try {
            return (bool)$this->db->fetch('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]);
        } catch (\Throwable) { return false; }
    }

    public function countTableRows(string $table, string $where = '1=1'): int
    {
        // FIX-CFG073 (یافتهٔ ۰۷۳): امضای قدیمی هر رشته‌ای را به‌عنوان WHERE/جدول
        // می‌پذیرفت و مستقیم در SQL جاسوئی می‌کرد. اکنون (جدول، شرط) باید هر دو در
        // سفیدلیست COUNTABLE_TABLES باشند — هر چیز دیگری fail-closed با 0 و لاگ رد می‌شود.
        $allowedWhere = self::COUNTABLE_TABLES[$table] ?? null;
        if ($allowedWhere === null || !in_array($where, $allowedWhere, true)) {
            $this->logger->warning('sentry.logs.count_refused', ['table' => $table]);
            return 0;
        }
        if (!$this->checkTableExists($table)) return 0;
        try {
            $row = $this->db->fetch("SELECT COUNT(*) AS c FROM `{$table}` WHERE {$where}");
            return (int)($row->c ?? 0);
        } catch (\Throwable) { return 0; }
    }

    public function avgTableColumn(string $table, string $column): float
    {
        // FIX-CFG073: شناسه‌های جدول/ستون فقط از سفیدلیست AVG_TABLE_COLUMNS —
        // خارج از آن fail-closed با 0.0 (الگوی همان getDailyAvgSeries).
        $allowedColumns = self::AVG_TABLE_COLUMNS[$table] ?? null;
        if ($allowedColumns === null || !in_array($column, $allowedColumns, true)) {
            $this->logger->warning('sentry.logs.avg_refused', ['table' => $table, 'column' => $column]);
            return 0.0;
        }
        if (!$this->checkTableExists($table)) return 0.0;
        try {
            $row = $this->db->fetch("SELECT COALESCE(AVG(`{$column}`),0) AS a FROM `{$table}`");
            return (float)($row->a ?? 0);
        } catch (\Throwable) { return 0.0; }
    }

    /**
     * FIX-X207: میانگین واقعی یک متریک عددی از ستون value (اسکیمای دوگانهٔ performance_logs —
     * duration_ms همیشه NULL است؛ دادهٔ واقعی در value با metric مشخص ذخیره می‌شود).
     * پنجرهٔ ۲۴ ساعت: میانگینِ تازه و قابل‌اقدام، نه رقیق‌شده با رژیم‌های کهنه.
     */
    public function avgMetricValue(string $metric, int $hours = 24): float
    {
        if (!$this->checkTableExists('performance_logs')) return 0.0;
        // FIX-CFG073: پنجرهٔ زمانی پارامترسازی شد (قبلاً {$hours} مستقیم در SQL
        // جاسوئی می‌شد) و با سقف منطقی مهار می‌شود.
        $hours = max(1, min(720, (int)$hours));
        try {
            $row = $this->db->fetch(
                "SELECT COALESCE(AVG(CAST(value AS DECIMAL(14,3))),0) AS a
                 FROM performance_logs
                 WHERE metric = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)",
                [$metric, $hours]
            );
            return round((float)($row->a ?? 0), 1);
        } catch (\Throwable) { return 0.0; }
    }

    /**
     * FIX-X206 (راند ۵۵): سری روزانهٔ شمارش برای نمودارهای داشبورد لاگ‌ها.
     * خروجی همیشه «آرایهٔ کامل N روز» است (روز بی‌داده = صفر) تا Chart.js منحنی پیوسته بکشد.
     * جدول از سفیدلیست بسته می‌آید (SQL-injection-safe identifier).
     *
     * @return array<int, array{date: string, count: int}>
     */
    public function getDailyCountSeries(string $table, int $days): array
    {
        $allowed = ['error_logs', 'activity_logs', 'system_alerts', 'performance_logs'];
        if (!in_array($table, $allowed, true) || $days < 1) return [];
        if (!$this->checkTableExists($table)) return $this->fillDailyCountDays([], $days);
        try {
            $since = date('Y-m-d 00:00:00', (int)strtotime('-' . ($days - 1) . ' days'));
            $rows = $this->db->fetchAll(
                "SELECT DATE(created_at) AS d, COUNT(*) AS c FROM `{$table}` WHERE created_at >= ? GROUP BY DATE(created_at) ORDER BY d",
                [$since]
            );
            $map = [];
            foreach ($rows as $r) {
                $map[substr((string)$r->d, 0, 10)] = (int)$r->c;
            }
            return $this->fillDailyCountDays($map, $days);
        } catch (\Throwable) { return $this->fillDailyCountDays([], $days); }
    }

    /**
     * FIX-X206: سری روزانهٔ میانگین یک ستون عددی (مثلاً value) برای نمودار عملکرد.
     * جدول/ستون از سفیدلیست بسته می‌آیند؛ $metric اختیاری برای فیلتر ردیفِ metric مشخص.
     * نکتهٔ دادهٔ واقعی (راند ۵۵): performance_logs.duration_ms هرگز پُر نمی‌شود —
     * مدت‌زمان درست در ستون value با metric='request_duration_ms' است.
     *
     * @return array<int, array{date: string, avg_time: float}>
     */
    public function getDailyAvgSeries(string $table, string $column, int $days, ?string $metric = null): array
    {
        $allowedTables = ['performance_logs'];
        $allowedCols = ['duration_ms', 'duration', 'value'];
        $allowedMetrics = ['request_duration_ms', 'request_failure'];
        if (!in_array($table, $allowedTables, true) || !in_array($column, $allowedCols, true) || $days < 1) return [];
        if ($metric !== null && !in_array($metric, $allowedMetrics, true)) return [];
        if (!$this->checkTableExists($table)) return $this->fillDailyAvgDays([], $days);
        try {
            $since = date('Y-m-d 00:00:00', (int)strtotime('-' . ($days - 1) . ' days'));
            $whereMetric = $metric !== null ? " AND metric = ?" : "";
            // ترتیب placeholderها: اول created_at >= ?، بعد metric = ?
            $args = $metric !== null ? [$since, $metric] : [$since];
            $rows = $this->db->fetchAll(
                "SELECT DATE(created_at) AS d, ROUND(AVG(CAST(`{$column}` AS DOUBLE)),2) AS v FROM `{$table}` WHERE created_at >= ? AND `{$column}` IS NOT NULL{$whereMetric} GROUP BY DATE(created_at) ORDER BY d",
                $args
            );
            $map = [];
            foreach ($rows as $r) {
                $map[substr((string)$r->d, 0, 10)] = (float)$r->v;
            }
            return $this->fillDailyAvgDays($map, $days);
        } catch (\Throwable) { return $this->fillDailyAvgDays([], $days); }
    }

    /**
     * FIX-X206: پرکردن روزهای بی‌داده با صفر (کلید = تاریخ شمسی‌ناپذیر ISO).
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, int> $map
     * @return list<array{date: string, count: int}>
     */
    private function fillDailyCountDays(array $map, int $days): array
    {
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', (int)strtotime('-' . $i . ' days'));
            $out[] = ['date' => $d, 'count' => $map[$d] ?? 0];
        }
        return $out;
    }

    /**
     * FIX-X206: پرکردن روزهای بی‌داده با ۰.۰ برای میانگین.
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, float> $map
     * @return list<array{date: string, avg_time: float}>
     */
    private function fillDailyAvgDays(array $map, int $days): array
    {
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', (int)strtotime('-' . $i . ' days'));
            $out[] = ['date' => $d, 'avg_time' => $map[$d] ?? 0.0];
        }
        return $out;
    }
}
