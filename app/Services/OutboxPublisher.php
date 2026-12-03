<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use Core\Database;
use Core\Queue;
use Core\EventDispatcher;

/**
 * OutboxPublisher - نسخه بهبود یافته فاز ۵ (Section 8.1)
 *
 * تغییرات واقعی:
 * - Retry policy قوی‌تر با exponential backoff
 * - DLQ routing برای failed events
 * - Integration با UnifiedRateLimit (اگر وجود داشته باشد)
 * - Logging دقیق‌تر
 *
 * FIX-M6-02 (قرارداد تحویل — مستندسازی صادقانه):
 *   این publisher معناشناسی «حداقل یک‌بار» (at-least-once) دارد، نه
 *   exactly-once. پنجرهٔ crash بین اثر بیرونیِ موفق (publishEvent) و ثبت
 *   نهایی (markAsPublished) ذاتاً غیرقابل‌حذف است (اثر بیرونی تراکنشی با
 *   UPDATE outbox_events نیست). حفاظ‌های لایه‌ای:
 *   - قفل publisher fail-closed در مسیر نظارت‌شدهٔ CLI (FIX-CMD062/063)
 *   - heartbeat اتمیک قفل با compare-token (FIX-R36-W3/F-A11-11)
 *   - claim اتمیک event با FOR UPDATE SKIP LOCKED (reserveOne)
 *   - zombie recovery با پنجرهٔ ۷ دقیقه‌ای + سقف تلاش + DLQ
 *   - FIX-M6-02: هر جاب منتشرشده از outbox، شناسهٔ رکورد مبدأ را در
 *     payload['data']['_outbox_event_id'] می‌بیند تا consumer/handler بتواند
 *     اثر جانبی خودش را بر مبنای آن idempotent کند (توصیهٔ گزارش ماژول ۶).
 */
