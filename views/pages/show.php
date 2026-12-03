<?php
$page = $page ?? null; // 28-d: دفاعی — کنترلر (PageController::show) برای slug نامعتبر/یافت‌نشدنی خودش 404 واقعی می‌فرستد؛ اینجا فقط امن‌سازی ویو در برابر null است
$title = $page->title ?? 'صفحه';
ob_start();
?>

<div class="static-page-hero">
    <div class="container">
        <h1><?= e($page->title ?? '') ?></h1>
    </div>
</div>

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-9">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-5 static-content">
                    <?php /* 28-d: e($page->content) عمدی است — محتوای CMS حتی اگر HTML/JS داشته باشد به‌صورت متن سادهٔ escape‌شده رندر می‌شود (تصمیم امنیتی مستند) */ ?><?= e($page->content ?? '') ?>
                    <hr class="my-4">
                    <div class="text-muted small">آخرین بروزرسانی: <?= to_jalali($page->updated_at ?? null) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.guest');
?>
