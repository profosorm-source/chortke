<?php

/**
 * bootstrap/app.php — Slim Application Bootstrap
 *
 * اصلاحات اعمال شده:
 * ✅ کاهش از ۳۴۳ خط به ~۱۱۰ خط
 * ✅ استفاده از AppServiceProvider واحد
 * ✅ حذف Container::getInstance() مستقیم از Factoryها
 * ✅ حفظ تمام security checks و configها
 */

use Core\Container;

// ── Constants ───────────────────────────────────────────────
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

// ── Tracing Context (Correlation ID) ────────────────────────
if (!isset($_SERVER['REQUEST_ID'])) {
    // FIX-S4-7: این مقدار پیش از middleware و پیش از لود helpers ست می‌شود؛
    // هدر کنترل‌شدهٔ کاربر بدون الگوی canonical نباید وارد REQUEST_ID (و لاگ‌های
    // pre-middleware مثل emergency sentry) شود. الگو = الگوی مشترک بچ S4.
    $bootRequestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
    if (is_string($bootRequestId)) {
        $bootRequestId = trim($bootRequestId);
    }
    $_SERVER['REQUEST_ID'] = (is_string($bootRequestId) && $bootRequestId !== ''
        && preg_match('/^[\w.\-:]{1,128}$/', $bootRequestId) === 1)
        ? $bootRequestId
        : bin2hex(random_bytes(16));
} else {
    // FIX-M1M17 (گزارش ماژول ۱، M17): مقدار از پیش موجود (server-provided) هم
    // باید از همان validator واحد بگذرد — هر مقدار نامعتبر/کنترل‌کده‌دار با
    // مقدار تصادفی امن جایگزین می‌شود، نه پذیرش خام.
    $preExistingRequestId = (string)$_SERVER['REQUEST_ID'];
    if (preg_match('/^[\w.\-:]{1,128}$/', $preExistingRequestId) !== 1) {
        $_SERVER['REQUEST_ID'] = bin2hex(random_bytes(16));
    }
}

// ── Load Constants & Autoloader ─────────────────────────────
require_once BASE_PATH . '/app/Constants/MagicNumbers.php';

$vendorAutoload = BASE_PATH . '/vendor/autoload.php';
if (!file_exists($vendorAutoload)) {
    $isCli = (PHP_SAPI === 'cli' || defined('STDIN'));
    $errorMessage = "Error: vendor/autoload.php not found. Run 'composer install'.";
    if ($isCli) { fwrite(STDERR, $errorMessage . "\n"); exit(1); }
    http_response_code(500);
    die('<h1>خطای راه‌اندازی: Composer autoload یافت نشد</h1>');
}
require_once $vendorAutoload;

// ── Environment & Security Checks ───────────────────────────
global $env;
if (empty($env)) {
    // Production/deployment configuration is injected through process env or an
    // untracked .env file. Local developer configuration lives in .env.local so
    // a real .env is never required in the repository/archive.
    $envPath = BASE_PATH . '/.env';
    if (!file_exists($envPath)) {
        $envPath = BASE_PATH . '/.env.local';
    }
    $env = file_exists($envPath) ? parse_ini_file($envPath, false, INI_SCANNER_RAW) : [];
    if ($env === false) { $env = []; error_log('[Chortke] .env invalid'); }
}