class OutboxPublisher
{
    private const ALLOWED_NOTIFICATION_METHODS = ['send', 'sendToAdmins'];

    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) {
            /** @var \stdClass $data */
            return $data;
        }
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }


    private const MAX_ATTEMPTS = 5;
    // FIX-R36-W3 (F-A11-11): heartbeat قفل publisher — TTL همان ۳۰۰s موجود است و
    // هر PUBLISHER_LOCK_HEARTBEAT_SECONDS ثانیه اتمیک تمدید می‌شود (extend با
    // compare-token). بازهٔ ۶۰s یعنی حتی چند تمدیدِ ناموفقِ پیاپی هم فرصت
    // واگذاریِ امن می‌گذارد و هزینهٔ Redis ناچیز است (حداکثر ۴ فراخوانی در دورِ
    // ۵۰ رویدادیِ نرمال).
    private const PUBLISHER_LOCK_TTL_SECONDS = 300;
    private const PUBLISHER_LOCK_HEARTBEAT_SECONDS = 60;
    // FIX-X347 (راند ۸۵): آستانهٔ DLQ باید دقیقاً برابر بودجهٔ تلاش باشد. قبلاً ۳ بود
    // در حالی که شرط reserveOne پنجرهٔ attempts < MAX_ATTEMPTS(۵) را باز می‌کند؛
    // نتیجه: بودجهٔ مؤثر فقط ۲ تلاش بود (تلاش سوم بلافاصله DLQ می‌شد و تلاش‌های
    // ۴ و ۵ هرگز اجرا نمی‌شدند). قرارداد جدید: هر رویداد دقیقاً MAX_ATTEMPTS بار
    // تلاش می‌شود (attempts = 1..5) و در پنجمین شکست به DLQ می‌رود؛
    // DLQ_THRESHOLD = MAX_ATTEMPTS یعنی reserve و DLQ کاملاً هم‌راستا‌اند.
    private const DLQ_THRESHOLD = self::MAX_ATTEMPTS;
    private const MAX_RETRY_DELAY_SECONDS = 3600;

    private \App\Contracts\LoggerInterface $logger;
    private \Core\Database $db;
    private Queue $queue;
    private EventDispatcher $events;
    private ?\App\Contracts\NotificationServiceInterface $notificationService = null;
    private ?\App\Services\DistributedLockService $lockService = null;

    public function __construct(
        \Core\Database $db,
        Queue $queue,
        EventDispatcher $events,
        \App\Contracts\LoggerInterface $logger,
        ?\App\Services\DistributedLockService $lockService = null
    ) {
        $this->db = $db;
        $this->queue = $queue;
        $this->events = $events;
        $this->logger = $logger;
        $this->lockService = $lockService;
    }

    /**
     * Lazy accessor for NotificationService — breaks the circular dependency:
     * OutboxService → OutboxPublisher → (lazy) NotificationService
     * NotificationService → OutboxServiceInterface (nullable)
     *
     * NotificationService is resolved on FIRST USE (not during construction),
     * so the container can build OutboxPublisher without needing NotificationService first.
     * By the time getNotificationService() is actually called, NotificationService
     * will already be fully constructed in the container.
     */
    private function getNotificationService(): \App\Contracts\NotificationServiceInterface
    {
        if ($this->notificationService !== null) {
            return $this->notificationService;
        }
        /** @var \App\Contracts\NotificationServiceInterface $resolved */
        $resolved = \Core\Container::getInstance()->make(\App\Contracts\NotificationServiceInterface::class);
        $this->notificationService = $resolved;
        return $this->notificationService;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param bool $failClosed FIX-CMD063 (یافتهٔ ۰۶۳): در حالت fail-closed (مسیر
     *     نظارت‌شدهٔ CLI در production)، خطای backend قفل بالا پرتاب می‌شود و
     *     پابلیش بدون ناظرِ قفل انجام نمی‌شود؛ فراخوان‌های پس‌زمینهٔ دیگر (cron)
     *     با پیش‌فرض false رفتار fail-open مستند قبلی را دارند.
     */
    /** @return array<string, mixed> */
    public function publishPending(int $limit = 50, bool $failClosed = false): array
    {
        // P2-6 FIX (P2 queue — subbatch-2 audit): قفل سراسری publisher — چند
        // publisher هم‌زمان (کرون + ورکر) و رقابت zombie-recovery با پابلیشِ
        // در جریان می‌توانست یک رویداد را دو بار پابلیش کند. اکنون حداکثر یک
        // publisher فعال است.
        // یادداشت fail-open: acquire با failClosed=false صریح است — در قطعی
        // Redis، تحریم کامل پابلیش فقط به‌خاطر نبودِ ناظر قفل، ارسال اعلان/رویداد
        // را متوقف می‌کرد؛ در آن حالت رفتار قدیمی (پنجرهٔ ۷ دقیقه‌ای zombie)
        // حفظ می‌شود. در عملیات عادی، انحصار متقابل سخت‌گیرانه برقرار است.
        $lock = null;
        if ($this->lockService !== null) {
            try {
                $lock = $this->lockService->acquire('outbox_publisher', 300, 0, $failClosed);
            } catch (\Throwable $e) {
                if ($failClosed) {
                    // FIX-CMD063: backend قفل در دسترس نیست — fail-closed
                    throw $e;
                }
                $this->logger->warning('outbox.publisher_lock_error', ['error' => $e->getMessage()]);
                $lock = null;
            }
            if (is_array($lock) && !($lock['acquired'] ?? false)) {
                $this->logger->info('outbox.publisher_lock_busy', ['reason' => $lock['reason']]);
                return ['published' => 0, 'failed' => 0, 'dlq' => 0, 'skipped' => true];
            }
        } elseif ($failClosed) {
            // FIX-CMD062 (یافتهٔ ۰۶۲): fail-closed بدون سرویس قفل = پیکربندی ناقص
            throw new \RuntimeException('DistributedLockService not configured — fail-closed publish requires a lock backend');
        }

        try {
            return $this->doPublishPending($limit, $lock);
        } finally {
            $token = is_array($lock) ? ($lock['token'] ?? null) : null;
            if (is_string($token) && $token !== '' && $this->lockService !== null) {
                try {
                    $this->lockService->release('outbox_publisher', $token);
                } catch (\Throwable $e) {
                    $this->logger->debug('outbox.publisher_lock_release_failed', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * بدنهٔ اصلی پابلیش (پس از اخذ قفل publisher).
     *
     * FIX-R36-W3 (F-A11-11): قفلِ publisher قبلاً TTL ثابتِ ۳۰۰s بدون تمدید بود؛
     * دورِ publish کند (۵۰ رویداد × فراخوانی خارجی) > ۵ دقیقه → قفل می‌مرد و
     * cron بعدی موازی شروع می‌کرد؛ zombie-recovery هفت‌دقیقه‌ای می‌توانست رویداد
     * processingِ واقعی را بازیابی کند → دابل‌پابلیش/دابل‌اعلان. اکنون قلبِ تپنده
     * (heartbeat — الگوی R18-M9) هر ۶۰ ثانیه TTL قفل را اتمیک تمدید می‌کند
     * (Lua compare-token+EXPIRE)؛ شکستِ تمدید (توکنِ باخته/قطعی) → حلقهٔ این
     * دور متوقف می‌شود (بقیهٔ رویدادها دورِ بعدی برمی‌دارند) تا هیچ‌گاه دو
     * publisher هم‌پوشان نشوند. حالت‌های بدون قفل (lockService=null، opt-out
     * مستند) و بدون توکن عین رفتار قبلی‌اند.
     *
     * @param array<string, mixed>|null $lock
     * @return array<string, mixed>
     */
    private function doPublishPending(int $limit, ?array $lock = null): array
    {
        $this->monitorAndRecoverStuckEvents(7);

        $published = 0;
        $failed = 0;
        $dlq = 0;

        // FIX-R36-W3 (F-A11-11): مولفه‌های heartbeat قفل publisher.
        $lockToken = is_array($lock) ? ($lock['token'] ?? null) : null;
        $lockToken = is_string($lockToken) && $lockToken !== '' ? $lockToken : null;
        $lastHeartbeatAt = microtime(true);

        for ($i = 0; $i < $limit; $i++) {
            // FIX-R36-W3 (F-A11-11): تمدید دوره‌ای قفل — فقط وقتی بیش از ۶۰ ثانیه
            // از آخرین تمدید گذشته باشد (هر رویداد = یک فراخوانی Redis اضافه نمی‌شود).
            if ($lockToken !== null
                && (microtime(true) - $lastHeartbeatAt) >= self::PUBLISHER_LOCK_HEARTBEAT_SECONDS
            ) {
                $renewed = false;
                try {
                    $renewed = $this->lockService !== null
                        && $this->lockService->extend('outbox_publisher', $lockToken, self::PUBLISHER_LOCK_TTL_SECONDS);
                } catch (\Throwable $extendError) {
                    $this->logger->warning('outbox.publisher_lock_extend_failed', [
                        'error' => $extendError->getMessage(),
                    ]);
                }
                if (!$renewed) {
                    // توکن دیگر ما نیست (منقضی+واگذارشده) → هم‌پوشانی ممنوع؛ خروج تمیز.
                    $this->logger->warning('outbox.publisher_lock_lost', [
                        'published_this_round' => $published,
                        'remaining_events_deferred' => $limit - $i,
                    ]);
                    break;
                }
                $lastHeartbeatAt = microtime(true);
            }

            $event = $this->reserveOne();
            if (!$event) break;

            try {
                $this->publishEvent($event);
                $this->markAsPublished((int)$event->id);
                $published++;
            } catch (\Throwable $e) {
                $failed++;
                // FIX-R46-OUTBOX-B (fail-fast؛ مصوب کارفرما 2026-11-16): رویدادِ
                // بی‌گیرنده — قرارداد FIX-EV-1 دیسپچر: RuntimeException با پیام
                // «No listener registered for event:» — با retry هرگز حل نمی‌شود
                // (wiring وجود ندارد؛ مشکلِ کد است نه گذرا). رفتار قبلی: چرخهٔ
                // کامل retry با backoff تا آستانهٔ DLQ_THRESHOLD و سیگنال فقط در
                // لحظهٔ DLQ. اکنون در همان تلاشِ اول مستقیم به DLQ می‌رود + هشدار
                // warning فوری (بدون Sentry — رویدادِ قابل‌پیش‌بینیِ wiring است، نه
                // خطای غیرمنتظره). داده همچنان در DLQ قابل بازپخش است (بدون از دست رفتن).
                if ($e instanceof \RuntimeException
                    && str_starts_with($e->getMessage(), 'No listener registered for event:')
                ) {
                    $this->logger->warning('outbox.no_listener_fail_fast', [
                        'outbox_id'   => $event->id ?? null,
                        'event_type'  => $event->event_type ?? null,
                        'aggregate'   => $event->aggregate_type ?? null,
                        'attempts'    => $event->attempts ?? null,
                        'error'       => $e->getMessage(),
                    ]);
                    $this->moveToDLQ($event, $e);
                    $dlq++;
                    continue;
                }
                \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                    'operation'  => 'outbox.publishEvent',
                    'event_id'   => $event->id ?? null,
                    'event_type' => $event->event_type ?? null,
                    'aggregate'  => $event->aggregate_type ?? null,
                    'attempts'   => $event->attempts ?? null,
                ]);
                if ($this->shouldMoveToDLQ($event)) {
                    $this->moveToDLQ($event, $e);
                    $dlq++;
                } else {
                    $this->markForRetry($event, $e);
                }
            }
        }

        $this->logger->info('outbox.publish.completed', [
            'published' => $published,
            'failed' => $failed,
            'moved_to_dlq' => $dlq
        ]);

        return [
            'published' => $published,
            'failed' => $failed,
            'dlq' => $dlq
        ];
    }

    private function reserveOne(): ?\stdClass
    {
        // FIX-X347 نکته: مقدار enum 'failed' رزروشده و بی‌مصرف است — هیچ مسیری در کد
        // آن را نمی‌نویسد (retry همیشه با status='pending' ثبت می‌شود)؛ شاخهٔ IN('failed')
        // عمداً دست‌نخورده مانده (بی‌ضرر) تا سازگاری با دادهٔ دستی/legacy حفظ شود.
        $this->db->beginTransaction();
        try {
            $event = $this->toObject($this->db->selectOne(
                "SELECT * FROM outbox_events 
                 WHERE status IN ('pending', 'failed') 
                   AND attempts < ? 
                   AND available_at <= NOW() 
                 ORDER BY created_at ASC LIMIT 1 FOR UPDATE SKIP LOCKED",
                [self::MAX_ATTEMPTS]
            ));

            if (!$event) {
                $this->db->commit();
                return null;
            }

            $this->db->execute(
                "UPDATE outbox_events SET status = 'processing', attempts = attempts + 1, updated_at = NOW() WHERE id = ?",
                [(int)$event->id]
            );

            $event->attempts = (int)$event->attempts + 1;
            $this->db->commit();
            return $event;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Services.OutboxPublisher.reserveOne']);
            if ($this->db->inTransaction()) $this->db->rollback();
            throw $e;
        }
    }

    private function publishEvent(\stdClass $event): void
    {
        $payload = (array)(json_decode($event->payload ?? '{}', true) ?? []) ?: [];

        if (!empty($payload['notification']) && is_array($payload['notification'])) {
            $this->publishNotification($payload['notification']);
        } elseif (!empty($payload['job'])) {
            // FIX-M6-02: anchor idempotency سمت consumer — handler مقصد می‌تواند
            // با _outbox_event_id اثر جانبی خودش را دقیقاً یک‌بار اعمال کند حتی
            // اگر re-publication پس از crash-window رخ دهد (at-least-once در
            // لایهٔ صف، دقیقاً یک‌بار در لایهٔ consumer آگاه). Convention
            // underscore هم‌خانوادهٔ _dlq_retry_count است و handlerهای آرایه‌پذیر
            // کلید اضافه را نادیده می‌گیرند.
            $outboxData = $payload['data'] ?? [];
            if (is_array($outboxData)) {
                $outboxData['_outbox_event_id'] = (int)($event->id ?? 0);
            }
            $queued = $this->queue->push($payload['job'], $outboxData, $payload['queue'] ?? null);
            if (!$queued) {
                throw new \RuntimeException('Queue rejected outbox job publication.');
            }
        } else {
            // FIX: If it's a generic event, dispatch it via EventDispatcher.
            // If no specific listeners are attached, this will just log a warning or do nothing.
            // FIX-X347: payload به resolveEventName پاس داده می‌شود تا نامِ دیسپچِ
            // رویدادهای wrapper-class (مثل Core\GenericEvent) از payload['event_name']
            // رزولوشن شود (نگاه کامنت resolveEventName).
            $this->events->dispatchOrFail($this->resolveEventName((string)$event->event_type, $payload), $payload);
        }
    }

    /**
     * FIX-OUTBOX-FQCN: sanitizeToken در زمان record بک‌اسلش‌های FQCN را به «_» تبدیل
     * می‌کرد (App\Events\X → App_Events_X) و چون listenerها با نام کلاس ثبت شده‌اند،
     * dispatch نامِ ماسه‌شده هیچ listener ای را پیدا نمی‌کرد و همهٔ رویدادهای
     * کلاس‌محور (اعلان برداشت/سرمایه‌گذاری، کمیسیون رفرال و…) بی‌صدا می‌مردند.
     * برای رکوردهای قدیمی: اگر الگوی Namespace_SubNs_Class به یک کلاس واقعی نگاشت
     * شود همان FQCN دیسپچ می‌شود؛ در غیر این صورت نام دست‌نخورده می‌ماند.
     *
     * FIX-X347 (راند ۸۵): رزولوشن نام برای رویدادهای wrapper-class — OutboxService::recordEvent
     * برای رویدادهای بدون DomainEvent اختصاصی، نام کلاس (مثل Core\GenericEvent) را به‌عنوان
      * event_type ذخیره می‌کند؛ برای هیچ نام کلاسی listener ثبت نشده و dispatchOrFail اکنون
      * آن را به failure/retry می‌فرستد تا ردیف بی‌صدا «published» نشود (۳۶۲ ردیف معلول در DB).
      * اکنون همچنین اگر فرستنده در payload نامِ معنایی رویداد را گذاشته باشد
     * (payload['event_name'] با الگوی سخت‌گیرانهٔ امن ^[a-zA-Z0-9._-]{1,100}$)، همان نام
     * دیسپچ می‌شود تا وایرینگ آیندهٔ listenerها ممکن و رویداد قابل‌مشاهده باشد
     * (مثال: trust.critical_drop در TrustService — یادداشت FIX-DEAD-EVENT راند ۹۰:
     * مثال قدیمی lottery.participated دیگر معتبر نیست چون آن dispatch پران شد).
     * نبود/نامعتبر بودن event_name → رفتار قبلی (نام کلاس) — صفر تغییر رفتار برای سایر رکوردها.
     */
    /**
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, mixed> $payload
     */
    private function resolveEventName(string $name, array $payload = []): string
    {
        if ($name === '' || str_contains($name, '\\')) {
            // FIX-X347: رویدادِ نوعِ کلاس (wrapper) — اولویت با نام معنایی داخل payload
            $custom = $payload['event_name'] ?? null;
            if (is_string($custom) && preg_match('/^[a-zA-Z0-9._-]{1,100}$/', $custom) === 1) {
                return $custom;
            }
            return $name;
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9]*)_([A-Za-z][A-Za-z0-9]*)_([A-Za-z0-9_]+)$/', $name, $m)) {
            $guess = $m[1] . '\\' . $m[2] . '\\' . str_replace('_', '\\', $m[3]);
            // ابتدا نگاشت کامل؛ سپس نگاشت دو-بخشی (Core_GenericEvent → Core\GenericEvent)
            if (class_exists($guess)) {
                return $guess;
            }
            $twoPart = $m[1] . '\\' . $m[2] . '_' . $m[3];
            if (class_exists($twoPart)) {
                return $twoPart;
            }
        }
        return $name;
    }

    private function shouldMoveToDLQ(\stdClass $event): bool
    {
        return (int)$event->attempts >= self::DLQ_THRESHOLD;
    }

    private function moveToDLQ(\stdClass $event, \Throwable $e): void
    {
        $this->db->execute(
            "UPDATE outbox_events SET status = 'dlq', last_error = ?, updated_at = NOW() WHERE id = ?",
            [mb_substr($e->getMessage(), 0, 1000), (int)$event->id]
        );

        $this->logger->error('outbox.moved_to_dlq', [
            'outbox_id' => $event->id,
            'event_type' => $event->event_type,
            'error' => $e->getMessage()
        ]);
    }

    private function markForRetry(\stdClass $event, \Throwable $e): void
    {
        $attempts = max(1, (int)$event->attempts);
        $baseDelay = 60; // 1 minute base to avoid aggressive retries
        $delay = min(self::MAX_RETRY_DELAY_SECONDS, $baseDelay * (2 ** ($attempts - 1)));
        $jitter = random_int(5, 30);
        $delay += $jitter;

        $this->db->execute(
            "UPDATE outbox_events 
             SET status = 'pending', last_error = ?, available_at = DATE_ADD(NOW(), INTERVAL ? SECOND), updated_at = NOW() 
             WHERE id = ?",
            [mb_substr($e->getMessage(), 0, 1000), $delay, (int)$event->id]
        );
    }

    private function markAsPublished(int $id): void
    {
        $this->db->execute(
            "UPDATE outbox_events SET status = 'published', published_at = NOW(), last_error = NULL, updated_at = NOW() WHERE id = ?",
            [$id]
        );
    }

    /**
     * 🛡️ FIX-S21-1 (کانسالت C4) — whitelist متدِ نوتیفیکیشن + گارد لیستِ ترتیبی args.
     *
     * متد از payloadِ ردیف outbox (ورودی غیرِمطمئن) می‌آید؛ فقط send/sendToAdmins
     * مجازند و بررسی whitelist «پیش از» getNotificationService() انجام می‌شود تا
     * Container برای متدهای ممنوع هرگز لمس نشود (fail-loud بدون resolve).
     * args هم باید لیست ترتیبی باشد — آرگومان انجمنی با spread نامعتبر است و
     * باید پیش از فراخوانی رد شود، نه با خطای مبهم reflection.
     *
     * @param array<string, mixed> $notification
     */
    private function publishNotification(array $notification): void
    {
        $method = $notification['method'] ?? 'send';
        if (!is_string($method) || !in_array($method, self::ALLOWED_NOTIFICATION_METHODS, true)) {
            $methodLabel = is_scalar($method) ? (string)$method : get_debug_type($method);
            throw new \RuntimeException("Notification method '{$methodLabel}' is not whitelisted for outbox publication.");
        }
        $args = $notification['args'] ?? [];
        if (!is_array($args) || !array_is_list($args)) {
            throw new \RuntimeException('Notification args must be a sequential list');
        }
        $this->getNotificationService()->{$method}(...$args);
    }

    /**
     * پاکسازی دوره‌ای رویدادهای نهایی‌شدهٔ صف مردهٔ Outbox (Retention Policy).
     *
     * ردیف‌های status='dlq' دیگر هرگز توسط reserveOne انتخاب نمی‌شوند و بدون این
     * پاکسازی به‌صورت نامحدود در جدول انباشته می‌شدند (فقط بازیابی دستی ادمین
     * از پنل Sentry ممکن است). پاکسازی بر اساس updated_at (آخرین گذار به dlq).
     */
    public function purgeDeadLetters(int $days): int
    {
        $days = max(1, min(3650, $days));
        try {
            // 🛡️ FIX-R65-C1: تکه‌ای (LIMIT 5000 در حلقه) — هم‌الگوی
            // NotificationCleanupJob (FIX-R64-A2): اولین اجرا روی انبارهٔ
            // انباشته نباید قفل طولانی بگیرد.
            $deleted = 0;
            do {
                $step = (int) $this->db->execute(
                    "DELETE FROM outbox_events WHERE status = 'dlq' AND updated_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000",
                    [$days]
                );
                $deleted += $step;
            } while ($step >= 5000);
            return $deleted;
        } catch (\Throwable $e) {
            $this->logger->error('outbox.purge_dead_letters_failed', [
                'days' => $days,
                'error' => $e->getMessage()
            ]);
            return 0;
        }
    }

    /**
     * 🛡️ FIX-R65-C1 (سیاست آرشیو جداول رشد-بالا): پاکسازی رخدادهای
     * publish-شدهٔ قدومی (status='published'). تا این رفع، تنها مسیر پاکسازیِ
     * outbox مربوط به dlq بود؛ رخدادهای موفق — که با هر کامیشن/اعلان/
     * رخداد دامنه ردیف می‌سازند — برای همیشه در جدول می‌ماندند (رشد
     * نامحدود). retention پیش‌فرض ۹۰ روز (پنجرهٔ ممیزی/دیباگ)، تکه‌ای
     * با LIMIT 5000 و ایندکس idx_outbox_purge (status, updated_at).
     */
    public function purgePublished(int $days): int
    {
        $days = max(7, min(3650, $days));
        try {
            $deleted = 0;
            do {
                $step = (int) $this->db->execute(
                    "DELETE FROM outbox_events WHERE status = 'published' AND updated_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000",
                    [$days]
                );
                $deleted += $step;
            } while ($step >= 5000);
            if ($deleted > 0) {
                $this->logger->info('outbox.purge_published_completed', [
                    'days' => $days,
                    'deleted' => $deleted,
                ]);
            }
            return $deleted;
        } catch (\Throwable $e) {
            $this->logger->error('outbox.purge_published_failed', [
                'days' => $days,
                'error' => $e->getMessage()
            ]);
            return 0;
        }
    }

    /**
     * بازیابی رویدادهای زامبی (Zombie Recovery) و مانیتورینگ انباشت
     */
    private function monitorAndRecoverStuckEvents(int $stuckMinutes = 7): void
    {
        try {
            // 1. Zombie Recovery: بازگردانی رویدادهایی که در حالت processing گیر کرده‌اند
            $zombieCount = $this->db->execute(
                "UPDATE outbox_events 
                 SET status = 'pending', updated_at = NOW() 
                 WHERE status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$stuckMinutes]
            );

            if ($zombieCount > 0) {
                $this->logger->warning('outbox.zombies_recovered', ['count' => $zombieCount, 'stuck_minutes' => $stuckMinutes]);
            }

            // 2. Accumulation Alert: هشدار برای رویدادهای pending که خیلی قدیمی شده‌اند
            $accumulatedCount = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM outbox_events 
                 WHERE status = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)"
            );

            if ($accumulatedCount > 50) {
                $this->logger->critical('outbox.accumulation_alert_CRITICAL', [
                    'pending_older_than_30m' => $accumulatedCount,
                    'message' => 'Outbox publisher seems to be failing or extremely slow!'
                ]);
            }
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Services.OutboxPublisher.monitorAndRecoverStuckEvents']);
            $this->logger->error('outbox.monitoring_failed', ['error' => $e->getMessage()]);
        }
    }
}
