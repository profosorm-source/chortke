<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Services\AuditTrail;
use Core\Database;

/**
 * Transactional outbox writer (نسخه ارتقایافته و مقاوم در برابر تصادم شناسه‌ها).
 *
 * این سرویس فقط event را در همان transaction دیتابیس ثبت می‌کند. انتشار واقعی در
 * OutboxPublisher انجام می‌شود تا transaction مالی به queue/notification وابسته نباشد.
 */
class OutboxService implements \App\Contracts\OutboxServiceInterface
{


    private AuditTrail $auditTrail;
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private \App\Services\OutboxPublisher $outboxPublisher;

    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        AuditTrail $auditTrail,
        \App\Services\OutboxPublisher $outboxPublisher
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->auditTrail = $auditTrail;
        $this->outboxPublisher = $outboxPublisher;
    }

    public function record(
        string $aggregateType,
        string|int $aggregateId,
        string $eventType,
        array $payload = [],
        ?string $availableAt = null,
        ?string $eventId = null,
        ?string $occurredAt = null,
        ?int $actorId = null,
        int $eventVersion = 1,
        ?string $idempotencyKey = null
    ): bool {
        $aggregateType = $this->sanitizeToken($aggregateType, 80);
        // FIX-OUTBOX-FQCN: نام رویداد ممکن است FQCN باشد (App\Events\X)؛
        // EventDispatcher خودش «\» را مجاز می‌داند، پس event_type نباید ماسه شود.
        $eventType = $this->sanitizeEventType($eventType, 160);
        $aggregateId = mb_substr((string)$aggregateId, 0, 128);
        // FIX-C65 (یافتهٔ ۶۵): شناسه/زمان/کنشگر/نسخهٔ رویداد — nullable؛
        // رویدادهای بدون متادیتا هم‌مانند قبل ثبت می‌شوند.
        $eventId = $eventId === null ? null : mb_substr($this->sanitizeToken($eventId, 64), 0, 64);
        $occurredAt = $occurredAt === null ? null : mb_substr((string)$occurredAt, 0, 32);
        $actorId = $actorId === null ? null : max(0, $actorId);
        $eventVersion = max(1, min(1_000_000, $eventVersion));
        // FIX-C66 (یافتهٔ ۶۶): کلید idempotency — ثبت تکراری همان رویداد (retry
        // سطح کسب‌وکار) به‌جای ردیف دوم، no-op اتمیک است. NULL = رفتار legacy.
        $idempotencyKey = $idempotencyKey === null
            ? null
            : mb_substr($this->sanitizeToken($idempotencyKey, 191), 0, 191);

        if ($aggregateType === '' || $eventType === '' || $aggregateId === '') {
            throw new \InvalidArgumentException('Invalid outbox event identity.');
        }

        // FIX-C66: INSERT ... ON DUPLICATE KEY UPDATE id=id — فقط نقض قید یکتای
        // idempotency بلعیده می‌شود (INSERT IGNORE همهٔ خطاها را می‌بلعید و ممنوع
        // بود)؛ سایر خطاهای DB همچنان fail-loud و قابل rollback هستند.
        // قراردادِ «ثبت در همان تراکنش business» (برخلاف انتشار async در
        // OutboxPublisher) اکنون در docblock اینترفیس هم صریح است.
        // 🛡️ FIX-R62-D6 (یافتهٔ ساگا #R62-2 — وجه D6الف قانون v2، «به‌موقع»):
        // پیش‌فرضِ available_at قبلاً با date() از ساعتِ PHP نوشته می‌شد
        // (Asia/Tehran، +0330) ولی reserveOne آن را با NOW() دیتابیس می‌سنجید
        // (UTC در این استقرار) ⇒ هر رویدادِ outbox با available_at پیش‌فرض
        // ۳.۵ ساعت برای publisher نامرئی می‌ماند — اعلان‌ها با تأخیر میلی
        // می‌رسیدند و backlog انباشته می‌شد (۲۸۱ ردیف pending در QA همین
        // نشانه را داشت). ریشه‌ای: مقدار پیش‌فرض از «ساعت خودِ دیتابیس»
        // (NOW()) — هم‌زمان‌شدن با مقایسه‌گرِ خواننده و با created_at،
        // مستقل از ترازِ timezone استقرار. مقدار صریحِ caller دست‌نخورده
        // می‌ماند (عبارت SQL شرطی تا binding تهی در COALESCE نیفتد).
        $availExpr = $availableAt !== null ? '?' : 'NOW()';
        $bindAvail = $availableAt !== null ? [$availableAt] : [];

        $stmt = $this->db->prepare(
            "INSERT INTO outbox_events
             (aggregate_type, aggregate_id, event_type, payload, status, attempts, available_at, created_at, event_id, occurred_at, actor_id, event_version, idempotency_key)
             VALUES (?, ?, ?, ?, 'pending', 0, {$availExpr}, NOW(), ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = id"
        );

        $res = $stmt->execute(array_merge([
            $aggregateType,
            $aggregateId,
            $eventType,
            $this->encodePayload($payload, $eventType),
        ], $bindAvail, [
            $eventId,
            $occurredAt,
            $actorId,
            $eventVersion,
            $idempotencyKey,
        ]));

        if ($res) {
            try {
                $this->auditTrail->record(
                    'outbox.event.recorded',
                    null,
                    [
                        'aggregate_type' => $aggregateType,
                        'aggregate_id' => $aggregateId,
                        'event_type' => $eventType,
                        'payload' => $payload,
                        'available_at' => $availableAt
                    ]
                );
            } catch (\Throwable $e) {
                $this->logger->warning('outbox.audit.record.failed', ['error' => $e->getMessage()]);
            }
        }

        return $res;
    }

    /**
     * FIX-X348 (راند ۸۵): رمزگذاری سخت‌گیرانهٔ payload — قرارداد (Contract):
     *  ۱) رویداد هرگز به‌خاطر خرابی encode «ناپدید» نمی‌شود (قبلاً json_encode بدون
     *     JSON_THROW_ON_ERROR در خطای INF/NAN/UTF-8 خراب بی‌صدا false برمی‌گرداند،
     *     ستون payload خالی/نال ذخیره می‌شد و publisher آن را به [] دیکد می‌کرد).
     *  ۲) خرابی encode هرگز تراکنش/جریانِ کسب‌وکارِ فراخوان را نمی‌شکند — به‌جای
     *     پرتاب استثنا، payloadِ جانشین قابل‌مشاهدهٔ {"_encode_error": "..."} ذخیره
     *     می‌شود تا ردیف موجود بماند و در Sentry هم ثبت شود (الگوی OutboxPublisher).
     */
    /**
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, mixed> $payload
     */
    private function encodePayload(array $payload, string $eventType): string
    {
        try {
            return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('outbox.record.payload_encode_failed', [
                'event_type' => $eventType,
                'error'      => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'  => 'app.Services.OutboxService.record',
                'event_type' => $eventType,
            ]);
            try {
                return json_encode(
                    ['_encode_error' => mb_substr($e->getMessage(), 0, 200)],
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
                );
            } catch (\JsonException $fallbackEx) {
                // آخرین سپر: حتی ساخت fallback هم نباید ردیف را از دست بدهد
                return '{"_encode_error":"payload_encode_failed"}';
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function publishPending(int $limit = 50): array
    {
        return $this->outboxPublisher->publishPending($limit);
    }

    public function recordEvent(object $event, ?string $availableAt = null): bool
    {
        // FIX-CFG043 (یافتهٔ ۰۴۳): ثبت رویداد در outbox قبلاً هر آبجکت دلخواهی را
        // می‌پذیرفت و با «حدس» (استنتاج aggregate/payload از پراپرتی‌های خام کلاس)
        // ردیف می‌ساخت؛ نتیجه: ردیف‌های outbox با event_type نام کلاس، payload
        // تصادفی (cast کل آبجکت) و aggregate_id قابل‌تصادم ثبت می‌شدند. اکنون
        // قرارداد DomainEvent در زمان اجرا الزامی است — هر payload غیر DomainEvent
        // با InvalidArgumentException رد می‌شود (fail-loud، نه حدس). برای آبجکت‌های
        // قدیمیِ بدون قرارداد، فراخوان باید خودش record() را با aggregate/payload
        // صریح صدا بزند یا رویداد را به Core\GenericEvent مپ کند.
        if (!$event instanceof \App\Contracts\DomainEvent) {
            throw new \InvalidArgumentException(
                'recordEvent() requires an App\Contracts\DomainEvent instance; got '
                . get_class($event) . '. Use record() with explicit aggregate/payload instead.'
            );
        }

        $eventClass = get_class($event);

        // FIX-C65 (یافتهٔ ۶۵): متادیتای رویداد (شناسه/زمان/کنشگر/نسخه) اگر
        // رویداد VersionedDomainEvent باشد ثبت می‌شود؛ ستون‌ها nullable‌اند و
        // رویدادهای قدیمی بدون متادیتا هم‌مانند قبل ثبت می‌شوند.
        $versioned = $event instanceof \App\Contracts\VersionedDomainEvent;
        return $this->record(
            $event->aggregateType(),
            $event->aggregateId(),
            $eventClass,
            $event->toPayload(),
            $availableAt,
            $versioned ? $event->eventId() : null,
            $versioned ? $event->occurredAt() : null,
            $versioned ? $event->actorId() : null,
            $versioned ? $event->eventVersion() : 1
        );
    }

    private function sanitizeToken(string $value, int $max): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim((string)$value)) ?? '';
        return mb_substr($value, 0, $max);
    }

    /**
     * FIX-OUTBOX-FQCN: sanitizeEventType بک‌اسلش FQCN را حفظ می‌کند تا نامِ ثبت‌شده
     * در outbox با نام ثبتِ listenerها (نام کلاس) یکی بماند.
     */
    private function sanitizeEventType(string $value, int $max): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.:\\\\-]/', '_', trim((string)$value)) ?? '';
        return mb_substr($value, 0, $max);
    }
}
