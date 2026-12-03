<?php

/**
 * مسیرهای پنل کاربری — همه نیاز به AuthMiddleware دارند
 */

use App\Middleware\AuthMiddleware;
use App\Middleware\AdvancedFraudMiddleware;
use App\Middleware\CSRFMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\ConcurrentRequestMiddleware;
use App\Middleware\RequireFeature;
use App\Controllers\User\DashboardController    as UserDashboardController;
use App\Controllers\User\ProfileController;
use App\Controllers\User\SettingsController;
use App\Controllers\User\SessionController      as UserSessionController;
use App\Controllers\User\KYCController          as UserKYCController;
use App\Controllers\User\BankCardController     as UserBankCardController;
use App\Controllers\User\NotificationController as UserNotificationController;
use App\Controllers\User\TwoFactorController;
use App\Controllers\User\SocialAccountController;
use App\Controllers\User\SeoController;
use App\Controllers\User\SeoProofController;
use App\Controllers\User\CustomTaskController;
use App\Controllers\User\ContentController;
use App\Controllers\User\InvestmentController       as UserInvestmentController;
use App\Controllers\User\LotteryController          as UserLotteryController;
use App\Controllers\User\ReferralController         as UserReferralController;
use App\Controllers\User\LevelController            as UserLevelController;
use App\Controllers\User\BugReportController        as UserBugReportController;
use App\Controllers\User\CouponController;
use App\Controllers\SearchController;
// CustomTaskAdController removed — unified under AdsController
use App\Controllers\User\SocialTaskController;
use App\Controllers\User\TicketController;
use App\Controllers\Api\SocialTaskApiController;

use App\Controllers\User\MessageController;
use App\Controllers\User\AdsController;
use App\Controllers\User\AdsApiController;
use App\Controllers\User\TaskFeedController;
use App\Controllers\User\DisputeController;
use App\Controllers\User\ApiTokenController;
use App\Controllers\User\FraudReportController; // X372 (راند ۹۳): گزارش تخلف از هاب رفرال

$auth     = [AuthMiddleware::class];
// FIX-R61 (یافتهٔ ساگای تهاجمی AS2): گروه‌های POST کاربر ($authCSRF/$authCSRFMap)
// AdvancedFraudMiddleware نداشتند — گیتِ کشتن نشستِ تعلیق/سیاه‌لیست (R60-S8)
// فقط روی $authF/$secure بود؛ یعنی POSTهای /seo/start و /profile/* تا ۱۲۰
// ثانیه (پنجرهٔ چک دوره‌ای AuthMiddleware) بعد از تعلیق، از کاربرِ معلق
// عبور می‌کردند. گیت fraud بعد از CSRF (توکن هنوز معتبر است) و قبل از
// RateLimit روی هر دو گروه نشست.
$authCSRF = [AuthMiddleware::class, CSRFMiddleware::class, AdvancedFraudMiddleware::class, RateLimitMiddleware::class . ':15,1'];
// FIX-36/F-A3-04 (راند R36-W2-D): برای مسیرهای «پوشش‌داده‌شدهٔ route_map» (config/rate_limits.php
// Section 8.8 = منبع یگانهٔ تیون عملیاتی)، RateLimit باید بدون پارامترِ صریح سیم شود تا
// مقادیر تیون‌شدهٔ config (two_factor.enable/disable، kyc.submit) از route_map اعمال شوند —
// پارامتر صریح overrideِ config را خفه می‌کرد (15/min به‌جای 5/60min و 3/1440min).
$authCSRFMap = [AuthMiddleware::class, CSRFMiddleware::class, AdvancedFraudMiddleware::class, RateLimitMiddleware::class];
$authF    = [AuthMiddleware::class, AdvancedFraudMiddleware::class];
$secure   = [AuthMiddleware::class, CSRFMiddleware::class, ConcurrentRequestMiddleware::class, AdvancedFraudMiddleware::class, RateLimitMiddleware::class];

// Feature-flag aware middleware groups
$investmentAuth  = array_merge($auth, [RequireFeature::class . ':investment', RateLimitMiddleware::class . ':10,1']);
$investmentSecure = array_merge($secure, [RequireFeature::class . ':investment']);
$tasksAuth       = array_merge($auth, [RequireFeature::class . ':tasks']);
$tasksSecure     = array_merge($secure, [RequireFeature::class . ':tasks']);
$referralAuth    = array_merge($auth, [CSRFMiddleware::class, RequireFeature::class . ':referral']);
// FIX-R19-A8-7: POSTهای رفرال/پاداش سقف نرخ نداشتند — مثل $authCSRF (15/min)
$referralSecure  = array_merge($referralAuth, [RateLimitMiddleware::class . ':15,1']);
$couponsAuth     = array_merge($auth, [RequireFeature::class . ':coupons']);
$couponsSecure   = array_merge($secure, [RequireFeature::class . ':coupons']);
$r        = app()->router;

