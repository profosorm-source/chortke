<?php
$title = 'قرعه‌کشی';
ob_start();
?>

<div class="content-header">
    <h4><span class="material-icons icon-lg">casino</span> قرعه‌کشی روزانه</h4>
</div>

<?php if ($activeRound): ?>
<!-- دوره فعال -->
<div class="card lottery-hero">
    <div class="card-body text-center">
        <h3><?= e($activeRound->title) ?></h3>
        <p class="text-muted">
            <?= e(to_jalali($activeRound->start_date ?? '')) ?> تا <?= e(to_jalali($activeRound->end_date ?? '')) ?>
        </p>
        <div class="prize-badge">
            <span class="material-icons">emoji_events</span>
            <span>جایزه: <strong><?= fa_number(number_format($activeRound->prize_amount)) ?></strong>
                <?= ($activeRound->currency ?? 'irt') === 'usdt' ? 'تتر' : 'تومان' ?></span>
        </div>

        <?php if (!$participation): ?>
        <!-- دکمه شرکت -->
        <div class="mt-4">
            <?php $entryFee = (float)($activeRound->entry_fee ?? $activeRound->ticket_price ?? 0); ?>
            <?php if ($entryFee > 0): ?>
            <p class="text-warning">هزینه ورود: <?= fa_number(number_format($entryFee)) ?>
                <?= ($activeRound->currency ?? 'irt') === 'usdt' ? 'تتر' : 'تومان' ?></p>
            <?php else: ?>
            <p class="text-success">رایگان!</p>
            <?php endif; ?>
            <button class="btn btn-primary btn-lg" data-action="join-lottery" data-round-id="<?= e($activeRound->id) ?>">
                <span class="material-icons">add_circle</span> شرکت در قرعه‌کشی
            </button>

            <?php /* FIX-S17-F01 (بازبینی بخش ۱۷، یافتهٔ F-01): دکمهٔ «افزایش شانس با
               ویدیو» + مودال شمارش‌گر قبلی به‌طور کامل حذف شده بود چون هیچ پایه‌ای
               در بک‌اند نداشت (صرف تایمر). 🛡️ FIX-POP (تصمیم ۳-A مالک): بوست
               ویدیویی شانس «از نو و واقعی» ساخته شد — طبق همان دستورالعملِ همین
               کامنت (الگوی claim اتمیک + ثبت سرور): پاپ‌آپ پایینِ صفحه با معماری
               «برگه/تمبر» (جلسهٔ S2S + postback امضاشدهٔ شبکه) پذیرش می‌شود؛
               مصرف‌کنندهٔ واقعی: UpdateLotteryChanceScoresJob با ضریب شانسِ
               ویدیوییِ قابل‌تنظیم از پنل ادمین.
               نکتهٔ قرارداد تست: این نما نباید رشتهٔ شبکه‌ای هاردکد کند (Pkg6). */ ?>
        </div>
        <?php else: ?>
        <!-- اطلاعات شرکت‌کننده -->
        <div class="mt-4">
            <div class="code-display">
                <span class="code-label">کد/شماره بلیت شما:</span>
                <div class="code-digits">
                    <?php $ticketCode = (string)($participation->ticket_number ?? ('LT-' . ($participation->id ?? ''))); ?>
                    <?php foreach (str_split($ticketCode) as $digit): ?>
                    <span class="digit"><?= e($digit) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($participation && $todayNumbers): ?>
<!-- رأی‌گیری امروز -->
<div class="card mt-4">
    <div class="card-header">
        <h5><span class="material-icons">how_to_vote</span> رأی‌گیری امروز</h5>
        <?php if ($todayNumbers->selected_number !== null): ?>
        <span class="badge badge-success">عدد منتخب: <?= e($todayNumbers->selected_number) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body text-center">
        <p>یکی از اعداد زیر را انتخاب کنید:</p>
        <div class="vote-numbers">
            <?php
            $nums = [(int)($todayNumbers->number1 ?? $todayNumbers->number_1 ?? 0), (int)($todayNumbers->number2 ?? $todayNumbers->number_2 ?? 0), (int)($todayNumbers->number3 ?? $todayNumbers->number_3 ?? 0)];
            foreach ($nums as $n):
                $isVoted = $userVote && (int)$userVote->voted_number === $n;
            ?>
            <button class="vote-btn <?= $isVoted ? 'voted' : '' ?>"
                    <?= $userVote ? 'disabled' : '' ?>
                    data-action="cast-vote" data-round-id="<?= e($activeRound->id) ?>" data-number="<?= e($n) ?>">
                <?= e($n) ?>
                <?php if ($isVoted): ?><span class="material-icons icon-sm">check</span><?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
        <?php if ($userVote): ?>
        <p class="mt-3 text-success"><span class="material-icons icon-sm">check_circle</span> رأی شما ثبت شد.</p>
        <?php else: ?>
        <p class="mt-3 text-muted">هر کاربر فقط یک رأی در روز دارد.</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- آمار عمومی -->
