<?php
$title = 'تنظیم مجدد رمز عبور';
ob_start();
?>
<div class="auth-card">
    <div class="auth-header">
        <h3>🎯 <?= e(setting('site_name', 'چرتکه')) ?></h3>
        <p>تنظیم مجدد رمز عبور</p>
    </div>

    <div class="auth-body">
        <?php /* FIX-M-VIEW-FLASH: پیام‌ها از قبل توسط view() extract شده‌اند ($flashError/$flashSuccess) — getFlash اینجا همیشه null می‌داد */ ?>
        <?php if (!empty($flashError)): ?>
            <div class="alert alert-danger"><?= e($flashError) ?></div>
        <?php endif; ?>
        <?php if (!empty($flashSuccess)): ?>
            <div class="alert alert-success"><?= e($flashSuccess) ?></div>
        <?php endif; ?>

        <div class="alert alert-info small">
            <span class="material-icons align-middle icon-sm">info</span>
            رمز عبور جدید باید حداقل ۸ کاراکتر باشد.
        </div>

        <form method="POST" action="<?= url('/reset-password') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token ?? '') ?>">

            <div class="form-group mb-3">
                <label class="form-label" for="password">
                    <span class="material-icons align-middle icon-sm">lock</span>
                    رمز عبور جدید
                </label>
                <?php /* FIX-R12-2: تگ دکمهٔ toggle ناقص بود (">" بسته نمی‌شد → آیکون حذف و DOM خراب)؛ + ارتقا به الگوی سنجهٔ ۴سگمنتی دور ۱۱ */ ?>
                <div class="pwd-input-wrap">
                    <input type="password" id="password" name="password"
                           class="form-control"
                           placeholder="حداقل ۸ کاراکتر"
                           required autofocus autocomplete="new-password">
                    <button type="button" class="pwd-toggle" data-pwd-toggle="#password"
                            aria-label="نمایش/مخفی‌کردن رمز عبور" title="نمایش رمز عبور">
                        <span class="material-icons" aria-hidden="true">visibility</span>
                    </button>
                </div>
                <?php /* FIX-R12-2: سنجهٔ قدرت رمز (۴ سطح) — هم‌الگوی register */ ?>
                <div class="pwd-meter" id="rp-pwd-meter" aria-hidden="true">
                    <span class="pwd-meter__seg" data-seg="1"></span>
                    <span class="pwd-meter__seg" data-seg="2"></span>
                    <span class="pwd-meter__seg" data-seg="3"></span>
                    <span class="pwd-meter__seg" data-seg="4"></span>
                </div>
                <small id="rp-pwd-meter-label" class="pwd-meter__label d-block mt-1" role="status">قدرت رمز عبور</small>
            </div>

            <div class="form-group mb-4">
                <label class="form-label" for="password_confirm">
                    <span class="material-icons align-middle icon-sm">lock_outline</span>
                    تکرار رمز عبور
                </label>
                <div class="pwd-input-wrap">
                    <input type="password" id="password_confirm" name="password_confirm"
                           class="form-control"
                           placeholder="رمز عبور را مجدداً وارد کنید"
                           required autocomplete="new-password">
                    <button type="button" class="pwd-toggle" data-pwd-toggle="#password_confirm"
                            aria-label="نمایش/مخفی‌کردن تکرار رمز عبور" title="نمایش رمز عبور">
                        <span class="material-icons" aria-hidden="true">visibility</span>
                    </button>
                </div>
                <small class="pwd-match-msg d-block mt-1" id="rp-pwd-match-msg" role="status" aria-live="polite"></small>
            </div>

            <button type="submit" class="btn btn-primary w-100">
                <span class="material-icons align-middle">check_circle</span>
                تنظیم رمز عبور
            </button>
        </form>
    </div>

    <div class="auth-footer">
        <a href="<?= url('/login') ?>">
            <span class="material-icons align-middle icon-xs">arrow_back</span>
            بازگشت به صفحه ورود
        </a>
    </div>
</div>
<?php
$content = ob_get_clean();
/* FIX-R12-2: منطق سنجه/تطابق/نمایش به inline nonce'd منتقل شد (authresetpassword.js
   قدیمی به تابع togglePass متصلِ حذف‌شده وابسته بود و سنجهٔ تک‌نوار قدیمی را تغذیه می‌کرد) */
$scripts = '<script nonce="' . e(csp_nonce()) . '">
(function () {
    "use strict";
    var pwd = document.getElementById("password");
    var confirm_ = document.getElementById("password_confirm");
    var meter = document.getElementById("rp-pwd-meter");
    var label = document.getElementById("rp-pwd-meter-label");
    var matchMsg = document.getElementById("rp-pwd-match-msg");
    if (!pwd || !meter) return;

    var LABELS = ["ضعیف", "ضعیف", "متوسط", "خوب", "عالی"];
    var PLACEHOLDER = "قدرت رمز عبور";
    var CLASSES = ["", "is-weak", "is-medium", "is-good", "is-strong"];

    function score(v) {
        if (!v) return 0;
        var s = 0;
        if (v.length >= 12) s++;
        if (v.length >= 16) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\\d/.test(v) && /[^\\w\\s]/.test(v)) s++;
        if (/^(.)\\1+$/.test(v)) return 0;
        if (/(abcde|bcdef|cdefg|defgh|efghi|fghij|ghijk|hijkl|ijklm|jklmn|klmno|lmnop|mnopq|nopqr|opqrs|pqrst|qrstu|rstuv|stuvw|tuvwx|uvwxy|vwxyz|01234|12345|23456|34567|45678|56789|67890|qwerty|asdfgh|zxcvbn)/i.test(v)) {
            s = Math.max(0, s - 1);
        }
        return Math.min(4, s);
    }

    var lastKey = null;
    function update() {
        var v = pwd.value;
        var s = score(v);
        var key = (v ? "" : "e") + s;
        if (key === lastKey) return;
        lastKey = key;
        meter.className = "pwd-meter" + (s ? " " + CLASSES[s] : "");
        for (var i = 1; i <= 4; i++) {
            meter.querySelector("[data-seg=\"" + i + "\"]").classList.toggle("is-on", i <= s);
        }
        label.textContent = v ? (LABELS[s] || PLACEHOLDER) : PLACEHOLDER;
    }
    pwd.addEventListener("input", update);
    update();

    if (confirm_ && matchMsg) {
        function checkMatch() {
            if (!confirm_.value) { matchMsg.textContent = ""; matchMsg.className = "pwd-match-msg d-block mt-1"; return; }
            var ok = confirm_.value === pwd.value;
            matchMsg.textContent = ok ? "✓ تکرار رمز مطابقت دارد" : "✗ با رمز عبور یکسان نیست";
            matchMsg.className = "pwd-match-msg d-block mt-1 " + (ok ? "is-ok" : "is-bad");
        }
        confirm_.addEventListener("input", checkMatch);
        pwd.addEventListener("input", checkMatch);
    }

    document.querySelectorAll(".pwd-toggle[data-pwd-toggle]").forEach(function (btn) {
        btn.addEventListener("click", function () {
            var input = document.querySelector(btn.getAttribute("data-pwd-toggle"));
            if (!input) return;
            var show = input.type === "password";
            input.type = show ? "text" : "password";
            btn.querySelector(".material-icons").textContent = show ? "visibility_off" : "visibility";
            btn.title = show ? "مخفی‌کردن رمز عبور" : "نمایش رمز عبور";
        });
    });
})();
</script>';
include view_path('layouts.auth');
?>
