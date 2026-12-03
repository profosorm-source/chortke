<?php
$title = $title ?? 'جزئیات اجرای SEO';
$status = (string)($execution->status ?? 'unknown');
$statusLabels = [
    'started' => 'در حال انجام',
    'completed' => 'تکمیل شده',
    'rejected' => 'رد شده',
    'fraud' => 'تقلب/نامعتبر',
    'cancelled' => 'لغو شده',
    'processing' => 'در حال پردازش',
];
$statusClass = match ($status) {
    'completed' => 'success',
    'rejected', 'fraud' => 'danger',
    'cancelled' => 'secondary',
    default => 'warning',
};
$engagement = [];
if (!empty($execution->engagement_data)) {
    $decoded = json_decode((string)$execution->engagement_data, true);
    $engagement = is_array($decoded) ? $decoded : [];
}

// 🛡️ FIX-SEO3-01 (تصمیم ۱ — فعال‌سازی report/rate): وضعیت بازخورد کاربر برای
// همین آگهی (از کنترلر) + قواعد نمایش: گزارش فقط برای در حال انجام/تکمیل‌شده
// و یک‌بار (ادمین‌ها با آلارم آستانه مطلع می‌شوند)؛ امتیاز پس از تکمیل و
// قابل به‌روزرسانی (RatingService رأی موجود را update می‌کند).
$feedback = $feedback ?? null;
$myRating = is_array($feedback) ? $feedback['my_rating'] : null;
$hasReported = is_array($feedback) ? (bool)($feedback['reported'] ?? false) : false;
$avgRating = is_array($feedback) ? (float)($feedback['avg'] ?? 0) : 0.0;
$rateCount = is_array($feedback) ? (int)($feedback['count'] ?? 0) : 0;
$canReport = in_array($status, ['started', 'completed'], true) && !$hasReported;
$canRate = $status === 'completed';
$reportReasons = [
    'site_broken' => 'سایت هدف باز نمی‌شود یا خراب است',
    'mismatch'    => 'محتوای سایت با عنوان/کلمهٔ کلیدی نمی‌خواند',
    'malware'     => 'سایت مشکوک به بدافزار یا فیشینگ است',
    'adult'       => 'محتوای نامناسب دارد',
    'other'       => 'سایر',
];
// 🛡️ FIX-M23R-11 (T23-11 — دلیل ردِ کاربرپسند): متن خام rejection_reason
// حاوی آستانه‌های ضدتقلب است (مثلاً «امتیاز کمتر از حد مجاز (40)» یا ثانیه‌های
// واقعی سپری‌شده) — نمایش آن به مجری، ابزار تیونینگ تقلب می‌دهد. پیام‌های امن
// کاربرپسند نگاشت می‌شوند؛ ادمین همچنان متن خام را در DB/لاگ دارد.
$rejectionText = null;
if (!empty($execution->rejection_reason)) {
    $rawRejection = (string)$execution->rejection_reason;
    // کد ماشینی اولویت دارد؛ ردیف‌های قدیمی (بدون کد) به تطبیق متن برمی‌گردند
    $rejCode = (string)($execution->rejection_code ?? '');
    $rejectionText = match (true) {
        $rejCode === 'incomplete_data' => 'داده‌های تعامل ناقص بود.',
        $rejCode === 'low_score' => 'امتیاز کیفیت شما برای این تسک کافی نبود.',
        $rejCode === 'too_fast' => 'زمان کافی روی این تسک سپری نشده است.',
        $rejCode === 'payout_unavailable' => 'شرایط پرداخت این کمپین در لحظهٔ تکمیل برقرار نبود.',
        $rejCode === 'security_policy' => 'این اجرا توسط سیاست‌های امنیتی پذیرفته نشد.',
        $rejCode === 'not_seo' => 'این آگهی یک تسک سئو نیست.',
        str_contains($rawRejection, 'داده‌های تعامل ناقص') => 'داده‌های تعامل ناقص بود.',
        str_contains($rawRejection, 'امتیاز کمتر از حد مجاز') => 'امتیاز کیفیت شما برای این تسک کافی نبود.',
        str_contains($rawRejection, 'زمان واقعی سپری‌شده') => 'زمان کافی روی این تسک سپری نشده است.',
        str_contains($rawRejection, 'امکان پرداخت') => 'شرایط پرداخت این کمپین در لحظهٔ تکمیل برقرار نبود.',
        str_contains($rawRejection, 'سیاست امنیتی') => 'این اجرا توسط سیاست‌های امنیتی پذیرفته نشد.',
        str_contains($rawRejection, 'تسک سئو نیست') => 'این آگهی یک تسک سئو نیست.',
        default => 'این اجرا در ارزیابی کیفیت پذیرفته نشد.',
    };
}
// 🛡️ FIX-M23R-10 (T23-10): ارز پاداش از خود آگهی — money_label منبع واحد
// نمایشی است (IRT بدون اعشار / USDT با دو اعشار + برچسب)؛ قبلاً number_format
// بدون اعشار و بدون ارز بود و پاداش تتری غلط دیده می‌شد.
$payoutCurrency = trim((string)($ad->currency ?? ''));
$payoutCurrency = ($payoutCurrency === 'usdt') ? 'usdt' : 'irt';
ob_start();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userseo.css') . '">';
?>

