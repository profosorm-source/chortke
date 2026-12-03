<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\LoggerInterface;
use Core\Database;

/**
 * UserSearchGateway — جستجوی scope=user (رکوردهای متعلق به یک کاربر).
 *
 * معماری dual-read (CQRS با مهاجرت امن):
 *   1) اگر projection برای scope=user/module آماده باشد → خواندن از
 *      SearchProjectionRepository با MATCH AGAINST و ownership روی owner_id.
 *   2) در غیر این صورت → fallback به جدول live از طریق AbstractSearchGateway
 *      که اکنون نیز از FULLTEXT (و نه LIKE خام) استفاده می‌کند.
 *
 * این رفع، Full Table Scanِ LIKE '%...%' را در مسیر کاربر حذف می‌کند و
 * دانش schema تمام دامنه‌ها را از Search خارج می‌نماید (وقتی projection فعال است).
 */
class UserSearchGateway extends AbstractSearchGateway
{


    /** @var array<string, array{table:string, alias:string, columns:list<string>, select:string, module:string, order?:string}> */
    private array $registry = [
        'transactions' => ['table' => 'transactions', 'alias' => 't', 'columns' => ['transaction_id', 'description', 'ref_id'], 'select' => 't.id, t.transaction_id, t.amount, t.status, t.type, t.currency, t.created_at, t.description', 'module' => 'transactions'],
        'tickets' => ['table' => 'tickets', 'alias' => 't', 'columns' => ['subject', 'ticket_id'], 'select' => 't.id, t.ticket_id, t.subject, t.status, t.priority, t.created_at', 'module' => 'tickets'],
        'ads' => ['table' => 'ads', 'alias' => 'a', 'columns' => ['title', 'description', 'keyword'], 'select' => 'a.id, a.title, a.type, a.status, a.created_at', 'module' => 'ads'],
        // 🛡️ M-05 (بخش ۳۲): دامنهٔ tasks قبلاً روی همان جدول ads با select یکسان
        // می‌زد (نتایج دوبار شمرده/نمایش داده می‌شد). منبع واقعی، VIEW «tasks» است
        // (اجتماع social_tasks/custom_tasks/seo_tasks با creator_id — مایگریشن
        // 2026_06_18_0001). VIEW ایندکس/created_at ندارد → مرتب‌سازی روی
        // completed_at و جستجو با LIKE از طریق پایه؛ module با listener ('social_tasks')
        // هم‌نام است تا مسیر projection در آینده پوشش قابل‌ارزیابی داشته باشد.
        'tasks' => ['table' => 'tasks', 'alias' => 'ts', 'columns' => ['title', 'description'], 'select' => 'ts.id, ts.title, ts.type, ts.status, ts.platform, ts.completed_at AS created_at', 'module' => 'social_tasks', 'order' => 'ts.completed_at DESC'],
        'vitrines' => ['table' => 'vitrine_listings', 'alias' => 'v', 'columns' => ['title', 'description', 'username'], 'select' => 'v.id, v.title, v.price_usdt, v.status, v.created_at', 'module' => 'vitrines'],
        'withdrawals' => ['table' => 'withdrawals', 'alias' => 'w', 'columns' => ['tracking_code', 'transaction_id'], 'select' => 'w.id, w.tracking_code, w.amount, w.status, w.created_at', 'module' => 'withdrawals'],
        'manual_deposits' => ['table' => 'manual_deposits', 'alias' => 'md', 'columns' => ['tracking_code', 'transaction_id'], 'select' => 'md.id, md.tracking_code, md.amount, md.status, md.created_at', 'module' => 'manual_deposits'],
        'crypto_deposits' => ['table' => 'crypto_deposits', 'alias' => 'cd', 'columns' => ['tx_hash', 'transaction_id'], 'select' => 'cd.id, cd.tx_hash, cd.amount, cd.status, cd.created_at', 'module' => 'crypto_deposits'],
        'bank_cards' => ['table' => 'bank_cards', 'alias' => 'bc', 'columns' => ['card_number', 'sheba', 'bank_name'], 'select' => 'bc.id, bc.card_number, bc.status, bc.created_at', 'module' => 'bank_cards'],
        'kyc' => ['table' => 'kyc_verifications', 'alias' => 'kyc', 'columns' => ['status'], 'select' => 'kyc.id, kyc.status, kyc.created_at', 'module' => 'kyc'],
        'contents' => ['table' => 'content_submissions', 'alias' => 'cs', 'columns' => ['title', 'description', 'video_url'], 'select' => 'cs.id, cs.title, cs.video_url, cs.status, cs.created_at', 'module' => 'content'],
        'direct_messages' => ['table' => 'direct_messages', 'alias' => 'dm', 'columns' => ['message'], 'select' => 'dm.id, dm.sender_id, dm.recipient_id, dm.created_at, dm.read_at', 'module' => 'direct_messages'],
        'referrals' => ['table' => 'users', 'alias' => 'u', 'columns' => ['username', 'full_name'], 'select' => 'u.id, u.username, u.full_name, u.created_at', 'module' => 'referrals'],
        'user_levels' => ['table' => 'user_level_history', 'alias' => 'ulh', 'columns' => ['from_level', 'to_level', 'change_type', 'reason'], 'select' => 'ulh.id, ulh.from_level, ulh.to_level, ulh.change_type, ulh.created_at', 'module' => 'user_levels'],
        'notifications' => ['table' => 'notifications', 'alias' => 'n', 'columns' => ['title', 'message'], 'select' => 'n.id, n.title, n.created_at, n.is_read', 'module' => 'notifications'],
        'score_history' => ['table' => 'score_events', 'alias' => 'se', 'columns' => ['domain', 'reason'], 'select' => 'se.id, se.domain, se.delta AS score_change, se.reason, se.created_at', 'module' => 'score_history'],
        'audit_trail' => ['table' => 'audit_trail', 'alias' => 'al', 'columns' => ['event'], 'select' => 'al.id, al.event AS action, al.created_at', 'module' => 'audit_trail'],
    ];

