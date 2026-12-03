<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * UserSearchProvider - تأمین‌کننده اختصاصی جستجوی عمومی سمت کاربران
 */
class UserSearchProvider extends BaseSearchProvider implements \App\Contracts\SearchProviderInterface
{
    private UserSearchGateway $gateway;
    private ?\Core\RateLimiter $rateLimiter;

    public function __construct(
        \App\Contracts\CacheInterface $cache,
        \App\Contracts\LoggerInterface $logger,
        UserSearchGateway $gateway,
        ?\App\Services\Settings\AppSettings $appSettings = null,
        ?\Core\RateLimiter $rateLimiter = null
    ) {
        $this->gateway = $gateway;
        $this->rateLimiter = $rateLimiter;
        parent::__construct($logger, $cache, $appSettings);
    }

    public function supports(string $scope): bool
    {
        return $scope === 'user';
    }

    public function search(\App\Services\Search\SearchQuery $query): \App\Services\Search\SearchResult
    {
        $userId = int_value($query->getFilters()['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new \InvalidArgumentException('User search requires a positive user_id filter.');
        }

        $result = $this->searchUser($query, $userId);
        $itemsValue = array_key_exists('items', $result) ? $result['items'] : [];
        $items = $this->flattenUserItems($itemsValue);
        $total = $result['total'] ?? count($items);
        if (!is_int($total)) {
            throw new \UnexpectedValueException('User search total must be an integer.');
        }

        // searchUser() intentionally keeps its grouped public API. SearchResult
        // has a different contract (list<stdClass>), so retain the grouping in
        // metadata and expose a flat list as its items.
        $metadata = $result;
        $metadata['domains'] = $result['items'] ?? [];
        unset($metadata['items']);

        return new \App\Services\Search\SearchResult($items, $total, $metadata);
    }

    /**
     * FIX (Round-18 P2): mirror of SearchOrchestrator::allowSearch — the direct
     * searchUser()/searchDomain() surface never went through searchQuery(), so
     * user search bypassed the orchestrator rate limiter entirely. Same key
     * format, same budgets, same fail-open semantics when no limiter is
     * available (also the case in unit tests that construct this provider
     * without one).
     */
    private function allowSearch(string $scope, ?int $actorId = null, int $max = 60, int $minutes = 1): bool
    {
        if ($this->rateLimiter === null) {
            return true;
        }

        $identity = $actorId !== null && $actorId > 0
            ? (string)$actorId
            : (function_exists('get_client_ip') ? get_client_ip() : 'unknown');

        $key = 'search:' . $scope . ':' . $identity;
        $allowed = $this->rateLimiter->attempt($key, $max, $minutes, false);
        if (!$allowed) {
            $this->logger->warning('search.rate_limited', ['scope' => $scope, 'actor_id' => $actorId, 'key' => $key]);
        }

        return $allowed;
    }

    /**
     * جستجوی سراسری کاربر روی تمام بخش‌های مرتبط با او (Global User Search)
     *
     * @return array<string, mixed>
     */
    public function searchUser(SearchQuery $query, int $userId): array
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('User search requires a positive user_id.');
        }

        // 🛡️ L-01 (بخش ۳۲): اعتبارسنجی قبل از مصرف سهمیه — قبلاً allowSearch قبل
        // از بررسی طول عبارت صدا زده می‌شد و عبارت‌های نامعتبر/خالی هم باتری
        // rate-limit را می‌سوزاندند.
        $term = $query->getTerm() ?? '';
        $q = $this->sanitize($term);
        if (mb_strlen($q, 'UTF-8') < 2) {
            return ['total' => 0];
        }

        // FIX (Round-18 P2): user search must not bypass the orchestrator's
        // allowSearch rate limiter — gate at the entry with the acting user id.
        if (!$this->allowSearch('user', $userId)) {
            return ['items' => [], 'total' => 0, 'rate_limited' => true];
        }

        $this->logSearch('user_global', $term, $userId);

        $limit = $query->getLimit();
        $offset = $query->getOffset();

        $cacheKey = "global_search_user:{$userId}:" . md5($term . ':' . $limit . ':' . $offset);
        $tags = $this->searchTags('search:user', "search:user:{$userId}");

        $cached = $this->cacheGet($cacheKey, $tags);
        if ($cached !== null) {
            $this->validateUserSearchPayload($cached);
            // FIX-S32 (cache round-trip): بازسازی payload کش با اشیاء stdClass —
            // json_decode(assoc) آیتم‌ها را آرایه کرده؛ نتیجهٔ برگشتی باید هم‌شکل
            // مسیر تازه (گروه‌بندی domain → list<stdClass>) باشد.
            return $this->rebuildCachedUserPayload($cached);
        }

