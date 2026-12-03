<?php
$title = '۴۲۹ - تعداد درخواست بیش از حد | چرتکه';
/* FIX-R13B: دکمهٔ data-action="__reload" هرگز کار نمی‌کرد (صفحات خطا لایوت/event-delegation.js ندارند؛
   اسکریپت inline هم به‌دلیل نانس متفاوت CSP در مسیر استثنا بلاک می‌شود) — لینک واقعی به همان نشانی */
$reloadUrl = (isset($_SERVER['REQUEST_URI']) && str_starts_with((string)$_SERVER['REQUEST_URI'], '/'))
    ? (string)$_SERVER['REQUEST_URI'] : url('/');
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
        <div class="error-code-num">429</div>
        <span class="material-icons error-icon">speed</span>
        <h1 class="error-title">درخواست بیش از حد!</h1>
        <p class="error-desc">
            تعداد درخواست‌های شما بیش از حد مجاز است.<br>
            <?php if (!empty($retryAfter)): ?>
            لطفاً <?= (int)$retryAfter ?> ثانیه صبر کنید.
            <?php else: ?>
            لطفاً چند دقیقه صبر کرده و دوباره امتحان کنید.
            <?php endif; ?>
        </p>
        <div class="error-actions">
            <a href="<?= e($reloadUrl) ?>" class="error-btn error-btn-primary">
                <span class="material-icons">refresh</span>
                تلاش مجدد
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