    /**
     * FIX (Task 4-a-1 / F-1): قرارداد نمایشیِ ماژول‌های projection.
     *
     * مسیر projection (SearchProjectionRepository::hydrate) رکوردهایی با شکل
     * read-model برمی‌گرداند (id/entity_type/module/ref/title/updated_at/metadata)
     * در حالی که مصرف‌کننده‌ها (views/user/search/results.php و JSON کنترلر)
     * قرارداد ستون‌های live را می‌خوانند (type/amount/currency/status/subject/
     * created_at/…). این نگاشت، فیلدهای نمایشی هر ماژول را از metadata (که
     * BackfillSearchProjectionJob/SearchProjectionListener می‌نویسند) به سطح
     * بالا می‌آورد؛ ماژولی که فیلدی را در metadata ندارد → null (مشابه live).
     * کلید = مقدار module در رجیستری (== ستون module جدول search_projections).
     *
     * @var array<string, list<string>>
     */
    private const PROJECTION_DISPLAY_FIELDS = [
        'transactions'    => ['transaction_id', 'type', 'amount', 'currency', 'status', 'description'],
        'tickets'         => ['ticket_id', 'subject', 'status', 'priority'],
        'ads'             => ['title', 'type', 'status'],
        'social_tasks'    => ['title', 'type', 'status', 'platform'],
        'vitrines'        => ['title', 'price_usdt', 'status', 'username'],
        'withdrawals'     => ['tracking_code', 'amount', 'status'],
        'manual_deposits' => ['tracking_code', 'amount', 'status'],
        'crypto_deposits' => ['tx_hash', 'amount', 'status', 'network'],
        'bank_cards'      => ['card_number', 'sheba', 'bank_name', 'status'],
        'kyc'             => ['status'],
        'content'         => ['title', 'video_url', 'status', 'platform'],
        'direct_messages' => ['sender_id', 'recipient_id', 'read_at'],
        'referrals'       => ['username', 'full_name'],
        'user_levels'     => ['from_level', 'to_level', 'change_type', 'reason'],
        'notifications'   => ['title', 'is_read'],
        'score_history'   => ['domain', 'score_change', 'reason'],
        'audit_trail'     => ['action'],
    ];

    private SearchProjectionRepository $projection;
    private bool $projectionEnabled;
    public function __construct(
        Database $db,
        LoggerInterface $logger,
        SchemaInspector $schema,
        SearchProjectionRepository $projection,
        ?bool $projectionEnabled = null
    ) {        $this->projection = $projection;
        // FIX (Task 4-a-1 / F-3): کلید kill-switch سندشدهٔ config/search.php
        // (use_projection / SEARCH_USE_PROJECTION) قبلاً هرگز خوانده نمی‌شد و
        // پارامتر پیش‌فرض true داشت → خاموش‌کردن projection از config ممکن نبود.
        // null یعنی «از config تعیین کن»؛ مقدار صریح (تست‌ها) همان می‌ماند.
        $this->projectionEnabled = $projectionEnabled ?? (bool) config('search.use_projection', true);

        parent::__construct($db, $logger, $schema);
    }

