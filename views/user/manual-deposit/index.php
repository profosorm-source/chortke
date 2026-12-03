<?php
$title = $title ?? 'درخواست‌های واریز دستی';
$deposits = $deposits ?? [];

// FIX-X184 (راند ۴۷): کارت وضعیت وعدهٔ SLA — محاسبهٔ زنده از مُهرِ لحظهٔ ثبت
// (الگوی X165/X166؛ وعدهٔ درخواست‌های قدیمی که مُهر ندارند هرگز ادعا نمی‌شود)
$mdSlaPending = null;
foreach ($deposits as $mdRow) {
    if (in_array(($mdRow->status ?? ''), ['pending', 'under_review'], true) && (int)($mdRow->sla_promised_minutes ?? 0) > 0 && !empty($mdRow->sla_promised_at)) {
        $mdSlaPending = $mdRow;
        break;
    }
}
ob_start();
?>

<div class="main-content">
    <div class="content-header">
        <h1>درخواست‌های واریز دستی</h1>
        <a href="<?= url('/manual-deposit/create') ?>" class="btn btn-primary">
            <i class="material-icons">add_circle</i>
            واریز جدید
        </a>
    </div>

    <?php // FIX-X184 (راند ۴۷): کارت زندهٔ وعدهٔ SLA واریز دستی — صادقانه، فقط وقتی وعده مُهر شده باشد ?>
    <?php if ($mdSlaPending !== null):
        $mdSlaMinutes = (int)$mdSlaPending->sla_promised_minutes;
        $mdDeadlineTs = (int)strtotime($mdSlaPending->sla_promised_at) + $mdSlaMinutes * 60;
        $mdRemainMin  = (int)ceil(($mdDeadlineTs - time()) / 60);
        $mdBreached   = ($mdRemainMin < 0);
    ?>
    <div class="alert <?= $mdBreached ? 'alert-warning' : 'alert-info' ?>" style="display:flex;align-items:flex-start;gap:10px;margin-bottom:16px;">
        <i class="material-icons"><?= $mdBreached ? 'timer_off' : 'timer' ?></i>
        <div>
            <?php if ($mdBreached): ?>
                <strong>وعدهٔ <?= fa_number((string)$mdSlaMinutes) ?> دقیقه‌ایِ تأیید واریز سپری شده است.</strong>
                <div style="font-size:0.9em;margin-top:4px;">درخواست شما در اولویت پیگیری تیم مالی است و در اولین فرصت تعیین تکلیف می‌شود.</div>
            <?php else: ?>
                <strong>واریز شما در صف تأیید است</strong> — ⏳ <strong><?= fa_number((string)max(0, $mdRemainMin)) ?> دقیقه</strong> تا پایان وعدهٔ <?= fa_number((string)$mdSlaMinutes) ?> دقیقه‌ای تأیید.
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (empty($deposits)): ?>
    <div class="empty-state-card">
        <i class="material-icons">account_balance</i>
        <h3>درخواست واریزی ندارید</h3>
        <p>برای افزایش موجودی از طریق کارت بانکی اقدام کنید.</p>
        <a href="<?= url('/manual-deposit/create') ?>" class="btn btn-primary">واریز دستی</a>
    </div>
    <?php else: ?>
    <div class="table-card">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>مبلغ (تومان)</th>
                        <th>شماره کارت مبدأ</th>
                        <th>تاریخ واریز</th>
                        <th>شماره پیگیری</th>
                        <th>تاریخ ثبت</th>
                        <th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($deposits as $d): ?>
                    <tr>
                        <td><?= (int)$d->id ?></td>
                        <td><strong><?= fa_number(number_format((float)$d->amount)) ?></strong></td>
                        <td class="ltr-text"><?= e($d->card_number_masked ?? $d->card_number ?? '—') ?></td>
                        <td><?php /* FIX-S33-R17: تاریخ واریز بانکی اعلامی کاربر (deposited_at) جدا از تاریخ ثبت — ردیف‌های قدیمی NULL‌اند → created_at */ ?><?= !empty($d->deposited_at) ? to_jalali($d->deposited_at) : (!empty($d->created_at) ? to_jalali($d->created_at) : '—') ?></td>
                        <td class="ltr-text"><?= e($d->tracking_code ?? $d->reference_number ?? '—') ?></td>
                        <td><?= to_jalali($d->created_at) ?></td>
                        <td>
                            <?php
                            $statusMap = [
                                'pending'      => ['label' => 'در انتظار بررسی', 'class' => 'badge-warning'],
                                'under_review' => ['label' => 'در حال بررسی',    'class' => 'badge-info'],
                                'approved'     => ['label' => 'تأیید شده',       'class' => 'badge-success'],
                                'rejected'     => ['label' => 'رد شده',          'class' => 'badge-danger'],
                            ];
                            $st = $statusMap[$d->status ?? ''] ?? ['label' => (string)($d->status ?? '—'), 'class' => 'badge-secondary']; /* FIX-R36-W3 (F-A4-03): fallback بدون e() — escape تکی در خروجی (رفع double-escape) */
                            ?>
                            <span class="badge <?= e($st['class']) ?>"><?= e($st['label']) ?></span>
                            <?php // FIX-X184 (راند ۴۷): وعدهٔ SLA هر ردیف — الگوی KYC/X166 ?>
                            <?php $mdPm = (int)($d->sla_promised_minutes ?? 0); ?>
                            <?php if ($mdPm > 0 && !empty($d->sla_promised_at)):
                                if (in_array(($d->status ?? ''), ['pending', 'under_review'], true)):
                                    $mdRowRemain = (int)ceil((strtotime($d->sla_promised_at) + $mdPm * 60 - time()) / 60); ?>
                                <br><small class="<?= $mdRowRemain < 0 ? 'text-danger' : 'text-muted' ?>" title="وعدهٔ تأیید مُهرشده در لحظهٔ ثبت (FIX-X184)">⏳ <?= $mdRowRemain < 0 ? 'از وعدهٔ ' . fa_number((string)$mdPm) . ' دقیقه‌ای گذشته' : fa_number((string)max(0, $mdRowRemain)) . ' دقیقه تا پایان وعده' ?></small>
                                <?php elseif (in_array($d->status ?? '', ['approved', 'rejected'], true)):
                                    $mdResolvedAt = !empty($d->reviewed_at) ? $d->reviewed_at : ($d->approved_at ?? null);
                                    if (!empty($mdResolvedAt)):
                                        $mdRespMin = (int)ceil((strtotime($mdResolvedAt) - strtotime($d->sla_promised_at)) / 60);
                                        $mdInTime  = ($mdRespMin <= $mdPm); ?>
                                <br><small class="<?= $mdInTime ? 'text-success' : 'text-danger' ?>" title="زمان واقعی پاسخ در برابر وعدهٔ مُهرشده (FIX-X184)">پاسخ در <?= fa_number((string)max(0, $mdRespMin)) ?> دقیقه <?= $mdInTime ? '✓ در وعده' : '✗ خارج از وعده' ?></small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (!empty($d->rejection_reason) && $d->status === 'rejected'): ?>
                                <small class="d-block text-danger mt-1"><?= e($d->rejection_reason) ?></small>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php /* FIX-S33-R19: صفحه‌بندی تاریخچه */ ?>
        <?php if (($page ?? 1) > 1 || !empty($hasMore)): ?>
        <div class="d-flex justify-content-between p-3">
            <?php if (($page ?? 1) > 1): ?><a class="btn btn-outline-secondary btn-sm" href="<?= url('/manual-deposits?page=' . ((int)$page - 1)) ?>">صفحهٔ قبل</a><?php else: ?><span></span><?php endif; ?>
            <?php if (!empty($hasMore)): ?><a class="btn btn-outline-secondary btn-sm" href="<?= url('/manual-deposits?page=' . ((int)($page ?? 1) + 1)) ?>">صفحهٔ بعد</a><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php
$content = ob_get_clean();
$styles = '';
$scripts = '';
include view_path('layouts.user');
?>