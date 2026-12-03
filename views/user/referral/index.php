<?php
$title = 'زیرمجموعه‌گیری و کمیسیون (هاب تک‌صفحه‌ای)';
$hideSidebar = true;

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای: همه بخش‌های ماژول رفرال (نمای کلی، میلستون‌ها،
// تحلیل) به‌صورت پنل‌های همین صفحه تعریف می‌شوند؛ روترهای قدیمی صرفاً alias هستند.
$allowedSections = ['overview', 'milestones', 'analytics'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'overview';

$achieved  = is_array($achieved ?? null) ? $achieved : [];
$available = is_array($available ?? null) ? $available : [];
$analytics = is_array($analytics ?? null) ? $analytics : [];

// FIX-X339 راند ۸۴: صداقت تبلیغی — هاب قبلاً نرخ‌های به‌ازای منبع (task/vip/story/investment)
// را نمایش می‌داد در حالی که تنها رفتار زندهٔ سیستم (ReferralService::processCommission) نرخِ واحد
// settings «referral_commission_percent» را برای همهٔ منابع می‌خواند؛ کلیدهای به‌ازای منبع فقط در
// processModularCommission مصرف می‌شوند که هیچ فراخوانِ زنده‌ای ندارد (کد مرده). اعداد زیر
// «فقط زنده»اند و در زمان رندر از settings خوانده می‌شوند: نرخ واحد کمیسیون + بونوس ثبت‌نام.
$liveCommissionRate  = str_value(setting('referral_commission_percent', 5));
$liveSignupBonusIrt  = str_value(setting('referral_signup_bonus', '0'));
$liveSignupBonusUsdt = str_value(setting('referral_signup_bonus_usdt', '0'));
$liveSignupBonusIrtOn  = is_numeric($liveSignupBonusIrt) && bccomp($liveSignupBonusIrt, '0', 2) > 0;
$liveSignupBonusUsdtOn = is_numeric($liveSignupBonusUsdt) && bccomp($liveSignupBonusUsdt, '0', 2) > 0;
ob_start();
?>

<div class="fin-wrap ref-wrap">

  <!-- FIX-R14 (آیتم ۱ دور ۱۴): نمایش پیام‌های فلش (تولید کد دعوت و…) —
       view() پیام‌ها را از قبل extract کرده ($flashSuccess/$flashError).
       STY-14C: استایل inline به کلاس‌های معنایی .referral-flash در shared/layout.css
       منتقل شد (پایه روشن + override تیره)؛ aria-live برای a11y حفظ شد. -->
  <?php $flashSuccess = $flashSuccess ?? null; $flashError = $flashError ?? null; ?>
  <?php if (!empty($flashSuccess)): ?>
  <div class="referral-flash referral-flash--success" role="status" aria-live="polite">
    <span class="material-icons" aria-hidden="true">check_circle</span>
    <span><?= e($flashSuccess) ?></span>
  </div>
  <?php elseif (!empty($flashError)): ?>
  <div class="referral-flash referral-flash--error" role="alert" aria-live="polite">
    <span class="material-icons" aria-hidden="true">error_outline</span>
    <span><?= e($flashError) ?></span>
  </div>
  <?php endif; ?>

  <!-- Hero -->
  <section class="fin-hero">
    <div class="fin-hero__main">
      <div class="fin-hero__icon ref-hero-icon--green">
        <span class="material-icons">diversity_3</span>
      </div>
      <div>
        <div class="fin-hero__eyebrow ref-eyebrow--green">Referral Hub</div>
        <h1 class="fin-hero__title">داشبورد دعوت از دوستان و کمیسیون</h1>
        <!-- FIX-X339 راند ۸۴: ادعای تبلیغاتی ثابت «تا ۳۰٪» حذف شد؛ درصدِ زندهٔ settings جایگزین شد -->
        <p class="fin-hero__sub">با معرفی دوستان خود به صرافی چرتکه، <?= e($liveCommissionRate) ?>٪ از فعالیت‌های درآمدزای زیرمجموعه‌های مستقیم خود را به‌صورت مادام‌العمر کمیسیون بگیرید.</p>
      </div>
    </div>
    <div class="fin-hero__side">
      <a href="<?= url('/wallet') ?>" class="fin-btn fin-btn-panel"><i class="material-icons">account_balance_wallet</i> کیف پول من</a>
      <a href="<?= url('/dashboard') ?>" class="fin-btn fin-btn-ghost"><i class="material-icons">dashboard</i> پنل کاربری</a>
    </div>
  </section>

  <!-- Hub Layout -->
  <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only; in-page sidebar removed -->
    <main class="fin-hub-main">
      <!-- تب‌های ناوبری هاب رفرال (تک‌صفحه‌ای) -->
      <nav class="ref-hub-subnav" aria-label="بخش‌های هاب زیرمجموعه‌گیری">
        <button type="button" class="<?= $initialSection === 'overview' ? 'active' : '' ?> uh-ghost-btn-inline-flex ref-hub-tab" data-ref-section="overview">
          <span class="material-icons ref-hub-tab__icon ref-hub-tab__icon--green">diversity_3</span> نمای کلی و کمیسیون‌ها
        </button>
        <button type="button" class="<?= $initialSection === 'milestones' ? 'active' : '' ?> uh-ghost-btn-inline-flex ref-hub-tab" data-ref-section="milestones">
          <span class="material-icons ref-hub-tab__icon ref-hub-tab__icon--gold">emoji_events</span> مراحل و پاداش‌ها (<?= fa_number(number_format(count($achieved))) ?>)
        </button>
        <button type="button" class="<?= $initialSection === 'analytics' ? 'active' : '' ?> uh-ghost-btn-inline-flex ref-hub-tab" data-ref-section="analytics">
          <span class="material-icons ref-hub-tab__icon ref-hub-tab__icon--blue">analytics</span> تحلیل و نمودارها
        </button>
      </nav>
      <!-- STY-14C: استایل تب/پنل‌های هاب از بلوک inline <style> به userreferral.css منتقل شد -->

      <!-- ═══ پنل ۱: نمای کلی ═══ -->
      <div class="ref-hub-panel <?= $initialSection === 'overview' ? 'active' : '' ?>" data-ref-panel="overview">

      <!-- Invite Card -->
      <div class="ref-invite-card">
        <div class="ref-invite-card__body">
          <!-- R90/X109 — صداقت UI: پاپ‌آپ جعلی «پاداش کمیسیون در ازای تماشای ویدیو» حذف شد؛
               ادعای افزایش کمیسیون بدون هیچ اندپوینت سروری بود.
               به‌جای آن یادداشت ایستای صادقانه — بدون دکمه، بدون بازشدن خودکار.
               راند ۹۳ (X109 پیگیری): عبارت «به‌زودی» وعدهٔ نگه‌نداشتنی بود — صیغهٔ خنثی
               جایگزین شد؛ در صورت فعال‌سازیِ واقعی از همین بخش اطلاع‌رسانی می‌شود. -->
          <div class="ref-boost-note">
            <span class="material-icons ref-boost-note__icon">rocket_launch</span>
            <span>شتاب‌دهندهٔ کمیسیون فعال نیست؛ در صورت فعال‌سازی از همین بخش اطلاع‌رسانی می‌شود.</span>
          </div>

      <div class="ref-invite-card__info">
        <?php $hasRefCode = !empty($user->referral_code); ?>
        <?php if ($hasRefCode): ?>
        <div class="ref-invite-card__label">لینک دعوت اختصاصی شما</div>
        <div class="ref-invite-link-row">
          <input type="text" id="referralLink" class="ref-invite-link-input" value="<?= e($referralLink ?? '') ?>" readonly dir="ltr">
          <button class="ref-copy-btn" data-action="copy-referral-link">
            <span class="material-icons icon-sm">content_copy</span> کپی لینک
          </button>
        </div>
        <!-- STY-14C (کپی کد): دکمهٔ «کپی کد» با data-action (delegation) هم‌الگوی «کپی لینک» -->
        <div class="ref-invite-code ref-invite-code--row">
          <span class="ref-invite-code__txt">کد دعوت: <strong dir="ltr" id="referralCode"><?= e($user->referral_code) ?></strong></span>
          <button type="button" class="ref-copy-btn ref-copy-btn--sm" data-action="copy-referral-code" aria-label="کپی کد دعوت">
            <span class="material-icons icon-sm" aria-hidden="true">content_copy</span> کپی کد
          </button>
        </div>
        <?php else: ?>
        <!-- FIX-R14 (آیتم ۱ دور ۱۴ — دکمهٔ تولید کد برای کاربران legacy):
             کاربران قدیمی referral_code ندارند و قبلاً «کد دعوت: —» با لینکِ
             ?ref= خالی نمایش داده می‌شد. حالا فرم POST محافظت‌شده با CSRF
             (هم‌الگوی فرم گزارش تخلف پایین صفحه) به /referral/generate-code
             ارسال می‌شود؛ کنترلر روی مسیر فرم → flash موفقیت + redirect به
             همین هاب و کد در users.referral_code ذخیره می‌شود. -->
        <div class="ref-invite-card__label">هنوز کد دعوت اختصاصی نساخته‌اید</div>
        <form method="POST" action="<?= e(url('/referral/generate-code')) ?>" class="ref-generate-form">
          <?= csrf_field() ?>
          <button type="submit" class="ref-copy-btn">
            <span class="material-icons icon-sm" aria-hidden="true">auto_awesome</span> ساخت کد دعوت اختصاصی
          </button>
        </form>
        <div class="ref-invite-code">
          کد دعوت: <strong dir="ltr">—</strong>
        </div>
        <?php endif; ?>
      </div>

      <!-- Share Buttons + QR (STY-14C) -->
      <div class="ref-share-side">
      <div class="ref-share-btns">
        <a href="https://t.me/share/url?url=<?= urlencode($referralLink ?? '') ?>&amp;text=<?= urlencode('با این لینک ثبت‌نام کن و کسب درآمد کن!') ?>" rel="noopener noreferrer" target="_blank" class="ref-share-btn ref-share-btn--telegram">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm5.562 8.248l-2.04 9.61c-.15.672-.543.836-1.1.52l-3.04-2.24-1.467 1.41c-.162.163-.298.298-.61.298l.218-3.087 5.622-5.08c.245-.217-.053-.338-.38-.12L7.36 14.12l-3.02-.943c-.657-.205-.67-.657.137-.973l11.8-4.55c.547-.2 1.025.12.845.595z"/></svg>
          تلگرام
        </a>
        <a href="whatsapp://send?text=<?= urlencode('با این لینک ثبت‌نام کن: ' . ($referralLink ?? '')) ?>" class="ref-share-btn ref-share-btn--whatsapp">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>
          واتساپ
        </a>
      </div>
      <?php if ($hasRefCode): ?>
      <!-- STY-14C (QR): وندور موجود assets/vendor/qrcodejs — lazy-load فقط وقتی
           بخش اشتراک دیده می‌شود (IntersectionObserver در userreferralindex.js) -->
      <div class="ref-qr-box" id="referralQrBox" data-qr-link="<?= e($referralLink ?? '') ?>" role="img" aria-label="کد QR لینک دعوت شما">
        <span class="ref-qr-box__caption">اسکن برای ثبت‌نام با کد معرف شما</span>
      </div>
      <?php endif; ?>
      </div><!-- /ref-share-side -->
    </div>
  </div>

  <!-- Stats -->
  <div class="ref-stats">
    <div class="ref-stat ref-stat--green">
      <div class="ref-stat__icon"><span class="material-icons">group</span></div>
      <div class="ref-stat__body">
        <span class="ref-stat__val"><?= fa_number(number_format($referredCount)) ?></span>
        <span class="ref-stat__lbl">زیرمجموعه فعال</span>
      </div>
    </div>
    <div class="ref-stat ref-stat--gold">
      <div class="ref-stat__icon"><span class="material-icons">payments</span></div>
      <div class="ref-stat__body">
        <span class="ref-stat__val"><?= fa_number(number_format($stats->total_earned_irt ?? 0)) ?></span>
        <span class="ref-stat__lbl">کل درآمد (تومان)</span>
      </div>
    </div>
    <div class="ref-stat ref-stat--blue">
      <div class="ref-stat__icon"><span class="material-icons">currency_bitcoin</span></div>
      <div class="ref-stat__body">
        <span class="ref-stat__val" dir="ltr"><?= fa_number(number_format($stats->total_earned_usdt ?? 0, 2)) ?></span>
        <span class="ref-stat__lbl">کل درآمد (USDT)</span>
      </div>
    </div>
    <div class="ref-stat ref-stat--orange">
      <div class="ref-stat__icon"><span class="material-icons">schedule</span></div>
      <div class="ref-stat__body">
        <span class="ref-stat__val"><?= fa_number(number_format($stats->pending_irt ?? 0)) ?></span>
        <span class="ref-stat__lbl">در انتظار پرداخت (تومان)</span>
      </div>
    </div>
    <?php if (($stats->pending_usdt ?? 0) > 0): ?>
    <div class="ref-stat ref-stat--purple">
      <div class="ref-stat__icon"><span class="material-icons">pending</span></div>
      <div class="ref-stat__body">
        <span class="ref-stat__val" dir="ltr"><?= fa_number(number_format($stats->pending_usdt ?? 0, 2)) ?></span>
        <span class="ref-stat__lbl">در انتظار (USDT)</span>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- X366 — صدرنشین ماه قبل (پنجرهٔ واقعی ماه گذشته؛ از getTopMonthlyReferrer) -->
  <div class="ref-section ref-section--mt">
    <div class="ref-section__header">
      <span class="material-icons">emoji_events</span>
      <h2>صدرنشین ماه قبل</h2>
    </div>
    <?php $prevMonthLabel = to_jalali(strtotime('first day of last month'), 'Y/m'); ?>
    <?php
    // FIX-CY3-A3 (یافتهٔ ۳ بچ CY3): نمایش per-currency — جمع کمیسیون هر صدرنشین
    // با برچسب ارز خودش (کوپن مخلوط قبلی عدد بی‌معنا نشان می‌داد).
    $leaders = !empty($prevMonthlyLeaders) && is_array($prevMonthlyLeaders)
        ? $prevMonthlyLeaders
        : (!empty($prevTopReferrer) ? [$prevTopReferrer] : []);
    ?>
    <?php if (!empty($leaders)): ?>
    <div class="ref-rates">
      <?php foreach ($leaders as $leaderRow):
        $leaderCur = strtolower(str_value($leaderRow->currency ?? 'irt')) === 'usdt' ? 'usdt' : 'irt';
        $leaderLabel = function_exists('currency_label') ? currency_label($leaderCur) : ($leaderCur === 'usdt' ? 'تتر' : 'تومان');
      ?>
      <div class="ref-rate-card">
        <div class="ref-rate-card__icon">
          <span class="material-icons">military_tech</span>
        </div>
        <div class="ref-rate-card__pct">🥇 <?= e($leaderRow->username ?? '—') ?></div>
        <div class="ref-rate-card__lbl">کمیسیون <?= e($leaderLabel) ?> ماه قبل (<?= fa_number($prevMonthLabel) ?>): <strong><?= fa_number(number_format((float)($leaderRow->total ?? 0))) ?></strong> <?= e($leaderLabel) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="ref-rate-note ref-rate-note--flush">
      <span class="material-icons">info_outline</span>
      هنوز صدرنشینی برای ماه قبل (<?= fa_number($prevMonthLabel) ?>) ثبت نشده است.
    </div>
    <?php endif; ?>
  </div>

  <!-- X372 (راند ۹۳): گزارش تخلف معرف/کاربر — سیم‌کشی جدول یتیم fraud_reports -->
  <div class="ref-section ref-section--mt">
    <div class="ref-section__header">
      <span class="material-icons ref-ic-red">report</span>
      <h2>گزارش تخلف</h2>
    </div>
    <p class="ref-rate-note ref-rate-note--flush-mb">
      <span class="material-icons">campaign</span>
      معرف یا کاربری که قول دروغ داده یا لینک هرزنامه فرستاده است را گزارش دهید.
    </p>
    <form method="POST" action="<?= e(url('/referral/report-fraud')) ?>">
      <?= csrf_field() ?>
      <div class="ref-fraud-row">
        <div class="ref-fraud-col--id">
          <label for="fraud-reported-user-id" class="ref-fraud-label">شناسهٔ کاربر گزارش‌شده</label>
          <input type="number" id="fraud-reported-user-id" name="reported_user_id" min="1" required
                 value="<?= !empty($user->referred_by) ? e((string)(int)$user->referred_by) : '' ?>"
                 placeholder="مثلاً ۱۲۳"
                 class="ref-fraud-input">
        </div>
        <div class="ref-fraud-col--reason">
          <label for="fraud-reason" class="ref-fraud-label">دلیل گزارش</label>
          <select id="fraud-reason" name="reason" required class="ref-fraud-input">
            <?php foreach (\App\Models\FraudReport::REASONS as $reasonKey => $reasonLabel): ?>
            <option value="<?= e($reasonKey) ?>"><?= e($reasonLabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <label for="fraud-evidence" class="ref-fraud-label">توضیح یا شواهد (اختیاری، حداکثر ۱۰۰۰ کاراکتر)</label>
      <textarea id="fraud-evidence" name="evidence" rows="2" maxlength="1000" placeholder="جزئیات تخلف را کوتاه توضیح دهید..."
                class="ref-fraud-input ref-fraud-input--area"></textarea>
      <div class="ref-fraud-actions">
        <button type="submit" class="ref-copy-btn ref-fraud-submit">
          <span class="material-icons icon-sm">flag</span> ثبت گزارش
        </button>
      </div>
    </form>
  </div>

  <!-- Commission Rates -->
  <div class="ref-section">
    <div class="ref-section__header">
      <span class="material-icons">percent</span>
      <h2>درصد کمیسیون شما</h2>
    </div>
    <div class="ref-rates">
      <!-- FIX-X339 راند ۸۴: کارت‌های نرخ به‌ازای منبع (task ۱۰٪ / vip ۸٪ / story ۵٪ / investment ۵٪)
           حذف شدند چون هیچ مسیر پولی زنده‌ای آن‌ها را مصرف نمی‌کند. تنها رفتار زنده: نرخ واحد
           referral_commission_percent برای همهٔ منابع + بونوس ثبت‌نام (زنده). اعداد از settings. -->
      <div class="ref-rate-card">
        <div class="ref-rate-card__icon">
          <span class="material-icons">percent</span>
        </div>
        <div class="ref-rate-card__pct"><?= e($liveCommissionRate) ?>%</div>
        <div class="ref-rate-card__lbl">نرخ کمیسیون فعلی: برای همهٔ منابع یکسان</div>
      </div>
      <?php if ($liveSignupBonusIrtOn): ?>
      <div class="ref-rate-card">
        <div class="ref-rate-card__icon">
          <span class="material-icons">card_giftcard</span>
        </div>
        <div class="ref-rate-card__pct" dir="ltr"><?= e($liveSignupBonusIrt) ?></div>
        <div class="ref-rate-card__lbl">بونوس ثبت‌نام زیرمجموعه (تومان)</div>
      </div>
      <?php endif; ?>
      <?php if ($liveSignupBonusUsdtOn): ?>
      <div class="ref-rate-card">
        <div class="ref-rate-card__icon">
          <span class="material-icons">card_giftcard</span>
        </div>
        <div class="ref-rate-card__pct" dir="ltr"><?= e($liveSignupBonusUsdt) ?></div>
        <div class="ref-rate-card__lbl">بونوس ثبت‌نام زیرمجموعه (USDT)</div>
      </div>
      <?php endif; ?>
    </div>
    <div class="ref-rate-note">
      <span class="material-icons">info_outline</span>
      نرخ کمیسیون مستقیماً از تنظیمات جاری سیستم خوانده شده و با هر فعالیت درآمدزای زیرمجموعهٔ مستقیم شما به کیف پول شما واریز می‌شود.
    </div>
  </div>

  <!-- Referred Users -->
  <div class="ref-section" id="referred-users-section">
    <div class="ref-section__header">
      <span class="material-icons">group</span>
      <h2>زیرمجموعه‌های شما</h2>
      <span class="ref-section__count"><?= fa_number(number_format($referredCount)) ?> نفر</span>
    </div>

    <?php if (empty($referredUsers)): ?>
    <div class="ref-empty">
      <div class="ref-empty__icon"><span class="material-icons">person_add</span></div>
      <h3>هنوز زیرمجموعه‌ای ندارید</h3>
      <p>لینک دعوت خود را به اشتراک بگذارید تا کمیسیون دریافت کنید.</p>
    </div>
    <?php else: ?>
    <div class="ref-table-wrap">
      <table class="ref-table">
        <thead>
          <tr>
            <th>#</th>
            <th>نام</th>
            <th>تاریخ عضویت</th>
            <th>درآمد شما (تومان)</th>
            <th>درآمد شما (USDT)</th>
            <th>تعداد کمیسیون</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($referredUsers as $idx => $ru): ?>
          <tr>
            <td class="ref-td-num"><?= $idx + 1 ?></td>
            <td>
              <div class="ref-user-cell">
                <div class="ref-user-avatar"><?= initial_letter($ru->full_name ?? null) ?></div>
                <span><?= e($ru->full_name ?? '—') ?></span>
              </div>
            </td>
            <td class="ref-td-date"><?= to_jalali($ru->joined_at ?? '') ?></td>
            <td class="ref-td-earn ref-text-irt"><?= fa_number(number_format($ru->earned_irt ?? 0)) ?></td>
            <td class="ref-td-earn ref-text-usdt" dir="ltr"><?= fa_number(number_format($ru->earned_usdt ?? 0, 2)) ?></td>
            <td><span class="ref-count-chip"><?= fa_number(number_format($ru->commission_count ?? 0)) ?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($referredCount > 10): ?>
    <div class="ref-load-more">
      <button class="ref-load-btn" data-action="load-more-users">
        <span class="material-icons">expand_more</span> نمایش بیشتر
      </button>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- Recent Commissions -->
  <div class="ref-section" id="commissions-section">
    <div class="ref-section__header">
      <span class="material-icons">receipt_long</span>
      <h2>آخرین کمیسیون‌ها</h2>
      <span class="ref-section__count"><?= fa_number(number_format($stats->total_count ?? 0)) ?> تراکنش</span>
    </div>

    <?php if (empty($recentCommissions)): ?>
    <div class="ref-empty">
      <div class="ref-empty__icon"><span class="material-icons">hourglass_empty</span></div>
      <h3>هنوز کمیسیونی ثبت نشده</h3>
      <p>پس از اولین فعالیت زیرمجموعه، کمیسیون شما اینجا نمایش داده می‌شود.</p>
    </div>
    <?php else: ?>
    <div class="ref-table-wrap">
      <table class="ref-table">
        <thead>
          <tr>
            <th>#</th>
            <th>زیرمجموعه</th>
            <th>منبع</th>
            <th>مبلغ اصلی</th>
            <th>درصد</th>
            <th>کمیسیون</th>
            <th>ارز</th>
            <th>وضعیت</th>
            <th>تاریخ</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentCommissions as $idx => $c): ?>
          <tr>
            <td class="ref-td-num"><?= $idx + 1 ?></td>
            <td class="ref-td-name"><?= e($c->referred_name ?? '—') ?></td>
            <td><span class="ref-source-chip"><?= e($c->source_label ?? $c->source_type) ?></span></td>
            <?php
              $sourceAmount = (float)($c->source_amount ?? $c->amount ?? 0);
              $ctx = [];
              if (!empty($c->context)) {
                $decoded = json_decode((string)$c->context, true);
                if (is_array($decoded)) $ctx = $decoded;
              }
              $commissionPercent = $c->commission_percent ?? ($ctx['percentage'] ?? null);
            ?>
            <td dir="ltr" class="ref-td-amount">
              <?= $c->currency === 'usdt' ? fa_number(number_format($sourceAmount, 2)) : fa_number(number_format($sourceAmount)) ?>
            </td>
            <td class="ref-td-pct"><?= e($commissionPercent ?? '—') ?><?= $commissionPercent !== null ? '%' : '' ?></td>
            <td dir="ltr" class="ref-td-comm">
              <strong class="ref-text-earn">
                <?= $c->currency === 'usdt' ? fa_number(number_format((float)$c->commission_amount, 2)) : fa_number(number_format((float)$c->commission_amount)) ?>
              </strong>
            </td>
            <td>
              <span class="ref-currency-chip ref-currency-chip--<?= $c->currency ?>">
                <?= $c->currency === 'usdt' ? 'USDT' : 'تومان' ?>
              </span>
            </td>
            <td>
              <span class="ref-badge <?= $c->status_class ?>"><?= e($c->status_label) ?></span>
            </td>
            <td class="ref-td-date"><?= to_jalali($c->created_at ?? '') ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if (($stats->total_count ?? 0) > 10): ?>
    <div class="ref-load-more">
      <button class="ref-load-btn" data-action="load-more-commissions">
        <span class="material-icons">expand_more</span> نمایش بیشتر
      </button>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

      </div><!-- /ref-hub-panel overview -->

      <!-- ═══ پنل ۲: مراحل و پاداش‌ها (میلستون‌ها) ═══ -->
      <div class="ref-hub-panel <?= $initialSection === 'milestones' ? 'active' : '' ?>" data-ref-panel="milestones">
        <div class="ref-section">
          <div class="ref-section__header">
            <span class="material-icons">emoji_events</span>
            <h2>دستاوردهای کسب شده (<?= fa_number(number_format(count($achieved))) ?>)</h2>
          </div>
          <?php if (empty($achieved)): ?>
          <div class="ref-empty">
            <div class="ref-empty__icon"><span class="material-icons">emoji_events</span></div>
            <h3>هنوز دستاوردی کسب نکرده‌اید</h3>
            <p>با اولین معرف موفق، جایزه «اولین معرف موفق» به شما تعلق می‌گیرد.</p>
          </div>
          <?php else: ?>
          <div class="ref-table-wrap">
            <table class="ref-table">
              <thead>
                <tr>
                  <th>دستاورد</th>
                  <th>شرط کسب</th>
                  <th>جایزه</th>
                  <th>وضعیت پرداخت</th>
                  <th>تاریخ دستیابی</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($achieved as $m): ?>
                <tr>
                  <td class="ref-td-name"><strong><?= e((string)($m->title ?? '')) ?></strong></td>
                  <td class="ref-td-num"><?= fa_number(number_format((int)($m->threshold_value ?? 0))) ?> معرف</td>
                  <td class="ref-td-earn ref-text-irt"><?= fa_number(number_format((float)($m->reward_value ?? 0))) ?> <?= ($m->reward_currency ?? 'irt') === 'usdt' ? 'USDT' : 'تومان' ?></td>
                  <td>
                    <?php if (!empty($m->reward_paid)): ?>
                      <span class="ref-badge ref-badge--success">پرداخت شده</span>
                    <?php else: ?>
                      <span class="ref-badge ref-badge--pending">در انتظار اعطای خودکار</span>
                    <?php endif; ?>
                  </td>
                  <td class="ref-td-date"><?= !empty($m->achieved_at) ? to_jalali($m->achieved_at) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </div>

        <div class="ref-section">
          <div class="ref-section__header">
            <span class="material-icons">lock</span>
            <h2>دستاوردهای در دسترس</h2>
            <span class="ref-section__count"><?= fa_number(number_format(count($available))) ?> مرحله باقی‌مانده</span>
          </div>
          <?php if (empty($available)): ?>
          <div class="ref-empty">
            <div class="ref-empty__icon"><span class="material-icons">military_tech</span></div>
            <h3>شما همه دستاوردها را کسب کرده‌اید!</h3>
            <p>دستاوردهای جدید به‌مرور توسط مدیریت سیستم اضافه می‌شوند.</p>
          </div>
          <?php else: ?>
          <?php foreach ($available as $m): ?>
          <?php
            $threshold = (int)($m->threshold_value ?? 0);
            $current   = (int)($m->current_value ?? 0);
            $pct       = (float)($m->progress_percent ?? 0);
          ?>
          <div class="ref-ms-card">
            <div class="ref-ms-card__head">
              <div class="ref-ms-card__title">
                <span class="material-icons ref-ic-muted">lock</span>
                <strong><?= e((string)($m->title ?? '')) ?></strong>
              </div>
              <span class="ref-ms-reward-chip">
                جایزه: <?= fa_number(number_format((float)($m->reward_value ?? 0))) ?> <?= ($m->reward_currency ?? 'irt') === 'usdt' ? 'USDT' : 'تومان' ?>
              </span>
            </div>
            <div class="ref-ms-progress-row">
              <div class="ref-ms-progress">
                <!-- FIX-R15D: width داده‌محورِ هر میلستون — تنها استثنای inline مستندشده -->
                <div class="ref-ms-progress__fill" style="width:<?= e((string)$pct) ?>%;"></div>
              </div>
              <!-- FIX F-19-05: برچسب هم‌راستا با موتور اعطا — شمارنده فقط زیرمجموعه‌های تأییدشده است -->
              <span class="inv-num ref-ms-progress__label"><?= fa_number(number_format($current)) ?> / <?= fa_number(number_format($threshold)) ?> معرف تأییدشده (<?= e((string)$pct) ?>٪)</span>
            </div>
          </div>
          <?php endforeach; ?>
          <?php endif; ?>
          <div class="ref-rate-note">
            <span class="material-icons">info_outline</span>
            پاداش میلستون‌ها به‌صورت خودکار و فقط یک‌بار (idempotent) پس از رسیدن به آستانه، به کیف پول شما واریز می‌شود؛ آستانه‌ها فقط با زیرمجموعه‌هایی که ایمیل خود را تأیید کرده‌اند پر می‌شوند.
          </div>
        </div>
      </div><!-- /ref-hub-panel milestones -->

      <!-- ═══ پنل ۳: تحلیل و نمودارها ═══ -->
      <div class="ref-hub-panel <?= $initialSection === 'analytics' ? 'active' : '' ?>" data-ref-panel="analytics">
        <div class="ref-stats">
          <div class="ref-stat ref-stat--green">
            <div class="ref-stat__icon"><span class="material-icons">ads_click</span></div>
            <div class="ref-stat__body">
              <span class="ref-stat__val"><?= fa_number(number_format((int)($analytics['conversion']['clicked'] ?? 0))) ?></span>
              <span class="ref-stat__lbl">کلیک روی لینک (۳۰ روز)</span>
            </div>
          </div>
          <div class="ref-stat ref-stat--gold">
            <div class="ref-stat__icon"><span class="material-icons">person_add</span></div>
            <div class="ref-stat__body">
              <span class="ref-stat__val"><?= fa_number(number_format((int)($analytics['conversion']['converted'] ?? 0))) ?></span>
              <span class="ref-stat__lbl">ثبت‌نام نهایی</span>
            </div>
          </div>
          <div class="ref-stat ref-stat--blue">
            <div class="ref-stat__icon"><span class="material-icons">percent</span></div>
            <div class="ref-stat__body">
              <span class="ref-stat__val"><?= e((string)($analytics['conversion']['rate'] ?? 0)) ?>٪</span>
              <span class="ref-stat__lbl">نرخ تبدیل کلی</span>
            </div>
          </div>
        </div>

        <div class="ref-section">
          <div class="ref-section__header">
            <span class="material-icons">stacked_line_chart</span>
            <h2>روند روزانه کمیسیون‌ها (۳۰ روز اخیر)</h2>
          </div>
          <?php if (empty($analytics['trend'])): ?>
          <div class="ref-empty">
            <div class="ref-empty__icon"><span class="material-icons">show_chart</span></div>
            <h3>در ۳۰ روز اخیر کمیسیونی ثبت نشده</h3>
            <p>پس از فعالیت زیرمجموعه‌ها، روند درآمد روزانه اینجا نمایش داده می‌شود.</p>
          </div>
          <?php else: ?>
          <div class="ref-table-wrap">
            <table class="ref-table">
              <thead>
                <tr>
                  <th>تاریخ</th>
                  <th>تعداد کمیسیون</th>
                  <th>مجموع مبلغ</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach (array_slice(array_reverse($analytics['trend']), 0, 15) as $row): ?>
                <tr>
                  <td class="ref-td-date"><?= to_jalali((string)($row->date ?? '')) ?></td>
                  <td class="ref-td-num"><?= fa_number(number_format((int)($row->count ?? 0))) ?></td>
                  <td class="ref-td-earn ref-text-irt"><?= fa_number(number_format((float)($row->total_commission ?? 0))) ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </div>

        <div class="ref-section">
          <div class="ref-section__header">
            <span class="material-icons">donut_small</span>
            <h2>تفکیک منابع درآمد</h2>
          </div>
          <?php if (empty($analytics['source_breakdown'])): ?>
          <div class="ref-empty">
            <div class="ref-empty__icon"><span class="material-icons">pie_chart</span></div>
            <h3>هنوز منبع درآمدی ثبت نشده</h3>
            <p>پس از اولین کمیسیون، تفکیک منابع (تسک، سرمایه‌گذاری و...) اینجا نمایش داده می‌شود.</p>
          </div>
          <?php else: ?>
          <?php
            $sourcesTotal = 0.0;
            foreach ($analytics['source_breakdown'] as $src) {
                $sourcesTotal += (float)($src->total_irt ?? 0);
            }
          ?>
          <div class="ref-table-wrap">
            <table class="ref-table">
              <thead>
                <tr>
                  <th>منبع</th>
                  <th>تعداد کمیسیون</th>
                  <th>مجموع (تومان)</th>
                  <th>مجموع (USDT)</th>
                  <th>سهم</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($analytics['source_breakdown'] as $src): ?>
                <?php $sharePct = $sourcesTotal > 0 ? round(((float)($src->total_irt ?? 0) / $sourcesTotal) * 100, 1) : 0; ?>
                <tr>
                  <td><span class="ref-source-chip"><?= e((string)($src->source_type ?? 'نامشخص')) ?></span></td>
                  <td class="ref-td-num"><?= fa_number(number_format((int)($src->count ?? 0))) ?></td>
                  <td class="ref-td-earn ref-text-irt"><?= fa_number(number_format((float)($src->total_irt ?? 0))) ?></td>
                  <td class="ref-td-earn ref-text-usdt" dir="ltr"><?= fa_number(number_format((float)($src->total_usdt ?? 0), 2)) ?></td>
                  <td class="ref-share-cell">
                    <div class="ref-share-bar">
                      <div class="ref-share-bar__track">
                        <!-- FIX-R15D: width داده‌محورِ هر ردیف — تنها استثنای inline مستندشده -->
                        <div class="ref-share-bar__fill" style="width:<?= e((string)$sharePct) ?>%;"></div>
                      </div>
                      <span class="inv-num ref-share-bar__pct"><?= e((string)$sharePct) ?>٪</span>
                    </div>
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </div>

        <div class="ref-section">
          <div class="ref-section__header">
            <span class="material-icons">calendar_month</span>
            <h2>عملکرد ماهانه (۶ ماه اخیر)</h2>
          </div>
          <?php if (empty($analytics['monthly'])): ?>
          <div class="ref-empty">
            <div class="ref-empty__icon"><span class="material-icons">event_busy</span></div>
            <h3>در ۶ ماه اخیر رکوردی وجود ندارد</h3>
            <p>پس از ثبت کمیسیون‌ها، عملکرد ماهانه شما در این بخش گزارش می‌شود.</p>
          </div>
          <?php else: ?>
          <div class="ref-table-wrap">
            <table class="ref-table">
              <thead>
                <tr>
                  <th>ماه</th>
                  <th>کمیسیون پرداخت‌شده</th>
                  <th>در انتظار</th>
                  <th>درآمد (تومان)</th>
                  <th>درآمد (USDT)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($analytics['monthly'] as $month): ?>
                <tr>
                  <td dir="ltr"><?= e((string)($month->month ?? '')) ?></td>
                  <td class="ref-td-num"><?= fa_number(number_format((int)($month->paid_commissions ?? 0))) ?></td>
                  <td class="ref-td-num"><?= fa_number(number_format((int)($month->pending_commissions ?? 0))) ?></td>
                  <td class="ref-td-earn ref-text-irt"><?= fa_number(number_format((float)($month->earned_irt ?? 0))) ?></td>
                  <td class="ref-td-earn ref-text-usdt" dir="ltr"><?= fa_number(number_format((float)($month->earned_usdt ?? 0), 2)) ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </div>
      </div><!-- /ref-hub-panel analytics -->
    </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای رفرال: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.ref-hub-panel[data-ref-panel]');
    var tabBtns = document.querySelectorAll('[data-ref-section]');

    function showRefSection(section, scrollTarget) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.ref-hub-panel[data-ref-panel="' + section + '"]');
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) { b.classList.toggle('active', b.getAttribute('data-ref-section') === section); });

        if (scrollTarget) {
            var el = document.getElementById(scrollTarget);
            if (el) { try { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (err) {} }
        } else {
            try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
        }
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            var section = btn.getAttribute('data-ref-section');
            var scroll = btn.getAttribute('data-ref-scroll');
            if (section) {
                showRefSection(section, scroll);
                try { history.pushState(null, '', '?section=' + section); } catch (err) {}
            }
        });
    });

    // حالت اولیه از URL (پشتیبانی از لینک‌های ?section= و انکرهای قدیمی)
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    urlSection = String(urlSection).replace(/[^a-zA-Z0-9_-]/g, ''); /* FIX-R36-W3 (F-A4-04): ?section= خام داخل querySelector می‌توانست SyntaxError بدهد و JS هاب را بکشد */
    if (urlSection !== 'overview') {
        showRefSection(urlSection, null);
    } else {
        var anchor = (window.location.hash || '').replace('#', '');
        if (anchor === 'commissions-section' || anchor === 'referred-users-section') {
            showRefSection('overview', anchor);
        }
    }
});
</script>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userfinance.css') . '"><link rel="stylesheet" href="' . asset('assets/css/views/userreferral.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userreferralindex.js') . '" data-users-url="' . e(url('/referral/referred-users')) . '" data-commissions-url="' . e(url('/referral/commissions')) . '"' . ($hasRefCode ? ' data-qr-src="' . e(asset('assets/vendor/qrcodejs/qrcode.min.js')) . '"' : '') . '></script>';
include view_path('layouts.user');
?>
