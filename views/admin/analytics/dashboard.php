<?php
/* FIX-T4D-09: عنوان هاردکد «مدیریت» حذف شد — کنترلر AdminAnalyticsController
 * عنوان واقعی را پاس می‌دهد و layout از همان استفاده می‌کند. */

/* FIX-R24 (P2): گارد کامل $data[...] — کلید جاافتادهٔ سرویس آنالیتیکس دیگر Notice/TypeError نمی‌دهد؛
 * پیش‌فرض‌ها هم‌نوع با مصرف (عدد=۰، رشته='0'، آرایه=[]) و $period هم گارد شد. */
$period = (string)($period ?? 'day');
$data = is_array($data ?? null) ? $data : [];
$data['users'] = array_merge(['total_users'=>0,'new_users'=>0,'active_users'=>0,'kyc_verified'=>0,'kyc_pending'=>0], is_array($data['users'] ?? null) ? $data['users'] : []);
$data['transactions'] = array_merge(['deposits'=>['count'=>0],'withdrawals'=>['count'=>0],'platform_fee'=>0,'net_flow'=>0], is_array($data['transactions'] ?? null) ? $data['transactions'] : []);
$data['transactions']['deposits'] = array_merge(['count'=>0], is_array($data['transactions']['deposits'] ?? null) ? $data['transactions']['deposits'] : []);
$data['transactions']['withdrawals'] = array_merge(['count'=>0], is_array($data['transactions']['withdrawals'] ?? null) ? $data['transactions']['withdrawals'] : []);
$data['social_tasks'] = array_merge(['ads'=>['active'=>0],'executions'=>['total'=>0,'approval_rate'=>0,'avg_score'=>0]], is_array($data['social_tasks'] ?? null) ? $data['social_tasks'] : []);
$data['social_tasks']['ads'] = array_merge(['active'=>0], is_array($data['social_tasks']['ads'] ?? null) ? $data['social_tasks']['ads'] : []);
$data['social_tasks']['executions'] = array_merge(['total'=>0,'approval_rate'=>0,'avg_score'=>0], is_array($data['social_tasks']['executions'] ?? null) ? $data['social_tasks']['executions'] : []);
$data['ratings'] = array_merge(['total_ratings'=>0,'average_rating'=>0,'moderation_status'=>['pending'=>0,'approved'=>0]], is_array($data['ratings'] ?? null) ? $data['ratings'] : []);
$data['ratings']['moderation_status'] = array_merge(['pending'=>0,'approved'=>0], is_array($data['ratings']['moderation_status'] ?? null) ? $data['ratings']['moderation_status'] : []);
$data['revenue'] = array_merge(['net_profit'=>0,'income'=>['total'=>0],'expenses'=>['total'=>0]], is_array($data['revenue'] ?? null) ? $data['revenue'] : []);
$data['revenue']['income'] = array_merge(['total'=>0], is_array($data['revenue']['income'] ?? null) ? $data['revenue']['income'] : []);
$data['revenue']['expenses'] = array_merge(['total'=>0], is_array($data['revenue']['expenses'] ?? null) ? $data['revenue']['expenses'] : []);
$data['system_health'] = array_merge(['database_size_mb'=>null,'recent_errors'=>null,'rate_limit_hits'=>0], is_array($data['system_health'] ?? null) ? $data['system_health'] : []);

