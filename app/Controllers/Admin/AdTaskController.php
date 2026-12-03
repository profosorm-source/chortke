<?php

namespace App\Controllers\Admin;

use App\Models\Ads;
use App\Services\CustomTask\AdminCustomTaskService;
use App\Contracts\WalletServiceInterface;
use App\Services\Search\SearchOrchestrator;
use App\Controllers\Admin\BaseAdminController;

class AdTaskController extends BaseAdminController
{
    private AdminCustomTaskService $customTaskService;
    private Ads $adsModel;

    public function __construct(
        AdminCustomTaskService $customTaskService,
        Ads $adsModel,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->customTaskService = $customTaskService;
        $this->adsModel = $adsModel;
    }

    /**
     * لیست وظایف
     */
    public function index(): string
    {
        $filters = [
            'status' => $this->request->str('status', ''),
            'task_type' => $this->request->str('task_type', ''),
            // 🛡️ FIX-BEHAV1-05 (A2-N2): شاخهٔ جستجوی index تسک‌های سفارشی،
            // برخلاف شاخهٔ بدون‌جستجو (adminList با type='custom_task' هاردکد)،
            // هیچ قید a.type نمی‌گذاشت ⇒ جستجو، تسک‌های اجتماعی/سئو/بنر را هم
            // به لیستِ «تسک سفارشی» ادمین می‌آورد. هم‌الگوی سه صداکنندهٔ دیگرِ
            // searchAdminTasks (SeoController/SeoTaskApiController با
            // type='seo' و AdminAdsController با type خودش).
            'type' => 'custom_task',
        ];

        // 🛡️ FIX-M22-MED (N6/D3-N11): جستجو داخل $filters ادغام شد — ویو $filters['search']
        // می‌خواند و کنترلر جداگانه پاس می‌داد؛ پس از فیلتر، جعبهٔ جستجو مقدارش را از دست می‌داد.
        $search = trim($this->request->str('search', ''));
        $filters['search'] = $search;
        $page = \max(1, $this->request->int('page', 1));
        $limit = 30;
        $offset = ($page - 1) * $limit;

        // استفاده از SearchOrchestrator برای جستجو
        if (!empty($search)) {
            $result = $this->adsModel->searchAdminTasks($search, $filters, $limit, $offset);
            $tasks = $result['items'] ?? [];
            $total = $result['total'] ?? 0;
        } else {
            // 🛡️ FIX-M22-MED (N6): فیلتر «نوع تسک» تا مدل هم عبور داده می‌شود —
            // قبلاً ساخته می‌شد و اینجا دور ریخته می‌شد (انتخاب مدیر بی‌اثر بود).
            $tasks = $this->adsModel->adminList('custom_task', $filters['status'], $limit, $offset, $filters['task_type'] ?: null);
            $total = $this->adsModel->adminCount('custom_task', $filters['status'], $filters['task_type'] ?: null);
        }

        return view('admin.custom-tasks.index', [
            'tasks' => $tasks,
            'total' => $total,
            'page' => $page,
            'pages' => \ceil($total / $limit),
            'filters' => $filters,
            'search' => $search,
            'statusLabels' => $this->adsModel->statusLabels(),
            'statusClasses' => $this->adsModel->statusClasses(),
            'taskTypes' => $this->adsModel->taskTypes(),
        ]);
    }

    /**
     * جزئیات وظیفه
     */
    public function show(): string
    {
        $taskId = (int) $this->request->param('id');
        // 🧹 FIX-COSMET-15 (A2-N3/متوسط): صفحهٔ submissions از query string — جدول
        // قبلاً سقف ۳۰ بدون pager داشت (سرستون «(۳۰)» در ویو).
        $page = min(500, max(1, $this->request->int('page', 1)));
        $details = $this->customTaskService->getTaskDetailsForAdmin($taskId, $page, 30);

        if (!$details) {
            \http_response_code(404);
            include __DIR__ . '/../../../views/errors/404.php';
            exit;
        }

        return view('admin.custom-tasks.show', [
            'task' => $details['task'],
            'submissions' => $details['submissions'],
            'statusLabels' => $this->adsModel->statusLabels(),
            'submissionStatusLabels' => $this->adsModel->submissionStatusLabels(),
            // FIX-V22-02 (PHPStan sweep — بقایای cbcd885): کست امن mixed→int با int_value
            'page' => int_value($details['page'] ?? 1, 1),
            'totalPages' => int_value($details['totalPages'] ?? 1, 1),
            'totalSubmissions' => int_value($details['totalSubmissions'] ?? 0, 0),
        ]);
    }

    /**
     * تأیید/رد وظیفه (Ajax)
     */
    public function approve(): void
    {
        $decodedBody = json_decode((file_get_contents('php://input') ?: ''), true);
        $body = is_array($decodedBody) ? $decodedBody : [];

        // 📜 قرارداد واحد ورودی (RULES §۱۸)
        $request = new \App\Validators\Requests\ModerateCustomTaskRequest($body);
        if (!$request->validate()) {
            $errors = $request->errors();
            $firstValue = reset($errors);
            $firstError = is_array($firstValue) ? reset($firstValue) : $firstValue;
            $this->response->json(['success' => false, 'message' => is_string($firstError) && $firstError !== '' ? $firstError : 'تصمیم نامعتبر.', 'errors' => $errors], 422);
            return;
        }
        $validated = $request->safeValidated();
        $taskId = int_value($validated['task_id'] ?? 0);
        $decision = str_value($validated['decision'] ?? '');
        $reason = is_string($validated['reason'] ?? null) ? $validated['reason'] : null;

        if ($decision === 'approve') {
            $result = $this->customTaskService->approveTask($taskId, (int)$this->userId());

            // 🛡️ FIX-M22-MED (D2-N12): لاگ فعالیت فقط پس از موفقیت — قبلاً بی‌درنگ
            // بعد از سرویس ثبت می‌شد؛ شکست سرویس هم ردیف audit «تأیید» می‌ساخت.
            if (!empty($result['success'])) {
                $this->logger->activity('custom_task.approve', 'تأیید وظیفه', user_id(), ['task_id' => $taskId]);
            }
            $this->response->json($result, $result['success'] ? 200 : 422);

        } else {
            $reasonStr = $reason !== null ? str_value($reason) : null;
            $result = $this->customTaskService->rejectTask($taskId, (int)$this->userId(), $reasonStr);

            if (!empty($result['success'])) { // 🛡️ FIX-M22-MED (D2-N12): لاگ فقط پس از موفقیت
                $this->logger->activity('custom_task.reject', 'رد وظیفه', user_id(), ['task_id' => $taskId, 'reason' => $reason]);
            }
            $this->response->json($result, $result['success'] ? 200 : 422);
        }
    }

    // 🧹 FIX-M22-MED (T22-11/D3-N8): analytics() حذف شد — روت نداشت، ویوی یتیم
    // (admin/custom-tasks/analytics.php) در همین بچ حذف شد و سرویسِ
    // getAdminAnalytics هم حذف شد. صفحهٔ زندهٔ آنالیتیکس /admin/analytics/custom-tasks
    // است که با متریک‌های واقعی بازسازی شد (N7).

    /**
     * آمار و گزارش
     */
    public function stats(): void
    {
        // 🧭 FIX-X205 (راند ۵۵ — تعمیم کلاسِ باگ X202 به پنل ادمین): مرورگر → لیست تسک‌های سفارشی؛ AJAX → JSON
        if (!is_ajax()) {
            redirect(url('/admin/custom-tasks'));
        }

        $result = $this->customTaskService->getAdminStats();
        $this->response->json($result);
    }
}
