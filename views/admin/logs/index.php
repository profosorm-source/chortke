<?php
$title = 'لاگ فعالیت‌ها';

ob_start();

// اگر کنترلر متغیر را با نام دیگری پاس داد، سازگار کنیم
$logs = $logs ?? ($activities ?? []);
// 🛡️ FIX-S31-34: نوع فعال (پیش از استفاده در عنوان/تب‌ها تعریف می‌شود)
$activeType = $activeType ?? 'activity';
?>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <!-- 🛡️ FIX-S31-34: عنوان داینامیک — با تبِ نوعِ فعال هم‌نام -->
        <h5 class="mb-0"><?= e($types[$activeType] ?? 'لاگ فعالیت‌ها') ?></h5>
        <small class="text-muted">
            تعداد: <?= e(fa_number((string)\count($logs)) /* FIX-M-VIEW-JALALI: to_jalali روی تعداد → خالی؛ شمارنده با fa_number */) ?>
        </small>
    </div>

    <?php /* 🛡️ FIX-S31-34: تب‌های نوع لاگ — پارامتر ?type= حالا واقعاً فیلتر می‌کند
           (سفیدلیست کنترلر؛ نگاشت type→جدول در LogService::query) */ ?>
    <div class="card-header bg-white border-top-0 pt-0 pb-2">
        <ul class="nav nav-pills flex-wrap gap-1">
            <?php foreach (($types ?? []) as $typeKey => $typeLabel): ?>
                <li class="nav-item">
                    <a class="nav-link py-1 px-3 <?= $activeType === $typeKey ? 'active' : '' ?>"
                       href="<?= url('/admin/logs') ?>?type=<?= e($typeKey) ?>">
                        <?= e($typeLabel) ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>

    <div class="card-body p-0">
        <?php if (empty($logs)): ?>
            <div class="text-center py-5">
                <i class="material-icons text-muted">receipt_long</i>
                <p class="text-muted mt-3 mb-0">هیچ لاگی ثبت نشده است</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>اکشن</th>
                            <th>توضیح</th>
                            <th>کاربر</th>
                            <th>ایمیل</th>
                            <th>IP</th>
                            <th>مرورگر</th>
                            <th>تاریخ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <?php
                            // decode metadata
                            $meta = [];
                            if (!empty($log->metadata)) {
                                $decoded = \json_decode($log->metadata, true);
                                if (\is_array($decoded)) $meta = $decoded;
                            }

                            $attemptEmail = $meta['email'] ?? null;

                            // ✅ تعیین نام و ایمیل نمایش
                            if (!empty($log->user_id)) {
                                // کاربر واقعی
                                $displayName  = $log->full_name ?? 'کاربر';
                                $displayEmail = $log->user_email ?? '-';
                            } else {
                                // user_id = NULL → یا ورود ناموفق یا سیستم
                                if (!empty($attemptEmail)) {
                                    $displayName  = 'ورود ناموفق: ' . $attemptEmail;
                                    $displayEmail = $attemptEmail;
                                } else {
                                    $displayName  = 'سیستم';
                                    $displayEmail = '-';
                                }
                            }

                            $ts = \strtotime($log->created_at);

// تاریخ شمسی
$jalaliDate = to_jalali(\date('Y-m-d', $ts));

// ساعت واقعی با ثانیه از created_at (راند ۷۶: HH:MM:SS برای هم‌بستگی دقیق لاگ)
$time = \date('H:i:s', $ts);

// تبدیل اعداد ساعت به فارسی
$timeFa = fa_digits($time);

$dateTime = $jalaliDate . ' ' . $timeFa;
                            // کوتاه کردن user agent
                            $ua = $log->user_agent ?? '-';
                            $uaShort = $ua !== '-' ? \mb_substr($ua, 0, 45) . '...' : '-';

                            // badge ساده برای بعضی اکشن‌ها
                            $action = $log->action ?? '-';
                            $badgeClass = 'bg-secondary';
                            if (\strpos($action, 'auth.login.success') !== false) $badgeClass = 'bg-success';
                            elseif (\strpos($action, 'auth.login.failed') !== false) $badgeClass = 'bg-danger';
                            elseif (\strpos($action, 'kyc.verify') !== false) $badgeClass = 'bg-success';
                            elseif (\strpos($action, 'kyc.reject') !== false) $badgeClass = 'bg-danger';
                            ?>
                            <tr>
                                <td><?= (int)$log->id ?></td>
                                <td>
                                    <span class="badge <?= e($badgeClass) ?>">
                                        <?= e($action) ?>
                                    </span>
                                </td>
                                <td><?= e($log->description ?? '-') ?></td>
                                <td><?= e($displayName) ?></td>
                                <td><?= e($displayEmail) ?></td>
                                <td><code><?= e($log->ip_address ?? '-') ?></code></td>
                                <td title="<?= e($ua) ?>">
                                    <small class="text-muted"><?= e($uaShort) ?></small>
                                </td>
                                <td><small><?= e($dateTime) ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php /* 🛡️ FIX-S31-RVB-4: صفحه‌بندی — کنترلر page/perPage/total/totalPages را
                   محاسبه و پاس می‌داد ولی ویو نادیده می‌گرفت (صفحات ۲+ غیرقابل‌دسترس).
                   partial مشترک فیلترهای GET (type) را در لینک‌ها حفظ می‌کند. */ ?>
            <?php if ((int)($totalPages ?? 1) > 1): include view_path('partials.pagination'); endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>