// ── داشبورد ──────────────────────────────────────────────────────────────
$r->get('/dashboard', [UserDashboardController::class, 'index'], $authF);

// ── پروفایل ──────────────────────────────────────────────────────────────
$r->get('/profile',                  [ProfileController::class, 'index'],          $auth);
$r->post('/profile/update',          [ProfileController::class, 'update'],         $authCSRF);
$r->post('/profile/change-password', [ProfileController::class, 'changePassword'], $authCSRF);
$r->post('/profile/upload-avatar',   [ProfileController::class, 'uploadAvatar'],   $authCSRF);
$r->post('/profile/delete-avatar',   [ProfileController::class, 'deleteAvatar'],   $authCSRF);

// ── احراز هویت دو مرحله‌ای ───────────────────────────────────────────────
// FIX-36/F-A3-04 (تکمیل W2-D1): این روت عمداً روی $authCSRF (15/min) می‌ماند؛
// گاردِ اصلی گام حساسِ تأیید رمز داخل کنترلر است (CRIT-04: pw_confirm_2fa، 5/min،
// fail-closed) — ورود route_map '/two-factor' (5/60min) به enable/disable تعلق دارد
// نه به این گام اولیهٔ setup؛ پس پارامتر صریح اینجا «loosening override» مسیر F-A3-04 نیست.
$r->post('/two-factor/authorize', [TwoFactorController::class, 'authorizeSetup'], $authCSRF);
$r->get('/two-factor',         [TwoFactorController::class, 'index'],   $auth);
$r->get('/two-factor/qr',      [TwoFactorController::class, 'qrCode'],  $secure);
$r->post('/two-factor/enable', [TwoFactorController::class, 'enable'],  $authCSRFMap);
$r->post('/two-factor/disable',[TwoFactorController::class, 'disable'], $authCSRFMap);

// ── جلسات فعال ───────────────────────────────────────────────────────────
$r->get('/sessions',                      [UserSessionController::class, 'index'],     $auth);
$r->post('/sessions/terminate/{id}',      [UserSessionController::class, 'terminate'], $authCSRF);

// ── KYC ──────────────────────────────────────────────────────────────────
$r->get('/kyc',           [UserKYCController::class, 'index'],  $auth);
$r->get('/kyc/upload',    [UserKYCController::class, 'upload'], $auth);
$r->post('/kyc/submit',   [UserKYCController::class, 'submit'], $authCSRFMap);
$r->post('/kyc/store',    [UserKYCController::class, 'submit'], $authCSRFMap);
$r->get('/kyc/status',    [UserKYCController::class, 'status'], $auth);
$r->get('/kyc/show/{id}', [UserKYCController::class, 'show'],   $auth);

// ── کارت‌های بانکی ────────────────────────────────────────────────────────
$r->get('/bank-cards',                    [UserBankCardController::class, 'index'],      $auth);
$r->get('/bank-cards/create',             [UserBankCardController::class, 'create'],     $auth);
$r->post('/bank-cards/store',             [UserBankCardController::class, 'store'],      $authCSRF);
$r->post('/bank-cards/delete/{id}',       [UserBankCardController::class, 'delete'],     $authCSRF);
$r->post('/bank-cards/set-default/{id}',  [UserBankCardController::class, 'setDefault'], $authCSRF);
$r->post('/bank-cards/{id}/set-default',  [UserBankCardController::class, 'setDefault'], $authCSRF);

// ── ویترین یکپارچه تسک‌ها ──────────────────────────────────────────────────
$r->get('/tasks', [TaskFeedController::class, 'index'], $tasksAuth);

// ── اعلان‌ها ──────────────────────────────────────────────────────────────
$r->get('/notifications',                          [UserNotificationController::class, 'index'],             $auth);
$r->get('/notifications/get',                      [UserNotificationController::class, 'get'],               $auth);
$r->get('/notifications/unread-count',             [UserNotificationController::class, 'unreadCount'],       $auth);
$r->get('/notifications/preferences',              [UserNotificationController::class, 'preferences'],       $auth);
$r->post('/notifications/mark-read',               [UserNotificationController::class, 'markAsRead'],        $authCSRF);
$r->post('/notifications/{id}/mark-read',          [UserNotificationController::class, 'markAsRead'],        $authCSRF);
$r->post('/notifications/mark-all-read',           [UserNotificationController::class, 'markAllAsRead'],     $authCSRF);
$r->post('/notifications/archive',                 [UserNotificationController::class, 'archive'],           $authCSRF);
$r->post('/notifications/preferences/update',      [UserNotificationController::class, 'updatePreferences'], $authCSRF);
$r->get('/notifications/poll',                     [UserNotificationController::class, 'poll'],             $auth);
// FIX-R18N (Task 18-N — P1 REVIEW_ROUND18 #18): GET این مسیر پول می‌ساخت (settleNotificationView
// = واریز به بیننده / بدهی به تبلیغ‌دهنده) و با <img src> قابل سوءاستفاده بود.
// POST + CSRF (هم‌گروه $authCSRF سایر مسیرهای جهش‌یافتهٔ همین فایل).
$r->post('/notifications/click',                   [UserNotificationController::class, 'click'],            $authCSRF);
$r->post('/notifications/events/shown',            [UserNotificationController::class, 'eventShown'],       $authCSRF);
$r->post('/notifications/events/opened',           [UserNotificationController::class, 'eventOpened'],      $authCSRF);
$r->post('/notifications/events/closed',           [UserNotificationController::class, 'eventClosed'],      $authCSRF);
$r->post('/notifications/events/dismissed',        [UserNotificationController::class, 'eventDismissed'],   $authCSRF);
$r->post('/notifications/delete',                  [UserNotificationController::class, 'delete'],           $authCSRF);

