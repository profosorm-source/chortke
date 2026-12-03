<?php

namespace App\Controllers\Admin;

use App\Services\ContactService;
use App\Controllers\Admin\BaseAdminController;

/**
 * 🛡️ FIX-S30-10 (R75): صندوق ادمین پیام‌های «تماس با ما» — تاکنون متن پیام
 * مشتری فقط با دسترسی مستقیم DB قابل خواندن بود (route/controller/view ادمین
 * وجود نداشت و getPendingMessages/markAsProcessed بی‌مصرف بودند).
 * گیت: contact_messages.view (RBAC — deny-by-default، الگوی BugReportController).
 */
class ContactController extends BaseAdminController
{
    // L-04: نقش support هم مجاز است؛ عملیات با authorizeById('contact_messages.view') ریزدانه محدود می‌شود.
    protected function enforceAdminAccess(): void
    {
        $this->requireAdminArea();
    }

    private ContactService $contactService;

    public function __construct(
        ContactService $contactService,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->contactService = $contactService;
    }

    /**
     * صندوق پیام‌ها (لیست + فیلتر خوانده‌شده/نشده + صفحه‌بندی)
     */
    public function index(): string
    {
        $adminId = $this->requireAdminId();

        // 🛡️ CRIT-02: بررسی دسترسی مشاهده صندوق تماس
        if (!$this->policyService->authorizeById('contact_messages.view', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $page = max(1, $this->request->int('page', 1));
        $perPage = 20;

        $isRead = $this->request->get('is_read');
        $filter = null;
        if ($isRead === '0' || $isRead === '1') {
            $filter = ($isRead === '1');
        }

        $inbox = $this->contactService->getInbox($page, $perPage, $filter);
        $messages = $inbox['messages'];
        $total = $inbox['total'];
        $totalPages = (int)\ceil($total / $perPage);

        return view('admin.contact-messages.index', [
            'messages'   => $messages,
            'total'      => $total,
            'page'       => $page,
            'totalPages' => $totalPages,
            'is_read'    => $isRead,
        ]);
    }

    /**
     * مشاهدهٔ پیام (باز کردن = خوانده‌شده — پرچم is_read)
     */
    public function show(): string
    {
        $adminId = $this->requireAdminId();

        if (!$this->policyService->authorizeById('contact_messages.view', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $id = $this->request->int('id');

        $message = $this->contactService->getMessage($id);
        if (!$message) {
            $this->session->setFlash('error', 'پیام یافت نشد.');
            return redirect(url('/admin/contact-messages'));
        }

        // باز کردن پیام = علامت خوانده‌شده (markAsProcessed مدل — معادل schema واقعی)
        // 🛡️ FIX-T30-32 (تکمیل، بازبینی نهایی): GET دیگر هر بار is_read را بازنویسی
        // نمی‌کند — فقط پیامِ هنوز-نخوانده علامت می‌خورد (idempotent)؛ «نخوانده»
        // ادمین دیگر با رفرش صفحه بی‌اثر نمی‌شود.
        if (empty($message->is_read)) {
            $this->contactService->markProcessed($id);
        }

        return view('admin.contact-messages.show', [
            'message' => $message,
        ]);
    }

    // ─── 🛡️ FIX-T30-32 (T30R2): اکشن‌های ادمین — پاسخ/نخوانده/حذف نرم ────────
    // الگوی X205: مرورگر → flash + redirect (PRG)؛ AJAX → JSON.
    // گاردها: CSRF (validateCsrf) + مجوز ریزدانهٔ RBAC + idempotency در مدل.

    private function contactActionResponse(string $successMsg, string $errorMsg, bool $ok, int $id, string $fallbackUrl = ''): string
    {
        $url = $fallbackUrl !== '' ? $fallbackUrl : url('/admin/contact-messages/' . $id);
        if (is_ajax()) {
            // الگوی H10/X205: response->json استثنای HttpResponseException شلیک می‌کند
            // و اجرا همین‌جا متوقف می‌شود (مشابه MessageModerationController).
            $this->response->json(['success' => $ok, 'message' => $ok ? $successMsg : $errorMsg], $ok ? 200 : 422);
            return ''; // غیرقابل‌رسید — json() اجرا را متوقف می‌کند
        }
        $this->session->setFlash($ok ? 'success' : 'error', $ok ? $successMsg : $errorMsg);
        return redirect($url);
    }

    /** پاسخ به پیام تماس (ثبت admin_reply + ایمیل به فرستنده) */
    public function reply(): string
    {
        $this->validateCsrf();

        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('contact_messages.reply', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $id = $this->request->int('id');
        $replyText = trim(str_value($this->request->input('reply', '')));

        // 🛡️ FIX-T30-R2 (بازبینی R2-REVIEW-B): حسابرسی اکشن ادمین — الگوی BugReportController
        $old = $this->contactService->getMessage($id);
        $result = $this->contactService->replyToMessage($id, $adminId, $replyText);
        if (!empty($result['success'])) {
            $this->auditLog('contact_message_replied', 'contact_message', $id, [
                'has_reply' => $old !== null && $old->admin_reply !== null,
            ], [
                'admin_id' => $adminId, 'email_sent' => (bool)($result['email_sent'] ?? false),
            ]);
        }

        return $this->contactActionResponse(
            str_value($result['message'] ?? 'پاسخ ثبت شد.'),
            str_value($result['message'] ?? 'خطا در ثبت پاسخ.'),
            (bool)($result['success'] ?? false),
            $id
        );
    }

    /** علامت‌گذاری به‌عنوان خوانده‌نشده — redirect به صندوق (show دوباره خوانده می‌کند) */
    public function markUnread(): string
    {
        $this->validateCsrf();

        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('contact_messages.update', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $id = $this->request->int('id');
        $ok = $this->contactService->markUnread($id);
        if ($ok) {
            // 🛡️ FIX-T30-R2 (بازبینی R2-REVIEW-B): حسابرسی — الگوی BugReportController
            $this->auditLog('contact_message_marked_unread', 'contact_message', $id, ['is_read' => 1], ['is_read' => 0]);
        }

        return $this->contactActionResponse(
            'پیام به‌عنوان خوانده‌نشده علامت‌گذاری شد.',
            'پیام یافت نشد.',
            $ok,
            $id,
            url('/admin/contact-messages') // ← show با باز شدن دوباره خوانده می‌کند؛ index هدف درست است
        );
    }

    /** حذف نرم پیام تماس */
    public function delete(): string
    {
        $this->validateCsrf();

        $adminId = $this->requireAdminId();
        if (!$this->policyService->authorizeById('contact_messages.delete', $adminId)) {
            $this->session->setFlash('error', 'دسترسی غیرمجاز.');
            return redirect(url('/admin/dashboard'));
        }

        $id = $this->request->int('id');
        $ok = $this->contactService->softDelete($id);
        if ($ok) {
            // 🛡️ FIX-T30-R2 (بازبینی R2-REVIEW-B): حسابرسی — الگوی BugReportController
            $this->auditLog('contact_message_soft_deleted', 'contact_message', $id, ['deleted_at' => null], ['deleted_at' => 'now']);
        }

        return $this->contactActionResponse(
            'پیام حذف شد.',
            'پیام یافت نشد.',
            $ok,
            $id,
            url('/admin/contact-messages') // حذف‌شده در show دیگر 404 است — هدف صندوق
        );
    }
}
