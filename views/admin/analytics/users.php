<?php
/* FIX-T4D-09: عنوان هاردکد «مدیریت» حذف شد — کنترلر AdminAnalyticsController
 * عنوان واقعی («تحلیلات کاربران») پاس می‌دهد و layout از همان استفاده می‌کند. */
ob_start();
?>
<div class="container-fluid py-4">
    <div class="row mb-4">
        <div class="col-md-8">
            <h1><?= e($title) ?></h1>
        </div>
        <div class="col-md-4 text-end">
            <div class="btn-group" role="group">
                <a href="<?= url('/admin/analytics/users?period=day') ?>" class="btn btn-outline-primary <?= $period === 'day' ? 'active' : '' ?>">امروز</a>
                <a href="<?= url('/admin/analytics/users?period=week') ?>" class="btn btn-outline-primary <?= $period === 'week' ? 'active' : '' ?>">هفته</a>
                <a href="<?= url('/admin/analytics/users?period=month') ?>" class="btn btn-outline-primary <?= $period === 'month' ? 'active' : '' ?>">ماه</a>
                <a href="<?= url('/admin/analytics/users?period=year') ?>" class="btn btn-outline-primary <?= $period === 'year' ? 'active' : '' ?>">سال</a>
            </div>
        </div>
    </div>

    <!-- User Metrics Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">کل کاربران</h6>
                    <h2 class="text-primary"><?= fa_number(number_format($metrics['total_users'])) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">کاربران فعال</h6>
                    <h2 class="text-success"><?= fa_number(number_format($metrics['active_users'])) ?></h2>
                    <small class="text-muted"><?= fa_number(7) ?> روز گذشته</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">کاربران جدید</h6>
                    <h2 class="text-info"><?= fa_number(number_format($metrics['new_users'])) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">نرخ فعالیت</h6>
                    <h2 class="text-warning">
                        <?= fa_number(round(($metrics['total_users'] > 0 ? ($metrics['active_users'] / $metrics['total_users']) * 100 : 0), 1)) ?>%
                    </h2>
                </div>
            </div>
        </div>
    </div>

    <!-- KYC Status -->
    <div class="row g-3 mb-4">
        <div class="col-md-12">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">وضعیت KYC</h5>
                </div>
                <div class="card-body">
                    <div class="row text-center">
                        <div class="col-md-3">
                            <h6 class="text-muted">تأیید‌شده</h6>
                            <h3 class="text-success"><?= fa_number(number_format($metrics['kyc_verified'])) ?></h3>
                            <small class="text-muted">
                                (<?= fa_number(round(($metrics['total_users'] > 0 ? ($metrics['kyc_verified'] / $metrics['total_users']) * 100 : 0), 1)) ?>%)
                            </small>
                        </div>
                        <div class="col-md-3">
                            <h6 class="text-muted">منتظر بررسی</h6>
                            <h3 class="text-warning"><?= fa_number(number_format($metrics['kyc_pending'])) ?></h3>
                            <small class="text-muted">
                                (<?= fa_number(round(($metrics['total_users'] > 0 ? ($metrics['kyc_pending'] / $metrics['total_users']) * 100 : 0), 1)) ?>%)
                            </small>
                        </div>
                        <div class="col-md-3">
                            <h6 class="text-muted">رد‌شده</h6>
                            <h3 class="text-danger"><?= fa_number(number_format($metrics['kyc_rejected'])) ?></h3>
                            <small class="text-muted">
                                (<?= fa_number(round(($metrics['total_users'] > 0 ? ($metrics['kyc_rejected'] / $metrics['total_users']) * 100 : 0), 1)) ?>%)
                            </small>
                        </div>
                        <div class="col-md-3">
                            <h6 class="text-muted">ارسال نکرده</h6>
                            <h3 class="text-secondary"><?= fa_number(number_format($metrics['kyc_not_submitted'])) ?></h3>
                            <small class="text-muted">
                                (<?= fa_number(round(($metrics['total_users'] > 0 ? ($metrics['kyc_not_submitted'] / $metrics['total_users']) * 100 : 0), 1)) ?>%)
                            </small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- User Levels -->
    <div class="row g-3 mb-4">
        <div class="col-md-12">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">توزیع کاربران بر اساس سطح</h5>
                </div>
                <div class="card-body">
                    <?php if (!empty($metrics['users_by_level'])): ?>
                        <?php /* FIX-T4D-02: ردیف‌های users_by_level فقط slug + count دارند
                              (level_name وجود ندارد — «بدون سطح» همیشه) — نام فارسی
                              از user_levels (الگوی export/index.php FIX-H07-3). */
                        $levelNameMap = [];
                        try {
                            foreach ((array) app(\App\Models\UserLevel::class)->getActiveLevels() as $levelOpt) {
                                $slugOpt = is_scalar($levelOpt->slug ?? null) ? (string)$levelOpt->slug : '';
                                if ($slugOpt !== '') {
                                    $levelNameMap[$slugOpt] = is_scalar($levelOpt->name ?? null) ? (string)$levelOpt->name : $slugOpt;
                                }
                            }
                        } catch (\Throwable $levelErr) {
                            $levelNameMap = []; // fail-open: slug خام نمایش داده می‌شود
                        } ?>
                        <table class="table table-hover">
                            <thead class="table-light">
                                <tr>
                                    <th>سطح</th>
                                    <th>تعداد کاربران</th>
                                    <th>درصد</th>
                                    <th>نمودار</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $total = array_sum(array_map(function($item) { return $item->count; }, $metrics['users_by_level']));
                                foreach ($metrics['users_by_level'] as $level): 
                                    $percentage = $total > 0 ? ($level->count / $total) * 100 : 0;
                                ?>
                                    <tr>
                                        <td><strong><?= e($levelNameMap[(string)($level->level ?? '')] ?? ((string)($level->level ?? 'بدون سطح'))) ?></strong></td>
                                        <td><?= fa_number(number_format($level->count)) ?></td>
                                        <td><?= fa_number(round($percentage, 1)) ?>%</td>
                                        <td>
                                            <div class="progress" style="min-width: 80px;">
                                                <?php $__pct = max(0, min(100, round($percentage, 0))); ?>
                                                <div class="progress-bar" role="progressbar" style="width: <?= fa_number($__pct) ?>%;" aria-valuenow="<?= e($__pct) ?>" aria-valuemin="0" aria-valuemax="100">
                                                    <?= fa_number(round($percentage, 0)) ?>%
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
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