if (!defined('SECURITY_API_TOKEN_SECRET')) {
    // FIX-M3-04: process env first (same precedence contract as env() helper) —
    // container-injected secrets must not be shadowed by a stale .env file.
    // FIX-M4-02: bootstrap قبلاً فقط secret «بدون پسوند» را می‌شناخت در حالی که
    // config/security.api از کلیدهای نسخه‌دار V1/V2 + SECURITY_API_TOKEN_CURRENT_VERSION
    // پشتیبانی می‌کند. در چرخشِ «فقط نسخهٔ جاری» (مثلاً فقط V2 تعریف شده)، بوت
    // به‌خاطر نبود متغیر legacy کرش می‌کرد. اکنون: نسخهٔ جاری → بدون‌پسوند (legacy)
    // → هر نسخهٔ موجود؛ اولین مقدار ≥۳۲ کاراکتر برنده است. legacy همچنان fallback است.
    $m4SecretPick = static function (array $env): ?string {
        $pick = static function (string $key) use ($env): ?string {
            $raw = getenv($key);
            if ($raw === false || trim((string)$raw) === '') {
                $raw = $_ENV[$key] ?? ($env[$key] ?? null);
            }
            $raw = $raw === null ? null : trim((string)$raw);
            return ($raw === '' || $raw === null) ? null : $raw;
        };
        $currentRaw = $pick('SECURITY_API_TOKEN_CURRENT_VERSION');
        // 🛡️ FIX-SECRETROT-2: نرمال‌سازی از منبع کانونی (helpers/functions.php) —
        // هم‌قرارداد واقعی با ApiToken/ApiAuthMiddleware از طریق config؛ خروجی همیشه v1/v2.
        $current = normalize_secret_version(is_string($currentRaw) ? $currentRaw : null);
        $candidates = [
            'SECURITY_API_TOKEN_SECRET_V' . ltrim($current, 'v'),
            'SECURITY_API_TOKEN_SECRET',
            'SECURITY_API_TOKEN_SECRET_V1',
            'SECURITY_API_TOKEN_SECRET_V2',
        ];
        $fallback = null;
        foreach ($candidates as $key) {
            $value = $pick($key);
            if ($value === null) {
                continue;
            }
            if (strlen($value) >= 32) {
                return $value;
            }
            $fallback ??= $value; // مقدار کوتاه — فقط اگر هیچ گزینهٔ سالمی نبود، fail-closed پایین‌دست می‌گیرد
        }
        return $fallback;
    };
    $secret = $m4SecretPick($env);
    if ($secret) define('SECURITY_API_TOKEN_SECRET', (string)$secret);
    unset($m4SecretPick);
}

// FIX-M11-R22-20: هشدارِ v1==v2 در بوت — اگر نسخه‌های secret جدا تعریف نشده
// باشند، هر دو نسخه به یک مقدار fallback می‌کنند؛ نتیجه: هر توکن نامعتبر دو
// کوئری DB یکسان و دو کلید کش می‌سازد و «چرخش/retirement نسخه» بی‌معناست.
// production ⇒ error_log صریح؛ سایر محیط‌ها ⇒ warning.
if (is_array($env ?? [])) {
    $r19v1 = getenv('SECURITY_API_TOKEN_SECRET_V1') ?: ($env['SECURITY_API_TOKEN_SECRET_V1'] ?? null);
    $r19v2 = getenv('SECURITY_API_TOKEN_SECRET_V2') ?: ($env['SECURITY_API_TOKEN_SECRET_V2'] ?? null);
    $r19legacy = getenv('SECURITY_API_TOKEN_SECRET') ?: ($env['SECURITY_API_TOKEN_SECRET'] ?? null);
    $r19eff1 = ($r19v1 !== null && trim((string)$r19v1) !== '') ? $r19v1 : $r19legacy;
    $r19eff2 = ($r19v2 !== null && trim((string)$r19v2) !== '') ? $r19v2 : $r19legacy;
    if (is_string($r19eff1) && is_string($r19eff2) && $r19eff1 !== '' && $r19eff1 === $r19eff2) {
        $r19msg = '[Chortke] SECURITY_API_TOKEN_SECRET_V1 === V2 (identical secret) — token lookup runs twice per invalid token and version rotation is meaningless. Define distinct V1/V2 secrets.';
        if ((string)config('app.env') === 'production') {
            error_log('[SECURITY] ' . $r19msg);
        } else {
            error_log('[Chortke][warning] ' . $r19msg);
        }
    }
}

// FIX-C105 (یافتهٔ ۱۰۵): اعتبارسنجی تجمیعی محیط در بوت — DB_*/REDIS_*/APP_ENV/
// QUEUE_DRIVER قبلاً بدون هیچ بررسی خوانده می‌شدند و مقدار غلط فقط به‌صورت
// خطای runtime میانهٔ درخواست (یا پیش‌فرض بی‌صدای اشتباه) ظاهر می‌شد.
\Core\EnvValidator::validate($env);

