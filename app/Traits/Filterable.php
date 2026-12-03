<?php

declare(strict_types=1);

namespace App\Traits;

use Core\QueryBuilder;

/**
 * Filterable Trait
 * Provides dynamic multi-column filtration architecture for standard Models.
 */
trait Filterable
{
    /**
     * Automatically applies defined structural filters to the provided QueryBuilder.
     *
     * Uses the Model's self-defined `protected static array $filterable` property.
     * Expected pattern for $filterable map:
     * [
     *    'status' => '=', 
     *    'min_price' => ['price_usdt', '>='], 
     *    'category' => 'IN'
     * ]
     */
    /** @param array<string, mixed> $filters */
    public function applyFilters(QueryBuilder $query, array $filters): QueryBuilder
    {
        // 1. Use static trait-ready mapping or fallback gracefully.
        // Using property_exists ensures stability if not set explicitly on model.
        if (!property_exists(static::class, 'filterable') || empty(static::$filterable)) {
            return $query;
        }

        foreach ((array)$filters as $key => $value) {
            // Ensure value is not blank/null to prevent empty where clauses
            if ($value === null || $value === '') {
                continue;
            }

            // Check if this query key is explicitly defined for filtering in the model
            if (!isset(static::$filterable[$key])) {
                continue;
            }

            $rule = static::$filterable[$key];

            // Determine target column and comparator operator
            if (is_array($rule)) {
                // Custom mapping (e.g., ['reward', '>='])
                $targetColumn = $rule[0];
                $operator = strtoupper($rule[1]);
            } else {
                // Direct key mapping (e.g., 'status' => '=')
                $targetColumn = $key;
                $operator = strtoupper((string)$rule);
            }

            // Security context: ensure values are clean. Standard casting by DB driver.
            $this->applyFilterRule($query, $targetColumn, $operator, $value);
        }

        return $query;
    }

    /**
     * Applies the exact WHERE clause based on operator type.
     */
    private function applyFilterRule(QueryBuilder $query, string $column, string $operator, mixed $value): void
    {
        switch ($operator) {
            case '=':
            case '!=':
            case '>':
            case '<':
            case '>=':
            case '<=':
                $query->where($column, $operator, $value);
                break;

            case 'LIKE':
                // Optional explicit prefixing helper could go here
                // FIX-S5-2: backslash in escape set (S5-1 family) — "\%"/"\_" input
                // must not re-arm a live LIKE wildcard after escaping.
                // FIX-M1M28 (گزارش ماژول ۱، M28): ورودی LIKE باید scalar معتبر و
                // غیرخالی باشد — array/object (که قبلاً به '' cast و LIKE '%%'
                // match-all می‌شد) این شرط را پشت سر می‌گذارد (بدون فیلتر LIKE
                // اعمال می‌شود؛ اعتبارسنجی سخت‌گیرانه‌تر باید در لایه Validator باشد)
                if (!is_scalar($value) || trim(str_value($value)) === '') {
                    break;
                }
                $escaped = addcslashes(str_value($value), '%_\\');
                $query->where($column, 'LIKE', "%{$escaped}%");
                break;

            case 'IN':
                // Ensure array format
                $vals = is_array($value) ? $value : array_map('trim', explode(',', str_value($value)));
                $query->whereIn($column, $vals);
                break;

            case 'BETWEEN':
                // Only apply if exactly 2 items exist
                if (is_array($value) && count($value) === 2) {
                    $query->where($column, '>=', $value[0])
                          ->where($column, '<=', $value[1]);
                }
                break;
        }
    }
}
