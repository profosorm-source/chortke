<?php
$title = 'مدیریت دستگاه‌های مسدود';
ob_start();
?>

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4>مدیریت دستگاه‌های مسدود</h4>
        <?php if (admin_can('fraud.manage')): ?>
        <?php /* FIX-R15B (Low-28): BS4 data-toggle/data-target در BS5 کار نمی‌کند → data-bs-* */ ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addDeviceModal">
            <i class="material-icons">add</i> افزودن دستگاه
        </button>
        <?php endif; ?>
    </div>

    <?php
    // FIX-R61-A5-7 (اصلاح رفع R60): تابع view() فلش‌ها را پیش از اجرای ویو
    // extract می‌کند (view_helper.php:30) — getFlash داخل ویو همیشه null بود و
    // رفع R60 بی‌اثر ماند. الگوی کانونی کدبیس (FIX-M-VIEW-FLASH): مصرفِ متغیرِ
    // از-پیش-آمادهٔ $flashSuccess.
    ?>
    <?php if (!empty($flashSuccess)): ?>
        <div class="alert alert-success"><?= e($flashSuccess) ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Fingerprint</th>
                            <th>دلیل</th>
                            <th>مسدودکننده</th>
                            <th>خودکار</th>
                            <th>انقضا</th>
                            <th>تاریخ</th>
                            <th>عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($devices)): ?>
                            <tr>
                                <td colspan="7" class="text-center">هیچ دستگاه مسدودی وجود ندارد</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($devices as $device): ?>
                            <tr>
                                <td><code title="<?= e($device->fingerprint) ?>"><?= substr(e($device->fingerprint), 0, 16) ?>...</code></td>
                                <td><?= e($device->reason ?? '-') ?></td>
                                <td>
                                    <?php if ($device->blocked_by): ?>
                                        <small>ادمین #<?= e($device->blocked_by) ?></small>
                                    <?php else: ?>
                                        <small class="text-muted">-</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($device->auto_blocked): ?>
                                        <span class="badge badge-warning">خودکار</span>
                                    <?php else: ?>
                                        <span class="badge badge-info">دستی</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($device->expires_at): ?>
                                        <?php
                                        // 🛡️ FIX-R62-D6ب: ردیف منقضی دیگر مثل فعال
                                        // نشان داده نمی‌شود — وضعیت از متد قابل‌پینِ سرویس.
                                        $expiryState = \App\Services\AntiFraud\FraudManagementService::blacklistExpiryState(str_value($device->expires_at));
                                        ?>
                                        <?php if ($expiryState === 'expired'): ?>
                                            <span class="badge badge-secondary">منقضی — غیرفعال</span>
                                            <small class="text-muted"><?= to_jalali($device->expires_at) ?></small>
                                        <?php else: ?>
                                            <small><?= to_jalali($device->expires_at) ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-danger">دائمی</span>
                                    <?php endif; ?>
                                </td>
                                <td><small><?= to_jalali($device->created_at) ?></small></td>
                                <td>
                                    <?php if (admin_can('fraud.manage')): ?>
                                    <form method="POST" action="<?= url('/admin/fraud/device-unblock') ?>">
            <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= e($device->id) ?>">
                                        <button type="submit" class="btn btn-sm btn-success" data-confirm="آیا مطمئن هستید؟">
                                            رفع مسدودیت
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
        </div>
    </div>
</div>

<!-- Modal افزودن دستگاه -->
<?php if (admin_can('fraud.manage')): ?>
<div class="modal fade" id="addDeviceModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="<?= url('/admin/fraud/device-block') ?>">
            <?= csrf_field() ?>
                <div class="modal-header">
                    <h5 class="modal-title">افزودن دستگاه به لیست سیاه</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Fingerprint *</label>
                        <input type="text" name="fingerprint" class="form-control" placeholder="SHA-256 hash" required>
                        <small class="form-text text-muted">می‌توانید از لیست Fingerprint های مشکوک در داشبورد کپی کنید</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">دلیل</label>
                        <textarea name="reason" class="form-control" rows="3" placeholder="دلیل مسدودسازی..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">انصراف</button>
                    <button type="submit" class="btn btn-danger">مسدود کن</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
