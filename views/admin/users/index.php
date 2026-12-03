<?php
$title = 'مدیریت کاربران';
ob_start();
$search       = $search       ?? e($_GET['search'] ?? '', ENT_QUOTES, 'UTF-8');
$roleFilter   = $roleFilter   ?? e($_GET['role']   ?? '', ENT_QUOTES, 'UTF-8');
$statusFilter = $statusFilter ?? e($_GET['status'] ?? '', ENT_QUOTES, 'UTF-8');
/** FIX-R16B (ITEM 7): مرتب‌سازی سمت سرور — این دو جدول دیگر data-sortable (کلاینت‌ساید) نیستند */
$sort = (string)($sort ?? '');
$dir  = (string)($dir ?? '');
$gradients   = ['linear-gradient(135deg,#5b8af5,#7c3aed)','linear-gradient(135deg,#10b981,#06b6d4)','linear-gradient(135deg,#f59e0b,#ef4444)','linear-gradient(135deg,#a855f7,#ec4899)','linear-gradient(135deg,#06b6d4,#3b82f6)'];
$roleColors  = ['admin'=>'badge-danger','support'=>'badge-warning','user'=>'badge-muted'];
$roleNames   = ['admin'=>'مدیر','support'=>'پشتیبان','user'=>'کاربر'];
$statusColors= ['active'=>'badge-success','inactive'=>'badge-muted','suspended'=>'badge-warning','banned'=>'badge-danger'];
$statusNames = ['active'=>'فعال','inactive'=>'غیرفعال','suspended'=>'تعلیق','banned'=>'بن'];
$rowNum = (($currentPage ?? 1) - 1) * 20;

// FIX-R16B (ITEM 7): لینک سرستول مرتب‌سازی — همهٔ پارامترهای فعلی (search/role/status)
// حفظ می‌شوند، sort/dir جایگزین و page ریست می‌شود (مرتب‌سازیِ جدید = صفحهٔ اول).
$sortUrl = function (string $col) use ($sort, $dir): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir']  = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
    unset($q['page']);
    return url('/admin/users') . '?' . http_build_query($q);
};
/** FIX-R16B (ITEM 7 + 10): th با لینک مرتب‌سازی؛ aria-sort فقط روی ستون فعال
 *  (ascending/descending) و فلش‌ها داخل aria-hidden="true" */
$sortHeader = function (string $col, string $label) use ($sort, $dir, $sortUrl): string {
    $active = ($sort === $col);
    $aria = $active ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '';
    $icon = $active ? ($dir === 'asc' ? 'arrow_upward' : 'arrow_downward') : 'unfold_more';
    $iconCls = 'bx-th-sort__icon' . ($active ? ' bx-th-sort__icon--active' : '');
    return '<th class="bx-th-sort"' . $aria . '><a href="' . e($sortUrl($col)) . '">'
         . e($label) . '<span class="material-icons ' . $iconCls . '" aria-hidden="true">' . $icon . '</span></a></th>';
};
// FIX-R16B (ITEM 7): صفحه‌بندی — همهٔ پارامترهای فعلی (شامل sort/dir) حفظ می‌شوند
$pageUrl = function (int $i): string {
    $q = $_GET;
    $q['page'] = $i;
    return url('/admin/users') . '?' . http_build_query($q);
};
?>

