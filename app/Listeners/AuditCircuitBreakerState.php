<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Contracts\LoggerInterface;

/**
 * AuditCircuitBreakerState — 🛡️ FIX-EV-8 (S21 — بازبینی سیم‌کشی رویدادها)
 *
 * CircuitBreaker برای هر تغییر وضعیت (open → نیمه‌باز → بسته) رویداد
 * 'circuit_breaker.opened' / 'circuit_breaker.closed' دیسپچ می‌کرد اما هیچ
 * شنونده‌ای روی آن‌ها ثبت نبود — یعنی از کار افتادن یک سرویس خارجی (یا بازگشت آن)
 * فقط در لاگ لحظه‌ایِ breaker دیده می‌شد و هیچ ردیهٔ ماندگار/هشداری تولید نمی‌شد.
 *
 * این شنونده فقط «مشاهده‌پذیری» می‌سازد:
 *   - لاگ ساختاریافته با سطح مناسب (warning برای open، info برای close)
 *   - ثبت در audit_trail از مسیر استاندارد AuditTrail::record (event-driven)
 *
 * هیچ منطق بازیابی/مسدودسازی اینجا انجام نمی‌شود (مرز مسئولیت با CircuitBreaker).
 *
 * الگوی خانه: آینهٔ سایر شنونده‌های اطلاع‌رسانی؛ امضای \Core\Event چون رویداد
 * به‌صورت GenericEvent (آرایهٔ payload) می‌رسد.
 */
class AuditCircuitBreakerState
{
    private LoggerInterface $logger;
    private \App\Services\AuditTrail $auditTrail;

    // 🛡️ FIX-S31-17: دیداپ درون‌request — SentryExceptionHandler هر تغییر وضعیت
    // breaker را رویداد می‌کند و در requestهای پرتنش، رخدادهای تکراریِ همان state
    // (مثلاً چندبار open→half-open→open) به‌ازای هر رویداد یک نوشتنِ همگامِ DB
    // در audit_trail داشت. با این مپِ استاتیک، هر (state|service) در طول همان
    // request فقط یک‌بار ثبت می‌شود؛ request بعدی (instance جدید) دوباره تمیز است.
    /** @var array<string, true> */
    private static array $recordedStates = [];

    /** 🛡️ FIX-S31-23: پرچم «هشدار یک‌بار در هر درخواست» برای سقف حجم اسپول */
    private static bool $spoolSizeWarned = false;

    public function __construct(LoggerInterface $logger, \App\Services\AuditTrail $auditTrail)
    {
        $this->logger = $logger;
        $this->auditTrail = $auditTrail;
    }

    public function handleOpened(\Core\Event $event): void
    {
        $this->record('circuit_breaker.opened', 'warning', $event->getData());
    }

    public function handleClosed(\Core\Event $event): void
    {
        $this->record('circuit_breaker.closed', 'info', $event->getData());
    }

