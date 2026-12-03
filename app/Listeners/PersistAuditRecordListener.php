<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\AuditRecordedEvent;
use App\Models\AuditTrail as AuditTrailModel;
use App\Contracts\LoggerInterface;

class PersistAuditRecordListener
{
    private AuditTrailModel $model;
    private LoggerInterface $logger;

    /** 🛡️ FIX-S31-23: پرچم «هشدار یک‌بار در هر درخواست» برای سقف حجم اسپول */
    private static bool $spoolSizeWarned = false;

    public function __construct(
        AuditTrailModel $model,
        LoggerInterface $logger
    ) {        $this->model = $model;
        $this->logger = $logger;
}

    public function handle(AuditRecordedEvent $event): void
    {
        // 🛡️ T32-1: مقدار ماسک‌شدهٔ request_id یک‌بار محاسبه می‌شود — هم مسیر
        // خوش‌بخت (createEntry) هم رکورد اسپول همان مقدار را می‌گیرند تا
        // بازپخشِ audit_spool بتواند همبستگی درخواست را حفظ کند (قبلاً فیلد
        // request_id فقط در مسیر خوش‌بخت نوشته می‌شد و رکورد اسپولی آن را از
        // دست می‌داد — ستون DB از مایگریشن 2026_06_14_0017 موجود است).
        $maskedRequestId = (PHP_SAPI !== 'cli' ? $this->maskRequestId(app()->request->header('x-request-id')) : 'cli');
        try {
            $id = $this->model->createEntry([
                // 🛡️ FIX-S31-42: هدر x-request-id ورودیِ کنترل‌شدهٔ کاربر است — همان
                // قاعدهٔ context اینجا هم اعمال می‌شود (۸ نویسهٔ اول + ***)
                'request_id' => $maskedRequestId,
                'event' => $this->sanitizeEvent($event->eventName),
                'user_id' => $event->userId,
                'actor_id' => $event->actorId ?? null,
                'context' => json_encode($this->sanitizeContext($event->context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip_address' => get_client_ip(),
                'user_agent' => get_user_agent(),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            // 🛡️ FIX-X217: نتیجهٔ واقعی INSERT به نویسندهٔ رویداد برگردد (پرچم persisted
            // روی خود Event) — record() بدون این خبر، موفقیت/شکست ماندگاری را نمی‌فهمد.
            $event->persisted = (bool)$id;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.PersistAuditRecordListener.handle']);
            $this->logger->error('persist_audit_record.failed', [
                'event' => $event->eventName,
                'user_id' => $event->userId,
                'error' => $e->getMessage()
            ]);
            // 🛡️ FIX-S31-23: رویداد حسابرسی دیگر «fail-open» و بی‌صدا گم نمی‌شود —
            // اسپول دوام‌دار به فایل؛ reason فقط «کلاس» استثناست چون پیام خام ممکن
            // است SQL/مقادیر حساس داشته باشد. بازپخش با کران آینده (TODO — ارجاع: FIX-S31-23).
            try {
                $this->spoolAuditFailure([
                    'request_id' => $maskedRequestId,
                    'event' => $this->sanitizeEvent($event->eventName),
                    'actor_id' => $event->actorId ?? null,
                    'user_id' => $event->userId,
                    'context' => $this->sanitizeContext($event->context), // پاک‌سازی‌شده با منبع واحد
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

    private function sanitizeEvent(string $event): string
    {
        return (string)preg_replace('/[^a-z0-9_\.]/i', '_', $event);
    }

    /**
     * 🛡️ FIX-S31-42: هدر x-request-id — فقط ۸ نویسهٔ اول + *** (مقدار غایب ⇒ cli
     * همان رفتار قبلی). همبستگی ردیف‌ها با پیشوند حفظ می‌شود و payload خام
     * هدرِ کنترل‌شدهٔ کاربر افشا نمی‌شود.
     */
    private function maskRequestId(?string $value): string
    {
        $trimmed = $value !== null ? trim($value) : '';
        if ($trimmed === '') {
            return 'cli';
        }
        return mb_strlen($trimmed) > 8 ? mb_substr($trimmed, 0, 8) . '***' : $trimmed;
    }

    /** 🛡️ FIX-S31-42: تشخیص کلیدهای شناسهٔ درخواست (request_id / x-request-id /
     * _request_id — پیشوندِ زیرخط که AdvancedAuditTrail::enrichContext می‌سازد؛
     * بدون آن مقدار کامل هدر کنترل‌شدهٔ کاربر داخل context ماسک نمی‌شد). */
    private static function isRequestIdKey(string $key): bool
    {
        $normalized = strtolower(str_replace([' ', '-', '.'], '_', trim($key)));
        $normalized = ltrim($normalized, '_');
        return $normalized === 'request_id' || $normalized === 'x_request_id';
    }

    /**
     * 🛡️ FIX-S31-42 (منبع واحد پاکسازی): ماسک‌کردن کلیدهای حساس حالا از
     * Core\Logger::redact می‌آید (توکن‌سازی مشترک با لاگ). فهرست زیررشته‌ای قبلی
     * company/keyword را به‌خاطر pan/key ماسک می‌کرد و برعکس Authorization/
     * refresh_token را کامل نمی‌پوشاند. سقف طول/عمق همان قوانین قبلی است.
     * (بند FIX-S18-7 همچنان برقرار: پاکسازی بازگشتی تا هر عمق.)
     *
     * @param array<string, mixed> $context
     * @return array<int|string, mixed>
     */
    private function sanitizeContext(array $context): array
    {
        $masked = \Core\Logger::redact($context);
        if (!is_array($masked)) {
            $masked = $context;
        }
        array_walk_recursive($masked, function (&$value, $key): void {
            // 🛡️ FIX-S31-42: request_id/x-request-id در context هم فقط ۸ نویسهٔ اول
            if (is_string($value) && self::isRequestIdKey((string)$key)) {
                $value = mb_strlen($value) > 8 ? mb_substr($value, 0, 8) . '***' : $value;
                return;
            }
            // سقف طول رشته — هم‌سمانت با استاندارد AuditTrail (ضد تورم ردیف)
            if (is_string($value) && mb_strlen($value) > 2000) {
                $value = mb_substr($value, 0, 2000) . '...';
            }
        });
        return $this->limitArrayDepth($masked, 5);
    }

    /**
     * 🛡️ FIX-S31-23 (audit fail-open ⇒ اسپول دوام‌دار): اگر INSERT حسابرسی شکست
     * بخورد (قطعی DB، deadlock، خطای schema) رکورد به‌صورت یک خط JSON به
     * storage/logs/audit_spool.jsonl الصاق می‌شود تا در بازپخش آینده بازیابی شود.
     * سقف ۲۰ مگابایت برای جلوگیری از پر شدن دیسک در قطعی طولانی — هشدار فقط
     * یک‌بار در هر درخواست (پرچم static). بازپخش با کران آینده انجام می‌شود
     * (TODO — ارجاع: FIX-S31-23)؛ این شنونده فقط نوشتنِ دوام‌دار را تضمین می‌کند.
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
                    error_log('[FIX-S31-23] audit_spool.jsonl از سقف ۲۰ مگابایت گذشته — رکورد حسابرسی اسپول نشد');
                }
                return;
            }
            $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line === false) {
                return;
            }
            if (@file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
                // آخرین تلاش — حداقل ردپای خطا در error_log سیستمی
                error_log('[FIX-S31-23] نوشتن در audit_spool.jsonl ناموفق بود');
            } else {
                // 🛡️ T32-1: فایل اسپول حاوی context حسابرسی است — مجوز ۰۶۰۰
                // (هم‌الگوی آرشیوهای audit در Services/AuditTrail).
                @chmod($path, 0600);
            }
        } catch (\Throwable) {
            // اسپول هرگز نباید خودش منبع استثنای جدید شود
        }
    }

    /**
     * سقف عمق آرایه — هم‌سمانت با AuditTrail (ضد انفجار حجم ردیف حسابرسی).
     *
     * @param array<int|string, mixed> $array
     * @return array<int|string, mixed>
     */
    private function limitArrayDepth(array $array, int $maxDepth, int $currentDepth = 0): array
    {
        if ($currentDepth >= $maxDepth) {
            return ['[MAX_DEPTH_REACHED]'];
        }
        $out = [];
        foreach ($array as $k => $v) {
            $out[$k] = is_array($v) ? $this->limitArrayDepth($v, $maxDepth, $currentDepth + 1) : $v;
        }
        return $out;
    }
}
