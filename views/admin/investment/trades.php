<?php
$title  = 'تاریخچه تریدها';

ob_start();
?>
<div id="investmentRoot" data-base="<?= url('/admin/investment') ?>" data-withdrawals-base="<?= url('/admin/investment/withdrawals') ?>" data-apply-url="<?= url('/admin/investment/apply-profit') ?>" data-trades-base="<?= url('/admin/investment/trades') ?>" data-trades-store="<?= url('/admin/investment/trades/store') ?>" data-trades-list="<?= url('/admin/investment/trades') ?>"></div>
<?php
$trades      = $trades      ?? [];
$stats       = $stats       ?? null;
$total       = $total       ?? 0;
$totalPages  = $totalPages  ?? 1;
$currentPage = $currentPage ?? 1;
$filters     = $filters     ?? [];

// 🛡️ FIX-S21-5 (ممیزی S21): $filters['status'] خام از query('status') به ویو می‌آمد و
// در href="...?status=..." بدون escape درون‌یابی می‌شد → reflected XSS در پنل ادمین
// (breakout از اتریبیوت با " ). e() در منبع: برای مقادیر whitelist (open/closed) عین قبل؛
// برای بار مخرب، encode مانع breakout می‌شود و مقایسه‌های === صرفاً غیر-active می‌شوند.
$statusQ    = e((string)($filters['status']    ?? ''));
$directionQ = e((string)($filters['direction'] ?? ''));
?>


<?php
// محاسبه نسبت‌ها برای ticker
$winRate = ($stats && ($stats->total ?? 0) > 0)
    ? round(($stats->profit_count / $stats->total) * 100, 1)
    : 0;
$lossRate = 100 - $winRate;
?>

<!-- ══ HERO ══ -->
<div class="tr-hero">
    <div class="tr-hero-left">
        <div class="tr-hero-icon">
            <span class="material-icons">candlestick_chart</span>
        </div>
        <div>
            <h1 class="tr-hero-title">تاریخچه تریدها</h1>
            <p class="tr-hero-sub">مدیریت و نظارت بر معاملات — <?= fa_number(number_format($total)) ?> ترید ثبت‌شده</p>
        </div>
    </div>
    <div class="tr-hero-right">
        <a href="<?= url('/admin/investment/trades/create') ?>" class="tr-btn tr-btn-primary">
            <span class="material-icons">add_chart</span>
            ثبت ترید جدید
        </a>
        <a href="<?= url('/admin/investment') ?>" class="tr-btn tr-btn-secondary">
            <span class="material-icons">arrow_forward</span>
            بازگشت
        </a>
    </div>
</div>

<!-- ══ STATS ══ -->
<?php if ($stats): ?>
<div class="tr-stats">
    <!-- مجموع -->
    <div class="tr-stat">
        <div class="tr-stat-glow"></div>
        <div class="tr-stat-icon"><span class="material-icons">bar_chart</span></div>
        <div class="tr-stat-label">مجموع تریدها</div>
        <div class="tr-stat-val gold"><?= fa_number(number_format((int)($stats->total ?? 0))) ?></div>
    </div>
    <!-- باز -->
    <div class="tr-stat">
        <div class="tr-stat-glow"></div>
        <div class="tr-stat-icon"><span class="material-icons">pending</span></div>
        <div class="tr-stat-label">باز</div>
        <div class="tr-stat-val"><?= fa_number(number_format((int)($stats->open_count ?? 0))) ?></div>
    </div>
    <!-- سودده -->
    <div class="tr-stat">
        <div class="tr-stat-glow"></div>
        <div class="tr-stat-icon"><span class="material-icons">trending_up</span></div>
        <div class="tr-stat-label">سودده</div>
        <div class="tr-stat-val up"><?= fa_number(number_format((int)($stats->profit_count ?? 0))) ?></div>
    </div>
    <!-- ضررده -->
    <div class="tr-stat">
        <div class="tr-stat-glow"></div>
        <div class="tr-stat-icon"><span class="material-icons">trending_down</span></div>
        <div class="tr-stat-label">ضررده</div>
        <div class="tr-stat-val dn"><?= fa_number(number_format((int)($stats->loss_count ?? 0))) ?></div>
    </div>
    <!-- win rate -->
    <div class="tr-stat">
        <div class="tr-stat-glow"></div>
        <div class="tr-stat-icon"><span class="material-icons">percent</span></div>
        <div class="tr-stat-label">Win Rate</div>
        <div class="tr-stat-val gold"><?= $winRate ?>%</div>
    </div>
</div>
<?php endif; ?>

