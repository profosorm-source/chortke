<?php
$title = 'تنظیمات سیستم';

// 🛡️ SETTINGS-CATALOG (X306): نقشهٔ آیکن تب‌ها — هم‌تراز با ۲۰ تب کاتالوگ
$settingsIcons = [
    'general'     => 'tune',
    'images'      => 'image',
    'banking'     => 'account_balance',
    'crypto'      => 'paid',
    'wallet'      => 'account_balance_wallet',
    'task'        => 'assignment',
    'influencer'  => 'star',
    'marketplace' => 'storefront',
    'investment'  => 'trending_up',
    'referral'    => 'group_add',
    'prediction'  => 'leaderboard',
    'ads'         => 'campaign',
    'video_ads'   => 'ondemand_video',
    'notification' => 'notifications',
    'seo'         => 'search',
    'security'    => 'security',
    'antifraud'   => 'policy',
    'captcha'     => 'verified_user',
    'xp'          => 'emoji_events',
    'contact'     => 'mail',
    'mobile'      => 'smartphone', // FIX راند ۷۸: تب ۲۱ — اپلیکیشن موبایل
];

ob_start();
?>


<!-- 🛡️ FIX-ADMIN-PAGE-JS-DATA: بوت‌استرپ JSON برای JS صفحه (استخراج‌شده CSP) -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="settings-index-data"><?= json_encode([csrf_token(), url('/admin/settings/upload-image'), csrf_token(), url('/admin/settings/remove-image'), csrf_token()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--purple"><i class="material-icons">settings</i></div>
    <div>
      <h1 class="bx-page-header__title">تنظیمات سیستم</h1>
      <p class="bx-page-header__sub">پیکربندی همهٔ ماژول‌های پروژه در یک‌جا</p>
    </div>
  </div>
</div>

<!-- SETTINGS LAYOUT -->
<div class="bx-settings-layout">

  <!-- CATEGORY TABS -->
  <div class="bx-settings-sidebar">
    <?php foreach ($categories as $key => $label): ?>
    <a href="<?= url('/admin/settings?category=' . $key) ?>"
       class="bx-settings-tab <?= $currentCategory === $key ? 'bx-settings-tab--active' : '' ?>">
      <i class="material-icons"><?= e($settingsIcons[$key] ?? 'settings') ?></i>
      <?= e($label) ?>
    </a>
    <?php endforeach; ?>
  </div>

  <!-- SETTINGS CONTENT -->
  <div class="bx-settings-content">
    <div class="bx-info-card">
      <div class="bx-info-card__header">
        <i class="material-icons"><?= e($settingsIcons[$currentCategory] ?? 'tune') ?></i>
        <h6><?= e($categories[$currentCategory] ?? 'تنظیمات') ?></h6>
        <span class="bx-badge badge-muted"><?= fa_number(count($settings ?? [])) ?> مورد</span>
      </div>
      <div class="bx-info-card__body bx-info-card__body--p0">

        <?php if (empty($settings)): ?>
        <div class="bx-empty-state" style="padding:2rem;text-align:center;color:var(--bx-text-muted,#8a8f98);">
          <i class="material-icons" style="font-size:2.5rem;display:block;margin-bottom:.5rem;">inventory_2</i>
          این بخش فعلاً تنظیم ثبت‌شده‌ای ندارد.
        </div>
        <?php endif; ?>

        <?php foreach ($settings as $setting): ?>
        <div class="bx-setting-row">
          <div class="bx-setting-row__meta">
            <p class="bx-setting-row__key"><?= e($setting->key) ?></p>
            <?php if ($setting->description): ?>
            <p class="bx-setting-row__desc"><?= e($setting->description) ?></p>
            <?php endif; ?>
          </div>
          <div class="bx-setting-row__control">
            <?php if ($setting->type === 'image'): ?>
              <div class="bx-img-upload">
                <?php if (!empty($setting->value)): ?>
                <div class="bx-img-upload__preview" id="preview_<?= e($setting->id) ?>">
                  <img src="<?= e(url($setting->value)) ?>" alt="<?= e($setting->key) ?>">
                  <?php if (admin_can('admin.edit_settings')): ?>
                  <button type="button" class="bx-img-upload__remove" data-click="removeImage" data-args="<?= (int)$setting->id ?>">
                    <i class="material-icons">delete</i>
                  </button>
                  <?php endif; ?>
                </div>
                <?php else: ?>
                <div class="bx-img-upload__empty" id="preview_<?= e($setting->id) ?>">
                  <i class="material-icons">cloud_upload</i><span>آپلود نشده</span>
                </div>
                <?php endif; ?>
                <input type="file" class="bx-img-upload__input" id="file_<?= e($setting->id) ?>"
                       accept="image/*" data-change="uploadImage" data-args="<?= (int)$setting->id ?>" data-pass-el>
              </div>
            <?php elseif ($setting->type === 'boolean'): ?>
              <div class="bx-setting-row__bool-wrap">
                <select class="bx-input" id="setting_<?= e($setting->id) ?>" data-key="<?= e($setting->key) ?>">
                  <option value="1" <?= $setting->value == '1' ? 'selected' : '' ?>>✅ فعال</option>
                  <option value="0" <?= $setting->value == '0' ? 'selected' : '' ?>>❌ غیرفعال</option>
                </select>
              </div>
            <?php elseif ($setting->type === 'number'): ?>
              <input type="number" step="any" inputmode="decimal" class="bx-input bx-input--ltr" id="setting_<?= e($setting->id) ?>" data-key="<?= e($setting->key) ?>" value="<?= e($setting->value) ?>">
            <?php elseif ($setting->type === 'secret'): ?>
              <?php /* 🛡️ X371 — رفع نشتی (Leak 1): مقدار واقعی secret هرگز در HTML
                     جاسازی نمی‌شود (قبلاً value="<?= e($setting->value) ?>" پاکت/رمز
                     واقعی را به هر مرورگری می‌داد). ورودی خالی با placeholder رندر
                     می‌شود؛ مقدار خالیِ ارسالی سمت کنترلر = بدون تغییر. مقدار در DB
                     پاکت CHBSEC1 است و خوانش‌ها شفاف بازگشایی می‌شوند. */ ?>
              <div class="bx-setting-row__secret">
                <input type="password" autocomplete="new-password" class="bx-input bx-input--ltr" id="setting_<?= e($setting->id) ?>" data-key="<?= e($setting->key) ?>" value="" placeholder="ذخیره‌شدهٔ رمزنگاری‌شده — برای تغییر مقدار جدید وارد کنید">
                <span class="bx-badge badge-muted" title="مقدار در دیتابیس با پاکت CHBSEC1 رمزنگاری‌شده ذخیره می‌شود و هرگز بازنمایی نمی‌شود"><i class="material-icons" style="font-size:13px;vertical-align:middle;">lock</i> رمزنگاری‌شده</span>
              </div>
            <?php elseif ($setting->type === 'text' || $setting->type === 'json'): ?>
              <textarea class="bx-input<?= $setting->type === 'json' ? ' bx-input--ltr' : '' ?>" rows="3" id="setting_<?= e($setting->id) ?>" data-key="<?= e($setting->key) ?>"><?= e($setting->value) ?></textarea>
            <?php else: ?>
              <input type="text" class="bx-input" id="setting_<?= e($setting->id) ?>" data-key="<?= e($setting->key) ?>" value="<?= e($setting->value) ?>">
            <?php endif; ?>
          </div>
          <div class="bx-setting-row__action">
            <?php if ($setting->type !== 'image' && admin_can('admin.edit_settings')): ?>
            <button type="button" class="bx-btn bx-btn--primary bx-btn--sm" data-click="updateSetting" data-args="<?= (int)$setting->id ?>">
              <i class="material-icons">save</i>ذخیره
            </button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>

      </div>
    </div>
  </div>

</div>




<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/settingsindex.js') . '"></script>';
include view_path('layouts.admin'); ?>
