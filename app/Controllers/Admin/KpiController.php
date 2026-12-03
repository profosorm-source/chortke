<?php

namespace App\Controllers\Admin;

use App\Services\Analytics\AnalyticsService;
use App\Services\ExportService;
use App\Controllers\Admin\BaseAdminController;

class KpiController extends BaseAdminController
{
    private ExportService $exportService;

    private AnalyticsService $analyticsService;

    /** X374 (راند ۹۳) — لجر KPI وب‌هوک S2S (اختیاری؛ lazy-resolve در سروِ تب) */
    private ?\App\Models\S2sHookEvent $s2sHookEvents;

    public function __construct(
        \App\Services\ExportService $exportService,
        AnalyticsService $analyticsService, ?\App\Contracts\LoggerInterface $logger = null,
        // X374 (راند ۹۳): دامنهٔ KPI برای S2S — اختیاری تا سازنده‌های موجود نشکنند
        ?\App\Models\S2sHookEvent $s2sHookEvents = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->exportService = $exportService;
        $this->analyticsService = $analyticsService;
        $this->s2sHookEvents = $s2sHookEvents;
    }

    /**
     * داشبورد KPI اصلی
     */
    public function index(): string
    {
        // X374 (راند ۹۳): صفحهٔ KPI شبکه‌های تبلیغاتی (S2S) به‌صورت تبِ ?tab=s2s
        // زیر همین روت موجود /admin/kpi سوار می‌شود — بدون هیچ تغییری در فایل‌های
        // روت (مالکیت مجری 93-b)؛ الگوی قبلی مالی/کاربران (روت‌های صریح) جایی
        // برای /admin/kpi/s2s ندارد و افزودن روت از حیطهٔ مالکیت این راند بیرون است.
        if (str_value($this->request->get('tab', '')) === 's2s') {
            return $this->s2sTab();
        }

        $userStats = $this->analyticsService->getUserMetrics();
        $financialStats = $this->analyticsService->getTransactionMetrics();
        $taskStats = $this->analyticsService->getTaskMetrics();
        $ticketStats = $this->analyticsService->getTicketStats();
        $fraudStats = $this->analyticsService->getFraudStats();
        $churnRate = $this->analyticsService->getChurnRate();
        $conversionRate = $this->analyticsService->getConversionRate();

        return view('admin.kpi.index', [
            'userStats' => $userStats,
            'financialStats' => $financialStats,
            'taskStats' => $taskStats,
            'ticketStats' => $ticketStats,
            'fraudStats' => $fraudStats,
            'churnRate' => $churnRate,
            'conversionRate' => $conversionRate,
        ]);
    }

    /**
     * X374 (راند ۹۳) — تب «شبکه‌های تبلیغاتی (S2S)» زیر /admin/kpi?tab=s2s.
     * داده‌ها از لجر s2s_hook_events می‌آید؛ شکستِ خواندن (مثلاً پیش از اجرای
     * مایگریشن) صفحه را با حالت خالی رندر می‌کند، نه ۵۰۰.
     */
    private function s2sTab(): string
    {
        $days = max(1, min(365, $this->request->int('days', 30)));

        try {
            $model = $this->s2sHookEvents ?? \Core\Container::getInstance()->make(\App\Models\S2sHookEvent::class);
            $data = [
                'days'    => $days,
                'overall' => $model->overallStats($days),
                'networks' => $model->networkStats($days),
                'recent'  => $model->recent(50),
            ];
        } catch (\Throwable $e) {
            $this->logger->error('kpi.s2s_tab.failed', ['error' => $e->getMessage()]);
            $data = [
                'days'    => $days,
                'overall' => [
                    'attempts' => 0, 'credited' => 0, 'replays' => 0, 'rejected' => 0,
                    'acceptance_rate' => 0.0, 'top_reject_reason' => null, 'payouts' => [],
                ],
                'networks' => [],
                'recent'  => [],
            ];
        }

        return view('admin.kpi.s2s', $data);
    }

    /**
     * داده‌های نمودار (AJAX)
     */
    public function chartData(): void
    {
        // 🧭 FIX-X205 (راند ۵۵ — تعمیم کلاسِ باگ X202 به پنل ادمین): مرورگر به‌جای JSON خام → داشبورد KPI؛ کلاینت AJAX/API → قرارداد JSON دست‌نخورده
        if (!is_ajax()) {
            redirect(url('/admin/kpi'));
        }
        $type = $this->request->get('type') ?: 'revenue';
        // 🛡️ FIX-S31-37b: کف و سقف برای days — قبلاً فقط max 365 بود و مقدار ۰/
        // منفی از پارامتر ورودی عبور می‌کرد (DATE_SUB منفی/بی‌اثر می‌شد)؛ اکنون
        // min 1 و max 90 (بزرگ‌ترین پنجرهٔ UI دکمهٔ «سه‌ماه» است).
        $days = \min(90, \max(1, int_value($this->request->int('days', 30))));

        $data = match ($type) {
            'revenue' => $this->analyticsService->getDailyRevenue($days),
            'registrations' => $this->analyticsService->getDailyRegistrations($days),
            'tasks' => $this->analyticsService->getDailyCompletedTasks($days),
            'deposits_withdrawals' => $this->analyticsService->getDailyDepositsWithdrawals($days),
            'platforms' => $this->analyticsService->getTasksByPlatform(),
            'hourly' => $this->analyticsService->getHourlyActivity(\min($days, 30)),
            default => [],
        };

        $this->response->json(['success' => true, 'type' => $type, 'data' => $data]);
    }

