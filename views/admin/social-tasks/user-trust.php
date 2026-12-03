<?php
$layout      = 'admin';
$user        = $user        ?? null;
$trust       = $trust       ?? 50;
$weekly      = $weekly      ?? [];
$history     = $history     ?? [];
$restriction = $restriction ?? ['level'=>'clean','task_ratio'=>1,'reward_ratio'=>1];
ob_start();
?>
<div id="socialTasksRoot" data-tasks-base="<?= url('/admin/social-tasks') ?>" data-executions-base="<?= url('/admin/social-executions') ?>" data-trust-base="<?= url('/admin/social-trust/user') ?>" data-user-id="<?= (int)$user->id ?>"></div>
<?php /* FIX-R27-C: گارد null + redirect + فلش به SocialTaskController::userTrust منتقل شد — $user تضمیناً غیرتهی است؛ data-root بالا امن است */ ?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-0">Trust کاربر: <?= e($user->full_name??'') ?></h4>
        <small class="text-muted"><?= e($user->email??'') ?></small>
    </div>
    <a href="<?= url('/admin/social-trust') ?>" class="btn btn-outline-secondary btn-sm">برگشت</a>
</div>

<div class="row g-4 mb-4">
    <div class="col-md-4">
        <div class="card text-center p-4">
            <div class="text-muted mb-2">Trust Score</div>
            <div class="display-4 fw-bold text-<?= $trust>=60?'success':($trust>=40?'warning':'danger') ?>"><?= $trust ?></div>
            <div class="progress mt-2">
                <!-- FIX-M-VIEW-PBAR: نوار بدون width همیشه خالی رندر می‌شد — الگوی فیکس راند ۲ (analytics) -->
                <div class="progress-bar bg-<?= $trust>=60?'success':($trust>=40?'warning':'danger') ?> aggr-cleaned" role="progressbar" style="width: <?= e(max(0, min(100, (float)$trust))) ?>%;" aria-valuenow="<?= e((float)$trust) ?>" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
            <div class="mt-3">
                <span class="badge bg-<?= $restriction['level']==='clean'?'success':($restriction['level']==='low'?'info':($restriction['level']==='medium'?'warning':'danger')) ?> fs-6">
                    محدودیت: <?= $restriction['level'] ?>
                </span>
                <div class="small text-muted mt-1">
                    <?= round($restriction['task_ratio']*100) ?>% تسک |
                    <?= round($restriction['reward_ratio']*100) ?>% پاداش
                </div>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header fw-bold">آمار ۷ روز اخیر</div>
            <div class="card-body small">
                <?php foreach ([
                    'کل تسک‌ها'           => $weekly['total']??0,
                    'تسک خوب (score≥70)'  => $weekly['good_tasks']??0,
                    'رد شده'              => $weekly['rejected']??0,
                    'soft_approved'       => $weekly['soft_approved']??0,
                    'میانگین امتیاز'      => fa_number(number_format($weekly['avg_score']??0,1)),
                ] as $l=>$v): ?>
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <span class="text-muted"><?= $l ?></span>
                        <span><?= $v ?></span>
                    </div>
                <?php endforeach; ?>
                <?php if (($weekly['rejected']??0)===0 && ($weekly['good_tasks']??0)>=5): ?>
                    <div class="alert alert-success mt-2 small mb-0">واجد شرایط بهبود Trust هفتگی</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header fw-bold">تنظیم دستی Trust</div>
            <div class="card-body">
                <div class="mb-2">
                    <label class="form-label small">مقدار تغییر (مثبت/منفی)</label>
                    <input type="number" id="trust-delta" class="form-control form-control-sm" step="1" min="-100" max="100" placeholder="مثلاً +5 یا -10">
                </div>
                <div class="mb-2">
                    <label class="form-label small">دلیل <span class="text-danger">*</span></label>
                    <textarea id="trust-reason" class="form-control form-control-sm" rows="2" placeholder="الزامی..."></textarea>
                </div>
                <button id="btn-adjust" class="btn btn-warning btn-sm w-100">اعمال تغییر</button>
                <div id="adjust-result" class="mt-2 small"></div>
            </div>
        </div>
    </div>
</div>

<!-- تاریخچه تغییرات Trust -->
<div class="card">
    <div class="card-header fw-bold">تاریخچه تغییرات Trust Score</div>
    <div class="table-responsive">
        <table class="table table-sm mb-0">
            <thead class="table-light">
                <tr><th>منبع</th><th>تغییر</th><th>جزئیات</th><th>تاریخ</th></tr>
            </thead>
            <tbody>
            <?php if (empty($history)): ?>
                <tr><td colspan="4" class="text-center py-3 text-muted">تاریخچه‌ای وجود ندارد</td></tr>
            <?php else: ?>
                <?php foreach ($history as $h): ?>
                    <?php $delta = (float)($h->delta??0); ?>
                    <tr>
                        <td class="small"><?= e($h->source??'') ?></td>
                        <td class="fw-bold text-<?= $delta>0?'success':'danger' ?>">
                            <?= $delta>0?'+':'' ?><?= $delta ?>
                        </td>
                        <td class="small text-muted">
                            <?php $meta = json_decode($h->meta_json??'{}', true); ?>
                            <?= e($meta['reason'] ?? ($meta['decision'] ?? '')) ?>
                        </td>
                        <td class="small text-muted"><?= to_jalali($h->created_at ?? null, 'Y/m/d H:i') ?: '—' ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>


<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/socialtasks.js') . '"></script>';
include view_path('layouts.admin'); ?>

