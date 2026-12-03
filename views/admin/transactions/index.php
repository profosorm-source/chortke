<?php
$title = 'تراکنش‌های مالی';
ob_start();
$statusFilter   = $status   ?? '';
$typeFilter     = $type     ?? '';
$currencyFilter = $currency ?? '';
$statusColors = ['pending'=>'badge-warning','processing'=>'badge-info','completed'=>'badge-success','failed'=>'badge-danger','cancelled'=>'badge-muted'];
$statusNames  = ['pending'=>'در انتظار','processing'=>'پردازش','completed'=>'تکمیل','failed'=>'ناموفق','cancelled'=>'لغو'];
$typeColors   = ['deposit'=>'badge-success','withdraw'=>'badge-danger','transfer'=>'badge-info','commission'=>'badge-primary','task_reward'=>'badge-purple','penalty'=>'badge-danger'];
$typeNames    = ['deposit'=>'واریز','withdraw'=>'برداشت','transfer'=>'انتقال','commission'=>'کمیسیون','task_reward'=>'پاداش','penalty'=>'جریمه'];
$gradients    = ['linear-gradient(135deg,#5b8af5,#7c3aed)','linear-gradient(135deg,#10b981,#06b6d4)','linear-gradient(135deg,#f59e0b,#ef4444)'];
/** FIX-R16B (ITEM 7): مرتب‌سازی سمت سرور — این جدول دیگر data-sortable (کلاینت‌ساید) نیست */
$sort = (string)($sort ?? '');
$dir  = (string)($dir ?? '');

// FIX-R16B (ITEM 7): لینک سرستول — همهٔ پارامترهای فعلی (type/status/currency) حفظ،
// sort/dir جایگزین و page ریست می‌شود (مرتب‌سازیِ جدید = صفحهٔ اول).
$sortUrl = function (string $col) use ($sort, $dir): string {
    $q = $_GET;
    $q['sort'] = $col;
    $q['dir']  = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
    unset($q['page']);
    return url('/admin/transactions') . '?' . http_build_query($q);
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
    return url('/admin/transactions') . '?' . http_build_query($q);
};
?>

<div class="bx-page-header">
  <div class="bx-page-header__left">
    <div class="bx-page-header__icon"><i class="material-icons">receipt_long</i></div>
    <div>
      <h1 class="bx-page-header__title">تراکنش‌های مالی</h1>
      <p class="bx-page-header__sub">مجموع <strong><?= fa_number(number_format($total ?? 0)) ?></strong> تراکنش</p>
    </div>
  </div>
  <a href="<?= url('/admin/export/transactions') ?>" class="bx-btn bx-btn--secondary bx-btn--sm">
    <i class="material-icons">file_download</i>خروجی Excel
  </a>
</div>

<form method="GET" action="<?= url('/admin/transactions') ?>">
<div class="bx-filter-bar">
  <div class="bx-filter-bar__fields">
    <label class="sr-only" for="transactionTypeFilter">نوع تراکنش</label>
    <select id="transactionTypeFilter" name="type" class="bx-filter-bar__select">
      <option value="">همه انواع</option>
      <option value="deposit"     <?= $typeFilter==='deposit'?'selected':'' ?>>واریز</option>
      <option value="withdraw"    <?= $typeFilter==='withdraw'?'selected':'' ?>>برداشت</option>
      <option value="transfer"    <?= $typeFilter==='transfer'?'selected':'' ?>>انتقال</option>
      <option value="commission"  <?= $typeFilter==='commission'?'selected':'' ?>>کمیسیون</option>
      <option value="task_reward" <?= $typeFilter==='task_reward'?'selected':'' ?>>پاداش تسک</option>
      <option value="penalty"     <?= $typeFilter==='penalty'?'selected':'' ?>>جریمه</option>
    </select>
    <label class="sr-only" for="transactionStatusFilter">وضعیت تراکنش</label>
    <select id="transactionStatusFilter" name="status" class="bx-filter-bar__select">
      <option value="">همه وضعیت‌ها</option>
      <option value="pending"    <?= $statusFilter==='pending'?'selected':'' ?>>در انتظار</option>
      <option value="processing" <?= $statusFilter==='processing'?'selected':'' ?>>پردازش</option>
      <option value="completed"  <?= $statusFilter==='completed'?'selected':'' ?>>تکمیل</option>
      <option value="failed"     <?= $statusFilter==='failed'?'selected':'' ?>>ناموفق</option>
      <option value="cancelled"  <?= $statusFilter==='cancelled'?'selected':'' ?>>لغو</option>
    </select>
    <label class="sr-only" for="transactionCurrencyFilter">ارز تراکنش</label>
    <select id="transactionCurrencyFilter" name="currency" class="bx-filter-bar__select">
      <option value="">همه ارزها</option>
      <option value="irt"  <?= $currencyFilter==='irt'?'selected':'' ?>>تومان</option>
      <option value="usdt" <?= $currencyFilter==='usdt'?'selected':'' ?>>USDT</option>
    </select>
  </div>
  <div class="bx-filter-bar__actions">
    <button type="submit" class="bx-btn bx-btn--primary bx-btn--sm"><i class="material-icons">filter_list</i>فیلتر</button>
    <?php if ($statusFilter || $typeFilter || $currencyFilter): ?>
    <a href="<?= url('/admin/transactions') ?>" class="bx-btn bx-btn--secondary bx-btn--sm"><i class="material-icons">close</i>پاک</a>
    <?php endif; ?>
  </div>
