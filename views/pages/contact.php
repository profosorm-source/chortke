<?php
$title = 'تماس با ما';
ob_start();
?>
<?php $extra_css = '<link rel="stylesheet" href="' . asset('assets/css/views/static-pages.css') . '">'; ?>

<div class="acc-wrap">
    <section class="acc-hero">
        <div class="acc-hero__main">
            <div class="acc-hero__icon"><i class="material-icons">contact_support</i></div>
            <div>
                <div class="acc-hero__eyebrow">Chortke Platform</div>
                <h1 class="acc-hero__title">تماس با ما</h1>
                <p class="acc-hero__sub">هر سوالی داری، تیم پشتیبانی چرتکه در خدمت شماست — پاسخ‌گویی در ساعات کاری</p><?php /* 🛡️ FIX-T30-41: «۲۴ ساعته» با «شنبه تا چهارشنبه ۹ تا ۱۸» پایین صفحه تناقض داشت */ ?>
            </div>
        </div>
        <div class="acc-hero__side">
            <a href="<?= url('/login') ?>" class="acc-btn acc-btn-primary"><i class="material-icons">login</i> ورود به پلتفرم</a>
        </div>
    </section>

    <div class="container">
        <div class="acc-grid-contact">
            
            <!-- پنل کناری اطلاعات تماس -->
            <aside class="acc-side-card">
                <h4>راه‌های ارتباطی</h4>
                <div class="acc-contact-item">
                    <div class="acc-contact-icon"><span class="material-icons">email</span></div>
                    <div>
                        <div class="acc-contact-label">ایمیل پشتیبانی</div>
                        <a href="mailto:<?= e(setting('contact_email', 'support@chortke.ir')) ?>" class="acc-contact-value"><?= e(setting('contact_email', 'support@chortke.ir')) ?></a>
                    </div>
                </div>
                <div class="acc-contact-item">
                    <div class="acc-contact-icon"><span class="material-icons">phone</span></div>
                    <div>
                        <div class="acc-contact-label">تلفن ارتباطی</div>
                        <?php /* 28-d: tel: فقط وقتی شماره واقعی در تنظیمات هست لینک می‌شود؛
                               در نبودش متن ساده با همان placeholder قبلی (لینک tel: خالی تولید نمی‌شود) */ ?>
                        <?php $__contactPhone = trim((string)setting('contact_phone', '')); ?>
                        <?php if ($__contactPhone !== ''): ?>
                        <a href="tel:<?= e($__contactPhone) ?>" class="acc-contact-value" dir="ltr"><?= e($__contactPhone) ?></a>
                        <?php else: ?>
                        <span class="acc-contact-value" dir="ltr">021-XXXXXXXX</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="acc-contact-item">
                    <div class="acc-contact-icon"><span class="material-icons">send</span></div>
                    <div>
                        <div class="acc-contact-label">آیدی تلگرام</div>
                        <?php /* FIX-R36-W3 (F-A8-04): href و برچسب اکنون از یک مقدار مشترک با default هم‌خوان
                               می‌سازند (قبلاً href بدون default → t.me خالی، برچسب با default → ناسازگاری)؛
                               handle فقط با الگوی مجاز تلگرام لینک می‌شود و در غیر این صورت متن ساده می‌ماند
                               (الگوی 28-d بلوک tel: در بالا). */ ?>
                        <?php $__tgHandle = ltrim(trim((string)setting('telegram_support', 'chortke_support')), '@'); ?>
                        <?php if (preg_match('/^[A-Za-z0-9_]{4,32}$/', $__tgHandle) === 1): ?>
                        <a href="https://t.me/<?= e($__tgHandle) ?>" class="acc-contact-value" dir="ltr" rel="noopener noreferrer" target="_blank">@<?= e($__tgHandle) ?></a>
                        <?php else: ?>
                        <span class="acc-contact-value" dir="ltr"><?= e($__tgHandle !== '' ? '@' . $__tgHandle : '—') ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="acc-contact-item" style="margin-bottom:0;">
                    <div class="acc-contact-icon"><span class="material-icons">schedule</span></div>
                    <div>
                        <div class="acc-contact-label">ساعت پاسخگویی</div>
                        <div class="acc-contact-value" style="font-size: 1rem;">شنبه تا چهارشنبه ۹ تا ۱۸</div>
                    </div>
                </div>
            </aside>

            <!-- فرم اصلی تماس -->
            <main class="acc-card acc-form-card">
                <h4>ارسال پیام مستقیم</h4>
                <form method="POST" action="<?= url('/contact/send') ?>" data-ajax="true" data-reset="true" data-success="پیام شما با موفقیت ارسال شد. به زودی پاسخ خواهیم داد.">
                    <?= csrf_field() ?>
                    <div class="acc-grid-2">
                        <div class="acc-form-group">
                            <label for="contact-name">نام و نام خانوادگی <span class="text-danger" aria-hidden="true">*</span></label>
                            <input type="text" id="contact-name" name="name" class="acc-input" required
                                   placeholder="علی احمدی" minlength="3" maxlength="100" autocomplete="name"
                                   title="نام باید حداقل ۳ و حداکثر ۱۰۰ کاراکتر باشد">
                        </div>
                        <div class="acc-form-group">
                            <label for="contact-email">ایمیل <span class="text-danger" aria-hidden="true">*</span></label>
                            <input type="email" id="contact-email" name="email" class="acc-input" required
                                   placeholder="example@email.com" maxlength="190" autocomplete="email" inputmode="email"
                                   title="یک ایمیل معتبر وارد کنید">
                        </div>
                    </div>
                    <div class="acc-form-group">
                        <label for="contact-subject">موضوع <span class="text-danger" aria-hidden="true">*</span></label>
                        <select id="contact-subject" name="subject" class="acc-input" required>
                            <option value="">انتخاب کنید...</option>
                            <option value="support">پشتیبانی فنی</option>
                            <option value="financial">مسائل مالی</option>
                            <option value="account">مشکل حساب کاربری</option>
                            <option value="suggestions">پیشنهادات و انتقادات</option>
                            <option value="complaint">شکایت</option>
                            <option value="cooperation">درخواست همکاری</option>
                            <option value="other">سایر موارد</option>
                        </select>
                    </div>
                    <div class="acc-form-group">
                        <label for="contact-message">پیام <span class="text-danger" aria-hidden="true">*</span></label>
                        <textarea id="contact-message" name="message" class="acc-input" rows="6" required
                                  placeholder="پیام خود را با جزئیات بنویسید..." minlength="10" maxlength="5000"
                                  title="پیام باید حداقل ۱۰ کاراکتر باشد"></textarea>
                    </div>
                    <!-- 🛡️ SPAM BOT HONEYPOT TRAP -->
                    <div style="display:none; position:absolute; left:-9999px;" aria-hidden="true">
                        <?php /* 🛡️ FIX-S30-28 (R78): نام‌های غیر-autofill — قبلاً
                               user_name/address/confirm_email را مرورگر برای کاربر واقعی
                               پر می‌کرد و پیام بی‌صدا دور ریخته می‌شد. */ ?>
                        <input type="text" name="contact_pref_x" tabindex="-1" autocomplete="off" aria-hidden="true">
                        <input type="email" name="delivery_note_x" tabindex="-1" autocomplete="off" aria-hidden="true">
                        <input type="text" name="fax_extension_x" tabindex="-1" autocomplete="off" aria-hidden="true">
                        <input type="text" name="referrer_code_x" tabindex="-1" autocomplete="off" aria-hidden="true">
                    </div>
                    <?php if (function_exists('captcha_field')): ?><div class="acc-form-group"><?= captcha_field() ?></div><?php endif; ?>
                    <button type="submit" class="acc-btn acc-btn-primary" style="width: 100%; justify-content: center; font-size: 1.1rem; padding: 16px;">
                        <span class="material-icons">send</span> ارسال پیام
                    </button>
                </form>
            </main>

        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.guest');
?>
