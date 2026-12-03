<?php
/**
 * [DEPRECATED] cleanup.php
 *
 * FIX-CRON-E: این اسکریپت legacy بازنشسته شده و دیگر اجرا نمی‌شود.
 *
 * علت: به Core\Session::cleanupExpiredSessions() وصل بود که در معماری فعلی وجود ندارد؛ معادل‌های آن در Console/Kernel زمان‌بندی می‌شوند.
 *
 * معادل پشتیبانی‌شده: Kernel jobs: session_file_gc، cleanup_sessions و پاکسازی‌های Cron\CronService (deleteExpiredPasswordResets و ...)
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

fwrite(STDERR, "[DEPRECATED] cleanup.php بازنشسته شده است.\n");
fwrite(STDERR, "علت: به Core\Session::cleanupExpiredSessions() وصل بود که در معماری فعلی وجود ندارد؛ معادل‌های آن در Console/Kernel زمان‌بندی می‌شوند.\n");
fwrite(STDERR, "معادل پشتیبانی‌شده: Kernel jobs: session_file_gc، cleanup_sessions و پاکسازی‌های Cron\CronService (deleteExpiredPasswordResets و ...)\n");
fwrite(STDERR, "exit code 2 = retired (distinguishable in crontab monitoring).\n");
exit(2);