<?php if ($distribution): ?>
<div class="card mt-4">
    <div class="card-header">
        <h5><span class="material-icons">bar_chart</span> وضعیت کلی شرکت‌کنندگان</h5>
    </div>
    <div class="card-body">
        <div class="stats-grid">
            <div class="stat-card stat-green">
                <div class="stat-info">
                    <span class="stat-label">شانس زیاد</span>
                    <span class="stat-value"><?= e($distribution['high']) ?> نفر</span>
                </div>
            </div>
            <div class="stat-card stat-orange">
                <div class="stat-info">
                    <span class="stat-label">شانس متوسط</span>
                    <span class="stat-value"><?= e($distribution['medium']) ?> نفر</span>
                </div>
            </div>
            <div class="stat-card stat-red">
                <div class="stat-info">
                    <span class="stat-label">شانس کم</span>
                    <span class="stat-value"><?= e($distribution['low']) ?> نفر</span>
                </div>
            </div>
            <div class="stat-card stat-blue">
                <div class="stat-info">
                    <span class="stat-label">کل شرکت‌کنندگان</span>
                    <span class="stat-value"><?= e($distribution['total']) ?> نفر</span>
                </div>
            </div>
        </div>
        <p class="text-muted mt-2 text-12">
            <span class="material-icons icon-xs">info</span>
            رتبه فردی و مقدار شانس واقعی نمایش داده نمی‌شود.
        </p>
    </div>
</div>
<?php endif; ?>

<!-- تاریخچه اعداد روزانه -->
<?php if (!empty($dailyHistory)): ?>
<div class="card mt-4">
    <div class="card-header">
        <h5><span class="material-icons">history</span> تاریخچه اعداد</h5>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr><th>تاریخ</th><th>اعداد روز</th><th>عدد منتخب</th><th>Seed Hash</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($dailyHistory as $d): ?>
                    <tr>
                        <td><?= e(to_jalali($d->date)) ?></td>
                        <td><?= e($d->number1 ?? $d->number_1 ?? '-') ?> - <?= e($d->number2 ?? $d->number_2 ?? '-') ?> - <?= e($d->number3 ?? $d->number_3 ?? '-') ?></td>
                        <td>
                            <?php if ($d->selected_number !== null): ?>
                            <span class="badge badge-primary"><?= e($d->selected_number) ?></span>
                            <?php else: ?>
                            <span class="text-muted">منتظر...</span>
                            <?php endif; ?>
                        </td>
                        <td dir="ltr" class="text-11 text-ellipsis">
                            <?= e($d->seed_hash ?? '-') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?php else: ?>
<!-- بدون دوره فعال -->
<div class="card">
    <div class="card-body text-center p-5">
        <span class="material-icons icon-xl text-muted">casino</span>
        <h5 class="mt-3">در حال حاضر قرعه‌کشی فعالی وجود ندارد</h5>
        <p class="text-muted">منتظر اعلام دوره جدید باشید!</p>
    </div>
</div>
<?php endif; ?>

<!-- تاریخچه برندگان -->
<?php if (!empty($completedRounds)): ?>
<div class="card mt-4">
    <div class="card-header">
        <h5><span class="material-icons">emoji_events</span> برندگان قبلی</h5>
    </div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr><th>عنوان</th><th>جایزه</th><th>برنده</th><th>تاریخ</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($completedRounds as $cr): ?>
                    <tr>
                        <td><?= e($cr->title) ?></td>
                        <td><?= fa_number(number_format((float)$cr->prize_amount)) ?> <?= ($cr->currency ?? 'irt') === 'usdt' ? 'تتر' : 'تومان' ?></td>
                        <td><?= e($cr->winner_name ?? 'نامشخص') ?></td>
                        <td><?= e(to_jalali($cr->end_date ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- شفافیت سیستم -->
<div class="card mt-4">
    <div class="card-header">
        <h5><span class="material-icons">verified_user</span> شفافیت سیستم قرعه‌کشی</h5>
    </div>
    <div class="card-body">
        <div class="bg-light p-3 rounded text-13 text-muted line-height-22">
            <?= nl2br(e($transparencyText)) ?>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userlottery.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userlotteryindex.js') . '" data-join-url="' . e(url('/lottery/join')) . '" data-vote-url="' . e(url('/lottery/vote')) . '"></script>';

// 🛡️ FIX-POP (تصمیم ۳-A مالک): میزبان پاپ‌آپ بوست شانس قرعه‌کشی — معماری «برگه/تمبر»:
// پاداش فقط با postback امضاشدهٔ S2S شبکه ثبت می‌شود (هیچ مسیر کلاینتِ پاداش‌دهی وجود ندارد)؛
// بوست فعال → پاداش تطابق روزانه در UpdateLotteryChanceScoresJob با ضریب ویدیوییِ پنل ادمین بیشتر می‌شود.
// FIX-R2 (بازبین R2/Pkg6): نام توکن/تابع مودال نباید با جریان جعلیِ حذف‌شدهٔ S17-F01 هم‌نام شود —
// توکن 'boost' و تابع startLotteryBoostVideo نام‌های جدیدِ جریان واقعی‌اند.
$rvPrefix = 'lottery'; $rvArea = 'lottery'; $rvModalToken = 'boost';
$rvStartFn = 'startLotteryBoostVideo'; $rvHideFn = 'hideLotteryBoostPopupLocal';
$rvAccent = '#f59e0b'; $rvAccentRgb = '245,158,11';
$rvHeading = '🎟️ افزایش شانس قرعه‌کشی با ویدیو'; $rvBadge = 'کاملاً اختیاری و هدیه';
$rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">با تماشای یک ویدیوی تبلیغاتی کوتاه، در محاسبهٔ شانس قرعه‌کشیِ فعال، ضریب شانس ویژه‌ای فعال می‌کنید؛ همزمان امتیاز XP هم به حساب شما اضافه می‌شود.</p>';
$rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...';
$rvDoneBody = 'تأییدیهٔ شبکه رسید. شانس ویژهٔ شما تا اجرای بعدی محاسبهٔ شانس فعال است و امتیاز XP ثبت شد.';
$rvCloseLabel = 'بستن';
$rvCloseJs = "alert('شانس ویژهٔ قرعه‌کشی شما فعال شد و امتیاز XP ثبت گردید.');";
include view_path('partials.reward-video-popup');

include view_path('layouts.user');
?>