// FIX-R15D: نسخهٔ cache-bust استاتیک‌ها — لی‌اوت‌ها/صفحات خطا قبلاً «?v=1.0.0»
// را هاردکد می‌کردند. با تغییرِ asset کافی است این مقدار (یا ASSET_VERSION در
// .env) bump شود تا کش مرورگرها باطل شود.
if (!defined('CHORTKE_ASSET_VER')) {
    // FIX-M3-04: process env first (same precedence contract as env() helper)
    $assetVer = getenv('ASSET_VERSION') ?: ($env['ASSET_VERSION'] ?? null);
    // 🛡️ FIX-S31R3: bump 1.1.0 → 1.1.1 برای باطل‌کردن کشِ audittrail.js
    // (رفع پاپ‌اور «جزئیات رویداد» در /admin/audit-trail — همان سازوکار FIX-R15D).
    define('CHORTKE_ASSET_VER', (is_string($assetVer) && trim($assetVer) !== '') ? trim($assetVer) : '1.1.1');
}

$appKey = secure_key();
// FIX-S19 (پین ردِ کلید پیش‌فرض): مقدار شناخته‌شدهٔ 'default_key' صریحاً و مستقل
// از قواعد عمومی قوت secret رد می‌شود — نه فقط داخل متن استثنا.
// FIX-M1M18: قرارداد قوت secret — طول + قالب hex/base64 + حداقل تنوع کاراکتر
if ($appKey === 'default_key' || empty($appKey) || !is_acceptable_secret($appKey)) {
    if (config('app.env') === 'production') {
        http_response_code(500);
        die('<h1>خطای امنیتی: APP_KEY نامعتبر</h1>');
    }
    throw new Exception('APP_KEY must be >= 32 chars, hex/base64 format, high-entropy, and not "default_key"');
}

$appUrl = (string)config('app.url');
if (empty($appUrl) || !filter_var($appUrl, FILTER_VALIDATE_URL)) {
    throw new Exception('APP_URL missing or invalid');
}

// FIX-M1M18: secretهای جدا باید واقعاً جدا باشند — نه مشترک با APP_KEY
// FIX-S19 (پین حداقل طول رمز): طول ≥۳۲ صریحاً و مستقل از قواعد عمومی
// is_acceptable_secret گیت می‌شود (deep-defense روی مرز bootstrap).
if (!defined('SECURITY_API_TOKEN_SECRET')
    || strlen(SECURITY_API_TOKEN_SECRET) < 32
    || !is_acceptable_secret(SECURITY_API_TOKEN_SECRET)
    || hash_equals($appKey, SECURITY_API_TOKEN_SECRET)) {
    throw new Exception('SECURITY_API_TOKEN_SECRET missing/weak, or shared with APP_KEY');
}

// ── Config & Timezone ──────────────────────────────────────
$config = config();
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Tehran');

// ── Error Configuration ────────────────────────────────────
$isDebug = (bool) config('app.debug', false);
$isProduction = config('app.env', 'production') === 'production';

if ($isDebug && !$isProduction) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
    ini_set('log_errors', '1');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

// ── Container & Service Registration ───────────────────────
$container = Container::getInstance();

// ثبت Session (نیاز فوری برای security)
$container->singleton(\Core\Session::class, fn() => \Core\Session::getInstance());

// ثبت LogService (قبل از providerها)
$container->singleton(\App\Services\LogService::class);

// استفاده از AppServiceProvider واحد
\App\Providers\AppServiceProvider::register($container);

// ثبت EmailDeliveryStore
$container->singleton(\App\Services\EmailDeliveryStore::class);

