<?php

use App\Controllers\Api\TokenController;
use App\Controllers\Api\UserController as ApiUserController;
use App\Controllers\Api\WalletController as ApiWalletController;
use App\Controllers\Api\SocialTaskApiController;
use App\Controllers\Api\InfluencerController as ApiInfluencerController;
use App\Controllers\Api\InteractionApiController;
use App\Middleware\ApiAuthMiddleware;
use App\Middleware\RequireFeature;
use App\Middleware\ApiRequestMiddleware;

$r = app()->router;

/**
 * ─────────────────────────────────────────────────────────────────
 * API v1 ROOT GROUP
 * ─────────────────────────────────────────────────────────────────
 *
 * 🔒 SECURITY NOTES:
 *
 * CSRF Protection:
 *   API routes are intentionally EXEMPT from CSRF validation.
 *   CSRFMiddleware (see app/Middleware/CSRFMiddleware.php L44-46) automatically
 *   skips any request where URI starts with '/api/'.
 *
 *   Rationale: API clients (mobile apps, third-party integrations) cannot
 *   submit CSRF tokens. Instead, all mutating API endpoints are protected by:
 *     1. Bearer token authentication (ApiAuthMiddleware)
 *     2. Token rotation on sensitive operations
 *     3. HMAC-signed request validation for webhooks
 *     4. Rate limiting (RateLimitMiddleware)
 *     5. IP-based fraud detection (AntiFraud)
 *
 * Authentication:
 *   - Public endpoints: no auth required (ping, health, config)
 *   - Protected endpoints: require 'Authorization: Bearer <token>' header
 *   - Token format: see ApiAuthMiddleware for validation logic
 *
 * ─────────────────────────────────────────────────────────────────
 */
