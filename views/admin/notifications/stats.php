<?php
$pageTitle = 'آمار اعلان‌ها';
ob_start();
?>

<!-- فیلتر بازه زمانی -->
<div class="d-flex align-items-center justify-content-between mb-4">
    <h5 class="mb-0"><span class="material-icons" aria-hidden="true">bar_chart</span> آمار و آنالیتیکس اعلان‌ها</h5>
    <div class="d-flex gap-2">
        <?php foreach ([7, 14, 30, 90] as $d): ?>
            <a href="?days=<?= (int)$d /* FIX-R36-W3 (F-A5-05) */ ?>"
               class="btn btn-sm <?= $days == $d ? 'btn-primary' : 'btn-outline-secondary' ?>">
                <?= $d ?> روز
            </a>
        <?php endforeach; ?>
        <a href="<?= url('/admin/notifications/send') ?>" class="btn btn-sm btn-success ms-2">
            <span class="material-icons" aria-hidden="true">send</span> ارسال جدید
        </a>
    </div>
</div>

<?php $ov = $dashboard['overview'] ?? []; ?>

<!-- KPI Cards -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card text-center p-3 h-100">
            <div class="text-muted small">کل ارسال‌شده</div>
            <div class="fs-3 fw-bold text-primary"><?= fa_number(number_format((int)($ov['total_sent'] ?? 0))) ?></div>
            <div class="text-muted small"><?= (int)$days /* FIX-R36-W3 (F-A5-05) */ ?> روز اخیر</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center p-3 h-100">
            <div class="text-muted small">نرخ خوانده‌شدن</div>
            <div class="fs-3 fw-bold text-success"><?= fa_number(number_format((float)($ov['read_rate'] ?? 0), 1)) ?>%</div>
            <div class="text-muted small"><?= fa_number(number_format((int)($ov['total_read'] ?? 0))) ?> خوانده</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center p-3 h-100">
            <div class="text-muted small">نرخ کلیک (CTR)</div>
            <div class="fs-3 fw-bold text-warning"><?= fa_number(number_format((float)($ov['ctr'] ?? 0), 1)) ?>%</div>
            <div class="text-muted small"><?= fa_number(number_format((int)($ov['total_clicked'] ?? 0))) ?> کلیک</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card text-center p-3 h-100">
            <div class="text-muted small">انباشت نخوانده</div>
            <div class="fs-3 fw-bold text-danger"><?= fa_number(number_format((int)($ov['unread_backlog'] ?? 0))) ?></div>
            <div class="text-muted small">در کل سیستم</div>
        </div>
    </div>
</div>

