<?php
$title = 'ارسال‌های پارک‌شدهٔ تأیید خودکار';

ob_start();
$parkThreshold = (int)($parkThreshold ?? 10);
?>

<!-- 🛡️ FIX-N22-02: ریشهٔ URLهای عملیات برای customtasks.js (بازگردانی + تأیید/رد اجباری) -->
<div id="customTasksRoot"
     data-force-approve-url="<?= url('/admin/custom-tasks/submissions/force-approve') ?>"
     data-force-reject-url="<?= url('/admin/custom-tasks/submissions/force-reject') ?>"
     data-reset-parked-url="<?= url('/admin/custom-tasks/submissions/reset-attempts') ?>"></div>

<div class="content-header">
    <div class="d-flex justify-content-between align-items-center">
        <h4 class="page-title mb-0">
            <i class="material-icons text-primary">local_parking</i>
            <?= e($title) ?>
        </h4>
        <a href="<?= url('/admin/custom-tasks') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="material-icons">arrow_back</i> بازگشت به لیست
        </a>
    </div>
</div>

<!-- توضیح صفحه -->
<div class="alert alert-warning" role="alert">
    این ارسال‌ها پس از <?= fa_number($parkThreshold) ?> شکست متوالی، از sweep تأیید خودکار
    (CronSubmissionsJob) حذف شده‌اند و تا پیش از این صفحه هیچ دید یا راه بازگشتی نداشتند.
    با «بازگردانی به صف» شمارندهٔ شکست صفر می‌شود و دور بعدی sweep دوباره تلاش می‌کند؛
    داوری مستقیم هم با دکمه‌های تأیید/رد اجباری ممکن است.
</div>

<!-- Parked Submissions -->
<div class="card mb-4">
    <div class="card-header">
        <strong>ردیف‌های پارک‌شده (<?= fa_number((int)($total ?? 0)) ?>)</strong>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>#</th><th>ID</th><th>تسک</th><th>مجری</th><th>وضعیت</th>
                        <th>شکست‌های متوالی</th><th>تاریخ ارسال</th><th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($parked)): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">هیچ ردیف پارک‌شده‌ای وجود ندارد.</td></tr>
                    <?php else: ?>
                    <?php $rowBase = (((int)($page ?? 1)) - 1) * 30; ?>
                    <?php foreach ($parked as $idx => $s): ?>
                    <tr>
                        <td class="text-muted"><?= fa_number($rowBase + $idx + 1) ?></td>
                        <td class="fw-bold"><?= fa_number($s->id ?? 0) ?></td>
                        <td>
                            <a href="<?= url('/admin/custom-tasks/' . (int)($s->task_id ?? 0)) ?>">
                                <?= e($s->task_title ?? ('#' . ($s->task_id ?? '—'))) ?>
                            </a>
                        </td>
                        <td><?= e($s->worker_name ?? ($s->worker_email ?? ('#' . ($s->worker_id ?? '—')))) ?></td>
                        <td>
                            <span class="badge badge-warning aggr-cleaned">در انتظار داوری (پارک‌شده)</span>
                        </td>
                        <td>
                            <span class="badge badge-danger aggr-cleaned"><?= fa_number((int)($s->auto_approve_attempts ?? 0)) ?></span>
                        </td>
                        <td><?= to_jalali($s->submitted_at ?? ($s->created_at ?? '')) ?></td>
                        <td class="text-nowrap">
                            <?php /* 🛡️ FIX-N22-02: راه بازگشت به صف sweep */ ?>
                            <button type="button" class="btn btn-warning btn-sm btn-reset-parked" data-id="<?= (int)($s->id ?? 0) ?>">
                                بازگردانی به صف
                            </button>
                            <button type="button" class="btn btn-success btn-sm btn-force-approve" data-id="<?= (int)($s->id ?? 0) ?>">تأیید اجباری</button>
                            <button type="button" class="btn btn-outline-danger btn-sm btn-force-reject" data-id="<?= (int)($s->id ?? 0) ?>">رد اجباری</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    $page = (int)($page ?? 1);
    $totalPages = (int)($pages ?? 1);
    if ($totalPages > 1) { include view_path('partials.pagination'); } ?>
</div>

<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/customtasks.js') . '"></script>';
include view_path('layouts.admin');
?>
