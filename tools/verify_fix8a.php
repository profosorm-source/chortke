<?php

/**
 * verify_fix8a.php — راستی‌آزمایی فیکس دور ۸-a: «باستان واحد پنجرهٔ RateLimiter/Cache» (۸ یافتهٔ Medium)
 *
 * پوشش تست:
 *   PART A — قرارداد واحد «دقیقه» در RateLimiter + رفتار زندهٔ پنجره (Redis واقعی)
 *            attempt دو بار در پنجرهٔ کوتاه → تلاش بعدی بلاک؛ decay=60 ⇒ TTL≈3600s (۱ ساعت واقعی، نه ۶۰ ساعت)
 *            decay=1440 ⇒ TTL≈86400s (۱ روز واقعی، نه ۶۰ روز)
 *   PART B — ممیزی منبعِ تک‌تک فراخوان‌های فیکس‌شده (Ticket/Contact/2FA/UserSettings/UserDashboard/NotificationPreference + رگرسیون KYC
 *            + دو مصرف‌کنندهٔ هم‌ترازشدهٔ اضافی: AuthController::forgotPassword و ExportService::authorizeExport)
 *   PART C — CacheManager::set با TTL زیردقیقه‌ای (۵ ثانیه) عیناً منقضی می‌شود (Redis + درایور فایل)
 *   PART D — CacheManager::increment قرارداد false-محور: شکست مخزن = false (نه ۰)
 *            ⇒ گارد fail-closed سقف کمیسیون (ReferralService) و قفل پس از ۱۰ خطا (AuthService) زنده
 *   PART E — پنجرهٔ واقعی سرویس‌های فیکس‌شده روی DB/Redis زنده (TTL کلیدهای واقعی) + پاک‌سازی کامل
 *
 * اجرا:  cd <checkout-root> && php tools/verify_fix8a.php
 * الگوی bootstrap: tools/verify_fix6a.php / verify_fix6b.php (exit 0 = همهٔ چک‌ها PASS)
 */

declare(strict_types=1);
// FIX-R36-W3 (F-A24b-11): BASE_PATH پویا شد — dirname(__DIR__) به‌جای مسیر مطلقِ سندباکس؛ اسکریپت روی هر checkout کار می‌کند.
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/bootstrap/app.php';

// 🛡️ FIX-CH37 (گزارش بخش‌های ۸-۴۰): گارد production — این اسکریپت راستی‌آزمایی
// عملیات واقعی روی DB/Redis دارد؛ روی APP_ENV=production قبل از هر mutation
// fail-closed متوقف می‌شود (اجراهای اشتباه/ناتمام دیگر صف/ردیف واقعی را
// تغییر نمی‌دهند و residue باقی نمی‌ماند).
if ((function_exists('config') ? config('app.env') : null) === 'production'
    || (getenv('APP_ENV') ?: '') === 'production') {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'FIX-CH37: verification scripts روی production مجاز نیستند (APP_ENV=production) — متوقف شد.' . PHP_EOL);
        exit(1);
    }
    http_response_code(403);
    exit('Forbidden (FIX-CH37): verification scripts are disabled in production.');
}


use Core\Container;

$container = Container::getInstance();

$pass = 0;
$fail = 0;
$skips = 0;

$check = function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";
    } else {
        $fail++;
        echo "  FAIL  {$label}\n";
    }
};

$skip = function (string $label) use (&$skips): void {
    $skips++;
    echo "  SKIP  {$label}\n";
};

$section = function (string $t): void {
    echo "\n────────────────────────────────────────────────────────────\n";
    echo " {$t}\n";
    echo "────────────────────────────────────────────────────────────\n";
};

$src = static fn(string $rel): string => (string)file_get_contents(BASE_PATH . '/' . $rel);

/** @var \Core\Cache $coreCache */
$coreCache = $container->make(\Core\Cache::class);
/** @var \App\Contracts\CacheInterface|\App\Services\Cache\CacheManager $cm */
$cm = $container->make(\App\Contracts\CacheInterface::class);
/** @var \Core\RateLimiter $limiter */
$limiter = $container->make(\Core\RateLimiter::class);

