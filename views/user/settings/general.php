<?php
$title = $title ?? 'تنظیمات عمومی';
$hideSidebar = true;
ob_start();
?>

<div class="container py-4">
    <div class="row">
        <!-- Sidebar — FIX-X82: ناوبری مشترک تنظیمات (مرکز + ۶ بخش، حالت فعال) -->
        <div class="col-md-3 mb-4">
            <?php $settingsNavActive = 'general'; include __DIR__ . '/_settings-nav.php'; ?>
        </div>

        <!-- Content -->
        <div class="col-md-9">
            <div class="card shadow-sm">
                <div class="card-header bg-light">
                    <h4 class="m-0"><?= e($title) ?></h4>
                </div>
                <div class="card-body">
                    <form method="POST" action="<?= url('/settings/general/update') ?>">
                        <?= csrf_field() ?>

                        <!-- Language -->
                        <div class="mb-3">
                            <label for="language" class="form-label">زبان</label>
                            <select id="language" name="language" class="form-select">
                                <?php foreach ($languages as $code => $name): ?>
                                    <option value="<?= e($code) ?>" <?= $settings['language'] === $code ? 'selected' : '' ?>>
                                        <?= e($name) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">زبان پیش‌فرض رابط کاربری را انتخاب کنید</small>
                        </div>

                        <!-- Timezone -->
                        <div class="mb-3">
                            <label for="timezone" class="form-label">منطقه زمانی</label>
                            <select id="timezone" name="timezone" class="form-select max-h-300">
                                <?php foreach ($timezones as $tz): ?>
                                    <option value="<?= e($tz) ?>" <?= $settings['timezone'] === $tz ? 'selected' : '' ?>>
                                        <?= e($tz) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">منطقه زمانی برای نمایش اوقات انتخاب کنید</small>
                        </div>

                        <!-- Theme -->
                        <div class="mb-3">
                            <label for="theme" class="form-label">تم</label>
                            <select id="theme" name="theme" class="form-select">
                                <?php foreach ($themes as $code => $name): ?>
                                    <option value="<?= e($code) ?>" <?= $settings['theme'] === $code ? 'selected' : '' ?>>
                                        <?= e($name) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">تم رابط کاربری را انتخاب کنید</small>
                        </div>

                        <!-- Date Format -->
                        <div class="mb-3">
                            <label for="date_format" class="form-label">قالب تاریخ</label>
                            <select id="date_format" name="date_format" class="form-select">
                                <?php foreach ($date_formats as $code => $name): ?>
                                    <option value="<?= e($code) ?>" <?= $settings['date_format'] === $code ? 'selected' : '' ?>>
                                        <?= e($name) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-muted">قالب تاریخ در نمایش‌ها انتخاب کنید</small>
                        </div>

                        <!-- Items Per Page -->
                        <div class="mb-3">
                            <label for="items_per_page" class="form-label">تعداد آیتم در هر صفحه</label>
                            <input type="number" id="items_per_page" name="items_per_page" 
                                   class="form-control" min="10" max="100"
                                   value="<?= (int)$settings['items_per_page'] ?>">
                            <small class="text-muted">تعداد آیتم‌های نمایش‌شده در لیست‌ها</small>
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="material-icons me-2">save</i> ذخیره تنظیمات
                            </button>
                            <a href="<?= url('/dashboard') ?>" class="btn btn-outline-secondary">
                                <i class="material-icons me-2">close</i> انصراف
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.user');
?>
