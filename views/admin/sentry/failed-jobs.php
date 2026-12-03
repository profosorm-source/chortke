<?php
$title = 'Sentry Failed Jobs';
ob_start();
?>
<div class="container-fluid py-4">
  <div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0"><?= e($title) ?></h1></div>
  <div class="mb-3 d-flex gap-2 flex-wrap">
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry') ?>">داشبورد</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/issues') ?>">Issues</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/failed-jobs') ?>">Failed Jobs</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/outbox-dlq') ?>">Outbox DLQ</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/performance') ?>">Performance</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/analytics') ?>">Analytics</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/alerts') ?>">Alerts</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/audit') ?>">Audit</a>
  <a class="btn btn-sm btn-outline-primary" href="<?= url('/admin/sentry/security') ?>">امنیت</a>
</div>

  
<?php $list = $failed_jobs['items'] ?? $failed_jobs['rows'] ?? $failed_jobs ?? []; $summary = $summary ?? []; ?>
<div class="row g-3 mb-3"><div class="col-md-4"><div class="card"><div class="card-body"><span class="text-muted">کل</span><div class="h4"><?= fa_number(number_format((int)($summary['total'] ?? count($list)))) ?></div></div></div></div></div>
<div class="card"><div class="table-responsive"><table class="table mb-0"><thead><tr><th>#</th><th>Queue</th><th>Failed at</th><th>Exception</th><th>عملیات</th></tr></thead><tbody><?php if(empty($list)): ?><tr><td colspan="5" class="text-center text-muted py-4">Failed job وجود ندارد.</td></tr><?php endif; ?><?php foreach($list as $job): $j=$job; $id=(int)($j['id']??0); ?><tr><td><a href="<?= url('/admin/sentry/failed-jobs/'.$id) ?>"><?= $id ?></a></td><td><?= e($j['queue']??'default') ?></td><td><?= e($j['failed_at']??$j['created_at']??'—') ?></td><td><?= e(mb_substr((string)($j['exception']??''),0,120)) ?></td><td>
  <?php /* 🛡️ FIX-SENTRY-FAILED-JOB-BUTTONS (pre-existing): دکمه‌های retry/forget
     در JS تعریف شده بودند اما هیچ دکمه‌ای در ویو نبود و هیچ event-listener ای
     به آن‌ها وصل نبود — یعنی هر دو کاملاً مرده بودند. */ ?>
  <div class="d-flex gap-1 flex-nowrap">
    <button type="button" class="btn btn-sm btn-outline-success" data-retry-job="<?= $id ?>" title="ارسال مجدد به صف"><span class="material-icons" style="font-size:16px;vertical-align:middle">replay</span> تلاش مجدد</button>
    <button type="button" class="btn btn-sm btn-outline-danger" data-forget-job="<?= $id ?>" title="حذف رکورد"><span class="material-icons" style="font-size:16px;vertical-align:middle">delete</span> حذف</button>
  </div>
</td></tr><?php endforeach; ?></tbody></table></div></div>
<?php /* 🛡️ FIX-S31-22 (متوسط): صفحه‌بندی — getFailedJobsList ['items','total','page',
   'per_page','total_pages'] را برمی‌گرداند ولی ویو فقط ۲۰ ردیف اول را نشان می‌داد.
   فیلتر queue در لینک‌ها حفظ و همهٔ مقادیر با e() / http_build_query امن می‌شوند. */ ?>
<?php
$pgPage = max(1, (int)($failed_jobs['page'] ?? 1));
$pgPages = max(1, (int)($failed_jobs['total_pages'] ?? 1));
$pgTotal = (int)($failed_jobs['total'] ?? count($list));
$pgQuery = [];
$pgQueue = str_value($failed_jobs['queue'] ?? '');
if ($pgQueue !== '') { $pgQuery['queue'] = $pgQueue; }
$pgHref = static function (int $p) use ($pgQuery): string {
    $q = $pgQuery;
    $q['page'] = $p;
    return url('/admin/sentry/failed-jobs') . '?' . http_build_query($q);
};
$pgStart = max(1, $pgPage - 2);
$pgEnd = min($pgPages, $pgPage + 2);
?>
<?php if ($pgPages > 1): ?>
<nav class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2" aria-label="صفحه‌بندی failed jobs">
  <span class="text-muted small">صفحه <?= fa_number($pgPage) ?> از <?= fa_number($pgPages) ?> — کل <?= fa_number(number_format($pgTotal)) ?> رکورد</span>
  <ul class="pagination pagination-sm mb-0">
    <li class="page-item <?= $pgPage <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($pgHref(max(1, $pgPage - 1))) ?>">« قبلی</a></li>
    <?php if ($pgStart > 1): ?><li class="page-item"><a class="page-link" href="<?= e($pgHref(1)) ?>"><?= fa_number(1) ?></a></li><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
    <?php for ($p = $pgStart; $p <= $pgEnd; $p++): ?>
    <li class="page-item <?= $p === $pgPage ? 'active' : '' ?>"><a class="page-link" href="<?= e($pgHref($p)) ?>"><?= fa_number($p) ?></a></li>
    <?php endfor; ?>
    <?php if ($pgEnd < $pgPages): ?><li class="page-item disabled"><span class="page-link">…</span></li><li class="page-item"><a class="page-link" href="<?= e($pgHref($pgPages)) ?>"><?= fa_number($pgPages) ?></a></li><?php endif; ?>
    <li class="page-item <?= $pgPage >= $pgPages ? 'disabled' : '' ?>"><a class="page-link" href="<?= e($pgHref(min($pgPages, $pgPage + 1))) ?>">بعدی »</a></li>
  </ul>
</nav>
<?php endif; ?>

</div>
<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/sentryfailedjobs.js') . '"></script>';
include view_path('layouts.admin'); ?>
