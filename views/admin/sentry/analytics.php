<?php
$title = 'Sentry Analytics';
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

<?php /* 🛡️ FIX-S31-22 (متوسط): روند به‌صورت JSON خام (json_encode داخل <pre>) چاپ
   می‌شد — برای ادمین غیرقابل‌خواندن بود. اکنون کارت‌های خلاصه + جدول‌های
   خوانا (سری زمانی روز/مقدار، ناهنجاری‌ها، پیش‌بینی) با سرستون فارسی
   رندر می‌شوند؛ سری زمانی از time_series کنترلر می‌آید که ویو نادیده می‌گرفت. */ ?>
<?php
$trends = $trends ?? [];
$trendInfo = is_array($trends['trend'] ?? null) ? $trends['trend'] : [];
$anomalies = is_array($trends['anomalies'] ?? null) ? $trends['anomalies'] : [];
$forecast = is_array($trends['forecast'] ?? null) ? $trends['forecast'] : [];
$series = is_array($time_series ?? null) ? $time_series : [];
$hotspots=$hotspots??[]; $sources=$error_sources??[];
$dirFa = ['increasing' => 'رو به افزایش', 'decreasing' => 'رو به کاهش', 'stable' => 'پایدار'];
?>
<div class="row g-3 mb-3">
  <div class="col-md-3 col-6"><div class="card"><div class="card-body"><div class="text-muted small">جهت روند</div><div class="h5"><?= e($dirFa[str_value($trendInfo['direction'] ?? 'stable')] ?? 'پایدار') ?></div></div></div></div>
  <div class="col-md-3 col-6"><div class="card"><div class="card-body"><div class="text-muted small">شیب</div><div class="h5"><?= e(number_format((float)($trendInfo['slope'] ?? 0), 2)) ?></div></div></div></div>
  <div class="col-md-3 col-6"><div class="card"><div class="card-body"><div class="text-muted small">ناهنجاری‌ها</div><div class="h5"><?= fa_number(count($anomalies)) ?></div></div></div></div>
  <div class="col-md-3 col-6"><div class="card"><div class="card-body"><div class="text-muted small">روزهای پیش‌بینی</div><div class="h5"><?= fa_number(count($forecast)) ?></div></div></div></div>
</div>
<div class="card mb-3"><div class="card-header">سری زمانی (زمان / مقدار)</div><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>زمان</th><th>مقدار</th></tr></thead><tbody>
<?php if (empty($series)): ?><tr><td colspan="2" class="text-center text-muted py-3">داده‌ای موجود نیست.</td></tr><?php endif; ?>
<?php foreach ($series as $point): ?>
<tr><td dir="ltr"><?= e(str_value($point['timestamp'] ?? '—')) ?></td><td><?= e(number_format((float)($point['value'] ?? 0), 2)) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<div class="row g-3 mb-3">
  <div class="col-md-6"><div class="card h-100"><div class="card-header">ناهنجاری‌ها</div><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>زمان</th><th>مقدار</th><th>نمرهٔ z</th><th>شدت</th></tr></thead><tbody>
  <?php if (empty($anomalies)): ?><tr><td colspan="4" class="text-center text-muted py-3">ناهنجاری‌ای شناسایی نشد.</td></tr><?php endif; ?>
  <?php foreach ($anomalies as $a): ?>
  <tr><td dir="ltr"><?= e(str_value($a['timestamp'] ?? '—')) ?></td><td><?= e(number_format((float)($a['value'] ?? 0), 2)) ?></td><td><?= e(number_format((float)($a['z_score'] ?? 0), 2)) ?></td><td><span class="badge bg-<?= str_value($a['severity'] ?? '') === 'high' ? 'danger' : 'warning' ?>"><?= e(str_value($a['severity'] ?? '—')) ?></span></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div></div>
  <div class="col-md-6"><div class="card h-100"><div class="card-header">پیش‌بینی روزهای آینده</div><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>روز</th><th>مقدار</th><th>اطمینان</th></tr></thead><tbody>
  <?php if (empty($forecast)): ?><tr><td colspan="3" class="text-center text-muted py-3">دادهٔ کافی برای پیش‌بینی وجود ندارد.</td></tr><?php endif; ?>
  <?php foreach ($forecast as $f): ?>
  <tr><td dir="ltr"><?= e(str_value($f['timestamp'] ?? '—')) ?></td><td><?= e(number_format((float)($f['value'] ?? 0), 2)) ?></td><td><?= e(number_format((float)($f['confidence'] ?? 0), 2)) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div></div>
</div>
<div class="row"><div class="col-md-6"><div class="card"><div class="card-header">Hotspots</div><div class="card-body"><?php if(empty($hotspots)): ?><p class="text-muted">داده‌ای موجود نیست.</p><?php else: ?><ul><?php foreach($hotspots as $h): $r=$h; ?><li><?= e($r['hotspot']??$r['name']??'—') ?></li><?php endforeach; ?></ul><?php endif; ?></div></div></div><div class="col-md-6"><div class="card"><div class="card-header">Sources</div><div class="card-body"><?php if(empty($sources)): ?><p class="text-muted">داده‌ای موجود نیست.</p><?php else: ?><ul><?php foreach($sources as $src): $r=$src; ?><li><?= e($r['culprit']??$r['source']??'—') ?></li><?php endforeach; ?></ul><?php endif; ?></div></div></div></div>

</div>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
