<?php
$title = 'لیست سیاه سئو';
ob_start();
?>

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4>لیست سیاه سئو (کاربران متقلب)</h4>
    </div>

    <?php
    // FIX-R62-D6 (قانون v2 — D6ب): پنل دید مدیریتی برای user_blacklist که تا این
    // رفع فقط نوشته/خوانده می‌شد. الگوی کانونی فلش طبق FIX-M-VIEW-FLASH (R61-A5-7).
    ?>
    <?php if (!empty($flashSuccess)): ?>
        <div class="alert alert-success"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if (!empty($flashError)): ?>
        <div class="alert alert-danger"><?= e($flashError) ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>کاربر</th>
                            <th>ایمیل</th>
                            <th>دلیل (پرچم‌های تقلب)</th>
                            <th>تاریخ سیاه‌شدن</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($users)): ?>
                            <tr>
                                <td colspan="5" class="text-center">هیچ کاربری در لیست سیاه سئو نیست</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($users as $row): ?>
                            <tr>
                                <td>
                                    <?php if (!empty($row->username)): ?>
                                        <strong><?= e($row->username) ?></strong>
                                        <small class="text-muted">#<?= (int)$row->user_id ?></small>
                                    <?php else: ?>
                                        <small>کاربر #<?= (int)$row->user_id ?></small>
                                        <small class="text-muted">(حذف‌شده)</small>
                                    <?php endif; ?>
                                </td>
                                <td><small><?= e($row->email ?? '-') ?></small></td>
                                <td><?= e($row->reason ?? '-') ?></td>
                                <td><small><?= to_jalali($row->created_at) ?></small></td>
                                <td>
                                    <?php if (admin_can('fraud.manage')): ?>
                                    <form method="POST" action="<?= url('/admin/fraud/user-unblock') ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= e($row->id) ?>">
                                        <button type="submit" class="btn btn-sm btn-success" data-confirm="آیا مطمئن هستید؟ این کاربر می‌تواند دوباره تسک سئو شروع کند.">
                                            رفع از لیست سیاه
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="text-muted mt-2 mb-0">
                <small>کاربران این لیست توسط موتور ضدتقلب سئو به‌صورت خودکار سیاه می‌شوند و امکان شروع تسک سئوی جدید ندارند. اعلان هر مورد برای ادمین‌ها ارسال می‌شود.</small>
            </p>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
