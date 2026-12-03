<?php
// ═══════════════════════════════════════════════════════════════
// Admin Panel Layout - Main Layout for all Admin Pages
// ═══════════════════════════════════════════════════════════════
// - Sidebar و Navbar از partials/admin بارگذاری می‌شوند
// - متغیرهای مورد نیاز: $currentUser, $flashSuccess, $flashError, $systemAlert, $sidebarBadges

$currentUser   = $currentUser ?? null;
$flashSuccess  = $flashSuccess ?? null;
$flashError    = $flashError ?? null;
$systemAlert   = $systemAlert ?? null;

// مقدار پیش‌فرض امن برای badgeهای سایدبار
$sidebarBadges = $sidebarBadges ?? [
    'withdrawals_pending'     => 0,
    'kyc_pending'             => 0,
    'account_deletions'       => 0,
    'payment_logs_pending'    => 0,
    'tickets_open'            => 0,
    'bug_reports'             => 0,
    'sentry_unresolved'       => 0,
    'system_alerts_active'    => 0,
];

// اطلاعات کاربر
$fullName    = 'مدیر';
$firstLetter = 'م';
if ($currentUser && isset($currentUser->full_name) && !empty($currentUser->full_name)) {
    $fullName    = $currentUser->full_name;
    $firstLetter = mb_substr($fullName, 0, 1, 'UTF-8');
}

// 🛡️ FIX-S9-17 (گزارش بخش ۹): نگاشتِ کاملِ نقش‌ها — کلیدِ super_admin نبود
// و «مدیر کل» به admin برچسب خورده بود؛ در حالی که در فهرستِ نقش‌ها «مدیر کل»
// معادلِ super_admin است.
$roleNames = [
    'super_admin' => 'مدیر کل',
    'admin'       => 'مدیر',
    'support'     => 'پشتیبان',
    'user'        => 'کاربر',
];
$userRole = isset($currentUser->role) ? ($roleNames[$currentUser->role] ?? 'کاربر') : 'مدیر';

$flashData = [
    'success' => $flashSuccess ? (string)$flashSuccess : null,
    'error'   => $flashError ? (string)$flashError : null,
    'warning' => !empty($flashWarning) ? (string)$flashWarning : null, // FIX-R24: آینهٔ layouts/user — فلش هشدار واقعی
];
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= e($metaDescription ?? 'پنل مدیریت سیستم - حرفه‌ای و امن') ?>">
    <title><?= e($title ?? 'پنل مدیریت') ?> | <?= e(setting('site_name', 'چرتکه')) ?></title>

    <!-- Security & Meta -->
    <meta name="csrf-token" content="<?= csrf_token() ?>">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <!-- CSP is emitted centrally by SecurityHeadersMiddleware. Do not duplicate it in meta tags. -->

    <!-- Favicon -->
    <?= render_site_favicons() ?>
    <?php if (!site_favicon()): ?>
    <link rel="icon" type="image/png" href="<?= asset('images/favicon-32.png') ?>">
    <?php endif; ?>
    <!-- PWA (FIX-QA4): آیکون PNG واقعی به‌جای data-URI چ؛ manifest + theme-color برند -->
    <link rel="manifest" href="<?= asset('manifest.json') ?>">
    <?php /* FIX-S9-21: لینکِ apple-touch-icon حذف شد — فایل در public/images وجود نداشت و هر صفحه یک 404 اضافه می‌گرفت. */ ?>
    <meta name="theme-color" content="#F0B90B">

    <!-- Vendor Styles -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/bootstrap/css/bootstrap.rtl.min.css') ?>?v=5.1.3">
    <link rel="stylesheet" href="<?= asset('assets/vendor/notyf/notyf.min.css') ?>?v=3.10.0">
    <link rel="stylesheet" href="<?= asset('assets/vendor/sweetalert2/sweetalert2.min.css') ?>?v=11.0.0">

    <!-- Design Tokens (loaded first so all CSS files can use the variables) -->
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>?v=<?= asset_ver() ?>">
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Regular.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Bold.woff2') ?>" as="font" type="font/woff2" crossorigin>

    <!-- Shared & Panel Styles -->
    <link rel="stylesheet" href="<?= asset('assets/css/shared/layout.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/admin.css') ?>?v=<?= asset_ver() ?>">

    <?= $styles ?? '' ?>
