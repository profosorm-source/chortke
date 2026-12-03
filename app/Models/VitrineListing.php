<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;
use App\Traits\Filterable;

/**
 * VitrineListing — مدل آگهی‌های ویترین
 *
 * سیستم خرید و فروش متنی (بدون تصویر) پیج، کانال، گروه، VPS، فیلترشکن، سایت
 * همه آگهی‌ها صرفاً متن‌محور هستند — هیچ تصویری پذیرفته نمی‌شود
 */
class VitrineListing extends Model
{
    use Filterable;

    protected static string $table = 'vitrine_listings';
    protected static array $searchable = ['vl.title', 'vl.description', 'vl.username'];

    /** @var array<string, array{string, string}> */
    protected static array $filterable = [
        'category' => ['vl.category', '='],
        'platform' => ['vl.platform', '='],
        'listing_type' => ['vl.listing_type', '='],
        'status' => ['vl.status', '='],
        'min_price' => ['vl.price_usdt', '>='],
        'max_price' => ['vl.price_usdt', '<='],
    ];

    // ─── ثابت‌های وضعیت ──────────────────────────────────────────────────────

    public const STATUS_PENDING   = 'pending';
    public const STATUS_ACTIVE    = 'active';
    /** 🔒 AUDIT-FIX (financial audit R10-HIGH): «پذیرفته‌شده/منتظر پرداخت» — بین
     * پذیرش درخواست فروشنده و قفل‌شدن واقعی وجه در اسکرو. قبلاً پذیرش، لیستینگ را
     * بدون هیچ وجهیِ قفل‌شده به in_escrow می‌برد و endpoint پرداخت فقط active را
     * می‌پذیرفت → مسیر «درخواست → پذیرش → پرداخت» گیر می‌کرد. */
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATUS_IN_ESCROW = 'in_escrow';
    public const STATUS_DISPUTED  = 'disputed';
    public const STATUS_SOLD      = 'sold';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REJECTED  = 'rejected';

    // ─── ثابت‌های نوع آگهی ──────────────────────────────────────────────────

    public const TYPE_SELL = 'sell';
    public const TYPE_BUY  = 'buy';

    // ─────────────────────────────────────────────────────────────────────────
    // دریافت
    // ─────────────────────────────────────────────────────────────────────────

    public function find(int $id): ?\stdClass
    {
        $stmt = $this->db->prepare(
            "SELECT vl.*,
                    s.full_name  AS seller_name,  s.kyc_status AS seller_kyc,
                    s.tier       AS seller_tier,
                    b.full_name  AS buyer_name,   b.kyc_status  AS buyer_kyc,
                    b.tier       AS buyer_tier
             FROM vitrine_listings vl
             LEFT JOIN users s ON s.id = vl.seller_id
             LEFT JOIN users b ON b.id = vl.buyer_id
             WHERE vl.id = ? AND vl.deleted_at IS NULL"
        );
        $stmt->execute([$id]);
        return $this->fetchObject($stmt);
    }

