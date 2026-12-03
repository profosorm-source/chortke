<?php
$layout       = 'admin';
$exec         = $exec         ?? null;
$behaviorData = $behaviorData ?? [];
$trustScore   = $trustScore   ?? 50;
$restriction  = $restriction  ?? ['level'=>'clean'];
ob_start();
?>
<div id="socialTasksRoot" data-tasks-base="<?= url('/admin/social-tasks') ?>" data-executions-base="<?= url('/admin/social-executions') ?>" data-trust-base="<?= url('/admin/social-trust/user') ?>" data-exec-id="<?= (int)$exec->id ?>"></div>
<?php
// FIX-R27-C: گارد null + redirect + فلش به کنترلر منتقل شد (SocialTaskController::executionShow) —
// ویو دیگر هرگز با $exec تهی رندر نمی‌شود؛ پس data-root بالا با (int)$exec->id امن است.
$d = $exec->decision ?? '';
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0">اجرا #<?= (int)$exec->id ?></h4>
    <a href="<?= url('/admin/social-executions') ?>" class="btn btn-outline-secondary btn-sm">برگشت</a>
</div>

<div class="row g-4 mb-4">
    <!-- اطلاعات اجرا -->
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header fw-bold">اطلاعات اجراکننده</div>
            <div class="card-body small">
                <div class="mb-2"><span class="text-muted">نام:</span> <strong><?= e($exec->executor_name??'') ?></strong></div>
                <div class="mb-2"><span class="text-muted">ایمیل:</span> <?= e($exec->executor_email??'') ?></div>
                <div class="mb-2"><span class="text-muted">Trust Score:</span>
                    <span class="badge bg-<?= $trustScore>=60?'success':($trustScore>=40?'warning':'danger') ?> fs-6"><?= $trustScore ?></span>
                </div>
                <div class="mb-2"><span class="text-muted">سطح محدودیت:</span>
                    <span class="badge bg-<?= $restriction['level']==='clean'?'success':($restriction['level']==='low'?'info':($restriction['level']==='medium'?'warning':'danger')) ?>">
                        <?= $restriction['level'] ?>
                    </span>
                </div>
                <div class="mb-2"><span class="text-muted">آگهی:</span> <?= e($exec->ad_title??'') ?></div>
                <div class="mb-2"><span class="text-muted">پلتفرم:</span> <?= e($exec->platform??'') ?> / <?= e($exec->task_type??'') ?></div>
                <div class="mb-2"><span class="text-muted">IP:</span> <?= e($exec->ip_address??'—') ?></div>
                <div class="mb-2"><span class="text-muted">تاریخ:</span> <?= e($exec->created_at??'') ?></div>
            </div>
        </div>
    </div>

    <!-- نتیجه سیستم -->
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header fw-bold">نتیجه سیستم</div>
            <div class="card-body small">
                <div class="mb-3 text-center">
                    <span class="badge fs-5 bg-<?= $d==='approved'?'success':($d==='rejected'?'danger':'warning') ?>">
                        <?= $d==='approved'?'تأیید شده':($d==='rejected'?'رد شده':'در انتظار') ?>
                    </span>
                </div>
                <?php foreach ([
                    'Task Score'       => fa_number(number_format($exec->task_score??0,1)),
                    'Time Score'       => (int)($exec->time_score??0),
                    'Interaction Score'=> (int)($exec->interaction_score??0),
                    'Behavior Score'   => (int)($exec->behavior_score??0),
                    'Trust Score'      => (int)($exec->trust_score??0),
                    'Risk Score'       => (int)($exec->risk_score??0),
                    'زمان فعال'        => (int)($exec->active_time??0).'s',
                    'دلیل تصمیم'       => e($exec->decision_reason??'—'),
                    'فلگ'              => $exec->flag_review ? '<span class="badge bg-danger">بله</span>' : 'خیر',
                ] as $label => $val): ?>
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <span class="text-muted"><?= $label ?></span>
                        <span><?= $val ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Override -->
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header fw-bold">Override تصمیم</div>
            <div class="card-body">
                <div class="mb-2">
                    <label class="form-label small fw-bold">تصمیم جدید</label>
                    <select id="override-decision" class="form-select form-select-sm">
                        <option value="approved">تأیید (approved)</option>
                        <option value="soft_approved">در انتظار (soft_approved)</option>
                        <option value="rejected">رد (rejected)</option>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-bold">دلیل override <span class="text-danger">*</span></label>
                    <textarea id="override-reason" class="form-control form-control-sm" rows="2" placeholder="الزامی..."></textarea>
                </div>
                <button id="btn-override" class="btn btn-warning btn-sm w-100">اعمال Override</button>

                <hr>
                <div class="mb-2">
                    <label class="form-label small fw-bold">فلگ برای بررسی</label>
                    <input type="text" id="flag-note" class="form-control form-control-sm mb-1" placeholder="توضیح (اختیاری)">
                    <button id="btn-flag" class="btn btn-danger btn-sm w-100">فلگ کردن</button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
