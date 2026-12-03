<?php
$title = 'Sentry Dashboard';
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

<?php /* 🛡️ FIX-S31-22 (متوسط): کنترلر overview کامل می‌فرستاد (trending issues،
   recent events، cron status، outbox، failed jobs) ولی ویو فقط ۴ کارت نشان
   می‌داد — بقیهٔ داده کاملاً بی‌استفاده بود. اکنون کارت‌های وضعیت سیستم +
   جدول Issueهای داغ + جدول رویدادهای اخیر رندر می‌شوند (همه با e()). */ ?>
<?php
$overview = $overview ?? ($data['overview'] ?? []);
$summary = $overview['summary'] ?? [];
$today = $summary['today'] ?? [];
$trending = is_array($overview['trending_issues'] ?? null) ? $overview['trending_issues'] : [];
$recentEvents = is_array($overview['recent_events'] ?? null) ? $overview['recent_events'] : [];
$cronStatus = is_array($overview['cron_status'] ?? null) ? $overview['cron_status'] : [];
$outboxSum = is_array($overview['outbox'] ?? null) ? $overview['outbox'] : [];
$failedJobsSum = is_array($overview['failed_jobs'] ?? null) ? $overview['failed_jobs'] : [];
$cronFa = ['healthy' => 'سالم', 'warning' => 'هشدار', 'critical' => 'بحرانی', 'inactive' => 'غیرفعال', 'unknown' => 'نامشخص'];
$cronSt = str_value($cronStatus['status'] ?? 'unknown');
$cronBadge = $cronSt === 'healthy' ? 'success' : ($cronSt === 'warning' ? 'warning' : 'danger');
?>
<div class="row g-3 mb-4">
  <?php foreach ([['خطاهای امروز',$today['error_events'] ?? $today['error_issues'] ?? 0,'danger'],['Issueها',$today['error_issues'] ?? 0,'warning'],['Failed jobs',$failedJobsSum['total'] ?? 0,'secondary'],['Health',$overview['health_score']['score'] ?? 100,'success']] as $card): ?>
  <div class="col-md-3"><div class="card shadow-sm border-0"><div class="card-body"><div class="text-muted small"><?= e($card[0]) ?></div><div class="h3 text-<?= e($card[2]) ?>"><?= e((string)$card[1]) ?></div></div></div></div>
  <?php endforeach; ?>
</div>
<div class="row g-3 mb-4">
  <div class="col-md-4"><div class="card shadow-sm border-0 h-100"><div class="card-body">
    <div class="text-muted small">ضربان کرون</div>
    <div class="h5 mb-1"><span class="badge bg-<?= e($cronBadge) ?>"><?= e($cronFa[$cronSt] ?? 'نامشخص') ?></span></div>
    <div class="small text-muted"><?= e(str_value($cronStatus['message'] ?? '')) ?></div>
    <div class="small text-muted">آخرین اجرا: <?= e(str_value($cronStatus['last_run'] ?? '—')) ?><?php if (isset($cronStatus['delay_minutes'])): ?> (<?= e(fa_number((string)$cronStatus['delay_minutes'])) ?> دقیقه تأخیر)<?php endif; ?></div>
  </div></div></div>
  <div class="col-md-4"><div class="card shadow-sm border-0 h-100"><div class="card-body">
    <div class="text-muted small">Outbox DLQ</div>
    <div class="h5"><?= fa_number(number_format((int)($outboxSum['total'] ?? 0))) ?> <span class="small text-muted">(۲۴ ساعت: <?= fa_number(number_format((int)($outboxSum['recent_24h'] ?? 0))) ?>)</span></div>
    <div class="small text-muted">قدیمی‌ترین: <?= e(str_value($outboxSum['oldest_failed_at'] ?? '—')) ?></div>
  </div></div></div>
  <div class="col-md-4"><div class="card shadow-sm border-0 h-100"><div class="card-body">
    <div class="text-muted small">صف شکست‌ها (Failed Jobs)</div>
    <div class="h5"><?= fa_number(number_format((int)($failedJobsSum['total'] ?? 0))) ?> <span class="small text-muted">(۲۴ ساعت: <?= fa_number(number_format((int)($failedJobsSum['recent_24h'] ?? 0))) ?>)</span></div>
    <div class="small text-muted">قدیمی‌ترین: <?= e(str_value($failedJobsSum['oldest_failed_at'] ?? '—')) ?></div>
  </div></div></div>
</div>
<div class="row g-3 mb-4">
  <div class="col-lg-6"><div class="card h-100"><div class="card-header">Issueهای داغ</div><div class="table-responsive"><table class="table table-sm mb-0 align-middle"><thead><tr><th>عنوان</th><th>سطح</th><th>تکرار</th><th>آخرین مشاهده</th></tr></thead><tbody>
    <?php if (empty($trending)): ?><tr><td colspan="4" class="text-center text-muted py-3">Issue فعالی وجود ندارد.</td></tr><?php endif; ?>
    <?php foreach ($trending as $t): $tid = (int)($t['id'] ?? 0); ?>
    <tr><td><?php if ($tid > 0): ?><a href="<?= url('/admin/sentry/issues/' . $tid) ?>"><?= e(str_value($t['title'] ?? $t['culprit'] ?? '—')) ?></a><?php else: ?><?= e(str_value($t['title'] ?? '—')) ?><?php endif; ?></td><td><span class="badge bg-secondary"><?= e(str_value($t['level'] ?? '—')) ?></span></td><td><?= fa_number(number_format((int)($t['count'] ?? 0))) ?></td><td class="small text-muted"><?= e(str_value($t['last_seen'] ?? '—')) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div></div></div>
  <div class="col-lg-6"><div class="card h-100"><div class="card-header">رویدادهای اخیر</div><div class="table-responsive"><table class="table table-sm mb-0 align-middle"><thead><tr><th>سطح</th><th>پیام</th><th>زمان</th></tr></thead><tbody>
    <?php if (empty($recentEvents)): ?><tr><td colspan="3" class="text-center text-muted py-3">رویدادی ثبت نشده است.</td></tr><?php endif; ?>
    <?php foreach ($recentEvents as $ev): ?>
    <tr><td><span class="badge bg-secondary"><?= e(str_value($ev['level'] ?? '—')) ?></span></td><td title="<?= e(str_value($ev['message'] ?? '')) ?>"><?= e(mb_substr(str_value($ev['message'] ?? '—'), 0, 80)) ?></td><td class="small text-muted" dir="ltr"><?= e(str_value($ev['created_at'] ?? '—')) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div></div></div>
</div>
<div class="card"><div class="card-body"><p class="text-muted mb-0">این داشبورد از سرویس‌های Sentry داخلی داده می‌گیرد و برای نبود داده، خروجی خالی/صفر را نشان می‌دهد.</p></div></div>

</div>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
