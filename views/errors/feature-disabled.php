<?php
// صفحه «ویژگی غیرفعال» — استایل‌دار و هماهنگ با سایر صفحات خطا
// متغیر اختیاری: $featureTitle (عنوان فیچر غیرفعال‌شده)
$featureTitle = trim((string)($featureTitle ?? ''));
/* FIX-R13B: دکمهٔ data-action="__back" بدون event-delegation.js (که در این صفحهٔ مستقل لود نمی‌شود)
   هرگز کار نمی‌کرد — لینک هم‌origin از Referer با fallback صفحهٔ اصلی */
$refRaw = (string)($_SERVER['HTTP_REFERER'] ?? '');
$refOk = false;
if ($refRaw !== '' && filter_var($refRaw, FILTER_VALIDATE_URL)) {
    $refParts = parse_url($refRaw);
    $refOk = in_array($refParts['scheme'] ?? '', ['http', 'https'], true)
        && strcasecmp($refParts['host'] ?? '', (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
}
$backUrl = $refOk ? $refRaw : url('/');
ob_start();
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title ?? 'ویژگی غیرفعال | چرتکه') ?></title>
    <link rel="stylesheet" href="<?= asset('assets/vendor/materialicons/materialicons.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/vendor/vazirmatn/vazirmatn.css') ?>?v=<?= asset_ver() ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/tokens.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/pages.css') ?>">
</head>
<body>
<div class="error-decoration error-decoration-1"></div>
<div class="error-decoration error-decoration-2"></div>

<div class="error-page">
    <div class="error-box">
        <div class="error-code-num">503</div>
        <span class="material-icons error-icon">lock_clock</span>
        <h1 class="error-title">این ویژگی فعلاً غیرفعال است</h1>
        <p class="error-desc">
            <?= $featureTitle !== '' ? 'قسمت «' . e($featureTitle) . '» ' : 'این قسمت ' ?>
            در حال حاضر در دسترس نیست.<br>
            به‌زودی فعال خواهد شد — از صبر و شکیبایی شما سپاسگزاریم.
        </p>
        <div class="error-actions">
            <a href="<?= url('/dashboard') ?>" class="error-btn error-btn-primary">
                <span class="material-icons">dashboard</span>
                داشبورد
            </a>
            <a href="<?= e($backUrl) ?>" class="error-btn error-btn-outline">
                <span class="material-icons">arrow_forward</span>
                بازگشت
            </a>
        </div>
    </div>
</div>
</body>
</html>

<?php
$content = ob_get_clean();
echo $content;
?>
