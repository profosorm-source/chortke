<?php

/**
 * [FIX-T33-02/N-01] (دور ۱ — S33R1 بخش ۳۳) — این اسکریپت «بازنشسته» است (exit 2).
 *
 * دلایل بازنشستگی:
 *  - کل دیتابیس را بدون رمزنگاری برای تلگرام می‌فرستاد (نشت PII/هش رمزها/کیف پول به ثالث؛ T33-02)
 *  - بدون --single-transaction (قفل نوشتن روی دیتابیس زنده) و بدون ثبت در backup_logs
 *  - پاک‌سازی محلی با الگوی brace-expansion در glob روی این بیلد PHP کرش می‌کرد و exit 1 می‌داد (N-01)
 *
 * مسیر پشتیبانی‌شدهٔ جدید (FIX-T33-01): زمان‌بندی Kernel — job «database_backup»
 * هر شب ۰۳:۲۵ با BackupService (رمزنگاری CHBKEAP2 + ثبت backup_logs + آپلود آف‌سایت):
 *   php cron.php --job=database_backup
 */

// ─── CLI-only guard ───────────────────────────────────────────────────────────
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only access denied.');
}
// ─────────────────────────────────────────────────────────────────────────────

fwrite(STDERR, "[RETIRED] storage/cron/backup_database.php در S33R1 بازنشسته شد (exit 2).\n");
fwrite(STDERR, "[RETIRED] جایگزین: php cron.php --job=database_backup  (زمان‌بندی Kernel، هر شب ۰۳:۲۵)\n");
fwrite(STDERR, "[RETIRED] دلایل: ارسال دامپ متن‌ساده به تلگرام، نبود رمزنگاری/ثبت، کرش الگوی brace در glob.\n");
exit(2);
