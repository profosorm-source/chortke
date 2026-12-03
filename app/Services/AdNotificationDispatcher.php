<?php

namespace App\Services;

use Core\Database;
use App\Services\Notification\NotificationService;
use App\Contracts\LoggerInterface;
use App\Contracts\CacheInterface;
use App\Services\Ads\AdsBudgetSettlementService;

/**
 * AdNotificationDispatcher - Responsible for transmitting ad notification campaigns in the background.
 */
class AdNotificationDispatcher
{


    private \App\Contracts\LoggerInterface $logger;
    private \Core\Cache $cache;
    private \Core\Database $db;
    private NotificationService $notificationService;
    private AdsBudgetSettlementService $adsBudgetSettlementService;
    /** 🛡️ FIX-CH21: outbox برای رکورد reconciliation durable (اختیاری؛ غیبت = لاگ) */
    private ?\App\Contracts\OutboxServiceInterface $outbox = null;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        \Core\Cache $cache,
        \Core\Database $db,
        NotificationService $notificationService,
        AdsBudgetSettlementService $adsBudgetSettlementService,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {        $this->logger = $logger;
        $this->cache = $cache;
        $this->db = $db;
        $this->notificationService = $notificationService;
        $this->adsBudgetSettlementService = $adsBudgetSettlementService;
        $this->outbox = $outbox;

        
    }