// 🛡️ FIX-T29-11e (دور ۹): صفحهٔ هشدار خروج از پلتفرم برای لینک‌های خارجیِ
// allowlist-نشده در action_url اعلان‌ها (GET عمومی + auth برای نمایش مقصد
// امن؛ خود redirect فوری جاوااسکریپت نیست، دکمهٔ صریح است).
$r->get('/redirect/notice',                       [UserNotificationController::class, 'redirectNotice'],  $auth);

// ── مرکز حل اختلافات (Dispute Resolution Center) ──────────────────────────
$r->get('/disputes',                [DisputeController::class, 'index'],      $auth);
$r->get('/disputes/{id}',           [DisputeController::class, 'show'],       $auth);
$r->post('/disputes/{id}/reply',    [DisputeController::class, 'addMessage'], $authCSRF);

// ── تیکت‌ها ───────────────────────────────────────────────────────────────────
$r->get('/tickets',             [TicketController::class, 'index'],  $auth);
$r->get('/tickets/create',      [TicketController::class, 'create'], $auth);
$r->post('/tickets/store',      [TicketController::class, 'store'],  $authCSRF);
$r->get('/tickets/show/{id}',   [TicketController::class, 'show'],   $auth);
$r->post('/tickets/reply',      [TicketController::class, 'reply'],  $authCSRF);
$r->post('/tickets/close',      [TicketController::class, 'close'],  $authCSRF);
// FIX-X85 + FIX-S15-3: endpoint امن دانلود پیوست — میدل‌ویر $auth طبق قرارداد
// سربرگ فایل (is_admin() همان سشن user_role را می‌خواند؛ ادمین هم از همین مسیر
// سرو می‌شود) + کنترل مالکیت دولنقشی درون متد.
$r->get('/tickets/attachments/{filename}', [TicketController::class, 'downloadAttachment'], $auth);

$r->post('/notifications/fcm-token',               [UserNotificationController::class, 'saveFcmToken'],     $authCSRF);

// ── تنظیمات کاربر ──────────────────────────────────────────────────────────
// فاز M: مرکز تنظیمات — نمای کلی همهٔ بخش‌ها
$r->get('/settings',                               [SettingsController::class, 'index'],                     $auth);
$r->get('/settings/general',                       [SettingsController::class, 'general'],                   $auth);
$r->post('/settings/general/update',               [SettingsController::class, 'updateGeneral'],             $authCSRF);
$r->get('/settings/privacy',                       [SettingsController::class, 'privacy'],                   $auth);
$r->post('/settings/privacy/update',               [SettingsController::class, 'updatePrivacy'],             $authCSRF);
$r->get('/settings/security',                      [SettingsController::class, 'security'],                  $auth);
$r->post('/settings/security/update',              [SettingsController::class, 'updateSecurity'],            $authCSRF);
$r->get('/settings/notifications',                 [UserNotificationController::class, 'preferences'],        $auth);
$r->post('/settings/notifications/update',         [UserNotificationController::class, 'updatePreferences'],  $authCSRF);
$r->get('/settings/data-export',                   [SettingsController::class, 'dataExport'],                $auth);
$r->post('/settings/data-export/request',          [SettingsController::class, 'requestDataExport'],         $authCSRF);
$r->post('/data-export/request',                   [SettingsController::class, 'requestDataExport'],         $authCSRF);
// 🔓 FIX-M08-2 (Section 32): endpoint دریافت مجدد خروجی داده‌های خودِ کاربر —
// فایل تا پیش از این ۳۰ روز روی سرور می‌ماند بدون هیچ مسیر دانلود. GET ساده
// پشت $auth (الگوی /tickets/attachments/{filename})؛ گارد مالکیت، وضعیت
// completed، انقضای ۳۰روزه و اعتبارسنجی مسیر داخل SettingsController::downloadExport
// + DataExportService::resolveUserExportFile است.
$r->get('/settings/data-export/download/{id}',     [SettingsController::class, 'downloadExport'],            $auth);
$r->get('/settings/account-deletion',              [SettingsController::class, 'accountDeletion'],           $auth);
$r->post('/settings/account-deletion/request',     [SettingsController::class, 'requestAccountDeletion'],    $authCSRF);
$r->post('/settings/account-deletion/cancel',      [SettingsController::class, 'cancelAccountDeletion'],     $authCSRF);

