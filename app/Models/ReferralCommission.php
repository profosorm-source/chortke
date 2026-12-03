<?php

namespace App\Models;

use Core\Model;
use Core\Database;

class ReferralCommission extends Model {
    protected static string $table = 'referral_commissions';

    /** @param array<int|string, mixed> $params */
    private function fetchOne(string $sql, array $params = []): ?\stdClass
    {
        $stmt = $this->db->query($sql, $params);
        
        return $this->fetchObject($stmt);
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<\stdClass>
     */
    private function fetchAllRows(string $sql, array $params = []): array
    {
        $stmt = $this->db->query($sql, $params);
        
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @param array<int|string, mixed> $params */
    private function fetchColumnValue(string $sql, array $params = []): mixed
    {
        $stmt = $this->db->query($sql, $params);
        
        return $stmt->fetchColumn();
    }

    public function find(int $id): ?\stdClass
    {
        $sql = "
            SELECT rc.*,
                referrer.full_name AS referrer_name,
                referrer.email AS referrer_email,
                referred.full_name AS referred_name,
                referred.email AS referred_email
            FROM referral_commissions rc
            LEFT JOIN users referrer ON referrer.id = rc.referrer_id
            LEFT JOIN users referred ON referred.id = rc.referred_user_id
            WHERE rc.id = ?
        ";

        return $this->fetchOne($sql, [$id]);
    }

    /**
     * دریافت کمیسیون بر اساس Idempotency Key
     *
     * FIX-X334 (راند ۸۴): lookup کلید idempotency بدون scope معرف بود. وقتی
     * $referrerId پاس داده می‌شود (همهٔ فراخوان‌های زندهٔ سرویس)، فقط ردیفِ
     * همان معرف بازگردانده می‌شود (replay مشروع)؛ کلیدِ متعلق به معرفِ دیگر →
     * هشدار امنیتی + null (fail-closed — الگوی FIX-X327 در
     * Transaction::findByIdempotencyKey). اگر $referrerId داده نشود (فراخوان‌های
     * مردهٔ legacy)، رفتار قدیمی حفظ می‌شود.
     */
    public function findByIdempotencyKey(string $key, ?int $referrerId = null): ?\stdClass
    {
        if ($referrerId !== null) {
            $stmt = $this->db->prepare(
                "SELECT * FROM referral_commissions WHERE idempotency_key = ? AND referrer_id = ? LIMIT 1"
            );
            $stmt->execute([$key, $referrerId]);
            $row = $this->fetchObject($stmt);
            if ($row !== null) {
                return $row;
            }

            // fail-closed: کلید وجود دارد ولی برای معرف دیگری است → replay آن ممنوع؛
            // INSERT بعدی با violation کلید یکتا شکست می‌خورد.
            $anyOwner = $this->fetchOne(
                "SELECT referrer_id FROM referral_commissions WHERE idempotency_key = ? LIMIT 1",
                [$key]
            );
            if ($anyOwner !== null && function_exists('logger')) {
                try {
                    logger()->warning('referral.commission.idempotency.cross_referrer_collision', [
                        'idempotency_key'     => $key,
                        'requesting_referrer' => $referrerId,
                        'owner_referrer'      => (int)($anyOwner->referrer_id ?? 0),
                        'operation'           => 'referralCommission.findByIdempotencyKey',
                    ]);
                } catch (\Throwable $ignored) {
                }
            }
            return null;
        }

        $sql = "SELECT * FROM referral_commissions WHERE idempotency_key = ? LIMIT 1";
        return $this->fetchOne($sql, [$key]);
    }

    /** @param array<string, mixed> $data */
    public function createCommission(array $data): ?\stdClass
    {
        $now = \date('Y-m-d H:i:s');

        $sql = "
            INSERT INTO referral_commissions
            (referrer_id, referred_user_id, referred_id, amount, source_type, commission_amount, currency, status,
             idempotency_key, context, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ";

        $metadataJson = null;
        if (isset($data['context'])) {
            $metadataJson = \is_array($data['context'])
                ? \json_encode($data['context'], JSON_UNESCAPED_UNICODE)
                : str_value($data['context']);
        }

        $ok = $this->db->query($sql, [
            int_value($data['referrer_id'] ?? 0),
            int_value($data['referred_user_id'] ?? 0),
            int_value($data['referred_user_id'] ?? 0),
            str_value($data['amount'] ?? 0),
            str_value($data['source_type'] ?? 'unknown'),
            str_value($data['commission_amount'] ?? 0),
            str_value($data['currency'] ?? 'irt'),
            str_value($data['status'] ?? 'pending'),
            str_value($data['idempotency_key'] ?? ''),
            $metadataJson,
            $now,
            $now,
        ]);

        $id = (int)$this->db->lastInsertId();
        return $id > 0 ? $this->find($id) : null;
    }

    /**
     * FIX-18O (P3): paid_at واقعاً نوشته می‌شود — قبلاً محاسبه می‌شد ولی هرگز
     * به SQL نمی‌رسید (ستون paid_at در referral_commissions وجود دارد).
     * گذار به وضعیت غیرِ paid → paid_at=NULL (گذار معکوس ادمین).
     * پارامتر $transactionId بدون تغییر حفظ شده (ستون transaction_id در این
     * جدول وجود ندارد؛ برای سازگاری امضا).
     */
    public function updateStatus(int $id, string $status, ?string $transactionId = null, ?string $fromStatus = null): bool
    {
        $paidAt = ($status === 'paid') ? \date('Y-m-d H:i:s') : null;

        // FIX-R19-A7-6: source-status CAS guard — when $fromStatus is provided the UPDATE
        // only fires if the row is still in that state (a concurrent double mark-paid or a
        // paid→pending rewrite now loses the race instead of silently overwriting), aligned
        // with Transaction::recordStatusChange.
        $sql = "
            UPDATE referral_commissions
            SET status = ?, paid_at = ?, updated_at = NOW()
            WHERE id = ?" . ($fromStatus !== null ? " AND status = ?" : "") . "
        ";

        $params = [$status, $paidAt, $id];
        if ($fromStatus !== null) {
            $params[] = $fromStatus;
        }

        $stmt = $this->db->query($sql, $params);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<\stdClass>
     */
    public function getByReferrer(int $referrerId, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $where = ["rc.referrer_id = ?"];
        $params = [$referrerId];

        if (!empty($filters['status'])) {
            $where[] = "rc.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['source_type'])) {
            $where[] = "rc.source_type = ?";
            $params[] = $filters['source_type'];
        }

        if (!empty($filters['currency'])) {
            $where[] = "rc.currency = ?";
            $params[] = $filters['currency'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = "rc.created_at >= ?";
            $params[] = $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to'])) {
            $where[] = "rc.created_at <= ?";
            $params[] = $filters['date_to'] . ' 23:59:59';
        }

        $whereStr = \implode(' AND ', $where);

        $sql = "
            SELECT rc.*,
                referred.full_name AS referred_name,
                referred.email AS referred_email
            FROM referral_commissions rc
            LEFT JOIN users referred ON referred.id = rc.referred_user_id
            WHERE {$whereStr}
            ORDER BY rc.created_at DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = $this->db->prepare($sql);
        $index = 1;
        foreach ($params as $val) {
            $stmt->bindValue($index++, $val);
        }
        $stmt->bindValue($index++, $limit, \PDO::PARAM_INT);
        $stmt->bindValue($index++, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @param array<string, mixed> $filters */
    public function countByReferrer(int $referrerId, array $filters = []): int
    {
        $where = ["referrer_id = ?"];
        $params = [$referrerId];

        if (!empty($filters['status'])) {
            $where[] = "status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['source_type'])) {
            $where[] = "source_type = ?";
            $params[] = $filters['source_type'];
        }

        if (!empty($filters['currency'])) {
            $where[] = "currency = ?";
            $params[] = $filters['currency'];
        }

        $whereStr = \implode(' AND ', $where);
        $sql = "SELECT COUNT(*) FROM referral_commissions WHERE {$whereStr}";

        return int_value($this->fetchColumnValue($sql, $params) ?? 0);
    }

    public function getReferrerStats(int $referrerId): ?\stdClass
    {
        $sql = "
            SELECT
                COALESCE(SUM(CASE WHEN currency='irt' AND status='paid' THEN commission_amount ELSE 0 END), 0) AS total_earned_irt,
                COALESCE(SUM(CASE WHEN currency='usdt' AND status='paid' THEN commission_amount ELSE 0 END), 0) AS total_earned_usdt,
                COALESCE(SUM(CASE WHEN currency='irt' AND status='pending' THEN commission_amount ELSE 0 END), 0) AS pending_irt,
                COALESCE(SUM(CASE WHEN currency='usdt' AND status='pending' THEN commission_amount ELSE 0 END), 0) AS pending_usdt,
                COUNT(CASE WHEN status='paid' THEN 1 END) AS paid_count,
                COUNT(CASE WHEN status='pending' THEN 1 END) AS pending_count,
                COUNT(*) AS total_count
            FROM referral_commissions
            WHERE referrer_id = ?
        ";

        return $this->fetchOne($sql, [$referrerId]);
    }

    /** @return list<\stdClass> */
    public function getReferredUsers(int $referrerId, int $limit = 20, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "
            SELECT
                u.id,
                u.full_name,
                u.email,
                u.created_at AS joined_at,
                u.status,
                COALESCE(SUM(CASE WHEN rc.currency='irt' AND rc.status='paid' THEN rc.commission_amount ELSE 0 END), 0) AS earned_irt,
                COALESCE(SUM(CASE WHEN rc.currency='usdt' AND rc.status='paid' THEN rc.commission_amount ELSE 0 END), 0) AS earned_usdt,
                COUNT(rc.id) AS commission_count
            FROM users u
            LEFT JOIN referral_commissions rc
                ON rc.referred_user_id = u.id AND rc.referrer_id = ?
            WHERE u.referred_by = ? AND u.deleted_at IS NULL
            GROUP BY u.id
            ORDER BY u.created_at DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $referrerId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $referrerId, \PDO::PARAM_INT);
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(4, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    public function countReferredUsers(int $referrerId): int
    {
        $sql = "SELECT COUNT(*) FROM users WHERE referred_by = ? AND deleted_at IS NULL";
        return int_value($this->fetchColumnValue($sql, [$referrerId]) ?? 0);
    }

    // FIX-R90-PRUNE — دو شمارندهٔ تکراری todaySignupCount/todaySignupCountByIp حذف شدند
    // (صفر فراخوان واقعی از همیشه؛ خوانندهٔ یگانهٔ این شمارش‌ها
    // ReferralService::todaySignupCount / todaySignupCountByIp است که
    // گیت ضد-فارمینگ AuthController مصرفش می‌کند — تک‌منبع بودن سرویس).

    /**
     * @param array<string, mixed> $filters
     * @return list<\stdClass>
     */
    public function adminList(array $filters = [], int $limit = 30, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "SELECT rc.*,
                   ref.full_name AS referrer_name, ref.email AS referrer_email,
                   r.full_name AS referred_name, r.email AS referred_email
            FROM referral_commissions rc
            LEFT JOIN users ref ON ref.id = rc.referrer_id
            LEFT JOIN users r   ON r.id   = rc.referred_user_id
            WHERE 1=1";

        $params = [];

        if (!empty($filters['status'])) {
            $sql .= " AND rc.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['source_type'])) {
            $sql .= " AND rc.source_type = ?";
            $params[] = $filters['source_type'];
        }
        if (!empty($filters['currency'])) {
            $sql .= " AND rc.currency = ?";
            $params[] = $filters['currency'];
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (
                ref.full_name LIKE ? OR ref.email LIKE ?
                OR r.full_name LIKE ? OR r.email LIKE ?
                OR rc.idempotency_key LIKE ?
            )";
            // FIX-R19-A7-6: escape LIKE wildcards (reuse core Model::escapeLikeValue, as User::applySearch)
            $s = '%' . $this->escapeLikeValue(str_value($filters['search'])) . '%';
            $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s;
        }

        $sql .= " ORDER BY rc.created_at DESC LIMIT ? OFFSET ?";

        $stmt = $this->db->prepare($sql);
        $index = 1;
        foreach ($params as $val) {
            $stmt->bindValue($index++, $val);
        }
        $stmt->bindValue($index++, $limit, \PDO::PARAM_INT);
        $stmt->bindValue($index++, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @param array<string, mixed> $filters */
    public function adminCount(array $filters = []): int
    {
        $sql = "SELECT COUNT(*) as total
                FROM referral_commissions rc
                LEFT JOIN users ref ON ref.id = rc.referrer_id
                LEFT JOIN users r   ON r.id = rc.referred_user_id
                WHERE 1=1";

        $params = [];

        if (!empty($filters['status'])) {
            $sql .= " AND rc.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['source_type'])) {
            $sql .= " AND rc.source_type = ?";
            $params[] = $filters['source_type'];
        }
        if (!empty($filters['currency'])) {
            $sql .= " AND rc.currency = ?";
            $params[] = $filters['currency'];
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (
                ref.full_name LIKE ? OR ref.email LIKE ?
                OR r.full_name LIKE ? OR r.email LIKE ?
                OR rc.idempotency_key LIKE ?
            )";
            // FIX-R19-A7-6: escape LIKE wildcards (reuse core Model::escapeLikeValue, as User::applySearch)
            $s = '%' . $this->escapeLikeValue(str_value($filters['search'])) . '%';
            $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s;
        }

        $stmt = $this->db->query($sql, $params);
        $row = $this->fetchObject($stmt);

        return (int)($row->total ?? 0);
    }

    public function globalStats(): object
    {
        $stmt = $this->db->query("
            SELECT
              COUNT(*) as total,
              SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) as pending_count,
              SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) as paid_count,
              COALESCE(SUM(CASE WHEN currency='irt'  AND status='paid' THEN commission_amount ELSE 0 END),0) as total_paid_irt,
              COALESCE(SUM(CASE WHEN currency='usdt' AND status='paid' THEN commission_amount ELSE 0 END),0) as total_paid_usdt
            FROM referral_commissions
        ");

        return $this->fetchObject($stmt) ?? new \stdClass();
    }

    /** @return list<\stdClass> */
    public function topReferrers(string $currency = 'irt', int $limit = 5): array
    {
        $limit = \max(1, (int)$limit);

        $stmt = $this->db->prepare("
            SELECT u.id, u.full_name, u.email,
                   COALESCE(SUM(rc.commission_amount),0) as total_commission
            FROM referral_commissions rc
            JOIN users u ON u.id = rc.referrer_id
            WHERE rc.status='paid' AND rc.currency = ?
            GROUP BY u.id
            ORDER BY total_commission DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $currency);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @return list<\stdClass> */
    public function getReferralTrend(int $userId, int $days): array
    {
        $sql = "SELECT DATE(created_at) as date, COUNT(*) as count, SUM(commission_amount) as total_commission
                FROM referral_commissions
                WHERE referrer_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                GROUP BY DATE(created_at) ORDER BY date ASC";
        return $this->fetchAllRows($sql, [$userId, $days]);
    }

    public function getConversionRate(int $userId, int $days): ?\stdClass
    {
        $sql = "SELECT COUNT(DISTINCT r.referred_user_id) as converted,
                       COUNT(DISTINCT rc.click_user_id) as clicked,
                       ROUND(100.0 * COUNT(DISTINCT r.referred_user_id) / NULLIF(COUNT(DISTINCT rc.click_user_id), 0), 2) as conversion_rate
                FROM referral_clicks rc
                LEFT JOIN referral_commissions r ON r.referrer_id = rc.referrer_id AND r.referred_user_id = rc.click_user_id
                WHERE rc.referrer_id = ? AND rc.referred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)";
        return $this->fetchOne($sql, [$userId, $days]);
    }

    public function getIndirectEarnings(int $userId, string $currency): float
    {
        $sql = "SELECT SUM(commission_amount) as total FROM referral_commissions rc
                WHERE rc.referrer_id IN (
                   SELECT referred_user_id FROM referral_commissions WHERE referrer_id = ?
                ) AND rc.currency = ?";
        $res = $this->fetchOne($sql, [$userId, $currency]);
        return (float)($res->total ?? 0);
    }

    /**
     * X366 — پنجرهٔ ماه قبل به‌جای MONTH(NOW()).
     * صدرنشینِ واقعی «ماه گذشته»: بازهٔ [اول ماه قبل، اول ماه جاری) روی
     * commission_date — کرون پاداش روز اول ماه اجرا می‌شود و MONTH(NOW())
     * در آن لحظه تقریباً تهی بود. JOIN واقعی به users (username) و
     * تای‌بریک قطعی total DESC, u.id ASC. null = کمیسیونی در ماه قبل نبوده.
     *
     * FIX-CY3-A3 (یافتهٔ ۳ بچ CY3): پارامتر ارز — referral_commissions دو-ارزی
     * است و SUM بدون فیلتر ارز، کمیسیون تومانی و تتری یک معرف را با هم می‌افکند
     * (عدد بی‌معنا در نمایش + مبنای غلط پاداش ماهانهٔ پولی). ارز null = ارز فعال
     * پلتفرم (currency_active؛ fail-open تومان). ستون currency در خروجی هست تا
     * مصرف‌کننده لیبل درست را نشان دهد.
     */
    public function getTopMonthlyReferrer(?string $currency = null): ?\stdClass
    {
        $cur = strtolower(trim((string)$currency));
        if ($cur !== 'irt' && $cur !== 'usdt') {
            $cur = function_exists('currency_active') ? currency_active() : 'irt';
            if ($cur !== 'usdt') $cur = 'irt';
        }
        $sql = "SELECT u.id, u.username, rc.currency AS currency, SUM(rc.commission_amount) AS total
                FROM referral_commissions rc
                JOIN users u ON u.id = rc.referrer_id
                WHERE rc.commission_date >= DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 1 MONTH), '%Y-%m-01')
                  AND rc.commission_date <  DATE_FORMAT(NOW(), '%Y-%m-01')
                  AND rc.currency = ?
                GROUP BY u.id, u.username, rc.currency
                ORDER BY total DESC, u.id ASC
                LIMIT 1";
        return $this->fetchOne($sql, [$cur]);
    }
}