    public function searchRegistered(string $module, SearchQuery $query): SearchResult
    {
        $module = strtolower(trim($module));
        if (!isset($this->registry[$module])) {
            return new SearchResult([], 0);
        }

        $userId = int_value($query->getFilters()['user_id'] ?? 0);
        if ($userId <= 0) {
            return new SearchResult([], 0);
        }

        $def = $this->registry[$module];

        // ── مسیر اصلی: Read-Model (CQRS) با گیت پوشش ──
        // FIX-R36-W2-F (F-A14-01): گیت قبلی `isReady('user', module)` با «یک ردیفِ فعال»
        // کل ماژول را projection-only می‌کرد → جستجوی کاربر projection-only با دادهٔ کهان
        // (مثلاً یک تیکتِ projectionشده در برابر ۵۰۰ تیکتِ زنده). گیت جدید پوشش را می‌سنجد:
        // تعداد رکوردهای فعالِ projection برای «همین کاربر» باید با تعداد ردیف‌های زندهٔ
        // همان مالکیت برابر باشد؛ در غیر این صورت (پوشش ناقص/فاقد) fallback به live —
        // زنده همیشه منبع حقیقت است.
        if ($this->projectionEnabled && $this->projectionCoversOwner($def, $module, $userId)) {
            $result = $this->projection->search(
                $query->getTerm() ?? '',
                [
                    'scope'    => 'user',
                    'module'   => $def['module'],
                    'owner_id' => $userId,
                ],
                $query->getLimit(),
                $query->getOffset()
            );
            // اگر projection خطا داد، به live برمی‌گردیم (resiliency)
            if (empty($result->getMetadata()['error'])) {
                // FIX (Task 4-a-1 / F-1): آیتم‌های projection را به قرارداد نمایشیِ
                // ویو/JSON (ستون‌های live) نگاشت کن — وگرنه ردیف‌ها فقط id داشتند.
                return $this->applyDisplayContract($result, $def['module']);
            }
        }

        // ── مسیر fallback: جدول live (اکنون با FULLTEXT از طریق پایه) ──
        return $this->searchLive(
            $query,
            $module,
            $def['table'],
            $def['alias'],
            $def['columns'],
            $def['select'],
            $this->ownershipPredicate($module, $def['alias'], $userId),
            $def['order'] ?? null
        );
    }

