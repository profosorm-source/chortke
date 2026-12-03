<?php

namespace App\Controllers\Admin;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketCategory;
use App\Services\TicketService;
use App\Services\Search\SearchOrchestrator;
use App\Policies\RateLimitPolicy;
use App\Controllers\Admin\BaseAdminController;

class TicketController extends BaseAdminController
{
    // L-04: این کنترلر به نقش support مجاز است؛ گیت ورود = ناحیهٔ ادمین، و عملیات با authorizeById('tickets.*') ریزدانه محدود می‌شود.
    protected function enforceAdminAccess(): void
    {
        $this->requireAdminArea();
    }

    private TicketService $ticketService;
    private SearchOrchestrator $searchService;
    
    public function __construct(
        \App\Services\TicketService $ticketService,
        SearchOrchestrator $searchService, ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->ticketService = $ticketService;
        $this->searchService = $searchService;
    }
    
    /**
     * لیست تیکت‌ها
     */
    public function index(): void
    {
        // 🛡️ FIX-S30-08 (R74): show/reply/changeStatus با «انتساب یا tickets.view_all»
        // محافظت شده بودند اما index بدون گیت، همهٔ تیکت‌ها (موضوع/پیش‌نمایش پیام/
        // کاربر) را به هر کاربر ناحیهٔ ادمین نشان می‌داد. بدون tickets.view_all فقط
        // تیکت‌های منتسب به خودِ ادمین فهرست می‌شود (همان قاعدهٔ HIGH-01/FIX-X85).
        $adminId = $this->requireAdminId();
        try {
            $canViewAll = (bool) $this->policyService->authorizeById('tickets.view_all', $adminId);
        } catch (\Throwable) {
            $canViewAll = false; // Fail-Closed
        }

        $filters = [
            'status' => $this->request->get('status', ''),
            'priority' => $this->request->get('priority', ''),
            'category_id' => $this->request->get('category_id', ''),
            'assigned_to' => $this->request->get('assigned_to', '')
        ];

        if (!$canViewAll) {
            $filters['assigned_to'] = (string) $adminId;
        }
        
        $search = trim(str_value($this->request->get('search') ?? ''));
        $page = max(1, $this->request->int('page', 1));
        $perPage = 20;
        $offset = ($page - 1) * $perPage;
        
        // استفاده از TicketService برای دریافت تیکت‌ها
        if (!empty($search)) {
            $result = $this->searchService->searchTickets($search, $filters, $perPage, $offset);
            $tickets = is_array($result['items'] ?? null) ? $result['items'] : []; // 🛡️ FIX-PS-C2
            $total = int_value($result['total'] ?? 0);
        } else {
            $result = $this->ticketService->listForAdmin($filters, $page, $perPage);
            $tickets = is_array($result['tickets'] ?? null) ? $result['tickets'] : []; // 🛡️ FIX-PS-C2
            $total = int_value($result['total'] ?? 0);
        }

        $totalPages = ceil($total / $perPage);
        
        // آمار از Service
        $stats = $this->ticketService->getStats();
        
        // دسته‌بندی‌ها از Service — 🛡️ FIX-S30-18 (R77): ادمین همهٔ دسته‌ها را
        // می‌بیند (حتی غیرفعال)؛ فیلتر «فقط فعال» مخصوص فرم کاربر/API است.
        $categories = $this->ticketService->getCategories(false);
        
        // FIX-18Q (P3-20): سطر قبلی «$total = (int)\ceil($total / $perPage);» تعداد ردیف را
        // با تعداد صفحات بازنویسی می‌کرد و KPI «مجموع تیکت» ویو عدد صفحات را نشان می‌داد.
        // Pager متغیر جداگانهٔ خودش را دارد ($totalPages در :60 بالا)؛ $total تعداد ردیف می‌ماند.

        // FIX-X117: مصرف بوست تیکت — تیکت‌های بوست‌دارِ باز به صدر صف ادمین
        [$tickets, $boostedUserIds] = boost_queue_order($tickets, 'ticket', 'user_id', 'status', ['open', 'pending', 'replied']);

        // FIX-X125: سنجش SLA — «دقیقهٔ باقی‌ماندهٔ وعدهٔ بوست» روی هر ردیف بازِ بوست‌دار
        // (فقط تیکت‌هایی که هنوز اولین پاسخ ادمین را ندارند؛ بعد از پاسخ، عدد واقعی نمایش داده می‌شود)
        foreach ($tickets as $t) {
            $t->sla_promised_minutes = null;
            $t->sla_remaining_minutes = null;
            $t->sla_first_response_minutes = null;
            if (!is_object($t)) { continue; }
            $meta = json_decode((string) ($t->metadata ?? ''), true);
            if (!is_array($meta)) { continue; }
            $promised = (int) ($meta['boost']['promised_minutes'] ?? 0);
            if ($promised <= 0) { continue; }
            $t->sla_promised_minutes = $promised;
            if (isset($meta['first_admin_response_at'])) {
                $t->sla_first_response_minutes = (int) ($meta['first_admin_response_minutes'] ?? -1);
                continue;
            }
            $status = str_value($t->status ?? '');
            if (!in_array($status, ['open', 'pending', 'replied'], true)) { continue; }
            $createdAt = str_value($t->created_at ?? '');
            $ts = $createdAt !== '' ? strtotime($createdAt) : false;
            if ($ts === false) { continue; }
            $elapsed = max(0, (int) floor((time() - $ts) / 60));
            $t->sla_remaining_minutes = $promised - $elapsed;
        }

        view('admin/tickets/index', [
            'tickets' => $tickets,
            'stats' => $stats,
            'categories' => $categories,
            'filters' => $filters,
            'search' => $search,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'boostedUserIds' => $boostedUserIds // FIX-X117
        ]);
    }
    
