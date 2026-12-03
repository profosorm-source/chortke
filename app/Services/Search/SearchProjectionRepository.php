<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\LoggerInterface;
use Core\Database;

/**
 * SearchProjectionRepository — مسیر خواندن Read-Model جستجو (CQRS Read Side).
 *
 * همه‌ی جستجوها از این repository روی جدول واحد `search_projections` با
 * MATCH(title, content, ref) AGAINST(... IN BOOLEAN MODE) اجرا می‌شوند
 * (ستون‌ها باید دقیقاً با ایندکس FULLTEXT `projection_fulltext` یکی باشند):
 *   - بدون LIKE '%...%' و بدون Full Table Scan
 *   - بدون JOIN به ۱۷ جدول live (دانش schema دامنه‌ها از Search خارج شد)
 *   - ownership کاربر مستقیماً با ستون owner_id اعمال می‌شود
 *   - pagination یکپارچه (همان COUNT با SQL_CALC سبک‌تر روی یک جدول ایندکس‌دار)
 *
 * اگر projection هنوز برای یک scope/module آماده نباشد، متد isReady() به
 * Gatewayها اجازه می‌دهد تصمیم dual-read بگیرند (fallback به جدول live).
 */
class SearchProjectionRepository
{
    private const TABLE = 'search_projections';

    /**
     * FIX (Task 4-a-1 / F-5): سقف پیش‌فرضِ عمق صفحه‌بندی جستجو — ثابت مشترک بین
     * مسیر projection (search) و مسیر live (UserSearchGateway::searchLive) تا گارد
     * Deep Offset Pagination با fallback به live قابل بایپس نباشد.
     * مقدار مؤثر از config('search.max_offset') (پیش‌فرض همین ثابت) می‌آید.
     */
    public const DEFAULT_MAX_OFFSET = 10000;

    /** 🛡️ H-01: حداقل طول توکن برای ایندکس شدن در InnoDB FULLTEXT (پیش‌فرض سرور: ۳). */
    private const FT_MIN_TOKEN_SIZE = 3;

