<?php
$title = 'مدیریت تیکت‌ها';
ob_start();
$filters        = $filters ?? [];
$statusFilter   = (string)($filters['status']   ?? $status ?? '');
$priorityFilter = (string)($filters['priority'] ?? $priority ?? '');
$stMap  = ['open'=>'badge-success','pending'=>'badge-warning','answered'=>'badge-info','in_progress'=>'badge-info','on_hold'=>'badge-muted','closed'=>'badge-muted','resolved'=>'badge-success']; // 🛡️ FIX-S30-17 (R75): برچسب وضعیت‌های واقعی enum — answered/on_hold قبلاً برچسب نداشتند
$stLbl  = ['open'=>'باز','pending'=>'در انتظار','answered'=>'پاسخ داده شد','in_progress'=>'در جریان','on_hold'=>'معلق','closed'=>'بسته','resolved'=>'حل شده'];
$prMap  = ['low'=>'badge-muted','normal'=>'badge-info','high'=>'badge-warning','urgent'=>'badge-danger'];
$prLbl  = ['low'=>'کم','normal'=>'معمولی','high'=>'زیاد','urgent'=>'فوری'];
$gradients = ['linear-gradient(135deg,#5b8af5,#7c3aed)','linear-gradient(135deg,#10b981,#06b6d4)','linear-gradient(135deg,#f59e0b,#ef4444)'];
?>

<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--blue"><i class="material-icons">support_agent</i></div>
    <div>
      <h1 class="bx-page-header__title">مدیریت تیکت‌ها</h1>
      <p class="bx-page-header__sub">مجموع <strong><?= fa_number(number_format($total ?? 0)) ?></strong> تیکت</p>
    </div>
  </div>
</div>

<div class="bx-stats-row">
  <div class="bx-stat bx-stat--orange">
    <div class="bx-stat__icon"><i class="material-icons">inbox</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['open'] ?? 0)) ?></span><span class="bx-stat__lbl">باز</span></div>
  </div>
  <div class="bx-stat bx-stat--gold">
    <div class="bx-stat__icon"><i class="material-icons">pending</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['pending'] ?? 0)) ?></span><span class="bx-stat__lbl">در انتظار</span></div>
  </div>
  <div class="bx-stat bx-stat--blue">
    <div class="bx-stat__icon"><i class="material-icons">sync</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['in_progress'] ?? 0)) ?></span><span class="bx-stat__lbl">در جریان</span></div>
  </div>
  <div class="bx-stat bx-stat--green">
    <div class="bx-stat__icon"><i class="material-icons">check_circle</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($stats['resolved'] ?? 0)) ?></span><span class="bx-stat__lbl">حل شده</span></div>
  </div>
</div>

<form method="GET" action="<?= url('/admin/tickets') ?>">
<div class="bx-filter-bar">
  <div class="bx-filter-bar__fields">
    <select name="status" class="bx-filter-bar__select">
      <option value="">همه وضعیت‌ها</option>
      <option value="open"        <?= $statusFilter==='open'?'selected':'' ?>>باز</option>
      <option value="pending"     <?= $statusFilter==='pending'?'selected':'' ?>>در انتظار</option>
      <option value="in_progress" <?= $statusFilter==='in_progress'?'selected':'' ?>>در جریان</option>
      <option value="answered"    <?= $statusFilter==='answered'?'selected':'' ?>>پاسخ داده شد</option>
      <option value="on_hold"     <?= $statusFilter==='on_hold'?'selected':'' ?>>معلق</option>
      <option value="closed"      <?= $statusFilter==='closed'?'selected':'' ?>>بسته</option>
      <?php /* 🛡️ FIX-T30-19: گزینهٔ «حل شده» حذف شد — وضعیت resolved در enum جدول
         وجود ندارد؛ فیلتر همیشه خالی بود. معادل عملی آن «بسته» است. */ ?>
    </select>
    <select name="priority" class="bx-filter-bar__select">
      <option value="">همه اولویت‌ها</option>
      <option value="low"    <?= $priorityFilter==='low'?'selected':'' ?>>کم</option>
      <option value="normal" <?= $priorityFilter==='normal'?'selected':'' ?>>معمولی</option>
      <option value="high"   <?= $priorityFilter==='high'?'selected':'' ?>>زیاد</option>
      <option value="urgent" <?= $priorityFilter==='urgent'?'selected':'' ?>>فوری</option>
    </select>
  </div>
  <?php /* 🛡️ FIX-T30-18: فیلتر دسته (categories از کنترلر موجود بود ولی ورودی نداشت) */ ?>
  <select name="category_id" class="bx-filter-bar__select">
    <option value="">همه دسته‌ها</option>
    <?php foreach (($categories ?? []) as $cat): ?>
      <option value="<?= (int)$cat->id ?>" <?= (($filters['category_id'] ?? '') != '' && (int)($filters['category_id'] ?? 0) === (int)$cat->id) ? 'selected' : '' ?>><?= e($cat->name ?? '') ?></option>
    <?php endforeach; ?>
  </select>
  <?php /* 🛡️ FIX-T30-18: فیلتر مسئول (assigned_to در کوئری موجود بود ولی ورودی نداشت) */ ?>
  <input type="number" min="0" name="assigned_to" class="bx-filter-bar__select" style="width:120px" placeholder="شناسهٔ مسئول" value="<?= e((string)($filters['assigned_to'] ?? '')) ?>">
  <?php /* 🛡️ FIX-T30-18: ورودی جستجو — کنترلر/سرویس search را کامل پشتیبانی می‌کرد ولی فرم ورودی نداشت */ ?>
  <input type="text" name="search" class="bx-filter-bar__select" style="width:200px" placeholder="جستجوی موضوع/متن…" value="<?= e((string)($search ?? '')) ?>">
  <div class="bx-filter-bar__actions">
    <button type="submit" class="bx-btn bx-btn--primary bx-btn--sm"><i class="material-icons">filter_list</i>فیلتر</button>
    <?php if ($statusFilter || $priorityFilter || ($filters['category_id'] ?? '') !== '' || ($filters['assigned_to'] ?? '') !== '' || (string)($search ?? '') !== ''): ?>
    <a href="<?= url('/admin/tickets') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">close</i>پاک</a>
    <?php endif; ?>
  </div>
