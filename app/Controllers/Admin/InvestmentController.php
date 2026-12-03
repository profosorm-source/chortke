<?php
// app/Controllers/Admin/InvestmentController.php

namespace App\Controllers\Admin;

use Core\Response;

use App\Models\Investment;
use App\Models\TradingRecord;
use App\Models\InvestmentProfit;
use App\Models\InvestmentWithdrawal;
use App\Services\InvestmentService;
use App\Services\Search\SearchOrchestrator;
use App\Controllers\Admin\BaseAdminController;

class InvestmentController extends BaseAdminController
{
    private \App\Models\TradingRecord $tradingRecordModel;
    private \App\Models\InvestmentWithdrawal $investmentWithdrawalModel;
    private \App\Models\InvestmentProfit $investmentProfitModel;
    private \App\Models\Investment $investmentModel;
    private InvestmentService $investmentService;
    private SearchOrchestrator $searchService;

    public function __construct(
        \App\Models\Investment $investmentModel,
        \App\Models\InvestmentProfit $investmentProfitModel,
        \App\Models\InvestmentWithdrawal $investmentWithdrawalModel,
        \App\Models\TradingRecord $tradingRecordModel,
        \App\Services\InvestmentService $investmentService,
        SearchOrchestrator $searchService, ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->investmentService = $investmentService;
        $this->investmentModel = $investmentModel;
        $this->investmentProfitModel = $investmentProfitModel;
        $this->investmentWithdrawalModel = $investmentWithdrawalModel;
        $this->tradingRecordModel = $tradingRecordModel;
        $this->searchService = $searchService;
    }

    /**
     * داشبورد سرمایه‌گذاری (ادمین)
     */
    public function index(): void
    {
        $investModel = $this->investmentModel;
        $tradingModel = $this->tradingRecordModel;

        $filters = [
            'status' => $this->request->query('status'),
        ];

        $search = trim(str_value($this->request->query('search', '')));
        $page = max(1, int_value($this->request->query('page', 1)));
        $perPage = 15;
        $offset = ($page - 1) * $perPage;

        // استفاده از SearchOrchestrator برای جستجو
        if (!empty($search)) {
            $query = \App\Services\Search\SearchQuery::fromArray(['q' => $search, 'filters' => $filters, 'limit' => $perPage, 'offset' => $offset]);
            $result = $this->searchService->searchAdminModule('investment', $query);
            $investments = $result['items'] ?? [];
            $total = $result['total'] ?? 0;
        } else {
            $investments = $investModel->getAll($filters, $perPage, $offset);
            $total = $investModel->countAll($filters);
        }

        $totalPages = ceil($total / $perPage);
        $stats = $investModel->getStats();
        $tradeStats = $tradingModel->getStats();

        view('admin.investment.index', [
            'investments' => $investments,
            'stats' => $stats,
            'tradeStats' => $tradeStats,
            'total' => $total,
            'totalPages' => $totalPages,
            'currentPage' => $page,
            'filters' => $filters,
            'search' => $search,
        ]);
    }

    /**
     * جزئیات سرمایه‌گذاری
     */
    public function show(int $id): void
    {
        $investModel = $this->investmentModel;
        $profitModel = $this->investmentProfitModel;
        $withdrawalModel = $this->investmentWithdrawalModel;

        $investment = $investModel->findWithUser($id);
        if (!$investment) {
            view('errors.404');
            return;
        }

        $profits = $profitModel->getByInvestment($id);
        $totalStats = $profitModel->getTotalByInvestment($id);
        // FIX-R15B (Low-28): قبلاً getAll(['status' => null]) همهٔ برداشت‌های سیستم را
        // برمی‌گرداند؛ اکنون فقط برداشت‌های همین سرمایه‌گذاری (فیلتر investment_id در مدل).
        $withdrawals = $withdrawalModel->getAll(['investment_id' => $id], 50, 0);

        view('admin.investment.show', [
            'investment' => $investment,
            'profits' => $profits,
            'totalStats' => $totalStats,
            'withdrawals' => $withdrawals,
        ]);
    }

    /**
     * لیست تریدها
     */
    public function trades(): void
    {
        $tradingModel = $this->tradingRecordModel;

        // FIX-R15B (Low-28): فیلتر direction (خرید/فروش) در ویو trades هست ولی کنترلر هرگز
        // آن را از query نمی‌خواند → سگمنت‌ها مرده بودند؛ مدل هم پشتیبانی می‌کند.
        $filters = [
            'status'    => $this->request->query('status'),
            'direction' => $this->request->query('direction'),
        ];
        $page = max(1, int_value($this->request->query('page', 1)));
        $perPage = 15;
        $offset = ($page - 1) * $perPage;

        $trades = $tradingModel->getAll($filters, $perPage, $offset);
        $total = $tradingModel->countAll($filters);
        $totalPages = ceil($total / $perPage);
        $stats = $tradingModel->getStats();

        view('admin.investment.trades', [
            'trades' => $trades,
            'stats' => $stats,
            'total' => $total,
            'totalPages' => $totalPages,
            'currentPage' => $page,
            'filters' => $filters,
        ]);
    }

