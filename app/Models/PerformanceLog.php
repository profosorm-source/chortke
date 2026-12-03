<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;

/**
 * PerformanceLog Model — Data Access Layer
 * 
 * مسئولیت: CRUD operations روی performance_logs table
 * نوشتاری: متریکس عملکرد، زمان پاسخ، مصرف memory
 */
class PerformanceLog extends Model
{
    protected static string $table = 'performance_logs';

    private ?\App\Contracts\LoggerInterface $logger = null;

    /**
     * 🛡️ FIX-S31R3 (بدهی DI — CHANGES-S31 §8.4): لاگر ارجاع‌شده در catchها
     * هرگز تزریق نمی‌شد (همیشه null ⇒ شکست‌ها ساکت). حل تنبل + تزریق صریح —
     * هم‌الگوی SecurityLog؛ جزئیات در آنجا مستند است.
     */
    public function setLogger(?\App\Contracts\LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    private function auditLogger(): \App\Contracts\LoggerInterface
    {
        return $this->logger ??= logger();
    }

    /**
     * درج رکورد جدید
     *
     * FIX-X291 (راند ۷۱): اسکیمای واقعی performance_logs از روز اول EAV است
     * (request_id, metric, value, context, duration_ms) — شاخهٔ «extended schema»
     * با ستون‌های user_id/endpoint/method/status_code/... هرگز قابل‌رسیدن نبود
     * (SHOW COLUMNS همیشه rowCount=0 می‌داد) و فقط نویز اسکنر ستون‌شبح می‌ساخت.
     * حالا فقط شکل EAV نوشته می‌شود؛ فیلدهای جانبی در context (JSON) ادغام می‌شوند.
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data): bool
    {
        try {
            $context = $data['context'] ?? null;
            $contextArr = [];
            if (is_string($context) && $context !== '') {
                $decoded = json_decode($context, true);
                $contextArr = is_array($decoded) ? $decoded : [];
            } elseif (is_array($context)) {
                $contextArr = $context;
            }
            // فیلدهای wide‌ی بدون ستون → داخل context (JSON) حفظ می‌شوند
            foreach (
                [
                    'user_id', 'endpoint', 'method', 'status_code',
                    'db_queries', 'cache_hits', 'cache_misses', 'memory_peak',
                ] as $extraKey
            ) {
                if (array_key_exists($extraKey, $data) && $data[$extraKey] !== null) {
                    $contextArr[$extraKey] = $data[$extraKey];
                }
            }

            $stmt = $this->db->prepare(
                "INSERT INTO performance_logs
                (request_id, metric, value, context, created_at)
                VALUES (?, ?, ?, ?, NOW())"
            );
            return $stmt->execute([
                $data['request_id'] ?? null,
                $data['metric'] ?? 'unknown',
                // 🛡️ FIX-R31R2 (NEW-6 ادامه): «بدون مقدار» = NULL نه 0 — پس از
                // DECIMAL(14,4) شدن ستون (مایگریشن T31)، مقدار پیش‌فرضِ ساختگیِ 0
                // همان سیاست «صفر جعلی» بود که LogPerformanceJob حذفش کرده بود؛
                // این نویسندهٔ دوم همان سیاست را می‌گیرد (COALESCE در مصرف‌کننده‌ها
                // است؛ 0ِ ساختگی آمار را آلوده می‌کند).
                isset($data['value']) && $data['value'] !== '' ? $data['value'] : null,
                $contextArr === [] ? null : json_encode($contextArr, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            $this->auditLogger()->error('model.performance_log.insert.failed', [
                'channel' => 'model',
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * دریافت لاگ‌های عملکردی با فیلتر
     */
    /** @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int, totalPages: int} */
    public function getPaginated(
        int $page = 1,
        int $perPage = 20,
        ?string $metric = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        // C-04: Enforce hard ceiling on pagination depths to prevent unbounded pagination
        $page = max(1, min(10000, $page));
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];

        if ($metric !== null) {
            $where[] = 'metric = ?';
            $params[] = $metric;
        }

        if ($dateFrom !== null) {
            $where[] = 'created_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== null) {
            $where[] = 'created_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        // Count
        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM performance_logs {$whereClause}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        // Data
        $dataStmt = $this->db->prepare(
            "SELECT * FROM performance_logs {$whereClause}
             ORDER BY created_at DESC
             LIMIT ? OFFSET ?"
        );
        $dataStmt->execute([...$params, $perPage, $offset]);

        $rows = $dataStmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => (int) ceil($total / $perPage),
        ];
    }