    /**
     * 🛡️ H-01: فهرست stopword پیش‌فرض InnoDB (INNODB_FT_DEFAULT_STOPWORD — ۳۶ واژه).
     * این واژه‌ها هرگز در ایندکس FULLTEXT ذخیره نمی‌شوند؛ به‌عنوان واژهٔ الزامی
     * (+) نتیجه را خالی می‌کنند. سرور این پروژه جدول stopword سفارشی ندارد
     * (innodb_ft_server_stopword_table = NULL) پس همین فهرست مرجع است.
     *
     * @var list<string>
     */
    private const INNODB_DEFAULT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en',
        'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
        'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when', 'where',
        'who', 'will', 'with', 'www',
    ];

    private Database $db;
    private LoggerInterface $logger;
    private SchemaInspector $schema;
    /** FIX (Round-18 P1): guards duplicate reset registration per instance. */
    private bool $gracefulTimeoutResetScheduled = false;
    public function __construct(
        Database $db,
        LoggerInterface $logger,
        SchemaInspector $schema
    ) {        $this->db = $db;
        $this->logger = $logger;
        $this->schema = $schema;

    }

    /**
     * آیا جدول projection وجود دارد و حداقل یک رکورد فعال در این scope دارد؟
     * (مبنای تصمیم dual-read؛ از فعال‌شدن جستجوی خالی جلوگیری می‌کند)
     */
    public function isReady(string $scope, ?string $module = null): bool
    {
        if (!$this->schema->tableExists(self::TABLE)) {
            $this->applyGracefulTimeout();
            return false;
        }

        try {
            $sql = "SELECT 1 FROM " . self::TABLE . " WHERE scope = ? AND is_active = 1";
            $params = [$scope];
            if ($module !== null) {
                $sql .= " AND module = ?";
                $params[] = $module;
            }
            $sql .= " LIMIT 1";
            $isReady = (bool)$this->db->fetchColumn($sql, $params);
            if (!$isReady) {
                $this->applyGracefulTimeout();
            }
            return $isReady;
        } catch (\Throwable $e) {
            $this->logger->warning('search.projection.ready_check_failed', ['error' => $e->getMessage()]);
            $this->applyGracefulTimeout();
            return false;
        }
    }

    /**
     * FIX-R36-W2-F (F-A14-01): تعداد رکوردهای فعالِ projection برای یک (scope, module,
     * owner). مبنای «گیت پوشش» در UserSearchGateway — گیت قبلیِ isReady() با «یک ردیف»
     * کل ماژول را projection-only می‌کرد و بقیهٔ دادهٔ زندهٔ کاربر پنهان می‌شد.
     *
     * @return int تعداد رکوردهای فعال؛ ‎-1‎ یعنی جدول projection غایب است یا شمارش
     *             با خطا مواجه شد (پوشش قابل‌ارزیابی نیست → caller باید به live برود).
     *             ایندکس owner_scope_module_idx (owner_id, scope, module) این شمارش را ارزان می‌کند.
     */
    public function countActive(string $scope, ?string $module = null, ?int $ownerId = null): int
    {
        if (!$this->schema->tableExists(self::TABLE)) {
            return -1;
        }

        try {
            $sql = "SELECT COUNT(*) FROM " . self::TABLE . " WHERE scope = ? AND is_active = 1";
            $params = [$scope];
            if ($module !== null) {
                $sql .= " AND module = ?";
                $params[] = $module;
            }
            if ($ownerId !== null) {
                $sql .= " AND owner_id = ?";
                $params[] = $ownerId;
            }
            $count = $this->db->fetchColumn($sql, $params);
            return is_numeric($count) ? (int)$count : -1;
        } catch (\Throwable $e) {
            $this->logger->warning('search.projection.count_failed', ['error' => $e->getMessage()]);
            return -1;
        }
    }

    /**
     * Calculates Eventual Consistency Lag in seconds.
     * Compares projection freshness and emits alerts if lag > 300s.
     */
    public function getReplicationLag(): int
    {
        try {
            $rawLastUpdate = $this->db->fetchColumn("SELECT MAX(updated_at) FROM " . self::TABLE);
        } catch (\Throwable) {
            return -1;
        }

        if ($rawLastUpdate === null || $rawLastUpdate === false) {
            return 0;
        }

        if (is_int($rawLastUpdate)) {
            $timestamp = $rawLastUpdate;
        } elseif (is_string($rawLastUpdate) && $rawLastUpdate !== '') {
            $timestamp = strtotime($rawLastUpdate);
            if ($timestamp === false) {
                // FIX-R36-W3 (F-A14-15): throw بیرون از try، قرارداد «-1 در خطا»ی
                // همین تابع را نقض می‌کرد (UnexpectedValueException به caller/پنل
                // maintenance می‌رسید). اکنون قرارداد رعایت می‌شود.
                $this->logger->warning('search.projection.replication_timestamp_invalid', [
                    'raw' => mb_substr((string)$rawLastUpdate, 0, 50),
                ]);
                return -1;
            }
        } else {
            $this->logger->warning('search.projection.replication_timestamp_invalid_type', [
                'type' => get_debug_type($rawLastUpdate),
            ]);
            return -1;
        }

        $lag = time() - $timestamp;
        if ($lag > 300) {
            $this->logger->warning('search.projection.high_lag_detected', ['lag_seconds' => $lag]);
        }
        return max(0, $lag);
    }

    /**
     * Circuit Breaker & Timeout for Live Database Fallback
     * Prevents Live Search Queries from crushing the DB when CQRS projection is not ready.
     *
     * FIX (Round-18 P1): `SET SESSION max_execution_time` is a SESSION-scoped,
     * MySQL-only variable and used to leak onto pooled connections — after one
     * projection-miss fallback, EVERY later query on that connection stayed
     * capped at 2s (wallet ops, exports). The cap is now always paired with a
     * guaranteed reset: the live-table fallback itself runs in the gateways
     * right after isReady() returns false (outside this file), so the reset is
     * scheduled for request shutdown (persistent connections survive it) and is
     * guarded on both sides — on MariaDB the SET fails silently and nothing is
     * registered, and a failed reset can never mask the original result.
     */
    /**
     * 🧹 Task 4-a-2 (dead-code): resetGracefulTimeout() حذف شد — صفر فراخوان
     * در app/ و tests/ راستی‌آزمایی شد (گیت‌ها هرگز در finally صدایش نکردند؛
     * تنها تور نجاتِ shutdown function داخل applyGracefulTimeout زنده است).
     */
    private function applyGracefulTimeout(int $milliseconds = 2000): void
    {
        try {
            $milliseconds = max(100, min(30000, $milliseconds));
            $this->db->query("SET SESSION max_execution_time = ?", [$milliseconds]);
        } catch (\Throwable $e) {
            // Ignored if unsupported by DB driver (e.g. MariaDB) — nothing was
            // set, so there is nothing to reset.
            return;
        }

        if ($this->gracefulTimeoutResetScheduled) {
            return;
        }
        $this->gracefulTimeoutResetScheduled = true;

        // FIX-M1M11: تور نجات — این shutdown function تنها مسیر reset است
        // (resetGracefulTimeout حذف شد — Task 4-a-2، صفر فراخوان).
        register_shutdown_function(function (): void {
            try {
                if (!$this->gracefulTimeoutResetScheduled) {
                    return;
                }
                $this->gracefulTimeoutResetScheduled = false;
                $this->db->query("SET SESSION max_execution_time = ?", [0]);
            } catch (\Throwable $e) {
                // Connection may already be gone at shutdown — nothing to reset.
            }
        });
    }

    /**
     * جستجوی واحد روی projection.
     *
     * @param array<string, mixed> $filters
     */
    public function search(string $term, array $filters, int $limit, int $offset): SearchResult
    {
        if (!$this->schema->tableExists(self::TABLE)) {
            return new SearchResult([], 0, ['error' => 'projection_unavailable']);
        }

        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        // سقف سخت‌گیرانه: حداکثر 10,000 رکورد قابل دسترسی (صفحه ~50 با limit=200)
        // جلوگیری از Deep Offset Pagination که CPU سرور رو فلج میکنه
        $maxOffset = int_value(config('search.max_offset', self::DEFAULT_MAX_OFFSET));
        if ($offset > $maxOffset) {
            $this->logger->warning('search.projection.deep_offset_blocked', [
                'requested_offset' => $offset,
                'max_offset' => $maxOffset,
            ]);
            return new SearchResult([], 0, ['error' => 'offset_too_deep', 'max_offset' => $maxOffset]);
        }

        $where = ['is_active = 1'];
        $params = [];

        if (array_key_exists('scope', $filters)) {
            $scope = $filters['scope'];
            if (!is_string($scope) || $scope === '') {
                throw new \InvalidArgumentException('Projection scope must be a non-empty string.');
            }
            $where[] = 'scope = ?';
            $params[] = $scope;
        }

        // فیلتر ماژول (تک یا چندتایی)
        $modules = [];
        if (array_key_exists('modules', $filters) && array_key_exists('module', $filters)) {
            throw new \InvalidArgumentException('Projection filters may contain module or modules, not both.');
        }
        if (array_key_exists('modules', $filters)) {
            $rawModules = $filters['modules'];
            if (!is_array($rawModules) || !array_is_list($rawModules)) {
                throw new \InvalidArgumentException('Projection modules must be a list of strings.');
            }
            foreach ($rawModules as $module) {
                if (!is_string($module) || $module === '') {
                    throw new \InvalidArgumentException('Projection modules must be a list of strings.');
                }
                $modules[] = $module;
            }
        } elseif (array_key_exists('module', $filters)) {
            $module = $filters['module'];
            if (!is_string($module) || $module === '') {
                throw new \InvalidArgumentException('Projection module must be a non-empty string.');
            }
            $modules[] = $module;
        }
        if ($modules !== []) {
            $where[] = 'module IN (' . implode(', ', array_fill(0, count($modules), '?')) . ')';
            foreach ($modules as $module) {
                $params[] = $module;
            }
        }

        if (array_key_exists('entity_type', $filters)) {
            $entityType = $filters['entity_type'];
            if (!is_string($entityType) || $entityType === '') {
                throw new \InvalidArgumentException('Projection entity_type must be a non-empty string.');
            }
            $where[] = 'entity_type = ?';
            $params[] = $entityType;
        }

        // Ownership کاربر — حیاتی برای امنیت User Search
        if (array_key_exists('owner_id', $filters)) {
            $ownerId = $filters['owner_id'];
            if (!is_int($ownerId) || $ownerId <= 0) {
                throw new \InvalidArgumentException('Projection owner_id must be a positive integer.');
            }
            $where[] = 'owner_id = ?';
            $params[] = $ownerId;
        }

        // عبارت جستجو: FULLTEXT BOOLEAN MODE با fallback به ref برای تطبیق دقیق
        // 🛡️ H-01 (بخش ۳۲): ستون‌های MATCH باید دقیقاً با ایندکس projection_fulltext
        // (title, content, ref) یکی باشند — لیست قبلی (title, content) روی MariaDB
        // ERROR 1191 می‌داد و کل مسیر projection به fallback زنده بی‌صدا می‌افتاد.
        $relevanceSelect = '0 AS relevance';
        $term = trim($term);
        if ($term !== '') {
            $boolean = $this->toBooleanQuery($term);
            $exactRef = mb_substr($term, 0, 190);
            if ($boolean !== '') {
                // ترکیب FULLTEXT روی متن + تطبیق دقیق روی ref (کدهای پیگیری/تراکنش)
                $where[] = "(MATCH(title, content, ref) AGAINST(? IN BOOLEAN MODE) OR ref = ?)";
                $params[] = $boolean;
                $params[] = $exactRef;

                $relevanceSelect = 'MATCH(title, content, ref) AGAINST(? IN BOOLEAN MODE) AS relevance';
                // پارامتر relevance باید قبل از WHERE قرار گیرد؛ پایین‌تر مدیریت می‌شود.
            } else {
                // H-01: عبارت فقط از واژه‌های کوتاه/stopword ساخته شده که هیچ‌وقت
                // ایندکس نمی‌شوند (+واژه الزامی = نتیجهٔ همیشه خالی). FULLTEXT را
                // رها می‌کنیم و فقط تطبیق دقیق ref می‌ماند — نه «بدون هیچ فیلتری».
                $where[] = 'ref = ?';
                $params[] = $exactRef;
            }
        }

        $whereSql = implode(' AND ', $where);

        try {
            $total = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM " . self::TABLE . " WHERE {$whereSql}",
                $params
            );

            // مرتب‌سازی: ابتدا relevance (در صورت وجود term)، سپس جدیدترین
            if (str_contains($relevanceSelect, 'MATCH')) {
                // پارامتر اضافه‌ی relevance در ابتدای لیست
                $selectParams = array_merge([$this->toBooleanQuery($term)], $params);
                $rawItems = $this->db->fetchAll(
                    "SELECT id, entity_type, entity_id, owner_id, scope, module, ref, title, content, metadata, updated_at, {$relevanceSelect}
                     FROM " . self::TABLE . "
                     WHERE {$whereSql}
                     ORDER BY relevance DESC, updated_at DESC
                     LIMIT " . $limit . " OFFSET " . $offset,
                    $selectParams
                );
            } else {
                $rawItems = $this->db->fetchAll(
                    "SELECT id, entity_type, entity_id, owner_id, scope, module, ref, title, content, metadata, updated_at
                     FROM " . self::TABLE . "
                     WHERE {$whereSql}
                     ORDER BY updated_at DESC
                     LIMIT " . $limit . " OFFSET " . $offset,
                    $params
                );
            }
        } catch (\Throwable $e) {
            $this->logger->warning('search.projection.query_failed', [
                'error' => $e->getMessage(),
                'scope' => $filters['scope'] ?? null,
            ]);
            // L-11 FIX: the raw driver message (table/column names, SQL fragments) used to be
            // returned to the caller and rendered in the UI. The detail stays in the log; the
            // response now carries only a stable, non-revealing error code.
            return new SearchResult([], 0, ['error' => 'search_unavailable']);
        }

        // A malformed driver result is an internal contract violation, not a
        // query outage. Validate it outside the database-error handler.
        $items = $this->toObjectArray($rawItems);
        return new SearchResult($this->hydrate($items), $total, ['source' => 'projection']);
    }

    /** @return list<\stdClass> */
    private function toObjectArray(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Projection database result must be a list of rows.');
        }

        /** @var list<\stdClass> $result */
        $result = [];
        foreach ($rows as $row) {
            if (!$row instanceof \stdClass) {
                throw new \UnexpectedValueException('Projection database rows must be stdClass values.');
            }
            $result[] = $row;
        }
        return $result;
    }

    /**
     * تبدیل metadata (JSON) به فیلدهای قابل‌نمایش روی هر آیتم.
     *
     * @param list<\stdClass> $rows
     * @return list<\stdClass>
     */
    private function hydrate(array $rows): array
    {
        /** @var list<\stdClass> $out */
        $out = [];
        foreach ($rows as $row) {
            $entityId = $row->entity_id ?? null;
            if ((!is_int($entityId) && !is_string($entityId)) || (is_string($entityId) && !is_numeric($entityId))) {
                throw new \UnexpectedValueException('Projection row entity_id is invalid.');
            }

            $entityType = $row->entity_type ?? null;
            if (!is_string($entityType) || $entityType === '') {
                throw new \UnexpectedValueException('Projection row entity_type is invalid.');
            }

            $module = $row->module ?? null;
            if ($module !== null && !is_string($module)) {
                throw new \UnexpectedValueException('Projection row module is invalid.');
            }
            $ref = $row->ref ?? null;
            if ($ref !== null && !is_string($ref)) {
                throw new \UnexpectedValueException('Projection row ref is invalid.');
            }
            $title = $row->title ?? null;
            if ($title !== null && !is_string($title)) {
                throw new \UnexpectedValueException('Projection row title is invalid.');
            }
            $updatedAt = $row->updated_at ?? null;
            if ($updatedAt !== null && !is_string($updatedAt)) {
                throw new \UnexpectedValueException('Projection row updated_at is invalid.');
            }

            $meta = [];
            $rawMetadata = $row->metadata ?? null;
            if ($rawMetadata !== null && $rawMetadata !== '') {
                if (!is_string($rawMetadata)) {
                    throw new \UnexpectedValueException('Projection row metadata is invalid.');
                }
                $decoded = json_decode($rawMetadata, true);
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                    throw new \UnexpectedValueException('Projection row metadata JSON is invalid.');
                }
                $meta = $decoded;
            }

            // Preserve all metadata under its own key to avoid collisions.
            // FIX-R36-W3 (F-A14-07): برای direct_message، entity_idِ ذخیره‌شده مصنوعی
            // است (message_id*10+1|2 برای UNIQUE per-owner) — مصرف‌کنندهٔ item->id
            // باید شناسهٔ واقعی پیام را بگیرد (metadata.message_id)، نه شناسهٔ ناموجود.
            $outId = (int)$entityId;
            if ($entityType === 'direct_message') {
                $realMessageId = int_value($meta['message_id'] ?? 0);
                if ($realMessageId > 0) {
                    $outId = $realMessageId;
                }
            }
            $out[] = (object)[
                'id'          => $outId,
                'entity_type' => $entityType,
                'module'      => $module,
                'ref'         => $ref,
                'title'       => $title,
                'updated_at'  => $updatedAt,
                'metadata'    => $meta,
            ];
        }
        return $out;
    }

    /**
     * تبدیل عبارت کاربر به کوئری امنِ BOOLEAN MODE (هر واژه با + و * برای prefix match).
     *
     * 🛡️ H-01 (بخش ۳۲) — رفع «بایگ دوم»: هر واژه‌ای که ایندکس نمی‌شود (کوتاه‌تر از
     * innodb_ft_min_token_size = ۳ کاراکتر، یا stopword پیش‌فرض InnoDB) به‌عنوان
     * واژهٔ الزامی (+) نتیجهٔ همیشه-خالی می‌سازد؛ چنین واژه‌هایی حذف می‌شوند.
     * توکن‌های شبیه ایمیل به‌صورت عبارت نقل‌قولی نگه داشته می‌شوند (L-01) تا
     * نقطه/@ حفظ شود و جستجوی ایمیل/نام‌کاربری ممکن بماند.
     */
    private function toBooleanQuery(string $term): string
    {
        $term = mb_substr($term, 0, 100);
        // L-01: اول تفکیک واژه‌ها — پاک‌سازیِ قبلیِ کلِ عبارت، @ ایمیل را قبل از
        // تشخیص توکن حذف می‌کرد و ایمیل به دو واژهٔ شکسته تبدیل می‌شد.
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return '';
        }

        $parts = [];
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            // حذف کاراکترهای کنترلی BOOLEAN MODE برای جلوگیری از خطای syntax/سوءاستفاده
            // (@ حفظ می‌شود تا توکن ایمیل قابل تشخیص بماند)
            $clean = preg_replace('/[+\-><\(\)~*]+/u', '', $word);
            if (!is_string($clean) || $clean === '') {
                continue;
            }
            // L-01: توکن شبیه ایمیل → عبارت نقل‌قولی؛ @ و نقطه حفظ می‌شوند
            if (preg_match('/^[^\s@"]+@[^\s@"]+\.[^\s@"]+$/u', $clean) === 1) {
                $parts[] = '+"' . $clean . '"';
                continue;
            }
            // غیر-ایمیل: @ هم مثل قبل حذف می‌شود (کاراکتر عملگری BOOLEAN MODE)
            $clean = str_replace('@', '', $clean);
            if ($clean === '') {
                continue;
            }
            // H-01: واژه‌های کوتاه‌تر از innodb_ft_min_token_size (پیش‌فرض ۳) هرگز
            // ایندکس نمی‌شوند — با + الزامی‌شان نتیجه همیشه خالی است؛ حذف.
            if (mb_strlen($clean) < self::FT_MIN_TOKEN_SIZE) {
                continue;
            }
            // H-01: stopwordهای فهرست پیش‌فرض InnoDB (36 واژه) هم ایندکس نمی‌شوند.
            if (in_array(mb_strtolower($clean, 'UTF-8'), self::INNODB_DEFAULT_STOPWORDS, true)) {
                continue;
            }
            // هر واژه الزامی (+) و با امکان prefix-match (*)
            $parts[] = '+' . $clean . '*';
        }

        return implode(' ', $parts);
    }
}