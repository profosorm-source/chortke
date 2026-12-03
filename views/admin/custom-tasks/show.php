<?php
$title = 'جزئیات تسک سفارشی #' . ($task->id ?? '');

ob_start();
$statusLabels = $statusLabels ?? [];
$submissionStatusLabels = $submissionStatusLabels ?? [];
?>

<!-- 🛡️ FIX-M22-05: ریشهٔ URLهای عملیات سریع برای customtasks.js (تأیید/رد اجباری) -->
<div id="customTasksRoot" data-force-approve-url="<?= url('/admin/custom-tasks/submissions/force-approve') ?>" data-force-reject-url="<?= url('/admin/custom-tasks/submissions/force-reject') ?>"></div>

<div class="content-header">
    <div class="d-flex justify-content-between align-items-center">
        <h4 class="page-title mb-0">
            <i class="material-icons text-primary">assignment</i>
            <?= e($title) ?>
        </h4>
        <a href="<?= url('/admin/custom-tasks') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="material-icons">arrow_back</i> بازگشت به لیست
        </a>
    </div>
</div>

<!-- Task Info -->
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>اطلاعات تسک</strong>
        <span class="badge <?= ($task->status ?? '') === 'active' ? 'badge-success' : (($task->status ?? '') === 'pending_review' ? 'badge-warning' : 'badge-secondary') ?> aggr-cleaned">
            <?= e($statusLabels[$task->status ?? ''] ?? ($task->status ?? '—')) ?>
        </span>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-3 mb-2">
                <div class="text-muted">شناسه</div>
                <div class="fw-bold"><?= fa_number($task->id ?? 0) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">کاربر</div>
                <div class="fw-bold"><?= e($task->user_name ?? ($task->user_email ?? ('#' . ($task->user_id ?? '—')))) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">نوع تسک</div>
                <div class="fw-bold"><?= e($task->task_type ?? '—') ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">نوع اثبات</div>
                <div class="fw-bold"><?= e($task->proof_type ?? '—') ?></div>
            </div>
            <div class="col-md-12 mb-2">
                <div class="text-muted">عنوان</div>
                <div class="fw-bold fs-5"><?= e($task->title ?? '—') ?></div>
            </div>
            <?php if (!empty($task->description)): ?>
            <div class="col-md-12 mb-2">
                <div class="text-muted">توضیحات</div>
                <div ><?= nl2br(e($task->description)) ?></div>
            </div>
            <?php endif; ?>
            <div class="col-md-3 mb-2">
                <div class="text-muted">بودجه کل</div>
                <div class="fw-bold"><?= /* FIX-M22-MED (T22-13/D3-N7): اعشار/برچسب از ارز رکورد (ads.currency) — قبلاً بدون واحد در تتر */ money_label($task->total_budget ?? 0, (string)($task->currency ?? 'irt')) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">باقیمانده</div>
                <div class="fw-bold <?= (($task->remaining_budget ?? 0) <= 0) ? 'text-danger' : 'text-success' ?>">
                    <?= /* FIX-M22-MED (T22-13/D3-N7): اعشار/برچسب از ارز رکورد */ money_label($task->remaining_budget ?? 0, (string)($task->currency ?? 'irt')) ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">قیمت هر تسک</div>
                <div class="fw-bold"><?= /* FIX-M22-MED (T22-13/D3-N7): قبلاً بدون واحد و بدون اعشار تتر */ money_label($task->price_per_task ?? 0, (string)($task->currency ?? 'irt')) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">کارمزد</div>
                <?php /* FIX (R35): site_fee_amount ستون شبح ads است؛ کارمزد = بودجه × کمیسیون سایت (عین FIX 8-e در admin/custom-tasks/index.php:78) */ $feeAmount = (float)($task->total_budget ?? 0) * (float)($task->site_commission_percent ?? 0) / 100; ?>
                <div class="fw-bold"><?= /* FIX-M22-MED (T22-13/D3-N7): قبلاً بدون واحد و بدون اعشار تتر */ money_label($feeAmount, (string)($task->currency ?? 'irt')) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">تعداد کل</div>
                <div class="fw-bold"><?= fa_number($task->total_count ?? ($task->total_quantity ?? 0)) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">تکمیل‌شده</div>
                <div class="fw-bold"><?= fa_number($task->completed_count ?? 0) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">در حال انجام</div>
                <div class="fw-bold"><?= fa_number($task->pending_count ?? 0) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">مهلت (ساعت)</div>
                <div class="fw-bold"><?= /* FIX-M22-MED (T22-20): اسکیما ads ستون deadline_hours دارد (ستون deadline وجود ندارد) — فالبک ۲۴ هم‌ارز CustomTaskExecutorService */ fa_number((int)($task->deadline_hours ?? 24)) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Submissions -->
