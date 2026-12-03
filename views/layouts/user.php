<?php
// ─── User Panel Layout ─────────────────────────────────────
// این فایل لایوت اصلی پنل کاربری است
// navbar, sidebar و footer از فایل‌های جداگانه در partials/user/ بارگذاری می‌شوند

$isLoggedIn = $isLoggedIn ?? false;
$currentUser = $currentUser ?? null;
$hideSidebar = (bool)($hideSidebar ?? false);
$bodyClass = trim((string)($bodyClass ?? '') . ($hideSidebar ? ' layout-no-sidebar' : ''));

// Flash messages
$flashSuccess = $flashSuccess ?? null;
$flashError   = $flashError   ?? null;
$flashWarning = $flashWarning ?? null;

$flashData = [
    'success' => $flashSuccess ? (string)$flashSuccess : null,
    'error'   => $flashError ? (string)$flashError : null,
    'warning' => $flashWarning ? (string)$flashWarning : null,
];

// اطلاعات کاربر
$fullName   = 'کاربر';
$firstLetter = 'ک';
if ($currentUser && !empty($currentUser->full_name)) {
    $fullName    = (string)$currentUser->full_name;
    $firstLetter = mb_substr(trim($fullName), 0, 1, 'UTF-8');
}

// 🛡️ X170 — HEADER-LEVEL-CHIP-FRESH: نشان سطح ناوبار از ستونِ مردهٔ users.tier می‌خواند
// (هیچ کدی آن را آپدیت نمی‌کرد؛ همهٔ کاربرها همیشه SILVER می‌دیدند حتی بعد از ارتقا/خرید
// سطح که users.level_slug را به‌روز می‌کند). $currentUser از auth() زندهٔ DB است، پس
// خواندن level_slug هم زنده می‌ماند و وسط نشست (ارتقا/انقضای خرید) فوراً درست می‌شود.
$tier      = $tier ?? strtoupper((string)($currentUser->level_slug ?? $currentUser->tier ?? 'SILVER'));

// 🛡️ X189 (راند ۴۸) — NAVBAR-XP-HONEST (لایهٔ لایه‌اوت): بعضی کنترلرها با هلپر سراسری
// view() رندر می‌کنند و از تزریق BaseUserController::view عبور می‌کنند؛ اینجا اگر هیچ
// کنترلری userXpPercent نفرستاده باشد، درصدِ واقعیِ همان معیار موتور ارتقا (getProgress)
// محاسبه می‌شود — مپ جعلیِ سابقِ ناوبار (برنز۲۵/نقره۵۰/طلا۷۵/VIP۹۰) جایگزین‌شده.
// کوئری فقط وقتی انجام می‌شود که کنترلری قبلاً تزریق نکرده باشد (کش سرویس در Container).
if (!isset($userXpPercent) && $isLoggedIn && $currentUser) {
    $userXpPercent = 0;
    try {
        $navXpProgress = app(\App\Services\User\UserLevelQueryService::class)->getProgress((int)$currentUser->id);
        $userXpPercent = (int)($navXpProgress->progress ?? 0);
        $tierFa = $tierFa ?? (string)($navXpProgress->current->name ?? '');
    } catch (\Throwable $navXpError) {
        $userXpPercent = 0; // صفرِ صادقانه — نه درصد جعلی
    }
}
$userXpPercent = (int)($userXpPercent ?? 0);
$kycStatus = strtolower((string)($currentUser->kyc_status ?? 'unverified'));
$kycLevel  = (int)($currentUser->kyc_level ?? 0);
$isKycComplete = ($kycStatus === 'verified') || ($kycLevel > 0);

