<?php
$title = $title ?? 'تسک‌های SEO';

ob_start();
?>
<?php
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userseo.css') . '">';
?>

<div id="seoTaskListRoot" data-start-url="<?= e(url('/seo/start')) ?>" data-execute-template="<?= e(url('/seo/__EXECUTION_ID__/execute')) ?>" data-csrf="<?= e(csrf_token()) ?>">
<div class="page-header">
    <h4><i class="material-icons">work</i> تسک‌های SEO</h4>
    <a href="<?= url('/seo/history') ?>" class="btn btn-secondary">
        <i class="material-icons">history</i> تاریخچه
    </a>
</div>

<div class="stats-row">
    <div class="stat-card stat-green">
        <span class="stat-num"><?= $stats['total']->completed ?? 0 ?></span>
        <span class="stat-lbl">تکمیل شده</span>
    </div>
    <div class="stat-card stat-blue">
        <!-- FIX-CY3-A2 (یافتهٔ ۲ بچ CY3): کل درآمد per-currency — payout سئو از
             کلیدواژه‌های دو-ارزی می‌آید؛ جمع مخلوط با لیبل تومان گمراه‌کننده بود.
             FIX-Q4-SEO23-10: تتر با ۲ رقم اعشار نمایش داده می‌شود (قبلاً ۰ رقم
             و ۰٫۵ → «۱» گرد می‌شد). -->
        <span class="stat-num"><?= fa_number(number_format((float)($stats['total']->total_earned_irt ?? 0))) ?></span>
        <span class="stat-lbl">کل درآمد (تومان)<?php if ((float)($stats['total']->total_earned_usdt ?? 0) > 0): ?> · <?= fa_number(number_format((float)($stats['total']->total_earned_usdt), 2)) ?> تتر<?php endif; ?></span>
    </div>
    <div class="stat-card stat-orange">
        <span class="stat-num"><?= $stats['today'] ?? 0 ?></span>
        <span class="stat-lbl">امروز</span>
    </div>
    <div class="stat-card stat-purple">
        <span class="stat-num"><?= round($stats['total']->avg_score ?? 0, 1) ?></span>
        <span class="stat-lbl">میانگین امتیاز</span>
    </div>
</div>

<div class="search-box">
    <form method="GET" action="<?= url('/seo') ?>">
        <input type="text" name="search" class="form-control" 
               placeholder="جستجوی کلمه کلیدی..." value="<?= e($search ?? '') ?>">
        <button type="submit" class="btn btn-primary">
            <i class="material-icons">search</i>
        </button>
    </form>
</div>

<div class="alert-box alert-info mb-15">
    <i class="material-icons">info</i>
    <div>
        <strong>راهنما:</strong> تسک را انتخاب کنید. سایت هدف در یک صفحه جدید باز می‌شود. 
        با صفحه تعامل کنید و پس از مدت کافی، پاداش متناسب با کیفیت تعامل شما محاسبه می‌شود.
    </div>
</div>

<?php if (empty($ads)): ?>
    <div class="empty-state">
        <i class="material-icons">inbox</i>
        <h5>تسک فعالی وجود ندارد</h5>
        <p>لطفاً بعداً مراجعه کنید</p>
    </div>
