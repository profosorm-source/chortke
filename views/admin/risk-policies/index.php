<?php
$title = 'مدیریت';
/* FIX-M-VIEW-FLASH: flash() اینجا همیشه null می‌داد چون view() پیام‌ها را از قبل مصرف/extract کرده ($flashSuccess/$flashError) */
$flashSuccess = $flashSuccess ?? null;
$flashError   = $flashError   ?? null;
ob_start();
?>
<?php /* FIX-S20-V28: حذف سند HTML تو‌در‌تو + اصلاح فرم بین tr/td — قرارداد استاندارد: فرم پنهان با id و ارجاع form="..." از سلول‌ها */ ?>
    <h2>تنظیمات سیاست‌های ریسک</h2>

    <?php if (!empty($flashSuccess)): ?>
        <div class="msg"><?php echo e($flashSuccess); ?></div>
    <?php endif; ?>
    <?php if (!empty($flashError)): ?>
        <div class="msg"><?php echo e($flashError); ?></div>
    <?php endif; ?>

    <?php $policies = $policies ?? []; /* FIX-R24: گارد + جدول استاندارد panel */ ?>
    <div class="card">
        <div class="card-body">
        <?php if (empty($policies)): ?>
            <?php $icon = 'policy'; $title = 'سیاستی تعریف نشده است'; $text = 'هنوز هیچ سیاست ریسکی در سامانه ثبت نشده است.'; include view_path('partials.empty-state'); ?>
        <?php else: ?>
        <div class="table-responsive">
        <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>دامنه</th>
                <th>کلید</th>
                <th>مقدار</th>
                <th>نوع</th>
                <th>توضیح</th>
                <th>ذخیره</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($policies as $rowIdx => $p): ?>
            <form id="risk-policy-form-<?= (int)$rowIdx ?>" method="post" action="<?= url('/admin/risk-policies/update') ?>" hidden><?= csrf_field() ?></form>
            <tr>
                <td>
                    <input type="text" name="domain" form="risk-policy-form-<?= (int)$rowIdx ?>" value="<?php echo e($p['domain']); ?>" readonly>
                </td>
                <td>
                    <input type="text" name="key_name" form="risk-policy-form-<?= (int)$rowIdx ?>" value="<?php echo e($p['key_name']); ?>" readonly>
                </td>
                <td>
                    <input type="text" name="value" form="risk-policy-form-<?= (int)$rowIdx ?>" value="<?php echo e((string)$p['value']); ?>">
                </td>
                <td>
                    <select name="value_type" form="risk-policy-form-<?= (int)$rowIdx ?>">
                        <?php foreach (['int','float','bool','string','json'] as $t): ?>
                            <option value="<?php echo e($t); ?>" <?php echo ($p['value_type'] === $t ? 'selected' : ''); ?>>
                                <?php echo e($t); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td>
                    <input type="text" name="description" form="risk-policy-form-<?= (int)$rowIdx ?>" value="<?php echo e((string)$p['description']); ?>">
                </td>
                <td>
                    <button type="submit" form="risk-policy-form-<?= (int)$rowIdx ?>">ذخیره</button>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
        </div>
        <?php endif; ?>
        </div>
    </div>
<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
