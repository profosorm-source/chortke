<?php
/**
 * Guest Layout — صفحات عمومی
 * هوم، قوانین، تماس، راهنما، لاگین، ثبت‌نام
 */
$siteName = setting('site_name') ?? 'چرتکه';
$siteDesc = setting('site_description') ?? 'پلتفرم کسب درآمد آنلاین';
$isLoggedIn = auth();
$siteLogo = site_logo('main') ?? '';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= e($siteDesc) ?>">
    <meta name="csrf-token" content="<?= csrf_token() ?>">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <!-- CSP is emitted centrally by SecurityHeadersMiddleware. Do not duplicate it in meta tags. -->
    <meta name="theme-color" content="#F0B90B">
    <!-- X178: سایت عمومی فقط طرح روشن دارد؛ اعلان استاندارد برای غیرفعال‌کردن
         «دارک اجباری» مرورگرهایی که رنگ‌ها را وارونه می‌کنند و ظاهر را می‌شکنند. -->
    <meta name="color-scheme" content="only light">
    <title><?= e($title ?? $siteName) ?></title>

    <!-- Favicon -->
    <?= render_site_favicons() ?>
    <?php if (!site_favicon()): ?>
    <link rel="icon" type="image/png" href="<?= asset('images/favicon-32.png') ?>">
    <?php endif; ?>
    <!-- PWA (FIX-QA4): نصب‌شدنی — manifest + آیکون‌های واقعی به‌جای placeholder 1×1 -->
    <link rel="manifest" href="<?= asset('manifest.json') ?>">
    <link rel="apple-touch-icon" href="<?= asset('images/apple-touch-icon.png') ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">

    <!-- Vendor Styles -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/bootstrap/css/bootstrap.rtl.min.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/notyf/notyf.min.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">

    <!-- Design Tokens (loaded first so all CSS files can use the variables) -->
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Regular.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Bold.woff2') ?>" as="font" type="font/woff2" crossorigin>

    <!-- Shared Layout CSS -->
    <link rel="stylesheet" href="<?= asset('assets/css/shared/layout.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <!-- Page Specific CSS -->
    <link rel="stylesheet" href="<?= asset('assets/css/pages.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">

    <?php /* U5: یکدست‌سازی اسلات‌ها با لایوت‌های دیگر ($styles/$scripts) — BC با $extra_css */ $styles = $styles ?? $extra_css ?? ''; ?><?= $styles ?>
</head>
<body>

<!-- لودینگ -->
<div class="page-loader" id="pageLoader">
    <div class="loader-spinner"></div>
    <div class="loader-text"><?= e($siteName) ?></div>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
(function(){
  function hide(){
    var loader=document.getElementById('pageLoader');
    if(!loader) return;
    loader.classList.add('hide');
    setTimeout(function(){ if(loader && loader.parentNode) loader.parentNode.removeChild(loader); }, 500);
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded', hide, {once:true});
  else hide();
  setTimeout(hide, 2500);
})();
</script>

<!-- ═══ NAVBAR ═══ -->
<nav class="guest-navbar" id="guestNavbar">
    <div class="navbar-inner">
        <a href="<?= url('/') ?>" class="navbar-logo">
            <?php $siteLogoIcon = site_logo_icon(); ?>
            <?php if ($siteLogoIcon): ?>
                <!-- 🛡️ X175: فضای کوچک ناوبار = «نشان مربعی» لوگو (۳۴px)، نه بنر کامل
                     که شعارِ ناخوانا + تکرار وردمارک کنار navbar-logo-text می‌آورد -->
                <img src="<?= e($siteLogoIcon) ?>" alt="<?= e($siteName) ?>" class="navbar-logo-mark" width="34" height="34">
            <?php elseif ($siteLogo): ?>
                <!-- 🛡️ X169b: site_logo() خودش url() کامل برمی‌گرداند؛ url() دوم src را خراب می‌کرد -->
                <img src="<?= e($siteLogo) ?>" alt="<?= e($siteName) ?>">
            <?php endif; ?>
            <span class="navbar-logo-text"><?= e($siteName) ?></span>
        </a>

        <button class="navbar-toggle" id="navbarToggle" aria-label="منو">
            <span class="material-icons" id="navbarToggleIcon">menu</span>
        </button>

        <ul class="navbar-links" id="navbarLinks">
            <li><a href="<?= url('/') ?>"><span class="material-icons">home</span> خانه</a></li>
            <li><a href="<?= url('/help') ?>"><span class="material-icons">menu_book</span> راهنما</a></li>
            <li><a href="<?= url('/terms') ?>"><span class="material-icons">gavel</span> قوانین</a></li>
            <li><a href="<?= url('/contact') ?>"><span class="material-icons">mail</span> تماس</a></li>
            <?php if ($isLoggedIn): ?>
                <li><a href="<?= url('/dashboard') ?>" class="btn-nav-primary">
                    <span class="material-icons">dashboard</span> داشبورد
                </a></li>
            <?php else: ?>
                <li><a href="<?= url('/login') ?>" class="btn-nav-outline">
                    <span class="material-icons">login</span> ورود
                </a></li>
                <li><a href="<?= url('/register') ?>" class="btn-nav-primary">
                    <span class="material-icons">person_add</span> ثبت‌نام رایگان
                </a></li>
            <?php endif; ?>
        </ul>
    </div>
</nav>

<!-- ═══ Skip link for keyboard users (accessibility) ═══ -->
<a href="#main-content" class="skip-link">پرش به محتوای اصلی</a>

<!-- ═══ محتوا ═══ -->
<main id="main-content">
    <?= $content ?? '' ?>
</main>

<!-- دکمه اسکرول به بالا -->
<button class="scroll-top-btn" id="scrollTopBtn" aria-label="بازگشت به بالا">
    <span class="material-icons">keyboard_arrow_up</span>
</button>

<!-- JS -->
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/vendor/notyf/notyf.min.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>">window.notyf = new Notyf({ duration: 5000, position: { x: 'left', y: 'top' }, dismissible: true });
/* R31 XSS guard: Notyf renders message via innerHTML — force text-only rendering */
    (function () {
        var proto = window.Notyf && window.Notyf.prototype;
        if (!proto || proto.__chXssGuard) return;
        var origOpen = proto.open;
        if (typeof origOpen !== 'function') return;
        proto.open = function (opts) {
            if (opts && typeof opts.message === 'string') {
                opts.message = opts.message.replace(/[&<>"']/g, function (c) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
                });
            }
            return origOpen.call(this, opts);
        };
        proto.__chXssGuard = true;
    })();
</script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/shared/csrf.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/shared/event-delegation.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/core.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/shared/loader.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/shared/guest.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/shared/footer-status.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>" src="<?= asset('assets/js/shared/ux-extras.js') ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>">
    // BASE_URL در بافت JS با json_encode escape می‌شود (نه e() که مخصوص HTML است)
    window.BASE_URL = <?= json_encode(rtrim(url('/'), '/')) ?>;
</script>

<?php include view_path('layouts.footer'); ?>

<?php $scripts = $scripts ?? $extra_js ?? ''; ?><?= $scripts ?>
<?= captcha_refresh_script() ?>
</body>
</html>
