<?php
$title = 'Outbox DLQ';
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


<?php $list = $outbox['items'] ?? $outbox['rows'] ?? $outbox ?? []; $summary=$summary??[]; ?>
<div class="card"><div class="card-body"><div class="text-muted">کل رکوردها: <?= fa_number(number_format((int)($summary['total'] ?? count($list)))) ?></div></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>#</th><th>Event</th><th>Status</th><th>Attempts</th><th>Error</th><th>عملیات</th></tr></thead><tbody><?php if(empty($list)): ?><tr><td colspan="6" class="text-center text-muted py-4">Outbox DLQ خالی است.</td></tr><?php endif; ?><?php foreach($list as $ev): $e=$ev; $id=(int)($e['id']??0); ?><tr><td><?= e($e['id']??'') ?></td><td><?= e($e['event_type']??$e['type']??'') ?></td><td><?= e($e['status']??'') ?></td><td><?= e($e['attempts']??$e['retry_count']??0) ?></td><td><?= e(mb_substr((string)($e['last_error']??''),0,120)) ?></td><td>
  <?php /* 🛡️ FIX-OUTBOX-DLQ-MANAGEMENT (ممیزی outbox ۲۰۲۶-۰۸-۲۸):
     DLQ قبلاً وضعیت پایانیِ بدون بازگشت بود — هیچ دکمه‌ای برای بازیابی وجود نداشت. */ ?>
  <div class="d-flex gap-1 flex-nowrap">
    <button type="button" class="btn btn-sm btn-outline-success" data-retry-outbox="<?= $id ?>" title="بازگرداندن رویداد به صف انتشار (status=pending، attempts=0)"><span class="material-icons" style="font-size:16px;vertical-align:middle">replay</span> تلاش مجدد</button>
    <button type="button" class="btn btn-sm btn-outline-danger" data-delete-outbox="<?= $id ?>" title="حذف رکورد برای همیشه"><span class="material-icons" style="font-size:16px;vertical-align:middle">delete</span> حذف</button>
  </div>
</td></tr><?php endforeach; ?></tbody></table></div></div>
<?php /* 🛡️ FIX-S31-22 (متوسط): صفحه‌بندی — getOutboxDLQList ['items','total','page',
   'per_page','total_pages'] را برمی‌گرداند ولی ویو فقط ۲۰ ردیف اول را نشان می‌داد
   و بقیهٔ صفحات غیرقابل‌دسترس بود. */ ?>
<?php
$pgPage = max(1, (int)($outbox['page'] ?? 1));
$pgPages = max(1, (int)($outbox['total_pages'] ?? 1));
$pgTotal = (int)($outbox['total'] ?? count($list));
$pgHref = static function (int $p): string {
    return url('/admin/sentry/outbox-dlq') . '?' . http_build_query(['page' => $p]);
};
?>
<?php if ($pgPages > 1): ?>
<nav class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2" aria-label="صفحه‌بندی outbox dlq">
  <span class="text-muted small">صفحه <?= fa_number($pgPage) ?> از <?= fa_number($pgPages) ?> — کل <?= fa_number(number_format($pgTotal)) ?> رکورد</span>
  <ul class="pagination pagination-sm mb-0">
    <li class="page-item <?= $pgPage <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($pgHref(max(1, $pgPage - 1))) ?>">« قبلی</a></li>
    <?php for ($p = max(1, $pgPage - 2); $p <= min($pgPages, $pgPage + 2); $p++): ?>
    <li class="page-item <?= $p === $pgPage ? 'active' : '' ?>"><a class="page-link" href="<?= e($pgHref($p)) ?>"><?= fa_number($p) ?></a></li>
    <?php endfor; ?>
    <li class="page-item <?= $pgPage >= $pgPages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($pgHref(min($pgPages, $pgPage + 1))) ?>">بعدی »</a></li>
  </ul>
</nav>
<?php endif; ?>

</div>
<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/sentryoutboxdlq.js') . '"></script>';
include view_path('layouts.admin'); ?>
