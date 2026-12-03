<?php
$title = 'خطاهای Listener (Event Failures)';
ob_start();
?>
<div class="container-fluid py-4">
  <div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0"><?= e($title) ?></h1></div>
  <div class="mb-3 d-flex gap-2 flex-wrap">
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry') ?>">داشبورد</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/issues') ?>">Issues</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/failed-jobs') ?>">Failed Jobs</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/outbox-dlq') ?>">Outbox DLQ</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/event-failures') ?>">خطاهای Listener</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/performance') ?>">Performance</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/analytics') ?>">Analytics</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/alerts') ?>">Alerts</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/audit') ?>">Audit</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/security') ?>">امنیت</a>
</div>

<?php /* 🛡️ FIX-EVENT-FAILURES-VISIBILITY (ممیزی outbox ۲۰۲۶-۰۸-۲۸):
   جدول event_failures توسط EventDispatcher روی هر خطای listener نوشته می‌شود
   ولی هیچ صفحه‌ای آن را نشان نمی‌داد — خطاهای listener کاملاً نامرئی بودند. */ ?>
<?php $list = $failures['items'] ?? $failures['rows'] ?? []; $total = (int)($failures['total'] ?? count($list)); $page = (int)($failures['page'] ?? 1); $totalPages = (int)($failures['total_pages'] ?? 1); ?>
<div class="card"><div class="card-body"><div class="text-muted">کل رکوردها: <?= fa_number(number_format($total)) ?></div></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>#</th><th>Event</th><th>Listener</th><th>خطا</th><th>زمان</th><th>عملیات</th></tr></thead><tbody><?php if(empty($list)): ?><tr><td colspan="6" class="text-center text-muted py-4">هیچ خطای listener ثبت نشده است. ✅</td></tr><?php endif; ?><?php foreach($list as $f): $id=(int)($f['id']??0); ?><tr><td><?= e($f['id']??'') ?></td><td><?= e(mb_substr((string)($f['event_name']??''),0,80)) ?></td><td><?= e(mb_substr((string)($f['listener']??''),0,100)) ?></td><td title="<?= e((string)($f['error_message']??'')) ?>"><?= e(mb_substr((string)($f['error_message']??''),0,150)) ?></td><td><?= e($f['failed_at']??'—') ?></td><td>
  <div class="d-flex gap-1 flex-nowrap">
    <button type="button" class="btn btn-sm btn-outline-danger" data-delete-failure="<?= $id ?>" title="حذف رکورد خطا"><span class="material-icons" style="font-size:16px;vertical-align:middle">delete</span> حذف</button>
  </div>
</td></tr><?php endforeach; ?></tbody></table></div></div>
<?php if ($totalPages > 1): ?>
<nav class="mt-3"><ul class="pagination pagination-sm">
  <?php for ($p = 1; $p <= $totalPages; $p++): ?>
    <li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="<?= url('/admin/sentry/event-failures?page=' . $p) ?>"><?= fa_number($p) ?></a></li>
  <?php endfor; ?>
</ul></nav>
<?php endif; ?>

</div>
<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/sentryeventfailures.js') . '"></script>';
include view_path('layouts.admin'); ?>
