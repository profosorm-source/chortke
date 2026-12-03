<?php
$title = 'مدیریت Cron Jobs';
ob_start();
// R27-a: منطق اپ (رجیستری واقعی Scheduler، محاسبهٔ «آخرین اجرا»، برچسب‌های فارسی دوره‌ها،
// توضیح جاب‌ها) به CronController::index() منتقل شد — این ویو فقط رندر می‌کند و
// $jobs (آرایهٔ آمادهٔ نمایش: name/intervalLabel/description/lastRun/status) دریافت می‌کند.
?>

<!-- 🛡️ FIX-ADMIN-PAGE-JS-DATA: بوت‌استرپ JSON برای JS صفحه (استخراج‌شده CSP) -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="cron-index-data"><?= json_encode([url('/admin/cron/run'), csrf_token(), url('/admin/cron/run'), csrf_token()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<div class="main-content">
<div class="container-fluid py-4">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="mb-0">⏱ مدیریت Cron Jobs</h4>
        <button class="btn btn-success" data-click="runCron" id="runBtn">
            <span class="material-icons align-middle">play_arrow</span>
            اجرای همه
        </button>
    </div>

    <!-- دستور crontab -->
    <div class="card border-warning mb-4">
        <div class="card-header bg-warning text-dark">
            <strong>⚙️ تنظیم در سرور (crontab)</strong>
        </div>
        <div class="card-body">
            <p class="mb-2 small">این دستور را به crontab سرور اضافه کنید تا هر دقیقه اجرا شود:</p>
            <div class="input-group">
                <input type="text" class="form-control font-monospace bg-dark text-light"
                       value="* * * * * <?= e(PHP_BINARY) ?> <?= e(BASE_PATH) ?>/cron.php >> /var/log/chortke-cron.log 2>&1"
                       id="cronCmd" readonly>
                <button class="btn btn-outline-secondary" data-click="copyCron">
                    <span class="material-icons align-middle">content_copy</span> کپی
                </button>
            </div>
        </div>
    </div>

    <!-- وضعیت job ها -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <h6 class="mb-0">وضعیت Job ها (<?= fa_number((string)count($jobs)) ?> جاب از رجیستری واقعی Scheduler)</h6>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive" style="max-height: 34rem; overflow-y: auto;">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>نام Job</th>
                            <th>زمانبندی</th>
                            <th>آخرین اجرا</th>
                            <th>وضعیت</th>
                            <th>اجرای دستی</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($jobs as $job): ?>
                        <tr id="row-<?= e($job['name']) ?>">
                            <td>
                                <strong><?= e($job['name']) ?></strong>
                                <div class="small text-muted"><?= e($job['description']) ?></div>
                            </td>
                            <td><span class="badge bg-light text-dark"><?= e($job['intervalLabel']) ?></span></td>
                            <td class="small text-muted last-run-<?= e($job['name']) ?>"><?= e($job['lastRun']) ?></td>
                            <td class="status-<?= e($job['name']) ?>">
                                <?php if ($job['status'] === 'never'): ?>
                                    <span class="badge bg-secondary">اجرا نشده</span>
                                <?php elseif ($job['status'] === 'recent'): ?>
                                    <span class="badge bg-success">فعال</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">قدیمی</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button class="btn btn-sm btn-outline-primary"
                                        data-click="runSingle" data-args="<?= e($job['name']) ?>" data-pass-el
                                        title="اجرای اجباری این job">
                                    <span class="material-icons">play_circle</span>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- خروجی اجرا -->
    <div id="cronOutput" class="card border-0 shadow-sm mt-4 d-none">
        <div class="card-header bg-dark text-light d-flex justify-content-between align-items-center">
            <h6 class="mb-0">خروجی اجرا</h6>
            <button class="btn btn-sm btn-outline-light" data-toggle-class="d-none" data-target="#cronOutput" data-mode="add">بستن</button>
        </div>
        <div class="card-body bg-dark text-light font-monospace small" id="cronResult">
        </div>
    </div>

</div>
</div>
<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/cronindex.js') . '"></script>';
include view_path('layouts.admin');
?>
