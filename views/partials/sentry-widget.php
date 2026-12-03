<?php
/**
 * 🛡️ Sentry Widget - نمایش در داشبورد اصلی
 *
 * این partial توسط views/admin/dashboard.php include می‌شود (انتهای فایل،
 * پیش از ob_get_clean — مسیر با BASE_PATH رزولو و is_file گارد شده است).
 *
 * 🛡️ FIX-S31-47 (d): منبع داده و پنجرهٔ زمانی هر عدد مستند شد — دیتا از
 * DashboardService::getOverview() می‌آید؛ error_stats از getErrorStatistics()
 * که SentryModel::getErrorDistributionByLevel(24) را صدا می‌زند، یعنی هر سه
 * عدد ویجت (خطا/رویداد/سطح‌ها) پنجرهٔ «۲۴ ساعت اخیر» دارند — برچسب‌ها
 * صادقانه به همین پنجره اصلاح شدند و بسته‌بندی HTML بلوک امتیاز مرتب شد.
 */

use App\Services\Sentry\Analytics\DashboardService;

try {
    // 🔐 Architectural Fix: Purged raw Database access from partial View layer
    $sentryDashboard = app(DashboardService::class);
    
    // M29 Fix: واکشی یکپارچه از بافر کش ۵ دقیقه‌ای جهت حذف صددرصدی تاخیر در رندر داشبورد اصلی
    $overview = $sentryDashboard->getOverview();
    $sentryHealth = $overview['health_score'] ?? ['score' => 0, 'grade' => 'F', 'status' => 'unknown'];
    $sentryStats  = $overview['error_stats']  ?? ['total_issues' => 0, 'total_events' => 0];
    $cronStatus   = $overview['cron_status']   ?? ['status' => 'unknown'];
} catch (\Throwable $e) {
    $sentryHealth = ['score' => 0, 'grade' => 'F', 'status' => 'unknown'];
    $sentryStats  = ['total_issues' => 0, 'total_events' => 0];
    $cronStatus   = ['status' => 'unknown'];
}
?>

<div class="sentry-widget">
    <div class="sentry-header">
        <h3 class="sentry-title">
            🛡️ سلامت سیستم
            <?php
                // M28 Fix: نمایش هوشمند نبض زنده کرون‌جاب سرور با استفاده از چراغ LED داینامیک
                $cronColor = match($cronStatus['status'] ?? 'unknown') {
                    'healthy'  => '#10b981',
                    'warning'  => '#f59e0b',
                    'critical' => '#ef4444',
                    default    => '#94a3b8'
                };
                $cronLabel = 'کرون‌جاب: ' . ($cronStatus['message'] ?? 'نامعلوم');
            ?>
            <span title="<?= e($cronLabel) ?>" class="sentry-dot" data-dot="<?= $cronColor ?>" ></span>
        </h3>
<a href="<?= url('/admin/sentry') ?>" class="sentry-link">مشاهده کامل →</a>
    </div>

    <div class="sentry-grid-main">
        <!-- Health Score Circle -->
        <div class="sentry-score">
            <div class="sentry-score-circle">
                <?= round($sentryHealth['score'] ?? 0) ?>
            </div>
            <div class="sentry-score-label">
                نمره: <?= e($sentryHealth['grade'] ?? 'N/A') /* FIX-R36-W3 (F-A5-05) */ ?>
            </div>
        </div>

        <!-- Stats -->
        <div class="sentry-stats-grid">
            <div class="sentry-stat-box sentry-stat-red">
                <div class="sentry-stat-num">
                    <?= fa_number(number_format($sentryStats['total_issues'] ?? 0)) ?>
                </div>
                <div class="sentry-stat-label">
                    خطاهای ۲۴ ساعت اخیر
                </div>
            </div>

            <div class="sentry-stat-box sentry-stat-green">
                <div class="sentry-stat-num">
                    <?= fa_number(number_format($sentryStats['total_events'] ?? 0)) ?>
                </div>
                <div class="sentry-stat-label">
                    کل رویدادها (۲۴ ساعت)
                </div>
            </div>

            <div class="sentry-stat-box sentry-levels sentry-stat-warn">
                <div>
                    <?php
                    // 🛡️ FIX-S31-47: هر سه عدد «رویداد در ۲۴ ساعت اخیر» است
                    // (getErrorDistributionByLevel(24)) — int-cast دفاعی + fa_number.
                    $critical = (int)($sentryStats['by_level']['critical']['events'] ?? 0);
                    $error    = (int)($sentryStats['by_level']['error']['events'] ?? 0);
                    $warning  = (int)($sentryStats['by_level']['warning']['events'] ?? 0);
                    ?>
                    <span>🔴 <?= fa_number((string)$critical) ?> Critical</span> |
                    <span>🟠 <?= fa_number((string)$error) ?> Error</span> |
                    <span>🟡 <?= fa_number((string)$warning) ?> Warning</span>
                </div>
                <div class="sentry-stat-label">توزیع سطح رویدادها (۲۴ ساعت اخیر)</div>
            </div>
        </div>
    </div>

    <!-- Quick Links -->
    <div class="sentry-footer">
        <a href="<?= url('/admin/sentry/issues') ?>" class="sentry-footer-link" data-hover-bg="#edf2f7">
            🐛 خطاها
        </a>
        <a href="<?= url('/admin/sentry/performance') ?>" class="sentry-footer-link" data-hover-bg="#edf2f7">
            🚀 عملکرد
        </a>
        <a href="<?= url('/admin/sentry/alerts') ?>" class="sentry-footer-link" data-hover-bg="#edf2f7">
            🔔 هشدارها
        </a>
    </div>
</div>


