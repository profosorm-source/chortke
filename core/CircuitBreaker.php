<?php

declare(strict_types=1);

namespace Core;

/**
 * CircuitBreaker — Atomic Implementation
 *
 * State Machine: CLOSED → OPEN → HALF_OPEN → CLOSED
 *
 * Failure counter: Cache::increment() (Lua atomic — بدون race condition)
 * State: جداگانه ذخیره میشه (status + opened_at)
 *
 * کلیدهای Redis:
 *   circuit_breaker:{service}:failures  → int (atomic counter, TTL=timeout)
 *   circuit_breaker:{service}:status    → string: closed|open|half_open
 *   circuit_breaker:{service}:opened_at → int (timestamp)
 */
class CircuitBreaker implements \App\Contracts\CircuitBreakerInterface
{
    /** کلید رجیستری نام سرویس‌هایی که حداقل یک‌بار شکست ثبت کرده‌اند (FIX-S31R3) */
    public const REGISTRY_KEY = 'circuit_breaker:registry';
    /** سقف نام‌های رجیستری — قدیمی‌ترین حذف می‌شود (FIX-S31R3) */
    public const REGISTRY_MAX_SERVICES = 200;

    private Cache $cache;
    private int $failureThreshold = 5;
    private int $retryTimeoutSeconds = 60;
    private Logger $logger;
    private EventDispatcher $eventDispatcher;
    /** @var array<string, array{threshold: int, timeout: int}> */
    private array $serviceConfigs = [];

    /**
     * @param array<string, mixed>|null $configuration Explicit configuration for composed runtimes.
     */
    public function __construct(
        Cache $cache,
        Logger $logger,
        EventDispatcher $eventDispatcher,
        ?array $configuration = null
    ) {
        $this->cache = $cache;
        $this->logger = $logger;
        $this->eventDispatcher = $eventDispatcher;

        $configured = $configuration ?? config('circuit_breaker', []);
        if (!is_array($configured)) {
            throw new \InvalidArgumentException('Circuit breaker configuration must be an array.');
        }

        $this->failureThreshold = self::positiveConfigInt(
            $configured['failure_threshold'] ?? 5,
            'failure_threshold',
            1_000_000
        );
        $this->retryTimeoutSeconds = self::positiveConfigInt(
            $configured['retry_timeout_seconds'] ?? 60,
            'retry_timeout_seconds',
            31_536_000
        );

        foreach ($configured as $serviceName => $serviceConfig) {
            if ($serviceName === 'failure_threshold' || $serviceName === 'retry_timeout_seconds') {
                continue;
            }

            if (!is_string($serviceName) || $serviceName === '' || !is_array($serviceConfig)) {
                throw new \InvalidArgumentException('Each circuit breaker service configuration must be a named array.');
            }

            $this->serviceConfigs[$serviceName] = [
                'threshold' => self::positiveConfigInt(
                    $serviceConfig['threshold'] ?? $this->failureThreshold,
                    "{$serviceName}.threshold",
                    1_000_000
                ),
                'timeout' => self::positiveConfigInt(
                    $serviceConfig['timeout'] ?? $this->retryTimeoutSeconds,
                    "{$serviceName}.timeout",
                    31_536_000
                ),
            ];
        }
    }

    private function getThreshold(string $serviceName): int
    {
        return $this->serviceConfigs[$serviceName]['threshold'] ?? $this->failureThreshold;
    }

    private function getTimeout(string $serviceName): int
    {
        return $this->serviceConfigs[$serviceName]['timeout'] ?? $this->retryTimeoutSeconds;
    }

    private static function positiveConfigInt(mixed $value, string $key, int $maximum): int
    {
        if (is_int($value)) {
            $normalized = $value;
        } elseif (is_string($value) && ctype_digit($value)) {
            $normalized = (int)$value;
        } else {
            throw new \InvalidArgumentException("Circuit breaker configuration '{$key}' must be a positive integer.");
        }

        if ($normalized < 1 || $normalized > $maximum) {
            throw new \InvalidArgumentException(
                "Circuit breaker configuration '{$key}' must be between 1 and {$maximum}."
            );
        }

        return $normalized;
    }

