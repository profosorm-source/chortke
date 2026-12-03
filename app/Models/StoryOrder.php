<?php

namespace App\Models;
use Core\Model;

use App\Enums\StoryOrderStatus;
use Core\Database;

class StoryOrder extends Model {
    /**
     * نام جدول (الزام قرارداد Core\\Model).
     * این مدل عمدتاً از کوئری‌های خام استفاده می‌کند، اما برای سازگاری با
     * متدهای پایه‌ی Model، جدول مرجع آن تعریف می‌شود.
     */
    protected static string $table = 'story_orders';

    // $db از کلاس والد (Core\Model) به ارث می‌رسد - نیازی به تعریف مجدد نیست
    /** @return ?\stdClass */
    public function find(int $id): ?\stdClass
    {
        $stmt = $this->db->prepare("
            SELECT so.*, ip.username AS influencer_username, ip.page_url,
                   ip.profile_image AS influencer_avatar, ip.followers_count,
                   customer.full_name AS customer_name, customer.email AS customer_email,
                   inf_user.full_name AS influencer_name
            FROM story_orders so
            LEFT JOIN influencer_profiles ip ON ip.id = so.influencer_id
            LEFT JOIN users customer ON customer.id = so.customer_id
            LEFT JOIN users inf_user ON inf_user.id = so.influencer_user_id
            WHERE so.id = ?
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $r = $stmt->fetch(\PDO::FETCH_OBJ);

        // ROOT FIX (principled): use central normalizeToObject from parent Core\Model
        // to guarantee ?object (never array/mixed) for all Service/Controller callers
        return $this->normalizeToObject($r);
    }

    /** @param array<string, mixed> $d
     *  @return ?\stdClass */
    public function createStoryOrder(array $d): ?\stdClass
    {
        $stmt = $this->db->prepare("
            INSERT INTO story_orders
            (customer_id, influencer_id, influencer_user_id, order_type, duration_hours,
             media_path, caption, link, preferred_publish_time, verification_code,
             price, currency, site_fee_percent, site_fee_amount, influencer_earning,
             status, payment_transaction_id, idempotency_key, created_at, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())
        ");

        $result = $stmt->execute([
            $d['customer_id'],
            $d['influencer_id'],
            $d['influencer_user_id'],
            $d['order_type'] ?? 'story',
            $d['duration_hours'] ?? 24,
            $d['media_path'] ?? null,
            $d['caption'] ?? null,
            $d['link'] ?? null,
            $d['preferred_publish_time'] ?? null,
            $d['verification_code'],
            $d['price'],
            $d['currency'] ?? 'irt',
            $d['site_fee_percent'] ?? 0,
            $d['site_fee_amount'] ?? 0,
            $d['influencer_earning'] ?? 0,
            $d['status'] ?? 'pending_payment',
            $d['payment_transaction_id'] ?? null,
            $d['idempotency_key'],
        ]);

        if (!$result) return null;

        $id = (int)$this->db->lastInsertId();
        return $id > 0 ? $this->find($id) : null;
    }

    public function update(int $id, array $data): bool
    {
        $fields = [];
        $values = [];

        $allowed = [
            'media_path','caption','link','preferred_publish_time','actual_publish_time',
            'proof_screenshot','proof_video','proof_submitted_at','proof_link','proof_notes',
            'status','rejection_reason',
            'buyer_check_notified_at','buyer_confirmed_at','buyer_check_deadline',
            'peer_resolution_started_at',
            'customer_rating','customer_review','payment_transaction_id','payout_transaction_id',
            'reviewed_by','reviewed_at','admin_note','metadata',
        ];

        foreach ($allowed as $f) {
            if (\array_key_exists($f, $data)) {
                $fields[] = "{$f} = ?";
                $values[] = $data[$f];
            }
        }

        if (empty($fields)) return false;

        // همیشه updated_at
        $fields[] = "updated_at = NOW()";

        $values[] = $id;

        $stmt = $this->db->prepare("UPDATE story_orders SET " . \implode(', ', $fields) . " WHERE id = ?");
        return $stmt->execute($values);
    }

    /**
     * سفارش‌های تبلیغ‌دهنده
     * @return list<\stdClass>
     */
    public function getByCustomer(int $customerId, ?string $status = null, int $limit = 20, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $where = ["so.customer_id = ?"];
        $params = [$customerId];

        if ($status) {
            $where[] = "so.status = ?";
            $params[] = $status;
        }

        $whereStr = \implode(' AND ', $where);

        $stmt = $this->db->prepare("
            SELECT so.*, ip.username AS influencer_username, ip.profile_image AS influencer_avatar
            FROM story_orders so
            LEFT JOIN influencer_profiles ip ON ip.id = so.influencer_id
            WHERE {$whereStr}
            ORDER BY so.created_at DESC
            LIMIT ? OFFSET ?
        ");

        $index = 1;
        foreach ($params as $val) {
            $stmt->bindValue($index++, $val);
        }
        $stmt->bindValue($index++, $limit, \PDO::PARAM_INT);
        $stmt->bindValue($index++, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * تعداد سفارش‌های در انتظار پاسخ/بررسی یک اینفلوئنسر — برای بج نوار کناری.
     * BUGFIX-SIDEBAR-DB-IN-VIEW: منطق را از views/partials/user/sidebar.php به اینجا منتقل کردیم.
     */
    public function countPendingForInfluencer(int $influencerUserId): int
    {
        // FIX-R36-W3 (F-A19a-11، needs-verify): واژگان وضعیت — هیچ نویسنده‌ای status='pending'
        // یا 'paid' نمی‌نویسد (نویسندهٔ واقعی: 'pending_acceptance' در
        // InfluencerCommandService:441). بازوی 'pending' مرده ولی بی‌آسیب است؛
        // عمداً حذف نشد چون گاردهای CAS سرویس (:592/:626/:1178) همین سه‌تایی را دارند و
        // مدل/سرویس باید هم‌واژگان بمانند. 'pending_payment' عمداً در شمارش نیست
        // (سفارش پرداخت‌نشده هنوز در انتظار پاسخ اینفلوئسر نیست).
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM story_orders
            WHERE influencer_user_id = ? AND status IN ('pending', 'paid', 'pending_acceptance')
        ");
        $stmt->execute([$influencerUserId]);
        return (int) $stmt->fetchColumn();
    }

    /** T25-12: شمارش سفارش‌های ثبت‌شده توسط خریدار (برای صفحه‌بندی هاب) */
    public function countByCustomer(int $customerId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM story_orders WHERE customer_id = ?');
        $stmt->execute([$customerId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * T25-12: شمارش سراسری سفارش‌ها در وضعیت‌های مشخص (نه فقط صفحهٔ جاری).
     * @param 'customer_id'|'influencer_user_id' $column
     * @param list<string> $statuses
     */
    public function countByStatuses(string $column, int $userId, array $statuses): int
    {
        if ($statuses === [] || !in_array($column, ['customer_id', 'influencer_user_id'], true)) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($statuses), '?'));
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM story_orders WHERE {$column} = ? AND status IN ({$in})");
        $stmt->execute(array_merge([$userId], array_values($statuses)));
        return (int) $stmt->fetchColumn();
    }

    /**
     * FIX-R36-W3 (F-A16-03): شمارش دقیق سفارش‌های اینفلوئنسر برای صفحه‌بندی.
     * پیش‌تر کنترلر total را با count(getByInfluencer(...,1000,0)) می‌ساخت —
     * fetch تا ۱۰۰۰ ردیف کامل در هر درخواست لیست (N+1/حافظه) و last_page غلط
     * فراتر از ۱۰۰۰. آینهٔ InfluencerService::countOrdersByCustomer.
     */
    public function countByInfluencer(int $influencerUserId, ?string $status = null): int
    {
        $where = ["so.influencer_user_id = ?"];
        $params = [$influencerUserId];
        if ($status) {
            $where[] = "so.status = ?";
            $params[] = $status;
        }
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM story_orders so WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * سفارش‌های اینفلوئنسر
     * @return list<\stdClass>
     */
    public function getByInfluencer(int $influencerUserId, ?string $status = null, int $limit = 20, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $where = ["so.influencer_user_id = ?"];
        $params = [$influencerUserId];

        if ($status) {
            $where[] = "so.status = ?";
            $params[] = $status;
        }

        $whereStr = \implode(' AND ', $where);

        $stmt = $this->db->prepare("
            SELECT so.*, customer.full_name AS customer_name
            FROM story_orders so
            LEFT JOIN users customer ON customer.id = so.customer_id
            WHERE {$whereStr}
            ORDER BY so.created_at DESC
            LIMIT ? OFFSET ?
        ");

        $index = 1;
        foreach ($params as $val) {
            $stmt->bindValue($index++, $val);
        }
        $stmt->bindValue($index++, $limit, \PDO::PARAM_INT);
        $stmt->bindValue($index++, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * لیست ادمین
     * @param array<string, mixed> $filters
     * @return list<\stdClass>
     */
    public function adminList(array $filters = [], int $limit = 30, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $where = ["1=1"];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = "so.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['order_type'])) {
            $where[] = "so.order_type = ?";
            $params[] = $filters['order_type'];
        }

        if (!empty($filters['search'])) {
            $where[] = "(ip.username LIKE ? OR customer.full_name LIKE ?)";
            $s = '%' . addcslashes(str_value($filters['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s;
            $params[] = $s;
        }

        $whereStr = \implode(' AND ', $where);

        $stmt = $this->db->prepare("
            SELECT so.*, ip.username AS influencer_username,
                   customer.full_name AS customer_name, inf_user.full_name AS influencer_name
            FROM story_orders so
            LEFT JOIN influencer_profiles ip ON ip.id = so.influencer_id
            LEFT JOIN users customer ON customer.id = so.customer_id
            LEFT JOIN users inf_user ON inf_user.id = so.influencer_user_id
            WHERE {$whereStr}
            ORDER BY so.created_at DESC
            LIMIT ? OFFSET ?
        ");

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
        $where = ["1=1"];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = "so.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['order_type'])) {
            $where[] = "so.order_type = ?";
            $params[] = $filters['order_type'];
        }

        if (!empty($filters['search'])) {
            $where[] = "(ip.username LIKE ? OR customer.full_name LIKE ?)";
            $s = '%' . addcslashes(str_value($filters['search']), '%_\\') . '%'; // FIX-R36-W3 (F-A19a-08)
            $params[] = $s;
            $params[] = $s;
        }

        $whereStr = \implode(' AND ', $where);

        $stmt = $this->db->prepare("
            SELECT COUNT(*)
            FROM story_orders so
            LEFT JOIN influencer_profiles ip ON ip.id = so.influencer_id
            LEFT JOIN users customer ON customer.id = so.customer_id
            WHERE {$whereStr}
        ");
        $stmt->execute($params);

        return (int)$stmt->fetchColumn();
    }

    /**
     * آمار کلی
     * @return \stdClass
     */
    public function globalStats(): object
    {
        $stmt = $this->db->prepare("
            SELECT
                COUNT(*) AS total_orders,
                COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_orders,
                COUNT(CASE WHEN status IN (
                    'pending_acceptance','paid','accepted','proof_submitted',
                    'awaiting_buyer_check','dispute','peer_resolution','escalated_to_admin'
                ) THEN 1 END) AS active_orders,
                COUNT(CASE WHEN status = 'awaiting_buyer_check' THEN 1 END) AS pending_buyer_check,
                COUNT(CASE WHEN status IN ('dispute','peer_resolution','escalated_to_admin') THEN 1 END) AS in_dispute,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN site_fee_amount ELSE 0 END), 0) AS total_site_earning,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN influencer_earning ELSE 0 END), 0) AS total_influencer_earning,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN price ELSE 0 END), 0) AS total_revenue
            FROM story_orders
        ");
        $stmt->execute();

        $stats = (object)($stmt->fetch(\PDO::FETCH_OBJ) ?: []);

        // T25-11: درآمد کل نباید ارزهای مختلف را جمع بزند — تفکیک بر اساس ارز
        $byCur = $this->db->prepare("
            SELECT LOWER(COALESCE(currency, 'irt')) AS currency, SUM(price) AS revenue
            FROM story_orders WHERE status = 'completed' GROUP BY LOWER(COALESCE(currency, 'irt'))
        ");
        $byCur->execute();
        $stats->revenue_by_currency = [];
        foreach ($byCur->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $stats->revenue_by_currency[(string)$row['currency']] = (string)$row['revenue'];
        }
        return $stats;
    }

    /**
     * سفارش‌هایی که proof ثبت شده ولی buyer هنوز تایید نکرده و deadline گذشته
     */
    /** @return list<\stdClass> */
    public function getExpiredBuyerChecks(): array
    {
        $stmt = $this->db->prepare("
            SELECT id FROM story_orders
            WHERE status = 'awaiting_buyer_check'
            AND buyer_check_deadline <= NOW()
        ");
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    // 🛡️ FIX-R52-T25-06: متد مردهٔ انقضای peer_resolution حذف شد — صفر call-site؛ مسیر زندهٔ escalate از جدول disputes می‌گذرد (peer_deadline).

    /**
     * سفارش‌هایی که اینفلوئنسر در مهلت پاسخ نداده
     */
    /** @return list<\stdClass> */
    public function getExpiredPendingAcceptance(): array
    {
        $hoursValue = setting('story_accept_deadline_hours', 12);
        $hours = (int)(is_numeric($hoursValue) ? $hoursValue : 12);
        // FIX-R36-W3 (F-A19a-11، needs-verify): معنای sweep تأیید شد — فقط وضعیت‌های
        // «اسکرو پرداخت‌شده و بی‌پاسخ» برمی‌گردد؛ 'pending_payment' عمداً خارج است
        // (بازگشت وجه سفارش پرداخت‌نشده = باگ پولی). هم‌واژگان با CAS سرویس در
        // processExpiredPendingAcceptance (InfluencerCommandService:1178).
        $stmt = $this->db->prepare("
            SELECT id FROM story_orders
            WHERE status IN ('pending', 'paid', 'pending_acceptance')
            AND created_at <= DATE_SUB(NOW(), INTERVAL ? HOUR)
        ");
        $stmt->execute([$hours]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }


    /**
     * T25-01: سفارش‌های پرداخت‌نشده که مهلت پرداخت‌شان گذشته (پیش‌فرض ۲ ساعت).
     * @return list<\stdClass>
     */
    public function getExpiredPendingPayments(): array
    {
        $hoursValue = setting('story_payment_deadline_hours', 2);
        $hours = max(1, (int)(is_numeric($hoursValue) ? $hoursValue : 2));
        // FIX-R37-M10: سوییپ قبلاً فقط status='pending_payment' را می‌دید — وضعتی
        // که هیچ مسیر جاری تولیدش نمی‌کند (ثبت سفارش اتمیک است: pending_acceptance
        // + اسکرو در یک تراکنش) ⇒ کرونِ ساعتی همیشه خالی می‌چرخید. اکنون ناوردای
        // واقعی را هدف می‌گیرد: ردیفِ ماندگارِ «بدون تراکنش امانی» در وضعیت‌های
        // پیش از پرداخت (پیش‌فرض درج مدل نیز pending_payment است — مسیرهای آینده/
        // ردیف‌های legacy را هم پوشش می‌دهد).
        $stmt = $this->db->prepare("
            SELECT id FROM story_orders
            WHERE payment_transaction_id IS NULL
              AND status IN ('pending_payment', 'pending_acceptance')
              AND created_at <= DATE_SUB(NOW(), INTERVAL ? HOUR)
            LIMIT 200
        ");
        $stmt->execute([$hours]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * T25-01: پرونده‌های ارجاع‌شده به ادمین که بیش از SLA بی‌تصمیم مانده‌اند (پیش‌فرض ۷۲ ساعت).
     * @return list<\stdClass>
     */
    public function getStaleAdminEscalations(): array
    {
        $hoursValue = setting('story_admin_escalation_sla_hours', 72);
        $hours = max(1, (int)(is_numeric($hoursValue) ? $hoursValue : 72));
        $stmt = $this->db->prepare("
            SELECT id FROM story_orders
            WHERE status IN ('dispute','escalated_to_admin')
            AND updated_at <= DATE_SUB(NOW(), INTERVAL ? HOUR)
            LIMIT 200
        ");
        $stmt->execute([$hours]);
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * T25-01: سفارش‌های پذیرفته‌شده که مهلت انتشارشان گذشته و هنوز مدرک نداده‌اند
     * @return list<\stdClass>
     */
    public function getExpiredPublishDeadlines(): array
    {
        $stmt = $this->db->prepare("
            SELECT id FROM story_orders
            WHERE status = 'accepted'
            AND publish_deadline_at IS NOT NULL
            AND publish_deadline_at <= NOW()
            LIMIT 200
        ");
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * تولید کد تأیید
     */
    public function generateVerificationCode(): string
    {
        return 'CK-' . \strtoupper(\substr(\md5(\random_bytes(16)), 0, 6));
    }

    /**
     * FIX-STATUS-ENUM: به StoryOrderStatus::labelsMap() delegate می‌شود — منبع
     * واحد برچسب سفارش استوری (مصوب مالک: مهاجرت سه‌گانه به الگوی Enum).
     * امضای عمومی بدون تغییر؛ قرارداد بستهٔ ۱۷ کلیدی توسط
     * StoryOrderModelTest پین شده است.
     *
     * @return array<string, string>
     */
    public function statusLabels(): array
    {
        return StoryOrderStatus::labelsMap();
    }

    /**
     * FIX-STATUS-ENUM: به StoryOrderStatus::badgesMap() delegate می‌شود (منبع واحد).
     *
     * @return array<string, string>
     */
    public function statusClasses(): array
    {
        return StoryOrderStatus::badgesMap();
    }
}
