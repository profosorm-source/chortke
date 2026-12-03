<?php
$errors = $errors ?? [];
$old = $old ?? [];
$flashError = $flashError ?? null;
$flashSuccess = $flashSuccess ?? null;
$flashWarning = $flashWarning ?? null;

/* FIX-R36-W3 (F-A4-01): به‌جای «فیلتر regex روی HTML» (گپ دفاع-در-عمق: payload با
   HTML-entity مثل href="javascript&#58;…" و whitespace عجیب از آن رد می‌شد)، اکنون
   escape کامل انجام می‌شود و فقط «کل لنگر ثابتِ قوانین» (رشتهٔ دقیقِ سمت سرور در
   AuthController:399) با توکن جایگزین و پس از strip/escape بازسازی می‌شود؛ <br>
   جداکنندهٔ خطاها به newline نگه داشته می‌شود. هر مارک‌آپ دیگری (امروز یا در آینده)
   strip شده و به‌صورت متن امن می‌ماند. */
$registerErrorHtml = '';
if (!empty($flashError)) {
    $__regPlain = html_entity_decode(str_value($flashError), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $__regPlain = str_ireplace(['<br>', '<br/>', '<br />'], "\n", $__regPlain);
    // 16-W (گزینهٔ ۳): matcher انکرِ قوانین هم باید با قرارداد جدید کنترلر (url() مرکزی)
    // ساخته شود — نه href هاردکد "/terms" — تا preserve انکر در نصب زیرپوشه‌ای هم کار کند.
    $__regTermsAnchor = '<a href="' . e(url('/terms')) . '" target="_blank" class="link-primary">قوانین و مقررات</a>';
    $__regPlain = str_ireplace($__regTermsAnchor, '[[REGISTER-TERMS-LINK]]', $__regPlain);
    $__regPlain = trim(strip_tags($__regPlain));
    $registerErrorHtml = nl2br(e($__regPlain), false);
    $registerErrorHtml = str_replace(
        '[[REGISTER-TERMS-LINK]]',
        '<a href="' . e(url('/terms')) . '" target="_blank" class="link-primary" rel="noopener">قوانین و مقررات</a>',
        $registerErrorHtml
    );
}

$refVal = old('referral_code');
if ($refVal === null || $refVal === '') {
    $refVal = $referralCode ?? '';
}
ob_start();
?>

<div class="auth-card">
    <div class="auth-header">
        <?php $__authLogo = site_logo_full() ?? site_logo('main'); // 🛡️ X175: بنر شفاف مشتق ?>
        <?php if ($__authLogo): ?>
            <a href="<?= url('/') ?>">
                <img src="<?= e($__authLogo) ?>" alt="<?= e(setting('site_name','چرتکه')) ?>" class="auth-logo">
            </a>
        <?php else: ?>
            <h3>🎯 <?= e(setting('site_name','چرتکه')) ?></h3>
        <?php endif; ?>
        <p>ایجاد حساب کاربری جدید</p>
    </div>
    
    <div class="auth-body">
        <?php if ($registerErrorHtml !== ''): ?>
  <div class="alert alert-danger d-flex align-items-center mb-3">
    <span class="material-icons me-2">error</span>
    <span><?= $registerErrorHtml /* FIX-R36-W3 (F-A4-01): escape کامل + بازسازی نشانه‌های مجاز در بالا */ ?></span>
  </div>
<?php endif; ?>
        <form method="POST" action="<?= url('/register') ?>">
            <?= csrf_field() ?>
            
            <div class="form-group">
                <label class="form-label" for="reg-full-name">نام و نام خانوادگی *</label>
                <input type="text" id="reg-full-name" name="full_name" class="form-control"
                       value="<?= e($old['full_name'] ?? '') ?>" required
                       minlength="3" maxlength="100" autocomplete="name"
                       title="نام و نام خانوادگی باید حداقل ۳ و حداکثر ۱۰۰ کاراکتر باشد">
            </div>
            
            <div class="form-group">
                <label class="form-label" for="reg-email">ایمیل *</label>
                <input type="email" id="reg-email" name="email" class="form-control"
                       value="<?= e($old['email'] ?? '') ?>" required
                       maxlength="190" autocomplete="email" inputmode="email"
                       title="یک ایمیل معتبر وارد کنید (مثال: name@example.com)">
            </div>
            
            <div class="form-group">
                <label class="form-label" for="reg-mobile">موبایل *</label>
                <input type="tel" id="reg-mobile" name="mobile" class="form-control"
                       value="<?= e($old['mobile'] ?? '') ?>" placeholder="09123456789" required
                       inputmode="tel" pattern="09[0-9]{9}" minlength="11" maxlength="11"
                       autocomplete="tel" dir="ltr"
                       title="شماره موبایل باید ۱۱ رقم و با 09 شروع شود (مثال: 09123456789)">
                <small class="text-muted d-block mt-1">شماره باید با 09 شروع شده و ۱۱ رقم باشد.</small>
            </div>
            
            <div class="form-group">
                <label class="form-label" for="reg-password">رمز عبور *</label>
                <div class="pwd-input-wrap">
                    <input type="password" id="reg-password" name="password" class="form-control" required
                           minlength="12" maxlength="128" autocomplete="new-password"
                           aria-describedby="reg-password-hint reg-pwd-meter-label"
                           data-input="__revalidate" data-action-args='["#reg-password-confirm"]'
                           title="رمز عبور باید حداقل ۱۲ کاراکتر باشد">
                    <button type="button" class="pwd-toggle" data-pwd-toggle="#reg-password"
                            aria-label="نمایش/مخفی‌کردن رمز عبور" title="نمایش رمز عبور">
                        <span class="material-icons" aria-hidden="true">visibility</span>
                    </button>
                </div>
                <?php /* FIX-R11-STYLE: سنجهٔ قدرت رمز عبور (۴ سطح) — فقط راهنمای بصری؛ اعتبارسنجی واقعی سمت سرور است */ ?>
                <div class="pwd-meter" id="reg-pwd-meter" aria-hidden="true">
                    <span class="pwd-meter__seg" data-seg="1"></span>
                    <span class="pwd-meter__seg" data-seg="2"></span>
                    <span class="pwd-meter__seg" data-seg="3"></span>
                    <span class="pwd-meter__seg" data-seg="4"></span>
                </div>
                <small id="reg-pwd-meter-label" class="pwd-meter__label d-block mt-1" role="status">قدرت رمز عبور</small>
                <small id="reg-password-hint" class="text-muted d-block mt-1">حداقل ۱۲ کاراکتر؛ ترکیبی از حروف و اعداد توصیه می‌شود.</small>
            </div>

            <div class="form-group">
                <label class="form-label" for="reg-password-confirm">تکرار رمز عبور *</label>
                <div class="pwd-input-wrap">
                    <input type="password" id="reg-password-confirm" name="password_confirmation" class="form-control" required
                           minlength="12" maxlength="128" autocomplete="new-password"
                           data-input="__confirm-match" data-action-args='["#reg-password","رمز عبور و تکرار آن یکسان نیستند"]'
                           title="تکرار رمز عبور باید با رمز عبور یکسان باشد">
                    <button type="button" class="pwd-toggle" data-pwd-toggle="#reg-password-confirm"
                            aria-label="نمایش/مخفی‌کردن تکرار رمز عبور" title="نمایش رمز عبور">
                        <span class="material-icons" aria-hidden="true">visibility</span>
                    </button>
                </div>
                <small class="pwd-match-msg d-block mt-1" id="reg-pwd-match-msg" role="status" aria-live="polite"></small>
            </div>
            <div class="mb-3">
  <label class="form-label" for="reg-referral">کد معرف (اختیاری)</label>
  <input
  type="text"
  id="reg-referral"
  name="referral_code"
  class="form-control"
  value="<?= e($refVal) ?>"
  placeholder="کد معرف (اختیاری)"
  maxlength="32"
  autocomplete="off"
/>
  <small class="text-muted">اگر با لینک دعوت وارد شده باشید این بخش به صورت خودکار پر می‌شود.</small>
</div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="terms" id="terms" required>
                <label class="form-check-label" for="terms">
                    <a href="<?= e(url('/terms')) ?>" rel="noopener noreferrer" target="_blank" class="link-primary">قوانین و مقررات</a> را می‌پذیرم
                </label>
            </div>
            
<?php if (!empty($captchaType)): ?>
            <div class="captcha-wrapper">
                <?= captcha_field($captchaType) ?>
                <?php if ($captchaType === 'recaptcha_v2'): ?>
                    
                <?php endif; ?>
            </div>
<?php endif; ?>
           
            <button type="submit" class="btn btn-primary mt-3">ثبت نام</button>
            
            <div class="divider"><span>یا</span></div>
            
            <a href="<?= url('login/google') ?>" class="btn btn-outline-secondary w-100 btn-google">
                <img src="data:image/svg+xml,%3Csvg%20xmlns%3D%22http://www.w3.org/2000/svg%22%20viewBox%3D%220%200%2048%2048%22%3E%3Cpath%20fill%3D%22%23FFC107%22%20d%3D%22M43.6%2020.5H42V20H24v8h11.3C33.7%2032.7%2029.2%2036%2024%2036c-6.6%200-12-5.4-12-12s5.4-12%2012-12c3.1%200%205.9%201.2%208%203.1l5.7-5.7C34.1%206.1%2029.3%204%2024%204%2013%204%204%2013%204%2024s9%2020%2020%2020%2020-9%2020-20c0-1.3-.1-2.4-.4-3.5z%22/%3E%3Cpath%20fill%3D%22%23FF3D00%22%20d%3D%22M6.3%2014.7l6.6%204.8C14.7%2015.1%2019%2012%2024%2012c3.1%200%205.9%201.2%208%203.1l5.7-5.7C34.1%206.1%2029.3%204%2024%204%2016.3%204%209.6%208.3%206.3%2014.7z%22/%3E%3Cpath%20fill%3D%22%234CAF50%22%20d%3D%22M24%2044c5.1%200%209.8-2%2013.3-5.2l-6.1-5.2C29.3%2035.1%2026.8%2036%2024%2036c-5.2%200-9.6-3.3-11.3-7.9l-6.5%205C9.5%2039.6%2016.2%2044%2024%2044z%22/%3E%3Cpath%20fill%3D%22%231976D2%22%20d%3D%22M43.6%2020.5H42V20H24v8h11.3c-.8%202.4-2.3%204.4-4.1%205.6l6.1%205.2C36.9%2039.1%2044%2034%2044%2024c0-1.3-.1-2.4-.4-3.5z%22/%3E%3C/svg%3E" alt="Google" class="google-icon">
                ثبت نام با گوگل
            </a>
        </form>
    </div>
    
    <div class="auth-footer">
        حساب کاربری دارید؟ <a href="<?= url('/login') ?>">وارد شوید</a>
    </div>
</div>

<div id="toast-container"></div>

<?php /* FIX-R11-STYLE: سنجهٔ قدرت رمز + نمایش/مخفی رمز + بازخورد تطابق تکرار — همهٔ محاسبات محلی است؛ هیچ داده‌ای ارسال نمی‌شود */ ?>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    'use strict';
    var pwd = document.getElementById('reg-password');
    var confirm_ = document.getElementById('reg-password-confirm');
    var meter = document.getElementById('reg-pwd-meter');
    var label = document.getElementById('reg-pwd-meter-label');
    var matchMsg = document.getElementById('reg-pwd-match-msg');
    if (!pwd || !meter) return;

    var LABELS = ['ضعیف', 'ضعیف', 'متوسط', 'خوب', 'عالی']; /* ایندکس ۰: رمز غیرخالی ولی بی‌امتیاز هم «ضعیف» است */
    var PLACEHOLDER = 'قدرت رمز عبور';
    var CLASSES = ['', 'is-weak', 'is-medium', 'is-good', 'is-strong'];

    function score(v) {
        if (!v) return 0;
        var s = 0;
        if (v.length >= 12) s++;
        if (v.length >= 16) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\d/.test(v) && /[^\w\s]/.test(v)) s++;
        // کل رمزِ یک‌کاراکتری تکراری → صفر؛ توالی طولانیِ ۵تایی (abcdef/12345/qwerty)
        // هرجای رمز یک سطح کم می‌کند (نه بیشتر — «Abcdef123456!x» باید متوسط+ بماند)
        if (/^(.)\1+$/.test(v)) return 0;
        if (/(abcde|bcdef|cdefg|defgh|efghi|fghij|ghijk|hijkl|ijklm|jklmn|klmno|lmnop|mnopq|nopqr|opqrs|pqrst|qrstu|rstuv|stuvw|tuvwx|uvwxy|vwxyz|01234|12345|23456|34567|45678|56789|67890|qwerty|qwerts|asdfgh|zxcvbn)/i.test(v)) {
            s = Math.max(0, s - 1);
        }
        return Math.min(4, s);
    }

    var lastKey = null;
    function update() {
        var v = pwd.value;
        var s = score(v);
        /* کلید ترکیبی: خالی‌بودن فیلد هم در برچسب نقش دارد — s یکسان با گذرِ
           «خالی → پر» (هر دو بی‌امتیاز) نباید ساکت بماند */
        var key = (v ? '' : 'e') + s;
        if (key === lastKey) return;
        lastKey = key;
        meter.className = 'pwd-meter' + (s ? ' ' + CLASSES[s] : '');
        for (var i = 1; i <= 4; i++) {
            meter.querySelector('[data-seg="' + i + '"]').classList.toggle('is-on', i <= s);
        }
        label.textContent = v ? (LABELS[s] || PLACEHOLDER) : PLACEHOLDER;
    }
    pwd.addEventListener('input', update);
    update();

    // بازخورد زندهٔ تطابق تکرار رمز
    if (confirm_ && matchMsg) {
        function checkMatch() {
            if (!confirm_.value) { matchMsg.textContent = ''; matchMsg.className = 'pwd-match-msg d-block mt-1'; return; }
            var ok = confirm_.value === pwd.value;
            matchMsg.textContent = ok ? '✓ تکرار رمز مطابقت دارد' : '✗ با رمز عبور یکسان نیست';
            matchMsg.className = 'pwd-match-msg d-block mt-1 ' + (ok ? 'is-ok' : 'is-bad');
        }
        confirm_.addEventListener('input', checkMatch);
        pwd.addEventListener('input', checkMatch);
    }

    // نمایش/مخفی‌کردن رمز (تک‌دکمه، آیکون متغیر)
    document.querySelectorAll('.pwd-toggle[data-pwd-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.querySelector(btn.getAttribute('data-pwd-toggle'));
            if (!input) return;
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.querySelector('.material-icons').textContent = show ? 'visibility_off' : 'visibility';
            btn.title = show ? 'مخفی‌کردن رمز عبور' : 'نمایش رمز عبور';
        });
    });
})();
</script>

<?php
$content = ob_get_clean();
require_once view_path('layouts.auth');
?>