<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Models\VitrineRequest;
use App\Services\VitrineService;
use App\Models\VitrineListing;
use App\Services\VitrineSettingsService;
use App\Contracts\WalletServiceInterface;
use App\Services\AuditTrail;

/**
 * Admin\VitrineController — پنل مدیریت سرویس ویترین
 */
class VitrineController extends BaseAdminController
{
    private VitrineService $service;
    private VitrineSettingsService $settingsService;
    // 🧹 DI-CLEANUP (2026-08-24): پراپرتی $auditTrail ارثبرده از BaseAdminController (با #[Inject]) است.
    private VitrineListing $listingModel;

    public function __construct(
        VitrineService $service,
        VitrineSettingsService $settingsService,
        AuditTrail $auditTrail,
        VitrineListing $listingModel,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->service          = $service;
        $this->settingsService  = $settingsService;
        $this->auditTrail       = $auditTrail;
        $this->listingModel     = $listingModel;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // لیست آگهی‌ها
    // ─────────────────────────────────────────────────────────────────────────

    public function index(): void
    {
        $filters = [
            'status'   => $this->request->str('status'),
            'category' => $this->request->str('category'),
            'type'     => $this->request->str('type'),
            'search'   => $this->request->str('search'),
        ];

        $page     = max(1, $this->request->int('page', 1));
        $perPage  = 30;
        
        $data = $this->service->getAdminIndexData($filters, $perPage, ($page - 1) * $perPage);

        // FIX-X117: مصرف بوست ویتترین — آگهی‌های «بوست‌دارِ در انتظار تأیید» به صدر صف
        // پایش (براساس seller_id که در adminList با JOIN آمده است)
        [$data['listings'], $boostedUserIds] = boost_queue_order($data['listings'], 'vitrine', 'seller_id', 'status', ['pending']);

        view('admin.vitrine.index', array_merge($data, [
            'title'      => 'مدیریت ویترین',
            'page'       => $page,
            'pages'      => (int) ceil($data['total'] / $perPage),
            'filters'    => $filters,
            'boostedUserIds' => $boostedUserIds, // FIX-X117
        ]));
    }

    /**
     * 🛡️ FIX-R49-N21 (راند ۴۹ — یافتهٔ N21): فهرست گزارش‌های تخلف آگهی‌ها.
     * جدول vitrine_reports تا امروز هیچ خواننده‌ای نداشت — گزارش API به
     * interactions عمومی می‌رفت و فقط آلارم آستانهٔ ۵ برای ادمین ارسال می‌شد؛
     * گزارش‌های زیر آستانه نامرئی بودند. از راند ۴۹ گزارش‌های vitrine_listing
     * دو-نویسی می‌شوند (interactions + vitrine_reports) و این صفحه خوانندهٔ
     * اختصاصیِ آنهاست — همهٔ گزارش‌ها، حتی زیر آستانه.
     */
    public function reports(): void
    {
        $status  = $this->request->str('status', '');
        $page    = max(1, $this->request->int('page', 1));
        $perPage = 30;
        $offset  = ($page - 1) * $perPage;

        // FIX-R61 (پین NoRawSqlInBusinessMethods): SQL از کنترلر به مدلِ مالکِ
        // جدول (VitrineReport) منتقل شد — کنترلر فقط صفحه‌بندی/فیلتر می‌سازد.
        $reportModel = new \App\Models\VitrineReport(db());
        $total   = $reportModel->adminCount($status);
        $reports = $reportModel->adminList($status, $perPage, $offset);

        view('admin.vitrine.reports', [
            'title'   => 'گزارش‌های تخلف ویترین',
            'reports' => $reports,
            'total'   => $total,
            'page'    => $page,
            'pages'   => (int) ceil(max(1, $total) / $perPage),
            'status'  => $status,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // تایید / رد آگهی
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * تایید آگهی
     * ✅ CSRF verification + Self-approval prevention
     */
    public function approve(int $id): void
    {
        if (!is_admin()) {
            $this->response->json(['success' => false, 'message' => 'Unauthorized'], 403);
            return;
        }


        // ✅ Prevent self-approval
        $listing = $this->service->getSafe($id);
        if (!$listing) {
            $this->response->json(['success' => false, 'message' => 'آگهی یافت نشد.'], 404);
            return;
        }

        if ((int)$listing->seller_id === (int)user_id()) {
            $this->response->json([
                'success' => false,
                'message' => 'نمی‌توانید آگهی خود را تایید کنید.'
            ], 403);
            return;
        }

        $adminId = (int)user_id();
        $result = $this->service->adminApproveListing($id, $adminId);

        if (!empty($result['success'])) {
            $this->auditTrail->record('vitrine.admin_approved', $adminId, [
                'listing_id' => $id,
            ], $adminId);
        }

        $this->response->json([
            'success' => (bool)($result['success'] ?? false),
            'message' => $result['message'] ?? 'خطا'
        ], !empty($result['success']) ? 200 : 422);
    }

    /**
     * رد آگهی
     * ✅ CSRF verification + Reason validation
     */
    public function reject(int $id): void
    {
        if (!is_admin()) {
            $this->response->json(['success' => false, 'message' => 'Unauthorized'], 403);
            return;
        }


        $reason = trim($this->request->str('reason'));
        
        // ✅ Reason validation
        if (empty($reason) || mb_strlen($reason) < 5) {
            $this->response->json([
                'success' => false,
                'message' => 'دلیل رد باید حداقل ۵ کاراکتر باشد'
            ], 422);
            return;
        }

        $adminId = (int)user_id();
        $result = $this->service->adminRejectListing($id, $reason, $adminId);

        if (!empty($result['success'])) {
            $this->auditTrail->record('vitrine.admin_rejected', $adminId, [
                'listing_id' => $id,
                'reason' => $reason,
            ], $adminId);
        }

        $this->response->json([
            'success' => (bool)($result['success'] ?? false),
            'message' => $result['message'] ?? 'خطا'
        ], !empty($result['success']) ? 200 : 422);
    }
    // ─────────────────────────────────────────────────────────────────────────
    // رسیدگی اختلاف
    // ─────────────────────────────────────────────────────────────────────────

    public function showDispute(): void
    {
        $id = int_value($this->request->param('id') ?? $this->request->get('id') ?? 0);
        $listing = $this->service->getSafe($id);

        if (!$listing) {
            $this->session->setFlash('error', 'آگهی یافت نشد.');
            redirect(url('/admin/vitrine'));
        }

        // BUGFIX-BUSINESS-LOGIC-IN-VIEW: محاسبه‌ی مبلغ خالص فروشنده قبلاً داخل
        // خودِ view انجام می‌شد (views/admin/vitrine/dispute.php) و از bcmath/Money
        // استاندارد پروژه استفاده نمی‌کرد؛ منطق را به همان‌جایی منتقل کردیم که
        // مسیر واقعی تسویه (ReleaseVitrineFundsJob) هم از آن استفاده می‌کند.
        $amount = str_value($listing->offer_price_usdt ?? $listing->price_usdt ?? '0');
        $commissionPercent = str_value($this->settingsService->getSettings()['commission']);
        $priceMoney = \Core\ValueObjects\Money::of($amount, 'USDT');
        $sellerNet = $priceMoney->subtract($priceMoney->percentage($commissionPercent))->getAmount();

        view('admin.vitrine.dispute', [
            'title'             => 'رسیدگی به اختلاف — ویترین',
            'listing'           => $listing,
            'categories'        => $this->listingModel->categories(),
            'statuses'          => $this->listingModel->statuses(),
            'sellerNet'         => $sellerNet,
            'commissionPercent' => $commissionPercent,
        ]);
    }

    /**
     * رسیدگی اختلاف - صدور رأی
     * ✅ CSRF verification + Winner validation
     */
    public function resolve(): void
    {
        if (!is_admin()) {
            $this->response->json(['success' => false, 'message' => 'Unauthorized'], 403);
            return;
        }


        $id = int_value($this->request->param('id') ?? $this->request->get('id') ?? 0);
        // T26-11: پیش‌فرض خاموش بود ('buyer' = استرداد بی‌صدا)؛ رأی باید صریح باشد.
        $winner = $this->request->post('winner');
        $adminId= (int)user_id();

        // ✅ Winner validation
        if (!is_string($winner) || !in_array($winner, ['buyer', 'seller'], true)) {
            $this->response->json(['success' => false, 'message' => 'مقدار نامعتبر.'], 422);
            return;
        }

        $result = $this->service->resolveDispute($id, $winner, $adminId);

        // FIX-R19-A5-4: رأی اختلاف بر سر پول اسکرو است — مثل sibling ها (approve/reject/release/refund)
        // رد audit ثبت می‌شود تا برنده/آگهی/ادمین قابل ردیابی باشند.
        if (!empty($result['success'])) {
            $this->auditTrail->record('vitrine.admin_dispute_resolved', $adminId, [
                'listing_id' => $id,
                'winner'     => $winner,
            ], $adminId);
        }

        $this->response->json($result);
    }

    /**
     * آزادسازی دستی اسکرو
     * ✅ CSRF verification + State validation
     */
    public function releaseFunds(): void
    {
        if (!is_admin()) {
            $this->response->json(['success' => false, 'message' => 'Unauthorized'], 403);
            return;
        }


        $id = int_value($this->request->param('id') ?? $this->request->get('id') ?? 0);
        $listing = $this->service->getSafe($id);

        // T26-11: آگهی در اختلاف باید از مسیر رأی (resolveDispute) تسویه شود تا پروندهٔ یکپارچه بسته شود.
        if ($listing && $listing->status === VitrineListing::STATUS_DISPUTED) {
            $adminId = (int)user_id();
            $result  = $this->service->resolveDispute($id, 'seller', $adminId);
            if (!empty($result['success'])) {
                $this->auditTrail->record('vitrine.admin_dispute_resolved', $adminId, ['listing_id' => $id, 'winner' => 'seller', 'via' => 'release'], $adminId);
            }
            $this->response->json($result);
            return;
        }

        if (!$listing || $listing->status !== VitrineListing::STATUS_IN_ESCROW) {
            $this->response->json([
                'success' => false,
                'message' => 'آگهی یافت نشد یا در escrow نیست.'
            ], 404);
            return;
        }

        $adminId = (int)user_id();
        $result  = $this->service->releaseFundsToSeller($listing, 'admin_manual');

        if ($result['success']) {
            $this->auditTrail->record('vitrine.admin_release', $adminId, [
                'listing_id' => $id,
                'net'        => $result['net'] ?? 0,
            ]);
        }

        $this->response->json($result);
    }

    /**
     * بازگرداندی آگهی
     * ✅ CSRF verification
     */
    public function refund(int $id): void
    {
        if (!is_admin()) {
            $this->response->json(['success' => false, 'message' => 'Unauthorized'], 403);
            return;
        }


        $adminId = (int)user_id();
        $current = $this->service->getSafe($id);
        if ($current && $current->status === VitrineListing::STATUS_DISPUTED) {
            // T26-11: در اختلاف، استرداد = رأی به نفع خریدار تا پروندهٔ یکپارچه هم بسته شود.
            $result = $this->service->resolveDispute($id, 'buyer', $adminId);
        } else {
            $result = $this->service->adminRefundListing($id, $adminId);
        }

        if (!empty($result['success'])) {
            $this->auditTrail->record('vitrine.admin_refunded', $adminId, [
                'listing_id' => $id,
            ], $adminId);
        }

        $this->response->json([
            'success' => (bool)($result['success'] ?? false),
            'message' => $result['message'] ?? 'خطا'
        ], !empty($result['success']) ? 200 : 422);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // تنظیمات ویترین
    // ─────────────────────────────────────────────────────────────────────────

    public function settings(): void
    {
        $settings = $this->settingsService->getSettings();
        view('admin.vitrine.settings', array_merge([
            'title' => 'تنظیمات ویترین',
        ], $settings));
    }

    public function saveSettings(): void
    {
        $data = [
            'vitrine_commission_percent'    => $this->request->post('vitrine_commission_percent'),
            'vitrine_escrow_days'           => $this->request->post('vitrine_escrow_days'),
            'vitrine_payment_window_hours'  => $this->request->post('vitrine_payment_window_hours'),
            'vitrine_kyc_required'          => $this->request->post('vitrine_kyc_required'),
            'vitrine_min_price_usdt'        => $this->request->post('vitrine_min_price_usdt'),
            'vitrine_max_price_usdt'        => $this->request->post('vitrine_max_price_usdt'),
            'vitrine_max_active_per_user'   => $this->request->post('vitrine_max_active_per_user'),
            'vitrine_enabled'               => $this->request->post('vitrine_enabled'),
        ];

        $result = $this->settingsService->saveSettings(array_filter($data, fn($v) => $v !== null));
        $this->jsonOrRedirect((bool)($result['success'] ?? false), str_value($result['message'] ?? ''), url('/admin/vitrine/settings'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helper
    // ─────────────────────────────────────────────────────────────────────────

    private function jsonOrRedirect(bool $ok, string $msg, string $redirect): void
    {
        if (is_ajax()) {
            $this->response->json(['success' => $ok, 'message' => $msg]);
            return;
        }
        $this->session->setFlash($ok ? 'success' : 'error', $msg);
        redirect($redirect);
    }
}
