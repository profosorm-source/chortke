<?php

/**
 * مسیرهای گمشده — اضافه‌شده پس از تقسیم‌بندی routes
 */

use App\Middleware\AuthMiddleware;
use App\Middleware\AdminMiddleware;
use App\Middleware\CSRFMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\AdminPermissionGuard;

// ── User Controllers ──────────────────────────────────────────────────────
use App\Controllers\User\PredictionController;
use App\Controllers\User\AdtubeController;
use App\Controllers\User\InfluencerController;
use App\Controllers\User\VitrineController;
// User SeoAdController removed — unified under AdsController
// UserBannerController definition removed

use App\Controllers\User\ManualDepositController;
use App\Controllers\User\CryptoDepositController;
use App\Controllers\User\WithdrawalController;
use App\Controllers\User\BankCardController as UserBankCardController;
use App\Controllers\User\AdTaskController   as UserAdTaskController;
use App\Controllers\User\LotteryController  as UserLotteryController;

// ── Admin Controllers ─────────────────────────────────────────────────────
use App\Controllers\Admin\PredictionController   as AdminPredictionController;
use App\Controllers\Admin\VitrineController      as AdminVitrineController;
use App\Controllers\Admin\SeoAdController        as AdminSeoAdController;
use App\Controllers\Admin\LogController          as AdminLogController;
use App\Controllers\Admin\FraudDashboardController;

$auth      = [AuthMiddleware::class];
// 🛡️ FIX-S15-5: هم‌ترازسازی با routes/user.php ($authCSRF آنجایی RateLimit:15,1 دارد).
// این گروه شامل اقدامات حساس مالی/سوءاستفاده است (prediction place-bet، adtube
// start/submit/claim-boost، همهٔ اکشن‌های اینفلوئنسر) — سنج‌ساز سراسری ۱۵/دقیقه
// دفاع در عمق است؛ سهمیه‌های اختصاصی سرویس‌ها (idempotency/lock/cap) حفظ می‌شوند.
$authCSRF  = [AuthMiddleware::class, CSRFMiddleware::class, RateLimitMiddleware::class . ':15,1'];
$admin     = [AuthMiddleware::class, AdminMiddleware::class, CSRFMiddleware::class, RateLimitMiddleware::class . ':30,1', AdminPermissionGuard::class];
$adminCSRF = $admin;

$vitrineAuth     = array_merge($auth, [\App\Middleware\RequireFeature::class . ':vitrine_enabled']);
$vitrineAuthCSRF = array_merge($authCSRF, [\App\Middleware\RequireFeature::class . ':vitrine_enabled']);

$r         = app()->router;

// ── Metrics & Health ──────────────────────────────────────────────────────
// FIX-R36-W3 (F-A3-07): گارد /metrics درون کنترلر است (IP-allowlist پیش‌فرض
// 127.0.0.1/::1 + توکن فقط از هدر X-Health-Token/X-Monitoring-Token با
// hash_equals، بدون fallback ?token= — MetricsController::metrics). Route-level
// فقط RateLimit (دفاع در عمق؛ عمداً بدون AuthMiddleware تا اسکرِیپِر monitoring
// با توکن معتبر کار کند). با /admin/health که زنجیرهٔ کامل $admin دارد متفاوت است.
$r->get('/metrics', [\App\Controllers\MetricsController::class, 'metrics'], [RateLimitMiddleware::class]);

// ════════════════════════════════════════════════════════════════════════════
// USER ROUTES
// ════════════════════════════════════════════════════════════════════════════