// Projection Sync Events — search index
// FIX-R36-W1 (بازیابی قرارداد S23-C8 گم‌شده در بازسازی sandbox): فقط رویدادهای
// «با تولیدکنندهٔ زنده» شنوندهٔ projection دارند — ۲۳ نام قدیمی صفر تولیدکننده
// داشتند و حذف شدند (پین رفتاری SearchEventRegistrationRuntimeTest فهرست
// orphanها را قفل کرده: wallet.deposit/withdraw.completed، stringهای
// withdrawal.created/kyc.approved/investment.created، direct_message.*،
// content.created/deleted، crypto_deposit/bank_card/escrow/social_task/
// coupon/kyc/prediction/lottery/investment.deleted و…).
//
// FIX-R36-W2-F (F-A14-01): شکل آرایه از list به map «نامِ ثبت → نامِ کانونیک match()»
// تغییر کرد تا رویدادهای کلاس‌محور (FQCN) هم قابل سیم‌کشی باشند بدون آنکه نامِ
// رشته‌ایِ کانونیک‌شان (که پین orphan آن‌ها را قفل کرده) listener بگیرد. رویدادهای
// زیر همگی «تولیدکنندهٔ زندهٔ» تأییدشده دارند:
//   ticket.created            → TicketCommandService:207
//   prediction.created        → Admin\PredictionController:113
//   prediction.updated        → Admin\PredictionController:278  [F-A14-01 جدید]
//   lottery.created           → LotteryCommandService:149
//   content.approved          → outbox ContentService:234
//   wallet.mutation.completed → FIX-R36-W2-F2 راستی‌آزمایی: ثبتِ outbox این رویداد
//                             GenericEvent بی‌نام است (WalletService:201 بدون
//                             event_name) و publisher آن را با نام 'Core\GenericEvent'
//                             دیسپچ می‌کند — شنوندهٔ زیر فقط وقتی زنده می‌شود که
//                             فرستنده payload['event_name'] بگذارد (CROSS-DOMAIN
//                             یک‌خطی؛ سیم‌کشی/بازو طبق پین S23-C8 حفظ شده است)
//   influencer.profile_updated → VerificationService:128 (FIX-R22-B7)
//   vitrine.listing_created   → CreateVitrineListingJob (dispatch مستقیم + outbox) [F-A14-01 جدید]
//   vitrine.listing_expired   → outbox VitrineListingExpiryJob:75 (deactivate projection) [F-A14-01 جدید]
//   App\Events\WithdrawalCreatedEvent → WithdrawalUserService:413 (outbox, FQCN) [F-A14-01 جدید]
//   App\Events\KYCApprovedEvent       → KYCCommandService:358 (outbox, FQCN) [F-A14-01 جدید]
//   App\Events\InvestmentCreatedEvent → InvestmentCommandService:193 (outbox, FQCN) [F-A14-01 جدید]
// FIX-R36-W2-F2 (راستی‌آزمایی تولیدکننده‌ها): content.deleted صفر تولیدکننده دارد
// (چرخهٔ حیات محتوا فقط approve/reject/publish/suspend است — ContentService مسیر
// delete ندارد) → طبق قرارداد S23-C8 وایر نمی‌شود و بازوی match() هم ندارد؛ پین
// Unit (SearchProjectionWiringArmsTest) این no-op را قفل کرده. همچنین با grep زنده
// تأیید شد که ۱۵ نامِ آرم‌دارِ شنونده — ticket/kyc/escrow/bank_card/coupon/lottery/
// investment/crypto_deposit/social_task.updated، social_task_execution.created/updated،
// deposit.manual_created/approved، ticket_message.created، vitrine.listing_removed —
// هیچ dispatch زنده‌ای ندارند و عمداً unwire ماندند (آرم‌ها برای سیم‌کشی آینده حفظ شده‌اند).
// رویدادهای با تولیدکننده ولی بدون ارزش جستجویی/بدون بازوی match، عمداً وایر
// نشدند (مستند در r36-fix-wave2-F): coupon.created/deleted (projection بی‌مالک،
// coupon.deleted در پین orphan قفل است)، influencer.profile_verified (dispatch
// profile_updated همان لحظه صادر می‌شود)، content.rejected/published،
// social_task.rejected، payment.completed، task.completed (پروجکشن social_task
// با payload ناسازگار)، و کل خانوادهٔ notification.* / auth.* / fraud.*.
$projectionSyncEvents = [
    // string events — ثبت با نامِ رشته‌ایِ خودشان
    'ticket.created'              => 'ticket.created',
    'prediction.created'          => 'prediction.created',
    // FIX-R36-W2-F: producer زندهٔ prediction.updated وایر نشده بود → گذار وضعیت
    // بازی پیش‌بینی هرگز sync نمی‌شد (عین سناریوی تیکتِ بازِ گم‌شدهٔ گزارش).
    'prediction.updated'          => 'prediction.updated',
    'lottery.created'             => 'lottery.created',
    'content.approved'            => 'content.approved',
    // FIX-EV-4 / FIX-S23-C8: تنها رویداد واقعیِ موتاسیون کیف‌پول (WalletService:206)
    'wallet.mutation.completed'   => 'wallet.mutation.completed',
    // FIX-R22-B7 — producer زنده در VerificationService:128؛ بازوی match()
    // داخل SearchProjectionListener از قبل آماده است.
    'influencer.profile_updated'  => 'influencer.profile_updated',
    // FIX-R36-W2-F: چرخهٔ حیات ویترین — ساخت پروجکشن هنگام ایجاد، deactivate هنگام
    // انقضا (payload outbox فقط id/user_id دارد → deactivate با id کافی است).
    'vitrine.listing_created'     => 'vitrine.listing_created',
    'vitrine.listing_expired'     => 'vitrine.listing_expired',
    // FIX-R36-W2-F: رویدادهای کلاس‌محور (FQCN) — کلیدِ ثبت = FQCN، مقدار = نام
    // کانونیکِ نقطه‌ای که match() داخل listener انتظار دارد. FIX-EV-5 در dispatch
    // شنونده‌های ثبت‌شده زیر FQCN را هم اجرا می‌کند؛ نام‌های رشته‌ایِ کانونیک
    // (withdrawal.created/kyc.approved/investment.created) عمداً listener نمی‌گیرند
    // چون پین S23-C8 آن‌ها را orphan قفل کرده است.
    \App\Events\WithdrawalCreatedEvent::class   => 'withdrawal.created',
    \App\Events\KYCApprovedEvent::class         => 'kyc.approved',
    \App\Events\InvestmentCreatedEvent::class   => 'investment.created',
];

