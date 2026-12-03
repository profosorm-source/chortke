<?php
$verification = $verification ?? ($kyc ?? null);
$v = $verification;
$u = $user ?? null;
$title = 'بررسی KYC #' . (int)($v->id ?? 0);
ob_start();
?>
<div id="kycRoot" data-verify-base="<?= url('/admin/kyc/verify') ?>" data-reject-base="<?= url('/admin/kyc/reject') ?>" data-list-url="<?= url('/admin/kyc') ?>" data-v-id="<?= (int)($v->id ?? 0) ?>"></div>
<?php
$docTypes = ['national_id'=>'کارت ملی','passport'=>'پاسپورت','driving_license'=>'گواهینامه'];
// 🛡️ FIX-M10-H12: نوعِ مدرک از ردیف‌های واقعیِ kyc_documents خوانده می‌شود
// (ستونِ document_type وجود خارجی ندارد)؛ برای مدلِ تک‌تصویری برچسبِ مشخص نمایش داده می‌شود.
$kycDocTypes = [];
if (!empty($v->id) && isset($kycDocs) && is_array($kycDocs)) {
    foreach ($kycDocs as $kd) { $kycDocTypes[] = $kd->doc_type ?? 'national_id'; }
}
$docTypeLabel = $kycDocTypes ? implode('، ', array_map(fn($t) => $docTypes[$t] ?? $t, $kycDocTypes))
    : (($docTypes['national_id'] ?? 'کارت ملی') . ' (تصویر واحد)');
// 🔒 FIX-KYC-ENUM: نقشه‌های محلی $stMap/$stNames حذف شد — منبع واحد KycStatus
// از طریق هلپر نمایشی (5 وضعیت شامل expired؛ قبلاً رکورد منقضی status خام چاپ می‌شد).
$s = $v->status ?? 'pending';
?>

<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--blue"><i class="material-icons">verified_user</i></div>
    <div>
      <h1 class="bx-page-header__title">بررسی احراز هویت <span class="bx-page-header__id">#<?= (int)($v->id ?? 0) ?></span></h1>
      <p class="bx-page-header__sub">
        <?= e($docTypeLabel ?? '') // FIX-M10-H12: برچسب واقعی از kyc_documents/مدل تک‌تصویری ?>
        &nbsp;·&nbsp; <?= to_jalali($v->created_at ?? '') ?>
        &nbsp;·&nbsp; <span class="bx-badge <?= kyc_status_badge($s) ?>"><?= kyc_status_label($s) ?></span>
      </p>
    </div>
  </div>
  <a href="<?= url('/admin/kyc') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">arrow_forward</i>بازگشت</a>
</div>