    /**
     * نمایش تیکت
     */
    public function show(int $id): void
    {
        $ticket = $this->ticketService->getById($id);
        
        if (!$ticket) {
            $this->session->setFlash('error', 'تیکت یافت نشد.');
            redirect('/admin/tickets');
        }

        // 🛡️ HIGH-01: جلوگیری از دسترسی ادمین‌های عادی به تیکت‌های غیرمنتسب به خودشان یا فاقد انتساب (Fail-Closed)
        $adminId = $this->requireAdminId();
        $isAssignedToMe = ($ticket->assigned_to !== null && (int)$ticket->assigned_to === $adminId);
        if (!$isAssignedToMe) {
            try {
                $hasPermission = (bool) $this->policyService->authorizeById('tickets.view_all', $adminId);
            } catch (\Throwable $e) {
                $hasPermission = false; // Fail-Closed
            }
            if (!$hasPermission) {
                $this->logger->warning('unauthorized_ticket_access_attempt', [
                    'admin_id' => $adminId,
                    'ticket_id' => $id,
                    'ip' => $this->request->ip()
                ]);
                $this->session->setFlash('error', 'شما دسترسی مشاهده این تیکت را ندارید.');
                redirect('/admin/tickets');
            }
        }
        
        $messages = $this->ticketService->getMessages($id);
        
        // علامت‌گذاری به عنوان خوانده شده
        $this->ticketService->markAsRead($id, true);
        
        // 🛡️ FIX-T30-18: مسیر /admin/tickets/assign در هیچ ویویی ارجاع نداشت —
        // فرم ارجاع با فهرست ادمین‌ها به ویوی show اضافه می‌شود.
        $admins = [];
        try {
            if ($this->policyService->authorizeById('tickets.assign', $this->requireAdminId())) {
                $admins = $this->ticketService->getAdminUsersForAssignment();
            }
        } catch (\Throwable $e) {
            $admins = [];
        }

        view('admin/tickets/show', [
            'ticket' => $ticket,
            'messages' => $messages,
            'assignableAdmins' => $admins,
        ]);
    }
    
