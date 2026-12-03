<?php
$title = 'گزارش‌های باگ';

$reports = $reports ?? [];
/* FIX-R13B: کنترلر «page» را پاس می‌دهد ولی ویو «currentPage» می‌خواند →
   هایلایت صفحهٔ فعال صفحه‌بندی همیشه روی صفحهٔ ۱ می‌ماند */
$page = $page ?? 1;
$totalPages = $totalPages ?? 1;

// FIX (8-e): ستون‌های user_name/title/priority_label/status_label در bug_reports
// وجود ندارند (اسکیمای زنده: user_id + JOIN users.full_name + page_title/description؛
// ENUM وضعیت: open/answered/in_progress/on_hold/closed؛ اولویت: low/normal/high/urgent/critical)
$bugStatusLabel = [
    'open' => 'باز', 'answered' => 'پاسخ داده شد', 'in_progress' => 'در حال بررسی',
    'on_hold' => 'معلق', 'closed' => 'بسته شده',
];
$bugPriorityLabel = [
    'low' => 'کم', 'normal' => 'متوسط', 'high' => 'بالا',
    'urgent' => 'فوری', 'critical' => 'بحرانی',
];
ob_start();
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0">
        <span class="material-icons align-middle me-2">bug_report</span>
        گزارش‌های باگ کاربران
    </h4>
</div>

<?php if (empty($reports)): ?>
<div class="empty-box">
    <span class="empty-box__icon"><span class="material-icons">bug_report</span></span>
    <p class="empty-box__title">هیچ گزارش باگی یافت نشد</p>
    <p class="empty-box__desc">وقتی کاربران مشکلی گزارش کنند، اینجا نمایش داده می‌شود.</p>
</div>
<?php else: ?>
<div class="card shadow-sm border-0">
    <div class="card-body p-0">
        <table class="table table-hover">
            <thead>
                <tr>
                    <th>#</th>
                    <th>کاربر</th>
                    <th>عنوان</th>
                    <th>اولویت</th>
                    <th>وضعیت</th>
                    <th>تاریخ</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reports as $r): ?>
                <?php $bugTitle = trim((string)($r->page_title ?? '')) !== '' ? (string)$r->page_title : (string)($r->description ?? ''); ?>
                <tr>
                    <td><?= e($r->id) ?></td>
                    <td><?= e($r->full_name ?? 'ناشناس') ?></td>
                    <td><?= e(mb_substr($bugTitle, 0, 60)) ?><?= mb_strlen($bugTitle) > 60 ? '...' : '' ?></td>
                    <td>
                        <span class="badge badge-<?= in_array($r->priority, ['high', 'urgent', 'critical'], true) ? 'danger' : ($r->priority === 'normal' ? 'warning' : 'secondary') ?>">
                            <?= e($bugPriorityLabel[$r->priority] ?? ($r->priority ?? '—')) ?>
                        </span>
                    </td>
                    <td>
                        <span class="badge badge-<?= $r->status === 'closed' ? 'success' : ($r->status === 'open' ? 'danger' : 'warning') ?>">
                            <?= e($bugStatusLabel[$r->status] ?? ($r->status ?? '—')) ?>
                        </span>
                    </td>
                    <td class="text-muted small"><?= e(to_jalali($r->created_at)) ?></td>
                    <td>
                        <a href="<?= url('/admin/bug-reports/' . $r->id) ?>" class="btn btn-view-custom btn-sm">
                            <span class="material-icons">visibility</span>
                            مشاهده
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
/* FIX-R29B (رفتار مصوب راند ۲۹): pager فیلترهای GET فعلی را بین صفحات حفظ می‌کند.
   این نقطه از راند 28-c بدون کلوژر، با fallback خودِ partial کار می‌کند (مسیر جاری از
   strtok(REQUEST_URI) شامل base path + کل $_GET به‌جز جایگزینی page) → فیلترهای خارجی
   (status/priority/category/date_from/date_to/search که BugReportController::index:47-56
   می‌خواند؛ فرم در این ویو نیست و فیلترها از لینک‌های بیرونی می‌آیند) در هر صفحه می‌مانند.
   base همین مسیر /admin/bug-reports است — هم‌سایر مصرف‌کننده‌های fallback (fraud/logs و...). */
$totalPages = (int)($totalPages ?? 1);
if ($totalPages > 1): ?>
<?php include view_path('partials.pagination'); ?>
<?php endif; ?>
<?php endif; ?>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
