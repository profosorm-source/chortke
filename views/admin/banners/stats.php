<?php
$title = 'آمار تبلیغات';
ob_start();
?>

<div class="admin-content">
    <div class="page-header">
        <h1>📊 آمار و گزارش</h1>
        <a href="<?= url('/admin/banners') ?>" class="btn btn-secondary">بازگشت</a>
    </div>

    <div class="stats-overview">
        <div class="stat-box">
            <div class="stat-icon">📢</div>
            <div class="stat-details">
                <div class="stat-number"><?= fa_number(number_format($stats['total'])) ?></div>
                <div class="stat-label">کل بنرها</div>
            </div>
        </div>

        <div class="stat-box">
            <div class="stat-icon">✅</div>
            <div class="stat-details">
                <div class="stat-number"><?= fa_number(number_format($stats['active'])) ?></div>
                <div class="stat-label">فعال</div>
            </div>
        </div>

        <div class="stat-box">
            <div class="stat-icon">⏳</div>
            <div class="stat-details">
                <div class="stat-number"><?= fa_number(number_format($stats['pending'])) ?></div>
                <div class="stat-label">در انتظار تایید</div>
            </div>
        </div>

        <div class="stat-box">
            <div class="stat-icon">👁️</div>
            <div class="stat-details">
                <div class="stat-number"><?= fa_number(number_format($stats['total_impressions'])) ?></div>
                <div class="stat-label">کل نمایش</div>
            </div>
        </div>

        <div class="stat-box">
            <div class="stat-icon">👆</div>
            <div class="stat-details">
                <div class="stat-number"><?= fa_number(number_format($stats['total_clicks'])) ?></div>
                <div class="stat-label">کل کلیک</div>
            </div>
        </div>

        <div class="stat-box">
            <div class="stat-icon">📈</div>
            <div class="stat-details">
                <div class="stat-number">
                    <?= $stats['total_impressions'] > 0 ? fa_number(number_format(($stats['total_clicks'] / $stats['total_impressions']) * 100, 2)) : 0 ?>%
                </div>
                <div class="stat-label">نرخ کلیک (CTR)</div>
            </div>
        </div>
    </div>

    <div class="placements-stats">
        <h2>آمار جایگاه‌ها</h2>
        <?php /* FIX (8-e): ستون‌های title/page/max_banners در banner_placements وجود ندارند
               (اسکیمای زنده: id/name/slug/description/is_active + active_banners محاسبه‌شده در
               BannerPlacement::allWithBannerCount) — نمایش با ستون‌های واقعی انجام می‌شود. */ ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>جایگاه</th>
                    <th>شناسه</th>
                    <th>وضعیت</th>
                    <th>بنرهای فعال</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($placements as $p): ?>
                    <tr>
                        <td><?= e($p->name ?? '—') ?></td>
                        <td><code><?= e($p->slug ?? '') ?></code></td>
                        <td>
                            <span class="badge <?= !empty($p->is_active) ? 'badge-success' : 'badge-secondary' ?>">
                                <?= !empty($p->is_active) ? 'فعال' : 'غیرفعال' ?>
                            </span>
                        </td>
                        <td><?= (int)($p->active_banners ?? 0) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>



<?php
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/adminbannersstats.css') . '">';
$content = ob_get_clean();
include view_path('layouts.admin');
?>
