<?php
/** @var \stdClass $user */
/** @var float $fraud_raw */
/** @var float $fraud_effective */
/** @var float $task_raw */
/** @var float $task_effective */
/** @var list<\stdClass> $fraud_adjustments */
/** @var list<\stdClass> $task_adjustments */
/** @var list<\stdClass> $events */
$title = 'مدیریت';
ob_start();
$userDisplay = (string)($user->username ?? ('#' . ($user->id ?? '1')));
?>
<?php /* FIX-S20-V28: سند HTML کامل تو‌در‌تو (doctype/html/head/body) از layout دوبار رندر می‌شد — اکنون فقط محتوای داخلی در layout استاندارد ادمین قرار می‌گیرد */ ?>
    <h2>مدیریت امتیاز کاربر: <?php echo e($userDisplay); ?></h2>

    <div class="box">
        <strong>Fraud Raw:</strong> <?php echo (float)$fraud_raw; ?> |
        <strong>Fraud Effective:</strong> <?php echo (float)$fraud_effective; ?> |
        <strong>Task Raw:</strong> <?php echo (float)$task_raw; ?> |
        <strong>Task Effective:</strong> <?php echo (float)$task_effective; ?>
    </div>

    <div class="box">
        <h3>ثبت اصلاح امتیاز</h3>
        <form method="post" action="<?= url('/admin/users/' . (int)$user->id . '/scores/adjust') ?>">
            <?= csrf_field() ?>
            <label>دامنه</label>
            <select name="domain">
                <option value="fraud">fraud</option>
                <option value="task">task</option>
            </select>

            <label>عملیات</label>
            <select name="operation">
                <option value="add">add</option>
                <option value="subtract">subtract</option>
                <option value="set">set</option>
            </select>

            <label>مقدار</label>
            <input type="number" step="0.01" name="value" required>

            <label>انقضا (اختیاری - YYYY-MM-DD HH:MM:SS)</label>
            <input type="text" name="expires_at">

            <label>دلیل (الزامی)</label>
            <textarea name="reason" required></textarea>

            <button type="submit">ثبت اصلاح</button>
        </form>
    </div>

    <h3>Adjustments فعال - Fraud</h3>
    <table>
        <thead>
            <tr>
                <th>ID</th><th>عملیات</th><th>مقدار</th><th>دلیل</th><th>انقضا</th><th>اقدام</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($fraud_adjustments)): ?>
            <tr><td colspan="6"><?php $icon = 'shield'; $title = 'اصلاح امتیازی ثبت نشده'; $text = 'هیچ اصلاح امتیاز فعالی برای دامنهٔ fraud این کاربر وجود ندارد.'; include view_path('partials.empty-state'); ?></td></tr>
        <?php else: ?>
        <?php foreach ($fraud_adjustments as $a): ?>
            <tr>
                <td><?php echo (int)($a->id ?? 0); ?></td>
                <td><?php echo e((string)($a->operation ?? '')); ?></td>
                <td><?php echo e((string)($a->value ?? '')); ?></td>
                <td><?php echo e((string)($a->reason ?? '')); ?></td>
                <td><?php echo e((string)($a->expires_at ?? '')); ?></td>
                <td>
                    <form method="post" action="<?= url('/admin/scores/adjustments/' . (int)($a->id ?? 0) . '/revoke') ?>">
            <?= csrf_field() ?>
                        <input type="hidden" name="reason" value="manual_revoke">
                        <button type="submit">غیرفعال‌سازی</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <h3>Adjustments فعال - Task</h3>
    <table>
        <thead>
            <tr>
                <th>ID</th><th>عملیات</th><th>مقدار</th><th>دلیل</th><th>انقضا</th><th>اقدام</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($task_adjustments)): ?>
            <tr><td colspan="6"><?php $icon = 'task_alt'; $title = 'اصلاح امتیازی ثبت نشده'; $text = 'هیچ اصلاح امتیاز فعالی برای دامنهٔ task این کاربر وجود ندارد.'; include view_path('partials.empty-state'); ?></td></tr>
        <?php else: ?>
        <?php foreach ($task_adjustments as $a): ?>
            <tr>
                <td><?php echo (int)($a->id ?? 0); ?></td>
                <td><?php echo e((string)($a->operation ?? '')); ?></td>
                <td><?php echo e((string)($a->value ?? '')); ?></td>
                <td><?php echo e((string)($a->reason ?? '')); ?></td>
                <td><?php echo e((string)($a->expires_at ?? '')); ?></td>
                <td>
                    <form method="post" action="<?= url('/admin/scores/adjustments/' . (int)($a->id ?? 0) . '/revoke') ?>">
            <?= csrf_field() ?>
                        <input type="hidden" name="reason" value="manual_revoke">
                        <button type="submit">غیرفعال‌سازی</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <h3>رویدادهای اخیر امتیاز</h3>
    <table>
        <thead>
            <tr>
                <th>ID</th><th>Domain</th><th>Source</th><th>Delta</th><th>Meta</th><th>زمان</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($events)): ?>
            <tr><td colspan="6"><?php $__bkTitle = $title ?? null; $icon = 'inbox'; $title = 'رویدادی ثبت نشده است'; $text = 'هنوز رویداد امتیازی برای این کاربر ثبت نشده است.'; include view_path('partials.empty-state'); $title = $__bkTitle; ?></td></tr>
        <?php else: ?>
        <?php foreach ($events as $e): ?>
            <tr>
                <td><?php echo (int)($e->id ?? 0); ?></td>
                <td><?php echo e((string)($e->domain ?? '')); ?></td>
                <td><?php echo e((string)($e->source ?? '')); ?></td>
                <td><?php echo e((string)($e->delta ?? '')); ?></td>
                <td><pre ><?php echo e((string)($e->meta_json ?? '')); ?></pre></td>
                <td><?php echo e((string)($e->created_at ?? '')); ?></td>
            </tr>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
