<?php
$title = 'بررسی احراز هویت (KYC)';
ob_start();
?>
<div id="kycRoot" data-verify-base="<?= url('/admin/kyc/verify') ?>" data-reject-base="<?= url('/admin/kyc/reject') ?>" data-list-url="<?= url('/admin/kyc') ?>"></div>
<?php
// FIX-R15B (Low-28): قبلاً اینجا با e() پیش-انکود می‌شد و در input دوباره e() می‌شد →
// دابل-انکود (مثلاً ' → &#039;). مقدار خام نگه داشته می‌شود؛ escaping فقط در خروجی (e()).
$statusFilter = $statusFilter ?? ($status ?? ($_GET['status'] ?? ''));
$searchFilter = $searchFilter ?? ($search ?? ($_GET['search'] ?? ''));
// 🔒 FIX-KYC-ENUM: نقشه‌های محلی $statusColors/$statusNames حذف شد — منبع واحد
// KycStatus از طریق هلپر نمایشی (5 وضعیت شامل expired؛ قبلاً رکورد منقضی
// badge خنثی + status خام انگلیسی چاپ می‌شد). مقادیر حلقهٔ فیلتر هم از
// labelsMap() می‌آید تا افزودن وضعیت آینده خودکار هم‌راستا شود.
$docTypes     = ['national_id'=>'کارت ملی','passport'=>'پاسپورت','driving_license'=>'گواهینامه'];
$gradients    = ['linear-gradient(135deg,#5b8af5,#7c3aed)','linear-gradient(135deg,#10b981,#06b6d4)','linear-gradient(135deg,#f59e0b,#ef4444)'];
?>

<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--blue"><i class="material-icons">verified_user</i></div>
    <div>
      <h1 class="bx-page-header__title">احراز هویت (KYC)</h1>
      <p class="bx-page-header__sub">بررسی و تأیید مدارک کاربران</p>
    </div>
  </div>
</div>

<div class="bx-stats-row">
  <div class="bx-stat bx-stat--orange">
    <div class="bx-stat__icon"><i class="material-icons">schedule</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['pending'] ?? 0)) ?></span><span class="bx-stat__lbl"><?= \App\Enums\KycStatus::Pending->label() ?></span></div>
  </div>
  <div class="bx-stat bx-stat--blue">
    <div class="bx-stat__icon"><i class="material-icons">pending</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['under_review'] ?? 0)) ?></span><span class="bx-stat__lbl"><?= \App\Enums\KycStatus::UnderReview->label() ?></span></div>
  </div>
  <div class="bx-stat bx-stat--green">
    <div class="bx-stat__icon"><i class="material-icons">verified_user</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['verified'] ?? 0)) ?></span><span class="bx-stat__lbl"><?= \App\Enums\KycStatus::Verified->label() ?></span></div>
  </div>
  <div class="bx-stat bx-stat--red">
    <div class="bx-stat__icon"><i class="material-icons">cancel</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['rejected'] ?? 0)) ?></span><span class="bx-stat__lbl"><?= \App\Enums\KycStatus::Rejected->label() ?></span></div>
  </div>
  <?php // FIX-KYC-ENUM (INFO بازبین R7): کارت آمار «منقضی» — شمارش از getStatsByStatus
        // که اکنون کلید expired را برمی‌گرداند (قبلاً گارد isset آن را دور می‌ریخت) ?>
  <?php if (($stats['expired'] ?? 0) > 0): ?>
  <div class="bx-stat bx-stat--gray">
    <div class="bx-stat__icon"><i class="material-icons">event_busy</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['expired'] ?? 0)) ?></span><span class="bx-stat__lbl">منقضی شده</span></div>
  </div>
  <?php endif; ?>
  <?php // FIX-X167: شمارندهٔ صف SLA — وعده‌دارها و شکست‌خوردگان، همان لحظه ?>
  <?php if (($slaCounters['promised'] ?? 0) > 0 || ($slaCounters['breached'] ?? 0) > 0): ?>
  <div class="bx-stat bx-stat--blue">
    <div class="bx-stat__icon"><i class="material-icons">timer</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number((int)($slaCounters['promised'] ?? 0)) ?></span><span class="bx-stat__lbl">وعدهٔ بررسی فوری</span></div>
  </div>
  <div class="bx-stat bx-stat--orange">
    <div class="bx-stat__icon"><i class="material-icons">timer_off</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number((int)($slaCounters['breached'] ?? 0)) ?></span><span class="bx-stat__lbl">شکست وعده</span></div>
  </div>
  <?php endif; ?>
