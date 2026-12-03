<?php $title = 'مدیریت سرمایه‌گذاری';  ob_start(); ?>
<div id="investmentRoot" data-base="<?= url('/admin/investment') ?>" data-withdrawals-base="<?= url('/admin/investment/withdrawals') ?>" data-apply-url="<?= url('/admin/investment/apply-profit') ?>" data-trades-base="<?= url('/admin/investment/trades') ?>" data-trades-store="<?= url('/admin/investment/trades/store') ?>" data-trades-list="<?= url('/admin/investment/trades') ?>"></div>


<div class="content-header">
    <h4><i class="material-icons">trending_up</i> مدیریت سرمایه‌گذاری</h4>
    <div>
        <a href="<?= url('/admin/investment/trades') ?>" class="btn btn-sm btn-outline-primary">
            <i class="material-icons">candlestick_chart</i> تریدها
        </a>
        <a href="<?= url('/admin/investment/apply-profit') ?>" class="btn btn-sm btn-primary">
            <i class="material-icons">calculate</i> اعمال سود/ضرر
        </a>
        <a href="<?= url('/admin/investment/withdrawals') ?>" class="btn btn-sm btn-outline-warning">
            <i class="material-icons">savings</i> برداشت‌ها
        </a>
    </div>
</div>

<!-- آمار -->
<div class="stats-grid">
    <div class="stat-card stat-blue">
        <div class="stat-icon"><i class="material-icons">people</i></div>
        <div class="stat-info">
            <span class="stat-label">فعال</span>
            <span class="stat-value"><?= e($stats->active_count ?? 0) ?></span>
        </div>
    </div>
    <div class="stat-card stat-green">
        <div class="stat-icon"><i class="material-icons">attach_money</i></div>
        <div class="stat-info">
            <!-- FIX-R7: کل سرمایه به تفکیک ارز — جمع تخت تومان+تتر بی‌معناست -->
            <span class="stat-label">کل سرمایه فعال (تتر)</span>
            <span class="stat-value"><?= fa_number(number_format((float)($stats->total_invested_usdt ?? 0), 2)) ?> USDT</span>
            <span class="stat-label mt-1">کل سرمایه فعال (تومان)</span>
            <span class="stat-value"><?= fa_number(number_format((float)($stats->total_invested_irt ?? 0))) ?> تومان</span>
        </div>
    </div>
    <div class="stat-card stat-orange">
        <div class="stat-icon"><i class="material-icons">account_balance_wallet</i></div>
        <div class="stat-info">
            <span class="stat-label">موجودی کل (تتر)</span>
            <span class="stat-value"><?= fa_number(number_format((float)($stats->total_balance_usdt ?? 0), 2)) ?> USDT</span>
            <span class="stat-label mt-1">موجودی کل (تومان)</span>
            <span class="stat-value"><?= fa_number(number_format((float)($stats->total_balance_irt ?? 0))) ?> تومان</span>
        </div>
    </div>
    <div class="stat-card stat-red">
        <div class="stat-icon"><i class="material-icons">show_chart</i></div>
        <div class="stat-info">
            <span class="stat-label">تریدها</span>
            <span class="stat-value"><?= e($tradeStats->total ?? 0) ?> (باز: <?= e($tradeStats->open_count ?? 0) ?>)</span>
        </div>
    </div>
</div>

<!-- فیلتر و لیست -->
<div class="card">
    <div class="card-header">
        <h5>لیست سرمایه‌گذاری‌ها (<?= fa_number(number_format($total)) ?>)</h5>
        <form method="GET">
            <select name="status" class="form-control form-control-sm" data-autosubmit>
                <option value="">همه</option>
                <option value="active" <?= ($filters['status'] ?? '') === 'active' ? 'selected' : '' ?>>فعال</option>
                <option value="frozen" <?= ($filters['status'] ?? '') === 'frozen' ? 'selected' : '' ?>>فریز</option>
                <option value="closed" <?= ($filters['status'] ?? '') === 'closed' ? 'selected' : '' ?>>بسته</option>
                <option value="suspended" <?= ($filters['status'] ?? '') === 'suspended' ? 'selected' : '' ?>>تعلیق</option>
            </select>
            <input type="text" name="search" class="form-control form-control-sm" placeholder="جستجو..."
                   value="<?= e($search ?? $filters['search'] ?? '') ?>">
            <button class="btn btn-sm btn-primary"><i class="material-icons">search</i></button>
        </form>
    </div>
    <div class="card-body">
        <?php if (empty($investments)): ?>
            <p class="text-center text-muted">سرمایه‌گذاری‌ای یافت نشد.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>کاربر</th>
                        <th>سرمایه</th>
                        <th>موجودی فعلی</th>
                        <th>سود کل</th>
                        <th>ضرر کل</th>
                        <th>وضعیت</th>
                        <th>تاریخ</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($investments as $inv): ?>
                    <tr>
                        <td><?= e($inv->id) ?></td>
                        <td><?= e($inv->user_name ?? '') ?></td>
                        <td><?= fa_number(number_format($inv->amount, 2)) ?></td>
                        <td class="<?= $inv->current_balance >= $inv->amount ? 'text-success' : 'text-danger' ?>">
                            <?= fa_number(number_format($inv->current_balance, 2)) ?>
                        </td>
                        <td class="text-success"><?= fa_number(number_format($inv->total_profit, 2)) ?></td>
                        <td class="text-danger"><?= fa_number(number_format($inv->total_loss, 2)) ?></td>
                        <td>
                            <?php
                            $isl = [
                                'active' => ['فعال', 'badge-success'],
                                'frozen' => ['فریز', 'badge-info'],
                                'closed' => ['بسته', 'badge-secondary'],
                                'suspended' => ['تعلیق', 'badge-danger'],
                            ][$inv->status] ?? ['؟', 'badge-secondary'];
                            ?>
                            <span class="badge <?= e($isl[1]) ?>"><?= e($isl[0]) ?></span>
                        </td>
                        <td><?= e(to_jalali($inv->start_date ?? '')) ?></td>
                        <td>
                            <a href="<?= url('/admin/investment/' . $inv->id) ?>" class="btn btn-xs btn-outline-primary">
                                <i class="material-icons">visibility</i>
                            </a>
                            <?php if ($inv->status === 'active'): ?>
                            <button class="btn btn-xs btn-outline-danger" data-click="suspendInvestment" data-args="<?= e($inv->id) ?>">
                                <i class="material-icons">block</i>
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1):
            /* FIX-R28B: حلقهٔ بی‌کران (یک لینک به‌ازای هر صفحه تا totalPages با ارقام لاتین) حذف شد →
               partial مشترک (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی). $qParams همان منطق FIX-R15B (Low-28):
               فیلتر status + search با array_filter (null/'' حذف) — حالا در $pageUrl کلوژر با
               http_build_query (query-encoded، هم‌قرارداد RAW خروجی partial) حفظ می‌شود. */
            $qParams = array_filter(array_merge($filters, ['search' => $search ?? '']), static fn($v) => $v !== null && $v !== '');
            $pageUrl = static function (int $i) use ($qParams): string {
                return url('/admin/investment') . '?' . http_build_query(array_merge($qParams, ['page' => $i]));
            };
        ?>
        <div class="pagination-wrapper">
            <?php include view_path('partials.pagination'); ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>



<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/investment.js') . '"></script>';
include view_path('layouts.admin'); ?>
