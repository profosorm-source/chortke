<?php
/* FIX-M22-MED (N7/D3-N6): بازسازی حول قرارداد AnalyticsService::getCustomTaskMetrics($period)
   با کلیدهای تخت: period, total_tasks, active_tasks, total_budget_irt/usdt,
   reward_paid_irt/usdt, submissions, approved, pending, rejected, completions,
   unique_workers. مبالغ به تفکیک ارز از money_label (قبلاً همیشه «تومان» هاردکد)،
   عنوان صفحه «آنالیتیکس تسک‌های سفارشی» (قبلاً فقط «مدیریت»)، و دکمه‌های دوره
   (today/week/month/year/all) با ?period= و حالت active. */
$title = 'آنالیتیکس تسک‌های سفارشی';
$period = (string)($period ?? 'month');
$periods = ['today' => 'امروز', 'week' => 'هفته', 'month' => 'ماه', 'year' => 'سال', 'all' => 'همه'];
ob_start();
?>
<div class="container-fluid py-4">
    <div class="row mb-4">
        <div class="col-md-8">
            <h1><?= e($title) ?></h1>
        </div>
        <div class="col-md-4 text-end">
            <div class="btn-group" role="group">
                <?php foreach ($periods as $pKey => $pLabel): ?>
                <a href="<?= url('/admin/analytics/custom-tasks?period=' . urlencode($pKey)) ?>" class="btn btn-outline-primary <?= $period === $pKey ? 'active' : '' ?>"><?= e($pLabel) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Custom Task Metrics Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">کل وظایف</h6>
                    <h2 class="text-primary"><?= fa_number(number_format((int)($metrics['total_tasks'] ?? 0))) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">وظایف فعال</h6>
                    <h2 class="text-success"><?= fa_number(number_format((int)($metrics['active_tasks'] ?? 0))) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">کل ارسال‌ها</h6>
                    <h2 class="text-info"><?= fa_number(number_format((int)($metrics['submissions'] ?? 0))) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">بودجه کل</h6>
                    <h2 class="text-warning"><?= money_label((float)($metrics['total_budget_irt'] ?? 0), 'irt') ?></h2>
                    <small class="text-muted d-block"><?= money_label((float)($metrics['total_budget_usdt'] ?? 0), 'usdt') ?></small>
                </div>
            </div>
        </div>
    </div>

    <!-- Tasks Overview -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">آمار وظایف</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>کل وظایف</td>
                            <td><strong><?= fa_number(number_format((int)($metrics['total_tasks'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>وظایف فعال</td>
                            <td><strong class="text-success"><?= fa_number(number_format((int)($metrics['active_tasks'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>تکمیل‌ها</td>
                            <td><strong><?= fa_number(number_format((int)($metrics['completions'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>مجریان یکتا</td>
                            <td><strong><?= fa_number(number_format((int)($metrics['unique_workers'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>بودجه کل (تومان)</td>
                            <td><strong class="text-warning"><?= money_label((float)($metrics['total_budget_irt'] ?? 0), 'irt') ?></strong></td>
                        </tr>
                        <tr>
                            <td>بودجه کل (تتر)</td>
                            <td><strong class="text-warning"><?= money_label((float)($metrics['total_budget_usdt'] ?? 0), 'usdt') ?></strong></td>
                        </tr>
                        <tr>
                            <td>پاداش پرداختی (تومان)</td>
                            <td><strong class="text-info"><?= money_label((float)($metrics['reward_paid_irt'] ?? 0), 'irt') ?></strong></td>
                        </tr>
                        <tr>
                            <td>پاداش پرداختی (تتر)</td>
                            <td><strong class="text-info"><?= money_label((float)($metrics['reward_paid_usdt'] ?? 0), 'usdt') ?></strong></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">آمار ارسال‌ها</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>کل ارسال‌ها</td>
                            <td><strong><?= fa_number(number_format((int)($metrics['submissions'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>تایید‌شده</td>
                            <td><strong class="text-success"><?= fa_number(number_format((int)($metrics['approved'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>رد‌شده</td>
                            <td><strong class="text-danger"><?= fa_number(number_format((int)($metrics['rejected'] ?? 0))) ?></strong></td>
                        </tr>
                        <tr>
                            <td>منتظر بررسی</td>
                            <td><strong class="text-warning"><?= fa_number(number_format((int)($metrics['pending'] ?? 0))) ?></strong></td>
                        </tr>
                    </table>

                    <?php
                    $total = (int)($metrics['submissions'] ?? 0);
                    $approved = (int)($metrics['approved'] ?? 0);
                    $approvalRate = $total > 0 ? ($approved / $total) * 100 : 0;
                    ?>
                    <div class="mt-3">
                        <strong>نرخ تایید:</strong>
                        <div class="progress" style="min-width: 120px;">
                            <?php $__pct = max(0, min(100, round($approvalRate, 1))); ?>
                            <div class="progress-bar bg-success" role="progressbar" style="width: <?= e((string)$__pct) ?>%;" aria-valuenow="<?= e((string)$__pct) ?>" aria-valuemin="0" aria-valuemax="100">
                                <?= e((string)round($approvalRate, 1)) ?>%
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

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
