<?php
$title = 'مدیریت';
ob_start();
?>
<div class="admin-page-header">
    <h1>تاریخچه حذف حساب</h1>
    <p class="text-muted">لیست حساب‌هایی که فرایند حذف آن‌ها تکمیل شده است.</p>
</div>

<div class="card mb-4">
    <div class="card-body">
        <?php if (empty($deleted_accounts)): ?>
            <div class="alert alert-info">هیچ حساب حذف‌شده‌ای ثبت نشده است.</div>
        <?php else: ?>
            <?php /** S7-FIX (UI-DEL-001): نمایش total + لینک‌های صفحه‌بندی */ ?>
            <p class="text-muted mb-2">مجموع حساب‌های حذف‌شده: <strong><?= (int)($total_count ?? 0) ?></strong></p>
            <table class="table table-bordered table-hover">
                <thead>
                    <tr>
                        <th>کاربر</th>
                        <th>ایمیل</th>
                        <th>درخواست</th>
                        <th>حذف</th>
                        <th>حذف توسط</th>
                        <th>دلیل</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($deleted_accounts as $account): ?>
                        <?php /** FIX-S20-V2: لایهٔ DB استاندارد FETCH_OBJ دارد — دسترسی object (نه array) */ ?>
                        <tr>
                            <td><?= e($account->username) ?></td>
                            <td><?= e($account->email) ?></td>
                            <td><?= jdate('Y/m/d H:i', strtotime((string)$account->requested_at)) ?></td>
                            <td><?= jdate('Y/m/d H:i', strtotime((string)$account->deleted_at)) ?></td>
                            <?php /** S7-FIX (UI-DEL-003): actor از join مستقل (deleted_by) —
                            * قبلاً usernameِ «هدفِ حذف» به‌عنوان «حذف توسط» نمایش داده می‌شد؛
                            * actor سیستمی (deleted_by=0/NULL) برچسب صریح «سیستم» می‌گیرد. */ ?>
                            <td><?= e($account->deleted_by_username ?? 'سیستم') ?></td>
                            <td><?= e($account->reason ?? 'بدون توضیح') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php
            // S7-FIX (UI-DEL-001): ناوبری صفحه‌بندی — هم‌الگوی pending.php
            $pageNow  = max(1, (int)($page ?? 1));
            $limitNow = max(1, (int)($limit ?? 100));
            $totalNow = max(0, (int)($total_count ?? 0));
            $lastPage = max(1, (int)ceil($totalNow / $limitNow));
            $basePath = (string)($base_path ?? '');
            if ($lastPage > 1) {
                $link = function (int $p) use ($basePath, $limitNow): string {
                    return e(url($basePath) . '?' . http_build_query(['page' => $p, 'limit' => $limitNow]));
                };
                ?>
                <nav aria-label="صفحه‌بندی" class="mt-3 d-flex justify-content-between align-items-center">
                    <span class="text-muted">صفحه <?= $pageNow ?> از <?= $lastPage ?></span>
                    <ul class="pagination mb-0">
                        <li class="page-item <?= $pageNow <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= $link(1) ?>">اول</a></li>
                        <li class="page-item <?= $pageNow <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= $link(max(1, $pageNow - 1)) ?>">قبلی</a></li>
                        <li class="page-item <?= $pageNow >= $lastPage ? 'disabled' : '' ?>"><a class="page-link" href="<?= $link(min($lastPage, $pageNow + 1)) ?>">بعدی</a></li>
                        <li class="page-item <?= $pageNow >= $lastPage ? 'disabled' : '' ?>"><a class="page-link" href="<?= $link($lastPage) ?>">آخر</a></li>
                    </ul>
                </nav>
            <?php } ?>
        <?php endif; ?>
    </div>
</div>
<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
