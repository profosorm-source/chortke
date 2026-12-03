<?php
$title = $title ?? 'تاریخچه';
ob_start();
?>

<div class="page-header">
    <h4><i class="material-icons">history</i> تاریخچه تسک‌ها</h4>
    <a href="<?= url('/seo') ?>" class="btn btn-primary">بازگشت</a>
</div>

<?php if (empty($executions)): ?>
    <div class="empty-state">
        <i class="material-icons">inbox</i>
        <h5>تاریخچه‌ای وجود ندارد</h5>
    </div>
<?php else: ?>
    <div class="table-container">
        <table class="data-table">
            <thead>
                <tr>
                    <th>تاریخ</th>
                    <th>عنوان</th>
                    <th>امتیاز</th>
                    <th>پاداش</th>
                    <th>وضعیت</th>
                    <th>جزئیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($executions as $ex): ?>
                <tr>
                    <td><?= jdate('Y/m/d H:i', strtotime($ex->created_at)) ?></td>
                    <td><?= e($ex->ad_title ?? 'حذف شده') ?></td>
                    <td><?= round($ex->final_score, 1) ?>/100</td>
                    <td><!-- 🛡️ FIX-M23R-10 (T23-10): پاداش با ارز خود آگهی (a.currency از getByUser) — money_label منبع واحد نمایشی -->
                        <?= money_label((float)($ex->payout_amount ?? 0), (strtolower(trim((string)($ex->currency ?? ''))) === 'usdt') ? 'usdt' : 'irt') ?></td>
                    <td>
                        <?php
                        // 🛡️ FIX-Q4-SEO23-12: نقشهٔ کامل وضعیت‌ها (هم‌تراز با
                        // show-execution) — started/cancelled قبلاً به‌صورت متن
                        // خام انگلیسی نمایش داده می‌شدند.
                        $badges = [
                            'started' => '<span class="badge badge-info">در حال انجام</span>',
                            'completed' => '<span class="badge badge-success">تکمیل شده</span>',
                            'fraud' => '<span class="badge badge-danger">تقلب</span>',
                            'rejected' => '<span class="badge badge-warning">رد شده</span>',
                            'cancelled' => '<span class="badge badge-secondary">لغو شده</span>',
                        ];
                        echo $badges[$ex->status] ?? e($ex->status);
                        ?>
                    </td>
                    <td><a class="btn btn-sm btn-outline-primary" href="<?= url('/seo/execution/' . (int)$ex->id) ?>">مشاهده</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    
    <?php if ($totalPages > 1): $__shCur = max(1, (int)$page); $__shFrom = max(1, $__shCur - 2); $__shTo = min($totalPages, $__shCur + 2); /* FIX-R24: پنجرهٔ ±۲ + اول/آخر */ ?>
    <div class="pagination">
        <?php if ($__shFrom > 1): ?><a href="?page=1">۱</a><?php if ($__shFrom > 2): ?><span>…</span><?php endif; endif; ?>
        <?php for ($i = $__shFrom; $i <= $__shTo; $i++): ?>
            <a href="?page=<?= $i ?>" class="<?= $i == $__shCur ? 'active' : '' ?>"><?= fa_number($i) ?></a>
        <?php endfor; ?>
        <?php if ($__shTo < $totalPages): ?><?php if ($__shTo < $totalPages - 1): ?><span>…</span><?php endif; ?><a href="?page=<?= $totalPages ?>"><?= fa_number($totalPages) ?></a><?php endif; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>

<?php
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userseo.css') . '">';
$content = ob_get_clean(); include view_path('layouts.user'); ?>