    /**
     * جزئیات مالی
     */
    public function financial(): string
    {
        $financialStats = $this->analyticsService->getTransactionMetrics();
        $dailyRevenue = $this->analyticsService->getDailyRevenue(30);
        $dailyDW = $this->analyticsService->getDailyDepositsWithdrawals(30);
        $investmentStats = $this->analyticsService->getInvestmentStats();
        $referralStats = $this->analyticsService->getReferralStats();

        return view('admin.kpi.financial', [
            'financialStats' => $financialStats,
            'dailyRevenue' => $dailyRevenue,
            'dailyDW' => $dailyDW,
            'investmentStats' => $investmentStats,
            'referralStats' => $referralStats,
        ]);
    }

    /**
     * جزئیات کاربران
     */
    public function users(): string
    {
        $userStats = $this->analyticsService->getUserMetrics();
        $dailyReg = $this->analyticsService->getDailyRegistrations(30);
        $topUsers = $this->analyticsService->getTopUsers(20);
        $lotteryStats = $this->analyticsService->getLotteryStats();

        return view('admin.kpi.users', [
            'userStats' => $userStats,
            'dailyReg' => $dailyReg,
            'topUsers' => $topUsers,
            'lotteryStats' => $lotteryStats,
        ]);
    }

    /**
     * خروجی CSV کاربران
     * FIX-R36-W3 (F-A15-10): خروجی KPI به مسیرِ streaming منتقل شد — قبلاً
     * prepareUsersExport کل جدول را در حافظه می‌ساخت (getUsers بدون LIMIT) و
     * بعد exportCsv می‌رفت؛ ریسک memory blow-up با رشد users. مسیرِ stream
     * (unbuffered statement + فرمول-امن + mask PII) همان که AdminExportController
     * استفاده می‌کند — کلیدهای فیلتر هم به قرارداد مسیر stream (from/to) نگاشت شد.
     */
    public function exportUsers(): void
    {
                $filters = [
            'from' => $this->request->get('date_from'),
            'to' => $this->request->get('date_to'),
        ];

        $this->exportService->exportUsers($filters);
    }

    /**
     * خروجی CSV تراکنش‌ها
     * FIX-R36-W3 (F-A15-10): منتقل‌شده به مسیر streaming (exportTransactionsStream —
     * unbuffered + فرمول-امن) با نگاشتِ فیلترها به قرارداد from/to/type/status.
     */
    public function exportTransactions(): void
    {
                $filters = [
            'from' => $this->request->get('date_from'),
            'to' => $this->request->get('date_to'),
            'type' => $this->request->get('type'),
            'status' => $this->request->get('status'),
        ];

        $this->exportService->exportTransactionsStream($filters);
    }

    /**
     * خروجی JSON خلاصه
     *
     * 🛡️ FIX-S31-37a: این خروجی بدون هیچ گیت/سقفی/ردپایی بود — برخلاف
     * خروجی‌های CSV که authorizeExport + rate-limit ۵/ساعت + رکورد audit
     * دارند (الگوی ExportService::authorizeExport و AuditTrailController).
     * اکنون: (۱) بررسی مجوز kpi.export (لایهٔ دوم پس از AdminPermissionGuard
     * روت — deny-by-default)، (۲) سقف ۵ خروجی در ساعت per-admin با
     * RateLimiter::attempt (واحد decay = دقیقه؛ کلید kpi_export:{adminId})،
     * (۳) رکورد حسابرسی با رویداد admin.kpi.export پیش از ارسال فایل
     * (exportJson با exit جریان را قطع می‌کند).
     */
    public function exportSummary(): void
    {
        // 🛡️ FIX-S31-37a — گیت‌ها بیرون از try: پاسخ‌های abort (۴۰۳/۴۲۹) از
        // HttpResponseException عبور می‌کنند و نباید به error-handler بیفتند.
        $adminId = (int)(user_id() ?? 0);
        if ($adminId <= 0 || !$this->policyService->authorizeById('kpi.export', $adminId)) {
            $this->response->error('دسترسی غیرمجاز برای خروجی KPI', [], 403);
        }

        try {
            // 🛡️ FIX-S31-37a — سقف ۵ خروجی در ساعت (۵ تلاش، پنجرهٔ ۶۰ دقیقه)
            $limiter = \Core\Container::getInstance()->make(\Core\RateLimiter::class);
            if (!$limiter->attempt('kpi_export:' . $adminId, 5, 60)) {
                $this->response->error('سقف خروجی KPI در ساعت (۵ بار) تکمیل شده است؛ لطفاً کمی بعد تلاش کنید.', [], 429);
            }

            $summary = $this->analyticsService->getDashboardSummary();

            // 🛡️ FIX-S31-37a — ردپای حسابرسی خروجی (پیش از exportJson چون آن متد exit می‌کند)
            $this->auditTrail->record(
                'admin.kpi.export',
                null,
                ['type' => 'kpi_summary', 'admin_id' => $adminId],
                $adminId
            );

            $this->exportService->exportJson($summary, 'kpi_summary');
        } catch (\Core\Exceptions\HttpResponseException $e) {
            // خروجی/abort خودش جریان را از همین مسیر قطع می‌کند — خطا نیست
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('kpi.export_summary.failed', [
                'channel' => 'admin_kpi',
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $this->session->setFlash('error', 'خطا در ایجاد خروجی');
            redirect('/admin/kpi');
        }
    }
}