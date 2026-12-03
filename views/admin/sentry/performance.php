<?php
$title = 'Sentry Performance';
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

<?php /* 🛡️ FIX-S31-22 (متوسط): کلیدهای آمار با خروجی واقعی getPerformanceStatistics()
   هم‌تراز شد — قبلاً avg_response_time/total_requests خوانده می‌شد که سرویس
   برنمی‌گرداند (avg_duration/total_transactions/max_duration/avg_queries/
   slow_count/slow_percentage) ⇒ ادمین همیشه «۰ درخواست» می‌دید. کارت‌های
   max_duration و slow_count هم اضافه شدند. */ ?>
<?php $stats=$stats??[]; $slow=$slowest_endpoints??[]; ?>
<div class="row g-3 mb-3">
  <?php foreach([
    ['میانگین پاسخ', number_format((float)($stats['avg_duration']??0), 2) . ' ms'],
    ['درخواست‌ها', fa_number(number_format((int)($stats['total_transactions']??0)))],
    ['کندترین‌ها', fa_number(number_format((int)($stats['slow_count']??0)))],
    ['کندترین زمان', number_format((float)($stats['max_duration']??0), 2) . ' ms'],
  ] as $c): ?>
  <div class="col-md-3 col-6"><div class="card"><div class="card-body"><div class="text-muted small"><?= e($c[0]) ?></div><div class="h4"><?= e($c[1]) ?></div></div></div></div>
  <?php endforeach; ?>
</div>
<div class="card"><div class="card-header">کندترین endpointها</div><div class="table-responsive"><table class="table mb-0"><tbody><?php if(empty($slow)): ?><tr><td class="text-muted text-center py-4">داده‌ای موجود نیست.</td></tr><?php endif; ?><?php foreach($slow as $row): $r=$row; ?><tr><td><?= e($r['name']??$r['route']??'—') ?></td><td><?= e($r['avg_duration']??$r['duration_ms']??0) ?> ms</td></tr><?php endforeach; ?></tbody></table></div></div>

</div>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
