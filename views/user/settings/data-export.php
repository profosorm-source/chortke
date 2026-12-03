<?php
$title = $title ?? 'صادر کردن داده‌ها';
$hideSidebar = true;
// 🔓 FIX-M08-2 (Section 32): فهرست خروجی‌های اخیر از کنترلر می‌آید
$recentExports = $recent_exports ?? [];
ob_start();
?>

<div class="container py-4">
    <div class="row">
        <!-- Sidebar — FIX-X82: ناوبری مشترک تنظیمات (مرکز + ۶ بخش، حالت فعال) -->
        <div class="col-md-3 mb-4">
            <?php $settingsNavActive = 'export'; include __DIR__ . '/_settings-nav.php'; ?>
        </div>

        <!-- Content -->
        <div class="col-md-9">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h4 class="m-0"><?= h($title) ?></h4>
                </div>
                <div class="card-body">
                    <p class="mb-4">
                        داده‌های شخصی خود را صادر کنید. فایل شامل اطلاعات پروفایل، تراکنش‌ها و سایر اطلاعات مرتبط شما خواهد بود.
                    </p>

                    <?php // 🔓 FIX-M08-1 (Section 32): توضیح رفتار واقعی — تولید همزمان در همین درخواست و دانلود فوری (نه ایمیل). ?>
                    <div class="alert alert-info">
                        <i class="material-icons me-2 align-middle">info</i>
                        با زدن دکمه، فایل خروجی <strong>بلافاصله در همین درخواست ساخته و دانلود می‌شود</strong>
                        (ایمیلی ارسال نمی‌شود). نسخه‌ای از فایل تا <strong>۳۰ روز</strong> روی سرور نگه داشته می‌شود و
                        می‌توانید آن را از جدول «خروجی‌های اخیر» پایین همین صفحه دوباره دریافت کنید.
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="card border-light">
                                <div class="card-body text-center">
                                    <h5 class="card-title">JSON</h5>
                                    <p class="card-text text-muted">قالب ساختارمند برای تجزیه آسان</p>
                                    <form method="POST" action="<?= url('/data-export/request') ?>" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="format" value="json">
                                        <button type="submit" class="btn btn-primary btn-sm">
                                            <i class="material-icons me-1">download</i> صادر کردن
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card border-light">
                                <div class="card-body text-center">
                                    <h5 class="card-title">CSV</h5>
                                    <p class="card-text text-muted">قالب صفحه‌گسترده برای Excel</p>
                                    <form method="POST" action="<?= url('/data-export/request') ?>" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="format" value="csv">
                                        <button type="submit" class="btn btn-primary btn-sm">
                                            <i class="material-icons me-1">download</i> صادر کردن
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($recentExports)): ?>
                    <?php // 🔓 FIX-M08-2 (Section 32): جدول دریافت مجدد — فایل‌های ۳۰روزه تا پیش از این هیچ مسیر دانلودی نداشتند. ?>
                    <hr class="my-4">
                    <h6 class="mb-3">📥 خروجی‌های اخیر شما</h6>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th scope="col">قالب</th>
                                    <th scope="col">وضعیت</th>
                                    <th scope="col">تاریخ درخواست</th>
                                    <th scope="col">مهلت دریافت</th>
                                    <th scope="col" class="text-end">عملیات</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $statusLabels = [
                                    'completed' => '<span class="badge bg-success">تکمیل‌شده</span>',
                                    'failed' => '<span class="badge bg-danger">ناموفق</span>',
                                    'pending' => '<span class="badge bg-warning text-dark">در انتظار</span>',
                                    'processing' => '<span class="badge bg-info text-dark">در حال پردازش</span>',
                                ];
                                $formatLabels = ['json' => 'JSON', 'csv' => 'CSV', 'excel' => 'Excel'];
                                ?>
                                <?php foreach ($recentExports as $export): ?>
                                <tr>
                                    <td><?= e($formatLabels[$export['format']] ?? strtoupper(str_value($export['format']))) ?></td>
                                    <td><?= $statusLabels[$export['status']] ?? e(str_value($export['status'])) ?></td>
                                    <td dir="ltr" class="small"><?= e(str_value($export['requested_at'])) ?></td>
                                    <td dir="ltr" class="small"><?= e(str_value($export['expires_at'] ?: '—')) ?></td>
                                    <td class="text-end">
                                        <?php if (!empty($export['downloadable'])): ?>
                                        <a href="<?= url('/settings/data-export/download/' . (int)$export['id']) ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="material-icons me-1">file_download</i> دریافت مجدد
                                        </a>
                                        <?php elseif (($export['status'] ?? '') === 'failed'): ?>
                                        <span class="text-muted small"><?= e(mb_substr(str_value($export['error_message'] ?: 'تولید فایل ناموفق بود'), 0, 60)) ?></span>
                                        <?php else: ?>
                                        <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                    <div class="text-end">
                        <a href="<?= url('/dashboard') ?>" class="btn btn-outline-secondary">
                            <i class="material-icons me-2">close</i> بازگشت
                        </a>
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
