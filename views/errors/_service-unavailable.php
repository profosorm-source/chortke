<?php
/**
 * پارشیال مشترک صفحات «سرویس در دسترس نیست» (FIX-R27-C — single-sourcing)
 *
 * میزبان‌ها: errors/503.php (خطای ۵۰۳ سراسری، GlobalExceptionMiddleware) و
 * errors/maintenance.php (حالت تعمیرات، MaintenanceMiddleware).
 * این فایل فقط‌مصرف‌کننده است: همهٔ متغیرها با ?? مقدار پیش‌فرض دارند و
 * هیچ‌کدام الزامی نیست. کلاس‌های maintenance-* (tokens.css/pages.css) عیناً حفظ شده‌اند.
 *
 * متغیرها:
 *   $title         عنوان <title> صفحه
 *   $heading       متن h1 داخل جعبه
 *   $icon          ایموجی آیکون (بالای عنوان)
 *   $message       پیام اصلی — با nl2br(e()) رندر می‌شود (مثل قبل)
 *   $estimatedTime پاراگراف اختیاری «زمان تخمینی» (فقط maintenance؛ اگر خالی باشد رندر نمی‌شود)
 *   $supportText   متن خط پشتیبانی پایین جعبه
 *   $supportEmail  اگر ست شده باشد، کنار $supportText لینک mailto رندر می‌شود (فقط 503)
 */
$icon          = $icon          ?? '🛠️';
$heading       = $heading       ?? 'سایت موقتاً در دسترس نیست';
$message       = $message       ?? "سرویس موقتاً در دسترس نیست.\nلطفاً چند لحظه دیگر دوباره تلاش کنید.";
$estimatedTime = $estimatedTime ?? null;
$supportText   = $supportText   ?? 'برای پیگیری، با پشتیبانی در تماس باشید:';
$supportEmail  = $supportEmail  ?? null;
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title ?? 'سایت موقتاً در دسترس نیست | چرتکه') ?></title>
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/pages.css') ?>">
</head>
<body>
<div class="maintenance-page">
    <div class="maintenance-box">
        <span class="maintenance-icon"><?= e($icon) ?></span>
        <h1 class="maintenance-title"><?= e($heading) ?></h1>
        <p class="maintenance-desc">
            <?= nl2br(e($message)) ?>
        </p>
        <div class="maintenance-progress">
            <div class="maintenance-progress-bar"></div>
        </div>
        <?php if (!empty($estimatedTime)): ?>
        <p class="icon-sm">زمان تخمینی: <?= e($estimatedTime) ?></p>
        <?php endif; ?>
        <div class="icon-sm">
            <?= e($supportText) ?>
            <?php if (!empty($supportEmail)): ?>
            <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>

