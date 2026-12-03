<?php

declare(strict_types=1);

namespace App\Services\Withdrawal;

use Core\Database;
use App\Models\Withdrawal;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;

class WithdrawalQueryService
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


    private Withdrawal $model;

    private \Core\Database $db;
    private AppSettings $appSettings;

    public function __construct(
        \Core\Database $db,
        Withdrawal $model,
        AppSettings $appSettings
    ) {
        $this->db = $db;
        $this->model = $model;
        $this->appSettings = $appSettings;
    }

    /**
     * بررسی وجود درخواست برداشت معلق
     */
    public function hasPendingWithdrawal(int $userId, bool $forUpdate = false): bool
    {
        return $this->model->hasPendingWithdrawal($userId, $forUpdate);
    }

    /**
     * دریافت لیست درخواست‌های برداشت کاربر
     * FIX-S34-B14-F20: پارامترهای صفحه‌بندی اختیاری — امضای قدیمی (بدون صفحه‌بندی)
     * سازگار حفظ شد؛ کنترلر هاب کاربر حالا صفحه/تعداد رکورد می‌پاسد.
     */
    /** @return list<\stdClass> */
    public function getUserWithdrawals(int $userId, ?string $status = null, ?string $currency = null, ?int $limit = null, int $offset = 0): array
    {
        if ($limit === null) {
            return $this->model->getUserWithdrawals($userId);
        }
        return $this->model->getUserWithdrawals($userId, $status, $currency, $limit, $offset);
    }

    /**
     * FIX-S34-B14-F20: شمارش کل برداشت‌های کاربر برای صفحه‌بندی تاریخچه.
     */
    public function countUserWithdrawals(int $userId): int
    {
        return $this->model->countUserWithdrawals($userId);
    }

    /**
     * دریافت اطلاعات سقف‌های مالی برداشت کاربر
     */
    /** @return array<string, mixed> */
    public function getLimitsForUser(int $userId, string $currency): array
    {
        $currency = strtoupper((string)$currency);
        $currencyKey = strtolower((string)$currency);

        $defaultDailyLimit = $currency === 'USDT' ? '5000.00000000' : '50000000.0000';
$defaultWeeklyLimit = $currency === 'USDT' ? '25000.00000000' : '250000000.0000';
        $defaultMonthlyLimit = $currency === 'USDT' ? '100000.00000000' : '1000000000.0000';

        // Limits are intentionally read from system_settings/AppSettings so admins can
        // change them from the Settings panel instead of changing source code.
        $dailyLimit = $this->normalizePositiveMoney(
            $this->appSettings->get("withdrawal_daily_limit_{$currencyKey}", $defaultDailyLimit),
            $defaultDailyLimit
        );
        $weeklyLimit = $this->normalizePositiveMoney(
            $this->appSettings->get("withdrawal_weekly_limit_{$currencyKey}", $defaultWeeklyLimit),
            $defaultWeeklyLimit
        );
        $monthlyLimit = $this->normalizePositiveMoney(
            $this->appSettings->get("withdrawal_monthly_limit_{$currencyKey}", $defaultMonthlyLimit),
            $defaultMonthlyLimit
        );

        $userLimit = $this->toObject($this->db->selectOne(
            "SELECT daily_limit, monthly_limit FROM withdrawal_limits WHERE user_id = ? LIMIT 1",
            [$userId]
        ));
        if ($userLimit) {
            $dailyLimit = $this->normalizePositiveMoney($userLimit->daily_limit ?? null, $dailyLimit);
            $monthlyLimit = $this->normalizePositiveMoney($userLimit->monthly_limit ?? null, $monthlyLimit);
        }

        // 🛡️ FIX-X142 (D3 — راند 37): مزیت withdrawal_limit_bonus سطح کاربر —
        // پیش از این فقط نمایشی بود؛ اکنون واقعاً به سقف روزانه اضافه می‌شود.
        try {
            $wBonus = app(\App\Services\User\UserLevelQueryService::class)->getUserBonuses($userId)->withdrawal_limit_bonus ?? 0;
            // S4-L5 FIX (S33-B4 audit): مقایسه و جمع مبلغ با bccomp، نه cast به float
            if (is_numeric($wBonus) && bccomp((string)$wBonus, '0', 8) > 0) {
                $dailyLimit = bcadd((string)$dailyLimit, (string)$wBonus, 8);
            }
        } catch (\Throwable $wBonusError) {
            // بدون سطح/خرابی = سقف پایه بدون پاداش
        }

        $dailyRow = $this->toObject($this->db->selectOne(
            "SELECT COALESCE(SUM(amount), 0) AS used_today
             FROM withdrawals
             WHERE user_id = ? AND LOWER(currency) = ?
               AND status IN ('pending', 'processing', 'completed')
               AND created_at >= DATE(NOW())",
            [$userId, $currencyKey]
        ));
        $usedToday = (string)($dailyRow->used_today ?? '0');

        $weeklyRow = $this->toObject($this->db->selectOne(
            "SELECT COALESCE(SUM(amount), 0) AS used_week
             FROM withdrawals
             WHERE user_id = ? AND LOWER(currency) = ?
               AND status IN ('pending', 'processing', 'completed')
               AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)",
            [$userId, $currencyKey]
        ));
        $usedWeek = (string)($weeklyRow->used_week ?? '0');

        $monthlyRow = $this->toObject($this->db->selectOne(
            "SELECT COALESCE(SUM(amount), 0) AS used_month
             FROM withdrawals
             WHERE user_id = ? AND LOWER(currency) = ?
               AND status IN ('pending', 'processing', 'completed')
               AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)",
            [$userId, $currencyKey]
        ));
        $usedMonth = (string)($monthlyRow->used_month ?? '0');

        $remainingDaily = $this->remainingLimit($dailyLimit, $usedToday);
        $remainingWeekly = $this->remainingLimit($weeklyLimit, $usedWeek);
        $remainingMonthly = $this->remainingLimit($monthlyLimit, $usedMonth);

        // FIX-S34-B14-F17 (گزارش بخش ۱۴): قرارداد DTO با مصرف JS هم‌تراز می‌شود —
        // فرانت انتظار min_amount/max_amount/profile_label/daily_count را دارد که
        // قبلاً در خروجی وجود نداشتند (min/max به fallback می‌رفتند و مبلغِ
        // used_today به شکل شمارنده نشان داده می‌شد). کلیدهای قبلی حفظ شده‌اند
        // (Backward-compatible)؛ برچسب سطح فعلاً تک‌سطحی رسمی است.
        $minWithdrawal = str_value($this->appSettings->get(
            $currency === 'USDT' ? 'min_withdrawal_usdt' : 'min_withdrawal_irt',
            $currency === 'USDT' ? '10' : '50000'
        ));
        $dailyCountRow = $this->toObject($this->db->selectOne(
            "SELECT COUNT(*) AS daily_count
             FROM withdrawals
             WHERE user_id = ? AND LOWER(currency) = ?
               AND status IN ('pending', 'processing', 'completed')
               AND created_at >= DATE(NOW())",
            [$userId, $currencyKey]
        ));

        return [
            'daily_limit'             => $dailyLimit,
            'weekly_limit'            => $weeklyLimit,
            'monthly_limit'           => $monthlyLimit,
            'used_today'              => $usedToday,
            'used_week'               => $usedWeek,
            'used_month'              => $usedMonth,
            'remaining_limit'         => $remainingDaily, // Backward-compatible alias for daily remaining.
            'remaining_daily_limit'   => $remainingDaily,
            'remaining_weekly_limit'  => $remainingWeekly,
            'remaining_monthly_limit' => $remainingMonthly,
            // FIX-S34-B14-F17: کلیدهای قراردادی فرم/JS
            'currency'                => $currencyKey,
            'min_amount'              => $minWithdrawal,
            'max_amount'              => $remainingDaily,
            'profile_label'           => 'استاندارد',
            'daily_count'             => (int)($dailyCountRow->daily_count ?? 0),
        ];
    }

    private function normalizePositiveMoney(mixed $value, string $fallback): string
    {
        $value = is_scalar($value) ? trim((string)$value) : '';

        if ($value === '' || !is_numeric($value) || bccomp($value, '0', 8) <= 0) {
            return $fallback;
        }

        return $value;
    }

    private function remainingLimit(string $limit, string $used): string
    {
        $remaining = \Core\ValueObjects\Money::fromString($limit)
            ->subtract(\Core\ValueObjects\Money::fromString($used))
            ->getAmount();

        if (\Core\ValueObjects\Money::fromString('0')->isGreaterThan(\Core\ValueObjects\Money::fromString($remaining))) {
            return '0';
        }

        return $remaining;
    }

    public function findById(int $withdrawalId): ?\stdClass
    {
        $w = $this->toObject($this->model->find($withdrawalId));
        return $w;
    }

    /** @return list<\stdClass> */
    /** 🛡️ FIX-PS-C2
     *
     * @return list<\stdClass>
     */
    public function getPendingWithdrawals(int $limit = 50, int $offset = 0): array
    {
        return $this->model->getPendingWithdrawals($limit, $offset);
    }

    public function countPendingWithdrawals(): int
    {
        return $this->model->countPendingWithdrawals();
    }

    /** @return list<\stdClass> */
    public function getAll(?string $status = null, ?string $currency = null, int $limit = 50, int $offset = 0): array
    {
        return $this->model->getAll($status, $currency, $limit, $offset);
    }

    public function countAll(?string $status = null, ?string $currency = null): int
    {
        return $this->model->countAll($status, $currency);
    }

    /** @return array<string, mixed> */
    public function getSummaryStats(): array
    {
        return $this->model->getSummaryStats();
    }

    /**
     * FIX-X183 (راند ۴۷): شمارندهٔ صف SLA برداشت — چند درخواستِ در انتظار،
     * وعدهٔ پردازش مُهرشده دارند و چند مورد از وعدهٔ خود گذشته‌اند.
     * مصرف‌کننده: نوار شمارندهٔ صف ادمین (views/admin/withdrawals/index.php).
     * الگو: KYCQueryService::getSlaCounters (FIX-X167).
     *
     * @return array{promised: int, breached: int}
     */
    public function getSlaCounters(): array
    {
        $row = $this->db->fetch(
            "SELECT COUNT(*) AS promised,
                    COALESCE(SUM(CASE WHEN sla_promised_at + INTERVAL sla_promised_minutes MINUTE < NOW()
                                      THEN 1 ELSE 0 END), 0) AS breached
             FROM withdrawals
             WHERE status IN ('pending', 'processing')
               AND sla_promised_minutes IS NOT NULL AND sla_promised_minutes > 0
               AND sla_promised_at IS NOT NULL"
        );

        $row = $this->toObject($row);

        return [
            'promised' => (int)($row->promised ?? 0),
            'breached' => (int)($row->breached ?? 0),
        ];
    }
}