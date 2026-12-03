<?php
/**
 * reports.php — گزارش‌های تخلف تسک‌های سفارشی (FIX-X86)
 * ویوی قبلی این صفحه را «آمار تسک‌ها» رندر می‌کرد در حالی که کنترلر ردیف‌های
 * task_reports را می‌فرستاد (دو-منبع-حقیقت) → حالا لیست واقعی گزارش‌ها با
 * فیلتر وضعیت/دلیل و اکشن بررسی (X85b: اتصال reviewReport که تا راند ۲۴
 * بدون route بود).
 */
$title = 'گزارش‌های تخلف تسک‌ها';
ob_start();
$reports = $reports ?? [];
$total = (int)($total ?? 0);
$page = max(1, (int)($page ?? 1));
$pages = max(1, (int)($pages ?? 1));
$filters = $filters ?? [];
$statusCounts = $statusCounts ?? [];
$statusLabels = $statusLabels ?? [];
$reasonLabels = $reasonLabels ?? [];

$badgeClass = [
    'pending'   => 'bg-warning text-dark',
    'reviewed'  => 'bg-info text-dark',
    'resolved'  => 'bg-success',
    'rejected'  => 'bg-secondary',
];
$reviewUrl = url('/admin/custom-tasks/task-reports/review');
?>
<div class="container-fluid py-4">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
        <h1 class="h4 mb-0"><i class="material-icons align-middle">flag</i> گزارش‌های تخلف تسک‌ها</h1>
        <form method="GET" action="<?= url('/admin/custom-tasks/reports') ?>" class="d-flex gap-2">
            <select name="status" class="form-select form-select-sm" style="min-width:140px;">
                <option value="">همهٔ وضعیت‌ها</option>
                <?php foreach ($statusLabels as $k => $lbl): ?>
                <option value="<?= e($k) ?>" <?= ($filters['status'] ?? '') === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="reason" class="form-select form-select-sm" style="min-width:140px;">
                <option value="">همهٔ دلایل</option>
                <?php foreach ($reasonLabels as $k => $lbl): ?>
                <option value="<?= e($k) ?>" <?= ($filters['reason'] ?? '') === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-primary" type="submit"><i class="material-icons" style="font-size:16px;">filter_alt</i> فیلتر</button>
        </form>
    </div>

    <div class="row mb-4">
        <?php foreach (['total' => 'کل گزارش‌ها', 'pending' => 'در انتظار بررسی', 'resolved' => 'حل‌شده', 'rejected' => 'رد‌شده'] as $k => $lbl): ?>
        <div class="col-md-3 col-6">
            <div class="card text-center shadow-sm"><div class="card-body py-3">
                <h6 class="text-muted mb-1"><?= e($lbl) ?></h6>
                <h2 class="mb-0 <?= $k === 'pending' && ($statusCounts[$k] ?? 0) > 0 ? 'text-warning' : '' ?>"><?= fa_number($statusCounts[$k] ?? 0) ?></h2>
            </div></div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="card shadow-sm"><div class="card-header">فهرست گزارش‌ها</div>
        <div class="table-responsive"><table class="table table-hover table-sm mb-0 align-middle">
            <thead><tr><th>#</th><th>تسک</th><th>گزارش‌دهنده</th><th>دلیل</th><th>توضیح</th><th>وضعیت</th><th>تاریخ</th><th>اکشن</th></tr></thead>
            <tbody>
                <?php if (empty($reports)): ?>
                <tr><td colspan="8" class="text-center text-muted py-4">گزارشی یافت نشد.</td></tr>
                <?php else: $i = ($page - 1) * 30; foreach ($reports as $r): $i++; ?>
                <tr>
                    <td><?= fa_number($i) ?></td>
                    <td><strong><?= e((string)($r->task_title ?? '—')) ?></strong> <span class="text-muted small">#<?= fa_number((int)($r->task_id ?? 0)) ?></span></td>
                    <td><?= e((string)($r->reporter_name ?? '—')) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e($reasonLabels[$r->reason] ?? (string)($r->reason ?? '—')) ?></span></td>
                    <td class="small"><?= e(mb_substr((string)($r->description ?? ''), 0, 60)) ?><?= mb_strlen((string)($r->description ?? '')) > 60 ? '…' : '' ?></td>
                    <td><span class="badge <?= $badgeClass[$r->status] ?? 'bg-secondary' ?>"><?= e($statusLabels[$r->status] ?? (string)($r->status ?? '—')) ?></span></td>
                    <td class="small"><?= to_jalali((string)($r->created_at ?? '')) ?></td>
                    <td>
                        <?php if (($r->status ?? '') === 'pending'): ?>
                        <div class="btn-group btn-group-sm" role="group">
                            <button type="button" class="btn btn-outline-success" data-review="resolved" data-id="<?= (int)$r->id ?>" title="حل گزارش (تقلب → رد تسک)"><i class="material-icons" style="font-size:16px;">check</i></button>
                            <button type="button" class="btn btn-outline-secondary" data-review="rejected" data-id="<?= (int)$r->id ?>" title="رد گزارش"><i class="material-icons" style="font-size:16px;">close</i></button>
                        </div>
                        <?php else: ?>
                            <span class="text-muted small"><?= e((string)($r->admin_note ?? '—')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table></div>
        <?php /* FIX-R26: pager بدون window حذف — همگرایی به partial مشترک؛ فیلترهای status/reason از GET حفظ می‌شوند */
        $totalPages = (int)($pages ?? 1); if ($totalPages > 1) { include view_path('partials.pagination'); } ?>
    </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
/* FIX-X85b: اکشن بررسی گزارش — الگوی X74: کلید _csrf_token + هدر X-CSRF-Token */
(function () {
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-review]');
        if (!btn) return;
        var status = btn.getAttribute('data-review');
        var id = btn.getAttribute('data-id');
        var msg = status === 'resolved'
            ? 'گزارش حل شود؟ (اگر دلیل «تقلب» باشد، تسک به‌صورت خودکار رد می‌شود)'
            : 'گزارش رد شود؟';
        if (!window.confirm(msg)) return;
        btn.disabled = true;
        fetch('<?= $reviewUrl ?>', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify({ report_id: parseInt(id, 10), status: status, admin_note: '' })
        }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
          .then(function (res) {
              if (res.ok && res.j.success) {
                  // 🛡️ FIX-V22-01: رد تسک پیش از بستن گزارش انجام می‌شود؛ اگر تسک
                  // در وضعیت پایانیِ غیرقابل‌رد بود، کنترلر task_reject_note برمی‌گرداند —
                  // پیش از reload نمایش داده شود تا داور غافلگیر نشود.
                  if (status === 'resolved' && res.j.task_rejected === false && res.j.task_reject_note) {
                      alert(res.j.task_reject_note);
                  }
                  location.reload();
              }
              else { alert((res.j && res.j.message) || 'خطا در بررسی گزارش'); btn.disabled = false; }
          })
          .catch(function () { alert('خطای شبکه'); btn.disabled = false; });
    });
})();
</script>
<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
