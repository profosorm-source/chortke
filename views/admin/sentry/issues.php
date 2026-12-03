<?php
$title = 'Sentry Issues';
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

  
<?php $list = $issues['items'] ?? $issues['rows'] ?? $issues ?? []; ?>
<?php $curStatus = str_value($status ?? 'unresolved'); $base = url('/admin/sentry/issues'); ?>
<div class="mb-2 d-flex gap-2 flex-wrap align-items-center">
  <span class="text-muted small">فیلتر وضعیت:</span>
  <?php foreach (['unresolved' => 'باز', 'resolved' => 'حل‌شده', 'muted' => 'بی‌صدا'] as $sKey => $sLabel): ?>
  <a class="btn btn-sm <?= $curStatus === $sKey ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= $base . '?status=' . $sKey ?>"><?= $sLabel ?></a>
  <?php endforeach; ?>
</div>
<?php /* X367: normalizeViewData کنترلر بازگشتی آرایه‌سازی کرده — coerce در ویو ممنوع (ViewDataBoundary) */
$unresolvedCount = 0; foreach ($list as $item) { if (($item['status'] ?? '') === 'unresolved') $unresolvedCount++; } ?>
<?php /* 🛡️ FIX-R31R2 (N10): بنر قبلاً فقط ردیف‌های همین صفحه (≤۲۰) را می‌شمرد نه کل را.
   در فیلترِ «باز»، total کنترلر (getIssuesList) = شمار کل ایسوهای باز است؛ در
   فیلترهای دیگر شمار کلِ بازها در دادهٔ ویو موجود نیست → برچسب صادقانهٔ «در این صفحه». */
$bannerIsTotal = $curStatus === 'unresolved';
$bannerCount = $bannerIsTotal ? (int)($issues['total'] ?? $unresolvedCount) : $unresolvedCount; ?>
<div class="alert <?= $bannerCount > 0 ? 'alert-warning' : 'alert-success' ?> py-2 d-flex justify-content-between align-items-center" role="status">
  <span><?= $bannerCount > 0
      ? '⚠️ ' . $bannerCount . ($bannerIsTotal ? ' ایسوی باز' : ' ایسوی باز در این صفحه') . ' — تکرار بالا = نویسندهٔ شکسته در محصول'
      : ($bannerIsTotal ? '✅ هیچ ایسوی بازی باقی نمانده است' : '✅ ایسوی بازی در این صفحه نیست') ?></span>
</div>
<div class="card"><div class="table-responsive"><table class="table table-hover mb-0 align-middle"><thead><tr><th>#</th><th>عنوان/پیام</th><th>سطح</th><th>تکرار</th><th>وضعیت</th><th>آخرین مشاهده</th><th>عملیات</th></tr></thead><tbody>
<?php if (empty($list)): ?><tr><td colspan="7" class="text-center text-muted py-4">Issue فعالی یافت نشد.</td></tr><?php endif; ?>
<?php foreach ($list as $item): $r=$item; $id=(int)($r['id'] ?? $r['issue_id'] ?? 0); ?>
<?php /* FIX-X229 (راند 60): نشانِ «بازگشتی» — ایسویی که پس از resolve دوباره رخداد داده */
  $__meta = isset($r['metadata']) && is_string($r['metadata']) && $r['metadata'] !== '' ? json_decode($r['metadata'], true) : null;
  $__reg = is_array($__meta) ? (int)($__meta['regressions'] ?? 0) : 0; ?>
<tr><td><?= $id ?></td><td><a href="<?= url('/admin/sentry/issues/' . $id) ?>"><?= e($r['title'] ?? $r['message'] ?? $r['fingerprint'] ?? '—') ?></a><?php if ($__reg > 0): ?> <span class="badge bg-warning text-dark" title="پس از حل، دوباره رخداد داده و بازگشایی شد — آخرین بازگشت: <?= e((string)($__meta['last_regressed_at'] ?? '—')) ?>">↩ بازگشتی ×<?= $__reg ?></span><?php endif; ?></td><td><span class="badge bg-secondary"><?= e($r['level'] ?? $r['severity'] ?? '—') ?></span></td><td><span class="badge <?= (int)($r['count'] ?? 0) > 100 ? 'bg-danger' : 'bg-light text-dark' ?>"><?= (int)($r['count'] ?? 0) ?></span></td><td><?= e($r['status'] ?? 'unresolved') ?></td><td><?= e($r['last_seen'] ?? $r['created_at'] ?? '—') ?></td><td>
<?php if (($r['status'] ?? 'unresolved') === 'unresolved'): ?>
<button type="button" class="btn btn-sm btn-success sentry-resolve" data-id="<?= $id ?>">✓ حل شد</button>
<button type="button" class="btn btn-sm btn-outline-secondary sentry-mute" data-id="<?= $id ?>">🔇 بی‌صدا</button>
<?php else: ?><span class="text-muted small">—</span><?php endif; ?>
</td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php /* 🛡️ FIX-S31-22 (متوسط): صفحه‌بندی — getIssuesList ['items','total','page',
   'per_page','total_pages'] را برمی‌گرداند ولی ویو فقط ۲۰ ردیف اول را نشان می‌داد
   و بقیهٔ صفحات غیرقابل‌دسترس بود. فیلترهای status/level در لینک‌ها حفظ و همهٔ
   مقادیر با e() / http_build_query (urlencoded) امن می‌شوند. */ ?>