    public function reply(): void
    {
        // CORE-036: CSRF Protection
        $this->validateCsrf();

        $data = $this->request->json();
        $ticketId = int_value($data['ticket_id'] ?? 0);
        
        $rawMessage = trim(str_value($data['message'] ?? ''));
        if (!$ticketId || empty($rawMessage)) {
            $this->response->json(['success' => false, 'message' => 'ارسال پیام الزامی است.']);
        }

        // 🛡️ CRITICAL-05: کنترل طول داده ورودی بر روی داده خام قبل از ضدعفونی
        if (mb_strlen((string)$rawMessage) > 5000) {
            $this->response->json([
                'success' => false, 
                'message' => 'پیام نباید بیشتر از ۵۰۰۰ کاراکتر باشد'
            ], 422);
        }

        $adminId = $this->requireAdminId();
        
        // 🛡️ HIGH-02: Rate limiting سبک برای ادمین (مثلاً 100 پاسخ در ساعت)
        RateLimitPolicy::enforce('admin_ticket_reply', $adminId, true);

        // 🛡️ HIGH-08: ضدعفونی پیام پاسخ ادمین — 🛡️ FIX-CH33: escape اینجا حذف شد؛
        // مرز کانونی یک‌بار-escape، TicketCommandService::reply است (مسیر کاربر
        // هم از همان می‌گذرد) و view هم با e() خروجی می‌دهد. قبلاً دوبار escape
        // «&» را به «&amp;lt;» تبدیل می‌کرد.
        $message = $rawMessage;

        $ticket = $this->ticketService->getById($ticketId);
        if (!$ticket) {
            $this->response->json([
                'success' => false, 
                'message' => 'تیکت یافت نشد.'
            ], 404);
            return;
        }
        
        // 🛡️ HIGH-03: Prevent admin IDOR by ensuring they own the ticket or have global permissions
        $isAssignedToMe = ($ticket->assigned_to !== null && (int)$ticket->assigned_to === $adminId);
        if (!$isAssignedToMe) {
            try {
                $hasPermission = (bool) $this->policyService->authorizeById('tickets.view_all', $adminId);
            } catch (\Throwable $e) {
                $hasPermission = false;
            }
            if (!$hasPermission) {
                $this->response->json(['success' => false, 'message' => 'شما دسترسی لازم برای پاسخ به این تیکت را ندارید.'], 403);
            }
        }
        
        // 🛡️ FIX-T30-04: کلید idempotency صریح از فرم ادمین (هم‌قرارداد create/مسیر کاربر)
        $idemKey = str_value($data['idempotency_key'] ?? '');
        if ($idemKey !== '' && (mb_strlen($idemKey) < 10 || mb_strlen($idemKey) > 128)) {
            $idemKey = '';
        }

        $result = $this->ticketService->reply(
            $ticketId,
            $this->requireAdminId(),
            $message,
            true, // isAdmin
            [],
            $idemKey !== '' ? $idemKey : null
        );

        if ($result['success'] ?? false) {
            $this->logger->activity('ticket_admin_reply', 
                "ادمین پاسخ داد به تیکت #{$ticketId}", 
                $this->requireAdminId(), 
                ['ticket_id' => $ticketId, 'message_length' => mb_strlen((string)$message)]
            );
            
            // 🛡️ NEW-12: ثبت کامل ردپای حسابرسی ادمین به همراه هش پیام پیام جهت امنیت کامل حسابرسی
            $this->auditLog('ticket_admin_reply', 'ticket', $ticketId, null, [
                'message_length' => mb_strlen((string)$rawMessage),
                'message_hash' => hash('sha256', $rawMessage), // 🛡️ MEDIUM-03: Hash the raw message for integrity verification

                'has_sanitized' => true,
                'ip_address' => $this->request->ip(),
                'user_agent' => substr(str_value($this->request->header('User-Agent') ?? ''), 0, 255)
            ]);
        }
        
        $this->response->json($result);
    }
    
    public function changeStatus(): void
    {
        // CORE-036: CSRF Protection
        $this->validateCsrf();

        $data = $this->request->json();
        $ticketId = int_value($data['id'] ?? 0);
        $status = str_value($data['status'] ?? '');
        
        if (!$ticketId || !$status) {
            $this->response->json(['success' => false, 'message' => 'داده‌های ناقص.']);
        }

        // H-02: Status Whitelist Validation
        if (!in_array($status, \App\Enums\TicketStatus::all(), true)) {
            $this->response->json(['success' => false, 'message' => 'وضعیت نامعتبر است.']);
        }

        $ticket = $this->ticketService->getById($ticketId);
        if (!$ticket) {
            $this->response->json(['success' => false, 'message' => 'تیکت یافت نشد.']);

            return;

        }        
        // 🛡️ CRITICAL-03: Prevent admin IDOR by ensuring they own the ticket or have global permissions
        $adminId = $this->requireAdminId();
        $isAssignedToMe = ($ticket->assigned_to !== null && (int)$ticket->assigned_to === $adminId);
        if (!$isAssignedToMe) {
            try {
                $hasPermission = (bool) $this->policyService->authorizeById('tickets.view_all', $adminId);
            } catch (\Throwable $e) {
                $hasPermission = false;
            }
            if (!$hasPermission) {
                $this->response->json(['success' => false, 'message' => 'شما دسترسی لازم برای تغییر وضعیت این تیکت را ندارید.'], 403);
            }
        }
        
        $oldStatus = $ticket->status;
        
        if ($this->ticketService->updateStatus($ticketId, $status, $this->requireAdminId())) {
            $this->logger->activity('ticket_status_changed', "وضعیت تیکت #{$ticketId} به {$status} تغییر کرد", $this->requireAdminId(), []);
            
            // 🛡️ NEW-12: ثبت کامل ردپای حسابرسی ادمین
            $this->auditLog('ticket_status_changed', 'ticket', $ticketId, 
                ['status' => $oldStatus],
                ['status' => $status]
            );
            
            $this->response->json([
                'success' => true,
                'message' => 'وضعیت تیکت تغییر کرد.'
            ]);
        }
        
        $this->response->json(['success' => false, 'message' => 'خطا در تغییر وضعیت.']);
    }
    
