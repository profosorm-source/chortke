<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DisputeOpenedEvent;
use App\Services\Notification\NotificationService;
use App\Services\AuditTrail;
use App\Services\EscrowService;
use App\Contracts\LoggerInterface;
use Core\Container;
use Core\Database;

/**
 * DisputeListener - Handles dispute creation events
 * 
 * Decouples dispute management from:
 * - Admin notifications
 * - Fund freezing logic
 * - Audit logging
 * - Escalation workflows
 */
/**
 * ⚠️ الگوی رسمی (A4): وابستگی‌های سنگین عمداً به‌صورت lazy از Container گرفته
 * می‌شوند (سازنده فقط Container/Logger) تا از چرخه‌ی رویدادی
 * (Event → Service → dispatch → Listener) جلوگیری شود.
 * مرجع: docs/architecture_and_standards.md §۶
 */

class DisputeListener
{
    private Container $container;
    private LoggerInterface $logger;

    public function __construct(Container $container, LoggerInterface $logger) {
        $this->container = $container;
        $this->logger = $logger;
    }

    /**
     * Handle dispute.opened event
     * 
     * Freezes escrow funds
     * Notifies admins
     * Logs to audit trail
     * Triggers escalation workflow
     */
    public function handle(\Core\Event $event): void
    {
        // FIX-EVENT-WIRING-2: DisputeOpenedEvent از سرویس EscrowService از طریق
        // outbox با payload {buyer_id, escrow_id, order_id, order_type, reason}
        // ارسال می‌شود (بدون dispute_id/user_id). امضای قبلی تایپ‌دار TypeError
        // می‌داد و شرط قبلی (!dispute_id) حتی با امضای درست هم listener را
        // بی‌صدا رها می‌کرد. اکنون شناسه‌ی مرجع = dispute_id (جریان جدول
        // disputes) و در نبود آن escrow_id (جریان اختلاف اسکرو) است.
        try {
            $rawData = $event->getData();
            $data = is_array($rawData) ? $rawData : [];
            $disputeId = int_value($data['dispute_id'] ?? 0);
            $escrowId = int_value($data['escrow_id'] ?? 0);
            $orderId = int_value($data['order_id'] ?? 0);
            $userIdValue = $data['user_id'] ?? ($data['buyer_id'] ?? null);
            $userId = is_numeric($userIdValue) ? int_value($userIdValue) : null;
            $reason = str_value($data['reason'] ?? '');

            // شناسه‌ی مرجع: در جریان اختلاف escrow، dispute_id وجود ندارد و
            // escrow_id نقش شناسه‌ی مرجع را بازی می‌کند.
            $resourceId = $disputeId > 0 ? $disputeId : $escrowId;

            if ($resourceId <= 0) {
                $this->logger->warning('dispute.opened event missing required data', $data);
                return;
            }

            // The escrow state transition is already performed by the originating service.
            // This listener should only handle side effects, not re-run the dispute transition.
            // Log to audit trail
            $auditTrail = $this->container->make(AuditTrail::class);
            $auditTrail->logEvent([
                'user_id' => $userId,
                'action' => 'dispute.opened',
                'resource_id' => $resourceId,
                'metadata' => [
                    'dispute_id' => $disputeId ?: null,
                    'escrow_id' => $escrowId ?: null,
                    'order_id' => $orderId ?: null,
                    'reason' => $reason
                ]
            ]);

            // Notify admins
            $this->notifyAdmins($resourceId, $escrowId, $reason, $userId);

            // Mark in database for admin dashboard
            // FIX راند ۷۷ (ستون شبح): ستون‌های واقعی admin_alerts عبارت‌اند از (type, title, message, is_read);
            // alert_type/resource_id هرگز وجود نداشتند — شناسهٔ منبع در title ادغام شد.
            // 🛡️ FIX-S36-B15-S11: درج ضدتکرار — با rethrowِ جدید، retry ناشر می‌تواند
            // ردیف هشدار مضاعف بسازد؛ NOT EXISTS روی (type, title) این را می‌بندد.
            $db = $this->container->make(Database::class);
            $db->query(
                'INSERT INTO admin_alerts (type, title, message, created_at)
                 SELECT ?, ?, ?, NOW() FROM DUAL
                 WHERE NOT EXISTS (SELECT 1 FROM admin_alerts WHERE type = ? AND title = ?)',
                ['dispute_opened', "نزاع #{$resourceId}", "نزاع جدید #{$resourceId} برای escrow #{$escrowId}: {$reason}", 'dispute_opened', "نزاع #{$resourceId}"]
            );

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.DisputeListener.handle']);
            $this->logger->error('dispute.opened listener failed', [
                'error' => $e->getMessage(),
                'event' => $event->getData()
            ]);
            // 🛡️ FIX-S36-B15-S11: خطای اثر الزامی پس از logging دوباره پرتاب می‌شود تا
            // publisher retry/DLQ را فعال کند (retry ایمن: اثرهای این listener ضدتکرار شدند).
            throw $e;
        }
    }

    /**
     * Send notifications to admin users
     */
    private function notifyAdmins(int $disputeId, int $escrowId, string $reason, ?int $userId): void
    {
        try {
            $db = $this->container->make(Database::class);
            
            // 🛡️ FIX-EV-9 (بازبینی مجدد ایونت‌ها): فقط role='admin' انتخاب می‌شد و super_admin
            // (مدیر ارشد) هشدار نزاع را نمی‌گرفت — هم‌تراز با getAdminUsersIds در
            // SendToAdminsNotificationJob.
            $admins = $db->query(
                'SELECT id FROM users WHERE role IN (?, ?)',
                ['admin', 'super_admin']
            )->fetchAll();

            $notificationService = $this->container->make(NotificationService::class);

            foreach ($admins as $admin) {
                $notificationService->send(
                    $admin->id,
                    'dispute.admin_alert',
                    '⚠️ نزاع جدید',
                    // 🛡️ FIX-EV-9b: دفاع لایهٔ دوم (هم‌سو با FIX-S18-10) — reason کاربر-محور است.
                    strip_tags("نزاع #$disputeId برای کاربر #$userId در escrow #$escrowId\nدلیل: $reason"),
                    [
                        'dispute_id' => $disputeId,
                        'escrow_id' => $escrowId,
                        'user_id' => $userId
                    ]
                );
            }
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.DisputeListener.notifyAdmins']);
            $this->logger->error('Failed to notify admins about dispute', ['error' => $e->getMessage()]);
        }
    }
}