<!-- Funnel -->
<?php $funnel = $dashboard['funnel'] ?? []; ?>
<div class="card mb-4">
    <div class="card-header"><h6 class="mb-0">قیف تعامل</h6></div>
    <div class="card-body">
        <div class="row text-center g-0">
            <?php
            $steps = [
                ['label' => 'ارسال‌شده',    'val' => $funnel['sent']        ?? 0, 'icon' => 'send',          'color' => 'primary'],
                ['label' => 'خوانده‌شده',   'val' => $funnel['opened']      ?? 0, 'icon' => 'drafts',        'color' => 'success'],
                ['label' => 'کلیک‌شده',     'val' => $funnel['clicked']     ?? 0, 'icon' => 'ads_click',     'color' => 'warning'],
            ];
            ?>
            <?php foreach ($steps as $i => $step): ?>
            <div class="col">
                <div class="py-3">
                    <div class="text-<?= $step['color'] ?> mb-2">
                        <span class="material-icons" aria-hidden="true"><?= e($step['icon']) ?></span>
                    </div>
                    <div class="fs-4 fw-bold"><?= fa_number(number_format((int)$step['val'])) ?></div>
                    <div class="text-muted small"><?= $step['label'] ?></div>
                </div>
            </div>
            <?php if ($i < count($steps) - 1): ?>
            <div class="col-auto d-flex align-items-center">
                <span class="material-icons text-muted" aria-hidden="true">arrow_back</span>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="d-flex justify-content-around mt-2 pt-2 border-top text-center">
            <div class="small text-muted">
                نرخ باز کردن: <strong class="text-success"><?= fa_number(number_format((float)($funnel['open_rate'] ?? 0), 1)) ?>%</strong>
            </div>
            <div class="small text-muted">
                CTR کلی: <strong class="text-warning"><?= fa_number(number_format((float)($funnel['overall_ctr'] ?? 0), 1)) ?>%</strong>
            </div>
            <div class="small text-muted">
                کلیک پس از باز کردن: <strong class="text-primary"><?= fa_number(number_format((float)($funnel['click_after_read_rate'] ?? 0), 1)) ?>%</strong>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">

    <!-- آمار per-type -->
    <div class="col-md-7">
        <div class="card h-100">
            <div class="card-header"><h6 class="mb-0">آمار بر اساس نوع</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>نوع</th>
                                <th class="text-center">ارسال</th>
                                <th class="text-center">خوانده</th>
                                <th class="text-center">CTR</th>
                                <th class="text-center">میانگین زمان باز</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($dashboard['by_type'] ?? [] as $row): ?>
                            <tr>
                                <td>
                                    <span class="badge bg-secondary"><?= e($row->type) ?></span>
                                </td>
                                <td class="text-center"><?= fa_number(number_format((int)$row->total_sent)) ?></td>
                                <td class="text-center">
                                    <span class="text-success"><?= fa_number(number_format((float)$row->read_rate, 1)) ?>%</span>
                                </td>
                                <td class="text-center">
                                    <span class="text-warning"><?= fa_number(number_format((float)$row->ctr, 1)) ?>%</span>
                                </td>
                                <td class="text-center text-muted small">
                                    <?php
                                    $sec = (int)($row->avg_time_to_read_sec ?? 0);
                                    echo $sec > 0 ? gmdate('H:i:s', $sec) : '—';
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- آمار per-channel -->
    <div class="col-md-5">
        <div class="card h-100">
            <div class="card-header"><h6 class="mb-0">آمار کانال‌ها</h6></div>
            <div class="card-body">
                <?php
                $channelIcons = [
                    'in_app' => ['icon' => 'notifications', 'color' => 'primary',  'label' => 'داخل سایت'],
                    'push'   => ['icon' => 'smartphone',    'color' => 'success',  'label' => 'Push'],
                    'email'  => ['icon' => 'email',         'color' => 'warning',  'label' => 'ایمیل'],
                    'sms'    => ['icon' => 'sms',           'color' => 'info',     'label' => 'پیامک'],
                ];
                ?>
                <?php foreach ($dashboard['channels'] ?? [] as $ch): ?>
                <?php $ci = $channelIcons[$ch->channel] ?? ['icon' => 'help', 'color' => 'secondary', 'label' => $ch->channel]; ?>
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="text-<?= $ci['color'] ?>">
                        <span class="material-icons" aria-hidden="true"><?= e($ci['icon']) ?></span>
                    </div>
                    <div class="flex-grow-1">
                        <div class="d-flex justify-content-between small">
                            <span><?= $ci['label'] ?></span>
                            <span class="text-muted"><?= fa_number(number_format((int)$ch->total_sent)) ?></span>
                        </div>
                        <div class="progress">
                            <?php
                            $total = array_sum(array_column((array)($dashboard['channels'] ?? []), 'total_sent'));
                            $pct   = $total > 0 ? round(($ch->total_sent / $total) * 100) : 0;
                            ?>
                            <!-- FIX-M-VIEW-PBAR: نوار بدون width همیشه خالی رندر می‌شد — الگوی فیکس راند ۲ (analytics) -->
                            <div class="progress-bar bg-<?= $ci['color'] ?>" role="progressbar" style="width: <?= e(max(0, min(100, (float)$pct))) ?>%;" aria-valuenow="<?= e(round((float)$pct, 1)) ?>" aria-valuemin="0" aria-valuemax="100"></div>
                        </div>
                    </div>
                    <div class="text-muted small">
                        <?= (int)$pct /* FIX-R36-W3 (F-A5-05) */ ?>%
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

</div>

