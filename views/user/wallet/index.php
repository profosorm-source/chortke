<?php
$title = $title ?? 'مرکز مالی (هاب تک‌صفحه‌ای)';
$hideSidebar = true;
$summary = $summary ?? null;
$siteCurrency = $siteCurrency ?? 'both';

// داده‌های پنل تاریخچه (از همان لودر مشترک کنترلر)
$transactions = $transactions ?? [];
$currentPage = $currentPage ?? 1;
$totalPages = $totalPages ?? 1;
$type = $type ?? '';
$currency = $currency ?? '';

// داده‌های پنل صندوق امانات (از همان لودر مشترک کنترلر)
$escrows = $escrows ?? [];

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای: نمای کلی، افزایش موجودی، انتقال اعتبار،
// صندوق امانات، ایجاد معامله امن و تاریخچه تراکنش‌ها — همه پنل همین صفحه‌اند؛
// روترهای /wallet/deposit و /wallet/history و /wallet/transfer و /wallet/escrows
// و /wallet/escrow/create صرفاً alias هستند.
$allowedSections = ['overview', 'deposit', 'transfer', 'escrows', 'escrow-create', 'history'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'overview';

$balanceIrt = $summary ? (float)($summary->balance_irt ?? 0) : 0.0;
$lockedIrt  = $summary ? (float)($summary->locked_irt ?? 0) : 0.0;
$totalIrt   = $summary ? (float)($summary->total_irt ?? ($balanceIrt + $lockedIrt)) : 0.0;
$balanceUsdt = $summary ? (float)($summary->balance_usdt ?? 0) : 0.0;
$lockedUsdt  = $summary ? (float)($summary->locked_usdt ?? 0) : 0.0;
$totalUsdt   = $summary ? (float)($summary->total_usdt ?? ($balanceUsdt + $lockedUsdt)) : 0.0;
$canWithdrawToday = $summary ? (bool)($summary->can_withdraw_today ?? true) : false;

$statsIrt = $summary->stats->irt ?? (object)['total_deposits' => 0, 'total_withdrawals' => 0, 'deposit_count' => 0, 'withdrawal_count' => 0];
$statsUsdt = $summary->stats->usdt ?? (object)['total_deposits' => 0, 'total_withdrawals' => 0, 'deposit_count' => 0, 'withdrawal_count' => 0];

// نقش کاربر در هر اسکرو (خریدار/فروشنده) برای دکمه آزادسازی
$escrowUserId = (int)($currentUser->id ?? 0);

ob_start();
?>

<div class="fin-wrap">
    <section class="fin-hero">
        <div class="fin-hero__main">
            <div class="fin-hero__icon"><i class="material-icons">account_balance_wallet</i></div>
            <div>
                <div class="fin-hero__eyebrow">Finance Hub</div>
                <h1 class="fin-hero__title">مرکز کیف پول و مالی</h1>
                <p class="fin-hero__sub">مدیریت موجودی تومان و USDT، واریز، برداشت، کارت‌های بانکی و تاریخچه تراکنش‌ها از یک مرکز واحد.</p>
            </div>
        </div>
        <div class="fin-hero__side">
            <a href="<?= url('/dashboard') ?>" class="fin-btn fin-btn-panel"><i class="material-icons">dashboard</i> بازگشت به پنل کاربری</a>
            <button type="button" class="fin-btn fin-btn-primary" data-fin-section="deposit"><i class="material-icons">add</i> افزایش موجودی</button>
            <a href="<?= url('/wallet/withdraw') ?>" class="fin-btn fin-btn-ghost"><i class="material-icons">payments</i> برداشت وجه</a>
        </div>
    </section>

    <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only (reference hub pattern);
         the in-page sidebar that duplicated the tabs was removed. -->
    <main class="fin-hub-main">
            <!-- تب‌های ناوبری هاب مالی (تک‌صفحه‌ای) -->
            <nav class="fin-hub-subnav" role="tablist" aria-label="بخش‌های هاب مالی" style="display:flex; gap:10px; margin-bottom:24px; border-bottom:1px solid var(--fin-border-soft,#181F2A); padding-bottom:14px; flex-wrap:wrap;">
                <button type="button" role="tab" aria-selected="<?= $initialSection === 'overview' ? 'true' : 'false' ?>" aria-controls="fin-panel-overview" class="<?= $initialSection === 'overview' ? 'active' : '' ?> fin-hub-tab" data-fin-section="overview" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#F0B90B;">account_balance_wallet</span> نمای کلی
                </button>
                <button type="button" role="tab" aria-selected="<?= $initialSection === 'deposit' ? 'true' : 'false' ?>" aria-controls="fin-panel-deposit" class="<?= $initialSection === 'deposit' ? 'active' : '' ?> fin-hub-tab" data-fin-section="deposit" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#10b981;">add_card</span> افزایش موجودی
                </button>
                <button type="button" role="tab" aria-selected="<?= $initialSection === 'transfer' ? 'true' : 'false' ?>" aria-controls="fin-panel-transfer" class="<?= $initialSection === 'transfer' ? 'active' : '' ?> fin-hub-tab" data-fin-section="transfer" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#3b82f6;">swap_horiz</span> انتقال اعتبار
                </button>
                <button type="button" role="tab" aria-selected="<?= $initialSection === 'escrows' ? 'true' : 'false' ?>" aria-controls="fin-panel-escrows" class="<?= $initialSection === 'escrows' ? 'active' : '' ?> fin-hub-tab" data-fin-section="escrows" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#8b5cf6;">handshake</span> صندوق امانات
                </button>
                <button type="button" role="tab" aria-selected="<?= $initialSection === 'escrow-create' ? 'true' : 'false' ?>" aria-controls="fin-panel-escrow-create" class="<?= $initialSection === 'escrow-create' ? 'active' : '' ?> fin-hub-tab" data-fin-section="escrow-create" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#ec4899;">add_security</span> معامله امن
                </button>
                <button type="button" role="tab" aria-selected="<?= $initialSection === 'history' ? 'true' : 'false' ?>" aria-controls="fin-panel-history" class="<?= $initialSection === 'history' ? 'active' : '' ?> fin-hub-tab" data-fin-section="history" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#94a3b8;">receipt_long</span> تاریخچه تراکنش‌ها
                </button>
            </nav>
            <style nonce="<?= e(csp_nonce()) ?>">
                .fin-hub-panel{display:none;}
                .fin-hub-panel.active{display:block;}
                .fin-hub-tab.active{background:rgba(240,185,11,0.15)!important; color:#F0B90B!important;}
                button.fin-btn,button.fin-spoke-card{font-family:inherit;text-align:start;}
            </style>

            <!-- ═══ پنل ۱: نمای کلی ═══ -->
            <div class="fin-hub-panel <?= $initialSection === 'overview' ? 'active' : '' ?>" id="fin-panel-overview" role="tabpanel" data-fin-panel="overview">
            <?php if ($summary): ?>
                <?php if (!$canWithdrawToday): ?>
                    <div class="fin-alert fin-alert-warning">
                        <i class="material-icons">info</i>
                        <div>
                            <strong>محدودیت برداشت:</strong>
                            شما امروز یکبار برداشت انجام داده‌اید. برداشت بعدی از فردا امکان‌پذیر است.
                            <?php if (!empty($summary->last_withdrawal_at)): ?>
                                <br><small>آخرین برداشت: <?= to_jalali($summary->last_withdrawal_at) ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <section class="fin-spoke-grid" aria-label="میانبرهای مالی">
                    <a href="<?= url('/wallet/withdraw') ?>" class="fin-spoke-card">
                        <span class="fin-spoke-card__icon"><i class="material-icons">payments</i></span>
                        <span class="fin-spoke-card__body"><strong>برداشت وجه</strong><small>ثبت برداشت امن و قابل پیگیری</small></span>
                        <i class="material-icons">chevron_left</i>
                    </a>
                    <a href="<?= url('/bank-cards') ?>" class="fin-spoke-card">
                        <span class="fin-spoke-card__icon"><i class="material-icons">credit_card</i></span>
                        <span class="fin-spoke-card__body"><strong>کارت‌های بانکی</strong><small>مدیریت مقصدهای برداشت تومانی</small></span>
                        <i class="material-icons">chevron_left</i>
                    </a>
                    <a href="<?= url('/manual-deposits') ?>" class="fin-spoke-card">
                        <span class="fin-spoke-card__icon"><i class="material-icons">account_balance</i></span>
                        <span class="fin-spoke-card__body"><strong>واریزهای دستی</strong><small>پیگیری رسیدهای کارت‌به‌کارت</small></span>
                        <i class="material-icons">chevron_left</i>
                    </a>
                    <?php if (!function_exists('feature_enabled') || feature_enabled('crypto_deposit')): ?>
                    <a href="<?= url('/crypto-deposits') ?>" class="fin-spoke-card">
                        <span class="fin-spoke-card__icon"><i class="material-icons">currency_bitcoin</i></span>
                        <span class="fin-spoke-card__body"><strong>واریزهای رمزارزی</strong><small>پیگیری شارژ USDT</small></span>
                        <i class="material-icons">chevron_left</i>
                    </a>
                    <?php endif; ?>
                </section>

                <section class="fin-stats" aria-label="خلاصه مالی">
                    <div class="fin-stat fin-stat--gold">
                        <div class="fin-stat__icon"><i class="material-icons">account_balance</i></div>
                        <div><span class="fin-stat__lbl">موجودی آزاد تومان</span><span class="fin-stat__val fin-num"><?= fa_number(number_format($balanceIrt)) ?></span><span class="fin-stat__unit">IRT</span></div>
                    </div>
                    <div class="fin-stat fin-stat--green">
                        <div class="fin-stat__icon"><i class="material-icons">currency_bitcoin</i></div>
                        <div><span class="fin-stat__lbl">موجودی آزاد USDT</span><span class="fin-stat__val fin-num"><?= fa_number(number_format($balanceUsdt, 4)) ?></span><span class="fin-stat__unit">USDT</span></div>
                    </div>
                    <div class="fin-stat fin-stat--blue">
                        <div class="fin-stat__icon"><i class="material-icons">lock</i></div>
                        <div><span class="fin-stat__lbl">موجودی قفل‌شده تومان</span><span class="fin-stat__val fin-num"><?= fa_number(number_format($lockedIrt)) ?></span><span class="fin-stat__unit">IRT</span></div>
                    </div>
                    <div class="fin-stat fin-stat--red">
                        <div class="fin-stat__icon"><i class="material-icons">lock_clock</i></div>
                        <div><span class="fin-stat__lbl">موجودی قفل‌شده USDT</span><span class="fin-stat__val fin-num"><?= fa_number(number_format($lockedUsdt, 4)) ?></span><span class="fin-stat__unit">USDT</span></div>
                    </div>
                </section>

                <section class="fin-wallet-grid">
                    <article class="fin-wallet-card">
                        <div class="fin-wallet-card__head">
                            <div class="fin-wallet-card__title"><i class="material-icons">account_balance_wallet</i> کیف پول تومانی</div>
                            <span class="fin-badge fin-badge--warning">IRT</span>
                        </div>
                        <div class="fin-wallet-card__body">
                            <div class="fin-balance-row"><span>موجودی آزاد</span><strong class="fin-num"><?= fa_number(number_format($balanceIrt)) ?></strong></div>
                            <div class="fin-balance-row"><span>موجودی قفل‌شده</span><strong class="fin-num"><?= fa_number(number_format($lockedIrt)) ?></strong></div>
                            <div class="fin-balance-row total"><span>مجموع</span><strong class="fin-num"><?= fa_number(number_format($totalIrt)) ?></strong></div>
                        </div>
                        <div class="fin-wallet-card__foot">
                            <a href="<?= url('/wallet/history?currency=irt') ?>" class="fin-btn fin-btn-secondary"><i class="material-icons">history</i> تاریخچه</a>
                            <button type="button" class="fin-btn fin-btn-primary" data-fin-section="deposit"><i class="material-icons">add</i> واریز تومان</button>
                        </div>
                    </article>

                    <article class="fin-wallet-card">
                        <div class="fin-wallet-card__head">
                            <div class="fin-wallet-card__title"><i class="material-icons">currency_bitcoin</i> کیف پول تتری</div>
                            <span class="fin-badge fin-badge--success">USDT</span>
                        </div>
                        <div class="fin-wallet-card__body">
                            <div class="fin-balance-row"><span>موجودی آزاد</span><strong class="fin-num"><?= fa_number(number_format($balanceUsdt, 4)) ?></strong></div>
                            <div class="fin-balance-row"><span>موجودی قفل‌شده</span><strong class="fin-num"><?= fa_number(number_format($lockedUsdt, 4)) ?></strong></div>
                            <div class="fin-balance-row total"><span>مجموع</span><strong class="fin-num"><?= fa_number(number_format($totalUsdt, 4)) ?></strong></div>
                        </div>
                        <div class="fin-wallet-card__foot">
                            <a href="<?= url('/wallet/history?currency=usdt') ?>" class="fin-btn fin-btn-secondary"><i class="material-icons">history</i> تاریخچه</a>
                            <?php if (!function_exists('feature_enabled') || feature_enabled('crypto_deposit')): ?>
                            <a href="<?= url('/wallet/deposit/crypto') ?>" class="fin-btn fin-btn-primary"><i class="material-icons">add</i> واریز USDT</a>
                            <?php endif; ?>
                        </div>
                    </article>
                </section>

                <section class="fin-section">
                    <div class="fin-section__header">
                        <div class="fin-section__title"><i class="material-icons">analytics</i> آمار تراکنش‌ها</div>
                        <button type="button" class="fin-btn fin-btn-ghost" data-fin-section="history"><i class="material-icons">receipt_long</i> گزارش کامل</button>
                    </div>
                    <div class="fin-section__body">
                        <div class="fin-stats" style="margin-bottom:0;">
                            <div class="fin-stat fin-stat--green"><div class="fin-stat__icon"><i class="material-icons">trending_up</i></div><div><span class="fin-stat__lbl">واریزهای تومانی</span><span class="fin-stat__val fin-num"><?= fa_number(number_format((float)($statsIrt->total_deposits ?? 0))) ?></span><span class="fin-stat__unit"><?= fa_number(number_format((int)($statsIrt->deposit_count ?? 0))) ?> تراکنش</span></div></div>
                            <div class="fin-stat fin-stat--red"><div class="fin-stat__icon"><i class="material-icons">trending_down</i></div><div><span class="fin-stat__lbl">برداشت‌های تومانی</span><span class="fin-stat__val fin-num"><?= fa_number(number_format((float)($statsIrt->total_withdrawals ?? 0))) ?></span><span class="fin-stat__unit"><?= fa_number(number_format((int)($statsIrt->withdrawal_count ?? 0))) ?> تراکنش</span></div></div>
                            <div class="fin-stat fin-stat--green"><div class="fin-stat__icon"><i class="material-icons">trending_up</i></div><div><span class="fin-stat__lbl">واریزهای USDT</span><span class="fin-stat__val fin-num"><?= fa_number(number_format((float)($statsUsdt->total_deposits ?? 0), 4)) ?></span><span class="fin-stat__unit"><?= fa_number(number_format((int)($statsUsdt->deposit_count ?? 0))) ?> تراکنش</span></div></div>
                            <div class="fin-stat fin-stat--red"><div class="fin-stat__icon"><i class="material-icons">trending_down</i></div><div><span class="fin-stat__lbl">برداشت‌های USDT</span><span class="fin-stat__val fin-num"><?= fa_number(number_format((float)($statsUsdt->total_withdrawals ?? 0), 4)) ?></span><span class="fin-stat__unit"><?= fa_number(number_format((int)($statsUsdt->withdrawal_count ?? 0))) ?> تراکنش</span></div></div>
                        </div>
                    </div>
                </section>
            <?php else: ?>
                <div class="fin-alert fin-alert-danger"><i class="material-icons">error</i> خطا در دریافت اطلاعات کیف پول</div>
            <?php endif; ?>
            </div><!-- /fin-hub-panel overview -->

            <!-- ═══ پنل ۲: افزایش موجودی ═══ -->
            <div class="fin-hub-panel <?= $initialSection === 'deposit' ? 'active' : '' ?>" id="fin-panel-deposit" role="tabpanel" data-fin-panel="deposit">
                <div class="fin-alert fin-alert-info">
                    <i class="material-icons">info</i>
                    <div><strong>راهنما:</strong> یکی از روش‌های زیر را برای افزایش موجودی کیف پول خود انتخاب کنید.</div>
                </div>

                <section class="fin-method-grid">
                    <?php if ($siteCurrency === 'irt' || $siteCurrency === 'both'): ?>
                        <article class="fin-method-card">
                            <div class="fin-method-card__icon blue"><i class="material-icons">credit_card</i></div>
                            <h3>پرداخت آنلاین</h3>
                            <p>واریز سریع و آنی از طریق درگاه‌های بانکی فعال سیستم.</p>
                            <ul class="fin-feature-list">
                                <li><i class="material-icons">check_circle</i> تأیید خودکار</li>
                                <li><i class="material-icons">check_circle</i> واریز آنی</li>
                                <li><i class="material-icons">verified_user</i> امن و قابل پیگیری</li>
                            </ul>
                            <button type="button" class="fin-btn fin-btn-primary" data-action="showOnlinePaymentModal">
                                انتخاب درگاه <i class="material-icons">chevron_left</i>
                            </button>
                        </article>

                        <article class="fin-method-card">
                            <div class="fin-method-card__icon green"><i class="material-icons">account_balance</i></div>
                            <h3>واریز دستی</h3>
                            <p>ثبت رسید کارت‌به‌کارت یا شبا برای بررسی تیم مالی.</p>
                            <ul class="fin-feature-list">
                                <li><i class="material-icons">check_circle</i> بدون کارمزد اضافی</li>
                                <li><i class="material-icons">schedule</i> بررسی ۲ تا ۲۴ ساعت</li>
                                <li><i class="material-icons">credit_card</i> واریز از کارت شخصی</li>
                            </ul>
                            <a href="<?= url('/wallet/deposit/manual') ?>" class="fin-btn fin-btn-primary">
                                شروع واریز دستی <i class="material-icons">chevron_left</i>
                            </a>
                        </article>
                    <?php endif; ?>

                    <?php if (($siteCurrency === 'usdt' || $siteCurrency === 'both') && (!function_exists('feature_enabled') || feature_enabled('crypto_deposit'))): ?>
                        <article class="fin-method-card">
                            <div class="fin-method-card__icon"><i class="material-icons">currency_bitcoin</i></div>
                            <h3>واریز USDT</h3>
                            <p>شارژ کیف پول تتر از طریق شبکه‌های پشتیبانی‌شده.</p>
                            <ul class="fin-feature-list">
                                <li><i class="material-icons">check_circle</i> بررسی خودکار</li>
                                <li><i class="material-icons">lan</i> پشتیبانی شبکه‌های فعال</li>
                                <li><i class="material-icons">schedule</i> تأیید پس از کانفرم شبکه</li>
                            </ul>
                            <a href="<?= url('/wallet/deposit/crypto') ?>" class="fin-btn fin-btn-primary">
                                واریز USDT <i class="material-icons">chevron_left</i>
                            </a>
                        </article>
                    <?php endif; ?>
                </section>
            </div><!-- /fin-hub-panel deposit -->

            <!-- ═══ پنل ۳: انتقال اعتبار (P2P) ═══ -->
            <div class="fin-hub-panel <?= $initialSection === 'transfer' ? 'active' : '' ?>" id="fin-panel-transfer" role="tabpanel" data-fin-panel="transfer">
                <section class="fin-form-card" style="margin-bottom:16px;">
                    <div class="fin-form-card__head"><span><i class="material-icons">swap_horiz</i> انتقال آنی اعتبار (Peer-to-Peer)</span></div>
                    <div class="fin-form-card__body">
                        <form id="peerTransferForm" method="POST" action="<?= url('/wallet/transfer') ?>">
                            <?php /* P0-23: کلید یکتای per-render — دوبار submit همان فرم = یک انتقال */ ?>
                            <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars(bin2hex(random_bytes(16)), ENT_QUOTES, 'UTF-8') ?>">
                            <?= csrf_field() ?>
                            <div class="fin-form-row">
                                <div class="fin-form-group">
                                    <label for="recipientInput">گیرنده اعتبار (ایمیل یا نام کاربری)</label>
                                    <input type="text" class="fin-form-control" id="recipientInput" name="recipient" placeholder="مثال: user@chortke.ir" required autofocus>
                                </div>
                                <div class="fin-form-group">
                                    <label for="transferAmount">مبلغ انتقال (تومان)</label>
                                    <input type="number" class="fin-form-control" id="transferAmount" name="amount" placeholder="50000" min="1000" step="1000" required>
                                </div>
                            </div>
                            <div class="fin-alert fin-alert-info" style="margin-bottom:12px;">
                                <i class="material-icons">security</i>
                                <div><strong>حفاظت اتمیک (ACID):</strong> در صورت بروز هرگونه اختلال سیستمی در لحظه‌ی واریز به مقصد، کل مبلغ بلافاصله به کیف پول شما بازگردانده می‌شود. حداقل مبلغ انتقال ۱,۰۰۰ تومان است و تراکنش‌های تأییدشده غیرقابل بازگشت‌اند.</div>
                            </div>
                            <div class="fin-actions">
                                <button type="submit" class="fin-btn fin-btn-primary" id="submitTransferBtn"><i class="material-icons">send</i> تأیید و انتقال آنی اعتبار</button>
                            </div>
                        </form>
                    </div>
                </section>
            </div><!-- /fin-hub-panel transfer -->

            <!-- ═══ پنل ۴: صندوق امانات (لیست) ═══ -->
            <div class="fin-hub-panel <?= $initialSection === 'escrows' ? 'active' : '' ?>" id="fin-panel-escrows" role="tabpanel" data-fin-panel="escrows">
                <section class="fin-section">
                    <div class="fin-section__header">
                        <div class="fin-section__title"><i class="material-icons">handshake</i> معاملات امانی فعال و گذشته</div>
                        <button type="button" class="fin-btn fin-btn-primary" data-fin-section="escrow-create"><i class="material-icons">add_security</i> ایجاد معامله امن جدید</button>
                    </div>
                    <div class="fin-section__body">
                        <?php if (empty($escrows)): ?>
                            <div class="fin-empty">
                                <i class="material-icons">lock_outline</i>
                                <h3>هیچ معامله امنی در صندوق امانات شما یافت نشد</h3>
                                <p>با ایجاد معامله امن، وجه تا تحویل نهایی کالا یا پروژه در صندوق امانات سایت قفل می‌ماند.</p>
                                <button type="button" class="fin-btn fin-btn-primary" data-fin-section="escrow-create"><i class="material-icons">add_security</i> ایجاد معامله امن</button>
                            </div>
                        <?php else: ?>
                            <div class="fin-table-wrap">
                                <table class="fin-table">
                                    <thead>
                                        <tr>
                                            <th>شناسه اسکرو</th>
                                            <th>نوع معامله</th>
                                            <th>طرف معامله</th>
                                            <th>مبلغ امانی</th>
                                            <th>ارز</th>
                                            <th>وضعیت اتمیک</th>
                                            <th>تاریخ ثبت</th>
                                            <th>عملیات</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($escrows as $escrow):
                                            $isBuyer = (int)($escrow->buyer_id ?? 0) === $escrowUserId;
                                            $otherName = $isBuyer ? ($escrow->seller_name ?? 'فروشنده') : ($escrow->buyer_name ?? 'خریدار');
                                            $roleLabel = $isBuyer ? '<span class="fin-badge fin-badge--info">خریدار (شما)</span>' : '<span class="fin-badge fin-badge--warning">فروشنده (شما)</span>';
                                            $stLabel = match ($escrow->status ?? '') {
                                                'in_escrow', 'pending' => 'قفل در صندوق',
                                                'released' => 'واریز به فروشنده',
                                                'refunded' => 'استرداد به خریدار',
                                                'disputed' => 'در حال داوری',
                                                default => (string)($escrow->status ?? 'نامشخص'),
                                            };
                                            $stClass = match ($escrow->status ?? '') {
                                                'in_escrow', 'pending' => 'fin-badge--warning',
                                                'released' => 'fin-badge--success',
                                                'refunded' => 'fin-badge--danger',
                                                'disputed' => 'fin-badge--muted',
                                                default => 'fin-badge--muted',
                                            };
                                        ?>
                                            <tr>
                                                <td><code>ESC-<?= e($escrow->id) ?></code></td>
                                                <td><?= e($escrow->order_type ?? '—') ?></td>
                                                <td><?= e($otherName) ?> <?= $roleLabel ?></td>
                                                <td class="fin-num"><?= ($escrow->currency ?? '') === 'usdt' ? fa_number(number_format((float)($escrow->amount ?? 0), 2)) : fa_number(number_format((float)($escrow->amount ?? 0))) ?></td>
                                                <td><span class="fin-badge <?= ($escrow->currency ?? '') === 'usdt' ? 'fin-badge--success' : 'fin-badge--warning' ?>"><?= ($escrow->currency ?? '') === 'usdt' ? 'USDT' : 'تومان' ?></span></td>
                                                <td><span class="fin-badge <?= e($stClass) ?>"><?= e($stLabel) ?></span></td>
                                                <td><?= to_jalali($escrow->created_at ?? '') ?></td>
                                                <td>
                                                    <?php if ($isBuyer && in_array($escrow->status, ['in_escrow', 'pending'], true)): ?>
                                                        <button type="button" class="fin-btn fin-btn-primary btn-release-escrow" data-id="<?= e($escrow->id) ?>">
                                                            <i class="material-icons">key</i> آزادسازی وجه
                                                        </button>
                                                    <?php else: ?>
                                                        <span class="fin-badge fin-badge--muted">نهایی</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
            </div><!-- /fin-hub-panel escrows -->

            <!-- ═══ پنل ۵: ایجاد معامله امن ═══ -->
            <div class="fin-hub-panel <?= $initialSection === 'escrow-create' ? 'active' : '' ?>" id="fin-panel-escrow-create" role="tabpanel" data-fin-panel="escrow-create">
                <section class="fin-form-card" style="margin-bottom:16px;">
                    <div class="fin-form-card__head"><span><i class="material-icons">add_security</i> فرم قفل‌گذاری وجه امانی</span></div>
                    <div class="fin-form-card__body">
                        <form id="createEscrowForm" method="POST" action="<?= url('/wallet/escrow/store') ?>">
                            <?= csrf_field() ?>
                            <div class="fin-form-row">
                                <div class="fin-form-group">
                                    <label for="sellerInput">فروشنده / مجری پروژه (ایمیل یا نام کاربری)</label>
                                    <input type="text" class="fin-form-control" id="sellerInput" name="seller" placeholder="مثال: seller@chortke.ir" required autofocus>
                                    <small class="fin-form-text">طرف معامله باید در چرتکه حساب کاربری فعال داشته باشد.</small>
                                </div>
                                <div class="fin-form-group">
                                    <label for="orderTitle">عنوان معامله یا پروژه</label>
                                    <input type="text" class="fin-form-control" id="orderTitle" name="title" placeholder="مثال: خرید سورس کد پروژه یا طراحی قالب گرافیکی" required>
                                </div>
                            </div>
                            <div class="fin-form-row one">
                                <div class="fin-form-group">
                                    <label for="escrowAmount">مبلغ معامله (تومان)</label>
                                    <input type="number" class="fin-form-control" id="escrowAmount" name="amount" placeholder="5000000" min="10000" step="10000" required>
                                    <small class="fin-form-text">حداقل مبلغ: ۱۰,۰۰۰ تومان</small>
                                </div>
                            </div>
                            <div class="fin-alert fin-alert-info" style="margin-bottom:12px;">
                                <i class="material-icons">verified</i>
                                <div><strong>تضمین ۱۰۰٪ اسکرو:</strong> فروشنده پس از قفل شدن وجه، عملیات را آغاز می‌کند اما به پول دسترسی ندارد تا زمانی که شما دکمه «آزادسازی» را بزنید. در صورت بروز اختلاف، داوران حقوقی مستندات را بررسی و وجه را به ذی‌حق تسویه می‌کنند.</div>
                            </div>
                            <div class="fin-actions">
                                <button type="submit" class="fin-btn fin-btn-primary" id="submitEscrowBtn"><i class="material-icons">lock</i> قفل‌گذاری آنی وجه در صندوق امانات</button>
                            </div>
                        </form>
                    </div>
                </section>
            </div><!-- /fin-hub-panel escrow-create -->

            <!-- ═══ پنل ۶: تاریخچه تراکنش‌ها ═══ -->
            <div class="fin-hub-panel <?= $initialSection === 'history' ? 'active' : '' ?>" id="fin-panel-history" role="tabpanel" data-fin-panel="history">
                <section class="fin-form-card" style="margin-bottom:16px;">
                    <div class="fin-form-card__head"><span><i class="material-icons">filter_alt</i> فیلتر تراکنش‌ها</span></div>
                    <div class="fin-form-card__body">
                        <form method="GET" action="<?= url('/wallet/history') ?>">
                            <div class="fin-form-row">
                                <div class="fin-form-group">
                                    <label>نوع تراکنش</label>
                                    <select name="type" class="fin-form-control">
                                        <option value="">همه</option>
                                        <option value="deposit" <?= $type === 'deposit' ? 'selected' : '' ?>>واریز</option>
                                        <option value="withdraw" <?= $type === 'withdraw' ? 'selected' : '' ?>>برداشت</option>
                                        <!-- FIX-M12-32 (گزارش ماژول ۱۲): گزینهٔ انتقال به فیلتر تاریخچه اضافه شد -->
                                        <option value="transfer" <?= $type === 'transfer' ? 'selected' : '' ?>>انتقال</option>
                                        <option value="reversal" <?= $type === 'reversal' ? 'selected' : '' ?>>بازگشت وجه</option>
                                        <option value="commission" <?= $type === 'commission' ? 'selected' : '' ?>>کمیسیون</option>
                                        <option value="task_reward" <?= $type === 'task_reward' ? 'selected' : '' ?>>پاداش تسک</option>
                                    </select>
                                </div>
                                <div class="fin-form-group">
                                    <label>نوع ارز</label>
                                    <select name="currency" class="fin-form-control">
                                        <option value="">همه</option>
                                        <option value="irt" <?= $currency === 'irt' ? 'selected' : '' ?>>تومان</option>
                                        <option value="usdt" <?= $currency === 'usdt' ? 'selected' : '' ?>>USDT</option>
                                    </select>
                                </div>
                            </div>
                            <div class="fin-actions">
                                <button type="submit" class="fin-btn fin-btn-primary"><i class="material-icons">search</i> اعمال فیلتر</button>
                                <?php if ($type || $currency): ?>
                                    <a href="<?= url('/wallet/history') ?>" class="fin-btn fin-btn-secondary"><i class="material-icons">clear</i> حذف فیلتر</a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </section>

                <section class="fin-section">
                    <div class="fin-section__header">
                        <div class="fin-section__title"><i class="material-icons">table_rows</i> لیست تراکنش‌ها</div>
                        <span class="fin-badge fin-badge--info"><?= fa_number(number_format(count($transactions))) ?> رکورد این صفحه</span>
                    </div>

                    <?php if (empty($transactions)): ?>
                        <div class="fin-empty">
                            <i class="material-icons">receipt_long</i>
                            <h3>تراکنشی یافت نشد</h3>
                            <p>هنوز تراکنشی مطابق فیلترهای انتخابی ثبت نشده است.</p>
                            <button type="button" class="fin-btn fin-btn-primary" data-fin-section="deposit">افزایش موجودی</button>
                        </div>
                    <?php else: ?>
                        <div class="fin-table-wrap">
                            <table class="fin-table">
                                <thead>
                                    <tr>
                                        <th>شناسه</th>
                                        <th>نوع</th>
                                        <th>مبلغ</th>
                                        <th>ارز</th>
                                        <th>وضعیت</th>
                                        <th>درگاه</th>
                                        <th>تاریخ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($transactions as $tx): ?>
                                        <?php
                                        $typeLabels = [
                                            'deposit' => 'واریز', 'withdraw' => 'برداشت', 'transfer' => 'انتقال',
                                            'commission' => 'کمیسیون', 'investment' => 'سرمایه‌گذاری',
                                            'task_reward' => 'پاداش تسک', 'penalty' => 'جریمه', 'refund' => 'بازگشت وجه',
                                        ];
                                        $statusMap = [
                                            'pending' => ['در انتظار', 'fin-badge--warning'],
                                            'processing' => ['در حال پردازش', 'fin-badge--info'],
                                            'completed' => ['تکمیل شده', 'fin-badge--success'],
                                            'failed' => ['ناموفق', 'fin-badge--danger'],
                                            'cancelled' => ['لغو شده', 'fin-badge--muted'],
                                            'refunded' => ['بازگشت داده شده', 'fin-badge--info'],
                                        ];
                                        [$statusLabel, $statusClass] = $statusMap[$tx->status ?? ''] ?? [($tx->status ?? '—'), 'fin-badge--muted'];
                                        // FIX-M12-14 (گزارش ماژول ۱۲): علامت از خودِ مبلغِ علامت‌دار ledger
                                        // گرفته می‌شود نه صرفاً type — قبلاً transfer در فهرست types منفی
                                        // نبود و خروجی فرستنده با +۵۰,۰۰۰ نمایش داده می‌شد (ناسازگار با ledger).
                                        $amountRaw = (string)($tx->amount ?? '0');
                                        $isNegative = bccomp($amountRaw, '0', 8) < 0;
                                        $amount = (float)$amountRaw;
                                        ?>
                                        <tr>
                                            <td><code><?= e(substr((string)($tx->transaction_id ?? '—'), 0, 10)) ?></code></td>
                                            <td><?= e($typeLabels[$tx->type ?? ''] ?? ($tx->type ?? '—')) ?></td>
                                            <td class="fin-num <?= $isNegative ? 'fin-text-down' : 'fin-text-up' ?>"><?= $isNegative ? '-' : '+' ?><?= ($tx->currency ?? '') === 'usdt' ? fa_number(number_format(abs($amount), 4)) : fa_number(number_format(abs($amount))) ?></td>
                                            <td><span class="fin-badge <?= ($tx->currency ?? '') === 'usdt' ? 'fin-badge--success' : 'fin-badge--warning' ?>"><?= ($tx->currency ?? '') === 'usdt' ? 'USDT' : 'تومان' ?></span></td>
                                            <td><span class="fin-badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span></td>
                                            <td><?= !empty($tx->gateway) ? e($tx->gateway) : '—' ?></td>
                                            <td><?= to_jalali($tx->created_at ?? '') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($totalPages > 1): ?>
                            <div class="fin-actions" style="padding:16px; justify-content:center;">
                                <?php for ($i = max(1, $currentPage - 2); $i <= min($totalPages, $currentPage + 2); $i++): ?>
                                    <a href="?page=<?= e($i) ?><?= $type ? '&type=' . e($type) : '' ?><?= $currency ? '&currency=' . e($currency) : '' ?>" class="fin-btn <?= $i === $currentPage ? 'fin-btn-primary' : 'fin-btn-secondary' ?>"><?= e((string)$i) ?></a>
                                <?php endfor; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </div><!-- /fin-hub-panel history -->
        </main>
</div>

<!-- 🛡️ مودال پرداخت آنلاین (پنل افزایش موجودی) -->
<div class="fin-modal" id="onlinePaymentModal" aria-hidden="true">
    <div class="fin-modal__content">
        <div class="fin-modal__header">
            <h3>پرداخت آنلاین</h3>
            <button type="button" class="fin-modal__close" data-action="closeOnlinePaymentModal"><i class="material-icons">close</i></button>
        </div>
        <form method="POST" action="<?= url('/payment/request') ?>" id="paymentForm">
            <?= csrf_field() ?>
            <input type="hidden" name="idempotency_key" id="payment_idempotency_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <div class="fin-modal__body">
                <div class="fin-form-row one">
                    <div class="fin-form-group">
                        <label for="gateway">انتخاب درگاه پرداخت</label>
                        <select id="gateway" name="gateway" class="fin-form-control" required>
                            <option value="">انتخاب کنید</option>
                            <?php /* FIX-M-VIEW-MOCK: درگاه Mock فقط برای محیط‌های غیر-production است
                                   (AppServiceProvider در production استثنا می‌دهد — S4-H3)؛
                                   نمایش آن برای همهٔ کاربران گمراه‌کننده بود */ ?>
                            <?php if (config('app.env') !== 'production'): ?>
                            <option value="mock">درگاه شبیه‌ساز (Mock - تست لوکال)</option>
                            <?php endif; ?>
                            <option value="zarinpal">زرین‌پال</option>
                            <option value="nextpay">نکست‌پی</option>
                            <option value="idpay">آیدی‌پی</option>
                            <option value="dgpay">دی‌جی‌پی</option>
                        </select>
                    </div>
                </div>
                <div class="fin-form-row one">
                    <div class="fin-form-group">
                        <label for="amount">مبلغ واریز تومان</label>
                        <input type="number" id="amount" name="amount" class="fin-form-control" placeholder="مثال: 100000" min="10000" step="1000" required>
                        <small class="fin-form-text">حداقل مبلغ: ۱۰,۰۰۰ تومان</small>
                    </div>
                </div>
                <div class="fin-actions">
                    <!-- FIX-SETAMOUNT-ARGS: مقدار مبلغ قبلاً به‌صورت اتریبیوت بی‌اعتبار [50000]
                         نوشته می‌شد — هندلر مبلغ را دریافت نمی‌کرد. اکنون از data-action-args -->
                    <button type="button" class="fin-btn fin-btn-secondary" data-action="setAmount" data-action-args='["50000"]'>50,000</button>
                    <button type="button" class="fin-btn fin-btn-secondary" data-action="setAmount" data-action-args='["100000"]'>100,000</button>
                    <button type="button" class="fin-btn fin-btn-secondary" data-action="setAmount" data-action-args='["250000"]'>250,000</button>
                    <button type="button" class="fin-btn fin-btn-secondary" data-action="setAmount" data-action-args='["500000"]'>500,000</button>
                </div>
            </div>
            <div class="fin-modal__footer">
                <button type="button" class="fin-btn fin-btn-secondary" data-action="closeOnlinePaymentModal">انصراف</button>
                <button type="submit" class="fin-btn fin-btn-primary"><i class="material-icons">payment</i> انتقال به درگاه</button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= e($cspNonce ?? '') ?>">
// FIX-X111: قرارداد X106 — ثبت استاندارد هندلرها
// 🛡️ FIX-F04 (مالکیت یگانه): تعریف‌های showOnlinePaymentModal/closeOnlinePaymentModal/
// setAmount و شنوندهٔ کلیکِ بیرونِ مودال از اینجا حذف شدند — مالکیت یگانه با
// assets/js/views/userwalletdepositselect.js است (نسخهٔ crypto-safe کلید
// idempotency، هم‌قالب با bin2hex(random_bytes(16)) سمت سرور). پیش‌تر همین فایل
// بیرونی نسخهٔ امنِ اینجا را با Math.random بازنویسی می‌کرد (last-writer-wins).
// ثبت ChortkeActions در زمان کلیک به window.* ارجاع می‌دهد (late-binding) و
// قرارداد نام توابع برای همهٔ فراخوان‌ها (data-action) دست‌نخورده است.
window.ChortkeActions = Object.assign(window.ChortkeActions || {}, {
    showOnlinePaymentModal: function () { if (typeof window.showOnlinePaymentModal === 'function') window.showOnlinePaymentModal.call(this); },
    closeOnlinePaymentModal: function () { if (typeof window.closeOnlinePaymentModal === 'function') window.closeOnlinePaymentModal.call(this); },
    setAmount: function () { if (typeof window.setAmount === 'function') window.setAmount.apply(this, arguments); }
});
</script>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای مالی: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.fin-hub-panel[data-fin-panel]');
    var tabBtns = document.querySelectorAll('[data-fin-section]');

    function showFinSection(section) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.fin-hub-panel[data-fin-panel="' + section + '"]');
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) {
            if (b.classList.contains('fin-hub-tab')) {
                b.classList.toggle('active', b.getAttribute('data-fin-section') === section);
                // FIX-M12-33: همگام‌سازی aria-selected با وضعیت فعال tab
                if (b.getAttribute('role') === 'tab') {
                    b.setAttribute('aria-selected', b.getAttribute('data-fin-section') === section ? 'true' : 'false');
                }
            }
        });

        try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            var section = btn.getAttribute('data-fin-section');
            if (section) {
                showFinSection(section);
                try { history.pushState(null, '', '?section=' + section); } catch (err) {}
            }
        });
    });

    // حالت اولیه از URL
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    urlSection = String(urlSection).replace(/[^a-zA-Z0-9_-]/g, ''); /* FIX-R36-W3 (F-A4-04): ?section= خام داخل querySelector می‌توانست SyntaxError بدهد و JS هاب را بکشد */
    if (urlSection !== 'overview') {
        showFinSection(urlSection);
    }
});
</script>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userfinance.css') . '">';
$scripts = '<script nonce="' . e($cspNonce ?? '') . '" src="' . asset('assets/js/views/userwalletdepositselect.js') . '"></script>'
    . '<script nonce="' . e($cspNonce ?? '') . '" src="' . asset('assets/js/views/userwallettransfer.js') . '"></script>'
    . '<script nonce="' . e($cspNonce ?? '') . '" src="' . asset('assets/js/views/userwalletescrows.js') . '"></script>'
    . '<script nonce="' . e($cspNonce ?? '') . '" src="' . asset('assets/js/views/userwalletescrowcreate.js') . '"></script>';
include view_path('layouts.user');
?>