<!-- ══ FILTER ══ -->
<div class="tr-filter">
    <span class="tr-filter-label">فیلتر:</span>

    <!-- وضعیت -->
    <div class="tr-seg">
        <?php
        $sBase = url('/admin/investment/trades') . ($directionQ ? '?direction='.$directionQ : '');
        ?>
        <a href="<?= url('/admin/investment/trades') ?><?= $directionQ ? '?direction='.$directionQ : '' ?>"
           class="tr-seg-btn <?= !$statusQ ? 'active' : '' ?>">همه</a>
        <a href="<?= $sBase . ($directionQ ? '&' : '?') ?>status=open"
           class="tr-seg-btn <?= $statusQ==='open' ? 'active' : '' ?>">
            <span class="material-icons">pending</span>باز
        </a>
        <a href="<?= $sBase . ($directionQ ? '&' : '?') ?>status=closed"
           class="tr-seg-btn <?= $statusQ==='closed' ? 'active' : '' ?>">
            <span class="material-icons">check_circle</span>بسته
        </a>
    </div>

    <span >|</span>

    <!-- جهت -->
    <div class="tr-seg">
        <?php
        $dBase = url('/admin/investment/trades') . ($statusQ ? '?status='.$statusQ : '');
        ?>
        <a href="<?= url('/admin/investment/trades') ?><?= $statusQ ? '?status='.$statusQ : '' ?>"
           class="tr-seg-btn <?= !$directionQ ? 'active' : '' ?>">همه جهت‌ها</a>
        <a href="<?= $dBase . ($statusQ ? '&' : '?') ?>direction=buy"
           class="tr-seg-btn <?= $directionQ==='buy' ? 'active-buy' : '' ?>">
            <span class="material-icons">arrow_upward</span>خرید
        </a>
        <a href="<?= $dBase . ($statusQ ? '&' : '?') ?>direction=sell"
           class="tr-seg-btn <?= $directionQ==='sell' ? 'active-sell' : '' ?>">
            <span class="material-icons">arrow_downward</span>فروش
        </a>
    </div>
</div>

<!-- ══ TABLE ══ -->
<div class="tr-table-wrap">
    <div class="tr-table-head">
        <h3>
            <span class="material-icons">format_list_bulleted</span>
            لیست تریدها
        </h3>
        <span class="tr-count-badge"><?= fa_number(number_format($total)) ?> ترید</span>
    </div>

    <?php if (empty($trades)): ?>
    <div class="tr-empty">
        <div class="tr-empty-icon"><span class="material-icons">candlestick_chart</span></div>
        <h3>هیچ ترید‌ای یافت نشد</h3>
        <p>با فیلتر انتخابی نتیجه‌ای وجود ندارد</p>
    </div>
    <?php else: ?>
    <div >
        <table class="tr-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>جفت ارز</th>
                    <th>جهت</th>
                    <th>وضعیت</th>
                    <th>قیمت باز</th>
                    <th>قیمت بسته</th>
                    <th>سود/ضرر (USDT)</th>
                    <th>تاریخ باز</th>
                    <th>توضیح</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($trades as $t):
                    $pnl    = (float)($t->profit_loss_amount ?? 0);
                    $isUp   = $pnl > 0;
                    $isZero = $pnl == 0;
                    $dir    = strtolower($t->direction ?? 'buy');
                    $status = strtolower($t->status ?? 'open');
                    // FIX-X80d: ستون واقعی «pair» خوانده نمی‌شد → همهٔ ردیف‌ها
                    // به‌اشتباه «BTC/USDT» (پیش‌فرض هاردکد) نشان داده می‌شدند.
                    $pair   = $t->pair ?? $t->trading_pair ?? ($t->symbol ?? '—');
                    $sym    = explode('/', $pair)[0] ?? 'BTC';
                ?>
                <tr>
                    <td><span class="tr-id">#<?= (int)$t->id ?></span></td>
                    <td>
                        <div class="tr-pair">
                            <div class="tr-pair-icon"><?= e(mb_substr($sym,0,1)) ?></div>
                            <?= e($pair) ?>
                        </div>
                    </td>
                    <td>
                        <span class="tr-dir <?= $dir ?>">
                            <span class="material-icons"><?= $dir==='buy' ? 'arrow_upward' : 'arrow_downward' ?></span>
                            <?= $dir==='buy' ? 'خرید' : 'فروش' ?>
                        </span>
                    </td>
                    <td>
                        <?php
                        $stIco = ['open'=>'pending','closed'=>'check_circle','stopped'=>'cancel'];
                        $stLbl = ['open'=>'باز','closed'=>'بسته','stopped'=>'متوقف'];
                        ?>
                        <span class="tr-status <?= e($status) ?>">
                            <span class="material-icons"><?= $stIco[$status] ?? 'help' ?></span>
                            <?= $stLbl[$status] ?? e((string)$status) ?>
                        </span>
                    </td>
                    <td><span class="tr-price"><?= fa_number(number_format((float)($t->open_price ?? 0), 4)) ?></span></td>
                    <td><span class="tr-price"><?= $t->close_price ? fa_number(number_format((float)$t->close_price, 4)) : '—' ?></span></td>
                    <td>
                        <?php $pctClosed = $status === 'closed' ? (float)($t->profit_loss_percent ?? 0) : null; ?>
                        <span class="tr-pnl <?= $isZero ? 'zero' : ($isUp ? 'up' : 'dn') ?>">
                            <span class="material-icons"><?= $isZero ? 'remove' : ($isUp ? 'arrow_drop_up' : 'arrow_drop_down') ?></span>
                            <?= $isUp ? '+' : '' ?><?= fa_number(number_format($pnl, 4)) ?>
                        </span>
                        <?php if ($pctClosed !== null): ?>
                        <span class="tr-pct <?= $pctClosed >= 0 ? 'up' : 'dn' ?>"><?= $pctClosed >= 0 ? '+' : '' ?><?= fa_number(number_format($pctClosed, 2)) ?>%</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="tr-date"><?= to_jalali($t->open_time ?? $t->created_at) ?></span></td>
                    <td><span class="tr-note" title="<?= e($t->note ?? $t->description ?? '') ?>"><?= e($t->note ?? $t->description ?? '—') ?></span></td>
                    <td>
                        <?php if ($status === 'open'): ?>
                        <?php // FIX-X80: قیمت باز و جهت برای پیش‌نمایش زندهٔ درصد به مودال داده می‌شود ?>
                        <button class="tr-close-btn" data-click="openCloseModal" data-args="<?= (int)$t->id ?>|<?= e(addslashes($pair)) ?>|<?= e((string)(float)($t->open_price ?? 0)) ?>|<?= e($dir) ?>">
                            <span class="material-icons">close</span>
                            بستن
                        </button>
                        <?php else: ?>
                        <span >—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php
    /* FIX-R28B: pager دست‌ساز tr-pagination (پنجرهٔ ±۲ با چسباندن خام status/direction بعد از page)
       حذف شد → partial مشترک (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی). همان منطق قدیمی «فقط مقدار truthy»
       ($statusQ ? ...) با array_filter روی $filters خام (منبع whitelist سگمنت‌های بالا) بازسازی شد؛
       مقادیر با http_build_query (query-encoded) در $pageUrl کلوژر می‌روند — هم‌قرارداد RAW خروجی
       partial؛ $currentPage/$totalPages از کنترلر (AdminInvestmentController:136-143). */
    $totalPages = (int)($totalPages ?? 1);
    if ($totalPages > 1):
        $pgFilters = array_filter(['status' => $filters['status'] ?? null, 'direction' => $filters['direction'] ?? null]);
        $pageUrl   = static function (int $i) use ($pgFilters): string {
            return url('/admin/investment/trades') . '?' . http_build_query(array_merge($pgFilters, ['page' => $i]));
        };
    ?>
    <?php include view_path('partials.pagination'); ?>
    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- ══ MODAL بستن ترید ══ -->