    /**
     * لیست آگهی‌های فعال (فروشنده) با جستجوی پیشرفته
     */
    /**
     * @param array<string, mixed> $f
     * @param list<int> $boostedSellerIds FIX-X124: فروشندگان بوست‌دار — در مرتب‌سازی
     *   پیش‌فرض («جدیدترین») به صدر لیست می‌پرند (نردبان بوست). مرتب‌سازی صریحِ
     *   انتخابی کاربر (قیمت/عضو) محترم شمرده می‌شود؛ نشان طلایی در ویو همچنان
     *   روی آگهیِ بوست‌دار در هر مرتب‌سازی دیده می‌شود.
     * @return list<\stdClass>
     */
    public function getActive(array $f = [], int $limit = 20, int $offset = 0, array $boostedSellerIds = []): array
    {
        $where  = ["vl.status = 'active'", "vl.listing_type = 'sell'", "vl.deleted_at IS NULL"];
        $params = [];

        if (!empty($f['category'])) {
            $where[]  = 'vl.category = ?';
            $params[] = $f['category'];
        }
        if (!empty($f['platform'])) {
            $where[]  = 'vl.platform = ?';
            $params[] = $f['platform'];
        }
        if (!empty($f['search'])) {
            $where[]  = '(vl.title LIKE ? OR vl.description LIKE ? OR vl.username LIKE ?)';
            $s        = '%' . addcslashes(str_value($f['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s;
            $params[] = $s;
            $params[] = $s;
        }
        if (!empty($f['min_price'])) {
            $where[]  = 'vl.price_usdt >= ?';
            $params[] = float_value($f['min_price']);
        }
        if (!empty($f['max_price'])) {
            $where[]  = 'vl.price_usdt <= ?';
            $params[] = float_value($f['max_price']);
        }
        if (!empty($f['min_members'])) {
            $where[]  = 'vl.member_count >= ?';
            $params[] = int_value($f['min_members']);
        }

        $sort = match ($f['sort'] ?? '') {
            'price_asc'   => 'vl.price_usdt ASC',
            'price_desc'  => 'vl.price_usdt DESC',
            'members'     => 'vl.member_count DESC',
            default       => 'vl.created_at DESC',
        };

        // FIX-X124: نردبان بوست — صدرِ لیست در مرتب‌سازی پیش‌فرض.
        // توجه: هاب ویترین به‌صورت پیش‌فرض sort='newest' می‌فرستد (نه '') — هر دو «پیش‌فرض»اند.
        // پارامتری امن (placeholder)؛ ترتیب positional پارامترها: WHERE → ORDER BY → LIMIT/OFFSET
        $orderByParams = [];
        $orderBySql    = $sort;
        if (in_array($f['sort'] ?? '', ['', 'newest'], true) && $boostedSellerIds !== []) {
            $ids = array_values(array_unique(array_map('intval', $boostedSellerIds)));
            $ids = array_values(array_filter($ids, static fn (int $i): bool => $i > 0));
            if ($ids !== []) {
                $ph             = implode(',', array_fill(0, count($ids), '?'));
                $orderBySql     = "CASE WHEN vl.seller_id IN ({$ph}) THEN 0 ELSE 1 END, {$sort}";
                $orderByParams  = $ids;
            }
        }

        $stmt = $this->db->prepare(
            "SELECT vl.*, s.full_name AS seller_name, s.tier AS seller_tier, s.kyc_status AS seller_kyc
             FROM vitrine_listings vl
             LEFT JOIN users s ON s.id = vl.seller_id
             WHERE " . implode(' AND ', $where) .
            " ORDER BY {$orderBySql} LIMIT ? OFFSET ?"
        );
        $stmt->execute(array_merge($params, $orderByParams, [$limit, $offset]));
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @param array<string, mixed> $f */
    public function countActive(array $f = []): int
    {
        $where  = ["vl.status = 'active'", "vl.listing_type = 'sell'", "vl.deleted_at IS NULL"];
        $params = [];

        if (!empty($f['category'])) { $where[] = 'vl.category = ?'; $params[] = $f['category']; }
        if (!empty($f['platform']))  { $where[] = 'vl.platform = ?'; $params[] = $f['platform']; }
        if (!empty($f['search'])) {
            $where[] = '(vl.title LIKE ? OR vl.description LIKE ? OR vl.username LIKE ?)';
            $s = '%' . addcslashes(str_value($f['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s; $params[] = $s; $params[] = $s;
        }
        if (!empty($f['min_price'])) { $where[] = 'vl.price_usdt >= ?'; $params[] = float_value($f['min_price']); }
        if (!empty($f['max_price'])) { $where[] = 'vl.price_usdt <= ?'; $params[] = float_value($f['max_price']); }
        // 🛡️ FIX-VITRINE-COUNT-FILTER: getActive فیلتر min_members را اعمال می‌کند اما
        // countActive نادیده می‌گرفت → تعداد صفحات صفحه‌بندی با نتایج ناسازگار می‌شد.
        if (!empty($f['min_members'])) { $where[] = 'vl.member_count >= ?'; $params[] = int_value($f['min_members']); }

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM vitrine_listings vl WHERE " . implode(' AND ', $where)
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * 🛡️ FIX-VITRINE-WANTED-PAGINATION: شمارش درخواست‌های خرید — قبلاً هیچ متد
     * شمارشی برای wanted وجود نداشت و کنترلر هم «pages» را پاس نمی‌داد؛ در نتیجه
     * صفحه‌بندی پنل خریداران عملاً از کار افتاده بود (فقط صفحه اول قابل دیدن بود).
     *
     * @param array<string, mixed> $f
     */
    public function countWanted(array $f = []): int
    {
        $where  = ["vl.status = 'active'", "vl.listing_type = 'buy'", "vl.deleted_at IS NULL"];
        $params = [];

        if (!empty($f['category'])) { $where[] = 'vl.category = ?'; $params[] = $f['category']; }
        if (!empty($f['platform']))  { $where[] = 'vl.platform = ?'; $params[] = $f['platform']; }
        if (!empty($f['search'])) {
            $where[] = '(vl.title LIKE ? OR vl.description LIKE ?)';
            $s = '%' . addcslashes(str_value($f['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s; $params[] = $s;
        }

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM vitrine_listings vl WHERE " . implode(' AND ', $where)
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * لیست درخواست‌های خریداران (کسانی که دنبال چیزی می‌گردند)
     */
    /**
     * @param array<string, mixed> $f
     * @return list<array<string, mixed>>
     */
    public function getWantedListings(array $f = [], int $limit = 20, int $offset = 0): array
    {
        $where  = ["vl.status = 'active'", "vl.listing_type = 'buy'", "vl.deleted_at IS NULL"];
        $params = [];

        if (!empty($f['category'])) { $where[] = 'vl.category = ?'; $params[] = $f['category']; }
        if (!empty($f['platform']))  { $where[] = 'vl.platform = ?'; $params[] = $f['platform']; }
        if (!empty($f['search'])) {
            $where[] = '(vl.title LIKE ? OR vl.description LIKE ?)';
            $s = '%' . addcslashes(str_value($f['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s; $params[] = $s;
        }

        $params[] = $limit;
        $params[] = $offset;

        $stmt = $this->db->prepare(
            "SELECT vl.*, s.full_name AS seller_name, s.tier AS seller_tier, s.kyc_status AS seller_kyc
             FROM vitrine_listings vl
             LEFT JOIN users s ON s.id = vl.seller_id
             WHERE " . implode(' AND ', $where) .
            " ORDER BY vl.created_at DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @return list<array<string, mixed>> */
    public function getBySeller(int $userId, int $limit = 30, int $offset = 0): array
    {
        $stmt = $this->db->prepare(
            "SELECT vl.*, b.full_name AS buyer_name
             FROM vitrine_listings vl
             LEFT JOIN users b ON b.id = vl.buyer_id
             WHERE vl.seller_id = ? AND vl.deleted_at IS NULL
             ORDER BY vl.created_at DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute([$userId, $limit, $offset]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @return list<array<string, mixed>> */
    public function getByBuyer(int $userId, int $limit = 30, int $offset = 0): array
    {
        $stmt = $this->db->prepare(
            "SELECT vl.*, s.full_name AS seller_name
             FROM vitrine_listings vl
             LEFT JOIN users s ON s.id = vl.seller_id
             WHERE vl.buyer_id = ? AND vl.deleted_at IS NULL
             ORDER BY vl.updated_at DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute([$userId, $limit, $offset]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ایجاد و به‌روزرسانی
    // ─────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $d */
    public function createListing(array $d): ?\stdClass
    {
        $now  = date('Y-m-d H:i:s');
        $stmt = $this->db->prepare(
            "INSERT INTO vitrine_listings
                (seller_id, user_id, listing_type, category, platform, title, description,
                 specs, username, member_count, creation_date,
                 price_usdt, min_price_usdt, ownership_code, status, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending',?,?)"
        );
        $ok = $stmt->execute([
            $d['seller_id'],
            $d['seller_id'],
            $d['listing_type'] ?? self::TYPE_SELL,
            $d['category'],
            $d['platform']      ?? '',
            $d['title'],
            $d['description'],
            $d['specs']         ?? null,
            $d['username']      ?? null,
            $d['member_count']  ?? 0,
            $d['creation_date'] ?? null,
            $d['price_usdt'],
            $d['min_price_usdt'] ?? null,
            'CHK-' . strtoupper(bin2hex(random_bytes(4))), // یک کد ثابت و یکتا برای کل عمر آگهی
            $now, $now,
        ]);
        return $ok ? $this->find((int) $this->db->lastInsertId()) : null;
    }

    /** @param array<string, mixed> $extra */
    public function updateStatus(int $id, string $status, array $extra = [], ?string $expectedStatus = null): bool
    {
        $set    = ['status = ?', 'updated_at = NOW()'];
        $params = [$status];

        $allowed = [
            'buyer_id', 'admin_note', 'rejection_reason',
            'escrow_locked_at', 'escrow_deadline',
            'seller_info_sent', 'auto_confirmed', 'offer_price_usdt', 'seller_id',
            'ownership_proof_requested_at', 'ownership_proof_ready_at',
            // T26-04 (تصمیم کارفرما R41): با تأیید ادمین، تاریخ انقضای آگهی اتمیک با
            // گذار CAS ثبت می‌شود تا VitrineListingExpiryJob ساعتی آن را ببندد.
            'expires_at',
        ];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $extra)) {
                $set[]    = "{$f} = ?";
                $params[] = $extra[$f];
            }
        }
        // 🛡️ FIX-S26B-F6 — گارد CAS اختیاری: با expectedStatus گذارِ وضعیت فقط
        // از وضعیت پیش‌بینی‌شده انجام می‌شود (جلوگیری از last-writer-wins روی
        // گذارهای حساس اسکرو). ترتیب placeholderها: SET(...) + WHERE(id, status).
        $sql = "UPDATE vitrine_listings SET " . implode(', ', $set) . " WHERE id = ?";
        $params[] = $id;
        if ($expectedStatus !== null) {
            $sql .= " AND status = ?";
            $params[] = $expectedStatus;
        }
        $stmt = $this->db->prepare($sql);
        $ok = $stmt->execute($params);
        // در حالت CAS صفر ردیفِ آپدیت‌شده یعنی شکستِ گذار (نه true بی‌معنا)
        return $expectedStatus !== null ? ($ok && $stmt->rowCount() > 0) : $ok;
    }

    public function countActiveByUser(int $userId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM vitrine_listings
             WHERE seller_id = ? AND status IN ('pending','active') AND deleted_at IS NULL"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Admin
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $f
     *
     * 🛡️ FIX-PS-C2: داک‌بلاک قبلی array<string,mixed> می‌گفت اما بدنه FETCH_OBJ برمی‌گرداند.
     *
     * @param array<string, mixed> $f
     * @return list<\stdClass>
     */
    public function adminList(array $f = [], int $limit = 30, int $offset = 0): array
    {
        $where  = ['vl.deleted_at IS NULL'];
        $params = [];

        if (!empty($f['status']))   { $where[] = 'vl.status = ?';       $params[] = $f['status']; }
        if (!empty($f['category'])) { $where[] = 'vl.category = ?';     $params[] = $f['category']; }
        if (!empty($f['type']))     { $where[] = 'vl.listing_type = ?'; $params[] = $f['type']; }
        if (!empty($f['search'])) {
            $where[] = '(vl.title LIKE ? OR s.full_name LIKE ? OR vl.username LIKE ?)';
            $s = '%' . addcslashes(str_value($f['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s; $params[] = $s; $params[] = $s;
        }

        $params[] = $limit;
        $params[] = $offset;

        $stmt = $this->db->prepare(
            "SELECT vl.*, s.full_name AS seller_name, b.full_name AS buyer_name,
                    s.kyc_status AS seller_kyc, s.tier AS seller_tier
             FROM vitrine_listings vl
             LEFT JOIN users s ON s.id = vl.seller_id
             LEFT JOIN users b ON b.id = vl.buyer_id
             WHERE " . implode(' AND ', $where) .
            " ORDER BY vl.created_at DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @param array<string, mixed> $f */
    public function adminCount(array $f = []): int
    {
        $where  = ['vl.deleted_at IS NULL'];
        $params = [];

        if (!empty($f['status']))   { $where[] = 'vl.status = ?';       $params[] = $f['status']; }
        if (!empty($f['category'])) { $where[] = 'vl.category = ?';     $params[] = $f['category']; }
        if (!empty($f['type']))     { $where[] = 'vl.listing_type = ?'; $params[] = $f['type']; }

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM vitrine_listings vl
             LEFT JOIN users s ON s.id = vl.seller_id
             WHERE " . implode(' AND ', $where)
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function adminStats(): object
    {
        $stmt = $this->db->prepare(
            "SELECT
                COUNT(*) AS total,
                SUM(status = 'pending')   AS pending,
                SUM(status = 'active')    AS active,
                SUM(status = 'awaiting_payment') AS awaiting_payment,
                SUM(status = 'in_escrow') AS in_escrow,
                SUM(status = 'disputed')  AS disputed,
                SUM(status = 'sold')      AS sold
             FROM vitrine_listings WHERE deleted_at IS NULL"
        );
        $stmt->execute();
        return $this->fetchObject($stmt) ?? new \stdClass();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Watchlist
    // ─────────────────────────────────────────────────────────────────────────

    public function isWatched(int $userId, int $listingId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM vitrine_watchlist WHERE user_id = ? AND listing_id = ? LIMIT 1"
        );
        $stmt->execute([$userId, $listingId]);
        return (bool) $stmt->fetchColumn();
    }

    public function addWatch(int $userId, int $listingId): bool
    {
        // FIX-R36-V7: INSERT IGNORE هر خطایی (FK، دادهٔ نامعتبر) را به هشدارِ ساکت
        // تنزل می‌داد و execute=true برمی‌گرداند — کاربر «افزوده شد» می‌دید ولی
        // ردیفی ثبت نمی‌شد. اکنون فقط کلید تکراری idempotent-success است.
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO vitrine_watchlist (user_id, listing_id, created_at) VALUES (?, ?, NOW())"
            );
            return $stmt->execute([$userId, $listingId]);
        } catch (\Throwable $e) {
            // فقط «کلید تکراری» موفقیتِ ایدمپوتنت است. چک SQLSTATE 23000 ممنوع —
            // همان 23000 برای FK/NOT NULL هم هست و دوباره همان باگ بلعیدن خطا را
            // برمی‌گرداند؛ معیار دقیق: errorInfo[1] == 1062 یا پیام Duplicate entry.
            return (int)($e->errorInfo[1] ?? 0) === 1062
                || str_contains($e->getMessage(), 'Duplicate entry');
        }
    }

    public function removeWatch(int $userId, int $listingId): bool
    {
        $stmt = $this->db->prepare(
            "DELETE FROM vitrine_watchlist WHERE user_id = ? AND listing_id = ?"
        );
        return $stmt->execute([$userId, $listingId]);
    }

    /** @return list<int> */
    public function getWatcherIds(int $listingId): array
    {
        $stmt = $this->db->prepare(
            "SELECT user_id FROM vitrine_watchlist WHERE listing_id = ?"
        );
        $stmt->execute([$listingId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function watchCount(int $listingId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM vitrine_watchlist WHERE listing_id = ?"
        );
        $stmt->execute([$listingId]);
        return (int) $stmt->fetchColumn();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // اعلان دسته (category alert)
    // ─────────────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    public function getCategoryAlertUsers(string $category, string $platform = ''): array
    {
        $where  = ['category = ?'];
        $params = [$category];
        if ($platform) {
            $where[]  = '(platform IS NULL OR platform = ? OR platform = "")';
            $params[] = $platform;
        }
        $stmt = $this->db->prepare(
            "SELECT DISTINCT user_id FROM vitrine_category_alerts WHERE " . implode(' AND ', $where)
        );
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // لیست‌های ثابت
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, string> */
    public function categories(): array
    {
        return [
            'page'    => 'پیج',
            'channel' => 'کانال',
            'group'   => 'گروه',
            'vps'     => 'سرور مجازی (VPS)',
            'vpn'     => 'فیلترشکن / VPN',
            'website' => 'سایت',
            'other'   => 'سایر',
        ];
    }

    /** @return array<string, string> */
    public function platforms(): array
    {
        return [
            ''          => 'همه پلتفرم‌ها',
            'telegram'  => 'تلگرام',
            'instagram' => 'اینستاگرام',
            'twitter'   => 'توییتر / X',
            'youtube'   => 'یوتیوب',
            'tiktok'    => 'تیک‌تاک',
            'rubika'    => 'روبیکا',
            'bale'      => 'بله',
            'eitaa'     => 'ایتا',
            'other'     => 'سایر',
        ];
    }

    /** @return array<string, string> */
    public function statuses(): array
    {
        return [
            self::STATUS_PENDING   => 'در انتظار تایید',
            self::STATUS_ACTIVE    => 'فعال',
            self::STATUS_AWAITING_PAYMENT => 'منتظر پرداخت خریدار',
            self::STATUS_IN_ESCROW => 'در حال انتقال',
            self::STATUS_DISPUTED  => 'اختلاف',
            self::STATUS_SOLD      => 'معامله تکمیل شد',
            self::STATUS_CANCELLED => 'لغو شده',
            self::STATUS_REJECTED  => 'رد شده',
            // وضعیت‌هایی که job های انقضا/استرداد می‌نویسند و برچسب نداشتند (در UI خام نمایش داده می‌شدند)
            'expired'        => 'منقضی شده',
            'refund_pending' => 'در حال استرداد وجه',
            'refunded'       => 'وجه مسترد شد',
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Null Safety Methods
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Get listing with null safety
     */
    public function getSafe(int $id): ?\stdClass
    {
        if ($id <= 0) {
            return null;
        }
        return $this->find($id);
    }

    /**
     * Check if listing exists
     */
    public function exists(int $listingId): bool
    {
        $result = $this->db->prepare(
            "SELECT 1 FROM vitrine_listings WHERE id = ? AND deleted_at IS NULL LIMIT 1"
        );
        $result->execute([$listingId]);
        return (bool) $result->fetchColumn();
    }

    /**
     * Get user disputes count for listing — از جدول یکپارچه‌ی disputes (ref_type = vitrine_listing)
     */
    public function getUserDisputesCount(int $listingId, int $userId): int
    {
        $result = $this->db->prepare(
            "SELECT COUNT(*) FROM disputes
             WHERE ref_type = 'vitrine_listing' AND ref_id = ?
               AND (user_id = ? OR target_user_id = ?)
               AND status NOT IN ('resolved','resolved_admin','resolved_for_executor','resolved_for_advertiser','closed')
             LIMIT 1"
        );
        $result->execute([$listingId, $userId, $userId]);
        return (int)$result->fetchColumn();
    }

    /**
     * Native query builder powered by Central Filterable Trait system.
     */
    /**
     * @param array<string, mixed> $filters
     * @return array{total: int, items: list<\stdClass>}
     */
    public function searchNative(string $q, array $filters, int $limit, int $offset, string $sortCol = 'created_at', string $sortDir = 'DESC'): array
    {
        $query = $this->db->table('vitrine_listings as vl')
            ->select('vl.*')
            ->whereNull('vl.deleted_at');

        if (!empty($q)) {
            $query = $this->applySearch($query, $q);
        }

        $query = $this->applyFilters($query, $filters);

        $allowedSortCols = ['created_at', 'price_usdt', 'member_count'];
        $sort = in_array($sortCol, $allowedSortCols, true) ? $sortCol : 'created_at';
        $dir = strtoupper((string)$sortDir) === 'ASC' ? 'ASC' : 'DESC';

        return [
            'total' => $query->count(),
            'items' => (clone $query)->orderBy("vl.{$sort}", $dir)->limit($limit)->offset($offset)->get()
        ];
    }
}
