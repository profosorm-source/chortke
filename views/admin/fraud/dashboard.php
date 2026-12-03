<?php
$title = 'داشبورد ضد تقلب';
ob_start();
?>

<div class="container-fluid">
    <h4 class="mb-4">داشبورد ضد تقلب (Anti-Fraud)</h4>

    <!-- آمار -->
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="stats-card">
                <div class="stats-icon">
                    <i class="material-icons">warning</i>
                </div>
                <div class="stats-content">
                    <h3><?= e($stats['high_risk_users']) ?></h3>
                    <span>کاربران پرریسک</span>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stats-card">
                <div class="stats-icon">
                    <i class="material-icons">block</i>
                </div>
                <div class="stats-content">
                    <h3><?= e($stats['blacklisted_users']) ?></h3>
                    <span>لیست سیاه</span>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stats-card">
                <div class="stats-icon">
                    <i class="material-icons">report_problem</i>
                </div>
                <div class="stats-content">
                    <h3><?= e($stats['today_suspicious']) ?></h3>
                    <span>فعالیت مشکوک امروز</span>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stats-card">
                <div class="stats-icon">
                    <i class="material-icons">cancel</i>
                </div>
                <div class="stats-content">
                    <h3><?= e($stats['today_rejected']) ?></h3>
                    <span>تسک رد شده امروز</span>
                </div>
            </div>
        </div>
    </div>

    <!-- فعالیت‌های مشکوک -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">فعالیت‌های مشکوک اخیر</h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr>
                            <th>کاربر</th>
                            <th>اقدام</th>
                            <th>توضیحات</th>
                            <th>زمان</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentSuspicious)): ?>
                        <tr><td colspan="4" class="text-center text-muted">فعالیتی مشکوک ثبت نشده است</td></tr>
                        <?php endif; ?>
                        <?php foreach ($recentSuspicious as $activity): ?>
                        <tr>
                            <td>
                                <strong><?= e($activity->full_name) ?></strong><br>
                                <small class="text-muted"><?= e($activity->email) ?></small>
                            </td>
                            <td><code><?= e($activity->action) ?></code></td>
                            <td><?= e($activity->description ?? '-') ?></td>
                            <td><?= to_jalali($activity->created_at) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- IP های مشکوک -->
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">IP های مشکوک</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <?php /* FIX-X222b (راند 59): دادهٔ سرویس آرایه است (ip_address/user_count/fraud_count) —
                                           ستون «جلسات» کلید موهومی total_sessions را می‌خواند که در سرویس نیست */ ?>
                                    <th>IP</th>
                                    <th>تعداد کاربر</th>
                                    <th>تعداد تقلب</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($suspiciousIPs)): ?>
                                <tr><td colspan="3" class="text-center text-muted">IP مشکوکی ثبت نشده است</td></tr>
                                <?php endif; ?>
                                <?php foreach ($suspiciousIPs as $ip): ?>
                                <?php /* X367: سرویس مرزِ تایپ‌شدهٔ list<array> می‌دهد — coerce در ویو ممنوع (ViewDataBoundary) */ ?>
                                <tr>
                                    <td><code><?= e($ip['ip_address'] ?? '—') ?></code></td>
                                    <td><span class="badge badge-danger"><?= (int)($ip['user_count'] ?? 0) ?></span></td>
                                    <td><?= (int)($ip['fraud_count'] ?? 0) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- FIX-X222 (راند 59): این بخش «Fingerprint های تکراری» بود ولی دادهٔ واقعی
             top_suspicious_users است (آرایهٔ username/fraud_count) — خواندن $fp->fingerprint
             هرگز وجود نداشت (ایسوی #20/#21). اکنون هم‌راستا با دادهٔ واقعی سرویس. -->
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">کاربران مشکوک برتر</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>کاربر</th>
                                    <th>تعداد تقلب</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($duplicateFingerprints)): ?>
                                <tr><td colspan="2" class="text-center text-muted">کاربر مشکوکی ثبت نشده است</td></tr>
                                <?php endif; ?>
                                <?php foreach ($duplicateFingerprints as $fp): ?>
                                <?php /* X367: سرویس مرزِ تایپ‌شدهٔ list<array> می‌دهد — coerce در ویو ممنوع (ViewDataBoundary) */ ?>
                                <tr>
                                    <td>
                                        <code><?= e($fp['username'] ?? ('#' . ($fp['user_id'] ?? '?'))) ?></code>
                                        <?php if (!empty($fp['is_blacklisted'])): ?><span class="badge badge-danger">سیاه</span><?php endif; ?>
                                    </td>
                                    <td><span class="badge badge-warning"><?= (int)($fp['fraud_count'] ?? 0) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>