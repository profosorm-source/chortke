<?php
$title = 'بررسی درخواست برداشت';

ob_start();
?>
<div id="withdrawalsRoot" data-base="<?= url('/admin/withdrawals') ?>" data-w-id="<?= (int)($withdrawal->id ?? 0) ?>"></div>
<?php
$withdrawal = $withdrawal ?? null;
$user = $user ?? null;
$card = $card ?? null;
$stMap = ['pending'=>'badge-warning','processing'=>'badge-info','completed'=>'badge-success','rejected'=>'badge-danger'];
$stLbl = ['pending'=>'در انتظار','processing'=>'پردازش','completed'=>'تکمیل','rejected'=>'رد شده'];
$s = $withdrawal->status ?? 'pending';
$kyc = $user->kyc_status ?? 'none';
?>

<!-- ══ PAGE HEADER ══ -->
<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--orange"><i class="material-icons">account_balance_wallet</i></div>
    <div>
      <h1 class="bx-page-header__title">بررسی درخواست برداشت <span class="bx-page-header__id">#<?= (int)($withdrawal->id ?? 0) ?></span></h1>
      <p class="bx-page-header__sub">
        ثبت شده: <?= to_jalali($withdrawal->created_at ?? '') ?>
        &nbsp;·&nbsp;
        <span class="bx-badge <?= $stMap[$s] ?? 'badge-muted' ?>"><?= e($stLbl[$s] ?? (string)$s) ?></span>
      </p>
    </div>
  </div>
  <a href="<?= url('/admin/withdrawals') ?>" class="bx-btn bx-btn--secondary bx-btn--sm">
    <i class="material-icons">arrow_forward</i>بازگشت به لیست
  </a>
</div>

