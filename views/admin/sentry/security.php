<?php
// views/admin/sentry/security.php — تب «امنیت» پنل Sentry (راند ۷۶)
// سطح‌بندی رویدادهای security_logs: ورود ناموفق، محدودسازی نرخ و …
// صادقانه: با جدول خالی، حالت خالی واقعی نشان داده می‌شود.
$title = 'امنیت — Sentry';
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
  <a class="btn btn-sm btn-outline-primary active" href="<?= url('/admin/sentry/security') ?>">امنیت</a>
</div>

<?php
/**
 * FIX-X355: قرارداد واقعی ردیف‌ها «آرایه» است — normalizeViewData() کنترلر
 * هر آبجکتی را بازگشتی به آرایه می‌کاهد؛ دسترسی شیءگرا ({$r->id}) برای هر
 * فیلد وارنینگ «Attempt to read property on array» + سلول‌های خالی می‌ساخت.
 * از امروز: دسترسی null-safe آرایه‌ای.
 *
 * @var array<int, array<string, mixed>> $rows
 */
$rows = is_array($rows ?? null) ? $rows : [];
/** @var array<string, int> $stats */
$stats = is_array($stats ?? null) ? $stats : [];
?>
<div class="row g-3 mb-4">
  <?php foreach ([
      ['رویدادهای ۲۴ ساعت', (int)($stats['day'] ?? 0), 'danger'],
      ['رویدادهای ۷ روز', (int)($stats['week'] ?? 0), 'warning'],
      ['ورود ناموفق ۲۴ ساعت', (int)($stats['failed_logins'] ?? 0), 'danger'],
      ['محدودسازی نرخ ۲۴ ساعت', (int)($stats['rate_limit'] ?? 0), 'secondary'],
  ] as $card): ?>
  <div class="col-6 col-md-3"><div class="card shadow-sm border-0"><div class="card-body"><div class="text-muted small"><?= e($card[0]) ?></div><div class="h3 text-<?= e($card[2]) ?> mb-0"><?= fa_number((string)$card[1]) ?></div></div></div></div>
  <?php endforeach; ?>
</div>

<div class="card shadow-sm border-0">
  <div class="card-header bg-white d-flex justify-content-between align-items-center">
    <span>آخرین رویدادهای امنیتی (۱۰۰ مورد)</span>
    <span class="badge bg-secondary">کل: <?= fa_number((string)($stats['total'] ?? 0)) ?></span>
  </div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>#</th><th>سطح</th><th>پیام</th><th>IP</th><th>کاربر</th><th>زمان (جلالی)</th></tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="6" class="text-center text-muted py-4">هیچ رویداد امنیتی ثبت نشده است.</td></tr>
        <?php else: foreach ($rows as $r): $r = is_array($r) ? $r : []; ?>
          <tr>
            <td><?= fa_number((string)($r['id'] ?? '')) ?></td>
            <td><span class="badge bg-<?= str_contains(strtolower(str_value($r['level'] ?? '')), 'critical') ? 'danger' : (str_contains(strtolower(str_value($r['level'] ?? '')), 'warn') ? 'warning' : 'secondary') ?>"><?= e(str_value($r['level'] ?? '')) ?></span></td>
            <td><?= e(mb_substr(str_value($r['message'] ?? ''), 0, 140)) ?></td>
            <td dir="ltr"><code><?= e(($r['ip_address'] ?? '') !== '' ? $r['ip_address'] : '—') ?></code></td>
            <td><?= !empty($r['user_id']) ? fa_number((string)$r['user_id']) : '—' ?></td>
            <td dir="ltr" title="<?= e(str_value($r['created_at'] ?? '')) ?>"><?= e(($r['created_at'] ?? '') !== '' ? to_jalali(str_value($r['created_at']), 'Y/m/d H:i:s') : '—') ?></td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

</div>
<?php $content = ob_get_clean();
include view_path('layouts.admin'); ?>
