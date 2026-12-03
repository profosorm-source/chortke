<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\LoggerInterface;
use App\Contracts\SearchProviderInterface;
use App\Contracts\SearchServiceInterface;
use Core\RateLimiter;

/**
 * SearchOrchestrator - هماهنگ‌کننده نهایی جستجو
 */
class SearchOrchestrator implements SearchServiceInterface
{
    /** @var SearchProviderInterface[] */
    private array $providers = [];

    private \App\Contracts\LoggerInterface $logger;
    private ?RateLimiter $rateLimiter;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        ?RateLimiter $rateLimiter = null
    ) {        $this->logger = $logger;
        $this->rateLimiter = $rateLimiter;

            }

    public function registerProvider(SearchProviderInterface $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * H-23 FIX: گارد ثبت تکراری — AppServiceProvider این orchestrator را از دو
     * مسیر extend می‌کند (SearchServiceInterface + SearchOrchestrator) و در
     * نتیجه resolver ممکن است بیش از یک بار اجرا شود؛ بدون این گارد هر Provider
     * چندین بار به $providers اضافه می‌شد.
     */
    public function hasProvider(string $providerClass): bool
    {
        return $this->findProvider($providerClass) !== null;
    }

    private function allowSearch(string $scope, ?int $actorId = null, int $max = 60, int $minutes = 1): bool
    {
        if (!$this->rateLimiter) {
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

    public function search(SearchQuery $query): SearchResult
    {
        return $this->searchQuery($query);
    }

    public function searchQuery(SearchQuery $query): SearchResult
    {
        $filters = $query->getFilters();
        $scope = array_key_exists('scope', $filters) ? $filters['scope'] : 'unknown';
        if (!is_string($scope) || $scope === '') {
            throw new \InvalidArgumentException('Search scope must be a non-empty string.');
        }

        $actorRaw = array_key_exists('user_id', $filters) ? $filters['user_id'] : null;
        $actorId = 0;
        if ($actorRaw !== null) {
            if (is_int($actorRaw)) {
                $actorId = $actorRaw;
            } elseif (is_string($actorRaw) && ctype_digit($actorRaw)) {
                $parsedActorId = filter_var($actorRaw, FILTER_VALIDATE_INT);
                if ($parsedActorId === false) {
                    throw new \InvalidArgumentException('Search user_id must be an integer.');
                }
                $actorId = $parsedActorId;
            } else {
                throw new \InvalidArgumentException('Search user_id must be an integer.');
            }
        }

        if (!$this->allowSearch($scope, $actorId > 0 ? $actorId : null)) {
            return new SearchResult([], 0, ['rate_limited' => true]);
        }

        foreach ($this->providers as $provider) {
            if ($provider->supports($scope)) {
                return $provider->search($query);
            }
        }

        return new SearchResult([], 0, ['error' => 'No search provider found for scope: ' . $scope]);
    }

    public function searchAdmin(SearchQuery $query): array
    {
        /** @var AdminSearchProvider|null $provider */
        $provider = $this->findProvider(AdminSearchProvider::class);
        return $provider ? $provider->searchAdmin($query) : ['items' => [], 'total' => 0];
    }

    public function searchUser(SearchQuery $query, int $userId): array
    {
        /** @var UserSearchProvider|null $provider */
        $provider = $this->findProvider(UserSearchProvider::class);
        return $provider ? $provider->searchUser($query, $userId) : ['items' => [], 'total' => 0];
    }

    /**
     * 🧹 M-01 (بخش ۳۲): مسیر ماژول مرده — ModuleSearchProvider/ModuleSearchGateway
     * حذف شدند (هرگز ثبت نمی‌شدند؛ searchModules همیشه [] می‌داد). این متد فقط
     * برای برآوردن قرارداد SearchServiceInterface (declare شده در app/Contracts،
     * خارج از مالکیت این راند) باقی مانده و ورودی را همچنان اعتبارسنجی می‌کند.
     *
     * @param list<string> $modules
     * @return array<string, mixed>
     */
    public function searchModules(array $modules, SearchQuery $query): array
    {
        if (!array_is_list($modules)) {
            throw new \InvalidArgumentException('Search modules must be a list of strings.');
        }
        foreach ($modules as $module) {
            if (!is_string($module) || $module === '') {
                throw new \InvalidArgumentException('Search modules must be a list of strings.');
            }
        }

        return [];
    }

    public function searchAdminModule(string $module, SearchQuery $query): array
    {
        /** @var AdminSearchProvider|null $provider */
        $provider = $this->findProvider(AdminSearchProvider::class);
        if ($provider === null) {
            return ['items' => [], 'total' => 0];
        }

        return $provider->searchRegisteredModule(
            $module,
            $query->getTerm() ?? '',
            $query->getFilters(),
            $query->getLimit(),
            $query->getOffset()
        );
    }


    /**
     * 🧹 M-01 (بخش ۳۲): تنها Provider دارای این متد (ModuleSearchProvider) حذف شد
     * و invalidateModuleCache فراخوانندهٔ تولیدی نداشت — no-op صریح. متد فقط برای
     * سازگاری با SearchServiceInterface نگه داشته شده است.
     */
    public function invalidateModuleCache(string $module): void
    {
        // عمداً خالی — مسیر جستجوی ماژول حذف شد (M-01).
    }

    public function registeredAdminModules(): array
    {
        /** @var AdminSearchProvider|null $provider */
        $provider = $this->findProvider(AdminSearchProvider::class);
        return $provider ? $provider->registeredModules() : [];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchBanners(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchContent(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchContentForExport(string $q, array $filters = [], int $limit = 1000, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchTokens(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchEmails(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchInvestments(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchTickets(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function searchInfluencers(string $q, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $filters, $limit, $offset]);
    }

    /** @return array<string, mixed> */
    public function quickSearchAds(string $q, ?int $userId, int $limit): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $userId, $limit]);
    }

    /** @return array<string, mixed> */
    public function quickSearchSubmissions(string $q, ?int $userId, int $limit): array
    {
        return $this->dispatchArray(__FUNCTION__, [$q, $userId, $limit]);
    }

    /**
     * @param list<mixed> $parameters
     * @return array<string, mixed>
     */
    private function dispatchArray(string $method, array $parameters): array
    {
        $result = $this->__call($method, $parameters);
        if (!is_array($result)) {
            return [];
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param list<mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        foreach ($this->providers as $provider) {
            if (method_exists($provider, $method)) {
                return $provider->{$method}(...$parameters);
            }
        }

        throw new \BadMethodCallException("Method {$method} does not exist in SearchOrchestrator or its providers.");
    }

    private function findProvider(string $class): ?SearchProviderInterface
    {
        foreach ($this->providers as $provider) {
            if ($provider instanceof $class) {
                return $provider;
            }
        }

        return null;
    }
}
