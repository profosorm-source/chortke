<?php
$title = 'مرکز سرمایه‌گذاری';
$hideSidebar = true;

$activeInvestment = $activeInvestment ?? null;
$canWithdraw      = $canWithdraw ?? ['allowed' => false, 'reason' => ''];
$profitHistory    = $profitHistory ?? [];
$recentTrades     = $recentTrades ?? [];
$withdrawals      = $withdrawals ?? [];
$settings         = $settings ?? [];
$isDepositLocked  = (bool)($isDepositLocked ?? false);

// داده‌های پنل «تاریخچه کامل» (از همان لودر مشترک کنترلر)
$profits     = $profits ?? [];
$total       = (int)($total ?? 0);
$totalPages  = (int)($totalPages ?? 1);
$currentPage = (int)($currentPage ?? 1);

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای: همه بخش‌های ماژول سرمایه‌گذاری (نمای کلی،
// ثبت پلن، تاریخچه کامل، برداشت‌ها و بازار) به‌صورت پنل‌های همین صفحه تعریف
// می‌شوند؛ روترهای قدیمی create / profit-history صرفاً alias هستند.
$allowedSections = ['overview', 'create', 'profit', 'withdrawals', 'market'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'overview';

$hasActiveInvestment = !empty($activeInvestment);
$initialAmount = $hasActiveInvestment ? (float)($activeInvestment->amount ?? 0) : 0.0;
$currentBalance = $hasActiveInvestment ? (float)($activeInvestment->current_balance ?? 0) : 0.0;
$profit = $hasActiveInvestment ? ($currentBalance - $initialAmount) : 0.0;
// FIX-X103: بدون پلن فعال مبنایی برای درصد نیست → null (رندر «—») نه +0% جعلی
$profitPct = $initialAmount > 0 ? round(($profit / $initialAmount) * 100, 2) : null;
$isPositive = $profit >= 0;
$balancePct = $initialAmount > 0 ? min(200, max(0, ($currentBalance / $initialAmount) * 100)) : 0;
$canCreateInvestment = !$hasActiveInvestment && !$isDepositLocked;
$pendingWithdrawals = 0;
foreach ($withdrawals as $w) {
    if (($w->status ?? '') === 'pending') {
        $pendingWithdrawals++;
    }
}

// داده‌های ویزارد ثبت (مثل ویو قدیمی create)
$minAmount = (float)($settings['min_amount'] ?? 10);
$maxAmount = max($minAmount, (float)($settings['max_amount'] ?? 10000));
$feePercent = (float)($settings['site_fee_percent'] ?? 10);
$depositLock = (int)($settings['deposit_lock'] ?? 7);
$withdrawalCooldown = (int)($settings['withdrawal_cooldown'] ?? 7);
$quickMid = min($maxAmount, max($minAmount, $minAmount * 5));
$walletUsdt = (float)($walletBalance ?? ($user->wallet_usdt ?? $user->usdt_balance ?? $user->balance_usdt ?? 0));

// FIX-R7 (تصمیم محصول — currency mode سرتاسری): قالب تومانی/تتری.
// ارز فعال = currency_mode (از سرویس؛ پیش‌فرض irt/تومان) برای رکوردهای جدید و
// عناصر سیستمی؛ ارز رکورد فعال از ستون currency خودش (legacy → usdt).
$cur = strtolower(trim((string)($settings['currency'] ?? 'irt')));
$cur = $cur === 'usdt' ? 'usdt' : 'irt';
$curUnit = $cur === 'usdt' ? 'USDT' : 'تومان';
$curDec  = $cur === 'usdt' ? 2 : 0;
$curDec4 = $cur === 'usdt' ? 4 : 0;
$invCur  = $hasActiveInvestment && function_exists('investment_currency_of')
    ? investment_currency_of($activeInvestment)
    : ($hasActiveInvestment ? 'usdt' : $cur);
$invUnit = $invCur === 'usdt' ? 'USDT' : 'تومان';
$invDec  = $invCur === 'usdt' ? 2 : 0;

// داده‌های آماری پنل تاریخچه کامل (مثل ویو قدیمی profit-history)
// FIX-R7: جمع‌ها به تفکیک ارز محاسبه می‌شوند (تاریخچه می‌تواند ارز مخلوط
// داشته باشد)؛ گروهِ غالب (بیشترین ردیف؛ تساوی → ارز فعال) نمایش داده می‌شود
// و هر ردیف جدول با بَج ارز خودش می‌آید.
$profitSumsByCur = [];
$profitCountsByCur = [];
foreach ($profits as $p) {
    $pCur = function_exists('investment_currency_of') ? investment_currency_of($p) : 'usdt';
    $amt = (float)($p->net_amount ?? $p->amount ?? 0);
    $profitSumsByCur[$pCur] = ($profitSumsByCur[$pCur] ?? 0.0) + $amt;
    $profitCountsByCur[$pCur] = ($profitCountsByCur[$pCur] ?? 0) + 1;
}
$histCur = $cur;
$histBest = -1;
foreach ($profitCountsByCur as $hc => $cnt) {
    if ($cnt > $histBest || ($cnt === $histBest && $hc === $cur)) {
        $histBest = $cnt;
        $histCur = $hc;
    }
}
$histUnit = $histCur === 'usdt' ? 'USDT' : 'تومان';
$histDec = $histCur === 'usdt' ? 4 : 0;
$totalProfit = 0.0;
$totalLoss = 0.0;
$profitCount = 0;
$lossCount = 0;
foreach ($profits as $p) {
    $pCur = function_exists('investment_currency_of') ? investment_currency_of($p) : 'usdt';
    if ($pCur !== $histCur) {
        continue;
    }
    $amt = (float)($p->net_amount ?? $p->amount ?? 0);
    if ($amt >= 0) {
        $totalProfit += $amt;
        $profitCount++;
    } else {
        $totalLoss += $amt;
        $lossCount++;
    }
}
$netResult = $totalProfit + $totalLoss;

ob_start();
?>

<div id="investmentRoot"
     class="inv-wrap"
     data-withdraw-url="<?= e(url('/investment/withdraw')) ?>"
     data-csrf="<?= e(csrf_token()) ?>"
     data-currency="<?= e($cur) ?>">

    <section class="inv-hub-hero">
        <div class="inv-hub-hero__main">
            <div class="inv-hub-hero__icon"><i class="material-icons">trending_up</i></div>
            <div>
                <div class="inv-hub-hero__eyebrow">Hub &amp; Spoke Investment Console</div>
                <h1 class="inv-hub-hero__title">مرکز سرمایه‌گذاری</h1>
                <p class="inv-hub-hero__sub">مدیریت پلن فعال، ثبت پلن جدید، تاریخچه عملکرد و آخرین معاملات از یک مرکز واحد.</p>
            </div>
        </div>
        <div class="inv-hub-hero__side">
            <a href="<?= url('/dashboard') ?>" class="inv-btn inv-btn-panel">
                <i class="material-icons">dashboard</i>
                بازگشت به پنل کاربری
            </a>
            <div class="inv-status-pill <?= $hasActiveInvestment ? 'is-live' : 'is-idle' ?>">
                <span class="inv-status-pill__dot"></span>
                <?= $hasActiveInvestment ? 'پلن فعال' : 'بدون پلن فعال' ?>
            </div>
            <?php if ($canCreateInvestment): ?>
                <button type="button" class="inv-btn inv-btn-primary" data-inv-section="create">
                    <i class="material-icons">add</i>
                    سرمایه‌گذاری جدید
                </button>
            <?php else: ?>
                <button type="button" class="inv-btn inv-btn-ghost" data-inv-section="profit">
                    <i class="material-icons">receipt_long</i>
                    مشاهده تاریخچه
                </button>
            <?php endif; ?>
        </div>
    </section>

    <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only; in-page sidebar removed -->

        <main class="inv-hub-main">
            <!-- تب‌های ناوبری هاب سرمایه‌گذاری (تک‌صفحه‌ای) -->
            <nav class="inv-hub-subnav" aria-label="بخش‌های هاب سرمایه‌گذاری" style="display:flex; gap:10px; margin-bottom:24px; border-bottom:1px solid var(--inv-border,#181F2A); padding-bottom:14px; flex-wrap:wrap;">
                <button type="button" class="<?= $initialSection === 'overview' ? 'active' : '' ?> inv-hub-tab" data-inv-section="overview"><span class="material-icons" style="font-size:20px; color:#F0B90B;">space_dashboard</span> نمای کلی</button>
                <button type="button" class="<?= $initialSection === 'create' ? 'active' : '' ?> inv-hub-tab" data-inv-section="create" <?= !$canCreateInvestment ? 'disabled style="opacity:0.5; cursor:not-allowed;"' : '' ?>><span class="material-icons" style="font-size:20px; color:#10b981;">add_chart</span> سرمایه‌گذاری جدید</button>
                <button type="button" class="<?= $initialSection === 'profit' ? 'active' : '' ?> inv-hub-tab" data-inv-section="profit"><span class="material-icons" style="font-size:20px; color:#3b82f6;">receipt_long</span> تاریخچه سود و زیان</button>
                <button type="button" class="<?= $initialSection === 'withdrawals' ? 'active' : '' ?> inv-hub-tab" data-inv-section="withdrawals"><span class="material-icons" style="font-size:20px; color:#f59e0b;">payments</span> برداشت‌ها<?= $pendingWithdrawals > 0 ? ' (' . fa_number(number_format($pendingWithdrawals)) . ')' : '' ?></button>
                <button type="button" class="<?= $initialSection === 'market' ? 'active' : '' ?> inv-hub-tab" data-inv-section="market"><span class="material-icons" style="font-size:20px; color:#94a3b8;">candlestick_chart</span> معاملات بازار</button>
            </nav>
            <style nonce="<?= e(csp_nonce()) ?>">
                .inv-hub-panel{display:none;}
                .inv-hub-panel.active{display:block;}
                .inv-hub-tab{background:transparent;border:none;color:inherit;font-weight:700;padding:10px 16px;border-radius:12px;cursor:pointer;display:inline-flex;align-items:center;gap:8px;font-family:inherit;font-size:0.93rem;}
                .inv-hub-tab.active{background:rgba(240,185,11,0.15);color:#F0B90B;}
                button.inv-btn,button.inv-spoke-card,button.inv-section__more{font-family:inherit;text-align:start;}
            </style>

            <!-- ═══ پنل ۱: نمای کلی ═══ -->
            <div class="inv-hub-panel <?= $initialSection === 'overview' ? 'active' : '' ?>" data-inv-panel="overview">
            <div class="inv-risk-banner">
                <i class="material-icons">warning_amber</i>
                <span><strong>هشدار ریسک:</strong> سرمایه‌گذاری در بازارهای مالی دارای ریسک بالاست و احتمال ضرر تا ۱۰۰٪ وجود دارد. فقط با سرمایه‌ای وارد شوید که توان از دست دادنش را دارید.</span>
            </div>

            <?php if ($isDepositLocked): ?>
                <div class="inv-alert inv-alert--info">
                    <i class="material-icons">lock_clock</i>
                    <span>به دلیل برداشت اخیر، تا پایان دوره قفل امکان سرمایه‌گذاری جدید ندارید.</span>
                </div>
            <?php endif; ?>

            <!-- FIX-HUB-NAV-DEDUP: shortcut cards removed — sections reachable via tab bar -->
            <section class="inv-stats" aria-label="آمار سرمایه‌گذاری">
                <div class="inv-stat inv-stat--gold">
                    <div class="inv-stat__icon"><i class="material-icons">account_balance</i></div>
                    <div class="inv-stat__body">
                        <span class="inv-stat__lbl">سرمایه اولیه</span>
                        <span class="inv-stat__val inv-num"><?= fa_number(number_format($initialAmount, $invDec)) ?></span>
                        <span class="inv-stat__unit"><?= e($invUnit) ?></span>
                    </div>
                </div>
                <div class="inv-stat <?= $isPositive ? 'inv-stat--green' : 'inv-stat--red' ?>">
                    <div class="inv-stat__icon"><i class="material-icons">account_balance_wallet</i></div>
                    <div class="inv-stat__body">
                        <span class="inv-stat__lbl">موجودی فعلی</span>
                        <span class="inv-stat__val inv-num"><?= fa_number(number_format($currentBalance, $invDec)) ?></span>
                        <span class="inv-stat__unit"><?= e($invUnit) ?></span>
                    </div>
                </div>
                <div class="inv-stat <?= $isPositive ? 'inv-stat--green' : 'inv-stat--red' ?>">
                    <div class="inv-stat__icon"><i class="material-icons"><?= $isPositive ? 'trending_up' : 'trending_down' ?></i></div>
                    <div class="inv-stat__body">
                        <span class="inv-stat__lbl">سود / زیان</span>
                        <span class="inv-stat__val inv-num"><?= $profit >= 0 ? '+' : '' ?><?= fa_number(number_format($profit, 2)) ?></span>
                        <span class="inv-stat__pct <?= $profitPct === null ? '' : ($isPositive ? 'inv-stat__pct--up' : 'inv-stat__pct--down') ?>"><?= $profitPct === null ? '—' : (($profitPct >= 0 ? '+' : '') . fa_number(number_format($profitPct, 2)) . '%') ?></span>
                    </div>
                </div>
                <div class="inv-stat inv-stat--blue">
                    <div class="inv-stat__icon"><i class="material-icons">pending_actions</i></div>
                    <div class="inv-stat__body">
                        <span class="inv-stat__lbl">برداشت‌های اخیر</span>
                        <span class="inv-stat__val inv-num"><?= fa_number(number_format(count($withdrawals))) ?></span>
                        <span class="inv-stat__unit"><?= $pendingWithdrawals > 0 ? $pendingWithdrawals . ' در انتظار بررسی' : 'بدون درخواست معلق' ?></span>
                    </div>
                </div>
            </section>

            <?php if ($hasActiveInvestment): ?>
                <section class="inv-plan-card">
                    <div class="inv-plan-card__header">
                        <div class="inv-plan-card__title">
                            <i class="material-icons">verified</i>
                            پلن فعال شما
                        </div>
                        <span class="inv-badge inv-badge--active"><span class="inv-badge__dot"></span> فعال</span>
                    </div>
                    <div class="inv-plan-card__body">
                        <div class="inv-plan-grid">
                            <div class="inv-plan-metric">
                                <span>شناسه پلن</span>
                                <strong class="inv-num">#<?= e((string)($activeInvestment->id ?? '—')) ?></strong>
                            </div>
                            <div class="inv-plan-metric">
                                <span>تاریخ شروع</span>
                                <strong><?= to_jalali($activeInvestment->start_date ?? $activeInvestment->created_at ?? '') ?></strong>
                            </div>
                            <div class="inv-plan-metric">
                                <span>آخرین محاسبه</span>
                                <strong><?= !empty($activeInvestment->last_profit_date) ? to_jalali($activeInvestment->last_profit_date) : 'هنوز ثبت نشده' ?></strong>
                            </div>
                        </div>

                        <div class="inv-progress-wrap">
                            <div class="inv-progress-label">
                                <span>نسبت موجودی فعلی به سرمایه اولیه</span>
                                <span class="inv-num"><?= fa_number(number_format($balancePct, 1)) ?>%</span>
                            </div>
                            <div class="inv-progress">
                                <div class="inv-progress__bar <?= $isPositive ? 'inv-progress__bar--up' : 'inv-progress__bar--down' ?>" data-width="<?= e((string)min(100, $balancePct)) ?>%"></div>
                            </div>
                        </div>

                        <div class="inv-actions">
                            <?php if (!empty($canWithdraw['allowed'])): ?>
                                <?php if ($profit > 0): ?>
                                    <button class="inv-action-btn inv-action-btn--profit" type="button" data-action="request-withdrawal" data-type="profit_only">
                                        <i class="material-icons">savings</i>
                                        <span>
                                            <strong>برداشت سود</strong>
                                            <small class="inv-num"><?= fa_number(number_format($profit, $invDec)) ?> <?= e($invUnit) ?></small>
                                        </span>
                                    </button>
                                <?php endif; ?>
                                <button class="inv-action-btn inv-action-btn--close" type="button" data-action="request-withdrawal" data-type="full_close">
                                    <i class="material-icons">exit_to_app</i>
                                    <span>
                                        <strong>بستن و برداشت کامل</strong>
                                        <small class="inv-num"><?= fa_number(number_format($currentBalance, $invDec)) ?> <?= e($invUnit) ?></small>
                                    </span>
                                </button>
                            <?php else: ?>
                                <div class="inv-cooldown-notice">
                                    <i class="material-icons">schedule</i>
                                    <span><?= e($canWithdraw['reason'] ?? 'در حال حاضر امکان برداشت وجود ندارد.') ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            <?php else: ?>
                <section class="inv-empty inv-empty--hub">
                    <div class="inv-empty__icon"><i class="material-icons">trending_up</i></div>
                    <h3>هنوز پلن سرمایه‌گذاری فعال ندارید</h3>
                    <p>از همین مرکز، سرمایه‌گذاری جدید را با فرم مرحله‌ای و کنترل ریسک شروع کنید.</p>
                    <?php if ($canCreateInvestment): ?>
                        <button type="button" class="inv-btn inv-btn-primary mt-2" data-inv-section="create">
                            <i class="material-icons">add</i>
                            شروع سرمایه‌گذاری
                        </button>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section id="performance" class="inv-section">
                <div class="inv-section__header">
                    <i class="material-icons">history</i>
                    <h2>خلاصه تاریخچه سود و زیان</h2>
                    <button type="button" class="inv-section__more" data-inv-section="profit">مشاهده کامل <i class="material-icons">chevron_left</i></button>
                </div>
                <?php if (empty($profitHistory)): ?>
                    <div class="inv-section-empty">
                        <i class="material-icons">show_chart</i>
                        <strong>هنوز رکوردی وجود ندارد</strong>
                        <span>پس از محاسبه سود/زیان، آخرین رکوردها اینجا نمایش داده می‌شود.</span>
                    </div>
                <?php else: ?>
                    <div class="inv-table-wrap">
                        <table class="inv-table">
                            <thead>
                                <tr>
                                    <th>دوره</th>
                                    <th>درصد</th>
                                    <th>سود/زیان خالص</th>
                                    <th>موجودی بعد</th>
                                    <th>نوع</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($profitHistory as $p): ?>
                                    <?php
                                        // FIX-X103: جدول investment_profits ستون درصد/daily_rate ندارد →
                                        // fallback قدیمی همیشه 0 می‌داد («+0%» جعلی). درصد واقعی از دو
                                        // ستون مقتدر خود رکورد مشتق می‌شود (net/balance_before)؛ بدون مبنا «—».
                                        $pctBase = (float)($p->balance_before ?? 0);
                                        $pct = $pctBase > 0 ? round(((float)($p->net_amount ?? $p->amount ?? 0)) / $pctBase * 100, 2) : null;
                                        $net = (float)($p->net_amount ?? $p->amount ?? 0);
                                        $balanceAfter = (float)($p->balance_after ?? 0);
                                        $type = (string)($p->type ?? $p->profit_type ?? ($net >= 0 ? 'profit' : 'loss'));
                                        // FIX-R7: هر ردیف سود/زیان با ارز خودش (ستون currency؛ legacy → usdt)
                                        $pUnit = (function_exists('investment_currency_of') ? investment_currency_of($p) : 'usdt') === 'usdt' ? 'USDT' : 'تومان';
                                        $pDec = $pUnit === 'USDT' ? 2 : 0;
                                    ?>
                                    <tr>
                                        <td><?= !empty($p->period_date) ? to_jalali((string)$p->period_date) : e((string)($p->period ?? $p->date ?? '—')) ?></td>
                                        <td class="inv-num"><span class="inv-pct <?= $pct === null ? '' : ($pct >= 0 ? 'inv-pct--up' : 'inv-pct--down') ?>"><?= $pct === null ? '—' : (($pct >= 0 ? '+' : '') . fa_number(number_format($pct, 2)) . '%') ?></span></td>
                                        <td class="inv-num <?= $net >= 0 ? 'inv-text-up' : 'inv-text-down' ?>"><?= $net >= 0 ? '+' : '' ?><?= fa_number(number_format($net, $pDec)) ?> <?= e($pUnit) ?></td>
                                        <td class="inv-num"><?= fa_number(number_format($balanceAfter, $pDec)) ?></td>
                                        <td><span class="inv-badge <?= $type === 'profit' ? 'inv-badge--active' : 'inv-badge--danger' ?>"><?= $type === 'profit' ? 'سود' : 'زیان' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            </div><!-- /inv-hub-panel overview -->

            <!-- ═══ پنل ۲: سرمایه‌گذاری جدید (ویزارد) ═══ -->
            <div class="inv-hub-panel <?= $initialSection === 'create' ? 'active' : '' ?>" data-inv-panel="create">
                <?php if (!$canCreateInvestment): ?>
                    <div class="inv-empty inv-empty--hub">
                        <div class="inv-empty__icon"><i class="material-icons">lock</i></div>
                        <h3><?= $hasActiveInvestment ? 'شما یک پلن فعال دارید' : 'سرمایه‌گذاری جدید فعلاً قفل است' ?></h3>
                        <p><?= $hasActiveInvestment ? 'برای ایجاد پلن جدید، ابتدا باید پلن فعلی تسویه شود.' : 'به دلیل برداشت اخیر، تا پایان دوره قفل امکان سرمایه‌گذاری جدید ندارید.' ?></p>
                        <button type="button" class="inv-btn inv-btn-primary mt-2" data-inv-section="overview">
                            <i class="material-icons">space_dashboard</i>
                            بازگشت به نمای کلی
                        </button>
                    </div>
                <?php else: ?>
                <div id="investmentCreateRoot"
                     data-store-url="<?= e(url('/investment/store')) ?>"
                     data-redirect-url="<?= e(url('/investment')) ?>"
                     data-csrf="<?= e(csrf_token()) ?>"
                     data-min="<?= e(number_format($minAmount, 8, '.', '')) ?>"
                     data-max="<?= e(number_format($maxAmount, 8, '.', '')) ?>"
                     data-fee="<?= e(number_format($feePercent, 8, '.', '')) ?>"
                     data-currency="<?= e($cur) ?>">

                    <section class="inv-settings-bar" aria-label="تنظیمات سرمایه‌گذاری">
                        <div class="inv-setting-item">
                            <span class="inv-setting-item__lbl">حداقل سرمایه‌گذاری</span>
                            <span class="inv-setting-item__val inv-num"><?= fa_number(number_format($minAmount, $curDec)) ?> <?= e($curUnit) ?></span>
                        </div>
                        <div class="inv-setting-item">
                            <span class="inv-setting-item__lbl">حداکثر سرمایه‌گذاری</span>
                            <span class="inv-setting-item__val inv-num"><?= fa_number(number_format($maxAmount, $curDec)) ?> <?= e($curUnit) ?></span>
                        </div>
                        <div class="inv-setting-item">
                            <span class="inv-setting-item__lbl">کارمزد پلتفرم روی سود</span>
                            <span class="inv-setting-item__val inv-num"><?= e((string)$feePercent) ?>%</span>
                        </div>
                        <div class="inv-setting-item">
                            <span class="inv-setting-item__lbl">قفل پس از برداشت</span>
                            <span class="inv-setting-item__val"><?= e((string)$depositLock) ?> روز</span>
                        </div>
                    </section>

                    <div class="inv-create-layout">
                        <section class="inv-step-card">
                            <div class="inv-step-card__head">
                                <div>
                                    <div class="inv-step-kicker">مرحله <span id="investStepNumber">۱</span> از ۳</div>
                                    <h2 id="investStepTitle">تعیین مبلغ سرمایه‌گذاری</h2>
                                    <p id="investStepSub">مبلغ را وارد کنید تا پیش‌نمایش کارمزد محاسبه شود.</p>
                                </div>
                                <div class="inv-stepper" aria-hidden="true">
                                    <span class="inv-stepper__seg active" data-seg="1"><i></i></span>
                                    <span class="inv-stepper__seg" data-seg="2"><i></i></span>
                                    <span class="inv-stepper__seg" data-seg="3"><i></i></span>
                                </div>
                            </div>

                            <form id="investForm" class="inv-form" novalidate>
                                <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="amount" id="amountValue" value="">

                                <div class="inv-step-panels">
                                    <section class="inv-form-step current" data-step="1">
                                        <div class="inv-step-label">
                                            <i class="material-icons">payments</i>
                                            مبلغ سرمایه‌گذاری
                                        </div>
                                        <div class="inv-amount-input-wrap" id="amountWrap">
                                            <div class="inv-amount-label-row">
                                                <span>مبلغ</span>
                                                <span>محدوده مجاز: <b class="inv-num"><?= fa_number(number_format($minAmount, $curDec)) ?> - <?= fa_number(number_format($maxAmount, $curDec)) ?></b></span>
                                            </div>
                                            <div class="inv-amount-field-row">
                                                <input type="text" id="amount" inputmode="decimal" autocomplete="off" placeholder="0.00" dir="ltr">
                                                <span><?= e($curUnit) ?></span>
                                            </div>
                                        </div>
                                        <div class="inv-field-error" id="amountError">
                                            <i class="material-icons">error_outline</i>
                                            <span id="amountErrorText">مبلغ واردشده معتبر نیست.</span>
                                        </div>
                                        <div class="inv-quick-amounts">
                                            <button type="button" class="inv-quick-chip" data-amt="<?= e(number_format($minAmount, 8, '.', '')) ?>">حداقل</button>
                                            <button type="button" class="inv-quick-chip" data-amt="<?= e(number_format($quickMid, 8, '.', '')) ?>"><?= fa_number(number_format($quickMid, 2)) ?></button>
                                            <button type="button" class="inv-quick-chip" data-amt="<?= e(number_format($maxAmount, 8, '.', '')) ?>">حداکثر</button>
                                        </div>

                                        <div class="inv-review-list inv-review-list--preview" id="feePreview">
                                            <div class="inv-review-row">
                                                <span>مبلغ انتخابی</span>
                                                <strong class="inv-num" id="previewAmount">—</strong>
                                            </div>
                                            <div class="inv-review-row">
                                                <span>کارمزد پلتفرم روی سود</span>
                                                <strong class="inv-num" id="previewFee">—</strong>
                                            </div>
                                        </div>
                                    </section>

                                    <section class="inv-form-step" data-step="2">
                                        <div class="inv-step-label inv-step-label--danger">
                                            <i class="material-icons">warning_amber</i>
                                            پذیرش ریسک
                                        </div>
                                        <div class="inv-risk-banner inv-risk-banner--strong">
                                            <i class="material-icons">report_problem</i>
                                            <span>این سرمایه‌گذاری تضمین سود ندارد و در شرایط بد بازار می‌تواند باعث از دست رفتن تمام سرمایه شود.</span>
                                        </div>
                                        <label class="inv-risk-check" for="risk_accepted">
                                            <input type="checkbox" name="risk_accepted" id="risk_accepted" value="1">
                                            <span class="inv-risk-check__text">
                                                <strong>هشدار ریسک را مطالعه کردم</strong> و با آگاهی کامل از احتمال ضرر، این سرمایه‌گذاری را انجام می‌دهم. مسئولیت هرگونه ضرر و زیان با اینجانب است.
                                            </span>
                                        </label>

                                        <div class="inv-rule-grid">
                                            <div class="inv-rule-item"><i class="material-icons">dangerous</i><span>احتمال ضرر تا ۱۰۰٪ سرمایه وجود دارد.</span></div>
                                            <div class="inv-rule-item"><i class="material-icons">history</i><span>عملکرد گذشته تضمینی برای آینده نیست.</span></div>
                                            <div class="inv-rule-item"><i class="material-icons">lock</i><span>پس از برداشت، <?= e((string)$depositLock) ?> روز امکان سرمایه‌گذاری جدید نیست.</span></div>
                                            <div class="inv-rule-item"><i class="material-icons">schedule</i><span>برداشت‌ها طبق cooldown <?= e((string)$withdrawalCooldown) ?> روزه بررسی می‌شوند.</span></div>
                                        </div>
                                    </section>

                                    <section class="inv-form-step" data-step="3">
                                        <div class="inv-step-label">
                                            <i class="material-icons">fact_check</i>
                                            بازبینی نهایی
                                        </div>
                                        <div class="inv-review-list">
                                            <div class="inv-review-row">
                                                <span>مبلغ سرمایه‌گذاری</span>
                                                <strong class="inv-num" id="reviewAmount">—</strong>
                                            </div>
                                            <div class="inv-review-row">
                                                <span>کارمزد پلتفرم روی سود</span>
                                                <strong class="inv-num" id="reviewFee">—</strong>
                                            </div>
                                            <div class="inv-review-row">
                                                <span>مبلغ درگیر در پلن</span>
                                                <strong class="inv-num inv-text-gold" id="reviewNet">—</strong>
                                            </div>
                                            <div class="inv-review-row">
                                                <span>پذیرش ریسک</span>
                                                <strong class="inv-text-up">تأیید شده</strong>
                                            </div>
                                        </div>
                                        <div class="inv-notice-box">
                                            <i class="material-icons">info</i>
                                            <span>با ثبت نهایی، مبلغ از کیف پول <?= e($curUnit) ?> شما برای ایجاد پلن سرمایه‌گذاری برداشت/قفل می‌شود.</span>
                                        </div>
                                    </section>

                                    <section class="inv-form-step inv-success-step" data-step="4">
                                        <div class="inv-success-icon"><i class="material-icons">check</i></div>
                                        <h3>درخواست سرمایه‌گذاری ثبت شد</h3>
                                        <p id="successMessage">پلن شما با موفقیت ایجاد شد و تا لحظاتی دیگر به مرکز سرمایه‌گذاری منتقل می‌شوید.</p>
                                        <button type="button" class="inv-btn inv-btn-primary" data-inv-section="overview">بازگشت به مرکز</button>
                                    </section>
                                </div>

                                <div class="inv-step-card__foot" id="investFoot">
                                    <button type="button" class="inv-btn inv-btn-secondary" id="btnBack" style="display:none;">بازگشت</button>
                                    <button type="button" class="inv-btn inv-btn-primary" id="btnNext" disabled>
                                        <span class="inv-btn-spinner"></span>
                                        <span class="inv-btn-label">ادامه</span>
                                    </button>
                                    <button type="submit" class="inv-btn inv-btn-primary" id="submitBtn" style="display:none;" disabled>
                                        <span class="inv-btn-spinner"></span>
                                        <span class="inv-btn-label">تأیید و ثبت سرمایه‌گذاری</span>
                                    </button>
                                </div>
                            </form>
                        </section>

                        <aside class="inv-risk-card">
                            <div class="inv-risk-card__header">
                                <i class="material-icons">shield</i>
                                راهنمای سریع
                            </div>
                            <ul class="inv-risk-list">
                                <li><i class="material-icons">wallet</i><span>موجودی تقریبی <?= e($curUnit) ?> شما: <strong class="inv-num"><?= fa_number(number_format($walletUsdt, $curDec4)) ?></strong></span></li>
                                <li><i class="material-icons">verified_user</i><span>قبل از ثبت، مبلغ و کارمزد را در مرحله بازبینی کنترل کنید.</span></li>
                                <li><i class="material-icons">warning</i><span>اگر با ریسک بازار موافق نیستید، سرمایه‌گذاری را ثبت نکنید.</span></li>
                                <li><i class="material-icons">support_agent</i><span>در صورت خطای پرداخت یا قفل موجودی، از پشتیبانی پیگیری کنید.</span></li>
                            </ul>
                        </aside>
                    </div>
                </div>
                <?php endif; ?>
            </div><!-- /inv-hub-panel create -->

            <!-- ═══ پنل ۳: تاریخچه کامل سود و زیان ═══ -->
            <div class="inv-hub-panel <?= $initialSection === 'profit' ? 'active' : '' ?>" data-inv-panel="profit">
                <section class="inv-stats" aria-label="آمار تاریخچه سود و زیان">
                    <div class="inv-stat inv-stat--gold">
                        <div class="inv-stat__icon"><i class="material-icons">receipt_long</i></div>
                        <div class="inv-stat__body">
                            <span class="inv-stat__lbl">کل رکوردها</span>
                            <span class="inv-stat__val inv-num"><?= fa_number(number_format((int)$total)) ?></span>
                            <span class="inv-stat__unit">دوره ثبت‌شده</span>
                        </div>
                    </div>
                    <div class="inv-stat inv-stat--green">
                        <div class="inv-stat__icon"><i class="material-icons">trending_up</i></div>
                        <div class="inv-stat__body">
                            <span class="inv-stat__lbl">مجموع سود</span>
                            <span class="inv-stat__val inv-num">+<?= fa_number(number_format($totalProfit, $histDec)) ?></span>
                            <span class="inv-stat__unit"><?= e($histUnit) ?></span>
                        </div>
                    </div>
                    <div class="inv-stat inv-stat--red">
                        <div class="inv-stat__icon"><i class="material-icons">trending_down</i></div>
                        <div class="inv-stat__body">
                            <span class="inv-stat__lbl">مجموع ضرر</span>
                            <span class="inv-stat__val inv-num"><?= fa_number(number_format($totalLoss, $histDec)) ?></span>
                            <span class="inv-stat__unit"><?= e($histUnit) ?></span>
                        </div>
                    </div>
                    <div class="inv-stat <?= $netResult >= 0 ? 'inv-stat--green' : 'inv-stat--red' ?>">
                        <div class="inv-stat__icon"><i class="material-icons"><?= $netResult >= 0 ? 'account_balance_wallet' : 'money_off' ?></i></div>
                        <div class="inv-stat__body">
                            <span class="inv-stat__lbl">خالص نتیجه</span>
                            <span class="inv-stat__val inv-num"><?= $netResult >= 0 ? '+' : '' ?><?= fa_number(number_format($netResult, $histDec)) ?></span>
                            <span class="inv-stat__unit"><?= e($histUnit) ?></span>
                        </div>
                    </div>
                </section>

                <section class="inv-section">
                    <div class="inv-section__header inv-section__header--toolbar">
                        <div class="inv-section__title-group">
                            <i class="material-icons">table_rows</i>
                            <h2>گزارش کامل عملکرد</h2>
                        </div>
                        <div class="inv-toolbar-meta">
                            <span class="inv-text-up">↑ سود: <?= fa_number(number_format($profitCount)) ?></span>
                            <span class="inv-text-down">↓ ضرر: <?= fa_number(number_format($lossCount)) ?></span>
                        </div>
                    </div>

                    <?php if (empty($profits)): ?>
                        <div class="inv-empty inv-empty--inside">
                            <div class="inv-empty__icon"><i class="material-icons">show_chart</i></div>
                            <h3>تاریخچه‌ای وجود ندارد</h3>
                            <p>پس از فعال‌سازی سرمایه‌گذاری، سود و زیان دوره‌ای شما اینجا نمایش داده می‌شود.</p>
                            <button type="button" class="inv-btn inv-btn-primary" data-inv-section="overview">
                                <i class="material-icons">hub</i>
                                رفتن به نمای کلی
                            </button>
                        </div>
                    <?php else: ?>
                        <div class="inv-table-wrap">
                            <table class="inv-table">
                                <thead>
                                    <tr>
                                        <th>تاریخ / دوره</th>
                                        <th>سرمایه مبنا</th>
                                        <th>سود/زیان</th>
                                        <th>نرخ دوره</th>
                                        <th>وضعیت</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($profits as $p): ?>
                                        <?php
                                            // FIX-X103: همان مشتق‌سازی صادقانهٔ جدول نمای کلی — درصد از net/balance_before
                                            $amt = (float)($p->net_amount ?? $p->amount ?? 0);
                                            $rateBase = (float)($p->balance_before ?? 0);
                                            $rate = $rateBase > 0 ? round($amt / $rateBase * 100, 2) : null;
                                            $capital = (float)($p->capital ?? $p->investment_amount ?? $p->balance_before ?? 0);
                                            $date = $p->period_date ?? $p->date ?? $p->created_at ?? '';
                                            $periodLabel = $date ? to_jalali($date) : e((string)($p->period ?? '—'));
                                            // FIX-R7: هر ردیف با ارز خودش
                                            $hpUnit = (function_exists('investment_currency_of') ? investment_currency_of($p) : 'usdt') === 'usdt' ? 'USDT' : 'تومان';
                                            $hpDec = $hpUnit === 'USDT' ? 4 : 0;
                                        ?>
                                        <tr>
                                            <td><?= $periodLabel ?></td>
                                            <td class="inv-num"><?= fa_number(number_format($capital, $hpDec)) ?> <?= e($hpUnit) ?></td>
                                            <td class="inv-num <?= $amt >= 0 ? 'inv-text-up' : 'inv-text-down' ?>">
                                                <?= $amt >= 0 ? '+' : '' ?><?= fa_number(number_format($amt, $hpDec)) ?> <?= e($hpUnit) ?>
                                            </td>
                                            <td class="inv-num">
                                                <span class="inv-pct <?= $rate === null ? '' : ($rate >= 0 ? 'inv-pct--up' : 'inv-pct--down') ?>"><?= $rate === null ? '—' : (($rate >= 0 ? '+' : '') . fa_number(number_format($rate, 2)) . '%') ?></span>
                                            </td>
                                            <td>
                                                <span class="inv-badge <?= $amt >= 0 ? 'inv-badge--active' : 'inv-badge--danger' ?>">
                                                    <?= $amt >= 0 ? 'سود' : 'زیان' ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php /* FIX-R29B: pager دست‌ساز inv-* (حلقهٔ for + کلاس‌های inv-page داخل div.inv-pagination)
                           حذف شد → partial مشترک (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی).
                           URL عیناً مثل قبل: فقط page روی url('/investment/profit-history') و بدون هیچ
                           فیلتر GET دیگر (کلوژر page-only — لینک‌های قدیمی هم فقط page حمل می‌کردند؛
                           روت shim پنل profit را در همان هاب با صفحهٔ درست باز می‌کند). */ ?>
                        <?php if (($totalPages ?? 1) > 1): ?>
                            <?php
                            $pageUrl = static function (int $i): string {
                                return url('/investment/profit-history') . '?page=' . $i;
                            };
                            include view_path('partials.pagination');
                            ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </div><!-- /inv-hub-panel profit -->

            <!-- ═══ پنل ۴: درخواست‌های برداشت ═══ -->
            <div class="inv-hub-panel <?= $initialSection === 'withdrawals' ? 'active' : '' ?>" data-inv-panel="withdrawals">
            <section id="withdrawals" class="inv-section">
                <div class="inv-section__header">
                    <i class="material-icons">payments</i>
                    <h2>درخواست‌های برداشت</h2>
                </div>
                <?php if (empty($withdrawals)): ?>
                    <div class="inv-section-empty">
                        <i class="material-icons">inbox</i>
                        <strong>درخواستی ثبت نشده است</strong>
                        <span>پس از برداشت سود یا تسویه کامل، وضعیت درخواست‌ها در این بخش نمایش داده می‌شود.</span>
                    </div>
                <?php else: ?>
                    <div class="inv-table-wrap">
                        <table class="inv-table">
                            <thead>
                                <tr>
                                    <th>مبلغ</th>
                                    <th>نوع</th>
                                    <th>وضعیت</th>
                                    <th>تاریخ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $wStatusMap = [
                                    'pending'   => ['در انتظار',  'inv-badge--pending'],
                                    'approved'  => ['تأیید شده',  'inv-badge--info'],
                                    'completed' => ['واریز شده',  'inv-badge--active'],
                                    'rejected'  => ['رد شده',     'inv-badge--danger'],
                                ];
                                foreach ($withdrawals as $w):
                                    [$wLabel, $wClass] = $wStatusMap[$w->status ?? ''] ?? ['نامشخص', 'inv-badge--muted'];
                                    // FIX-R7: ارز برداشت از خودِ رکورد (enum irt|usdt)
                                    $wUnit = (function_exists('investment_currency_of') ? investment_currency_of($w) : 'usdt') === 'usdt' ? 'USDT' : 'تومان';
                                    $wDec = $wUnit === 'USDT' ? 2 : 0;
                                ?>
                                    <tr>
                                        <td class="inv-num"><strong><?= fa_number(number_format((float)($w->amount ?? 0), $wDec)) ?></strong> <small><?= e($wUnit) ?></small></td>
                                        <!-- FIX-X77: ستون جدول «type» است نه withdrawal_type →
                                             همهٔ ردیف‌ها «بستن کامل» نمایش داده می‌شدند حتی برداشت سود. -->
                                        <td><?= (($w->type ?? $w->withdrawal_type ?? '') === 'profit_only') ? 'برداشت سود' : 'بستن کامل' ?></td>
                                        <td><span class="inv-badge <?= e($wClass) ?>"><?= e($wLabel) ?></span></td>
                                        <td><?= to_jalali($w->created_at ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            </div><!-- /inv-hub-panel withdrawals -->

            <!-- ═══ پنل ۵: آخرین معاملات بازار ═══ -->
            <div class="inv-hub-panel <?= $initialSection === 'market' ? 'active' : '' ?>" data-inv-panel="market">
            <section id="market" class="inv-section">
                <div class="inv-section__header">
                    <i class="material-icons">candlestick_chart</i>
                    <h2>آخرین معاملات بازار</h2>
                </div>
                <?php if (empty($recentTrades)): ?>
                    <div class="inv-section-empty">
                        <i class="material-icons">query_stats</i>
                        <strong>معامله‌ای برای نمایش وجود ندارد</strong>
                        <span>پس از بسته‌شدن معاملات بازار، آخرین داده‌ها در این بخش قرار می‌گیرد.</span>
                    </div>
                <?php else: ?>
                    <div class="inv-table-wrap">
                        <table class="inv-table">
                            <thead>
                                <tr>
                                    <th>جفت ارز</th>
                                    <th>جهت</th>
                                    <th>قیمت باز</th>
                                    <th>قیمت بسته</th>
                                    <th>سود/زیان</th>
                                    <th>تاریخ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentTrades as $t): ?>
                                        <?php
                                        $pair = $t->pair ?? $t->symbol ?? '—';
                                        $direction = $t->direction ?? $t->type ?? 'buy';
                                        $openPrice = $t->open_price ?? $t->price ?? 0;
                                        $closePrice = $t->close_price ?? $t->price ?? 0;
                                        $profitLossPercent = (float)($t->profit_loss_percent ?? $t->profit_loss ?? 0);
                                        // FIX-X80c: نمایش یکدست درصد (۲ اعشار + ارقام فارسی)
                                        $pctFormatted = fa_number(number_format($profitLossPercent, 2));
                                        ?>
                                    <tr>
                                        <td><strong><?= e((string)$pair) ?></strong></td>
                                        <td>
                                            <span class="inv-badge <?= $direction === 'buy' ? 'inv-badge--active' : 'inv-badge--danger' ?>">
                                                <i class="material-icons icon-xs"><?= $direction === 'buy' ? 'arrow_upward' : 'arrow_downward' ?></i>
                                                <?= $direction === 'buy' ? 'خرید' : 'فروش' ?>
                                            </span>
                                        </td>
                                        <td class="inv-num"><?= fa_number(number_format((float)$openPrice, 2)) ?></td>
                                        <td class="inv-num"><?= fa_number(number_format((float)$closePrice, 2)) ?></td>
                                        <td class="inv-num"><span class="inv-pct inv-pct--<?= $profitLossPercent >= 0 ? 'up' : 'down' ?>"><?= $profitLossPercent >= 0 ? '+' : '' ?><?= $pctFormatted ?>%</span></td>
                                        <td><?= to_jalali($t->close_time ?? $t->created_at ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            </div><!-- /inv-hub-panel market -->
        </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای سرمایه‌گذاری: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.inv-hub-panel[data-inv-panel]');
    var tabBtns = document.querySelectorAll('[data-inv-section]');

    function showInvSection(section) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.inv-hub-panel[data-inv-panel="' + section + '"]');
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) {
            var isTab = b.classList.contains('inv-hub-tab');
            if (isTab) b.classList.toggle('active', b.getAttribute('data-inv-section') === section);
        });

        try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            if (btn.disabled) return;
            var section = btn.getAttribute('data-inv-section');
            if (section) {
                showInvSection(section);
                try { history.pushState(null, '', '?section=' + section); } catch (err) {}
            }
        });
    });

    // حالت اولیه از URL
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    urlSection = String(urlSection).replace(/[^a-zA-Z0-9_-]/g, ''); /* FIX-R36-W3 (F-A4-04): ?section= خام داخل querySelector می‌توانست SyntaxError بدهد و JS هاب را بکشد */
    if (urlSection !== 'overview') {
        showInvSection(urlSection);
    }
});
</script>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userinvestment.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userinvestmentindex.js') . '"></script>'
         . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userinvestmentcreate.js') . '"></script>';
include view_path('layouts.user');
?>
