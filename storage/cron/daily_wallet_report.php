<?php
/**
 * [DEPRECATED] daily_wallet_report.php
 *
 * FIX-CRON-E: این اسکریپت legacy بازنشسته شده و دیگر اجرا نمی‌شود.
 *
 * علت: به متد حذف‌شدهٔ App\Services\CronService قدیمی (getDailyTransactionReport) وصل بود.
 *
 * معادل پشتیبانی‌شده: Kernel job: weekly_kpi_report (گزارش‌گری مالی رسمی)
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

fwrite(STDERR, "[DEPRECATED] daily_wallet_report.php بازنشسته شده است.\n");
fwrite(STDERR, "علت: به متد حذف‌شدهٔ App\Services\CronService قدیمی (getDailyTransactionReport) وصل بود.\n");
fwrite(STDERR, "معادل پشتیبانی‌شده: Kernel job: weekly_kpi_report (گزارش‌گری مالی رسمی)\n");
fwrite(STDERR, "exit code 2 = retired (distinguishable in crontab monitoring).\n");
exit(2);