    /**
     * Scans pending active notification campaigns and delivers them in parallel batches.
     *
     * @return array<string, mixed>
     */
    public function processAdNotifications(): array
    {
        $stats = ['ads_processed' => 0, 'total_sent' => 0];
        
        // 🚀 Owner-verified Distributed Lock (Findings #1 & #6)
        $lockKey = 'ad_notification_process';
        if (!$this->cache->lock($lockKey, 300, 0)) {
            $this->logger->info('ad_process_locked', ['message' => 'Another ad process is already running.']);
            return $stats;
        }

        try {
            // 1. Find active notification ads that are approved and not yet completed
            $activeAds = $this->db->fetchAll(
                "SELECT id, title, type, status, remaining_budget, impressions, restrictions, link FROM ads WHERE type = 'notification' AND status = 'active' AND remaining_budget > 0 LIMIT 5"
            ) ?: [];

            if (empty($activeAds)) {
                return $stats;
            }

            $notificationQueue = []; // OUTBOX PATTERN: Store notifications to send after transaction

            foreach ($activeAds as $ad) {
                $restrictions = (array)(json_decode($ad->restrictions ?? '', true) ?? []) ?: [];

                // FIX-R2-21: scheduled_time restrictions قبلاً فقط ذخیره می‌شد و هیچ‌جا
                // خوانده نمی‌شد — آگهی بلافاصله پس از active شدن ارسال می‌شد نه در زمان
                // انتخابی. اکنون اگر زمان آینده است، این دور skip می‌شود (بدون شارژ،
                // بدون تغییر cursor) و در اجراهای بعدی پس از رسیدن زمان ارسال می‌شود.
                $scheduledTimeRaw = $restrictions['scheduled_time'] ?? null;
                if (is_string($scheduledTimeRaw) && trim($scheduledTimeRaw) !== '') {
                    $scheduledTs = strtotime($scheduledTimeRaw);
                    if ($scheduledTs !== false && $scheduledTs > time()) {
                        $this->logger->info('ad_push_scheduled_skip', [
                            'ad_id' => (int)$ad->id,
                            'scheduled_time' => $scheduledTimeRaw,
                        ]);
                        continue;
                    }
                }
                
                $where = ["ud.fcm_token IS NOT NULL", "LENGTH(ud.fcm_token) > 10", "u.status = 'active'"];
                $params = [];
                
                if (!empty($restrictions['age_min'])) {
                    $where[] = "TIMESTAMPDIFF(YEAR, u.birth_date, CURDATE()) >= ?";
                    $params[] = $restrictions['age_min'];
                }
                if (!empty($restrictions['age_max'])) {
                    $where[] = "TIMESTAMPDIFF(YEAR, u.birth_date, CURDATE()) <= ?";
                    $params[] = $restrictions['age_max'];
                }
                if (!empty($restrictions['regions']) && is_array($restrictions['regions'])) {
                    $validRegions = array_values(array_filter($restrictions['regions'], fn($r) => is_string($r) || is_numeric($r)));
                    if (!empty($validRegions)) {
                        $regionPlaceholders = array_fill(0, count($validRegions), '?');
                        $where[] = "u.region IN (" . implode(',', $regionPlaceholders) . ")";
                        $params = array_merge($params, array_map('strval', $validRegions));
                    }
                }
                $allowedGenders = ['male', 'female', 'other'];
                if (!empty($restrictions['gender']) && in_array($restrictions['gender'], $allowedGenders, true)) {
                    $where[] = "u.gender = ?";
                    $params[] = $restrictions['gender'];
                }
                
                // Finding #8 Fix: Keyset pagination based on last_processed_user_id rather than shifting impression offset
                $lastUserId = (int)($restrictions['last_processed_user_id'] ?? 0);
                $where[] = "u.id > ?";
                $params[] = $lastUserId;

                $whereClause = implode(' AND ', $where);
                $limit = 100;
                
                $userQuery = "SELECT DISTINCT u.id FROM users u
                             JOIN user_devices ud ON u.id = ud.user_id
                             WHERE {$whereClause}
                             ORDER BY u.id ASC
                             LIMIT ?";
                
                $params[] = $limit;
                
                $userRows = $this->db->fetchAll($userQuery, $params) ?: [];

                if (empty($userRows)) {
                    $this->adsBudgetSettlementService->refundRemainingBudget((int)$ad->id, 'completed', 'اتمام مخاطبان نوتیفیکیشن تبلیغاتی', 'system');
                    continue;
                }

                $userIds = array_map('intval', array_column($userRows, 'id'));
                $maxUserIdInBatch = max($userIds);

                // FIX-N02/R2-19: cursor دیگر «قبل» از شارژ/ارسال پیش‌نویس نمی‌شود.
                // قبلاً cursor به maxUserIdInBatch می‌رفت و اگر شارژ یا ارسال شکست
                // می‌خورد، آن گیرندگان برای همیشه skip می‌شدند. اکنون cursor فقط پس از
                // موفقیتِ ارسال، تا آخرین گیرندهٔ واقعاً پردازش‌شده جلو می‌رود.
                $batchIdemKey = 'notif_batch_ad_' . (int)$ad->id . '_' . $maxUserIdInBatch . '_' . md5(implode(',', $userIds));

                $notificationQueue[] = [
                    'ad_id' => (int)$ad->id,
                    'user_ids' => $userIds,
                    'max_user_id' => $maxUserIdInBatch,
                    'restrictions' => $restrictions,
                    'title' => $ad->title,
                    'body' => $restrictions['push_body'] ?? 'برای مشاهده کلیک کنید',
                    'link' => $ad->link ?? '#',
                    'idem_key' => $batchIdemKey,
                ];
                
                $stats['ads_processed']++;
                $this->logger->info('ad_push_queued', ['ad_id' => $ad->id, 'count' => count($userIds)]);
            }

            // Finding #7 Fix: batch idempotency tracking
            // FIX-S26-P2-5 (consume-اول): ترتیب قبلی «ارسال → شارژ» بود؛ شکست شارژ
            // (بودجهٔ ناکافی، escrow خالی، خطای DB) یعنی نوتیفهای تحویل‌شدهٔ رایگان +
            // گم‌شدن رخداد مالی. اکنون شارژ اتمیک (debit + ad_delivery_events با کلید
            // idempotency بچ) «قبل» از ارسال انجام می‌شود؛ شکست شارژ = ارسال نمی‌شود.
            // duplicate=true یعنی این بچ قبلاً شارژ/پردازش شده → ارسال مجدد ممنوع.
            foreach ($notificationQueue as $notification) {
                $units = count($notification['user_ids']);
                try {
                    $consume = $this->adsBudgetSettlementService->consumeDeliveryBudget(
                        $notification['ad_id'],
                        'notification',
                        'delivery',
                        (float)$units,
                        null,
                        ['source' => 'ad_notification_dispatcher', 'notification_batch' => $notification['idem_key']],
                        $notification['idem_key']
                    );
                    if (!($consume['success'] ?? false)) {
                        $this->logger->warning('ad_push_charge_failed_skip_send', [
                            'ad_id' => $notification['ad_id'],
                            'units' => $units,
                            'reason' => str_value($consume['message'] ?? ''),
                        ]);
                        continue;
                    }
                    if (($consume['duplicate'] ?? false) === true) {
                        // FIX-N02/R2-19: بچِ همسان قبلاً پردازش (شارژ/ارسال) شده —
                        // cursor جلو می‌رود تا حلقهٔ انتخاب همان گیرندگان بی‌نهایت نماند.
                        $this->advanceAdCursor((int)$notification['ad_id'], (array)$notification['restrictions'], (int)$notification['max_user_id']);
                        $this->logger->info('ad_push_batch_already_charged_skip_send', [
                            'ad_id' => $notification['ad_id'],
                            'batch' => $notification['idem_key'],
                        ]);
                        continue;
                    }

                    // 🔧 FIX 8-c (M — units budget respected): consumeDeliveryBudget به دلیل
                    // کفایت بودجه ممکن است کمتر از units درخواستی شارژ کند و واحدهای
                    // «پرداخت‌شده» را در 'units' برگرداند. قبلاً همین‌جا نادیده گرفته می‌شد و
                    // sendBulk به همهٔ گیرندگان می‌فرستاد (مثلاً ۱۰۰ نوتیف با شارژ ۶۰ واحد).
                    // اکنون بچِ گیرندگان دقیقاً به اندازهٔ واحدهای شارژشده برش می‌خورد
                    // (units→recipients: هر واحد = یک گیرنده، همان معناشناسی count(user_ids))
                    // و هیچ‌گاه از بودجهٔ پرداخت‌شده فراتر نمی‌رود؛ برش در لاگ ثبت می‌شود.
                    $chargedUnits = max(0, (int)round(float_value($consume['units'] ?? 0)));
                    if ($chargedUnits <= 0) {
                        $this->logger->warning('ad_push_zero_charged_units_skip_send', [
                            'ad_id' => $notification['ad_id'],
                            'batch' => $notification['idem_key'],
                        ]);
                        continue;
                    }
                    $recipientIds = $notification['user_ids'];
                    if ($chargedUnits < $units) {
                        // نگه‌داشتن ترتیب keyset (u.id ASC): اولین N گیرندهٔ همان بچِ شارژشده.
                        $recipientIds = array_slice($recipientIds, 0, $chargedUnits);
                        $this->logger->warning('ad_push_recipients_truncated_to_budget', [
                            'ad_id'          => $notification['ad_id'],
                            'batch'          => $notification['idem_key'],
                            'requested_units' => $units,
                            'charged_units'  => $chargedUnits,
                            'skipped_units'  => $units - $chargedUnits,
                        ]);
                    }

                    // FIX-N04: هویت پایدار نوتیفیکیشن به پایپ‌لاین پاس داده می‌شود —
                    // prefix بچ، در PersistBulkInAppNotificationJob به کلید per-user
                    // تبدیل می‌شود تا retryهای outbox (bulk_persist/bulk_fcm) به‌جای
                    // ردیف تکراری/پوش مضاعف، از idempotency_key موجود در جدول
                    // notifications استفاده کنند.
                    try {
                        $sentCount = $this->notificationService->sendBulk(
                            $recipientIds,
                            'marketing',
                            $notification['title'],
                            $notification['body'],
                            [
                                'ad_id' => $notification['ad_id'],
                                'idempotency_key_prefix' => $notification['idem_key'],
                                // 🛡️ FIX-CH10: واحدهای شارژشدهٔ بچ به پایپ‌لاین تحویل
                                // پاس داده می‌شود تا جبرانِ شکستِ قطعیِ async (DLQ)
                                // بداند مبنای تسویه چه بود (شارژ = تحویل نبود).
                                'charged_units' => $chargedUnits,
                            ],
                            $notification['link']
                        );
                    } catch (\Throwable $sendError) {
                        // FIX-N03/R2-20: شارژ انجام شده ولی ارسال به‌کلی شکست خورد —
                        // قبلاً پول سوخته می‌ماند. اکنون واحدهای شارژشده استرداد می‌شوند
                        // و بچ بسته می‌شود (cursor جلو می‌رود تا بچِ مُرده گیر نکند).
                        $syncRefund = $this->adsBudgetSettlementService->refundDeliveryUnits(
                            (int)$notification['ad_id'],
                            'notification',
                            (float)$chargedUnits,
                            'dispatch_failed: ' . mb_substr($sendError->getMessage(), 0, 160),
                            'system',
                            $notification['idem_key'] . ':refund',
                            ['batch' => $notification['idem_key']]
                        );
                        // 🛡️ FIX-CH21: شکستِ refund نادیده نمی‌شود — اگر استرداد به‌دلیل
                        // نبود escrow/خطای مالی success=false داد، cursor جلو نمی‌رود
                        // و استثنا با جزئیات پرتاب می‌شود تا بچ قابل‌retry/آشتی بماند.
                        if (!empty($syncRefund['success'])) {
                            $this->advanceAdCursor((int)$notification['ad_id'], (array)$notification['restrictions'], (int)$notification['max_user_id']);
                        } else {
                            $this->logger->error('ad_push_refund_failed_cursor_held', [
                                'ad_id' => $notification['ad_id'],
                                'batch' => $notification['idem_key'],
                                'charged_units' => $chargedUnits,
                                'refund' => $syncRefund,
                            ]);
                        }
                        throw $sendError;
                    }
                    $sentCount = max(0, (int)$sentCount);
                    if ($sentCount < $chargedUnits) {
                        // FIX-N03/R2-20: shortfall = شارژ کامل، صف‌شدنِ ناقص — به‌ازای
                        // هر واحد تحویل‌نشده استرداد انجام می‌شود (پول + حق تحویل).
                        $shortfallUnits = $chargedUnits - $sentCount;
                        $refundResult = $this->adsBudgetSettlementService->refundDeliveryUnits(
                            (int)$notification['ad_id'],
                            'notification',
                            (float)$shortfallUnits,
                            'dispatch_shortfall',
                            'system',
                            $notification['idem_key'] . ':refund',
                            ['batch' => $notification['idem_key'], 'charged_units' => $chargedUnits, 'delivered_units' => $sentCount]
                        );
                        // 🛡️ FIX-CH21: در شکستِ refund، cursor نگه داشته می‌شود تا بچ
                        // قابل‌آشتی بماند؛ رکورد reconciliation durable هم ثبت می‌شود.
                        if (empty($refundResult['success'])) {
                            $this->logger->error('ad_push_shortfall_refund_failed_cursor_held', [
                                'ad_id' => $notification['ad_id'],
                                'batch' => $notification['idem_key'],
                                'shortfall_units' => $shortfallUnits,
                                'refund' => $refundResult,
                            ]);
                            try {
                                $this->outbox?->record('ad', (int)$notification['ad_id'], 'ad.delivery_refund_reconcile', [
                                    'ad_id' => (int)$notification['ad_id'],
                                    'batch' => $notification['idem_key'],
                                    'shortfall_units' => $shortfallUnits,
                                    'reason' => 'shortfall_refund_failed',
                                    'refund_error' => str_value($refundResult['message'] ?? ''),
                                ]);
                            } catch (\Throwable $outboxError) {
                                $this->logger->error('ad_push_refund_reconcile_record_failed', ['error' => $outboxError->getMessage()]);
                            }
                            continue; // بدون پیشروی cursor — اجرای بعدی دوباره تلاش می‌کند
                        }
                        $this->logger->warning('ad_push_delivery_shortfall_refunded', [
                            'ad_id' => $notification['ad_id'],
                            'charged_units' => $chargedUnits,
                            'delivered_units' => $sentCount,
                            'refund' => $refundResult,
                        ]);
                    }
                    // FIX-N02/R2-19: cursor فقط تا آخرین گیرندهٔ واقعاً صف‌شده جلو
                    // می‌رود؛ دنبالهٔ برش‌خوردهٔ بودجه در اجرای بعدی دوباره انتخاب می‌شود.
                    $this->advanceAdCursor((int)$notification['ad_id'], (array)$notification['restrictions'], max($recipientIds));
                    $stats['total_sent'] += $sentCount;
                    $this->logger->info('ad_push_delivered', ['ad_id' => $notification['ad_id'], 'count' => $sentCount]);
                } catch (\Throwable $notifError) {
                    $this->logger->error('ad_notification_failed', ['ad_id' => $notification['ad_id'], 'error' => $notifError->getMessage()]);
                }
            }

        } catch (\Throwable $e) {
            $this->logger->error('ad_push_cron_fail', ['error' => $e->getMessage()]);
        } finally {
            $this->cache->unlock($lockKey);
        }

        return $stats;
    }

    /**
     * FIX-N02/R2-19: جلو بردن cursor keyset فقط تا آخرین گیرندهٔ پردازش‌شده.
     * restrictions جدید شامل مقدار قبلی + last_processed_user_id به‌روز است.
     * @param array<string, mixed> $restrictions
     */
    private function advanceAdCursor(int $adId, array $restrictions, int $lastProcessedUserId): void
    {
        if ($lastProcessedUserId <= 0) {
            return;
        }
        $previous = int_value($restrictions['last_processed_user_id'] ?? 0);
        if ($lastProcessedUserId <= $previous) {
            return; // هرگز عقب‌تر نرو؛ ترتیب keyset حفظ می‌شود
        }
        $restrictions['last_processed_user_id'] = $lastProcessedUserId;
        try {
            $this->db->query(
                "UPDATE ads SET restrictions = ? WHERE id = ?",
                [json_encode($restrictions, JSON_UNESCAPED_UNICODE), $adId]
            );
        } catch (\Throwable $cursorError) {
            $this->logger->warning('ad_push_cursor_advance_failed', [
                'ad_id' => $adId,
                'last_processed_user_id' => $lastProcessedUserId,
                'error' => $cursorError->getMessage(),
            ]);
        }
    }
}
