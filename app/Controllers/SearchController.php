<?php

namespace App\Controllers;

use App\Services\Search\SearchOrchestrator;
use App\Controllers\BaseController;

/**
 * SearchController - جستجوی جامع
 *
 * GET /admin/search?q=...   → نتایج ادمین (JSON)
 * GET /search?q=...         → نتایج کاربر (JSON یا صفحه)
 */
class SearchController extends BaseController
{
    private SearchOrchestrator $searchService;
    private \Core\RateLimiter $rateLimiter;

    public function __construct(
        SearchOrchestrator $searchService,
        \Core\RateLimiter $rateLimiter
    , ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->searchService = $searchService;
        $this->rateLimiter = $rateLimiter;
    }

    /**
     * جستجوی ادمین - پاسخ JSON
     */
    public function adminSearch(): void
    {
        $query = trim($this->request->str('q', ''));

        // 🛡️ M-05/L-01 (بخش ۳۲): اعتبارسنجی قبل از rate-limit — عبارت کوتاه/خالی
        // نباید سهمیهٔ limiter را بسوزاند؛ mb_strlen به‌جای strlen (کاراکتر نه بایت —
        // یک حرف فارسی ۲ بایت است و strlen آن را «۲ کاراکتر» می‌شمرد).
        if (mb_strlen((string)$query, 'UTF-8') < 2) {
            $this->response->json(['success' => true, 'query' => $query, 'results' => []]);
            return;
        }

        // Rate Limit چندلایه برای ادمین (IP + User ID + Global)
        $userId = user_id();
        $ip = get_client_ip();
        $fingerprint = function_exists('generate_device_fingerprint') ? generate_device_fingerprint() : md5($ip);

        // Section 8.8 — limits now sourced from config/rate_limits.php:search.*
        $admUser = get_rate_limit_config('search', 'admin_user');
        $admIp   = get_rate_limit_config('search', 'admin_ip');
        $admFp   = get_rate_limit_config('search', 'admin_fingerprint');
        $limits = [
            'admin_search_user:' . $userId             => [(int)$admUser['max_attempts'], (int)$admUser['decay_minutes']],
            'admin_search_ip:' . $ip                   => [(int)$admIp['max_attempts'],   (int)$admIp['decay_minutes']],
            'admin_search_fingerprint:' . $fingerprint => [(int)$admFp['max_attempts'],   (int)$admFp['decay_minutes']],
        ];

        foreach ((array)$limits as $key => $conf) {
            if (!$this->rateLimiter->attempt($key, $conf[0], $conf[1])) {
                $this->response->json(['success' => false, 'message' => 'Too many requests'], 429);
                return;
            }
        }

        $page = max(1, $this->request->int('page', 1));
        $limit = max(1, min(50, $this->request->int('limit', 5)));
        $offset = ($page - 1) * $limit;

        $results = $this->searchService->searchAdmin(\App\Services\Search\SearchQuery::fromArray(['q' => $query, 'limit' => $limit, 'offset' => $offset]));

        // محاسبه تعداد کل نتایج
        $total = array_sum(array_map(fn($v) => is_array($v) ? count($v) : 0, $results));
        $results['total'] = $total;

        $this->response->json([
            'success' => true,
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * جستجوی کاربر - پاسخ JSON (برای sidebar AJAX و صفحه کامل)
     */
    public function userSearch(): void
    {
        $userId = (int)user_id();
        $query = trim($this->request->str('q', ''));

        // 🛡️ M-05/L-01 (بخش ۳۲): اعتبارسنجی قبل از rate-limit (strlen → mb_strlen).
        if (mb_strlen((string)$query, 'UTF-8') < 2) {
            $this->response->json(['success' => true, 'query' => $query, 'results' => []]);
            return;
        }

        $ip = get_client_ip();
        $fingerprint = function_exists('generate_device_fingerprint') ? generate_device_fingerprint() : md5($ip);

        // Section 8.8 — limits now sourced from config/rate_limits.php:search.*
        $genCfg = get_rate_limit_config('search', 'general');
        $advCfg = get_rate_limit_config('search', 'advanced');
        $limits = [
            'user_search_ip:' . $ip                   => [(int)$genCfg['max_attempts'], (int)$genCfg['decay_minutes']],
            'user_search_fingerprint:' . $fingerprint => [(int)$advCfg['max_attempts'], (int)$advCfg['decay_minutes']],
        ];

        if ($userId > 0) {
            $limits['user_search_user:' . $userId] = [(int)$advCfg['max_attempts'], (int)$advCfg['decay_minutes']];
        }

        foreach ((array)$limits as $key => $conf) {
            if (!$this->rateLimiter->attempt($key, $conf[0], $conf[1])) {
                $this->response->json(['success' => false, 'message' => 'Too many requests'], 429);
                return;
            }
        }

        $page = max(1, $this->request->int('page', 1));
        $limit = max(1, min(50, $this->request->int('limit', 5)));
        $offset = ($page - 1) * $limit;

        $results = $this->searchService->searchUser(\App\Services\Search\SearchQuery::fromArray(['q' => $query, 'limit' => $limit, 'offset' => $offset]), $userId);

        // 🛡️ M-05 (بخش ۳۲): سهمیهٔ limiter داخلی Provider (search:user:{id}) قبلاً با
        // success:true و نتیجهٔ خالی پاسخ داده می‌شد — اکنون HTTP 429 صادقانه.
        if (!empty($results['rate_limited'])) {
            $this->response->json(['success' => false, 'message' => 'Too many requests'], 429);
            return;
        }

        // 🛡️ M-05 (بخش ۳۲): total واقعی — شمارش آیتم‌های دامنه‌ها داخل items (قبلاً
        // array_map روی ['items'=>…, 'total'=>…] می‌شمرد و count(items) = تعداد
        // دامنه‌ها می‌شد، نه تعداد نتایج).
        $domainItems = is_array($results['items'] ?? null) ? $results['items'] : [];
        $total = array_sum(array_map(
            static fn(mixed $v): int => is_array($v) ? count($v) : 0,
            array_values($domainItems)
        ));
        $results['total'] = $total;

        $this->response->json([
            'success' => true,
            'query'   => $query,
            'results' => $results,
        ]);
    }

    /**
     * مسیر /search - JSON یا صفحه HTML صفحه کامل
     */
    public function fullResults(): void
    {
        $userId = (int)user_id();
        $query = trim($this->request->str('q', ''));
        $ip = get_client_ip();
        $fingerprint = function_exists('generate_device_fingerprint') ? generate_device_fingerprint() : md5($ip);

        // اگر AJAX / JSON بخواند
        $accept = str_value($this->request->header('accept'));
        if (str_contains($accept, 'application/json')) {
            $this->userSearch();
            return;
        }

        // 🛡️ M-05/L-01 (بخش ۳۲): اعتبارسنجی قبل از rate-limit (strlen → mb_strlen).
        if (mb_strlen((string)$query, 'UTF-8') < 2) {
            view('user.search.results', [
                'title'   => 'نتایج جستجو',
                'query'   => $query,
                'results' => [],
                'page'    => 1,
            ]);
            return;
        }

        // Section 8.8 — limits now sourced from config/rate_limits.php:search.*
        $genCfg = get_rate_limit_config('search', 'general');
        $advCfg = get_rate_limit_config('search', 'advanced');
        $limits = [
            'full_search_ip:' . $ip                   => [(int)$genCfg['max_attempts'] + 15, (int)$genCfg['decay_minutes']],
            'full_search_fingerprint:' . $fingerprint => [(int)$genCfg['max_attempts'] + 5,  (int)$genCfg['decay_minutes']],
        ];

        if ($userId > 0) {
            $limits['full_search_user:' . $userId] = [(int)$advCfg['max_attempts'] + 10, (int)$advCfg['decay_minutes']];
        }

        foreach ((array)$limits as $key => $conf) {
            if (!$this->rateLimiter->attempt($key, $conf[0], $conf[1])) {
                $this->session->setFlash('error', 'تعداد درخواست‌های شما بیش از حد مجاز است.');
                $this->response->redirect(url('/'));
                return;
            }
        }

        $page = max(1, $this->request->int('page', 1));
        $perPage = 20;

        $searchQuery = \App\Services\Search\SearchQuery::fromArray([
            'q' => $query, 'limit' => $perPage, 'offset' => ($page - 1) * $perPage
        ]);
        $results = $this->searchService->searchUser($searchQuery, $userId);

        // 🛡️ M-05 (بخش ۳۲): سهمیهٔ limiter داخلی Provider — همان رفتار limiter سطح
        // کنترلر (پیام خطا + ریدایرکت)، نه صفحهٔ خالیِ «نتیجه‌ای یافت نشد».
        if (!empty($results['rate_limited'])) {
            $this->session->setFlash('error', 'تعداد درخواست‌های شما بیش از حد مجاز است.');
            $this->response->redirect(url('/'));
            return;
        }

        view('user.search.results', [
            'title'   => 'نتایج جستجو',
            // FIX (Task 4-a-1 / F-6): عبارت خام پاس داده می‌شود (JSON و ویو) —
            // escaping فقط در لایهٔ خروجی (e() در ویو)؛ قبلاً htmlspecialchars
            // اینجا + e() در ویو دوبار escape می‌کرد و «&amp;» نمایش می‌داد.
            'query'   => $query,
            // 🛡️ M-05 (بخش ۳۲): خروجی searchUser قالب {items, total} دارد — ویو
            // آرایهٔ دامنه-کلیددار می‌خواهد؛ قبلاً کل شکل پاسخ داده می‌شد و هیچ
            // بخشی رندر نمی‌شد ($results['transactions'] همیشه null).
            'results' => is_array($results['items'] ?? null) ? $results['items'] : [],
            'page'    => $page,
        ]);
    }
}
