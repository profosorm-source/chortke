<?php

declare(strict_types=1);

define('PHPUNIT_RUNNING', true);

/*
| FIX-YAFTE1 (یافته ۱ — رگرسیون FIX-M1M18):
| کلیدهای تست قبلی ('testing-app-key-32-characters-long!!' و
| 'testing-security-token-secret-32!!') از is_acceptable_secret() رد
| می‌شوند (کاراکتر '!' خارج از charset hex/base64 است) → bootstrap/app.php
| در boot کرش می‌کرد و کل سوئیت تست بلاک بود.
| رفع ریشه‌ای (بدون راه‌ میان‌بر): ثابت‌های کانونیکال با قالب hex-64 و
| آنتروپی بالا — تک منبع حقیقت برای bootstrap، phpunit.runtime.xml و
| همهٔ تست‌هایی که app.key را restore می‌کنند.
*/
if (!defined('CHORTKE_TEST_APP_KEY')) {
    define('CHORTKE_TEST_APP_KEY', '5e8c2a9f4d7b1e6c3a0f8d2b4e6c9a1f7d3b5e8c2a4f6d8b0e2c7a9f1d3b5e8c4a6f');
}
if (!defined('CHORTKE_TEST_API_TOKEN_SECRET')) {
    define('CHORTKE_TEST_API_TOKEN_SECRET', '2b7e4d9c1f6a8d3b5c7e9a1f4d6b8e2c7a9d1f3b5e7c9a2d4f6b8e1c3a5d7f9b');
}
/*
| FIX-PRE-2 (routing — آلودگی خروجی بوت در تست):
| بوتِ تست فقط secretِ legacy را تعریف می‌کرد؛ bootstrap/app.php (FIX-M11-R22-20)
| هر دو نسخهٔ V1/V2 را به همان مقدارِ legacy fallback می‌کرد و هشدار
| «SECURITY_API_TOKEN_SECRET_V1 === V2» را error_log می‌زد. در کلونِ تازه
| storage/logs وجود ندارد (gitignore: *) → sinkِ error_logِ phpunit.xml
| غیرقابل‌نوشتن می‌شود و PHP پیام را روی stdout می‌ریزد → PHPUnit با
| beStrictAboutOutputDuringTests تستِ جدا-پروسه‌ای S11RouteWiringSecurityTest
| را به‌عنوان Exception شمرده و ۵/۵ تست routing خطا می‌دادند.
| ریشه‌ای: تعریف V1/V2 متمایزِ hex-64 در محیط تست — همان توصیهٔ خودِ هشدار
| ("Define distinct V1/V2 secrets") و همانندِ محیط پروداکشن سالم.
*/
if (!defined('CHORTKE_TEST_API_TOKEN_SECRET_V1')) {
    define('CHORTKE_TEST_API_TOKEN_SECRET_V1', 'd78f0c52d773792c4f2d14c149dce92767cdf53e15da8d269cc21c1ca82f129a');
}
if (!defined('CHORTKE_TEST_API_TOKEN_SECRET_V2')) {
    define('CHORTKE_TEST_API_TOKEN_SECRET_V2', 'fe24adf33557c393cc84647eac5d95f9f3d523bb0d09ff365c649163677b4178');
}

