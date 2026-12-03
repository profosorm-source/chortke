<?php
/**
 * hub.php — مرکز تنظیمات (فاز M — /settings)
 * نمای کلی همهٔ بخش‌های تنظیمات با وضعیت زندهٔ هر بخش
 */
$title = 'مرکز تنظیمات';
$hideSidebar = true;
$settingsNavActive = 'hub';

$user = $user ?? auth();
$settings = $settings ?? [];

$themeLabels = ['light' => 'روشن', 'dark' => 'تاریک', 'auto' => 'خودکار'];
$visibilityLabels = ['public' => 'عمومی', 'friends' => 'فقط دوستان', 'private' => 'خصوصی'];

$currentTheme = $themeLabels[$settings['theme'] ?? 'light'] ?? ($settings['theme'] ?? '—');
$currentLang = ($settings['language'] ?? 'fa') === 'fa' ? 'فارسی' : 'English';
$currentTz = $settings['timezone'] ?? '—';
$currentVisibility = $visibilityLabels[$settings['profile_visibility'] ?? 'public'] ?? '—';
$is2faOn = !empty($user->two_factor_enabled);
$emailVerified = !empty($user->email_verified_at);

$sections = [
    [
        'href' => url('/settings/general'),
        'icon' => 'tune',
        'title' => 'تنظیمات عمومی',
        'desc' => 'زبان، منطقهٔ زمانی، تم و قالب تاریخ رابط کاربری',
        'stats' => [
            ['تم', $currentTheme],
            ['زبان', $currentLang],
        ],
    ],
    [
        'href' => url('/settings/privacy'),
        'icon' => 'lock',
        'title' => 'حریم خصوصی',
        'desc' => 'سطح دیده‌شدن پروفایل، وضعیت آنلاین و مجوز پیام',
        'stats' => [
            ['دیده‌شدن پروفایل', $currentVisibility],
        ],
    ],
    [
        'href' => url('/settings/security'),
        'icon' => 'security',
        'title' => 'امنیت',
        'desc' => 'احراز دو مرحله‌ای، هشدارهای ورود و خروج خودکار',
        'stats' => [
            ['ورود دو مرحله‌ای', $is2faOn ? 'فعال' : 'غیرفعال'],
            ['ایمیل', $emailVerified ? 'تأیید شده' : 'تأیید نشده'],
        ],
    ],
    [
        'href' => url('/settings/notifications'),
        'icon' => 'notifications',
        'title' => 'اعلان‌ها',
        'desc' => 'ترجیحات دریافت پیام، هشدار و خبرنامه',
        'stats' => [],
    ],
    [
        'href' => url('/settings/data-export'),
        'icon' => 'download',
        'title' => 'صادر کردن داده‌ها',
        'desc' => 'دریافت نسخهٔ کامل داده‌های حساب خودتان',
        'stats' => [],
    ],
    [
        'href' => url('/settings/account-deletion'),
        'icon' => 'delete_forever',
        'title' => 'حذف حساب',
        'desc' => 'درخواست حذف دائمی حساب و لغو درخواست‌های در انتظار',
        'stats' => [],
    ],
];

ob_start();
?>

<div class="container py-4">
    <div class="row">
        <!-- Sidebar -->
        <div class="col-md-3 mb-4">
            <?php include __DIR__ . '/_settings-nav.php'; ?>
        </div>

        <!-- Content -->
        <div class="col-md-9">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-light">
                    <h4 class="m-0"><i class="material-icons me-2">apps</i>مرکز تنظیمات</h4>
                </div>
                <div class="card-body">
                    <p class="text-muted mb-0">همهٔ بخش‌های تنظیمات حساب از یک مرکز واحد. برای ویرایش، روی هر بخش بروید.</p>
                </div>
            </div>

            <div class="row g-3">
                <?php foreach ($sections as $s): ?>
                <div class="col-md-6">
                    <a href="<?= $s['href'] ?>" class="text-decoration-none">
                        <div class="card shadow-sm h-100 settings-hub-card">
                            <div class="card-body">
                                <div class="d-flex align-items-center mb-2">
                                    <span class="settings-hub-icon d-inline-flex align-items-center justify-content-center rounded-circle bg-light me-3">
                                        <i class="material-icons"><?= $s['icon'] ?></i>
                                    </span>
                                    <h5 class="mb-0 text-body"><?= h($s['title']) ?></h5>
                                    <i class="material-icons text-muted me-auto">chevron_left</i>
                                </div>
                                <p class="text-muted small mb-2"><?= h($s['desc']) ?></p>
                                <?php if (!empty($s['stats'])): ?>
                                <div class="d-flex flex-wrap gap-2">
                                    <?php foreach ($s['stats'] as [$k, $v]): ?>
                                    <span class="badge bg-light text-dark border"><?= h($k) ?>: <strong><?= h((string)$v) ?></strong></span>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<style nonce="<?= e(csp_nonce()) ?>">
.settings-hub-card { transition: transform .15s ease, box-shadow .15s ease; }
.settings-hub-card:hover { transform: translateY(-2px); box-shadow: 0 .5rem 1rem rgba(0,0,0,.10) !important; }
.settings-hub-icon { width: 42px; height: 42px; }
.settings-hub-icon .material-icons { font-size: 22px; }
</style>

<?php
$content = ob_get_clean();
include view_path('layouts.user');
?>
