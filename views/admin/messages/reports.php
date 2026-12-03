<?php
/**
 * لیست گزارش‌های پیام
 */
$title = 'گزارش‌های پیام‌ها'; /* 🛡️ FIX-T30-41: عنوان معنادار به‌جای «مدیریت» عمومی */
ob_start();
?>

<div class="bx-page-header">
    <div class="bx-page-header__left">
        <div class="bx-page-header__icon bx-page-header__icon--blue"><i class="material-icons">flag</i></div>
        <div>
            <h1 class="bx-page-header__title">گزارش‌های پیام</h1>
            <p class="bx-page-header__sub">مدیریت گزارش‌های نامناسب یا تخلفات</p>
        </div>
    </div>
    <div class="bx-page-header__actions">
        <?php /* U0 (25-a): روت /admin/messages/stats زنده است (routes/admin.php:548 → MessageModerationController::stats که admin/messages/stats را رندر می‌کند)؛ دکمهٔ «آمار» که در 24-c همراه دکمهٔ مرده حذف شده بود، اکنون به‌صورت لینک واقعی بازگردانده شد. */ ?>
        <a href="<?= url('/admin/messages/stats') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">bar_chart</i>آمار</a>
    </div>
</div>

<!-- Filters (messagesreports.js روی #status-filter سوار است — id حفظ شد) -->
<div class="bx-filter-bar">
    <div class="bx-filter-bar__fields">
        <select id="status-filter" class="bx-filter-bar__select">
            <option value="all" <?php echo $status === 'all' ? 'selected' : ''; ?>>همه وضعیت‌ها</option>
            <option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>در انتظار</option>
            <option value="resolved" <?php echo $status === 'resolved' ? 'selected' : ''; ?>>حل‌شده</option>
            <option value="dismissed" <?php echo $status === 'dismissed' ? 'selected' : ''; ?>>ردشده</option>
        </select>
    </div>
</div>

<!-- Stats (FIX-X34: اعداد واقعی از دیتابیس) -->
<?php $statusCounts = $status_counts ?? ['total' => 0, 'pending' => 0, 'resolved' => 0, 'dismissed' => 0]; ?>
<div class="bx-stats-row">
    <div class="bx-stat bx-stat--gold">
        <div class="bx-stat__icon"><i class="material-icons">flag</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)($statusCounts['total'] ?? 0))); ?></span><span class="bx-stat__lbl">کل گزارش‌ها</span></div>
    </div>
    <div class="bx-stat bx-stat--orange">
        <div class="bx-stat__icon"><i class="material-icons">hourglass_top</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)($statusCounts['pending'] ?? 0))); ?></span><span class="bx-stat__lbl">در انتظار</span></div>
    </div>
    <div class="bx-stat bx-stat--green">
        <div class="bx-stat__icon"><i class="material-icons">check_circle</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)($statusCounts['resolved'] ?? 0))); ?></span><span class="bx-stat__lbl">حل‌شده</span></div>
    </div>
    <div class="bx-stat bx-stat--blue">
        <div class="bx-stat__icon"><i class="material-icons">block</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)($statusCounts['dismissed'] ?? 0))); ?></span><span class="bx-stat__lbl">ردشده</span></div>
    </div>
</div>

<!-- Reports Table -->
<div class="bx-table-card">
    <div class="bx-table-card__header"><h3><i class="material-icons">list</i>لیست گزارش‌ها</h3></div>
    <div class="bx-table-wrap">
        <table class="bx-table">
            <thead>
                <tr>
                    <th>شناسه</th>
                    <th>گزارش‌دهنده</th>
                    <th>دلیل</th>
                    <th>وضعیت</th>
                    <th>تاریخ</th>
                    <th>اقدام</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($reports)): ?>
                    <tr><td colspan="6"><?php $__bkTitle = $title ?? null; $icon = 'flag'; $title = 'هیچ گزارشی یافت نشد'; $text = 'در حال حاضر گزارشی برای بررسی وجود ندارد.'; include view_path('partials.empty-state'); $title = $__bkTitle; ?></td></tr>
                <?php else: ?>
                    <?php foreach ($reports as $report): ?>
                        <tr>
                            <td><span class="bx-td-num">#<?php echo $report['id']; ?></span></td>
                            <td>
                                <div class="bx-user-info">
                                    <strong><?php echo e($report['reporter_name']); ?></strong>
                                    <small><?php echo e($report['reporter_email']); ?></small>
                                </div>
                            </td>
                            <td><?php echo e($report['reason']); ?></td>
                            <td><span class="bx-badge
                                <?php
                                $statusLabels = ['pending' => 'در انتظار', 'resolved' => 'حل‌شده', 'dismissed' => 'ردشده'];
                                switch($report['status']) {
                                    case 'pending': echo 'badge-warning'; break;
                                    case 'resolved': echo 'badge-success'; break;
                                    case 'dismissed': echo 'badge-muted'; break;
                                }
                                ?>
                                "><?php echo e($statusLabels[$report['status']] ?? (string)$report['status']); ?></span></td>
                            <td class="bx-td-date"><?php echo format_time($report['created_at']); ?></td>
                            <td>
                                <a href="<?= url('/admin/messages/reports/' . (int)$report['id']) ?>" class="bx-action-btn bx-action-btn--view" title="بررسی">
                                    <i class="material-icons">visibility</i>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Pagination (controller صفحات را در $total_pages می‌فرستد — قرارداد partial: $totalPages/$page) -->
<?php if ((int)($total_pages ?? 1) > 1): $totalPages = (int)($total_pages ?? 1); include view_path('partials.pagination'); endif; ?>

<?php
$content = ob_get_clean();

$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/messagesreports.js') . '"></script>';
include view_path('layouts.admin');
?>
