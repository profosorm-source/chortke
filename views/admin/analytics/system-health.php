<?php
$title = 'مدیریت';
ob_start();
?>
<div class="container-fluid py-4">
    <div class="row mb-4">
        <div class="col-md-8">
            <h1><?= e($title) ?></h1>
            <!-- 🛡️ FIX-S31-33: نمایش بازهٔ انتخابی — آمار فقط همین پنجره را می‌پوشاند -->
            <p class="text-muted mb-0 small">بازهٔ تحلیل: <?= fa_number((string)($metrics['period_hours'] ?? 24)) ?> ساعت اخیر</p>
        </div>
        <div class="col-md-4 text-end">
            <div class="btn-group" role="group">
                <a href="<?= url('/admin/analytics/system-health?period=day') ?>" class="btn btn-outline-primary <?= $period === 'day' ? 'active' : '' ?>">امروز</a>
                <a href="<?= url('/admin/analytics/system-health?period=week') ?>" class="btn btn-outline-primary <?= $period === 'week' ? 'active' : '' ?>">هفته</a>
                <a href="<?= url('/admin/analytics/system-health?period=month') ?>" class="btn btn-outline-primary <?= $period === 'month' ? 'active' : '' ?>">ماه</a>
                <a href="<?= url('/admin/analytics/system-health?period=year') ?>" class="btn btn-outline-primary <?= $period === 'year' ? 'active' : '' ?>">سال</a>
            </div>
        </div>
    </div>

    <!-- System Health Metrics Cards -->
    <!-- 🛡️ FIX-S31-33: کارت‌ها از تلمتری واقعی (performance_transactions/sentry_events) -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">میانگین پاسخ</h6>
                    <h2 class="text-primary"><?= $metrics['performance']['total_requests'] > 0
                        ? fa_number(number_format($metrics['performance']['avg_response_time'], 2)) . 'ms'
                        : '—' /* 🛡️ FIX-S31-33: بدون داده، عدد صفرِ دروغین نشان داده نمی‌شود */ ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">دسترس‌پذیری (برآورد)</h6>
                    <h2 class="text-success"><?= $metrics['performance']['uptime'] !== null
                        ? fa_number(number_format($metrics['performance']['uptime'], 1)) . '%'
                        : '—' ?></h2>
                    <!-- 🛡️ FIX-S31-33: این شاخص «نسبت درخواست‌های بدون‌خطا در بازه» است، نه SLA واقعی -->
                    <small class="text-muted">نمایندهٔ دسترس‌پذیری در بازه — نه SLA</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">خطاها (سطوح خطا)</h6>
                    <h2 class="text-danger"><?= fa_number(number_format($metrics['errors']['total'])) ?></h2>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body text-center">
                    <h6 class="text-muted">کاربران آنلاین</h6>
                    <h2 class="text-info"><?= fa_number(number_format($metrics['users']['online'])) ?></h2>
                </div>
            </div>
        </div>
    </div>

    <!-- Performance Metrics -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">متریک‌های عملکرد</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>میانگین زمان پاسخ</td>
                            <td><strong class="text-primary"><?= $metrics['performance']['total_requests'] > 0
                                ? fa_number(number_format($metrics['performance']['avg_response_time'], 2)) . 'ms'
                                : '—' ?></strong></td>
                        </tr>
                        <tr>
                            <td>حداکثر زمان پاسخ</td>
                            <td><strong class="text-warning"><?= $metrics['performance']['total_requests'] > 0
                                ? fa_number(number_format($metrics['performance']['max_response_time'], 2)) . 'ms'
                                : '—' ?></strong></td>
                        </tr>
                        <tr>
                            <td>کل درخواست‌ها</td>
                            <td><strong><?= fa_number(number_format($metrics['performance']['total_requests'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>درخواست‌های موفق</td>
                            <td><strong class="text-success"><?= fa_number(number_format($metrics['performance']['successful_requests'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>درخواست‌های ناموفق</td>
                            <td><strong class="text-danger"><?= fa_number(number_format($metrics['performance']['failed_requests'])) ?></strong></td>
                        </tr>
                        <tr>
                            <!-- 🛡️ FIX-S31-33: کندیِ واقعی از duration > ۱۰۰۰ms در همین پنجره -->
                            <td>درخواست‌های کند (&gt;۱ ثانیه)</td>
                            <td><strong class="text-warning"><?= fa_number(number_format($metrics['performance']['slow_count'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>دسترس‌پذیری (برآورد)</td>
                            <td><strong class="text-success"><?= $metrics['performance']['uptime'] !== null
                                ? fa_number(number_format($metrics['performance']['uptime'], 1)) . '%'
                                : '—' ?></strong></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">آمار خطاها</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>کل خطاها (error/fatal/critical)</td>
                            <td><strong class="text-danger"><?= fa_number(number_format($metrics['errors']['total'])) ?></strong></td>
                        </tr>
                        <tr>
                            <!-- 🛡️ FIX-S31-33: شمارش بر اساس سطح رویداد در sentry_events (خطاهای ۵۰۰/۴۰۴/۴۰۳ در این جدول موجود نیست) -->
                            <td>بحرانی/مرگبار (fatal+critical)</td>
                            <td><strong class="text-danger"><?= fa_number(number_format($metrics['errors']['critical_errors'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>خطا (error)</td>
                            <td><strong class="text-warning"><?= fa_number(number_format($metrics['errors']['error_level'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>هشدار (warning)</td>
                            <td><strong class="text-secondary"><?= fa_number(number_format($metrics['errors']['warning_events'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>نرخ خطا</td>
                            <td><strong class="text-danger"><?= fa_number(number_format($metrics['performance']['error_rate'], 2)) ?>%</strong></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Resource Usage -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">استفاده از منابع</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <!-- 🛡️ FIX-S31-33: CPU اندازه‌گیری‌شده‌ای نداریم — مقدار جعلیِ ۰ → «نامشخص» -->
                            <td>مصرف CPU</td>
                            <td>
                                <strong class="text-muted">نامشخص</strong>
                                <small class="text-muted d-block">در لایهٔ PHP اندازه‌گیری نمی‌شود</small>
                            </td>
                        </tr>
                        <tr>
                            <!-- 🛡️ FIX-S31-33: حافظهٔ «فرایند PHP» نسبت به memory_limit — نه حافظهٔ میزبان -->
                            <td>حافظهٔ فرایند PHP</td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="progress flex-grow-1 me-2" style="min-width: 80px;">
                                        <div class="progress-bar bg-warning" role="progressbar" style="width: <?= e(max(0, min(100, (float)$metrics['resources']['process_memory_percent']))) ?>%;" aria-valuenow="<?= e($metrics['resources']['process_memory_percent']) ?>" aria-valuemin="0" aria-valuemax="100">
                                            <?= e($metrics['resources']['process_memory_percent']) ?>%
                                        </div>
                                    </div>
                                    <strong class="text-warning"><?= e($metrics['resources']['process_memory_percent']) ?>%</strong>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td>مصرف دیسک</td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="progress flex-grow-1 me-2" style="min-width: 80px;">
                                        <div class="progress-bar bg-danger" role="progressbar" style="width: <?= e(max(0, min(100, (float)$metrics['resources']['disk_usage']))) ?>%;" aria-valuenow="<?= e($metrics['resources']['disk_usage']) ?>" aria-valuemin="0" aria-valuemax="100">
                                            <?= e($metrics['resources']['disk_usage']) ?>%
                                        </div>
                                    </div>
                                    <strong class="text-danger"><?= e($metrics['resources']['disk_usage']) ?>%</strong>
                                </div>
                            </td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">آمار کاربران</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>کاربران آنلاین</td>
                            <td><strong class="text-success"><?= fa_number(number_format($metrics['users']['online'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کاربران فعال امروز</td>
                            <td><strong class="text-primary"><?= fa_number(number_format($metrics['users']['active_today'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کل کاربران</td>
                            <td><strong><?= fa_number(number_format($metrics['users']['total'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کاربران جدید امروز</td>
                            <td><strong class="text-info"><?= fa_number(number_format($metrics['users']['new_today'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کاربران غیرفعال</td>
                            <td><strong class="text-muted"><?= fa_number(number_format($metrics['users']['inactive'])) ?></strong></td>
                        </tr>
                    </table>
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