// برچسب و رنگ نشان KYC نوار بالایی (قبلاً همیشه «در انتظار» نمایش داده می‌شد)
// 🔒 FIX-KYC-ENUM (MAJOR بازبین R-KYC): نقشهٔ محلی $kycLabelMap حذف شد — منبع واحد
// هلپر نمایشی KYC (دامنهٔ users.kyc_status). دریفت قبلی: «در انتظار» ناوبار در
// برابر «در انتظار بررسی» صفحهٔ KYC + expired با کلاس قرمزِ rejected (قرارداد:
// منقضی = خنثی). کلاس‌های CSS ناوبار (pending/verified/…) نگه داشته شدند چون
// استایل‌شیت ناوبار با این کلیدها کار می‌کند؛ نگاشت کلاس هم از KycStatus می‌آید.
$kycBadgeCssMap = [
    'pending'     => 'pending',
    'under_review'=> 'under_review',
    'verified'    => 'verified',
    'rejected'    => 'rejected',
    'expired'     => 'expired',
];
$kycLabel = user_kyc_status_label($kycStatus);
$kycBadgeClass = $kycBadgeCssMap[$kycStatus] ?? 'unverified';

$notifCount      = $notifCount ?? 0;
$topNotifications = $topNotifications ?? [];
$openTicketCount  = $openTicketCount ?? 0;

if ($isLoggedIn && $currentUser && function_exists('user_sidebar_badges')) {
    $badges = user_sidebar_badges((int)($currentUser->id ?? 0));
    if ($notifCount <= 0) {
        $notifCount = (int)($badges['unread_notifications'] ?? 0);
    }
    if (empty($topNotifications)) {
        $topNotifications = $badges['top_notifications'] ?? [];
    }
}

$avatarFile = ($currentUser && !empty($currentUser->avatar)) ? $currentUser->avatar : 'default-avatar.png';
$avatarPath = rtrim((string)BASE_PATH, '/\\') . '/public/uploads/avatars/' . $avatarFile;
$avatarUrl  = is_file($avatarPath)
    ? asset('uploads/avatars/' . $avatarFile)
    : asset('assets/images/default-avatar.png');

$showEmailNotice = false;
if ($isLoggedIn && $currentUser && empty($currentUser->email_verified_at)) {
    // 28-d: view نباید $_SESSION را mutate کند. فلگ «show_email_verify_notice» در
    // سراسر کدبیس هیچ‌جا set نمی‌شود (grep: تنها همین‌جا خوانده می‌شد)؛ remove() قبلی
    // کدِ مرده بود و حذفش رفتار/خروجی را عوض نمی‌کند. خواندن سشن مجاز است، نوشتن نه.
    $showEmailNotice = (bool) app()->session->get('show_email_verify_notice');
}
?>
<!-- 28-d: data-theme="light" فقط defaultِ SSR است؛ تمِ واقعی کلاینت‌ساید بعد از لود
     از localStorage('panel_theme') توسط shared/theme.js اعمال می‌شود. مقدار در
     localStorage ذخیره می‌شود (نه کوکی/سشن/سرور) پس سمت سرور خواندنی نیست؛ این
     اتریبیوت همچنین سیگنالِ تشخیص «سیستم تم پنل کاربر» در theme.js است و نباید حذف شود. -->
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title ?? 'پنل کاربری') ?> | <?= e(setting('site_name', 'چرتکه')) ?></title>
    <meta name="csrf-token" content="<?= csrf_token() ?>">
    <meta name="referrer" content="strict-origin-when-cross-origin">

    <!-- Favicon -->
    <?= render_site_favicons() ?>
    <?php if (!site_favicon()): ?>
    <link rel="icon" type="image/png" href="<?= asset('images/favicon-32.png') ?>">
    <?php endif; ?>
    <!-- PWA (FIX-QA4) -->
    <link rel="manifest" href="<?= asset('manifest.json') ?>">
    <link rel="apple-touch-icon" href="<?= asset('images/apple-touch-icon.png') ?>">
    <meta name="theme-color" content="#F0B90B">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">

    <!-- Vendor Styles -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/bootstrap/css/bootstrap.rtl.min.css') ?>?v=5.1.3">
    <link rel="stylesheet" href="<?= asset('assets/vendor/notyf/notyf.min.css') ?>?v=3.10.0">
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/sweetalert2/sweetalert2.min.css') ?>?v=11.0.0">

    <!-- Design Tokens (loaded first so all CSS files can use the variables) -->
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Regular.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Bold.woff2') ?>" as="font" type="font/woff2" crossorigin>

    <!-- Shared & Panel Styles -->
    <link rel="stylesheet" href="<?= asset('assets/css/shared/layout.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/panel.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/panel-binance.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <!-- 28-d: استایل ناوبار کاربر — بعد از panel-binance.css لود شود (بُرد سربستگی هم‌سطح) -->
    <link rel="stylesheet" href="<?= asset('assets/css/views/user-navbar.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">

    <?= $styles ?? '' ?>