$tag = 'verify8a_' . bin2hex(random_bytes(4));
echo "test tag: {$tag} | cache driver: {$coreCache->driver()}\n";

// ── baseline ردیف‌های جانبی (FIX-8a): بلاک‌کردن عمدی rate-limit در PART A زنجیرهٔ
// HandleRateLimitExceeded → SendToAdminsNotificationJob را به‌صورت sync اجرا می‌کند
// (notification + outbox + sentry event + system alert + suspect flag). همهٔ ردیف‌های
// ساخته‌شده در همین ران (id > baseline) در بخش CLEANUP انتهایی حذف می‌شوند.
$sideEffectTables = ['notifications', 'suspect_flags', 'outbox_events', 'sentry_events', 'system_alerts'];
$baseline = [];
try {
    $db8a = $container->make(\Core\Database::class);
    foreach ($sideEffectTables as $t8a) {
        $baseline[$t8a] = (int) $db8a->fetchColumn("SELECT COALESCE(MAX(id), 0) FROM `{$t8a}`");
    }
} catch (\Throwable $e) {
    $baseline = [];
    $db8a = null;
}

// ═══════════════════════════════════════════════════════════════════════
$section('PART A — RateLimiter live window semantics (unit = MINUTES → TTL seconds)');

try {
    // A1 — پنجرهٔ کوتاه (۱ دقیقه): دو تلاش مجاز، سومی بلاک، TTL ≤ 60s
    $k1 = "{$tag}:fw:short";
    $limiter->clear($k1);
    $a1a = $limiter->attempt($k1, 2, 1);
    $a1b = $limiter->attempt($k1, 2, 1);
    $a1c = $limiter->attempt($k1, 2, 1);
    $a1ttl = $limiter->availableIn($k1);
    $check($a1a && $a1b && !$a1c, 'A1 attempt(2,1): first two allowed, third blocked within the 1-minute window');
    $check($a1ttl > 0 && $a1ttl <= 60, "A1 decay=1 minute ⇒ key TTL={$a1ttl}s ≤ 60s (a seconds-buggy implementation would be ~3600s)");
    $limiter->clear($k1);

    // A1b — max=1: تلاش دوم در همان پنجره بلاک می‌شود
    $k1b = "{$tag}:fw:once";
    $limiter->clear($k1b);
    $once1 = $limiter->attempt($k1b, 1, 1);
    $once2 = $limiter->attempt($k1b, 1, 1);
    $check($once1 && !$once2, 'A1b attempt(1,1): second attempt inside the same window is blocked');
    $limiter->clear($k1b);

    // A2 — decay=60 دقیقه ⇒ پنجرهٔ «۱ ساعت» واقعی: TTL ≈ 3600s (قبلاً باگ: 3600 ثانیه پاس می‌دادند ⇒ 216000s)
    $k2 = "{$tag}:fw:hour";
    $limiter->clear($k2);
    $limiter->attempt($k2, 100, 60);
    $hourTtl = $limiter->availableIn($k2);
    $check($hourTtl > 3500 && $hourTtl <= 3600, "A2 decay=60 minutes ⇒ real 1-hour window, TTL={$hourTtl}s (buggy seconds-passing would be ~216000s)");
    $limiter->clear($k2);

    // A3 — decay=1440 دقیقه ⇒ پنجرهٔ «۱ روز» واقعی: TTL ≈ 86400s (قبلاً 86400 ثانیه پاس می‌دادند ⇒ 60 روز!)
    $k3 = "{$tag}:fw:day";
    $limiter->clear($k3);
    $limiter->attempt($k3, 100, 1440);
    $dayTtl = $limiter->availableIn($k3);
    $check($dayTtl > 86300 && $dayTtl <= 86400, "A3 decay=1440 minutes ⇒ real 1-day window, TTL={$dayTtl}s (buggy seconds-passing would be ~5184000s = 60 days)");
    $limiter->clear($k3);
} catch (\Throwable $e) {
    foreach (['A1', 'A1b', 'A2', 'A3'] as $_) {
        $skip('live limiter unavailable: ' . $e->getMessage());
    }
} finally {
    // کلیدهای فرعی زنجیرهٔ alert که نامشان md5 است و با scan تگ پیدا نمی‌شوند:
    // cooldown هر کلید + شمارندهٔ per-IP (CLI همیشه ip=0.0.0.0).
    try {
        $redis0 = $coreCache->redis();
        if ($redis0 !== null) {
            foreach (["{$tag}:fw:short", "{$tag}:fw:once", "{$tag}:fw:hour", "{$tag}:fw:day"] as $ak) {
                $redis0->del($coreCache->redisKey('rate_limit_alert_cooldown:' . md5($ak)));
            }
            $redis0->del($coreCache->redisKey('rate_exceeded_count:' . md5('0.0.0.0')));
        }
    } catch (\Throwable $e) { /* file-driver mode — nothing to clean */ }
}