// ── Projection Sync Wiring — اتصال رویدادهای دامنه به SearchProjectionListener (CQRS Write→Read) ──
// ریشه‌ی باگ: آرایه‌ی $projectionSyncEvents تعریف شده بود ولی هرگز به EventDispatcher وصل نمی‌شد،
// در نتیجه Read-Model جستجو فقط با اجرای دستیِ `search:backfill` به‌روز می‌شد و رویدادهای زنده گم می‌شدند.
// نکته‌ی کلیدی: dispatcher شنونده را با یک GenericEvent (بدون نامِ رویداد) صدا می‌زند؛ بنابراین نامِ
// دقیقِ رویداد را با closure صریحاً به handle() تزریق می‌کنیم تا match() داخلِ listener درست route کند.
// FIX-R36-W2-F: برای کلیدهای FQCN، نامِ کانونیکِ (سمتِ راست map) به handle() تزریق می‌شود.
// Fail-safe: ثبت رویداد هرگز نباید bootstrap را بشکند (هم‌راستا با ثبت سایر listenerها در AppServiceProvider).
try {
    $searchEventDispatcher = $container->make(\Core\EventDispatcher::class);
    $container->singleton(\App\Services\Search\SearchProjectionListener::class);
    foreach ($projectionSyncEvents as $projectionEvent => $projectionCanonicalName) {
        $searchEventDispatcher->listen(
            (string) $projectionEvent,
            static function (\Core\Event $event) use ($container, $projectionCanonicalName): void {
                $container->make(\App\Services\Search\SearchProjectionListener::class)
                    ->handle($projectionCanonicalName, (array) $event->getData());
            }
        );
    }
} catch (\Throwable $searchWiringEx) {
    // best-effort: همگام‌سازی جستجو غیربحرانی است و نباید boot را متوقف کند.
    if (function_exists('error_log')) {
        error_log('[Chortke] SearchProjectionListener registration failed: ' . $searchWiringEx->getMessage());
    }
}