<?php
$pgPage = max(1, (int)($issues['page'] ?? 1));
$pgPages = max(1, (int)($issues['total_pages'] ?? 1));
$pgTotal = (int)($issues['total'] ?? count($list));
$pgQuery = [];
if (isset($status) && str_value($status) !== '') { $pgQuery['status'] = str_value($status); }
if (isset($level) && str_value($level) !== '') { $pgQuery['level'] = str_value($level); }
$pgHref = static function (int $p) use ($pgQuery): string {
    $q = $pgQuery;
    $q['page'] = $p;
    return url('/admin/sentry/issues') . '?' . http_build_query($q);
};
$pgStart = max(1, $pgPage - 2);
$pgEnd = min($pgPages, $pgPage + 2);
?>
<?php if ($pgPages > 1): ?>
<nav class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2" aria-label="صفحه‌بندی ایسوها">
  <span class="text-muted small">صفحه <?= fa_number($pgPage) ?> از <?= fa_number($pgPages) ?> — کل <?= fa_number(number_format($pgTotal)) ?> ایسو</span>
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
<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '">';
$scripts .=
    ''
  . '/* FIX-X227 (راند 59): اندپوینت‌های resolve/mute از روز اول در روت‌ها بودند ولی هیچ'
  . '   UIای نداشتند — چرخهٔ «ثبت → بررسی → حل» ناقص می‌ماند. اکنون از طریق همان'
  . '   اندپوینت‌های رسمی پنل (POST + CSRF + X-Requested-With) عملیات انجام می‌شود. */'
  . '(function () {'
  . '  var meta = document.querySelector(\'meta[name="csrf-token"]\');'
  . '  var token = meta ? meta.content : \'\';'
  . '  function post(url, data) {'
  . '    var body = new URLSearchParams(data);'
  . '    body.append(\'_csrf_token\', token);'
  . '    return fetch(url, {'
  . '      method: \'POST\','
  . '      credentials: \'same-origin\','
  . '      headers: {'
  . '        \'Content-Type\': \'application/x-www-form-urlencoded; charset=UTF-8\','
  . '        \'X-CSRF-Token\': token,'
  . '        \'X-Requested-With\': \'XMLHttpRequest\','
  . '        \'Accept\': \'application/json\''
  . '      },'
  . '      body: body.toString()'
  . '    }).then(function (r) { return r.json(); });'
  . '  }'
  . '  function refresh(msg) {'
  . '    if (msg && msg.error) { alert(\'خطا: \' + msg.error); return; }'
  . '    window.location.reload();'
  . '  }'
  . '  document.querySelectorAll(\'.sentry-resolve\').forEach(function (btn) {'
  . '    btn.addEventListener(\'click\', function () {'
  . '      if (!confirm(\'این ایسو «حل‌شده» علامت بخورد؟\')) return;'
  . '      post(' . json_encode(url('/admin/sentry/issues')) . ' + \'/\' + btn.dataset.id + \'/resolve\', { issue_id: btn.dataset.id, note: \'resolved via panel\' }).then(refresh);'
  . '    });'
  . '  });'
  . '  document.querySelectorAll(\'.sentry-mute\').forEach(function (btn) {'
  . '    btn.addEventListener(\'click\', function () {'
  . '      if (!confirm(\'این ایسو برای ۷ روز بی‌صدا شود؟\')) return;'
  . '      post(' . json_encode(url('/admin/sentry/issues')) . ' + \'/\' + btn.dataset.id + \'/mute\', { issue_id: btn.dataset.id, duration: \'7d\' }).then(refresh);'
  . '    });'
  . '  });'
  . '})();'
  . ''
  . '</script>';
include view_path('layouts.admin');