    /**
     * Execute the operation behind the circuit breaker for the given service.
     *
     * FIX-R36-W3 (F-A9a-12) — pinned semantics (ممیزی R36: نیازی به تغییر رفتار نیست؛
     * مستندسازی شد تا قراردادها گم نشوند):
     *  ① HALF_OPEN «تک‌پروبِ» توزیع‌شده نیست: گذار open→half_open رزروی نمی‌گیرد و
     *     N ریکوئستِ هم‌زمان پس از انقضای timeout همه operation را امتحان می‌کنند
     *     (thundering-herd ملایم). این تعادلِ آگاهانه است — قفلِ probe توزیع‌شده
     *     مسیر داغ را کند می‌کرد؛ شکستِ دوباره re-trip می‌کند (recordFailure) و
     *     بیشینهٔ ریسک، یکی-دو درخواست اضافه روی سرویسِ در حال بهبود است.
     *  ② getStatus پیش‌فرض 'closed' (fail-open) وقتی state-store خالی/در دسترس نیست
     *     است — هم‌راستا با FIX-S7-1 و قرارداد availability درگاه: breaker هرگز
     *     نباید خودش عامل قطعه‌سازی شود؛ سیاستِ fail-closedِ per-op با CORE-038
     *     در لایهٔ cache/counter است، نه اینجا.
     */
    public function call(string $serviceName, callable $operation, ?callable $fallback = null)
    {
        $timeout = $this->getTimeout($serviceName);
        $threshold = $this->getThreshold($serviceName);

        $status = $this->getStatus($serviceName);

        // ── OPEN: reject fast ──
        if ($status === 'open') {
            $openedAt = int_value($this->cache->get($this->key($serviceName, 'opened_at'), 0));

            if (time() - $openedAt < $timeout) {
                $this->logger->warning('circuit_breaker.open', ['service' => $serviceName]);

                // FIX-C62 (یافتهٔ ۶۲): retry-after از opened_at + timeout محاسبه می‌شود
                $retryAfter = max(1, $timeout - (time() - $openedAt));

                if ($fallback !== null) {
                    return $fallback(new \Core\Exceptions\CircuitBreakerOpenException($serviceName, '', 503, null, $retryAfter));
                }

                throw new \Core\Exceptions\CircuitBreakerOpenException($serviceName, '', 503, null, $retryAfter);
            }

            // Timeout expired → transition to HALF_OPEN
            $this->setStatus($serviceName, 'half_open', $timeout);
            // FIX-C60 (یافتهٔ ۶۰): رویداد گذار open→half_open — شنونده‌ها
            // (AuditCircuitBreakerState و …) قبلاً فقط opened/closed می‌دیدند.
            $this->eventDispatcher->dispatch('circuit_breaker.half_open', ['service' => $serviceName]);
            $status = 'half_open';
        }

        // ── CLOSED or HALF_OPEN: attempt operation ──
        try {
            $result = $operation();

            // Success → reset to CLOSED
            if ($status !== 'closed') {
                $this->eventDispatcher->dispatch('circuit_breaker.closed', ['service' => $serviceName]);
            }

            $this->reset($serviceName);

            return $result;
        } catch (\Throwable $e) {
            // FIX-MODULE1-H5: قرارداد Section 8.4 (core/Exceptions.php:150-154) —
            //   PermanentFailure    -> DO NOT retry, DO NOT count toward CB
            //   RateLimitedFailure  -> back off (don't count toward CB tripping)
            // قبلاً هر Throwable در recordFailure() شمرده می‌شد؛ خطاهای دائمی 4xx یا
            // 429 از provider مدار را باز می‌کردند و سرویس برای درخواست‌های سالم هم
            // unavailable می‌شد. طبقه‌بندی داخل خود CB انجام می‌شود تا همهٔ
            // فراخواننده‌ها (ExternalCallTrait و…) یکسان پوشش داده شوند.
            if ($e instanceof \Core\Exceptions\PermanentFailure || $e instanceof \Core\Exceptions\RateLimitedFailure) {
                $this->logger->info('circuit_breaker.non_trip_failure', [
                    'service' => $serviceName,
                    'class'   => get_class($e),
                    'error'   => $e->getMessage(),
                ]);

                if ($fallback !== null) {
                    return $fallback($e);
                }

                throw $e;
            }

            $this->recordFailure($serviceName, $threshold, $timeout, $status, $e);

            if ($fallback !== null) {
                return $fallback($e);
            }

            throw $e;
        }
    }

