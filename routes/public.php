<?php

/**
 * مسیرهای عمومی — بدون نیاز به احراز هویت
 */

use App\Middleware\CSRFMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Controllers\HomeController;
use App\Controllers\PageController;
use App\Controllers\ContactController;
use App\Controllers\SitemapController;
use App\Controllers\RobotsController;
use App\Controllers\FaviconController;
use App\Controllers\FileController;
use App\Controllers\CaptchaController;
use App\Controllers\TestCaptchaController;
use App\Controllers\BannerController;
use App\Controllers\StatusController;

$router = app()->router;
$publicForm = [CSRFMiddleware::class, RateLimitMiddleware::class];

// صفحه اصلی
$router->get('/', [HomeController::class, 'index']);



// صفحات ثابت
$router->get('/about',   [PageController::class, 'about']);
$router->get('/contact', [PageController::class, 'contact']);
$router->get('/terms',   [PageController::class, 'terms']);
$router->get('/privacy', [PageController::class, 'privacy']);
$router->get('/help',    [PageController::class, 'help']);
$router->get('/pages/{slug}', [PageController::class, 'show']);

// وضعیت سیستم (عمومی — کش ۳۰ثانیه‌ای، بدون اطلاعات حساس)
$router->get('/status', [StatusController::class, 'index']);
// API عمومی JSON وضعیت سیستم (مانیتورینگ خارجی + به‌روزرسانی زندهٔ صفحه)
$router->get('/status/api', [StatusController::class, 'api']);

// تماس
$router->post('/contact/send', [ContactController::class, 'send'], $publicForm);

// فایل‌ها
$router->get('/sitemap.xml',  [SitemapController::class, 'index']);
$router->get('/robots.txt',   [RobotsController::class, 'index']);
$router->get('/favicon.ico',  [FaviconController::class, 'index']);
$router->get('/favicon.png',  [FaviconController::class, 'index']);
$router->get('/file/view/{folder}/{filename}', [FileController::class, 'serve'], [\App\Middleware\RateLimitMiddleware::class]);

// بنر (کلیک)
// FIX-36/F-A3-03 (راند R36-W2-D): پارامتر ':30,60' یعنی ۳۰ در «ساعت» (قرارداد
// دقیقه‌محور FIX-8a در RateLimiter) — نیت هر دو فیکس R18N/X349 «۳۰/دقیقه» بود.
// اصلاح شد به ':30,1' روی هر ۵ مسیر (banner-click ×۳ + security/event + csp-report).
// FIX-R18N (Task 18-N — P0 REVIEW_ROUND18 #3): این مسیر بدون هیچ نرخ‌سنجی بود و
// اسکرو تبلیغ‌دهنده را تخلیه می‌کرد؛ سقفِ همان دوقلوی /api/banner-click (۳۰/دقیقه)
// اعمال شد. علاوه بر آن dedupe اتمیک per-(banner,ip) در AdsBudgetSettlementService.
// FIX-MODULE2-H1: کلیک بنر «تغییر وضعیت مالی» است (بودجهٔ تبلیغ‌دهنده) و فقط باید
// از POST مرورگری با CSRF برسد. قبلاً GET /banner/click/{id} و دوقلوهای
// /api/banner-click (GET+POST) ثبت بودند؛ CSRFMiddleware همهٔ /api/* را معاف
// می‌کند (قرارداد bearer) در حالی که این اندپوینت session-cookie محور است و
// GETها بدون هیچ CSRF قابل شلیک از <img>/لینک بودند (مرورگر در top-level
// cross-site GET کوکی SameSite=Lax را می‌فرستد → CSRF واقعی). اکنون فقط
// POST /banner/click/{id} خارج از /api/* ثبت می‌شود — CSRF middleware سراسری
// آن را پوشش می‌دهد (X-CSRF-Token از meta/layouts) و RateLimit:30,1 حفظ شد.
// هر دو واریانت GET حذف شدند (GET هرگز نباید state مالی تغییر دهد)؛ دوقلوهای
// /api/* مصرف‌کنندهٔ زنده نداشتند (مستندات FIXES-SUMMARY.md R33: تنها
// فراخوانندهٔ واقعی home.js بود که به همین اندپوینت مهاجرت داده شد).
$router->post('/banner/click/{id}', [BannerController::class, 'click'], [CSRFMiddleware::class, RateLimitMiddleware::class . ':30,1']);
// FIX-MODULE2-H1: دوقلوهای /api/banner-click (POST+GET) حذف شدند — معافیت CSRF
// روی /api/* برای اندپوینت session-cookie مالی پذیرفتنی نیست و واریانت GET هم
// اصلاً نباید ثبت می‌شد. تنها فراخوانندهٔ واقعی (home.js) به POST /banner/click/{id}
// مهاجرت داده شد.

// FIX-X349: security/csp aliases — هم‌تراز با دوقلوهای /api/v1/security/* (نرخ‌سنج ۳۰/دقیقه)
$router->post('/api/security/event', [\App\Controllers\Api\SecurityController::class, 'logEvent'], [RateLimitMiddleware::class . ':30,1']);
$router->post('/api/security/csp-report', [\App\Controllers\Api\SecurityController::class, 'cspReport'], [RateLimitMiddleware::class . ':30,1']);

// کپچا
// 🛡️ FIX-S15-7: این سه مسیر بدون RateLimit بودند درحالی‌که بقیهٔ نقاط عمومی همین
// فایل سنج‌ساز دارند. refresh برای هر درخواست تصویر GD می‌سازد + فایل می‌نویسد +
// چالش ذخیره می‌کند (چرخش CPU/دیسک بدون احراز). الگوی همان فایل (banner-click):
$router->get('/captcha/refresh',             [CaptchaController::class, 'refresh'], [RateLimitMiddleware::class . ':20,1']);
$router->get('/captcha/behavioral/ping',     [CaptchaController::class, 'behavioralPing'], [RateLimitMiddleware::class . ':30,1']);
$router->post('/captcha/behavioral/ping',    [CaptchaController::class, 'behavioralPing'], [RateLimitMiddleware::class . ':30,1']);

// FIX-R19-A8-9: 'test' از allowlist حذف شد — یک باکس production با APP_ENV=test
// نباید playground دورزدن کپچا را عمومی کند؛ فقط envهای واقعاً توسعه/تست لوکال.
if (in_array((string)config('app.env', 'production'), ['local', 'testing', 'development', 'dev'], true)) {
    $router->get('/test-captcha',                [TestCaptchaController::class, 'index']);
    $router->post('/test-captcha/verify',        [TestCaptchaController::class, 'verify'], $publicForm);
}

// جستجوی عمومی (API fingerprint)
// FIX-X349: CSRFMiddleware حذف شد — self-exempt است برای هر URI شروع‌شده با /api/
// (CSRFMiddleware::handle خط ۵۹-۶۱) و اظهار صریحش گمراه‌کننده/مرده بود؛
// RateLimitMiddleware به‌عنوان دفاع واقعی همین‌جا باقی است.
$router->post('/api/fingerprint', [\App\Controllers\Api\FingerprintController::class, 'store'], [RateLimitMiddleware::class]);

// وب‌هوک تبلیغات ویدیویی جایزه‌دار (S2S Callback)
$router->post('/webhooks/video-reward/{network}', [\App\Controllers\User\AdtubeController::class, 's2sWebhook'], [\App\Middleware\RateLimitMiddleware::class]);
