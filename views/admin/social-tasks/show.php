<?php
$layout  = 'admin';
$ad      = $ad      ?? null;
$adStats = $adStats ?? null;
$executions = $executions ?? [];
ob_start();
?>
<div id="socialTasksRoot" data-tasks-base="<?= url('/admin/social-tasks') ?>" data-executions-base="<?= url('/admin/social-executions') ?>" data-trust-base="<?= url('/admin/social-trust/user') ?>" data-ad-id="<?= (int)$ad->id ?>"></div>
<?php
// FIX-R27-C: گارد null + redirect + فلش به کنترلر منتقل شد (SocialTaskController::show) —
// ویو دیگر هرگز با $ad تهی رندر نمی‌شود؛ پس data-root بالا با (int)$ad->id پیش از گارد نمی‌آید و هشدار PHP 8 منتفی است.
$s = $ad->status ?? '';
$totalEx = (int)($adStats->total_executions ?? 0);
$approved = (int)($adStats->approved ?? 0);
$rejected = (int)($adStats->rejected ?? 0);
$successRate = $totalEx > 0 ? round(($approved / $totalEx) * 100, 1) : 0;
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h4 class="mb-0">آگهی #<?= (int)$ad->id ?> — <?= e($ad->title ?? '') ?></h4>
        <span class="badge bg-info text-dark"><?= e($ad->platform ?? '') ?></span>
        <span class="badge bg-secondary"><?= e($ad->task_type ?? '') ?></span>
        <span class="badge bg-<?= $s==='active'?'success':($s==='pending_review'?'warning':($s==='rejected'?'danger':'secondary')) ?>">
            <?= $s==='active'?'فعال':($s==='pending_review'?'در انتظار':($s==='rejected'?'رد':e($s))) ?>
        </span>
    </div>
    <a href="<?= url('/admin/social-tasks') ?>" class="btn btn-outline-secondary btn-sm">برگشت</a>
</div>

<!-- KPI -->
<div class="row g-3 mb-4">
    <?php foreach ([
        ['label'=>'کل اجراها',    'val'=>$totalEx,                              'color'=>'primary'],
        ['label'=>'تأیید شده',   'val'=>$approved,                             'color'=>'success'],
        ['label'=>'رد شده',      'val'=>$rejected,                             'color'=>'danger'],
        ['label'=>'نرخ موفقیت',  'val'=>$successRate.'%',                      'color'=>'info'],
        ['label'=>'میانگین امتیاز','val'=>fa_number(number_format($adStats->avg_score??0,1)),'color'=>'secondary'],
        ['label'=>'میانگین زمان', 'val'=>(int)($adStats->avg_time??0).'s',     'color'=>'dark'],
    ] as $k): ?>
        <div class="col-6 col-md-2">
            <div class="card text-center p-3">
                <div class="text-muted small"><?= $k['label'] ?></div>
                <div class="fw-bold text-<?= $k['color'] ?>"><?= $k['val'] ?></div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4 mb-4">
    <!-- اطلاعات آگهی -->
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header fw-bold">اطلاعات آگهی</div>
            <div class="card-body">
                <?php $rows = [
                    // 🛡️ FIX-ADMIN-SHOW-CONTRACT (جاروی QA D1–D6، ۲۰۲۶-۱۰-۲۶): قبلاً این
                    // پنل با فیلدهای غایب (advertiser_name/reward/max_slots/remaining_slots)
                    // از سرویس تغذیه می‌شد → همیشه «()» و «۰» نمایش می‌داد و target_username
                    // (ستونی که در ads وجود ندارد) هشدار PHP روی صفحه می‌انداخت.
                    // نقشهٔ صحیح قرارداد سرویس (getAdByIdForAdmin: a.* + user_name/user_email):
                    'تبلیغ‌دهنده' => e($ad->user_name ?? '').' ('.e($ad->user_email ?? '').')',
                    'پاداش واحد'  => fa_number(number_format($ad->price_per_task ?? 0)).' '.(function_exists('currency_label') ? currency_label(strtolower(trim((string)($ad->currency ?? 'irt')))) : 'تومان'),
                    'ظرفیت کل'    => fa_number(number_format($ad->total_count ?? 0)),
                    'باقیمانده'   => fa_number(number_format($ad->remaining_count ?? 0)),
                    'لینک هدف'    => '<a href="'.sanitize_url($ad->target_url ?? '#').'" target="_blank" rel="noopener">'.e($ad->target_url ?? '').'</a>',
                    'نام‌کاربری'  => ($ad->target_username ?? null) ? '@'.e($ad->target_username) : '—',
                    'تاریخ ایجاد' => to_jalali($ad->created_at ?? null, 'Y/m/d') ?: '—',
                ]; ?>
                <?php foreach ($rows as $label => $val): ?>
                    <div class="d-flex border-bottom py-2">
                        <div class="text-muted small"><?= $label ?></div>
                        <div class="small"><?= $val ?></div>
                    </div>
                <?php endforeach; ?>
                <?php if (!empty($ad->description)): ?>
                    <div class="mt-2 small text-muted"><?= nl2br(e($ad->description)) ?></div>
                <?php endif; ?>
                <?php if (!empty($ad->reject_reason)): ?>
                    <div class="alert alert-danger mt-2 small mb-0">دلیل رد: <?= e($ad->reject_reason) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- عملیات ادمین -->
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header fw-bold">عملیات مدیریت</div>
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($s === 'pending_review'): ?>
                        <button class="btn btn-success" id="btn-approve">
                            <i class="material-icons align-middle">check</i> تأیید و فعال‌سازی
                        </button>
                        <button class="btn btn-danger" id="btn-reject">
                            <i class="material-icons align-middle">close</i> رد آگهی
                        </button>
                    <?php elseif ($s === 'active'): ?>
                        <button class="btn btn-warning" id="btn-pause">توقف</button>
                        <button class="btn btn-danger" id="btn-cancel">لغو + بازگشت بودجه</button>
                    <?php elseif ($s === 'paused'): ?>
                        <button class="btn btn-success" id="btn-resume">ادامه</button>
                        <button class="btn btn-danger" id="btn-cancel">لغو + بازگشت بودجه</button>
                    <?php endif; ?>
                    <!-- 🛡️ FIX-QA10-ADMIN-SHOW-TRUST-LINK (جاروی QA مستقل D1–D6، ۲۰۲۶-۱۰-۲۶):
                         جاافتادهٔ FIX-ADMIN-SHOW-CONTRACT — این خط همچنان $ad->advertiser_id
                         (property تعریف‌نشده در قرارداد getAdByIdForAdmin: a.* + user_name/user_email)
                         می‌خواند → Warning PHP روی صفحهٔ ادمین + لینک «Trust تبلیغ‌دهنده» به
                         کاربرِ صفر. تبلیغ‌دهندهٔ واقعی = مالک آگهی (user_id) — هم‌ریشهٔ فیکس کنترلر. -->
                    <a href="<?= url('/admin/social-trust/user/'.(int)($ad->user_id ?? 0)) ?>"
                       class="btn btn-outline-info">Trust تبلیغ‌دهنده</a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- لیست اجراها -->