    /**
     * Atomic failure recording — Cache::increment (Lua script)
     *
     * 🛡️ FIX-S7-1: این متد از داخل catchِ call() اجرا می‌شود؛ اگر به‌روزرسانی
     * وضعیت (increment/putSeconds/dispatch) خودش استثنا بدهد (قطعی Redis در
     * میانهٔ کار، یا CORE-038 در production بدون Redis)، استثنای «اصلیِ» عملیات
     * جایگزین می‌شد و $fallback دیگر اجرا نمی‌شد — قطعی state-store به ۵۰۰
     * سراسری برای همهٔ مسیرهای مجهز به fallback تبدیل می‌شد (لنز DoS/وضعیت).
     * اکنون خرابی state فقط لاگ می‌شود؛ قرارداد call() (rethrow عین خطای
     * عملیات / اجرای fallback) دست‌نخورده می‌ماند.
     */
    private function recordFailure(string $serviceName, int $threshold, int $timeout, string $currentStatus, \Throwable $e): void
    {
        try {
            // 🛡️ FIX-S31R3 (اسکن پویای breakerهای پیشوند-دار — CHANGES-S31 §8.5):
            // نام‌های پویا (crypto_api_{host} / crypto_rpc_{host} / sms_{provider} /
            // log_notif_webhook_{host} و…) ایستا قابل شمارش نیستند؛ از این به بعد
            // هر سرویسی که حداقل یک‌بار شکست ثبت کند در رجیستری می‌نشیند و
            // HealthCheckService::monitoredBreakerServices() آن را در پروب سلامت/
            // متریک‌ها ادغام می‌کند — دقیقاً همان لحظه‌ای که اپراتور باید آن را ببیند.
            // ثبت در مسیر «شکست» است نه موفقیت ⇒ hot-pathِ reset() بی‌هزینه می‌ماند.
            $this->registerServiceName($serviceName);

            // FIX-C60 (یافتهٔ ۶۰): گذار half_open با شکستِ پروب، فوراً به open
            // برمی‌گردد — قبلاً مسیر re-trip مرده بود: شمارندهٔ failures با TTL=timeout
            // ذخیره می‌شد و half_open فقط بعد از انقضای همان timeout رخ می‌داد؛
            // پس در لحظهٔ شکستِ پروب، شمارنده منقضی بود و increment از ۱ شروع
            // می‌شد (۱ >= threshold هرگز) → مدار تا انباشت threshold شکستِ جدید
            // در حالت half_open (شبیه closed) می‌ماند و سرویسِ بیمار زیر فشار
            // می‌رفت — نقض داکیومنت خود فایل (:۱۲۰ «شکستِ دوباره re-trip می‌کند»).
            if ($currentStatus === 'half_open') {
                $this->setStatus($serviceName, 'open', $timeout);
                $this->cache->putSeconds($this->key($serviceName, 'opened_at'), time(), $timeout * 2);
                $this->logger->critical('circuit_breaker.half_open_probe_failed', [
                    'service' => $serviceName,
                    'error' => $e->getMessage(),
                ]);
                $this->eventDispatcher->dispatch('circuit_breaker.opened', [
                    'service' => $serviceName,
                    'error' => $e->getMessage(),
                ]);
                return;
            }

            $failureKey = $this->key($serviceName, 'failures');

            // Atomic increment — Lua script داخل Cache::increment
            $failures = $this->cache->increment($failureKey, 1, $timeout);

            if ($failures === false) {
                // Cache unavailable — fail-open (اجازه بده ادامه بده)
                $this->logger->warning('circuit_breaker.counter_failed', ['service' => $serviceName]);
                return;
            }

            $this->logger->error('circuit_breaker.failure', [
                'service' => $serviceName,
                'failures' => $failures,
                'threshold' => $threshold,
                'status' => $currentStatus,
                'error' => $e->getMessage(),
            ]);

            // Trip to OPEN if threshold reached
            if ($failures >= $threshold && $currentStatus !== 'open') {
                $this->setStatus($serviceName, 'open', $timeout);
                $this->cache->putSeconds($this->key($serviceName, 'opened_at'), time(), $timeout * 2);

                $this->logger->critical('circuit_breaker.tripped_open', [
                    'service' => $serviceName,
                    'failures' => $failures,
                    'threshold' => $threshold,
                ]);

                $this->eventDispatcher->dispatch('circuit_breaker.opened', [
                    'service' => $serviceName,
                    'error' => $e->getMessage(),
                ]);
            }
        } catch (\Throwable $stateError) {
            $this->logger->error('circuit_breaker.state_update_failed', [
                'service' => $serviceName,
                'error' => $stateError->getMessage(),
            ]);
        }
    }

