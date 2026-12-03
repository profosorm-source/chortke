<?php
/**
 * FIX-R27-C: markup به پارشیال مشترک errors/_service-unavailable.php منتقل شد —
 * این فایل فقط متغیرها را ست می‌کند و رندر نهایی عیناً مانند قبل است.
 * پیام از MaintenanceMiddleware با کلید message می‌آید (view('errors/maintenance', ['message' => $message]))؛
 * اگر ست نشده باشد، پیش‌فرضِ پایین استفاده می‌شود.
 */
$title        = 'در حال بروزرسانی | چرتکه';
$icon         = '⚙️';
$heading      = 'سایت در حال بروزرسانی است';
// FIX-S20-V31: متن پیش‌فرض دیگر <br> خام ندارد
$message      = $message ?? "داریم یه چیز باحال برات آماده می‌کنیم!\nسایت چرتکه به‌زودی با امکانات جدید برمی‌گردد.";
$supportText  = 'برای اطلاعات بیشتر با پشتیبانی تماس بگیرید';

ob_start();
// [FIX-S33R2-M33H-01] include مستقیم هم‌پوشه‌ای — view_path() نقطه را به
// جداکنندهٔ مسیر تبدیل می‌کند و مسیر ناموجود «errors/_service-unavailable/php.php»
// می‌ساخت: Warning PHP + نشت مسیر فایل‌سیستم به کاربر ناشناس + رندرنشدن مارک‌آپ.
include __DIR__ . '/_service-unavailable.php';
$content = ob_get_clean();
echo $content;
