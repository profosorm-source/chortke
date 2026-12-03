<?php
/**
 * [DEPRECATED] referral_jobs.php
 *
 * FIX-CRON-E: این اسکریپت legacy بازنشسته شده و دیگر اجرا نمی‌شود.
 *
 * علت: به پنج سرویس حذف‌شدهٔ Referral (ReferralTierService و ...) وصل بود که در پروژه وجود ندارند؛ منطق فعال رفرال در Shared\ReferralService است.
 *
 * معادل پشتیبانی‌شده: App\Services\Shared\ReferralService و Listenerهای آن (مثل ReferralCommissionListener)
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

fwrite(STDERR, "[DEPRECATED] referral_jobs.php بازنشسته شده است.\n");
fwrite(STDERR, "علت: به پنج سرویس حذف‌شدهٔ Referral (ReferralTierService و ...) وصل بود که در پروژه وجود ندارند؛ منطق فعال رفرال در Shared\ReferralService است.\n");
fwrite(STDERR, "معادل پشتیبانی‌شده: App\Services\Shared\ReferralService و Listenerهای آن (مثل ReferralCommissionListener)\n");
fwrite(STDERR, "exit code 2 = retired (distinguishable in crontab monitoring).\n");
exit(2);