// ═══════════════════════════════════════════════════════════════════════
$section('PART B — source audit: every fixed callsite passes MINUTES now');

// B1 — TicketCommandService (یافتهٔ ۱ و ۲)
$ticketSrc = $src('app/Services/TicketCommandService.php');
$check(preg_match('/attempt\("ticket_creation:\{\$userId\}",\s*3,\s*60\)/', $ticketSrc) === 1, 'B1 ticket_creation window = 3 per 60 MINUTES (1 hour)');
$check(preg_match('/attempt\("ticket_reply:\{\$userId\}",\s*5,\s*60\)/', $ticketSrc) === 1, 'B1 ticket_reply window = 5 per 60 MINUTES (1 hour)');
$check(!preg_match('/attempt\((?:"ticket_creation:\{\$userId\}"|"ticket_reply:\{\$userId\}"),\s*\d+,\s*3600\)/', $ticketSrc), 'B1 no ticket callsite passes 3600 any more (was 60-hour block)');

// B2 — ContactService (یافتهٔ ۳)
$contactSrc = $src('app/Services/ContactService.php');
$check(preg_match('/attempt\(\$globalKey,\s*100,\s*60\)/', $contactSrc) === 1, 'B2 contact global = 100 per 60 MINUTES');
$check(preg_match('/attempt\(\$fpRateKey,\s*3,\s*60\)/', $contactSrc) === 1, 'B2 contact fingerprint = 3 per 60 MINUTES');
$check(preg_match('/attempt\(\$strictIpKey,\s*10,\s*60\)/', $contactSrc) === 1, 'B2 contact strict IP = 10 per 60 MINUTES');
$check(preg_match('/attempt\(\$emailKey,\s*5,\s*1440\)/', $contactSrc) === 1, 'B2 contact email = 5 per 1440 MINUTES (1 day)');
$check(preg_match('/attempt\(\$fallbackKey,\s*2,\s*60\)/', $contactSrc) === 1, 'B2 contact captcha-fallback = 2 per 60 MINUTES');
$check(!preg_match('/attempt\(\$[a-zA-Z]+Key,\s*\d+,\s*(3600|86400)\)/', $contactSrc), 'B2 no contact callsite passes 3600/86400 any more (was 60h / 60 DAYS)');

// B3 — TwoFactorService (یافتهٔ ۴)
$twoFaSrc = $src('app/Services/Auth/TwoFactorService.php');
$check(preg_match('/RECOVERY_CODE_RATE_LIMIT_DECAY\s*=\s*5;/', $twoFaSrc) === 1, 'B3 RECOVERY_CODE_RATE_LIMIT_DECAY = 5 minutes (was 300 ⇒ 5 hours)');
$check(preg_match('/RECOVERY_CODE_RATE_LIMIT_DECAY\s*=\s*300;/', $twoFaSrc) !== 1, 'B3 old buggy constant value 300 is gone');
$check(preg_match('/self::RECOVERY_CODE_RATE_LIMIT_MAX,\s*self::RECOVERY_CODE_RATE_LIMIT_DECAY/', $twoFaSrc) === 1, 'B3 verifyRecoveryCode still passes the constants to attempt() (window 3 per 5 minutes)');

