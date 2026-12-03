<?php
/**
 * X372 (راند ۹۳): صف بررسی گزارش‌های تخلف کاربران — جدول fraud_reports
 * سبک خانوادهٔ /admin/fraud (آینهٔ logs.php / ip-blacklist.php): Bootstrap-lite،
 * e() روی همهٔ خروجی‌ها، csrf_field() روی هر POST، to_jalali برای زمان.
 * توجه: هیچ coerce (array)/(object) در ویو — سرویس دادهٔ تایپ‌شده می‌دهد (X367-ب).
 */
$title = 'گزارش‌های تخلف کاربران';
/** @var list<\stdClass> $reports */
$reports  = $reports ?? [];
$status   = (string)($status ?? 'pending');
$page     = (int)($page ?? 1);
$totalPages = max(1, (int)($totalPages ?? 1));
$total    = (int)($total ?? 0);
/** @var array{pending: int, reviewed_30d: int, dismissed_30d: int} $counts */
$counts = [
    'pending'       => (int)($counts['pending'] ?? 0),
    'reviewed_30d'  => (int)($counts['reviewed_30d'] ?? 0),
    'dismissed_30d' => (int)($counts['dismissed_30d'] ?? 0),
];
/** @var array<string, string> $reasons */
$reasons = $reasons ?? [];

$statusLabels = [
    'pending'   => 'در انتظار',
    'reviewed'  => 'بررسی شد',
    'dismissed' => 'رد شد',
];
$statusBadge = [
    'pending'   => 'badge-warning',
    'reviewed'  => 'badge-success',
    'dismissed' => 'badge-secondary',
];

ob_start();
?>

