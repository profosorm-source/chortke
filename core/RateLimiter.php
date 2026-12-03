<?php

declare(strict_types=1);

namespace Core;

use Core\Strategies\FixedWindowStrategy;
use Core\Strategies\TokenBucketStrategy;
use Core\Strategies\SlidingWindowStrategy;
use App\Contracts\RateLimiterInterface;
use Core\Logger;

/**
 * RateLimiter - نسخه بهبود یافته فاز ۵ (Section 8.8)
 *
 * ═══════════════════════════════════════════════════════════════════
 * 📏 قرارداد واحد زمان (FIX-8a — ۲۰۲۶-۰۹) — «دقیقه» است، نه ثانیه!
 * ═══════════════════════════════════════════════════════════════════
 * پارامتر سوم attempt() و incrementAttempts() و پارامتر decay در هر سه
 * Strategy ««دقیقه»» است (decayMinutes × 60 = TTL ثانیه در Redis).
 *
 *   ✅ attempt('k', 3, 60)   → ۳ تلاش در ۱ ساعت
 *   ✅ attempt('k', 5, 1)    → ۵ تلاش در ۱ دقیقه
 *   ❌ attempt('k', 3, 3600) → ۳ تلاش در ۶۰ ساعت! (بایاس رایج — ثانیه‌پنداری)
 *
 * پنجره‌های ثانیه‌محور را به دقیقه تبدیل کنید:
 *   RateLimitPolicy::forWindowSeconds الگوست: max(1, ceil($seconds / 60)).
 * throttle() خودش ثانیه می‌گیرد و درونی به دقیقه تبدیل می‌کند.
 *
 * دیگر قراردادهای این کلاس:
 *   - availableIn()/ttl → «ثانیه»ی باقی‌مانده (برای هدر Retry-After).
 *   - maxAttempts → تعداد مجاز در پنجره.
 *   - $failClosed (پیش‌فرض true) → شکست زیرین = رد درخواست (امنیت اول).
 *
 * سازگاری با config/rate_limits.php (کلیدهای decay_minutes) و
 * RateLimitStrategy (امضای decayMinutes) الزامی است — هر فراخوان جدید
 * باید با همین واحد نوشته شود. رفرنس فیکس مشابه: H-10 (KYCCommandService).
 *
 * تغییرات فاز ۵:
 * - Unified policy برای نقاط مختلف (financial, search, task, auth, api)
 * - ادغام با AntiFraud RateLimitingService
 * - Fail-closed برای مسیرهای حساس
 * - Logging یکپارچه
 */
class RateLimiter implements RateLimiterInterface
{
    private RateLimitStrategy $strategy;
    /** Current strategy name (e.g. 'fixed_window') */
    private string $strategyName = 'fixed_window';
    private Cache $cache;
    private EventDispatcher $eventDispatcher;
    private Logger $logger;

    public function __construct(
        Cache $cache,
        EventDispatcher $eventDispatcher,
        Logger $logger,
        string $strategy = 'fixed_window'
    ) {
        $this->cache = $cache;
        $this->eventDispatcher = $eventDispatcher;
        $this->logger = $logger;
        $this->setStrategy($strategy);
    }

    public function setStrategy(string $name): self
    {
        $this->strategy = match($name) {
            'fixed_window' => new FixedWindowStrategy($this->cache),
            'token_bucket' => new TokenBucketStrategy($this->cache),
            'sliding_window' => new SlidingWindowStrategy($this->cache),
            default => throw new \InvalidArgumentException("Unknown strategy: $name"),
        };
        $this->strategyName = $name;
        return $this;
    }

    /**
     * بازگرداندن نام استراتژی فعلی برای استفاده در middleware
     */
    public function getStrategy(): string
    {
        return $this->strategyName;
    }