// CLI Command Registration
$container->singleton(\Core\Console\CliDispatcher::class);
$cli = $container->make(\Core\Console\CliDispatcher::class);
$cli->register('queue:work', \App\Commands\QueueWorkCommand::class, 'Process queue jobs');
$cli->register('outbox:publish', \App\Commands\OutboxPublishCommand::class, 'Publish outbox events');
$cli->register('dlq:work', \App\Commands\DlqWorkCommand::class, 'Process dead-letter queue');
$cli->register('distributed:health', \App\Commands\DistributedHealthCommand::class, 'Distributed systems health check');
$cli->register('simulate:traceable-event', \App\Commands\SimulateTraceableEventCommand::class, 'Simulate a traceable event');
$cli->register('feature:*', \App\Commands\FeatureFlagCommand::class, 'Feature flag management');
$cli->register('idempotency:*', \App\Commands\IdempotencyCommand::class, 'Idempotency key management');
$cli->register('route:audit', \App\Commands\RouteAuditCommand::class, 'Audit routes');
$cli->register('rate-limit:audit', \App\Commands\RateLimitAuditCommand::class, 'Audit rate limits');
// 🛡️ FIX-R80-Q1: پاک‌سازی کلیدهای rl:fw:* برای باتری تست/QA — در production رد می‌شود
$cli->register('qa:clear-rate-limits', \App\Commands\QaClearRateLimitsCommand::class, 'QA: clear fixed-window rate-limit keys (rl:fw:*)');
$cli->register('queue:failed', \App\Commands\QueueFailedCommand::class, 'List failed queue jobs');
$cli->register('system:cleanup', \App\Commands\SystemCleanupCommand::class, 'System cleanup');
$cli->register('escrow:cleanup', \App\Commands\EscrowCleanupCommand::class, 'Cleanup expired escrows');
$cli->register('analytics:warmup', \App\Commands\AnalyticsCacheWarmupCommand::class, 'Warm analytics cache');
$cli->register('search:backfill', \App\Commands\BackfillSearchProjectionCommand::class, 'Backfill search projections');
$cli->register('dlq:retry', \App\Commands\DLQRetryCommand::class, 'Retry DLQ entries');
$cli->register('migration', \App\Commands\MigrationManager::class, 'Run migrations');
// FIX-DB-12/16 (راند ۱۲): preflight read-only داده برای قیود مالی/ارزی —
// exit_code 1 روی یافته (قرارداد FIX-C141) تا CI/استقرار بتواند گیت کند.
$cli->register('migration:preflight', \App\Commands\MigratePreflightCommand::class, 'Read-only preflight: duplicate/orphan/currency audit before constraint migrations');
$cli->register('schedule:run', \App\Commands\ProcessScheduledTasksCommand::class, 'Run scheduled tasks');
$cli->register('withdrawals:review:*', \App\Commands\StuckWithdrawalReviewCommand::class, 'Review stuck withdrawals (scan/auto-fix/list/resolve/dismiss) — FIX-C136: ثبت wildcard هم‌نام با زیر-اکشن‌های run() تا فرمان از CLI قابل دسترس باشد');
$cli->register('scores:decay', \App\Commands\ScoresDecayCommand::class, 'Hourly decay of stale fraud scores via ledger (FIX-X17-deep / FIX-X359)');
$cli->register('scores:rebuild', \App\Commands\ScoresRebuildCommand::class, 'بازسازی پروجکشن user_scores از لجر score_events با سیاست دامنه‌ای (FIX-X358/X359)');
// 🛡️ FIX-R69 (پالایش ۴): بک‌فیل یک‌بارهٔ سیگنال مستقل شهرت (عمر مؤثر +
// تسویهٔ اسکروی سالم) — idempotent؛ exit_code 2 روی شکست جزئی (FIX-C141).
$cli->register('reputation:backfill', \App\Commands\ReputationBackfillCommand::class, 'FIX-R69: backfill independent reputation signals (effective age + healthy escrow settlements)');
$cli->register('settings:migrate-secrets', \App\Commands\SettingsMigrateSecretsCommand::class, 'مهاجرت نرم ردیف‌های plaintext میراثی به پاکت CHBSEC1 (X385)');
$cli->register('tor:update', \App\Commands\UpdateTorExitNodesCommand::class, 'Update Tor exit nodes');
$cli->register('db:analyze', \App\Commands\DatabaseAnalyzerCommand::class, 'Database analysis and health check');
$cli->register('alert-rules:bootstrap', \App\Commands\AlertRulesBootstrapCommand::class, 'Bootstrap alert rules');
// FIX-M23-R2 (یادآوری ②): چرخش/ممیزیِ رمز seed پیش‌فرض «123456» — پیش از production الزامی
$cli->register('security:seed-rotate', \App\Commands\SeedRotateCommand::class, 'Rotate/audit default seed passwords (123456) — check/dry-run/rotate');
// FIX-SECRETROT-4 (باقی‌ماندهٔ چرخش): ممیزی/پاکسازی توکن‌های هرگز-استفاده‌نشدهٔ نسخهٔ
// قدیمی — گام پایانیِ چرخش رمز برای بازنشستگیِ رمز قدیمی از .env
$cli->register('security:token-rotation', \App\Commands\SecurityTokenRotationCommand::class, 'Audit/cleanup stale secret-version API tokens (FIX-SECRETROT-4) — report/--list/--revoke=never-used|dormant|all-stale/--dry-run/--confirm');
// FIX-S9-01 (گزارش بخش ۹): همگام‌سازی سه‌گانهٔ نقش (users.role / role_id / user_roles)
$cli->register('rbac:reconcile-roles', \App\Commands\RbacReconcileCommand::class, 'Reconcile users.role/role_id/user_roles drift (FIX-S9-01) — check/dry-run/--apply');
// 🛡️ T32-1 (باقیماندهٔ بخش ۳۲ — TODO ارجاع FIX-S31-23): بازپخش کرانِ
// audit_spool.jsonl — رکوردهای حسابرسیِ اسپول‌شده در قطعی DB، با اعتبارسنجی
// سخت‌گیرانه و مصرف پیش‌خور اتمیک، به audit_trail برمی‌گردند (حداکثر ۵۰۰ خط
// در هر اجرا؛ --limit=N). کرون: storage/cron/audit-spool-replay.php
$cli->register('audit:spool-replay', \App\Commands\AuditSpoolReplayCommand::class, 'Replay capped audit spool (audit_spool.jsonl) into audit_trail — T32-1');
// 🛡️ FIX-S31RR2-H: هستهٔ نگهداشت Sentry (بلع اضطراری/escalation/pاکسازی/آمار/
// unmute/هشدار سلامت) در زمان‌بند اصلی — پیش‌تر فقط با نصب دستی crontabِ
// storage/cron/sentry-monitor.php اجرا می‌شد (هم‌کلاس شکست FIX-S31-23).
$cli->register('sentry:monitor', \App\Commands\SentryMonitorCommand::class, 'Sentry maintenance tick: emergency ingest, escalations, cleanup, stats, unmute, health alert — S31RR2-H');