$r->group(['prefix' => '/api/v1', 'middleware' => [ApiRequestMiddleware::class, \App\Middleware\RateLimitMiddleware::class]], function ($r) {

    /**
     * HEALTH CHECKS & PING
     */
    $r->get('/ping', [\App\Controllers\Api\HealthCheckController::class, 'apiPing']); // FIX-X112: closure → controller
    $r->get('/health/live', [\App\Controllers\Api\HealthCheckController::class, 'live']);
    $r->get('/health/ready', [\App\Controllers\Api\HealthCheckController::class, 'ready']);
    $r->get('/config', [\App\Controllers\Api\AppConfigController::class, 'config']);

    /**
     * AUTH (Public)
     */
    $r->post('/auth/token', [TokenController::class, 'issue']);
    $r->post('/auth/refresh', [TokenController::class, 'refresh']);
    // FIX-M23-R1 (یادآوری ①): کاتالوگ عمومی اسکوپ‌ها برای کلاینت‌های موبایل —
    // کشفِ اسکوپ‌های exact-only (wallet.withdraw / account.security) پیش از صدور توکن.
    $r->get('/auth/scopes', [TokenController::class, 'scopes']);

    // 📱 FIX-MOBILE-01 (بچ آماده‌سازی اپ موبایل — ۲۰۲۶-۱۱-۰۲): چرخهٔ کامل حساب
    // بدون سایت — ثبت‌نام، تأیید ایمیل با کد، ارسال مجدد و بازیابی رمز.
    // stateless + ضد-افشای وجود حساب + سقف‌های اختصاصی (جزئیات در کنترلر).
    $r->post('/auth/register', [\App\Controllers\Api\MobileAuthController::class, 'register']);
    $r->post('/auth/email/verify-code', [\App\Controllers\Api\MobileAuthController::class, 'verifyEmailCode']);
    $r->post('/auth/email/resend-verification', [\App\Controllers\Api\MobileAuthController::class, 'resendVerification']);
    $r->post('/auth/password/forgot', [\App\Controllers\Api\MobileAuthController::class, 'forgotPassword']);
    $r->post('/auth/password/reset', [\App\Controllers\Api\MobileAuthController::class, 'resetPassword']);

    /**
     * AUTH (Protected)
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':auth.manage']], function ($r) {
        $r->post('/auth/revoke', [TokenController::class, 'revoke']);
        $r->get('/auth/tokens', [TokenController::class, 'list']);
        $r->post('/auth/tokens/{id}/revoke', [TokenController::class, 'revokeById']);
    });

    /**
     * USER
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':user.read']], function ($r) {
        $r->get('/user/profile', [ApiUserController::class, 'profile']);
        $r->get('/user/notifications', [ApiUserController::class, 'notifications']);
        $r->get('/user/tickets', [ApiUserController::class, 'ticketsList']);
        $r->get('/user/tickets/categories', [ApiUserController::class, 'ticketsCategories']);
        $r->get('/user/tickets/{id}', [ApiUserController::class, 'ticketsShow']);
        $r->get('/user/2fa/status', [ApiUserController::class, 'twoFactorStatus']);
        $r->get('/user/sessions', [ApiUserController::class, 'sessionsList']);
        $r->get('/user/settings', [ApiUserController::class, 'settingsGet']);
        $r->get('/user/kyc/status', [ApiUserController::class, 'kycStatus']);
        $r->get('/user/messages', [ApiUserController::class, 'directMessagesList']);
    });
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':user.write']], function ($r) {
        $r->post('/user/notifications/read', [ApiUserController::class, 'markRead']);
        $r->post('/user/tickets', [ApiUserController::class, 'ticketsStore']);
        $r->post('/user/tickets/{id}/reply', [ApiUserController::class, 'ticketsReply']);
        $r->post('/user/tickets/{id}/close', [ApiUserController::class, 'ticketsClose']);
        $r->post('/user/2fa/setup', [ApiUserController::class, 'twoFactorSetup']);
        $r->post('/user/2fa/enable', [ApiUserController::class, 'twoFactorEnable']);
        $r->post('/user/sessions/{id}/revoke', [ApiUserController::class, 'sessionsRevoke']);
        $r->post('/user/settings/general', [ApiUserController::class, 'settingsGeneralUpdate']);
        $r->post('/user/settings/privacy', [ApiUserController::class, 'settingsPrivacyUpdate']);
        $r->post('/user/kyc/submit', [ApiUserController::class, 'kycSubmit']);
        $r->post('/user/messages/send', [ApiUserController::class, 'directMessageSend']);
        $r->post('/user/bug-report', [ApiUserController::class, 'bugReportStore']);
    });

    /**
     * FIX-M11-R22-13: عملیات‌های پرریسکِ امنیتیِ حساب — گروهِ مستقل با اسکوپِ
     * exact-only «account.security» (نه user.write، نه write سراسری)؛
     * توکنِ «write» دیگر غیرفعال‌سازی 2FA و حذفِ حساب را باز نمی‌کند.
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':account.security']], function ($r) {
        $r->post('/user/2fa/disable', [ApiUserController::class, 'twoFactorDisable']);
        $r->post('/user/account-deletion', [ApiUserController::class, 'accountDeletionRequest']);
    });

    /**
     * WALLET & FINANCIAL
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':wallet.read']], function ($r) {
        $r->get('/wallet', [ApiWalletController::class, 'balance']);
        $r->get('/wallet/transactions', [ApiWalletController::class, 'transactions']);
        $r->get('/wallet/bank-cards', [ApiWalletController::class, 'bankCardsList']);
        $r->get('/wallet/withdraw/limits', [ApiWalletController::class, 'withdrawLimits']);
        // FIX-M12-24 (گزارش ماژول ۱۲): هم‌ترازی feature gate کریپتو بین وب و API —
        // kill-switch سراسری باید هر دو کانال را ببندد؛ قبلاً فقط مسیرهای وب
        // RequireFeature داشتند و API با feature خاموش آدرس/intent می‌داد.
        $r->get('/wallet/crypto/wallets', [ApiWalletController::class, 'cryptoDepositWallets'], [\App\Middleware\RequireFeature::class . ':crypto_wallet,json']); // 🛡️ FIX-BEHAV1-08 (A3-N2): ,json — بدون آن، موبایلِ Bearer بدون X-Requested-With (RequireFeature:isAjax) redirect/HTML می‌گرفت نه 503 JSON
        $r->get('/wallet/investments', [ApiWalletController::class, 'investmentList']);
        // 📱 FIX-REVGEN-REAPLY: تاریخچهٔ سود/زیان سرمایه‌گذاری — پنل وب داشت، API نه
        $r->get('/wallet/investments/profit-history', [ApiWalletController::class, 'investmentProfitHistory']);
        $r->get('/wallet/referrals/stats', [ApiWalletController::class, 'referralStats']);
        $r->get('/wallet/referrals/users', [ApiWalletController::class, 'referralUsers']);
        // 🛡️ FIX-S17-02 (بازبینی بخش ۱۷): همان‌الگوی FIX-M12-24 برای کریپتو —
        // kill-switch لاتری باید کانال API را هم ببندد؛ مسیرهای وب RequireFeature:lottery
        // داشتند ولی API با feature خاموش لیست دوره‌ها می‌داد. mode=json برای قرارداد
        // پاسخ JSON کانال API (بدون هدر X-Requested-With).
        $r->get('/wallet/lottery/rounds', [ApiWalletController::class, 'lotteryList'], [\App\Middleware\RequireFeature::class . ':lottery,json']);
    });
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':wallet.write']], function ($r) {
        $r->post('/wallet/bank-cards', [ApiWalletController::class, 'bankCardsStore']);
        $r->post('/wallet/bank-cards/{id}/delete', [ApiWalletController::class, 'bankCardsDelete']);
        $r->post('/wallet/bank-cards/{id}/primary', [ApiWalletController::class, 'bankCardsSetPrimary']);
        // FIX-M11-R22-13: برداشت از پوششِ wallet.write جدا شد — اسکوپِ
        // exact-only «wallet.withdraw» (write سراسری دیگر برداشت نمی‌سازد).
        $r->post('/wallet/manual-deposit', [ApiWalletController::class, 'manualDepositStore']);
        $r->post('/wallet/crypto/intent', [ApiWalletController::class, 'cryptoDepositCreateIntent'], [\App\Middleware\RequireFeature::class . ':crypto_deposit,json']); // 🛡️ FIX-BEHAV1-08 (A3-N2)
        $r->post('/wallet/investments', [ApiWalletController::class, 'investmentStore']);
        $r->post('/wallet/investments/withdraw', [ApiWalletController::class, 'investmentWithdraw']);
        // 🛡️ FIX-S17-02: gate لاتری در مسیر API — با feature خاموش، ثبت‌نام قرعه‌کشی
        // (برداشت بلیط از کیف پول) از کانال API ممکن نباشد؛ ۵۰۳ JSON feature_disabled.
        $r->post('/wallet/lottery/join', [ApiWalletController::class, 'lotteryJoin'], [\App\Middleware\RequireFeature::class . ':lottery,json']);
        // 📱 FIX-REVGEN-REAPLY: رأی به عدد روزانه — هم‌گروه join (gate + wallet.write)
        $r->post('/wallet/lottery/vote', [ApiWalletController::class, 'lotteryVote'], [\App\Middleware\RequireFeature::class . ':lottery,json']);
    });

    /**
     * FIX-M11-R22-13: برداشت — اسکوپِ exact-only «wallet.withdraw» (گروهِ مستقل؛
     * wallet.write/write سراسری دیگر برداشت نمی‌سازد).
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':wallet.withdraw']], function ($r) {
        $r->post('/wallet/withdraw', [ApiWalletController::class, 'withdrawSubmit']);
    });

    /**
     * INFLUENCER MARKETPLACE (Read)
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':influencer.read']], function ($r) {
        $r->get('/influencer/profile', [ApiInfluencerController::class, 'myProfile']);
        $r->get('/influencer/list', [ApiInfluencerController::class, 'getList']);
        $r->get('/influencer/{id}', [ApiInfluencerController::class, 'show']);
        $r->get('/influencer/orders/placed', [ApiInfluencerController::class, 'myPlacedOrders']);
        $r->get('/influencer/orders/received', [ApiInfluencerController::class, 'receivedOrders']);
        $r->get('/influencer/orders/{id}/dispute', [ApiInfluencerController::class, 'getDispute']);
    });

    /**
     * INFLUENCER MARKETPLACE (Write)
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':influencer.write']], function ($r) {
        $r->post('/influencer/profile', [ApiInfluencerController::class, 'saveProfile']);
        $r->post('/influencer/profile/verify', [ApiInfluencerController::class, 'submitVerification']);
        $r->post('/influencer/orders', [ApiInfluencerController::class, 'createOrder']);
        $r->post('/influencer/orders/{id}/confirm', [ApiInfluencerController::class, 'buyerConfirm']);
        $r->post('/influencer/orders/{id}/dispute', [ApiInfluencerController::class, 'buyerDispute']);
        $r->post('/influencer/orders/{id}/respond', [ApiInfluencerController::class, 'respondOrder']);
        $r->post('/influencer/orders/{id}/proof', [ApiInfluencerController::class, 'submitProof']);
        $r->post('/influencer/orders/{id}/dispute/message', [ApiInfluencerController::class, 'sendDisputeMessage']);
        $r->post('/influencer/orders/{id}/dispute/escalate', [ApiInfluencerController::class, 'escalateDispute']);
        $r->post('/influencer/orders/{id}/dispute/resolve', [ApiInfluencerController::class, 'resolveDispute']);
    });

    /**
     * SOCIAL TASK SYSTEM (Read)
     */
    $r->group(['prefix' => '/social', 'middleware' => [ApiAuthMiddleware::class . ':social.read', RequireFeature::class . ':tasks,json']], function ($r) {
        $r->get('/accounts', [SocialTaskApiController::class, 'accounts']);
        $r->get('/ads', [SocialTaskApiController::class, 'myAds']);
        $r->get('/ads/{id}', [SocialTaskApiController::class, 'showAd']);
        $r->get('/tasks', [SocialTaskApiController::class, 'tasks']);
        $r->get('/tasks/history', [SocialTaskApiController::class, 'history']);
    });

    /**
     * SOCIAL TASK SYSTEM (Write)
     */
    $r->group(['prefix' => '/social', 'middleware' => [ApiAuthMiddleware::class . ':social.write', RequireFeature::class . ':tasks,json']], function ($r) {
        $r->post('/accounts', [SocialTaskApiController::class, 'storeAccount']);
        $r->put('/accounts/{id}', [SocialTaskApiController::class, 'updateAccount']);
        $r->delete('/accounts/{id}', [SocialTaskApiController::class, 'deleteAccount']);
        $r->post('/ads', [SocialTaskApiController::class, 'createAd']);
        $r->post('/ads/{id}/pause', [SocialTaskApiController::class, 'pauseAd']);
        $r->post('/ads/{id}/resume', [SocialTaskApiController::class, 'resumeAd']);
        $r->post('/ads/{id}/cancel', [SocialTaskApiController::class, 'cancelAd']);
        $r->post('/tasks/{id}/start', [SocialTaskApiController::class, 'startTask']);
        $r->post('/tasks/{id}/submit', [SocialTaskApiController::class, 'submitTask']);
    });

    /**
     * REAL-TIME INFRASTRUCTURE
     */
    $r->group(['prefix' => '/real-time', 'middleware' => [ApiAuthMiddleware::class . ':realtime']], function ($r) {
        $r->post('/poll', [\App\Controllers\Api\RealTimeController::class, 'poll']);
        $r->post('/rooms/join', [\App\Controllers\Api\RealTimeController::class, 'joinRoom']);
        $r->post('/rooms/leave', [\App\Controllers\Api\RealTimeController::class, 'leaveRoom']);
        $r->get('/rooms/{room}/members', [\App\Controllers\Api\RealTimeController::class, 'getRoomMembers']);
        $r->get('/presence/online', [\App\Controllers\Api\RealTimeController::class, 'getOnlineUsers']);
        $r->get('/presence/online/{room}', [\App\Controllers\Api\RealTimeController::class, 'getOnlineInRoom']);
        $r->get('/stats', [\App\Controllers\Api\RealTimeController::class, 'getStats']);
    });

    /**
     * VERIFICATION SYSTEM
     */
    $r->group(['prefix' => '/verification', 'middleware' => [ApiAuthMiddleware::class . ':verification.read']], function ($r) {
        $r->get('/status', [\App\Controllers\Api\VerificationController::class, 'getStatus']);
        $r->get('/history', [\App\Controllers\Api\VerificationController::class, 'getHistory']);
    });

    $r->group(['prefix' => '/verification', 'middleware' => [ApiAuthMiddleware::class . ':verification.write']], function ($r) {
        $r->post('/generate-code', [\App\Controllers\Api\VerificationController::class, 'generateCode']);
        $r->post('/submit-proof', [\App\Controllers\Api\VerificationController::class, 'submitProof']);
    });

    /**
     * INTERACTIONS & VITRINE MARKETPLACE
     */
    $r->group(['prefix' => '/vitrine', 'middleware' => [ApiAuthMiddleware::class . ':user.read']], function ($r) {
        $r->get('/list', [InteractionApiController::class, 'vitrineList']);
        $r->get('/{id}', [InteractionApiController::class, 'vitrineShow']);
    });
    $r->group(['prefix' => '/vitrine', 'middleware' => [ApiAuthMiddleware::class . ':user.write']], function ($r) {
        $r->post('/{id}/trade', [InteractionApiController::class, 'vitrineTradeRequest']);
    });

    $r->group(['prefix' => '/interactions', 'middleware' => [ApiAuthMiddleware::class . ':user.write']], function ($r) {
        $r->post('/favorite/toggle', [InteractionApiController::class, 'toggleFavorite']);
        $r->post('/rate', [InteractionApiController::class, 'rate']);
        $r->post('/report', [InteractionApiController::class, 'report']);
    });

    /**
     * 📱 FIX-MOBILE-03 (بچ آماده‌سازی اپ موبایل): مدیریت دستگاه‌های Push —
     * ثبت FCM token از کانال stateless (قرارداد جدید چند-دستگاهی FIX-MOBILE-02).
     */
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':user.read']], function ($r) {
        $r->get('/push/devices', [\App\Controllers\Api\PushDeviceController::class, 'index']);
    });
    $r->group(['middleware' => [ApiAuthMiddleware::class . ':user.write']], function ($r) {
        $r->post('/push/devices', [\App\Controllers\Api\PushDeviceController::class, 'store']);
        $r->post('/push/devices/{id}/revoke', [\App\Controllers\Api\PushDeviceController::class, 'revoke']);
    });

    /**
     * 📱 FIX-MOBILE-04 (بچ آماده‌سازی اپ موبایل): تسک‌های سئو از کانال API —
     * اسکوپ‌های seo.read/seo.write (پوشش‌پذیر با read/write سراسری).
     */
    $r->group(['prefix' => '/seo', 'middleware' => [ApiAuthMiddleware::class . ':seo.read']], function ($r) {
        $r->get('/ads', [\App\Controllers\Api\SeoTaskApiController::class, 'ads']);
        $r->get('/executions/{id}', [\App\Controllers\Api\SeoTaskApiController::class, 'execution']);
        $r->get('/history', [\App\Controllers\Api\SeoTaskApiController::class, 'history']);
    });
    $r->group(['prefix' => '/seo', 'middleware' => [ApiAuthMiddleware::class . ':seo.write']], function ($r) {
        $r->post('/ads/{id}/start', [\App\Controllers\Api\SeoTaskApiController::class, 'start']);
        $r->post('/executions/{id}/complete', [\App\Controllers\Api\SeoTaskApiController::class, 'complete']);
        $r->post('/executions/{id}/cancel', [\App\Controllers\Api\SeoTaskApiController::class, 'cancel']);
    });


    /**
     * 📱 FIX-MOBILE-06 (کانال‌های درآمدی فقط-وب — ۲۰۲۶-۱۱-۰۳):
     * هشت کانالی که هیچ /api/v1 نداشتند — AdTube، پیش‌بینی، تسک سفارشی،
     * محتوا، کد تخفیف، انتقال بین‌کاربری، داشبورد/سطح و Escrow/Dispute عمومی.
     * اسکوپ‌ها در ApiToken::ALLOWED_SCOPES (+SCOPE_METADATA)؛ transfer.write
     * exact-only است (EXACT_ONLY_SCOPES میدل‌ور) مثل wallet.withdraw.
     */

    // ── AdTube (adtube.read / adtube.write) ─────────────────────────────
    $r->group(['prefix' => '/adtube', 'middleware' => [ApiAuthMiddleware::class . ':adtube.read']], function ($r) {
        $r->get('/ads', [\App\Controllers\Api\AdtubeApiController::class, 'ads']);
        $r->get('/history', [\App\Controllers\Api\AdtubeApiController::class, 'history']);
    });
    $r->group(['prefix' => '/adtube', 'middleware' => [ApiAuthMiddleware::class . ':adtube.write']], function ($r) {
        $r->post('/ads/{id}/start', [\App\Controllers\Api\AdtubeApiController::class, 'start']);
        $r->post('/executions/{id}/heartbeat', [\App\Controllers\Api\AdtubeApiController::class, 'heartbeat']);
        $r->post('/executions/{id}/complete', [\App\Controllers\Api\AdtubeApiController::class, 'complete']);
    });

    // ── Prediction (prediction.read / prediction.write) ────────────────
    $r->group(['prefix' => '/prediction', 'middleware' => [ApiAuthMiddleware::class . ':prediction.read']], function ($r) {
        $r->get('/games', [\App\Controllers\Api\PredictionApiController::class, 'games']);
        $r->get('/games/{id}', [\App\Controllers\Api\PredictionApiController::class, 'show']);
        $r->get('/my/bets', [\App\Controllers\Api\PredictionApiController::class, 'myBets']);
    });
    $r->group(['prefix' => '/prediction', 'middleware' => [ApiAuthMiddleware::class . ':prediction.write']], function ($r) {
        $r->post('/bets', [\App\Controllers\Api\PredictionApiController::class, 'placeBet']);
    });

    // ── Custom Tasks (customtask.read / customtask.write) ──────────────
    // 🛡️ FIX-M22-MED (N8/D2-N6): RequireFeature:tasks — گروه‌های هم‌خانوادهٔ social آن را دارند؛
    // خاموش‌کردن feature فقط وب و social-API را می‌بست، نه custom-tasks را.
    // 🛡️ FIX-BEHAV1-08 (A3-N2): ,json به هر ۴ گروه (۲ social + ۲ custom-tasks) و
    // به crypto_wallet/crypto_deposit (L130/L149) افزوده شد — الگوی درست
    // :lottery,json (L140) است: بدون ,json، RequireFeature بدون هدر
    // X-Requested-With (Request::isAjax) mode=redirect می‌گیرد و اپ موبایلِ
    // Bearer به‌جای JSONِ 503 feature_disabled، HTML می‌گیرد.
    $r->group(['prefix' => '/custom-tasks', 'middleware' => [ApiAuthMiddleware::class . ':customtask.read', RequireFeature::class . ':tasks,json']], function ($r) {
        $r->get('/tasks', [\App\Controllers\Api\CustomTaskApiController::class, 'tasks']);
        $r->get('/my/submissions', [\App\Controllers\Api\CustomTaskApiController::class, 'mySubmissions']);
        $r->get('/submissions/{id}', [\App\Controllers\Api\CustomTaskApiController::class, 'showSubmission']);
    });
    $r->group(['prefix' => '/custom-tasks', 'middleware' => [ApiAuthMiddleware::class . ':customtask.write', RequireFeature::class . ':tasks,json']], function ($r) {
        $r->post('/tasks/{id}/start', [\App\Controllers\Api\CustomTaskApiController::class, 'start']);
        $r->post('/submissions/{id}/proof', [\App\Controllers\Api\CustomTaskApiController::class, 'submitProof']);
    });

    // ── Content (content.read / content.write) ─────────────────────────
    $r->group(['prefix' => '/content', 'middleware' => [ApiAuthMiddleware::class . ':content.read']], function ($r) {
        $r->get('/submissions', [\App\Controllers\Api\ContentApiController::class, 'submissions']);
        $r->get('/submissions/{id}', [\App\Controllers\Api\ContentApiController::class, 'showSubmission']);
        $r->get('/revenues', [\App\Controllers\Api\ContentApiController::class, 'revenues']);
        // 📱 FIX-REVGEN-REAPLY: خلاصهٔ مالی بدون صفحه‌بندی + تعهدنامه (پیش از ارسال)
        $r->get('/revenues/summary', [\App\Controllers\Api\ContentApiController::class, 'revenuesSummary']);
        $r->get('/share-preview', [\App\Controllers\Api\ContentApiController::class, 'sharePreview']);
        $r->get('/agreement', [\App\Controllers\Api\ContentApiController::class, 'agreement']);
    });
    $r->group(['prefix' => '/content', 'middleware' => [ApiAuthMiddleware::class . ':content.write']], function ($r) {
        $r->post('/submissions', [\App\Controllers\Api\ContentApiController::class, 'store']);
        // 📱 FIX-REVGEN-REAPLY: ویرایش/بازارسال ردیف rejected
        $r->post('/submissions/{id}', [\App\Controllers\Api\ContentApiController::class, 'update']);
    });

    // ── Referrals (referral.read / referral.write — FIX-REVGEN-REAPLY) ──
    // ادعای پاداش میلستون‌ها قبلاً فقط دکمهٔ وب بود؛ آمار از قبل در
    // /wallet/referrals/* بود ولی پاداش از اپ قابل دریافت نبود.
    $r->group(['prefix' => '/referrals', 'middleware' => [ApiAuthMiddleware::class . ':referral.read']], function ($r) {
        $r->get('/milestones', [\App\Controllers\Api\ReferralApiController::class, 'milestones']);
    });
    $r->group(['prefix' => '/referrals', 'middleware' => [ApiAuthMiddleware::class . ':referral.write']], function ($r) {
        $r->post('/rewards/claim', [\App\Controllers\Api\ReferralApiController::class, 'claimRewards']);
    });

    // ── Coupons (coupon.read — validate بدون side-effect) ──────────────
    $r->group(['prefix' => '/coupons', 'middleware' => [ApiAuthMiddleware::class . ':coupon.read']], function ($r) {
        $r->post('/validate', [\App\Controllers\Api\CouponApiController::class, 'validate']);
    });

    // ── Transfers (transfer.read / transfer.write exact-only) ──────────
    $r->group(['prefix' => '/transfers', 'middleware' => [ApiAuthMiddleware::class . ':transfer.read']], function ($r) {
        $r->get('/', [\App\Controllers\Api\TransferApiController::class, 'index']);
    });
    $r->group(['prefix' => '/transfers', 'middleware' => [ApiAuthMiddleware::class . ':transfer.write']], function ($r) {
        $r->post('/', [\App\Controllers\Api\TransferApiController::class, 'store']);
    });

    // ── Dashboard / Level (user.read — خلاصهٔ حساب، نه دامنهٔ مستقل) ────
    $r->group(['prefix' => '/dashboard', 'middleware' => [ApiAuthMiddleware::class . ':user.read']], function ($r) {
        $r->get('/summary', [\App\Controllers\Api\DashboardApiController::class, 'summary']);
        $r->get('/recent-executions', [\App\Controllers\Api\DashboardApiController::class, 'recentExecutions']);
    });
    $r->group(['prefix' => '/level', 'middleware' => [ApiAuthMiddleware::class . ':user.read']], function ($r) {
        $r->get('/progress', [\App\Controllers\Api\DashboardApiController::class, 'level']);
    });

    // ── Escrow / Dispute عمومی (escrow.read، dispute.read/write) ───────
    $r->group(['prefix' => '/escrows', 'middleware' => [ApiAuthMiddleware::class . ':escrow.read']], function ($r) {
        $r->get('/by-order/{type}/{orderId}', [\App\Controllers\Api\EscrowDisputeApiController::class, 'escrowByOrder']);
    });
    $r->group(['prefix' => '/disputes', 'middleware' => [ApiAuthMiddleware::class . ':dispute.read']], function ($r) {
        $r->get('/', [\App\Controllers\Api\EscrowDisputeApiController::class, 'disputes']);
        $r->get('/{id}', [\App\Controllers\Api\EscrowDisputeApiController::class, 'showDispute']);
    });
    $r->group(['prefix' => '/disputes', 'middleware' => [ApiAuthMiddleware::class . ':dispute.write']], function ($r) {
        $r->post('/{id}/reply', [\App\Controllers\Api\EscrowDisputeApiController::class, 'replyDispute']);
    });

    /**
     * SECURITY ENDPOINTS
     */
    // FIX-M11-01 (گزارش دوم ماژول ۱۱): RateLimitMiddleware تکراری حذف شد — گروه
    // /api/v1 خودش این middleware را دارد و Router بدون dedup، هر دو نمونه را
    // در پایپ‌لاین می‌گذاشت ⇒ هر درخواست دو token مصرف می‌کرد (ظرفیت واقعی این
    // routeها نصف می‌شد و 429 زودتر از انتظار). سقف اختصاصی هر مسیر در سرویس/
    // کنترلر (RateLimiter::attempt) حفظ شده است.
    $r->post('/security/csp-report', [\App\Controllers\Api\SecurityController::class, 'cspReport']);
    $r->post('/security/event', [\App\Controllers\Api\SecurityController::class, 'logEvent']);
    // Compatibility alias: referral stats must use the authenticated wallet API handler.
    $r->get('/user/referral/stats', [ApiWalletController::class, 'referralStats'], [ApiAuthMiddleware::class . ':wallet.read']);

    /**
     * DISTRIBUTED HEALTH & METRICS (Option 3 - consolidated into existing HealthCheckController)
     */
    $r->get('/health/distributed', [\App\Controllers\Api\HealthCheckController::class, 'distributed']);
    $r->get('/metrics/distributed', [\App\Controllers\Api\HealthCheckController::class, 'metrics']);

    /**
     * 🛡️ FIX-SEO-23-01 (فاز ۲) — پست‌بک اثبات فرود سئو (عمومی — سرور تبلیغ‌دهنده).
     * sig = HMAC-SHA256(راز آگهی, "{token}|{ts}") — GET و POST هر دو.
     * بدون احراز هویت: اثبات از جنس راز مشترک سرور-به-سرور است، نه session.
     */
    $r->post('/seo/postback', [\App\Controllers\Api\SeoPostbackController::class, 'handle']);
    $r->get('/seo/postback',  [\App\Controllers\Api\SeoPostbackController::class, 'handle']);

});