// ── پیش‌بینی — Hub مستقل تک‌صفحه‌ای ─────────────────────────────────────────
$r->get('/prediction',            [PredictionController::class, 'index'],    $auth);     // PRIMARY / INDEPENDENT_MODULE / SINGLE_PAGE_HUB
$r->get('/prediction/my-bets',    [PredictionController::class, 'myBets'],   $auth);     // COMPATIBILITY_REDIRECT → /prediction?section=my-bets
$r->get('/prediction/{id}',       [PredictionController::class, 'show'],     $auth);     // PRIMARY_DETAIL / DIRECT_LINK_COMPATIBILITY
$r->get('/prediction/game/{id}',  [PredictionController::class, 'show'],     $auth);
$r->post('/prediction/place-bet', [PredictionController::class, 'placeBet'], $authCSRF); // COMPATIBILITY_ACTION / LEGACY_FORM_ACTION
$r->post('/prediction/{id}/bet',  [PredictionController::class, 'placeBet'], $authCSRF); // PRIMARY_ACTION / ESCROW_HOLD
$r->post('/prediction/game/{id}/bet', [PredictionController::class, 'placeBet'], $authCSRF);

// ── تبلیغات ویدیویی (AdtubeController) ──────────────────────────────────────
// انجام‌دهنده
$r->get('/adtube',                             [AdtubeController::class, 'index'],       $auth);
$r->get('/adtube/history',                     [AdtubeController::class, 'history'],     $auth);
$r->get('/adtube/dash-video',                  [AdtubeController::class, 'dashVideo'],   $auth); // FIX-YT-6: ویدیوی واقعی مودال داشبورد
$r->post('/adtube/start',                      [AdtubeController::class, 'start'],       $authCSRF);
$r->get('/adtube/{id}/execute',                [AdtubeController::class, 'showExecute'], $auth);
$r->post('/adtube/{id}/submit',                [AdtubeController::class, 'submit'],      $authCSRF);
$r->post('/adtube/{id}/heartbeat',            [AdtubeController::class, 'heartbeat'],   $authCSRF); // FIX-S20-CLOSE-F1: سیگنال پخش واقعی (فقط حین پخش، کلمپ ۱× سمت سرور)
$r->post('/adtube/{id}/complete',              [AdtubeController::class, 'submit'],      $authCSRF);
$r->post('/adtube/claim-boost',                [AdtubeController::class, 'claimBoost'],  $authCSRF);
// FIX-POP: پاپ‌آپ‌های بوست هدیه — معماری «برگه/تمبر»: start جلسهٔ pending می‌سازد؛
// پاداش فقط با postback امضاشدهٔ S2S در s2sWebhook ثبت می‌شود (endpoint accept حذف شد —
// هیچ مسیر کلاینتی نباید پاداش صادر کند) + state نمایش + dismiss آرامش.
$r->get('/rewards/boost-popup/state',          [AdtubeController::class, 'boostPopupState'],   $auth);
$r->post('/rewards/boost-popup/start',         [AdtubeController::class, 'boostPopupStart'],   $authCSRF);
$r->post('/rewards/boost-popup/dismiss',       [AdtubeController::class, 'dismissBoostPopup'], $authCSRF);
// تبلیغ‌دهنده
// ── AdTube Advertiser routes REMOVED: unified under /ads (AdsController)
// All AdTube ad creation/management now goes through /ads/create wizard.

// ── اینفلوئنسر — ماژول مستقل Marketplace / Hub تک‌صفحه‌ای ────────────────
// PRIMARY: تجربه اصلی همه spokeها داخل /influencer است.
$r->get('/influencer',                                [InfluencerController::class, 'myProfile'],       $auth);      // PRIMARY / INDEPENDENT_MODULE

// COMPATIBILITY_REDIRECT: مسیرهای قدیمی GET به تب‌های داخلی Hub هدایت می‌شوند.
$r->get('/influencer/register',                       [InfluencerController::class, 'register'],        $auth);      // COMPATIBILITY_REDIRECT → /influencer?section=profile
$r->get('/influencer/orders',                         [InfluencerController::class, 'myOrders'],        $auth);      // COMPATIBILITY_REDIRECT → /influencer?section=incoming
$r->get('/influencer/ads',                            [InfluencerController::class, 'advertise'],       $auth);      // COMPATIBILITY_REDIRECT → /influencer?section=market
$r->get('/influencer/ads/create',                     [InfluencerController::class, 'createOrder'],     $auth);      // COMPATIBILITY_REDIRECT → /influencer?section=market
$r->get('/influencer/ads/my-orders',                  [InfluencerController::class, 'myPlacedOrders'],  $auth);      // COMPATIBILITY_REDIRECT → /influencer?section=placed

