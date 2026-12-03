<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Contracts\Sentry\SentryPerformanceRepositoryInterface;
use App\Repositories\Sentry\Concerns\ResolvesRequestId;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Performance Monitoring — تمام متدها
 * عیناً و byte-identical از App\Models\SentryModel منتقل شده‌اند.
 *
 * Consumers: SentryPerformanceMonitor، DashboardService، TrendAnalyzer
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryPerformanceRepository implements SentryPerformanceRepositoryInterface
{
    use ResolvesRequestId;

    private Database $db;
    private LoggerInterface $logger;

    /** 🛡️ T32-4: همان وابستگی‌های SentryModel — requestId برای storePerformanceTransaction. */
    public function __construct(Database $db, LoggerInterface $logger, ?string $requestId = null) {
        $this->db = $db;
        $this->logger = $logger;
        $this->requestId = $requestId;
    }

    // --- Performance Monitoring ---

    /** @param SentryPayload $data */
    public function storePerformanceTransaction(array $data): bool
    {
        return (bool)$this->db->query(
            "INSERT INTO performance_transactions (
                transaction_id, request_id, name, op, duration, memory_used,
                peak_memory, query_count, slow_queries_count,
                status, spans, queries, issues, context, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $data['transaction_id'],
                $this->currentRequestId(),
                $data['name'],
                $data['op'],
                $data['duration'],
                $data['memory_used'],
                $data['peak_memory'],
                $data['query_count'],
                $data['slow_queries_count'],
                $data['status'],
                $data['spans'],
                $data['queries'],
                $data['issues'],
                $data['context'],
            ]
        );
    }

    public function getPerformanceAggregates(string $period): ?\stdClass
    {
        $dateCondition = match($period) {
            'today' => "DATE(created_at) = CURDATE()",
            'week' => "created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)",
            'month' => "created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)",
            default => "DATE(created_at) = CURDATE()"
        };

        return $this->db->fetch(
            "SELECT
                COUNT(*) as total_transactions,
                AVG(duration) as avg_duration,
                MAX(duration) as max_duration,
                AVG(query_count) as avg_queries,
                SUM(CASE WHEN slow_queries_count > 0 THEN 1 ELSE 0 END) as transactions_with_slow_queries,
                AVG(memory_used) as avg_memory
             FROM performance_transactions
             WHERE {$dateCondition}"
        );
    }

    /** @return SentryRows */
    public function getSlowestTransactions(int $limit = 10): array
    {
        return $this->db->fetchAll(
            "SELECT name, AVG(duration) as avg_duration, COUNT(*) as count
             FROM performance_transactions
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             GROUP BY name
             ORDER BY avg_duration DESC
             LIMIT ?",
            [$limit]
        );
    }

    /**
     * P95 واقعی با PERCENTILE_CONT — دقیق‌تر از avg*1.5
     * MySQL 8.0+: از window function استفاده می‌کند.
     * Fallback: اگر percentile_disc در دسترس نبود، avg*2 (محافظه‌کارانه‌تر)
     */
    public function getP95ResponseTime(int $minutes = 60): float
    {
        try {
            // 🛡️ FIX-R31R2 (P95 — سوگیری نمونه): کوئری قبلی
            // «ORDER BY duration ASC LIMIT 10000» یعنی ۱۰هزار تراکنشِ «سریع‌ترِ»
            // پنجره؛ با بار بالا (>~۱۶۷ تراکنش در دقیقه) p95 عملاً صدکِ ~۱۹ گزارش
            // می‌شد (کم‌گویی سیستماتیک تأخیر در امتیاز سلامت و قانون
            // slow_requests). الگوی جدید: COUNT کل، سپس انتخاب «همان یک ردیفِ
            // صدک ۹۵» با LIMIT/OFFSET پارامتری — بدون بارِ حافظه و بدون سوگیری.
            // MariaDB زیرکوئری در OFFSET را نمی‌پذیرد ولی پارامتر bind شده مجاز است.
            $total = (int)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM performance_transactions
                 WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE) AND duration IS NOT NULL",
                [$minutes]
            ) ?: 0);
            if ($total === 0) {
                return 0.0;
            }

            $index = max(0, min($total - 1, (int)ceil($total * 0.95) - 1));

            $row = $this->db->fetch(
                "SELECT duration
                 FROM performance_transactions
                 WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE) AND duration IS NOT NULL
                 ORDER BY duration ASC
                 LIMIT 1 OFFSET ?",
                [$minutes, $index]
            );
            if ($row !== null) {
                $rowValues = get_object_vars($row);
                $duration = $rowValues['duration'] ?? null;
                if (is_int($duration) || is_float($duration)) {
                    return (float)$duration;
                }
                if (is_string($duration) && is_numeric($duration)) {
                    return (float)$duration;
                }
                throw new \UnexpectedValueException('Performance transaction duration must be numeric.');
            }
            // ردیف درست بین COUNT و SELECT جابجا شده (هم‌زمانی) — با fallback پایین
            // ادامه می‌دهیم نه خطا.
        } catch (\Throwable $e) {
            $this->logger->warning('sentrymodel.p95_calculation_failed', ['error' => $e->getMessage()]);
        }

        $avg = $this->db->fetchColumn(
            "SELECT AVG(duration) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
            [$minutes]
        );
        return $avg ? (float)$avg * 2.0 : 0.0;
    }

    public function getHealthMetricsBundle(int $minutes = 60): object
    {
        $bundle = $this->db->fetch(
            "SELECT
                (SELECT COUNT(*) FROM sentry_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)) as error_count,
                (SELECT COALESCE(AVG(duration), 0) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)) as avg_duration",
            [$minutes, $minutes]
        ) ?: (object)['error_count' => 0, 'avg_duration' => 0.0];

        // P95 واقعی را جداگانه محاسبه می‌کنیم
        $bundle->p95_duration = $this->getP95ResponseTime($minutes);

        return $bundle;
    }

    public function getPerformanceStatsSummary(int $hours = 24): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT
                COUNT(*) as total_transactions,
                COALESCE(AVG(duration), 0) as avg_duration,
                COALESCE(MAX(duration), 0) as max_duration,
                COALESCE(AVG(query_count), 0) as avg_queries,
                SUM(CASE WHEN duration > 1000 THEN 1 ELSE 0 END) as slow_count
             FROM performance_transactions
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)",
            [$hours]
        );
    }

    /** @return SentryRows */
    public function getPerformanceTimeSeries(int $periodHours, int $intervalMinutes): array
    {
        // 🛡️ FIX-S31-43: مثل getErrorTimeSeries — intervalMinutes واقعی اعمال شود.
        $interval = max(1, min(1440, (int)$intervalMinutes)) * 60;
        return $this->db->fetchAll(
            "SELECT
                FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(created_at) / ?) * ?) as time_bucket,
                COALESCE(AVG(duration), 0) as avg_duration,
                COUNT(*) as count
             FROM performance_transactions
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
             GROUP BY time_bucket
             ORDER BY time_bucket ASC",
            [$interval, $interval, $periodHours]
        );
    }

    /** @return SentryRows */
    public function getTopSlowestEndpoints(int $limit = 10, int $hours = 24): array
    {
        // 🛡️ FIX-S31-43: پنجرهٔ زمانی — قبلاً کل تاریخچه (بدون WHERE) جمع می‌شد؛
        // endpointی که ماه پیش کند بوده بود همیشه بالای فهرست «کندترین‌ها»
        // می‌ماند و وضعیت امروز دیده نمی‌شد.
        $hours = max(1, min(720, $hours));
        return $this->db->fetchAll(
            "SELECT name, COALESCE(AVG(duration), 0) as avg_duration, COALESCE(MAX(duration), 0) as max_duration, COUNT(*) as count
             FROM performance_transactions
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
             GROUP BY name
             ORDER BY avg_duration DESC
             LIMIT ?",
            [$hours, $limit]
        );
    }

    /** @return SentryRows */
    public function getPerformanceHistoricalData(int $days): array
    {
        $days = max(1, min(365, $days));
        return $this->db->fetchAll(
            "SELECT DATE(created_at) as day, COALESCE(AVG(duration),0) as avg_duration, COUNT(*) as samples
             FROM performance_transactions
             WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
             GROUP BY day
             ORDER BY day ASC",
            [$days]
        ) ?: [];
    }

    public function getWeeklyPerformanceAvg(int $offset): float
    {
        $offset = max(0, (int)$offset);
        $startTimestamp = strtotime("-" . (($offset + 1) * 7) . " days");
        $endTimestamp = strtotime("-" . ($offset * 7) . " days");
        $start = date('Y-m-d H:i:s', $startTimestamp === false ? time() : $startTimestamp);
        $end = date('Y-m-d H:i:s', $endTimestamp === false ? time() : $endTimestamp);
        $row = $this->db->fetch(
            "SELECT COALESCE(AVG(duration), 0) as avg_duration FROM performance_transactions WHERE created_at >= ? AND created_at < ?",
            [$start, $end]
        );
        return $row ? (float)($row->avg_duration ?? 0.0) : 0.0;
    }
}