    /**
     * تلاش یکپارچه با policyهای مختلف (Issue #10 Fix: Default to Fail-Closed for security)
     */
    public function attempt(string $key, ?int $maxAttempts = null, ?int $decayMinutes = null, bool $failClosed = true): bool
    {
        $maxAttempts = $maxAttempts ?? 60;
        $decayMinutes = $decayMinutes ?? 1;

        try {
            $allowed = $this->strategy->attempt($key, $maxAttempts, $decayMinutes);

            if (!$allowed) {
                // FIX-S33B: فراخوانی recordRateLimitExceeded (متد خالی) حذف شد — هشدار زنده
                // از همین‌جا با logger + رویداد rate_limit.exceeded می‌رود (سطرهای بعدی).
                $this->logger->warning('rate_limit.exceeded', [
                    'key' => $key,
                    'max' => $maxAttempts,
                    'decay' => $decayMinutes
                ]);

                // FIX-EVENT-WIRING-2: افزودن نام استراتژی به payload تا
                // HandleRateLimitExceeded بتواند آن را در هشدار ادمین گزارش کند.
                $this->eventDispatcher->dispatch('rate_limit.exceeded', [
                    'key' => $key,
                    'ip' => get_client_ip(),
                    'strategy' => $this->strategyName,
                ]);
            }

            return $allowed;

        } catch (\Throwable $e) {
            $this->logger->error('rate_limiter.failed', ['key' => $key, 'error' => $e->getMessage()]);
            return $failClosed ? false : true; // Fail-closed default for security
        }
    }

    /**
     * شکل‌دهی ترافیک (Traffic Shaping)
     * (Issue #9 Fix: Convert decaySeconds to decayMinutes for attempt())
     */
    public function throttle(string $key, int $maxAttempts = 60, int $decaySeconds = 60): bool
    {
        $decayMinutes = max(1, (int)ceil($decaySeconds / 60));
        $allowed = $this->attempt($key, $maxAttempts, $decayMinutes, true);
        
        if (!$allowed) {
            return false;
        }
        
        // محاسبه میزان فشار
        $attempts = $this->getAttempts($key);
        $threshold = $maxAttempts * 0.5; // از 50% ظرفیت به بعد شروع به کند کردن می‌کنیم
        
        if ($attempts > $threshold) {
            // هر چه به سقف نزدیک‌تر شود، زمان انتظار بیشتر می‌شود
            // مثال: حد 60، تلاش 55 -> تاخیر 500 میلی ثانیه
            // فرمول: (تلاش فعلی - آستانه) / (سقف - آستانه) * حداکثر تاخیر
            $penaltyFactor = ($attempts - $threshold) / ($maxAttempts - $threshold);
            $sleepMs = (int) ($penaltyFactor * 1000); // Max 1000ms delay
            
            if ($sleepMs > 0) {
                // تاخیر عمدی برای خنثی کردن بات‌ها
                usleep($sleepMs * 1000); // تبدیل به میکروثانیه
                
                // لاگینگ فقط برای مواردی که تاخیر زیاد است تا فایل لاگ پر نشود
                if ($sleepMs >= 500) {
                    $this->logger->info('traffic_shaping.applied', [
                        'key' => $key,
                        'delay_ms' => $sleepMs,
                        'attempts' => $attempts
                    ]);
                }
            }
        }
        
        return true;
    }

    /**
     * Rate Limit مخصوص عملیات مالی (حساس)
     */
    public function financial(string $action, int $userId): bool
    {
        $key = "financial:{$action}:{$userId}";
        return $this->attempt($key, 5, 60, true); // Fail-closed برای مالی
    }

    /**
     * Rate Limit برای جستجو (DB heavy)
     */
    public function search(int $userId): bool
    {
        $key = "search:user:{$userId}";
        return $this->attempt($key, 20, 60);
    }

    /**
     * Rate Limit برای تسک‌های اجتماعی
     */
    public function socialTask(int $userId): bool
    {
        $key = "socialtask:{$userId}";
        return $this->attempt($key, 15, 60);
    }

    /** @alias getAttempts() */
    public function attempts(string $key): int
    {
        return $this->getAttempts($key);
    }

    public function getAttempts(string $key): int
    {
        return $this->strategy->getAttempts($key);
    }

    public function hits(string $key): int
    {
        return $this->getAttempts($key);
    }

    public function availableIn(string $key): int
    {
        return $this->strategy->availableIn($key);
    }

    public function clear(string $key): void
    {
        $this->strategy->clear($key);
    }

    /**
     * 🛡️ FIX-R80-Q1: facade پاک‌سازی الگویی کلیدهای پنجرهٔ ثابت (rl:fw:*) برای
     * باتری تست/QA — فقط روی استراتژی FixedWindow معنا دارد؛ شمار کلیدهای
     * حذف‌شده را برمی‌گرداند. مصرف‌کنندهٔ اصلی: دستور CLI qa:clear-rate-limits.
     */
    public function clearFixedWindow(string $suffixPattern = '*'): int
    {
        if ($this->strategy instanceof \Core\Strategies\FixedWindowStrategy) {
            return $this->strategy->clearPattern($suffixPattern);
        }

        return 0;
    }