// PRIMARY ACTIONS: این endpointها هنوز عملیات واقعی Hub/AJAX را انجام می‌دهند.
$r->post('/influencer/register',                      [InfluencerController::class, 'storeProfile'],    $authCSRF);  // PRIMARY_ACTION / PROFILE
$r->post('/influencer/verification/start',            [InfluencerController::class, 'startVerification'], $authCSRF); // PRIMARY_ACTION / 🛡️ FIX-R52-T25-17f: تولید کد تأیید در POST (قبلاً در GET هاب)
$r->post('/influencer/verify',                        [InfluencerController::class, 'submitVerification'], $authCSRF); // PRIMARY_ACTION / SCREENSHOT_VERIFICATION
$r->post('/influencer/orders/{id}/respond',           [InfluencerController::class, 'respondOrder'],    $authCSRF);  // PRIMARY_ACTION / INFLUENCER_ONLY
$r->post('/influencer/orders/{id}/proof',             [InfluencerController::class, 'submitProof'],     $authCSRF);  // PRIMARY_ACTION / INFLUENCER_ONLY
$r->get('/influencer/orders/{id}/dispute',            [InfluencerController::class, 'disputePanel'],    $auth);      // PRIMARY_DETAIL / DISPUTE
$r->post('/influencer/orders/{id}/dispute/message',   [InfluencerController::class, 'sendDisputeMsg'],  $authCSRF);  // PRIMARY_ACTION / DISPUTE
$r->post('/influencer/orders/{id}/dispute/escalate',  [InfluencerController::class, 'escalateDispute'], $authCSRF);  // PRIMARY_ACTION / DISPUTE
$r->post('/influencer/orders/{id}/dispute/resolve',   [InfluencerController::class, 'resolveDisputePeer'], $authCSRF); // PRIMARY_ACTION / DISPUTE
$r->post('/influencer/ads/store',                     [InfluencerController::class, 'storeOrder'],      $authCSRF);  // PRIMARY_ACTION / BUYER
$r->post('/influencer/ads/orders/{id}/confirm',       [InfluencerController::class, 'buyerConfirm'],    $authCSRF);  // PRIMARY_ACTION / BUYER
$r->post('/influencer/ads/orders/{id}/dispute',       [InfluencerController::class, 'buyerDispute'],    $authCSRF);  // PRIMARY_ACTION / BUYER

// ── ویترین ─────────────────────────────────────────────────────────────────────
$r->get('/vitrine',                        [VitrineController::class, 'index'],          $vitrineAuth);
$r->get('/vitrine/wanted',                 [VitrineController::class, 'wantedIndex'],    $vitrineAuth);
$r->get('/vitrine/wanted/create',          [VitrineController::class, 'createWanted'],   $vitrineAuth);
$r->get('/vitrine/sell/create',            [VitrineController::class, 'create'],         $vitrineAuth);
$r->get('/vitrine/my-listings',            [VitrineController::class, 'myListings'],     $vitrineAuth);
$r->get('/vitrine/my-purchases',           [VitrineController::class, 'myPurchases'],    $vitrineAuth);
$r->get('/vitrine/my-requests',            [VitrineController::class, 'myRequests'],     $vitrineAuth);
$r->post('/vitrine/store',                 [VitrineController::class, 'store'],          $vitrineAuthCSRF);
$r->post('/vitrine/request/{rid}/accept',  [VitrineController::class, 'acceptRequest'],  $vitrineAuthCSRF);
$r->post('/vitrine/request/{rid}/reject',  [VitrineController::class, 'rejectRequest'],  $vitrineAuthCSRF);
$r->get('/vitrine/{id}',                   [VitrineController::class, 'show'],           $vitrineAuth);
$r->post('/vitrine/{id}/buy',              [VitrineController::class, 'buy'],            $vitrineAuthCSRF);
$r->post('/vitrine/{id}/request',          [VitrineController::class, 'sendRequest'],    $vitrineAuthCSRF);
$r->post('/vitrine/{id}/cancel',           [VitrineController::class, 'cancel'],         $vitrineAuthCSRF);
$r->post('/vitrine/{id}/ownership-request',  [VitrineController::class, 'requestOwnershipProof'], $vitrineAuthCSRF);
$r->post('/vitrine/{id}/ownership-ready',    [VitrineController::class, 'confirmOwnershipCode'],  $vitrineAuthCSRF);
$r->post('/vitrine/{id}/confirm',          [VitrineController::class, 'confirmDelivery'],$vitrineAuthCSRF);
$r->post('/vitrine/{id}/dispute',          [VitrineController::class, 'dispute'],        $vitrineAuthCSRF);
$r->get('/vitrine/{id}/dispute/messages',  [VitrineController::class, 'disputeMessages'], $vitrineAuth);
$r->post('/vitrine/{id}/dispute/message',  [VitrineController::class, 'disputeMessage'],  $vitrineAuthCSRF);
$r->post('/vitrine/{id}/watch',            [VitrineController::class, 'watch'],          $vitrineAuthCSRF);
// ── تبلیغ سئو (کاربر) ────────────────────────────────────────────────────────
// REMOVED: User SEO advertiser routes unified under /ads (AdsController)
// All SEO ad creation/management now goes through /ads/create (wizard)

