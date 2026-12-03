<?php
/**
 * FIX-R24 (P2): صفحهٔ 503 — تایمر شمارش معکوس جعلی «۱ ساعت» حذف شد؛ اسکلت با
 * errors/maintenance.php یکدست شد (tokens.css + pages.css، کلاس‌های maintenance-*).
 * هیچ عدد/زمان جعلی نشان داده نمی‌شود — فقط پیام صادقانه و راه ارتباطی.
 *
 * FIX-R27-C: markup به پارشیال مشترک errors/_service-unavailable.php منتقل شد —
 * این فایل فقط متغیرها را ست می‌کند و رندر نهایی عیناً مانند قبل است.
 * (GlobalExceptionMiddleware این فایل را مستقیم require می‌کند؛ $message معمولاً
 *  ست نشده است و پیش‌فرضِ پایین استفاده می‌شود.)
 */
$title        = 'سایت موقتاً در دسترس نیست | چرتکه';
$icon         = '🛠️';
$heading      = 'سایت موقتاً در دسترس نیست';
$message      = $message ?? "مشکل فنی موقتی پیش آمده است.\nلطفاً چند لحظه دیگر دوباره تلاش کنید.";
$supportText  = 'برای پیگیری، با پشتیبانی در تماس باشید:';
$supportEmail = (string)setting('contact_email', 'support@chortke.ir');

ob_start();
// [FIX-S33R2-M33H-01] include مستقیم هم‌پوشه‌ای — همان باگ maintenance.php اینجا
// هم بود (view_path نقطه را به جداکنندهٔ مسیر تبدیل می‌کند → مسیر ناموجود).
include __DIR__ . '/_service-unavailable.php';
$content = ob_get_clean();
echo $content;
