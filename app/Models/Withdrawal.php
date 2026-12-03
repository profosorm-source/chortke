<?php

namespace App\Models;

use Core\Model;
use App\Traits\Filterable;

class Withdrawal extends Model
{
    use Filterable;

    protected static string $table = 'withdrawals';
    protected static array $searchable = ['w.tracking_code'];

    /**
     * FIX-18O (P2): whitelist ستون‌های واقعی withdrawals (شمای زنده:
     * 2026_06_10_0008_extended_financial.sql + ALTERهای 2026_08_09_0001 /
     * 2026_09_04_0003). ستون id عمداً نیست.
     *
     * FIX-R20-C2: ستون‌های ادمینی status / processed_by / processed_at /
     * admin_note / rejection_reason از سطح mass-assignment خارج شدند — تغییر
     * وضعیت فقط از طریق نویسندهٔ اختصاصیِ دارای گارد گذار updateStatus()
     * (FOR UPDATE + validTransitions) یا SQL صریحِ سرویس‌ها نوشته می‌شود.
     * state اولیهٔ 'pending' توسط خود createWithdrawal() مهر می‌شود، نه ورودیِ
     * فراخوان.
     *
     * FIX-R36-W2 (F-A1-04): نویسندهٔ موازیِ بی‌گارد applyAdminDecision()
     * (+ ADMIN_DECISION_COLUMNS) حذف شد — اثبات مرده‌بودن: grep کل مخزن صرفاً
     * تعریف را در همین فایل و اشارۀ تاریخی FIXES-SUMMARY.md پیدا می‌کند؛ صفر
     * call-site در app/ و tests/ (نویسنده‌های زنده: WithdrawalAdminService از
     * طریق updateStatus با گارد گذار + lock+check — اصلاح بین-ایجنتیِ رجیستر
     * خط ۸۸). مالکیت این فایل: ایجنت W2-A موج رفع ۲.
     */
    protected array $fillable = [
        'user_id', 'transaction_id', 'amount', 'currency',
        'wallet_address', 'crypto_network',
        'sla_promised_minutes', 'sla_promised_at',
        'card_id', 'method', 'fee', 'final_amount',
        'tracking_code', 'created_at', 'updated_at',
        // FIX-S34-B14-F12 (گزارش بخش ۱۴): توضیح اختیاری کاربر — بدون این،
        // filterFillable ستون جدید را دور می‌ریخت و persist صورت نمی‌گرفت.
        'user_description',
    ];

    /** @var array<string, array{string, string}> */
    protected static array $filterable = [
        'status' => ['w.status', '='],
        'currency' => ['w.currency', '='],
        'user_id' => ['w.user_id', '='],
    ];

    /**
     * ایجاد درخواست برداشت
     * ایجاد رکورد جدید
     */
    /** @param array<string, mixed> $data */
    public function createWithdrawal(array $data): ?\stdClass
    {
        $now = \date('Y-m-d H:i:s');
        $data['created_at'] = $data['created_at'] ?? $now;
        $data['updated_at'] = $data['updated_at'] ?? $now;

        // FIX-R20-C2: 'status' admin-owned است و دیگر در $fillable نیست؛ مسیر
        // ایجاد فقط حق مهرِ state اولیهٔ 'pending' را دارد (الگوی merge-back
        // بعد از filterFillable — مثل User::createWithSystemColumns). هر status
        // فرستاده‌شدهٔ فراخوان دور ریخته می‌شود.
        $data = $this->filterFillable($data);
        $data['status'] = 'pending';

        $idOrBool = $this->db->table(static::$table)->insert($data);
        $idOrBool = $idOrBool === false ? false : (int)$idOrBool;

        if (\is_int($idOrBool) && $idOrBool > 0) {
            return $this->find((int)$idOrBool);
        }
        return null;
    }

    /**
     * قفل کردن رکورد برداشت برای جلوگیری از تداخل تراکنش‌ها (Pessimistic Locking)
     */
    public function lockForUpdate(int $id): ?\stdClass
    {
        if (!$this->db->inTransaction()) {
            throw new \RuntimeException('Withdrawal::lockForUpdate() requires an active transaction.');
        }

        $stmt = $this->db->prepare("SELECT * FROM `" . static::$table . "` WHERE id = ? FOR UPDATE");
        $stmt->execute([$id]);
        return $this->fetchObject($stmt);
    }