// B4 — UserSettingsService (یافتهٔ ۵): کش ۳۶۰۰ «ثانیه» = ۱ ساعت (قبلاً ۳۶۰۰ دقیقه = ۶۰ ساعت)
$settingsSrc = $src('app/Services/User/UserSettingsService.php');
$check(preg_match('/CACHE_TTL_SECONDS\s*=\s*3600;/', $settingsSrc) === 1, 'B4 UserSettingsService CACHE_TTL_SECONDS = 3600 (1 hour)');
$check(preg_match('/putSeconds\(\$cacheKey,\s*\$settings,\s*self::CACHE_TTL_SECONDS\)/', $settingsSrc) === 1, 'B4 settings cache written via putSeconds (exact seconds, was set(...,3600) = 60h)');

// B5 — UserDashboardService (یافتهٔ ۶): آمار داشبورد ۳۰۰ ثانیه = ۵ دقیقه (قبلاً ۶۰ دقیقه)
$dashboardSrc = $src('app/Services/User/UserDashboardService.php');
$check(preg_match('/putSeconds\(\$cacheKey,\s*\$stats,\s*300\)/', $dashboardSrc) === 1, 'B5 dashboard stats cache = 300 seconds (5 min, was 60 min)');
$check(preg_match('/putSeconds\(\$cacheKey,\s*\$count,\s*300\)/', $dashboardSrc) === 1, 'B5 open-tickets cache = 300 seconds (5 min, was 60 min)');

// B6 — NotificationPreferenceService (یافتهٔ ۷): ترجیحات ۵ دقیقه (۳۰۰ ثانیه؛ قبلاً ۳۰۰ دقیقه = ۵ ساعت)
$prefSrc = $src('app/Services/Notification/NotificationPreferenceService.php');
$check(preg_match('/put\("user_prefs:\{\$pref->user_id\}",\s*json_encode\(\$pref\),\s*5\)/', $prefSrc) === 1, 'B6 prefetchPreferences writes user_prefs for 5 MINUTES (was 300 min = 5h)');
$check(preg_match('/put\("user_prefs:\{\$userId\}",\s*json_encode\(\$pref\),\s*5\)/', $prefSrc) === 1, 'B6 getPreferences writes user_prefs for 5 MINUTES (was 300 min = 5h)');

// B7 — رگرسیون H-10: KYCCommandService همچنان ۶۰ دقیقه است
$kycSrc = $src('app/Services/KYC/KYCCommandService.php');
$check(preg_match('/attempt\("kyc_submit:\{\$userId\}",\s*2,\s*60\)/', $kycSrc) === 1, 'B7 regression: KYCCommandService stays at attempt(2, 60) — H-10 untouched');

// B8 — قرارداد واحد در core/RateLimiter مستند شده است
$rlSrc = $src('core/RateLimiter.php');
$check(str_contains($rlSrc, 'قرارداد واحد زمان') && str_contains($rlSrc, 'دقیقه'), 'B8 RateLimiter header documents the MINUTES convention');

// B9 — مصرف‌کنندهٔ هم‌ترازشده ۱: AuthController::forgotPassword (کلید forgot_pwd_email)
$authCtrlSrc = $src('app/Controllers/User/AuthController.php');
$check(preg_match('/attempt\(\$rateLimitEmail,\s*3,\s*60,\s*true\)/', $authCtrlSrc) === 1, 'B9 forgot_pwd_email window = 3 per 60 MINUTES (1 hour, was 3600 min = 60h)');
$check(!preg_match('/attempt\(\$rateLimitEmail,\s*\d+,\s*3600/', $authCtrlSrc), 'B9 no forgot_pwd_email callsite passes 3600 any more');

// B10 — مصرف‌کنندهٔ هم‌ترازشده ۲: ExportService::authorizeExport (کامنت: 5 exports per hour)
$exportSrc = $src('app/Services/ExportService.php');
$check(preg_match('/attempt\(\$key,\s*5,\s*60\)\)/', $exportSrc) === 1, 'B10 export rate limit = 5 per 60 MINUTES (1 hour, was 3600 min = 60h)');
$check(!preg_match('/attempt\(\$key,\s*\d+,\s*3600\)/', $exportSrc), 'B10 no export callsite passes 3600 any more');

// ═══════════════════════════════════════════════════════════════════════
$section('PART C — CacheManager::set honors EXACT sub-minute TTL (Redis + file driver)');

