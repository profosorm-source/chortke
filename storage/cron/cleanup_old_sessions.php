<?php

declare(strict_types=1);

/**
 * FIX-CRON-B — نقطهٔ ورود legacy پاک‌سازی نشست‌ها (استابِ loud و امن، exit 2)
 * ------------------------------------------------------------------
 * طبق سند FIX-CRON.md: این مسیر قدیمی به API حذف‌شدهٔ نسل قبل وصل بود و
 * با Kernel = خطر dispatch دوبل. بک‌اند زندهٔ نشست‌ها همان
 * RedisSessionHandler است و GC آن توسط زمان‌بند مرکزی انجام می‌شود:
 *   • معادل پشتیبانی‌شده: Kernel::session_file_gc و Kernel::cleanup_sessions
 *     (زمان‌بندی: php cron.php ریشه + تایمرهای systemd)
 * استاب فقط سیگنال تمیزِ قابل‌مانیتورینگ (exit 2) صادر می‌کند؛ هرگز
 * سرویس زنده (RedisSessionHandler / دیتابیس) را مستقیم فراخوانی نمی‌کند.
 */

if (php_sapi_name() !== 'cli' && !defined('INTERNAL_APP_CRON_TRIGGER')) {
    // گارد وب (هم‌قرارداد با .htaccess: 403 در آپاچی؛ dev-router خودش 404 می‌دهد)
    http_response_code(403);
    die("Access Denied\n");
}

$MESSAGE = <<<'TXT'
این نقطهٔ ورود legacy بازنشده است (FIX-CRON-B).

پاک‌سازی نشست‌ها در معماری جاری متمرکز است؛ بک‌اند زندهٔ نشست‌ها RedisSessionHandler است:
  • زمان‌بندی:  php cron.php   (ریشهٔ پروژه) + تایمرهای systemd در deploy/systemd
  • منطق:       Kernel::session_file_gc و Kernel::cleanup_sessions
در crontab، خروجِ ۲ این اسکریپت را مانیتور کنید و برچسب legacy را حذف نمایید.
TXT;

fwrite(STDERR, $MESSAGE . PHP_EOL);
exit(2);