<div class="card">
    <div class="card-header fw-bold">لیست اجراها (<?= count($executions) ?>)</div>
    <div class="table-responsive">
        <table class="table table-sm mb-0">
            <thead class="table-light">
                <tr><th>#</th><th>اجراکننده</th><th>Trust</th><th>امتیاز</th><th>تصمیم</th><th>زمان فعال</th><th>فلگ</th><th>تاریخ</th><th></th></tr>
            </thead>
            <tbody>
            <?php if (empty($executions)): ?>
                <tr><td colspan="9" class="text-center py-3 text-muted">هنوز اجرایی ثبت نشده</td></tr>
            <?php else: ?>
                <?php foreach ($executions as $ex): ?>
                    <?php $d = $ex->decision ?? ''; ?>
                    <tr>
                        <td class="small text-muted"><?= (int)$ex->id ?></td>
                        <td class="small"><?= e($ex->executor_name??'') ?></td>
                        <td><span class="badge bg-<?= ($ex->trust_score??50)>=60?'success':(($ex->trust_score??50)>=40?'warning':'danger') ?>"><?= (int)($ex->trust_score??50) ?></span></td>
                        <!-- 🎯 D4 (2026-10-26): مرز سبزِ نمایش نمره هم‌گام با آستانهٔ auto-approve (۷۰→۶۰) -->
                        <td class="small fw-bold text-<?= ($ex->task_score??0)>=60?'success':(($ex->task_score??0)>=40?'warning':'danger') ?>">
                            <?= fa_number(number_format($ex->task_score??0,1)) ?>
                        </td>
                        <td><span class="badge bg-<?= $d==='approved'?'success':($d==='rejected'?'danger':'warning') ?>">
                            <?= $d==='approved'?'تأیید':($d==='rejected'?'رد':'در انتظار') ?>
                        </span></td>
                        <td class="small"><?= (int)($ex->active_time??0) ?>s</td>
                        <td><?= $ex->flag_review ? '<span class="badge bg-danger">فلگ</span>' : '' ?></td>
                        <td class="text-muted small"><?= to_jalali($ex->created_at ?? null, 'Y/m/d') ?: '—' ?></td>
                        <td><a href="<?= url('/admin/social-executions/'.(int)$ex->id) ?>" class="btn btn-outline-secondary btn-sm">
                            <i class="material-icons">open_in_new</i>
                        </a></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>


<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/socialtasks.js') . '"></script>';
include view_path('layouts.admin'); ?>

