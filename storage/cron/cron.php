<?php

declare(strict_types=1);

/**
 * FIX-CRON-B — نقطهٔ ورود legacy کرون (استابِ loud و امن، exit 2)
 * ------------------------------------------------------------------
 * طبق سند FIX-CRON.md (تصمیم چرخهٔ حیات پس از تست CLI واقعی):
 * این اسکریپت قدیمی به CronService حذف‌شده وصل بود (APIهای غایبِ همان نسل) و
 * اجرای موازی‌اش با Kernel = خطر dispatch دوبل.
 * معادل پشتیبانی‌شده:
 *   - زمان‌بندی: `php cron.php` ریشه + تایمرهای systemd (deploy/systemd)
 *   - منطق: کلاس App\Jobs\VerifyCryptoDepositJob (درون همان زمان‌بند)
 * استاب فقط سیگنال تمیزِ قابل‌مانیتورینگ (exit 2) صادر می‌کند؛ هرگز
 * سرویس زنده را فراخوانی نمی‌کند.
 */

if (php_sapi_name() !== 'cli' && !defined('INTERNAL_APP_CRON_TRIGGER')) {
    // گارد وب (هم‌قرارداد با .htaccess: 403 در آپاچی؛ dev-router خودش 404 می‌دهد)
    http_response_code(403);
    die("Access Denied\n");
}

$MESSAGE = <<<'TXT'
این نقطهٔ ورود legacy بازنشده است (FIX-CRON-B).

از نسخهٔ ۲ به بعد، زمان‌بندی کرون به‌صورت متمرکز از هسته انجام می‌شود:
  • زمان‌بندی:  php cron.php   (ریشهٔ پروژه) + تایمرهای systemd در deploy/systemd
  • منطق:       کلاس VerifyCryptoDepositJob  (VerifyCryptoDepositJob در زمان‌بند زنده)
در crontab، خروجِ ۲ این اسکریپت را مانیتور کنید و برچسب legacy را حذف نمایید.
TXT;

fwrite(STDERR, $MESSAGE . PHP_EOL);
exit(2);
