<?php
$seoMoney = static function ($v) use ($ad): string {
    $usdt = strtolower(trim((string)($ad->currency ?? 'irt'))) === 'usdt';
    $s = number_format((float)$v, $usdt ? 4 : 0);
    if ($usdt) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return function_exists('fa_number') ? (string)fa_number($s) : $s;
};
?>
<!-- Partial: SEO Detail -->
<!-- 🛡️ FIX-Q4-SEO23-08: فیلدهای واقعی ماژول سئو — قبلاً price_per_click (همیشه ۰)،
     clicks_count و deadline نمایش داده می‌شدند ولی آداپتور سئو هیچ‌کدام را ذخیره
     نمی‌کند؛ ادمین «قیمت هر کلیک: ۰» می‌دید و کمپین سالم را معیوب تشخیص می‌داد.
     حالا همان فیلدهایی که آداپتور می‌نویسد (min/max_payout، target_duration،
     min_score، ماندهٔ بودجه، تعداد اجرا) نمایش داده می‌شود. -->
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>جزئیات کمپین سئو</strong>
        <?php $rc = (int)($seoReportCount ?? 0); ?>
        <span class="badge <?= $rc >= 5 ? 'bg-danger' : ($rc > 0 ? 'bg-warning text-dark' : 'bg-secondary') ?>">
            گزارش تخلف کاربران: <?= fa_number((string)$rc) ?>
        </span>
    </div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-3 mb-2">
                <div class="text-muted">کلیدواژه</div>
                <div class="fw-bold"><?= e($ad->keyword ?? '—') ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">URL هدف</div>
                <div class="fw-bold text-truncate" title="<?= e($ad->target_url ?? '') ?>">
                    <?= e($ad->target_url ?? $ad->site_url ?? '—') ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">بازهٔ پرداخت
                    (<?= function_exists('currency_label') ? currency_label(strtolower(trim((string)($ad->currency ?? 'irt')))) : 'تومان' ?>)
                </div>
                <div class="fw-bold">
                    <?= $seoMoney($ad->min_payout ?? 0) ?>
                    تا
                    <?= $seoMoney($ad->max_payout ?? 0) ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">مدت هدف اجرا</div>
                <div class="fw-bold"><?= fa_number((int)($ad->target_duration ?? 0)) ?> ثانیه</div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">حداقل امتیاز قابل پرداخت</div>
                <div class="fw-bold"><?= fa_number((int)($ad->min_score ?? 0)) ?> از ۱۰۰</div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">ماندهٔ بودجه</div>
                <div class="fw-bold">
                    <?= $seoMoney($ad->remaining_budget ?? 0) ?>
                    <?= function_exists('currency_label') ? currency_label(strtolower(trim((string)($ad->currency ?? 'irt')))) : 'تومان' ?>
                </div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">تعداد اجرا</div>
                <div class="fw-bold"><?= fa_number((int)($ad->executions_count ?? 0)) ?></div>
            </div>
            <div class="col-md-3 mb-2">
                <div class="text-muted">کارمزد سایت</div>
                <div class="fw-bold"><?= fa_number((float)($ad->site_commission_percent ?? 0)) ?>٪</div>
            </div>
        </div>
        <div class="mt-3">
            <a href="<?= url('/admin/seo-ad') ?>" class="btn btn-sm btn-primary">
                <i class="material-icons">search</i> مشاهده لیست SEO
            </a>
        </div>
    </div>
</div>