// ── حساب‌های اجتماعی ──────────────────────────────────────────────────────
$r->get('/social-accounts',              [SocialAccountController::class, 'index'],      $auth);
$r->get('/social-accounts/create',       [SocialAccountController::class, 'showCreate'], $auth);
$r->post('/social-accounts/store',       [SocialAccountController::class, 'store'],      $authCSRF);
$r->get('/social-accounts/{id}/edit',    [SocialAccountController::class, 'showEdit'],   $auth);
$r->post('/social-accounts/{id}/update', [SocialAccountController::class, 'update'],     $authCSRF);
$r->post('/social-accounts/{id}/delete', [SocialAccountController::class, 'delete'],     $authCSRF);

// ============================================
// USER - Worker (انجام‌دهنده)
// ============================================

$r->get('/seo',                [SeoController::class, 'index'],       $auth);
$r->get('/seo/history',        [SeoController::class, 'history'],     $auth);
$r->post('/seo/start',         [SeoController::class, 'start'],       $authCSRF);
// 🧹 FIX-R52-T23-15: روت دوقلوی «POST /seo/{id}/start» حذف شد — صفر caller در
// تولید و تست (وب‌یوت از /seo/start با body ad_id استفاده می‌کند؛ API موبایل
// مسیر اختصاصی خودش را دارد)؛ متد کنترلر پارامتر {id} مسیر را کلاً نادیده
// می‌گرفت (روت گمراه‌کننده). هم‌الگوی حذف روت دوقلوی custom-tasks.
$r->get('/seo/{id}/execute',   [SeoController::class, 'execute'], $auth);
// 🛡️ FIX-R52-T23-14: سقف نرخ ۳۰/دقیقه برای دو endpoint عمومی بدون-لاگین —
// هر دو با توکن یک‌بارمصرف کار می‌کنند ولی چکش‌خوردن بی‌سقف، لاگ‌های ناهنجاری
// و DB را می‌کوبید (RateLimitMiddleware برای مهمان با کلید IP کار می‌کند —
// نمونهٔ الگو: /captcha/refresh در public.php).
$r->get('/seo/{id}/go/{token}', [SeoController::class, 'go'],       [RateLimitMiddleware::class . ':30,1']); // 🛡️ FIX-SEO-23-01 فاز ۱: ریدایرکت شمارندهٔ کلیک (nonce یک‌بارمصرف) — 📱 FIX-MOBILE-05 (۲۰۲۶-۱۱-۰۲): عمومی؛ برای مهمان (مرورگر سیستمی اپ موبایل، بدون session) خودِ nonce اثبات مالکیت است (capability URL) — مسیر کاربر لاگین‌شده دست‌نخورده
$r->get('/seo/px/{token}',     [SeoController::class, 'pixel']);        // 🛡️ FIX-SEO-23-01 فاز ۲: پیکسل اثبات فرود — عمومی (بدون لاگین؛ کوکی third-party ارسال نمی‌شود و اثبات خودِ توکن است) — 🛡️ FIX-R56-T23-14 (تصمیم محصولی راند ۵۶): middleware 429 حذف شد؛ پیکسل هرگز 429 نمی‌گیرد — سقف‌ها (per-token + per-IP کلی) داخل SeoTrackingRateLimitService و هنگام عبور، GIF سالم «بدون ثبت» برمی‌گردد (صفحهٔ ناشر خراب نمی‌شود)
$r->post('/seo/{id}/complete', [SeoController::class, 'complete'],    $authCSRF);
$r->get('/seo/execution/{id}',   [SeoController::class, 'showExecution'], $auth);
$r->post('/seo/{id}/cancel', [SeoController::class, 'cancel'],    $authCSRF);
// 🛡️ FIX-SEO3-01 (تصمیم ۱ — فعال‌سازی SEO-23-07): گزارش تخلف و امتیازدهی به
// آگهی سئو — زنجیرهٔ کنترلر/سرویس/جاب از ابتدا کامل بود ولی مرده بود؛ حالا با
// گارد وضعیت در کنترلر (report: started|completed، rate: فقط completed) و
// گاردهای مستقل در جاب (type=seo + مجری بودن + rate: تکمیل‌شده/نه مالک) فعال.
$r->post('/seo/{id}/report', [SeoController::class, 'report'],    $authCSRF);
$r->post('/seo/{id}/rate',   [SeoController::class, 'rate'],      $authCSRF);
// 🛡️ FIX-SEO3-03 (تصمیم ۳): وضعیت اثبات اجرا (JSON سبک) برای تازه‌کردن نشان
// سه‌حالتهٔ صفحهٔ اجرا — JS فقط در بازگشت به تب/فوکوس و پیش از ارسال تکمیل
// می‌خواند (بدون timer مداوم).
$r->get('/seo/execution/{id}/proof-status', [SeoController::class, 'proofStatus'], $auth);

