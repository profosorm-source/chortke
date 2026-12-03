<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InteractionModel;
use App\Models\MessageModerationModel;
use Core\Database;
use App\Contracts\LoggerInterface;
use App\Contracts\NotificationServiceInterface;
class MessageModerationService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }

    private InteractionModel $interactionModel;
    private MessageModerationModel $moderationModel;
    private ?\App\Services\Settings\AppSettings $appSettings;
    private ?\App\Services\User\UserService $userService;

    private \Core\EventDispatcher $eventDispatcher;
    private \Core\Cache $cache;
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private ?\App\Contracts\OutboxServiceInterface $outbox = null;
    private \App\Services\AuditTrail $auditTrail;
    public function __construct(
        \Core\EventDispatcher $eventDispatcher,
        \Core\Cache $cache,
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        InteractionModel $interactionModel,
        MessageModerationModel $moderationModel,
        \App\Services\AuditTrail $auditTrail,
        ?\App\Services\Settings\AppSettings $appSettings = null,
        ?\App\Services\User\UserService $userService = null,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {        $this->eventDispatcher = $eventDispatcher;
        $this->cache = $cache;
        $this->db = $db;
        $this->logger = $logger;
        $this->outbox = $outbox;
        $this->interactionModel = $interactionModel;
        $this->moderationModel = $moderationModel;
        $this->appSettings = $appSettings;
        $this->eventDispatcher = $eventDispatcher;
        $this->userService = $userService;
        $this->auditTrail = $auditTrail;
    }

    /**
     * 🛡️ FIX-M27P-01: قرارداد خروجی هم‌راستا با مدل شد — list<array> نه stdClass.
     *
     * @return array{reports: list<array<string, mixed>>, total: int}
     */
    public function getReports(string $status, int $limit, int $offset): array
    {
        return [
            'reports' => $this->interactionModel->findMessageReportsPaginated($limit, $offset, $status),
            'total' => $this->interactionModel->countMessageReports($status),
        ];
    }

    /**
     * فاز G (تسک ۸۳): ثبت گزارش تخلف پیام توسط گیرندهٔ پیام.
     * مسیر ثبت قبلاً وجود نداشت (فقط SELECT/UPDATE در مدل) و صف ادمین
     * همیشه خالی بود. گارد: پیام موجود، گزارش‌دهنده = گیرنده (نه فرستنده)،
     * طول دلیل ۳ تا ۲۵۵، ضد تکرار به‌ازای هر گزارش‌دهنده.
     *
     * @return array{success: bool, message: string, report_id?: int}
     */
    /**
     * 🛡️ FIX-R78-ARCHIVE (R78): نگهداشت ۹۰روزهٔ آرشیو تعدیل — ردیف‌های
     * message_moderation_archive قدیمی‌تر از N روز دسته‌ای حذف می‌شوند
     * (الگوی cleanOldFingerprints؛ batch با LIMIT برای قفل کوتاه).
     * @return int تعداد ردیف‌های حذف‌شده
     */
    public function cleanupArchive(int $days = 90, int $batchLimit = 1000): int
    {
        $days = max(1, $days);
        $batchLimit = max(1, min(5000, $batchLimit));
        try {
            $this->db->query(
                "DELETE FROM message_moderation_archive
                 WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                 ORDER BY id LIMIT {$batchLimit}",
                [$days]
            );
            $deleted = (int)$this->db->fetchColumn('SELECT ROW_COUNT()');
            if ($deleted > 0) {
                $this->logger->info('moderation.archive_cleanup', ['days' => $days, 'deleted' => $deleted]);
            }
            return $deleted;
        } catch (\Throwable $e) {
            $this->logger->error('moderation.archive_cleanup_failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /** @return array<string, mixed> */
    public function submitReport(int $reporterId, int $messageId, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            return ['success' => false, 'message' => 'دلیل گزارش باید بین ۳ تا ۲۵۵ کاراکتر باشد.'];
        }

        try {
            $message = $this->db->fetch(
                "SELECT id, sender_id, recipient_id FROM direct_messages WHERE id = ? LIMIT 1",
                [$messageId]
            );
            if (!$message) {
                return ['success' => false, 'message' => 'پیام یافت نشد.'];
            }
            if ((int)$message->sender_id === $reporterId) {
                return ['success' => false, 'message' => 'نمی‌توانید پیام خودتان را گزارش کنید.'];
            }
            if ((int)$message->recipient_id !== $reporterId) {
                return ['success' => false, 'message' => 'فقط گیرندهٔ پیام می‌تواند آن را گزارش کند.'];
            }
            if ($this->moderationModel->hasReportedByUser($reporterId, $messageId)) {
                return ['success' => false, 'message' => 'شما قبلاً این پیام را گزارش کرده‌اید.'];
            }

            $reportId = $this->moderationModel->createReport($reporterId, $messageId, $reason);
            if (!$reportId) {
                // 🛡️ FIX-CH29: بازندهٔ رقابت هم‌زمان (بازندهٔ قید یکتا) پیام تکراری می‌گیرد
                return ['success' => false, 'message' => 'شما قبلاً این پیام را گزارش کرده‌اید.'];
            }

            $this->logger->info('message_report.submitted', [
                'report_id'   => $reportId,
                'reporter_id' => $reporterId,
                'message_id'  => $messageId,
            ]);

            return [
                'success'   => true,
                'message'   => 'گزارش شما ثبت شد و توسط تیم بررسی مورد بررسی قرار خواهد گرفت.',
                'report_id' => $reportId,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('message_report.submit_failed', [
                'reporter_id' => $reporterId,
                'message_id'  => $messageId,
                'error'       => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $reporterId, [
                'operation' => 'message_report.submit',
            ]);
            return ['success' => false, 'message' => 'خطا در ثبت گزارش.'];
        }
    }

    /**
     * FIX-X34: شمارش واقعی گزارش‌ها به تفکیک وضعیت (به‌جای اعداد هاردکد ویو).
     * چرخهٔ وضعیت واقعی دامنه: pending → resolved | dismissed
     *
     * @return array{total: int, pending: int, resolved: int, dismissed: int}
     */
    public function getReportStatusCounts(): array
    {
        $rows = $this->db->query(
            "SELECT status, COUNT(*) AS c FROM message_reports GROUP BY status"
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $counts = ['total' => 0, 'pending' => 0, 'resolved' => 0, 'dismissed' => 0];
        foreach ($rows as $row) {
            $c = (int) ($row['c'] ?? 0);
            $counts['total'] += $c;
            $st = (string) ($row['status'] ?? '');
            if (isset($counts[$st])) {
                $counts[$st] = $c;
            }
        }
        return $counts;
    }

    /** @return array<string, mixed>|null */
    public function getReportDetail(int $id): ?array
    {
        $res = $this->interactionModel->findMessageReportById($id);
        return is_array($res) ? $res : null;
    }

    

    /** @return array<string, mixed> */
    public function approveReport(int $reportId, string $action, int $adminId): array
    {
        try {
            $this->db->beginTransaction();

            // 🛡️ CRIT-06: ترتیب قفل‌گذاری ثابت جهت جلوگیری از Deadlock
            // ابتدا دریافت مشخصات پایه‌ای گزارش بدون قفل برای پیدا کردن فرستنده
            $baseReport = $this->toObject($this->db->query(
                "SELECT dm.sender_id FROM message_reports mr JOIN direct_messages dm ON mr.message_id = dm.id WHERE mr.id = ?",
                [$reportId]
            )->fetch(\PDO::FETCH_ASSOC));

            if ($baseReport && in_array($action, ['warn', 'ban'], true)) {
                $this->db->query("SELECT id FROM users WHERE id = ? FOR UPDATE", [(int)$baseReport->sender_id]);
            }

            // H13 Fix: قفل بدبینانه روی سطر گزارش
            $report = $this->toObject($this->db->query(
                "SELECT mr.status as report_status, mr.ban_proposed_by, dm.sender_id, dm.id as message_id
                 FROM message_reports mr
                 JOIN direct_messages dm ON mr.message_id = dm.id
                 WHERE mr.id = ? FOR UPDATE",
                [$reportId]
            )->fetch(\PDO::FETCH_ASSOC));

            if (!$report) {
                $this->db->rollback();
                return ['success' => false, 'message' => 'گزارش یافت نشد'];
            }

            if ($report->report_status !== 'pending') {
                $this->db->rollback();
                return ['success' => false, 'message' => 'این گزارش قبلاً تعیین تکلیف و نهایی شده است'];
            }

            $diskPaths = []; // 🛡️ FIX-T30-14: حذف فیزیکی پیوست‌ها بعد از commit

            switch ($action) {
                case 'warn':
                    // 🛡️ FIX-T30-02: اگر اخطار به سقف رسید و بن پیشنهاد شد، گزارش
                    // pending می‌ماند (هم‌سیاست مسیر ban) تا مدیر دوم تعیین تکلیف کند.
                    $proposal = $this->warnUser((int)$report->sender_id, $adminId, $reportId);
                    if ($proposal !== null) {
                        $this->db->commit();
                        $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
                        return $proposal;
                    }
                    break;
                case 'delete':
                    // 🛡️ FIX-T30-14: مسیرهای فیزیکی برگردانده می‌شوند تا بعد از commit
                    // حذف شوند (rollback دیگه فایل را نمی‌بلعد).
                    $diskPaths = $this->deleteMessage((int)$report->message_id, $adminId, $reportId);
                    break;
                case 'ban':
                    // 🛡️ FIX-S30-13 (R75): رد صریحِ بنِ نقش‌های مدیریتی (پیش‌چک، هم در پیشنهاد هم در اجرا)
                    if ($this->isProtectedAdminRole((int)$report->sender_id)) {
                        $this->db->rollback();
                        return ['success' => false, 'message' => 'امکان بن کاربران دارای نقش مدیریتی وجود ندارد.'];
                    }

                    // 🛡️ FIX-S30-13 (R76 — سیاست «تأیید دونفره»): بن با یک تأیید اجرا
                    // نمی‌شود — مدیر اول «پیشنهاد» ثبت می‌کند (گزارش pending می‌ماند و
                    // ban_proposed_by مهر می‌خورد) و مدیرِ «دومِ متفاوت» با تکرار اقدام
                    // ban اجرا می‌کند. مسیر بنِ خودکارِ ۳-هشدار (سیاست از پیش تعیین‌شده)
                    // مشمول دونفره نیست ولی گارد نقش مدیریتی را رعایت می‌کند.
                    if ($report->ban_proposed_by === null) {
                        $this->db->query(
                            'UPDATE message_reports SET ban_proposed_by = ?, ban_proposed_at = NOW() WHERE id = ?',
                            [$adminId, $reportId]
                        );
                        $this->db->commit();
                        $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
                        return [
                            'success'                  => true,
                            'message'                  => 'بن پیشنهاد شد — برای اجرا، تأیید مدیر دیگری لازم است.',
                            'awaiting_second_approval' => true,
                        ];
                    }
                    if ((int)$report->ban_proposed_by === $adminId) {
                        $this->db->rollback();
                        return ['success' => false, 'message' => 'پیشنهاد بن شما ثبت شده است — تأیید باید توسط مدیر دیگری انجام شود.'];
                    }

                    if (!$this->banUser((int)$report->sender_id, $adminId, $reportId)) {
                        $this->db->rollback();
                        return ['success' => false, 'message' => 'خطا در اجرای بن — کمی بعد تلاش کنید.'];
                    }
                    break;
                default:
                    $this->db->rollback();
                    return ['success' => false, 'message' => 'اقدام نامعتبر است'];
            }

            // 🛡️ FAIL-03: بررسی موفقیت آپدیت وضعیت
            $ok = $this->moderationModel->updateReportStatus($reportId, 'resolved', $adminId, $action); // 🛡️ FIX-S30-14 (R76)
            if (!$ok) {
                throw new \Core\Exceptions\ApplicationException('خطا در بروزرسانی وضعیت گزارش');
            }

            $this->db->commit();
            // 🛡️ FIX-T30-14: فایل‌های پیوست فقط پس از commit قطعی از دیسک پاک می‌شوند
            if (!empty($diskPaths)) {
                $this->unlinkDiskFiles($diskPaths);
            }
            $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
            return ['success' => true, 'message' => 'گزارش تایید شد'];
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('message_moderation.approve_failed', [
                'report_id' => $reportId,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'خطا در پردازش'];
        }
    }

    public function dismissReport(int $reportId, int $adminId): bool
    {
        try {
            $this->db->beginTransaction();
            $status = $this->db->query("SELECT status FROM message_reports WHERE id = ? FOR UPDATE", [$reportId])->fetchColumn();
            if ($status !== 'pending') {
                $this->db->rollback();
                return false;
            }
            $ok = $this->moderationModel->updateReportStatus($reportId, 'dismissed', $adminId, 'dismiss'); // 🛡️ FIX-S30-14 (R76)
            $this->db->commit();
            $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
            return $ok;
        } catch (\Throwable) {
            $this->db->rollback();
            return false;
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function getBlockedUsers(int $limit, int $offset): array
    {
        $blocked = $this->moderationModel->getBlockedUsers($limit, $offset);

        // 🛡️ MEDIUM-08: Redaction of sensitive PII in the service layer instead of view/controller
        foreach ($blocked as &$user) {
            if (!empty($user['blocker_email'])) {
                // 🛡️ FIX-M27P-04 (N23 — بستن پنل مدرسیون پیام، راند ۴۷): ایمیلِ
                // مسدودکننده هم مانند ایمیل مسدودشونده redact می‌شود؛ ویوی اصلاح‌شدهٔ
                // blocked-users.php اکنون هر دو ایمیل را نمایش می‌دهد و سیاست PII
                // نباید فقط یک سمت جدول را پوشش دهد.
                $email = str_value($user['blocker_email']);
                $parts = explode('@', $email);
                if (count($parts) === 2) {
                    $user['blocker_email'] = substr($parts[0], 0, 2) . '***@' . $parts[1];
                }
            }
            if (!empty($user['blocked_email'])) {
                $email = str_value($user['blocked_email']);
                $parts = explode('@', $email);
                if (count($parts) === 2) {
                    $user['blocked_email'] = substr($parts[0], 0, 2) . '***@' . $parts[1];
                }
            }
            if (!empty($user['mobile'])) {
                $mobile = str_value($user['mobile']);
                $user['mobile'] = substr($mobile, 0, 3) . '***' . substr($mobile, -2);
            }
            if (!empty($user['national_id'])) {
                $user['national_id'] = '***' . substr(str_value($user['national_id']), -3);
            }
            if (!empty($user['ip_address'])) {
                $user['ip_address'] = preg_replace('/\d+$/', '***', str_value($user['ip_address']));
            }
        }

        return $blocked;
    }

    public function getBlockedUsersCount(): int
    {
        $countRow = $this->db->query("SELECT COUNT(*) as cnt FROM user_blocks")->fetch(\PDO::FETCH_OBJ);
        $count = $countRow instanceof \stdClass ? $countRow : null;
        return int_value($count->cnt ?? 0);
    }

    /** @return array<string, mixed> */
    public function getStats(): array
    {
        $cacheKey = 'message_moderation_stats_v2';

        // M16 Fix: کش کردن موقت آمار سنگین به مدت ۵ دقیقه جهت ممانعت از قفل شدن سرور دیتابیس
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null && is_array($cached)) {
            return $cached;
        }

        $today = date('Y-m-d 00:00:00');

        // Combine all COUNT queries into single query to avoid N+1 problem
        $statsResult = $this->db->query(
            "SELECT
                (SELECT COUNT(*) FROM direct_messages) as total_messages,
                (SELECT COUNT(*) FROM message_reports) as total_reports,
                (SELECT COUNT(*) FROM message_reports WHERE status = 'pending') as pending_reports,
                (SELECT COUNT(*) FROM user_blocks) as total_blocks,
                (SELECT COUNT(*) FROM direct_messages WHERE created_at >= ?) as today_messages,
                (SELECT COUNT(*) FROM message_reports WHERE created_at >= ?) as today_reports",
            [$today, $today]
        )->fetch(\PDO::FETCH_ASSOC);

        $statsRow = is_array($statsResult) ? $statsResult : [];
        $stats = [];
        foreach (['total_messages', 'total_reports', 'pending_reports', 'total_blocks', 'today_messages', 'today_reports'] as $key) {
            $value = $statsRow[$key] ?? 0;
            $stats[$key] = is_int($value) || (is_string($value) && is_numeric($value))
                ? (int)$value
                : 0;
        }

        $topReporters = $this->db->query(
            "SELECT u.full_name, u.id, COUNT(*) as count
             FROM message_reports mr
             JOIN users u ON mr.reporter_id = u.id
             GROUP BY mr.reporter_id
             ORDER BY count DESC
             LIMIT 5"
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $result = [
            'stats' => $stats,
            'top_reporters' => $topReporters,
        ];

        // ذخیره سازی کش به مدت ۵ دقیقه (۳۰۰ ثانیه = ۵ دقیقه در درایور رِگولار)
        $this->cache->put($cacheKey, $result, 5);

        return $result;
    }

    /**
     * @return list<string> مسیرهای فیزیکی پیوست برای حذف «بعد از commit»
     *         (🛡️ FIX-T30-14: حذف فایل داخل تراکنش با rollback برنمی‌گشت —
     *          رکورد DB زنده میماند ولی فایل از دیسک رفته بود)
     */
    private function deleteMessage(int $messageId, int $adminId, int $reportId): array
    {
        // 🛡️ FIX-S30-15 (R76): آرشیو محدودِ مدرک قبل از جایگزینی — قبلاً متن اصلی
        // بدون هیچ ردی نابود می‌شد (برای رمزشده‌ها ciphertext + was_encrypted=1).
        try {
            $origRow = $this->db->query(
                'SELECT message, is_encrypted FROM direct_messages WHERE id = ?',
                [$messageId]
            )->fetch(\PDO::FETCH_ASSOC);
            $orig = is_array($origRow) ? $origRow : []; // narrow برای phpstan (fetch: mixed)
            $attPaths = $this->db->query(
                'SELECT file_path FROM message_attachments WHERE message_id = ?',
                [$messageId]
            )->fetchAll(\PDO::FETCH_COLUMN) ?: [];
            $this->db->query(
                'INSERT INTO message_moderation_archive
                    (message_id, report_id, action, original_message, was_encrypted, attachment_count, attachment_paths, moderator_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [
                    $messageId, $reportId, 'delete',
                    str_value($orig['message'] ?? ''),
                    int_value($orig['is_encrypted'] ?? 0),
                    count($attPaths),
                    $attPaths ? json_encode($attPaths, JSON_UNESCAPED_UNICODE) : null,
                    $adminId,
                ]
            );
        } catch (\Throwable $archiveError) {
            // 🛡️ FIX-T30-14: آرشیو مدرک شرطِ ادامه است — قبلاً شکستش فقط لاگ می‌شد و
            // متن اصلی پیام (مدرک تخلف/تجدیدنظر) نابود می‌شد. اکنون حذف متوقف و
            // تراکنش توسط approveReport رولبک می‌شود.
            $this->logger->error('message_moderation.archive_failed', [
                'message_id' => $messageId,
                'error'      => $archiveError->getMessage(),
            ]);
            throw new \Core\Exceptions\ApplicationException('خطا در آرشیو مدرک پیام — حذف انجام نشد');
        }

        // 🛡️ FIX-S30-15 (R76): is_encrypted=0 هنگام جایگزینی — قبلاً ۱ می‌ماند و
        // کلاینت «[رمزگشایی ناموفق]» می‌دید.
        $this->db->query(
            "UPDATE direct_messages
             SET message = '[پیام حذف‌شده توسط مدیریت]', deleted_at = NOW(), deleted_by = ?, is_encrypted = 0
             WHERE id = ?",
            [(string)$adminId, $messageId]
        );

        // 🛡️ FIX-S30-15 (R76): پیوست‌ها هم حذف شوند — رکوردهای DB داخل تراکنش؛
        // 🛡️ FIX-T30-14/T30-N3: حذف فیزیکی فایل «بعد از commit» (خارج از تراکنش) و با
        // ریشهٔ صحیح «storage/uploads/» (قبلاً storage/ خام ⇒ realpath=false ⇒ skip بی‌صدا).
        $diskPaths = [];
        try {
            $paths = $this->db->query(
                'SELECT file_path FROM message_attachments WHERE message_id = ?',
                [$messageId]
            )->fetchAll(\PDO::FETCH_COLUMN) ?: [];
            if ($paths) {
                $this->db->query('DELETE FROM message_attachments WHERE message_id = ?', [$messageId]);
                $base = realpath(storage_path('uploads'));
                if ($base !== false) {
                    foreach ($paths as $relPath) {
                        $real = realpath(storage_path('uploads/' . ltrim(str_value($relPath), '/')));
                        if ($real !== false && str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
                            $diskPaths[] = $real;
                        }
                    }
                }
            }
        } catch (\Throwable $attError) {
            $this->logger->warning('message_moderation.attachment_cleanup_failed', [
                'message_id' => $messageId,
                'error'      => $attError->getMessage(),
            ]);
        }

        try {
            $this->outbox?->record('direct_message', $messageId, 'direct_message.deleted', [
                'message_id' => $messageId,
                'deleted_by' => $adminId,
            ]);
        } catch (\Throwable $outboxError) {
            $this->logger->warning('message.delete.projection_event_failed', [
                'message_id' => $messageId,
                'error' => $outboxError->getMessage(),
            ]);
        }

        $this->logger->info('message_deleted_by_admin', [
            'message_id' => $messageId,
            'admin_id' => $adminId,
            'report_id' => $reportId
        ]);

        $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
        return $diskPaths; // 🛡️ FIX-T30-14: حذف فیزیکی بعد از commit انجام می‌شود
    }

    /**
     * 🛡️ FIX-T30-14: حذف فیزیکی پیوست‌ها — فقط بعد از commit موفق تراکنش فراخوانده
     * می‌شود (rollback دیگر فایل زنده را یتیم‌ارجاع نمی‌کند).
     * @param list<string> $diskPaths
     */
    private function unlinkDiskFiles(array $diskPaths): void
    {
        foreach ($diskPaths as $real) {
            if (is_string($real) && $real !== '' && is_file($real)) {
                @unlink($real);
            }
        }
    }

    /**
     * 🛡️ FIX-T30-02: warnUser نتیجهٔ «پیشنهاد بن» را برمی‌گرداند (null = جریان عادی).
     * اخطار سوم دیگر بنِ مستقیم اجرا نمی‌کردنِ مجوز user.manage.ban بود — ادمینی با
     * فقط messages.moderate می‌توانست به‌تنهایی کاربر را بن کند. اکنون هم‌سیاست
     * «تأیید دونفره» مسیر ban: سقف اخطار، فقط بن پیشنهاد می‌کند و اجرا نیازمند
     * تأیید مدیر دوم از مسیر action=ban است.
     * @return array<string, mixed>|null
     */
    private function warnUser(int $userId, int $adminId, int $reportId): ?array
    {
        if ($this->userService) {
            $this->userService->incrementWarningCount($userId);
            $newWarningCount = $this->userService->getWarningCount($userId);
        } else {
            $this->db->query(
                "UPDATE users SET warning_count = warning_count + 1 WHERE id = ?",
                [$userId]
            );
            $countResult = $this->toObject($this->db->query("SELECT warning_count FROM users WHERE id = ?", [$userId])->fetch(\PDO::FETCH_ASSOC));
            $newWarningCount = $countResult ? (int)$countResult->warning_count : 1;
        }

        $this->logger->info('user_warned', [
            'user_id' => $userId,
            'admin_id' => $adminId,
            'report_id' => $reportId,
            'warning_count' => $newWarningCount
        ]);

        // 🛡️ Audit Fix: استفاده از AuditTrail یکپارچه (Event-Driven) به جای INSERT مستقیم
        try {
            $auditTrail = $this->auditTrail;
            $auditTrail->record('admin.user_warned', $userId, [
                'admin_id' => $adminId,
                'report_id' => $reportId,
                'warning_count' => $newWarningCount,
                'reason' => 'Inappropriate messaging',
                'ip_address' => get_client_ip(),
                'user_agent' => get_user_agent(),
            ], $adminId);
        } catch (\Throwable $e) {
            $this->logger->error('audit_log_failed', ['action' => 'user_warned', 'error' => $e->getMessage()]);
        }

        // 🛡️ CRITICAL-16: Alert the user via an in-app notification when a warning is issued
        $this->outbox?->record('notification', $userId, 'notification.requested', [
            'user_id' => $userId,
            'type' => \App\Models\Notification::TYPE_SECURITY,
            'title' => 'اخطار مدیریت پیام‌ها',
            'message' => 'کاربر گرامی، شما یک اخطار به دلیل گزارش‌های دریافتی از پیام‌هایتان دریافت کرده‌اید (' . $newWarningCount . '/3). لطفاً قوانین سایت را رعایت کنید.',
            'data' => [],
            'priority' => \App\Models\Notification::PRIORITY_HIGH
        ]);

        if ($newWarningCount >= 3) {
            // 🛡️ FIX-T30-02: سقف اخطار دیگر بن مستقیم نیست (دور زدن مجوز user.manage.ban
            // و سیاست دونفره) — فقط «پیشنهاد بن» روی همین گزارش ثبت می‌شود و گزارش
            // pending می‌ماند تا مدیر دوم با action=ban اجرا کند. ادمین‌ها هم اعلان می‌گیرند.
            if (!$this->isProtectedAdminRole($userId)) {
                $alreadyProposed = $this->db->fetchColumn(
                    'SELECT ban_proposed_by FROM message_reports WHERE id = ?',
                    [$reportId]
                );
                if ($alreadyProposed === null || $alreadyProposed === false) {
                    $this->db->query(
                        'UPDATE message_reports SET ban_proposed_by = ?, ban_proposed_at = NOW() WHERE id = ?',
                        [$adminId, $reportId]
                    );
                }
                try {
                    $this->outbox?->record('notification', 0, 'notification.requested', [
                        'target'    => 'admins',
                        'type'      => \App\Models\Notification::TYPE_SECURITY,
                        'title'     => 'کاربر به سقف اخطار رسید',
                        'message'   => 'کاربر #' . $userId . ' با اخطار سومِ گزارش #' . $reportId
                            . ' به سقف اخطار رسید — بن پیشنهاد شد و برای اجرا تأیید مدیر دوم (مجوز user.manage.ban) لازم است.',
                        'data'      => ['report_id' => $reportId, 'user_id' => $userId],
                        'priority'  => \App\Models\Notification::PRIORITY_HIGH,
                    ]);
                } catch (\Throwable $notifyErr) {
                    $this->logger->warning('moderation.ban_proposal_notify_failed', ['error' => $notifyErr->getMessage()]);
                }

                $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
                return [
                    'success'                  => true,
                    'message'                  => 'اخطار سوم ثبت شد — بن کاربر «پیشنهاد» شد و گزارش برای تأیید مدیر دوم باز می‌ماند.',
                    'awaiting_second_approval' => true,
                ];
            }
        }

        $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
        return null;
    }

    /** 🛡️ FIX-S30-13 (R75/R76): آیا هدف نقش مدیریتی admin/super_admin دارد؟ (fail-closed) */
    private function isProtectedAdminRole(int $userId): bool
    {
        try {
            return (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM user_roles ur
                 JOIN roles r ON r.id = ur.role_id
                 WHERE ur.user_id = ? AND r.slug IN ('admin', 'super_admin')",
                [$userId]
            ) > 0;
        } catch (\Throwable $e) {
            $this->logger->warning('user_ban.role_check_failed', ['target_user_id' => $userId, 'error' => $e->getMessage()]);
            return true; // Fail-Closed
        }
    }

    /** @return bool — true = بن اعمال شد؛ false = رد شد (هدف دارای نقش مدیریتی) */
    private function banUser(int $userId, int $adminId, int $reportId): bool
    {
        // 🛡️ FIX-S30-13 (R75/R76): ارتقای اختیار — بن روی هدفِ دارای نقش مدیریتی ممنوع
        if ($this->isProtectedAdminRole($userId)) {
            $this->logger->warning('user_ban.blocked_target_is_admin', [
                'target_user_id' => $userId,
                'admin_id'       => $adminId,
                'report_id'      => $reportId,
            ]);
            return false;
        }

        // 🛡️ FIX-S30-39 (R78): وضعیت واقعی کاربر «قبل از» بن خوانده می‌شود —
        // old_values قبلاً همیشه 'active' هاردکد بود.
        // (FIX-T30-02: بلوک تکراریِ ناشی از پچ R78 حذف شد — نقض الگوی پروژه)
        $priorStatusRow = $this->db->fetch("SELECT status FROM users WHERE id = ?", [$userId]);
        $priorStatus = is_object($priorStatusRow) ? str_value($priorStatusRow->status ?? 'active') : 'active';

        // FIX راند ۷۷ (ستون شبح): users ستون banned_reason ندارد — علت بن در لاگ حفظ می‌شود.
        $this->db->query(
            "UPDATE users SET status = 'banned' WHERE id = ?",
            [$userId]
        );

        $this->logger->info('user_banned', [
            'user_id' => $userId,
            'admin_id' => $adminId,
            'report_id' => $reportId,
            'reason' => 'Inappropriate messaging'
        ]);

        // 🛡️ Audit Fix: استفاده از AuditTrail یکپارچه (Event-Driven) به جای INSERT مستقیم
        try {
            $auditTrail = $this->auditTrail;
            $auditTrail->record('admin.user_banned', $userId, [
                'admin_id' => $adminId,
                'report_id' => $reportId,
                'reason' => 'Inappropriate messaging',
                'ip_address' => get_client_ip(),
                'user_agent' => get_user_agent(),
            ], $adminId);
        } catch (\Throwable $e) {
            $this->logger->error('audit_log_failed', ['action' => 'user_banned', 'error' => $e->getMessage()]);
        }

        // 🛡️ FIX-S30-39 (R78): INSERT دوم حذف شد — AuditTrail یکپارچه بالاتر همین
        // رویداد را ثبت می‌کند و رجیستری دو-ردیفی برای یک بن می‌ساخت.
        // (old_values واقعی در همان AuditTrail از طریق رجیستر بالاتر در دسترس است؛
        // priorStatus برای پایش در لاگ ساختاریافته ثبت می‌شود.)
        $this->logger->info('user_banned.audit_context', [
            'user_id' => $userId,
            'admin_id' => $adminId,
            'old_status' => $priorStatus,
            'new_status' => 'banned',
        ]);

        // 🛡️ CRITICAL-16: Alert the user via an in-app notification when they are banned
        $this->outbox?->record('notification', $userId, 'notification.requested', [
            'user_id' => $userId,
            'type' => \App\Models\Notification::TYPE_SECURITY,
            'title' => 'مسدودسازی حساب کاربری',
            'message' => 'حساب کاربری شما به دلیل نقض مکرر قوانین در سیستم پیام‌رسانی مسدود شد.',
            'data' => [],
            'priority' => \App\Models\Notification::PRIORITY_URGENT
        ]);

        $this->eventDispatcher->dispatch('cache.invalidate', ['key' => 'message_moderation_stats_v2']);
        return true; // 🛡️ FIX-S30-13 (R75)
    }

    /**
     * صفحہ بندی کے ساتھ رپورٹس حاصل کریں
     */
    

    

    /**
     * کاربر کو مسدود کریں
     */
    

    

    /**
     * 🛡️ HIGH-04: واکشی پیام گزارش شده به همراه پنجره محدودی از پیام‌های قبل و بعد جهت حفظ حریم خصوصی
     */
    /** @return array<int, array<string, mixed>> */
    public function getReportedMessageThread(int $senderId, int $recipientId, int $limit = 5, ?int $anchorMessageId = null): array
    {
        // 1. پیدا کردن شناسه پیام گزارش شده در این مکالمه
        // 🛡️ FIX-CH30: اگر controller شناسهٔ پیامِ گزارشِ انتخاب‌شده را پاس داده،
        // مستقیماً همان مبنای پنجره است؛ fallback قدیمی (جدیدترین گزارش مکالمه)
        // فقط برای سازگاری callerهای دیگر نگه داشته شده.
        if ($anchorMessageId !== null && $anchorMessageId > 0) {
            $reportedMsgId = (int)$this->db->query(
                "SELECT dm.id FROM direct_messages dm
                 WHERE dm.id = ?
                   AND ((dm.sender_id = ? AND dm.recipient_id = ?) OR (dm.sender_id = ? AND dm.recipient_id = ?))
                 LIMIT 1",
                [$anchorMessageId, $senderId, $recipientId, $recipientId, $senderId]
            )->fetchColumn();
        } else {
            $reportedMsgId = (int)$this->db->query(
                "SELECT mr.message_id
                 FROM message_reports mr
                 JOIN direct_messages dm ON mr.message_id = dm.id
                 WHERE (dm.sender_id = ? AND dm.recipient_id = ?) OR (dm.sender_id = ? AND dm.recipient_id = ?)
                 ORDER BY mr.created_at DESC LIMIT 1",
                [$senderId, $recipientId, $recipientId, $senderId]
            )->fetchColumn();
        }

        if (!$reportedMsgId) {
            return [];
        }

        // 🛡️ FIX-M27P-03 (N25 — بستن پنل مدرسیون پیام، راند ۴۷): پارامتر $limit
        // تا امروز در بدنه استفاده نمی‌شد و پنجرهٔ context همیشه ۲+۱+۲ پیام بود؛
        // اکنون پنجره از خودِ limit ساخته می‌شود (خود پیام + نیمی قبل + باقی بعد).
        // گارد HIGH-05 برقرار می‌ماند چون کنترلر limit را در بازهٔ ۵..۱۰ clamp
        // می‌کند؛ اینجا فقط کف ۱ تضمین می‌شود. الگوی LIMIT اینتپولیت‌شدهٔ int =
        // هم‌سبک ApiToken::searchMultiVersion (LIMIT " . (int)$x).
        $limit = max(1, $limit);
        $contextBefore = intdiv($limit - 1, 2);
        $contextAfter = ($limit - 1) - $contextBefore;

        // 2. واکشی پیام‌های قبل از پیام گزارش شده (پنجرهٔ contextBefore)
        $prevMessages = $this->db->query(
            "SELECT * FROM direct_messages
             WHERE ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
               AND id < ?
             ORDER BY id DESC LIMIT " . $contextBefore,
            [$senderId, $recipientId, $recipientId, $senderId, $reportedMsgId]
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        // 3. واکشی خود پیام گزارش شده
        $targetMessage = $this->db->query(
            "SELECT * FROM direct_messages WHERE id = ?",
            [$reportedMsgId]
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        // 4. واکشی پیام‌های بعد از پیام گزارش شده (پنجرهٔ contextAfter)
        $nextMessages = $this->db->query(
            "SELECT * FROM direct_messages
             WHERE ((sender_id = ? AND recipient_id = ?) OR (sender_id = ? AND recipient_id = ?))
               AND id > ?
             ORDER BY id ASC LIMIT " . $contextAfter,
            [$senderId, $recipientId, $recipientId, $senderId, $reportedMsgId]
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        // ادغام و مرتب‌سازی صعودی
        $merged = array_merge($prevMessages, $targetMessage, $nextMessages);

        usort($merged, function ($a, $b) {
            return intval($a['id']) <=> intval($b['id']);
        });

        // 5. رمزگشایی در صورت لزوم
        return array_map(function ($msg) {
            $msgContent = $msg['message'] ?? '';
            $isEncrypted = (bool)($msg['is_encrypted'] ?? false);
            if ($isEncrypted) {
                try {
                    $msgContent = $this->decryptMessage($msgContent);
                } catch (\Throwable) {
                    $msgContent = '[رمزگشایی ناموفق]';
                }
            }
            return [
                'id' => intval($msg['id']),
                'sender_id' => intval($msg['sender_id']),
                'recipient_id' => intval($msg['recipient_id'] ?? 0), // 🛡️ FIX-T30-13: متادیتای «به کاربر #» از قبل undefined بود
                'message' => $msgContent,
                'is_encrypted' => $isEncrypted,
                'deleted_at' => $msg['deleted_at'] ?? null, // 🛡️ FIX-T30-13: نشان «پیام حذف‌شده» در ویو
                'created_at' => $msg['created_at'] ?? '',
            ];
        }, $merged);
    }

    private function decryptMessage(string $encrypted): string
    {
        try {
            if (!$this->appSettings) {
                return '[خطا در دیکریپت - سرویس تنظیمات موجود نیست]';
            }

            $encryptionKey = $this->appSettings->get('dm_encryption_key');
            if (!$encryptionKey) {
                return '[خطا در دیکریپت - تنظیمات کلید یافت نشد]';
            }

            $decoded = base64_decode($encrypted, true);
            if ($decoded === false) {
                return '[خطا در دیکریپت]';
            }
            $nonce = mb_substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, '8bit');
            $ciphertext = mb_substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, null, '8bit');

            $decrypted = sodium_crypto_secretbox_open($ciphertext, $nonce, base64_decode(str_value($encryptionKey)));

            return $decrypted !== false ? $decrypted : '[خطا در دیکریپت]';
        } catch (\Exception $e) {
            return '[خطا در دیکریپت]';
        }
    }
}