    public function assign(): void
    {
        // CORE-036: CSRF Protection
        $this->validateCsrf();

        // 🛡️ Item 9: بررسی اجازه کاربر جاری برای تخصیص تیکت
        if (!$this->policyService->authorizeById('tickets.assign', $this->requireAdminId())) {
            $this->response->json([
                'success' => false, 
                'message' => 'دسترسی غیرمجاز برای تغییر تخصیص تیکت.'
            ], 403);
        }

        $data = $this->request->json();
        $ticketId = int_value($data['ticket_id'] ?? 0);
        $adminId = int_value($data['admin_id'] ?? 0);

        // 🛡️ LOW-05: اعتبارسنجی دقیق شناسه مدیر و ممانعت از ارجاعات نامعتبر
        // 🛡️ FIX-T30-26: admin_id = ۰ به‌عنوان «لغو ارجاع» پذیرفته می‌شود (قبلاً
        // لغو ارجاع از هیچ مسیری ممکن نبود).
        if (!$ticketId || $adminId < 0) {
            $this->response->json(['success' => false, 'message' => 'شناسه تیکت یا شناسه مدیر نامعتبر است.']);
        }

        $ticket = $this->ticketService->getById($ticketId);
        if (!$ticket) {
            $this->response->json(['success' => false, 'message' => 'تیکت یافت نشد.']);

            return;

        }
        $oldAdminId = (int)($ticket->assigned_to ?? 0);

        // 🛡️ FIX-T30-26: فقط برای ارجاعِ واقعی (نه لغو) ادمین بودن مقصد چک می‌شود
        if ($adminId > 0 && !$this->policyService->isAdminById($adminId)) {
            $this->response->json(['success' => false, 'message' => 'شناسه مدیر نامعتبر است.']);
        }
        
        if ($this->ticketService->assignTo($ticketId, $adminId)) {
            $this->logger->activity('ticket_assigned', "تیکت #{$ticketId} به مدیر {$adminId} تخصیص داده شد", $this->requireAdminId(), []);
            
            // 🛡️ NEW-12: ثبت کامل ردپای حسابرسی ادمین
            $this->auditLog('ticket_assigned', 'ticket', $ticketId, 
                ['assigned_to' => $oldAdminId],
                ['assigned_to' => $adminId]
            );

            $this->response->json([
                'success' => true,
                'message' => 'تیکت تخصیص داده شد.'
            ]);
        }
        
        $this->response->json(['success' => false, 'message' => 'خطا در تخصیص.']);
    }

    /**
     * FIX-X85: دانلود امن پیوست از پنل ادمین — همان قاعدهٔ HIGH-01ِ show():
     * تیکت منتسب به خود ادمین یا مجوز tickets.view_all (Fail-Closed).
     * منطق مسیردهی/سرو فایل مشترک در TicketService (تک-منبع-حقیقت).
     */
    public function downloadAttachment(string $filename): void
    {
        $adminId = $this->requireAdminId();
        $res = $this->ticketService->resolveAttachment($filename);
        if (!$res['ok']) {
            // 🧭 FIX-X205 (راند ۵۵ — تعمیم کلاسِ باگ X202 به پنل ادمین): مرورگر (کلیک روی لینک دانلود) → فلش + لیست تیکت‌ها؛ AJAX → JSON
            if (!is_ajax()) {
                $this->session->setFlash('error', (string)($res['message'] ?? 'فایل پیوست یافت نشد.'));
                $this->response->redirect(url('/admin/tickets'));
                return;
            }
            $this->response->json(['success' => false, 'message' => $res['message']], $res['code']);
            return;
        }
        if (!$this->adminCanAccessTicket($res['ticket'], $adminId)) {
            $this->logger->warning('unauthorized_ticket_attachment_access', [ // 🛡️ FIX-PS-C2: لاگر non-nullable است
                'admin_id' => $adminId,
                'ticket_id' => (int)$res['ticket']->id,
                'ip' => $this->request->ip(),
            ]);
            if (!is_ajax()) {
                // 🧭 FIX-X205: مرورگر → فلش + لیست تیکت‌ها؛ AJAX → JSON ۴۰۳
                $this->session->setFlash('error', 'دسترسی غیرمجاز.');
                $this->response->redirect(url('/admin/tickets'));
                return;
            }
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }
        TicketService::sendAttachmentFile($res['path'], basename($filename));
    }

    /** FIX-X85: قاعدهٔ دسترسی ادمین به تیکت (انتساب یا tickets.view_all) */
    private function adminCanAccessTicket(\stdClass $ticket, int $adminId): bool
    {
        if ($ticket->assigned_to !== null && (int)$ticket->assigned_to === $adminId) {
            return true;
        }
        try {
            return (bool) $this->policyService->authorizeById('tickets.view_all', $adminId);
        } catch (\Throwable $e) {
            return false; // Fail-Closed
        }
    }
}