</div>

<?php if (($stats['pending'] ?? 0) > 0): ?>
<div class="bx-alert bx-alert--orange">
  <i class="material-icons">how_to_reg</i>
  <span><strong><?= $stats['pending'] ?> درخواست KYC</strong> منتظر بررسی شماست.</span>
  <a href="?status=pending" class="bx-btn bx-btn--warn bx-btn--sm">بررسی کن</a>
</div>
<?php endif; ?>

<?php // FIX-X167: نوار شمارندهٔ صف وعده — وعده‌دار و شکست‌خورده، یک نگاه ?>
<?php if (($slaCounters['promised'] ?? 0) > 0): ?>
<div class="bx-alert bx-alert--orange">
  <i class="material-icons">timer</i>
  <span><strong><?= fa_number((int)$slaCounters['promised']) ?> درخواست</strong> با وعدهٔ بررسی فوری (kyc_express_minutes) در صف است<?php if (($slaCounters['breached'] ?? 0) > 0): ?> — <strong style="color:#b91c1c;"><?= fa_number((int)$slaCounters['breached']) ?> مورد از وعدهٔ خود گذشته</strong><?php endif; ?>.</span>
</div>
<?php endif; ?>

<form method="GET" action="<?= url('/admin/kyc') ?>">
<div class="bx-filter-bar">
  <div class="bx-filter-bar__fields">
    <div class="bx-filter-bar__search">
      <i class="material-icons">search</i>
      <input type="text" name="search" placeholder="نام کاربر، کد ملی..." value="<?= e($searchFilter) ?>">
    </div>
    <select name="status" class="bx-filter-bar__select">
      <option value="">همه وضعیت‌ها</option>
      <?php // FIX-KYC-ENUM: گزینه‌های فیلتر از labelsMap() — expired اضافه شد (قبلاً رکورد منقضی قابل فیلتر نبود) ?>
      <?php foreach (\App\Enums\KycStatus::labelsMap() as $optValue => $optLabel): ?>
      <option value="<?= e($optValue) ?>" <?= $statusFilter===$optValue?'selected':'' ?>><?= e($optLabel) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="bx-filter-bar__actions">
    <button type="submit" class="bx-btn bx-btn--primary bx-btn--sm"><i class="material-icons">search</i>جستجو</button>
    <?php if ($statusFilter || !empty($searchFilter)): ?>
    <a href="<?= url('/admin/kyc') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">close</i>پاک</a>
    <?php endif; ?>
  </div>
  <span class="bx-filter-bar__count"><?= fa_number(number_format(count($kycs ?? []))) ?> مورد</span>
</div>
</form>

