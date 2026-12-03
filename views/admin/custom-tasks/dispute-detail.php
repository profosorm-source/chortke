<?php
$title = 'جزئیات اختلاف تسک سفارشی';
$statusLabels = [
    'open' => 'باز', 'open_peer' => 'باز', 'under_review' => 'در حال بررسی', 'escalated' => 'ارجاع به ادمین',
    'resolved_for_executor' => 'حل به نفع مجری', 'resolved_for_advertiser' => 'حل به نفع تبلیغ‌دهنده', 'resolved_admin' => 'حل‌شده', 'closed' => 'بسته'
];
$closed = in_array((string)$dispute->status, ['resolved_for_executor','resolved_for_advertiser','resolved_admin','closed'], true);
ob_start();
?>
<div id="customTasksRoot" data-resolve-url="<?= url('/admin/custom-tasks/disputes/resolve') ?>"></div>

<div class="content-header d-flex justify-content-between align-items-center">
  <div><h4 class="page-title mb-1"><i class="material-icons text-danger">gavel</i> اختلاف #<?= (int)$dispute->id ?></h4><p class="text-muted mb-0">پرونده تسک: <?= e($dispute->task_title ?? '—') ?></p></div>
  <a href="<?= url('/admin/custom-tasks/disputes') ?>" class="btn btn-outline-secondary btn-sm"><i class="material-icons">arrow_forward</i> بازگشت</a>
</div>