<div class="page-header">
    <h4><i class="material-icons">analytics</i> جزئیات اجرای SEO</h4>
    <a href="<?= url('/seo/history') ?>" class="btn btn-secondary"><i class="material-icons">arrow_forward</i> بازگشت به تاریخچه</a>
</div>

<div class="stats-row">
    <div class="stat-card stat-blue"><span class="stat-num"><?= fa_number(number_format((float)($execution->final_score ?? 0), 1)) ?></span><span class="stat-lbl">امتیاز نهایی</span></div>
    <!-- 🛡️ FIX-M23R-10 (T23-10): پاداش با ارز خود آگهی (تومان/تتر + اعشار درست) -->
    <div class="stat-card stat-green"><span class="stat-num"><?= money_label((float)($execution->payout_amount ?? 0), $payoutCurrency) ?></span><span class="stat-lbl">پاداش</span></div>
    <div class="stat-card stat-orange"><span class="stat-num"><?= fa_number(number_format((int)($engagement['duration'] ?? 0))) ?>s</span><span class="stat-lbl">زمان فعال</span></div>
    <!-- 🛡️ FIX-M23R-11 (T23-11): کارت «ریسک/تقلب» (fraud_score خام) حذف شد —
         امتیاز داخلی ضدتقلب به مجری نشان داده نمی‌شود؛ نشان صادقانهٔ وضعیت
         اثبات (سه‌حالته) همان است که در صفحهٔ اجرا هست. -->
</div>

<div class="card border-0 shadow-sm rounded-4 mb-3">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
            <div>
                <h5 class="fw-bold mb-1"><?= e($ad->title ?? $execution->ad_title ?? 'کمپین SEO') ?></h5>
                <p class="text-muted mb-0">کلمه کلیدی: <?= e($ad->keyword ?? $execution->target_keyword ?? '—') ?></p>
            </div>
            <span class="badge bg-<?= $statusClass ?>"><?= e($statusLabels[$status] ?? $status) ?></span>
        </div>
        <?php if (!empty($ad->site_url ?? null)): ?>
            <div class="mt-3 small" dir="ltr"><a href="<?= sanitize_url($ad->site_url) ?>" target="_blank" rel="noopener noreferrer"><?= e($ad->site_url) ?></a></div>
        <?php endif; ?>
        <?php if ($rejectionText !== null): ?><div class="alert alert-warning mt-3 mb-0"><strong>دلیل رد:</strong> <?= e($rejectionText) ?></div><?php endif; ?>
        <?php if (!empty($execution->cancel_reason)): ?><div class="alert alert-secondary mt-3 mb-0"><strong>دلیل لغو:</strong> <?= e($execution->cancel_reason) ?></div><?php endif; ?>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body">
            <h5 class="fw-bold mb-3"><i class="material-icons align-middle">score</i> تفکیک امتیاز</h5>
            <table class="table table-sm">
                <tr><td>زمان</td><td class="text-end"><?= fa_number(number_format((float)($execution->time_score ?? 0), 1)) ?>/30</td></tr>
                <tr><td>اسکرول</td><td class="text-end"><?= fa_number(number_format((float)($execution->scroll_score ?? 0), 1)) ?>/25</td></tr>
                <tr><td>تعامل</td><td class="text-end"><?= fa_number(number_format((float)($execution->interaction_score ?? 0), 1)) ?>/25</td></tr>
                <tr><td>کیفیت</td><td class="text-end"><?= fa_number(number_format((float)($execution->quality_score ?? 0), 1)) ?>/20</td></tr>
                <tr class="fw-bold"><td>نهایی</td><td class="text-end"><?= fa_number(number_format((float)($execution->final_score ?? 0), 1)) ?>/100</td></tr>
            </table>
        </div></div>
    </div>
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body">
            <h5 class="fw-bold mb-3"><i class="material-icons align-middle">fact_check</i> سیگنال‌های تعامل</h5>
            <table class="table table-sm">
                <tr><td>زمان</td><td class="text-end"><?= fa_number(number_format((int)($engagement['duration'] ?? 0))) ?> ثانیه</td></tr>
                <tr><td>عمق اسکرول</td><td class="text-end"><?= fa_number(number_format((float)($engagement['scroll_depth'] ?? 0), 1)) ?>٪</td></tr>
                <tr><td>تعامل‌ها</td><td class="text-end"><?= fa_number(number_format((int)($engagement['interactions'] ?? 0))) ?></td></tr>
                <tr><td>هدف باز شده</td><td class="text-end"><?= !empty($engagement['target_opened']) ? 'بله' : 'خیر' ?></td></tr>
                <tr><td>تغییر فوکوس</td><td class="text-end"><?= fa_number(number_format((int)($engagement['focus_blur_count'] ?? 0))) ?></td></tr>
            </table>
        </div></div>
    </div>
