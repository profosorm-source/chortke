<?php

declare(strict_types=1);

namespace App\Services\Search;

use Core\Cache;
use Core\Database;

/**
 * SchemaInspector — متمرکزسازی introspection اسکیمای دیتابیس برای لایه‌ی Search.
 *
 * استفاده از Cache مرکزی (Redis) و کوئری‌های بهینه INFORMATION_SCHEMA به جای
 * کش استاتیک و SHOW TABLES. نتیجه‌های این کلاس در مرز cache به‌صورت صریح
 * اعتبارسنجی می‌شوند؛ مقدار scalar هرگز به row/object تبدیل نمی‌شود.
 */
class SchemaInspector
{
    private const TTL = 3600 * 24;
    private const TAG = 'schema:introspection';

    /**
     * FIX-R36-W2-F (F-A14-03): نتیجه‌های «قطعی» (پاسخ موفق INFORMATION_SCHEMA — حتی
     * خالی، یعنی ستون/جدول واقعاً موجود نیست) با TTL کامل کش می‌شوند، اما «خطاهای
     * گذرا» (اتصال/تایم‌اوت/اوتاژ INFORMATION_SCHEMA) هرگز کش نمی‌شوند — قبلاً
     * catchِ داخل callback، یک شکست گذرا را ۲۴ ساعت به‌صورت نتیجهٔ خالی منجمد
     * می‌کرد و عبارت جستجو یک روز کامل بی‌صدا نادیده گرفته می‌شد. الان شکست گذرا
     * فقط برای «همین فراخوانی» به حالت degraded می‌رود و فراخوانی بعدی retry می‌کند.
     */

    /**
     * FIX-R15C: این map فقط fallback offline است (وقتی INFORMATION_SCHEMA در
     * دسترس نیست). قبلاً ۲۳ جدول در آن بود که با اسکیمای واقعی (MariaDB live)
     * verify نشده بود — تأیید زنده فقط ۲ ایندکس FULLTEXT واقعی دارد:
     *   audit_trail(event) ، search_projections(title,content,ref)
     * ورودی‌های جعلی اگر روزی fallback فعال می‌شد MATCH() AGAINST() روی جدولِ
     * بدون ایندکس می‌ساخت → SQL error. فقط ایندکس‌های واقعی نگه داشته شدند.
     *
     * @var array<string, list<string>>
     */
    private const STATIC_FULLTEXT_INDEXES = [
        'audit_trail' => ['event'],
        'search_projections' => ['title', 'content', 'ref'],
    ];

    private Database $db;
    private Cache $cache;

    public function __construct(Database $db, Cache $cache)
    {
        $this->db = $db;
        $this->cache = $cache;
    }

    public function tableExists(string $table): bool
    {
        $table = $this->normalizeIdentifier($table);
        $cacheKey = "schema:table_exists:{$table}";

        try {
            $cached = $this->cache->tags([self::TAG])->rememberSeconds(
                $cacheKey,
                self::TTL,
                function () use ($table): bool {
                    // شکست DB از داخل callback پرتاب می‌شود → rememberSeconds چیزی کش نمی‌کند
                    return (bool) $this->db->fetchColumn(
                        'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                        [$table]
                    );
                }
            );
        } catch (\UnexpectedValueException $e) {
            throw $e;
        } catch (\Throwable) {
            // F-A14-03: خطای گذرا — برای همین فراخوانی false (مرز fallback خواندن)،
            // اما منجمد در کش نمی‌شود؛ فراخوانی بعدی دوباره INFORMATION_SCHEMA را می‌پرسد.
            return false;
        }

        if (!is_bool($cached)) {
            throw new \UnexpectedValueException('Schema table-exists cache must contain a boolean.');
        }

        return $cached;
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        $table = $this->normalizeIdentifier($table);
        $cacheKey = "schema:columns:{$table}";

        try {
            $cached = $this->cache->tags([self::TAG])->rememberSeconds(
                $cacheKey,
                self::TTL,
                function () use ($table): array {
                    // F-A14-03: شکست گذرا از callback خارج می‌شود (چیزی کش نمی‌شود)؛
                    // پاسخ موفقِ خالی (جدول بدون ستون/غایب) = نتیجهٔ قطعی و قابل کش.
                    $rows = $this->db->fetchAll(
                        'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                        [$table]
                    );

                    return $this->columnNamesFromRows($rows);
                }
            );
        } catch (\UnexpectedValueException $e) {
            // تخطی قرارداد داده (ردیف بد/شکل کش بد) باید بلند بماند — نه کش، نه بلع.
            throw $e;
        } catch (\Throwable) {
            // F-A14-03: خطای گذرا — فقط برای همین فراخوانی degraded (فیلتر خالی →
            // عبارت جستجو این یک درخواست نادیده گرفته می‌شود) و صفر کش.
            return [];
        }

        return $this->requireStringList(
            $cached,
            'Schema columns cache must contain a list of strings.'
        );
    }

