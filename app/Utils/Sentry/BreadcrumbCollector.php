<?php

namespace App\Utils\Sentry;

/**
 * 🍞 BreadcrumbCollector - جمع‌آوری Breadcrumbs
 * 
 * Breadcrumb = مسیر کاربر قبل از وقوع خطا
 * 
 * انواع breadcrumb:
 * - navigation: تغییر صفحه
 * - http: درخواست API
 * - user: اکشن کاربر (کلیک، submit)
 * - console: لاگ console
 * - query: کوئری دیتابیس
 * - transaction: تراکنش مالی
 */
class BreadcrumbCollector
{
    /** @var list<array<string, mixed>> */
    private array $breadcrumbs = [];
    private int $maxBreadcrumbs = 50;

    /**
     * ➕ Add Breadcrumb
     */
    /** @param array<string, mixed> $data */
    public function add(
        string $message,
        string $category = 'default',
        string $level = 'info',
        array $data = []
    ): void {
        $breadcrumb = [
            'timestamp' => microtime(true),
            'message' => $message,
            'category' => $category,
            'level' => $level,
            'data' => $data,
        ];

        $this->breadcrumbs[] = $breadcrumb;

        // حذف قدیمی‌ها اگر بیش از حد باشد
        if (count($this->breadcrumbs) > $this->maxBreadcrumbs) {
            array_shift($this->breadcrumbs);
        }
    }

    /**
     * 🌐 Add Navigation
     */
    public function addNavigation(string $from, string $to): void
    {
        $this->add(
            "Navigated from {$from} to {$to}",
            'navigation',
            'info',
            ['from' => $from, 'to' => $to]
        );
    }

    /**
     * 🔗 Add HTTP Request
     */
    public function addHttpRequest(
        string $method,
        string $url,
        ?int $statusCode = null,
        ?float $duration = null
    ): void {
        $this->add(
            "{$method} {$url}",
            'http',
            'info',
            // 🛡️ FIX-R31R2: array_filter بدون callback مقدارهای falsy را هم می‌انداخت —
            // status_code=0 (مثلاً خطای transport/cURL قبل از دریافت response) و
            // duration=0.0 مقادیر «واقعی» مسیر کاربر بودند و breadcrumb HTTP ناقص
            // ذخیره می‌شد. فیلتر صریح فقط null را حذف می‌کند.
            array_filter([
                'method' => $method,
                'url' => $url,
                'status_code' => $statusCode,
                'duration' => $duration ? round($duration, 2) . 'ms' : null,
            ], static fn($v) => $v !== null)
        );
    }

    /**
     * 👤 Add User Action
     */
    /** @param array<string, mixed> $data */
    public function addUserAction(string $action, array $data = []): void
    {
        $this->add(
            $action,
            'user',
            'info',
            $data
        );
    }

    /**
     * 📊 Add Database Query
     */
    public function addQuery(string $query, ?float $duration = null): void
    {
        // حذف parametersها برای امنیت
        $sanitizedQuery = preg_replace('/\bVALUES\s*\([^)]+\)/i', 'VALUES (?)', $query);
        $q = (string)($sanitizedQuery ?? '');
        // 🛡️ FIX-S31-18 (بازبینی T31): قطع مرز-نویسه‌ای — کوئری با literal فارسی با
        // substr خام UTF-8 نامعتبر می‌ساخت و json_encode کل breadcrumbs به false
        // می‌افتاد (بافر مسیر کاربر در persist گم می‌شد).
        if (strlen($q) > 100) {
            $q = preg_match('//u', $q) === 1 && ($cut = mb_strcut($q, 0, 100, 'UTF-8')) !== ''
                ? $cut
                : substr($q, 0, 100);
        }

        $this->add(
            $q,
            'query',
            'info',
            array_filter([
                'duration' => $duration ? round($duration, 2) . 'ms' : null,
            ])
        );
    }

    /**
     * 💰 Add Transaction
     */
    public function addTransaction(string $type, float $amount, int $userId): void
    {
        $this->add(
            "Transaction: {$type}",
            'transaction',
            'info',
            [
                'type' => $type,
                'amount' => $amount,
                'user_id' => $userId,
            ]
        );
    }

    /**
     * 🖥️ Add Console Log
     */
    public function addConsole(string $message, string $level = 'log'): void
    {
        $this->add(
            $message,
            'console',
            $level,
            []
        );
    }

    /**
     * ⚠️ Add Error
     */
    /** @param array<string, mixed> $data */
    public function addError(string $message, array $data = []): void
    {
        $this->add(
            $message,
            'error',
            'error',
            $data
        );
    }

    /**
     * 📝 Get All Breadcrumbs
     */
    /** @return list<array<string, mixed>> */
    public function getAll(): array
    {
        return $this->breadcrumbs;
    }

    /**
     * 🧹 Clear
     */
    public function clear(): void
    {
        $this->breadcrumbs = [];
    }

    /**
     * 📊 Get Summary
     */
    /** @return array<string, mixed> */
    public function getSummary(): array
    {
        $categories = [];
        foreach ($this->breadcrumbs as $crumb) {
            $cat = $crumb['category'];
            $categories[$cat] = ($categories[$cat] ?? 0) + 1;
        }

        return [
            'total' => count($this->breadcrumbs),
            'by_category' => $categories,
        ];
    }

    /**
     * ⏱️ Get Recent (آخرین N تا)
     */
    /** @return list<array<string, mixed>> */
    public function getRecent(int $count = 10): array
    {
        return array_slice($this->breadcrumbs, -$count);
    }

    /**
     * 🔍 Filter by Category
     */
    /** @return list<array<string, mixed>> */
    public function filterByCategory(string $category): array
    {
        return array_filter(
            $this->breadcrumbs,
            fn($crumb) => $crumb['category'] === $category
        );
    }

    /**
     * ⚙️ Set Max Breadcrumbs
     */
    public function setMaxBreadcrumbs(int $max): void
    {
        $this->maxBreadcrumbs = $max;
    }
}
