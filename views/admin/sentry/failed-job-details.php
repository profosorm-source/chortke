<?php
$title = 'Failed Job Details';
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

  
<?php $j=$job ?? []; $jobId = (int)($j['id'] ?? 0); ?>
<?php /* 🛡️ FIX-SENTRY-FAILED-JOB-BUTTONS (pre-existing): JS این صفحه window.handleAction
   را تعریف می‌کرد و از عنصر #statusMessage با data-action-base/data-list-url
   می‌خواند — اما هیچ‌کدام در ویو وجود نداشتند؛ یعنی دکمه‌ها اصلاً رندر نمی‌شدند. */ ?>
<div id="statusMessage" data-action-base="<?= e(url('/admin/sentry/failed-jobs/'.$jobId)) ?>" data-list-url="<?= e(url('/admin/sentry/failed-jobs')) ?>" style="display:none; padding:10px 14px; border-radius:10px; margin-bottom:14px; font-weight:600;"></div>
<div class="d-flex gap-2 mb-3 flex-wrap">
  <button type="button" class="btn btn-sm btn-outline-success" data-action="handleAction" data-action-args='["retry"]'>
    <span class="material-icons" style="font-size:16px;vertical-align:middle">replay</span> تلاش مجدد (ارسال به صف)
  </button>
  <button type="button" class="btn btn-sm btn-outline-danger" data-action="handleAction" data-action-args='["forget"]'>
    <span class="material-icons" style="font-size:16px;vertical-align:middle">delete</span> حذف رکورد
  </button>
</div>
<div class="card"><div class="card-body"><p>شناسه: <?= e($j['id'] ?? '—') ?> | صف: <?= e($j['queue'] ?? 'default') ?></p><h5>Exception</h5><pre class="bg-light p-3 rounded" dir="ltr"><?= e($j['exception'] ?? '') ?></pre><h5>Payload</h5><pre class="bg-light p-3 rounded" dir="ltr"><?= e($j['payload'] ?? '') ?></pre></div></div>

</div>
<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/sentryfailedjobdetails.js') . '"></script>';
include view_path('layouts.admin'); ?>