// Banners now routed via banner-request in routes/user.php

// ════════════════════════════════════════════════════════════════════════════
// ADMIN ROUTES
// ════════════════════════════════════════════════════════════════════════════

// ── پیش‌بینی (ادمین) ─────────────────────────────────────────────────────────
$r->get('/admin/prediction',                     [AdminPredictionController::class, 'index'],       $admin);     // PRIMARY / ADMIN_ONLY / MODERN_LIST
$r->get('/admin/prediction/create',              [AdminPredictionController::class, 'create'],      $admin);     // PRIMARY / ADMIN_ONLY / CREATE_FORM
$r->post('/admin/prediction/store',              [AdminPredictionController::class, 'store'],       $adminCSRF); // PRIMARY_ACTION / ADMIN_ONLY
$r->get('/admin/prediction/{id}',                [AdminPredictionController::class, 'show'],        $admin);     // PRIMARY_DETAIL / ADMIN_ONLY
$r->post('/admin/prediction/{id}/settle',        [AdminPredictionController::class, 'settle'],      $adminCSRF); // PRIMARY_ACTION / ADMIN_SETTLEMENT
$r->post('/admin/prediction/{id}/update',        [AdminPredictionController::class, 'update'],      $adminCSRF); // PRIMARY_ACTION / ADMIN_ONLY
$r->post('/admin/prediction/{id}/cancel',        [AdminPredictionController::class, 'cancel'],      $adminCSRF); // PRIMARY_ACTION / ADMIN_REFUND
$r->post('/admin/prediction/{id}/close-betting', [AdminPredictionController::class, 'closeBetting'],$adminCSRF); // PRIMARY_ACTION / ADMIN_ONLY

// ── ادمین ویترین ─────────────────────────────────────────────────────────────
$r->get('/admin/vitrine',                    [AdminVitrineController::class, 'index'],       $admin);
$r->get('/admin/vitrine/settings',           [AdminVitrineController::class, 'settings'],    $admin);
$r->post('/admin/vitrine/settings/save',     [AdminVitrineController::class, 'saveSettings'],$adminCSRF);
$r->post('/admin/vitrine/{id}/approve',      [AdminVitrineController::class, 'approve'],     $adminCSRF);
$r->post('/admin/vitrine/{id}/reject',       [AdminVitrineController::class, 'reject'],      $adminCSRF);
$r->get('/admin/vitrine/{id}/dispute',       [AdminVitrineController::class, 'showDispute'], $admin);
$r->post('/admin/vitrine/{id}/resolve',      [AdminVitrineController::class, 'resolve'],     $adminCSRF);
$r->post('/admin/vitrine/{id}/release',      [AdminVitrineController::class, 'releaseFunds'],$adminCSRF);
$r->post('/admin/vitrine/{id}/refund',       [AdminVitrineController::class, 'refund'],      $adminCSRF);
// FIX-R61 (پین R49WiringPins): مسیر گزارش‌های تخلف ویترین تا این رفع ثبت نشده
// بود — کنترلر/ویو/لینکِ صفحهٔ مدیریت همگی موجود بودند ولی صفحه عملاً مرده بود.
$r->get('/admin/vitrine/reports',            [AdminVitrineController::class, 'reports'],     $admin);
// ── تبلیغ سئو (ادمین) ────────────────────────────────────────────────────────

