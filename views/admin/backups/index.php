<?php ob_start(); ?>
<div class="admin-page-header">
    <h1>مدیریت پشتیبان‌گیری</h1>
    <p class="text-muted">ایجاد، مدیریت و پاک‌سازی پشتیبان‌های دیتابیس.</p>
</div>

<!-- آمار پشتیبان‌ها -->
<?php if (isset($stats) && $stats['success']): ?>
<div class="row mb-4">
    <div class="col-md-2 col-6">
        <div class="stat-box stat-box-primary">
            <div class="stat-box-label">کل پشتیبان‌ها</div>
            <div class="stat-box-value"><?= fa_number($stats['total_backups'] ?? 0) ?></div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="stat-box stat-box-success">
            <div class="stat-box-label">حجم کل</div>
            <div class="stat-box-value small"><?= e($stats['total_size'] ?? '0 B') ?></div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="stat-box stat-box-info">
            <div class="stat-box-label">آخرین پشتیبان</div>
            <div class="stat-box-value small"><?= $stats['last_backup'] ? jdate('Y/m/d', strtotime($stats['last_backup'])) : 'ندارد' ?></div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="stat-box stat-box-warning">
            <div class="stat-box-label">اولین پشتیبان</div>
            <div class="stat-box-value small"><?= $stats['first_backup'] ? jdate('Y/m/d', strtotime($stats['first_backup'])) : 'ندارد' ?></div>
        </div>
    </div>
    <!-- [X377 راند ۹۸] سنجه‌های آف‌سایت/شکست + DEFINER آخرین بکاپ -->
    <div class="col-md-2 col-6">
        <div class="stat-box <?= ($stats['offsite_pending'] ?? 0) + ($stats['offsite_failed'] ?? 0) > 0 ? 'stat-box-warning' : 'stat-box-success' ?>">
            <div class="stat-box-label">آف‌سایت (در انتظار / خطا)</div>
            <div class="stat-box-value"><?= fa_number($stats['offsite_pending'] ?? 0) ?> / <?= fa_number($stats['offsite_failed'] ?? 0) ?></div>
            <?php if (($stats['failed_backups'] ?? 0) > 0): ?>
                <div class="small text-danger"><?= fa_number($stats['failed_backups']) ?> بکاپ شکست‌خورده</div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="stat-box stat-box-info">
            <div class="stat-box-label">X361 DEFINER-strip آخرین بکاپ</div>
            <div class="stat-box-value"><?= $stats['last_definer_strip'] !== null ? fa_number($stats['last_definer_strip']) : '—' ?></div>
            <div class="small text-muted">تعاریف root حذف‌شده [X361]</div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- دکمه‌های اقدام -->
<div class="card mb-4">
    <div class="card-body">
        <div class="row">
            <div class="col-md-6">
                <form action="<?= url('/admin/backups/create') ?>" method="POST">
                    <?= csrf_field() ?>
                    <div class="input-group mb-3">
                        <input type="text" class="form-control" name="description" placeholder="توضیح برای پشتیبان (اختیاری)">
                        <button type="submit" class="btn btn-success">ایجاد پشتیبان جدید</button>
                    </div>
                </form>
            </div>
            <div class="col-md-6 text-end">
                <a href="<?= url('/admin/backups/stats') ?>" class="btn btn-info">آمار تفصیلی</a>
                <!-- [FIX-R91-B] آپلود آف‌سایت: همگام‌سازی دستی + تست اتصال مقصد -->
                <form action="<?= url('/admin/backups/offsite-sync') ?>" method="POST" class="d-inline">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary">همگام‌سازی آف‌سایت</button>
                </form>
                <form action="<?= url('/admin/backups/offsite-test') ?>" method="POST" class="d-inline">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-primary">تست اتصال</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- [X382 راند ۱۰۲] فیلتر وضعیت — مسیر شکست باید قابل‌یافتن باشد (صفِ شکست‌ها) -->
<form method="GET" action="<?= url('/admin/backups') ?>" class="d-inline-flex align-items-center gap-2 mb-3">
    <label class="form-label mb-0 small" for="backup-status-filter">فیلتر وضعیت:</label>
    <select id="backup-status-filter" name="status" class="form-select form-select-sm" style="width:auto;">
        <option value="all" <?= ($statusFilter ?? 'all') === 'all' ? 'selected' : '' ?>>همه</option>
        <option value="completed" <?= ($statusFilter ?? '') === 'completed' ? 'selected' : '' ?>>تکمیل‌شده</option>
        <option value="failed" <?= ($statusFilter ?? '') === 'failed' ? 'selected' : '' ?>>شکست‌خورده</option>
    </select>
    <button type="submit" class="btn btn-sm btn-outline-secondary">اعمال</button>
</form>

