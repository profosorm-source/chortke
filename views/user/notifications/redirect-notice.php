<?php
// FIX-T29-11e (دور ۹ — صفحهٔ هشدار خروج): مقصد خارجیِ allowlist-نشده پیش از باز شدن
// به کاربر نمایش داده می‌شود؛ ادامه فقط با کلیک صریح دکمه (بدون متا-رفرش/خودکار).
$title = $title ?? 'خروج از چورتکه';
$to = $to ?? '';
$host = $host ?? '';

ob_start();
?>
<div class="container mt-4" style="max-width: 640px">
    <div class="card sup-card">
        <div class="card-body p-4 text-center">
            <div class="mb-3 fs-1 text-warning">&#9888;</div>
            <h1 class="h5 mb-2">در حال خروج از چورتکه</h1>
            <p class="text-muted mb-3">
                این اعلان شما را به یک سایت بیرونی می‌برد که توسط چورتکه کنترل نمی‌شود.
                آدرس مقصد را بررسی کنید و در صورت اطمینان ادامه دهید.
            </p>
            <div class="p-3 rounded bg-body-secondary text-start small mb-3" dir="ltr">
                <div class="text-muted mb-1">مقصد:</div>
                <div class="fw-bold text-break"><?= e($host) ?></div>
                <div class="text-muted text-break"><?= e($to) ?></div>
            </div>
            <div class="d-flex gap-2 justify-content-center">
                <a href="<?= e($to) ?>" rel="nofollow noopener noreferrer" class="btn btn-primary"
                   id="confirm-external">ادامه به سایت بیرونی</a>
                <a href="<?= url('/notifications') ?>" class="btn btn-outline-secondary">بازگشت به اعلان‌ها</a>
            </div>
        </div>
    </div>
</div>
<?php
$content = ob_get_clean();
$styles = '';
$scripts = '';
include view_path('layouts.user');
?>