<?php

declare(strict_types=1);

namespace App\Models;

use Core\Database;

/**
 * TransactionQuery (CQRS - Read Model)
 *
 * بر اساس الگوی CQRS، تمام عملیات‌های سنگین خواندن (Read/Query) از جمله گزارش‌گیری‌ها
 * و ساخت داشبوردها به این کلاس منتقل شده‌اند.
 * این کار به ما اجازه می‌دهد در آینده این کلاس را به یک دیتابیس Replica متصل کنیم،
 * تا هنگام گزارش‌گیری سنگین، هسته‌ی اصلی (Master DB) قفل نشود.
 */
class TransactionQuery
{
    private Database $db;
    private string $table = 'transactions';

    public function __construct(Database $db) {
        // در مقیاس‌های بزرگتر می‌توانیم اینجا یک کلاینت DB جداگانه (Read Replica) به جای Master تزریق کنیم
        $this->db = $db;
    }

    /** @return list<array<string, mixed>> */
    private function fetchAssocList(\PDOStatement $statement): array
    {
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        return array_values($rows);
    }

    private function fetchObject(\PDOStatement $statement): ?\stdClass
    {
        $row = $statement->fetch(\PDO::FETCH_OBJ);
        return $row instanceof \stdClass ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function getRecentByUserId(int $userId, int $limit = 100): array
    {
        $stmt = $this->db->query(
            "SELECT id, type, amount, status, created_at FROM {$this->table} WHERE user_id = ? ORDER BY created_at DESC LIMIT ?",
            [$userId, $limit]
        );
        return $this->fetchAssocList($stmt);
    }

    public function findByTransactionId(string $transactionId): ?\stdClass
    {
        $sql = "SELECT * FROM {$this->table} WHERE transaction_id = :transaction_id LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['transaction_id' => $transactionId]);
        return $this->fetchObject($stmt);
    }

    public function getUserStats(int $userId): object
    {
        $sql = "
            SELECT
                currency,
                SUM(CASE WHEN type = 'deposit' AND status = 'completed' THEN amount ELSE 0 END) as total_deposits,
                SUM(CASE WHEN type = 'withdraw' AND status = 'completed' THEN amount ELSE 0 END) as total_withdrawals,
                COUNT(CASE WHEN type = 'deposit' THEN 1 END) as deposit_count,
                COUNT(CASE WHEN type = 'withdraw' THEN 1 END) as withdrawal_count
            FROM {$this->table}
            WHERE user_id = :user_id
            GROUP BY currency
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        $results = $stmt->fetchAll(\PDO::FETCH_OBJ);

        $stats = (object)[
            'irt'  => (object)['total_deposits' => 0, 'total_withdrawals' => 0, 'deposit_count' => 0, 'withdrawal_count' => 0],
            'usdt' => (object)['total_deposits' => 0, 'total_withdrawals' => 0, 'deposit_count' => 0, 'withdrawal_count' => 0],
        ];

        foreach ($results as $result) {
            $cur = (string)($result->currency ?? '');
            if ($cur !== '') {
                $stats->{$cur} = $result;
            }
        }
        return $stats;
    }

    /** @return array<string, mixed> */
    public function getFinancialStats(string $currency = 'irt'): array
    {
        // Materialized View: خواندن نتیجه از جدول از پیش محاسبه‌شده
        $row = $this->db->fetch("SELECT * FROM mv_dashboard_stats WHERE currency = ?", [$currency]);

        if (!$row) {
            // اگر هنوز محاسبه نشده، مقدار پیش‌فرض برگردانده شود (یا در لحظه یکبار محاسبه شود)
            $this->refreshMaterializedView();
            $row = $this->db->fetch("SELECT * FROM mv_dashboard_stats WHERE currency = ?", [$currency]);
            if (!$row) return []; // Fallback
        }

        // FIX-R36-W3 (F-A1-07): جمع‌های پولی دیگر به float تبدیل نمی‌شوند — قبلاً
        // total_*/today_*/revenue/arpu/net_flow با (float) نرمال می‌شدند و بالای
        // 2^53 واحد خرد precision را از دست می‌دادند (و خروجی ادمین را به مقدار
        // تقریبی عادی می‌کرد). ستون‌های DECIMAL از PDO به‌صورت رشتهٔ decimal دقیق
        // می‌آیند؛ همان رشته‌ها برگردانده می‌شوند (فقط شمارنده‌ها int می‌مانند).
        // مصرف‌کننده‌های فعلی (AnalyticsService::getTransactionMetrics، فرمت‌کننده‌های
        // ویو با number_format/fa_number) با رشتهٔ عددی سازگارند.
        return [
            'currency' => $currency,
            'total_deposits' => str_value($row->total_deposits ?? '0'),
            'total_withdrawals' => str_value($row->total_withdrawals ?? '0'),
            'today_deposits' => str_value($row->today_deposits ?? '0'),
            'today_withdrawals' => str_value($row->today_withdrawals ?? '0'),
            'pending_transactions' => (int)$row->pending_transactions,
            'site_revenue' => str_value($row->site_revenue ?? '0'),
            'today_revenue' => str_value($row->today_revenue ?? '0'),
            'weekly_revenue' => str_value($row->weekly_revenue ?? '0'),
            'monthly_revenue' => str_value($row->monthly_revenue ?? '0'),
            'total_transactions' => (int)$row->total_transactions,
            'active_users' => (int)$row->active_users,
            'arpu' => $row->active_users > 0 ? bcdiv((string)$row->monthly_revenue, (string)$row->active_users, strtolower((string)$currency) === 'usdt' ? 8 : 4) : '0',
            // FIX-M12-03 (گزارش ماژول ۱۲): net_flow هم ارز-آگاه — قبلاً تفاضل USDT در
            // scale پیش‌فرض IRT (۴ رقم) قطع می‌شد.
            'net_flow' => \Core\ValueObjects\Money::fromString((string)$row->total_deposits, strtolower((string)$currency) === 'usdt' ? 'USDT' : 'IRT')
                ->subtract(\Core\ValueObjects\Money::fromString((string)$row->total_withdrawals, strtolower((string)$currency) === 'usdt' ? 'USDT' : 'IRT'))
                ->getAmount(),
            'last_updated' => $row->updated_at
        ];
    }

    /**
     * H-04 (گزارش بخش ۳۲): شمارنده‌های واقعی تراکنش به تفکیک ارز.
     * mv_dashboard_stats فقط total_transactions (شمار کل) دارد؛
     * deposit_count/withdrawal_count/payment_count قبلاً از کلیدهای ناموجودِ
     * mv خوانده می‌شدند و همیشه ۰ بودند. اینجا با یک کوئریِ کارآمد از جدول
     * زنده transactions شمرده می‌شوند (هم‌تعریف با getPeriodFinancialTotals:
     * فقط status = 'completed').
     *
     * قرارداد خطا: در شکست DB استثنا می‌پرتابد (خودِ این کلاس read-model خام
     * است) — مصرف‌کننده (AnalyticsService::getTransactionMetrics) آن را با
     * sentinel «منبع در دسترس نیست» مدیریت می‌کند تا مقدار خطا کش نشود (M-03).
     *
     * @return array{deposit_count: int, withdrawal_count: int, payment_count: int, payment_amount: string}
     */
    public function getTransactionCounts(string $currency = 'irt'): array
    {
        $row = $this->db->fetch("
            SELECT
                COUNT(CASE WHEN type = 'deposit' AND status = 'completed' THEN 1 END) AS deposit_count,
                COUNT(CASE WHEN type = 'withdraw' AND status = 'completed' THEN 1 END) AS withdrawal_count,
                COUNT(CASE WHEN type = 'payment' AND status = 'completed' THEN 1 END) AS payment_count,
                COALESCE(SUM(CASE WHEN type = 'payment' AND status = 'completed' THEN amount END), 0) AS payment_amount
            FROM {$this->table}
            WHERE currency = ?
        ", [$currency]);

        if (!$row) {
            return ['deposit_count' => 0, 'withdrawal_count' => 0, 'payment_count' => 0, 'payment_amount' => '0'];
        }

        return [
            'deposit_count' => (int)($row->deposit_count ?? 0),
            'withdrawal_count' => (int)($row->withdrawal_count ?? 0),
            'payment_count' => (int)($row->payment_count ?? 0),
            'payment_amount' => (string)($row->payment_amount ?? '0'),
        ];
    }

    /**
     * FIX-M12-13 (گزارش ماژول ۱۲): مجموع‌های واقعی «دوره‌ای» — قبلاً هر چهار
     * گزینهٔ day/week/month/year فقط active state را عوض می‌کردند و cards همیشه
     * all-time IRT از mv بودند. اکنون مرز زمانی واقعی دوره اعمال می‌شود.
     *
     * @return array<string, mixed>
     */
    public function getPeriodFinancialTotals(string $period, ?string $currency = 'irt'): array
    {
        $days = match ($period) {
            'day' => 1,
            'week' => 7,
            'year' => 365,
            default => 30,
        };
        // S32-4b (بازبینی مالی مستقل):
        //   ۱) فیلتر ارز — جمع‌های این متد در ویو «تومان (IRT)» برچسب می‌خورند
        //      ولی قبلاً IRT و USDT با هم جمع می‌شدند. currency=null = بدون فیلتر
        //      (سازگاری با فراخوان‌های ارز-آگاه آینده).
        //   ۲) کارمزدهای واقعاً نوشته‌شده: platform_fee (برداشت) و
        //      escrow_dispute_platform_fee (داور) به فهرست legacy اضافه شدند.
        $currencyWhere = $currency !== null ? ' AND currency = ?' : '';
        $params = $currency !== null ? [$currency] : [];
        $row = $this->db->fetch("
            SELECT
                COUNT(CASE WHEN type = 'deposit' AND status = 'completed' THEN 1 END) as dep_count,
                COALESCE(SUM(CASE WHEN type = 'deposit' AND status = 'completed' THEN amount END), 0) as dep_amount,
                COUNT(CASE WHEN type = 'withdraw' AND status = 'completed' THEN 1 END) as with_count,
                COALESCE(SUM(CASE WHEN type = 'withdraw' AND status = 'completed' THEN amount END), 0) as with_amount,
                COUNT(CASE WHEN type = 'payment' AND status = 'completed' THEN 1 END) as pay_count,
                COALESCE(SUM(CASE WHEN type = 'payment' AND status = 'completed' THEN amount END), 0) as pay_amount,
                COALESCE(SUM(CASE WHEN type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee') AND status = 'completed' THEN amount END), 0) as platform_fee
            FROM {$this->table}
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$days} DAY){$currencyWhere}
        ", $params);

        return [
            'days' => $days,
            'deposit_count' => (int)($row->dep_count ?? 0),
            'deposit_amount' => (string)($row->dep_amount ?? '0'),
            'withdrawal_count' => (int)($row->with_count ?? 0),
            'withdrawal_amount' => (string)($row->with_amount ?? '0'),
            'payment_count' => (int)($row->pay_count ?? 0),
            'payment_amount' => (string)($row->pay_amount ?? '0'),
            'platform_fee' => (string)($row->platform_fee ?? '0'),
        ];
    }

    /**
     * تازه‌سازی داده‌های Materialized View
     * این متد باید توسط Cron Job در پس‌زمینه (مثلاً هر ۵ دقیقه) صدا زده شود.
     */
    public function refreshMaterializedView(): void
    {
        $currencies = ['irt', 'usdt'];
        // S32-4b (بازبینی مالی مستقل): کارمزدهای واقعاً نوشته‌شده — platform_fee
        // (برداشت) و escrow_dispute_platform_fee (داور) — به فهرست legacy
        // بدون-نویسنده (commission_site/tax/fee) برای دادهٔ تاریخی اضافه شدند.
        // (کامنت بیرون SQL — Database خط‌ها را می‌شکند و -- داخل SQL باقی‌مانده را می‌بلعد.)
        foreach ($currencies as $currency) {
            $row = $this->db->fetch("
                SELECT
                    SUM(CASE WHEN type = 'deposit' AND status = 'completed' THEN amount ELSE 0 END) as total_deposits,
                    SUM(CASE WHEN type = 'withdraw' AND status = 'completed' THEN amount ELSE 0 END) as total_withdrawals,
                    SUM(CASE WHEN type = 'deposit' AND status = 'completed' AND DATE(created_at) = CURDATE() THEN amount ELSE 0 END) as today_deposits,
                    SUM(CASE WHEN type = 'withdraw' AND status = 'completed' AND DATE(created_at) = CURDATE() THEN amount ELSE 0 END) as today_withdrawals,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_transactions,
                    SUM(CASE WHEN type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee') AND status = 'completed' THEN amount ELSE 0 END) as site_revenue,
                    SUM(CASE WHEN type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee') AND status = 'completed' AND DATE(created_at) = CURDATE() THEN amount ELSE 0 END) as today_revenue,
                    SUM(CASE WHEN type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee') AND status = 'completed' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN amount ELSE 0 END) as weekly_revenue,
                    SUM(CASE WHEN type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee') AND status = 'completed' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN amount ELSE 0 END) as monthly_revenue,
                    COUNT(*) as total_transactions
                FROM {$this->table}
                WHERE currency = ?
            ", [$currency]);

            $activeUsers = (int)$this->db->fetchColumn("
                SELECT COUNT(DISTINCT user_id) FROM {$this->table}
                WHERE status = 'completed' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                  AND currency = ?
            ", [$currency]);
            // FIX-M12-06 (گزارش ماژول ۱۲): فیلتر currency به شمارش فعالان اضافه شد —
            // قبلاً COUNT(DISTINCT user_id) بدون فیلتر ارز بود و همان عدد برای هر دو
            // ردیف irt/usdt نوشته می‌شد؛ کاربرِ فقط-USDT در ردیف IRT هم active_users=1
            // می‌گرفت و ARPU ارزی گمراه‌کننده می‌شد.

            $this->db->query("
                INSERT INTO mv_dashboard_stats (
                    currency, total_deposits, total_withdrawals, today_deposits, today_withdrawals,
                    pending_transactions, site_revenue, today_revenue, weekly_revenue, monthly_revenue,
                    total_transactions, active_users, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    total_deposits = VALUES(total_deposits),
                    total_withdrawals = VALUES(total_withdrawals),
                    today_deposits = VALUES(today_deposits),
                    today_withdrawals = VALUES(today_withdrawals),
                    pending_transactions = VALUES(pending_transactions),
                    site_revenue = VALUES(site_revenue),
                    today_revenue = VALUES(today_revenue),
                    weekly_revenue = VALUES(weekly_revenue),
                    monthly_revenue = VALUES(monthly_revenue),
                    total_transactions = VALUES(total_transactions),
                    active_users = VALUES(active_users),
                    updated_at = VALUES(updated_at)
            ", [
                $currency,
                $row->total_deposits ?? 0,
                $row->total_withdrawals ?? 0,
                $row->today_deposits ?? 0,
                $row->today_withdrawals ?? 0,
                $row->pending_transactions ?? 0,
                $row->site_revenue ?? 0,
                $row->today_revenue ?? 0,
                $row->weekly_revenue ?? 0,
                $row->monthly_revenue ?? 0,
                $row->total_transactions ?? 0,
                $activeUsers
            ]);
        }
    }
}