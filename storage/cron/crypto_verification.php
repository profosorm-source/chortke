<?php
/**
 * [DEPRECATED] crypto_verification.php
 *
 * FIX-CRON-E: این اسکریپت legacy بازنشسته شده و دیگر اجرا نمی‌شود.
 *
 * علت: به CryptoDeposit::getPendingForVerification() وصل بود که در معماری فعلی وجود ندارد؛ معادل آن crypto_verify است.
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

fwrite(STDERR, "[DEPRECATED] crypto_verification.php بازنشسته شده است.\n");
fwrite(STDERR, "علت: به CryptoDeposit::getPendingForVerification() وصل بود که در معماری فعلی وجود ندارد؛ معادل آن crypto_verify است.\n");
fwrite(STDERR, "معادل پشتیبانی‌شده: Kernel job: crypto_verify\n");
fwrite(STDERR, "exit code 2 = retired (distinguishable in crontab monitoring).\n");
exit(2);
