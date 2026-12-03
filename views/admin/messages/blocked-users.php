<?php
/**
 * لیست کاربران مسدود
 */
$title = 'کاربران مسدودشده'; /* 🛡️ FIX-T30-41: عنوان معنادار به‌جای «مدیریت» عمومی */
ob_start();
?>

<div class="bx-page-header">
    <div class="bx-page-header__left">
        <div class="bx-page-header__icon bx-page-header__icon--red"><i class="material-icons">block</i></div>
        <div>
            <h1 class="bx-page-header__title">کاربران مسدود</h1>
            <p class="bx-page-header__sub">مدیریت بین کاربران و بررسی بلاک‌ها</p>
        </div>
    </div>
    <div class="bx-page-header__actions">
        <a href="<?= url('/admin/messages/reports') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">arrow_back</i>بازگشت به گزارش‌ها</a>
    </div>
</div>

<div class="bx-table-card">
    <div class="bx-table-card__header"><h3><i class="material-icons">block</i>لیست بلاک‌ها</h3></div>
    <div class="bx-table-wrap">
        <table class="bx-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>مسدود کننده</th>
                    <th>مسدود شده</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($blocked)): ?>
                    <tr><td colspan="3"><?php $__bkTitle = $title ?? null; $icon = 'block'; $title = 'هیچ رکوردی یافت نشد'; $text = 'در حال حاضر کاربر مسدودی برای نمایش وجود ندارد.'; include view_path('partials.empty-state'); $title = $__bkTitle; ?></td></tr>
                <?php else: ?>
                    <?php
                    // 🛡️ FIX-M27P-04 (N23 — بستن پنل مدرسیون پیام، راند ۴۷):
                    // ستون‌های id/reason/created_at قبلاً خوانده می‌شدند ولی نه در
                    // کوئری getBlockedUsers انتخاب می‌شوند و نه در جدول user_blocks
                    // (PK ترکیبی blocker_id+blocked_id) وجود دارند؛ جدول اکنون فقط
                    // ستون‌هایی را نشان می‌دهد که واقعاً هست. ایمیل‌ها از لایهٔ
                    // سرویس redact شده‌اند (MEDIUM-08 + FIX-M27P-04).
                    $rowNum = ((int)($page ?? 1) - 1) * (int)($per_page ?? 20) + 1;
                    ?>
                    <?php foreach ($blocked as $item): ?>
                        <tr>
                            <td><span class="bx-td-num"><?php echo (int)$rowNum++; ?></span></td>
                            <td>
                                <div class="bx-user-info">
                                    <strong><?php echo e($item['blocker_name'] ?? ''); ?></strong>
                                    <small>#<?php echo (int)($item['blocker_id'] ?? 0); ?> · <?php echo e($item['blocker_email'] ?? ''); ?></small>
                                </div>
                            </td>
                            <td>
                                <div class="bx-user-info">
                                    <strong><?php echo e($item['blocked_name'] ?? ''); ?></strong>
                                    <small>#<?php echo (int)($item['blocked_id'] ?? 0); ?> · <?php echo e($item['blocked_email'] ?? ''); ?></small>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ((int)($total_pages ?? 1) > 1): $totalPages = (int)($total_pages ?? 1); include view_path('partials.pagination'); endif; ?>

<?php
$content = ob_get_clean();

include view_path('layouts.admin');
?>