</head>
<?php /* FEAT-R12-1: تایم‌اوت بی‌فعالیتی سشن به JS هشدار خروج خودکار داده می‌شود (فقط پنل‌های احراز-هویت‌شده) */ $idleSeconds = max(300, (int)setting('session_idle_timeout_seconds', 900));
/* FEAT-13D: پیمایش پایین موبایل — لینک‌های واقعی با url() ساخته می‌شوند (base-path امن)؛
   ux-extras.js همین JSON را می‌خواند و فقط زیر 768px نوار پایین را می‌سازد. */
$mobileNavLinks = [];
if ($isLoggedIn && $currentUser) {
    $mobileNavLinks = [
        ['href' => url('/dashboard'), 'icon' => 'home',                   'label' => 'خانه'],
        ['href' => url('/ads'),       'icon' => 'storefront',             'label' => 'بازار تبلیغات'],
        ['href' => url('/wallet'),    'icon' => 'account_balance_wallet', 'label' => 'کیف پول'],
        ['href' => url('/messages'),  'icon' => 'chat_bubble_outline',    'label' => 'پیام‌ها'],
        ['href' => url('/settings'),  'icon' => 'person',                 'label' => 'حساب'],
    ];
}
$mobileNavAttr = $mobileNavLinks ? ' data-mobile-nav="' . e(json_encode($mobileNavLinks, JSON_UNESCAPED_UNICODE)) . '"' : '';
?><body<?= $bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '' ?> data-idle-seconds="<?= e((string)$idleSeconds) ?>"<?= $mobileNavAttr ?>>

<!-- Skip link for keyboard users (accessibility) -->
<a href="#main-content" class="skip-link">پرش به محتوای اصلی</a>

<?php include view_path('partials.user.navbar'); ?>
<?php if (!$hideSidebar): ?>
<?php include view_path('partials.user.sidebar'); ?>
<?php endif; ?>