// 🛡️ FIX-SEO-23-01 (فاز ۲) — پنل اثبات فرودِ تبلیغ‌دهنده (دکمهٔ تست + راز پست‌بک)
$r->post('/ads/seo-proof/test',             [SeoProofController::class, 'startTest'],        $authCSRF);
$r->get('/ads/seo-proof/test-status',      [SeoProofController::class, 'testStatus'],       $auth);
$r->post('/ads/seo-proof/regenerate-secret', [SeoProofController::class, 'regenerateSecret'], $authCSRF);

// ── کسب درآمد از محتوا (Independent Module / PRIMARY) ─────────────────────
$r->get('/content',              [ContentController::class, 'index'],    $auth);
$r->get('/content/create',       [ContentController::class, 'create'],   $auth);
$r->post('/content/store',       [ContentController::class, 'store'],    $authCSRF);
$r->get('/content/{id}/edit',    [ContentController::class, 'edit'],     $auth); // 🛡️ FIX-MOD24-06: فرم ویرایش کامل
$r->post('/content/{id}/edit',   [ContentController::class, 'update'],   $authCSRF); // 🛡️ FIX-MOD24-06: ذخیرهٔ ویرایش (rejected → pending = بازارسال)
$r->get('/content/revenues',     [ContentController::class, 'revenues'], $auth);
$r->get('/content/{id}',         [ContentController::class, 'show'],     $auth);

// لیست وظایف تبلیغ‌دهنده (My Ads)
$r->get('/custom-tasks', [CustomTaskController::class, 'index'], $tasksAuth);

// لیست وظایف موجود برای انجام (Worker)
$r->get('/custom-tasks/available', [CustomTaskController::class, 'available'], $tasksAuth);

// تاریخچه انجام‌های من
$r->get('/custom-tasks/my-submissions', [CustomTaskController::class, 'mySubmissions'], $tasksAuth);

// ایجاد وظیفه جدید
// CustomTask advertiser routes REMOVED: unified under /ads (AdsController)

// فرم ارسال مدرک برای اجرای تسک سفارشی (PRIMARY / EXECUTOR_ONLY)
$r->get('/custom-tasks/submissions/{id}/proof', [CustomTaskController::class, 'proofForm'], $tasksAuth);

// جزئیات اختلاف تسک سفارشی (PRIMARY / EXECUTOR_ONLY)
$r->get('/custom-tasks/disputes/{id}', [CustomTaskController::class, 'disputeDetail'], $tasksAuth);
$r->post('/custom-tasks/disputes/{id}/reply', [CustomTaskController::class, 'replyDispute'], $tasksSecure);

// FIX-36/F-A3-01 (راند R36-W2-D): لیست‌های استاتیک باید «قبل از» وایلدکارت
// {id} ثبت شوند — Router اولین تطبیق را می‌برد (first-match-wins، core/Router::matchRoute).
// راستی‌آزمایی W2-D1 با php -r probe: در Router فعلی، استنتاج نوع CORE-062 پارامتر
// {id} را «فقط عددی» می‌کند ([0-9]+) و لیترال‌های غیرعددی را هرگز تطبیق نمی‌دهد؛
// ولی اگر پارامتر روزی به {slug} تغییر کند، استنتاج ([a-z0-9\-]+) همین لیترال‌ها
// را می‌بلعد — ترتیب static-before-wildcard این رگرسیونِ آینده را می‌بندد.
// (همان قرارداد static-before-wildcard مسیرهای /messages در user.php:236-239)
$r->get('/custom-tasks/disputes-list',      [CustomTaskController::class, 'disputes'],      $tasksAuth);

// جزئیات وظیفه و submission ها
$r->get('/custom-tasks/{id}', [CustomTaskController::class, 'show'], $tasksAuth);

// شروع انجام تسک (Ajax)
$r->post('/custom-tasks/start', [CustomTaskController::class, 'start'], $tasksSecure);
$r->post('/custom-tasks/{id}/start', [CustomTaskController::class, 'start'], $tasksSecure);

// ارسال مدرک (Ajax)
$r->post('/custom-tasks/{id}/submit-proof', [CustomTaskController::class, 'submitProof'], $tasksSecure);
$r->post('/custom-tasks/{id}/submit', [CustomTaskController::class, 'submitProof'], $tasksSecure);

// 🧾 FIX-M22-CLOSE (D2-N8): intake گزارش تخلف تسک سفارشی سمت کاربر — نیمهٔ
// گمشدهٔ چرخهٔ گزارش؛ پنل ادمین (/admin/custom-tasks/reports) از جدول
// task_reports می‌خواند ولی هیچ مسیر زنده‌ای برای تسک سفارشی در آن نمی‌نوشت.
$r->post('/custom-tasks/{id}/report', [CustomTaskController::class, 'report'], $tasksSecure);

