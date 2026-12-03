<!-- Partial: AdTube Detail -->
<!-- 🛡️ FIX-YT-5 (راند YT): این partial قبلاً تزئینی بود — فیلدهای ناموجود در جدول ads
     (video_url / required_watch_time / price_per_view / views_count) را چاپ می‌کرد و همیشه
     «۰ / —» نشان می‌داد + بنر «پنل تخصصی وجود ندارد». اکنون همهٔ مقادیر از منابع واقعی
     خوانده می‌شود: ads (link، metadata→مدت، price_per_task، impressions، ctr، بودجه)
     و adtube_views (اجرای واقعی با کاربر/وضعیت/دلیل رد). -->
<?php
$adtubeVideoUrl = (string)($ad->link ?? '');
$adtubeMeta = is_string($ad->metadata ?? null) && $ad->metadata !== '' ? json_decode((string)$ad->metadata, true) : [];
$adtubeMeta = is_array($adtubeMeta) ? $adtubeMeta : [];
$adtubeDurationReal = (int)($adtubeDuration ?? 0);
if ($adtubeDurationReal <= 0 && is_numeric($adtubeMeta['video_duration_seconds'] ?? null)) {
    $adtubeDurationReal = (int)$adtubeMeta['video_duration_seconds'];
}
$adtubeDurationMissing = $adtubeDurationReal <= 0;
$adtubeVideoId = function_exists('youtube_video_id') ? youtube_video_id($adtubeVideoUrl) : null;
$adtubeCtr = ($ad->impressions ?? 0) > 0 ? round((($ad->clicks ?? 0) / max(1, $ad->impressions)) * 100, 2) : 0;
$adtubeStatusLabels = [
    'pending'   => 'در انتظار',
    'watching'  => 'در حال تماشا',
    'completed' => 'تکمیل‌شده',
    'rejected'  => 'رد‌شده',
    'disputed'  => 'مورد اختلاف',
];
?>
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center"><strong>جزئیات AdTube (ویدیو)</strong>
        <?php if ($adtubeDurationMissing): ?>
            <span class="badge badge-danger badge-sm">بدون مدت ثبت‌شده — غیرقابل تماشا (fail-closed)</span>
        <?php else: ?>
            <span class="badge badge-success badge-sm">مدت ثبت‌شده: <?= fa_number($adtubeDurationReal) ?> ثانیه</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6 mb-2">
                <div class="text-muted text-11">ویدیوی یوتیوب (لینک واقعی کمپین)</div>
                <div class="fw-bold" style="word-break:break-all;">
                    <?php if ($adtubeVideoUrl !== ''): ?>
                        <?php if ($adtubeVideoId !== null): ?>
                            <img src="https://img.youtube.com/vi/<?= e($adtubeVideoId) ?>/mqdefault.jpg" style="max-width:180px; border-radius:8px; display:block; margin-bottom:6px;" alt="thumbnail">
                        <?php endif; ?>
                        <a href="<?= e($adtubeVideoUrl) ?>" target="_blank" rel="noopener noreferrer"><?= e($adtubeVideoUrl) ?></a>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">مدت واقعی ویدیو (مبنای تایمر و تسویه)</div>
                <div class="fw-bold"><?= $adtubeDurationMissing ? '— ثبت نشده' : fa_number($adtubeDurationReal) . ' ثانیه' ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">پاداش هر تماشا (price_per_task)</div>
                <div class="fw-bold"><?= fa_number(number_format((float)($ad->price_per_task ?? 0))) ?> <?= e(($ad->currency ?? 'irt') === 'usdt' ? 'USDT' : 'تومان') ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">تعداد نمایش (total_count)</div>
                <div class="fw-bold"><?= fa_number((int)($ad->total_count ?? 0)) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">تکمیل‌شده / باقی‌مانده</div>
                <div class="fw-bold"><?= fa_number((int)($ad->completed_count ?? 0)) ?> / <?= fa_number((int)($ad->remaining_count ?? 0)) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">Impressions</div>
                <div class="fw-bold"><?= fa_number((int)($ad->impressions ?? 0)) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">CTR (کلیک ÷ نمایش)</div>
                <div class="fw-bold"><?= fa_number($adtubeCtr) ?>%</div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted text-11">مهلت</div>
                <div class="fw-bold"><?= to_jalali($ad->deadline ?? '') ?></div>
            </div>
        </div>

        <div class="mt-3">
            <div class="fw-bold mb-2"><i class="material-icons align-middle icon-18">fact_check</i> اجراهای واقعی تماشا (جدول adtube_views)<?= !empty($adtubeExecutions) ? ' — ' . fa_number(count($adtubeExecutions)) . ' مورد اخیر' : '' ?></div>
            <?php if (empty($adtubeExecutions)): ?>
                <div class="alert alert-light border mb-0">هنوز هیچ اجرایی برای این کمپین ثبت نشده است.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>کاربر</th>
                            <th>وضعیت</th>
                            <th>زمان تماشا</th>
                            <th>پیشرفت</th>
                            <th>سرعت</th>
                            <th>پاداش</th>
                            <th>دلیل رد</th>
                            <th>تاریخ</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($adtubeExecutions as $exec): ?>
                        <tr>
                            <td><?= fa_number((int)$exec->id) ?></td>
                            <td><small><?= e($exec->username ?? '—') ?><br><span class="text-muted"><?= e($exec->email ?? '') ?></span></small></td>
                            <td>
                                <?php
                                $st = (string)$exec->status;
                                $badgeClass = match ($st) {
                                    'completed' => 'badge-success',
                                    'rejected'  => 'badge-danger',
                                    'watching'  => 'badge-warning',
                                    default     => 'badge-secondary',
                                };
                                ?>
                                <span class="badge <?= $badgeClass ?> badge-sm"><?= e($adtubeStatusLabels[$st] ?? $st) ?></span>
                                <?php if (!empty($exec->reward_paid)): ?><span class="badge badge-info badge-sm">پاداش پرداخت شد</span><?php endif; ?>
                            </td>
                            <td><?= fa_number((int)$exec->watch_time) ?>s / <?= fa_number((int)$exec->video_duration) ?>s</td>
                            <td><?= fa_number((int)$exec->progress_percent) ?>٪</td>
                            <td><?= fa_number((float)$exec->playback_speed) ?>x</td>
                            <td><?= fa_number(number_format((float)$exec->reward_amount)) ?> <?= e(($exec->reward_currency ?? 'irt') === 'usdt' ? 'USDT' : 'تومان') ?></td>
                            <td><small class="text-danger"><?= e($exec->reject_reason ?? '—') ?></small></td>
                            <td><small><?= to_jalali($exec->created_at ?? '') ?></small></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
