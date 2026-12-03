<?php

declare(strict_types=1);

namespace Core\Strategies;

use Core\Cache;
use Core\RateLimitStrategy;

/**
 * FixedWindowStrategy — استراتژی کلاسیک
 *
 * کیفیت: سادهSplittedو سریع
 * نقطه ضعف: edge case در مرز پنجره‌ها
 *
 * نحوه کار:
 *   - شمارنده‌ای برای هر پنجره
 *   - پس از انقضای پنجره، ریست می‌شود
 *   - Atomic increment در Redis برای جلوگیری از race condition
 */
class FixedWindowStrategy implements RateLimitStrategy
{
    private Cache $cache;
    private string $prefix = 'rl:fw:';

    public function __construct(Cache $cache) {
        $this->cache = $cache;
    }

    public function attempt(string $key, int $maxAttempts, int $decayMinutes): bool
    {
        $cacheKey = $this->prefix . $key;
        $ttlSeconds = $decayMinutes * 60;

        // M21 Fix: ادغام کل فرآیند ارزیابی و افزایش ترافیک در یک مرحله واحد و کاملاً اتمیک (Atomic)
        $redis = $this->cache->redis();
        if ($redis !== null) {
            $rKey = $this->getRedisKey($cacheKey);

            $script = <<<'LUA'
local current = redis.call('INCR', KEYS[1])
if current == 1 then
  redis.call('EXPIRE', KEYS[1], ARGV[1])
end
if current > tonumber(ARGV[2]) then
  return 0
end
return 1
LUA;

            $allowed = int_value($redis->eval($script, [$rKey, $ttlSeconds, $maxAttempts], 1));
            return $allowed === 1;
        }

        // M21 Fix: برای درایور فایل از متد بازنویسی‌شده و امن `increment` مجهز به قفل اتمیک flock استفاده می‌شود
        $current = $this->cache->increment($cacheKey, 1, $ttlSeconds);
        
        if ($current === false || $current > $maxAttempts) {
            return false;
        }

        return true;
    }

    public function getAttempts(string $key): int
    {
        $cacheKey = $this->prefix . $key;
        $value = $this->cache->get($cacheKey, 0);
        return int_value($value);
    }

    public function availableIn(string $key): int
    {
        $cacheKey = $this->prefix . $key;
        $ttl = $this->cache->ttl($cacheKey);
        // FIX-M2M7: TTL منفی Redis (-1 بدون TTL / -2 کلید غایب) هرگز به
        // Retry-After نشت نمی‌کند — قرارداد: بدون انتظار یعنی 0
        return max(0, is_int($ttl) ? $ttl : 0);
    }

    public function clear(string $key): void
    {
        $cacheKey = $this->prefix . $key;
        $this->cache->forget($cacheKey);
    }

    /**
     * 🛡️ FIX-R80-Q1 (کشف جانبی §۵.۲ CHANGES-R79 — درخواست کارفرما ۲۰۲۶-۱۱-۲۲):
     * پاک‌سازی الگوییِ کلیدهای پنجرهٔ ثابت (rl:fw:*) — باتری تست/QA باید بتواند
     * سهمیه‌های ریت‌لیمیتِ باقی‌مانده از ران قبلی را ریست کند (درس سگای ۱۳:
     * کلیدهای chortke:rl:fw:* با پنجرهٔ ۶۰دقیقه‌ای بین ران‌ها زنده می‌مانند و
     * تست‌های بعدی را بی‌دلیل رد می‌کنند).
     *
     * فقط درایور Redis (کلیدهای فایل خودشان TTL دارند و در QA به‌کار نمی‌روند)؛
     * در دسترس نبودن Redis یعنی 0 کلید حذف‌شده — نه خطا.
     *
     * @param string $suffixPattern الگوی پسوند کلید منطقی (پیش‌فرض: همه)
     * @return int شمار کلیدهای حذف‌شده
     */
    public function clearPattern(string $suffixPattern = '*'): int
    {
        // Cache کلاینت خام phpredis را برمی‌گرداند (نه wrapper) — ولی آن را
        // با OPT_SCAN=SCAN_RETRY مقداردهی کرده (Cache.php اتصال) ⇒ الگوی
        // تکرار scan همانند Core\Redis::scanKeys امن است.
        $redis = $this->cache->redis();
        if (!$redis instanceof \Redis) {
            return 0;
        }

        $pattern = $this->getRedisKey($this->prefix . $suffixPattern);
        $keys = [];
        $iterator = null;
        while (false !== ($batch = $redis->scan($iterator, $pattern, 100))) {
            foreach ($batch as $key) {
                $keys[] = $key;
            }
            if ($iterator === 0 || $iterator === '0') {
                break;
            }
        }
        if ($keys === []) {
            return 0;
        }

        $deleted = $redis->del($keys);
        return is_int($deleted) ? $deleted : 0;
    }

    public function getName(): string
    {
        return 'fixed_window';
    }

    private function getRedisKey(string $key): string
    {
        $prefix = config('redis.prefix', 'chortke');
        return $prefix . ':' . $key;
    }
}