// تایید/رد توسط تبلیغ‌دهنده (Ajax)

// ── تبلیغات استوری ────────────────────────────────────────────────────────
// InfluencerController routes are in routes/missing.php

// ── Legacy Social-Ads advertiser routes REMOVED: unified under /ads (AdsController)

// Execution approval/rejection remain on legacy path for backward compatibility
// until fully migrated to /ads/{id}/execution/{executionId}/approve
$r->get('/social-ads/execution/{id}',       [SocialTaskController::class, 'executionDetail'],    $tasksAuth);
$r->post('/social-ads/execution/{id}/approve', [SocialTaskController::class, 'approveExecution'],   $tasksSecure);
$r->post('/social-ads/execution/{id}/reject', [SocialTaskController::class, 'rejectExecution'],    $tasksSecure);

// ── پیام‌های مستقیم ──────────────────────────────────────────────────────────
$r->get('/messages',                        [MessageController::class, 'index'],          $auth);
// Static GET routes must precede /messages/{id}; otherwise "typing" and
// "unread" are consumed as conversation user IDs by the generic route.
$r->get('/messages/typing/users',           [MessageController::class, 'getTypingUsers'], $auth);
$r->get('/messages/unread/count',           [MessageController::class, 'getUnreadCount'], $auth);
$r->get('/messages/attachments/{id}',       [MessageController::class, 'downloadAttachment'], $auth); // 🛡️ FIX-R77-O1 (R78) — static-before-wildcard
// 🛡️ FIX-T30-17 (T30R2): پیام‌های تازهٔ مکالمه بعد از cursor — پولینگ زندهٔ چت
// (دو سگمنت؛ با /messages/{id} تک‌سگمنتی تداخل ندارد — هم‌الگوی {id}/delete)
$r->get('/messages/{id}/fetch',              [MessageController::class, 'fetchNew'],       $auth);
$r->get('/messages/{id}',                   [MessageController::class, 'show'],           $auth);
$r->post('/messages/send',                  [MessageController::class, 'send'],           $authCSRF);
// 🛡️ FIX-S30-09 (R75): مسدودسازی کاربر — تاکنون هیچ مسیر نوشتنی روی user_blocks نبود
$r->post('/messages/block',                 [MessageController::class, 'block'],           $authCSRF);
$r->post('/messages/unblock',               [MessageController::class, 'unblock'],         $authCSRF);
$r->post('/messages/{id}/delete',           [MessageController::class, 'delete'],         $authCSRF);
$r->post('/messages/typing',                [MessageController::class, 'setTyping'],      $authCSRF);
$r->post('/messages/{id}/reaction',         [MessageController::class, 'addReaction'],    $authCSRF);
// فاز G (تسک ۸۳): گزارش تخلف پیام — منبع ثبت برای صف بررسی ادمین
$r->post('/messages/{id}/report',           [MessageController::class, 'report'],         $authCSRF);

// ── سرمایه‌گذاری ──────────────────────────────────────────────────────────
$r->get('/investment',                 [UserInvestmentController::class, 'index'],         $investmentAuth);
$r->get('/investment/create',          [UserInvestmentController::class, 'create'],        $investmentAuth);
$r->post('/investment/store',          [UserInvestmentController::class, 'store'],         $investmentSecure);
$r->post('/investment/withdraw',       [UserInvestmentController::class, 'withdraw'],      $investmentSecure);
$r->get('/investment/profit-history',  [UserInvestmentController::class, 'profitHistory'], $investmentAuth);

// ── قرعه‌کشی ──────────────────────────────────────────────────────────────
$r->get('/lottery',          [UserLotteryController::class, 'index'], array_merge($auth, [RequireFeature::class . ':lottery']));
$r->post('/lottery/join',    [UserLotteryController::class, 'join'],  array_merge($authCSRF, [RequireFeature::class . ':lottery']));
$r->post('/lottery/{id}/join', [UserLotteryController::class, 'join'],  array_merge($authCSRF, [RequireFeature::class . ':lottery']));
$r->post('/lottery/vote',    [UserLotteryController::class, 'vote'],  array_merge($authCSRF, [RequireFeature::class . ':lottery']));
$r->post('/lottery/{id}/vote', [UserLotteryController::class, 'vote'],  array_merge($authCSRF, [RequireFeature::class . ':lottery']));