    /**
     * 🛡️ FIX-R81-Q1: facade پاک‌سازی الگویی کلیدهای سطلِ توکن (rl:tb:* —
     * شامل fallback rl:tb:fw:*) برای باتری تست/QA — قرینهٔ clearFixedWindow.
     * کشف پلی‌راند R81: سهمیهٔ token-bucket مسیر لاگین بین سوئیت‌های
     * مرورگریِ متوالی پاک نمی‌شد و 429های پیاپی می‌ساخت.
     */
    public function clearTokenBucket(string $suffixPattern = '*'): int
    {
        // استراتژی مستقل می‌سازیم: نرم‌افزار ممکن است پیش‌فرضِ fixed_window داشته
        // باشد ولی هم‌زمان کلیدهای rl:tb فعال باشند (استراتژی per-route است).
        return (new \Core\Strategies\TokenBucketStrategy($this->cache))->clearPattern($suffixPattern);
    }

    public function incrementAttempts(string $key, int $decayMinutes): void
    {
        try {
            $this->attempt($key, PHP_INT_MAX, $decayMinutes);
        } catch (\Throwable $e) {
            $this->logger->error('rate_limiter.increment_failed', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function checkLoginAttempt(string $identifier): array
    {
        $rawConfig = config('rate_limits.admin.login', [
            'max_attempts' => 3,
            'decay_minutes' => 10,
            'message' => 'تعداد تلاش‌های ورود ادمین بیش از حد. لطفاً 10 دقیقه صبر کنید.',
        ]);
        $config = is_array($rawConfig) ? $rawConfig : [];

        $rawMaxAttempts = $config['max_attempts'] ?? 3;
        $rawDecayMinutes = $config['decay_minutes'] ?? 10;
        $rawMessage = $config['message'] ?? null;

        $maxAttempts = is_int($rawMaxAttempts) || (is_string($rawMaxAttempts) && ctype_digit($rawMaxAttempts))
            ? max(1, (int)$rawMaxAttempts) : 3;
        $decayMinutes = is_int($rawDecayMinutes) || (is_string($rawDecayMinutes) && ctype_digit($rawDecayMinutes))
            ? max(1, (int)$rawDecayMinutes) : 10;
        $message = is_string($rawMessage) && $rawMessage !== ''
            ? $rawMessage
            : 'تعداد تلاش‌های ورود ادمین بیش از حد. لطفاً دوباره بعدا تلاش کنید.';

        $currentHits = $this->hits($identifier);
        if ($currentHits >= $maxAttempts) {
            $retryAfter = $this->availableIn($identifier);
            return [
                'allowed' => false,
                'remaining' => 0,
                'reset_at' => time() + $retryAfter,
                'retry_after' => $retryAfter,
                'message' => $message,
            ];
        }

        $allowed = $this->attempt($identifier, $maxAttempts, $decayMinutes);
        return [
            'allowed' => $allowed,
            'remaining' => max(0, $maxAttempts - $this->hits($identifier)),
            'reset_at' => time() + ($decayMinutes * 60),
            'retry_after' => $allowed ? 0 : $this->availableIn($identifier),
            'message' => $allowed ? null : $message,
        ];
    }

    public function clearLoginAttempts(string $identifier): void
    {
        $this->clear($identifier);
    }

    public function checkApiLimit(int $userId, int $maxRequests = 60, int $perMinutes = 1): array
    {
        $key = "api:{$userId}";
        $currentHits = $this->hits($key);

        if ($currentHits >= $maxRequests) {
            $retryAfter = $this->availableIn($key);
            return [
                'allowed' => false,
                'remaining' => 0,
                'reset_at' => time() + $retryAfter,
                'retry_after' => $retryAfter,
                'message' => 'تعداد درخواست‌های API بیش از حد مجاز است. لطفاً بعداً تلاش کنید.',
            ];
        }

        $allowed = $this->attempt($key, $maxRequests, $perMinutes);
        return [
            'allowed' => $allowed,
            'remaining' => max(0, $maxRequests - $this->hits($key)),
            'reset_at' => time() + ($perMinutes * 60),
            'retry_after' => $allowed ? 0 : $this->availableIn($key),
            'message' => $allowed ? null : 'تعداد درخواست‌های API بیش از حد مجاز است. لطفاً بعداً تلاش کنید.',
        ];
    }

    public function cleanup(): int
    {
        if (method_exists($this->strategy, 'cleanup')) {
            return $this->strategy->cleanup() ?? 0;
        }

        return 0;
    }
}
