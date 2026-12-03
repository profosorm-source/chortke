<?php
/**
 * Partial: Empty-state یکدست پنل — الگوی بخش ۱۲ سند طراحی (public/design-preview/index.html)
 * پالت بایننس (FIX-R24). قرارداد متغیرها (همه ??-دار؛ قبل از include ست شوند):
 *   $icon / $title / $text / $ctaText / $ctaUrl
 * متغیرها بعد از use unset می‌شوند تا scope ویوی میزبان آلوده نشود.
 * FIX-R26 (رگرسیون R24-c): $title خودِ partial دیگر تیتر صفحهٔ میزبان را نمی‌بلعد —
 * partial خودش بک‌آپ/ری‌استور می‌کند؛ میزبان‌ها دیگر نیازی به $__bkTitle دستی ندارند
 * (الگوی دستیِ موجود هم بی‌ضرر است و idempotent می‌ماند).
 */
$__esHostTitle = $title ?? null;
$__esIcon  = (string)($icon ?? 'inbox');
$__esTitle = (string)($title ?? 'موردی یافت نشد');
$__esText  = (string)($text ?? 'در حال حاضر موردی برای نمایش وجود ندارد.');
$__esCtaT  = (string)($ctaText ?? '');
$__esCtaU  = (string)($ctaUrl ?? '');
unset($icon, $text, $ctaText, $ctaUrl);
if ($__esHostTitle !== null) { $title = $__esHostTitle; } else { unset($title); }
unset($__esHostTitle);
?>
<div class="pg-empty-state">
    <div class="pg-empty-state__icon">
        <span class="material-icons"><?= e($__esIcon) ?></span>
    </div>
    <p class="pg-empty-state__title"><?= e($__esTitle) ?></p>
    <p class="pg-empty-state__text"><?= e($__esText) ?></p>
    <?php if ($__esCtaT !== '' && $__esCtaU !== ''): ?>
        <a href="<?= e($__esCtaU) ?>" class="pg-empty-state__cta"><?= e($__esCtaT) ?></a>
    <?php endif; ?>
</div>
