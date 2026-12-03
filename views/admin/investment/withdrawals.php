<?php
$title = 'برداشت‌های سرمایه‌گذاری';

ob_start();
?>
<div id="investmentRoot" data-base="<?= url('/admin/investment') ?>" data-withdrawals-base="<?= url('/admin/investment/withdrawals') ?>" data-apply-url="<?= url('/admin/investment/apply-profit') ?>" data-trades-base="<?= url('/admin/investment/trades') ?>" data-trades-store="<?= url('/admin/investment/trades/store') ?>" data-trades-list="<?= url('/admin/investment/trades') ?>"></div>
<?php
$withdrawals = $withdrawals ?? [];
$total = $total ?? 0;
$totalPages = $totalPages ?? 1;
$currentPage = $currentPage ?? 1;
$filters = $filters ?? [];
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0">برداشت‌های سرمایه‌گذاری <span class="badge bg-secondary ms-2"><?= fa_number(number_format($total)) ?></span></h4>
    <a href="<?= url('/admin/investment') ?>" class="btn btn-outline-secondary btn-sm">
        <i class="material-icons align-middle">arrow_forward</i> بازگشت
    </a>
</div>

<!-- فیلتر -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" class="d-flex gap-2 align-items-center flex-wrap">
            <select name="status" class="form-select form-select-sm">
                <option value="">همه وضعیت‌ها</option>
                <option value="pending"  <?= ($filters['status'] ?? '') === 'pending'  ? 'selected' : '' ?>>در انتظار</option>
                <option value="approved" <?= ($filters['status'] ?? '') === 'approved' ? 'selected' : '' ?>>تأیید شده</option>
                <option value="rejected" <?= ($filters['status'] ?? '') === 'rejected' ? 'selected' : '' ?>>رد شده</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">فیلتر</button>
            <?php if (!empty($filters['status'])): ?>
                <a href="<?= url('/admin/investment/withdrawals') ?>" class="btn btn-outline-secondary btn-sm">حذف فیلتر</a>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- جدول -->
<div class="card">
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>کاربر</th>
                    <th>مبلغ</th>
                    <th>تاریخ درخواست</th>
                    <th>وضعیت</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($withdrawals as $w): ?>
                <tr>
                    <td><?= (int)$w->id ?></td>
                    <td>
                        <?php /* FIX-R15B (M#4): /admin/users/{id} روت ندارد؛ روت واقعی ویرایش /admin/users/{id}/edit است */ ?>
                        <a href="<?= url('/admin/users/' . (int)($w->user_id ?? 0) . '/edit') ?>">
                            <?php /* FIX-R15B (Low-28): ستون واقعی JOIN شده user_name است (u.full_name as user_name)؛ full_name هرگز وجود نداشت */ ?>
                            <?= e($w->user_name ?? $w->email ?? 'کاربر #' . (int)$w->user_id) ?>
                        </a>
                    </td>
                    <?php /* FIX-R7: ارز از خودِ رکورد برداشت (enum irt|usdt) */ $wCur = function_exists('investment_currency_of') ? investment_currency_of($w) : 'usdt'; ?>
                    <td class="fw-bold font-monospace"><?= fa_number(number_format((float)($w->amount ?? 0), $wCur === 'usdt' ? 4 : 0)) ?> <small><?= $wCur === 'usdt' ? 'USDT' : 'تومان' ?></small></td>
                    <td><?= to_jalali($w->created_at) ?></td>
                    <td>
                        <?php
                        $stMap = [
                            'pending'   => ['در انتظار', 'warning'],
                            'approved'  => ['تأیید شده', 'success'],
                            // FIX-X21: وضعیت نهایی پس از پرداختِ درون-Saga اکنون completed است
                            'completed' => ['پرداخت شده', 'primary'],
                            'rejected'  => ['رد شده',    'danger'],
                        ];
                        $si = $stMap[$w->status ?? ''] ?? [e($w->status ?? '—'), 'secondary'];
                        ?>
                        <span class="badge bg-<?= e($si[1]) ?>"><?= e($si[0]) ?></span>
                    </td>
                    <td>
                        <?php if (($w->status ?? '') === 'pending'): ?>
                        <button class="btn btn-success btn-sm" data-click="doApprove" data-args="<?= (int)$w->id ?>">
                            <i class="material-icons align-middle">check</i> تأیید
                        </button>
                        <button class="btn btn-danger btn-sm" data-click="doReject" data-args="<?= (int)$w->id ?>">
                            <i class="material-icons align-middle">close</i> رد
                        </button>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($withdrawals)): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">هیچ درخواستی یافت نشد</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php
    /* FIX-R28B: حلقهٔ بی‌کران (یک btn به‌ازای هر صفحه تا totalPages با ارقام لاتین) حذف شد → partial
       مشترک (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی) داخل همان card-footer. فیلتر status با همان منطق قدیمی
       (!empty($filters['status'])) با array_filter بازسازی شد و با http_build_query (query-encoded،
       هم‌قرارداد RAW خروجی partial) در $pageUrl کلوژر می‌رود؛ $currentPage/$totalPages از کنترلر
       (AdminInvestmentController:288-294). */
    $totalPages = (int)($totalPages ?? 1);
    if ($totalPages > 1):
        $pgFilters = array_filter(['status' => $filters['status'] ?? null]);
        $pageUrl   = static function (int $i) use ($pgFilters): string {
            return url('/admin/investment/withdrawals') . '?' . http_build_query(array_merge($pgFilters, ['page' => $i]));
        };
    ?>
    <div class="card-footer d-flex gap-1 justify-content-center">
        <?php include view_path('partials.pagination'); ?>
    </div>
    <?php endif; ?>
</div>



<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/investment.js') . '"></script>';
include view_path('layouts.admin'); ?>