    /**
     * فقط ستون‌هایی از $wanted را برمی‌گرداند که واقعاً در جدول موجودند.
     *
     * @param list<string> $wanted
     * @return list<string>
     */
    public function filterExistingColumns(string $table, array $wanted): array
    {
        $existing = $this->getColumns($table);
        $filtered = array_filter(
            $wanted,
            static fn(string $column): bool => in_array($column, $existing, true)
        );
        return array_values($filtered);
    }

    /**
     * بررسی اینکه آیا «یک» ایندکس FULLTEXT دقیقاً همین مجموعه ستون‌ها را پوشش می‌دهد.
     *
     * 🛡️ L-01 (بخش ۳۲): پیاده‌سازی قبلی عضویت هر ستون در «هر» ایندکس FULLTEXT را
     * می‌سنجید (اتحاد). MariaDB برای MATCH() نیازمند تطبیق با یک ایندکس واحد است —
     * ستون‌هایی که در دو ایندکس متفاوت پخش شده‌اند با ERROR 1191 رد می‌شوند.
     * (راستی‌آزمایی روی MariaDB 10.11: FULLTEXT ft_ab(a,b) + ft_bc(b,c) ⇒
     * MATCH(a,c) = ERROR 1191، MATCH(a,b) درست.)
     *
     * @param list<string> $columns
     */
    public function hasFullTextIndex(string $table, array $columns): bool
    {
        $table = $this->normalizeIdentifier($table);
        $wanted = [];
        foreach ($columns as $column) {
            $column = strtolower($this->normalizeIdentifier($column));
            if ($column !== '' && !in_array($column, $wanted, true)) {
                $wanted[] = $column;
            }
        }

        if ($wanted === []) {
            return false;
        }

        foreach ($this->getFullTextIndexes($table) as $indexedColumns) {
            if (count($indexedColumns) === count($wanted) && array_diff($wanted, $indexedColumns) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * همه‌ی ایندکس‌های FULLTEXT جدول — هر عنصر = ستون‌های یک ایندکس (lowercase).
     *
     * @return list<list<string>>
     */
    private function getFullTextIndexes(string $table): array
    {
        $cacheKey = "schema:fulltext_indexes:{$table}";
        try {
            $cached = $this->cache->tags([self::TAG])->rememberSeconds(
                $cacheKey,
                self::TTL,
                function () use ($table): array {
                    $rows = $this->db->fetchAll(
                        "SELECT INDEX_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_TYPE = 'FULLTEXT'
                         ORDER BY INDEX_NAME, SEQ_IN_INDEX",
                        [$table]
                    );

                    // پاسخ موفق = نتیجهٔ قطعی؛ نرمال‌سازی داخل callback (کش‌پذیر).
                    return $this->groupFulltextIndexes($rows);
                }
            );
        } catch (\UnexpectedValueException $e) {
            throw $e;
        } catch (\Throwable) {
            // F-A14-03: INFORMATION_SCHEMA در دسترس نیست — fallback استاتیک فقط برای
            // همین فراخوانی (هرگز به‌عنوان نتیجهٔ FULLTEXT کش نمی‌شود).
            return $this->staticFulltextFallback($table);
        }

        return $this->requireColumnLists(
            $cached,
            'Schema fulltext-index cache must contain a list of column lists.'
        );
    }

    /**
     * گروه‌بندی ردیف‌های STATISTICS به ایندکس‌ها (بر اساس INDEX_NAME).
     *
     * @param list<\stdClass> $rows
     * @return list<list<string>>
     */
    private function groupFulltextIndexes(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Schema database rows must be a list.');
        }

        /** @var array<string, list<string>> $byIndex */
        $byIndex = [];
        foreach ($rows as $row) {
            if (!$row instanceof \stdClass) {
                throw new \UnexpectedValueException('Schema database rows must be stdClass values.');
            }

            $indexName = $row->INDEX_NAME ?? $row->Key_name ?? null;
            $name = $row->COLUMN_NAME ?? $row->Column_name ?? null;
            if (!is_string($indexName) || $indexName === '' || !is_string($name) || $name === '') {
                throw new \UnexpectedValueException('Schema database rows must contain INDEX_NAME and COLUMN_NAME.');
            }
            $byIndex[$indexName][] = strtolower($name);
        }

        /** @var list<list<string>> $indexes */
        $indexes = [];
        foreach ($byIndex as $columns) {
            $indexes[] = array_values(array_unique($columns));
        }
        return $indexes;
    }

    /** @return list<list<string>> */
    private function staticFulltextFallback(string $table): array
    {
        // INFORMATION_SCHEMA is unavailable. The static map is
        // only an offline fallback, never a coercion of bad data.
        // هر جدول حداکثر یک ایندکس شناخته‌شده دارد → تک‌عنصری.
        $columns = self::STATIC_FULLTEXT_INDEXES[$table] ?? [];
        return $columns === [] ? [] : [$this->normalizeFulltextColumns($columns)];
    }

    /**
     * @return list<string>
     */
    private function columnNamesFromRows(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Schema database rows must be a list.');
        }

        /** @var list<string> $columns */
        $columns = [];
        foreach ($rows as $row) {
            if (!$row instanceof \stdClass) {
                throw new \UnexpectedValueException('Schema database rows must be stdClass values.');
            }

            $name = $row->COLUMN_NAME ?? $row->Column_name ?? null;
            if (!is_string($name) || $name === '') {
                throw new \UnexpectedValueException('Schema database rows must contain COLUMN_NAME.');
            }
            $columns[] = $name;
        }

        return $columns;
    }

    /** @return list<string> */
    private function requireStringList(mixed $value, string $message): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException($message);
        }

