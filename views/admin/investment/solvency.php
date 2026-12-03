<?php
$title = 'گزارش انحلال‌پذیری سرمایه‌گذاری';

// FIX-X79: این مسیر قبلاً JSON خام را در صفحه ادمین رندر می‌کرد
// (response->json داخل یک GET صفحه‌محور). اکنون نمای مدیریتی مناسب
// با کارت‌های آماری، اعداد فارسی و توضیح شاخص‌ها ارائه می‌شود.
$report = $report ?? [];
$ratio            = (float)($report['ratio'] ?? 0);
$shortfall        = (float)($report['shortfall'] ?? 0);
$totalInvestments = (float)($report['total_investments'] ?? 0);
$realAssets       = (float)($report['real_assets'] ?? 0);
$status           = (string)($report['status'] ?? 'unknown');

// FIX-R7: گزارش توانگری به تفکیک ارز — اعداد کارت‌ها از «بدترین سبد» می‌آیند
// و برچسب ارز همان سبد است؛ جدول per_currency جزئیات هر سبد را نشان می‌دهد.
$reportCur   = strtolower(trim((string)($report['currency'] ?? 'usdt')));
$reportUnit  = $reportCur === 'usdt' ? 'USDT' : 'تومان';
$reportDec   = $reportCur === 'usdt' ? 2 : 0;
$perCurrency = is_array($report['per_currency'] ?? null) ? $report['per_currency'] : [];

$statusMap = [
    'solvent'    => ['انحلال‌پذیر', 'bg-success'],
    'insolvent'  => ['ناانحلال‌پذیر', 'bg-danger'],
    'warning'    => ['نیازمند توجه', 'bg-warning text-dark'],
];
[$statusLabel, $statusClass] = $statusMap[$status] ?? ['نامشخص', 'bg-secondary'];

ob_start();
?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0">گزارش انحلال‌پذیری سرمایه‌گذاری
        <span class="badge <?= e($statusClass) ?> ms-2"><?= e($statusLabel) ?></span>
    </h4>
    <a href="<?= url('/admin/investment') ?>" class="btn btn-outline-secondary btn-sm">
        <i class="material-icons align-middle">arrow_forward</i> بازگشت
    </a>
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100 shadow-sm">
            <div class="card-body d-flex align-items-start gap-3">
                <span class="material-icons text-primary" aria-hidden="true">account_balance_wallet</span>
                <div>
                    <div class="text-muted small">موجودی کل سرمایه‌گذاری‌های فعال (بدترین سبد: <?= e($reportUnit) ?>)</div>
                    <div class="fs-5 fw-bold"><?= fa_number(number_format($totalInvestments, $reportDec)) ?> <?= e($reportUnit) ?></div>
                    <div class="text-muted small">current_balance پلن‌های فعال</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100 shadow-sm">
            <div class="card-body d-flex align-items-start gap-3">
                <span class="material-icons text-primary" aria-hidden="true">savings</span>
                <div>
                    <div class="text-muted small">دارایی واقعی استخر</div>
                    <div class="fs-5 fw-bold"><?= fa_number(number_format($realAssets, $reportDec)) ?> <?= e($reportUnit) ?></div>
                    <div class="text-muted small">سرمایه اولیه + سود/ضرر تریدها</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100 shadow-sm">
            <div class="card-body d-flex align-items-start gap-3">
                <span class="material-icons text-primary" aria-hidden="true">percent</span>
                <div>
                    <div class="text-muted small">نسبت انحلال‌پذیری</div>
                    <div class="fs-5 fw-bold"><?= fa_number(number_format($ratio * 100, 1)) ?>٪</div>
                    <div class="text-muted small">دارایی واقعی ÷ موجودی کاربران</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-lg-3">
        <div class="card h-100 shadow-sm">
            <div class="card-body d-flex align-items-start gap-3">
                <span class="material-icons text-<?= $shortfall > 0 ? 'danger' : 'success' ?>" aria-hidden="true">report_problem</span>
                <div>
                    <div class="text-muted small">کسری پوشش</div>
                    <div class="fs-5 fw-bold"><?= fa_number(number_format($shortfall, $reportDec)) ?> <?= e($reportUnit) ?></div>
                    <div class="text-muted small"><?= $shortfall > 0 ? '⚠ کسری تأمین نشده' : 'بدون کسری' ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <h6 class="card-title mb-2">راهنما</h6>
        <p class="mb-1 text-muted small">
            نسبت انحلال‌پذیری بزرگ‌تر یا مساوی <strong>۱۰۰٪</strong> یعنی استخر سرمایه‌گذاری می‌تواند تعهدات برداشت کاربران را بپوشاند.
            مقدار کمتر از ۱۰۰٪ به معنی کسری پوشش و ریسک عملیاتی است و باید فوراً به تیم مالی گزارش شود.
        </p>
        <p class="mb-0 text-muted small">
            وضعیت فعلی: <span class="badge <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
            <?php if ($shortfall > 0): ?>
                — کسری <strong><?= fa_number(number_format($shortfall, $reportDec)) ?> <?= e($reportUnit) ?></strong>
            <?php endif; ?>
        </p>
    </div>
</div>

<?php if (!empty($perCurrency)): ?>
<div class="card mt-3">
    <div class="card-body">
        <h6 class="card-title mb-2">جزئیات به تفکیک ارز (FIX-R7)</h6>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>ارز</th>
                        <th>موجودی فعال</th>
                        <th>دارایی واقعی</th>
                        <th>نسبت</th>
                        <th>کسری</th>
                        <th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($perCurrency as $pc => $pcData): ?>
                        <?php
                            $pcUnit = $pc === 'usdt' ? 'USDT' : 'تومان';
                            $pcDec = $pc === 'usdt' ? 2 : 0;
                            $pcStatus = (string)($pcData['status'] ?? 'unknown');
                            [$pcLabel, $pcClass] = $statusMap[$pcStatus] ?? ['نامشخص', 'bg-secondary'];
                        ?>
                        <tr>
                            <td><span class="badge bg-secondary"><?= e($pcUnit) ?></span></td>
                            <td class="font-monospace"><?= fa_number(number_format((float)($pcData['total_investments'] ?? 0), $pcDec)) ?> <?= e($pcUnit) ?></td>
                            <td class="font-monospace"><?= fa_number(number_format((float)($pcData['real_assets'] ?? 0), $pcDec)) ?> <?= e($pcUnit) ?></td>
                            <td class="font-monospace"><?= fa_number(number_format((float)($pcData['ratio'] ?? 0) * 100, 1)) ?>٪</td>
                            <td class="font-monospace"><?= fa_number(number_format((float)($pcData['shortfall'] ?? 0), $pcDec)) ?> <?= e($pcUnit) ?></td>
                            <td><span class="badge <?= e($pcClass) ?>"><?= e($pcLabel) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>
<?php
$content = ob_get_clean();
include view_path('layouts.admin');
