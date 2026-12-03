<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Core\Database;
use Core\EventDispatcher;
use Core\RateLimiter;
use App\Contracts\ValidatorFactoryInterface;
use App\Contracts\LoggerInterface;
use App\Services\Shared\IdempotencyService;

/**
 * TicketService - Facade proxy for Ticket Support
 * Delegates to TicketCommandService and TicketQueryService.
 *
 * REFACTOR: حذف تمام Container::getInstance() از داخل method body ها.
 * Database، Ticket و TicketMessage مستقیماً inject می‌شوند.
 */
class TicketService
{
    /**
     * 🛡️ FIX-PS-C2: ورودی/خروجی واقعی ردیف‌های FETCH_OBJ است.
     *
     * @param mixed $rows
     * @return list<\stdClass>
     */
    private function toObjectArray(mixed $rows): array
    {
        if (!is_array($rows)) return [];
        // 🛡️ FIX-PS-C2: قرارداد خروجی stdClass — آبجکت‌های غیر stdClass هم از مسیر (array) می‌گذرند
        return array_map(static fn ($r): \stdClass => $r instanceof \stdClass ? $r : (object)(array)$r, $rows);
    }



    private TicketCommandService $commandService;
    private TicketQueryService $queryService;
    private Database $db;
    private Ticket $ticketModel;
    private TicketMessage $messageModel;
    private ?\App\Contracts\LoggerInterface $logger = null;
    private ?\App\Contracts\OutboxServiceInterface $outbox = null; // 🛡️ FIX-R74-FU (R75): اعلان پاسخ باگ

    public function __construct(
        ValidatorFactoryInterface $validatorFactory,
        EventDispatcher $eventDispatcher,
        Database $db,
        LoggerInterface $logger,
        Ticket $ticketModel,
        TicketMessage $messageModel,
        RateLimiter $rateLimiter,
        IdempotencyService $idempotencyService,
        // FIX-X329 (تسک ۸۳): outbox به TicketCommandService پاس داده نمی‌شد →
        // outbox?->record(...) هیچ‌عملی نبود و کاربر هرگز از پاسخ ادمین بی‌خبر
        // می‌ماند. اجباری شد تا singleton موجود (AppServiceProvider:111) autowire شود.
        \App\Contracts\OutboxServiceInterface $outbox
    ) {
        $this->db           = $db;
        $this->ticketModel  = $ticketModel;
        $this->messageModel = $messageModel;
        $this->logger       = $logger; // 🛡️ FIX-S30-29 (R76): فیلد تعریف می‌شد ولی انتساب نمی‌شد ⇒ $this->logger?->error همیشه no-op

        $this->commandService = new TicketCommandService(
            $validatorFactory, $eventDispatcher,
            $db, $logger, $ticketModel, $messageModel, $rateLimiter, $idempotencyService, $outbox
        );
        $this->outbox = $outbox; // 🛡️ FIX-R74-FU (R75)
        $this->queryService = new TicketQueryService($db, $ticketModel);
    }

    // ─── Command delegation ───────────────────────────────────────────────────

