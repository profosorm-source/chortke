<?php

declare(strict_types=1);

/**
 * dev-router.php — روتر سرور توسعهٔ PHP built-in چرتکه
 *
 * استفاده:
 *     php -S 127.0.0.1:8090 dev-router.php
 *
 * قراردادهای قفل‌شده (S8EntryPointGuardsTest + HealthEndpointsTest):
 *
 *  ۱) گارد dot-segment (FIX-S8-1): مسیرهای traversal («/../.env»، «/./x»،
 *     فرم‌های URL-encoded مثل %2e%2e و جداساز backslash) هرگز به فایل‌سیستم
 *     یا front controller نمی‌رسند — 404 صریح. اثبات اجراییِ قبل از فیکس:
 *     «GET /../.env» = 200 با محتوای کامل .env روی built-in server بی‌گارد.
 *
 *  ۲) فایل استاتیک واقعی فقط از public/ سرو می‌شود — هم با پیشوند base-path
 *     (APP_BASE_PATH=/chortke) و هم بدون آن (هم‌تراز nginx؛ bring-up: بدون
 *     این، CSS/JS/فونت‌ها در مرورگر ۲۰۰-خالی با text/html می‌گرفتند).
 *     فایل‌های خارج از public/ (حتی اگر در docrootِ ریشه موجود باشند) هرگز
 *     مستقیم سرو نمی‌شوند.
 *
 *  ۳) هر چیز دیگر به front controller (public/index.php) می‌رود تا مسیرهای
 *     اپ (health/metrics/…، کنترلرها) و هدر early X-Correlation-ID (FIX-S8-2)
 *     طبق معماری اپ پاسخ داده شوند.
 */

// ── ۱) گارد dot-segment — خام + decoded + backslash ──────────────────
$requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)(parse_url($requestUri, PHP_URL_PATH) ?: '/');
$decodedPath = rawurldecode($path);

foreach ([$path, $decodedPath] as $candidate) {
    if (preg_match('#(?:^|/)\.\.?(?:/|$)#', $candidate) === 1 || str_contains($candidate, '\\')) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Not Found\n");
    }
}

// ── ۲) فایل استاتیک فقط از public/ (با و بدون base-path) ─────────────
$publicDir = __DIR__ . '/public';
$publicReal = realpath($publicDir);
if ($publicReal === false) {
    http_response_code(500);
    exit("public/ directory missing\n");
}

// APP_BASE_PATH از process-env یا فایل .env (env() helper هنوز boot نشده)
$basePath = rtrim((string)getenv('APP_BASE_PATH'), '/');
if ($basePath === '' && is_file(__DIR__ . '/.env')) {
    $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($envLines)) {
        foreach ($envLines as $line) {
            if (preg_match('/^APP_BASE_PATH\s*=\s*(\S*)$/', trim($line), $m) === 1) {
                $basePath = rtrim($m[1], '/');
                break;
            }
        }
    }
}

$candidates = [];
$rel = $path;
if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
    $rel = substr($path, strlen($basePath));
}
$candidates[] = ltrim($rel, '/');
$candidates[] = ltrim($path, '/');

foreach (array_unique($candidates) as $relative) {
    if ($relative === '') {
        continue;
    }
    // FIX-R44: دایرکتوری‌ دارای index.php (مثل /install/ → public/install/index.php)
    // نیز سرو می‌شود — قبلاً «/install/» به front controller می‌رفت و 404 می‌گرفت؛
    // نصب‌کنندهٔ واقعی (public/install/index.php) عملاً از سرور توسعه دسترس‌ناپذیر بود.
    $file = null;
    foreach ([rtrim($relative, '/'), rtrim($relative, '/') . '/index.php'] as $tp) {
        if ($tp === '') {
            continue;
        }
        $f = realpath($publicDir . '/' . $tp);
        if ($f !== false
            && is_file($f)
            && str_starts_with($f, $publicReal . DIRECTORY_SEPARATOR)) {
            $file = $f;
            break;
        }
    }
    if ($file === null) {
        continue;
    }

    // FIX-R44: فایل‌های PHP هرگز به‌صورت استاتیک سرو نمی‌شوند (افشای سورس!) —
    // اجرا با require (نصب‌کنندهٔ مستقل public/install/index.php و مشابه).
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if ($extension === 'php') {
        // مسیر اسکریپت را برای خودِ اسکریپت شفاف کنیم
        $_SERVER['SCRIPT_FILENAME'] = $file;
        chdir(dirname($file));
        require $file;
        exit;
    }

    // سرو با MIME صحیح (built-in server با docroot ریشه، خودش MIME درست نمی‌دهد)
    $mime = match ($extension) {
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'application/javascript; charset=utf-8',
        'mjs'   => 'application/javascript; charset=utf-8',
        'json'  => 'application/json; charset=utf-8',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'gif'   => 'image/gif',
        'webp'  => 'image/webp',
        'ico'   => 'image/x-icon',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'otf'   => 'font/otf',
        'eot'   => 'application/vnd.ms-fontobject',
        'txt'   => 'text/plain; charset=utf-8',
        'xml'   => 'application/xml; charset=utf-8',
        'pdf'   => 'application/pdf',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        default => 'application/octet-stream',
    };

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($file));
    header('Cache-Control: public, max-age=3600');
    readfile($file);
    exit;
}

// ── ۳) front controller ───────────────────────────────────────────────

// هم‌ترازسازی با قرارداد استقرار production: با router در ریشه، built-in
// server مقدار SCRIPT_NAME/PHP_SELF را برابر «مسیر درخواست» می‌گذارد (مثلاً
// /health/live) و Request::parseUri در نبود APP_BASE_PATH از dirname همان
// یک basePath ساختگی می‌سازد (/health) و پیشوند را به‌اشتباه می‌بُرد —
// مسیرهای چندبخشی مثل /health/live به /live تبدیل و 404 می‌شدند. در
// production (nginx/Apache با docroot=public) این متغیرها همیشه
// «/index.php» هستند؛ روترِ توسعه نیز همان قرارداد را برقرار می‌کند.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $publicReal . '/index.php';

require __DIR__ . '/public/index.php';