<div class="tr-modal-overlay" id="closeOverlay">
    <div class="tr-modal">
        <div class="tr-modal-head">
            <div class="tr-modal-title">
                <span class="material-icons">close</span>
                بستن ترید
            </div>
            <button class="tr-modal-x" data-click="closeModal" aria-label="بستن">
                <span class="material-icons">close</span>
            </button>
        </div>
        <div class="tr-modal-body">
            <p id="closeModalDesc">در حال بستن ترید...</p>
            <div class="tr-input-wrap">
                <label>قیمت بستن (اختیاری)</label>
                <input type="number" id="closePrice" class="tr-input" step="0.0001" placeholder="مثال: 43250.0000">
            </div>
            <div class="tr-input-wrap">
                <label>مقدار سود/ضرر (USDT)</label>
                <input type="number" id="closePnl" class="tr-input" step="0.0001" placeholder="مثبت=سود، منفی=ضرر">
            </div>
            <?php // FIX-X80: درصد محاسبه‌شده از قیمت باز/بسته (سمت سرور هم به‌عنوان مرجع محاسبه می‌شود) ?>
            <div class="tr-input-wrap">
                <label>درصد سود/ضرر (خودکار از قیمت باز/بسته)</label>
                <input type="text" id="closePctPreview" class="tr-input" readonly placeholder="قیمت بستن را وارد کنید...">
            </div>
            <div class="tr-input-wrap">
                <label>توضیح</label>
                <input type="text" id="closeNote" class="tr-input" placeholder="دلیل بستن...">
            </div>
        </div>
        <div class="tr-modal-foot">
            <button class="tr-btn tr-btn-cancel-sm" data-click="closeModal">
                <span class="material-icons">close</span> انصراف
            </button>
            <button class="tr-btn tr-btn-danger" id="closeConfirmBtn" data-click="doClose">
                <span class="material-icons">check</span> بستن ترید
            </button>
        </div>
    </div>
</div>

<!-- Toasts -->
<div class="tr-toasts" id="trToasts"></div>




<?php
// 🛡️ FIX-ADMIN-PAGE-JS-WIRING (trades.php): بلاک پایانی این ویو تگ بازکننده‌ی
// PHP نداشت — خطوط $styles و include لی‌اوت به‌صورت متن خام رندر می‌شدند و
// صفحه بدون لی‌اوت و با متن لوظِ کد در انتهایش نمایش داده می‌شد (باگ از
// زمان قبل از این اصلاحات؛ در zip اصلی هم وجود داشت).
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/admininvestmenttrades.css') . '">';
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/investment.js') . '"></script>';
$content = ob_get_clean(); include view_path('layouts.admin'); ?>
