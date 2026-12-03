<?php
$title = 'گزارش‌های تخلف ویترین';
ob_start();
?>

<div class="container-fluid">

  <!-- هدر -->
  <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
      <h4 class="page-title mb-1">
        <span class="material-icons text-warning align-middle">flag</span>
        گزارش‌های تخلف ویترین
      </h4>
      <p class="text-muted mb-0">
        همهٔ گزارش‌های ثبت‌شده روی آگهی‌ها (حتی زیر آستانهٔ آلارم) — 🛡️ FIX-R49-N21
      </p>
    </div>
    <a href="<?= url('/admin/vitrine') ?>" class="btn btn-outline-secondary btn-sm">
      <span class="material-icons">arrow_forward</span> بازگشت به مدیریت ویترین
    </a>
  </div>

  <!-- فیلتر وضعیت -->
  <div class="mb-3 d-flex gap-2 flex-wrap">
    <a href="<?= url('/admin/vitrine/reports') ?>"
       class="btn btn-sm <?= $status === '' ? 'btn-primary' : 'btn-outline-primary' ?>">همه</a>
    <a href="<?= url('/admin/vitrine/reports?status=pending') ?>"
       class="btn btn-sm <?= $status === 'pending' ? 'btn-primary' : 'btn-outline-primary' ?>">در انتظار بررسی</a>
    <span class="badge bg-secondary align-self-center">مجموع: <?= e((string)$total) ?></span>
  </div>

  <div class="card">
    <div class="card-body table-responsive">
      <?php if (empty($reports)): ?>
      <div class="text-muted text-center py-4">گزارشی ثبت نشده است.</div>
      <?php else: ?>
      <table class="table table-hover align-middle">
        <thead>
          <tr>
            <th>#</th>
            <th>آگهی</th>
            <th>گزارش‌دهنده</th>
            <th>فروشنده</th>
            <th>دلیل</th>
            <th>توضیحات</th>
            <th>وضعیت</th>
            <th>تاریخ</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($reports as $r): ?>
          <tr>
            <td><?= e((string)($r->id ?? '')) ?></td>
            <td>
              <span class="fw-medium"><?= e($r->listing_title ?? '—') ?></span>
              <div class="text-muted small">شناسهٔ آگهی: <?= e((string)($r->listing_id ?? '')) ?></div>
            </td>
            <td>
              <?= e($r->reporter_name ?? '—') ?>
              <div class="text-muted small"><?= e($r->reporter_email ?? '') ?></div>
            </td>
            <td><?= e($r->seller_name ?? ('#' . ($r->seller_id ?? '?'))) ?></td>
            <td><span class="badge bg-warning text-dark"><?= e($r->reason ?? '') ?></span></td>
            <td class="small" style="max-width: 260px;"><?= nl2br(e($r->description ?? '')) ?></td>
            <td>
              <?php $st = $r->status ?? ''; ?>
              <span class="badge bg-<?= $st === 'pending' ? 'secondary' : ($st === 'reviewed' ? 'info' : 'success') ?>">
                <?= e($st !== '' ? $st : '—') ?>
              </span>
            </td>
            <td class="small text-muted" dir="ltr"><?= e(substr((string)($r->created_at ?? ''), 0, 16)) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
  </div>

  <?php if (($pages ?? 1) > 1): ?>
  <nav class="mt-3">
    <ul class="pagination justify-content-center">
      <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
        <a class="page-link" href="<?= url('/admin/vitrine/reports' . ($status !== '' ? '?status=' . urlencode($status) : '?') . 'page=' . max(1, $page - 1)) ?>">قبلی</a>
      </li>
      <li class="page-item disabled"><span class="page-link">صفحه <?= e((string)$page) ?> از <?= e((string)$pages) ?></span></li>
      <li class="page-item <?= ($page >= $pages) ? 'disabled' : '' ?>">
        <a class="page-link" href="<?= url('/admin/vitrine/reports' . ($status !== '' ? '?status=' . urlencode($status) : '?') . 'page=' . min($pages, $page + 1)) ?>">بعدی</a>
      </li>
    </ul>
  </nav>
  <?php endif; ?>

</div>
