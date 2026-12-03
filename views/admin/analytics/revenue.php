<?php
/* FIX-T4D-09: عنوان هاردکد «مدیریت» حذف شد — کنترلر AdminAnalyticsController
 * عنوان واقعی را پاس می‌دهد و layout از همان استفاده می‌کند. */
ob_start();

// FIX-CY3-A1 (یافتهٔ ۱ بچ CY3): تجزیهٔ درآمد per-currency — هر سه منبع درآمدی
// (تسک اجتماعی/سفارشی/تبلیغات) رکوردهای دو-ارزی دارند؛ جمعِ مخلوط قبلی با لیبل
// «تومان» گمراه‌کننده بود. حالا هر ارز بخش خودش را با برچسب خودش (تومان/تتر)
// نشان می‌دهد (currency_label — منبع واحد نمایش ارز).
$revCurrencies = is_array($metrics['currencies'] ?? null) ? $metrics['currencies'] : ['irt'];
$revPerCurrency = is_array($metrics['per_currency'] ?? null) ? $metrics['per_currency'] : [];
// H-05 (گزارش بخش ۳۲): period حالا واقعاً روی محاسبه اعمال می‌شود (قبلاً نادیده
// گرفته می‌شد) — بازهٔ فعال زیر انتخابگر نمایش داده می‌شود.
$revPeriodDays = $metrics['period_days'] ?? null;
?>
<div class="container-fluid py-4">
    <div class="row mb-4">
        <div class="col-md-8">
            <h1><?= e($title) ?></h1>
            <!-- H-05: مرز زمانی واقعیِ دورهٔ انتخابی -->
            <p class="text-muted mb-0 small">بازهٔ تحلیل: <?= $revPeriodDays !== null
                ? fa_number((string)$revPeriodDays) . ' روز اخیر'
                : 'کل زمان (بدون فیلتر دوره)' ?></p>
        </div>
        <div class="col-md-4 text-end">
            <div class="btn-group" role="group">
                <a href="<?= url('/admin/analytics/revenue?period=day') ?>" class="btn btn-outline-primary <?= $period === 'day' ? 'active' : '' ?>">امروز</a>
                <a href="<?= url('/admin/analytics/revenue?period=week') ?>" class="btn btn-outline-primary <?= $period === 'week' ? 'active' : '' ?>">هفته</a>
                <a href="<?= url('/admin/analytics/revenue?period=month') ?>" class="btn btn-outline-primary <?= $period === 'month' ? 'active' : '' ?>">ماه</a>
                <a href="<?= url('/admin/analytics/revenue?period=year') ?>" class="btn btn-outline-primary <?= $period === 'year' ? 'active' : '' ?>">سال</a>
            </div>
        </div>
    </div>

<?php foreach ($revCurrencies as $revCurrency):
    $revCur = is_string($revCurrency) ? strtolower($revCurrency) : 'irt';
    $m = is_array($revPerCurrency[$revCur] ?? null) ? $revPerCurrency[$revCur] : $metrics;
    $curLabel = function_exists('currency_label') ? currency_label($revCur) : ($revCur === 'usdt' ? 'تتر' : 'تومان');
