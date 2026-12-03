<?php
// ⚠️ FIX-R36-W3 (F-A24b-06): DEPRECATED — کپی دوباره‌ساخته‌شده و stale از
// dev-router.php ریشه. صفر caller (rebuild-runtime.sh:38 روتر ریشه را اجرا می‌کند؛
// docker هم docroot=public دارد) و نسبت به نسخهٔ ریشه دچار drift است (FIX-STATIC-BASEPATH،
// DirectoryIndex و هدرهای no-cache ندارد). R22 حذفش کرده بود؛ recovery snapshot
// برگرداند. حذف این فایل در موج cleanup پیشنهاد شده (منبع حقیقت = روتر ریشه).
// Development router for PHP built-in server with APP_BASE_PATH=/chortke.
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = $uri;
if (str_starts_with($path, '/chortke/')) {
    $path = substr($path, strlen('/chortke'));
} elseif ($path === '/chortke') {
    $path = '/';
}

// 🛡️ FIX-S8-1 (پورت از dev-router.php ریشه — بچ S19): dot-segments و NUL در مسیر رد
// می‌شوند. قبلاً «GET /../.env» از طریق join مسیر ($public.$path) به readfile می‌رسید
// و کل .env (شامل APP_KEY و اعتبار DB) لو می‌رفت. درایور توسعه است ولی گارد هزینه‌ای
// ندارد و هم‌الگوی PathResolver است (ردّ صریح، نه نرمال‌سازی).
if (str_contains($path, '..') || str_contains($path, "\0")) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not Found\n";
    return true;
}

$public = realpath(__DIR__ . '/../public') ?: (__DIR__ . '/../public');
$file = $public . $path;
// FIX-S8-1 (هم‌ترازی با روتر ریشه): فایل‌های .php هرگز به‌صورت استاتیک readfile
// نمی‌شوند — سروِ سورسِ front controller افشای کد بود؛ .php باید از مسیر اجرا برود.
if ($path !== '/' && is_file($file) && !str_ends_with($file, '.php')) {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        default => 'application/octet-stream',
    };
    header('Content-Type: ' . $mime);
    readfile($file);
    return true;
}
require $public . '/index.php';
