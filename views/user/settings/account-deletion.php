<?php
$title = $title ?? 'حذف حساب';
$hideSidebar = true;
ob_start();
?>

<div class="container py-4">
    <div class="row">
        <!-- Sidebar — FIX-X82: ناوبری مشترک تنظیمات (مرکز + ۶ بخش، حالت فعال) -->
        <div class="col-md-3 mb-4">
            <?php $settingsNavActive = 'deletion'; include __DIR__ . '/_settings-nav.php'; ?>
        </div>

        <!-- Content -->
        <div class="col-md-9">
            <div class="card shadow-sm border-danger">
                <div class="card-header bg-danger bg-opacity-10">
                    <h4 class="m-0 text-danger"><i class="material-icons me-2">warning</i><?= h($title) ?></h4>
                </div>
                <div class="card-body">
                    <div class="alert alert-danger">
                        <i class="material-icons me-2">warning</i>
                        <strong>هشدار:</strong> این عمل نمی‌تواند واگردانی شود! حسابتان برای همیشه حذف خواهد شد.
                    </div>

                    <?php if (!empty($pendingDeletion)): ?>
                    <!-- X56b FIX: حالت «در انتظار حذف» + فرم لغو — قبلاً هرگز رندر نمی‌شد -->
                    <div class="alert alert-warning">
                        <i class="material-icons me-2">hourglass_empty</i>
                        حساب شما <strong>در انتظار حذف</strong> است. مهلت لغو تا
                        <strong><?= h(jdate('Y/m/d H:i', strtotime((string)$pendingDeletion['expires_at']))) ?></strong>
                        است. اگر از تصمیم خود منصرف شدید، درخواست را لغو کنید.
                    </div>

                    <form method="POST" action="<?= url('/settings/account-deletion/cancel') ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-success">
                            <i class="material-icons me-2">undo</i> لغو درخواست حذف حساب
                        </button>
                        <a href="<?= url('/dashboard') ?>" class="btn btn-outline-secondary ms-2">
                            <i class="material-icons me-2">arrow_forward</i> بازگشت به داشبورد
                        </a>
                    </form>
                    <?php else: ?>

                    <p>اگر مطمئن هستید که می‌خواهید حسابتان را حذف کنید، لطفاً رمزعبور خود را وارد کنید:</p>

                    <form method="POST" action="<?= url('/settings/account-deletion/request') ?>">
                        <?= csrf_field() ?>

                        <div class="mb-3">
                            <label for="password" class="form-label">رمزعبور</label>
                            <input type="password" id="password" name="password" class="form-control" required>
                            <small class="text-muted">برای تایید هویتتان رمزعبور وارد کنید</small>
                        </div>

                        <div class="form-check mb-3">
                            <input type="checkbox" id="confirm" class="form-check-input" required>
                            <label class="form-check-label" for="confirm">
                                من متوجه‌ام که حسابم <strong>برای همیشه</strong> حذف خواهد شد
                            </label>
                        </div>

                        <button type="submit" class="btn btn-danger">
                            <i class="material-icons me-2">delete</i> درخواست حذف حساب
                        </button>
                        <a href="<?= url('/dashboard') ?>" class="btn btn-outline-secondary ms-2">
                            <i class="material-icons me-2">close</i> انصراف
                        </a>
                    </form>
                    <?php endif; ?>

                    <div class="mt-4 p-3 bg-light rounded">
                        <h5>اطلاعات مهم:</h5>
                        <ul class="mb-0">
                            <li>حسابتان برای ۷ روز به وضعیت "در انتظار حذف" درمی‌آید</li>
                            <li>در این مدت می‌توانید درخواست را لغو کنید</li>
                            <li>پس از ۷ روز، حسابتان برای همیشه حذف خواهد شد</li>
                            <li>تمام داده‌های شخصی شامل تراکنش‌ها حذف خواهند شد</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.user');
?>