ob_start();
?>
<div class="container-fluid py-4">
    <div class="row mb-4">
        <div class="col-md-8">
            <h1><?= e($title) ?></h1>
        </div>
        <div class="col-md-4 text-end">
            <div class="btn-group" role="group">
                <a href="<?= url('/admin/analytics?period=day') ?>" class="btn btn-outline-primary <?= $period === 'day' ? 'active' : '' ?>">امروز</a>
                <a href="<?= url('/admin/analytics?period=week') ?>" class="btn btn-outline-primary <?= $period === 'week' ? 'active' : '' ?>">این هفته</a>
                <a href="<?= url('/admin/analytics?period=month') ?>" class="btn btn-outline-primary <?= $period === 'month' ? 'active' : '' ?>">این ماه</a>
                <a href="<?= url('/admin/analytics?period=year') ?>" class="btn btn-outline-primary <?= $period === 'year' ? 'active' : '' ?>">این سال</a>
            </div>
        </div>
    </div>

    <!-- Key Metrics Cards -->
    <div class="row g-3 mb-4">
        <!-- Users -->
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted small m-0">کل کاربران</p>
                            <h3 class="m-0 text-primary"><?= fa_number(number_format($data['users']['total_users'])) ?></h3>
                            <small class="text-success">+<?= fa_number((string)$data['users']['new_users']) ?> جدید</small>
                        </div>
                        <span >👥</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Active Users -->
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted small m-0">کاربران فعال</p>
                            <h3 class="m-0 text-success"><?= fa_number(number_format($data['users']['active_users'])) ?></h3>
                            <small class="text-muted"><?= fa_number(7) ?> روز گذشته</small>
                        </div>
                        <span >🔥</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Revenue -->
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted small m-0">درآمد خالص</p>
                            <h3 class="m-0 text-info"><?= fa_number(number_format((int)$data['revenue']['net_profit'])) ?></h3>
                            <!-- FIX-CY3-A1: کلید‌های سطح-بالا = IRT صادقانه؛ خط جدا برای تتر -->
                            <small class="text-muted">تومان<?php
                                $__usdtIncome = (float)($data['revenue']['usdt_income_total'] ?? 0);
                                if ($__usdtIncome > 0):
                            ?> · <?= fa_number(number_format((int)$__usdtIncome)) ?> تتر<?php endif; ?></small>
                        </div>
                        <span >💰</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tasks -->
        <div class="col-md-3">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <p class="text-muted small m-0">کل وظایف</p>
                            <h3 class="m-0 text-warning"><?= fa_number(number_format($data['social_tasks']['executions']['total'])) ?></h3>
                            <small class="text-success"><?= e($data['social_tasks']['executions']['approval_rate']) ?>% تایید</small>
                        </div>
                        <span >✓</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Detailed Sections -->
    <div class="row g-3">
        <!-- Users Section -->
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">
                        <a href="<?= url('/admin/analytics/users') ?>" class="text-decoration-none">
                            👥 تحلیل‌های کاربران
                        </a>
                    </h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>کل کاربران</td>
                            <td><strong><?= fa_number(number_format($data['users']['total_users'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کاربران فعال</td>
                            <td><strong><?= fa_number(number_format($data['users']['active_users'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>KYC تأیید‌شده</td>
                            <td><strong><?= fa_number(number_format($data['users']['kyc_verified'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>KYC منتظر</td>
                            <td><strong><?= fa_number(number_format($data['users']['kyc_pending'])) ?></strong></td>
                        </tr>
                    </table>
                    <a href="<?= url('/admin/analytics/users') ?>" class="btn btn-sm btn-outline-primary w-100">مشاهده جزئیات</a>
                </div>
            </div>
        </div>

        <!-- Transactions Section -->
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">
                        <a href="<?= url('/admin/analytics/transactions') ?>" class="text-decoration-none">
                            💳 تحلیل‌های تراکنش‌ها
                        </a>
                    </h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <!-- H-04 (گزارش بخش ۳۲): کلیدها پیش‌تر به منبع ناموجود اشاره داشتند و همیشه ۰ بود؛
                         حالا deposits/withdrawals از شمارش واقعی transactions و platform_fee از site_revenue می‌آید -->
                            <td>واریز‌ها</td>
                            <td><strong><?= fa_number(number_format($data['transactions']['deposits']['count'])) ?></strong>
                                <small class="text-muted">(<?= fa_number(number_format((float)($data['transactions']['deposits']['amount'] ?? 0))) ?> تومان)</small></td>
                        </tr>
                        <tr>
                            <td>برداشت‌ها</td>
                            <td><strong><?= fa_number(number_format($data['transactions']['withdrawals']['count'])) ?></strong>
                                <small class="text-muted">(<?= fa_number(number_format((float)($data['transactions']['withdrawals']['amount'] ?? 0))) ?> تومان)</small></td>
                        </tr>
                        <tr>
                            <td>درآمد پلتفرم</td>
                            <td><strong><?= fa_number(number_format((int)$data['transactions']['platform_fee'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>جریان خالص</td>
                            <td><strong class="text-<?= e($data['transactions']['net_flow'] > 0 ? 'success' : 'danger') ?>">
                                <?= fa_number(number_format((int)$data['transactions']['net_flow'])) ?>
                            </strong></td>
                        </tr>
                    </table>
                    <a href="<?= url('/admin/analytics/transactions') ?>" class="btn btn-sm btn-outline-primary w-100">مشاهده جزئیات</a>
                </div>
            </div>
        </div>

        <!-- Social Tasks Section -->
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">
                        <a href="<?= url('/admin/analytics/social-tasks') ?>" class="text-decoration-none">
                            📱 وظایف اجتماعی
                        </a>
                    </h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>آگهی‌های فعال</td>
                            <td><strong><?= fa_number(number_format($data['social_tasks']['ads']['active'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>کل اجراها</td>
                            <td><strong><?= fa_number(number_format($data['social_tasks']['executions']['total'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>نرخ تایید</td>
                            <td><strong><?= e($data['social_tasks']['executions']['approval_rate']) ?>%</strong></td>
                        </tr>
                        <tr>
                            <td>میانگین امتیاز</td>
                            <td><strong><?= fa_number(number_format($data['social_tasks']['executions']['avg_score'], 2)) ?>/۱۰</strong></td>
                        </tr>
                    </table>
                    <a href="<?= url('/admin/analytics/social-tasks') ?>" class="btn btn-sm btn-outline-primary w-100">مشاهده جزئیات</a>
                </div>
            </div>
        </div>

        <!-- Ratings Section -->
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">
                        <a href="<?= url('/admin/analytics/ratings') ?>" class="text-decoration-none">
                            ⭐ امتیازات و نظرات
                        </a>
                    </h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <tr>
                            <td>کل امتیازات</td>
                            <td><strong><?= fa_number(number_format($data['ratings']['total_ratings'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>میانگین امتیاز</td>
                            <td><strong><?= fa_number(number_format($data['ratings']['average_rating'], 1)) ?>/۵</strong></td>
                        </tr>
                        <tr>
                            <td>منتظر بررسی</td>
                            <td><strong><?= fa_number(number_format($data['ratings']['moderation_status']['pending'])) ?></strong></td>
                        </tr>
                        <tr>
                            <td>تأیید‌شده</td>
                            <td><strong><?= fa_number(number_format($data['ratings']['moderation_status']['approved'])) ?></strong></td>
                        </tr>
                    </table>
                    <a href="<?= url('/admin/analytics/ratings') ?>" class="btn btn-sm btn-outline-primary w-100">مشاهده جزئیات</a>
                </div>
            </div>
        </div>

        <!-- Revenue Section -->
        <div class="col-md-12">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">
                        <a href="<?= url('/admin/analytics/revenue') ?>" class="text-decoration-none">
                            💹 تحلیل‌های درآمد
                        </a>
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row text-center">
                        <div class="col-md-3">
                            <h6 class="text-muted">درآمد کل</h6>
                            <h4 class="text-success"><?= fa_number(number_format((int)$data['revenue']['income']['total'])) ?></h4>
                        <!-- FIX-CY3-A1 (یافتهٔ ۱ بچ CY3): درآمد per-currency — خط تتر فقط وقتی داده دارد -->
                        <?php if ((float)($data['revenue']['usdt_income_total'] ?? 0) > 0): ?>
                        <h5 class="text-success mt-1"><?= fa_number(number_format((int)$data['revenue']['usdt_income_total'])) ?> <small>تتر</small></h5>
                        <?php endif; ?>
                        </div>
                        <div class="col-md-3">
                            <h6 class="text-muted">هزینه‌ها</h6>
                            <h4 class="text-danger"><?= fa_number(number_format((int)$data['revenue']['expenses']['total'])) ?></h4>
                        </div>
                        <div class="col-md-3">
                            <h6 class="text-muted">سود خالص</h6>
                            <h4 class="text-<?= e($data['revenue']['net_profit'] > 0 ? 'success' : 'danger') ?>">
                                <?= fa_number(number_format((int)$data['revenue']['net_profit'])) ?>
                            </h4>
                        </div>
                        <div class="col-md-3">
                            <form method="POST" action="<?= url('/admin/analytics/export') ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="period" value="<?= e($period) ?>">
                                <button type="submit" name="format" value="pdf" class="btn btn-sm btn-outline-secondary" title="صفحهٔ چاپی — از دیالوگ مرورگر «Save as PDF» را انتخاب کنید">
                                    🖨 چاپ / ذخیره PDF
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- System Health -->
    <div class="row mt-4">
        <div class="col-md-12">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h5 class="m-0">
                        <a href="<?= url('/admin/analytics/system-health') ?>" class="text-decoration-none">
                            🔧 سلامت سیستم
                        </a>
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4">
                            <!-- M-11 (گزارش بخش ۳۲): مقدار واقعی از information_schema —
                                 قبلاً ثابت ۰ بود؛ نبودِ داده = «—» -->
                            <strong>حجم دیتابیس:</strong>
                            <?= $data['system_health']['database_size_mb'] !== null
                                ? fa_number(number_format((float)$data['system_health']['database_size_mb'], 1)) . ' MB'
                                : '—' ?>
                        </div>
                        <div class="col-md-4">
                            <!-- M-11: خطاهای واقعی ۲۴ ساعت اخیر از sentry_events —
                                 قبلاً لیست خالی ثابت بود؛ نبودِ داده = «—» -->
                            <strong>خطاهای ۲۴ ساعت اخیر:</strong>
                            <?= is_array($data['system_health']['recent_errors'])
                                ? fa_number(number_format(count($data['system_health']['recent_errors']))) . ' نوع خطا'
                                : '—' ?>
                        </div>
                        <div class="col-md-4">
                            <strong>تجاوز rate limit (24 ساعت):</strong>
                            <?= e($data['system_health']['rate_limit_hits']) ?> بار
                        </div>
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
