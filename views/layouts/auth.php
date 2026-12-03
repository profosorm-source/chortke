<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <!-- X178: صفحات ورود/ثبت‌نام فقط طرح روشن دارند. بدون این اعلان، مرورگرهایی
         که «حالت دارک اجباری» دارند (Force Dark / Auto Dark) پس‌زمینهٔ روشن را
         سیاه و متن را سفید می‌کنند و کاربر ظاهر را «بهم‌ریخته» می‌بیند
         (گزارش پیش‌نمایش راند ۴۵). این اعلانِ استاندارد، وارونه‌سازی را غیرفعال می‌کند. -->
    <meta name="color-scheme" content="only light">
    <title><?= e($title ?? 'چرتکه') ?></title>
    <meta name="csrf-token" content="<?= csrf_token() ?>">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    
    <!-- Favicon -->
    <?= render_site_favicons() ?>
    <?php if (!site_favicon()): ?>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><text y='24' font-size='24'>چ</text></svg>">
    <?php endif; ?>
    
    <!-- Material Icons -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <!-- Vazirmatn Font -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <!-- Bootstrap RTL -->
    <link rel="stylesheet" href="<?= asset('assets/vendor/bootstrap/css/bootstrap.rtl.min.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <!-- Design Tokens (loaded first so all CSS files can use the variables) -->
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Regular.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="<?= asset('assets/fonts/Vazirmatn-Bold.woff2') ?>" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= asset('assets/css/auth.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    <style>
        /* FIX-X50: لینک پرش (دسترس‌پذیری) در لایه‌وت auth بدون shared/layout.css
           به‌صورت لینک معمولی و شناور رندر می‌شد — همان قاعدهٔ off-screen اینجا اعمال می‌شود */
        .skip-link {
            position: fixed;
            top: -100px;
            right: 16px;
            z-index: 100000;
            padding: 10px 18px;
            background: var(--brand-gold, #F0B90B);
            color: #0B0E11;
            font-weight: 700;
            font-size: 14px;
            text-decoration: none;
            border-radius: 0 0 10px 10px;
            pointer-events: none;
        }
        .skip-link:focus, .skip-link:focus-visible { top: 0; pointer-events: auto; }

        /* X178 — Critical CSS مقاوم‌سازی: اگر به هر دلیل auth.css لود نشود
           (کش معیوب/پروکسی/خطای لحظه‌ای)، صفحه به‌جای «آشغال‌گون» شدن، حداقل
           ساختار درست خود را نگه می‌دارد. مقادیر، آینهٔ auth.css است؛
           هر تغییری در auth.css باید اینجا هم‌ارز شود. */
        body {
            background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            font-family: var(--font-base, Tahoma, sans-serif);
        }
        .auth-container { width: 100%; max-width: 450px; }
        .auth-card { background: #fff; border-radius: 15px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); overflow: hidden; }
        .auth-logo { max-height: 60px; max-width: 180px; object-fit: contain; }
        .google-icon { width: 20px; height: 20px; }
    </style>
    <link rel="stylesheet" href="<?= asset('assets/vendor/notyf/notyf.min.css') ?>?v=<?= e(config('app.version','1.0.0')) ?>">
    
    <?= $styles ?? '' ?>
</head>
<body>
    <!-- Skip link for keyboard users (accessibility) -->
    <a href="#main-content" class="skip-link">پرش به محتوای اصلی</a>
    <div class="auth-container" id="main-content">
        <?= $content ?? '' ?>
    </div>
    
    <script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
    <script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/vendor/notyf/notyf.min.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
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
    <script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/csrf.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
    <script nonce="<?= e($cspNonce ?? csp_nonce()) ?>">
        // BASE_URL در بافت JS با json_encode escape می‌شود (نه e() که مخصوص HTML است)
        // هم‌الگو با سه لی‌آوت دیگر (guest/admin/user) — تعریف پیشگیرانه برای اسکریپت‌های وابستهٔ آینده
        window.BASE_URL = <?= json_encode(rtrim(url('/'), '/')) ?>;
    </script>
    <script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/shared/event-delegation.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
    <script nonce="<?= e($cspNonce ?? csp_nonce()) ?>" src="<?= asset('assets/js/app.js') ?>?v=<?= e(config('app.version','1.0.0')) ?>"></script>
    <?= $scripts ?? '' ?>
    <?= captcha_refresh_script() ?>
</body>
</html>