    /**
     * فرم ثبت ترید جدید
     */
    public function tradeCreate(): void
    {
        view('admin.investment.trade-create', []);
    }

    /**
     * ثبت ترید (POST - AJAX)
     */
    public function tradeStore(): void
    {
        $input = $this->request->all();

        $validator = $this->validatorFactory()->make($input, [
            'direction' => 'required|in:buy,sell',
            'open_price' => 'required|numeric|min:0',
            'open_time' => 'required',
            'pair' => 'max:20',
            'lot_size' => 'numeric|min:0',
            // FIX-M1M2: قرارداد allowlist — فیلدهای اختیاری که CreateTradeJob واقعاً مصرف
            // می‌کند باید rule داشته باشند تا در validated() بیایند (هم‌راستا با CreateTradeRequest)
            'close_price' => 'nullable|numeric|min:0',
            'stop_loss' => 'nullable|numeric|min:0',
            'take_profit' => 'nullable|numeric|min:0',
            'profit_loss_amount' => 'nullable|numeric',
            'notes' => 'nullable|string|max:1000',
            'close_time' => 'nullable|string|max:30',
            'user_id' => 'nullable|numeric',
            'investment_id' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            $this->response->json([
                'success' => false, 'message' => 'اطلاعات ورودی نامعتبر.',
                'errors' => $validator->errors()
            ], 422);
        }

        $data = $validator->validated();
        $result = $this->investmentService->createTrade($this->requireAdminId(), (array)$data);

        $this->response->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * بستن ترید (AJAX)
     */
    public function tradeClose(int $id): void
    {
        $input = $this->request->all();

        // FIX-X75: قواعد این‌جا با CloseTradeRequest لایه دامنه هماهنگ نبود —
        // «profit_loss_percent» الزامی بود در حالی‌که مودال بستن ترید فقط
        // close_price + profit_loss_amount (USDT) می‌فرستد و دامنه هم درصد را
        // الزامی نمی‌داند → هر «بستن ترید» 422 می‌خورد. درصد اکنون nullable است.
        $validator = $this->validatorFactory()->make($input, [
            'close_price' => 'required|numeric|min:0',
            'profit_loss_percent' => 'nullable|numeric',
            'profit_loss_amount' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            $this->response->json([
                'success' => false, 'errors' => $validator->errors()
            ], 422);
        }

        $data = $validator->validated();
        $adminId = $this->requireAdminId();
        $result = $this->investmentService->closeTrade($id, $adminId, (array)$data);

        // FIX-S16-9: جهش‌های مالی سرمایه‌گذاری ردی در admin_audit_trail نمی‌گذاشتند.
        if (!empty($result['success'])) {
            $this->auditLog('investment.trade_closed', 'investment', $id, null,
                ['close_price' => str_value($data['close_price'] ?? ''),
                 'profit_loss_amount' => str_value($data['profit_loss_amount'] ?? '')]);
        }

        $this->response->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * فرم اعمال سود/ضرر هفتگی
     */
    public function applyProfitForm(): void
    {
        $tradingModel = $this->tradingRecordModel;
        $closedTrades = $tradingModel->getRecentClosed(20);

        view('admin.investment.apply-profit', [
            'closedTrades' => $closedTrades,
            'settings' => $this->investmentService->getSettings(),
        ]);
    }

    /**
     * اعمال سود/ضرر هفتگی (POST - AJAX)
     */
    public function applyProfit(): void
    {
        $input = $this->request->all();

        $validator = $this->validatorFactory()->make($input, [
            'trading_record_id' => 'required|numeric',
            'profit_loss_percent' => 'required|numeric',
            'period' => 'required|max:10',
        ]);

        if ($validator->fails()) {
            $this->response->json([
                'success' => false, 'errors' => $validator->errors()
            ], 422);
        }

        $data = $validator->validated();
        $adminId = $this->requireAdminId();
        $result = $this->investmentService->applyWeeklyProfitLoss(
            $adminId,
            int_value($data['trading_record_id']),
            is_scalar($data['profit_loss_percent'] ?? null) ? (string)$data['profit_loss_percent'] : '0',
            str_value($data['period'] ?? '')
        );

        // FIX-S16-9: حسابرسی اعمال سود/ضرر هفتگی
        if (!empty($result['success'])) {
            $this->auditLog('investment.weekly_profit_applied', 'investment_trading_record',
                int_value($data['trading_record_id']), null,
                ['profit_loss_percent' => str_value($data['profit_loss_percent'] ?? ''),
                 'period' => str_value($data['period'] ?? '')]);
        }

        $this->response->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * لیست درخواست‌های برداشت
     */
    public function withdrawals(): void
    {
        $model = $this->investmentWithdrawalModel;

        $filters = ['status' => $this->request->query('status')];
        $page = max(1, int_value($this->request->query('page', 1)));
        $perPage = 15;
        $offset = ($page - 1) * $perPage;

        $withdrawals = $model->getAll($filters, $perPage, $offset);
        $total = $model->countAll($filters);
        $totalPages = ceil($total / $perPage);

        view('admin.investment.withdrawals', [
            'withdrawals' => $withdrawals,
            'total' => $total,
            'totalPages' => $totalPages,
            'currentPage' => $page,
            'filters' => $filters,
        ]);
    }

    /**
     * تأیید برداشت (AJAX)
     */
    public function withdrawalApprove(int $id): void
    {
        $adminId = $this->requireAdminId();
        $result = $this->investmentService->approveWithdrawal($id, $adminId);

        // FIX-S16-9: حسابرسی تأیید برداشت سرمایه‌گذاری
        if (!empty($result['success'])) {
            $this->auditLog('investment.withdrawal_approved', 'investment_withdrawal', $id, null,
                ['approved_by' => $adminId]);
        }

        $this->response->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * رد برداشت (AJAX)
     */
    public function withdrawalReject(int $id): void
    {
        $input = is_array($this->request->input()) ? $this->request->input() : [];

        $validator = $this->validatorFactory()->make($input, [
            'reason' => 'required|min:10|max:500',
        ]);

        if ($validator->fails()) {
            $this->response->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $adminId = $this->requireAdminId();
        $result = $this->investmentService->rejectWithdrawal(
            $id,
            $adminId,
            str_value($data['reason'] ?? '')
        );

        // FIX-S16-9: حسابرسی رد برداشت سرمایه‌گذاری
        if (!empty($result['success'])) {
            $this->auditLog('investment.withdrawal_rejected', 'investment_withdrawal', $id, null,
                ['rejected_by' => $adminId, 'reason' => str_value($data['reason'] ?? '')]);
        }

        $this->response->json($result, $result['success'] ? 200 : 422);
    }

    /**
     * تعلیق سرمایه‌گذاری (AJAX)
     */
    public function suspend(int $id): void
    {
        $input = $this->request->all();

        $investModel = $this->investmentModel;
        $investment = $investModel->find($id);

        if (!$investment) {
            $this->response->json(['success' => false, 'message' => 'سرمایه‌گذاری یافت نشد.'], 404);
            return;
        }

        $currentStatus = (string)($investment->status ?? '');

        // FIX-S16-4 (state-machine guard): قبلاً هر رکوردی — از جمله «closed» (پایان‌یافته) —
        // بدون هیچ گاردی به suspended بازنویسی می‌شد. تعلیق فقط برای رکوردِ جاریِ
        // (active/frozen/suspended) مجاز است؛ closed وضعیت پایانی است.
        if ($currentStatus === Investment::STATUS_CLOSED) {
            $this->response->json(['success' => false, 'message' => 'سرمایه‌گذاری بسته‌شده قابل تعلیق نیست.'], 422);
            return;
        }

        // FIX-S16-4: reason اعتبارسنجی/نرمال‌سازی می‌شود (قبلاً body خام — حتی آرایه —
        // مستقیم در admin_notes نوشته می‌شد) + حسابرسی اختصاصی.
        $reason = mb_substr(trim(str_value($input['reason'] ?? '')), 0, 500);
        if ($reason === '') {
            $reason = 'تعلیق توسط مدیر';
        }

        $adminId = $this->requireAdminId();

        $investModel->update($id, [
            'status' => Investment::STATUS_SUSPENDED,
            'admin_notes' => $reason,
        ]);

        $this->auditLog('investment.suspended', 'investment', $id,
            ['status' => $currentStatus],
            ['status' => Investment::STATUS_SUSPENDED, 'admin_notes' => $reason]);

        $this->logger->info('investment_suspended', ['message' => "Admin " . $adminId . " suspended investment #{$id}"]);

        $this->response->json(['success' => true, 'message' => 'سرمایه‌گذاری تعلیق شد.']);
    }

    /**
     * گزارش توانگری و حلالیت سیستم سرمایه‌گذاری (AJAX / GET)
     */
    public function solvencyReport(): void
    {
        $report = $this->investmentService->getSolvencyReport();

        // FIX-X79: خروجی JSON خام در صفحه ادمین با نمای HTML جایگزین شد.
        // برای مصرف برنامه‌نویسی، ?format=json همان گزارش ساختاریافته را می‌دهد.
        if ($this->request->str('format') === 'json') {
            $this->response->json($report, 200);
            return;
        }

        view('admin.investment.solvency', [
            'report' => $report,
            'pageTitle' => 'گزارش انحلال‌پذیری'
        ]);
    }
}