<div class="row mt-3">
  <div class="col-lg-4">
    <div class="card mb-3"><div class="card-body">
      <h5 class="fw-bold mb-3">اطلاعات پرونده</h5>
      <div class="d-flex justify-content-between border-bottom py-2"><span>وضعیت</span><span class="badge bg-<?= $closed ? 'success' : 'warning' ?>"><?= e($statusLabels[$dispute->status] ?? $dispute->status) ?></span></div>
      <div class="d-flex justify-content-between border-bottom py-2"><span>مجری</span><strong><?= e($dispute->worker_name ?? '—') ?></strong></div>
      <div class="d-flex justify-content-between border-bottom py-2"><span>تبلیغ‌دهنده</span><strong><?= e($dispute->advertiser_name ?? '—') ?></strong></div>
      <div class="d-flex justify-content-between border-bottom py-2"><span>پاداش</span><strong><?= /* FIX-M22-MED (T22-13/D3-N7): اعشار و برچسب از ارز ردیف — قبلاً کد خام irt/usdt چاپ می‌شد و اعشار تتر می‌افتاد */ money_label($dispute->reward_amount ?? 0, (string)($dispute->reward_currency ?? 'irt')) ?></strong></div>
      <div class="mt-3"><small class="text-muted">دلیل اختلاف</small><div class="alert alert-warning mt-1 mb-0"><?= nl2br(e($dispute->reason ?? '')) ?></div></div>
      <?php if (!empty($dispute->rejection_reason)): ?><div class="mt-3"><small class="text-muted">دلیل رد اولیه</small><div class="alert alert-danger mt-1 mb-0"><?= nl2br(e($dispute->rejection_reason)) ?></div></div><?php endif; ?>
    </div></div>

    <?php if (!$closed): ?>
    <div class="card"><div class="card-body">
      <h5 class="fw-bold mb-3">داوری سریع</h5>
      <?php /* 🛡️ FIX-M22-06: هر دکمه تصمیم اولیهٔ خودش را با data-decision مشخص می‌کند
         (قبلاً هر دو دکمهٔ btn-resolve دیالوگ واحدی با پیش‌فرض executor باز می‌کردند و
         ادمین «حل میانه» می‌زد ولی ناخواسته پرداخت کامل ثبت می‌شد) */ ?>
      <button class="btn btn-success w-100 mb-2 btn-resolve" data-id="<?= (int)$dispute->id ?>" data-reason="<?= e($dispute->reason ?? '') ?>" data-decision="executor">حل به نفع مجری و پرداخت</button>
      <button class="btn btn-warning w-100 mb-2 btn-resolve" data-id="<?= (int)$dispute->id ?>" data-reason="<?= e($dispute->reason ?? '') ?>" data-decision="split">حل میانه / پرداخت درصدی</button>
      <?php /* 🛡️ FIX-M22-06: این دکمه قبلاً بدون تأییدیه مستقیم POST می‌زد و پاسخ را نادیده می‌گرفت؛ اکنون با همان دیالوگ واحد و پیش‌انتخاب advertiser */ ?>
      <button class="btn btn-outline-danger w-100 mb-2 btn-resolve" data-id="<?= (int)$dispute->id ?>" data-reason="<?= e($dispute->reason ?? '') ?>" data-decision="advertiser">حل به نفع تبلیغ‌دهنده (رد ارسال)</button>
    </div></div>
    <?php endif; ?>
  </div>

  <div class="col-lg-8">
    <?php /* 🛡️ FIX-M22-05: داوری اختلاف بدون دیدن مدرک ممنوع — فیلدها از findDetailWithSubmission
       از قبل در $dispute موجودند ولی هیچ ویویی آن‌ها را رندر نمی‌کرد؛ فایل از مسیر کنترل‌شدهٔ
       /file/view/task-proofs سرو می‌شود که برای ادمین مجاز است */ ?>
    <div class="card mb-3"><div class="card-body">
      <h5 class="fw-bold mb-3"><i class="material-icons align-middle text-primary">fact_check</i> مدرک ارسالی مجری</h5>
      <?php if (!empty($dispute->proof_url)): ?>
        <div class="mb-1">لینک: <a href="<?= sanitize_url($dispute->proof_url) ?>" rel="noopener noreferrer" target="_blank"><?= e($dispute->proof_url) ?></a></div>
      <?php endif; ?>
      <?php if (!empty($dispute->proof_file)): ?>
        <div class="mb-1">فایل: <a href="<?= url('/file/view/task-proofs/' . rawurlencode(basename($dispute->proof_file))) ?>" target="_blank">دانلود فایل مدرک</a></div>
      <?php endif; ?>
      <?php if (!empty($dispute->proof_code)): ?>
        <div class="mb-1">کد: <code><?= e($dispute->proof_code) ?></code></div>
      <?php endif; ?>
      <?php if (!empty($dispute->proof_text)): ?>
        <div class="text-muted mt-2" style="white-space:pre-line;"><?= e($dispute->proof_text) ?></div>
      <?php endif; ?>
      <?php if (empty($dispute->proof_url) && empty($dispute->proof_file) && empty($dispute->proof_code) && empty($dispute->proof_text)): ?>
        <div class="text-center text-muted py-3">مدرکی ثبت نشده است.</div>
      <?php endif; ?>
    </div></div>

    <div class="card"><div class="card-body">
      <h5 class="fw-bold mb-3"><i class="material-icons align-middle">forum</i> گفت‌وگوی پرونده</h5>
      <?php if (empty($messages)): ?>
        <div class="text-center text-muted py-4">پیامی ثبت نشده است.</div>
      <?php else: ?>
        <?php foreach ($messages as $msg): ?>
          <div class="p-3 mb-2 rounded border <?= ($msg->role ?? '') === 'admin' ? 'bg-light' : '' ?>">
            <div class="d-flex justify-content-between"><strong><?= e(($msg->role ?? '') === 'admin' ? 'ادمین' : ($msg->sender_name ?? 'کاربر')) ?></strong><small class="text-muted"><?= /* 🧹 FIX-COSMET-05 (A2-N10/پایین): تاریخ جلالی به‌جای substr خام میلادی (هم‌الگوی disputes.php:87) */ e(to_jalali((string)($msg->created_at ?? ''), 'Y/m/d H:i')) ?></small></div>
            <div class="mt-2"><?= nl2br(e($msg->message)) ?></div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <?php if (!$closed): ?>
      <form method="POST" action="<?= url('/admin/custom-tasks/disputes/' . (int)$dispute->id . '/reply') ?>" class="mt-3">
        <?= csrf_field() ?>
        <label class="form-label">پیام ادمین</label>
        <textarea name="message" class="form-control" rows="3" placeholder="پیام یا توضیح تکمیلی برای طرفین..."></textarea>
        <button class="btn btn-primary mt-2" type="submit">ارسال پیام</button>
      </form>
      <?php endif; ?>
    </div></div>
  </div>
</div>

<?php
$content = ob_get_clean();
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/customtasks.js') . '"></script>';
include view_path('layouts.admin');
?>
