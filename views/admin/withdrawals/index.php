<?php
$title = 'مدیریت برداشت‌ها';
ob_start();
?>
<div id="withdrawalsRoot" data-base="<?= url('/admin/withdrawals') ?>"></div>
<?php
$statusFilter   = $status   ?? '';
$currencyFilter = $currency ?? '';
$stMap  = ['pending'=>'badge-warning','processing'=>'badge-info','completed'=>'badge-success','rejected'=>'badge-danger'];
$stLbl  = ['pending'=>'در انتظار','processing'=>'پردازش','completed'=>'تکمیل','rejected'=>'رد شده'];
$gradients = ['linear-gradient(135deg,#5b8af5,#7c3aed)','linear-gradient(135deg,#10b981,#06b6d4)','linear-gradient(135deg,#f59e0b,#ef4444)'];
?>

<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon bx-page-header__icon--orange"><i class="material-icons">account_balance_wallet</i></div>
    <div>
      <h1 class="bx-page-header__title">مدیریت برداشت‌ها</h1>
      <p class="bx-page-header__sub">مجموع <strong><?= fa_number(number_format($total ?? 0)) ?></strong> درخواست</p>
    </div>
  </div>
</div>

<?php if (($summary['pending'] ?? 0) > 0): ?>
<div class="bx-alert bx-alert--orange">
  <i class="material-icons">warning_amber</i>
  <strong><?= $summary['pending'] ?> درخواست برداشت</strong>&nbsp;در انتظار تأیید شما است.
  <a href="?status=pending" class="bx-btn bx-btn--warn bx-btn--sm">مشاهده</a>
</div>
<?php endif; ?>

<div class="bx-stats-row">
  <div class="bx-stat bx-stat--orange">
    <div class="bx-stat__icon"><i class="material-icons">schedule</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($summary['pending'] ?? 0)) ?></span><span class="bx-stat__lbl">در انتظار</span></div>
  </div>
  <div class="bx-stat bx-stat--blue">
    <div class="bx-stat__icon"><i class="material-icons">autorenew</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($summary['processing'] ?? 0)) ?></span><span class="bx-stat__lbl">پردازش</span></div>
  </div>
  <div class="bx-stat bx-stat--green">
    <div class="bx-stat__icon"><i class="material-icons">check_circle</i></div>
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format($summary['completed'] ?? 0)) ?></span><span class="bx-stat__lbl">تکمیل شده</span></div>
  </div>
  <div class="bx-stat bx-stat--gold">
    <div class="bx-stat__icon"><i class="material-icons">payments</i></div>
    <!-- FIX-CYB (بچ تومان): مجموع پرداخت per-currency — جمع تختِ دو ارز بی‌معنا بود -->
    <div class="bx-stat__body"><span class="bx-stat__num"><?= fa_number(number_format((float)($summary['total_amount_irt'] ?? $summary['total_amount'] ?? 0))) ?></span><span class="bx-stat__lbl">مجموع پرداخت (تومان)<?= (($summary['total_amount_usdt'] ?? 0) > 0) ? ' · ' . fa_number(number_format((float)$summary['total_amount_usdt'], 2)) . ' تتر' : '' ?></span></div>
  </div>
</div>

<?php // FIX-X183 (راند ۴۷): شمارندهٔ صف SLA برداشت — وعده‌دارها و شکست‌خوردگان، همان لحظه ?>
<?php if (($slaCounters['promised'] ?? 0) > 0): ?>
<div class="bx-alert bx-alert--orange" style="display:flex;align-items:center;gap:10px;">
  <i class="material-icons">timer</i>
  <span><strong><?= fa_number((int)($slaCounters['promised'] ?? 0)) ?> درخواست</strong> با وعدهٔ پردازش (withdrawal_sla_minutes) در صف است<?php if (($slaCounters['breached'] ?? 0) > 0): ?> — <strong style="color:#b91c1c;"><?= fa_number((int)($slaCounters['breached'] ?? 0)) ?> مورد از وعدهٔ خود گذشته</strong><?php endif; ?>.</span>
</div>
<?php endif; ?>

<form method="GET" action="<?= url('/admin/withdrawals') ?>">
<div class="bx-filter-bar">
  <div class="bx-filter-bar__fields">
    <select name="status" class="bx-filter-bar__select">
      <option value="">همه وضعیت‌ها</option>
      <option value="pending"    <?= $statusFilter==='pending'?'selected':'' ?>>در انتظار</option>
      <option value="processing" <?= $statusFilter==='processing'?'selected':'' ?>>در حال پردازش</option>
      <option value="completed"  <?= $statusFilter==='completed'?'selected':'' ?>>تکمیل شده</option>
      <option value="rejected"   <?= $statusFilter==='rejected'?'selected':'' ?>>رد شده</option>
    </select>
    <select name="currency" class="bx-filter-bar__select">
      <option value="">همه ارزها</option>
      <option value="irt"  <?= $currencyFilter==='irt'?'selected':'' ?>>تومان (IRT)</option>
      <option value="usdt" <?= $currencyFilter==='usdt'?'selected':'' ?>>تتر (USDT)</option>
    </select>
  </div>
  <div class="bx-filter-bar__actions">
    <button type="submit" class="bx-btn bx-btn--primary bx-btn--sm"><i class="material-icons">filter_list</i>فیلتر</button>
    <?php if ($statusFilter || $currencyFilter): ?>
    <a href="<?= url('/admin/withdrawals') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">close</i>پاک</a>
    <?php endif; ?>
  </div>
</div>
</form>

