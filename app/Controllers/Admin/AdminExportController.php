<?php

namespace App\Controllers\Admin;

use App\Services\ExportService;
use Core\Logger;
use App\Services\AuditTrail;
use App\Controllers\Admin\BaseAdminController;

/**
 * AdminExportController - مرکز خروجی‌گیری ادمین
 */
class AdminExportController extends BaseAdminController
{
    private ExportService $exportService;
    // 🧹 DI-CLEANUP (2026-08-24): پراپرتی $auditTrail ارثبرده از BaseAdminController (با #[Inject]) است.
    

   public function __construct(ExportService $exportService, AuditTrail $auditTrail, ?\App\Contracts\LoggerInterface $logger = null) {
    parent::__construct(null, null, null, null, $logger);
    $this->exportService = $exportService;
    $this->auditTrail = $auditTrail;
}

    /** صفحه اصلی Export */
    public function index(): void
    {
        view('admin.export.index', ['title' => 'خروجی‌گیری داده']);
    }

    /** خروجی کاربران */
    public function users(): void
{
    $filters = $this->filters();

    $this->auditTrail->record(
    'admin.export',
    null,
    ['type' => 'users', 'filters' => $filters],
    user_id()
);

    $this->exportService->exportUsers($filters);
}

public function transactions(): void
{
    $filters = $this->filters();

    $this->auditTrail->record(
    'admin.export',
    null,
    ['type' => 'transactions', 'filters' => $filters],
    user_id()
);

    $this->exportService->exportTransactionsStream($filters);
}

public function withdrawals(): void
{
    $filters = $this->filters();

    $this->auditTrail->record(
    'admin.export',
    null,
    ['type' => 'withdrawals', 'filters' => $filters],
    user_id()
);

    $this->exportService->exportWithdrawalsStream($filters);
}

public function auditTrail(): void
{
    $filters = $this->filters();

    $this->auditTrail->record(
    'admin.export',
    null,
    ['type' => 'audit_trail', 'filters' => $filters],
    user_id()
);

    $this->exportService->exportAuditTrail($filters);
}

    /** @return array<string, mixed> */
    private function filters(): array
    {
        // FIX-R19-A5-6: فیلترهای GET نرمال‌سازی می‌شوند — user_id عددی، status سفید‌لیست
        // (ساختار DB: withdrawals ENUM + وضعیت‌های transactions)، type الگوی شناسه امن
        // (ستون transactions.type VARCHAR باز است؛ سفید‌لیست بسته مقادیر واقعی را
        // بی‌صدا می‌انداخت)، و تاریخ‌ها فقط در قالب معتبر عبور می‌کنند.
        $raw = $this->request->get();
        $raw = is_array($raw) ? $raw : [];

        $status = str_value($raw['status'] ?? '');
        if (!in_array($status, ['pending', 'processing', 'completed', 'failed', 'rejected', 'cancelled', 'reversed'], true)) {
            $status = '';
        }

        $type = str_value($raw['type'] ?? '');
        if (!preg_match('/^[a-z0-9_]{1,50}$/', $type)) {
            $type = '';
        }

        $userId = int_value($raw['user_id'] ?? 0);

        // 🔒 FIX-KYC-ENUM (فرم CSV مرده): فرم ادمین kyc_status/level_slug را submit
        // می‌کرد ولی filters() هر دو کلید را دور می‌ریخت — دراپ‌داون «وضعیت KYC»
        // و «سطح» هیچ اثری روی خروجی CSV نداشتند (ExportService::exportUsers از قبل
        // هر دو کلید را می‌خواند). اکنون با وایت‌لیست بسته (دامنهٔ واقعی
        // users.kyc_status + الگوی امن level_slug) عبور می‌کنند.
        $kycStatus = str_value($raw['kyc_status'] ?? '');
        if (!in_array($kycStatus, ['unverified', 'pending', 'under_review', 'verified', 'rejected', 'expired'], true)) {
            $kycStatus = '';
        }

        $levelSlug = str_value($raw['level_slug'] ?? '');
        if (preg_match('/^[a-z_]{1,30}$/', $levelSlug) !== 1) {
            $levelSlug = '';
        }

        // 🔓 FIX-H07-1 (Section 32): فیلترهای بی‌اثر فرم — currency (تراکنش/برداشت)
        // و event (Audit) ارسال می‌شدند ولی این لیست سفید آن‌ها را دور می‌ریخت؛
        // فیلتر «ارز» و «نوع رویداد» عملاً هیچ اثری روی خروجی CSV نداشت.
        // ارز: enum واقعی transactions/withdrawals ('irt','usdt') — کوچک‌سازی قبل
        // از چک (فرم مقدار بزرگ می‌فرستد؛ collation unicode_ci هم می‌بخشد ولی
        // مقدار نرمال امن‌تر است). رویداد: الگوی شناسه امن هم‌عرض type با نقطه.
        $currency = strtolower(str_value($raw['currency'] ?? ''));
        if (!in_array($currency, ['irt', 'usdt'], true)) {
            $currency = '';
        }

        $event = str_value($raw['event'] ?? '');
        if (preg_match('/^[a-z0-9_.]{1,100}$/', $event) !== 1) {
            $event = '';
        }

        return array_filter([
            'from' => $this->normalizeExportDate(str_value($raw['from'] ?? '')),
            'to' => $this->normalizeExportDate(str_value($raw['to'] ?? '')),
            'status' => $status,
            'user_id' => $userId > 0 ? $userId : '',
            'type' => $type,
            'kyc_status' => $kycStatus,
            'level_slug' => $levelSlug,
            'currency' => $currency,
            'event' => $event,
        ]);
    }

    /** FIX-R19-A5-6: فقط تاریخ معتبر؛ خروجی همیشه Y-m-d یا رشتهٔ خالی */
    private function normalizeExportDate(string $value): string
    {
        if ($value === '' || mb_strlen($value) > 10) {
            return '';
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return '';
        }
        return date('Y-m-d', $ts);
    }
}
