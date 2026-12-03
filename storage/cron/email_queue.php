<?php
declare(strict_types=1);


// ─── CLI-only guard ───────────────────────────────────────────────────────────
// این فایل فقط از طریق CLI (crontab/shell) قابل اجرا است.
// دسترسی مستقیم از مرورگر یا HTTP ممنوع است.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Access denied: این اسکریپت فقط از طریق CLI قابل اجرا است.');
}
// ─────────────────────────────────────────────────────────────────────────────

define('BASE_PATH', dirname(__DIR__, 2));
require_once BASE_PATH . '/bootstrap/app.php';
$app = \Core\Application::getInstance();

use App\Services\EmailService;

// 🧹 FIX-COSMET-24 (A3-N10/کم): batch از همان منبع پیکربندیِ زمان‌بند مرکزی
// خوانده می‌شود (Kernel 'email_queue' هر-دقیقه — feature_config
// cron_email_batch_size) — قبلاً ۱۰ سخت‌کد بود و با batch پیکربندی‌شدهٔ کرون
// مرکزی واگرا می‌شد. پردازش موازی با کرون مرکزی از طریق claim اتمیکِ هر
// ایمیل (EmailDeliveryStore::findAndLock) امن است؛ این اسکریپت نسخهٔ مرجعِ
// crontabهای قدیمی است (تصمیم مستند M22-CLOSE) و حذف نمی‌شود.
// 🛡️ FIX-T29-19b (دور ۱۲): منبع batch مثل زمان‌بند مرکزی (Kernel 'email_queue')
// از config('email.queue_batch_size') — نام فیچرِ 'rollout_percentage' غلط بود.
$batchSize = max(1, min(100, int_value(config('email.queue_batch_size', 20))));

$service = app(EmailService::class);
$result = $service->processQueue($batchSize);

echo "Email Queue Processed: " . json_encode($result, JSON_UNESCAPED_UNICODE) . PHP_EOL;