</div>
</form>

<div class="bx-table-card">
  <div class="bx-table-card__header">
    <h3><i class="material-icons">receipt_long</i>لیست تراکنش‌ها</h3>
  </div>
  <div class="bx-table-wrap">
    <table class="bx-table">
      <thead>
        <tr>
          <?= $sortHeader('id', 'شناسه') ?>
          <?= $sortHeader('user', 'کاربر') ?>
          <?= $sortHeader('type', 'نوع') ?>
          <?= $sortHeader('amount', 'مبلغ') ?>
          <?= $sortHeader('currency', 'ارز') ?>
          <?= $sortHeader('status', 'وضعیت') ?>
          <?= $sortHeader('created_at', 'تاریخ') ?>
          <th>توضیح</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($transactions)): ?>
        <tr><td colspan="8"><div class="bx-empty"><i class="material-icons">receipt_long</i><p>هیچ تراکنشی یافت نشد</p></div></td></tr>
      <?php else: ?>
        <?php foreach ($transactions as $tx):
          $g = $gradients[$tx->user_id % 3];
          // FIX-M12-14/08 (گزارش ماژول ۱۲): علامت از مبلغ علامت‌دار (sender transfer منفی،
          // گیرنده مثبت) و نمایش ارز-آگاه — قبلاً list برای همهٔ ارزها number_format float
          // با صفر اعشار چاپ می‌کرد و 12.3456 USDT به 12 نمایش داده می‌شد.
          $isPositive = bccomp((string)($tx->amount ?? '0'), '0', 8) >= 0;
          $isUsdt = strtolower($tx->currency ?? '') === 'usdt';
          $absAmount = ltrim((string)($tx->amount ?? '0'), '-');
          $amountDisplay = $isUsdt
              ? number_format((float)$absAmount, 4)
              : number_format((float)$absAmount);
        ?>
        <tr>
          <td><a href="<?= e(url('/admin/transactions/show?id=' . (int)$tx->id)) ?>" class="text-decoration-none" title="مشاهده جزئیات تراکنش"><code ><?= e(substr($tx->transaction_id ?? '-', 0, 10)) ?>…</code></a></td>
          <td>
            <div class="bx-user-cell">
              <div class="bx-user-avatar"><?= e(initial_letter($tx->full_name ?? null)) ?></div>
              <span ><?= e($tx->full_name ?? '-') ?></span>
            </div>
          </td>
          <td><span class="bx-badge <?= $typeColors[$tx->type] ?? 'badge-muted' ?>"><?= e($typeNames[$tx->type] ?? (string)$tx->type) ?></span></td>
          <td class="bx-td-amount <?= $isPositive?'bx-td-amount--pos':'bx-td-amount--neg' ?>">
            <?= $isPositive?'+':'-' ?><?= fa_number($amountDisplay) ?>
          </td>
          <td><span class="bx-badge <?= strtolower($tx->currency??'')==='usdt'?'badge-info':'badge-primary' ?>"><?= strtoupper($tx->currency ?? 'IRT') ?></span></td>
          <td><span class="bx-badge <?= $statusColors[$tx->status] ?? 'badge-muted' ?>"><?= e($statusNames[$tx->status] ?? (string)$tx->status) ?></span></td>
          <td class="bx-td-date"><?= to_jalali(strtotime($tx->created_at ?? 'now'), 'Y/m/d H:i') ?></td>
          <td ><?= e(mb_substr($tx->description ?? '-', 0, 30, 'UTF-8')) ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if (($totalPages ?? 1) > 1): $currentPage = (int)($currentPage ?? 1); $totalPages = (int)$totalPages; /* FIX-R24: cap حذف شد؛ $pageUrl قراردادی به partial مشترک پاس می‌شود */ include view_path('partials.pagination'); endif; ?>
</div>

<?php $content = ob_get_clean();
include view_path('layouts.admin'); ?>