    /**
     * @param list<string> $columns
     * @param array{sql: string, params: array<string, mixed>} $ownership
     */
    private function searchLive(
        SearchQuery $query,
        string $module,
        string $table,
        string $alias,
        array $columns,
        string $select,
        array $ownership,
        ?string $orderOverride = null
    ): SearchResult {
        if (!$this->tableExists($table)) {
            return new SearchResult([], 0);
        }

        $limit = max(1, min(200, $query->getLimit()));
        // FIX (Task 4-a-1 / F-5): مسیر live همان سقف offset مسیر projection را دارد —
        // قبلاً خطای offset_too_deep به اینجا می‌افتاد و سقفی وجود نداشت → گارد
        // Deep Offset Pagination با fallback بی‌اثر می‌شد. clamp می‌کنیم، نه error.
        $offset = max(0, min(
            $query->getOffset(),
            int_value(config('search.max_offset', SearchProjectionRepository::DEFAULT_MAX_OFFSET))
        ));
        $q = trim($query->getTerm() ?? '');
        $params = $ownership['params'];
        $where = [$ownership['sql']];

        if ($q !== '') {
            $searchSql = $this->buildSearchWhere($table, $alias, $columns, $q, $params);

            // 🛡️ FIX-M10-H10/M9: جستجوی کد ملی روی hash (ستونِ plaintext رمز است؛
            // ستونِ قبلیِ national_id ناموجود بود و جستجو بی‌اثر می‌شد) — OR با متنی.
            $hashCond = null;
            if ($module === 'kyc') {
                $nc = \App\Support\NationalCode::normalize($q);
                if (\App\Support\NationalCode::isValid($nc)) {
                    $hashCond = "{$alias}.national_code_hash = :kyc_nc_hash";
                    $params['kyc_nc_hash'] = hash_hmac('sha256', $nc, secure_key());
                }
            }

            if ($searchSql !== '' && $hashCond !== null) {
                $where[] = "({$searchSql} OR {$hashCond})";
            } elseif ($searchSql !== '') {
                $where[] = $searchSql;
            } elseif ($hashCond !== null) {
                $where[] = $hashCond;
            }
        }

        $whereSql = implode(' AND ', $where);
        // 🛡️ M-05 (بخش ۳۲): مرتب‌سازی از رجیستری (VIEW «tasks» created_at ندارد و
        // روی completed_at مرتب می‌شود؛ بقیه همان created_at DESC پیش‌فرض‌اند).
        $orderBy = $orderOverride ?? "{$alias}.created_at DESC";
        // FIX-S32-M09-5 (بخش ۳۲): tiebreaker پایدار برای صفحه‌بندی OFFSET — همهٔ
        // جدول‌های رجیستری ستون id دارند (نخستین ستون هر select) و بدون کلید
        // نهایی، ردیف‌های هم‌timestamp بین صفحات جابه‌جا می‌شوند.
        $orderBy .= ", {$alias}.id DESC";

        try {
            $total = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$table} {$alias} WHERE {$whereSql}", $params);
            $rawItems = $this->db->fetchAll(
                "SELECT {$select} FROM {$table} {$alias} WHERE {$whereSql} ORDER BY {$orderBy} LIMIT {$limit} OFFSET {$offset}",
                $params
            );
        } catch (\Throwable $e) {
            $this->logger->warning('search.user_query_failed', ['table' => $table, 'module' => $module, 'error' => $e->getMessage()]);
            // L-11 FIX: the raw driver message (table/column names, SQL fragments) used to be
            // returned to the caller and rendered in the UI. The detail stays in the log; the
            // response now carries only a stable, non-revealing error code.
            return new SearchResult([], 0, ['error' => 'search_unavailable']);
        }

        // A malformed driver result is an internal contract violation, not a
        // database outage. Do not turn it into an apparently valid empty result.
        $items = $this->toObjectArray($rawItems);

        // 🛡️ M-05 (بخش ۳۲): شماره کارت هرگز کامل به خروجی جستجوی کاربر نمی‌رود —
        // فقط ۴ رقم/کاراکتر آخر (حتی برای مالک کارت؛ مسیر projection هم ماسک می‌کند).
        if ($module === 'bank_cards') {
            foreach ($items as $item) {
                if (isset($item->card_number) && is_string($item->card_number) && $item->card_number !== '') {
                    $item->card_number = '****' . mb_substr($item->card_number, -4);
                }
            }
        }