    /** @param array<string, mixed> $data */
    public function guardCanCreateTicket(int $userId, array $data): void
    {
        $this->commandService->guardCanCreateTicket($userId, $data);
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    public function create(int $userId, array $data): array
    {
        return $this->commandService->create($userId, $data);
    }

    /** @param list<array<string, mixed>> $attachments
     *  @return array<string, mixed> */
    public function reply(int $ticketId, int $userId, string $message, bool $isAdmin = false, array $attachments = [], ?string $idempotencyKey = null): array
    {
        // 🛡️ FIX-T30-04: کلید صریح idempotency پاس (هم‌الگوی create)
        return $this->commandService->reply($ticketId, $userId, $message, $isAdmin, $attachments, $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function close(int $ticketId, int $userId, bool $isAdmin = false): array
    {
        return $this->commandService->close($ticketId, $userId, $isAdmin);
    }

    public function detectPriority(string $text, int $categoryId = 0): string
    {
        return $this->commandService->detectPriority($text, $categoryId);
    }

    /** @return array<string, mixed> */
    public function parseBrowser(?string $ua): array
    {
        return $this->commandService->parseBrowser($ua);
    }

    // ─── Query delegation ─────────────────────────────────────────────────────

    /** @return list<\stdClass> */
    public function getUserTickets(int $userId, ?string $status = null, int $page = 1, int $perPage = 20): array
    {
        return $this->queryService->getUserTickets($userId, $status, $page, $perPage);
    }

    /** @return array{tickets: list<\stdClass>, total: int} */
    public function listUserTickets(int $userId, ?string $status = null, int $page = 1, int $perPage = 20): array
    {
        $rows = $this->queryService->getUserTickets($userId, $status, $page, $perPage);
        // FIX-X323 (تسک ۸۳): total قبلاً count($rows) بود — همیشه ≤ perPage و
        // صفحه‌بندی هاب کاربر/API با بیش از یک صفحه می‌شکست. شمارندهٔ واقعی SQL.
        $total = $this->ticketModel->countUserTickets($userId, $status);
        return ['tickets' => $rows, 'total' => $total];
    }

    /** 🛡️ FIX-T30-20: شمارش کل تیکت‌های کاربر (اختیاری با فیلتر وضعیت) برای کارت‌های KPI */
    public function countUserTickets(int $userId, ?string $status = null): int
    {
        return $this->ticketModel->countUserTickets($userId, $status);
    }

    /** @return list<\stdClass> */
    public function quickSearchTickets(string $term, ?int $userId = null, int $limit = 5): array
    {
        return $this->queryService->quickSearchTickets($term, $userId, $limit);
    }

    /** @return list<\stdClass> */
    public function getCategories(bool $activeOnly = true): array
    {
        return $this->queryService->getCategories($activeOnly);
    }

    /** 🛡️ FIX-N8 (R78): شمارندهٔ واقعی «تیکت‌های باز» کاربر برای ناوبری پشتیبانی */
    public function getOpenTicketCountForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            return (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM tickets WHERE user_id = ? AND status IN ('open', 'pending', 'in_progress')",
                [$userId]
            );
        } catch (\Throwable $e) {
            $this->logger?->warning('ticket.open_count_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    public function countUnread(int $userId, bool $isAdmin = false): int
    {
        return $this->messageModel->countUnread($userId, $isAdmin);
    }

    // ─── Admin queries (inject‌شده، بدون Container) ──────────────────────────

    /** @param array<string, mixed> $filters
    /**
     * 🛡️ FIX-PS-C2: داک‌بلاک قبلی ناقص/جدا بود — شکل دقیق مستند شد.
     *
     * @param array<string, mixed> $filters
     * @return array{tickets: list<\stdClass>, total: int}
     */
    public function listForAdmin(array $filters, int $page, int $perPage): array
    {
        $where  = ['1=1'];
        $params = [];

        foreach (['status', 'priority', 'category_id', 'assigned_to'] as $col) {
            if (!empty($filters[$col])) {
                $where[]  = "t.{$col} = ?";
                $params[] = $filters[$col];
            }
        }

        $whereStr = implode(' AND ', $where);
        $offset   = ($page - 1) * $perPage;

        $tickets = $this->toObjectArray($this->db->fetchAll(
            "SELECT t.*, u.full_name AS user_name, u.email AS user_email
             FROM tickets t
             LEFT JOIN users u ON u.id = t.user_id
             WHERE {$whereStr}
             ORDER BY t.created_at DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        ));

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM tickets t WHERE {$whereStr}",
            $params
        );

        return ['tickets' => $tickets, 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function getStats(): array
    {
        // 🛡️ FIX-S30-17 (R75): شمارش با GROUP BY روی کل جدول — قبلاً فقط
        // open/pending/replied/closed شمرده می‌شد در حالی که سیستم
        // answered/in_progress/on_hold تولید می‌کند ('replied' هیچ‌وقت ست نمی‌شد)
        // و ویو کلید resolved/answered می‌خواست ⇒ KPI غلط.
        $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS c FROM tickets GROUP BY status') ?: [];
        $stats = [
            'total' => 0, 'open' => 0, 'pending' => 0, 'answered' => 0,
            'in_progress' => 0, 'on_hold' => 0, 'closed' => 0,
        ];
        foreach ($rows as $row) {
            $status = (string)($row->status ?? '');
            $c = (int)($row->c ?? 0);
            $stats['total'] += $c;
            if (array_key_exists($status, $stats)) {
                $stats[$status] = $c;
            }
        }
        // قرارداد ویوی ادمین: «حل شده» = بسته‌ها
        $stats['resolved'] = $stats['closed'];
        return $stats;
    }

    public function getById(int $id): ?\stdClass
    {
        return $this->ticketModel->findById($id);
    }

    /** @return list<\stdClass> */
    public function getMessages(int $ticketId): array
    {
        return $this->messageModel->getByTicketId($ticketId);
    }

    public function getAttachmentMessage(string $filename): ?\stdClass
    {
        return $this->messageModel->findByAttachmentFilename($filename);
    }

    public function markAsRead(int $ticketId, bool $viewerIsAdmin = false): bool
    {
        return $this->messageModel->markAsRead($ticketId, $viewerIsAdmin);
    }

    public function updateStatus(int $id, string $status, ?int $operatorId = null): bool
    {
        return $this->ticketModel->updateStatus($id, $status);
    }

    public function updatePriority(int $id, string $priority, ?int $operatorId = null): bool
    {
        if (!in_array($priority, ['low', 'normal', 'high', 'urgent', 'critical'], true)) {
            return false;
        }
        if ($priority === 'critical') {
            $priority = 'urgent';
        }
        return $this->ticketModel->update($id, ['priority' => $priority]);
    }

    /**
     * 🛡️ FIX-H16: وضعیت‌های مجاز ستون bug_reports.status (enum شمای زندهٔ DB).
     * عمداً جدا از TicketStatus است — جدول bug_reports «pending/replied» ندارد.
     */
    private const BUG_REPORT_STATUSES = ['open', 'answered', 'in_progress', 'on_hold', 'closed'];

    /** 🛡️ FIX-H16: اولویت‌های مجاز ستون bug_reports.priority (enum شمای زندهٔ DB). */
    private const BUG_REPORT_PRIORITIES = ['low', 'normal', 'high', 'urgent', 'critical'];

    // ─── FIX-H16: وضعیت/اولویتِ «گزارش باگ» باید در جدول bug_reports بنشیند ────
    // قبلاً BugReportController همین updateStatus/updatePriority بالا را صدا می‌زد
    // که همیشه روی tickets می‌نوشت → تغییر وضعیتِ گزارش هیچ‌وقت ذخیره نمی‌شد و
    // تیکتِ هم‌شناسهٔ کاربر دیگری خراب می‌شد. مقصد درست:
    //   - جدول bug_reports موجود است (مدل یکپارچهٔ فعلی) → UPDATE bug_reports
    //   - وگرنه (مدل legacy) گزارشِ باگ همان ردیف tickets با metadata.kind=bug_report
    //     است (همان چیزی که findBugReport در این حالت می‌خواند) → مسیر تیکت.
    // تیکت‌های واقعی همچنان از updateStatus/updatePriority می‌گذرند (Admin/TicketController).

    /** تغییر وضعیت گزارش باگ (Admin/BugReportController) */
    public function updateBugReportStatus(int $id, string $status, ?int $operatorId = null): bool
    {
        if (!in_array($status, self::BUG_REPORT_STATUSES, true)) {
            return false;
        }
        if (!$this->tableExists('bug_reports')) {
            // مدل legacy: گزارش باگ یک تیکت metadata‌دار است → آپدیت تیکت درست است
            return $this->ticketModel->updateStatus($id, $status);
        }
        try {
            // وجود ردیف پیش از UPDATE چک می‌شود تا آپدیتِ بی‌تغییرِ هم‌مقدار هم true بدهد
            if ((int)$this->db->fetchColumn('SELECT COUNT(*) FROM bug_reports WHERE id = ?', [$id]) === 0) {
                return false;
            }
            $this->db->execute('UPDATE bug_reports SET status = ?, updated_at = NOW() WHERE id = ?', [$status, $id]);
            return true;
        } catch (\Throwable $e) {
            $this->logger?->error('bug_report.status_failed', ['id' => $id, 'status' => $status, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /** تغییر اولویت گزارش باگ (Admin/BugReportController) */
    public function updateBugReportPriority(int $id, string $priority, ?int $operatorId = null): bool
    {
        if (!in_array($priority, self::BUG_REPORT_PRIORITIES, true)) {
            return false;
        }
        if (!$this->tableExists('bug_reports')) {
            // مدل legacy: ستون tickets.priority مقدار critical ندارد → مثل مسیر تیکت به urgent نگاشت شود
            if ($priority === 'critical') {
                $priority = 'urgent';
            }
            return $this->ticketModel->update($id, ['priority' => $priority]);
        }
        try {
            if ((int)$this->db->fetchColumn('SELECT COUNT(*) FROM bug_reports WHERE id = ?', [$id]) === 0) {
                return false;
            }
            $this->db->execute('UPDATE bug_reports SET priority = ?, updated_at = NOW() WHERE id = ?', [$priority, $id]);
            return true;
        } catch (\Throwable $e) {
            $this->logger?->error('bug_report.priority_failed', ['id' => $id, 'priority' => $priority, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * 🛡️ FIX-S30-26 (R77): فعال/غیرفعال‌سازی پرچم is_suspicious گزارش باگ (toggle واقعی).
     * @param int $state 0 یا 1
     * @return array<string, mixed>
     */
    public function setBugReportSuspicious(int $id, int $state): array
    {
        if (!$this->tableExists('bug_reports')) {
            return ['success' => false, 'message' => 'گزارش یافت نشد.'];
        }
        $state = $state === 1 ? 1 : 0;
        // 🛡️ FIX-T30-38: وجود گزارش چک می‌شود — قبلاً برای شناسهٔ ناموجود هم
        // «موفق» برمی‌گشت (UPDATE صفر-ردیف). toggle بی‌تغییر هم idempotent پاسخ صریح می‌دهد.
        $existing = $this->db->fetch('SELECT id, is_suspicious FROM bug_reports WHERE id = ?', [$id]);
        if (!$existing) {
            return ['success' => false, 'message' => 'گزارش یافت نشد.'];
        }
        if ((int)$existing->is_suspicious === $state) {
            return [
                'success'       => true,
                'message'       => $state === 1 ? 'گزارش از قبل به‌عنوان مشکوک علامت خورده است.' : 'گزارش از قبل فاقد علامت مشکوک است.',
                'is_suspicious' => $state,
            ];
        }
        try {
            $this->db->execute('UPDATE bug_reports SET is_suspicious = ?, updated_at = NOW() WHERE id = ?', [$state, $id]);
            return [
                'success' => true,
                'message' => $state === 1 ? 'گزارش به‌عنوان مشکوک علامت خورد.' : 'علامت مشکوک برداشته شد.',
                'is_suspicious' => $state,
            ];
        } catch (\Throwable $e) {
            $this->logger?->error('bug_report.suspicious_toggle_failed', ['id' => $id, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در تغییر وضعیت گزارش.'];
        }
    }

    /**
     * 🛡️ FIX-S30-01 (R74): کامنت گزارش باگ باید در bug_report_comments بنشیند، نه در
     * ticket_messagesِ تیکتِ هم‌شناسه. پیش از این، کنترلرهای کاربر و ادمین reply()
     * تیکت را با شناسهٔ گزارش صدا می‌زدند → کامنت ادمین روی باگ #N داخل تیکت #Nِ
     * کاربری کاملاً نامرتبط می‌نشست، وضعیت آن تیکت «answered» می‌شد و اعلان برای
     * او می‌رفت؛ کامنت‌های باگ نیز هرگز نمایش داده نمی‌شدند (خواندن از
     * bug_report_comments است که هیچ مسیر نوشتنی نداشت).
     * 🛡️ FIX-S30-27 (R77): پارامتر is_internal — یادداشت داخلی فقط برای ادمین.
     * @return array<string, mixed>
     */
    public function addBugReportComment(int $id, int $userId, string $comment, bool $isAdmin = false, bool $isInternal = false): array
    {
        if (!$this->tableExists('bug_reports') || !$this->tableExists('bug_report_comments')) {
            // مدل legacy: گزارش باگ همان ردیف tickets با metadata.kind=bug_report است
            // → پاسخِ تیکت همان قرارداد درستِ آن مدل است.
            return $this->commandService->reply($id, $userId, $comment, $isAdmin);
        }

        $report = $this->db->fetch('SELECT id, status, user_id FROM bug_reports WHERE id = ?', [$id]);
        if (!$report) {
            return ['success' => false, 'message' => 'گزارش یافت نشد.'];
        }
        if ($report->status === 'closed') {
            return ['success' => false, 'message' => 'امکان ثبت کامنت روی گزارش بسته شده وجود ندارد.'];
        }

        try {
            $this->db->execute(
                'INSERT INTO bug_report_comments (bug_report_id, user_id, comment, is_internal, created_at) VALUES (?, ?, ?, ?, NOW())',
                [$id, $userId, $comment, $isInternal ? 1 : 0]
            );
        } catch (\Throwable $e) {
            $this->logger?->error('bug_report.comment_failed', ['id' => $id, 'user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در ثبت کامنت.'];
        }

        // پاسخ پشتیبانی ⇒ گزارش «پاسخ داده شد» (هم‌قرارداد با updateBugReportStatus)
        if ($isAdmin) {
            $this->updateBugReportStatus($id, 'answered', $userId);

            // 🛡️ FIX-R74-FU (R75): اعلان outbox برای مالک گزارش — هم‌قرارداد با پاسخ
            // ادمینِ تیکت (notification.requested)؛ غیرمسدودکننده (شکست فقط warning).
            if ((int)$report->user_id !== $userId) {
                try {
                    $this->outbox?->record('notification', (int)$report->user_id, 'notification.requested', [
                        'user_id'    => (int)$report->user_id,
                        'type'       => 'bug_report_replied',
                        'title'      => 'پاسخ جدید به گزارش شما 🐞',
                        'message'    => 'به گزارش مشکل #' . $id . ' پاسخ جدیدی ثبت شد.',
                        'data'       => ['bug_report_id' => $id],
                        'action_url' => '/bug-reports/' . $id,
                    ]);
                } catch (\Throwable $e) {
                    $this->logger?->warning('bug_report.comment_notify_failed', ['id' => $id, 'error' => $e->getMessage()]);
                }
            }
        }

        return ['success' => true, 'message' => 'کامنت با موفقیت ثبت شد.'];
    }

    /**
     * 🛡️ FIX-S30-01 (R74): بستن گزارش باگ باید وضعیت bug_reports را closed کند، نه
     * close() تیکتِ هم‌شناسه (که تیکت نامرتبطِ کاربر دیگری را می‌بست و خودِ باگ
     * دست‌نخورده می‌ماند).
     * @return array<string, mixed>
     */
    public function closeBugReport(int $id, ?int $operatorId = null): array
    {
        if (!$this->tableExists('bug_reports')) {
            // مدل legacy: بستن همان تیکتِ metadata‌دار درست است
            return $this->commandService->close($id, (int)($operatorId ?? 0), true);
        }

        try {
            $row = $this->db->fetch('SELECT id, status FROM bug_reports WHERE id = ?', [$id]);
            if ($row === null || $row === false) {
                return ['success' => false, 'message' => 'گزارش یافت نشد.'];
            }
            // 🛡️ FIX-T30-38 (تکمیل): بستنِ دوبارهٔ گزارشِ بسته دیگر «موفق + لاگ»
            // نیست — پاسخ idempotent صادقانه بدون UPDATE/audit تکراری.
            if (($row->status ?? '') === 'closed') {
                return ['success' => true, 'message' => 'گزارش از قبل بسته شده است.'];
            }
            // UPDATE مستقیم (همان الگوی داخلی updateBugReportStatus) — بدون عبور
            // دوباره از گارد وجود، تا بستن فقط یک COUNT و یک UPDATE باشد.
            $this->db->execute('UPDATE bug_reports SET status = ?, updated_at = NOW() WHERE id = ?', ['closed', $id]);
            return ['success' => true, 'message' => 'گزارش بسته شد.'];
        } catch (\Throwable $e) {
            $this->logger?->error('bug_report.close_failed', ['id' => $id, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در بستن گزارش.'];
        }
    }

    // ─── Bug Reports ──────────────────────────────────────────────────────────

    /** @return list<\stdClass> */
    public function getBugReports(int $userId, int $limit = 15, int $offset = 0): array
    {
        $limit  = max(1, min(100, $limit));
        $offset = max(0, $offset);

        if ($this->tableExists('bug_reports')) {
            // 🛡️ FIX-T30-N10: شمارندهٔ کاربر فقط پاسخ‌های غیرداخلی — یادداشت داخلی در
            // getBugReportComments از کاربر فیلتر می‌شود ولی شمارنده شاملش بود.
            return $this->db->fetchAll(
                "SELECT br.*, COALESCE(c.comment_count, 0) AS comment_count
                 FROM bug_reports br
                 LEFT JOIN (
                    SELECT bug_report_id, COUNT(*) AS comment_count
                    FROM bug_report_comments
                    WHERE is_internal = 0
                    GROUP BY bug_report_id
                 ) c ON c.bug_report_id = br.id
                 WHERE br.user_id = ?
                 ORDER BY br.created_at DESC
                 LIMIT {$limit} OFFSET {$offset}",
                [$userId]
            ) ?: [];
        }

        return $this->db->fetchAll(
            "SELECT t.id, t.user_id,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.category')), 'other') AS category,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.description')), t.subject) AS description,
                    t.priority, t.status, t.created_at, t.updated_at, 0 AS comment_count
             FROM tickets t
             WHERE t.user_id = ?
               AND JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.kind')) = 'bug_report'
             ORDER BY t.created_at DESC
             LIMIT {$limit} OFFSET {$offset}",
            [$userId]
        ) ?: [];
    }

    /** 🛡️ FIX-T30-18: ادمین‌های قابل ارجاع (user_roles → admin/super_admin) */
    public function getAdminUsersForAssignment(): array
    {
        try {
            return $this->db->fetchAll(
                "SELECT u.id, u.full_name
                 FROM users u
                 JOIN user_roles ur ON ur.user_id = u.id
                 JOIN roles r ON r.id = ur.role_id
                 WHERE r.slug IN ('admin', 'super_admin') AND u.status = 'active'
                 ORDER BY u.full_name ASC LIMIT 100"
            ) ?: [];
        } catch (\Throwable $e) {
            $this->logger?->warning('ticket.assign_admins_failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /** 🛡️ FIX-T30-20: شمارش گزارش‌های باز/بستهٔ کاربر برای کارت‌های KPI */
    public function countBugReportsByStatus(int $userId, bool $closed): int
    {
        if ($this->tableExists('bug_reports')) {
            $op = $closed ? 'IN' : 'NOT IN';
            return (int)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM bug_reports WHERE user_id = ? AND status {$op} ('closed')",
                [$userId]
            ) ?: 0);
        }
        return 0;
    }

    /** FIX R24-F8: تعداد کل گزارش‌های باگ کاربر برای صفحه‌بندی */
    public function countBugReports(int $userId): int
    {
        if ($this->tableExists('bug_reports')) {
            return (int)($this->db->fetchColumn('SELECT COUNT(*) FROM bug_reports WHERE user_id = ?', [$userId]) ?: 0);
        }

        return (int)($this->db->fetchColumn(
            "SELECT COUNT(*) FROM tickets WHERE user_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.kind')) = 'bug_report'",
            [$userId]
        ) ?: 0);
    }

    /** @param array<string, mixed> $filters
     *  @return list<\stdClass> */
    public function getAdminBugReports(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset  = ($page - 1) * $perPage;

        if ($this->tableExists('bug_reports')) {
            // 🛡️ FIX-S30-17 (R75): فیلترساز مشترک با countAdminBugReports (صفحه‌بندی درست)
            [$whereSql, $params] = $this->buildBugReportFilterWhere($filters);
            return $this->db->fetchAll(
                "SELECT br.*, u.full_name, u.email,
                        COALESCE(c.comment_count, 0) AS comment_count
                 FROM bug_reports br
                 LEFT JOIN users u ON u.id = br.user_id
                 LEFT JOIN (
                    SELECT bug_report_id, COUNT(*) AS comment_count
                    FROM bug_report_comments GROUP BY bug_report_id
                 ) c ON c.bug_report_id = br.id
                 WHERE {$whereSql}
                 ORDER BY br.created_at DESC
                 LIMIT {$perPage} OFFSET {$offset}",
                $params
            ) ?: [];
        }

        return $this->db->fetchAll(
            "SELECT t.*, u.full_name, u.email,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.category')), 'other') AS category,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.description')), t.subject) AS description,
                    0 AS comment_count
             FROM tickets t
             LEFT JOIN users u ON u.id = t.user_id
             WHERE JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.kind')) = 'bug_report'
             ORDER BY t.created_at DESC
             LIMIT {$perPage} OFFSET {$offset}"
        ) ?: [];
    }

    /** @param array<string, mixed> $filters */
    /**
     * 🛡️ FIX-S30-17 (R75): فیلترساز مشترک WHERE برای لیست و شمارش گزارش‌های باگ ادمین
     * (قبلاً count فیلترها را نادیده می‌گرفت ⇒ صفحه‌بندی غلط؛ فیلتر تاریخ هم اعمال نمی‌شد).
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildBugReportFilterWhere(array $filters): array
    {
        $where  = ['1=1'];
        $params = [];
        foreach (['status', 'priority', 'category'] as $key) {
            if (!empty($filters[$key])) {
                $where[]  = "br.{$key} = ?";
                $params[] = $filters[$key];
            }
        }
        if (!empty($filters['date_from'])) {
            $where[]  = 'br.created_at >= ?';
            $params[] = str_value($filters['date_from']) . ' 00:00:00';
        }
        if (!empty($filters['date_to'])) {
            $where[]  = 'br.created_at <= ?';
            $params[] = str_value($filters['date_to']) . ' 23:59:59';
        }
        if (!empty($filters['search'])) {
            // FIX-R36-W3 (F-A12-03): wildcardهای LIKE (% _ \) escape شوند
            $escapedTerm = addcslashes(str_value($filters['search']), "\\%_");
            $where[]  = '(br.description LIKE ? OR br.page_url LIKE ?)';
            $params[] = '%' . $escapedTerm . '%';
            $params[] = '%' . $escapedTerm . '%';
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string, mixed> $filters */
    public function countAdminBugReports(array $filters = []): int
    {
        if ($this->tableExists('bug_reports')) {
            // 🛡️ FIX-S30-17 (R75): همان فیلترهای لیست — پیشتر همیشه COUNT(*) بدون WHERE
            [$whereSql, $params] = $this->buildBugReportFilterWhere($filters);
            return (int)$this->db->fetchColumn("SELECT COUNT(*) FROM bug_reports br WHERE {$whereSql}", $params);
        }
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM tickets WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.kind')) = 'bug_report'"
        );
    }

    /** @return array<string, mixed> */
    public function getAdminBugStats(): array
    {
        if ($this->tableExists('bug_reports')) {
            // 🛡️ FIX-S30-17 (R75): شمارش واقعی با GROUP BY — قبلاً فقط ۵۰۰ ردیف نخستِ
            // صفحه‌بندی‌شده شمرده می‌شد و answered/on_hold گم می‌شدند. قرارداد کلیدهای
            // ویو: total/open/in_progress/resolved/closed/critical («حل‌شده» = پاسخ‌داده).
            $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS c FROM bug_reports GROUP BY status') ?: [];
            $stats = ['total' => 0, 'open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0, 'critical' => 0];
            foreach ($rows as $row) {
                $status = (string)($row->status ?? '');
                $c = (int)($row->c ?? 0);
                $stats['total'] += $c;
                if ($status === 'answered') {
                    $stats['resolved'] += $c;
                    continue;
                }
                if (array_key_exists($status, $stats)) {
                    $stats[$status] = $c;
                }
            }
            $stats['critical'] = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM bug_reports WHERE priority IN ('critical', 'urgent')"
            );
            return $stats;
        }

        $reports = $this->getAdminBugReports([], 1, 500);
        $stats   = ['total' => count($reports), 'open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0, 'critical' => 0];
        /** @var object{status: string, priority: string} $r */
        foreach ($reports as $r) {
            $status = (string)($r->status ?? 'open');
            if (isset($stats[$status])) $stats[$status]++;
            if (in_array((string)($r->priority ?? ''), ['critical', 'urgent'], true)) $stats['critical']++;
        }
        return $stats;
    }

    public function findBugReport(int $id): ?\stdClass
    {
        if ($this->tableExists('bug_reports')) {
            return $this->db->fetch('SELECT * FROM bug_reports WHERE id = ? LIMIT 1', [$id]) ?: null;
        }
        return $this->db->fetch(
            "SELECT t.id, t.user_id,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.category')), 'other') AS category,
                    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.description')), t.subject) AS description,
                    JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.page_url')) AS page_url,
                    JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.bug_report.screenshot')) AS screenshot_path,
                    t.priority, t.status, t.created_at, t.updated_at, NULL AS admin_note
             FROM tickets t
             WHERE t.id = ?
               AND JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.kind')) = 'bug_report'
             LIMIT 1",
            [$id]
        ) ?: null;
    }

    /** @return list<\stdClass> */
    public function getBugReportComments(int $id, bool $includeInternal = false): array
    {
        // 🛡️ FIX-S30-27 (R77): یادداشت داخلی فقط برای ادمین — کاربر آن را نمی‌بیند
        $internalFilter = $includeInternal ? '' : 'AND bc.is_internal = 0 ';
        if ($this->tableExists('bug_report_comments')) {
            // 🛡️ FIX-S30-N1 (R74): ستون‌های user_type/user_full_name/attachment_path در
            // شمای bug_report_comments وجود ندارند → هر دو ویو همهٔ فرستندگان را
            // «کاربر» رندر می‌کردند و پاسخ پشتیبانی از کامنت کاربر قابل تمایز نبود.
            // نوع فرستنده از RBAC استخراج می‌شود (user_roles/roles — هم‌قرارداد با
            // is_admin که فقط admin/super_admin را می‌پذیرد) و نام از users JOIN
            // می‌شود؛ attachment_path صریحاً NULL است (قرارداد ویو، هم‌شکل مسیر legacy).
            return $this->db->fetchAll(
                "SELECT bc.id, bc.bug_report_id, bc.user_id, bc.comment, bc.is_internal, bc.created_at,
                        u.full_name AS user_full_name,
                        NULL AS attachment_path,
                        CASE WHEN EXISTS (
                            SELECT 1 FROM user_roles ur
                            JOIN roles r ON r.id = ur.role_id
                            WHERE ur.user_id = bc.user_id AND r.slug IN ('admin', 'super_admin')
                        ) THEN 'admin' ELSE 'user' END AS user_type
                 FROM bug_report_comments bc
                 LEFT JOIN users u ON u.id = bc.user_id
                 WHERE bc.bug_report_id = ?
                 {$internalFilter}
                 ORDER BY bc.created_at ASC, bc.id ASC /* 🛡️ FIX-T30-39: ترتیب پایدار کامنت‌های هم‌ثانیه */",
                [$id]
            ) ?: [];
        }

        $messages = $this->messageModel->getByTicketId($id);
        return array_map(static function ($m) {
            return (object)[
                'id'             => $m->id ?? null,
                'user_type'      => !empty($m->is_admin) ? 'admin' : 'user',
                'user_full_name' => !empty($m->is_admin) ? 'تیم پشتیبانی' : ($m->full_name ?? 'کاربر'),
                'comment'        => $m->message ?? '',
                'attachment_path'=> null,
                'created_at'     => $m->created_at ?? null,
            ];
        }, $messages);
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    public function submitBugReport(int $userId, array $data, ?object $uploadService = null): array
    {
        $categoryValue = $data['category'] ?? 'other';
        $category = is_scalar($categoryValue) ? (string)$categoryValue : 'other';
        // 🛡️ FIX-S30-30 (R78): دسته در whitelist؛ وگرنه 'other' — قبلاً هر رشتهٔ
        // دلخواه تا ۵۰ بایت در varchar می‌نشست و با نقشهٔ ویو نمی‌خواند.
        if (!in_array($category, ['ui', 'ui_issue', 'functional', 'payment', 'security', 'performance', 'content', 'other'], true)) {
            $category = 'other';
        }
        $descriptionValue = $data['description'] ?? '';
        $description = trim(is_scalar($descriptionValue) ? (string)$descriptionValue : '');
        if ($description === '') {
            return ['success' => false, 'message' => 'توضیحات گزارش الزامی است.'];
        }
        // 🛡️ FIX-S30-30 (R78): فیلدهای متای مرورگر clamp می‌شوند — document.title و
        // location.href سقف ندارند و در strict-mode INSERT با خطای ستون می‌شکست.
        $pageUrl       = mb_substr(str_value($data['page_url'] ?? ''), 0, 2048, 'UTF-8');
        $pageTitle     = mb_substr(str_value($data['page_title'] ?? ''), 0, 255, 'UTF-8');
        $screenRes     = mb_substr(str_value($data['screen_resolution'] ?? ''), 0, 30, 'UTF-8');
        $deviceFp      = mb_substr(str_value($data['device_fingerprint'] ?? ''), 0, 255, 'UTF-8');
        $userAgent     = mb_substr(str_value($data['user_agent'] ?? ''), 0, 500, 'UTF-8');
        $description   = mb_substr($description, 0, 10000, 'UTF-8');

        // 🛡️ FIX-H18: مقدار screenshot از مسیر API بدون اعتبارسنجی به DB می‌رفت و
        // ویوی ادمین آن را در href/src چاپ می‌کرد → Stored XSS. این نقطهٔ متمرکز،
        // هم مسیر وب (خروجی UploadService) و هم مسیر API را می‌پوشاند؛ هر مقدار
        // غیر از مسیرِ امنِ آپلود → NULL (گزارش بدون اسکرین‌شات ثبت می‌شود).
        $screenshotValue = isset($data['screenshot']) && is_scalar($data['screenshot'])
            ? (string)$data['screenshot'] : null;
        $screenshot = self::validateScreenshotPath($screenshotValue);

        if ($this->tableExists('bug_reports')) {
            $this->db->query(
                "INSERT INTO bug_reports
                 (user_id, page_url, page_title, category, description, screenshot_path,
                  screen_resolution, device_fingerprint, user_agent, ip_address,
                  status, priority, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', 'normal', NOW(), NOW())",
                [
                    $userId,
                    $pageUrl,
                    $pageTitle,
                    $category,
                    $description,
                    $screenshot,
                    $screenRes,
                    $deviceFp,
                    $userAgent,
                    $data['ip_address'] ?? null,
                ]
            );
            return ['success' => true, 'message' => 'گزارش شما با موفقیت ثبت شد.', 'report_id' => (int)$this->db->lastInsertId()];
        }

        // 🛡️ FIX-T30-27 (تکمیل): fallback «?: 1» حذف شد — جدولِ خالی دسته‌ها نباید
        // category_id=1 ساختگی به تیکت legacy چسباند. بدون دسته، مسیر legacy با
        // خطای روشن رد می‌شود (جدول bug_reports حالت عادی/جاری است).
        $categoryRow = $this->db->fetchColumn('SELECT id FROM ticket_categories ORDER BY id ASC LIMIT 1');
        if ($categoryRow === null || $categoryRow === false || (int)$categoryRow === 0) {
            return ['success' => false, 'message' => 'دسته‌بندی تیکت تعریف نشده است؛ لطفاً بعداً تلاش کنید.'];
        }
        $categoryId = (int)$categoryRow;
        $metadata   = json_encode([
            'kind'       => 'bug_report',
            'bug_report' => [
                'page_url'         => $pageUrl,
                'page_title'       => $pageTitle,
                'category'         => $category,
                'description'      => $description,
                'screenshot'       => $screenshot,
                'screen_resolution'=> $screenRes,
            ],
        ], JSON_UNESCAPED_UNICODE);

        // FIX-X120: مسیر جایگزینِ «گزارش باگ → تیکت» هم از وعدهٔ بوست پیروی می‌کند
        // (هم‌راستا با TicketCommandService::create: تیکتِ کاربرِ بوست‌دار → high).
        $bugTicketPriority = boost_active('ticket', $userId) ? 'high' : 'normal';

        // FIX-X125: در این مسیر هم «وعدهٔ SLA» ثبت شود تا سنجش بعدی یکدست باشد
        if ($bugTicketPriority === 'high') {
            $metaArr          = json_decode(is_string($metadata) ? $metadata : '{}',
                               true); // 🛡️ FIX-PS-C2: json_encode می‌تواند false بدهد
            $metaArr          = is_array($metaArr) ? $metaArr : [];
            $metaArr['boost'] = [
                'promised_minutes' => max(1, int_value(setting('ticket_vip_sla_minutes', 30))),
                'accepted_at'      => date('Y-m-d H:i:s'),
                'source'           => 'bug_report',
            ];
            $metadata = json_encode($metaArr, JSON_UNESCAPED_UNICODE);
        }

        $ticketId = $this->ticketModel->create([
            'user_id'     => $userId,
            'category_id' => $categoryId,
            'subject'     => 'گزارش مشکل: ' . mb_substr(strip_tags($description), 0, 80),
            'priority'    => $bugTicketPriority,
            'metadata'    => $metadata,
        ]);
        if (!$ticketId) return ['success' => false, 'message' => 'خطا در ثبت گزارش مشکل.'];

        $this->messageModel->create([
            'ticket_id' => $ticketId,
            'user_id'   => $userId,
            'message'   => $description,
            'is_admin'  => 0,
        ]);

        return ['success' => true, 'message' => 'گزارش شما با موفقیت ثبت شد.', 'report_id' => $ticketId, 'ticket_id' => $ticketId];
    }

    /**
     * 🛡️ FIX-H18: وایت‌لیستِ مسیر اسکرین‌شات گزارش باگ (Stored XSS پنل ادمین).
     *
     * این مقدار در ویوها داخل href/src چاپ می‌شود؛ فقط مسیر نسبیِ امنِ آپلود
     * پذیرفته است:
     *   - charset محدود [A-Za-z0-9_/.-] + پسوند تصویر (png|jpg|jpeg|gif|webp)
     *   - بدون scheme (':')، protocol-relative ('//')، traversal ('..')،
     *     بک‌اسلش، نقل‌قول، HTML، whitespace و کاراکتر کنترلی
     *   - پوشهٔ اول باید bug-reports یا bugshots باشد (با/بدون پیشوند uploads/)
     * خروجی: همان مسیر trim‌شده، یا null برای مقدار نامعتبر/خالی.
     */
    public static function validateScreenshotPath(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $path = trim($raw);
        if ($path === '') {
            return null;
        }
        // scheme، بک‌اسلش، HTML/JS، نقل‌قول‌ها → رد
        if (preg_match('/[\\\\:<>"\']/', $path) === 1) {
            return null;
        }
        // traversal و protocol-relative → رد
        if (preg_match('/\.\.|\/\//', $path) === 1) {
            return null;
        }
        // whitespace و کاراکتر کنترلی (bypass نوع java\tscript:) → رد
        if (preg_match('/[\s\x00-\x1f\x7f]/', $path) === 1) {
            return null;
        }
        // فقط نام‌فایل/مسیر تصویر با پسوند مجاز
        if (preg_match('/^[A-Za-z0-9_\-\/.]+\.(png|jpg|jpeg|gif|webp)$/', $path) !== 1) {
            return null;
        }
        // باید زیر پوشهٔ آپلود اسکرین‌شات‌ها باشد (خروجی UploadService: bug-reports/<24hex>.<ext>)
        $relative = str_starts_with($path, 'uploads/') ? substr($path, strlen('uploads/')) : $path;
        if (preg_match('/^(bug-reports|bugshots)\//', $relative) !== 1) {
            return null;
        }
        return $path;
    }

    // ─── Helper ───────────────────────────────────────────────────────────────

    private function tableExists(string $table): bool
    {
        try {
            return (bool)$this->db->fetchColumn(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$table]
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /** انتساب تیکت به ادمین */
    /**
     * 🛡️ FIX-T30-26: اعتبارسنجی در سطح سرویس (قرارداد) + اعلان به مسئول + لغو ارجاع.
     * @param int $adminId شناسهٔ ادمین مقصد؛ ۰ = لغو ارجاع (NULL)
     */
    public function assignTo(int $ticketId, int $adminId): bool
    {
        try {
            // گپ قرارداد قبلی: کنترلر چک می‌کرد ولی سرویس (فراخوان‌های آینده) نه
            $ticket = $this->db->fetch('SELECT id, assigned_to, subject FROM tickets WHERE id = ?', [$ticketId]);
            if (!$ticket) {
                return false;
            }
            $ok = (bool)$this->db->execute(
                "UPDATE tickets SET assigned_to = ?, updated_at = NOW() WHERE id = ?",
                [$adminId > 0 ? $adminId : null, $ticketId]
            );
            if ($ok && $adminId > 0 && (int)$ticket->assigned_to !== $adminId) {
                // 🛡️ FIX-T30-26: اعلان به مسئول تازه (هم‌قرارداد notification.requested)
                try {
                    $this->outbox?->record('notification', $adminId, 'notification.requested', [
                        'user_id'    => $adminId,
                        'type'       => 'ticket_assigned',
                        'title'      => 'تیکت جدید به شما ارجاع شد 🎫',
                        'message'    => 'تیکت «' . str_value($ticket->subject ?? '') . '» به شما ارجاع داده شد.',
                        'data'       => ['ticket_id' => (int)$ticketId],
                        'action_url' => '/admin/tickets/show/' . (int)$ticketId,
                    ]);
                } catch (\Throwable $notifyErr) {
                    $this->logger?->warning('ticket.assign_notify_failed', ['ticket_id' => $ticketId, 'error' => $notifyErr->getMessage()]);
                }
            }
            return $ok;
        } catch (\Throwable $e) {
            $this->logger?->error('ticket.assign_failed', ['ticket_id' => $ticketId, 'admin_id' => $adminId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * FIX-X85: منطق مشترک مسیردهی امن پیوست تیکت (تک-منبع-حقیقت برای
     * دانلود در هر دو نقش کاربر/ادمین؛ هدردهی و خواندن فایل هم مشترک)
     * 🛡️ FIX-PS-C2: شکل قبلی «ticket» را مستند نکرده بود؛ مسیر ok:true همیشه ticket+path دارد.
     * @return array{ok: false, code: int, message: string}|array{ok: true, code: int, message: string, path: string, ticket: \stdClass}
     */
    public function resolveAttachment(string $filename): array
    {
        $filename = basename($filename);
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return ['ok' => false, 'code' => 404, 'message' => 'فایل یافت نشد.'];
        }

        $attachment = $this->getAttachmentMessage($filename);
        if (!$attachment) {
            return ['ok' => false, 'code' => 404, 'message' => 'فایل یافت نشد.'];
        }

        $ticket = $this->getById((int)$attachment->ticket_id);
        if (!$ticket) {
            return ['ok' => false, 'code' => 404, 'message' => 'تیکت یافت نشد.'];
        }

        $path = base_path("storage/uploads/ticket_attachments/{$filename}");
        if (!is_file($path)) {
            return ['ok' => false, 'code' => 404, 'message' => 'فایل در سرور یافت نشد.'];
        }

        return ['ok' => true, 'code' => 200, 'message' => '', 'path' => $path, 'ticket' => $ticket];
    }

    /**
     * FIX-S5-3: نام فایل امن برای هدر Content-Disposition.
     * CR/LF باید حذف شوند — addslashes آن‌ها را پوشش نمی‌دهد و PHP با هدر
     * چندخطی هدر را کامل رد می‌کند (Content-Disposition گم می‌شود)؛ هم‌راستا
     * با سیاست تک‌خطی FIX-S4-4 و validateFileName در core/Response.php.
     * نقل‌قول‌ها/backslash هم با addslashes امن می‌شوند.
     */
    public static function sanitizeDownloadName(string $downloadName): string
    {
        $clean = str_replace(["\r", "\n", "\0"], ' ', $downloadName);
        return addslashes($clean);
    }

    /** FIX-X85: خروجی امن فایل (پاک‌سازی بافر + هدرها) — مصرف مشترک هر دو کنترلر */
    public static function sendAttachmentFile(string $path, string $downloadName): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $mime = @mime_content_type($path) ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . self::sanitizeDownloadName($downloadName) . '"');
        header('Content-Length: ' . (string)filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