// 🎯 D1 (تصمیم مالک ۲۰۲۶-۱۰-۲۶): کارت «حکم دوربین (وریفایر سروری)» —
// نمایش verdict/امتیاز/spot/attestation آخرین رکورد وریفایر همین اجرا.
$camera            = $camera ?? null;
$cameraContribution    = $cameraContribution ?? null;
$cameraContributionCap = $cameraContributionCap ?? null;
$serverAnalysis = [];
if ($camera && !empty($camera->server_analysis)) {
    $decodedAnalysis = json_decode((string)$camera->server_analysis, true);
    $serverAnalysis = is_array($decodedAnalysis) ? $decodedAnalysis : [];
}
$verdictValue = str_value($camera->server_verdict ?? '');
?>
<?php if ($camera !== null): ?>
<div class="card mb-4">
    <div class="card-header fw-bold d-flex justify-content-between align-items-center">
        <span>حکم دوربین (وریفایر سروری)</span>
        <span class="text-muted small">آخرین رکورد #<?= (int)$camera->id ?> — <?= e(to_jalali($camera->created_at ?? null, 'Y/m/d H:i') ?: '—') ?></span>
    </div>
    <div class="card-body small">
        <div class="row g-4">
            <div class="col-md-4">
                <div class="mb-3 text-center">
                    <?php if ($verdictValue === 'pass'): ?>
                        <span class="badge fs-4 bg-success">تأیید (pass)</span>
                    <?php elseif ($verdictValue === 'weak'): ?>
                        <span class="badge fs-4 bg-warning text-dark">ضعیف (weak)</span>
                    <?php elseif ($verdictValue === 'fail'): ?>
                        <span class="badge fs-4 bg-danger">رد (fail)</span>
                    <?php else: ?>
                        <span class="badge fs-4 bg-secondary">بدون حکم (<?= e(str_value($camera->status ?? '—')) ?>)</span>
                    <?php endif; ?>
                </div>
                <?php foreach ([
                    'وضعیت رکورد'  => e(str_value($camera->status ?? '—')),
                    'امتیاز سرور'  => $camera->server_score !== null ? fa_number(number_format((float)$camera->server_score, 1)) : '—',
                    'امتیاز کلاینت (ادعایی)' => $camera->camera_score !== null ? fa_number(number_format((float)$camera->camera_score, 1)) : '—',
                    'تعداد فریم'   => fa_number((string)(int)($camera->frame_count ?? 0)),
                ] as $label => $val): ?>
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <span class="text-muted"><?= $label ?></span>
                        <span><?= $val ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="col-md-4">
                <?php $spotBadge = match (str_value($camera->spot_check_status ?? '')) {
                    'match' => '<span class="badge bg-success">هم‌خوان (match)</span>',
                    'fail'  => '<span class="badge bg-danger">ناهم‌خوان/خراب</span>',
                    default => '<span class="text-muted">—</span>',
                }; ?>
                <?php foreach ([
                    'نمونه‌گیری spot' => ((int)($camera->spot_required ?? 0) === 1)
                        ? '<span class="badge bg-info text-dark">لازم بود</span>'
                        : '<span class="text-muted">نمونه نشد</span>',
                    'رضایت کاربر'    => ((int)($camera->spot_consent ?? 0) === 1)
                        ? '<span class="badge bg-success">داده شد</span>'
                        : '<span class="badge bg-secondary">نداده</span>',
                    'نتیجه spot'     => $spotBadge,
                    'attestation'    => e(str_value($camera->attestation_status ?? '—')) ?: '—',
                    'nonce مصرف‌شده' => $camera->nonce_consumed_at ? '<span class="badge bg-success">بله</span>' : '<span class="badge bg-secondary">خیر</span>',
                ] as $label => $val): ?>
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <span class="text-muted"><?= $label ?></span>
                        <span><?= $val ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="col-md-4">
                <?php $contributionShown = $cameraContribution !== null
                    ? fa_number(number_format((float)$cameraContribution, 2)) . ($cameraContributionCap !== null ? ' <span class="text-muted">(سقف ' . fa_number((string)(int)$cameraContributionCap) . ')</span>' : '')
                    : '—'; ?>
                <?php foreach ([
                    'سهم مؤثر در نمره' => $contributionShown,
                    'زمان حکم'         => e(to_jalali($camera->completed_at ?? null, 'Y/m/d H:i') ?: '—'),
                    'انقضای چالش'      => e(to_jalali($camera->expires_at ?? null, 'Y/m/d H:i') ?: '—'),
                    'روش'              => e(str_value($camera->method ?? '—')),
                ] as $label => $val): ?>
                    <div class="d-flex justify-content-between border-bottom py-1">
                        <span class="text-muted"><?= $label ?></span>
                        <span><?= $val ?></span>
                    </div>
                <?php endforeach; ?>
                <div class="text-muted mt-2">سهم مؤثر فقط با حکم pass سروری و با سقفِ تنظیمی به نمرهٔ نهایی می‌نشیند (گیت fail-closed).</div>
            </div>
        </div>
        <?php if (!empty($serverAnalysis['findings']) && is_array($serverAnalysis['findings'])): ?>
            <hr>
            <div class="text-muted mb-1">یافته‌های تحلیل سرور (server findings):</div>
            <div class="d-flex flex-wrap gap-1">
                <?php foreach ($serverAnalysis['findings'] as $finding): ?>
                    <span class="badge bg-light text-dark border"><?= e(str_value($finding)) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php elseif (str_value($exec->verification_method ?? '') === 'mobile_camera'): ?>
<div class="alert alert-warning small mb-4">
    این اجرا با روش «دوربین موبایل» ثبت شده اما هیچ رکورد وریفایر دوربینی برای آن یافت نشد —
    برای بررسی، جداول <code>social_camera_requests</code> را کنترل کنید.
</div>
<?php endif; ?>

<!-- Behavior Data -->
<?php if (!empty($behaviorData)): ?>
<div class="card">
    <div class="card-header fw-bold">Behavior Signals</div>
    <div class="card-body">
        <div class="row g-2">
            <?php foreach ($behaviorData as $key => $val): ?>
                <?php if (!is_array($val)): ?>
                    <div class="col-6 col-md-3">
                        <div class="bg-light rounded p-2 small">
                            <div class="text-muted"><?= e($key) ?></div>
                            <div class="fw-bold"><?= e((string)$val) ?></div>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>


<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/socialtasks.js') . '"></script>';
include view_path('layouts.admin'); ?>