        return new SearchResult($items, $total, ['source' => 'live']);
    }

    /**
     * @return list<\stdClass>
     */
    private function toObjectArray(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new \UnexpectedValueException('Search database result must be an array of rows.');
        }

        /** @var list<\stdClass> $result */
        $result = [];
        foreach ($rows as $row) {
            if (!$row instanceof \stdClass) {
                throw new \UnexpectedValueException('Search database rows must be stdClass values.');
            }
            $result[] = $row;
        }
        return $result;
    }

    /**
     * FIX (Task 4-a-1 / F-1): نگاشت ردیف‌های projection به قرارداد نمایشی live.
     *
     * فیلدهای هر ماژول (PROJECTION_DISPLAY_FIELDS) از metadata به سطح شیء
     * آورده می‌شوند و created_at از metadata.created_at یا updated_atِ projection
     * ساخته می‌شود (listener برای بیشتر ماژول‌ها created_at در metadata ندارد).
     * metadata ممکن است در مسیرهای آزمایشی/قدیمی غایب باشد → آرایهٔ خالی.
     *
     * @param list<string> $fields
     * @return list<\stdClass>
     */
    private function mapProjectionItems(array $items, array $fields): array
    {
        $mapped = [];
        foreach ($items as $item) {
            if (!$item instanceof \stdClass) {
                continue;
            }
            $meta = $item->metadata ?? null;
            $meta = is_array($meta) ? $meta : [];
            $row = clone $item;
            foreach ($fields as $field) {
                if (!property_exists($row, $field)) {
                    $row->{$field} = array_key_exists($field, $meta) ? $meta[$field] : null;
                }
            }
            if (!property_exists($row, 'created_at') || $row->created_at === null) {
                $row->created_at = array_key_exists('created_at', $meta)
                    ? $meta['created_at']
                    : ($row->updated_at ?? null);
            }
            $mapped[] = $row;
        }
        return $mapped;
    }

    private function applyDisplayContract(SearchResult $result, string $module): SearchResult
    {
        $items = $result->getItems();
        if ($items === []) {
            return $result;
        }

        $mapped = $this->mapProjectionItems($items, self::PROJECTION_DISPLAY_FIELDS[$module] ?? []);
        if ($mapped === $items) {
            return $result;
        }

        return new SearchResult($mapped, $result->getTotal(), $result->getMetadata());
    }

    /**
     * FIX-R36-W2-F (F-A14-01): گیت پوشش per-owner.
     *
     * projection فقط وقتی «پوشش دادهٔ این کاربر» را دارد که تعداد رکوردهای فعالِ
     * projection برای (scope=user, module, owner_id) با تعداد ردیف‌های زندهٔ همان
     * مالکیت برابر باشد. تفاوت در هر جهت یعنی projection ناقص یا دارای ردیفِ
     * اضافی (حذف‌نشده در projection بدون رویداد حذف) → live، که همیشه کامل است.
     *
     * هزینه: یک COUNT ارزان روی جدول live با همان predicate مالکیت (ایندکس
     * user_id) + یک COUNT ایندکس‌شده روی projection (owner_scope_module_idx).
     *
     * @param array{table:string, alias:string, module:string} $def
     */
    private function projectionCoversOwner(array $def, string $module, int $userId): bool
    {
        $projCount = $this->projection->countActive('user', $def['module'], $userId);
        if ($projCount < 0) {
            // جدول projection غایب یا شمارش خطاخورده → پوشش قابل‌ارزیابی نیست
            return false;
        }

        $ownership = $this->ownershipPredicate($module, $def['alias'], $userId);
        try {
            $liveCount = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM {$def['table']} {$def['alias']} WHERE {$ownership['sql']}",
                $ownership['params']
            );
        } catch (\Throwable $e) {
            $this->logger->warning('search.projection.coverage_count_failed', [
                'module' => $module,
                'table'  => $def['table'],
                'error'  => $e->getMessage(),
            ]);
            return false;
        }

        return $projCount === $liveCount;
    }

    /** @return array{sql: string, params: array<string, mixed>} */
    private function ownershipPredicate(string $module, string $alias, int $userId): array
    {
        // 🛡️ M-05 (بخش ۳۲): رکوردهای soft-delete‌شده از مسیر live حذف شدند — قبلاً
        // فقط direct_messages فیلتر می‌شد و کارت/آگهی/اعلان/زیرمجموعهٔ حذف‌شده در
        // نتایج می‌آمدند. این predicate هم در شمارش liveِ گیت coverage استفاده می‌شود
        // (دو طرف مقایسه یکی‌اند). 'tasks' مالکیتش creator_id است (VIEW «tasks»).
        return match ($module) {
            'direct_messages' => ['sql' => "({$alias}.sender_id = :uid OR {$alias}.recipient_id = :uid2) AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId, 'uid2' => $userId]],
            'vitrines' => ['sql' => "({$alias}.seller_id = :uid OR {$alias}.buyer_id = :uid2) AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId, 'uid2' => $userId]],
            'referrals' => ['sql' => "{$alias}.referred_by = :uid AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId]],
            'ads' => ['sql' => "{$alias}.user_id = :uid AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId]],
            'tasks' => ['sql' => "{$alias}.creator_id = :uid AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId]],
            'bank_cards' => ['sql' => "{$alias}.user_id = :uid AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId]],
            'contents' => ['sql' => "{$alias}.user_id = :uid AND {$alias}.is_deleted = 0", 'params' => ['uid' => $userId]],
            'notifications' => ['sql' => "{$alias}.user_id = :uid AND {$alias}.deleted_at IS NULL", 'params' => ['uid' => $userId]],
            'audit_trail' => ['sql' => "({$alias}.user_id = :uid OR {$alias}.actor_id = :uid2)", 'params' => ['uid' => $userId, 'uid2' => $userId]],
            'score_history' => ['sql' => "{$alias}.entity_type = 'user' AND {$alias}.entity_id = :uid", 'params' => ['uid' => $userId]],
            default => ['sql' => "{$alias}.user_id = :uid", 'params' => ['uid' => $userId]],
        };
    }
}
