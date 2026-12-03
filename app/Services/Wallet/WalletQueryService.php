<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\Wallet;
use App\Models\Transaction;
use App\Services\Settings\AppSettings;
use Core\Database;

class WalletQueryService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }


    private Wallet $walletModel;
    private Transaction $transactionModel;
    private \App\Models\TransactionQuery $transactionQuery;
    private AppSettings $appSettings;
    private Database $db;

    public function __construct(
        Database $db,
        Wallet $walletModel,
        Transaction $transactionModel,
        \App\Models\TransactionQuery $transactionQuery,
        AppSettings $appSettings
    ) {
        $this->db = $db;
        $this->walletModel = $walletModel;
        $this->transactionModel = $transactionModel;
        $this->transactionQuery = $transactionQuery;
        $this->appSettings = $appSettings;
    }

    public function getOrCreateWallet(int $userId): ?\stdClass
    {
        $sql = "INSERT IGNORE INTO wallets (user_id, created_at, updated_at)
                VALUES (:user_id, NOW(), NOW())";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        return $this->walletModel->findByUserId($userId);
    }

    /** @return array<string, string|null> */
    public function getWalletBalances(int $userId): array
    {
        $wallet = $this->getOrCreateWallet($userId);
        if (!$wallet) {
            return [];
        }

        $irtBalance = (string)($wallet->balance_irt ?? '0');
        $irtLocked = (string)($wallet->locked_irt ?? '0');
        // S4-L3 FIX (S33-B4 audit): قرارداد کیف پول: هنگام hold، هم‌زمان
        // balance -= amount و locked += amount می‌شود؛ یعنی balance از قبل
        // locked را کسر کرده است. کسر مجدد locked اینجا، available را کمتر از
        // واقعیت نشان می‌داد (available = balance).
        $irtAvailable = $irtBalance;

        $usdtBalance = (string)($wallet->balance_usdt ?? '0');
        $usdtLocked = (string)($wallet->locked_usdt ?? '0');
        // S4-L3 FIX: همان استدلال قرارداد hold برای USDT.
        $usdtAvailable = $usdtBalance;

        return [
            'irt_balance'        => $irtBalance,
            'irt_locked'         => $irtLocked,
            'irt_available'      => $irtAvailable,
            'usdt_balance'       => $usdtBalance,
            'usdt_locked'        => $usdtLocked,
            'usdt_available'     => $usdtAvailable,
            'last_withdrawal_at' => isset($wallet->last_withdrawal_at) ? str_value($wallet->last_withdrawal_at) : null,
        ];
    }

    public function getBalance(int $userId, string $currency = 'irt'): string
    {
        return $this->walletModel->getBalance($userId, $currency);
    }

    public function getBalanceForUpdate(int $userId, string $currency = 'irt'): string
    {
        return $this->walletModel->getBalanceForUpdate($userId, $currency);
    }

    public function isWalletFrozen(int $userId): bool
    {
        $wallet = $this->walletModel->findByUserId($userId);
        return $wallet ? (bool)($wallet->is_frozen ?? 0) : false;
    }

    /** @return array<string, mixed> */
    public function canWithdraw(int $userId, string $amount, string $currency = 'irt'): array
    {
        $result = ['can_withdraw' => false, 'message' => ''];
        // S4-L9 FIX (S33-B4 audit): یک‌بار normalize می‌شود تا مقایسهٔ بعدی
        // min_withdraw (که قبلاً case-sensitive بود) با همان نسخهٔ نرمال‌شده انجام گیرد.
        $currency = strtolower(trim((string)$currency));
        // FIX-R36-W3 (F-A6a-07): dead local $scale removed (computed, never used).

        $balance = $this->db->inTransaction()
            ? $this->walletModel->getBalanceForUpdate($userId, $currency)
            : $this->walletModel->getBalance($userId, $currency);

        $curLabel = $currency === 'usdt' ? 'USDT' : 'IRT';
        // FIX-M12-03 (گزارش ماژول ۱۲): مقایسه‌ها ارز-آگاه — قبلاً fromString بدون currency
        // بود و USDT در scale ۴ مقایسه می‌شد (ریزمقدار ۵ تا ۸ رقم صفر تلقی و برداشتِ
        // معتبر رد می‌شد یا برعکس).
        if (\Core\ValueObjects\Money::fromString((string)($amount), $curLabel)->isGreaterThan(\Core\ValueObjects\Money::fromString((string)($balance), $curLabel))) {
            $result['message'] = 'موجودی کافی نیست';
            return $result;
        }

        if (!$this->walletModel->canWithdrawToday($userId)) {
            $result['message'] = 'شما امروز یکبار برداشت کرده‌اید';
            return $result;
        }

        // FIX-R36-W3 (F-A6a-07): read the same keys the withdrawal guard and the validator
        // enforce (min_withdrawal_irt / min_withdrawal_usdt, defaults 50000 / 10). The old keys
        // (min_withdraw_irt default 10000 / min_withdraw_usdt default 5) were a second source of
        // truth that told users 10,000 IRT sufficed while the guard rejected below 50,000.
        $minWithdrawal = ($currency === 'usdt')
            ? str_value($this->appSettings->get('min_withdrawal_usdt', '10'))
            : str_value($this->appSettings->get('min_withdrawal_irt', '50000'));

        if (\Core\ValueObjects\Money::fromString((string)($minWithdrawal), $curLabel)->isGreaterThan(\Core\ValueObjects\Money::fromString((string)($amount), $curLabel))) {
            $formattedMin = \Core\ValueObjects\Money::of((string)$minWithdrawal, $curLabel)->format();
            $result['message'] = "حداقل مبلغ برداشت {$formattedMin} است";
            return $result;
        }

        $result['can_withdraw'] = true;
        return $result;
    }

    public function getWalletSummary(int $userId): \stdClass
    {
        $wallet = $this->getOrCreateWallet($userId);
        $stats  = $this->transactionQuery->getUserStats($userId);

        // FIX-M12-03: جمع totals ارز-آگاه (قبلاً USDT در scale ۴ جمع می‌شد)
        $totalIrt = \Core\ValueObjects\Money::fromString((string)((string)($wallet->balance_irt ?? '0')), 'IRT')->add(\Core\ValueObjects\Money::fromString((string)((string)($wallet->locked_irt ?? '0')), 'IRT'))->getAmount();
        $totalUsdt = \Core\ValueObjects\Money::fromString((string)((string)($wallet->balance_usdt ?? '0')), 'USDT')->add(\Core\ValueObjects\Money::fromString((string)((string)($wallet->locked_usdt ?? '0')), 'USDT'))->getAmount();

        return (object)[
            'balance_irt'        => (string)($wallet->balance_irt ?? '0'),
            'balance_usdt'       => (string)($wallet->balance_usdt ?? '0'),
            'locked_irt'         => (string)($wallet->locked_irt ?? '0'),
            'locked_usdt'        => (string)($wallet->locked_usdt ?? '0'),
            'total_irt'          => $totalIrt,
            'total_usdt'         => $totalUsdt,
            'is_frozen'          => (bool)($wallet->is_frozen ?? 0),
            'last_withdrawal_at' => $wallet?->last_withdrawal_at,
            'can_withdraw_today' => $this->walletModel->canWithdrawToday($userId),
            'stats'              => $stats,
        ];
    }

    /** آیا کاربر امروز حق برداشت جدید دارد؟ (FIX #6 — روزی یک برداشت) */
    public function canWithdrawToday(int $userId): bool
    {
        return $this->walletModel->canWithdrawToday($userId);
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<\stdClass>
     */
    public function getUserTransactions(int $userId, int $limit, int $offset, array $filters = []): array
    {
        $type = $filters['type'] ?? null;
        $currency = $filters['currency'] ?? null;
        return $this->transactionModel->getUserTransactions($userId, $type === null ? null : str_value($type), $currency === null ? null : str_value($currency), $limit, $offset);
    }

    /** @param array<string, mixed> $filters */
    public function countUserTransactions(int $userId, array $filters = []): int
    {
        $type = $filters['type'] ?? null;
        $currency = $filters['currency'] ?? null;
        return $this->transactionModel->countUserTransactions($userId, $type === null ? null : str_value($type), $currency === null ? null : str_value($currency));
    }

    /**
     * @param array<string, string>|null $orderBy
     * @return list<\stdClass>
     */
    public function getAllTransactions(?string $status = null, ?string $type = null, ?string $currency = null, int $limit = 50, int $offset = 0, ?array $orderBy = null): array
    {
        // FIX-R16B (ITEM 7): passthrough مرتب‌سازی whitelist‌شدهٔ ادمین (پیش‌فرض = ترتیب فعلی)
        return $this->transactionModel->getAll($status, $type, $currency, $limit, $offset, $orderBy);
    }

    public function countAllTransactions(?string $status = null, ?string $type = null, ?string $currency = null): int
    {
        return $this->transactionModel->countAll($status, $type, $currency);
    }

    public function findTransactionById(int $id): ?\stdClass
    {
        $tx = $this->toObject($this->transactionModel->find($id));
        if (!$tx) { return null; }
        return $tx;
    }

    /** @return list<\stdClass> */
    public function quickSearchTransactions(string $term, ?int $userId = null, int $limit = 5): array
    {
        $filters = [];
        if ($userId !== null) {
            $filters['user_id'] = $userId;
        }
        $res = $this->transactionModel->searchNative($term, $filters, $limit, 0);
        return $res['items'];
    }
}