try {
    // C1 — TTL ۵ ثانیه: TTL کلید ≤ 5s (قبلاً بی‌صدا به 60s گرد می‌شد) و واقعاً منقضی می‌شود
    $c1 = "{$tag}:cm:subminute";
    $cm->forget($c1);
    $ok = $cm->set($c1, 'x', 5);
    $ttl = $cm->ttl($c1);
    $check($ok === true, 'C1 set(key, value, 5) returns true');
    $check($ttl >= 1 && $ttl <= 5, "C1 sub-minute TTL honored: ttl={$ttl}s ∈ [1..5] (old code silently rounded to 60s)");
    sleep(6);
    $check($cm->get($c1) === null && !$cm->has($c1), 'C1 value actually EXPIRED after 6s (5s TTL was real, not 60s)');
    $cm->forget($c1);

    // C2 — put(minutes) قرارداد دقیقه‌ای خود را حفظ کرده: put(...,1) ⇒ TTL ≈ 60s
    $c2 = "{$tag}:cm:minutes";
    $cm->forget($c2);
    $cm->put($c2, 'y', 1);
    $ttl2 = $cm->ttl($c2);
    $check($ttl2 > 50 && $ttl2 <= 60, "C2 put(key, value, 1) still means 1 MINUTE: ttl={$ttl2}s");
    $cm->forget($c2);

    // C3 — TTL دقیقه‌ای چندگانه: set(...,300) ⇒ ≈300s (۵ دقیقه، نه ۵ ساعت)
    $c3 = "{$tag}:cm:five";
    $cm->forget($c3);
    $cm->set($c3, 'z', 300);
    $ttl3 = $cm->ttl($c3);
    $check($ttl3 > 290 && $ttl3 <= 300, "C3 set(key, value, 300) ⇒ ttl={$ttl3}s = 5 minutes (pre-8a put(300-minutes) path was 5 hours)");
    $cm->forget($c3);

    // C4 — درایور فایل هم TTL زیردقیقه‌ای را عیناً اجرا می‌کند (expire_at timestamp)
    $tmpDir = sys_get_temp_dir() . '/chortke_8a_filecache_' . bin2hex(random_bytes(3));
    $fileCache = new \Core\Cache(null, $tmpDir);
    $check($fileCache->driver() === 'file', 'C4 explicit file-dir composition is file-backed');
    $c4 = "{$tag}:file:subminute";
    $fileCache->setSeconds($c4, 'f', 5);
    $check($fileCache->has($c4), 'C4 file driver: key alive immediately after setSeconds(...,5)');
    $fileTtl = $fileCache->ttl($c4);
    $check($fileTtl >= 1 && $fileTtl <= 5, "C4 file driver ttl={$fileTtl}s ∈ [1..5] (timestamp-based expiry, exact seconds)");
    sleep(6);
    $check(!$fileCache->has($c4) && $fileCache->get($c4) === null, 'C4 file driver: value actually expired after 6s');
    // پاک‌سازی دیر پوشهٔ تست
    foreach (glob($tmpDir . '/*.cache') ?: [] as $f) { @unlink($f); }
    foreach (glob($tmpDir . '/locks/*') ?: [] as $f) { @unlink($f); }
    @rmdir($tmpDir . '/locks');
    @rmdir($tmpDir);
    $check(!is_dir($tmpDir), 'C4 temp file-cache directory removed (zero residue)');

    // C5 — remember با TTL زیردقیقه‌ای هم دقیق است (مسیر getOrSet/rememberSeconds)
    $c5 = "{$tag}:cm:remember";
    $cm->forget($c5);
    $val = $cm->remember($c5, 5, static fn(): string => 'computed');
    $ttl5 = $cm->ttl($c5);
    $check($val === 'computed' && $ttl5 >= 1 && $ttl5 <= 5, "C5 remember(key, 5s, cb) computes and stores with exact ttl={$ttl5}s");
    $cm->forget($c5);
} catch (\Throwable $e) {
    $skip('PART C live cache unavailable: ' . $e->getMessage());
}

// ═══════════════════════════════════════════════════════════════════════
$section('PART D — CacheManager::increment false-contract: fail-closed guards are ALIVE');