    /** @param array<string, mixed> $data */
    private function record(string $eventName, string $level, array $data): void
    {
        $service = is_scalar($data['service'] ?? null) ? (string)($data['service'] ?? '') : '';
        $error = is_scalar($data['error'] ?? null) ? (string)($data['error'] ?? '') : '';

        // 🛡️ FIX-S31-17: دیداپِ کلید (state|service) — رخداد تکراری در همین request
        // بدون نوشتنِ مجددِ DB/لاگ رد می‌شود (اولین ثبت کافی است؛ breaker فقط state را گزارش می‌دهد).
        $dedupKey = $eventName . '|' . $service;
        if (isset(self::$recordedStates[$dedupKey])) {
            return;
        }
        self::$recordedStates[$dedupKey] = true;

        try {
            $this->logger->$level($eventName, [
                'channel' => 'circuit_breaker',
                'service' => $service,
                'error'   => $error !== '' ? $error : null,
            ]);
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation' => 'app.Listeners.AuditCircuitBreakerState.record',
            ]);
        }

        // ثبت ماندگار در audit_trail — توجه: AuditTrail::record خودش dispatch می‌کند؛
        // حلقه‌ای نمی‌سازیم چون AuditRecordedEvent رویداد دیگری است و این شنونده
        // فقط به circuit_breaker.* گوش می‌دهد.
        try {
            $this->auditTrail->record($eventName, null, [
                'service' => $service,
                'error'   => $error !== '' ? mb_substr($error, 0, 500) : null,
            ]);
        } catch (\Throwable $e) {
            // audit غیربحرانی است — شکست آن نباید جریان breaker را بشکند
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation' => 'app.Listeners.AuditCircuitBreakerState.audit_failed',
            ]);
            // 🛡️ FIX-S31-23 (اسپول دوام‌دار): تغییر وضعیت breaker دیگر در قطعی DB
            // بی‌صدا گم نمی‌شود — رکورد به storage/logs/audit_spool.jsonl الصاق می‌شود
            // تا کران آینده بازپخشش کند (TODO — ارجاع: FIX-S31-23). reason فقط کلاس
            // استثناست (پیام خام ممکن است SQL/مقادیر داشته باشد) و context پیش از
            // نوشتن با منبع واحد پاکسازی (Core\Logger::redact) پاک می‌شود.
            try {
                // 🛡️ T32-1: request_id ماسک‌شده (همان قرارداد PersistAuditRecordListener:
                // ۸ نویسهٔ اول + ***؛ خالی/CLI ⇒ 'cli') در رکورد اسپول ذخیره می‌شود تا
                // بازپخش، همبستگی درخواست را حفظ کند.
                $rawRequestId = (PHP_SAPI !== 'cli') ? trim(strval(app()->request->header('x-request-id') ?? '')) : '';
                $maskedRequestId = $rawRequestId === '' ? 'cli'
                    : (mb_strlen($rawRequestId) > 8 ? mb_substr($rawRequestId, 0, 8) . '***' : $rawRequestId);
                $this->spoolAuditFailure([
                    'request_id' => $maskedRequestId,
                    'event' => $eventName,
                    'actor_id' => null,
                    'user_id' => null,
                    'context' => \Core\Logger::redact([
                        'service' => $service,
                        'error'   => $error !== '' ? mb_substr($error, 0, 500) : null,
                    ]),
                    'ip' => get_client_ip(),
                    'ua' => get_user_agent(),
                    'created_at' => date('Y-m-d H:i:s'),
                    'reason' => get_class($e),
                ]);
            } catch (\Throwable) {
                // اسپول هرگز نباید خودش استثنای دومی بیندازد
            }
        }
    }

    /**
     * 🛡️ FIX-S31-23: اسپولِ شکست ماندگاری حسابرسی — هم‌ارز نسخهٔ
     * PersistAuditRecordListener (کپی کوچکِ عمدی برای نداشتن وابستگی بین
     * شنونده‌ها). سقف ۲۰ مگابایت + هشدار یک‌بار در هر درخواست (پرچم static).
     *
     * @param array<string, mixed> $record
     */
    private function spoolAuditFailure(array $record): void
    {
        try {
            $path = storage_path('logs/audit_spool.jsonl');
            $directory = dirname($path);
            if (!is_dir($directory)) {
                @mkdir($directory, 0775, true);
            }
            if (is_file($path) && (int)@filesize($path) > 20 * 1024 * 1024) {
                if (!self::$spoolSizeWarned) {
                    self::$spoolSizeWarned = true;
                    error_log('[FIX-S31-23] audit_spool.jsonl از سقف ۲۰ مگابایت گذشته — رکورد breaker اسپول نشد');
                }
                return;
            }
            $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line === false) {
                return;
            }
            if (@file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
                // آخرین تلاش — حداقل ردپای خطا در error_log سیستمی
                error_log('[FIX-S31-23] نوشتن در audit_spool.jsonl ناموفق بود (breaker)');
            } else {
                // 🛡️ T32-1: فایل اسپول حاوی context حسابرسی است — مجوز ۰۶۰۰
                // (هم‌الگوی آرشیوهای audit در Services/AuditTrail).
                @chmod($path, 0600);
            }
        } catch (\Throwable) {
            // اسپول هرگز نباید خودش منبع استثنای جدید شود
        }
    }
}