    /** @return array<string, mixed> */
    public function getSummaryStats(): array
    {
        // FIX-CYB (بچ تومان): جمعِ پرداخت‌شده per-currency شد — جمع تختِ
        // total_amount تومان+تتر را با هم می‌افکند و با لیبل «تومان» نمایش
        // داده می‌شد. کلید legacy total_amount برای سازگاری نگه داشته شد
        // (مقدار irt) ولی مصرف‌کنندهٔ زنده فقط ویوی ادمین است که اکنون
        // هر دو کلید تفکیک‌شده را می‌خواند.
        $sql = "SELECT
            SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN status='rejected' THEN 1 ELSE 0 END) AS rejected,
            COALESCE(SUM(CASE WHEN status='completed' AND currency='irt' THEN amount ELSE 0 END),0) AS total_amount_irt,
            COALESCE(SUM(CASE WHEN status='completed' AND currency='usdt' THEN amount ELSE 0 END),0) AS total_amount_usdt
        FROM " . static::$table;
        $stmt = $this->db->prepare($sql);
        $stmt->execute();
        $row = $this->fetchAssoc($stmt);
        if ($row) {
            // کلید legacy = مبلغ تومانی (سازگاری با مصرف‌کننده‌های احتمالی بیرونی)
            $row['total_amount'] = $row['total_amount_irt'] ?? 0;
            return $row;
        }
        return ['pending'=>0,'completed'=>0,'rejected'=>0,'total_amount'=>0,'total_amount_irt'=>0,'total_amount_usdt'=>0];
    }

    /**
     * دریافت درخواست‌های برداشت کاربر
     */
    /** @return list<\stdClass> */
    public function getUserWithdrawals(
        int $userId,
        ?string $status = null,
        ?string $currency = null,
        int $limit = 50,
        int $offset = 0
    ): array {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "SELECT w.*, c.card_number, c.bank_name
                FROM `" . static::$table . "` w
                LEFT JOIN bank_cards c ON w.card_id = c.id
                WHERE w.user_id = :user_id";

        $params = ['user_id' => $userId];

        if ($status) {
            $sql .= " AND w.status = :status";
            $params['status'] = $status;
        }

        if ($currency) {
            $sql .= " AND w.currency = :currency";
            $params['currency'] = $currency;
        }

        // FIX-S34-B14-F20: ترتیب ثابت — created_at تنها می‌تواند بین صفحاتِ
        // صفحه‌بندی ردیف تکراری/گم‌شده بدهد (تسطیر created_at)؛ id DESC تسطیر شد.
        $sql .= " ORDER BY w.created_at DESC, w.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ((array)$params as $key => $val) {
            $stmt->bindValue(':' . \ltrim($key, ':'), $val);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * FIX-S34-B14-F20 (گزارش بخش ۱۴): شمارش کل برداشت‌های کاربر برای صفحه‌بندی
     * تاریخچه — قبلاً تاریخچهٔ کاربر بدون مسیر صفحه‌بندی به سقف ۵۰ رکورد محدود بود
     * و رکوردهای قدیمی‌تر از صفحهٔ اول در UI قابل دسترسی نبودند.
     */
    public function countUserWithdrawals(int $userId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM `" . static::$table . "` WHERE user_id = :user_id"
        );
        $stmt->execute(['user_id' => $userId]);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    public function hasPendingWithdrawal(int $userId, bool $forUpdate = false): bool
    {
        $sql = "SELECT id
                FROM `" . static::$table . "`
                WHERE user_id = :user_id AND status IN ('pending', 'processing') LIMIT 1";
        if ($forUpdate && $this->db->inTransaction()) {
            $sql .= " FOR UPDATE";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['user_id' => $userId]);

        $result = $stmt->fetch(\PDO::FETCH_OBJ);
        return !empty($result);
    }

    public function hasPending(int $userId, bool $forUpdate = false): bool
    {
        return $this->hasPendingWithdrawal($userId, $forUpdate);
    }

    /**
     * بروزرسانی وضعیت
     * M43: Financial logic removed - TransactionService responsibility
     */
    public function updateStatus(
        int $id,
        string $status,
        ?string $rejectionReason = null,
        ?int $processedBy = null,
        ?string $transactionId = null
    ): bool {
        if (!$this->db->inTransaction()) {
            throw new \RuntimeException('Withdrawal::updateStatus() requires an active transaction.');
        }

        try {
            // H14 Fix (BUG-05): دریافت رکورد درخواست برداشت با قفل بدبینانه ردیفی جهت جلوگیری از تداخل ادمین‌ها (BUG-12)
            $withdrawal = $this->lockForUpdate($id);
            if (!$withdrawal) {
                return false;
            }
            
            // 2. Validate state transition
            $validTransitions = [
                'pending' => ['processing', 'completed', 'rejected', 'cancelled'],
                'processing' => ['completed', 'rejected', 'cancelled'],
                'completed' => [], // state terminal
                'rejected' => [], // state terminal
            ];
            
            $currentStatus = (string)($withdrawal->status ?? '');
            if (!isset($validTransitions[$currentStatus]) || 
                !\in_array($status, $validTransitions[$currentStatus], true)) {
                return false;
            }
            
            // M43: Service layer (WithdrawalAdminService / WithdrawalUserService) handles:
            // - Locked balance deduction on 'completed'
            // - Balance unlock on 'rejected'
            // - Transaction log creation
            // - Last withdrawal timestamp update
            // Model only updates withdrawal record
            
            // 5. Update withdrawal record
            $sql = "UPDATE `" . static::$table . "` SET status = :status, updated_at = NOW()";
            $params = ['id' => $id, 'status' => $status];
            
            if ($rejectionReason !== null) {
                $sql .= ", rejection_reason = :rejection_reason";
                $params['rejection_reason'] = $rejectionReason;
            }
            
            if ($processedBy !== null) {
                $sql .= ", processed_by = :processed_by, processed_at = NOW()";
                $params['processed_by'] = $processedBy;
            }
            
            if ($transactionId !== null) {
                $sql .= ", transaction_id = :transaction_id";
                $params['transaction_id'] = $transactionId;
            }
            
            $sql .= " WHERE id = :id";
            
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            
            return true;
            
        } catch (\Throwable $e) {
            throw $e;
        }
    }

    /**
     * دریافت درخواست‌های در انتظار (برای ادمین)
     */
    /** @return list<\stdClass> */
    public function getPendingWithdrawals(int $limit = 50, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "SELECT w.*, u.full_name, u.email, c.card_number, c.bank_name, c.sheba
                FROM `" . static::$table . "` w
                LEFT JOIN users u ON w.user_id = u.id
                LEFT JOIN bank_cards c ON w.card_id = c.id
                WHERE w.status = 'pending'
                ORDER BY w.created_at ASC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * شمارش درخواست‌های در انتظار
     */
    public function countPendingWithdrawals(): int
    {
        $sql = "SELECT COUNT(*) as count FROM `" . static::$table . "` WHERE status = 'pending'";
        $stmt = $this->db->prepare($sql);
        $stmt->execute();

        $result = $this->fetchObject($stmt);
        return (int)($result->count ?? 0);
    }

    /**
     * دریافت تمام درخواست‌ها (برای ادمین)
     */
    /** @return list<\stdClass> */
    public function getAll(?string $status = null, ?string $currency = null, int $limit = 50, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "SELECT w.*, u.full_name, u.email, c.card_number, c.bank_name
                FROM `" . static::$table . "` w
                LEFT JOIN users u ON w.user_id = u.id
                LEFT JOIN bank_cards c ON w.card_id = c.id
                WHERE 1=1";

        $params = [];

        if ($status) {
            $sql .= " AND w.status = :status";
            $params['status'] = $status;
        }

        if ($currency) {
            $sql .= " AND w.currency = :currency";
            $params['currency'] = $currency;
        }

        $sql .= " ORDER BY w.created_at DESC LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ((array)$params as $key => $val) {
            $stmt->bindValue(':' . \ltrim($key, ':'), $val);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * شمارش کل درخواست‌ها
     */
    public function countAll(?string $status = null, ?string $currency = null): int
    {
        $sql = "SELECT COUNT(*) as count FROM `" . static::$table . "` WHERE 1=1";
        $params = [];

        if ($status) {
            $sql .= " AND status = :status";
            $params['status'] = $status;
        }

        if ($currency) {
            $sql .= " AND currency = :currency";
            $params['currency'] = $currency;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $result = $this->fetchObject($stmt);
        return (int)($result->count ?? 0);
    }

    /**
     * Advanced dynamic filter engine backed by central Filterable architecture.
     */
    /** @param array<string, mixed> $filters */
    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int}
     */
    public function searchNative(string $q, array $filters, int $limit, int $offset, string $sortDir = 'DESC'): array
    {
        $query = $this->db->table('withdrawals as w')
            ->select('w.*', 'u.full_name as user_name', 'u.email as user_email', 'c.card_number', 'c.bank_name')
            ->leftJoin('users as u', 'u.id', '=', 'w.user_id')
            ->leftJoin('bank_cards as c', 'c.id', '=', 'w.card_id');

        if (!empty($q)) {
            $query = $this->applySearch($query, $q);
        }

        $query = $this->applyFilters($query, $filters);

        $dir = strtoupper((string)$sortDir) === 'ASC' ? 'ASC' : 'DESC';

        return [
            'total' => $query->count(),
            'items' => (clone $query)->orderBy('w.created_at', $dir)->limit($limit)->offset($offset)->get()
        ];
    }
}