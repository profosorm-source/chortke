<?php
$title = '۴۱۹ - نشست منقضی | چرتکه';
/* FIX-R13B: دکمهٔ data-action="__reload" هرگز کار نمی‌کرد (صفحات خطا لایوت/event-delegation.js ندارند؛
   اسکریپت inline هم به‌دلیل نانس متفاوت CSP در مسیر استثنا بلاک می‌شود). برای ۴۱۹ (CSRF/نشست) «رفرش»
   یعنی برگشت به فرم مبدأ برای گرفتن توکن تازه — لینک هم‌origin از Referer با fallback صفحهٔ اصلی */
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
    <title><?= e($title) ?></title>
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
        <div class="error-code-num">419</div>
        <span class="material-icons error-icon">timer_off</span>
        <h1 class="error-title">نشست منقضی شده</h1>
        <p class="error-desc">
            توکن امنیتی صفحه منقضی شده است.<br>
            لطفاً صفحه را رفرش کرده و دوباره امتحان کن.
        </p>
        <div class="error-actions">
            <a href="<?= e($backUrl) ?>" class="error-btn error-btn-primary">
                <span class="material-icons">refresh</span>
                بازگشت و تلاش مجدد
            </a>
            <a href="<?= url('/') ?>" class="error-btn error-btn-outline">
                <span class="material-icons">home</span>
                صفحه اصلی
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