    /**
     * دریافت یک رکورد با ID
     */
    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM performance_logs WHERE id = ?");
        $stmt->execute([$id]);
        return $this->fetchAssoc($stmt) ?: null;
    }

    /**
     * دریافت لاگ‌های اخیر برای یک متریک
     */
    /** @return list<array<string, mixed>> */
    public function getRecentByMetric(string $metric, int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));

        $stmt = $this->db->prepare(
            "SELECT * FROM performance_logs 
             WHERE metric = ?
             ORDER BY created_at DESC
             LIMIT ?"
        );

        $stmt->execute([$metric, $limit]);
        return $this->fetchAssocList($stmt);
    }

    /**
     * دریافت متریکس منحصرِ فرد
     */
    /** @return list<array<string, mixed>> */
    public function getUniqueMetrics(): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT metric FROM performance_logs 
             ORDER BY metric ASC"
        );

        $stmt->execute();
        return array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'metric');
    }

    /**
     * شمارش لاگ‌ها
     */
    public function count(?string $metric = null): int
    {
        $where = [];
        $params = [];

        if ($metric !== null) {
            $where[] = 'metric = ?';
            $params[] = $metric;
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM performance_logs {$whereClause}");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * محاسبه آمارهای یک متریک
     */
    /** @return array<string, mixed> */
    public function getMetricStats(string $metric, ?string $dateFrom = null, ?string $dateTo = null): ?array
    {
        $where = ['metric = ?'];
        $params = [$metric];

        if ($dateFrom !== null) {
            $where[] = 'created_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== null) {
            $where[] = 'created_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $stmt = $this->db->prepare(
            "SELECT 
                COUNT(*) as count,
                AVG(value) as avg,
                MIN(value) as min,
                MAX(value) as max,
                STDDEV(value) as stddev
             FROM performance_logs {$whereClause}"
        );

        $stmt->execute($params);
        $result = $this->fetchAssoc($stmt);

        if (!$result) {
            return null;
        }

        return [
            'metric' => $metric,
            'count' => int_value($result['count'] ?? 0),
            'avg' => float_value($result['avg'] ?? 0),
            'min' => float_value($result['min'] ?? 0),
            'max' => float_value($result['max'] ?? 0),
            'stddev' => float_value($result['stddev'] ?? 0),
        ];
    }

    /**
     * دریافت متریکس بدترین عملکرد
     */
    /** @return list<array<string, mixed>> */
    public function getWorstPerformers(int $limit = 10, ?int $days = null): array
    {
        $where = [];
        $params = [];

        if ($days !== null) {
            $where[] = 'created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)';
            $params[] = $days;
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $this->db->prepare(
            "SELECT metric, value, created_at
             FROM performance_logs {$whereClause}
             ORDER BY value DESC
             LIMIT ?"
        );

        $stmt->execute([...$params, $limit]);
        return $this->fetchAssocList($stmt);
    }

    /**
     * حذف لاگ‌های قدیمی تر از تعداد روز
     */
    public function deleteOlderThan(int $days = 90): int
    {
        try {
            $stmt = $this->db->prepare(
                "DELETE FROM performance_logs
                 WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)"
            );
            $stmt->execute([$days]);
            return $stmt->rowCount();
        } catch (\Throwable $e) {
            $this->auditLogger()->error('model.performance_log.delete_older_than.failed', [
                'channel' => 'model',
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * حذف لاگ‌های قدیمی به‌صورت chunked (برای جداول بزرگ)
     */
    public function deleteOlderThanChunked(int $days = 90, int $chunkSize = 5000): int
    {
        $totalDeleted = 0;
        $maxIterations = 100;

        try {
            for ($i = 0; $i < $maxIterations; $i++) {
                $stmt = $this->db->prepare(
                    "DELETE FROM performance_logs
                     WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                     LIMIT ?"
                );
                $stmt->execute([$days, $chunkSize]);
                $batchDeleted = $stmt->rowCount();

                $totalDeleted += $batchDeleted;

                if ($batchDeleted < $chunkSize) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->auditLogger()->error('model.performance_log.delete_older_than_chunked.failed', [
                'channel' => 'model',
                'error' => $e->getMessage(),
            ]);
        }

        return $totalDeleted;
    }
}
