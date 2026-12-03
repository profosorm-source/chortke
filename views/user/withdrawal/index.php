<?php
$title = 'برداشت وجه و درخواست‌ها (هاب تک‌صفحه‌ای)';
$hideSidebar = true;

$withdrawals = $withdrawals ?? [];
$summary = $summary ?? null;
$cards = $cards ?? [];
$siteCurrency = $siteCurrency ?? 'irt';
$minWithdrawal = (float)($minWithdrawal ?? 0);
$isKycVerified    = (bool)($isKycVerified ?? true);
$hasPending       = (bool)($hasPending ?? false);
$canWithdrawToday = (bool)($canWithdrawToday ?? true);
$hasVerifiedCards = (bool)($hasVerifiedCards ?? true);

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای: لیست درخواست‌ها و فرم ثبت برداشت، هر دو پنل
// همین صفحه هستند؛ روتر /wallet/withdraw صرفاً alias روی پنل create است.
$allowedSections = ['requests', 'create'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'requests';

$balance = $summary ? ($siteCurrency === 'irt' ? (float)($summary->balance_irt ?? 0) : (float)($summary->balance_usdt ?? 0)) : 0.0;
// FIX راند ۷۹ (X310): کلید قبلی config('withdrawal_fee_{cur}') شبح بود و همیشه ۰ برمی‌گرداند —
// در حالی که WithdrawalAdminService::calculateFee هنگام پردازش واقعاً «withdrawal_fee_percent_{cur}»
// را از AppSettings (قابل تنظیم در پنل ادمین) می‌خواند. حالا نمایش با منبع رسمی هم‌خوان است.
$feePercent = (float)setting("withdrawal_fee_percent_{$siteCurrency}", '0');
$unit = $siteCurrency === 'irt' ? 'تومان' : 'USDT';

// آیا فرم قابل نمایش است؟ (guard های درون‌خطی به جای ریدایرکت)
$canShowForm = $isKycVerified && !$hasPending && $canWithdrawToday && $hasVerifiedCards && ($siteCurrency !== 'irt' || !empty($cards));

// FIX-X184 (راند ۴۷): کارت وضعیت وعدهٔ SLA برداشت — محاسبهٔ زنده از مُهرِ لحظهٔ ثبت
// (الگوی X165/X166؛ وعدهٔ درخواست‌های قدیمی که مُهر ندارند هرگز ادعا نمی‌شود)
$wdSlaPending = null;
// FIX-S34-B14-F16 (گزارش بخش ۱۴): کارمزد ثابت به منبع نمایش فرم اضافه شد —
// JS فقط درصد را داشت و پیش‌نمایش خالص با محاسبهٔ سرور (درصد + ثابت) نمی‌خواند.
$feeFixed = (float)setting("withdrawal_fee_fixed_{$siteCurrency}", '0');
foreach ($withdrawals as $wdRow) {
    if (($wdRow->status ?? '') === 'pending' && (int)($wdRow->sla_promised_minutes ?? 0) > 0 && !empty($wdRow->sla_promised_at)) {
        $wdSlaPending = $wdRow;
        break;
    }
}

ob_start();
?>

<div id="financeWithdrawRoot"
     class="fin-wrap"
     data-currency="<?= e(strtoupper($siteCurrency)) ?>"
     data-min="<?= e((string)$minWithdrawal) ?>"
     data-max="<?= e((string)$balance) ?>"
     data-fee="<?= e((string)$feePercent) ?>"
     data-fee-fixed="<?= e((string)$feeFixed) ?>"
     <?php /* FIX(bug#14): مقدار URL فرم روی data-action قرار می‌گرفت؛
            data-action فقط نام هندلر event-delegation است و core.js روی هر
            [data-action] کلیک را preventDefault می‌کند — در نتیجه submit بومی
            فرم برداشت هرگز اجرا نمی‌شد. به data-form-action منتقل شد. */ ?>
     data-form-action="<?= e(url('/wallet/withdraw')) ?>"
     data-redirect="<?= e(url('/withdrawals')) ?>"
     data-limits-url="<?= e(url('/withdrawal/limits')) ?>"
     data-csrf="<?= e(csrf_token()) ?>">

    <section class="fin-hero">
        <div class="fin-hero__main">
            <div class="fin-hero__icon"><i class="material-icons">pending_actions</i></div>
            <div>
                <div class="fin-hero__eyebrow">Withdrawal Hub</div>
                <h1 class="fin-hero__title">مرکز برداشت وجه</h1>
                <p class="fin-hero__sub">ثبت درخواست جدید و پیگیری وضعیت برداشت‌های تومانی و رمزارزی، همه از یک مرکز واحد.</p>
            </div>
        </div>
        <div class="fin-hero__side">
            <a href="<?= url('/wallet') ?>" class="fin-btn fin-btn-panel"><i class="material-icons">arrow_forward</i> بازگشت به مرکز مالی</a>
            <button type="button" class="fin-btn fin-btn-primary" data-wd-section="create"><i class="material-icons">add_circle</i> درخواست جدید</button>
        </div>
    </section>

    <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only; in-page sidebar removed -->
    <main class="fin-hub-main">
            <!-- تب‌های ناوبری هاب برداشت (تک‌صفحه‌ای) -->
            <nav class="wd-hub-subnav" aria-label="بخش‌های هاب برداشت" style="display:flex; gap:10px; margin-bottom:24px; border-bottom:1px solid var(--fin-border-soft,#181F2A); padding-bottom:14px; flex-wrap:wrap;">
                <button type="button" class="<?= $initialSection === 'requests' ? 'active' : '' ?> wd-hub-tab" data-wd-section="requests" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#f59e0b;">pending_actions</span> درخواست‌های برداشت (<?= fa_number(number_format((int)($wdTotal ?? count($withdrawals)))) ?>)
                </button>
                <button type="button" class="<?= $initialSection === 'create' ? 'active' : '' ?> wd-hub-tab" data-wd-section="create" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
                    <span class="material-icons" style="font-size:20px; color:#10b981;">add_circle</span> ثبت درخواست جدید
                </button>
            </nav>
            <style nonce="<?= e(csp_nonce()) ?>">
                .wd-hub-panel{display:none;}
                .wd-hub-panel.active{display:block;}
                .wd-hub-tab.active{background:rgba(245,158,11,0.15)!important; color:#f59e0b!important;}
                button.fin-btn{font-family:inherit;text-align:start;}
            </style>

            <!-- ═══ پنل ۱: لیست درخواست‌ها ═══ -->
            <div class="wd-hub-panel <?= $initialSection === 'requests' ? 'active' : '' ?>" data-wd-panel="requests">
            <section class="fin-section">
                <div class="fin-section__header">
                    <div class="fin-section__title"><i class="material-icons">payments</i> لیست برداشت‌ها</div>
                    <span class="fin-badge fin-badge--info"><?= fa_number(number_format((int)($wdTotal ?? count($withdrawals)))) ?> درخواست</span>
                </div>

                <?php if (empty($withdrawals)): ?>
                    <div class="fin-empty">
                        <i class="material-icons">payments</i>
                        <h3>هنوز درخواست برداشتی ندارید</h3>
                        <p>برای برداشت وجه از کیف پول خود، درخواست جدید ثبت کنید.</p>
                        <button type="button" class="fin-btn fin-btn-primary" data-wd-section="create">درخواست برداشت</button>
                    </div>
                <?php else: ?>
                    <div class="fin-table-wrap">
                        <table class="fin-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>مبلغ</th>
                                    <th>ارز</th>
                                    <th>مقصد</th>
                                    <th>تاریخ</th>
                                    <th>وضعیت</th>
                                    <th style="text-align:center;">عملیات</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($withdrawals as $w): ?>
                                    <?php
                                    $statusMap = [
                                        'pending'    => ['در انتظار', 'fin-badge--warning'],
                                        'processing' => ['در حال پردازش', 'fin-badge--info'],
                                        'completed'  => ['تکمیل شده', 'fin-badge--success'],
                                        'rejected'   => ['رد شده', 'fin-badge--danger'],
                                        'cancelled'  => ['لغو شده', 'fin-badge--muted'],
                                    ];
                                    [$statusLabel, $statusClass] = $statusMap[$w->status ?? ''] ?? [($w->status ?? '—'), 'fin-badge--muted'];
                                    $currency = strtolower((string)($w->currency ?? 'irt'));
                                    ?>
                                    <tr>
                                        <td class="fin-num"><?= (int)($w->id ?? 0) ?></td>
                                        <td class="fin-num fin-text-down"><?= $currency === 'usdt' ? fa_number(number_format((float)($w->amount ?? 0), 4)) : fa_number(number_format((float)($w->amount ?? 0))) ?></td>
                                        <td><span class="fin-badge <?= $currency === 'usdt' ? 'fin-badge--success' : 'fin-badge--warning' ?>"><?= $currency === 'usdt' ? 'USDT' : 'تومان' ?></span></td>
                                        <td>
                                            <?php if (!empty($w->card_number)): ?>
                                                <i class="material-icons" style="font-size:15px;vertical-align:middle;">credit_card</i>
                                                <?= e(strlen($w->card_number) >= 8 ? substr($w->card_number,0,4).'  ****  ****  '.substr($w->card_number,-4) : $w->card_number) ?> <?= !empty($w->bank_name) ? '(' . e($w->bank_name) . ')' : '' ?>
                                            <?php elseif (!empty($w->wallet_address)): ?>
                                                <i class="material-icons" style="font-size:15px;vertical-align:middle;">currency_bitcoin</i>
                                                <?= e(substr($w->wallet_address, 0, 12)) ?>...
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td><?= to_jalali($w->created_at ?? '') ?></td>
                                        <td>
                                            <span class="fin-badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
                                            <?php // FIX-X184 (راند ۴۷): وعدهٔ SLA هر ردیف — الگوی KYC/X166 ?>
                                            <?php $wdPm = (int)($w->sla_promised_minutes ?? 0); ?>
                                            <?php if ($wdPm > 0 && !empty($w->sla_promised_at)):
                                                $wdSt = (string)($w->status ?? '');
                                                if (in_array($wdSt, ['pending', 'processing'], true)):
                                                    $wdRowRemain = (int)ceil((strtotime($w->sla_promised_at) + $wdPm * 60 - time()) / 60); ?>
                                                <small class="fin-text-down" style="display:block;margin-top:5px;color:<?= $wdRowRemain < 0 ? '#b91c1c' : 'inherit' ?>;" title="وعدهٔ پردازش مُهرشده در لحظهٔ ثبت (FIX-X184)">⏳ <?= $wdRowRemain < 0 ? 'از وعدهٔ ' . fa_number((string)$wdPm) . ' دقیقه‌ای گذشته' : fa_number((string)max(0, $wdRowRemain)) . ' دقیقه تا پایان وعده' ?></small>
                                                <?php elseif (in_array($wdSt, ['completed', 'rejected'], true) && !empty($w->processed_at)):
                                                    $wdRespMin = (int)ceil((strtotime($w->processed_at) - strtotime($w->sla_promised_at)) / 60);
                                                    $wdInTime  = ($wdRespMin <= $wdPm); ?>
                                                <small class="fin-text-down" style="display:block;margin-top:5px;" title="زمان واقعی پردازش در برابر وعدهٔ مُهرشده (FIX-X184)">پردازش در <?= fa_number((string)max(0, $wdRespMin)) ?> دقیقه <?= $wdInTime ? '✓ در وعده' : '✗ خارج از وعده' ?></small>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <?php if (!empty($w->reject_reason) && ($w->status ?? '') === 'rejected'): ?>
                                                <small class="fin-text-down" style="display:block;margin-top:5px;"><?= e($w->reject_reason) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <!-- FIX-X6 (Task 11): دکمه لغو فقط برای وضعیت در انتظار؛
                                             مسیر بک‌اند POST /withdrawals/{id}/cancel از قبل موجود بود ولی در UI
                                             در دسترس نبود و وجه قفل‌شده تا رسیدگی ادمین معلق می‌ماند. -->
                                        <td style="text-align:center;">
                                            <?php if (($w->status ?? '') === 'pending'): ?>
                                                <button type="button"
                                                        class="fin-btn fin-btn-secondary wd-cancel-btn"
                                                        data-action="cancel-withdrawal"
                                                        data-withdrawal-id="<?= (int)($w->id ?? 0) ?>"
                                                        data-amount="<?= e((string)number_format((float)($w->amount ?? 0), strtolower($w->currency ?? $siteCurrency) === 'usdt' ? 4 : 0, '.', '')) ?>"
                                                        data-currency="<?= e(strtoupper($w->currency ?? $siteCurrency)) ?>"
                                                        title="بازگشت وجه قفل‌شده به موجودی قابل برداشت"
                                                        style="padding:7px 14px; border-radius:10px; font-size:0.85rem;">
                                                    <i class="material-icons" style="font-size:15px;vertical-align:middle;">close</i> لغو درخواست
                                                </button>
                                            <?php else: ?>
                                                <span class="fin-text-down" style="font-size:0.8rem;">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php if (($wdPages ?? 1) > 1): ?>
                        <!-- FIX-S34-B14-F20 (گزارش بخش ۱۴): صفحه‌بندی تاریخچه — رکوردهای
                        قدیمی‌تر از صفحهٔ اول (سقف قبلی: ۵۰) دیگر از UI مخفی نمی‌مانند؛
                        لینک‌ها section=requests را حفظ می‌کنند تا پنل فعال عوض نشود. -->
                        <nav class="wd-pager" style="display:flex; gap:8px; justify-content:center; align-items:center; padding:16px 0 4px; flex-wrap:wrap;">
                            <?php for ($p = 1; $p <= (int)$wdPages; $p++): if ($p > 7 && $p !== $wdPage && $p !== $wdPages) { continue; } ?>
                                <a href="?section=requests&page=<?= $p ?>"
                                   class="fin-btn <?= $p === (int)$wdPage ? 'fin-btn-primary' : 'fin-btn-secondary' ?>"
                                   style="padding:6px 14px; border-radius:10px; font-size:0.85rem; <?= $p === (int)$wdPage ? '' : 'text-decoration:none;' ?>"><?= fa_number($p) ?></a>
                            <?php endfor; ?>
                            <span style="font-size:0.8rem; opacity:.7;">مجموع: <?= fa_number((int)$wdTotal) ?> درخواست</span>
                        </nav>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
            </div><!-- /wd-hub-panel requests -->

            <!-- ═══ پنل ۲: ثبت درخواست جدید ═══ -->
            <div class="wd-hub-panel <?= $initialSection === 'create' ? 'active' : '' ?>" data-wd-panel="create">
                <?php if (!$isKycVerified): ?>
                    <div class="fin-alert fin-alert-warning">
                        <i class="material-icons">verified_user</i>
                        <div><strong>احراز هویت لازم است:</strong> برای برداشت وجه ابتدا باید احراز هویت شما تکمیل و تأیید شود.
                            <a href="<?= url('/kyc') ?>" class="fin-btn fin-btn-secondary" style="margin-right:10px;">شروع احراز هویت</a>
                        </div>
                    </div>
                <?php elseif ($hasPending): ?>
                    <div class="fin-alert fin-alert-info">
                        <i class="material-icons">hourglass_top</i>
                        <div>
                            <?php // FIX-X184 (راند ۴۷): پیام زندهٔ وعده — صادقانه، فقط وقتی وعده مُهر شده باشد ?>
                            <?php if ($wdSlaPending !== null):
                                $wdSlaMinutes  = (int)$wdSlaPending->sla_promised_minutes;
                                $wdDeadlineTs  = (int)strtotime($wdSlaPending->sla_promised_at) + $wdSlaMinutes * 60;
                                $wdRemainMin   = (int)ceil(($wdDeadlineTs - time()) / 60);
                                $wdBreached    = ($wdRemainMin < 0);
                            ?>
                            <strong>درخواست در انتظار:</strong> شما یک درخواست برداشت در انتظار تأیید دارید.
                            <?php if ($wdBreached): ?>
                                <div style="margin-top:6px;">⏳ وعدهٔ <?= fa_number((string)$wdSlaMinutes) ?> دقیقه‌ایِ پردازش سپری شده است — درخواست شما در اولویت پیگیری تیم مالی است.</div>
                            <?php else: ?>
                                <div style="margin-top:6px;">⏳ <strong><?= fa_number((string)max(0, $wdRemainMin)) ?> دقیقه</strong> تا پایان وعدهٔ <?= fa_number((string)$wdSlaMinutes) ?> دقیقه‌ای پردازش.</div>
                            <?php endif; ?>
                            وضعیت آن را در تب «درخواست‌های برداشت» ببینید.
                            <?php else: ?>
                            <strong>درخواست در انتظار:</strong> شما یک درخواست برداشت در انتظار تأیید دارید. پس از تسویه آن می‌توانید درخواست جدید ثبت کنید. وضعیت آن را در تب «درخواست‌های برداشت» ببینید.
                            <?php endif; ?>
                        </div>
                    </div>
                <?php elseif (!$canWithdrawToday): ?>
                    <div class="fin-alert fin-alert-warning">
                        <i class="material-icons">schedule</i>
                        <div><strong>محدودیت برداشت:</strong> امروز یکبار برداشت انجام داده‌اید. برداشت بعدی از فردا امکان‌پذیر است.</div>
                    </div>
                <?php elseif (!$hasVerifiedCards): ?>
                    <div class="fin-alert fin-alert-warning">
                        <i class="material-icons">credit_card</i>
                        <div><strong>کارت بانکی تأییدشده لازم است:</strong> ابتدا باید کارت بانکی خود را ثبت و تأیید کنید.
                            <a href="<?= url('/bank-cards/create') ?>" class="fin-btn fin-btn-secondary" style="margin-right:10px;">ثبت کارت بانکی</a>
                        </div>
                    </div>
                <?php elseif ($summary && $canShowForm): ?>
                    <section class="fin-stats">
                        <div class="fin-stat fin-stat--gold">
                            <div class="fin-stat__icon"><i class="material-icons">account_balance_wallet</i></div>
                            <div><span class="fin-stat__lbl">موجودی قابل برداشت</span><span class="fin-stat__val fin-num"><?= $siteCurrency === 'irt' ? fa_number(number_format($balance)) : fa_number(number_format($balance, 4)) ?></span><span class="fin-stat__unit"><?= e($unit) ?></span></div>
                        </div>
                        <div class="fin-stat fin-stat--blue">
                            <div class="fin-stat__icon"><i class="material-icons">price_check</i></div>
                            <div><span class="fin-stat__lbl">حداقل برداشت</span><span class="fin-stat__val fin-num"><?= $siteCurrency === 'irt' ? fa_number(number_format($minWithdrawal)) : fa_number(number_format($minWithdrawal, 4)) ?></span><span class="fin-stat__unit"><?= e($unit) ?></span></div>
                        </div>
                        <div class="fin-stat fin-stat--green">
                            <div class="fin-stat__icon"><i class="material-icons">percent</i></div>
                            <div><span class="fin-stat__lbl">کارمزد برداشت</span><span class="fin-stat__val fin-num"><?= fa_number(number_format($feePercent, 2)) ?>%</span><span class="fin-stat__unit">در صورت فعال بودن</span></div>
                        </div>
                        <div class="fin-stat <?= !empty($summary->can_withdraw_today) ? 'fin-stat--green' : 'fin-stat--red' ?>">
                            <div class="fin-stat__icon"><i class="material-icons">event_available</i></div>
                            <div><span class="fin-stat__lbl">وضعیت برداشت امروز</span><span class="fin-stat__val"><?= !empty($summary->can_withdraw_today) ? 'مجاز' : 'غیرفعال' ?></span><span class="fin-stat__unit">محدودیت روزانه</span></div>
                        </div>
                    </section>

                    <div id="withdrawalLimitsBox" class="fin-alert fin-alert-info" style="display:none;">
                        <i class="material-icons">info</i>
                        <div>
                            <strong id="limitsProfileLabel"></strong>
                            <div id="limitsDetail" style="margin-top:8px;"></div>
                        </div>
                    </div>

                    <?php if (empty($summary->can_withdraw_today)): ?>
                        <div class="fin-alert fin-alert-warning"><i class="material-icons">schedule</i><div><strong>محدودیت برداشت:</strong> امروز یکبار برداشت انجام داده‌اید. برداشت بعدی از فردا امکان‌پذیر است.</div></div>
                    <?php endif; ?>

                    <div class="fin-alert fin-alert-danger">
                        <i class="material-icons">warning</i>
                        <div>
                            <strong>توجه مهم:</strong> پس از ثبت درخواست، مبلغ برداشت تا زمان تأیید یا رد توسط تیم مالی قفل می‌شود. اطلاعات مقصد را با دقت بررسی کنید.
                        </div>
                    </div>

                    <!-- 🛡️ OPT-IN REWARD VIDEO BANNER (تسریع در واریز برداشت) -->

                <!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S برداشت -->

                <?php /* U1/Round24-Wave3: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
                /* 🛡️ FIX-T30-40-R4 (هم‌الگوی گزینهٔ A کارفرما برای T30-40 — دور T30R4):
                   پیام‌های موفقیت پاپ‌آپ دیگر «در اولویت واریز قرار گرفت» نمی‌گویند — در
                   لحظهٔ موفقیت، درخواستی هنوز ثبت نشده و وعدهٔ واقعی (مصرف‌کننده:
                   boost_queue_order در Admin/WithdrawalController): «درخواستی که تا پنجرهٔ اعتبار
                   بوست ثبت می‌کنید، در اولویت بررسی و پرداخت تیم مالی قرار می‌گیرد». پنجره از
                   boost_ttl() (منبع واحد helpers) می‌آید نه عدد هاردکد ویو — هم‌مقیاس با TTL رجیستری.
                   متغیر مردهٔ دو-منبعیِ (config+setting، بدون هیچ مصرف‌کننده) ساعتِ تسریع هم
                   حذف شد — هم‌الگوی REV1 دور R3. */
                $withdrawBoostWindowHours = (int) round(boost_ttl('withdraw') / 3600);
                $rvPrefix = 'with'; $rvArea = 'withdraw'; $rvModalToken = 'withdraw'; $rvStartFn = 'startWithdrawalRewardedVideo'; $rvHideFn = 'hideWithBoostPopupLocal';
                $rvAccent = '#10b981'; $rvAccentRgb = '16,185,129'; $rvHeading = '🚀 تسریع در واریز برداشت وجه'; $rvBadge = 'کاملاً اختیاری و هدیه';
                $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، درخواست برداشتی که ثبت می‌کنید در اولویت بررسی و پرداخت تیم مالی قرار بگیرد و سریع‌تر واریز شود؟ پاداش تا ' . (e(fa_digits((string) $withdrawBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
                $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: درخواست برداشتی که تا ' . (e(fa_digits((string) $withdrawBoostWindowHours))) . ' ساعت آینده ثبت کنید، در اولویت بررسی و پرداخت تیم مالی قرار می‌گیرد.'; $rvCloseLabel = 'متوجه شدم';
                $rvCloseJs = 'alert(\'پاداش شما ثبت شد: درخواست برداشتی که تا ' . fa_digits((string) $withdrawBoostWindowHours) . ' ساعت آینده ثبت کنید، با اولویت بررسی و پرداخت قرار می‌گیرد.\');';
                include view_path('partials.reward-video-popup');
                ?>

                <?php
                /* 🛡️ FIX-T30-40-R4 (نشان «اولویت فعال» — هم‌الگوی فرم تیکت دور R3):
                   پاپ‌آپ ویدیو در لحظهٔ موفقیت وعدهٔ «اولویت بررسی و پرداخت» می‌دهد ولی
                   درخواستی هنوز ثبت نشده؛ این نشان وعده را در مرز تصمیم (فرم برداشت)
                   زنده نگه می‌دارد و مهلت اعتبار را شفاف می‌کند. فقط وقتی بوست واقعاً
                   فعال است رندر می‌شود — همان شرط مصرف در boost_queue_order ادمین
                   (قرارداد FIX-X117: وعدهٔ نشانگر = قرارداد سرویس). مهلت از مرز داده:
                   boost_active/boost_remaining (helpers) — خطای کش = بدون نشان، رندر
                   فرم هرگز نمی‌شکند. متن زمان از منبع واحد boost_validity_text() (R4). */
                $withdrawBoostUid = (int) (user_id() ?? 0);
                $withdrawBoostRemainingSec = ($withdrawBoostUid > 0 && boost_active('withdraw', $withdrawBoostUid)) ? boost_remaining('withdraw', $withdrawBoostUid) : 0;
                ?>
                <?php if ($withdrawBoostRemainingSec > 0): ?>
                    <div class="fin-alert fin-alert-success"><i class="material-icons">bolt</i><div><strong>اولویت بررسی و پرداخت (پاداش ویدیو) فعال است.</strong> درخواست برداشتی که اکنون ثبت می‌کنید در اولویت بررسی و پرداخت تیم مالی قرار می‌گیرد — اعتبار پاداش: <?= e(boost_validity_text($withdrawBoostRemainingSec)) ?>.</div></div>
                <?php endif; ?>

                    <section class="fin-form-card">
                        <div class="fin-form-card__head"><span><i class="material-icons">edit_note</i> اطلاعات برداشت</span></div>
                        <div class="fin-form-card__body">
                            <form method="POST" action="<?= url('/wallet/withdraw') ?>" id="withdrawalForm">
                                <?= csrf_field() ?>
                                <input type="hidden" name="idempotency_key" id="idempotencyKey" value="">
                                <input type="hidden" name="device_fingerprint" id="deviceFingerprint" value="">
                                <?php /* FIX-OP3: فیلد مردهٔ request_timestamp حذف شد (هیچ مصرف‌کننده‌ای در backend ندارد) */ ?>
                                <input type="hidden" name="currency" value="<?= e(strtoupper($siteCurrency)) ?>">

                                <?php if ($siteCurrency === 'irt'): ?>
                                    <div class="fin-form-row one">
                                        <div class="fin-form-group">
                                            <label for="card_id">کارت مقصد</label>
                                            <select id="card_id" name="bank_card_id" class="fin-form-control" required>
                                                <option value="">انتخاب کنید</option>
                                                <?php foreach ($cards as $card): ?>
                                                    <option value="<?= e($card->id) ?>" data-bank="<?= e($card->bank_name) ?>">
                                                        <?= e(substr($card->card_number, 0, 4)) ?>-****-****-<?= e(substr($card->card_number, -4)) ?> (<?= e($card->bank_name) ?>) <?= !empty($card->is_default) ? '⭐ پیش‌فرض' : '' ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <small class="fin-form-text">برداشت به کارت تأییدشده انتخابی واریز می‌شود.</small>
                                        </div>
                                    </div>
                                    <div class="fin-alert fin-alert-info" id="card_info" style="display:none;"><i class="material-icons">credit_card</i><div><strong>کارت انتخابی:</strong><div id="card_details"></div></div></div>
                                <?php else: ?>
                                    <div class="fin-form-row">
                                        <div class="fin-form-group">
                                            <label for="network">شبکه انتقال</label>
                                            <select id="network" name="crypto_network" class="fin-form-control" required>
                                                <option value="">انتخاب کنید</option>
                                                <option value="BNB20">BNB Smart Chain (BEP20)</option>
                                                <option value="TRC20">TRON Network (TRC20)</option>
                                            </select>
                                        </div>
                                        <div class="fin-form-group">
                                            <label for="wallet_address">آدرس کیف پول USDT</label>
                                            <input type="text" id="wallet_address" name="crypto_wallet" class="fin-form-control" dir="ltr" placeholder="0x... یا T..." required>
                                            <small class="fin-form-text">آدرس و شبکه باید کاملاً مطابق باشند.</small>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <div class="fin-form-row">
                                    <div class="fin-form-group">
                                        <label for="amount">مبلغ برداشت (<?= e($unit) ?>)</label>
                                        <input type="number" id="amount" name="amount" class="fin-form-control" min="<?= e((string)$minWithdrawal) ?>" max="<?= e((string)$balance) ?>" step="any" placeholder="<?= $siteCurrency === 'irt' ? '100000' : '50' ?>" required>
                                        <?php /* FIX-S34-B14-F18 (گزارش بخش ۱۴): step عددی حذف شد (step=any) —
                                        قبلاً step=1000 تومان باعث stepMismatch برای مبالغ نامضرب (مثل ۱۵۰٬۵۰۰)
                                        و step=0.01 مانع دقت هشت‌رقمی USDT می‌شد؛ دکمهٔ «همه موجودی» فرم را
                                        بلاک می‌کرد. قواعد مالی (حداقل/حداکثر/اعشار IRT) منبع حقیقت سروری است. */ ?>
                                        <small class="fin-form-text">حداقل: <?= $siteCurrency === 'irt' ? fa_number(number_format($minWithdrawal)) : fa_number(number_format($minWithdrawal, 4)) ?> — حداکثر: <?= $siteCurrency === 'irt' ? fa_number(number_format($balance)) : fa_number(number_format($balance, 4)) ?></small>
                                    </div>
                                    <div class="fin-form-group">
                                        <label>مبلغ قابل دریافت</label>
                                        <div class="fin-form-control" style="display:flex;align-items:center;justify-content:space-between;"><strong class="fin-num" id="receive_amount">0</strong><span><?= e($unit) ?></span></div>
                                        <small class="fin-form-text">پس از کسر کارمزد احتمالی</small>
                                    </div>
                                </div>

                                <div class="fin-actions">
                                    <?php if ($siteCurrency === 'irt'): ?>
                                        <button type="button" class="fin-btn fin-btn-secondary" data-action="set-quick-amount" data-value="<?= e((string)min(100000, $balance)) ?>">100,000</button>
                                        <button type="button" class="fin-btn fin-btn-secondary" data-action="set-quick-amount" data-value="<?= e((string)min(250000, $balance)) ?>">250,000</button>
                                        <button type="button" class="fin-btn fin-btn-secondary" data-action="set-quick-amount" data-value="<?= e((string)min(500000, $balance)) ?>">500,000</button>
                                    <?php else: ?>
                                        <button type="button" class="fin-btn fin-btn-secondary" data-action="set-quick-amount" data-value="<?= e((string)min(50, $balance)) ?>">50</button>
                                        <button type="button" class="fin-btn fin-btn-secondary" data-action="set-quick-amount" data-value="<?= e((string)min(100, $balance)) ?>">100</button>
                                        <button type="button" class="fin-btn fin-btn-secondary" data-action="set-quick-amount" data-value="<?= e((string)min(500, $balance)) ?>">500</button>
                                    <?php endif; ?>
                                    <button type="button" class="fin-btn fin-btn-secondary" data-action="set-max-amount"><i class="material-icons">select_all</i> همه موجودی</button>
                                </div>

                                <label class="fin-alert fin-alert-warning" style="cursor:pointer;margin-top:16px;">
                                    <input type="checkbox" id="confirm_withdrawal" required style="margin-top:6px;">
                                    <span>اطلاعات مقصد و مبلغ را بررسی کردم و می‌دانم پس از ثبت درخواست، موجودی قفل می‌شود.</span>
                                </label>

                                <div class="fin-actions">
                                    <button type="submit" class="fin-btn fin-btn-danger" id="submit_btn" disabled><i class="material-icons">send</i> ثبت درخواست برداشت</button>
                                    <button type="button" class="fin-btn fin-btn-secondary" data-wd-section="requests">مشاهده درخواست‌ها</button>
                                </div>
                            </form>
                        </div>
                    </section>
                <?php elseif ($summary): ?>
                    <div class="fin-alert fin-alert-danger"><i class="material-icons">error</i> خطا در دریافت اطلاعات کیف پول</div>
                <?php else: ?>
                    <div class="fin-alert fin-alert-danger"><i class="material-icons">error</i> خطا در دریافت اطلاعات کیف پول</div>
                <?php endif; ?>
            </div><!-- /wd-hub-panel create -->
        </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای برداشت: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.wd-hub-panel[data-wd-panel]');
    var tabBtns = document.querySelectorAll('[data-wd-section]');

    function showWdSection(section) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.wd-hub-panel[data-wd-panel="' + section + '"]');
        // FIX-S34-B14-F25 (گزارش بخش ۱۴): fallback — URL با section ناشناخته قبلاً
        // همهٔ پنل‌ها را بدون پنل فعال رها می‌کرد؛ اکنون به پنل requests برمی‌گردد.
        if (!target) {
            section = 'requests';
            target = document.querySelector('.wd-hub-panel[data-wd-panel="requests"]');
        }
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) {
            if (b.classList.contains('wd-hub-tab')) b.classList.toggle('active', b.getAttribute('data-wd-section') === section);
        });

        try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            var section = btn.getAttribute('data-wd-section');
            if (section) {
                showWdSection(section);
                try { history.pushState(null, '', '?section=' + section); } catch (err) {}
            }
        });
    });

    // حالت اولیه از URL
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    if (urlSection !== 'requests') {
        showWdSection(urlSection);
    }
});
</script>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userfinance.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userwithdrawalcreate.js') . '"></script>'
         . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userwithdrawalindex.js') . '"></script>';
include view_path('layouts.user');
?>
