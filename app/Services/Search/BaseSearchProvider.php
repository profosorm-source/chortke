<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\CacheInterface;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;

/**
 * BaseSearchProvider - کلاس پایه تأمین‌کنندگان جستجو بدون Service Locator
 */
abstract class BaseSearchProvider
{
    protected ?AppSettings $appSettings;
    protected CacheInterface $cache;
    protected LoggerInterface $logger;

    protected const CACHE_TTL_SECONDS = 300;
    protected const CACHE_TTL_MINUTES = 5;
    protected const DEFAULT_LIMIT = 20;
    protected const MAX_LIMIT = 100;

    public function __construct(
        LoggerInterface $logger,
        CacheInterface $cache,
        ?AppSettings $appSettings = null
    ) {
        $this->logger = $logger;
        $this->cache = $cache;
        $this->appSettings = $appSettings;
    }

    // ---------------------------------------------------------------------
    // Shared helpers
    // ---------------------------------------------------------------------

    /**
     * FIX (Round-18 P2): provider-side normalization is truncation-only —
     * control characters are stripped and the term is capped at 100 chars.
     * LIKE wildcards (% _ \) are escaped in exactly ONE layer (the gateway's
     * buildSearchWhere); escaping here AND there double-escaped the value and
     * corrupted matching of literal % / _ / \ terms.
     */
    protected function sanitize(string $q): string
    {
        $stripped = preg_replace('/[\x00-\x1F\x7F]/', '', $q);
        $q = is_string($stripped) ? $stripped : '';
        return trim(mb_substr($q, 0, 100));
    }

    /** @param array<string, mixed> $filters */
    protected function generateCacheKey(string $module, array $filters, int $limit, int $offset): string
    {
        $encoded = json_encode($filters, JSON_THROW_ON_ERROR);
        return 'search:' . $module . ':' . md5($encoded) . ":{$limit}:{$offset}";
    }

    /**
     * Cache is an untyped boundary. Every search cache value must at least be
     * a string-keyed map; accepting an arbitrary scalar here would make a
     * later provider dereference an invalid producer result.
     *
     * @param list<string> $tags
     * @return array<string, mixed>|null
     */
    protected function cacheGet(string $key, array $tags = []): ?array
    {
        $value = empty($tags)
            ? $this->cache->get($key)
            : $this->cache->tags($tags)->get($key);

        if ($value === null) {
            return null;
        }

        return $this->requireStringKeyedArray($value, 'Search cache entries must be arrays.');
    }

    /**
     * Validate a cache/adapter payload at the first boundary where it enters
     * the search layer. This deliberately does not coerce values: producer
     * bugs must remain visible instead of becoming an apparently valid result.
     *
     * @return array<string, mixed>
     */
    protected function requireStringKeyedArray(mixed $value, string $message): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException($message);
        }

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException($message);
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param list<string> $tags */
    protected function cacheSetSeconds(string $key, mixed $value, int $seconds, array $tags = []): bool
    {
        if (empty($tags)) {
            return $this->cache->set($key, $value, $seconds);
        }

        // FIX (Task 4-a-2): مسیر تگ‌دار قبلاً set() را صدا می‌زد که TTL را به
        // دقیقه گرد می‌کرد (TaggedCache::put) ⇒ TTL ۱ ثانیه‌ای جستجوی ادمین
        // عملاً ۶۰ ثانیه می‌زیست. CacheManager::setSeconds دقیق است؛ برای
        // پیاده‌سازی‌های CacheInterface بدون این متد (فیکسچر تست) fallback به set().
        $tagged = $this->cache->tags($tags);
        if (is_object($tagged) && method_exists($tagged, 'setSeconds')) {
            return $tagged->setSeconds($key, $value, $seconds);
        }

        return $tagged->set($key, $value, $seconds);
    }

    protected function getCacheTTL(string $scope): int
    {
        $default = match ($scope) {
            'transactions', 'live_transactions', 'direct_messages', 'user_dms', 'user_transactions' => 15,
            'tickets', 'ads', 'banners', 'influencers', 'tasks', 'user_tickets', 'user_ads', 'user_tasks' => 120,
            'system_settings', 'settings', 'lottery', 'prediction', 'seo', 'seo_ad', 'coupons' => 3600,
            default => 300,
        };

        // FIX (Round-18 P2): the global override used to REPLACE the per-scope
        // default entirely (one setting could cache financial results for hours).
        // It now acts as a ceiling only: min(setting, per-scope default).
        $override = $this->appSettings !== null
            ? $this->appSettings->get('search.cache_ttl', null)
            : config('search.cache_ttl', null);

        if ($override === null) {
            return $default;
        }

        $overrideTtl = int_value($override);
        if ($overrideTtl <= 0) {
            return $default;
        }

        return min($overrideTtl, $default);
    }

    /** @return list<string> */
    protected function searchTags(string ...$tags): array
    {
        $allTags = array_merge(['search'], $tags);
        $filtered = array_filter($allTags, static fn(string $tag): bool => $tag !== '');
        return array_values(array_unique($filtered));
    }

    protected function logSearch(string $type, string $query, ?int $userId): void
    {
        $this->logger->info('search.performed', [
            'type' => $type,
            'query' => $query,
            'user_id' => $userId,
            'timestamp' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, mixed> */
    protected function emptyGlobalResult(): array
    {
        return [
            'users' => [],
            'transactions' => [],
            'tickets' => [],
            'withdrawals' => [],
            'deposits' => [],
            'ads' => [],
            'total' => 0,
        ];
    }

    /** @return array<string, mixed> */
    protected function emptyUserResult(): array
    {
        return [
            'transactions' => [],
            'tickets' => [],
            'ads' => [],
            'tasks' => [],
            'total' => 0,
        ];
    }
}