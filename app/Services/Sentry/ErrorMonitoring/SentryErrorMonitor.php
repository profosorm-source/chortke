<?php

declare(strict_types=1);

namespace App\Services\Sentry\ErrorMonitoring;

use App\Models\SentryModel;
use Core\Logger;
use App\Utils\Sentry\StackTraceAnalyzer;
use App\Utils\Sentry\BreadcrumbCollector;
use App\Utils\Sentry\ContextEnricher;
use App\Services\Sentry\Alerting\AlertDispatcher;
use App\Contracts\CacheInterface;

/**
 * 🔥 SentryErrorMonitor - سیستم مانیتورینگ خطا مشابه Sentry
 */
class SentryErrorMonitor implements \App\Contracts\DatabaseErrorReporter
{


    private StackTraceAnalyzer $stackAnalyzer;
    private BreadcrumbCollector $breadcrumbs;
    private ContextEnricher $contextEnricher;
    
    /** @var array<string, mixed> */
    private array $config = [
        'enabled' => true,
        'environment' => 'production',
        'release' => null,
        'sample_rate' => 1.0,
        'ignore_exceptions' => [],
        'before_send' => null,
    ];

    #[\Core\Attributes\Inject]
    private \Core\Container $container;

    private SentryModel $model;
    private AlertDispatcher $alertDispatcher;
    private CacheInterface $cache;

    /** @param array<string, mixed> $config */
    public function __construct(
        SentryModel $model,
        AlertDispatcher $alertDispatcher,
        CacheInterface $cache,
        array $config = []
    ) {
        $this->model = $model;
        $this->alertDispatcher = $alertDispatcher;
        $this->cache = $cache;
        // 🧹 DI-CLEANUP (2026-08-24): این خط عمداً نگه داشته شده — fallback برای ساخت دستی
        // (مثلاً tests/Unit/...SentryProducerContractBehaviorTest با `new`). در مسیر کانتینر،
        // #[Inject] همین instance را تزریق میکند.
        $this->container = \Core\Container::getInstance();

        $this->config = array_merge($this->config, $config);

        $this->stackAnalyzer = new StackTraceAnalyzer();
        $this->breadcrumbs = new BreadcrumbCollector();
        $this->contextEnricher = new ContextEnricher();

        if (!$this->config['release']) {
            $this->config['release'] = $this->detectRelease();
        }
    }