// ── لاگ فعالیت‌ها (route گمشده: activityLogs) ────────────────────────────────
$r->get('/admin/logs/activity', [AdminLogController::class, 'activityLogs'], $admin);

// ── fraud — redirect مستقیم /admin/fraud به داشبورد fraud ───────────────────
$r->get('/admin/fraud', [FraudDashboardController::class, 'index'], $admin);

// ── کپچا (تنظیمات) ────────────────────────────────────────────────────────────
// /admin/captcha/settings از طریق SystemSettingController سرو می‌شود
// چون فرم آن به /admin/settings/update پست می‌کند (بررسی view تأیید کرد)
// ریدایرکت ساده به صفحه تنظیمات:
// 🛡️ FIX-CAPTCHA-SETTINGS: پارامتر قبلاً ?section=captcha بود اما index()
// فقط پارامتر category را می‌خواند؛ نتیجه فرام می‌افتاد روی تب «عمومی».
// تب 'captcha' اکنون در SystemSettingController + seed کلیدها اضافه شد.
$r->get('/admin/captcha/settings', [\App\Controllers\Admin\SystemSettingController::class, 'captchaSettings'], $admin); // FIX-X112: closure → controller

// ════════════════════════════════════════════════════════════════════════════
// WALLET SHORTCUTS — مسیرهای کوتاه که view ها مستقیم استفاده می‌کنند
// ════════════════════════════════════════════════════════════════════════════

// واریز دستی — shortcut
$r->get('/manual-deposit/create',   [ManualDepositController::class, 'create'], $auth);

// واریز کریپتو — shortcut
// 🛡️ FIX-S19-1: shortcut باید همان گیت فیچر مسیر canonical /wallet/deposit/crypto را
// داشته باشد — قبلاً فقط $auth بود؛ کاربر بدون فیچر crypto_deposit می‌توانست از
// درِ کوتاه صفحهٔ واریز کریپتو را باز کند (نقض پاریتی گیت فیچر).
$r->get('/crypto-deposit/create',   [CryptoDepositController::class, 'create'], array_merge($auth, [\App\Middleware\RequireFeature::class . ':crypto_deposit']));

// برداشت — shortcut
$r->get('/withdrawal/create',       [WithdrawalController::class, 'create'],     $auth);
// 🛡️ FIX #5 (P2): روت‌های challenge (OTP) حذف شدند — کنترلرشان خالی بود، در
// جریان store هیچ چکی روی چالش وجود نداشت و پاسخِ 200ِ خالی، این توهم را می‌ساخت
// که چالش OTP فعال است. تا زمانی که OTP واقعی پیاده شود، روت ثبت نمی‌شود
// (حذف روت → 404، برخلاف 200ِ خالیِ قبلی، گمراه‌کننده نیست).

// ════════════════════════════════════════════════════════════════════════════
// BANK CARDS — مسیرهای GET برای ایجاد/نمایش در user.php موجودند
// ════════════════════════════════════════════════════════════════════════════

// ════════════════════════════════════════════════════════════════════════════
// DASHBOARD SHORTCUTS — لینک‌های مستقیم داشبورد کاربر
// ════════════════════════════════════════════════════════════════════════════

// vote لاتاری از داشبورد (fetch مستقیم)
$r->post('/user/lottery/vote',   [UserLotteryController::class, 'vote'],  array_merge($authCSRF, [\App\Middleware\RequireFeature::class . ':lottery']));