// Tests must be self-contained and must never depend on a real .env file.
// Runtime configuration is injected here instead of committing credentials.
$GLOBALS['env'] = [
    'APP_NAME' => 'Chortke Test',
    'APP_ENV' => 'testing',
    'APP_DEBUG' => 'true',
    'APP_URL' => 'http://127.0.0.1:8090',
    'APP_BASE_PATH' => '',
    'APP_KEY' => CHORTKE_TEST_APP_KEY,
    'SECURITY_API_TOKEN_SECRET' => CHORTKE_TEST_API_TOKEN_SECRET,
    // FIX-PRE-2: نسخه‌های متمایز — هشدارِ V1===V2 دیگر در بوتِ تست شلیق نمی‌شود
    'SECURITY_API_TOKEN_SECRET_V1' => CHORTKE_TEST_API_TOKEN_SECRET_V1,
    'SECURITY_API_TOKEN_SECRET_V2' => CHORTKE_TEST_API_TOKEN_SECRET_V2,
    'APP_TIMEZONE' => 'Asia/Tehran',
    'DB_DRIVER' => 'mysql',
    'DB_HOST' => getenv('CHORTKE_TEST_DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('CHORTKE_TEST_DB_PORT') ?: '3306',
    'DB_NAME' => getenv('CHORTKE_TEST_DB_NAME') ?: 'chortk',
    'DB_USER' => getenv('CHORTKE_TEST_DB_USER') ?: 'root',
    'DB_PASS' => getenv('CHORTKE_TEST_DB_PASS') !== false ? (string)getenv('CHORTKE_TEST_DB_PASS') : '',
    'REDIS_ENABLED' => 'true',
    'REDIS_HOST' => getenv('CHORTKE_TEST_REDIS_HOST') ?: '127.0.0.1',
    'REDIS_PORT' => getenv('CHORTKE_TEST_REDIS_PORT') ?: '6379',
    'REDIS_PASSWORD' => getenv('CHORTKE_TEST_REDIS_PASSWORD') !== false ? (string)getenv('CHORTKE_TEST_REDIS_PASSWORD') : '',
    'REDIS_TIMEOUT' => getenv('CHORTKE_TEST_REDIS_TIMEOUT') ?: '0.5',
    'SESSION_DRIVER' => 'file',
    'SESSION_FALLBACK_STORAGE' => 'file',
    /*
    | FIX-YAFTE22 (بستهٔ ۳ — آلودگی ترتیبی ۹ شکست Queue در ران کامل):
    | گیت حافظهٔ QueueWorker::work() قرارداد مطلقِ دیمنِ تحتِ سوپروایزر است
    | (پیش‌فرض 128MB؛ خروج تمیز قبل از OOM تا سوپروایزر ری‌استارت کند).
    | اما پروسهٔ میزبان PHPUnit از میانهٔ سوئیت (پس از ~۲۵۰۰ تست) به
    | ~130MB حافظهٔ واقعی می‌رسد (اندازه‌گیری مستقیم: 130.5MB) و همان گیت،
    | work() درون-پروسه‌ای را به no-op خاموش (processed=0/failed=0) تبدیل
    | می‌کرد — ۹ شکستِ فقط-در-ران-کامل. آستانهٔ فوق فقط برای «استقرارِ
    | پروسهٔ تست» تعریف می‌شود (php.ini تست: memory_limit=1G سد واقعی است)؛
    | دیمن‌های پروداکشن بی‌تغییر روی 128MB پیش‌فرض می‌مانند. تست‌های pin:
    | QueueWorkerMemoryGuardRuntimeTest + setUp دو فایل Queue موجود.
    */
    'QUEUE_MEMORY_LIMIT_MB' => getenv('CHORTKE_TEST_QUEUE_MEMORY_LIMIT_MB') ?: '512',
];

// Child CLI commands spawned by integration tests must receive the same
// non-secret test configuration as the parent PHPUnit process.
foreach ($GLOBALS['env'] as $key => $value) {
    putenv($key . '=' . (string)$value);
}

// Disable session sending in CLI — but only if PHP hasn't already emitted
// any output (headers_sent() is the canonical guard, and PHP 8.4 also
// deprecated disabling session.use_only_cookies at runtime, so we just skip
// it when the runtime won't accept the change anyway).
if (!headers_sent()) {
    @ini_set('session.use_cookies', '0');
}

/*
| FIX-PRE-2 (بخش دوم — sinkِ error_log):
| phpunit*.xml مقدار error_log را به storage/logs/phpunit-error.log ست می‌کند؛
| اما storage/logs در کلونِ تازه هرگز وجود ندارد (storage/.gitignore = «*»).
| وقتی sink قابل‌نوشتن نیست، PHP خروجیِ error_log را روی stdout می‌ریزد و
| beStrictAboutOutputDuringTests هر گزارهٔ خط/هشدار بوت را به خطای تست تبدیل
| می‌کند (اثبات: S11RouteWiringSecurityTest ۵/۵ خطا فقط به همین دلیل).
| دفاع لایه‌ای: ایجاد دایرکتوری sink قبل از بوتِ اپ؛ برای هر هشدار/نوتیسِ
| آیندهٔ بوت هم مصون می‌کند، نه فقط هشدار V1/V2.
*/
if (PHP_SAPI === 'cli' && PHPUNIT_RUNNING) {
    $preLogsDir = dirname(__DIR__) . '/storage/logs';
    if (!is_dir($preLogsDir)) {
        @mkdir($preLogsDir, 0775, true);
    }
    $preSink = (string) ini_get('error_log');
    if ($preSink !== '' && !in_array(strtolower($preSink), ['syslog', 'stderr', 'stdout'], true)) {
        $preSinkAbs = $preSink;
        if ($preSinkAbs !== '' && ($preSinkAbs[0] ?? '') !== '/' && !preg_match('#^[a-zA-Z]:[\\/]#', $preSinkAbs)) {
            $preSinkAbs = getcwd() . DIRECTORY_SEPARATOR . $preSinkAbs;
        }
        if ($preSinkAbs !== '' && is_dir(dirname($preSinkAbs))) {
            @touch($preSinkAbs);
        }
    }
}

// Bootstrap app.php
require_once dirname(__DIR__) . '/bootstrap/app.php';

// Pin mandatory test runtime configuration in the config override layer as well
// as process env. PHPUnit process-isolation and random ordering must not depend
// on a previously loaded config file or on mutable global config caches.
config_set('app.env', 'testing');
config_set('app.key', (string)$GLOBALS['env']['APP_KEY']);
config_set('app.url', (string)$GLOBALS['env']['APP_URL']);

// FIX-R15D: چرخش اندازه‌محورِ phpunit-error.log — همان الگوی mail.log
// (FIX-R14: rename به .1 روی سقف ۵ مگابایت). این فایل sinkِ ini_set('error_log')
// در phpunit*.xml است و توسط خود PHP نوشته می‌شود؛ پس چرخش در شات‌داونِ
// پروسهٔ تست انجام می‌شود. گارد: فقط sink داخل BASE_PATH چرخانده می‌شود
// (بعضی تست‌ها error_log را به sys_get_temp_dir هدایت می‌کنند — خارج از پروژه).
(function (): void {
    $configured = (string) ini_get('error_log');
    if ($configured === '' || in_array(strtolower($configured), ['syslog', 'stderr', 'stdout'], true)) {
        return;
    }
    $logFile = $configured;
    $isAbsolute = $logFile[0] === '/' || preg_match('#^[a-zA-Z]:[\\\\/]#', $logFile) === 1;
    if (!$isAbsolute) {
        $logFile = getcwd() . DIRECTORY_SEPARATOR . $logFile;
    }
    $basePath = dirname(__DIR__);
    if (realpath(dirname($logFile)) === false || !str_starts_with(realpath(dirname($logFile)), $basePath)) {
        return; // sink بیرون از پروژه — مسئولیت تستِ خودش
    }
    register_shutdown_function(static function () use ($logFile): void {
        clearstatcache(true, $logFile);
        $size = @filesize($logFile);
        if (is_int($size) && $size > 5 * 1024 * 1024) {
            if (!@rename($logFile, $logFile . '.1')) {
                error_log('[Chortke] phpunit-error.log rotation failed (size=' . $size . ')');
            }
        }
    });
})();
