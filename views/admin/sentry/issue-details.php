<?php
$title = 'Sentry Issue Details';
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

<?php $i=$issue ?? []; $events=$events ?? []; ?>
<?php /* 🛡️ FIX-S31-22 (متوسط): stack trace و breadcrumbs «آخرین رویداد» —
   getIssueWithEvents این JSONها را در events برمی‌گرداند ولی ویو هرگز نشان‌شان
   نمی‌داد (فقط event_id لیست می‌شد). فریم‌ها به‌صورت filename:line + تابع در
   جدول (مثل Sentry واقعی) و breadcrumbs به‌صورت فهرست؛ همه با e() escape می‌شوند. */ ?>
<?php
$latest = $events[0] ?? [];
$stRaw = $latest['stack_trace'] ?? null;
$stDecoded = is_string($stRaw) && $stRaw !== '' ? json_decode($stRaw, true) : null;
$frames = is_array($stDecoded) && is_array($stDecoded['frames'] ?? null) ? $stDecoded['frames'] : [];
$bcRaw = $latest['breadcrumbs'] ?? null;
$bcDecoded = is_string($bcRaw) && $bcRaw !== '' ? json_decode($bcRaw, true) : null;
$breadcrumbs = is_array($bcDecoded) ? $bcDecoded : [];
?>
<div class="card mb-3"><div class="card-body"><h2 class="h5"><?= e($i['title'] ?? $i['message'] ?? 'Issue') ?></h2><p class="text-muted mb-1">سطح: <?= e($i['level'] ?? $i['severity'] ?? '—') ?> | وضعیت: <?= e($i['status'] ?? '—') ?></p><pre class="bg-light p-3 rounded small" dir="ltr"><?= e($i['stack_trace'] ?? $i['trace'] ?? $i['message'] ?? '') ?></pre></div></div>
<div class="card mb-3"><div class="card-header">Stack Trace (آخرین رویداد)</div><div class="card-body">
<?php if (empty($frames)): ?><p class="text-muted mb-0">stack trace برای آخرین رویداد ثبت نشده است.</p><?php else: ?>
<div class="table-responsive"><table class="table table-sm mb-0" dir="ltr"><thead><tr><th>#</th><th>File</th><th>Line</th><th>Function</th></tr></thead><tbody>
<?php foreach ($frames as $idx => $fr): ?>
<tr><td><?= e((string)(int)$idx) ?></td><td class="text-break"><?= e(str_value($fr['filename'] ?? $fr['file'] ?? $fr['abs_path'] ?? '—')) ?></td><td><?= e((string)($fr['line'] ?? '—')) ?></td><td><?= e(str_value($fr['function'] ?? '—')) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div></div>
<div class="card mb-3"><div class="card-header">Breadcrumbs (آخرین رویداد)</div><div class="card-body">
<?php if (empty($breadcrumbs)): ?><p class="text-muted mb-0">breadcrumb ثبت نشده است.</p><?php else: ?>
<ul class="list-group list-group-flush">
<?php foreach ($breadcrumbs as $crumb): ?>
<li class="list-group-item small"><span class="badge bg-secondary"><?= e(str_value($crumb['category'] ?? 'default')) ?></span> <span class="badge bg-light text-dark border"><?= e(str_value($crumb['level'] ?? 'info')) ?></span> <?= e(str_value($crumb['message'] ?? '—')) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div></div>
<div class="card"><div class="card-header">Events</div><div class="card-body"><?php if(empty($events)): ?><p class="text-muted">رویدادی ثبت نشده است.</p><?php else: ?><ul><?php foreach($events as $ev): $e=$ev; ?><li><?= e($e['event_id'] ?? $e['created_at'] ?? 'event') ?></li><?php endforeach; ?></ul><?php endif; ?></div></div>

</div>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
