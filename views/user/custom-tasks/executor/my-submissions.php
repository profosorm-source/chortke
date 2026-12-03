<?php $layout='user'; $page = (int)($page ?? 1); ob_start(); ?>
<div class="content-header d-flex justify-content-between align-items-center">
  <div>
    <h4 class="page-title mb-1"><span class="material-icons text-primary">assignment_turned_in</span> <?= /* FIX-M22-MED (D3-N13): عنوان غلط «Adtask» — این صفحه اجراهای تسک سفارشی است */ 'اجراهای تسک سفارشی من' ?></h4>
    <p class="text-muted mb-0 text-12">تسک‌هایی که انجام داده‌اید</p>
  </div>
  <a href="<?= url('/tasks?type=custom_task') ?>" class="btn btn-outline-primary btn-sm">
    <span class="material-icons icon-sm align-middle">work_outline</span> تسک‌های موجود
  </a>
</div>

<?php if(empty($submissions)): ?>
<div class="card mt-4">
  <div class="card-body text-center py-5">
    <span class="material-icons text-muted icon-xl">assignment</span>
    <h5 class="mt-3 text-muted">هنوز تسکی انجام نداده‌اید</h5>
    <a href="<?= url('/tasks?type=custom_task') ?>" class="btn btn-primary mt-2">دیدن تسک‌های موجود</a>
  </div>
</div>
<?php else: ?>
<div class="card mt-3">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>تسک</th>
            <th>پاداش</th>
            <th>وضعیت</th>
            <th>تاریخ ارسال</th>
            <th>توضیح</th>
            <th>عملیات</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach($submissions as $sub): ?>
          <tr>
            <td>
              <div class="fw-bold"><?= e(mb_substr($sub->task_title ?? '—', 0, 50)) ?></div>
              <small class="text-muted">#<?= /* FIX-M22-MED (D3-N12): خروجی داینامیک escape شد */ e((string)($sub->task_id ?? '')) ?></small>
            </td>
            <td class="text-success fw-bold"><?= /* FIX-M22-MED (T22-13): پاداش با اعشار/برچسب از ارز ردیف (reward_currency؛ فالبک ارز آگهی از JOIN) — قبلاً بدون اعشار برای تتر */ money_label($sub->reward_amount ?? 0, (string)($sub->reward_currency ?? $sub->task_currency ?? 'irt')) ?></td>
            <td>
              <?php
                $sc = ['pending'=>'warning','approved'=>'success','rejected'=>'danger','in_progress'=>'info','submitted'=>'primary','disputed'=>'warning','expired'=>'secondary','resolved_split'=>'info'];
                /* 🧹 FIX-COSMET-02 (A2-N7/پایین): resolved_split (تسویه توافقی DisputeService) به هر دو نقشه
                   اضافه شد — قبلاً کلید خام در این ویو رندر می‌شد (هم‌خانوادهٔ سرستون ادمین). */
                $sl = ['pending'=>'در انتظار','approved'=>'تایید شد ✓','rejected'=>'رد شد','in_progress'=>'در حال انجام','submitted'=>'ارسال شده','disputed'=>'در اختلاف','expired'=>'منقضی','resolved_split'=>'تسویه اختلاف (تقسیم)'];
                $st = $sub->status ?? 'pending';
              ?>
              <span class="badge bg-<?= $sc[$st] ?? 'secondary' ?>"><?= e($sl[$st] ?? (string)$st) /* FIX-R36-W3 (F-A4-02): fallback خام status → escape کامل */ ?></span>
            </td>
            <td class="text-12"><?= /* FIX-M22-MED (D3-N15): تاریخ جلالی به‌جای substr خام (الگوی to_jalali ادمین) */ to_jalali($sub->created_at ?? '', 'Y/m/d H:i') ?></td>
            <td>
              <?php if(!empty($sub->rejection_reason)): ?>
              <small class="text-danger"><?= e(mb_substr($sub->rejection_reason, 0, 50)) ?></small>
              <?php elseif(!empty($sub->proof_text)): ?>
              <small class="text-muted"><?= e(mb_substr($sub->proof_text, 0, 50)) ?></small>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td>
              <?php if(($sub->status ?? '') === 'in_progress'): ?>
                <a class="btn btn-primary btn-sm" href="<?= url('/custom-tasks/submissions/' . (int)$sub->id . '/proof') ?>">ارسال مدرک</a>
              <?php elseif(($sub->status ?? '') === 'submitted'): ?>
                <span class="badge bg-info">منتظر بررسی</span>
              <?php elseif(($sub->status ?? '') === 'rejected'): ?>
                <form method="POST" action="<?= url('/custom-tasks/submissions/' . (int)$sub->id . '/dispute-action') ?>" class="d-flex gap-1 align-items-center">
                  <?= csrf_field() ?>
                  <input type="text" name="reason" class="form-control form-control-sm" placeholder="دلیل اختلاف" style="min-width:160px">
                  <button class="btn btn-warning btn-sm" type="submit">ثبت اختلاف</button>
                </form>
              <?php elseif(($sub->status ?? '') === 'disputed'): ?>
                <a class="btn btn-outline-warning btn-sm" href="<?= url('/custom-tasks/disputes-list') ?>">مشاهده اختلاف</a>
              <?php else: ?>
                <span class="text-muted">—</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php
/* FIX-M22-MED (T22-20): صفحه‌بندی — لینک‌های قبلی ?page=N بودند ولی کنترلر
   صفحه را نادیده می‌گرفت (همیشه ۱۰۰ ردیف اول). قرارداد: کنترلر اینجا
   $page/$totalPages (یا $pages) را از شمارش واقعی پاس می‌دهد (LIMIT/OFFSET).
   رندر با partial مشترک views/partials/pagination.php (پنجرهٔ لغزنده + ?page=N). */
$totalPages = (int)($totalPages ?? $pages ?? 1);
if ($totalPages > 1): ?>
<?php include view_path('partials.pagination'); ?>
<?php endif; ?>
<?php endif; ?>

<?php
$content = ob_get_clean();
include view_path('layouts.' . $layout);
?>