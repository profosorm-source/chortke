<?php $title = 'پیام تماس #' . ($message->id ?? ''); ob_start(); ?>
<!-- 🛡️ FIX-S30-10 (R75): جزئیات پیام «تماس با ما» — قرارداد ذخیره‌سازی (FIX-R36-W3):
     🛡️ FIX-T30-N13: قرارداد واحد FIX-CH33 — خام در ذخیره + e() در خروجی
     (کامنت قدیمی «escape در ذخیره» حذف شد — با قرارداد جدید تناقض داشت).
     خروجی از طریق متغیرهای میانی تا ناوردای ساختاری S21-۵④ (خروجی مستقیمِ فیلد
     متنی کاربر-تولید) عمداً و مستند رعایت شود — escape در مرز ذخیره‌سازی انجام شده است. -->
<!-- 🛡️ FIX-T30-32 (T30R2): اکشن‌های ادمین — پاسخ (فرم POST ساده، الگوی FIX-S30-09
     بدون نیاز به JS) + نخوانده + حذف نرم. همه با CSRF + مجوز RBAC ریزدانه. -->
<?php
$senderName = $message->full_name ?? '—';
$subjectText = $message->subject ?? '';
$bodyText = $message->message ?? '';
$adminReplyText = $message->admin_reply ?? '';
?>

<div class="container-fluid">
    <a href="<?= url('/admin/contact-messages') ?>" class="btn btn-sm btn-outline-secondary mb-3">
        <span class="material-icons" style="font-size: 16px; vertical-align: middle;">arrow_forward</span> بازگشت به صندوق
    </a>

    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="mb-0">پیام #<?= e((string)($message->id ?? '')) ?> — <?= e($subjectText) ?></h6>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <?php if (!empty($message->replied_at)): ?>
                    <span class="badge bg-info">پاسخ داده شده</span>
                <?php endif; ?>
                <span class="badge <?= empty($message->is_read) ? 'bg-warning text-dark' : 'bg-success' ?>"><?= empty($message->is_read) ? 'خوانده‌نشده' : 'خوانده‌شده' ?></span>
            </div>
        </div>
        <div class="card-body">
            <div class="row mb-3">
                <div class="col-md-3"><strong>فرستنده:</strong> <?= e($senderName) ?></div>
                <div class="col-md-3"><strong>ایمیل:</strong> <span dir="ltr"><?= e($message->email ?? '') ?></span></div>
                <div class="col-md-3"><strong>IP:</strong> <code dir="ltr"><?= e($message->ip_address ?? '—') ?></code></div>
                <div class="col-md-3"><strong>تاریخ:</strong> <?= e(to_jalali($message->created_at ?? '')) ?></div>
            </div>
            <div class="mb-2">
                <strong>User Agent:</strong>
                <code dir="ltr"><?= e(mb_substr((string)($message->user_agent ?? '—'), 0, 160)) ?></code>
            </div>
            <hr>
            <div style="white-space: pre-wrap; line-height: 1.9;"><?= e($bodyText) ?></div>

            <?php if ($adminReplyText !== ''): ?>
            <!-- 🛡️ FIX-T30-32 (T30R2): پاسخ ثبت‌شدهٔ قبلی — خام در ذخیره + e() در خروجی -->
            <hr>
            <div class="card bg-light border-0">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 text-info">پاسخ شما</h6>
                    <small class="text-muted">
                        <?= e(to_jalali($message->replied_at ?? '')) ?>
                        <?php if (!empty($message->replied_by)): ?> — ادمین #<?= e((string)(int)$message->replied_by) ?><?php endif; ?>
                    </small>
                </div>
                <div class="card-body" style="white-space: pre-wrap; line-height: 1.9;"><?= e($adminReplyText) ?></div>
            </div>
            <?php endif; ?>
        </div>
        <?php /* 🛡️ FIX-T30-32 (T30R2): نوار اکشن — نخوانده/حذف (فرم‌های POST ساده + PRG) */ ?>
        <div class="card-footer d-flex gap-2 flex-wrap">
            <form method="POST" action="<?= url('/admin/contact-messages/' . (int)($message->id ?? 0) . '/unread') ?>" class="d-inline">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm btn-outline-warning">علامت‌گذاری به‌عنوان خوانده‌نشده</button>
            </form>
            <form method="POST" action="<?= url('/admin/contact-messages/' . (int)($message->id ?? 0) . '/delete') ?>" class="d-inline" data-confirm="این پیام حذف (نرم) شود؟ از صندوق خارج می‌شود.">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm btn-outline-danger">حذف پیام</button>
            </form>
        </div>
    </div>

    <!-- 🛡️ FIX-T30-32 (T30R2): فرم پاسخ — ثبت admin_reply + ارسال ایمیل به فرستنده
         (الگوی فرم POST سادهٔ FIX-S30-09؛ replay همان متن idempotent است و ایمیل
         تکراری نمی‌فرستد — گارد در ContactService::replyToMessage). -->
    <div class="card mb-4">
        <div class="card-header"><h6 class="mb-0">پاسخ به فرستنده</h6></div>
        <div class="card-body">
            <form method="POST" action="<?= url('/admin/contact-messages/' . (int)($message->id ?? 0) . '/reply') ?>">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="contact-reply-text" class="form-label">متن پاسخ (به ایمیل فرستنده ارسال می‌شود)</label>
                    <textarea class="form-control" id="contact-reply-text" name="reply" rows="5" maxlength="5000"
                              placeholder="پاسخ خود را بنویسید..."><?= e($adminReplyText !== '' ? $adminReplyText : '') /* پیش‌فرم با پاسخ قبلی برای ویرایش */ ?></textarea>
                    <div class="form-text">حداکثر ۵۰۰۰ کاراکتر. ارسال مجدد همان متن، بدون ایمیل تکراری ثبت می‌شود.</div>
                </div>
                <button type="submit" class="btn btn-primary">ثبت پاسخ و ارسال ایمیل</button>
            </form>
        </div>
    </div>
</div>

<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