<div class="bx-review-layout">

  <!-- SIDEBAR -->
  <div class="bx-review-layout__side">

    <!-- User Info -->
    <div class="bx-info-card">
      <div class="bx-info-card__header"><i class="material-icons">person</i><h6>اطلاعات کاربر</h6></div>
      <div class="bx-info-card__body">
        <div class="bx-user-profile bx-user-profile--lg">
          <div class="bx-user-profile__avatar bx-user-profile__avatar--lg">
            <?= e(mb_substr($u->full_name ?? 'ک', 0, 1, 'UTF-8')) ?>
          </div>
          <div class="bx-user-profile__info">
            <strong><?= e($u->full_name ?? '—') ?></strong>
            <small><?= e($u->email ?? '—') ?></small>
            <small><?= e($u->mobile ?? '—') ?></small>
          </div>
        </div>
        <div class="bx-divider"></div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">نام قانونی</span>
          <!-- FIX-KYC-ENCRYPTED-LIST: legal_name ستون جدول نیست؛ نام کامل از users (JOIN) -->
          <strong><?= e($u->full_name ?? '—') ?></strong>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">کد ملی</span>
          <code dir="ltr"><?= e($v->national_code ?? '—') ?></code>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">نوع مدرک</span>
          <span class="bx-badge badge-muted"><?= e($docTypeLabel) ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">تاریخ تولد</span>
          <span><?= !empty($v->birth_date) ? e($v->birth_date) : '—' ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">تاریخ ارسال</span>
          <span><?= to_jalali($v->created_at ?? '') ?></span>
        </div>
      </div>
    </div>

    <!-- Action -->
    <?php if (in_array($s, ['pending','under_review'])): ?>
    <div class="bx-info-card bx-info-card--action">
      <div class="bx-info-card__header"><i class="material-icons">gavel</i><h6>تصمیم‌گیری</h6></div>
      <div class="bx-info-card__body">
        <p >پس از بررسی مدارک زیر تصمیم خود را ثبت کنید.</p>

        <?php /* 🛡️ FIX-M10-05/M10-06 (گزارش ماژول ۱۰): قفلِ بررسی فقط با POST markAsReviewing
               (kyc.manage) گرفته می‌شود — GET صفحه صرفاً خواندنی است. وضعیتِ قفلِ فعلی
               با جزئیات نمایش داده می‌شود. */ ?>
        <?php $lock = $lockInfo ?? ['locked' => false, 'by_me' => false, 'owner' => null, 'stale' => false, 'started_at' => null]; ?>
        <?php if (!empty($lock['locked'])): ?>
          <div class="alert alert-info d-flex align-items-center justify-content-between gap-2" role="status">
            <span>
              <i class="material-icons align-middle">lock</i>
              قفل بررسی: ادمین #<?= (int)$lock['owner'] ?>
              <?= !empty($lock['stale']) ? ' — «قفل قدیمی (بیش از ۳۰ دقیقه)؛ قابل جابجایی با ثبت تصمیم»' : ' — قفل فعال' ?>
            </span>
            <?php if (empty($lock['stale']) && empty($lock['by_me']) && function_exists('admin_can') && admin_can('kyc.manage')): ?>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-claim-stale-lock"
                    data-kyc-id="<?= (int)($kyc->id ?? 0) ?>" disabled title="قفل فعال قابل جابجایی نیست">قفل توسط دیگری فعال است</button>
            <?php endif; ?>
          </div>
        <?php elseif (function_exists('admin_can') && admin_can('kyc.manage')): ?>
          <form method="post" action="<?= url('/admin/kyc/mark-reviewing/' . (int)($kyc->id ?? 0)) ?>" style="display:inline;margin-bottom:.5rem;">
            <?= function_exists('csrf_field') ? csrf_field() : '' ?>
            <button type="submit" class="bx-btn bx-btn--secondary" id="btn-start-review">
              <i class="material-icons">lock_open</i>شروع بررسی (گرفتن قفل)
            </button>
          </form>
        <?php endif; ?>

        <button class="bx-btn bx-btn--success" data-click="doApprove">
          <i class="material-icons">verified_user</i>تأیید احراز هویت
        </button>
        <button class="bx-btn bx-btn--danger" data-click="showRejectBox">
          <i class="material-icons">cancel</i>رد احراز هویت
        </button>
        <div id="rejectBox" style="display:none;"><!-- 🛡️ FIX-M10-L2: حالت اولیه پنهان — قبلاً از ابتدا دیده می‌شد -->
          <div class="bx-field-group">
            <label>دلیل رد</label>
            <textarea id="rejectReason" class="bx-input" rows="3" placeholder="دلیل رد برای کاربر..."></textarea>
          </div>
          <button class="bx-btn bx-btn--danger" data-click="confirmReject">
            <i class="material-icons">send</i>ثبت رد
          </button>
        </div>
      </div>
    </div>
    <?php endif; ?>

  </div>

  <!-- MAIN: Documents -->
  <div class="bx-review-layout__main">

    <!-- Document Images -->
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">photo_library</i><h6>تصاویر مدارک</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="bx-doc-grid">
          <?php
          $docs = [
            ['front_image', 'تصویر جلو مدرک', 'badge_filled'],
            ['back_image',  'تصویر پشت مدرک', 'badge'],
            ['selfie_image','سلفی با مدرک',    'face'],
          ];
          foreach ($docs as [$field, $label, $icon]):
            $imgPath = $v->$field ?? null;
            if (!$imgPath && $field === 'selfie_image' && !empty($v->verification_image)) {
                $imgPath = '/file/view/kyc/' . rawurlencode(basename((string)$v->verification_image));
            }
          ?>
          <div class="bx-doc-item <?= $imgPath ? '' : 'bx-doc-item--empty' ?>">
            <div class="bx-doc-item__label">
              <i class="material-icons"><?= $icon ?></i><?= $label ?>
            </div>
            <?php if ($imgPath): ?>
            <a href="<?= e(url($imgPath)) ?>" rel="noopener noreferrer" target="_blank" class="bx-doc-item__img-wrap">
              <img src="<?= e(url($imgPath)) ?>" alt="<?= e($label) ?>" loading="lazy">
              <div class="bx-doc-item__overlay"><i class="material-icons">zoom_in</i></div>
            </a>
            <?php else: ?>
            <div class="bx-doc-item__placeholder">
              <i class="material-icons">image_not_supported</i>
              <span>بارگذاری نشده</span>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- History / Notes -->
    <?php if (!empty($v->admin_note)): // FIX-M10-H12: نام ستون واقعی admin_note است (نه admin_notes) ?>
    <div class="bx-info-card">
      <div class="bx-info-card__header"><i class="material-icons">notes</i><h6>یادداشت مدیر</h6></div>
      <div class="bx-info-card__body">
        <p ><?= nl2br(e($v->admin_note)) ?></p>
      </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($v->rejection_reason)): // FIX-M10-H12: نام ستون واقعی rejection_reason است ?>
    <div class="bx-alert bx-alert--red">
      <i class="material-icons">error</i>
      <div><strong>دلیل رد:</strong> <?= e($v->rejection_reason) ?></div>
    </div>
    <?php endif; ?>

  </div>

</div>



<?php $content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/kyc.js') . '"></script>';
include view_path('layouts.admin'); ?>

