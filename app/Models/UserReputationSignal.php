<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;

/**
 * UserReputationSignal — لایهٔ دسترسی دادهٔ سیگنال مستقل شهرت (FIX-R69).
 *
 * 🛡️ FIX-R69 (تعویق مصوب بخش ۲۸): از R60-A5-4 عامل «شهرت» در موتور
 * ضدتقلب خنثی (null) بود چون تنها منبع موجود 100−fraud_score بود — یعنی
 * خروجی خود موتور به‌عنوان ورودی «مستقل» برمی‌گشت (حلقهٔ بازخورد).
 * این مدل پرس‌وجوهای منابع واقعاً مستقل (users.email_verified_at /
 * kyc_verifications.verified_at / اولین تراکنش موفق / escrow_transactions /
 * disputes) و نگهداشت ردیف user_reputation_signals را کپسوله می‌کند.
 * محاسبه رویدادمحور است (ReputationSignalService)؛ مسیر داغ فقط
 * getSignal را می‌خواند.
 */
class UserReputationSignal extends Model
{
    protected static string $table = 'user_reputation_signals';

    /** ردیف ذخیره‌شدهٔ سیگنال (مسیر داغ — فقط خواندن). */
    public function getSignal(int $userId): ?\stdClass
    {
        return $this->db->fetch(
            'SELECT user_id, anchor_date, effective_age_days, age_tier, settlement_count,
                    settlement_weighted, settlement_tier, dispute_count, dispute_flagged,
                    reputation, computed_at
             FROM user_reputation_signals WHERE user_id = ?',
            [$userId]
        );
    }

