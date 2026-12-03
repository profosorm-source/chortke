<?php
$title = 'احراز هویت';
$hideSidebar = true;
$kyc = $kyc ?? null;
$canSubmit = $canSubmit ?? ['can' => true, 'reason' => ''];
$appName = $appName ?? setting('site_name', 'چرتکه');
$todayJalali = $todayJalali ?? to_jalali(date('Y-m-d'));

// 🔒 FIX-KYC-ENUM (مصوب مالک: Enum مشترک KYC ادمین + کاربر): متن برچسب‌ها از
// منبع واحد KycStatus می‌آید (قبلاً «منقضی شده» این‌جا و «منقضی» در جای دیگر —
// دریفت نمایش). آیکن/کلاس‌های acc-* جزئیات ارائهٔ همین ویو می‌مانند.
$statusConfig = [
    'pending'      => ['label' => \App\Enums\KycStatus::Pending->label(),     'icon' => 'schedule', 'badge' => 'acc-badge--warning', 'stat' => 'acc-stat--gold'],
    'under_review' => ['label' => \App\Enums\KycStatus::UnderReview->label(), 'icon' => 'manage_search', 'badge' => 'acc-badge--info', 'stat' => 'acc-stat--blue'],
    'verified'     => ['label' => \App\Enums\KycStatus::Verified->label(),    'icon' => 'verified', 'badge' => 'acc-badge--success', 'stat' => 'acc-stat--green'],
    'rejected'     => ['label' => \App\Enums\KycStatus::Rejected->label(),    'icon' => 'cancel', 'badge' => 'acc-badge--danger', 'stat' => 'acc-stat--red'],
    'expired'      => ['label' => \App\Enums\KycStatus::Expired->label(),     'icon' => 'event_busy', 'badge' => 'acc-badge--danger', 'stat' => 'acc-stat--red'],
];
$cfg = $kyc ? ($statusConfig[$kyc->status] ?? $statusConfig['pending']) : ['label' => 'احراز نشده', 'icon' => 'assignment_ind', 'badge' => 'acc-badge--warning', 'stat' => 'acc-stat--gold'];

// FIX-X165/X166: کارت وضعیت وعدهٔ SLA — محاسبهٔ زنده از مُهرِ لحظهٔ ثبت
// (وعده در لحظهٔ ثبت مُهر شده و تغییر بعدیِ تنظیم ادمین آن را عوض نمی‌کند)
$slaMinutes      = ($kyc && !empty($kyc->sla_promised_minutes)) ? (int)$kyc->sla_promised_minutes : 0;
$slaPromisedTs   = ($kyc && $slaMinutes > 0 && !empty($kyc->sla_promised_at)) ? (int)strtotime($kyc->sla_promised_at) : 0;
$slaDeadlineTs   = $slaPromisedTs > 0 ? $slaPromisedTs + $slaMinutes * 60 : 0;
$slaRemainingMin = $slaDeadlineTs > 0 ? (int)ceil(($slaDeadlineTs - time()) / 60) : 0;
$slaBreached     = ($slaDeadlineTs > 0 && $slaRemainingMin < 0);
$slaResponseMin  = ($slaPromisedTs > 0 && !empty($kyc->reviewed_at)) ? (int)ceil((strtotime($kyc->reviewed_at) - $slaPromisedTs) / 60) : 0;
$slaIsPending    = in_array($kyc->status ?? '', ['pending', 'under_review'], true);

ob_start();
?>