<?php else: ?>
    <div class="seo-grid">
        <?php foreach ($ads as $ad): ?>
            <div class="seo-card" data-id="<?= (int)$ad->id /* FIX-R36-W3 (F-A4-06) */ ?>">
                <div class="seo-header">
                    <h6><?= e($ad->title) ?></h6>
                    <span class="badge badge-success">فعال</span>
                </div>
                
                <div class="seo-keyword">
                    <i class="material-icons">search</i>
                    <span><?= e($ad->keyword) ?></span>
                </div>
                
                <div class="seo-meta">
                    <span><i class="material-icons">link</i> <?= e(parse_url($ad->site_url, PHP_URL_HOST)) ?></span>
                    <span><i class="material-icons">timer</i> ~<?= (int)$ad->target_duration /* FIX-R36-W3 (F-A4-06) */ ?>ثانیه</span>
                </div>
                
                <div class="seo-payout">
                    <div class="payout-range">
                        <?php
                        // 🛡️ FIX-Q4-SEO23-10: رقم اعشار بر اساس ارز — کمپین تتری با
                        // مبالغ کسری (مثلاً ۰٫۵ تا ۲) قبلاً با number_format بدون
                        // اعشار به «۱ تا ۲» گرد می‌شد (انتظار اشتباه + شکایت).
                        $adCurrency = strtolower(trim((string)($ad->currency ?? 'irt')));
                        $adDecimals = $adCurrency === 'usdt' ? 2 : 0;
                        ?>
                        <span class="min"><?= fa_number(number_format((float)$ad->min_payout, $adDecimals)) ?></span>
                        <span class="sep">تا</span>
                        <span class="max"><?= fa_number(number_format((float)$ad->max_payout, $adDecimals)) ?></span>
                        <!-- FIX-CYB (بچ تومان): بازهٔ پرداخت با ارز خودِ کلیدواژه (ads.currency) -->
                        <small><?= function_exists('currency_label') ? currency_label($adCurrency) : 'تومان' ?></small>
                    </div>
                    <small class="text-muted">بر اساس امتیاز</small>
                </div>
                
                <div class="seo-info">
                    <small>
                        <i class="material-icons">stars</i>
                        حداقل امتیاز: <?= (int)$ad->min_score /* FIX-R36-W3 (F-A4-06) */ ?>
                    </small>
                    <small>
                        <i class="material-icons">people</i>
                        <?php $mpd = (int)($ad->max_per_day ?? 10); /* همان معنای StartSeoTaskJob: NULL→۱۰، ۰=نامحدود */ ?>
                        <?= $mpd > 0 ? "حداکثر " . fa_number((string)$mpd) . " نفر/روز" : "بدون سقف روزانه" ?>
                    </small>
                    <?php
                    // 🛡️ FIX-SEO3-01 (تصمیم ۱): میانگین رأی مجریان به کمپین —
                    // فقط وقتی رأی ثبت‌شده وجود دارد (batch از کنترلر؛ کلید ad id).
                    $adRating = $ratings[(int)$ad->id] ?? null;
                    if (is_array($adRating) && (int)($adRating['count'] ?? 0) > 0):
                    ?>
                    <small class="seo-community-rating" title="میانگین رأی مجریان به این کمپین">
                        <i class="material-icons">star_rate</i>
                        رأی مجریان: <?= fa_number(number_format((float)($adRating['avg'] ?? 0), 1)) ?> از ۵ (<?= fa_number((int)$adRating['count']) ?>)
                    </small>
                    <?php endif; ?>
                </div>
                
                <button class="btn btn-primary btn-block btn-start-task" 
                        data-id="<?= (int)$ad->id /* FIX-R36-W3 (F-A4-06) */ ?>" 
                        data-title="<?= e($ad->title) ?>">
                    <i class="material-icons">play_arrow</i> شروع تسک
                </button>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
    // 🛡️ FIX-Q4-SEO23-06: صفحه‌بندی سمت کاربر — totalPages از کنترلر محاسبه
    // می‌شد ولی هرگز رندر نمی‌شد؛ فقط ۲۰ آگهی اول قابل مشاهده بود.
    if ((int)($totalPages ?? 1) > 1) {
        $page = (int)($page ?? 1);
        $pageUrl = static function (int $i): string {
            $q = $_GET;
            $q['page'] = $i;
            return e(url('/seo') . '?' . http_build_query($q));
        };
        include view_path('partials.pagination');
        unset($pageUrl);
    }
    ?>
<?php endif; ?>
</div>

<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userseoindex.js') . '"></script>';
include view_path('layouts.user');
?>