        // لیست تمام ماژول‌هایی که یک کاربر مجاز است جستجو کند
        $domains = [
            'transactions',
            'tickets',
            'ads',
            'tasks',
            'vitrines',
            'contents',
            'direct_messages',
            'withdrawals',
            'manual_deposits',
            'crypto_deposits',
            'referrals',
            'kyc',
            'bank_cards',
            'user_levels',
            'score_history',
            'notifications',
            'audit_trail',
        ];

        /** @var array<string, list<\stdClass>> $results */
        $results = [];
        $total = 0;
        // FIX (Task 4-a-1 / F-2): خطای گذرا در هر دامنه نباید نتیجهٔ تجمیعی را
        // ۳۰۰ ثانیه به‌صورت «خالی» منجمد کند — نتیجهٔ خطادار هرگز کش نمی‌شود.
        $anyDomainError = false;

        foreach ($domains as $domain) {
            $domainResult = $this->searchDomain($domain, $q, $userId, [], $limit, $offset);
            if (!array_key_exists('items', $domainResult)) {
                throw new \UnexpectedValueException("Search domain {$domain} result is missing items.");
            }
            $domainItems = $this->requireObjectList($domainResult['items'], "Search domain {$domain}");
            // FIX-R36-W3 (F-A14-11): total واقعیِ دامین (COUNT برگشتی gateway) —
            // قبلاً count($domainItems) یعنی «تعداد آیتم‌های همین صفحه» جمع می‌شد
            // → کلِ گزارش‌شده برای صفحه‌بندی غلط بود.
            $domainTotal = int_value($domainResult['total'] ?? count($domainItems));
            if (!empty($domainResult['metadata']['error'])) {
                $anyDomainError = true;
            }
            if ($domainItems !== []) {
                $results[$domain] = $domainItems;
            }
            $total += $domainTotal;
        }

        $finalResult = ['items' => $results, 'total' => $total];
        if (!$anyDomainError) {
            // FIX (Task 4-a-1 / F-4a): TTL تجمیعی = کمترین TTL دامنه‌های همین جستجو
            // (بازوهای per-scope در getCacheTTL — transactions/direct_messages = ۱۵s —
            // قبلاً با literal 'search' هرگز اجرا نمی‌شدند و ۳۰۰s قفل می‌کرد).
            $ttl = PHP_INT_MAX;
            foreach ($domains as $domain) {
                $ttl = min($ttl, $this->getCacheTTL($domain));
            }
            $this->cacheSetSeconds($cacheKey, $finalResult, $ttl, $tags);
        }