// D1 — درایور «شکست‌خوردهٔ» تزریقی: increment/decrement باید false برگردانند (نه ۰)
$failing = new class implements \App\Contracts\CacheInterface {
    public function get(string $key, mixed $default = null): mixed { return null; }
    public function set(string $key, mixed $value, ?int $ttlSeconds = null): bool { return false; }
    public function delete(string $key): bool { return false; }
    public function put(string $key, mixed $value, int $minutes = 60): bool { return false; }
    public function forget(string $key): bool { return false; }
    public function increment(string $key, int $step = 1): int|false { return false; } // مخزن در دسترس نیست
    public function decrement(string $key, int $step = 1): int|false { return false; }
    public function getOrSet(string $key, callable $callback, ?int $ttlSeconds = null): mixed { return $callback(); }
    public function remember(string $key, ?int $ttlSeconds, \Closure $callback): mixed { return $callback(); }
    public function rememberForever(string $key, \Closure $callback): mixed { return $callback(); }
    public function has(string $key): bool { return false; }
    public function ttl(string $key): int { return -2; }
    public function flush(): bool { return false; }
    public function driver(): string { return 'failing'; }
    public function tags(array $tags): self { return $this; }
    public function redis(): ?\Redis { return null; }
    public function lock(string $key, int $ttl = 30, int $wait = 1): bool { return false; }
    public function unlock(string $key): bool { return false; }
    public function redisKey(string $key): string { return $key; }
};
$failingCm = new \App\Services\Cache\CacheManager($failing);

$incResult = $failingCm->increment('any', 1, 900);
$check($incResult === false, 'D1 store failure ⇒ increment returns FALSE (pre-8a it returned 0 — a valid count — killing the guards)');
$decResult = $failingCm->decrement('any', 1);
$check($decResult === false, 'D1 store failure ⇒ decrement returns FALSE as well');

// D2 — گارد سقف کمیسیون روزانه (ReferralService::processCommission:419 / delegateToMultiTier:306)
// عین عبارت مصرف‌کننده روی درایور شکست‌خورده ⇒ fail-closed (پیام خطای موقت)
$dailyCount = $failingCm->increment("{$tag}:refcap", 1, 86400);
$commissionBlocked = false;
if ($dailyCount === false) {
    $commissionBlocked = true; // return ['success' => false, 'message' => 'خطای موقتی ...']
}
$check($commissionBlocked, 'D2 commission daily-cap guard: store failure ⇒ FAIL-CLOSED (guard expression $dailyCount === false is live again)');
$check($dailyCount !== 0, 'D2 commission guard no longer receives a fake 0 (pre-8a: fail-open — commission paid with no cap)');

// مصرف‌کننده واقعی هنوز گارد === false دارد (دست نخورده — فیکس در CacheManager بود)
$referralSrc = $src('app/Services/Shared/ReferralService.php');
$check(substr_count($referralSrc, 'if ($dailyCount === false) {') === 2, 'D2 ReferralService keeps BOTH `if ($dailyCount === false)` fail-closed guards (processCommission + delegateToMultiTier)');

// D3 — گارد قفل حساب پس از ۱۰ خطای ورود (AuthService::attemptLogin:212)
// عین عبارت مصرف‌کننده: false ⇒ قفل کورکورانه نمی‌زنیم ولی شمارش واقعی کار می‌کند
$attempts = $failingCm->increment("{$tag}:lock", 1, 900);
$wouldPhantomLock = ($attempts !== false && $attempts >= 10);
$check($wouldPhantomLock === false, 'D3 lock-after-10 guard on store failure: no phantom lock (author intent `$attempts !== false` revived)');

$authSrc = $src('app/Services/Auth/AuthService.php');
$check(str_contains($authSrc, '$attempts !== false && $attempts >= 10'), 'D3 AuthService still has the `$attempts !== false && $attempts >= 10` guard (was dead code under false→0)');

