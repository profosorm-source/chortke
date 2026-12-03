<?php
/**
 * جزئیات گزارش پیام
 */
$title = 'جزئیات گزارش پیام'; /* 🛡️ FIX-T30-41: عنوان معنادار به‌جای «مدیریت» عمومی */
ob_start();
?>

<div class="bx-page-header">
    <div class="bx-page-header__left">
        <div class="bx-page-header__icon bx-page-header__icon--orange"><i class="material-icons">gavel</i></div>
        <div>
            <h1 class="bx-page-header__title">جزئیات گزارش پیام</h1>
            <p class="bx-page-header__sub">بررسی و مدیریت گزارش پیام توسط تیم پشتیبانی</p>
        </div>
    </div>
    <div class="bx-page-header__actions">
        <a href="<?= url('/admin/messages/reports') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">arrow_back</i>بازگشت به گزارش‌ها</a>
    </div>
</div>

<div class="bx-info-card">
    <div class="bx-info-card__header"><i class="material-icons">chat</i><h6>متن پیام</h6></div>
    <div class="bx-info-card__body">
        <p><?php echo nl2br(e($report['message'])); /* 🛡️ FIX-T30R2: قرارداد FIX-CH33 — خام در ذخیره + e() در خروجی (dm.message مستقیم چاپ می‌شود) */ ?></p>

        <div class="bx-divider"></div>

        <!-- 🛡️ FIX-M27P-02 (N22): کلیدهای صریح مدل جدید + گارد ?? — قبلاً
             reporter_name/reporter_email در نتیجهٔ کوئری نبودند (PHP Warning +
             سلول خالی) و created_atِ برخوردِ ستونی mr/dm تاریخِ «پیام» را به‌جای
             تاریخ «گزارش» نشان می‌داد؛ اکنون دو زمان جدا و با برچسب درست است. -->
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">شناسهٔ گزارش</span><span class="bx-td-num">#<?php echo (int)($report['report_id'] ?? 0); ?></span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">گزارش‌دهنده</span><span><?php echo e($report['reporter_name'] ?? ''); ?> (<?php echo e($report['reporter_email'] ?? ''); ?>)</span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">وضعیت گزارش</span><span><?php echo e($report['status'] ?? ''); ?></span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">دلیل</span><span><?php echo e($report['reason'] ?? ''); ?></span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">زمان ارسال پیام</span><span class="bx-td-date"><?php echo format_time($report['message_created_at'] ?? ''); ?></span></div>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">زمان ثبت گزارش</span><span class="bx-td-date"><?php echo format_time($report['reported_at'] ?? ''); ?></span></div>
        <?php /* 🛡️ FIX-T30-21: وضعیت «بن در انتظار تأیید دوم» قابل مشاهده است —
           قبلاً ban_proposed_by اصلاً select نمی‌شد و ادمین دوم نمی‌دانست تأیید
           منتظر اوست. */ if (!empty($report['ban_proposed_by'])): ?>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">بن پیشنهادشده</span><span>در انتظار تأیید مدیر دوم (پیشنهاددهنده: #<?php echo (int)$report['ban_proposed_by']; ?>)</span></div>
        <?php endif; ?>

        <?php if (($report['status'] ?? '') === 'pending'): ?>
        <?php /* 🛡️ FIX-T30-21: فرم‌های اقدام فقط برای گزارش pending — قبلاً برای
           گزارش‌های تعیین‌تکلیف‌شده هم رندر می‌شدند (ارسالشان 422/500 می‌خورد). */ ?>
        <div class="bx-form-actions">
            <form method="post" action="<?= url('/admin/messages/reports/approve') ?>">
                <?php echo csrf_field(); ?>
                <!-- 🛡️ FIX-M27P-02 (T27-17): شناسهٔ «گزارش» ارسال می‌شود نه شناسهٔ پیام
                     (قبلاً mr.*,dm.* ستون id را بازنویسی می‌کرد و اقدام روی گزارش
                     اشتباه اعمال می‌شد). -->
                <input type="hidden" name="report_id" value="<?php echo (int)($report['report_id'] ?? 0); ?>">
                <button name="action" value="warn" class="bx-btn bx-btn--warn">هشدار</button>
                <button name="action" value="delete" class="bx-btn bx-btn--danger" data-confirm="حذف پیام گزارش‌شده غیرقابل بازگشت است. مطمئن هستید؟">حذف پیام</button>
                <button name="action" value="ban" class="bx-btn bx-btn--secondary" data-confirm="بن کردن کاربر اقدامی جدی است. مطمئن هستید؟">بلاک کاربر</button>
            </form>
            <form method="post" action="<?= url('/admin/messages/reports/dismiss') ?>"<?php /* 🛡️ FIX-T30-21 (بج باقی‌مانده از یافته): رد گزارش هم confirm بگیرد */ ?> data-confirm="رد این گزارش اقدام نهایی است. مطمئن هستید؟">
                <?php echo csrf_field(); ?>
                <!-- 🛡️ FIX-M27P-02 (T27-17): شناسهٔ «گزارش» ارسال می‌شود نه شناسهٔ پیام
                     (قبلاً mr.*,dm.* ستون id را بازنویسی می‌کرد و اقدام روی گزارش
                     اشتباه اعمال می‌شد). -->
                <input type="hidden" name="report_id" value="<?php echo (int)($report['report_id'] ?? 0); ?>">
                <button class="bx-btn bx-btn--secondary">رد گزارش</button>
            </form>
        </div>
        <?php else: ?>
        <div class="bx-info-row bx-info-row--padded"><span class="bx-info-row__label">اقدام</span><span class="badge badge-secondary">این گزارش تعیین تکلیف شده است</span></div>
        <?php endif; ?>
    </div>
</div>

<div class="bx-info-card">
    <div class="bx-info-card__header"><i class="material-icons">history</i><h6>پیام‌های اخیر کاربر</h6></div>
    <div class="bx-info-card__body">
        <?php if (empty($user_messages)): ?>
            <p>هیچ پیام اخیر یافت نشد.</p>
        <?php else: ?>
            <div class="bx-chat-thread">
                <?php foreach ($user_messages as $message): ?>
                    <div class="bx-chat-msg bx-chat-msg--user<?= !empty($message['deleted_at']) ? ' bx-chat-msg--deleted' : '' ?>">
                        <div class="bx-chat-msg__bubble">
                            <?php /* 🛡️ FIX-T30-13: پیام حذف‌شده صریحاً علامت می‌خورد —
                               متن جانشین به‌جای محتوای اصلی (مخفی نماند/گمراه نکند). */ ?>
                            <?php if (!empty($message['deleted_at'])): ?>
                                <span class="badge badge-secondary">پیام حذف‌شده</span> <s><?php echo e(mb_substr((string)$message['message'], 0, 120, 'UTF-8')); ?></s>
                            <?php else: ?>
                                <?php echo e(mb_substr((string)$message['message'], 0, 120, 'UTF-8')); /* 🛡️ FIX-T30R2: قرارداد FIX-CH33 — html_entity_decode حذف شد (متن خام) */ ?>
                            <?php endif; ?>
                            <?php if (!empty($message['is_encrypted'])): ?><span class="badge badge-info">رمزشده</span><?php endif; ?>
                        </div>
                        <div class="bx-chat-msg__meta"><span class="bx-td-date">به کاربر #<?php echo $message['recipient_id']; ?> در <?php echo format_time($message['created_at']); ?></span></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();

include view_path('layouts.admin');
?>