<!-- 🛡️ FIX-ADMIN-PAGE-JS-DATA: بوت‌استرپ JSON برای JS صفحه (استخراج‌شده CSP) -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="users-index-data"><?= json_encode([csrf_token(), csrf_token()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>


<!-- ══ PAGE HEADER ══ -->
<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon"><i class="material-icons">group</i></div>
    <div>
      <h1 class="bx-page-header__title">مدیریت کاربران</h1>
      <p class="bx-page-header__sub">مجموع <strong><?= fa_number(number_format($total ?? 0)) ?></strong> کاربر ثبت‌نام شده</p>
    </div>
  </div>
  <div class="bx-page-header__actions">
    <a href="<?= url('/admin/export/users') ?>" class="bx-btn bx-btn--secondary bx-btn--sm">
      <i class="material-icons">file_download</i>خروجی Excel
    </a>
    <a href="<?= url('/admin/users/create') ?>" class="bx-btn bx-btn--primary bx-btn--sm">
      <i class="material-icons">person_add</i>کاربر جدید
    </a>
  </div>
</div>

<!-- ══ STATS ══ -->
<div class="bx-stats-row">
  <div class="bx-stat bx-stat--gold">
    <div class="bx-stat__icon"><i class="material-icons">group</i></div>
    <div class="bx-stat__body">
      <span class="bx-stat__num"><?= fa_number(number_format($userStats->total_count ?? 0)) ?></span>
      <span class="bx-stat__lbl">کل کاربران</span>
    </div>
  </div>
  <div class="bx-stat bx-stat--green">
    <div class="bx-stat__icon"><i class="material-icons">check_circle</i></div>
    <div class="bx-stat__body">
      <span class="bx-stat__num"><?= fa_number(number_format($userStats->active_count ?? 0)) ?></span>
      <span class="bx-stat__lbl">فعال</span>
    </div>
  </div>
  <div class="bx-stat bx-stat--orange">
    <div class="bx-stat__icon"><i class="material-icons">pause_circle</i></div>
    <div class="bx-stat__body">
      <span class="bx-stat__num"><?= fa_number(number_format($userStats->suspended_count ?? 0)) ?></span>
      <span class="bx-stat__lbl">تعلیق شده</span>
    </div>
  </div>
  <div class="bx-stat bx-stat--red">
    <div class="bx-stat__icon"><i class="material-icons">block</i></div>
    <div class="bx-stat__body">
      <span class="bx-stat__num"><?= fa_number(number_format($userStats->banned_count ?? 0)) ?></span>
      <span class="bx-stat__lbl">بن شده</span>
    </div>
  </div>
</div>

<!-- ══ FILTER ══ -->
<form method="GET" action="<?= url('/admin/users') ?>">
<div class="bx-filter-bar">
  <div class="bx-filter-bar__fields">
    <div class="bx-filter-bar__search">
      <i class="material-icons">search</i>
      <input type="text" name="search" placeholder="جستجو نام، ایمیل، موبایل..." value="<?= e($search) ?>">
    </div>
    <select name="role" class="bx-filter-bar__select">
      <option value="">همه نقش‌ها</option>
      <option value="user"    <?= $roleFilter==='user'?'selected':'' ?>>کاربر عادی</option>
      <option value="support" <?= $roleFilter==='support'?'selected':'' ?>>پشتیبان</option>
      <option value="admin"   <?= $roleFilter==='admin'?'selected':'' ?>>مدیر</option>
    </select>
    <select name="status" class="bx-filter-bar__select">
      <option value="">همه وضعیت‌ها</option>
      <option value="active"    <?= $statusFilter==='active'?'selected':'' ?>>فعال</option>
      <option value="inactive"  <?= $statusFilter==='inactive'?'selected':'' ?>>غیرفعال</option>
      <option value="suspended" <?= $statusFilter==='suspended'?'selected':'' ?>>تعلیق</option>
      <option value="banned"    <?= $statusFilter==='banned'?'selected':'' ?>>بن شده</option>
    </select>
  </div>
  <div class="bx-filter-bar__actions">
    <button type="submit" class="bx-btn bx-btn--primary bx-btn--sm"><i class="material-icons">filter_list</i>فیلتر</button>
    <?php if ($search || $roleFilter || $statusFilter): ?>
    <a href="<?= url('/admin/users') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">close</i>پاک</a>
    <?php endif; ?>
  </div>
  <span class="bx-filter-bar__count">نمایش <?= count($users ?? []) ?> از <?= fa_number(number_format($total ?? 0)) ?></span>
</div>
</form>

<!-- ══ DATA TABLE ══ -->
<div class="bx-table-card">
  <div class="bx-table-card__header">
    <h3><i class="material-icons">list</i>لیست کاربران</h3>
  </div>
  <div class="bx-table-wrap">
    <table class="bx-table">
      <thead>
        <tr>
          <th>#</th>
          <?= $sortHeader('full_name', 'کاربر') ?>
          <?= $sortHeader('mobile', 'موبایل') ?>
          <?= $sortHeader('role', 'نقش') ?>
          <?= $sortHeader('status', 'وضعیت') ?>
          <th>موجودی کیف پول</th>
          <?= $sortHeader('created_at', 'تاریخ عضویت') ?>
          <?= $sortHeader('last_login', 'آخرین ورود') ?>
          <th>عملیات</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($users)): ?>
        <tr>
          <td colspan="9">
            <div class="bx-empty"><i class="material-icons">person_search</i><p>هیچ کاربری یافت نشد</p></div>
          </td>
        </tr>
      <?php else: ?>
        <?php foreach ($users as $u): $rowNum++; $g = $gradients[$u->id % count($gradients)]; ?>
        <tr>
          <td class="bx-td-num"><?= $rowNum ?></td>
          <td>
            <div class="bx-user-cell">
              <div class="bx-user-avatar"><?= e(initial_letter($u->full_name ?? null)) ?></div>
              <div class="bx-user-info">
                <?php /* FIX-R16B (ITEM 9): پرچم کشور کنار نام کاربر — اولویت با
                   country_flag ذخیره‌شده (SELECT * شامل ستونِ مایگریشن 2026_09_20_0004
                   هست)؛ خالی/نامشخص → helper 16-A روی country_code؛ آن هم نامشخص → 🌐 */ ?>
                <strong><span class="bx-user-flag" title="کشور: <?= e($u->country_code ?? 'نامشخص') ?>"><?php
                  $r16bFlag = trim((string)($u->country_flag ?? ''));
                  if ($r16bFlag === '') {
                      $r16bFlag = function_exists('country_flag_emoji') ? country_flag_emoji($u->country_code ?? null) : '🌐';
                  }
                  echo e($r16bFlag);
                ?></span><?= e($u->full_name ?? '-') ?></strong>
                <small><?= e($u->email ?? '') ?></small>
              </div>
            </div>
          </td>
          <td class="bx-td-mono"><?= e($u->mobile ?? '-') ?></td>
          <td><span class="bx-badge <?= $roleColors[$u->role] ?? 'badge-muted' ?>"><?= $roleNames[$u->role] ?? 'کاربر' ?></span></td>
          <td>
            <div class="bx-status-cell">
              <span class="bx-status-dot bx-status-dot--<?= $u->status ?? 'inactive' ?>"></span>
              <span class="bx-badge <?= $statusColors[$u->status] ?? 'badge-muted' ?>"><?= $statusNames[$u->status] ?? '-' ?></span>
            </div>
          </td>
          <!-- FIX-CY3-A8 (یافتهٔ ۸ بچ CY3): موجودی واقعی از JOIN کیف پول — قبلاً
               users.wallet_balance (ستن ناموجود ⇒ همیشه ۰ جعلی) خوانده می‌شد. -->
          <td class="bx-td-amount bx-td-amount--pos">
            <?= fa_number(number_format((float)($u->wallet_balance_irt ?? 0))) ?> تومان
            <?php if ((float)($u->wallet_balance_usdt ?? 0) > 0): ?>
              <br><span class="text-muted"><?= fa_number(number_format((float)($u->wallet_balance_usdt ?? 0))) ?> تتر</span>
            <?php endif; ?>
          </td>
          <td class="bx-td-date"><?= to_jalali(strtotime($u->created_at ?? 'now'), 'Y/m/d') ?></td>
          <td class="bx-td-date">
            <?= $u->last_login ? to_jalali(strtotime($u->last_login), 'Y/m/d') : '<span class="bx-td-never">هرگز</span>' ?>
          </td>
          <td>
            <div class="bx-action-group">
              <a href="<?= url('/admin/users/'.$u->id.'/edit') ?>" class="bx-action-btn bx-action-btn--edit" data-tip="ویرایش" aria-label="ویرایش کاربر">
                <i class="material-icons">edit</i>
              </a>
              <?php if ($u->status !== 'banned'): ?>
              <button class="bx-action-btn bx-action-btn--danger js-user-ban"
                      data-id="<?= (int)$u->id ?>" data-status="<?= e($u->status) ?>"
                      data-url="<?= url('/admin/users/'.$u->id.'/'.($u->status === 'banned' ? 'unban' : 'ban')) ?>" data-tip="<?= $u->status === 'banned' ? 'رفع بن' : 'بن کردن' ?>" aria-label="<?= $u->status === 'banned' ? 'رفع بن' : 'بن کردن' ?> کاربر">
                <i class="material-icons">block</i>
              </button>
              <?php else: ?>
              <button class="bx-action-btn bx-action-btn--success js-user-ban"
                      data-id="<?= (int)$u->id ?>" data-status="<?= e($u->status) ?>"
                      data-url="<?= url('/admin/users/'.$u->id.'/unban') ?>" data-tip="رفع بن" aria-label="رفع بن کاربر">
                <i class="material-icons">lock_open</i>
              </button>
              <?php endif; ?>
              <?php if ($u->status !== 'suspended'): ?>
              <button class="bx-action-btn bx-action-btn--warn js-user-suspend"
                      data-id="<?= (int)$u->id ?>" data-status="<?= e($u->status) ?>"
                      data-url="<?= url('/admin/users/'.$u->id.'/'.($u->status === 'suspended' ? 'unsuspend' : 'suspend')) ?>" data-tip="<?= $u->status === 'suspended' ? 'رفع تعلیق' : 'تعلیق' ?>" aria-label="<?= $u->status === 'suspended' ? 'رفع تعلیق' : 'تعلیق' ?> کاربر">
                <i class="material-icons">pause_circle</i>
              </button>
              <?php else: ?>
              <button class="bx-action-btn bx-action-btn--success js-user-suspend"
                      data-id="<?= (int)$u->id ?>" data-status="<?= e($u->status) ?>"
                      data-url="<?= url('/admin/users/'.$u->id.'/unsuspend') ?>" data-tip="رفع تعلیق" aria-label="رفع تعلیق کاربر">
                <i class="material-icons">play_circle</i>
              </button>
              <?php endif; ?>
              <?php /* FIX-H28 (2026-09): دکمه حذف — روت POST /admin/users/delete/{id} وجود ندارد؛
                     عملیات تخریبی حذف کاربر باید از صفحه ویرایش کاربر با گارد صریح انجام شود. */ ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php
  /* FIX-R28B: pager دست‌ساز bx-pagination (پنجرهٔ ±۳ با ارقام لاتین و بدون لینک اول/آخر) حذف شد →
     partial مشترک (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی). $pageUrl تعریف‌شدهٔ ابتدای همین ویو (FIX-R16B:
     http_build_query روی کل GET فعلی با جایگزینی page) توسط partial مصرف و RAW چاپ می‌شود —
     خروجی‌اش query-encoded است؛ $currentPage از کنترلر (AdminUserController:81) خوانده می‌شود. */
  $totalPages = (int)($totalPages ?? 1);
  if ($totalPages > 1): ?>
  <div class="bx-table-footer">
    <?php include view_path('partials.pagination'); ?>
  </div>
  <?php endif; ?>
</div>




<?php $content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/usersindex.js') . '"></script>';
include view_path('layouts.admin'); ?>

