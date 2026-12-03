<?php
/* Partial: Notification Ad Detail
 * FIX-M-VIEW-PARTIAL: این partial در admin/ads/show.php ارجاع داده می‌شد ولی فایلش وجود نداشت
 * → آگهی‌های نوع «notification» پیام «جزئیات تخصصی تعریف نشده» می‌گرفتند.
 * داده‌های واقعی یک آگهی نوتیفیکیشن (NotificationAdAdapter::create):
 *   - restrictions (JSON): push_body, image_path, icon, scheduled_time
 *   - link / target_url، impressions، clicks، ctr
 * همان قرارداد استایل سایر partialهای admin/ads/partials رعایت شده است.
 */
$__notifRestrictions = [];
if (!empty($ad->restrictions)) {
    $__decoded = json_decode((string)$ad->restrictions, true);
    if (is_array($__decoded)) {
        $__notifRestrictions = $__decoded;
    }
}
$__notifPushBody   = (string)($__notifRestrictions['push_body'] ?? '');
$__notifIcon       = (string)($__notifRestrictions['icon'] ?? '');
$__notifImage      = (string)($__notifRestrictions['image_path'] ?? '');
$__notifScheduled  = (string)($__notifRestrictions['scheduled_time'] ?? '');
?>
<!-- Partial: Notification Detail -->
<div class="card mb-3">
    <div class="card-header"><strong>جزئیات آگهی نوتیفیکیشن (Push)</strong></div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-3 mb-2">
                <div class="text-muted">عنوان Push</div>
                <div class="fw-bold"><?= e($ad->title ?? '—') ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">لینک مقصد</div>
                <div class="fw-bold">
                    <?php if (!empty($ad->link) || !empty($ad->target_url)): ?>
                        <a href="<?= sanitize_url($ad->link ?: ($ad->target_url ?? '')) ?>" rel="noopener noreferrer nofollow" target="_blank" dir="ltr"><?= e($ad->link ?: ($ad->target_url ?? '')) ?></a>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">آیکون مادی</div>
                <div class="fw-bold" dir="ltr">
                    <?php if ($__notifIcon !== ''): ?>
                        <i class="material-icons align-middle icon-16"><?= e($__notifIcon) ?></i> <code><?= e($__notifIcon) ?></code>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">زمان‌بندی ارسال</div>
                <div class="fw-bold"><?= $__notifScheduled !== '' ? to_jalali($__notifScheduled) : 'ارسال بلافاصله' ?></div>
            </div>
            <div class="col-md-4 mb-2">
                <div class="text-muted">نمایش‌ها</div>
                <div class="fw-bold"><?= fa_number($ad->impressions ?? 0) ?></div>
            </div>
            <div class="col-md-4 mb-2">
                <div class="text-muted">کلیک‌ها</div>
                <div class="fw-bold"><?= fa_number($ad->clicks ?? 0) ?></div>
            </div>
            <div class="col-md-4 mb-2">
                <div class="text-muted">CTR</div>
                <div class="fw-bold"><?= fa_number(number_format((float)($ad->ctr ?? 0), 2)) ?>%</div>
            </div>
            <div class="col-md-12 mb-2">
                <div class="text-muted">متن پیام Push</div>
                <div class="fw-bold text-13 pre-wrap"><?= nl2br(e($__notifPushBody !== '' ? $__notifPushBody : ($ad->description ?? '—'))) ?></div>
            </div>
            <?php /* FIX-R36-W3 (F-A5-04): همان asset-path whitelist — مسیرِ نسبیِ تمیز از JSON restrictions
               به‌صورت e(asset(…)) رندر می‌شود؛ scheme خارجی/مطلق هرگز به src نمی‌رسد. */ ?>
            <?php if ($__notifImage !== '' && !preg_match('#^[a-z][a-z0-9+.\-]*:|^//#i', trim($__notifImage))): ?>
            <div class="col-md-12 mb-2">
                <div class="text-muted">تصویر پیام</div>
                <img src="<?= e(asset($__notifImage)) ?>" alt="Notification" class="inline-style-replaced" style="max-width:280px;">
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
