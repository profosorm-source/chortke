<?php
$title = 'مدیریت نقش‌ها';

ob_start();
?>


<!-- 🛡️ FIX-ADMIN-PAGE-JS-DATA: بوت‌استرپ JSON برای JS صفحه (استخراج‌شده CSP) -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="roles-index-data"><?= json_encode([url('/admin/roles/'), csrf_token(), csrf_token(), url('/admin/roles/'), csrf_token(), csrf_token()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--purple"><i class="material-icons">admin_panel_settings</i></div>
    <div>
      <h1 class="bx-page-header__title">مدیریت نقش‌ها</h1>
      <p class="bx-page-header__sub">تعریف نقش‌ها و تنظیم سطح دسترسی‌ها</p>
    </div>
  </div>
  <?php if (admin_can('roles.manage')): ?>
  <a href="<?= url('/admin/roles/create') ?>" class="bx-btn bx-btn--primary bx-btn--sm">
    <i class="material-icons">add</i>نقش جدید
  </a>
  <?php endif; ?>
</div>

<?php /* FIX-M-VIEW-FLASH: getFlash اینجا همیشه null می‌داد چون view() پیام‌ها را از قبل extract کرده ($flashSuccess/$flashError) */ ?>
<?php if (!empty($flashSuccess)): ?>
<div class="bx-alert bx-alert--green">
  <i class="material-icons">check_circle</i><?= e($flashSuccess) ?>
</div>
<?php endif; ?>
<?php if (!empty($flashError)): ?>
<div class="bx-alert bx-alert--red">
  <i class="material-icons">error</i><?= e($flashError) ?>
</div>
<?php endif; ?>

<div class="bx-table-card">
  <div class="bx-table-card__header"><h3><i class="material-icons">security</i>لیست نقش‌ها</h3></div>
  <div class="bx-table-wrap">
    <table class="bx-table">
      <thead>
        <tr>
          <th >#</th>
          <th>نام نقش</th>
          <th>شناسه</th>
          <th>توضیحات</th>
          <th>کاربران</th>
          <th>وضعیت</th>
          <th>نوع</th>
          <th>عملیات</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($roles)): ?>
        <tr><td colspan="8"><div class="bx-empty"><i class="material-icons">folder_off</i><p>هیچ نقشی یافت نشد</p></div></td></tr>
      <?php else: ?>
        <?php foreach ($roles as $index => $role): ?>
        <tr id="role-row-<?= e($role->id) ?>">
          <td class="bx-td-num"><?= $index + 1 ?></td>
          <td>
            <div >
              <?php if ($role->is_system): ?>
              <span ></span>
              <?php endif; ?>
              <strong ><?= e($role->name) ?></strong>
            </div>
          </td>
          <td><code ><?= e($role->slug) ?></code></td>
          <td ><?= e($role->description ?? '—') ?></td>
          <td><span class="bx-badge badge-muted"><?= fa_number(number_format($role->user_count)) ?> نفر</span></td>
          <td>
            <?php if ($role->is_active): ?>
              <span class="bx-badge badge-success">فعال</span>
            <?php else: ?>
              <span class="bx-badge badge-danger">غیرفعال</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($role->is_system): ?>
              <span class="bx-badge badge-warning"><i class="material-icons">lock</i>سیستمی</span>
            <?php else: ?>
              <span class="bx-badge badge-success">سفارشی</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="bx-action-group">
              <?php if (admin_can('roles.manage')): ?>
              <a href="<?= url('/admin/roles/' . $role->id . '/edit') ?>" class="bx-action-btn bx-action-btn--edit" title="ویرایش">
                <i class="material-icons">edit</i>
              </a>
              <?php endif; ?>
              <?php if (!$role->is_system && admin_can('roles.manage')): ?>
              <button class="bx-action-btn bx-action-btn--warn btn-toggle-role" data-id="<?= e($role->id) ?>" data-status="<?= e($role->is_active) ?>" title="<?= $role->is_active ? 'غیرفعال‌سازی' : 'فعال‌سازی' ?>">
                <i class="material-icons"><?= $role->is_active ? 'toggle_on' : 'toggle_off' ?></i>
              </button>
              <button class="bx-action-btn bx-action-btn--danger btn-delete-role" data-id="<?= e($role->id) ?>" data-name="<?= e($role->name) ?>" data-users="<?= e($role->user_count) ?>" title="حذف">
                <i class="material-icons">delete</i>
              </button>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Guide -->
<div class="bx-info-card">
  <div class="bx-info-card__header"><i class="material-icons">info</i><h6>راهنما</h6></div>
  <div class="bx-info-card__body">
    <ul >
      <li>نقش‌های <strong >سیستمی</strong> (مدیر کل، مدیر، پشتیبانی، کاربر) قابل حذف نیستند.</li>
      <li>برای تغییر دسترسی‌های هر نقش، روی <strong>ویرایش</strong> کلیک کنید.</li>
      <li>نقش «مدیر کل» به‌صورت پیش‌فرض تمام دسترسی‌ها را دارد.</li>
      <li>نقش‌هایی که <strong>کاربر فعال</strong> دارند، قابل حذف نیستند.</li>
    </ul>
  </div>
</div>




<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/rolesindex.js') . '"></script>';
include view_path('layouts.admin'); ?>