<div class="bx-table-card">
  <div class="bx-table-card__header">
    <h3><i class="material-icons">list</i>لیست درخواست‌ها</h3>
  </div>
  <div class="bx-table-wrap">
    <table class="bx-table" data-sortable>
      <thead>
        <tr>
          <th>#</th>
          <th>کاربر</th>
          <th>مبلغ</th>
          <th>ارز</th>
          <th>روش</th>
          <th>وضعیت</th>
          <th>تاریخ</th>
          <th data-no-sort>عملیات</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($withdrawals)): ?>
        <tr><td colspan="8"><div class="bx-empty"><i class="material-icons">account_balance_wallet</i><p>هیچ درخواستی یافت نشد</p></div></td></tr>
      <?php else: ?>
        <?php foreach ($withdrawals as $w):
          $g = $gradients[$w->user_id % 3];
        ?>
        <tr>
          <td><code>#<?= e($w->id) ?></code></td>
          <td>
            <div class="bx-user-cell">
              <div class="bx-user-avatar"><?= e(initial_letter($w->full_name ?? null)) ?></div>
              <div class="bx-user-info">
                <strong><?= e($w->full_name ?? '-') ?></strong>
                <small><?= e($w->user_email ?? '') ?></small>
                <?php if (in_array((int)($w->user_id ?? 0), $boostedUserIds ?? [], true)): ?>
                  <span class="bx-badge badge-danger" title="این درخواست با بوستِ پشتیبانی به صدر صف آمده است (FIX-X117)">بوست فعال</span>
                <?php endif; ?>
              </div>
            </div>
          </td>
          <?php /* FIX-S34-B14-F05: دقت ارزآگاه — USDT بدون اعشار گرد می‌شد (۱٬۰۰۰٫۷۵ → ۱٬۰۰۱) و تصمیم پرداخت دستی را گمراه می‌کرد */ ?>
          <td class="bx-td-amount bx-td-amount--neg"><?php $wdAmt = (float)($w->amount ?? 0); $wdDec = strtolower($w->currency ?? '') === 'usdt' ? 4 : 0; $wdFmt = number_format($wdAmt, $wdDec, '.', ','); echo fa_number(rtrim(rtrim($wdFmt, '0'), '.')) ?></td>
          <td><span class="bx-badge <?= strtolower($w->currency??'')==='usdt'?'badge-info':'badge-primary' ?>"><?= strtoupper($w->currency ?? 'IRT') ?></span></td>
          <td ><?= e($w->method ?? '—') ?></td>
          <td>
            <div class="bx-status-cell">
              <span class="bx-status-dot bx-status-dot--<?= $w->status==='completed'?'active':($w->status==='rejected'?'banned':'suspended') ?>"></span>
              <span class="bx-badge <?= $stMap[$w->status] ?? 'badge-muted' ?>"><?= e($stLbl[$w->status] ?? (string)$w->status) ?></span>
              <?php // FIX-X183 (راند ۴۷): وعدهٔ SLA هر ردیف — الگوی KYC/X165 ?>
              <?php if (($w->sla_remaining_minutes ?? null) !== null): ?>
                <br><span class="bx-badge <?= !empty($w->sla_breached) ? 'badge-danger' : 'badge-warning' ?>" title="وعدهٔ پردازش مُهرشده در لحظهٔ ثبت درخواست (FIX-X183)">⏳ <?= fa_number(max(0, (int)$w->sla_remaining_minutes)) ?> دقیقه تا پایان وعده<?= !empty($w->sla_breached) ? ' — شکست ✗' : '' ?></span>
              <?php elseif (($w->sla_response_minutes ?? null) !== null): ?>
                <br><span class="bx-badge <?= ((int)$w->sla_response_minutes <= (int)($w->sla_promised_minutes ?? 0)) ? 'badge-success' : 'badge-danger' ?>" title="زمان واقعی پردازش در برابر وعدهٔ مُهرشده (FIX-X183)">پردازش در <?= fa_number(max(0, (int)$w->sla_response_minutes)) ?> دقیقه <?= ((int)$w->sla_response_minutes <= (int)($w->sla_promised_minutes ?? 0)) ? '✓' : '✗' ?></span>
              <?php endif; ?>
            </div>
          </td>
          <td class="bx-td-date"><?= jdate('Y/m/d H:i', strtotime($w->created_at ?? 'now')) ?></td>
          <td>
            <div class="bx-action-group">
              <?php /* FIX-R15B (H-29): /admin/withdrawals/{id} روت ندارد (404)؛ مسیر واقعی بررسی GET /admin/withdrawals/review?id= است */ ?>
              <a href="<?= url('/admin/withdrawals/review') ?>?id=<?= (int)$w->id ?>" class="bx-action-btn bx-action-btn--view" data-tip="بررسی" aria-label="بررسی درخواست برداشت">
                <i class="material-icons">visibility</i>
              </a>
              <?php if ($w->status === 'pending'): ?>
              <button class="bx-action-btn bx-action-btn--success js-w-approve" data-id="<?= e($w->id) ?>" data-tip="تأیید سریع" aria-label="تأیید سریع درخواست">
                <i class="material-icons">check</i>
              </button>
              <button class="bx-action-btn bx-action-btn--danger js-w-reject" data-id="<?= e($w->id) ?>" data-tip="رد" aria-label="رد درخواست">
                <i class="material-icons">close</i>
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
  <?php if (($totalPages ?? 1) > 1): $currentPage = (int)($currentPage ?? 1); $totalPages = (int)$totalPages; /* FIX-R24: cap حذف شد؛ partial مشترک با پنجرهٔ ±۳ و حفظ فیلترهای GET */ include view_path('partials.pagination'); endif; ?>
</div>



<?php $content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/withdrawals.js') . '"></script>';
include view_path('layouts.admin'); ?>