    /**
     * Helper to resolve logger lazily to break circular dependency:
     * SentryErrorMonitor -> Logger -> LogService -> AuditTrail -> SentryErrorMonitor
     */
    private function getLogger(): ?\Core\Logger
    {
        try {
            $result = $this->container->make(\Core\Logger::class);
            assert($result instanceof \Core\Logger);
            return $result;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 🎯 Capture Exception - ورودی اصلی برای ثبت خطا
     */
    public function captureException(
        \Throwable $exception,
        array $extraContext = [],
        string $level = 'error',
        ?int $userId = null
    ): ?string {
        try {
            if (!$this->config['enabled'] || !$this->shouldCapture() || $this->shouldIgnore($exception)) {
                return null;
            }

            $event = $this->buildEvent($exception, $userId, $extraContext, $level);

            if (is_callable($this->config['before_send'])) {
                $processedEvent = call_user_func($this->config['before_send'], $event);
                if ($processedEvent === null) return null;
                if (!is_array($processedEvent)) {
                    throw new \UnexpectedValueException('Sentry before_send must return an event array or null.');
                }
                $event = $processedEvent;
            }

            $eventId = $this->storeEvent($event);

            // 🛡️ FIX-S31-RVA (بازبینی T31 — نشت محتوا به system_alerts/کانال‌های
            // خارجی): storeEvent پارامتر آرایه‌ای «by-value» می‌گیرد و پاک‌سازی
            // فقط روی کپیِ داخلی انجام می‌شود؛ نسخه‌ی خامِ event به handleAlerting
            // می‌رسید ⇒ رازهای داخل پیام استثنا (password=…/token=…) و PII در
            // system_alerts.title/message و پیام تلگرام/ایمیل/اسلک می‌نشست. اکنون
            // کپیِ پاک‌سازی‌شده به هشدار می‌رود (پاک‌سازی خودتوان است؛ storeEvent
            // دوباره اعمالش می‌کند بدون تغییر رفتار).
            // 🛡️ FIX-S31-18/39 (تکمیل): هشدار فقط وقتی رویداد واقعاً ذخیره شده —
            // storeEvent در شکست/drop با null جواب می‌دهد.
            if ($eventId !== null) {
                $this->handleAlerting($this->sanitizeTextualSecrets($this->sanitizeData($event)), $eventId);
            }
            // 🛡️ FIX-S31RR2-O: پاک‌سازی breadcrumbs از بدنه به finally منتقل شد —
            // مسیرهای خروجِ زودهنگام (disabled/نمونه‌برداری/ignore) و شکست store
            // قبلاً کلکتور را پر نگه می‌داشتند و در فرایندهای طولانی‌عمر (worker/
            // cron) breadcrumbهای بی‌ربطِ خطای قبل به رخداد بعدی می‌چسبید.

            return $eventId;

        } catch (\Throwable $e) {
            $logger = $this->getLogger();
            if ($logger) {
                $logger->critical('sentry.error_monitor.failed', [
                    'channel' => 'sentry',
                    'error' => $e->getMessage(),
                ]);
            } else {
                @error_log('Sentry Error Monitor Critical Failure: ' . $e->getMessage());
            }
            return null;
        } finally {
            // 🛡️ FIX-S31RR2-O: breadcrumbs در «همهٔ» مسیرهای خروج پاک می‌شوند.
            $this->breadcrumbs->clear();
        }
    }

    /**
     * 🚨 Capture Anomaly - شناسایی خطاهای منطقی (Silent Failures)
     *
     * این متد برای زمانی است که کد کرش نمی‌کند اما دیتای اشتباه تولید کرده است.
     * مثال: تراز کیف پول با تراکنش‌ها یکی نیست.
     */
    /** @param array<string, mixed> $context */
    public function captureAnomaly(
        string $anomalyType,
        string $message,
        array $context = [],
        string $level = 'critical',
        ?int $userId = null
    ): ?string {
        try {
            if (!$this->config['enabled']) {
                return null;
            }

            // ناهنجاری‌ها همیشه ثبت می‌شوند چون خطرناک‌تر از Exceptionهای معمولی هستند
            $event = [
                'event_id' => $this->generateEventId(),
                'timestamp' => microtime(true),
                'level' => $level,
                'message' => "[ANOMALY] {$anomalyType}: {$message}",
                'logger' => 'anomaly_detector',
                'platform' => 'php',
                'environment' => $this->config['environment'],
                'release' => $this->config['release'],
                'user' => $this->getUserContext($userId),
                'request' => $this->getRequestContext(),
                'tags' => array_merge($this->getTags(), ['type' => 'anomaly']),
                'extra' => $context,
                'breadcrumbs' => $this->breadcrumbs->getAll(),
            ];

            $eventId = $this->storeEvent($event);

            // ناهنجاری‌ها به طور پیش‌فرض در سطح Critical هستند و باید Alert شوند
            // 🛡️ FIX-S31-RVA: همان پاک‌سازی مسیر captureException (پیام ناهنجاری
            // حاوی راز/PII نباید به کانال‌های خارجی بریزد).
            // 🛡️ FIX-S31-18/39 (تکمیل): هشدار فقط وقتی رویداد واقعاً ذخیره شده.
            if ($eventId !== null) {
                $this->handleAlerting($this->sanitizeTextualSecrets($this->sanitizeData($event)), $eventId);
            }

            return $eventId;

        } catch (\Throwable $e) {
            $logger = $this->getLogger();
            if ($logger) {
                $logger->error('captureAnomaly failed', ['error' => $e->getMessage()]);
            } else {
                @error_log('Sentry captureAnomaly failed: ' . $e->getMessage());
            }
            return null;
        } finally {
            // 🛡️ FIX-S31RR2-O: breadcrumbs در «همهٔ» مسیرهای خروج پاک می‌شوند.
            $this->breadcrumbs->clear();
        }
    }

    /**
     * 📝 Capture Message - برای لاگ پیام‌های manual
     */
    public function captureMessage(
        string $message,
        string $level = 'info',
        array $context = [],
        ?int $userId = null
    ): ?string {
        try {
            if (!$this->config['enabled'] || !$this->shouldCapture()) {
                return null;
            }

            $event = [
                'event_id' => $this->generateEventId(),
                'timestamp' => microtime(true),
                'level' => $level,
                'message' => $message,
                'logger' => 'php',
                'platform' => 'php',
                'environment' => $this->config['environment'],
                'release' => $this->config['release'],
                'user' => $this->getUserContext($userId),
                'request' => $this->getRequestContext(),
                'tags' => $this->getTags(),
                'extra' => $context,
                'breadcrumbs' => $this->breadcrumbs->getAll(),
            ];

            $eventId = $this->storeEvent($event);

            // 🛡️ FIX-S31RR2-P (تقارن قرارداد هشدار): captureException و
            // captureAnomaly پس از ذخیرهٔ موفق هشدار می‌فرستند ولی captureMessage
            // هرگز — پیامِ «critical» (مثل شکست BackupService:1066) فقط ذخیره
            // می‌شد و هیچ system_alerts/پوشِ کانالی نمی‌گرفت (ناهم‌تقارنی خاموش).
            // همان گیت سطح (error/critical/fatal) + همان پاک‌سازی RVA/18-39.
            if ($eventId !== null) {
                $this->handleAlerting($this->sanitizeTextualSecrets($this->sanitizeData($event)), $eventId);
            }

            return $eventId;

        } catch (\Throwable $e) {
            $logger = $this->getLogger();
            if ($logger) {
                $logger->error('captureMessage failed', ['error' => $e->getMessage()]);
            } else {
                @error_log('Sentry captureMessage failed: ' . $e->getMessage());
            }
            return null;
        } finally {
            // 🛡️ FIX-S31RR2-O: breadcrumbs در «همهٔ» مسیرهای خروج پاک می‌شوند.
            $this->breadcrumbs->clear();
        }
    }

    /**
     * 🍞 Add Breadcrumb
     */
    /** @param array<string, mixed> $data */
    public function addBreadcrumb(string $message, string $category = 'default', string $level = 'info', array $data = []): void
    {
        $this->breadcrumbs->add($message, $category, $level, $data);
    }

    /**
     * @param array<string, mixed> $extraContext
     * @return array<string, mixed>
     */
    private function buildEvent(\Throwable $exception, ?int $userId, array $extraContext, string $level): array
    {
        $stackTrace = $this->stackAnalyzer->analyze($exception);
        $fingerprint = $this->generateFingerprint($exception, $stackTrace);
        $eventId = $this->generateEventId();

        return [
            'event_id' => $eventId,
            'timestamp' => microtime(true),
            'level' => $level,
            'logger' => 'php',
            'platform' => 'php',
            'sdk' => [
                'name' => 'chortke-sentry',
                'version' => '1.0.0',
            ],
            'exception' => [
                'type' => get_class($exception),
                'value' => $exception->getMessage(),
                'stacktrace' => $stackTrace,
                'module' => $this->getModuleFromException($exception),
            ],
            'fingerprint' => $fingerprint,
            'environment' => $this->config['environment'],
            'release' => $this->config['release'],
            'server_name' => gethostname(),
            'user' => $this->getUserContext($userId),
            'request' => $this->getRequestContext(),
            'contexts' => $this->contextEnricher->enrich(),
            'tags' => $this->getTags(),
            'breadcrumbs' => $this->breadcrumbs->getAll(),
            'extra' => array_merge($extraContext, [
                'php_version' => PHP_VERSION,
                'memory_usage' => memory_get_usage(true),
                'peak_memory' => memory_get_peak_usage(true),
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $event
     * 🛡️ FIX-S31-18 (تکمیل، بازبینی نهایی): قرارداد صادقانه — در شکست ذخیره یا
     * drop توسط rate-limit، null برمی‌گردد (نه event_id جعلی) تا فراخوان‌ها
     * هشداری برای رویدادِ ناموجود نفرستند (هم‌پیوند FIX-S31-39).
     */
    private function storeEvent(array $event): ?string
    {
        try {
            // EM2: Filter PII and mask secrets recursively prior to storage to secure persistence logs
            // 🛡️ FIX-CH11: پاک‌سازی متنی/ساختاری نیز پیش از persist — ماسکِ کلیدی
            // به‌تنهایی متنِ پیام/URL/SQL را که secret داخلش جاسازی شده پاک نمی‌کرد.
            $event = $this->sanitizeTextualSecrets($this->sanitizeData($event));
            $eventId = $event['event_id'] ?? null;
            if (!is_string($eventId) || $eventId === '') {
                throw new \UnexpectedValueException('Sentry event_id must be a non-empty string.');
            }
            $exception = is_array($event['exception'] ?? null) ? $event['exception'] : [];
            $user = is_array($event['user'] ?? null) ? $event['user'] : [];
            $request = is_array($event['request'] ?? null) ? $event['request'] : [];
            $stackTrace = is_array($exception['stacktrace'] ?? null) ? $exception['stacktrace'] : [];

            $fingerprint = str_value($event['fingerprint'] ?? $this->generateSimpleFingerprint($event));

            // EM1: Throttle and consolidate database writes under high-volume bursts
            if ($this->isRateLimited($fingerprint)) {
                // 🛡️ FIX-S31-39 (بازبینی T31): رخدادهای «ردشده توسط rate-limit»
                // قبلاً کاملاً بی‌رصد حذف می‌شدند — اپراتور نمی‌دانست طوفان خطا
                // چند رخداد را دور ریخته است. اکنون شمارندهٔ ساعتی در کش
                // (sentry:rate_limited_drops) نگه داشته می‌شود و روی نقاط عطف
                // (اولین، ۱۰۰اُم، …) هشدار لاگ می‌شود؛ بدنهٔ رخداد (چون همان
                // fingerprint است) از قبل در issue ثبت شده — فقط «رویداد» اضافی
                // شمرده و دور ریخته می‌شود.
                $this->countRateLimitedDrop();
                // 🛡️ FIX-S31-39 (تکمیل): رخدادِ dropشده دیگر شناسهٔ جعلی برنمی‌گرداند —
                // هشدار فقط برای رویدادِ واقعاً ذخیره‌شده ارسال می‌شود.
                return null;
            }

            $existingIssue = $this->model->findExistingIssue($fingerprint, str_value($this->config['environment']));

            if ($existingIssue) {
                $this->model->updateIssueStats((int)$existingIssue->id, str_value($event['level']));
                $issueId = (int)$existingIssue->id;
            } else {
                // 🛡️ FIX-X229 (راند 60): پیش از ساخت ردیف، ایسوی resolved با همان
                // fingerprint جستجو و بازگشایی می‌شود (رفتار regression). رصد زنده:
                // createIssue روی fingerprint تکراری → Duplicate 1062 روی idx_fingerprint
                // → بلعِ ساکت رخداد بازگشت باگ (کورِ کامل اپراتور پس از resolve).
                $resolvedIssue = $this->model->findReopenableIssue($fingerprint, str_value($this->config['environment']));
                if ($resolvedIssue) {
                    $this->model->reopenIssue((int)$resolvedIssue->id);
                    $this->model->updateIssueStats((int)$resolvedIssue->id, str_value($event['level']));
                    $issueId = (int)$resolvedIssue->id;
                } else {
                    $issueId = $this->model->createIssue([
                        'fingerprint' => $fingerprint,
                        'level' => $event['level'],
                        'title' => $this->getIssueTitle($event),
                        'culprit' => $this->getCulprit($event),
                        'environment' => $this->config['environment'],
                        'release' => $this->config['release'],
                        'metadata' => [
                            'exception_type' => $exception['type'] ?? null,
                            'platform' => $event['platform'] ?? 'php',
                        ]
                    ]);
                }
            }

            // 🛡️ FIX-R31R2 (F2): json_encode ستون‌های payload با JSON_INVALID_UTF8_SUBSTITUTE —
            // یک بایت invalid UTF-8 (exception message باینری، هدر/کوئری خام) قبلاً
            // json_encode را به false می‌انداخت → str_value('') در SentryModel → ستون
            // خالی در حالی که ردیف event بدون stack_trace/breadcrumbs/context درج می‌شد
            // (همان کلاس خرابی S31-18 که برای عنوان‌ها رفع شد، برای payload زنده بود).
            // جایگزینی بایت نامعتبر با U+FFFD داده را حفظ می‌کند.
            $this->model->storeEventRecord([
                'event_id' => $event['event_id'],
                'issue_id' => $issueId,
                'level' => $event['level'],
                'message' => $event['message'] ?? $exception['value'] ?? '',
                'exception_type' => $exception['type'] ?? null,
                'stack_trace' => json_encode($stackTrace, JSON_INVALID_UTF8_SUBSTITUTE),
                'breadcrumbs' => json_encode($event['breadcrumbs'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'user_context' => json_encode($event['user'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'request_context' => json_encode($event['request'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'device_context' => json_encode($event['contexts'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'tags' => json_encode($event['tags'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'extra' => json_encode($event['extra'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'environment' => $event['environment'],
                'release_version' => $event['release'],
                'user_id' => $user['id'] ?? null,
                // Masked IP from request context mapped securely (EM2 enforced)
                'ip_address' => $request['ip'] ?? null,
                'user_agent' => $request['user_agent'] ?? null,
            ]);

            return $eventId;
        } catch (\Throwable $e) {
            // Log only to internal logger, avoid echoing to stdout during tests
            $logger = $this->getLogger();
            if ($logger) {
                $logger->error('storeEvent failed', ['error' => $e->getMessage()]);
            } else {
                @error_log('Sentry storeEvent failed: ' . $e->getMessage());
            }
            // 🛡️ FIX-S31-18 (تکمیل): شکست persist = null (نه fallback id) — فراخوان
            // هشدار نمی‌فرستد و رویدادِ ناموجود ادعا نمی‌شود.
            return null;
        }
    }

    /** @param array<string, mixed> $event */
    private function handleAlerting(array $event, string $eventId): void
    {
        $exception = is_array($event['exception'] ?? null) ? $event['exception'] : [];
        $stackTrace = is_array($exception['stacktrace'] ?? null) ? $exception['stacktrace'] : [];
        $frames = is_array($stackTrace['frames'] ?? null) ? $stackTrace['frames'] : [];
        $firstFrame = is_array($frames[0] ?? null) ? $frames[0] : [];
        if (!in_array($event['level'], ['error', 'critical', 'fatal'])) {
            return;
        }

        $this->alertDispatcher->dispatch([
            'type' => 'error',
            'severity' => $this->mapLevelToSeverity(str_value($event['level'])),
            'title' => $this->getIssueTitle($event),
            'message' => $exception['value'] ?? $event['message'] ?? '',
            'event_id' => $eventId,
            'environment' => $event['environment'],
            'metadata' => [
                'exception_type' => $exception['type'] ?? null,
                'file' => $firstFrame['file'] ?? null,
                'line' => $firstFrame['line'] ?? null,
            ]
        ]);
    }

    /** @param array<string, mixed> $stackTrace */
    private function generateFingerprint(\Throwable $exception, array $stackTrace): string
    {
        $frames = is_array($stackTrace['frames'] ?? null) ? $stackTrace['frames'] : [];
        $frame = is_array($frames[0] ?? null) ? $frames[0] : [];
        $normalizedMessage = $this->normalizeMessage($exception->getMessage());
        
        $components = [
            get_class($exception),
            $frame['file'] ?? '',
            $frame['line'] ?? '',
            $normalizedMessage,
        ];

        $hash = hash('sha256', implode('|', $components));
        // Debug: print components to see why fingerprints differ
        // error_log("Sentry Fingerprint Components: " . json_encode($components) . " -> Hash: $hash");
        return $hash;
    }

    private function normalizeMessage(string $message): string
    {
        $normalized = (string) preg_replace('/\d+/', 'N', $message);
        $normalized = (string) preg_replace('/0x[0-9a-f]+/i', '0xHEX', $normalized);
        $normalized = (string) preg_replace('/\/[\w\/]+\//', '/PATH/', $normalized);
        // 🛡️ FIX-R31R2 (F5): substr خام ۲۰۰ بایتی در میانهٔ نویسهٔ چندبایتی (پیام
        // فارسی/چندبایتی استثنا) UTF-8 نامعتبر می‌ساخت → fingerprint هش‌شده خراب/تهی
        // می‌شد. الگوی FIX-S31-18 همین فایل: ورودی معتبر UTF-8 با mb_strcut مرز
        // نویسه را حفظ می‌کند؛ ورودی غیر-UTF-8 (باینری) به substr خام برمی‌گردد.
        if (strlen($normalized) > 200) {
            $cut = mb_strcut($normalized, 0, 200, 'UTF-8');
            $normalized = preg_match('//u', $normalized) === 1 && $cut !== ''
                ? $cut
                : substr($normalized, 0, 200);
        }
        return $normalized;
    }

    /** @param array<string, mixed> $event */
    private function generateSimpleFingerprint(array $event): string
    {
        $exception = is_array($event['exception'] ?? null) ? $event['exception'] : [];
        $message = str_value($event['message'] ?? $exception['value'] ?? '');
        $type = str_value($exception['type'] ?? 'message');
        return hash('sha256', $type . '|' . $this->normalizeMessage($message));
    }

    /** @param array<string, mixed> $event */
    private function getIssueTitle(array $event): string
    {
        $exception = is_array($event['exception'] ?? null) ? $event['exception'] : [];
        if (isset($exception['type'])) {
            $type = str_value($exception['type']);
            // 🛡️ FIX-X225 (راند 59): برای کلاس بدون namespace (RuntimeException، PDOException، …)
            // strrchr false می‌داد و کل نام به substr(…,1) می‌رفت → حرف اولِ همهٔ عنوان‌ها
            // بلعیده می‌شد («rrorException»، «untimeException»، «DOException»).
            $afterNs = strrchr($type, '\\');
            $shortType = $afterNs === false ? $type : substr($afterNs, 1);
            // 🛡️ FIX-S31-18 (بازبینی T31): پیام استثنا فارسی/چندبایتی است — قطع با
            // substr خام در میانهٔ نویسه، UTF-8 نامعتبر می‌سازد و INSERT روی
            // utf8mb4 با خطای 1366 (Incorrect string value) می‌مُرد ⇒ کل رخداد
            // (ایسو + event) گم می‌شد. mb_strcut مرز نویسه را حفظ می‌کند.
            return $shortType . ': ' . mb_strcut(str_value($exception['value'] ?? ''), 0, 100, 'UTF-8');
        }
        // 🛡️ FIX-S31-18: همان قرارداد برای مسیر پیام‌محور (150 بایت).
        return mb_strcut(str_value($event['message'] ?? 'Unknown Error'), 0, 150, 'UTF-8');
    }

    /** @param array<string, mixed> $event */
    private function getCulprit(array $event): ?string
    {
        $exception = is_array($event['exception'] ?? null) ? $event['exception'] : [];
        $stackTrace = is_array($exception['stacktrace'] ?? null) ? $exception['stacktrace'] : [];
        $frames = is_array($stackTrace['frames'] ?? null) ? $stackTrace['frames'] : [];
        $frame = is_array($frames[0] ?? null) ? $frames[0] : null;
        if ($frame === null) return null;
        $file = basename(str_value($frame['file'] ?? ''));
        $function = str_value($frame['function'] ?? '');
        return $file ? "{$file} in {$function}" : null;
    }

    /** @return array<string, mixed> */
    private function getUserContext(?int $userId): array
    {
        $context = ['id' => $userId];
        if ($userId) {
            try {
                $user = $this->model->getUserData($userId);
                if ($user && !empty($user->email)) {
                    $parts = explode('@', (string)$user->email, 2);
                    $maskedEmail = mb_substr($parts[0], 0, 1) . '***@' . ($parts[1] ?? '');
                    $context['email'] = $maskedEmail;
                    $context['username'] = 'User #' . $userId;
                }
            } catch (\Throwable $e) {
                @error_log('[SentryErrorMonitor] getUserContext failed: ' . $e->getMessage());
            }
        }
        return $context;
    }

    /** @return array<string, mixed> */
    private function getRequestContext(): array
    {
        $query = app()->request->query();
        $cleanQuery = [];
        if (is_array($query)) {
            foreach ($query as $k => $v) {
                $cleanQuery[$k] = is_string($k) && $this->isSensitiveRequestParameter($k)
                    ? '[REDACTED]'
                    : $v;
            }
        }

        return [
            'url' => $this->redactUriQuery(app()->request->uri()),
            'method' => app()->request->method(),
            'query_string' => $cleanQuery !== [] ? http_build_query($cleanQuery) : null,
            'headers' => $this->getHeaders(),
            'ip' => get_client_ip(),
            'user_agent' => get_user_agent(),
        ];
    }

    private function isSensitiveRequestParameter(string $name): bool
    {
        $normalized = strtolower($name);
        $exactNames = [
            'token', 'access_token', 'refresh_token', 'api_token',
            'sig', 'api_key', 'authorization', 'password', 'secret',
            'cvv', 'card', 'key',
        ];

        return in_array($normalized, $exactNames, true)
            || str_ends_with($normalized, '_token')
            || str_ends_with($normalized, '_secret')
            || str_ends_with($normalized, '_key');
    }

    private function redactUriQuery(string $uri): string
    {
        $queryStart = strpos($uri, '?');
        if ($queryStart === false) {
            return $uri;
        }

        $fragmentStart = strpos($uri, '#', $queryStart);
        $queryEnd = $fragmentStart === false ? strlen($uri) : $fragmentStart;
        $query = substr($uri, $queryStart + 1, $queryEnd - $queryStart - 1);
        $cleanQuery = preg_replace_callback(
            '/(^|&)([^=&#]*)(=)([^&#]*)/',
            function (array $matches): string {
                if (!$this->isSensitiveRequestParameter(urldecode($matches[2]))) {
                    return $matches[0];
                }

                return $matches[1] . $matches[2] . $matches[3] . '[REDACTED]';
            },
            $query
        );

        if ($cleanQuery === null) {
            return $uri;
        }

        return substr($uri, 0, $queryStart + 1) . $cleanQuery . substr($uri, $queryEnd);
    }

    /**
     * FIX-S27B-F14 (۲): رداکشن نام‌دارِ هدرهای IP-proxy — CF-CONNECTING-IP،
     * TRUE-CLIENT-IP، X-FORWARDED-FOR و… قبلاً خام ذخیره می‌شدند و IP کامل
     * (برخلاف request.ip ماسک‌شده) در request_context می‌نشست.
     */
    private const PROXY_IP_HEADERS = [
        'FORWARDED', 'FORWARDED-FOR', 'VIA',
        'X-FORWARDED', 'X-FORWARDED-FOR', 'X-FORWARDED-HOST', 'X-FORWARDED-SERVER',
        'X-REAL-IP', 'X-CLIENT-IP', 'X-CLUSTER-CLIENT-IP',
        'CF-CONNECTING-IP', 'TRUE-CLIENT-IP', 'FASTLY-CLIENT-IP',
    ];

    /**
     * FIX-PAY-001: الگوهای حساس کانونیکال برای نام هدر — مقایسه روی
     * شکل نرم‌شده (upper + '-' → '_') انجام می‌شود تا X-API-KEY/X-API-KEY و
     * X-Webhook-Signature و نسخه‌های underscore هم گرفته شوند.
     */
    private const SENSITIVE_HEADER_SUBSTRINGS = [
        'AUTH', 'COOKIE', 'TOKEN', 'SECRET', 'PASSWORD', 'PASSWD', 'SIGNATURE',
        'API_KEY', 'SESSION', 'CREDENTIAL', 'NONCE', 'PRIVATE_KEY', 'ACCESS_KEY',
    ];

    private function isSensitiveHeaderName(string $header): bool
    {
        $canonical = strtoupper(str_replace('-', '_', $header));
        foreach (self::SENSITIVE_HEADER_SUBSTRINGS as $needle) {
            if (str_contains($canonical, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function getHeaders(): array
    {
        $headers = [];
        foreach ((array)$_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $header = str_replace('HTTP_', '', $key);
                $header = str_replace('_', '-', $header);
                if (in_array($header, self::PROXY_IP_HEADERS, true)) {
                    // همان ماسک PII که برای request.ip استفاده می‌شود — سازگاری کامل
                    $headers[$header] = $this->maskIpValue(str_value($value));
                    continue;
                }
                // FIX-PAY-001: هدرهای حساس (Authorization/Cookie/… قبلاً مستثنا بودند ولی هدرهایی
                // مانند X-API-KEY و X-Webhook-Signature خام در request_context ذخیره و در
                // پنل ادمین نمایش داده می‌شدند) اکنون کامل رداکت می‌شوند.
                if ($this->isSensitiveHeaderName($header)) {
                    $headers[$header] = '[REDACTED]';
                    continue;
                }
                $headers[$header] = $value;
            }
        }
        return $headers;
    }

    /** @return array<string, mixed> */
    private function getTags(): array
    {
        return [
            'environment' => $this->config['environment'],
            'release' => $this->config['release'],
            'server_name' => gethostname(),
            'php_version' => PHP_VERSION,
        ];
    }

    private function getModuleFromException(\Throwable $exception): ?string
    {
        $class = get_class($exception);
        $parts = explode('\\', $class);
        return $parts[0] ?? null;
    }

    private function generateEventId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * 🛡️ FIX-S31-39 (بازبینی T31): release باید «کامیت» را معرف باشد، نه نام
     * شاخه را. پیاده‌سازی قبلی فقط basename(ref) می‌داد — یعنی در حالت عادیِ
     * HEAD سیمبولیک، «main» (نام شاخه) به‌عنوان release ثبت می‌شد و دو استقرارِ
     * کاملاً متفاوت روی یک شاخه، release یکسان داشتند — ردیابی «این خطا در
     * کدام build بوده» ناممکن می‌شد. زنجیرهٔ fallback (بدون exec در مسیر عادی):
     *   ۱) .git/HEAD خام = هش دیتاچد → همان هش (12 نویسه)؛
     *   ۲) .git/HEAD = «ref: …» → خواندن .git/<ref> → هش کامیت؛
     *   ۳) packed-refs → جست‌وجوی خط «<hash> <ref>»؛
     *   ۴) git rev-parse --short HEAD (exec، فقط وقتی .git هست ولی ریف خوانده
     *      نشد — خروجی اعتبارسنجی می‌شود)؛
     *   ۵) نام شاخه (بهتر از unknown)؛
     *   ۶) config('app.release').
     * خروجی با «g» پیشوند می‌شود (قرارداد Sentry: g<short-sha>) تا از نام
     * شاخه/رشتهٔ آزاد قابل تمیز باشد.
     */
    private function detectRelease(): ?string
    {
        $gitDir = dirname(__DIR__, 4) . '/.git';
        $headFile = $gitDir . '/HEAD';
        try {
            if (is_file($headFile)) {
                $head = trim((string)file_get_contents($headFile));

                // ۱) HEAD دیتاچد — هش خام
                if (preg_match('/^[0-9a-f]{7,40}$/i', $head)) {
                    return 'g' . substr($head, 0, 12);
                }

                // ۲) HEAD سیمبولیک — ریف را از فایل ریف بخوان
                if (preg_match('/^ref:\s*(\S+)/', $head, $matches)) {
                    $ref = $matches[1];
                    $refFile = $gitDir . '/' . $ref;
                    if (is_file($refFile)) {
                        $commit = trim((string)file_get_contents($refFile));
                        if (preg_match('/^[0-9a-f]{7,40}$/i', $commit)) {
                            return 'g' . substr($commit, 0, 12);
                        }
                    }

                    // ۳) packed-refs (پس از gc فایل ریف شلخته می‌شود)
                    $packed = $gitDir . '/packed-refs';
                    if (is_file($packed)) {
                        $packedContent = (string)file_get_contents($packed);
                        if (preg_match('/^([0-9a-f]{40})\s+' . preg_quote($ref, '/') . '\s*$/mi', $packedContent, $pm)) {
                            return 'g' . substr($pm[1], 0, 12);
                        }
                    }

                    // ۴) exec — فقط fallback؛ خروجی اعتبارسنجی می‌شود
                    $short = trim((string)@exec('git -C ' . escapeshellarg(dirname($gitDir)) . ' rev-parse --short HEAD 2>/dev/null'));
                    if ($short !== '' && preg_match('/^[0-9a-f]{4,12}$/i', $short)) {
                        return 'g' . $short;
                    }

                    // ۵) نام شاخه — هنوز بهتر از «unknown»
                    $branch = basename($ref);
                    if ($branch !== '' && $branch !== $ref) {
                        return $branch;
                    }
                }
            }
        } catch (\Throwable) {
            // خواندن git شکست خورد — fallback config
        }
        $release = config('app.release', 'unknown');
        return is_string($release) ? $release : null;
    }

    private function shouldCapture(): bool
    {
        $sampleRate = float_value($this->config['sample_rate'] ?? 1.0);
        if ($sampleRate >= 1.0) return true;
        if ($sampleRate <= 0.0) return false;

        // EM3: Use only a validated, non-empty string as the deterministic
        // sampling identity. Request headers are untrusted/mixed input and
        // must never be blindly cast before hashing.
        $traceCandidate = app()->request->header('x-request-id');
        $traceId = is_string($traceCandidate) ? trim($traceCandidate) : '';
        if ($traceId === '') {
            $traceId = get_client_ip() . '|' . get_user_agent();
        }

        // Derive deterministic 32-bit value from the validated trace signature
        $hashValue = hexdec(substr(md5($traceId), 0, 8));
        $maxLimit = 0xFFFFFFFF;

        return ($hashValue / $maxLimit) <= $sampleRate;
    }

    private function shouldIgnore(\Throwable $exception): bool
    {
        $class = get_class($exception);
        return in_array($class, is_array($this->config['ignore_exceptions'] ?? null) ? $this->config['ignore_exceptions'] : [], true);
    }

    private function mapLevelToSeverity(string $level): string
    {
        return match($level) {
            'critical', 'fatal' => 'critical',
            'error' => 'high',
            'warning' => 'medium',
            default => 'low',
        };
    }

    public function setConfig(string $key, mixed $value): void
    {
        $this->config[$key] = $value;
    }

    /** @return array<string, mixed> */
    public function getStatistics(string $period = 'today'): array
    {
        $stats = $this->model->getErrorStats($period, str_value($this->config['environment']));

        return [
            'total_issues' => $stats->total_issues ?? 0,
            'total_events' => $stats->total_events ?? 0,
            'critical_count' => $stats->critical_count ?? 0,
            'error_count' => $stats->error_count ?? 0,
            'warning_count' => $stats->warning_count ?? 0,
        ];
    }

    /**
     * EM1: Throttles event captures under rapid exception bursts to maintain DB responsiveness
     *
     * FIX-S27B-F14 (۱): شمارش با increment اتمیک قرارداد CacheInterface انجام
     * می‌شود (قبلاً get+set غیراتمیک بود — سیل هم‌زمان بیش از ۱۰ رویداد رد
     * می‌کرد). TTL پنجرهٔ ۶۰ثانیه‌ای فقط یک‌بار روی اولین increment پین می‌شود؛
     * اگر به هر دلیل کلید TTL نداشت، در همان مسیر self-heal می‌شود.
     */
    private function isRateLimited(string $fingerprint): bool
    {
        $cacheKey = 'sentry:burst_limit:' . md5($fingerprint);
        
        try {
            // SET NX + TTL claims the first event atomically; later events only
            // increment the same live bucket. This avoids the old ttl()+set race.
            if ($this->cache->add($cacheKey, 1, 60)) {
                return false;
            }

            $current = $this->cache->increment($cacheKey, 1);
            if (!is_int($current) || $current < 1) {
                // Cache failure is fail-open for telemetry throttling.
                return false;
            }

            // Block if limit exceeded (10 errors per 60s)
            return $current > 10;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 🛡️ FIX-S31-39 (بازبینی T31): شمارش رخدادهای دورریختهٔ سیل — شمارندهٔ
     * سراسریِ ساعتی در کش با self-heal مثل isRateLimited (TTL فقط وقتی
     * خالی/منقضی است دوباره پین می‌شود). لاگ روی نقاط عطف تا خودِ شمارنده
     * منبع اسپم لاگ نشود: اولین رد شدن و هر ۱۰۰اُم.
     */
    private function countRateLimitedDrop(): void
    {
        try {
            $key = 'sentry:rate_limited_drops';
            $count = $this->cache->increment($key, 1);
            if (!is_int($count) || $count < 1) {
                return; // کش در دسترس نیست — شمارش best-effort است
            }
            if ($count === 1) {
                // TTL پنجرهٔ ساعتی — کلیدِ تازه‌ساخته‌شده را علامت‌گذاری کن
                $this->cache->set($key, $count, 3600);
            }
            if ($count === 1 || $count % 100 === 0) {
                $logger = $this->getLogger();
                if ($logger) {
                    $logger->warning('sentry.burst_rate_limit_dropped_events', [
                        'channel' => 'sentry',
                        'dropped_total_last_hour' => $count,
                    ]);
                }
            }
        } catch (\Throwable) {
            // شمارشِ پایش هرگز نباید مسیر اصلی ذخیره را بپَراند
        }
    }

    /**
     * EM2: Recursive deep filtering of PII identifiers and sensitive secrets to enforce GDPR compliance
     */
    /**
     * 🛡️ FIX-CH11 (گزارش بخش‌های ۸-۴۰): پاک‌سازی متنی مقادیر رشته‌ای پیش از
     * ذخیرهٔ پایدار — الگوهای credential درون متن (پیام استثنا، query string،
     * SQL با literal) با placeholder جایگزین می‌شوند تا secretها با دامنهٔ
     * دسترسی/عمر بیشتر از درخواست اصلی در sentry_events ماندگار نشوند.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function sanitizeTextualSecrets(array $data): array
    {
        $result = [];
        foreach ((array)$data as $key => $value) {
            if (is_array($value)) {
                $result[$key] = $this->sanitizeTextualSecrets($value);
                continue;
            }
            if (!is_string($value) || $value === '') {
                $result[$key] = $value;
                continue;
            }
            $text = $value;
            // password=… / token=… / api_key=… / bearer … / access_token=… و مشابه
            $text = preg_replace(
                '/((?:password|passwd|secret|token|api[_-]?key|access[_-]?key|client[_-]?secret|authorization)\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&;]+)/i',
                '$1[FILTERED]',
                $text
            ) ?? $text;
            // 🛡️ FIX-S31-39 (بازبینی T31): فرم JSON-quoted — رشته‌هایی مثل
            // 'Error: {"password":"x"}' مسیر JSON-Decode کاملِ maskPii نمی‌روند
            // و الگوی بالا هم کوتیشنِ «بین کلید و دونقطه» را نمی‌گیرد. این الگو
            // مقدارِ کوتیش‌شدهٔ کلیدهای حساس را می‌پوشاند ("password":"x" و
            // 'token':'y' و حتی password:"x").
            $text = preg_replace(
                '/(?<![a-z0-9])(["\']?)(password|passwd|secret|token|api[_-]?key|apikey|authorization|credential|access[_-]?token)\1\s*:\s*(["\'])[^"\']*\3/i',
                '$1$2$1:$3[FILTERED]$3',
                $text
            ) ?? $text;
            // Authorization: Bearer <jwt-like>
            $text = preg_replace('/(Bearer\s+)[A-Za-z0-9\-\._~\+\/]+=*/i', '$1[FILTERED]', $text) ?? $text;
            // SQL با literal حساس: WHERE email='…' / password = '…'
            $text = preg_replace(
                "/((?:password|passwd|secret|token|api[_-]?key|email)\s*=\s*)('[^']*'|\"[^\"]*\")/i",
                '$1[FILTERED]',
                $text
            ) ?? $text;
            // query string با پارامتر حساس: ?token=…&x=1
            $text = preg_replace(
                '/([?&](?:token|password|secret|api[_-]?key|access[_-]?token|sig(?:nature)?)=)[^&\s]*/i',
                '$1[FILTERED]',
                $text
            ) ?? $text;
            $result[$key] = $text;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function sanitizeData(array $data): array
    {        // FIX-PAY-001: الگوها بر روی کلید کانونیکال (lower + '-' → '_') مصاله می‌شود تا
        // 'x-api-key' (فرم هیفن) با الگوی 'api_key' مطابقت کند؛ '…signature' و 'nonce'
        // هم اضافه شدند (پیشتر signature/nonce خام به sentry_events می‌رفت).
        $sensitiveKeys = ['password', 'passwd', 'secret', 'token', 'api_key', 'auth', 'authorization', 'cookie', 'session', 'card', 'credit', 'signature', 'nonce', 'credential', 'private_key', 'access_key'];
        $result = [];

        foreach ((array)$data as $key => $value) {
            $lowKey = str_replace('-', '_', strtolower((string)$key));
            
            $isSensitive = false;
            foreach ($sensitiveKeys as $sKey) {
                if (str_contains($lowKey, $sKey)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $result[$key] = '[FILTERED]';
                continue;
            }

            if (is_array($value)) {
                $result[$key] = $this->sanitizeData($value);
            } elseif (
                in_array($lowKey, ['ip', 'ip_address', 'remote_addr'], true)
                // FIX-S27B-F14 (۳): گارد مرزی — کلیدهای هدرِ IP-proxy (مثل x-real-ip)
                // هم که از مسیر دیگری وارد event شوند، ماسک می‌شوند
                // 🛡️ FIX-R31R2 (F3): $lowKey چند خط بالاتر با جایگزینی '-' → '_'
                // نرمال شده است؛ پسوندهای '-ip'/'-ip-address' هرگز true نمی‌شدند
                // (گارد مرده) و کلیدهایی مثل 'forwarded-ip' از ماسک IP می‌گریختند.
                // پسوند روی کلید زیرخط‌نرمال شده بررسی می‌شود: '_ip' و '_ip_address'.
                || (str_ends_with($lowKey, '_ip') || str_ends_with($lowKey, '_ip_address'))
            ) {
                // Mask the last octet/segments of IP address to defend PII disclosure vectors
                $result[$key] = $this->maskIpValue(str_value($value));
            } elseif ($lowKey === 'email' && is_string($value) && str_contains($value, '@')) {
                // EM2: ایمیل mask بشه (نه حذف) — برای debug مفیده ولی PII محافظت بشه
                $result[$key] = $this->maskEmail($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * FIX-S27B-F14: ماسک IP (اختصاص آخرین اکتت/سگمنت) — مشترک بین
     * sanitizeData و رداکشن هدرهای IP-proxy در getHeaders.
     */
    private function maskIpValue(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return (string)preg_replace('/\d+$/', 'XXX', $ip);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return (string)preg_replace('/:[0-9a-fA-F]+$/', ':XXXX', $ip);
        }
        // لیست‌جداشدهٔ X-Forwarded-For و مقادیر غیر-IP — ماسک کامل
        return '[MASKED]';
    }

    /**
     * ایمیل mask: u***r@domain.com
     */
    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '[MASKED_EMAIL]';
        }

        $local = $parts[0];
        $domain = $parts[1];

        // 🛡️ FIX-R31R2: نویسهٔ اول local قبلاً با اندیس بایتی ($local[0]) خوانده
        // می‌شد و در local-part فارسی/چندبایتی نویسه را از وسط می‌بُرید → UTF-8
        // نامعتبری که بعداً مسیر جایگزینیِ F2 را تغذیه می‌کرد (U+FFFD تکراری).
        // mb_substr مرز نویسه را حفظ می‌کند (همان الگوی mb_substr برای نویسهٔ آخر).
        $firstChar = mb_substr($local, 0, 1, 'UTF-8');
        if (mb_strlen((string)$local) <= 2) {
            $masked = $firstChar . '***';
        } else {
            $masked = $firstChar . str_repeat('*', mb_strlen((string)$local) - 2) . mb_substr($local, -1);
        }

        return $masked . '@' . $domain;
    }
}