<div class="container-fluid">
    <h4 class="mb-4">گزارش‌های تخلف کاربران</h4>

    <!-- نوار شمارش‌ها (آمار صادقانه از monthlyStats) -->
    <div class="row mb-4">
        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <h5 class="mb-0 text-warning"><?= fa_number(number_format($counts['pending'])) ?></h5>
                    <small class="text-muted">در انتظار بررسی (کل صف)</small>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <h5 class="mb-0 text-success"><?= fa_number(number_format($counts['reviewed_30d'])) ?></h5>
                    <small class="text-muted">بررسی‌شده (۳۰ روز اخیر)</small>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <h5 class="mb-0 text-muted"><?= fa_number(number_format($counts['dismissed_30d'])) ?></h5>
                    <small class="text-muted">ردشده (۳۰ روز اخیر)</small>
                </div>
            </div>
        </div>
    </div>

    <!-- فیلتر وضعیت -->
    <div class="card mb-3">
        <div class="card-body py-2">
            <form method="GET" action="<?= url('/admin/fraud/reports') ?>" class="row row-cols-auto g-2 align-items-center">
                <?php /* FIX-R15B (Low-28): form-inline/mr-2 BS4 در BS5 حذف شده‌اند → utilities BS5 */ ?>
                <label class="col-auto mb-0">وضعیت:</label>
                <select name="status" class="form-select form-select-sm col-auto" data-action="__submit-form">
                    <?php // FIX-S20-V23: سابمیت خودکار فرم با قرارداد data-action (بدون هندلر inline) ?>
                    <option value="pending"   <?= $status === 'pending'   ? 'selected' : '' ?>>در انتظار</option>
                    <option value="reviewed"  <?= $status === 'reviewed'  ? 'selected' : '' ?>>بررسی‌شده</option>
                    <option value="dismissed" <?= $status === 'dismissed' ? 'selected' : '' ?>>ردشده</option>
                    <option value="all"       <?= $status === 'all'       ? 'selected' : '' ?>>همه</option>
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-secondary">اعمال</button></noscript>
                <small class="text-muted ms-3">مجموع نتایج: <?= fa_number(number_format($total)) ?></small>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>گزارش‌دهنده</th>
                            <th>گزارش‌شده</th>
                            <th>دلیل</th>
                            <th>شواهد</th>
                            <th>وضعیت</th>
                            <th>زمان</th>
                            <th>اقدام</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($reports)): ?>
                            <tr>
                                <td colspan="8"><?php $__t = $title ?? null; $title = 'گزارشی برای بررسی نیست'; $icon = 'gpp_maybe'; $text = 'برای وضعیت انتخاب‌شده، گزارش تخلفی در صف نیست.'; include view_path('partials.empty-state'); if ($__t !== null) { $title = $__t; } unset($__t); ?></td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($reports as $report): ?>
                            <?php $evidence = json_decode((string)($report->evidence ?? '')); ?>
                            <tr>
                                <td><?= fa_number((int)$report->id) ?></td>
                                <td>
                                    <a href="<?= url('/admin/users/' . (int)$report->reporter_id . '/edit') /* FIX-R11-2: show→edit (404 قبلی) */ ?>">
                                        <?= e($report->reporter_name ?: ($report->reporter_username ?: 'کاربر #' . (int)$report->reporter_id)) ?>
                                    </a>
                                    <br><small class="text-muted" dir="ltr"><?= e($report->reporter_username ?? '') ?></small>
                                </td>
                                <td>
                                    <a href="<?= url('/admin/users/' . (int)$report->reported_user_id . '/edit') /* FIX-R11-2: show→edit (404 قبلی) */ ?>">
                                        <?= e($report->reported_name ?: ($report->reported_username ?: 'کاربر #' . (int)$report->reported_user_id)) ?>
                                    </a>
                                    <br><small class="text-muted" dir="ltr"><?= e($report->reported_username ?? '') ?></small>
                                </td>
                                <td>
                                    <?php $w = (\App\Models\FraudReport::weightFor((string)$report->reason)); ?>
                                    <?= e($reasons[$report->reason] ?? (string)$report->reason) ?>
                                    <?php if ($report->status === 'pending' && admin_can('fraud.manage')): ?>
                                        <br><span class="badge badge-warning" dir="ltr" title="وزن دلتای حکم بررسی‌شدن روی دامنهٔ fraud (X381)">+<?= fa_number((int)$w) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($evidence->text)): ?>
                                        <small><?= e((string)$evidence->text) ?></small>
                                        <br><small class="text-muted">منبع: <?= e((string)($evidence->source ?? '—')) ?></small>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $statusBadge[$report->status] ?? 'badge-secondary' ?>">
                                        <?= e($statusLabels[$report->status] ?? (string)$report->status) ?>
                                    </span>
                                    <?php if ($report->status !== 'pending'): ?>
                                        <br><small class="text-muted">
                                        ادمین #<?= fa_number((int)($report->reviewed_by ?? 0)) ?>
                                        · <?= to_jalali($report->reviewed_at) ?>
                                        </small>
                                    <?php endif; ?>
                                </td>
                                <td><small><?= to_jalali($report->created_at) ?></small></td>
                                <td>
                                    <?php if ($report->status === 'pending' && admin_can('fraud.manage')): ?>
                                    <form method="POST" action="<?= url('/admin/fraud/reports/' . (int)$report->id . '/review') ?>" class="mb-2">
                                        <?= csrf_field() ?>
                                        <div class="input-group input-group-sm" style="width:220px;">
                                            <input type="text" name="admin_note" class="form-control" placeholder="یادداشت (اختیاری)" maxlength="1000">
                                            <?php /* FIX-R15B (Low-28): input-group-append BS4 در BS5 حذف شده — دکمه مستقیم داخل input-group */ ?>
                                            <button type="submit" class="btn btn-sm btn-success" data-confirm="گزارش بررسی‌شده علامت بخورد؟">بررسی شد</button>
                                        </div>
                                    </form>
                                    <form method="POST" action="<?= url('/admin/fraud/reports/' . (int)$report->id . '/dismiss') ?>">
                                        <?= csrf_field() ?>
                                        <div class="input-group input-group-sm" style="width:220px;">
                                            <input type="text" name="admin_note" class="form-control" placeholder="یادداشت (اختیاری)" maxlength="1000">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="گزارش رد شود؟">رد</button>
                                        </div>
                                    </form>
                                    <?php else: ?>
                                        <?php if (!empty($report->admin_note)): ?>
                                            <small><?= e((string)$report->admin_note) ?></small>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php
            /* FIX-R29B (رفتار مصوب راند ۲۹): ظاهر URL قدیم بازگردانده شد — در نبود status در GET،
               لینک‌های pager وضعیت پیش‌فرض کنترلر (FraudReportsAdminController::index:43،
               FraudReport::STATUS_PENDING) را صریح می‌نویسند (قدیم: ?page=N&status=pending)؛
               با status صریح (reviewed/dismissed/all) همان حفظ می‌شود چون $status ویو همان مقدار
               نرمال‌شدهٔ کنترلر است. سایر پارامترهای GET هم حفظ می‌شوند؛ base مثل قبل url(). */
            $totalPages = (int)($totalPages ?? 1);
            if ($totalPages > 1):
                $pgQuery = $_GET;
                unset($pgQuery['page']);
                $pgQuery['status'] = $status; /* FIX-R29B: صریح‌سازی پیش‌فرض «pending» مثل لینک‌های قدیمی */
                $pageUrl = static function (int $i) use ($pgQuery): string {
                    return url('/admin/fraud/reports') . '?' . http_build_query(array_merge($pgQuery, ['page' => $i]));
                };
            ?>
                <?php include view_path('partials.pagination'); ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
