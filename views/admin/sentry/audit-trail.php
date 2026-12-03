<?php
$title = 'Sentry Audit Trail';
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

  
<?php // FIX-X215: AdvancedAuditTrail::search کلید records برمی‌گرداند؛ قبلاً items/rows جست‌وجو می‌شد و
// خودِ آرایهٔ متادیتا (records/total/page/per_page/total_pages) حلقه می‌شد = ۵ ردیف خط‌تیرهٔ خالی. ?>
<?php $items = $results['records'] ?? []; ?>
<div class="card"><div class="table-responsive"><table class="table mb-0"><thead><tr><th>#</th><th>Event</th><th>User</th><th>Date</th></tr></thead><tbody><?php if(empty($items)): ?><tr><td colspan="4" class="text-center text-muted py-4">رکورد Audit یافت نشد.</td></tr><?php endif; ?><?php foreach($items as $item): $r=$item; ?><tr><td><?= e($r['id']??'') ?></td><td><?= e($r['event']??$r['action']??'—') ?></td><td><?= e($r['user_id']??'—') ?></td><td><?= e($r['created_at']??'—') ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php /* 🛡️ FIX-S31-RVB-4: صفحه‌بندی — AdvancedAuditTrail::search کلیدهای page/total_pages
       را برمی‌گرداند ولی ویو نادیده می‌گرفت (فقط ۵۰ رکورد اول قابل مشاهده بود).
       partial مشترک فیلترهای GET (user_id/event/date_from/…) را در لینک‌ها حفظ می‌کند. */ ?>
<?php $page = (int)($results['page'] ?? 1); $totalPages = (int)($results['total_pages'] ?? 1); if ($totalPages > 1) { include view_path('partials.pagination'); } ?>

</div>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
