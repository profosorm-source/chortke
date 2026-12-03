<?php
/**
 * آمار پیام‌های سیستمی
 */
$title = 'آمار نظارت پیام‌ها'; /* 🛡️ FIX-T30-41: عنوان معنادار به‌جای «مدیریت» عمومی */
ob_start();
?>

<div class="bx-page-header">
    <div class="bx-page-header__left">
        <div class="bx-page-header__icon bx-page-header__icon--blue"><i class="material-icons">bar_chart</i></div>
        <div>
            <h1 class="bx-page-header__title">آمار پیام‌ها</h1>
            <p class="bx-page-header__sub">شاخص‌های کلیدی پیام‌رسانی کاربران</p>
        </div>
    </div>
    <div class="bx-page-header__actions">
        <a href="<?= url('/admin/messages/reports') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">arrow_back</i>بازگشت به گزارش‌ها</a>
    </div>
</div>

<div class="bx-stats-row" style="grid-template-columns:repeat(3,1fr);">
    <div class="bx-stat bx-stat--gold">
        <div class="bx-stat__icon"><i class="material-icons">chat_bubble</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)$stats['total_messages'])); ?></span><span class="bx-stat__lbl">تمام پیام‌ها</span></div>
    </div>
    <div class="bx-stat bx-stat--orange">
        <div class="bx-stat__icon"><i class="material-icons">flag</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)$stats['total_reports'])); ?></span><span class="bx-stat__lbl">گزارش‌های پیام</span></div>
    </div>
    <div class="bx-stat bx-stat--red">
        <div class="bx-stat__icon"><i class="material-icons">pending_actions</i></div>
        <div class="bx-stat__body"><span class="bx-stat__num"><?php echo fa_number(number_format((int)$stats['pending_reports'])); ?></span><span class="bx-stat__lbl">گزارش‌های در انتظار</span></div>
    </div>
</div>

<div class="bx-info-card">
    <div class="bx-info-card__header"><i class="material-icons">block</i><h6>مسدودهای فعلی</h6></div>
    <div class="bx-info-card__body" style="padding:0;">
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">تعداد کاربران مسدود شده تاکنون</span><span class="bx-td-amount"><?php echo fa_number(number_format((int)$stats['total_blocks'])); ?></span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">پیام‌های امروز</span><span class="bx-td-amount"><?php echo fa_number(number_format((int)$stats['today_messages'])); ?></span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">گزارش‌های امروز</span><span class="bx-td-amount"><?php echo fa_number(number_format((int)$stats['today_reports'])); ?></span></div>
    </div>
</div>

<div class="bx-info-card">
    <div class="bx-info-card__header"><i class="material-icons">leaderboard</i><h6>برترین گزارش‌دهندگان</h6></div>
    <div class="bx-info-card__body" style="padding:0;">
        <?php if (empty($top_reporters)): ?>
            <p style="padding:18px;">هیچ گزارشی ثبت نشده است.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($top_reporters as $reporter): ?>
                    <!-- FIX-X30: ردیف‌ها آرایه‌اند (PDO::FETCH_ASSOC) با کلید full_name/count؛
                         دسترسی ترکیبی $reporter['name'] + $reporter->count هر دو غلط بود →
                         «برترین گزارش‌دهندگان» همیشه نام خالی و شمارش رد می‌داد. -->
                    <li class="bx-info-row bx-info-row--padded">
                        <span><?php echo e($reporter['full_name'] ?? '—'); ?></span>
                        <span class="bx-td-amount"><?php echo (int)($reporter['count'] ?? 0); ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();

include view_path('layouts.admin');
?>
