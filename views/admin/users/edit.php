<?php
$title = 'ویرایش کاربر';

ob_start();
?>

<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--orange"><i class="material-icons">manage_accounts</i></div>
    <div>
      <h1 class="bx-page-header__title">ویرایش کاربر</h1>
      <p class="bx-page-header__sub"><?= e($user->full_name ?? '—') ?> · <?= e($user->email ?? '') ?></p>
    </div>
  </div>
  <a href="<?= url('/admin/users') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">arrow_forward</i>بازگشت</a>
</div>

<div class="bx-form-layout">

  <!-- FORM CARD -->
  <div class="bx-form-layout__main">
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons">edit</i><h6>اطلاعات کاربر</h6>
      </div>
      <div class="bx-info-card__body">
        <form id="editUserForm" data-action-url="<?= url('/admin/users/' . $user->id . '/update') ?>">
          <?= csrf_field() ?>
          <div class="bx-form-grid-2">
            <div class="bx-field-group">
              <label>نام کامل <span class="bx-required">*</span></label>
              <input type="text" name="full_name" class="bx-input" value="<?= e($user->full_name) ?>" required>
              <div class="bx-invalid-msg"></div>
            </div>
            <div class="bx-field-group">
              <label>ایمیل <span class="bx-required">*</span></label>
              <input type="email" name="email" class="bx-input" value="<?= e($user->email) ?>" required>
              <div class="bx-invalid-msg"></div>
            </div>
            <div class="bx-field-group">
              <label>رمز عبور جدید <span class="bx-optional">(اختیاری)</span></label>
              <input type="password" name="password" class="bx-input" placeholder="خالی = بدون تغییر">
              <div class="bx-invalid-msg"></div>
            </div>
            <div class="bx-field-group">
              <label>نقش <span class="bx-required">*</span></label>
              <select name="role" class="bx-input" required>
                <option value="user"    <?= $user->role==='user'?'selected':'' ?>>کاربر عادی</option>
                <option value="support" <?= $user->role==='support'?'selected':'' ?>>پشتیبان</option>
                <option value="admin"   <?= $user->role==='admin'?'selected':'' ?>>مدیر</option>
              </select>
              <div class="bx-invalid-msg"></div>
            </div>
            <div class="bx-field-group">
              <label>وضعیت <span class="bx-required">*</span></label>
              <?php /* 🔒 FIX-M8-04 (راند ۱۶): گزینه‌ها از منبع واحد AccountStatus — وضعیت سیستمی
                     فعلی (locked/locked_2fa) هم به‌عنوان گزینهٔ انتخاب‌شده نمایش داده می‌شود تا
                     self-transition مجاز بماند و ادمین بتواند کاربرِ قفل‌شده را رها کند
                     (گذار locked_2fa → active اکنون در ماشین وضعیت مجاز است). */ ?>
              <?php
              $m8CurrentStatus = (string)($user->status ?? 'active');
              $m8StatusOptions = \App\Enums\AccountStatus::adminSettable();
              if (!in_array($m8CurrentStatus, $m8StatusOptions, true) && $m8CurrentStatus !== 'deleted') {
                  $m8StatusOptions[] = $m8CurrentStatus;
              }
              $m8StatusLabels = \App\Enums\AccountStatus::labels();
              ?>
              <select name="status" class="bx-input" required>
                <?php foreach ($m8StatusOptions as $m8Opt): ?>
                  <option value="<?= e($m8Opt) ?>" <?= $m8CurrentStatus === $m8Opt ? 'selected' : '' ?>><?= e($m8StatusLabels[$m8Opt] ?? $m8Opt) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="bx-invalid-msg"></div>
            </div>
          </div>
          <div class="bx-form-actions">
            <button type="submit" class="bx-btn bx-btn--primary">
              <i class="material-icons">save</i>به‌روزرسانی
            </button>
            <a href="<?= url('/admin/users') ?>" class="bx-btn bx-btn--secondary">انصراف</a>
          </div>
        </form>
      </div>
    </div>

    <!-- 🛡️ FIX-R49-N9 (راند ۴۹ — یافتهٔ N9): کارت تغییر سطح کاربر — تا امروز
         POST /admin/levels/change-user-level هیچ UIای نداشت و فقط با curl قابل
         استفاده بود. همین فرم مسیر استاندارد را با قرارداد JSON آن صدا می‌زند. -->
    <div class="bx-info-card mt-3">
      <div class="bx-info-card__header">
        <i class="material-icons">military_tech</i><h6>تغییر سطح کاربر</h6>
      </div>
      <div class="bx-info-card__body">
        <div class="small text-muted mb-2">
          سطح فعلی: <span class="fw-medium"><?= e($userLevelSlug !== '' ? $userLevelSlug : '—') ?></span>
          <span class="mx-1">•</span>
          نوع: <span class="fw-medium"><?= e($userLevelType !== '' ? $userLevelType : 'auto') ?></span>
        </div>
        <form id="changeUserLevelForm" data-action-url="<?= url('/admin/levels/change-user-level') ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="user_id" value="<?= e((string)$user->id) ?>">
          <div class="bx-form-grid-2">
            <div class="bx-field-group">
              <label>سطح جدید <span class="bx-required">*</span></label>
              <select name="level" class="bx-input" required>
                <option value="auto">auto — بازگشت به محاسبهٔ خودکار</option>
                <?php foreach (($levels ?? []) as $lvl): ?>
                <option value="<?= e($lvl->slug) ?>"><?= e($lvl->name !== '' ? $lvl->name : $lvl->slug) ?> (<?= e($lvl->slug) ?>)</option>
                <?php endforeach; ?>
              </select>
              <div class="bx-invalid-msg"></div>
            </div>
            <div class="bx-field-group">
              <label>دلیل <span class="bx-optional">(اختیاری — حداکثر ۵۰۰ نویسه)</span></label>
              <input type="text" name="reason" class="bx-input" maxlength="500" placeholder="مثلاً: پاداش فعالیت ویژه">
              <div class="bx-invalid-msg"></div>
            </div>
          </div>
          <div class="bx-form-actions">
            <button type="submit" class="bx-btn bx-btn--primary">
              <i class="material-icons">swap_vert</i>اعمال سطح
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- SIDEBAR: User Stats -->
  <div class="bx-form-layout__side">
    <div class="bx-info-card">
      <div class="bx-info-card__header"><i class="material-icons">info</i><h6>اطلاعات حساب</h6></div>
      <div class="bx-info-card__body bx-info-card__body--p0">
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">شناسه</span>
          <code>#<?= e($user->id) ?></code>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">موجودی کیف پول</span>
          <!-- FIX-CY3-A8 (یافتهٔ ۸ بچ CY3): موجودی واقعی از wallets — قبلاً
               users.wallet_balance (ستن ناموجود ⇒ همیشه ۰ جعلی) خوانده می‌شد. -->
          <span class="bx-td-amount bx-td-amount--pos"><?= fa_number(number_format((float)($walletBalances['irt'] ?? 0))) ?> تومان</span>
          <?php if ((float)($walletBalances['usdt'] ?? 0) > 0): ?>
          <span class="bx-td-amount bx-td-amount--pos"><?= fa_number(number_format((float)($walletBalances['usdt'] ?? 0))) ?> تتر</span>
          <?php endif; ?>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">وضعیت KYC</span>
          <?php // 🔒 FIX-KYC-ENUM: نقشهٔ inline ۴وضعیتی (کلید مردهٔ 'none'، بدون under_review/expired) حذف شد — منبع واحد هلپر نمایشی KYC ?>
          <span class="bx-badge <?= user_kyc_status_badge($user->kyc_status ?? null) ?>">
            <?= user_kyc_status_label($user->kyc_status ?? null) ?>
          </span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">تاریخ ثبت‌نام</span>
          <span><?= to_jalali($user->created_at ?? '') ?></span>
        </div>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">آخرین ورود</span>
          <span><?= $user->last_login ? to_jalali($user->last_login) : '—' ?></span>
        </div>
        <?php
        // FIX-R16A (Task 16-A): نمایش کشور/پرچم در جزئیات کاربر — از دادهٔ
        // ثبت‌شدهٔ کاربر (country_flag ذخیره‌شده در ثبت‌نام/backfill؛ کد ISO
        // منبع حقیقت)؛ نامشخص ⇒ placeholder 🌐. دست‌نخوردن به index.php
        // (منبع دادهٔ فهرست، مالک جداگانه در همین راند).
        $r16aCountryCode = is_string($user->country_code ?? null) && preg_match('/^[A-Za-z]{2}$/', trim((string)$user->country_code))
            ? strtoupper(trim((string)$user->country_code)) : null;
        $r16aFlag = function_exists('country_flag_emoji') ? country_flag_emoji($r16aCountryCode) : '🌐';
        ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">کشور (IP ثبت‌نام)</span>
          <span>
            <span title="<?= $r16aCountryCode !== null ? e($r16aCountryCode) : 'نامشخص' ?>"><?= $r16aFlag ?></span>
            <?= $r16aCountryCode !== null ? '<span dir="ltr">' . e($r16aCountryCode) . '</span> · ' . e($user->country_name ?? '') : '—' ?>
          </span>
        </div>
        <?php if (!empty($user->last_ip)): ?>
        <div class="bx-info-row bx-info-row--padded">
          <span class="bx-info-row__label">آخرین IP</span>
          <code dir="ltr"><?= e($user->last_ip) ?></code>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>



<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/usersedit.js') . '"></script>';
include view_path('layouts.admin'); ?>

