<?php
// X374 (راند ۹۳) — تب «شبکه‌های تبلیغاتی (S2S)» داشبورد KPI.
// سروِ این ویو از /admin/kpi?tab=s2s است (بدون روت جدید — مالکیت روت‌ها: مجری 93-b).
$title = 'KPI شبکه‌های تبلیغاتی (S2S)';
ob_start();

// نام فارسی شبکه‌ها — AdVideoRewardManager فقط کلید انگلیسی دارد (getNetworkName)،
// پس نگاشت نمایشی محلی است و کلید ناشناخته به همان کلید خام برمی‌گردد.
$networkNames = [
    'tapsell'    => 'تپسل',
    'adivery'    => 'ادیوری',
    'sabavision' => 'صباویژن',
    'admob'      => 'ادموب',
    'unity'      => 'یونیتی',
    'applovin'   => 'اپ‌لووین',
];
$reasonLabels = [
    'bad_timestamp'   => 'زمان‌بندی مفقود/منقضی',
    'bad_signature'   => 'امضای HMAC نامعتبر',
    'unknown_network' => 'شبکهٔ ناشناخته',
    'invalid_user'    => 'شناسهٔ کاربر نامعتبر',
    'server_error'    => 'خطای سرور',
];
$outcomeLabels = [
    'credited' => '<span class="badge bg-success">پرداخت‌شده</span>',
    'replay'   => '<span class="badge bg-info">پخشِ مجدد</span>',
    'rejected' => '<span class="badge bg-danger">ردشده</span>',
];

/** قالب‌بندی مبلغ بر اساس ارز — الگوی formatMoney در admin/kpi/index.php */
$s2sFormatPayout = static function ($amount, string $currency): string {
    if (strtolower($currency) === 'usdt') {
        return fa_number(number_format((float)$amount, 2)) . ' USDT';
    }
    return fa_number(number_format((float)$amount)) . ' تومان';
};
?>

