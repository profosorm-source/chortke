<?php

declare(strict_types=1);

namespace App\Jobs;

use Core\Database;

/**
 * LogPerformanceJob — ثبت لاگ عملکرد برنامه‌ به صورت پس‌زمینه از طریق صف (Queue)
 */
class LogPerformanceJob
{
    private Database $db;

    public function __construct(Database $db) {
        $this->db = $db;
    }

    /**
     * اجرای تسک ذخیره‌سازی لاگ پرفورمنس
     *
     * FIX-X291 (راند ۷۱): اسکیمای واقعی performance_logs از روز اول EAV است؛
     * شاخهٔ «detailed schema» (endpoint/execution_time/memory_usage/... به‌عنوان ستون)
     * هرگز قابل‌رسیدن نبود و کل INSERT با PDO 1054 می‌مرد. اکنون فقط شکل EAV
     * نوشته می‌شود: execution_time → value، بقیهٔ فیلدها → context (JSON).
     *
     * 🛡️ FIX-S31-32 (تکمیل راند T31): ستون‌های پرس‌وجوپذیر هم اکنون «نوشته»
     * می‌شوند نه فقط داخل context JSON:
     *   - is_slow: TINYINT(1) از مایگریشن 2026_11_30_0001 — خوانندهٔ
     *     SystemTelemetryModel::getSlowRequestCount همین ستون را می‌خواند؛
     *     قبلاً job فقط is_slow داخل context می‌گذاشت ⇒ شمارنده همیشه صفر.
     *   - duration_ms: INT موجود از 0014 — همان execution_time (میلی‌ثانیه).
     *   - value: DECIMAL(14,4) — مقدار عددی واقعی؛ ورودی غیرعددی ⇒ NULL
     *     (نه صفرِ ساختگی — هم‌راستا با حذف DEFAULT در S31-43).
     *
     * @param array<string, mixed> $data
     */
    public function handle(array $data): void
    {
        try {
            // مقدار عددی واقعی یا NULL — صفرِ ساختگی برای ورودی غایب/غیرعددی نمی‌سازیم
            $executionTime = $data['execution_time'] ?? null;
            $numericValue = is_numeric($executionTime) ? round((float)$executionTime, 4) : null;

            $this->db->query(
                "INSERT INTO performance_logs
                (request_id, metric, value, context, is_slow, duration_ms, created_at)
                VALUES (?, ?, ?, ?, ?, ?, NOW())",
                [
                    $data['request_id'] ?? (app()->request->header('x-request-id') ?? 'cli'),
                    'request_duration_ms',
                    $numericValue,
                    json_encode([
                        'endpoint' => $data['endpoint'] ?? null,
                        'method' => $data['method'] ?? null,
                        'status_code' => $data['status_code'] ?? 200,
                        'ip_address' => $data['ip_address'] ?? null,
                        'is_slow' => (int)(bool)($data['is_slow'] ?? 0),
                        'user_id' => $data['user_id'] ?? null,
                        'memory_usage' => $data['memory_usage'] ?? null,
                    ], JSON_UNESCAPED_UNICODE),
                    // ستون قابل‌فیلتر — منبع: پرچم میان‌افزار (LoggingMiddleware)
                    (int)(bool)($data['is_slow'] ?? 0),
                    // duration_ms = execution_time (ms) — گرد به صحیحِ علامت‌دار INT(10)
                    $numericValue !== null ? (int)round($numericValue) : null,
                ]
            );
        } catch (\Throwable $e) {
            // در صورت بروز خطا در درایور پس‌زمینه، خطا در سیستم لاگر ثبت می‌شود
            if (function_exists('logger')) {
                logger()->error('jobs.log_performance.failed', [
                    'channel' => 'queue',
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }
    }
}
