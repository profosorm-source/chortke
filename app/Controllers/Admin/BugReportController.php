<?php

namespace App\Controllers\Admin;

use App\Services\TicketService;
use App\Services\UploadService;
use App\Services\Search\SearchOrchestrator;
use App\Controllers\Admin\BaseAdminController;
use App\Policies\RateLimitPolicy;

class BugReportController extends BaseAdminController
{
    // L-04: این کنترلر به نقش support مجاز است؛ گیت ورود = ناحیهٔ ادمین، و عملیات با authorizeById('bug_reports.*') ریزدانه محدود می‌شود.
    protected function enforceAdminAccess(): void
    {
        $this->requireAdminArea();
    }

    private TicketService $ticketService;

    public function __construct(
        TicketService $ticketService,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->ticketService = $ticketService;
    }

    /**
     * لیست گزارش‌ها (مهاجرت یافته به سیستم تیکت یکپارچه)
     */
    public function index(): string
    {
        $adminId = $this->requireAdminId();

        // 🛡️ CRIT-02: بررسی دسترسی مشاهده گزارش‌های باگ
        if (!$this->policyService->authorizeById('bug_reports.view', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $page = max(1, $this->request->int('page', 1));
        $perPage = 20;
        $offset = ($page - 1) * $perPage;

        $search = trim(str_value($this->request->get('search') ?? ''));

        $filters = [];
        foreach (['status', 'priority', 'category', 'date_from', 'date_to'] as $key) {
            $val = $this->request->get($key);
            if ($val !== null && $val !== '') {
                $filters[$key] = $val;
            }
        }

        if (!empty($search)) {
            $filters['search'] = $search;
        }
        $reports = $this->ticketService->getAdminBugReports($filters, $page, $perPage);
        $total = $this->ticketService->countAdminBugReports($filters);

        $totalPages = (int)\ceil($total / $perPage);
        $stats = $this->ticketService->getAdminBugStats();
        $categoryStats = []; // Simplified representation

        return view('admin.bug-reports.index', [
            'reports' => $reports,
            'stats' => $stats,
            'categoryStats' => $categoryStats,
            'filters' => $filters,
            'search' => $search,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
        ]);
    }

    /**
     * جزئیات گزارش
     */
    public function show(): string
    {
        $adminId = $this->requireAdminId();

        // 🛡️ CRIT-02: بررسی دسترسی مشاهده گزارش‌های باگ
        if (!$this->policyService->authorizeById('bug_reports.view', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $id = $this->request->int('id');

        $report = $this->ticketService->findBugReport($id);
        if (!$report) {
            $this->session->setFlash('error', 'گزارش یافت نشد');
            return redirect(url('/admin/bug-reports'));
        }

        $comments = $this->ticketService->getBugReportComments($id, true); // 🛡️ FIX-S30-27 (R77): ادمین یادداشت داخلی را هم می‌بیند

        return view('admin.bug-reports.show', [
            'report' => $report,
            'comments' => $comments,
        ]);
    }

    /**
     * تغییر وضعیت (AJAX)
     */
    public function updateStatus(): void
    {
        $this->validateCsrf();

        // 🛡️ HIGH-11: بررسی دسترسی اختصاصی جهت تغییر وضعیت گزارش‌های باگ
        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('bug_reports.update_status', $adminId)) {
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }

        $id = $this->request->int('id');
        $data = $this->request->json() ?? [];

        $status = $data['status'] ?? '';
        if (!in_array($status, \App\Enums\TicketStatus::all(), true)) {
            $this->response->json(['success' => false, 'message' => 'وضعیت نامعتبر است.'], 422);
            return;
        }

        // 🛡️ MED-06: تایید اصالت گزارش باگ قبل از هرگونه تغییر
        $oldReport = $this->ticketService->findBugReport($id);
        if (!$oldReport) {
            $this->response->json(['success' => false, 'message' => 'گزارش یافت نشد.'], 404);
            return;
        }
        $oldStatus = $oldReport->status;

        // 🛡️ FIX-H16: آپدیت باید در جدول bug_reports بنشیند؛ updateStatus قدیمی
        // روی tickets می‌نوشت → وضعیت گزارش ذخیره نمی‌شد و تیکتِ هم‌شناسه خراب می‌شد.
        $ok = $this->ticketService->updateBugReportStatus($id, $status, $adminId);
        if ($ok) {
            $this->auditLog('bug_report_status_changed', 'bug_report', $id, ['status' => $oldStatus], ['status' => $status]);
        }

        $this->response->json(['success' => $ok]);
    }

    /**
     * تغییر اولویت (AJAX)
     */
    public function updatePriority(): void
    {
        $this->validateCsrf();

        // 🛡️ HIGH-11: بررسی دسترسی اختصاصی جهت تغییر اولویت گزارش‌های باگ
        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('bug_reports.update_priority', $adminId)) {
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }

        $id = $this->request->int('id');
        $data = $this->request->json() ?? [];

        $priority = $data['priority'] ?? '';
        // 🛡️ FIX-T30-11: «critical» در enum جدول و فرم ادمین موجود است ولی ولیدیشن
        // آن را رد می‌کرد — هم‌تراز با enum: low/normal/high/urgent/critical
        if (!in_array($priority, ['low', 'normal', 'high', 'urgent', 'critical'], true)) {
            $this->response->json(['success' => false, 'message' => 'اولویت نامعتبر است.'], 422);
            return;
        }

        // 🛡️ MED-06: تایید اصالت گزارش باگ قبل از هرگونه تغییر
        $oldReport = $this->ticketService->findBugReport($id);
        if (!$oldReport) {
            $this->response->json(['success' => false, 'message' => 'گزارش یافت نشد.'], 404);
            return;
        }
        $oldPriority = $oldReport->priority;

        // 🛡️ FIX-H16: هم‌خوان با updateBugReportStatus — مقصد درست bug_reports است
        $ok = $this->ticketService->updateBugReportPriority($id, $priority, $adminId);
        if ($ok) {
            $this->auditLog('bug_report_priority_changed', 'bug_report', $id, ['priority' => $oldPriority], ['priority' => $priority]);
        }

        $this->response->json(['success' => $ok]);
    }

    /**
     * افزودن کامنت ادمین (AJAX)
     */
    public function addComment(): void
    {
        $this->validateCsrf();

        $adminId = $this->requireAdminId();

        // 🛡️ CRIT-02: بررسی دسترسی ادمین — 🛡️ FIX-S30-26 (R77): کامنت‌گذاری
        // مجوز ریزدانهٔ bug_reports.comment می‌خواهد (قبلاً فقط view کافی بود و
        // نقش فقط‌مشاهده می‌توانست روی گزارش بنویسد).
        if (!$this->policyService->authorizeById('bug_reports.comment', $adminId)) {
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }

        $id = $this->request->int('id');

        // 🛡️ MED-06: تایید وجود و اصالت گزارش باگ
        $report = $this->ticketService->findBugReport($id);
        if (!$report) {
            $this->response->json(['success' => false, 'message' => 'گزارش یافت نشد.'], 404);
            return;
        }

        // 🛡️ MED-06: ممانعت از ثبت کامنت جدید و بازگشایی خودکار تیکت در صورت بسته بودن گزارش
        if ($report->status === 'closed') {
            $this->response->json(['success' => false, 'message' => 'امکان ثبت کامنت روی گزارش بسته شده وجود ندارد.'], 400);
            return;
        }

        // 🛡️ HIGH-01: Rate limiting سبک برای ادمین در پاسخ به گزارش باگ
        RateLimitPolicy::enforce('admin_bugreport_reply', $adminId, true);

        $data = $this->request->json() ?? [];
        if (empty($data)) {
            $data = $this->request->all();
        }

        // 🛡️ CRIT-03 → 🛡️ FIX-T30-09: ذخیرهٔ خام (قرارداد واحد FIX-CH33) — هر دو ویو
        // کامنت را با e() چاپ می‌کنند؛ escape در ذخیره = دوبار-escape.
        $comment = trim(str_value($data['comment'] ?? ''));
        if ($comment === '') {
            $this->response->json(['success' => false, 'message' => 'متن کامنت الزامی است'], 422);
            return;
        }

        // 🛡️ FIX-S30-01 (R74): مقصد درست bug_report_comments است — reply() تیکت،
        // پیام را در ticket_messagesِ تیکتِ هم‌شناسه می‌نوشت.
        // 🛡️ FIX-S30-27 (R77): یادداشت داخلی — چک‌باکس isInternal ویوی ادمین حالا
        // واقعاً اثر دارد؛ یادداشت داخلی برای کاربر رندر نمی‌شود.
        // 🛡️ FIX-T30-37: نرمال‌سازی بولین — رشتهٔ «false» دیگر true نیست
        $rawInternal = $data['is_internal'] ?? false;
        $isInternal = is_scalar($rawInternal) ? filter_var($rawInternal, FILTER_VALIDATE_BOOLEAN) : false;
        $result = $this->ticketService->addBugReportComment($id, $adminId, $comment, true, $isInternal);
        if ($result['success'] ?? false) {
            $this->auditLog('bug_report_admin_comment', 'bug_report', $id, null, [
                'comment_length' => mb_strlen((string)$comment),
                'has_sanitized' => true
            ]);
        }

        $this->response->json($result);
    }

    /**
     * 🛡️ FIX-S30-26 (R77): toggle واقعی is_suspicious — قبلاً بدون هیچ کاری
     * «موفق» برمی‌گرداند (پاسخ کاذب). مجوز: bug_reports.update_priority (ترایج).
     */
    public function toggleSuspicious(): void
    {
        $this->validateCsrf();

        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('bug_reports.update_priority', $adminId)) {
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }

        $id = $this->request->int('id');
        $report = $this->ticketService->findBugReport($id);
        if (!$report) {
            $this->response->json(['success' => false, 'message' => 'گزارش یافت نشد.'], 404);
            return;
        }

        $oldState = (int)($report->is_suspicious ?? 0);
        $newState = $oldState === 1 ? 0 : 1;
        $result = $this->ticketService->setBugReportSuspicious($id, $newState);
        if ($result['success'] ?? false) {
            $this->auditLog('bug_report_suspicious_toggled', 'bug_report', $id,
                ['is_suspicious' => $oldState],
                ['is_suspicious' => $newState]);
        }

        $this->response->json($result);
    }

    /**
     * بستن تیکت (به جای حذف نرم)
     */
    public function delete(): void
    {
        $this->validateCsrf();

        // 🛡️ CRIT-02: بررسی دسترسی ادمین — 🛡️ FIX-S30-26 (R77): بستن گزارش
        // مجوز update_status می‌خواهد (عمل نوشتن، نه فقط مشاهده).
        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('bug_reports.update_status', $adminId)) {
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }

        $id = $this->request->int('id');

        // 🛡️ MED-06: تایید اصالت گزارش باگ
        $oldReport = $this->ticketService->findBugReport($id);
        if (!$oldReport) {
            $this->response->json(['success' => false, 'message' => 'گزارش یافت نشد.'], 404);
            return;
        }
        $oldStatus = $oldReport->status;

        // 🛡️ FIX-S30-01 (R74): بستن گزارش = UPDATE bug_reports — close() تیکت،
        // تیکتِ هم‌شناسهٔ کاربر دیگری را می‌بست و خودِ گزارش دست‌نخورده می‌ماند.
        $result = $this->ticketService->closeBugReport($id, $adminId);
        if ($result['success'] ?? false) {
            $this->auditLog('bug_report_closed', 'bug_report', $id, ['status' => $oldStatus], ['status' => 'closed']);
        }

        $this->response->json($result);
    }
}