// ── FIX-M6-06: Snapshot تضمینی شنوندگان bootstrap (یک‌بار، پس از نهایی‌شدن wiring) ──
// QueueWorker::performMemoryCleanup() پس از «هر» جاب restoreBootstrapState() را
// صدا می‌زند؛ قبلاً هیچ call-site ای snapshotBootstrapState() را صدا نمی‌زد، پس
// restore با آرایهٔ خالی همهٔ شنوندگان ثبت‌شدهٔ bootstrap را پس از اولین جاب پاک
// می‌کرد (dispatch زندهٔ رویدادها در worker طولانی‌عمر از بین می‌رفت). اکنون پس
// از پایان کامل رجیستر providerها + سیم‌کشی projection + ثبت کامندهای CLI، یک
// snapshot قطعی گرفته می‌شود؛ restore یعنی «بازگشت به همین وضعیت» نه پاک‌سازی.
// best-effort: شکست snapshot هرگز بوت را متوقف نمی‌کند (گارد snapshotTaken در
// EventDispatcher هم restore بدون snapshot را no-op می‌کند).
try {
    $container->make(\Core\EventDispatcher::class)->snapshotBootstrapState();
} catch (\Throwable $m6SnapshotEx) {
    if (function_exists('error_log')) {
        error_log('[Chortke] EventDispatcher bootstrap snapshot failed: ' . $m6SnapshotEx->getMessage());
    }
}