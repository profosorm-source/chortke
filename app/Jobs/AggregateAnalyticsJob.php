<?php

declare(strict_types=1);

namespace App\Jobs;

use Core\Database;
use App\Contracts\LoggerInterface;

/**
 * AggregateAnalyticsJob
 * تجمیع داده‌های روزانه در جدول analytics_daily_summary برای جلوگیری از بار N+1
 */
class AggregateAnalyticsJob
{
    private Database $db;
    private LoggerInterface $logger;

    public function __construct(Database $db, LoggerInterface $logger) {
        $this->db = $db;
        $this->logger = $logger;
    }

    /** @param array<string, mixed> $data */
    /** @param array<string, mixed> $data */
public function handle(array $data = []): void
    {
        // 🔧 FIX-M02-1 (Section 32): تاریخ هدف = دیروز، نه امروز — این جاب برای
        // اجرای پس از نیمه‌شب (00:05) زمان‌بندی شده و «روز کامل» فقط برای دیروز
        // معنا دارد؛ اجرای امروزِ صبح روزِ ناتمام را جمع می‌زد.
        $date = date('Y-m-d', strtotime('-1 day'));
        $rangeStart = $date . ' 00:00:00';
        $rangeEnd = date('Y-m-d') . ' 00:00:00'; // انحصاری

        // اصلاح کلیدی معماری همزمانی در تجمیع آمار (Analytics Aggregation Mutex Guard):
        // استفاده از قفل همزمانی کش جهت جلوگیری از اجرای موازی کوئری‌های سنگین COUNT/SUM توسط ورکرهای کرون در کلاسترها
        // 🔧 FIX-M02-1: کلید قفل بر تاریخ هدف (دیروز) بسته شد نه تاریخ اجرا.
        $lockKey = 'mutex:analytics_aggregation:' . $date;
        if (!function_exists('cache') || !cache()->lock($lockKey, 300, 2)) {
            $this->logger->info('analytics.aggregation_skipped_locked', ['date' => $date]);
            return;
        }

        try {
            // 🔧 FIX-M02-2 (Section 32): بازهٔ sargable — DATE(created_at) = ? ایندکس
            // را بی‌اثر می‌کرد و مبنای همهٔ متریک‌ها نیمه‌شبِ مرزی را می‌بُرید؛ اکنون
            // همهٔ شمارش‌ها/جمع‌ها با created_at >= ? AND created_at < ? (نیمه‌باز)
            // روی همان بازهٔ واحد دیروز اجرا می‌شوند.
            // 🔧 FIX-M02-3 (Section 32): درآمد = فقط کارمزد/کمیسیون سایت — جمع قبلی
            // «همهٔ تراکنش‌های موفق» (شامل برداشت/پرداخت کاربران) حجم گردش بود نه
            // درآمد. همان تعریف کانونی TransactionQuery/KpiStatistics:
            // type IN ('commission_site','tax','fee') AND status = 'completed'.
            // S32-4b (بازبینی مالی مستقل): نوع‌های کارمزدِ واقعاً نوشته‌شده به
            // فهرست اضافه شدند — platform_fee (WithdrawalAdminService) و
            // escrow_dispute_platform_fee (EscrowService) — و فهرست legacy
            // (commission_site/tax/fee) برای دادهٔ تاریخی نگه داشته شد.
            // float→decimal: مجموع درآمد به‌صورت رشتهٔ decimal حفظ می‌شود (بدون گذر از float)
            $revenueIrt  = $this->db->query(
                "SELECT SUM(amount) FROM transactions WHERE created_at >= ? AND created_at < ? AND currency = 'irt' AND status = 'completed' AND type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee')",
                [$rangeStart, $rangeEnd]
            )->fetchColumn();
            $revenueUsdt = $this->db->query(
                "SELECT SUM(amount) FROM transactions WHERE created_at >= ? AND created_at < ? AND currency = 'usdt' AND status = 'completed' AND type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee')",
                [$rangeStart, $rangeEnd]
            )->fetchColumn();

            // Daily summary collection — EAV: هر متریک یک ردیف (uq_date_metric)
            $summaryRows = [
                ['new_users', (string)(int)$this->db->query("SELECT COUNT(*) FROM users WHERE created_at >= ? AND created_at < ?", [$rangeStart, $rangeEnd])->fetchColumn()],
                ['total_transactions', (string)(int)$this->db->query("SELECT COUNT(*) FROM transactions WHERE created_at >= ? AND created_at < ?", [$rangeStart, $rangeEnd])->fetchColumn()],
                ['revenue_irt', is_numeric($revenueIrt) ? (string)$revenueIrt : '0'],
                ['revenue_usdt', is_numeric($revenueUsdt) ? (string)$revenueUsdt : '0'],
                // 🧹 FIX-COSMET-27 (X2/خارج از لنز): tasks_completed از منبع واقعی —
                // اجراهای نهایی‌شدهٔ تسک سفارشی در همان روز (تأیید یا تسویه توافقی؛
                // مبنای تاریخ = COALESCE(approved_at, reviewed_at))؛ قبلاً از جدول
                // legacy custom_tasks شمرده می‌شد که نویسنده ندارد ⇒ همیشه '0'.
                ['tasks_completed', (string)(int)$this->db->query("SELECT COUNT(*) FROM custom_task_submissions WHERE status IN ('approved','resolved_split') AND COALESCE(approved_at, reviewed_at) >= ? AND COALESCE(approved_at, reviewed_at) < ?", [$rangeStart, $rangeEnd])->fetchColumn()],
                ['active_users', (string)(int)$this->db->query("SELECT COUNT(DISTINCT user_id) FROM activity_logs WHERE created_at >= ? AND created_at < ?", [$rangeStart, $rangeEnd])->fetchColumn()],
            ];

            // FIX راند ۷۷ (ستون شبح): جدول analytics_daily_summary ساختار EAV دارد
            // (date, metric_key, metric_value, context_json) — ستون‌های wide مانند new_users
            // هرگز وجود نداشتند (42S22). Upsert به‌ازای هر متریک روی uq_date_metric.
            $sql = "INSERT INTO analytics_daily_summary 
                    (date, metric_key, metric_value, updated_at) 
                    VALUES 
                    (?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE 
                    metric_value = VALUES(metric_value), 
                    updated_at = NOW()";

            foreach ($summaryRows as [$metricKey, $metricValue]) {
                $this->db->query($sql, [$date, $metricKey, $metricValue]);
            }

            $this->logger->info('analytics.aggregated', [
                'date' => $date,
                'metrics' => array_column($summaryRows, 1, 0),
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('analytics.aggregation_failed', ['error' => $e->getMessage()]);
            throw $e;
        } finally {
            if (function_exists('cache')) {
                try { cache()->unlock($lockKey); } catch (\Throwable $err) { /* intentional: non-blocking operation */ }
            }
        }
    }
}
