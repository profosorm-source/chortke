<?php
// views/admin/social-accounts/index.php
use App\Enums\SocialPlatform;

$title = 'مدیریت حساب‌های اجتماعی';

ob_start();
?>
<div id="socialAccountsRoot" data-base="<?= url('/admin/social-accounts') ?>"></div>


<div class="page-header">
    <h4><i class="material-icons">people_outline</i> حساب‌های اجتماعی</h4>
</div>

<!-- فیلتر -->
<div class="filter-card">
    <form method="GET" action="<?= url('/admin/social-accounts') ?>" class="filter-form">
        <select name="status" class="form-control-sm">
            <option value="">همه وضعیت‌ها</option>
            <option value="pending" <?= ($filters['status'] ?? '') === 'pending' ? 'selected' : '' ?>>در انتظار</option>
            <option value="verified" <?= ($filters['status'] ?? '') === 'verified' ? 'selected' : '' ?>>تایید شده</option>
            <option value="rejected" <?= ($filters['status'] ?? '') === 'rejected' ? 'selected' : '' ?>>رد شده</option>
        </select>
        <select name="platform" class="form-control-sm">
            <option value="">همه پلتفرم‌ها</option>
            <?php /* FIX-F21-02-LT (بستهٔ ۷): آپشن‌های فیلتر از منبع واحد SocialPlatform
                     تولید می‌شوند — قبلاً هاردکد بود و با UI کاربر/والیدیتور دریفت می‌کرد */
                  $selectedPlatform = (string)($filters['platform'] ?? '');
                  foreach (SocialPlatform::forSelect() as $platformValue => $platformLabel): ?>
                <option value="<?= e($platformValue) ?>" <?= $selectedPlatform === $platformValue ? 'selected' : '' ?>><?= e($platformLabel) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="search" class="form-control-sm" placeholder="جستجو..." value="<?= e($filters['search'] ?? '') ?>">
        <button type="submit" class="btn btn-sm btn-primary"><i class="material-icons">search</i></button>
    </form>
    <span class="filter-count">مجموع: <?= fa_number(number_format($total ?? 0)) ?></span>
</div>

<div class="table-responsive">
    <table class="data-table">
        <thead>
            <tr>
                <th>#</th>
                <th>کاربر</th>
                <th>پلتفرم</th>
                <th>نام کاربری</th>
                <th>فالوور</th>
                <th>پست</th>
                <th>قدمت</th>
                <th>وضعیت</th>
                <th>تاریخ</th>
                <th>عملیات</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($accounts)): ?>
                <tr>
                    <td colspan="10"><?php $__t = $title ?? null; $title = 'هنوز حساب اجتماعی ثبت نشده است'; $icon = 'share'; $text = 'به‌محض ثبت و تأیید اولین حساب اجتماعی توسط کاربران، اینجا نمایش داده می‌شود.'; include view_path('partials.empty-state'); if ($__t !== null) { $title = $__t; } unset($__t); ?></td>
                </tr>
            <?php else: ?>
            <?php foreach ($accounts as $acc): ?>
                <tr data-id="<?= e($acc->id) ?>">
                    <td><?= e($acc->id) ?></td>
                    <td>
                        <div class="user-cell">
                            <strong><?= e($acc->user_name ?? '') ?></strong>
                            <small><?= e($acc->user_email ?? '') ?></small>
                        </div>
                    </td>
                    <td>
                        <span class="badge-sm platform-<?= e($acc->platform) ?>">
                            <?= e(social_platform_label($acc->platform)) ?>
                        </span>
                    </td>
                    <td>
                        <a href="<?= sanitize_url($acc->profile_url) ?>" rel="noopener noreferrer" target="_blank" class="ltr-text">
                            @<?= e($acc->username) ?>
                        </a>
                    </td>
                    <td><?= fa_number(number_format($acc->follower_count)) ?></td>
                    <td><?= fa_number(number_format($acc->post_count)) ?></td>
                    <td><?= e($acc->account_age_months) ?> ماه</td>
                    <td>
                        <span class="badge badge-<?= e(social_status_badge($acc->status)) ?>">
                            <?= e(social_status_label($acc->status)) ?>
                        </span>
                    </td>
                    <td><?= to_jalali($acc->created_at) ?></td>
                    <td>
                        <?php if ($acc->status === 'pending'): ?>
                            <button class="btn btn-xs btn-success btn-verify" data-id="<?= e($acc->id) ?>">
                                <i class="material-icons">check</i>
                            </button>
                            <button class="btn btn-xs btn-danger btn-reject" data-id="<?= e($acc->id) ?>">
                                <i class="material-icons">close</i>
                            </button>
                        <?php else: ?>
                            <a href="<?= url('/admin/social-accounts/' . $acc->id) ?>" class="btn btn-xs btn-outline-secondary">
                                <i class="material-icons">visibility</i>
                            </a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php
/* FIX-R28C: pager دست‌ساز (حلقهٔ for با $_GET دستی + http_build_query) حذف شد → partial مشترک
   (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی). URL مثل قبل = مسیر جاری + کل GET فعلی + page
   (fallback $_GET خود partial — قبلاً http_build_query($_GET + page) روی url() همین مسیر). */
if (($totalPages ?? 1) > 1): ?>
    <?php include view_path('partials.pagination'); ?>
<?php endif; ?>



<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/socialaccounts.js') . '"></script>';
include view_path('layouts.admin');
?>
