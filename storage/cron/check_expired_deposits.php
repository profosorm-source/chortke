<?php
/**
 * [DEPRECATED] check_expired_deposits.php
 *
 * FIX-CRON-E: این اسکریپت legacy بازنشسته شده و دیگر اجرا نمی‌شود.
 *
 * علت: به متدهای حذف‌شدهٔ App\Services\CronService قدیمی (getExpiredCryptoDeposits) وصل بود.
 *
 * معادل پشتیبانی‌شده: Kernel job: crypto_verify
 * این وظایف از طریق php cron.php (ریشهٔ پروژه) و تایر systemd /
 * صف queue به‌صورت متمرکز اجرا می‌شوند — نه با crontab مجزا.
 * مستندات: docs/VERIFICATION-PARALLEL-PATHS-FA.md
 */

// ─── CLI-only guard ───────────────────────────────────────────────────────────
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Access denied: این اسکریپت فقط از طریق CLI قابل اجرا است.');
}
// ─────────────────────────────────────────────────────────────────────────────

fwrite(STDERR, "[DEPRECATED] check_expired_deposits.php بازنشسته شده است.\n");
fwrite(STDERR, "علت: به متدهای حذف‌شدهٔ App\Services\CronService قدیمی (getExpiredCryptoDeposits) وصل بود.\n");
fwrite(STDERR, "معادل پشتیبانی‌شده: Kernel job: crypto_verify\n");
fwrite(STDERR, "exit code 2 = retired (distinguishable in crontab monitoring).\n");
exit(2);