// ── زیرمجموعه‌گیری ────────────────────────────────────────────────────────
$r->get('/referral',                [UserReferralController::class, 'index'],        $referralAuth);
$r->get('/referral/commissions',    [UserReferralController::class, 'commissions'],  $referralAuth);
$r->get('/referral/referred-users', [UserReferralController::class, 'referredUsers'],$referralAuth);
// 🛡️ FIX-REFERRAL-HUB-ROUTES (pre-existing): لینک‌های «مراحل و پاداش‌ها» و «تحلیل و
// نمودارها» در سایدبار هاب رفرال به این دو مسیر اشاره می‌کردند اما روتی برایشان
// ثبت نشده بود (۴۰۴). حالا به‌صورت پنل همان هاب تک‌صفحه‌ای رندر می‌شوند.
$r->get('/referral/milestones',     [UserReferralController::class, 'milestones'],   $referralAuth);
$r->get('/referral/analytics',      [UserReferralController::class, 'analytics'],    $referralAuth);
$r->post('/referral/generate-code', [UserReferralController::class, 'generateCode'], $referralSecure); // FIX-R19-A8-7
$r->post('/referral/set-referrer',  [UserReferralController::class, 'setReferrer'],  $referralSecure); // FIX-R19-A8-7
$r->post('/referral/rewards/claim', [UserReferralController::class, 'claimRewards'], $referralSecure); // FIX-R19-A8-7
$r->post('/referrals/generate',     [UserReferralController::class, 'generateCode'], $referralSecure); // FIX-R19-A8-7
$r->post('/referrals/set-referrer',  [UserReferralController::class, 'setReferrer'],  $referralSecure); // FIX-R19-A8-7
$r->post('/referrals/rewards/claim', [UserReferralController::class, 'claimRewards'], $referralSecure); // FIX-R19-A8-7
// 🛡️ X372 (راند ۹۳): گزارش تخلف کاربر (معرف/زیرمجموعه) — سیم‌کشی جدول یتیم fraud_reports؛
// همان گارد هاب رفرال: Auth + CSRF + RequireFeature:referral
$r->post('/referral/report-fraud', [FraudReportController::class, 'store'], $referralSecure); // FIX-R19-A8-7

// ── سطح‌بندی ──────────────────────────────────────────────────────────────
$r->get('/level',           [UserLevelController::class, 'index'],    $auth);
$r->post('/level/purchase', [UserLevelController::class, 'purchase'], $secure);

// ── گزارش باگ ─────────────────────────────────────────────────────────────
$r->get('/bug-reports',                   [UserBugReportController::class, 'index'],      $auth);
$r->post('/bug-reports/store',            [UserBugReportController::class, 'store'],      $authCSRF);
$r->get('/bug-reports/{id}',              [UserBugReportController::class, 'show'],       $auth);
$r->post('/bug-reports/{id}/comment',     [UserBugReportController::class, 'addComment'], $authCSRF);

// ── توکن‌های API کاربر ────────────────────────────────────────────────────
$r->get('/api-tokens',              [ApiTokenController::class, 'index'],  $auth);
$r->post('/api-tokens/create',      [ApiTokenController::class, 'create'], $authCSRF);
$r->post('/api-tokens/{id}/revoke', [ApiTokenController::class, 'revoke'], $authCSRF);

// ── کوپن ─────────────────────────────────────────────────────────────────
$r->post('/coupons/validate', [CouponController::class, 'validate'], $couponsSecure);
$r->post('/coupons/apply',    [CouponController::class, 'validate'], $couponsSecure);
$r->get('/coupons/history',   [CouponController::class, 'history'],  $couponsAuth);

/*
|--------------------------------------------------------------------------
| Social Tasks — Executor
|--------------------------------------------------------------------------
*/
$r->get('/social-tasks',                [SocialTaskController::class, 'index'],              $tasksAuth);
$r->get('/social-tasks/dashboard',      [SocialTaskController::class, 'executorDashboard'],  $tasksAuth);
$r->get('/social-tasks/history',        [SocialTaskController::class, 'history'],            $tasksAuth);
$r->post('/social-tasks/start',         [SocialTaskController::class, 'start'],              $tasksSecure);
$r->post('/social-tasks/{id}/start',    [SocialTaskController::class, 'start'],              $tasksSecure);
$r->get('/social-tasks/{id}/execute',   [SocialTaskController::class, 'showExecute'],        $tasksAuth);
$r->post('/social-tasks/{id}/submit',   [SocialTaskController::class, 'submit'],             $tasksSecure);
$r->get('/social-tasks/{id}/rate',        [SocialTaskController::class, 'rateExecutionForm'],  $tasksAuth);
$r->post('/social-tasks/{id}/rate',       [SocialTaskController::class, 'rateExecution'],      $tasksSecure);
$r->get('/social-ratings/history',        [SocialTaskController::class, 'ratingHistory'],     $tasksAuth);

/*
|--------------------------------------------------------------------------
| Social Ads — Advertiser
|--------------------------------------------------------------------------
*/