    /**
     * لنگر عمر مؤثر (پالایش ۱): قدیمی‌ترینِ اقدامات احرازشده — احراز ایمیل،
     * تأیید KYC، اولین تراکنش موفق. حساب خوابیده/کاشته‌شده‌ای که هیچ
     * اقدام احرازشده‌ای ندارد لنگر NULL می‌گیرد (تیر صفر).
     */
    public function getAnchorDate(int $userId): ?string
    {
        $row = $this->db->fetch(
            "SELECT LEAST(
                COALESCE(u.email_verified_at, '9999-12-31'),
                COALESCE((SELECT MIN(k.verified_at) FROM kyc_verifications k
                          WHERE k.user_id = u.id AND k.status = 'verified'), '9999-12-31'),
                COALESCE((SELECT MIN(t.created_at) FROM transactions t
                          WHERE t.user_id = u.id
                            AND t.status NOT IN ('failed', 'rejected', 'cancelled')), '9999-12-31')
             ) AS anchor
             FROM users u WHERE u.id = ?",
            [$userId]
        );
        if ($row === null) {
            return null;
        }
        $anchor = get_object_vars($row)['anchor'] ?? null;
        return is_string($anchor) && $anchor !== '' && !str_starts_with($anchor, '9999') ? $anchor : null;
    }

    /** سن مؤثر بر حسب روز از لنگر (محاسبه در DB تا عدم هم‌زمانی TZ مؤثر نباشد). */
    public function getAgeDays(string $anchorDate): int
    {
        $row = $this->db->fetch('SELECT DATEDIFF(NOW(), ?) AS d', [$anchorDate]);
        $value = $row === null ? null : (get_object_vars($row)['d'] ?? null);
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return max(0, (int)$value);
        }
        return 0;
    }

    /**
     * آمار تسویهٔ اسکروی سالم در پنجرهٔ غلتان (پالایش ۲): فقط ردیف‌های
     * released (نه refunded) با طرف مقابل متفاوت (buyer ≠ seller — تسویهٔ
     * خودساخته حذف) و وزن ۲ برای تسویهٔ تازه‌تر از نیم‌پنجره.
     *
     * SG-FIX-3 (یافتهٔ D3 — حلقهٔ شست‌وشوی دونفره): سقفِ وزنِ قابل‌شمارش روی
     * «تعداد طرف مقابل‌های متمایز» گذاشته می‌شود (هر طرف مقابل حداکثر ۲ =
     * بیشینهٔ وزن یک تسویهٔ تازه). دو حسابِ هم‌دست با N اسکروی رفت‌وبرگشتی
     * فقط ۱ طرف مقابل متمایز دارند ⇒ وزن مؤثر ≤ ۲ (تیر صفر/یک) و به شهرت ۱۰۰
     * نمی‌رسند؛ کاربر واقعی با طرف‌های مقابل متنوع همچنان تیر کامل می‌گیرد.
     * هزینهٔ پایین‌آمدن تیر برای روابط تجاری تکراریِ واقعی پذیرفته و مستند
     * است (محافظه‌کارانه از منظر ضدتقلب).
     *
     * @return array{count: int, weighted: int, distinct_counterparties: int}
     */
    public function getSettlementStats(int $userId, int $windowDays): array
    {
        $row = $this->db->fetch(
            "SELECT COUNT(*) AS cnt,
                    COUNT(DISTINCT CASE WHEN e.buyer_id = ? THEN e.seller_id ELSE e.buyer_id END) AS cp_cnt,
                    SUM(CASE WHEN e.released_at > DATE_SUB(NOW(), INTERVAL ? DAY) THEN 2 ELSE 1 END) AS weighted
             FROM escrow_transactions e
             WHERE (e.buyer_id = ? OR e.seller_id = ?)
               AND e.buyer_id <> e.seller_id
               AND e.status = 'released'
               AND e.released_at IS NOT NULL
               AND e.released_at > DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$userId, max(1, intdiv($windowDays, 2)), $userId, $userId, $windowDays]
        );
        $count = 0;
        $weighted = 0;
        $distinctCp = 0;
        if ($row !== null) {
            $vars = get_object_vars($row);
            $count = is_numeric($vars['cnt'] ?? null) ? (int)$vars['cnt'] : 0;
            $weighted = is_numeric($vars['weighted'] ?? null) ? (int)$vars['weighted'] : 0;
            $distinctCp = is_numeric($vars['cp_cnt'] ?? null) ? (int)$vars['cp_cnt'] : 0;
        }
        return [
            'count'                => $count,
            'weighted'             => min($weighted, $distinctCp * 2),
            'distinct_counterparties' => $distinctCp,
        ];
    }

    /**
     * شمار اختلاف‌های پنجره — فقط اختلاف‌های «آغازشده توسط» کاربر.
     *
     * SG-FIX-4 (یافتهٔ D4 — dispute-bombing): قبلاً اختلاف هم از جناح آغازگر و
     * هم از جناح قربانی (target_user_id) شمرده می‌شد؛ مهاجم با ۲ پروندهٔ ساختگی
     * می‌توانست رقیبِ ده-تسویه‌ای را از شهرت ۱۰۰ به ۲۰ (سقف اختلافی) بیندازد.
     * اکنون فقط پرونده‌هایی که خود کاربر آغاز کرده در نرخ اختلاف او می‌نشیند —
     * قربانیِ پروندهٔ ساختگی دیگر جریمهٔ شهرتی نمی‌پردازد.
     */
    public function getDisputeCount(int $userId, int $windowDays): int
    {
        $row = $this->db->fetch(
            'SELECT COUNT(*) AS cnt FROM disputes
             WHERE user_id = ?
               AND created_at > DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$userId, $windowDays]
        );
        $value = $row === null ? null : (get_object_vars($row)['cnt'] ?? null);
        return is_numeric($value) ? (int)$value : 0;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function upsertSignal(int $userId, array $data): bool
    {
        $stmt = $this->db->query(
            'INSERT INTO user_reputation_signals
                 (user_id, anchor_date, effective_age_days, age_tier, settlement_count,
                  settlement_weighted, settlement_tier, dispute_count, dispute_flagged,
                  reputation, computed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                 anchor_date = VALUES(anchor_date),
                 effective_age_days = VALUES(effective_age_days),
                 age_tier = VALUES(age_tier),
                 settlement_count = VALUES(settlement_count),
                 settlement_weighted = VALUES(settlement_weighted),
                 settlement_tier = VALUES(settlement_tier),
                 dispute_count = VALUES(dispute_count),
                 dispute_flagged = VALUES(dispute_flagged),
                 reputation = VALUES(reputation),
                 computed_at = NOW()',
            [
                $userId,
                $data['anchor_date'],
                int_value($data['effective_age_days']),
                int_value($data['age_tier']),
                int_value($data['settlement_count']),
                int_value($data['settlement_weighted']),
                int_value($data['settlement_tier']),
                int_value($data['dispute_count']),
                int_value($data['dispute_flagged']),
                int_value($data['reputation']),
            ]
        );
        return $stmt !== false;
    }

    /**
     * @return array<int, array{id: int}>
     */
    public function getBatchUserIds(int $limit, int $offset): array
    {
        $rows = $this->db->fetchAll('SELECT id FROM users ORDER BY id LIMIT ? OFFSET ?', [$limit, $offset]);
        $ids = [];
        foreach ((array)$rows as $row) {
            $id = get_object_vars((object)$row)['id'] ?? null;
            if (is_numeric($id)) {
                $ids[] = ['id' => (int)$id];
            }
        }
        return $ids;
    }

    public function countUsers(): int
    {
        $row = $this->db->fetch('SELECT COUNT(*) AS cnt FROM users');
        $value = $row === null ? null : (get_object_vars($row)['cnt'] ?? null);
        return is_numeric($value) ? (int)$value : 0;
    }
}