    /**
     * Reset circuit to CLOSED state
     */
    private function reset(string $serviceName): void
    {
        $this->setStatus($serviceName, 'closed', 3600);
        $this->cache->forget($this->key($serviceName, 'failures'));
        $this->cache->forget($this->key($serviceName, 'opened_at'));
    }

    /**
     * Get current circuit status
     */
    private function getStatus(string $serviceName): string
    {
        return str_value($this->cache->get($this->key($serviceName, 'status'), 'closed'));
    }

    /**
     * Set circuit status
     */
    private function setStatus(string $serviceName, string $status, int $ttlSeconds): void
    {
        $this->cache->putSeconds($this->key($serviceName, 'status'), $status, $ttlSeconds * 2);
    }

    /**
     * Build cache key
     */
    private function key(string $serviceName, string $suffix): string
    {
        return "circuit_breaker:{$serviceName}:{$suffix}";
    }

    /**
     * 🛡️ FIX-S31R3: ثبت نام سرویس در رجیستریِ کش (JSON array، TTL ۳۰ روز که
     * با هر به‌روزرسانی تمدید می‌شود). خواندن ارزانِ بدون-قفل قبل از مسیر قفل‌دار.
     * قرارداد «دیده‌نشدن»: این متد best-effort است — شکست هر مرحله با
     * error_log خام (نه logger تزریقی) بلعیده می‌شود تا ① رجیستری هیچ‌وقت
     * مسیر شمارش خرابی را نشکند (هم‌فلسفهٔ FIX-S7-1 همین متد)، ② در محیط‌های
     * strict-mock/تست که فراخوان کشِ غیرمنتظره NoMatching می‌دهد، رفتار
     * recordFailure بایت‌به‌بایت مثل قبل بماند (لاگر تزریقی تماس اضافه
     * نمی‌گیرد ⇒ پین‌های S7/C60 دست‌نخورده می‌مانند).
     */
    private function registerServiceName(string $serviceName): void
    {
        try {
            $known = $this->cache->get(self::REGISTRY_KEY);
            if (is_array($known) && in_array($serviceName, $known, true)) {
                return;
            }

            $this->cache->withLock(self::REGISTRY_KEY . ':update', function () use ($serviceName): void {
                $known = $this->cache->get(self::REGISTRY_KEY);
                $known = is_array($known) ? $known : [];
                if (in_array($serviceName, $known, true)) {
                    return;
                }
                if (count($known) >= self::REGISTRY_MAX_SERVICES) {
                    array_shift($known); // سقف — قدیمی‌ترین (FIFO) کنار می‌رود
                }
                $known[] = $serviceName;
                $this->cache->putSeconds(self::REGISTRY_KEY, array_values($known), 30 * 86400);
            }, 10, 100);
        } catch (\Throwable $registryError) {
            @error_log('[CircuitBreaker] service-name registry update failed for "' . $serviceName . '": ' . $registryError->getMessage());
        }
    }

    public function isOpen(string $serviceName): bool
    {
        return $this->getStatus($serviceName) === 'open';
    }

    public function isAvailable(string $serviceName): bool
    {
        return !$this->isOpen($serviceName);
    }

    public function reportSuccess(string $serviceName): void
    {
        $this->reset($serviceName);
    }

    public function reportFailure(string $serviceName): void
    {
        $threshold = $this->getThreshold($serviceName);
        $timeout = $this->getTimeout($serviceName);
        $status = $this->getStatus($serviceName);
        $this->recordFailure($serviceName, $threshold, $timeout, $status, new \RuntimeException('Reported failure'));
    }
}