/*
|--------------------------------------------------------------------------
| Social Tasks — تأیید رفتاری/دوربینی (endpoint هم‌مبدأ مرورگر)
|--------------------------------------------------------------------------
| FIX-S12-1 (تصمیم کاربر، گزینهٔ الف): این سه مسیر از /api/social-tasks/*
| به /social-tasks/verify/* منتقل شدند. دلیل: CORE-037 در AuthMiddleware
| هر درخواست سشن‌دار زیر /api/ را 401 می‌کند (قرارداد «API = فقط Bearer») —
| در نتیجه این مسیرها با گارد سشن همیشه 401 بودند و قابلیت تأیید رفتاری
| عملاً مرده بود (اثبات: S11). این‌ها endpoint هم‌مبدأِ مرورگرند (فراخوانی از
| usersocialtasksexecute.js با کوکی سشن + X-CSRF-Token)، پس مدل امنیتی درست
| برای آن‌ها سشن+CSRF است، نه Bearer. قرارداد /api/ دست‌نخورده ماند.
*/
$r->post('/social-tasks/verify/behavior',        [SocialTaskApiController::class, 'recordBehavior'], $tasksSecure);
// 🛡️ FIX-F21-01 (گزینهٔ C): گام اول جریان چالش-پاسخ دوربین — تحویل nonce یک‌بارمصرف
$r->post('/social-tasks/verify/camera-challenge', [SocialTaskApiController::class, 'cameraChallenge'], $tasksSecure);
$r->post('/social-tasks/verify/camera-verify',   [SocialTaskApiController::class, 'cameraVerify'],   $tasksSecure);
$r->get('/social-tasks/verify/trust-status',     [SocialTaskApiController::class, 'trustStatus'],    $tasksAuth);

// ── جستجو ─────────────────────────────────────────────────────────────────
// FIX-36/F-A3-04: /search و /search/ajax سقف نرخ نداشتند درحالی‌که route_map
// ('/search' => search.general — 30/min، «moved here from SearchController hardcodes»)
// منتظر الگوی bare RateLimitMiddleware::class بود. DB-heavy بودن جستجو
// این سقف را از حالت مرده خارج می‌کند (هم‌الگوی siblingهای API).
$r->get('/search',      [SearchController::class, 'fullResults'], [AuthMiddleware::class, RateLimitMiddleware::class]);
$r->get('/search/ajax', [SearchController::class, 'userSearch'],  [AuthMiddleware::class, RateLimitMiddleware::class]);

// ── آگهی‌های من - سیستم متمرکز و یکپارچه جدید ──
$r->get('/ads',               [AdsController::class, 'index'],        $tasksAuth);
$r->get('/ads/create',        [AdsController::class, 'create'],       $tasksAuth);
$r->post('/ads/store',        [AdsController::class, 'store'],        $tasksSecure);
$r->post('/ads/toggle-status',[AdsController::class, 'toggleStatus'], $tasksSecure);
$r->post('/ads/{id}/cancel',  [AdsController::class, 'cancel'],       $tasksSecure);
$r->get('/ads/{id}',          [AdsController::class, 'show'],         $tasksAuth);
$r->get('/ads/{id}/notification-stats', [AdsController::class, 'notificationStats'], $tasksAuth);

// ── AJAX API for Unified Ad Wizard ──
// Web AJAX endpoints for the Ads wizard. Do not place these under /api/* because
// AuthMiddleware intentionally blocks cookie-based auth on API routes.
$r->get('/ads/api/type-info',       [AdsApiController::class, 'typeInfo'],       $auth);
$r->post('/ads/api/validate-field', [AdsApiController::class, 'validateField'],  $authCSRF);
$r->post('/ads/api/preview-cost',   [AdsApiController::class, 'previewCost'],    $authCSRF);

/*
|--------------------------------------------------------------------------
| Custom Tasks - Advertiser
|--------------------------------------------------------------------------
*/
$r->post('/custom-tasks/ad/submissions/{id}/approve', [AdsController::class, 'approveSubmission'], $tasksSecure);
$r->post('/custom-tasks/ad/submissions/{id}/reject', [AdsController::class, 'rejectSubmission'], $tasksSecure);

/*
|--------------------------------------------------------------------------
| Custom Tasks - Executor
|--------------------------------------------------------------------------
*/
$r->post('/custom-tasks/{id}/start-execution', [CustomTaskController::class, 'start'], $tasksSecure);
$r->post('/custom-tasks/submissions/{id}/submit-proof-action', [CustomTaskController::class, 'submitProof'], $tasksSecure);

// FIX-36/F-A3-01: my-submissions-list و disputes-list به بالای /custom-tasks/{id}
// منتقل شدند (قبل از وایلدکارت، برای حفظ قرارداد static-before-wildcard — جزئیات
// و نکتهٔ CORE-062 در بالای همین فایل کنار ثبت جدیدشان).
$r->post('/custom-tasks/submissions/{id}/dispute-action', [CustomTaskController::class, 'storeDispute'], $tasksSecure);
// 🛡️ FIX-M22-MED (N8/D2-N5): مسیرهای امتیازدهی فقط $authCSRF داشتند — تنها
// POSTهای custom-task بدون RequireFeature:tasks/ضدتقلب/کنترل‌هم‌زمانی ماندند؛
// روت دوقلو هم حذف شد.
$r->post('/custom-tasks/rate', [CustomTaskController::class, 'rateSubmission'], $tasksSecure);