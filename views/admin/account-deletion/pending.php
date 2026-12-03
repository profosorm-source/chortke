<?php
$title = 'مدیریت';
ob_start();
?>
<div class="admin-page-header">
    <h1>درخواست‌های حذف حساب</h1>
    <p class="text-muted">مدیریت درخواست‌های حذف حساب کاربران و اعمال حذف فوری یا لغو درخواست.</p>
</div>

<div class="card mb-4">
    <div class="card-body">
        <?php if (empty($pending_deletions)): ?>
            <div class="alert alert-info">در حال حاضر هیچ درخواست حذف معلقی وجود ندارد.</div>
        <?php else: ?>
            <?php /** S7-FIX (UI-DEL-001): نمایش total + لینک‌های صفحه‌بندی — اپراتور جمعیتِ کامل صف را می‌بیند */ ?>
            <p class="text-muted mb-2">مجموع درخواست‌های معلق: <strong><?= (int)($total_count ?? 0) ?></strong></p>
            <table class="table table-striped table-hover">
                <thead>
                    <tr>
                        <th>کاربر</th>
                        <th>ایمیل</th>
                        <th>درخواست‌شده</th>
                        <th>انقضا</th>
                        <th>دلیل</th>
                        <th>اقدامات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pending_deletions as $deletion): ?>
                        <?php /** FIX-S20-V1: لایهٔ DB استاندارد FETCH_OBJ دارد — دسترسی object (نه array) */ ?>
                        <tr>
                            <td><?= e($deletion->username) ?></td>
                            <td><?= e($deletion->email) ?></td>
                            <td><?= jdate('Y/m/d H:i', strtotime((string)$deletion->requested_at)) ?></td>
                            <td><?= jdate('Y/m/d H:i', strtotime((string)$deletion->expires_at)) ?></td>
                            <td><?= e($deletion->reason ?? 'بدون توضیح') ?></td>
                            <td>
                                <form action="<?= url('/admin/account-deletion/force-delete') ?>" method="POST">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= e($deletion->user_id) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger" data-confirm="حذف فوری حساب برگشت‌ناپذیر است؛ همهٔ داده‌های این کاربر برای همیشه حذف می‌شود. مطمئن هستید؟">حذف فوری</button>
                                </form>
                                <form action="<?= url('/admin/account-deletion/cancel') ?>" method="POST">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= e($deletion->user_id) ?>">
                                    <button type="submit" class="btn btn-sm btn-secondary">لغو</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php
            // S7-FIX (UI-DEL-001): ناوبری صفحه‌بندی (اول/قبل/بعد/آخر) — limit/offset
            // پارامتری و guardشده سمت کنترلر clamp می‌شود؛ ساخت لینک بدون هیچ ورودی خام SQL.
            $pageNow  = max(1, (int)($page ?? 1));
            $limitNow = max(1, (int)($limit ?? 200));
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