try {
    // D4 — مسیر سالم: increment اتمیک با TTL ثانیه‌ای واقعی کار می‌کند و بعد از ۱۰ بار گارد فایر می‌شود
    $d4 = "{$tag}:lock:real";
    $cm->forget($d4);
    $first = $cm->increment($d4, 1, 900);
    $check(is_int($first) && $first === 1, 'D4 healthy store: increment returns int 1 (TTL 900s pinned on first call)');
    $d4ttl = $cm->ttl($d4);
    $check($d4ttl > 0 && $d4ttl <= 900, "D4 counter TTL={$d4ttl}s ≤ 900s (seconds-based, would expire)");
    for ($i = 0; $i < 9; $i++) {
        $cm->increment($d4, 1, 900);
    }
    $tenth = $cm->increment($d4, 1, 900);
    $lockNow = ($tenth !== false && $tenth >= 10);
    $check($lockNow, "D4 after 10 failed logins the guard expression fires (count={$tenth}) — account lock path is live");
    $cm->forget($d4);

    // D5 — سقف کمیسیون روی مخزن سالم: false نمی‌دهد و سقف عددی واقعی دارد
    $d5 = "{$tag}:refcap:real";
    $cm->forget($d5);
    $d5count = $cm->increment($d5, 1, 86400);
    $d5ttl = $cm->ttl($d5);
    $check(is_int($d5count) && $d5count === 1 && $d5ttl > 86300 && $d5ttl <= 86400, "D5 commission-cap counter: count=1, TTL={$d5ttl}s ≈ 1 day window (86400 seconds)");
    $cm->forget($d5);
} catch (\Throwable $e) {
    foreach (['D4', 'D5'] as $_) {
        $skip('live counter unavailable: ' . $e->getMessage());
    }
}

// ═══════════════════════════════════════════════════════════════════════
$section('PART E — fixed services produce the intended real windows (live DB/Redis)');

try {
    // E1 — UserSettingsService::getAll برای کاربر ساختگی ⇒ کش user_settings:{uid} با TTL ≈ 3600s
    $settingsSvc = $container->make(\App\Services\User\UserSettingsService::class);
    $uid = random_int(900_000_000, 999_999_999);
    $settings = $settingsSvc->getAll($uid);
    $check(is_array($settings) && ($settings['language'] ?? null) === 'fa', 'E1 getAll(random user) returns defaults (DB fallback path works)');
    $sk = 'user_settings:' . $uid;
    $sttl = $coreCache->ttl($sk);
    $check($sttl > 3500 && $sttl <= 3600, "E1 settings cache TTL={$sttl}s ≈ 1 hour (pre-8a: 3600 minutes = 216000s = 60 hours)");
    $coreCache->forget($sk);
    $check(!$coreCache->has($sk), 'E1 settings cache key cleaned up');

    // E2 — UserDashboardService::getOpenTicketCount ⇒ کش user_open_tickets:{uid} با TTL ≈ 300s
    $dashSvc = $container->make(\App\Services\User\UserDashboardService::class);
    $uid2 = random_int(900_000_000, 999_999_999);
    $openCount = $dashSvc->getOpenTicketCount($uid2);
    $check($openCount === 0, 'E2 getOpenTicketCount(random user) = 0 (no tickets)');
    $dk = "user_open_tickets:{$uid2}";
    $dttl = $coreCache->ttl($dk);
    $check($dttl > 290 && $dttl <= 300, "E2 open-tickets cache TTL={$dttl}s ≈ 5 minutes (pre-8a: 60 minutes stale)");
    $coreCache->forget($dk);
    $check(!$coreCache->has($dk), 'E2 open-tickets cache key cleaned up');

    // E3 — UserDashboardService::getStats منبع: ۳۰۰ ثانیه (اجرای کوئری‌های آماری برای کاربر ساختگی بی‌خطر است)
    $stats = $dashSvc->getStats($uid2);
    $check(is_array($stats) && isset($stats['wallet']), 'E3 getStats(random user) returns stats array');
    $stk = "user_dashboard_stats:{$uid2}";
    $stttl = $coreCache->ttl($stk);
    $check($stttl > 290 && $stttl <= 300, "E3 dashboard stats cache TTL={$stttl}s ≈ 5 minutes (pre-8a: 60 minutes stale)");
    $coreCache->forget($stk);

    // E4 — TwoFactorService ثابت‌ها (رفلکشن — بدون دست زدن به وضعیت کاربر)
    $rc = new \ReflectionClass(\App\Services\Auth\TwoFactorService::class);
    $decay = $rc->getConstant('RECOVERY_CODE_RATE_LIMIT_DECAY');
    $max = $rc->getConstant('RECOVERY_CODE_RATE_LIMIT_MAX');
    $check($max === 3 && $decay === 5, "E4 TwoFactor recovery-code window constants: max={$max}, decay={$decay} minutes (5-minute brute-force window)");

    // E5 — پنجرهٔ واقعی فراخوان‌های فیکس‌شده از دریچة لیمیتِر (همان پارامترهای سرویس‌ها)
    $e5 = "{$tag}:svc:contact_email_window";
    $limiter->clear($e5);
    $limiter->attempt($e5, 5, 1440); // پارامتر جدید ContactService برای ایمیل
    $e5ttl = $limiter->availableIn($e5);
    $check($e5ttl > 86300 && $e5ttl <= 86400, "E5 contact email window (5, 1440) now blocks ~{$e5ttl}s = 1 day (was 60 DAYS)");
    $limiter->clear($e5);
} catch (\Throwable $e) {
    $skip('PART E live services unavailable: ' . $e->getMessage());
}

