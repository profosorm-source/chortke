<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * SearchQuery - شیء مقدار برای یکپارچه‌سازی پارامترهای جستجو، فیلتر و مرتب‌سازی
 */
final class SearchQuery
{
    private ?string $term;
    /** @var array<string, mixed> */
    private array $filters;
    private int $limit;
    private int $offset;
    private string $sort;
    /** @param array<string, mixed> $filters */
    public function __construct(
        ?string $term = null,
        array $filters = [],
        int $limit = 50,
        int $offset = 0,
        string $sort = 'created_at DESC',
        ?int $limitCeiling = null
    ) {
        // FIX-R36-W3 (F-A14-13): خودِ VO حد دارد — limit [1..200] و offset ≥ 0
        // همین‌جا clamp می‌شود (قبلاً limit منفی از fromArray تا LIMIT -5 می‌رفت و
        // فقط مدیون clamp مصرف‌کننده‌ها بود). sort رشتهٔ آزاد است؛ whitelist آن
        // per-table است و باید در لایهٔ خواننده از safeOrderBy (whitelist ستون +
        // ASC/DESC اجباری) عبور کند — قرارداد برقرار و در gatewayها فعال است.
        //
        // 🛡️ FIX-Q4-MOD24-07: limitCeiling اختیاری فقط برای مسیر صادرات CSV —
        // سقف پیش‌فرض ۲۰۰ برای جستجوی تعاملی حفظ می‌شود؛ صادراتِ ادمین سقف
        // مستقل (تا ۵۰۰۰) دارد و قبلاً بی‌صدا به ۲۰۰ ردیف بریده می‌شد.
        $ceiling = $limitCeiling ?? 200;
        $this->term = $term;
        $this->filters = $filters;
        $this->limit = max(1, min($ceiling, $limit));
        $this->offset = max(0, $offset);
        $this->sort = $sort;
    }

    /** @param array<string, mixed> $filters */
    public static function forExport(?string $term, array $filters, int $limit, int $offset = 0, int $limitCeiling = 5000): self
    {
        return new self($term, $filters, $limit, $offset, 'created_at DESC', $limitCeiling);
    }

    public function getTerm(): ?string { return $this->term; }
    /** @return array<string, mixed> */
    public function getFilters(): array { return $this->filters; }
    public function getLimit(): int { return $this->limit; }
    public function getOffset(): int { return $this->offset; }
    public function getSort(): string { return $this->sort; }

    /**
     * ساخت سریع کوئری از ریکوئست
     */
    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $term = $data['q'] ?? $data['term'] ?? null;
        return new self(
            $term === null ? null : str_value($term),
            is_array($data['filters'] ?? null) ? $data['filters'] : [],
            int_value($data['limit'] ?? 50),
            int_value($data['offset'] ?? 0),
            str_value($data['sort'] ?? 'created_at DESC'));
    }
}