</div>

<!-- 🛡️ FIX-SEO3-01 (تصمیم ۱): بازخورد مجری — گزارش تخلف + امتیازدهی به کمپین -->
<?php if ($canReport || $hasReported || $canRate || $rateCount > 0): ?>
<div class="card border-0 shadow-sm rounded-4 mb-3" id="seoFeedbackCard"
     data-execution-id="<?= (int)$execution->id ?>"
     data-report-url="<?= e(url('/seo/' . (int)$execution->id . '/report')) ?>"
     data-rate-url="<?= e(url('/seo/' . (int)$execution->id . '/rate')) ?>"
     data-csrf="<?= e(csrf_token()) ?>">
    <div class="card-body">
        <h5 class="fw-bold mb-3"><i class="material-icons align-middle">forum</i> بازخورد شما دربارهٔ این کمپین</h5>
        <?php if ($rateCount > 0): ?>
            <div class="small text-muted mb-3" id="seoRatingAvg">
                <i class="material-icons align-middle" style="font-size:16px">star_rate</i>
                میانگین رأی مجریان: <strong><?= fa_number(number_format($avgRating, 1)) ?></strong> از ۵ (<?= fa_number($rateCount) ?> رأی)
            </div>
        <?php endif; ?>
        <div class="row g-3">
            <div class="col-md-6">
                <h6 class="fw-bold"><i class="material-icons align-middle" style="font-size:18px">flag</i> گزارش تخلف</h6>
                <?php if ($hasReported): ?>
                    <div class="alert alert-light mb-0 small" id="seoReportDone">گزارش شما ثبت شده و توسط تیم بررسی می‌شود. ممنون از همراهی شما.</div>
                <?php elseif ($canReport): ?>
                    <div id="seoReportForm">
                        <select class="form-select form-select-sm mb-2" id="seoReportReason" aria-label="دلیل گزارش">
                            <?php foreach ($reportReasons as $value => $label): ?>
                                <option value="<?= e((string)$value) ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <textarea class="form-control form-control-sm mb-2" id="seoReportDescription" rows="2" maxlength="1000" placeholder="توضیح بیشتر (اختیاری)"></textarea>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="seoReportBtn">
                            <i class="material-icons align-middle" style="font-size:16px">flag</i> ثبت گزارش
                        </button>
                    </div>
                <?php else: ?>
                    <p class="small text-muted mb-0">گزارش فقط برای تسک‌های در حال انجام یا تکمیل‌شده فعال است.</p>
                <?php endif; ?>
            </div>
            <div class="col-md-6">
                <h6 class="fw-bold"><i class="material-icons align-middle" style="font-size:18px">star_rate</i> امتیازدهی به کمپین</h6>
                <?php if ($canRate): ?>
                    <div id="seoRateForm">
                        <?php if ($myRating !== null): ?>
                            <p class="small text-muted mb-1">امتیاز فعلی شما: <strong id="seoMyRatingText"><?= fa_number($myRating) ?></strong> از ۵ — با انتخاب دوباره قابل به‌روزرسانی است.</p>
                        <?php endif; ?>
                        <div class="mb-2" role="radiogroup" aria-label="امتیاز شما از ۱ تا ۵">
                            <?php for ($s = 1; $s <= 5; $s++): ?>
                                <button type="button" class="btn btn-sm btn-outline-warning seo-star-btn<?= ($myRating !== null && $s <= (int)$myRating) ? ' active' : '' ?>" data-stars="<?= $s ?>" aria-label="<?= fa_number($s) ?> ستاره">★</button>
                            <?php endfor; ?>
                        </div>
                        <textarea class="form-control form-control-sm mb-2" id="seoRateComment" rows="2" maxlength="500" placeholder="نظر شما دربارهٔ این کمپین (اختیاری — به تبلیغ‌دهنده نمایش داده می‌شود)"></textarea>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="seoRateBtn" disabled>
                            <i class="material-icons align-middle" style="font-size:16px">star</i> ثبت امتیاز
                        </button>
                    </div>
                <?php else: ?>
                    <p class="small text-muted mb-0">پس از تکمیل این تسک می‌توانید به کمپین امتیاز بدهید.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userseoshowexecution.js') . '"></script>';
include view_path('layouts.user');
?>