?>
    <!-- Revenue Metrics Cards — <?= e($curLabel) ?> -->
    <div class="d-flex align-items-center gap-2 mb-2 mt-3">
        <span class="badge bg-secondary fs-6"><?= e($curLabel) ?></span>
        <?php if ($revCur === currency_active()): ?><span class="badge bg-success">ارز فعال پلتفرم</span><?php endif; ?>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">درآمد کل</h6>
                    <h2 class="text-success"><?= fa_number(number_format($m['revenue']['total'])) ?> <?= e($curLabel) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">درآمد خالص</h6>
                    <h2 class="text-primary"><?= fa_number(number_format($m['revenue']['net'])) ?> <?= e($curLabel) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">هزینه‌ها</h6>
                    <h2 class="text-danger"><?= fa_number(number_format($m['revenue']['costs'])) ?> <?= e($curLabel) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">سود</h6>
                    <h2 class="text-warning"><?= fa_number(number_format($m['revenue']['profit'])) ?> <?= e($curLabel) ?></h2>
                </div>
            </div>
        </div>
    </div>

    <!-- Revenue Breakdown — <?= e($curLabel) ?> -->
    <!-- H-05 (گزارش بخش ۳۲): «درآمد» = کارمزد/کمیسیونِ عایدشده (نه پاداش کاربران
         که هزینه است و قبلاً هم در درآمد جمع می‌شد هم در هزینه کم) -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">تجزیه درآمد (<?= e($curLabel) ?>)</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>درآمد از تبلیغات (کارمزد تحویل)</td>
                            <td><strong class="text-success"><?= fa_number(number_format((float)($m['breakdown']['ads'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کارمزد و کمیسیون تراکنش‌ها</td>
                            <td><strong class="text-info"><?= fa_number(number_format((float)($m['breakdown']['transaction_fees'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>درآمد از اشتراک‌ها</td>
                            <td><strong class="text-warning"><?= fa_number(number_format((float)($m['breakdown']['subscriptions'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>درآمد از سایر منابع</td>
                            <td><strong class="text-muted"><?= fa_number(number_format((float)($m['breakdown']['other'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">تجزیه هزینه‌ها (<?= e($curLabel) ?>)</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <!-- H-05: فقط پاداش‌های پرداخت‌شده (approved/resolved_split) -->
                        <tr>
                            <td>پاداش وظایف اجتماعی</td>
                            <td><strong class="text-danger"><?= fa_number(number_format((float)($m['costs']['social_task_rewards'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>پاداش وظایف سفارشی</td>
                            <td><strong class="text-danger"><?= fa_number(number_format((float)($m['costs']['custom_task_rewards'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>هزینه‌های سرور</td>
                            <td><strong class="text-danger"><?= fa_number(number_format((float)($m['costs']['server'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>هزینه‌های بازاریابی</td>
                            <td><strong class="text-danger"><?= fa_number(number_format((float)($m['costs']['marketing'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                        <tr>
                            <td>سایر هزینه‌ها</td>
                            <td><strong class="text-danger"><?= fa_number(number_format((float)($m['costs']['other'] ?? 0))) ?> <?= e($curLabel) ?></strong></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Profit Margin — <?= e($curLabel) ?> -->
    <div class="row g-3 mb-4">
        <div class="col-md-12">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">مارجین سود (<?= e($curLabel) ?>)</h5>
                </div>
                <div class="card-body">
                    <?php
                    $totalRevenue = $m['revenue']['total'];
                    $totalCosts = $m['revenue']['costs'];
                    $profit = $m['revenue']['profit'];
                    $profitMargin = $totalRevenue > 0 ? ($profit / $totalRevenue) * 100 : 0;
                    ?>
                    <div class="row">
                        <div class="col-md-4">
                            <div class="text-center">
                                <h4 class="text-success">درآمد کل</h4>
                                <h3 class="text-success"><?= fa_number(number_format($totalRevenue)) ?> <?= e($curLabel) ?></h3>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-center">
                                <h4 class="text-danger">هزینه‌ها</h4>
                                <h3 class="text-danger"><?= fa_number(number_format($totalCosts)) ?> <?= e($curLabel) ?></h3>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-center">
                                <h4 class="text-warning">سود</h4>
                                <h3 class="text-warning"><?= fa_number(number_format($profit)) ?> <?= e($curLabel) ?></h3>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4">
                        <strong>مارجین سود:</strong>
                        <div class="progress" style="min-width: 120px;">
                            <?php $__pct = max(0, min(100, round($profitMargin, 1))); ?>
                            <div class="progress-bar bg-success" role="progressbar" style="width: <?= e($__pct) ?>%;" aria-valuenow="<?= e($__pct) ?>" aria-valuemin="0" aria-valuemax="100">
                                <?= fa_number(round($profitMargin, 1)) ?>%
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php endforeach; ?>

    <!-- Back Button -->
    <div class="row">
        <div class="col-md-12">
            <a href="<?= url('/admin/analytics') ?>" class="btn btn-outline-secondary">
                ← بازگشت به داشبورد
            </a>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