<div class="bx-table-card">
  <div class="bx-table-card__header"><h3><i class="material-icons">badge</i>لیست درخواست‌های KYC</h3></div>
  <div class="bx-table-wrap">
    <table class="bx-table">
      <thead>
        <tr>
          <th>#</th>
          <th>کاربر</th>
          <th>نام قانونی</th>
          <th>کد ملی</th>
          <th>نوع مدرک</th>
          <th>تاریخ</th>
          <th>وضعیت</th>
          <th>عملیات</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($kycs)): ?>
        <tr><td colspan="8"><div class="bx-empty"><i class="material-icons">how_to_reg</i><p>هیچ درخواستی یافت نشد</p></div></td></tr>
      <?php else: ?>
        <?php foreach ($kycs as $v):
          $g = $gradients[$v->user_id % 3];
        ?>
        <tr>
          <td class="bx-td-num">#<?= e($v->id) ?></td>
          <td>
            <div class="bx-user-cell">
              <?php $kycUserName = $v->full_name ?? trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? '')) ?: ($v->email ?? ''); ?>
              <div class="bx-user-avatar"><?= e(initial_letter($kycUserName)) ?></div>
              <div class="bx-user-info">
                <strong><?= e($kycUserName !== '' ? $kycUserName : '-') ?></strong>
                <small><?= e($v->email ?? '') ?></small>
                <?php if (in_array((int)($v->user_id ?? 0), $boostedUserIds ?? [], true)): ?>
                  <span class="bx-badge badge-danger" title="این درخواست با بوستِ پشتیبانی به صدر صف آمده است (FIX-X117)">بوست فعال</span>
                <?php endif; ?>
              </div>
            </div>
          </td>
          <!-- FIX-KYC-ENCRYPTED-LIST: legal_name ستون جدول نیست؛ نام واقعی کاربر از JOIN نمایش داده می‌شود -->
          <td ><?= e(trim(($v->full_name ?? '') !== '' ? $v->full_name : trim((($v->first_name ?? '') . ' ' . ($v->last_name ?? ''))))) ?: '—' ?></td>
          <td><code dir="ltr"><?= e($v->national_code ?? '-') ?></code> <small style="opacity:.6;">(ماسک‌شده)</small></td>
          <td><span class="bx-badge badge-muted"><?= $docTypes[$v->document_type ?? ''] ?? '-' ?></span></td>
          <td class="bx-td-date"><?= jdate('Y/m/d H:i', strtotime($v->created_at ?? 'now')) ?></td>
          <td>
            <span class="bx-badge <?= kyc_status_badge($v->status ?? null) ?>"><?= kyc_status_label($v->status ?? null) ?></span>
            <?php // FIX-X165/X167: نشان زندهٔ وعدهٔ بررسی فوری — الگوی صف تیکت (X125) ?>
            <?php if (($v->sla_remaining_minutes ?? null) !== null): ?>
              <br><span class="bx-badge <?= !empty($v->sla_breached) ? 'badge-danger' : 'badge-warning' ?>" title="وعدهٔ بررسی فوری ثبت‌شده در لحظهٔ ارسال (FIX-X165)">⏳ <?= fa_number(max(0, (int)$v->sla_remaining_minutes)) ?> دقیقه تا پایان وعده<?= !empty($v->sla_breached) ? ' — شکست ✗' : '' ?></span>
            <?php elseif (($v->sla_response_minutes ?? null) !== null): ?>
              <br><span class="bx-badge <?= ((int)$v->sla_response_minutes <= (int)($v->sla_promised_minutes ?? 0)) ? 'badge-success' : 'badge-danger' ?>" title="زمان واقعی پاسخ در برابر وعدهٔ مُهرشده (FIX-X165)">پاسخ در <?= fa_number(max(0, (int)$v->sla_response_minutes)) ?> دقیقه <?= ((int)$v->sla_response_minutes <= (int)($v->sla_promised_minutes ?? 0)) ? '✓' : '✗' ?></span>
            <?php endif; ?>
          </td>
          <td>
            <div class="bx-action-group">
              <?php /* FIX-R15B (M#3): /admin/kyc/{id} روت ندارد؛ مسیر واقعی /admin/kyc/review/{id} است */ ?>
              <a href="<?= url('/admin/kyc/review/'.$v->id) ?>" class="bx-action-btn bx-action-btn--view" title="بررسی مدارک">
                <i class="material-icons">visibility</i>
              </a>
              <?php /* 🛡️ FIX-M10-H5R (گزارش جامع M10): دکمه‌های مستقیمِ verify/reject از
                     فهرست حذف شدند — تصمیمِ نهایی فقط از صفحهٔ بررسی (با قفلِ ادمین +
                     گیتِ مدارک) معتبر است؛ بدونِ lock اکنون سرویس با پیامِ راهنما رد می‌کند. */ ?>
              <?php if (in_array($v->status, ['pending','under_review'])): ?>
              <a href="<?= url('/admin/kyc/review/'.$v->id) ?>" class="bx-action-btn bx-action-btn--success" title="شروع بررسی و تصمیم‌گیری">
                <i class="material-icons">gavel</i>
              </a>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php
  /* FIX-R27B: کلاه min($totalPages,10) حذف شد (صفحات ۱۱+ دست‌نیافتنی بودند) → partial مشترک
     (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی). فیلترهای status/search توسط fallback خودِ partial
     از GET فعلی (http_build_query) حفظ می‌شوند؛ $currentPage از کنترلر خوانده می‌شود. */
  $totalPages = (int)($totalPages ?? 1);
  if ($totalPages > 1): ?>
  <div class="bx-table-footer">
    <?php include view_path('partials.pagination'); ?>
  </div>
  <?php endif; ?>
</div>



<?php $content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/kyc.js') . '"></script>';
include view_path('layouts.admin'); ?>