</div>
</form>

<div class="bx-table-card">
  <div class="bx-table-card__header"><h3><i class="material-icons">list</i>لیست تیکت‌ها</h3></div>
  <div class="bx-table-wrap">
    <table class="bx-table">
      <thead>
        <tr>
          <th>#</th>
          <th>موضوع</th>
          <th>کاربر</th>
          <th>دسته</th>
          <th>اولویت</th>
          <th>وضعیت</th>
          <th>آخرین پیام</th>
          <th>عملیات</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($tickets)): ?>
        <tr><td colspan="8"><div class="bx-empty"><i class="material-icons">support_agent</i><p>هیچ تیکتی یافت نشد</p></div></td></tr>
      <?php else: ?>
        <?php foreach ($tickets as $t):
          $g = $gradients[$t->user_id % 3];
          $isUrgent = ($t->priority ?? '') === 'urgent';
        ?>
        <tr <?= $isUrgent ? '' : '' ?>>
          <td><code>#<?= e($t->id) ?></code></td>
          <td>
            <div >
              <a href="<?= url('/admin/tickets/show/'.$t->id) ?>" class="aggr-cleaned" title="<?= e($t->subject ?? '') /* 🛡️ FIX-T30-09: خام در ذخیره + e() در خروجی */ ?>">
                <?= e($t->subject ?? '—') ?>
              </a>
              <?php if (!empty($t->last_message_preview)): ?>
              <small ><?= e(mb_substr($t->last_message_preview, 0, 40, 'UTF-8')) ?>…</small>
              <?php endif; ?>
            </div>
          </td>
          <td>
            <div class="bx-user-cell">
              <div class="bx-user-avatar"><?= e(initial_letter($t->user_name ?? null)) ?></div>
              <span ><?= e($t->user_name ?? '-') ?></span>
              <?php if (in_array((int)($t->user_id ?? 0), $boostedUserIds ?? [], true)): ?>
                <span class="bx-badge badge-danger" title="این تیکت با بوستِ پشتیبانی به صدر صف آمده است (FIX-X117)">بوست فعال</span>
              <?php endif; ?>
              <?php // FIX-X125: سنجش SLA — شفافیت وعدهٔ بوست در برابر عملکرد واقعی ?>
              <?php if (($t->sla_remaining_minutes ?? null) !== null): ?>
                <?php if ($t->sla_remaining_minutes > 0): ?>
                  <span class="bx-badge badge-warning" title="زمان باقی‌ماندهٔ وعدهٔ SLA بوست: پاسخ در کمتر از <?= (int) $t->sla_promised_minutes ?> دقیقه (FIX-X125)">⏳ <?= fa_number((int) $t->sla_remaining_minutes) ?> دقیقه تا پایان وعده</span>
                <?php else: ?>
                  <span class="bx-badge badge-danger" title="مهلت وعدهٔ SLA بوست گذشته و هنوز پاسخی ثبت نشده (FIX-X125)">وعدهٔ SLA گذشته</span>
                <?php endif; ?>
              <?php elseif (($t->sla_first_response_minutes ?? null) !== null && (int) $t->sla_first_response_minutes >= 0): ?>
                <span class="bx-badge <?= ((int) $t->sla_first_response_minutes <= (int) $t->sla_promised_minutes) ? 'badge-success' : 'badge-warning' ?>" title="اولین پاسخ ادمین در برابر وعدهٔ <?= (int) $t->sla_promised_minutes ?> دقیقه‌ای (FIX-X125)">پاسخ در <?= fa_number((int) $t->sla_first_response_minutes) ?> دقیقه <?= ((int) $t->sla_first_response_minutes <= (int) $t->sla_promised_minutes) ? '✓' : '✗' ?></span>
              <?php endif; ?>
            </div>
          </td>
          <td ><?= e($t->category_name ?? '—') ?></td>
          <td><span class="bx-badge <?= $prMap[$t->priority ?? 'normal'] ?? 'badge-muted' ?>"><?= $prLbl[$t->priority ?? 'normal'] ?? '—' ?></span></td>
          <td><span class="bx-badge <?= $stMap[$t->status ?? ''] ?? 'badge-muted' ?>"><?= e($stLbl[$t->status ?? ''] ?? (string)$t->status) ?></span></td>
          <td class="bx-td-date"><?= to_jalali($t->updated_at ?? $t->created_at ?? '') ?></td>
          <td>
            <div class="bx-action-group">
              <a href="<?= url('/admin/tickets/show/'.$t->id) ?>" class="bx-action-btn bx-action-btn--view" title="مشاهده و پاسخ">
                <i class="material-icons">open_in_new</i>
              </a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if (($totalPages ?? 1) > 1): $currentPage = (int)($currentPage ?? 1); $totalPages = (int)$totalPages; /* FIX-R24: cap حذف شد؛ partial مشترک با پنجرهٔ ±۳ و حفظ فیلترهای GET */ include view_path('partials.pagination'); endif; ?>
</div>

<?php $content = ob_get_clean();
include view_path('layouts.admin'); ?>