<!-- Main Content -->
<div class="main-content" id="main-content">
    <div class="content-wrapper">

        <!-- KYC Warning -->
        <?php if ($isLoggedIn && !$isKycComplete): ?>
            <div class="alert alert-warning d-flex align-items-center mb-4">
                <span class="material-icons me-2">warning</span>
                <span>
                    لطفاً برای استفاده کامل از امکانات،
                    <a href="<?= url('/kyc') ?>" class="alert-link fw-bold">احراز هویت</a>
                    خود را تکمیل کنید.
                </span>
            </div>
        <?php endif; ?>

        <!-- 🛡️ FIX-SAFEMODE-BANNER: بنر دائمی حالت ایمن — SafeModeMiddleware درخواست‌های
             تغییردهنده را با JSON 403 یا flash+redirect مسدود می‌کند؛ کاربر وب قبل از
             اینکه فرم را پر کند و خطا بخورد باید بداند سایت موقتاً فقط‌خواندنی است.
             (صفحه‌ی اختصاصی errors/safe-mode.php قبلاً ویوی مرده بود؛ رفتار صحیح
             میدل‌ور همین مسیر JSON/فلش است و فقط این بنر اطلاع‌رسانی را کامل می‌کند.) -->
        <?php if (config('app.safe_mode')): ?>
            <div class="alert alert-warning d-flex align-items-center mb-4" role="alert">
                <span class="material-icons me-2">gpp_maybe</span>
                <span>
                    <strong>سیستم در حالت ایمن (Safe Mode) قرار دارد.</strong>
                    مشاهده صفحه‌ها ممکن است اما ثبت تغییرات (سفارش، برداشت، ویرایش و...)
                    موقتاً غیرفعال است.
                </span>
            </div>
        <?php endif; ?>

        <!-- X56 FIX: بنر دائمی «حساب در انتظار حذف» — پس از درخواست حذف، کاربر فقط یک
             flash یک‌باره می‌دید و تا ۷ روز هیچ نشانگری از وضعیت بحرانی حسابش نداشت. -->
        <?php if ($isLoggedIn && $currentUser && !empty($currentUser->account_deletion_requested_at)): ?>
            <div class="alert alert-danger d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4" role="alert">
                <span class="d-flex align-items-center">
                    <span class="material-icons me-2">delete_forever</span>
                    <span>
                        حساب شما درخواست حذف دارد؛ مهلت لغو تا
                        <strong><?= e(jdate('Y/m/d', strtotime((string)$currentUser->account_deletion_expires_at))) ?></strong>
                        است.
                    </span>
                </span>
                <a href="<?= url('/settings/account-deletion') ?>" class="btn btn-sm btn-outline-danger fw-bold">مشاهده یا لغو درخواست</a>
            </div>
        <?php endif; ?>

        <!-- Email Verification Warning -->
        <?php if ($showEmailNotice): ?>
            <div class="alert alert-info d-flex align-items-center justify-content-between mb-4">
                <div class="d-flex align-items-center">
                    <span class="material-icons me-2">mark_email_unread</span>
                    <span>
                        ایمیل شما هنوز تأیید نشده است.
                        <a href="<?= url('/profile#verify-email') ?>" class="alert-link fw-bold">از تنظیمات پروفایل</a>
                        می‌توانید آن را تأیید کنید.
                    </span>
                </div>
                <button type="button" class="btn-close ms-3" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?= $content ?? '' ?>
    </div>

    <?php include view_path('partials.user.footer'); ?>
</div>

<!-- 🛡️ FIX-BUGREPORT-WIDGET: ویجت شناور گزارش باگ — متصل به POST /bug-reports/store -->
<link rel="stylesheet" href="<?= asset('assets/css/views/bugreportwidget.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
<?php include view_path('partials.bug-report-widget'); ?>

<!-- دکمه شب/روز ثابت گوشه چپ پایین -->
<button class="theme-fab" id="themeToggleBtn" title="تغییر تم" aria-label="حالت تیره">
  <span class="material-icons" id="themeIcon">dark_mode</span>
</button>

<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="flash-messages"><?= json_encode($flashData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script nonce="<?= e($cspNonce) ?>">window.BASE_URL = <?= json_encode(rtrim(url('/'), '/')) ?>;</script>

<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>?v=5.1.3"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/vendor/notyf/notyf.min.js') ?>?v=3.10.0"></script>
<script nonce="<?= e($cspNonce) ?>">window.notyf = new Notyf({ duration: 5000, position: { x: 'left', y: 'top' }, dismissible: true });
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
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/vendor/sweetalert2/sweetalert2.all.min.js') ?>?v=11.0.0"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/csrf.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/flash.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/event-delegation.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/theme.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/core.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/app.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/swal.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/user.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/user/navbar.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/footer-status.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/shared/ux-extras.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
<script nonce="<?= e($cspNonce) ?>" src="<?= asset('assets/js/views/bugreportwidget.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>

<?= $scripts ?? '' ?>
<?= captcha_refresh_script() ?>
</body>
</html>