        return $finalResult;
    }

    /**
     * جستجوی سراسری توسط یک کاربر در یک دامین خاص
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchDomain(
        string $domain,
        string $query,
        int $userId,
        array $filters = [],
        int $limit = 20,
        int $offset = 0
    ): array {
        if ($domain === '') {
            throw new \InvalidArgumentException('User search domain must be non-empty.');
        }
        if ($userId <= 0) {
            throw new \InvalidArgumentException('User search requires a positive user_id.');
        }

        $this->logSearch("user_{$domain}", $query, $userId);

        $filters['user_id'] = $userId;

        $cacheKey = $this->generateCacheKey("user_{$domain}_{$userId}", $filters, $limit, $offset) . ':' . md5($query);
        $tags = $this->searchTags("search:user", "search:user:{$userId}", "search:domain:{$domain}");

        $cached = $this->cacheGet($cacheKey, $tags);
        if ($cached !== null) {
            return $this->normalizeDomainResult($cached, $domain);
        }

        $q = $this->sanitize($query);
        $searchQuery = new SearchQuery($q, $filters, $limit, $offset);
        $results = $this->gateway->searchRegistered($domain, $searchQuery)->toArray();
        $results = $this->normalizeDomainResult($results, $domain);

        // FIX (Task 4-a-1 / F-2): خطای گذرای gateway (search_unavailable) قبلاً به‌صورت
        // نتیجهٔ خالی ۳۰۰ ثانیه کش می‌شد و کل پنجرهٔ خطا را منجمد می‌کرد؛ اکنون فقط
        // نتایج سالم کش می‌شوند — نتیجهٔ خطادار همان‌طور به caller برمی‌گردد.
        // FIX (Task 4-a-1 / F-4a): TTL از خود دامین می‌آید (نه literal 'search') تا
        // بازوهای per-scope getCacheTTL (transactions/DMs = ۱۵s) عملاً اجرا شوند.
        if (empty($results['metadata']['error'])) {
            $ttl = $this->getCacheTTL($domain);
            $this->cacheSetSeconds($cacheKey, $results, $ttl, $tags);
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validateUserSearchPayload(array $payload): void
    {
        if (!array_key_exists('items', $payload) && !array_key_exists('total', $payload)) {
            throw new \UnexpectedValueException('User search cache payload is missing items and total.');
        }

        if (array_key_exists('items', $payload)) {
            $this->flattenUserItems($payload['items']);
        }
        if (array_key_exists('total', $payload) && !is_int($payload['total'])) {
            throw new \UnexpectedValueException('User search cache total must be an integer.');
        }
    }

    /**
     * FIX-S32 (cache round-trip): payload کش را با آیتم‌های stdClass بازمی‌سازد.
     * شکل معتبر هم‌شکل مسیر تازه است: ['items' => [domain => list<stdClass>], 'total' => int].
     *
     * @param array<string, mixed> $payload
     * @return array{items: array<string, list<\stdClass>>, total: int}
     */
    private function rebuildCachedUserPayload(array $payload): array
    {
        $rawItems = $payload['items'] ?? [];
        $rebuilt = [];
        if (is_array($rawItems) && !array_is_list($rawItems)) {
            foreach ($rawItems as $domain => $domainItems) {
                if (is_string($domain) && is_array($domainItems) && array_is_list($domainItems)) {
                    $rebuilt[$domain] = $this->requireObjectList($domainItems, "User search domain {$domain}");
                }
            }
        } elseif (is_array($rawItems) && array_is_list($rawItems)) {
            $rebuilt['user'] = $this->requireObjectList($rawItems, 'User search result');
        }
        return ['items' => $rebuilt, 'total' => int_value($payload['total'] ?? 0)];
    }

    /** @return list<\stdClass> */
    private function flattenUserItems(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException('User search result items must be an array.');
        }

        /** @var list<\stdClass> $items */
        $items = [];
        if (array_is_list($value)) {
            foreach ($value as $item) {
                // FIX-S32 (cache round-trip): Cache::setSeconds JSON-encodes و get()
                // با json_decode(…, true) برمی‌گرداند → stdClassها به آرایهٔ associ تبدیل
                // می‌شوند؛ در مرز کش به stdClass برگردانده می‌شود (coerce، نه خطا).
                if ($item instanceof \stdClass) {
                    $items[] = $item;
                } elseif (is_array($item)) {
                    $items[] = (object)$item;
                } else {
                    throw new \UnexpectedValueException('User search result items must be stdClass values.');
                }
            }
            return $items;
        }

        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException('User search result groups must use string keys.');
            }
            foreach ($this->requireObjectList($item, "User search domain {$key}") as $row) {
                $items[] = $row;
            }
        }

        return $items;
    }

    /** @return list<\stdClass> */
    private function requireObjectList(mixed $value, string $context): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException("{$context} items must be a list.");
        }

        /** @var list<\stdClass> $items */
        $items = [];
        foreach ($value as $key => $row) {
            if (!is_int($key)) {
                throw new \UnexpectedValueException("{$context} items must be a list.");
            }
            // FIX-S32 (cache round-trip): آرایهٔ associ حاصل از json_decode(true)
            // در مرز کش به stdClass تبدیل می‌شود — نتیجهٔ تازه همیشه stdClass است.
            if ($row instanceof \stdClass) {
                $items[] = $row;
            } elseif (is_array($row)) {
                $items[] = (object)$row;
            } else {
                throw new \UnexpectedValueException("{$context} items must be a list of stdClass values.");
            }
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    private function normalizeDomainResult(array $payload, string $domain): array
    {
        if (!array_key_exists('items', $payload)) {
            throw new \UnexpectedValueException("Search domain {$domain} result is missing items.");
        }
        $items = $this->requireObjectList($payload['items'], "Search domain {$domain}");

        $total = array_key_exists('total', $payload) ? $payload['total'] : count($items);
        if (!is_int($total) || $total < 0) {
            throw new \UnexpectedValueException("Search domain {$domain} total must be a non-negative integer.");
        }

        $metadata = array_key_exists('metadata', $payload) ? $payload['metadata'] : [];
        $metadata = $this->requireStringKeyedArray(
            $metadata,
            "Search domain {$domain} metadata must be an associative array."
        );

        return ['items' => $items, 'total' => $total, 'metadata' => $metadata];
    }
}