<div class="acc-wrap">
    <section class="acc-hero">
        <div class="acc-hero__main">
            <div class="acc-hero__icon"><i class="material-icons">verified_user</i></div>
            <div>
                <div class="acc-hero__eyebrow">KYC Spoke</div>
                <h1 class="acc-hero__title">احراز هویت</h1>
                <p class="acc-hero__sub">تأیید هویت برای دسترسی کامل به امکانات مالی، برداشت وجه و امنیت بیشتر حساب.</p>
            </div>
        </div>
        <div class="acc-hero__side">
            <a href="<?= url('/profile') ?>" class="acc-btn acc-btn-panel"><i class="material-icons">arrow_forward</i> بازگشت به مرکز حساب</a>
            <?php if ((!$kyc || ($kyc->status ?? '') === 'rejected') && !empty($canSubmit['can'])): ?>
                <a href="<?= url('/kyc/upload') ?>" class="acc-btn acc-btn-primary"><i class="material-icons"><?= $kyc ? 'refresh' : 'upload' ?></i> <?= $kyc ? 'ارسال مجدد مدارک' : 'شروع احراز هویت' ?></a>
            <?php endif; ?>
        </div>
    </section>

    <div class="acc-hub-layout">
        <?php $activeSpoke = 'kyc'; include view_path('user.account._account-nav'); ?>
        <div class="acc-hub-extras">
            <!-- 🛡️ OPT-IN REWARD VIDEO BANNER (تسریع در تایید مدارک هویتی) -->
            

            <!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S KYC -->
            
            <?php /* 25-b: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
            /* 🛡️ FIX-T30-40-R4 (هم‌الگوی گزینهٔ A کارفرما برای T30-40 — دور T30R4):
               پیام‌های پاپ‌آپ دیگر «پروندهٔ شما ثبت شد و ... قرار گرفت» نمی‌گویند — در
               لحظهٔ موفقیت، پرونده‌ای هنوز ارسال نشده و وعدهٔ واقعی: «مدارکی که تا پنجرهٔ
               اعتبار بوست ارسال کنید، در اولویت بررسی (boost_queue_order ادمین) قرار
               می‌گیرد و وعدهٔ SLA هنگام ارسال مُهر می‌خورد (FIX-X165)». ادعای «تضمین» هم
               حذف شد — SLA ممکن است بشکند و خودِ صفحهٔ وضعیتِ «وعدهٔ سپری شد» را نشان می‌دهد.
               پنجره از boost_ttl() (منبع واحد helpers) می‌آید نه عدد هاردکد ویو؛ متغیر مردهٔ
               کپی‌بردارِ config+setting (بدون هیچ مصرف‌کننده) حذف شد — هم‌الگوی REV1 دور
               R3؛ منبع زندهٔ عدد SLA همان $kycBoostSlaMin است (FIX-X122). */
            $kycBoostWindowHours = (int) round(boost_ttl('kyc') / 3600);
            // FIX-X122: عدد وعده از kyc_express_minutes می‌آید (هم‌راستایی قول با تنظیم ادمین)
            $kycBoostSlaMin = max(1, (int) setting('kyc_express_minutes', 15));
            $rvPrefix = 'kyc'; $rvArea = 'kyc'; $rvModalToken = 'kyc'; $rvStartFn = 'startKycRewardedVideo'; $rvHideFn = 'hideKycBoostPopupLocal';
            $rvAccent = '#3b82f6'; $rvAccentRgb = '37,99,235'; $rvHeading = '⚡ بررسی و تأیید فوری مدارک هویتی (Express KYC)'; $rvBadge = 'کاملاً اختیاری و هدیه';
            // 🛡️ FIX-M10-M8 (گزارش جامع M10): express یعنی مُهرِ رسمیِ SLA + اولویتِ نمایش
            // در مانیتورینگِ ادمین؛ «اولویت پردازش هوش مصنوعی» وعدهٔ قبلی گمراه‌کننده بود.
            $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، مدارک هویتی که ارسال می‌کنید در اولویت بررسی تیم احراز هویت قرار بگیرد و وعدهٔ بررسی فوری (حدود ' . (e(fa_digits((string) $kycBoostSlaMin))) . ' دقیقه) هنگام ارسال برای پروندهٔ شما ثبت شود؟ پاداش تا ' . (e(fa_digits((string) $kycBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
            $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: مدارک هویتی که تا ' . (e(fa_digits((string) $kycBoostWindowHours))) . ' ساعت آینده ارسال کنید، در اولویت بررسی قرار می‌گیرد و وعدهٔ بررسی فوری (حدود ' . (e(fa_digits((string) $kycBoostSlaMin))) . ' دقیقه) هنگام ارسال در پروندهٔ شما ثبت می‌شود.'; $rvCloseLabel = 'متوجه شدم';
            $rvCloseJs = 'alert(\'پاداش شما ثبت شد: مدارک هویتی که تا ' . fa_digits((string) $kycBoostWindowHours) . ' ساعت آینده ارسال کنید، با اولویت بررسی و وعدهٔ بررسی فوری ثبت می‌شود.\');';
            include view_path('partials.reward-video-popup');
            ?>
        <main class="acc-hub-main">
            <?php
            /* 🛡️ FIX-T30-40-R4 (نشان «اولویت فعال» — هم‌الگوی فرم تیکت دور R3):
               پاپ‌آپ ویدیو در لحظهٔ موفقیت وعدهٔ «اولویت بررسی + مُهر SLA هنگام ارسال»
               می‌دهد ولی پرونده‌ای هنوز ارسال نشده؛ این نشان وعده را در صفحهٔ مقصدِ CTA
               («شروع احراز هویت» → فرم ارسال) زنده نگه می‌دارد. فقط وقتی بوست واقعاً
               فعال است رندر می‌شود — همان شرط مصرف در KYCCommandService (FIX-X117).
               مهلت از مرز داده: boost_active/boost_remaining؛ متن زمان از منبع واحد
               boost_validity_text() (R4). عدد SLA همان $kycBoostSlaMin زنده است (FIX-X122). */
            $kycBoostUid = (int) (user_id() ?? 0);
            $kycBoostRemainingSec = ($kycBoostUid > 0 && boost_active('kyc', $kycBoostUid)) ? boost_remaining('kyc', $kycBoostUid) : 0;
            ?>
            <?php if ($kycBoostRemainingSec > 0): ?>
                <div class="acc-alert acc-alert-success"><i class="material-icons">bolt</i><div><strong>اولویت بررسی و وعدهٔ SLA (پاداش ویدیو) فعال است.</strong> مدارکی که تا پایان اعتبار پاداش ارسال کنید، در اولویت بررسی قرار می‌گیرد و وعدهٔ بررسی فوری (حدود <?= e(fa_digits((string) $kycBoostSlaMin)) ?> دقیقه) هنگام ارسال در پروندهٔ شما ثبت می‌شود — اعتبار پاداش: <?= e(boost_validity_text($kycBoostRemainingSec)) ?>.</div></div>
            <?php endif; ?>
            <section class="acc-stats">
                <div class="acc-stat <?= e($cfg['stat']) ?>"><div class="acc-stat__icon"><i class="material-icons"><?= e($cfg['icon']) ?></i></div><div><span class="acc-stat__lbl">وضعیت KYC</span><span class="acc-stat__val"><?= e($cfg['label']) ?></span><span class="acc-stat__unit">احراز هویت کاربر</span></div></div>
                <div class="acc-stat acc-stat--blue"><div class="acc-stat__icon"><i class="material-icons">edit_note</i></div><div><span class="acc-stat__lbl">مدارک لازم</span><span class="acc-stat__val">کد ملی + سلفی</span><span class="acc-stat__unit">مدارک خوانا و واضح</span></div></div>
                <div class="acc-stat <?= $slaIsPending && $slaMinutes > 0 ? ($slaBreached ? 'acc-stat--red' : 'acc-stat--blue') : 'acc-stat--gold' ?>"><div class="acc-stat__icon"><i class="material-icons"><?= $slaIsPending && $slaMinutes > 0 ? 'timer' : 'schedule' ?></i></div><div><span class="acc-stat__lbl"><?= $slaIsPending && $slaMinutes > 0 ? 'وعدهٔ بررسی فوری' : 'زمان بررسی' ?></span><span class="acc-stat__val"><?= $slaIsPending && $slaMinutes > 0 ? e(fa_digits((string) $slaMinutes)) . ' دقیقه‌ای' : 'حداکثر ۴۸ ساعت' ?></span><span class="acc-stat__unit"><?= $slaIsPending && $slaMinutes > 0 ? ($slaBreached ? 'وعده سپری شد — در پیگیری' : e(fa_digits((string) max(0, $slaRemainingMin))) . ' دقیقه تا پایان وعده') : 'توسط تیم پشتیبانی' ?></span></div></div>
                <div class="acc-stat acc-stat--green"><div class="acc-stat__icon"><i class="material-icons">workspace_premium</i></div><div><span class="acc-stat__lbl">مزیت</span><span class="acc-stat__val">دسترسی کامل</span><span class="acc-stat__unit">برداشت و امکانات مالی</span></div></div>
            </section>

            <?php if (!$kyc): ?>
                <section class="acc-section">
                    <div class="acc-section__header"><div class="acc-section__title"><i class="material-icons">route</i> مراحل احراز هویت</div></div>
                    <div class="acc-section__body">
                        <div class="acc-spoke-grid uh-mb-0">
                            <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">badge</i></span><span class="acc-spoke-card__body"><strong>۱. اطلاعات هویتی</strong><small>کد ملی و تاریخ تولد</small></span></div>
                            <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">photo_camera</i></span><span class="acc-spoke-card__body"><strong>۲. سلفی مدارک</strong><small>کارت ملی و برگه دست‌نوشته</small></span></div>
                            <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">manage_search</i></span><span class="acc-spoke-card__body"><strong>۳. بررسی کارشناس</strong><small>کنترل صحت مدارک</small></span></div>
                            <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">verified</i></span><span class="acc-spoke-card__body"><strong>۴. تأیید نهایی</strong><small>فعال شدن دسترسی کامل</small></span></div>
                        </div>
                    </div>
                </section>

                <div class="acc-empty acc-section">
                    <i class="material-icons">assignment_ind</i>
                    <h3>احراز هویت نشده</h3>
                    <p>برای برداشت وجه و استفاده کامل از امکانات، هویت خود را تأیید کنید.</p>
                    <?php if (!empty($canSubmit['can'])): ?>
                        <a href="<?= url('/kyc/upload') ?>" class="acc-btn acc-btn-primary"><i class="material-icons">upload</i> شروع احراز هویت</a>
                    <?php else: ?>
                        <div class="acc-alert acc-alert-warning" style="display:inline-flex;margin:0;"><i class="material-icons">info</i><?= e($canSubmit['reason'] ?? '') ?></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <section class="acc-section">
                    <div class="acc-section__header"><div class="acc-section__title"><i class="material-icons"><?= e($cfg['icon']) ?></i> وضعیت احراز هویت</div><span class="acc-badge <?= e($cfg['badge']) ?>"><?= e($cfg['label']) ?></span></div>
                    <div class="acc-section__body">
                        <div class="acc-info-grid">
                            <?php
                            $rawNat = (string)($kyc->national_code ?? $kyc->national_id ?? '');
                            if (strlen($rawNat) > 12) {
                                $displayNat = substr($rawNat, 0, 4) . '****' . substr($rawNat, -4);
                            } elseif ($rawNat !== '') {
                                $displayNat = substr_replace($rawNat, '****', 3, 4);
                            } else {
                                $displayNat = 'ثبت نشده';
                            }
                            ?>
                            <div class="acc-info-row">کد ملی<strong class="acc-num" style="word-break: break-all; overflow-wrap: anywhere; max-width: 170px; text-overflow: ellipsis; overflow: hidden; white-space: nowrap; direction: ltr; display: inline-block; vertical-align: middle;" title="<?= e($displayNat) ?>"><?= e($displayNat) ?></strong></div>
                            <div class="acc-info-row">تاریخ ثبت<strong><?= to_jalali($kyc->submitted_at ?? '') ?></strong></div>
                            <div class="acc-info-row">تاریخ بررسی<strong><?= !empty($kyc->reviewed_at) ? to_jalali($kyc->reviewed_at) : 'در انتظار' ?></strong></div>
                            <div class="acc-info-row">اعتبار تا<strong><?= !empty($kyc->expires_at) ? to_jalali($kyc->expires_at) : '—' ?></strong></div>
                        </div>

                        <?php if (($kyc->status ?? '') === 'rejected'): ?>
                            <?php // FIX-X166: نتیجهٔ پاسخ در برابر وعده — صادقانه حتی اگر شکست خورده باشد ?>
                            <div class="acc-alert acc-alert-danger uh-mt-16"><i class="material-icons">report_problem</i><div><strong>دلیل رد درخواست:</strong><br><?= nl2br(e($kyc->rejection_reason ?? 'دلیلی ثبت نشده است')) ?></div></div>
                            <?php if ($slaResponseMin > 0): ?><div class="acc-alert <?= $slaResponseMin <= $slaMinutes ? 'acc-alert-success' : 'acc-alert-warning' ?> uh-mt-16"><i class="material-icons">timer</i><div>پاسخ در <?= e(fa_digits((string) max(0, $slaResponseMin))) ?> دقیقه ثبت شد (وعدهٔ <?= e(fa_digits((string) $slaMinutes)) ?> دقیقه‌ای بررسی فوری <?= $slaResponseMin <= $slaMinutes ? '✓' : '✗' ?>)</div></div><?php endif; ?>
                            <?php if (!empty($canSubmit['can'])): ?><a href="<?= url('/kyc/upload') ?>" class="acc-btn acc-btn-primary"><i class="material-icons">refresh</i> ارسال مجدد مدارک</a><?php endif; ?>
                        <?php elseif (($kyc->status ?? '') === 'verified'): ?>
                            <div class="acc-alert acc-alert-success uh-mt-16"><i class="material-icons">shield</i><div>حساب شما تأیید شده و دسترسی کامل مالی فعال است.</div></div>
                            <?php if ($slaResponseMin > 0): ?><div class="acc-alert <?= $slaResponseMin <= $slaMinutes ? 'acc-alert-success' : 'acc-alert-warning' ?> uh-mt-16"><i class="material-icons">timer</i><div>پاسخ در <?= e(fa_digits((string) max(0, $slaResponseMin))) ?> دقیقه ثبت شد (وعدهٔ <?= e(fa_digits((string) $slaMinutes)) ?> دقیقه‌ای بررسی فوری <?= $slaResponseMin <= $slaMinutes ? '✓ در وعده' : '✗ خارج از وعده' ?>)</div></div><?php endif; ?>
                        <?php else: ?>
                            <?php // FIX-X165/X166: پیام زندهٔ صف — با وعده یا بررسی معمول، همیشه صادقانه ?>
                            <?php if ($slaMinutes > 0 && $slaPromisedTs > 0): ?>
                                <?php if ($slaBreached): ?>
                                <div class="acc-alert acc-alert-warning uh-mt-16"><i class="material-icons">timer_off</i><div>وعدهٔ <?= e(fa_digits((string) $slaMinutes)) ?> دقیقه‌ایِ بررسی فوری سپری شده است؛ درخواست شما در اولویت پیگیری تیم پشتیبانی است.</div></div>
                                <?php else: ?>
                                <div class="acc-alert acc-alert-info uh-mt-16"><i class="material-icons">timer</i><div>درخواست شما در صف <strong>بررسی فوری</strong> است — ⏳ <strong><?= e(fa_digits((string) max(0, $slaRemainingMin))) ?> دقیقه</strong> تا پایان وعدهٔ <?= e(fa_digits((string) $slaMinutes)) ?> دقیقه‌ای پاسخ.</div></div>
                                <?php endif; ?>
                            <?php else: ?>
                            <div class="acc-alert acc-alert-info uh-mt-16"><i class="material-icons">manage_search</i><div>درخواست شما ثبت شده و در صف بررسی قرار دارد (بررسی معمول: حداکثر ۴۸ ساعت).</div></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

            <section class="acc-section uh-mt-16">
                <div class="acc-section__header"><div class="acc-section__title"><i class="material-icons">help_outline</i> راهنمای ارسال مدارک</div></div>
                <div class="acc-section__body">
                    <div class="acc-spoke-grid uh-mb-0">
                        <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">credit_card</i></span><span class="acc-spoke-card__body"><strong>کارت ملی</strong><small>واضح، خوانا و بدون پوشیدگی</small></span></div>
                        <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">edit_note</i></span><span class="acc-spoke-card__body"><strong>برگه دست‌نوشته</strong><small><?= e($appName) ?> - <?= e($todayJalali) ?></small></span></div>
                        <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">face</i></span><span class="acc-spoke-card__body"><strong>سلفی</strong><small>صورت، کارت و برگه در یک تصویر</small></span></div>
                        <div class="acc-spoke-card"><span class="acc-spoke-card__icon"><i class="material-icons">light_mode</i></span><span class="acc-spoke-card__body"><strong>نور مناسب</strong><small>بدون فیلتر، سایه یا تاری</small></span></div>
                    </div>
                </div>
            </section>
        </main>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/useraccount.css') . '"><link rel="stylesheet" href="' . asset('assets/css/views/userkycutils.css') . '">';
include view_path('layouts.user');
?>