        /** @var list<string> $result */
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_int($key) || !is_string($item) || $item === '') {
                throw new \UnexpectedValueException($message);
            }
            $result[] = $item;
        }

        return $result;
    }

    /**
     * اعتبارسنجی کشِ «لیستی از لیست‌های ستون» (یکی به‌ازای هر ایندکس FULLTEXT).
     *
     * @return list<list<string>>
     */
    private function requireColumnLists(mixed $value, string $message): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \UnexpectedValueException($message);
        }

        /** @var list<list<string>> $result */
        $result = [];
        foreach ($value as $index => $columns) {
            if (!is_int($index) || !is_array($columns) || !array_is_list($columns)) {
                throw new \UnexpectedValueException($message);
            }
            $result[] = $this->requireStringList($columns, $message);
        }

        return $result;
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function normalizeFulltextColumns(array $columns): array
    {
        $normalized = [];
        foreach ($columns as $column) {
            $normalized[] = strtolower($column);
        }
        return array_values(array_unique($normalized));
    }

    private function normalizeIdentifier(string $identifier): string
    {
        $normalized = trim(str_replace('`', '', $identifier));
        if ($normalized === '' || preg_match('/\A[a-zA-Z0-9_]+\z/D', $normalized) !== 1) {
            throw new \InvalidArgumentException('Schema identifiers must contain only letters, numbers, and underscores.');
        }
        return $normalized;
    }

    public function flush(): void
    {
        $this->cache->tags([self::TAG])->flush();
    }

    /** @param list<string> $tables */
    public function warm(array $tables): void
    {
        foreach ($tables as $table) {
            $this->tableExists($table);
            $this->getColumns($table);
        }
    }
}