<div class="row g-4 mb-4">

    <!-- روند روزانه -->
    <div class="col-md-8">
        <div class="card h-100">
            <div class="card-header"><h6 class="mb-0">روند روزانه</h6></div>
            <div class="card-body">
                <canvas id="dailyChart" height="200"></canvas>
            </div>
        </div>
    </div>

    <!-- Notification Fatigue -->
    <div class="col-md-4">
        <?php $fatigue = $dashboard['fatigue'] ?? []; $fatSummary = $fatigue['summary'] ?? []; ?>
        <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h6 class="mb-0">Notification Fatigue</h6>
                <?php if (!empty($fatSummary['affected_users'])): ?>
                <span class="badge bg-danger"><?= (int)$fatSummary['affected_users'] ?> کاربر</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="small text-muted mb-1">میانگین نوتیف نخوانده per user</div>
                    <div class="fs-5 fw-bold"><?= fa_number(number_format((float)($fatSummary['avg_unread_per_user'] ?? 0), 1)) ?></div>
                </div>
                <div class="mb-3">
                    <div class="small text-muted mb-1">بیشترین انباشت</div>
                    <div class="fs-5 fw-bold text-danger"><?= fa_number(number_format((int)($fatSummary['max_unread'] ?? 0))) ?></div>
                </div>
                <?php if (!empty($fatigue['users'])): ?>
                <div class="small text-muted mb-2">کاربران با بیشترین انباشت:</div>
                <?php foreach (array_slice($fatigue['users'], 0, 5) as $fu): ?>
                <div class="d-flex justify-content-between small py-1 border-bottom">
                    <span class="text-muted">User #<?= (int)$fu->user_id ?></span>
                    <span class="badge bg-danger"><?= (int)$fu->unread_count ?></span>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<!-- Segment analysis -->
<div class="card mb-4">
    <div class="card-header"><h6 class="mb-0">آمار بر اساس Segment کاربر</h6></div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0">
                <thead class="table-light">
                    <tr>
                        <th>KYC</th>
                        <th>سطح</th>
                        <th>وضعیت</th>
                        <th class="text-center">ارسال</th>
                        <th class="text-center">نرخ خوانده</th>
                        <th class="text-center">CTR</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($dashboard['segment'] ?? [] as $row): ?>
                <tr>
                    <?php /* 🔒 FIX-KYC-ENUM (باقی‌ماندهٔ مقایسهٔ مردهٔ R7): 'approved' هیچ‌وقت
                           در users.kyc_status وجود ندارد (واقعی: verified/unverified/pending/…)
                           ⇒ badge «تأیید» هرگز رندر نمی‌شد؛ برچسب هم خام انگلیسی چاپ می‌شد.
                           اکنون برچسب/رنگ از منبع واحد هلپر نمایشی KYC. */ ?>
                    <td><span class="badge bg-<?= in_array($row->kyc_status ?? '', ['verified'], true) ? 'success' : (in_array($row->kyc_status ?? '', ['pending', 'under_review'], true) ? 'warning' : 'secondary') ?>"><?= user_kyc_status_label($row->kyc_status ?? null) ?></span></td>
                    <td><?= e($row->level ?? '—') ?></td>
                    <td><?= e($row->user_status ?? '—') ?></td>
                    <td class="text-center"><?= fa_number(number_format((int)$row->total_sent)) ?></td>
                    <td class="text-center text-success"><?= fa_number(number_format((float)$row->read_rate, 1)) ?>%</td>
                    <td class="text-center text-warning"><?= fa_number(number_format((float)$row->ctr, 1)) ?>%</td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Top/Least engaged -->
<div class="row g-4">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header"><h6 class="mb-0">📈 بیشترین تعامل</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr><th>کاربر</th><th>دریافت</th><th>خوانده</th><th>Read Rate</th></tr></thead>
                        <tbody>
                        <?php foreach ($dashboard['top_engaged'] ?? [] as $u): ?>
                        <tr>
                            <td class="small"><?= e($u->full_name ?: 'User #' . $u->user_id) ?></td>
                            <td><?= (int)$u->total_received ?></td>
                            <td><?= (int)$u->total_read ?></td>
                            <td class="text-success"><?= fa_number(number_format((float)$u->read_rate, 1)) ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card">
            <div class="card-header"><h6 class="mb-0">📉 کمترین تعامل</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr><th>کاربر</th><th>دریافت</th><th>خوانده</th><th>Read Rate</th></tr></thead>
                        <tbody>
                        <?php foreach ($dashboard['least_engaged'] ?? [] as $u): ?>
                        <tr>
                            <td class="small"><?= e($u->email ?: 'User #' . $u->user_id) ?></td>
                            <td><?= (int)$u->total_received ?></td>
                            <td><?= (int)$u->total_read ?></td>
                            <td class="text-danger"><?= fa_number(number_format((float)$u->read_rate, 1)) ?>%</td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>




<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/notificationsstats.js') . '"></script>';
include view_path('layouts.admin');
?>