<!-- ══ REVIEW LAYOUT ══ -->
<div class="bx-review-layout">

  <!-- LEFT COLUMN: User + Actions -->
  <div class="bx-review-layout__side">

    <!-- User Card -->
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">person</i>
        <h6>اطلاعات کاربر</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="bx-user-profile">
          <?php $g = 'linear-gradient(135deg,#5b8af5,#7c3aed)'; ?>
          <div class="bx-user-profile__avatar">
            <?= e(mb_substr($user->full_name ?? 'ک', 0, 1, 'UTF-8')) ?>
          </div>
          <div class="bx-user-profile__info">
            <strong><?= e($user->full_name ?? '—') ?></strong>
            <small><?= e($user->email ?? '—') ?></small>
            <small><?= e($user->mobile ?? '—') ?></small>
          </div>
        </div>
        <div class="bx-divider"></div>
        <div class="bx-info-row">
          <span class="bx-info-row__label">وضعیت KYC</span>
          <?php // 🔒 FIX-KYC-ENUM: نقشهٔ inline ۴وضعیتی (بدون under_review/expired و با کلید مردهٔ 'none') حذف شد — منبع واحد هلپر نمایشی KYC (users.kyc_status = دامنهٔ سطح کاربر) ?>
          <span class="bx-badge <?= user_kyc_status_badge($kyc) ?>">
            <?= user_kyc_status_label($kyc) ?>
          </span>
        </div>
        <div class="bx-info-row">
          <span class="bx-info-row__label">سطح کاربر</span>
          <span class="bx-badge badge-muted"><?= e($user->level ?? '—') ?></span>
        </div>
        <div class="bx-divider"></div>
        <a href="<?= url('/admin/users/' . (int)($user->id ?? 0) . '/edit') ?>" class="bx-btn bx-btn--secondary bx-btn--sm aggr-cleaned">
          <i class="material-icons">open_in_new</i>مشاهده پروفایل کامل
        </a>
      </div>
    </div>

    <!-- Action Card -->
    <?php if (($withdrawal->status ?? '') === 'pending'): ?>
    <div class="bx-info-card bx-info-card--action">
      <div class="bx-info-card__header">
        <i class="material-icons">admin_panel_settings</i>
        <h6>عملیات مدیریت</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="bx-field-group">
          <label>شماره پیگیری پرداخت</label>
          <input type="text" id="trackingCode" class="bx-input" placeholder="کد پیگیری بانکی...">
          <small>برای تأیید الزامی است</small>
        </div>
        <div class="bx-action-col">
          <button class="bx-btn bx-btn--success" data-click="doApprove">
            <i class="material-icons">check_circle</i>تأیید و پرداخت
          </button>
          <button class="bx-btn bx-btn--danger" data-click="doReject">
            <i class="material-icons">cancel</i>رد درخواست
          </button>
        </div>
        <div id="rejectBox" class="bx-reject-box">
          <label>دلیل رد (برای کاربر ارسال می‌شود)</label>
          <textarea id="rejectReason" class="bx-input" rows="3" placeholder="دلیل رد را بنویسید..."></textarea>
          <button class="bx-btn bx-btn--danger" data-click="confirmReject">
            <i class="material-icons">send</i>ارسال و رد درخواست
          </button>
        </div>
      </div>
    </div>
    <?php endif; ?>

  </div><!-- /side -->

  <!-- RIGHT COLUMN: Withdrawal Details -->
  <div class="bx-review-layout__main">

    <!-- Amount Banner -->
    <div class="bx-amount-banner bx-amount-banner--<?= $s === 'completed' ? 'green' : ($s === 'rejected' ? 'red' : 'orange') ?>">
      <div class="bx-amount-banner__icon"><i class="material-icons">payments</i></div>
      <div class="bx-amount-banner__content">
        <span class="bx-amount-banner__label">مبلغ درخواستی</span>
        <?php /* FIX-S34-B14-F05: دقت ارزآگاه — USDT اعشاری دیگر گرد نمی‌شود */ ?>
        <?php $wdAmtDisp = number_format((float)($withdrawal->amount ?? 0), strtolower($withdrawal->currency ?? '') === 'usdt' ? 4 : 0, '.', ','); $wdAmtDisp = rtrim(rtrim($wdAmtDisp, '0'), '.'); $wdAmtDisp = rtrim($wdAmtDisp, '.'); ?>
        <span class="bx-amount-banner__value"><?= fa_number($wdAmtDisp) ?> <em><?= strtoupper($withdrawal->currency ?? 'IRT') ?></em></span>
      </div>
      <div class="bx-amount-banner__status">
        <span class="bx-badge <?= $stMap[$s] ?? 'badge-muted' ?>"><?= e($stLbl[$s] ?? (string)$s) ?></span>
      </div>
    </div>

    <!-- Details Grid -->
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">receipt_long</i>
        <h6>جزئیات درخواست</h6>
      </div>
      <div class="bx-info-card__body bx-info-card__body--p0">
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">شناسه درخواست</span>
          <code>#<?= (int)($withdrawal->id ?? 0) ?></code>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">ارز</span>
          <span class="bx-badge badge-primary"><?= strtoupper(e($withdrawal->currency ?? '—')) ?></span>
        </div>
        <?php if (!empty($withdrawal->crypto_network)): ?>
        <?php /* FIX-S34-B14-F05: شبکهٔ انتقال برای تصمیم پرداخت USDT — بدون این، آدرس به‌تنهایی مشخص نمی‌کرد اپراتور کدام شبکه را باید انتخاب کند */ ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">شبکهٔ انتقال</span>
          <span class="bx-badge badge-info"><?= e(strtoupper((string)$withdrawal->crypto_network)) ?></span>
        </div>
        <?php endif; ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">تاریخ ثبت</span>
          <span><?= to_jalali($withdrawal->created_at ?? '') ?></span>
        </div>
        <?php if (!empty($withdrawal->updated_at)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">آخرین بروزرسانی</span>
          <span><?= to_jalali($withdrawal->updated_at) ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($card)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">شماره کارت</span>
          <div>
            <span class="bx-mono-chip"><?= e($card->card_number ?? '—') ?></span>
            <?php if (!empty($card->bank_name)): ?>
            <small ><?= e($card->bank_name) ?></small>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php if (!empty($withdrawal->wallet_address)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">آدرس کیف پول</span>
          <span class="bx-mono-chip bx-mono-chip--small"><?= e($withdrawal->wallet_address) ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($withdrawal->user_description)): ?>
        <?php /* FIX-S34-B14-F12: توضیح اختیاری کاربر — قبلاً در هیچ رکورد/صفحه‌ای نمی‌آمد */ ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">توضیح کاربر</span>
          <span><?= e((string)$withdrawal->user_description) ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($withdrawal->tracking_code)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">کد پیگیری</span>
          <code><?= e($withdrawal->tracking_code) ?></code>
        </div>
        <?php endif; ?>
        <?php if (!empty($withdrawal->reject_reason)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">دلیل رد</span>
          <span class="bx-badge badge-danger"><?= e($withdrawal->reject_reason) ?></span>
        </div>
        <?php endif; ?>
        <?php if (!empty($withdrawal->notes)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">یادداشت</span>
          <span><?= e($withdrawal->notes) ?></span>
        </div>
        <?php endif; ?>
        <?php if (is_array($feeQuote ?? null)): ?>
        <?php /* FIX-S34-B14-F05 (گزارش بخش ۱۴): بستهٔ تصمیم پرداخت — کارمزد و مبلغ خالص
        قابل‌پرداخت با همان موتور calculateFee لحظهٔ approve (برای رکورد completed،
        مقادیر نهایی ثبت‌شده). اپراتور پیش از ثبت شناسه پرداخت مقدار دقیق net را می‌بیند. */ ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">کارمزد برداشت <?= !empty($feeQuote['final']) ? '(نهایی)' : '(برآوردِ همین لحظه)' ?></span>
          <span class="bx-mono-chip bx-mono-chip--small"><?php $fq = number_format((float)$feeQuote['fee'], strtolower($withdrawal->currency ?? '') === 'usdt' ? 4 : 0, '.', ','); $fq = rtrim(rtrim($fq, '0'), '.'); echo fa_number($fq) ?> <?= strtoupper(e($withdrawal->currency ?? '')) ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">مبلغ خالص قابل‌پرداخت</span>
          <span class="bx-mono-chip"><?php $nq = number_format((float)$feeQuote['net'], strtolower($withdrawal->currency ?? '') === 'usdt' ? 4 : 0, '.', ','); $nq = rtrim(rtrim($nq, '0'), '.'); echo fa_number($nq) ?> <?= strtoupper(e($withdrawal->currency ?? '')) ?></span>
        </div>
        <?php endif; ?>
      </div>
    </div>

  </div><!-- /main -->

</div><!-- /review-layout -->



<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/withdrawals.js') . '"></script>';
include view_path('layouts.admin'); ?>