</head>
<?php /* FEAT-R12-1: تایم‌اوت بی‌فعالیتی سشن به JS هشدار خروج خودکار داده می‌شود */ $idleSeconds = max(300, (int)setting('session_idle_timeout_seconds', 900)); ?><body class="admin-layout" data-idle-seconds="<?= e((string)$idleSeconds) ?>">

<!-- Skip link for keyboard users (accessibility) -->
<a href="#main-content" class="skip-link">پرش به محتوای اصلی</a>

<?php include view_path('partials.admin.sidebar'); ?>

<!-- Main Content -->
<div class="main-content" id="main-content">

    <?php include view_path('partials.admin.navbar'); ?>

    <!-- Content -->
    <div class="content-wrapper">
        <div id="toast-container"></div>

        <!-- System Alert -->
        <?php if (!empty($systemAlert)): ?>
            <div class="alert alert-warning d-flex align-items-center mb-4" role="alert">
                <span class="material-icons me-2">warning_amber</span>
                <div>
                    <strong>هشدار سیستم:</strong> <?= e($systemAlert) ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- 🛡️ FIX-SAFEMODE-BANNER: بنر حالت ایمن برای پنل مدیریت — همان الگوی لی‌اوت کاربر.
             SafeModeMiddleware همه POST/PUT/PATCH/DELETE ها را می‌بندد؛ ادمین باید علت
             خطاهای ۴۰۳ «تغییرات مجاز نیست» را روی همه‌ی صفحات ببیند. -->
        <?php if (config('app.safe_mode')): ?>
            <div class="alert alert-warning d-flex align-items-center mb-4" role="alert">
                <span class="material-icons me-2">gpp_maybe</span>
                <div>
                    <strong>سیستم در حالت ایمن (Safe Mode) است.</strong>
                    همه‌ی عملیات نوشتن (ثبت، ویرایش، حذف) موقتاً مسدود شده‌اند.
                    برای غیرفعال‌سازی: متغیر محیطی APP_SAFE_MODE در فایل .env
                </div>
            </div>
        <?php endif; ?>

        <?= $content ?? '' ?>
    </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="flash-messages"><?= json_encode($flashData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>">window.BASE_URL = <?= json_encode(rtrim(url('/'), '/')) ?>;</script>

<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>?v=5.1.3"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/vendor/notyf/notyf.min.js') ?>?v=3.10.0"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>">window.notyf = new Notyf({ duration: 5000, position: { x: 'left', y: 'top' }, dismissible: true });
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
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/vendor/sweetalert2/sweetalert2.all.min.js') ?>?v=11.0.0"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/csrf.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/flash.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/theme.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/event-delegation.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/core.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/swal.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/app.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/admin.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/navbar.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/footer-status.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/ux-extras.js') ?>?v=<?= asset_ver() ?>"></script>
<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/admin/inlineactions.js') ?>?v=<?= asset_ver() ?>"></script>

<script nonce="<?= e($cspNonce ?? csp_nonce()) ?>">
window.adminNavbarUrls = {
    notificationsFetch: <?= json_encode(url('/admin/notifications/fetch')) ?>,
    notificationsCount: <?= json_encode(url('/admin/notifications/unread-count')) ?>,
    notificationsMark: <?= json_encode(url('/admin/notifications/mark-read/')) ?>,
    notificationsMarkAll: <?= json_encode(url('/admin/notifications/mark-all-read')) ?>,
    search: <?= json_encode(url('/admin/search')) ?>
};
</script>

<?= $scripts ?? '' ?>
<?= captcha_refresh_script() ?>
</body>
</html>
