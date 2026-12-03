<?php
$title = 'اجرای تسک';
$targetUrl = (string)($ad->site_url ?? $ad->target_url ?? $ad->link ?? '#');
// 🛡️ FIX-SEO-23-01 (فاز ۱): لینکِ باز کردن، از ریدایرکت شمارندهٔ سرور عبور
// می‌کند (openUrl)؛ targetUrl فقط برای نمایش هاست سایت هدف است.
$openUrl = (string)($openUrl ?? $targetUrl);
$minDuration = (int)($ad->target_duration ?? 60);

// 🛡️ FIX-SEO-23-01 (فاز ۲ — وضعیت سه‌حالته): نشان صادقانهٔ شاهد سرور برای
// کاربر. وعدهٔ صادقانه: چیزی رد نمی‌شود؛ پاداش پله‌ای است — ۶۰٪ / ۸۵٪ / ۱۰۰٪.
// 🛡️ FIX-SEO3-03: نقشهٔ نشان به SeoLandingProofService::badgeFor منتقل شد
// (منبع واحد رندر اولیه + اندپوینت proof-status) — متن نشان در JS تکرار نمی‌شود.
$proofMode = (string)($proofMode ?? 'off');
$proofState = (string)($proofState ?? 'none');
$proofBadge = \App\Services\SeoLandingProofService::badgeFor($proofState, $proofMode);

ob_start();
?>
<?php
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userseo.css') . '">';
?>

<div id="seoExecuteRoot"
     class="execution-container"
     data-execution-id="<?= e((string)$execution->id) ?>"
     data-min-duration="<?= e((string)$minDuration) ?>"
     data-target-url="<?= sanitize_url($openUrl) ?>"
     data-complete-url="<?= e(url('/seo/' . (int)$execution->id . '/complete')) ?>"
     data-cancel-url="<?= e(url('/seo/' . (int)$execution->id . '/cancel')) ?>"
     data-proof-status-url="<?= e(url('/seo/execution/' . (int)$execution->id . '/proof-status')) ?>"
     data-proof-state="<?= e($proofState) ?>"
     data-return-url="<?= e(url('/tasks?type=seo')) ?>"
     data-csrf="<?= e(csrf_token()) ?>">
    <div class="execution-header">
        <div class="task-info">
            <h5><?= e($ad->title) ?></h5>
            <p><?= e($ad->keyword ?? '') ?></p>
        </div>
        <div class="task-timer">
            <i class="material-icons">timer</i>
            <span id="timerDisplay">00:00</span>
        </div>
    </div>

    <!-- 🛡️ FIX-SEO-23-01 (فاز ۲): نشان وضعیت اثبات سه‌حالته -->
    <div class="seo-proof-badge <?= e($proofBadge['cls']) ?>" id="seoProofBadge"
         role="status" aria-live="polite">
        <i class="material-icons" aria-hidden="true"><?= e($proofBadge['icon']) ?></i>
        <span id="seoProofBadgeText"><?= e($proofBadge['text']) ?></span>
        <?php if ($proofMode !== 'off' && $proofState === 'none'): ?>
            <small class="muted-sm">— با عبور از دکمهٔ «باز کردن سایت هدف» و بارگذاری واقعی صفحهٔ فرود، پاداش شما به سقف کامل می‌رسد.</small>
        <?php endif; ?>
    </div>

    <?php
    /* FIX-R12-1 (2026-09-20): iframe قبلی با src سایت هدف حذف شد.
       سه دلیل قطعی که آن را «همیشه سفید» می‌کرد:
       ۱) CSP سراسری frame-src فقط 'self' و هاست‌های مجاز را قبول می‌کند —
          هیچ سایت هدفِ خارجی‌ای نمی‌توانست بارگذاری شود (خطای CSP در کنسول).
       ۲) COEP: credentialless کوکی‌ها را از ناوبری iframe حذف می‌کند — حتی اگر
          باز می‌شد، کاربر در سایت هدف مهمان بود.
       ۳) اکثر سایت‌ها با X-Frame-Options/frame-ancestors فریم‌شدن را رد می‌کنند.
       جریان درست (که JS از قبل پشتیبانی می‌کرد): باز کردن در تب جدید ← تعامل ←
       بازگشت و ثبت. به‌جای کادر مرده، راهنمای مراحلی برنددار گذاشته شد. */
    $targetHost = parse_url($targetUrl, PHP_URL_HOST) ?: 'سایت هدف';
    ?>
    <div class="seo-task-guide" aria-label="مراحل اجرای تسک">
        <div class="guide-step">
            <span class="guide-step-num" aria-hidden="true">۱</span>
            <div class="guide-step-body">
                <strong>باز کردن سایت هدف</strong>
                <p>روی دکمهٔ «باز کردن سایت هدف» بزنید؛ سایت <span class="guide-host" dir="ltr"><?= e($targetHost) ?></span> در تب جدید باز می‌شود.</p>
            </div>
        </div>
        <div class="guide-step">
            <span class="guide-step-num" aria-hidden="true">۲</span>
            <div class="guide-step-body">
                <strong>تعامل طبیعی</strong>
                <p>در سایت هدف، عبارت «<?= e($ad->keyword ?? 'عبارت تسک') ?>» را جستجو کنید، صفحه را اسکرول کنید و با محتوا تعامل واقعی داشته باشید (حداقل <?= e((string)$minDuration) ?> ثانیه).</p>
            </div>
        </div>
        <div class="guide-step">
            <span class="guide-step-num" aria-hidden="true">۳</span>
            <div class="guide-step-body">
                <strong>بازگشت و ثبت تکمیل</strong>
                <p>به همین تب برگردید؛ زمان‌سنج به‌صورت خودکار در حال شمارش است. دکمهٔ «تکمیل» پس از رسیدن به حداقل زمان فعال می‌شود.</p>
            </div>
        </div>
        <div class="guide-note">
            <i class="material-icons" aria-hidden="true">info</i>
            زمان تا وقتی این تب باز است شمرده می‌شود؛ بستن این تب یعنی توقف تسک.
        </div>
    </div>

    <div class="execution-stats">
        <div class="stat-item">
            <span>زمان: <strong id="durationText">0s</strong></span>
        </div>
        <div class="stat-item">
            <span>اسکرول/تعامل: <strong id="scrollText">0%</strong></span>
        </div>
        <div class="stat-item">
            <span>تعامل: <strong id="interactionText">0</strong></span>
        </div>
    </div>

    <div class="execution-actions seo-task-actions">
        <button id="openTargetBtn" type="button" class="btn btn-primary btn-lg">
            <i class="material-icons">open_in_new</i> باز کردن سایت هدف
        </button>
        <a href="<?= sanitize_url($openUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary" dir="ltr">
            <?= e($targetHost) ?>
        </a>
    </div>

    <div class="execution-actions">
        <button id="btnComplete" class="btn btn-success btn-lg" disabled>تکمیل</button>
        <button id="btnCancel" class="btn btn-danger" type="button">لغو</button>
    </div>
</div>

<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/tracker.js') . '"></script><script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userseoexecute.js') . '"></script>';
include view_path('layouts.user');
?>
