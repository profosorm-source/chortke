<?php $title = 'جزئیات گزارش #' . $report->id;  ob_start(); ?>

<?php
// FIX (8-e): برچسب‌ها با ENUMهای واقعیِ زنده هم‌تراز شدند:
//   status: open/answered/in_progress/on_hold/closed | priority: low/normal/high/urgent/critical
//   category: ui/functional/performance/security/other (CreateBugReportRequest)
$statusLabels = [
    'open' => ['باز', 'bg-primary'], 'answered' => ['پاسخ داده شد', 'bg-info'],
    'in_progress' => ['در حال بررسی', 'bg-info'], 'on_hold' => ['معلق', 'bg-warning'],
    'closed' => ['بسته شده', 'bg-secondary'],
];
$priorityLabels = [
    'low' => ['کم', 'bg-secondary'], 'normal' => ['متوسط', 'bg-info'],
    'high' => ['بالا', 'bg-warning'], 'urgent' => ['فوری', 'bg-orange'], 'critical' => ['بحرانی', 'bg-danger'],
];
$categoryLabels = [
    'ui' => 'ظاهری', 'functional' => 'عملکردی', 'performance' => 'کارایی',
    'security' => 'امنیتی', 'other' => 'سایر',
];
?>

<!-- 🛡️ FIX-S30-06 (R74): بوت‌استرپ JSON برای bugreportsshow.js — این المان و تگ
     اسکریپت هر دو غایب بودند → دکمه‌های تغییر وضعیت/اولویت/کامنت/مشکوک/حذف در UI
     مرده بودند. الگوی FIX-X126 (tickets/show)؛ قرارداد آرایه: [reportId, csrfToken, baseUrl, redirectUrl] -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="bug-reports-show-data"><?= json_encode([
    (int) $report->id,
    csrf_token(),
    url('/admin/bug-reports'),
    url('/admin/bug-reports'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<div class="container-fluid">
    <a href="<?= url('/admin/bug-reports') ?>" class="btn btn-sm btn-outline-secondary mb-3">
        <span class="material-icons">arrow_forward</span> بازگشت
    </a>

    <div class="row">
        <!-- اطلاعات اصلی -->
        <div class="col-lg-8">
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h6 class="mb-0">گزارش #<?= e($report->id) ?></h6>
                    <div>
                        <?php if ($report->is_suspicious): ?>
                            <span class="badge bg-danger me-1">⚠️ مشکوک</span>
                        <?php endif; ?>
                        <?php $st = $statusLabels[$report->status] ?? ['?', 'bg-secondary']; ?>
                        <span class="badge <?= e($st[1]) ?>"><?= e($st[0]) ?></span>
                        <?php $pri = $priorityLabels[$report->priority] ?? ['?', 'bg-secondary']; ?>
                        <span class="badge <?= e($pri[1]) ?>"><?= e($pri[0]) ?></span>
                    </div>
                </div>
                <div class="card-body">
                    <div class="row mb-3">
                        <div class="col-md-3"><strong>کاربر:</strong> <?= $report->user_id ? '#' . e((string)$report->user_id) : 'ناشناس' ?></div>
                        <div class="col-md-3"><strong>دسته:</strong> <?= e($categoryLabels[$report->category] ?? ($report->category ?? '—')) ?></div>
                        <div class="col-md-3"><strong>تاریخ:</strong> <?= e(to_jalali($report->created_at ?? '')) ?></div>
                        <div class="col-md-3"><strong>آخرین به‌روزرسانی:</strong> <?= e(to_jalali($report->updated_at ?? '')) ?></div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-8"><strong>عامل کاربر (User Agent):</strong> <?= e(mb_substr((string)($report->user_agent ?? '—'), 0, 80)) ?></div>
                        <div class="col-md-4"><strong>رزولوشن:</strong> <?= e($report->screen_resolution ?? '—') ?></div>
                    </div>
                    <div class="mb-3">
                        <strong>صفحه:</strong> <code dir="ltr"><?= e($report->page_url ?? '') ?></code>
                    </div>
                    <div class="mb-3">
                        <strong>IP:</strong> <code><?= e($report->ip_address ?? '') ?></code>
                        <?php if ($report->device_fingerprint): ?>
                            &nbsp; <strong>FP:</strong> <code><?= e(\mb_substr($report->device_fingerprint, 0, 16)) ?>...</code>
                        <?php endif; ?>
                    </div>

                    <hr>
                    <strong>توضیحات:</strong>
                    <?php /* 🛡️ FIX-T30-03/T30-09 (قرارداد واحد FIX-CH33): description خام
                       ذخیره می‌شود (وب و API) — escape فقط همین‌جا در خروجی. */ ?>
                    <div class="p-3 bg-light rounded mt-2"><?= e($report->description ?? '') ?></div>

                    <?php if ($report->screenshot_path): ?>
                        <?php
                        // 🛡️ FIX-H18: مقدار stored قابل دست‌کاری است (Stored XSS در href/src).
                        // فقط مسیرِ تصویرِ وایت‌لیست‌شده (بدون scheme/traversal/HTML) رندر می‌شود
                        // و خروجی با e() escape می‌شود؛ مقدار نامعتبر اصلاً نمایش داده نمی‌شود.
                        $shotPath = \App\Services\TicketService::validateScreenshotPath(str_value($report->screenshot_path));
                        ?>
                        <?php if ($shotPath !== null): ?>
                        <div class="mt-3">
                            <strong>اسکرین‌شات:</strong><br>
                            <?php /* 🛡️ FIX-T30-N1: فایل در storage/uploads/bug-reports خصوصی است —
                               asset() عمومی ۴۰۴ دائمی می‌ساخت؛ مسیر صحیح سروِ گارددار FileController
                               است (ادمین: دسترسی کامل از شاخهٔ isAdmin). */ $shotUrl = url('/file/view/bug-reports/' . rawurlencode(basename($shotPath))); ?>
                            <a href="<?= e($shotUrl) ?>" rel="noopener noreferrer" target="_blank">
                                <img src="<?= e($shotUrl) ?>" alt="screenshot" class="mt-1 aggr-cleaned">
                            </a>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- پیام‌ها -->
            <div class="card">
                <div class="card-header"><h6 class="mb-0">پیام‌ها و یادداشت‌ها</h6></div>
                <div class="card-body">
                    <?php if (!empty($comments)): ?>
                        <?php /* FIX (8-e) + 🛡️ FIX-S30-N1 (R74): getBugReportComments اکنون
                               user_type (از RBAC: user_roles/roles) و user_full_name
                               (JOIN users) را به‌عنوان alias برمی‌گرداند — پاسخ پشتیبانی
                               از کامنت کاربر قابل تمایز است. */ ?>
                        <?php foreach ($comments as $c): ?>
                            <div class="d-flex mb-3">
                                <div class="p-3 rounded">
                                    <div class="d-flex justify-content-between mb-1">
                                        <strong>
                                            <?= ($c->user_type ?? '') === 'admin' ? 'تیم پشتیبانی' : ($c->user_id ? 'کاربر #' . e((string)$c->user_id) : 'ناشناس') ?>
                                            <?php if (!empty($c->is_internal)): /* 🛡️ FIX-S30-27 (R77): نشان یادداشت داخلی */ ?>
                                                <span class="badge badge-warning">یادداشت داخلی</span>
                                            <?php endif; ?>
                                        </strong>
                                        <small class="text-muted"><?= e(to_jalali($c->created_at ?? '')) ?></small>
                                    </div>
                                    <div><?= e($c->comment) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="text-muted text-center">بدون پیام</p>
                    <?php endif; ?>

                    <hr>
                    <div class="row g-2">
                        <div class="col-md-9">
                            <textarea id="adminComment" class="form-control form-control-sm" rows="2" placeholder="پاسخ یا یادداشت..."></textarea>
                        </div>
                        <div class="col-md-3 d-flex flex-column gap-1">
                            <div class="form-check form-check-inline">
                                <input type="checkbox" id="isInternal" class="form-check-input">
                                <label for="isInternal" class="form-check-label">یادداشت داخلی</label>
                            </div>
                            <button class="btn btn-sm btn-primary" id="sendAdminComment">ارسال پیام</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- پنل کناری -->
        <div class="col-lg-4">
            <!-- تغییر وضعیت -->
            <div class="card mb-3">
                <div class="card-header"><h6 class="mb-0">تغییر وضعیت</h6></div>
                <div class="card-body">
                    <select id="changeStatus" class="form-select form-select-sm mb-2">
                        <?php foreach ($statusLabels as $k => $v): ?>
                            <option value="<?= e($k) ?>" <?= $report->status === $k ? 'selected' : '' ?>><?= e($v[0]) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <textarea id="statusNote" class="form-control form-control-sm mb-2" rows="2" placeholder="یادداشت (اختیاری)"></textarea>
                    <button class="btn btn-sm btn-primary w-100" id="applyStatus">اعمال تغییر</button>
                </div>
            </div>

            <!-- تغییر اولویت -->
            <div class="card mb-3">
                <div class="card-header"><h6 class="mb-0">اولویت</h6></div>
                <div class="card-body">
                    <select id="changePriority" class="form-select form-select-sm mb-2">
                        <?php foreach ($priorityLabels as $k => $v): ?>
                            <option value="<?= e($k) ?>" <?= $report->priority === $k ? 'selected' : '' ?>><?= e($v[0]) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-sm btn-warning w-100" id="applyPriority">تغییر اولویت</button>
                </div>
            </div>

            <!-- عملیات -->
            <div class="card">
                <div class="card-header"><h6 class="mb-0">عملیات</h6></div>
                <div class="card-body d-flex flex-column gap-2">
                    <button class="btn btn-sm btn-outline-danger" id="toggleSuspicious">
                        <?= $report->is_suspicious ? '✅ حذف برچسب مشکوک' : '⚠️ علامت‌گذاری مشکوک' ?>
                    </button>
                    <button class="btn btn-sm btn-outline-danger" id="deleteReport">🗑️ حذف گزارش</button>
                </div>
            </div>
        </div>
    </div>
</div>




<?php $content = ob_get_clean();
// 🛡️ FIX-S30-06 (R74): لود اسکریپت اکشن‌های صفحه (الگوی tickets/show.php)
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/bugreportsshow.js') . '"></script>';
include view_path('layouts.admin'); ?>
