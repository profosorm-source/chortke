<?php
/**
 * _settings-nav.php — ناوبری مشترک بخش تنظیمات (فاز M)
 * متغیر: $settingsNavActive — کلید بخش فعال ('hub','general','privacy','security','notifications','export','deletion')
 */
$settingsNavActive = $settingsNavActive ?? 'hub';
$settingsNavItems = [
    ['key' => 'hub',           'href' => url('/settings'),                 'icon' => 'apps',     'label' => 'مرکز تنظیمات'],
    ['key' => 'general',       'href' => url('/settings/general'),         'icon' => 'settings', 'label' => 'تنظیمات عمومی'],
    ['key' => 'privacy',       'href' => url('/settings/privacy'),         'icon' => 'lock',     'label' => 'حریم خصوصی'],
    ['key' => 'security',      'href' => url('/settings/security'),        'icon' => 'security', 'label' => 'امنیتی'],
    ['key' => 'notifications', 'href' => url('/settings/notifications'),   'icon' => 'notifications', 'label' => 'اعلان‌ها'],
    ['key' => 'export',        'href' => url('/settings/data-export'),     'icon' => 'download', 'label' => 'صادر کردن داده‌ها'],
    ['key' => 'deletion',      'href' => url('/settings/account-deletion'),'icon' => 'delete',   'label' => 'حذف حساب'],
];
?>
<div class="list-group">
    <?php foreach ($settingsNavItems as $item): ?>
        <a href="<?= $item['href'] ?>" class="list-group-item list-group-item-action <?= $settingsNavActive === $item['key'] ? 'active' : '' ?>">
            <i class="material-icons me-2"><?= $item['icon'] ?></i> <?= h($item['label']) ?>
        </a>
    <?php endforeach; ?>
</div>
