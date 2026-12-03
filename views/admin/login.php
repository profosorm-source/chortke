<?php
/* FIX-M-VIEW-FLASH: getFlash اینجا flash را دوباره مصرف می‌کرد (view() از قبل extract کرده)
   → پیام خطا و بازپرکردن فرم ورود ادمین هرگز ظاهر نمی‌شد. اکنون از متغیرهای extract‌شده استفاده می‌شود. */
$errors = $errors ?? [];
$old    = $old    ?? [];
$cspNonce = $cspNonce ?? csp_nonce();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= csrf_token() ?>">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>ورود مدیریت | <?= e(setting('site_name', 'چرتکه')) ?></title>

    <!-- Favicon -->
    <?= render_site_favicons() ?>
    <?php if (!site_favicon()): ?>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><text y='24' font-size='24'>چ</text></svg>">
    <?php endif; ?>

    <!-- Vendor Styles -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/bootstrap/css/bootstrap.rtl.min.css') ?>?v=5.1.3">
    <link rel="stylesheet" href="<?= asset('assets/vendor/notyf/notyf.min.css') ?>?v=3.10.0">

    <!-- Design Tokens (loaded first so all CSS files can use the variables) -->
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">

    <!-- Shared & Login Styles -->
    <link rel="stylesheet" href="<?= asset('assets/css/shared/layout.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/admin.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/views/adminlogin.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
</head>
<body class="admin-login-page">
<!-- Skip link for keyboard users (accessibility) -->
<a href="#main-content" class="skip-link">پرش به محتوای اصلی</a>
<div class="login-page" id="main-content">
    <div class="login-container">
        <div class="login-brand">
            <?php $adminLogo = site_logo_full() ?? site_logo('main'); // 🛡️ X175: بنر شفاف مشتق، نه خامِ سفید روی زمینهٔ تیره ?>
            <?php if ($adminLogo): ?>
                <img src="<?= e($adminLogo) ?>" alt="<?= e(setting('site_name','چرتکه')) ?>">
            <?php else: ?>
                <div class="login-brand-icon">چ</div>
            <?php endif; ?>
            <h1><?= e(setting('site_name', 'چرتکه')) ?></h1>
            <p>پنل مدیریت سیستم</p>
        </div>
        <div class="login-card">
            <h2 class="login-card-title">ورود به پنل مدیریت</h2>
            <p class="login-card-sub">لطفاً اطلاعات حساب مدیریت خود را وارد کنید</p>
            <?php if (!empty($errors) && isset($errors['general'])): ?>
            <div class="alert-error">
                <span class="material-icons">error_outline</span>
                <span><?= e($errors['general']) ?></span>
            </div>
            <?php endif; ?>
            <form method="POST" action="<?= url('/admin/login') ?>">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label class="form-label">ایمیل یا نام کاربری</label>
                    <div class="input-wrap">
                        <span class="material-icons input-icon">person_outline</span>
                        <input type="text" name="email" class="form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>" placeholder="admin@example.com" value="<?= e($old['email'] ?? '') ?>" autocomplete="username" autofocus>
                    </div>
                    <?php if (isset($errors['email'])): ?>
                    <div class="form-error"><span class="material-icons">error</span><?= e($errors['email']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label">رمز عبور</label>
                    <div class="input-wrap">
                        <span class="material-icons input-icon">lock_outline</span>
                        <input type="password" name="password" id="passwordInput" class="form-control <?= isset($errors['password']) ? 'is-invalid' : '' ?>" placeholder="••••••••" autocomplete="current-password">
                        <button type="button" class="pass-toggle material-icons" id="passToggle" data-click="togglePass">visibility_off</button>
                    </div>
                    <?php if (isset($errors['password'])): ?>
                    <div class="form-error"><span class="material-icons">error</span><?= e($errors['password']) ?></div>
                    <?php endif; ?>
                </div>
                <button type="submit" class="btn-submit">
                    <span class="material-icons">login</span>
                    ورود به پنل مدیریت
                </button>
                <div class="security-notice">
                    <span class="material-icons">shield</span>
                    <span>اتصال امن · تمام فعالیت‌ها ثبت می‌شود</span>
                </div>
            </form>
        </div>
        <div class="login-footer">
            <a href="<?= url('/dashboard') ?>">← بازگشت به سایت</a>
            &nbsp;·&nbsp;
            <?= date('Y') ?> © <?= e(setting('site_name', 'چرتکه')) ?>
        </div>
    </div>
</div>

<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>?v=5.1.3"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/vendor/notyf/notyf.min.js') ?>?v=3.10.0"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/csrf.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/event-delegation.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/theme.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/core.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/app.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>">
// Toggle password visibility (was inline onclick handler before)
document.addEventListener('DOMContentLoaded', function() {
    var passToggle = document.getElementById('passToggle');
    var passwordInput = document.getElementById('passwordInput');
    if (passToggle && passwordInput) {
        passToggle.addEventListener('click', function() {
            var isPassword = passwordInput.type === 'password';
            passwordInput.type = isPassword ? 'text' : 'password';
            passToggle.textContent = isPassword ? 'visibility' : 'visibility_off';
        });
    }
});
</script>
</body>
</html>