<div class="card mb-4">
    <div class="card-header">
        <!-- 🧹 FIX-COSMET-15 (A2-N3/متوسط): شمارش واقعی کل به‌جای سقف صفحهٔ جاری + صفحه‌بندی -->
        <strong>Submissions (<?= fa_number((int)($totalSubmissions ?? count($submissions ?? []))) ?>)</strong>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>#</th><th>ID</th><th>کاربر</th><th>وضعیت</th>
                        <th>مدرک</th><th>تاریخ ارسال</th><th>تاریخ بررسی</th><th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($submissions)): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">Submission‌ای ثبت نشده.</td></tr>
                    <?php else: ?>
                    <?php /* 🧹 FIX-COSMET-15 (A2-N3/متوسط): شمارهٔ ردیف ادامه‌دار بین صفحات */ $rowBase = (((int)($page ?? 1)) - 1) * 30; ?>
                    <?php foreach ($submissions as $idx => $s): ?>
                    <tr>
                        <td class="text-muted"><?= fa_number($rowBase + $idx + 1) ?></td>
                        <td class="fw-bold"><?= fa_number($s->id ?? 0) ?></td>
                        <td ><?= e($s->worker_name ?? ($s->worker_username ?? ('#' . ($s->worker_id ?? '—')))) ?></td>
                        <td>
                            <span class="badge <?= ($s->status ?? '') === 'approved' ? 'badge-success' : (($s->status ?? '') === 'rejected' ? 'badge-danger' : 'badge-warning') ?> aggr-cleaned">
                                <?= e($submissionStatusLabels[$s->status ?? ''] ?? ($s->status ?? '—')) ?>
                            </span>
                            <?php /* 🛡️ FIX-N22-02: نشان پارک‌شدهٔ sweep — دید محلی همان‌جایی که ادمیل داوری می‌کند؛ ابزار بازگردانی در صفحهٔ اختصاصی */ ?>
                            <?php if ((string)($s->status ?? '') === 'submitted' && (int)($s->auto_approve_attempts ?? 0) >= \App\Models\CustomTaskSubmissionModel::AUTO_APPROVE_PARK_THRESHOLD): ?>
                                <span class="badge badge-danger aggr-cleaned">پارک‌شدهٔ sweep (<?= fa_number((int)($s->auto_approve_attempts ?? 0)) ?> شکست)</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php /* 🛡️ FIX-M22-05: همهٔ کانال‌های مدرک (url/file/code/text/data) — داوری بدون دیدن مدرک ممنوع؛
                               فایل‌های task-proofs از مسیر کنترل‌شدهٔ /file/view سرو می‌شوند که برای ادمین مجاز است */ ?>
                            <?php if (!empty($s->proof_url)): ?>
                                <div><a href="<?= sanitize_url($s->proof_url) ?>" rel="noopener noreferrer" target="_blank">لینک مدرک</a></div>
                            <?php endif; ?>
                            <?php if (!empty($s->proof_file)): ?>
                                <div><a href="<?= url('/file/view/task-proofs/' . rawurlencode(basename($s->proof_file))) ?>" target="_blank">فایل مدرک (دانلود)</a></div>
                            <?php endif; ?>
                            <?php if (!empty($s->proof_code)): ?>
                                <div><small>کد: <code><?= e($s->proof_code) ?></code></small></div>
                            <?php endif; ?>
                            <?php if (!empty($s->proof_text)): ?>
                                <div class="text-muted"><small><?= e(mb_substr($s->proof_text, 0, 120)) ?><?= (mb_strlen($s->proof_text ?? '') > 120) ? '…' : '' ?></small></div>
                            <?php endif; ?>
                            <?php if (!empty($s->proof_data)): ?>
                                <details><summary class="text-muted"><small>دادهٔ ساختاریافته</small></summary><pre class="mb-0" style="white-space:pre-wrap; font-size:11px;"><?= e($s->proof_data) ?></pre></details>
                            <?php endif; ?>
                            <?php if (empty($s->proof_url) && empty($s->proof_file) && empty($s->proof_code) && empty($s->proof_text)): ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td ><?= to_jalali($s->submitted_at ?? ($s->created_at ?? '')) ?></td>
                        <td ><?= to_jalali($s->reviewed_at ?? '') ?></td>
                        <?php /* 🛡️ FIX-M22-05: اندپوینت‌های force که تا این‌جا هیچ UIای نداشتند (مسیرها از قبل در routes/admin.php ثبت بودند) */ ?>
                        <td class="text-nowrap">
                            <?php if (in_array((string)($s->status ?? ''), ['submitted', 'disputed', 'rejected'], true)): ?>
                                <button type="button" class="btn btn-success btn-sm btn-force-approve" data-id="<?= (int)($s->id ?? 0) ?>">تأیید اجباری</button>
                            <?php endif; ?>
                            <?php if (in_array((string)($s->status ?? ''), ['submitted', 'disputed', 'approved'], true)): ?>
                                <button type="button" class="btn btn-outline-danger btn-sm btn-force-reject" data-id="<?= (int)($s->id ?? 0) ?>">رد اجباری</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php /* 🧹 FIX-COSMET-15 (A2-N3/متوسط): pager با partial مشترک — ردیف ۳۱+ اکنون قابل‌دسترس */
    $page = (int)($page ?? 1);
    $totalPages = (int)($totalPages ?? 1);
    if ($totalPages > 1) { include view_path('partials.pagination'); } ?>
</div>

<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/customtasks.js') . '"></script>';
include view_path('layouts.admin');
?>