<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4><span class="material-icons me-1">connected_tv</span> KPI شبکه‌های تبلیغاتی (S2S)</h4>
        <div class="btn-group btn-group-sm">
            <a href="<?= url('/admin/kpi') ?>" class="btn btn-outline-secondary">بازگشت به داشبورد KPI</a>
            <a href="<?= url('/admin/kpi?tab=s2s&days=7') ?>" class="btn btn-outline-primary <?= $days === 7 ? 'active' : '' ?>">هفته</a>
            <a href="<?= url('/admin/kpi?tab=s2s&days=30') ?>" class="btn btn-outline-primary <?= $days === 30 ? 'active' : '' ?>">ماه</a>
            <a href="<?= url('/admin/kpi?tab=s2s&days=90') ?>" class="btn btn-outline-primary <?= $days === 90 ? 'active' : '' ?>">سه‌ماه</a>
        </div>
    </div>

    <!-- ردیف 1: کارت‌های کلی -->
    <div class="row mb-4">
        <div class="col-xl-3 col-md-6 mb-3">
            <div class="card stat-card">
                <div class="stat-card-accent"></div>
                <div class="card-body d-flex align-items-center p-3">
                    <div class="stat-icon"><span class="material-icons">call_received</span></div>
                    <div class="me-3">
                        <div class="stat-label">تلاش‌های وب‌هوک (<?= fa_number($days) ?> روز)</div>
                        <div class="stat-value"><?= fa_number(number_format((int)($overall['attempts'] ?? 0))) ?></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6 mb-3">
            <div class="card stat-card">
                <div class="stat-card-accent"></div>
                <div class="card-body d-flex align-items-center p-3">
                    <div class="stat-icon"><span class="material-icons">verified</span></div>
                    <div class="me-3">
                        <div class="stat-label">نرخ پذیرش (پرداخت‌شده/تلاش)</div>
                        <div class="stat-value"><?= fa_number($overall['acceptance_rate'] ?? 0) ?>٪</div>
                        <small class="text-muted">پرداخت‌شده: <?= fa_number(number_format((int)($overall['credited'] ?? 0))) ?></small>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6 mb-3">
            <div class="card stat-card">
                <div class="stat-card-accent"></div>
                <div class="card-body d-flex align-items-center p-3">
                    <div class="stat-icon"><span class="material-icons">block</span></div>
                    <div class="me-3">
                        <div class="stat-label">ردشده</div>
                        <div class="stat-value"><?= fa_number(number_format((int)($overall['rejected'] ?? 0))) ?></div>
                        <?php if (!empty($overall['top_reject_reason'])): ?>
                        <small class="text-danger">شایع‌ترین: <?= e($reasonLabels[$overall['top_reject_reason']] ?? (string)$overall['top_reject_reason']) ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6 mb-3">
            <div class="card stat-card">
                <div class="stat-card-accent"></div>
                <div class="card-body d-flex align-items-center p-3">
                    <div class="stat-icon"><span class="material-icons">replay</span></div>
                    <div class="me-3">
                        <div class="stat-label">پخشِ مجدد (ایدمپوتنت)</div>
                        <div class="stat-value"><?= fa_number(number_format((int)($overall['replays'] ?? 0))) ?></div>
                        <small class="text-muted">بدون دوباره‌پرداخت</small>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ردیف 2: مجموع پاداش به تفکیک ارز -->
    <div class="row mb-4">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header"><h6 class="mb-0">مجموع پاداشِ واقعاً پرداخت‌شده (<?= fa_number($days) ?> روز)</h6></div>
                <div class="card-body">
                    <?php $payouts = is_array($overall['payouts'] ?? null) ? $overall['payouts'] : []; ?>
                    <?php if (empty($payouts)): ?>
                        <p class="text-muted mb-0 small">پاداشی در این پنجره پرداخت نشده است.</p>
                    <?php else: ?>
                        <?php foreach ($payouts as $payoutCurrency => $payoutTotal): ?>
                            <span class="badge bg-success bg-opacity-10 text-success fs-6 me-2 mb-2">
                                <?= $s2sFormatPayout($payoutTotal, (string)$payoutCurrency) ?>
                            </span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ردیف 3: جدول شبکه‌ها -->
    <div class="row mb-4">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header"><h6 class="mb-0">به تفکیک شبکه (<?= fa_number($days) ?> روز)</h6></div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 small">
                            <thead>
                                <tr>
                                    <th>شبکه</th>
                                    <th>تلاش</th>
                                    <th>پرداخت‌شده</th>
                                    <th>پخشِ مجدد</th>
                                    <th>ردشده</th>
                                    <th>دلایل ردشدگی</th>
                                    <th>مجموع پاداش</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($networks)): ?>
                                <tr><td colspan="7" class="text-center text-muted py-4">رویداد S2S ثبت نشده است</td></tr>
                                <?php else: ?>
                                <?php foreach ($networks as $net): ?>
                                <tr>
                                    <td><strong><?= e($networkNames[(string)$net['network']] ?? (string)$net['network']) ?></strong> <small class="text-muted">(<?= e((string)$net['network']) ?>)</small></td>
                                    <td><?= fa_number(number_format((int)$net['attempts'])) ?></td>
                                    <td class="text-success"><?= fa_number(number_format((int)$net['credited'])) ?></td>
                                    <td class="text-info"><?= fa_number(number_format((int)$net['replays'])) ?></td>
                                    <td class="text-danger"><?= fa_number(number_format((int)$net['rejected'])) ?></td>
                                    <td class="small">
                                        <?php $netRejects = is_array($net['rejects'] ?? null) ? $net['rejects'] : []; ?>
                                        <?php if (empty($netRejects)): ?>
                                            <span class="text-muted">—</span>
                                        <?php else: ?>
                                            <?php foreach ($netRejects as $rReason => $rCount): ?>
                                                <span class="badge bg-danger bg-opacity-10 text-danger me-1 mb-1"><?= e($reasonLabels[(string)$rReason] ?? (string)$rReason) ?>: <?= fa_number((int)$rCount) ?></span>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php $netPayouts = is_array($net['payouts'] ?? null) ? $net['payouts'] : []; ?>
                                        <?php if (empty($netPayouts)): ?>
                                            <span class="text-muted">—</span>
                                        <?php else: ?>
                                            <?php foreach ($netPayouts as $pCurrency => $pTotal): ?>
                                                <div><?= $s2sFormatPayout($pTotal, (string)$pCurrency) ?></div>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ردیف 4: رویدادهای اخیر -->
    <div class="row mb-4">
        <div class="col-lg-12">
            <div class="card">
                <div class="card-header"><h6 class="mb-0">رویدادهای اخیر (۵۰ مورد)</h6></div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 small">
                            <thead>
                                <tr><th>#</th><th>شبکه</th><th>نتیجه</th><th>دلیل رد</th><th>کاربر</th><th>txid (هش)</th><th>پاداش</th><th>HTTP</th><th>IP</th><th>زمان</th></tr>
                            </thead>
                            <tbody>
                                <?php if (empty($recent)): ?>
                                <tr><td colspan="10" class="text-center text-muted py-4">رویداد S2S ثبت نشده است</td></tr>
                                <?php else: ?>
                                <?php foreach ($recent as $ev): ?>
                                <tr>
                                    <td class="text-muted"><?= fa_number((int)$ev->id) ?></td>
                                    <td><?= e($networkNames[(string)$ev->network] ?? (string)$ev->network) ?></td>
                                    <td><?= $outcomeLabels[(string)$ev->outcome] ?? e((string)$ev->outcome) ?></td>
                                    <td class="small"><?= $ev->reject_reason ? e($reasonLabels[(string)$ev->reject_reason] ?? (string)$ev->reject_reason) : '—' ?></td>
                                    <td><?= $ev->user_id ? fa_number((int)$ev->user_id) : '—' ?></td>
                                    <td class="text-muted small font-monospace"><?= $ev->txid_hash ? e(substr((string)$ev->txid_hash, 0, 12)) . '…' : '—' ?></td>
                                    <td><?= $ev->payout_amount !== null && $ev->currency ? $s2sFormatPayout($ev->payout_amount, (string)$ev->currency) : '—' ?></td>
                                    <td><?= fa_number((int)$ev->http_status) ?></td>
                                    <td class="text-muted small"><?= e((string)($ev->ip ?? '—')) ?></td>
                                    <td class="small"><?= to_jalali((string)($ev->created_at ?? '')) ?></td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php $content = ob_get_clean(); include view_path('layouts.admin'); ?>
