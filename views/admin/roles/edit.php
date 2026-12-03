<?php
$title = 'ویرایش نقش: ' . $role->name; // FIX-S9-16: خام — layout خودش e() می‌کند (قبلاً دو-escape می‌شد)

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
                <i class="material-icons text-primary">edit</i>
                ویرایش نقش: <?= e($role->name) ?>
            </h4>
            <p class="text-muted mb-0">
                شناسه: <code><?= e($role->slug) ?></code>
                <?php if ($role->is_system): ?>
                    <span class="badge">سیستمی</span>
                <?php endif; ?>
            </p>
        </div>
        <a href="<?= url('/admin/roles') ?>" class="btn btn-outline-secondary btn-sm">
            <i class="material-icons">arrow_forward</i>
            بازگشت
        </a>
    </div>
</div>

<!-- پیام‌ها -->
<?php if (!empty($flashError)): ?>
<div class="alert alert-danger alert-dismissible fade show mt-3" role="alert">
    <i class="material-icons">error</i>
    <?= e($flashError) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<form action="<?= url('/admin/roles/' . $role->id . '/update') ?>" method="POST">
    <?= csrf_field() ?>
    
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
                           value="<?= e($old['name'] ?? $role->name) ?>" required>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">شناسه (slug)</label>
                    <input type="text" class="form-control aggr-cleaned" value="<?= e($role->slug) ?>"
                           disabled dir="ltr">
                    <small class="text-muted">شناسه نقش قابل تغییر نیست</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label">توضیحات</label>
                    <input type="text" name="description" class="form-control" 
                           value="<?= e($old['description'] ?? $role->description ?? '') ?>">
                </div>
            </div>
            
            <?php if (!$role->is_system): ?>
            <div class="row">
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input type="checkbox" name="is_active" value="1" class="form-check-input"
                               id="is_active" <?= ($old['is_active'] ?? $role->is_active) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_active">نقش فعال</label>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- دسترسی‌ها -->
    <?php $isSystemRole = !empty($role->is_system);
    // 🛡️ FIX-S9-16 + S9-04 (گزارش بخش ۹): آینه‌سازی قاعدهٔ تفویض در UI —
    // مجوزهای فراتر از دسترسِ actor که نقش «از قبل دارد» frozen (checked+disabled)
    // می‌مانند و مجوزهای فراتر از دسترسِ جدید غیرفعال‌اند. کنترلر هم همین قرارداد
    // را server-side اعمال می‌کند (حفظِ موجود، ممنوعیتِ افزودنِ فراتر از دسترس).
    $actorIdS9 = (int)(user_id() ?? 0);
    $actorIsSuper = $actorIdS9 > 0 && app(\App\Services\Shared\PolicyService::class)->isSuperAdminById($actorIdS9);
    $actorPermSlugs = $actorIsSuper ? [] : (array)app(\App\Models\Permission::class)->getUserPermissions($actorIdS9);
    ?>
    <div class="card mt-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="card-title mb-0">
                <i class="material-icons text-primary">vpn_key</i>
                دسترسی‌ها
            </h6>
            <?php if (!$isSystemRole): ?>
            <div>
                <button type="button" class="btn btn-sm btn-outline-success" id="btn-select-all">
                    انتخاب همه
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-deselect-all">
                    حذف همه
                </button>
            </div>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php if ($isSystemRole): ?>
            <!-- 🛡️ FIX-M9-09 (گزارش ماژول ۹): کنترل‌های مجوزِ نقشِ سیستمی فقط‌خواندنی‌اند؛
                 قبلاً تعاملی رندر می‌شدند ولی سرور عمداً sync را رد می‌کند و UI وانمود می‌کرد
                 تنظیم قابلِ ذخیره است. -->
            <div class="alert alert-info d-flex align-items-center gap-2" role="note">
                <i class="material-icons">info</i>
                <span>این نقش سیستمی است؛ مجوزهای آن تنها از طریق migration تعریف می‌شود و از این فرم قابل تغییر نیست (نمایش فقط‌خواندنی).</span>
            </div>
            <?php endif; ?>
            <?php foreach ($groupedPermissions as $group => $perms): ?>
            <?php
                $groupPermIds = \array_map(function($p) { return $p->id; }, $perms);
                $allChecked = empty(\array_diff($groupPermIds, $rolePermissionIds));
                $someChecked = !empty(\array_intersect($groupPermIds, $rolePermissionIds));
            ?>
            <div class="permission-group mb-4">
                <div class="d-flex align-items-center mb-2">
                    <input type="checkbox" class="form-check-input me-2 group-toggle" 
                           data-group="<?= e($group) ?>" id="group-<?= e($group) ?>"
                           <?= $allChecked ? 'checked' : '' ?> <?= $isSystemRole ? 'disabled' : '' ?>>
                    <label class="form-check-label fw-bold" for="group-<?= e($group) ?>">
                        <?= e($groupLabels[$group] ?? $group) ?>
                    </label>
                    <span class="text-muted ms-2">
                        (<?= \count(\array_intersect($groupPermIds, $rolePermissionIds)) ?>/<?= \count($perms) ?>)
                    </span>
                </div>
                <div class="row pe-4">
                    <?php foreach ($perms as $perm): ?>
                    <?php
                    // FIX-S9-16: وضعیتِ هر checkbox با قاعدهٔ تفویض
                    $permOnRole = \in_array($perm->id, $rolePermissionIds);
                    $permHeld = $actorIsSuper || in_array((string)$perm->slug, $actorPermSlugs, true);
                    $permFrozen = !$isSystemRole && !$permHeld && $permOnRole; // موجود و خارج از دسترس — حفظ می‌شود
                    $permLocked = $isSystemRole || $permFrozen || (!$permHeld && !$permOnRole);
                    ?>
                    <div class="col-lg-3 col-md-4 col-sm-6 mb-2">
                        <div class="form-check">
                            <input type="checkbox" name="permissions[]" 
                                   value="<?= e($perm->id) ?>"
                                   class="form-check-input perm-checkbox perm-group-<?= e($group) ?>"
                                   id="perm-<?= e($perm->id) ?>"
                                   <?= ($permOnRole || $permFrozen) ? 'checked' : '' ?>
                                   <?= $permLocked ? 'disabled' : '' ?>>
                            <label class="form-check-label aggr-cleaned <?= $permLocked && !$isSystemRole ? 'text-muted' : '' ?>" for="perm-<?= e($perm->id) ?>">
                                <?= e($perm->name) ?>
                                <?php if ($permFrozen): ?><span class="badge bg-secondary ms-1">فقط‌خواندنی (فراتر از دسترس شما)</span><?php endif; ?>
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
            ذخیره تغییرات
        </button>
    </div>
</form>



<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/rolesedit.js') . '"></script>';
include view_path('layouts.admin');
?>
