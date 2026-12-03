<?php
$title = 'ایجاد نقش جدید';

/* FIX-M-VIEW-FLASH: getFlash('old') اینجا flash را دوباره مصرف می‌کرد (view() از قبل extract کرده)
   → بازپرکردن فرم کاملاً از کار افتاده بود. اکنون از متغیر extract‌شدهٔ $old استفاده می‌شود. */
$old        = $old ?? [];
$flashError = $flashError ?? null;
ob_start();
?>

<div class="content-header">
    <div class="d-flex justify-content-between align-items-center">
        <div>
            <h4 class="page-title mb-1">
                <i class="material-icons text-primary">add_circle</i>
                ایجاد نقش جدید
            </h4>
            <p class="text-muted mb-0">تعریف نقش و تخصیص دسترسی‌ها</p>
        </div>
        <a href="<?= url('/admin/roles') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="material-icons">arrow_forward</i>
            بازگشت
        </a>
    </div>
</div>

<!-- پیام خطا -->
<?php if (!empty($flashError)): ?>
<div class="alert alert-danger alert-dismissible fade show mt-3" role="alert">
    <i class="material-icons">error</i>
    <?= e($flashError) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<form action="<?= url('/admin/roles/store') ?>" method="POST">
    <?= csrf_field() ?>
    <?php
    // 🛡️ FIX-S9-16 (گزارش بخش ۹): بازیابیِ کاملِ فرم — قبلاً فقط نام/slug/توضیح
    // بازیابی می‌شد و $old['permissions'] نادیده گرفته می‌شد (انتخابِ مجوزها با هر
    // خطای اعتبارسنجی از بین می‌رفت).
    $oldPermissions = array_map('intval', (array)($old['permissions'] ?? []));
    // 🛡️ FIX-S9-16 + S9-08: مجموعهٔ مجوزهای actor یک‌بار برای کل صفحه خوانده می‌شود
    // (۱ کوئری به‌جای ~۱۰۰) — قاعدهٔ زیرمجموعهٔ تفویض (گیتِ server-side از FIX-M9-10)
    // در UI آینه می‌شود: غیرسوپرِها فقط می‌توانند مجوزی را بدهند که خودشان دارند.
    $actorIdS9 = (int)(user_id() ?? 0);
    $actorIsSuper = $actorIdS9 > 0 && app(\App\Services\Shared\PolicyService::class)->isSuperAdminById($actorIdS9);
    $actorPermSlugs = $actorIsSuper ? [] : (array)app(\App\Models\Permission::class)->getUserPermissions($actorIdS9);
    ?>
    
    <!-- اطلاعات پایه -->
    <div class="card mt-3">
        <div class="card-header">
            <h6 class="card-title mb-0">
                <i class="material-icons text-primary">info</i>
                اطلاعات نقش
            </h6>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label">نام نقش <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" 
                           value="<?= e($old['name'] ?? '') ?>" 
                           placeholder="مثال: مدیر مالی" required
                           maxlength="50">
                    <!-- FIX-S9-16: maxlength متناظر قاعدهٔ سرور (max:50) -->
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">شناسه (slug) <span class="text-danger">*</span></label>
                    <input type="text" name="slug" class="form-control aggr-cleaned" dir="ltr"
                           value="<?= e($old['slug'] ?? '') ?>" 
                           placeholder="مثال: finance_manager" required
                           maxlength="50"
                           pattern="[a-zA-Z0-9_-]+">
                    <small class="text-muted">فقط حروف انگلیسی، اعداد، خط تیره و زیرخط</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">توضیحات</label>
                    <input type="text" name="description" class="form-control" 
                           value="<?= e($old['description'] ?? '') ?>" 
                           maxlength="255"
                           placeholder="توضیح مختصر درباره این نقش">
                </div>
            </div>
        </div>
    </div>
    
    <!-- دسترسی‌ها -->
    <div class="card mt-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="card-title mb-0">
                <i class="material-icons text-primary">vpn_key</i>
                دسترسی‌ها
            </h6>
            <div>
                <button type="button" class="btn btn-sm btn-outline-success" id="btn-select-all">
                    انتخاب همه
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-deselect-all">
                    حذف همه
                </button>
            </div>
        </div>
        <div class="card-body">
            <?php foreach ($groupedPermissions as $group => $perms): ?>
            <div class="permission-group mb-4">
                <div class="d-flex align-items-center mb-2">
                    <input type="checkbox" class="form-check-input me-2 group-toggle" 
                           data-group="<?= e($group) ?>" id="group-<?= e($group) ?>">
                    <label class="form-check-label fw-bold" for="group-<?= e($group) ?>">
                        <?= e($groupLabels[$group] ?? $group) ?>
                    </label>
                </div>
                <div class="row pe-4">
                    <?php foreach ($perms as $perm): ?>
                    <?php
                    // FIX-S9-16: همگام‌سازی UI با گیتِ تفویض سرور (مجموعهٔ یک‌بارخوانده)
                    $permHeld = $actorIsSuper || in_array((string)$perm->slug, $actorPermSlugs, true);
                    $permChecked = in_array((int)$perm->id, $oldPermissions, true);
                    ?>
                    <div class="col-lg-3 col-md-4 col-sm-6 mb-2">
                        <div class="form-check">
                            <input type="checkbox" name="permissions[]" 
                                   value="<?= e($perm->id) ?>" 
                                   class="form-check-input perm-checkbox perm-group-<?= e($group) ?>"
                                   id="perm-<?= e($perm->id) ?>"
                                   <?= $permChecked ? 'checked' : '' ?>
                                   <?= (!$permHeld && !$permChecked) ? 'disabled title="مجوزهایی که خودتان ندارید قابل تفویض نیستند (FIX-S9-16)"' : '' ?>>
                            <label class="form-check-label aggr-cleaned <?= (!$permHeld && !$permChecked) ? 'text-muted' : '' ?>" for="perm-<?= e($perm->id) ?>">
                                <?= e($perm->name) ?>
                                <?php if (!$permHeld): ?><span class="badge bg-secondary ms-1">سطح بالاتر از شما</span><?php endif; ?>
                                <?php if ($perm->description): ?>
                                <i class="material-icons text-muted" title="<?= e($perm->description) ?>">help_outline</i>
                                <?php endif; ?>
                            </label>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($group !== \array_key_last($groupedPermissions)): ?>
            <hr >
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
    
    <!-- دکمه‌ها -->
    <div class="d-flex justify-content-end gap-2 mt-3 mb-4">
        <a href="<?= url('/admin/roles') ?>" class="btn btn-outline-secondary">انصراف</a>
        <button type="submit" class="btn btn-primary">
            <i class="material-icons">save</i>
            ذخیره نقش
        </button>
    </div>
</form>



<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/rolescreate.js') . '"></script>';
include view_path('layouts.admin');
?>