<!-- لیست پشتیبان‌ها -->
<div class="card">
    <div class="card-body">
        <?php if (empty($backups)): ?>
            <div class="alert alert-info">هیچ پشتیبانی ثبت نشده است.</div>
        <?php else: ?>
            <div class="alert alert-warning mb-3">
                <strong>بازیابی (Restore):</strong>
                اگر «پایگاه دادهٔ مقصد» را خالی بگذارید، بازیابی روی پایگاه دادهٔ زنده انجام می‌شود و داده‌های فعلی جایگزین خواهند شد.
                برای تمرین DR، نام یک پایگاه دادهٔ مقصد (مثلاً chortk_dr_rehearsal) را وارد کنید — باید از قبل وجود داشته باشد.
                برای تأیید، نام مقصد را دقیقاً در فیلد تأیید تکرار کنید.
            </div>
            <table class="table table-striped table-hover">
                <thead>
                    <tr>
                        <th>نام فایل</th>
                        <!-- [X377 راند ۹۸] ستون وضعیت بکاپ — ردیف failed قبلاً بی‌نشان بود -->
                        <th>وضعیت</th>
                        <th>حجم</th>
                        <th>توضیح</th>
                        <th>تاریخ ایجاد</th>
                        <!-- [FIX-R91-B] ستون وضعیت آپلود آف‌سایت -->
                        <th>آف‌سایت</th>
                        <th>اقدامات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($backups as $backup): ?>
                        <?php $isFailed = (($backup->status ?? '') === 'failed'); ?>
                        <tr<?= $isFailed ? ' class="table-danger"' : '' ?>>
                            <td><?= e($backup->filename ?? $backup->file_path ?? 'N/A') ?></td>
                            <td class="text-nowrap">
                                <?php if ($isFailed): ?>
                                    <span class="badge badge-danger">شکست</span>
                                <?php elseif (($backup->status ?? '') === 'completed'): ?>
                                    <span class="badge badge-success">تکمیل</span>
                                <?php else: ?>
                                    <span class="badge badge-warning"><?= e((string)($backup->status ?? 'نامشخص')) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($backup->size ?? (isset($backup->size_bytes) ? fa_number(number_format((int)$backup->size_bytes)) . ' bytes' : 'N/A')) ?></td>
                            <td>
                                <?= e($backup->description ?? '-') ?>
                                <?php /* [X377] خطای آف‌سایت inline (قبلاً فقط title هاور) */ ?>
                                <?php if (($backup->offsite_status ?? null) === 'failed' && !empty($backup->offsite_error)): ?>
                                    <div class="small text-danger">آف‌سایت: <?= e((string)$backup->offsite_error) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= isset($backup->created_at) ? jdate('Y/m/d H:i', strtotime((string)$backup->created_at)) : 'N/A' ?></td>
                            <?php
                                // [FIX-R91-B] نشان وضعیت آپلود آف‌سایت — pending/uploaded/failed/NULL
                                $offsiteStatus = $backup->offsite_status ?? null;
                            ?>
                            <td class="text-nowrap">
                                <?php if ($offsiteStatus === 'uploaded'): ?>
                                    <span class="badge badge-success" title="<?= e($backup->offsite_uploaded_at ? jdate('Y/m/d H:i', strtotime((string)$backup->offsite_uploaded_at)) : '') ?>">آپلود شده</span>
                                <?php elseif ($offsiteStatus === 'pending'): ?>
                                    <span class="badge badge-warning">در انتظار آپلود</span>
                                <?php elseif ($offsiteStatus === 'failed'): ?>
                                    <span class="badge badge-danger" title="<?= e($backup->offsite_error ?? '') ?>">خطا</span>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <!-- [FIX-R89-DR] بازیابی انتخابی: تأیید سمت-سرور (بدون inline JS — سازگار CSP) -->
                                <form action="<?= url('/admin/backups/' . (int)($backup->id ?? 0) . '/restore') ?>" method="POST">
                                    <?= csrf_field() ?>
                                    <div class="row g-2 align-items-center">
                                        <div class="col-md-4">
                                            <input type="text" class="form-control form-control-sm" name="target_db"
                                                   placeholder="chortk_dr_rehearsal — خالی = بازیابی روی پایگاه دادهٔ زنده"
                                                   aria-label="پایگاه دادهٔ مقصد">
                                        </div>
                                        <div class="col-md-4">
                                            <input type="text" class="form-control form-control-sm" name="confirm_name"
                                                   placeholder="نام پایگاه دادهٔ مقصد را برای تأیید تکرار کنید"
                                                   aria-label="تأیید نام پایگاه دادهٔ مقصد">
                                        </div>
                                        <div class="col-md-3">
                                            <button type="submit" class="btn btn-sm btn-danger">بازیابی</button>
                                        </div>
                                    </div>
                                </form>
                                <?php /* [X382 راند ۱۰۲] وریفای چک‌سام — مسیر برای ردیف‌های completed (روت از قبل بود، UI نداشت) */ ?>
                                <?php if (($backup->status ?? '') === 'completed' && !empty($backup->file_path)): ?>
                                <form action="<?= url('/admin/backups/' . (int)($backup->id ?? 0) . '/verify') ?>" method="POST" class="mt-2">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-sm btn-outline-success" data-confirm="چک‌سام SHA-256 فایل پشتیبان بررسی و تأیید شود؟">
                                        <span class="material-icons" style="font-size:14px;vertical-align:middle;">verified</span>
                                        وریفای
                                    </button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<!-- پاک‌سازی پشتیبان‌های قدیمی -->
<div class="card mt-4">
    <div class="card-header">
        <h5 class="mb-0">پاک‌سازی پشتیبان‌های قدیمی</h5>
    </div>
    <div class="card-body">
        <form action="<?= url('/admin/backups/cleanup') ?>" method="POST" class="d-flex align-items-center gap-2">
            <?= csrf_field() ?>
            <label for="days_to_keep" class="form-label mb-0">پشتیبان‌های قدیمی‌تر از:</label>
            <input type="number" name="days_to_keep" id="days_to_keep" class="form-control" value="30">
            <span class="text-muted">روز</span>
            <button type="submit" class="btn btn-danger" data-confirm="پاک‌سازی بکاپ‌های قدیمی — بکاپ‌های منقضی حذف می‌شوند و بازگشت‌پذیر نیست. ادامه می‌دهید؟">پاک‌سازی</button>
        </form>
        <small class="text-muted d-block mt-2">این عملیات پشتیبان‌های قدیمی‌تر از مدت زمان مشخص شده را حذف خواهد کرد.</small>
    </div>
</div>
<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
