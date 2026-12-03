<?php

namespace App\Controllers\Admin;

use Core\Logger;
use App\Services\AuditTrail;
use App\Services\ExportService;
use App\Services\Search\SearchOrchestrator;
use App\Models\AuditTrail as AuditTrailModel;
use App\Controllers\Admin\BaseAdminController;

/**
 * AuditTrailController - مدیریت Audit Trail
 */
class AuditTrailController extends BaseAdminController
{
    // $logger inherited from parent
    private ExportService $exportService;
    // 🧹 DI-CLEANUP (2026-08-24): پراپرتی $auditTrail ارثبرده از BaseAdminController (با #[Inject]) است.
    private AuditTrailModel $auditTrailModel;

    public function __construct(
        ExportService $exportService,
        Logger $logger,
        AuditTrail $auditTrail,
        AuditTrailModel $auditTrailModel
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->exportService = $exportService;
        $this->logger = $logger;
        $this->auditTrail = $auditTrail;
        $this->auditTrailModel = $auditTrailModel;
    }

    /**
     * لیست رویدادها
     */
    public function index(): string
    {
        try {
            $page = max(1, $this->request->int('page', 1));
            $event = $this->request->str('event') !== '' ? $this->request->str('event') : null;
            $userId = $this->request->int('user_id') ?: null;
            $search = trim($this->request->str('search'));
            $dateFrom = $this->request->str('date_from') !== '' ? $this->request->str('date_from') : null;
            $dateTo = $this->request->str('date_to') !== '' ? $this->request->str('date_to') : null;
            $perPage = min(max(1, $this->request->int('per_page', 50)), 100);
            $offset = ($page - 1) * $perPage;

            // 🛡️ FIX-S31-35: متغیر محلیِ $filters حذف شد — محاسبه می‌شد ولی هرگز
            // استفاده نمی‌شد (ویو مقادیر فیلتر را مستقیم از $_GET می‌خواند و
            // دادهٔ ویو خودش کلید filters جداگانه دارد). کد مرده = سطح حمله/درغ گزارشی.

            // استفاده یکپارچه از سرویس AuditTrail برای بارگذاری و جستجوی دقیق
            $result = $this->auditTrail->getAll(
                page: $page,
                perPage: $perPage,
                event: $event ?: null,
                userId: $userId,
                search: !empty($search) ? $search : null,
                dateFrom: $dateFrom ?: null,
                dateTo: $dateTo ?: null
            );
            
            // Unify response compatibility from Model result wrapper
            $events = $result['rows'] ?? [];
            $total = $result['total'] ?? 0;

            $eventTypes = $this->auditTrail->getEventTypes();

            return view('admin.audit-trail.index', [
                'user' => auth(),
                'title' => 'Audit Trail',
                'events' => $events,
                'total' => $total,
                'page' => $page,
                'perPage' => $perPage,
                'totalPages' => ceil($total / $perPage),
                'eventTypes' => $eventTypes,
                'search' => $search,
                'filters' => [
                    'event' => $event,
                    'user_id' => $userId,
                    'search' => $search,
                    'date_from' => $dateFrom,
                    'date_to' => $dateTo,
                ],
            ]);

        } catch (\Exception $e) {
    $this->logger->error('audit_trail.index.failed', [
        'channel' => 'admin_audit',
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    return view('errors.500');
}
    }

    /**
     * مشاهده جزئیات رویداد
     */
    public function show(): string
    {
        try {
            // FIX-R15B (H-34): تنها روت تعریف‌شده /admin/audit-trail/show/{id} است (پارامتر مسیر)،
            // ولی اینجا فقط query را می‌خواند → همیشه id=0 → 404. از پارامتر روت هم پشتیبانی می‌کنیم.
            $id = (int)($this->request->param('id') ?? $this->request->int('id'));

            $event = $this->auditTrailModel->findById($id);

            if (!$event) {
                return view('errors.404');
            }

            // FIX-VIEW-BOUNDARY: کوئرشن DTO (array→object) و decode ستون‌های JSON
            // در مرز کنترلر انجام می‌شود — نه در ویو (ViewDataBoundaryArchitectureTest).
            $record = (object)$event;
            foreach (['old_values', 'new_values'] as $jsonField) {
                if (isset($record->$jsonField) && is_string($record->$jsonField)) {
                    $decoded = json_decode($record->$jsonField);
                    $record->$jsonField = ($decoded === null && json_last_error() !== JSON_ERROR_NONE)
                        ? $record->$jsonField
                        : $decoded;
                }
            }

            return view('admin.audit-trail.show', [
                'user' => auth(),
                'title' => 'جزئیات رویداد',
                'event' => $record,
            ]);

        } catch (\Exception $e) {
            $this->logger->error('audit_trail.show.failed', [
                'channel' => 'admin_audit',
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'id' => $id ?? null,
            ]);
            return view('errors.500');
        }
    }

    /**
     * آمار
     */
    public function stats(): string
    {
            $dateFrom = $this->request->str('date_from') !== ''
                ? $this->request->str('date_from')
                : date('Y-m-d', (strtotime('-30 days') ?: time()));
        try {
            $dateTo = $this->request->str('date_to') !== ''
                ? $this->request->str('date_to')
                : date('Y-m-d');

            $stats = $this->auditTrail->getStats($dateFrom, $dateTo);
            $eventTypes = $this->auditTrail->getEventTypes();

            return view('admin.audit-trail.stats', [
                'user' => auth(),
                'title' => 'آمار Audit Trail',
                'stats' => $stats,
                'eventTypes' => $eventTypes,
                'dateFrom' => $dateFrom,
                'dateTo' => $dateTo,
            ]);

        } catch (\Exception $e) {
            $this->logger->error('audit_trail.stats.failed', [
                'error' => $e->getMessage()
            ]);
            return view('errors.500');
        }
    }

    /**
     * تاریخچه کاربر
     */
    public function userHistory(int $id = 0): string
    {
        try {
            // 🛡️ FIX-S31-35: مسیر /admin/audit-trail/user/{id} پارامتر مسیر دارد ولی
            // متد request->int('user_id') می‌خواند که در این مسیر همیشه 0 بود →
            // «کاربر #0» با تاریخچهٔ همیشه-خالی. اکنون پارامتر مسیر (اتصال نام‌محورِ
            // Router: {id}→$id) ملاک است؛ query string فقط fallback.
            $userId = $id > 0 ? $id : $this->request->int('user_id');
            // 🚀 BUG FIX [L-04]: Cap limit to prevent memory exhaustion
            $limit = min(max(1, $this->request->int('limit', 100)), 500);

            $history = $this->auditTrail->getForUser($userId, $limit);

            return view('admin.audit-trail.user-history', [
                'user' => auth(),
                'title' => 'تاریخچه کاربر',
                'history' => $history,
                'userId' => $userId,
            ]);

        } catch (\Exception $e) {
    $this->logger->error('audit_trail.user_history.failed', [
        'channel' => 'admin_audit',
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'user_id' => $userId ?? null,
    ]);
    return view('errors.500');
}
    }

    /**
     * Export
     */
    public function export(): void
{
    try {
        // FIX-S7-3b: نام‌های canonical با index()/stats() و فرم view (date_from/date_to)
        // هم‌راست شد؛ «from/to» قدیمی برای سازگاری پسینِ بوکمارک‌ها همچنان پذیرفته می‌شود.
        $dateFrom = $this->request->get('date_from');
        if (!is_scalar($dateFrom) || (string)$dateFrom === '') {
            $dateFrom = $this->request->get('from');
        }
        $dateTo = $this->request->get('date_to');
        if (!is_scalar($dateTo) || (string)$dateTo === '') {
            $dateTo = $this->request->get('to');
        }

        $filters = array_filter([
            'event' => $this->request->get('event'),
            'from' => is_scalar($dateFrom) ? (string)$dateFrom : null,
            'to' => is_scalar($dateTo) ? (string)$dateTo : null,
            'user_id' => $this->request->get('user_id'),
            // 🚀 BUG FIX [H-07]: Max rows for export to prevent DoS
            'limit' => 5000,
        ]);

        // 🛡️ FIX-S31-35: پیش‌فرضِ خروجی = ماسک PII (ایمیل/IP خام دیگر در CSV
        // نمی‌نشیند). خروجی خام فقط با هر سه شرط: (۱) مجوز export (authorizeExport
        // داخل سرویس)، (۲) درخواست صریح raw=1، (۳) مجوز ریزدانهٔ audit.export.raw
        // (در RBAC فعلی این slug seed نشده ⇒ فقط super_admin بایپس می‌کند؛ برای
        // هر ادمین دیگری همیشه ماسک — deny-by-default).
        $raw = false;
        if ($this->request->str('raw') === '1') {
            $adminId = (int)($this->userId() ?? 0);
            $raw = $adminId > 0 && $this->policyService->authorizeById('audit.export.raw', $adminId);
        }

        $this->exportService->exportAuditTrail($filters, !$raw);

        $this->auditTrail->record(
    'admin.export',
    null,
    ['type' => 'audit_trail', 'filters' => $filters, 'pii_masked' => !$raw],
    user_id()
);

    } catch (\Exception $e) {
    $this->logger->error('audit_trail.export.failed', [
        'channel' => 'admin_audit',
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);


        $this->session->setFlash('error', 'خطا در ایجاد خروجی');
        redirect('/admin/audit-trail');
    }
}
}
