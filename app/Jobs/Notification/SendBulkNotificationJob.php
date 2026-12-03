<?php

declare(strict_types=1);

namespace App\Jobs\Notification;

class SendBulkNotificationJob
{
    private ?\App\Contracts\OutboxServiceInterface $outbox;
    private \Core\Queue $queue;

    public function __construct(
        \Core\Queue $queue,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        $this->outbox = $outbox;
        $this->queue = $queue;
    }

/**
 * @param list<int> $userIds
 * @param array<string, mixed> $data
 */
public function handle(array $userIds, string $type, string $title, string $message, array $data = [], ?string $actionUrl = null): int
    {
        if (empty($userIds)) return 0;
        
        $chunks = array_chunk($userIds, 100);
        
        foreach ($chunks as $chunk) {
            $persistPayload = [
                'user_ids' => $chunk,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'data' => $data,
                'action_url' => $actionUrl,
                'action_text' => null,
                'priority' => 'normal',
                'scheduled_at' => null,
            ];

            // 🛡️ FIX-CH27: هویت پایدار رویداد FCM به ازای هر chunk منطقی —
            // قبلاً fcmPayload هیچ event_id نداشت و dedup دیسپچر (event_id/notif_id/
            // message_id) غیرفعال می‌ماند ⇒ retry پس از شکست جزئی دوباره به گیرندگان
            // موفقِ قبلی پیام می‌داد (پوش مضاعف + هزینهٔ دوبارهٔ provider).
            // کلید از محتوای chunk مشتق می‌شود ⇒ در retryهای همان جاب پایدار است.
            $fcmData = $data;
            if (!isset($fcmData['event_id']) || $fcmData['event_id'] === '' || !is_string($fcmData['event_id'])) {
                $chunkSeed = md5(implode(',', $chunk));
                $batchSeed = is_string($data['idempotency_key_prefix'] ?? null) ? (string)$data['idempotency_key_prefix'] : $type;
                $fcmData['event_id'] = substr(hash('sha256', implode('|', ['bulk_fcm', $batchSeed, $title, $message, (string)$actionUrl, $chunkSeed])), 0, 32);
            }

            $fcmPayload = [
                'channel' => 'fcm',
                'user_ids' => $chunk,
                'title' => $title,
                'message' => $message,
                'data' => $fcmData,
                'action_url' => $actionUrl,
                // FIX-R36-W3 (F-A12-19): type در payload فکِم هم برود تا dispatchBulk
                // بتواند گارد ترجیح per-user (isPushEnabled) را اعمال کند.
                'type' => $type,
            ];

            // Outbox-First: fan-out از طریق outbox
            if ($this->outbox) {
                // 🛡️ FIX-OUTBOX-JOB-CONTRACT (P0 — pre-existing): دادهٔ جاب زیر کلید «data»
                // (قرارداد شاخهٔ job در OutboxPublisher)؛ قبلاً زیر «notification» بود →
                // send() بدون آرگومان → TypeError → DLQ؛ ذخیرهٔ in-app و پوش FCM هرگز انجام نمی‌شد.
                //
                // FIX-A6-F5 (Audit Task 6-a): false از record() = قطعیِ ثبت outbox است،
                // نه موفقیت — throw می‌شود تا جاب retry شود و هرگز «N کاربر موفق»
                // گزارش نشود وقتی رکورد outbox اصلاً persist نشده (persist leg قبل از
                // fcm leg ثبت می‌شود تا شکست اول، بدون side-effect دومین leg رد شود).
                $persistRecorded = $this->outbox->record('notification', 0, 'notification.bulk_persist', [
                    'job' => \App\Jobs\PersistBulkInAppNotificationJob::class,
                    'data' => $persistPayload,
                ]);
                if (!$persistRecorded) {
                    throw new \RuntimeException(
                        'OutboxService::record returned false for notification.bulk_persist (chunk of ' . count($chunk) . ' users).'
                    );
                }
                $fcmRecorded = $this->outbox->record('notification', 0, 'notification.bulk_fcm', [
                    'job' => \App\Jobs\ProcessNotificationJob::class,
                    'data' => $fcmPayload,
                ]);
                if (!$fcmRecorded) {
                    throw new \RuntimeException(
                        'OutboxService::record returned false for notification.bulk_fcm (chunk of ' . count($chunk) . ' users).'
                    );
                }
            } else {
                // Fallback: queue مستقیم
                $this->queue->push(\App\Jobs\PersistBulkInAppNotificationJob::class, $persistPayload);
                $this->queue->push(\App\Jobs\ProcessNotificationJob::class, $fcmPayload);
            }
        }
        
        return count($userIds);
    }
}
