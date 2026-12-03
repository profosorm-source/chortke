<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\LoggerInterface;
use Core\Database;

/**
 * Read-only adapter for admin search operations.
 * Uses direct table search with schema-aware fallbacks.
 */
class AdminSearchGateway
{

    /** @return list<\stdClass> */
    private function toObjectArray(mixed $rows): array
    {
        if (!is_array($rows)) throw new \UnexpectedValueException('Search database result must be an array.');
        $result = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass) $item = $row;
            elseif (is_array($row)) $item = (object)$row;
            else throw new \UnexpectedValueException('Search database row must be stdClass or array.');
            // 🛡️ H-02 (بخش ۳۲): فهرست سیاه دفاعی — هر SELECT explicit هم که باشد،
            // ستون‌های حساس هرگز نباید به JSON ادمین (مرورگر/DevTools/HAR) برسند.
            // password/two_factor_secret/remember_token/email_verification_token
            // حذف کامل می‌شوند؛ card_number فقط ۴ رقم آخر می‌ماند.
            foreach (self::REDACTED_COLUMNS as $redacted) {
                unset($item->{$redacted});
            }
            if (isset($item->card_number) && is_string($item->card_number) && $item->card_number !== '') {
                $digits = preg_replace('/\D/', '', $item->card_number);
                $tail = substr(is_string($digits) && $digits !== '' ? $digits : $item->card_number, -4);
                $item->card_number = '****' . $tail;
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * 🛡️ H-02 (بخش ۳۲): کلیدهایی که هرگز در خروجی جستجوی ادمین ظاهر نمی‌شوند.
     * حتی اگر selectOverride جدیدی روزی alias.* برگرداند، این لایه دفاع-در-عمق
     * پاسخ JSON را تمیز نگه می‌دارد.
     *
     * @var list<string>
     */
    private const REDACTED_COLUMNS = [
        'password',
        'two_factor_secret',
        'remember_token',
        'email_verification_token',
        'body', // بدنهٔ ایمیل در email_queue (لینک بازیابی/کد تأیید) — H-02
    ];



    /** @var array<string, array{table:string, alias:string, columns:array<int,string>, joins?:string, filters?:array<int,string>, order?:string, deleted?:string|null, select?:string, limit_cap?:int}> */
    private array $registry = [
        // 🛡️ H-02 (بخش ۳۲): select صریح و امن — پیش‌فرض alias.* رمز عبور/راز 2FA/
        // توکن‌ها را به JSON ادمین می‌فرستاد. کارت بانکی: شماره کارت در select
        // می‌ماند (جستجو/شناسایی) اما در toObjectArray به ۴ رقم آخر ماسک می‌شود؛
        // sheba فقط در WHERE قابل جستجوست، نه در خروجی.
        'bank_cards' => ['table' => 'bank_cards', 'alias' => 'bc', 'columns' => ['card_number', 'sheba', 'bank_name', 'status'], 'select' => 'bc.id, bc.user_id, bc.card_number, bc.bank_name, bc.status, bc.created_at', 'joins' => 'LEFT JOIN users u ON u.id = bc.user_id', 'filters' => ['status', 'user_id'], 'order' => 'bc.created_at DESC', 'deleted' => 'bc.deleted_at IS NULL'],
        'kyc' => ['table' => 'kyc_verifications', 'alias' => 'kyc', 'columns' => ['rejection_reason', 'status'], 'select' => 'kyc.id, kyc.user_id, kyc.status, kyc.rejection_reason, kyc.submitted_at, kyc.reviewed_at, kyc.created_at', 'joins' => 'LEFT JOIN users u ON u.id = kyc.user_id', 'filters' => ['status', 'user_id'], 'order' => 'kyc.created_at DESC'],
        // 🛡️ H-02 (پایان): همهٔ مدخل‌های رجیستری select صریح دارند — پیش‌فرض
        // «{$alias}.*» ستون‌های حساس (بدنهٔ پیام، مسیر فایل، IP/فینگرپرینت،
        // یادداشت‌های داخلی، توکن‌ها) را به JSON ادمین می‌فرستاد. جستجوی WHERE
        // روی همان ستون‌های registry دست‌نخورده ماند؛ فقط خروجی باریک شد.
        'manual_deposits' => ['table' => 'manual_deposits', 'alias' => 'md', 'columns' => ['tracking_code', 'status', 'transaction_id'], 'select' => 'md.id, md.user_id, md.amount, md.currency, md.tracking_code, md.status, md.deposited_at, md.transaction_id, md.rejection_reason, md.created_at', 'joins' => 'LEFT JOIN users u ON u.id = md.user_id', 'filters' => ['status', 'user_id'], 'order' => 'md.created_at DESC'],
        'crypto_deposits' => ['table' => 'crypto_deposits', 'alias' => 'cd', 'columns' => ['tx_hash', 'network', 'verification_status', 'transaction_id'], 'select' => 'cd.id, cd.user_id, cd.amount, cd.currency, cd.tx_hash, cd.network, cd.status, cd.verification_status, cd.transaction_id, cd.confirmed_at, cd.created_at', 'joins' => 'LEFT JOIN users u ON u.id = cd.user_id', 'filters' => ['verification_status', 'status', 'network', 'user_id'], 'order' => 'cd.created_at DESC'],
        // FIX-R36-W3 (F-A14-04): جدولِ فیچر حساب‌های اجتماعی «user_social_accounts» است
        // (SocialAccount::table / مایگریشن X286) — مدخل قبلی به جدول قدیمی
        // «social_accounts» (حساب‌های OAuth لاگین) اشاره می‌کرد.
        'social_accounts' => ['table' => 'user_social_accounts', 'alias' => 'sa', 'columns' => ['username', 'platform', 'status'], 'select' => 'sa.id, sa.user_id, sa.platform, sa.username, sa.follower_count, sa.engagement_rate, sa.status, sa.created_at', 'joins' => 'LEFT JOIN users u ON u.id = sa.user_id', 'filters' => ['platform', 'status', 'user_id'], 'order' => 'sa.created_at DESC'],
        // 🛡️ H-02: file_path (مسیر فایل روی سرور) فقط در WHERE قابل‌جستجوست —
        // هرگز در خروجی SELECT نمی‌آید.
        'data_exports' => ['table' => 'data_exports', 'alias' => 'de', 'columns' => ['type', 'status', 'file_path'], 'select' => 'de.id, de.user_id, de.format, de.status, de.requested_at, de.completed_at, de.expires_at, de.created_at', 'joins' => 'LEFT JOIN users u ON u.id = de.user_id', 'filters' => ['type', 'status', 'user_id'], 'order' => 'de.created_at DESC'],
        // 🛡️ H-02 + رفع باگ کشف‌شده: جدول created_at ندارد (فقط requested_at/
        // expires_at/deleted_at) — order قبلی «adl.created_at DESC» هم روی همین
        // ستونِ ناموجود می‌زد ⇒ کوئری هذاا می‌شد و ماژول «search_unavailable»
        // برمی‌گشت. مرتب‌سازی اکنون روی requested_at است.
        'account_deletion_logs' => ['table' => 'account_deletion_logs', 'alias' => 'adl', 'columns' => ['reason', 'status', 'admin_note'], 'select' => 'adl.id, adl.user_id, adl.reason, adl.status, adl.requested_at, adl.expires_at, adl.deleted_at', 'joins' => 'LEFT JOIN users u ON u.id = adl.user_id', 'filters' => ['status', 'user_id'], 'order' => 'adl.requested_at DESC'],
        'investment' => ['table' => 'investments', 'alias' => 'i', 'columns' => ['status'], 'select' => 'i.id, i.user_id, i.amount, i.currency, i.status, i.transaction_id, i.start_date, i.expires_at, i.created_at', 'joins' => 'LEFT JOIN users u ON u.id = i.user_id', 'filters' => ['status', 'user_id'], 'order' => 'i.created_at DESC', 'deleted' => 'i.deleted_at IS NULL'],
        // 🛡️ H-02: device_fingerprint/ip_address/screenshot_path/admin_note و
        // user_agent در select نمی‌آیند — فقط فیلدهای اکشن گزارش.
        'bug_report' => ['table' => 'bug_reports', 'alias' => 'br', 'columns' => ['subject', 'description', 'status'], 'select' => 'br.id, br.user_id, br.page_title, br.category, br.description, br.status, br.priority, br.is_suspicious, br.created_at', 'joins' => 'LEFT JOIN users u ON u.id = br.user_id', 'filters' => ['status', 'user_id'], 'order' => 'br.created_at DESC'],
        'escrow' => ['table' => 'escrows', 'alias' => 'es', 'columns' => ['status', 'transaction_id'], 'select' => 'es.id, es.transaction_id, es.buyer_id, es.seller_id, es.amount, es.currency, es.status, es.release_reason, es.released_at, es.created_at', 'joins' => 'LEFT JOIN users u ON u.id = es.buyer_id', 'filters' => ['status', 'buyer_id', 'seller_id'], 'order' => 'es.created_at DESC'],
        'prediction' => ['table' => 'prediction_games', 'alias' => 'pg', 'columns' => ['title', 'team_home', 'team_away', 'sport_type', 'status'], 'select' => 'pg.id, pg.title, pg.sport_type, pg.team_home, pg.team_away, pg.status, pg.result, pg.start_time, pg.total_pool, pg.created_at', 'filters' => ['status', 'sport_type'], 'order' => 'pg.created_at DESC', 'deleted' => 'pg.deleted_at IS NULL'],
        'lottery' => ['table' => 'lottery_rounds', 'alias' => 'lr', 'columns' => ['status', 'type'], 'select' => 'lr.id, lr.title, lr.type, lr.status, lr.prize_pool, lr.currency, lr.winner_user_id, lr.draw_at, lr.start_date, lr.end_date, lr.created_at', 'filters' => ['status', 'type'], 'order' => 'lr.created_at DESC'],
        'coupons' => ['table' => 'coupons', 'alias' => 'c', 'columns' => ['code', 'type', 'applicable_to'], 'select' => 'c.id, c.code, c.type, c.value, c.currency, c.applicable_to, c.is_active, c.usage_limit, c.usage_count, c.expires_at, c.created_at', 'filters' => ['active', 'type'], 'order' => 'c.created_at DESC', 'deleted' => 'c.deleted_at IS NULL'],
        // 🛡️ H-02: بدنهٔ پیام (dm.message) فقط قابل‌جستجو در WHERE است — هرگز
        // در خروجی نمی‌آید (هم‌قرارداد UserSearchGateway::direct_messages).
        'direct_messages' => ['table' => 'direct_messages', 'alias' => 'dm', 'columns' => ['message'], 'select' => 'dm.id, dm.sender_id, dm.recipient_id, dm.is_read, dm.read_at, dm.created_at', 'joins' => 'LEFT JOIN users s ON s.id = dm.sender_id LEFT JOIN users r ON r.id = dm.recipient_id', 'filters' => ['sender_id', 'recipient_id'], 'order' => 'dm.created_at DESC'],
        // 🛡️ H-02: قبلاً «cs.*» بود — agreement_ip/agreement_fingerprint/
        // admin_notes/reviewed_by و url_hash به JSON ادمین نشت می‌کرد. ستون‌ها
        // با ترتیب هدرهای CSV صادرات (ContentController::export) هم‌راستا شده‌اند.
        'content' => ['table' => 'content_submissions', 'alias' => 'cs', 'columns' => ['title', 'description', 'video_url', 'platform', 'status'], 'joins' => 'LEFT JOIN users u ON u.id = cs.user_id', 'filters' => ['status', 'platform', 'user_id', 'category'], 'order' => 'cs.created_at DESC', 'deleted' => 'cs.is_deleted = 0', 'select' => 'cs.id, u.full_name AS user_name, u.email AS user_email, cs.title, cs.platform, cs.video_url, cs.category, cs.status, cs.created_at, cs.approved_at'],
        // 🛡️ FIX-Q4-MOD24-07: مدخل صادرات CSV با سقف مستقل — جستجوی تعاملی ۲۰۰
        // ردیف می‌برد ولی صادراتِ کنترلر ۵۰۰۰ می‌خواست و Gateway همان مسیر ۲۰۰
        // را می‌زد؛ فایل با هدر کامل ولی ۲۰۰ ردیف دانلود می‌شد (گزارش ناقصِ بی‌صدا).
        'content_export' => ['table' => 'content_submissions', 'alias' => 'cs', 'columns' => ['title', 'description', 'video_url', 'platform', 'status'], 'joins' => 'LEFT JOIN users u ON u.id = cs.user_id', 'filters' => ['status', 'platform', 'user_id', 'category'], 'order' => 'cs.created_at DESC, cs.id DESC', 'deleted' => 'cs.is_deleted = 0', 'select' => 'cs.id, u.full_name AS user_name, u.email AS user_email, cs.title, cs.platform, cs.video_url, cs.category, cs.status, cs.created_at, cs.approved_at', 'limit_cap' => 5000],
    ];

    private Database $db;
    private LoggerInterface $logger;
    private SchemaInspector $schema;
    public function __construct(
        Database $db,
        LoggerInterface $logger,
        SchemaInspector $schema
    ) {        $this->db = $db;
        $this->logger = $logger;
        $this->schema = $schema;
}

    public function quickSearchUsers(SearchQuery $query): SearchResult
    {
        // 🛡️ H-02 (بخش ۳۲): SELECT صریح و امن به‌جای u.* — پاسخ JSON جستجوی ادمین
        // password/two_factor_secret/remember_token/email_verification_token را
        // برمی‌گرداند. UI (navbar.js) فقط id/full_name/email را رندر می‌کند؛
        // username/mobile برای شناسایی نتیجه در سایدبار لازم است.
        return $this->searchTable(
            $query,
            'users',
            'u',
            ['full_name', 'email', 'mobile', 'username'],
            '',
            ['status'],
            null,
            null,
            'u.id, u.username, u.full_name, u.email, u.mobile, u.status, u.created_at'
        );
    }

    public function quickSearchTransactions(SearchQuery $query): SearchResult
    {
        return $this->searchTable($query, 'transactions', 't', ['transaction_id', 'description', 'gateway_transaction_id', 'ref_id'], 'LEFT JOIN users u ON u.id = t.user_id', ['status', 'type', 'currency', 'user_id']);
    }

    public function quickSearchTickets(SearchQuery $query): SearchResult
    {
        return $this->searchTable($query, 'tickets', 't', ['subject', 'ticket_id', 'status', 'priority'], 'LEFT JOIN users u ON u.id = t.user_id LEFT JOIN ticket_categories tc ON tc.id = t.category_id', ['status', 'priority', 'category_id', 'assigned_to', 'user_id']);
    }

    public function quickSearchWithdrawals(SearchQuery $query): SearchResult
    {
        return $this->searchTable($query, 'withdrawals', 'w', ['tracking_code', 'transaction_id', 'status', 'currency'], 'LEFT JOIN users u ON u.id = w.user_id LEFT JOIN bank_cards c ON c.id = w.card_id', ['status', 'currency', 'user_id']);
    }

    /** @return list<\stdClass> */
    public function quickSearchDeposits(SearchQuery $query): array
    {
        $manual = $this->searchRegistered('manual_deposits', $query)->getItems();
        $crypto = $this->searchRegistered('crypto_deposits', $query)->getItems();
        $results = array_merge($manual, $crypto);
        usort($results, fn($a, $b) => strtotime((string)($b->created_at ?? '')) <=> strtotime((string)($a->created_at ?? '')));
        return array_slice($results, 0, $query->getLimit());
    }

    public function quickSearchAds(SearchQuery $query): SearchResult
    {
        return $this->searchTable($query, 'ads', 'a', ['title', 'description', 'keyword'], 'LEFT JOIN users u ON u.id = a.user_id', ['type', 'status', 'user_id']);
    }

    /** @param array<string, mixed> $filters */
    public function searchRegistered(string $module, SearchQuery|string $queryOrTerm, array $filters = [], int $limit = 20, int $offset = 0): SearchResult
    {
        $module = strtolower(trim((string)$module));
        if (!isset($this->registry[$module])) {
            return new SearchResult([], 0);
        }

        $query = $queryOrTerm instanceof SearchQuery
            ? $queryOrTerm
            : new SearchQuery((string)$queryOrTerm, $filters, $limit, $offset);

        $def = $this->registry[$module];
        return $this->searchTable(
            $query,
            $def['table'],
            $def['alias'],
            $def['columns'],
            $def['joins'] ?? '',
            $def['filters'] ?? [],
            $def['deleted'] ?? null,
            $def['order'] ?? null,
            $def['select'] ?? null,
            $def['limit_cap'] ?? 200
        );
    }

    /** @return list<string> */
    public function registeredModules(): array
    {
        return array_keys($this->registry);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchBanners(string $q, array $filters, int $limit, int $offset): array
    {
        return $this->searchTable(new SearchQuery($q, $filters, $limit, $offset), 'ads', 'a', ['title', 'description', 'keyword'], '', ['status', 'type', 'user_id'], "a.type = 'banner'")->toArray();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchContent(string $q, array $filters, int $limit, int $offset): array
    {
        return $this->searchRegistered('content', new SearchQuery($q, $filters, $limit, $offset))->toArray();
    }

    /**
     * 🛡️ FIX-Q4-MOD24-07 + MOD24-08: مسیر مستقل صادرات CSV محتوا.
     *
     * سقف: تا ۵۰۰۰ ردیف (مدخل رجیستری content_export با limit_cap مستقل و
     * SearchQuery::forExport) — قبلاً فوروارد به searchContent بود که در
     * min(200, limit) بریده می‌شد. SELECT شامل user_name/user_email است تا
     * ستون «کاربر» در خروجی CSV بی‌مقدار نباشد.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchContentExport(string $q, array $filters, int $limit, int $offset): array
    {
        return $this->searchRegistered(
            'content_export',
            SearchQuery::forExport($q, $filters, $limit, $offset, 5000)
        )->toArray();
    }

    /**
     * FIX-M11-H2 (گزارش ماژول ۱۱): پیاده‌سازی واقعی جستجوی api_tokens — قبلاً
     * «placeholder خالی» با warning «crypto_tokens table is not available»
     * برمی‌گشت ⇒ جستجوی ادمین بی‌صدا خالی بود. اکنون به مدلِ کانونی ApiToken
     * (predicateهای مشتقِ revoked/expires_at + allowlist ستون‌های غیرحساس)
     * واگذار می‌شود؛ ستونِ فیزیکی status اصلاً وجود ندارد.
     */
    /**
     * @param array<string, mixed> $filters
     * @return array{items: array<int, \stdClass>, total: int}
     */
    public function searchTokens(string $q, array $filters, int $limit, int $offset): array
    {
        if (!$this->schema->tableExists('api_tokens')) {
            return (new SearchResult([], 0, ['warning' => 'api_tokens table is not available in current schema']))->toArray();
        }

        $statusFilter = isset($filters['status']) && is_string($filters['status']) ? $filters['status'] : null;
        if (!in_array($statusFilter, ['active', 'revoked', 'expired'], true)) {
            $statusFilter = null;
        }

        $model = new \App\Models\ApiToken($this->db);
        $items = $model->findAllPaginated(max(1, min(200, $limit)), max(0, $offset), $q, $statusFilter);
        $total = $model->countAll($q, $statusFilter);

        return (new SearchResult($this->toObjectArray($items), $total))->toArray();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchEmails(string $q, array $filters, int $limit, int $offset): array
    {
        // 🛡️ H-02 (بخش ۳۲): SELECT صریح — eq.* ستون body (LONGTEXT شامل لینک
        // بازیابی/کد تأیید) و variables را به JSON می‌فرستاد. فیلدهای خروجی با
        // view ادمین email-queue هم‌خوان است (to_email/subject/status/attempts/
        // last_error)؛ جستجوی WHERE روی to_email/subject/status دست‌نخورده ماند.
        return $this->searchTable(
            new SearchQuery($q, $filters, $limit, $offset),
            'email_queue',
            'eq',
            ['to_email', 'subject', 'status'],
            '',
            ['status', 'user_id', 'priority'],
            null,
            null,
            'eq.id, eq.to_email, eq.user_id, eq.template, eq.subject, eq.status, eq.attempts, eq.last_error, eq.scheduled_at, eq.priority, eq.created_at, eq.updated_at'
        )->toArray();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchInvestments(string $q, array $filters, int $limit, int $offset): array
    {
        return $this->searchRegistered('investment', new SearchQuery($q, $filters, $limit, $offset))->toArray();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchTicketsAdmin(string $q, array $filters, int $limit, int $offset): array
    {
        return $this->quickSearchTickets(new SearchQuery($q, $filters, $limit, $offset))->toArray();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>}
     */
    public function searchInfluencersAdmin(string $q, array $filters, int $limit, int $offset): array
    {
        return $this->searchTable(new SearchQuery($q, $filters, $limit, $offset), 'influencer_profiles', 'ip', ['username', 'bio', 'page_url', 'platform', 'status'], 'LEFT JOIN users u ON u.id = ip.user_id', ['status', 'platform', 'category', 'user_id'], 'ip.deleted_at IS NULL')->toArray();
    }

    /** @return array{items: list<\stdClass>, total: int, metadata: array<string, mixed>} */
    public function quickSearchSubmissions(string $q, ?int $userId, int $limit): array
    {
        $filters = $userId ? ['user_id' => $userId] : [];
        return $this->searchTable(new SearchQuery($q, $filters, $limit, 0), 'custom_task_submissions', 'cts', ['proof_url', 'proof_text', 'status'], '', ['status', 'user_id', 'task_id'])->toArray();
    }

    /**
     * @param list<string> $columns
     * @param list<string> $allowedFilters
     */
    private function searchTable(
        SearchQuery $query,
        string $table,
        string $alias,
        array $columns,
        string $joins = '',
        array $allowedFilters = [],
        ?string $fixedWhere = null,
        ?string $defaultOrder = null,
        ?string $selectOverride = null,
        int $limitCap = 200
    ): SearchResult {
        if (!$this->schema->tableExists($table)) {
            return new SearchResult([], 0, ['warning' => "table {$table} not found"]);
        }

        $existingColumns = $this->schema->getColumns($table);
        $searchableColumns = array_values(array_filter($columns, fn(string $col) => in_array($col, $existingColumns, true)));

        // 🛡️ FIX-Q4-MOD24-07: سقف از رجیستری می‌آید (پیش‌فرض ۲۰۰ برای جستجوی
        // تعاملی)؛ SearchQuery خودش هم clamp کرده است (برای مسیر export با
        // ceiling مستقل) — اینجا clamp نهایی = min(سقف ماژول، limit کوئری).
        $limit = max(1, min(max(1, $limitCap), $query->getLimit()));
        $offset = max(0, $query->getOffset());
        $params = [];
        $where = ['1=1'];

        if ($fixedWhere) {
            $where[] = $fixedWhere;
        }

        $likeWhere = $this->buildSearchWhere($table, $alias, $searchableColumns, (string)($query->getTerm() ?? ''), $params);

        // 🛡️ FIX-M10-H10/M9 (گزارش جامع M10): جستجوی KYC با کد ملی — ستونِ plaintext
        // رمز‌شده است (کد ملی encrypt در national_code؛ hash در national_code_hash).
        // مدخلِ قبلیِ registry ستونِ ناموجودِ national_id را داشت که SchemaInspector
        // ساکت حذفش می‌کرد ⇒ جستجوی کد ملی کاملاً بی‌اثر بود. اکنون: نرمال‌سازیِ
        // ارقام ورودی + تطبیقِ exact روی hash — به‌صورت OR با شاخهٔ متنی.
        $hashCond = null;
        if ($table === 'kyc_verifications') {
            $nc = \App\Support\NationalCode::normalize((string)($query->getTerm() ?? ''));
            if ($nc !== '' && \App\Support\NationalCode::isValid($nc)) {
                $hashCond = "{$alias}.national_code_hash = :kyc_nc_hash";
                $params['kyc_nc_hash'] = hash_hmac('sha256', $nc, secure_key());
            }
        }

        if ($likeWhere !== '' && $hashCond !== null) {
            $where[] = "({$likeWhere} OR {$hashCond})";
        } elseif ($likeWhere !== '') {
            $where[] = $likeWhere;
        } elseif ($hashCond !== null) {
            $where[] = $hashCond;
        }

        $this->applyAllowedFilters($alias, $table, $query->getFilters(), $allowedFilters, $where, $params);

        $whereSql = implode(' AND ', $where);
        // FIX-S32-M09-5 (بخش ۳۲): tiebreaker پایدار برای صفحه‌بندی OFFSET —
        // بدون کلید نهایی، ردیف‌های هم‌created_at بین صفحات جابه‌جا/تکرار می‌شوند.
        $defaultOrder ??= "{$alias}.created_at DESC";
        $orderBy = $this->withIdTiebreaker(
            $this->safeOrderBy($query->getSort(), $alias, $existingColumns, $defaultOrder),
            $alias,
            $existingColumns
        );
        // 🛡️ FIX-Q4-MOD24-08: SELECT قابل‌تعریف از رجیستری — برای ماژول content
        // ستون‌های user_name/user_email از JOIN (که از قبل در رجیستری بود ولی
        // «{$alias}.*» همیشه انتخاب می‌شد) برگردند؛ ویو این نام‌ها را می‌خواند و
        // قبلاً در حالت جستجو «نامشخص» نشان می‌داد.
        $select = $selectOverride ?? "{$alias}.*";

        try {
            $total = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM {$table} {$alias} {$joins} WHERE {$whereSql}", $params);
            $items = $this->toObjectArray($this->db->fetchAll("SELECT {$select} FROM {$table} {$alias} {$joins} WHERE {$whereSql} ORDER BY {$orderBy} LIMIT {$limit} OFFSET {$offset}", $params));
            return new SearchResult((array)$items, $total);
        } catch (\Throwable $e) {
            $this->logger->warning('search.read_query_failed', [
                'table' => $table,
                'error' => $e->getMessage(),
            ]);
            // L-11 FIX: the raw driver message (table/column names, SQL fragments) used to be
            // returned to the caller and rendered in the UI. The detail stays in the log; the
            // response now carries only a stable, non-revealing error code.
            return new SearchResult([], 0, ['error' => 'search_unavailable']);
        }
    }

    /**
     * @param list<string> $columns
     * @param array<string, mixed> $params
     */
    private function buildSearchWhere(string $table, string $alias, array $columns, string $q, array &$params): string
    {
        $q = trim((string)$q);
        if ($q === '' || empty($columns)) {
            return '';
        }

        // 🛡️ FIX-M10-M9: نرمال‌سازی ارقام فارسی/عربی قبل از تطبیق — کد ملی با
        // ارقام فارسی هم پیدا می‌شود.
        $q = \App\Support\NationalCode::normalizeDigits($q);

        if ($this->schema->hasFullTextIndex($table, $columns)) {
            $boolean = $this->toBooleanQuery($q);
            if ($boolean !== '') {
                $params['ft_term'] = $boolean;
                // 🛡️ L-01 (بخش ۳۲): ستون‌های MATCH هم مثل بقیهٔ ستون‌ها با alias
                // جدول کالیبره می‌شوند — در JOIN (مثل LEFT JOIN users u) ستونِ
                // بدون alias به جدول اشتباه resolve می‌شود یا ambiguity خطا می‌دهد.
                $qualified = implode(', ', array_map(
                    static fn(string $column): string => "{$alias}.{$column}",
                    $columns
                ));
                return "MATCH({$qualified}) AGAINST(:ft_term IN BOOLEAN MODE)";
            }
        }

        $conditions = [];
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 100));
        foreach ((array)$columns as $index => $column) {
            $param = "q_{$index}";
            $conditions[] = "{$alias}.{$column} LIKE :{$param} ESCAPE '\\\\'";
            $params[$param] = '%' . $escaped . '%';
        }

        return '(' . implode(' OR ', $conditions) . ')';
    }

    /**
     * @param array<string, mixed> $queryFilters
     * @param list<string> $allowedFilters
     * @param list<string> $where
     * @param array<string, mixed> $params
     */
    private function applyAllowedFilters(string $alias, string $table, array $queryFilters, array $allowedFilters, array &$where, array &$params): void
    {
        $existingColumns = $this->schema->getColumns($table);
        foreach ((array)$queryFilters as $key => $value) {
            if (!in_array($key, $allowedFilters, true)) {
                continue;
            }
            if (!in_array($key, $existingColumns, true)) {
                continue;
            }
            $paramName = 'f_' . str_replace('.', '_', $key);
            $where[] = "{$alias}.{$key} = :{$paramName}";
            $params[$paramName] = $value;
        }
    }

    /** @param list<string> $existingColumns */
    private function safeOrderBy(?string $sort, string $alias, array $existingColumns, string $defaultOrder): string
    {
        if (empty($sort)) {
            return $defaultOrder;
        }

        $sort = preg_replace('/[^a-zA-Z0-9_\.\s]/', '', $sort) ?: '';
        if ($sort === '') {
            return $defaultOrder;
        }

        [$column, $direction] = array_pad(preg_split('/\s+/', trim((string)$sort)) ?: [], 2, 'DESC');
        $column = str_replace($alias . '.', '', $column);
        if (!in_array($column, $existingColumns, true)) {
            return $defaultOrder;
        }

        $direction = strtoupper((string)$direction) === 'ASC' ? 'ASC' : 'DESC';
        return "{$alias}.{$column} {$direction}";
    }

    /**
     * FIX-S32-M09-5 (بخش ۳۲): کلید نهایی id برای ترتیب پایدار صفحه‌بندی —
     * فقط وقتی ستون id واقعاً وجود دارد و خود ترتیب به id ختم نشده.
     * @param list<string> $existingColumns
     */
    private function withIdTiebreaker(string $orderBy, string $alias, array $existingColumns): string
    {
        if (!in_array('id', $existingColumns, true)) {
            return $orderBy;
        }
        if (preg_match('/(?:^|[\s,])' . preg_quote($alias, '/') . '\.id\s*(?:DESC|ASC)\s*$/i', $orderBy)) {
            return $orderBy;
        }
        return $orderBy . ", {$alias}.id DESC";
    }



    private function toBooleanQuery(string $keyword): string
    {
        $terms = preg_split('/\s+/u', trim((string)$keyword)) ?: [];
        // FIX-R36-W3 (F-A14-06): «-» دیگر نگه داشته نمی‌شود — سومین پیاده‌سازیِ واگرا
        // عبارت «foo -bar» را به «+foo* +-bar*» تبدیل می‌کرد (توالی +- نامعتبر در
        // BOOLEAN MODE → 1064 → کل ماژول search_unavailable). هم‌تراز با
        // AbstractSearchGateway و SearchProjectionRepository (حذف عملگرها).
        $terms = array_values(array_filter(array_map(
            fn($term) => preg_replace('/[^\pL\pN_@.]/u', '', (string)$term),
            $terms
        ),
            static fn(string $term): bool => $term !== ''));

        if (empty($terms)) {
            return '';
        }

        $parts = [];
        foreach ($terms as $term) {
            // 🛡️ L-01 (بخش ۳۲): توکن شبیه ایمیل — @ و نقطه باید حفظ شوند؛ حذف
            // قبلی‌شان (preg_replace [^\pL\pN_]) جستجوی ایمیل/نام‌کاربری را نابود
            // می‌کرد. عبارت نقل‌قولی، توکنایزر را وادار می‌کند کل الگو را یکی ببیند.
            if (preg_match('/^[^\s@"]+@[^\s@"]+\.[^\s@"]+$/u', $term) === 1) {
                $parts[] = '+"' . $term . '"';
                continue;
            }
            // غیر-ایمیل: نقطه/@ مثل رفتار قبلی حذف می‌شود (توکنایزر FULLTEXT
            // خودش روی نقطه جدا می‌کند؛ واژهٔ بدون نقل‌قول باید تک‌توکن بماند).
            $term = (string)preg_replace('/[^\pL\pN_]/u', '', $term);
            if ($term === '') {
                continue;
            }
            // 🛡️ H-01 (بخش ۳۲): واژه‌های کوتاه/stopword ایندکس نمی‌شوند — با +
            // الزامی، نتیجهٔ همیشه-خالی می‌سازند؛ حذف می‌شوند.
            if (mb_strlen($term) < 3) {
                continue;
            }
            if (in_array(mb_strtolower($term, 'UTF-8'), self::INNODB_DEFAULT_STOPWORDS, true)) {
                continue;
            }
            $parts[] = '+' . $term . '*';
        }

        return implode(' ', $parts);
    }

    /**
     * 🛡️ H-01 (بخش ۳۲): stopwordهای پیش‌فرض InnoDB (INNODB_FT_DEFAULT_STOPWORD)
     * هرگز ایندکس نمی‌شوند؛ سرور این پروژه فهرست سفارشی ندارد (متغیر NULL است).
     *
     * @var list<string>
     */
    private const INNODB_DEFAULT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en',
        'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
        'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when', 'where',
        'who', 'will', 'with', 'www',
    ];
}