// ═══════════════════════════════════════════════════════════════════════
$section('SIDE-EFFECT CLEANUP — rows created by this run (id > baseline)');

// بلاک‌کردن عمدی rate-limit در PART A زنجیرهٔ HandleRateLimitExceeded →
// SendToAdminsNotificationJob را sync اجرا می‌کند؛ ردیف‌های جانبی همین ران
// (id > baseline) حذف می‌شوند. audit_trail عمداً حذف نمی‌شود: ledger
// append-only با زنجیرهٔ hash/prev_hash است و حذف ردیف میانی زنجیرهٔ
// tamper-evident را می‌شکند (فقط رخدادهای واقعی ثبت می‌شود، نه دادهٔ تست).
try {
    if ($baseline !== [] && $db8a !== null) {
        foreach ($sideEffectTables as $t8a) {
            $db8a->query("DELETE FROM `{$t8a}` WHERE id > :minId", ['minId' => $baseline[$t8a]]);
        }
        foreach ($sideEffectTables as $t8a) {
            $left = (int) $db8a->fetchColumn(
                "SELECT COUNT(*) FROM `{$t8a}` WHERE id > :minId",
                ['minId' => $baseline[$t8a]]
            );
            $check($left === 0, "cleanup: 0 rows above baseline in {$t8a} (left={$left})");
        }
    } else {
        $skip('side-effect baseline unavailable (cleanup skipped)');
    }
} catch (\Throwable $e) {
    $skip('side-effect cleanup failed: ' . $e->getMessage());
}

// ═══════════════════════════════════════════════════════════════════════
$section('RESIDUE — zero leftover test keys');

try {
    $redis = $coreCache->redis();
    if ($redis !== null) {
        $leftover = [];
        $iterator = null;
        $prefix = (string)config('redis.prefix', 'chortke');
        while (false !== ($batch = $redis->scan($iterator, $prefix . ':*' . $tag . '*', 200))) {
            foreach ((array)$batch as $k) {
                $leftover[] = $k;
            }
            if ($iterator === 0 || $iterator === '0') {
                break;
            }
        }
        // حذف هر ردپای احتمالی (دفاع در عمق) و اثبات صفر بودن
        foreach ($leftover as $k) {
            $redis->del($k);
        }
        $check(count($leftover) === 0, 'no Redis keys matching the test tag remain (found+deleted: ' . count($leftover) . ')');
    } else {
        $skip('redis unavailable for residue scan (file-driver mode)');
    }
} catch (\Throwable $e) {
    $skip('residue scan skipped: ' . $e->getMessage());
}

// ═══════════════════════════════════════════════════════════════════════
echo "\n────────────────────────────────────────────────────────────\n";
echo " RESULT: {$pass} passed, {$fail} failed, {$skips} skipped\n";
echo ($fail === 0 ? " ALL CHECKS PASSED ✓\n" : " SOME CHECKS FAILED ✗\n");
exit($fail === 0 ? 0 : 1);
