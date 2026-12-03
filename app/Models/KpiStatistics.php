<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;

/**
 * KpiStatistics Model — KPI Dashboard Data Access Layer
 * 
 * مسئولیت: محاسبه KPI های سیستم و داشبورد کلی.
 * استفاده می‌شود در: AnalyticsQueryService
 */
class KpiStatistics extends Model
{
    /**
     * نام جدول (الزام قرارداد Core\\Model).
     * این مدل عمدتاً از کوئری‌های خام استفاده می‌کند، اما برای سازگاری با
     * متدهای پایه‌ی Model، جدول مرجع آن تعریف می‌شود.
     */
    protected static string $table = 'users';

    public function __construct(\Core\Database $db) {
        parent::__construct($db);
    }

    /**
     * نرخ رشد کاربران ماهانه
     */
    /** @return list<array<string, mixed>> */
    public function getMonthlyUserGrowth(int $months = 12): array
    {
        $stmt = $this->db->prepare(
            "SELECT 
                DATE_FORMAT(created_at, '%Y-%m') as month,
                COUNT(*) as new_users
             FROM users
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MONTH)
             GROUP BY DATE_FORMAT(created_at, '%Y-%m')
             ORDER BY month DESC"
        );
        $stmt->execute([$months]);
        return $this->fetchAssocList($stmt);
    }

    /**
     * نرخ تحقق KYC
     */
    public function getKycCompletionRate(): float
    {
        $stmt = $this->db->prepare(
            "SELECT 
                SUM(CASE WHEN kyc_status = 'verified' THEN 1 ELSE 0 END) / COUNT(*) * 100 as rate
             FROM users
             WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 YEAR)"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * میانگین مدت زمان تحقق KYC (ساعت)
     */
    public function getAverageKycVerificationTime(): float
    {
        // 🛡️ FIX-S12-5 (بچ S12): نام جدول شبح «kyc_verification» (مفرد) — در اسکیما
        // موجود نیست (اثبات: information_schema) و کوئری همیشه SQLSTATE 42S02 می‌داد؛
        // فراخوانندهٔ getDashboardSummary/getKeyKpis بدون catch بود. جدول واقعی
        // «kyc_verifications» است (هم‌خانوادهٔ FIX راند ۷۷).
        $stmt = $this->db->prepare(
            "SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, updated_at)) as avg_hours
             FROM kyc_verifications
             WHERE status = 'verified'"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * نسبت فعالیت کاربران
     *
     * 🛡️ FIX-S31-36a: مخرجِ قبلی «کاربران تازه‌ثبت‌نام‌شدهٔ ۳۰ روز اخیر» بود و
     * نسبت را بی‌معنا و بالای ۱۰۰٪ می‌برد (۴۰۰ کاربر فعال ÷ ۱۰ تازه‌وارد =
     * ۴۰۰۰٪). مخرجِ انتخابی: «کل کاربران ثبت‌نام‌شده» (همهٔ ردیف‌های users) —
     * چون مخرجِ «فعال‌های همان پنجره» همان کوئریِ صورت است و عدد را همیشه
     * ۱۰۰٪ قفل می‌کند؛ مخرج کل، این متریک را به «سهم کاربران فعال از کل»
     * (stickiness واقعی) تبدیل می‌کند.
     */
    public function getUserActivityRatio(): float
    {
        $stmt = $this->db->prepare(
            "SELECT 
                (SELECT COUNT(DISTINCT user_id) FROM activity_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                / NULLIF((SELECT COUNT(*) FROM users), 0) * 100 as ratio"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * متوسط تراکنش به ازای هر کاربر
     */
    public function getAverageTransactionPerUser(): float
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) / (SELECT COUNT(DISTINCT user_id) FROM transactions) as avg
             FROM transactions"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * آمار تسک‌ها
     */
    /** @return array<string, mixed> */
    public function getTaskStats(): array
    {
        $stmt = $this->db->prepare(
            "SELECT 
                COUNT(*) as total,
                COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) as active,
                COALESCE(SUM(CASE WHEN status = 'completed' AND DATE(updated_at) = CURDATE() THEN 1 ELSE 0 END), 0) as completed_today,
                COALESCE(SUM(CASE WHEN status = 'completed' AND updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END), 0) as completed_week,
                COALESCE(SUM(CASE WHEN status = 'completed' AND updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END), 0) as completed_month,
                -- FIX-QA5-1: کلید «completed_total» برای شمارندهٔ «تسک انجامشده» صفحهٔ اصلی
                COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) as completed_total,
                COALESCE(SUM(CASE WHEN status = 'pending_review' THEN 1 ELSE 0 END), 0) as pending_verification,
                COALESCE(SUM(CASE WHEN status = 'fraud_detected' THEN 1 ELSE 0 END), 0) as fraud_detected
             FROM ads WHERE deleted_at IS NULL"
        );
        $stmt->execute();
        $stats = $this->fetchAssoc($stmt);

        $platforms = $this->db->prepare(
            "SELECT platform, COUNT(*) as count FROM ads WHERE deleted_at IS NULL GROUP BY platform ORDER by count DESC"
        );
        $platforms->execute();
        $stats['by_platform'] = $platforms->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $types = $this->db->prepare(
            "SELECT type, COUNT(*) as count FROM ads WHERE deleted_at IS NULL GROUP BY type ORDER by count DESC"
        );
        $types->execute();
        $stats['by_type'] = $types->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        return $stats;
    }

    /**
     * آمار تیکت‌ها
     *
     * 🛡️ FIX-S31-36b: پیش‌فرند جعلی «۲.۵ ساعت» حذف شد — وقتی داده‌ای نیست
     * میانگین null (نامشخص) برمی‌گردد، نه عدد ساختگی؛ «?: 2.5» پاسخِ واقعیِ
     * صفر (پاسخِ همان دقیقه) را هم می‌بلعید. «اولین پاسخ» = نخستین پیامِ
     * ادمین در ticket_messages (is_admin=1) — created_at→last_reply_at فقط
     * آخرین رفت‌وبرگشت بود، نه پاسخِ اول. وضعیت «در حال بررسی» هم اکنون با
     * مقدار واقعیِ ENUM (status='in_progress' از 2026_07_16_0019) شمرده
     * می‌شود — قبلاً status='pending' (یعنی «در انتظار بررسی») به اشتباه
     * «در حال بررسی» شمرده می‌شد.
     */
    /** @return array<string, mixed> */
    public function getTicketStats(): array
    {
        $open = 0;
        $in_progress = 0;
        $total = 0;
        $avg_response_hours = null;

        try {
            $stmt = $this->db->prepare(
                "SELECT 
                    COUNT(*) as total,
                    COALESCE(SUM(CASE WHEN t.status = 'open' THEN 1 ELSE 0 END), 0) as open,
                    COALESCE(SUM(CASE WHEN t.status = 'in_progress' THEN 1 ELSE 0 END), 0) as in_progress,
                    AVG(CASE WHEN fr.first_admin_reply IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, t.created_at, fr.first_admin_reply) END) / 60 as avg_hours
                 FROM tickets t
                 LEFT JOIN (
                    SELECT ticket_id, MIN(created_at) as first_admin_reply
                    FROM ticket_messages
                    WHERE is_admin = 1
                    GROUP BY ticket_id
                 ) fr ON fr.ticket_id = t.id"
            );
            $stmt->execute();
            $res = $this->fetchAssoc($stmt);
            if ($res !== []) {
                $total = int_value($res['total'] ?? 0);
                $open = int_value($res['open'] ?? 0);
                $in_progress = int_value($res['in_progress'] ?? 0);
                // «?? 2.5» مقدارِ NULL واقعیِ بی‌داده را به عدد جعلی تبدیل می‌کرد —
                // فقط مقدار عددی واقعی پذیرفته می‌شود؛ NULL باقی می‌ماند (نامشخص).
                $avgRaw = $res['avg_hours'] ?? null;
                $avg_response_hours = is_numeric($avgRaw) ? round(float_value($avgRaw), 1) : null;
            }
        } catch (\Throwable $e) {
            @error_log('[KPI] ticket_stats query failed: ' . $e->getMessage());
        }

        return [
            'open' => $open,
            'in_progress' => $in_progress,
            'total' => $total,
            'avg_response_hours' => $avg_response_hours
        ];
    }

    /**
     * آمار کلاهبرداری
     */
    /** @return array<string, mixed> */
    public function getFraudStats(): array
    {
        $suspicious_users = 0;
        $blocked_today = 0;
        $silent_blacklisted = 0;
        $fraud_tasks_month = 0;
        $reports = 0;
        $detected = 0;

        try {
            $suspicious_users = (int)($this->db->query("SELECT COUNT(DISTINCT user_id) FROM user_fraud_flags")->fetchColumn() ?: 0);
        } catch (\Throwable $e) {
            @error_log('[KPI] suspicious_users query failed: ' . $e->getMessage());
        }

        try {
            // FIX-R36-W3 (F-A19a-12): کوئری قبلی «کاربرانی که امروز ثبت‌نام کرده‌اند و
            // الان مسدودند» را می‌شمرد (created_at) — نه «مسدودشده‌های امروز».
            // اکنون از banned_at واقعی جدول users استفاده می‌شود (نویسنده:
            // UserService::banUser users.status='banned', banned_at=NOW). برچسب KPI
            // در views/admin/kpi/index.php «بن امروز» است — یعنی دقیقاً بن.
            // (تعلیق‌های toggle مسیر ادمین در audit_trail ثبت می‌شوند، ستون مجزایی
            // برای suspended_at وجود ندارد — خارج از گسترهٔ این اصلاح بدون تغییر اسکیما.)
            $blocked_today = (int)($this->db->query("SELECT COUNT(*) FROM users WHERE status = 'banned' AND banned_at IS NOT NULL AND DATE(banned_at) = CURDATE()")->fetchColumn() ?: 0);
        } catch (\Throwable $e) {
            @error_log('[KPI] blocked_today query failed: ' . $e->getMessage());
        }

        try {
            $silent_blacklisted = (int)($this->db->query("SELECT COUNT(*) FROM blacklist")->fetchColumn() ?: 0);
        } catch (\Throwable $e) {
            @error_log('[KPI] silent_blacklisted query failed: ' . $e->getMessage());
        }

        try {
            $fraud_tasks_month = (int)($this->db->query("SELECT COUNT(*) FROM fraud_reports WHERE status = 'pending' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn() ?: 0);
        } catch (\Throwable $e) {
            @error_log('[KPI] fraud_tasks_month query failed: ' . $e->getMessage());
        }

        try {
            $stmt = $this->db->prepare(
                "SELECT 
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as reports,
                    SUM(CASE WHEN status = 'reviewed' THEN 1 ELSE 0 END) as detected
                 FROM fraud_reports"
            );
            $stmt->execute();
            $res = $this->fetchAssoc($stmt);
            if ($res !== []) {
                $reports = int_value($res['reports'] ?? 0);
                $detected = int_value($res['detected'] ?? 0);
            }
        } catch (\Throwable $e) {
            // 🛡️ FIX-S31-36h: catch قبلی خطا را بی‌صدا می‌بلعید — reports/detected
            // بدون هیچ ردی همیشه ۰ گزارش می‌شدند. هم‌الگوی بقیهٔ catchهای همین متد،
            // لاگ error_log با بافت فارسی (مدل logger ندارد؛ وابستگی سازنده فقط Database است).
            @error_log('[KPI] کوئری گزارش‌های تخلف (fraud_reports) شکست خورد — گزارش/بررسی‌شده صفر نمایش داده می‌شود: ' . $e->getMessage());
        }

        return [
            'suspicious_users' => $suspicious_users,
            'blocked_today' => $blocked_today,
            'silent_blacklisted' => $silent_blacklisted,
            'fraud_tasks_month' => $fraud_tasks_month,
            'reports' => $reports,
            'detected' => $detected
        ];
    }

    /**
     * نسبت تسک‌های تکمیل شده
     *
     * 🧹 FIX-COSMET-26 (X1/خارج از لنز): منبع واقعی جایگزین جدول legacy custom_tasks
     * (نویسنده: ۰ — همیشه صفر) شد: سهم اجراهایی که از وضعیت‌های نهایی به
     * تأیید/تسویه توافقی رسیده‌اند (approved+resolved_split از کل نهایی‌ها).
     * بدون ردیف نهایی ⇒ ۰ (همان قرارداد خروجی float قبلی).
     */
    public function getTaskCompletionRate(): float
    {
        $stmt = $this->db->prepare(
            "SELECT 
                SUM(CASE WHEN status IN ('approved','resolved_split') THEN 1 ELSE 0 END) / NULLIF(COUNT(*), 0) * 100 as rate
             FROM custom_task_submissions
             WHERE status IN ('approved','rejected','resolved_split','expired')"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * میانگین زمان تسک (ساعت)
     *
     * 🧹 FIX-COSMET-26 (X1/خارج از لنز): منبع واقعی — زمان از ساخت اجرا تا
     * بازبینی نهایی (COALESCE(approved_at, reviewed_at)، هم‌فرمول میانگین
     * BEHAV1-01 در CustomTaskAnalyticsModel) روی اجراهای تأییدشده/تسویه توافقی.
     */
    public function getAverageTaskDuration(): float
    {
        $stmt = $this->db->prepare(
            "SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, COALESCE(approved_at, reviewed_at))) as avg_hours
             FROM custom_task_submissions
             WHERE status IN ('approved', 'resolved_split')
               AND COALESCE(approved_at, reviewed_at) IS NOT NULL"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * نسبت تغییر کاربران (Churn Rate)
     *
     * 🛡️ FIX-S31-36c: «نرخ موجودیِ غیرفعال» (حساب‌های inactive/تعلیق‌شده از کل —
     * بن‌شده‌ها هم حذف می‌شدند) churn نیست. اکنون ریزشِ زمان‌پنجره‌ای واقعی:
     * کاربرانی که در پنجرهٔ قبلی (۶۰ تا ۳۰ روز قبل) فعال بوده‌اند ولی در پنجرهٔ
     * جاری (۳۰ روز اخیر) هیچ فعالیتی ندارند ÷ فعال‌های پنجرهٔ قبلی. کاربران
     * بن‌شده هم در صورت رهاکردنِ فعالیت، ریزش حساب می‌شوند (خروجشان واقعی
     * است و از صورت حذف نمی‌شوند). منبع: activity_logs (user_id + created_at).
     */
    public function getChurnRate(): float
    {
        $stmt = $this->db->prepare(
            "SELECT
                COUNT(DISTINCT prev.user_id) as prev_active,
                COUNT(DISTINCT CASE WHEN curr.user_id IS NULL THEN prev.user_id END) as churned
             FROM (
                SELECT DISTINCT user_id FROM activity_logs
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
                  AND created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
             ) prev
             LEFT JOIN (
                SELECT DISTINCT user_id FROM activity_logs
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
             ) curr ON curr.user_id = prev.user_id"
        );
        $stmt->execute();
        $row = $this->fetchAssoc($stmt);
        $prevActive = int_value($row['prev_active'] ?? 0);
        if ($prevActive === 0) {
            return 0.0;
        }
        $churned = int_value($row['churned'] ?? 0);
        return round($churned / $prevActive * 100, 2);
    }

    /**
     * 🛡️ FIX-S31-36d: این متریک «نرخ تبدیل» نیست — صورتِ آن اجراهای تأییدشده
     * و مخرجِ آن آگهی‌های متمایز است؛ یعنی «میانگین اجرای موفق به ازای هر
     * آگهی» (نرخ اجرا / Execution Rate) است، نه تبدیل کاربر. نام متد/کلیدِ
     * conversion_rate برای سازگاری API (getKeyKpis/خروجی JSON) حفظ شد؛
     * برچسب ویو به «نرخ اجرا» تغییر کرد.
     */
    public function getConversionRate(): float
    {
        $stmt = $this->db->prepare(
            "SELECT 
                (COUNT(CASE WHEN te.status = 'approved' THEN 1 END) / COUNT(DISTINCT a.id) * 100) as rate
             FROM ads a
             LEFT JOIN social_task_executions te ON a.id = te.ad_id
             WHERE a.deleted_at IS NULL"
        );
        $stmt->execute();
        return (float) ($stmt->fetchColumn() ?? 0);
    }

    /**
     * تسک‌ها بر اساس پلتفرم
     */
    /** @return list<array<string, mixed>> */
    public function getTasksByPlatform(): array
    {
        $stmt = $this->db->prepare(
            "SELECT platform, COUNT(*) as count 
             FROM ads WHERE deleted_at IS NULL 
             GROUP BY platform ORDER BY count DESC"
        );
        $stmt->execute();
        return $this->fetchAssocList($stmt);
    }

    /**
     * فعالیت ساعتی
     */
    /** @return array<int, int> */
    public function getHourlyActivity(int $days = 30): array
    {
        $stmt = $this->db->prepare(
            "SELECT HOUR(created_at) as hour, COUNT(*) as count
             FROM social_task_executions
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY HOUR(created_at)
             ORDER BY hour ASC"
        );
        $stmt->execute([$days]);
        $rows = $this->fetchAssocList($stmt);

        $result = array_fill(0, 24, 0);
        foreach ($rows as $row) {
            $hour = int_value($row['hour'] ?? 0);
            $result[$hour] = int_value($row['count'] ?? 0);
        }

        return $result;
    }

    /**
     * آمار سرمایه‌گذاری
     *
     * 🛡️ FIX-S31-36f: جمع‌های تختِ amount/profit/total_loss ارزها را قاطی
     * می‌کنند (تومان + تتر = عدد بی‌معنا). علاوه بر کلیدهای CASE موجود
     * (FIX-R7)، سود خالص و ضرر هم per-currency برگردانده می‌شوند و آرایهٔ
     * by_currency (GROUP BY currency) برای مصرف‌کنندگان جدید اضافه شد؛
     * ویو ردیف‌های مستقل تومان/تتر رندر می‌کند.
     */
    /** @return array<string, mixed> */
    public function getInvestmentStats(): array
    {
        $stmt = $this->db->prepare(
            "SELECT 
                COALESCE(SUM(amount), 0) as total_investment,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status = 'matured' THEN 1 ELSE 0 END) as matured,
                COALESCE(SUM(profit), 0) as total_profit,
                -- FIX-R7: جمع‌های per-currency — سبد تومان/تتر مستقل (جمع تخت legacy بالا
                -- برای مصرف‌کنندگان فعلی حفظ شد ولی با سبد مخلوط بی‌معناست).
                COALESCE(SUM(CASE WHEN currency = 'usdt' THEN amount ELSE 0 END), 0) as total_investment_usdt,
                COALESCE(SUM(CASE WHEN currency = 'irt' THEN amount ELSE 0 END), 0) as total_investment_irt,
                COALESCE(SUM(CASE WHEN currency = 'usdt' THEN profit ELSE 0 END), 0) as total_profit_usdt,
                COALESCE(SUM(CASE WHEN currency = 'irt' THEN profit ELSE 0 END), 0) as total_profit_irt,
                -- 🛡️ FIX-S31-36f: ضرر و سود خالصِ هر ارز (جمع تختِ این دو، ارزها را قاطی می‌کند)
                COALESCE(SUM(CASE WHEN currency = 'usdt' THEN total_loss ELSE 0 END), 0) as total_loss_usdt,
                COALESCE(SUM(CASE WHEN currency = 'irt' THEN total_loss ELSE 0 END), 0) as total_loss_irt,
                (COALESCE(SUM(CASE WHEN currency = 'usdt' THEN profit ELSE 0 END), 0)
                    - COALESCE(SUM(CASE WHEN currency = 'usdt' THEN total_loss ELSE 0 END), 0)) as net_profit_usdt,
                (COALESCE(SUM(CASE WHEN currency = 'irt' THEN profit ELSE 0 END), 0)
                    - COALESCE(SUM(CASE WHEN currency = 'irt' THEN total_loss ELSE 0 END), 0)) as net_profit_irt
             FROM investments WHERE deleted_at IS NULL"
        );
        $stmt->execute();
        $stats = $this->fetchAssoc($stmt);

        // 🛡️ FIX-S31-36f: سطر per-currency با GROUP BY — مبنای رندر ردیف‌های ارزی ویو
        $perCurrency = $this->db->prepare(
            "SELECT currency,
                    COUNT(*) as count,
                    COALESCE(SUM(amount), 0) as total_investment,
                    COALESCE(SUM(profit), 0) as total_profit,
                    COALESCE(SUM(total_loss), 0) as total_loss,
                    (COALESCE(SUM(profit), 0) - COALESCE(SUM(total_loss), 0)) as net_profit
             FROM investments
             WHERE deleted_at IS NULL
             GROUP BY currency"
        );
        $perCurrency->execute();
        $byCurrency = [];
        foreach ($this->fetchAssocList($perCurrency) as $row) {
            $byCurrency[strtolower(str_value($row['currency'] ?? ''))] = $row;
        }
        $stats['by_currency'] = $byCurrency;

        return $stats;
    }

    /**
     * آمار ارجاع (Referral Stats)
     *
     * 🛡️ FIX-S31-36g: کمیسیونِ «pending» هنوز تسویه نشده و شمردنش جمع را
     * متورم می‌کرد. مقادیر ENUM واقعی referral_commissions:
     * pending|paid|cancelled — معادلِ «completed» در این اسکیما «paid» است؛
     * پس فقط ردیف‌های paid جمع می‌شوند.
     */
    /** @return array<string, mixed> */
    public function getReferralStats(): array
    {
        $stmt = $this->db->prepare(
            "SELECT 
                (SELECT COUNT(*) FROM users WHERE referred_by IS NOT NULL) as total,
                (SELECT COUNT(*) FROM users WHERE referred_by IS NOT NULL) as total_referrals,
                -- 🛡️ FIX-S31-36g: فقط کمیسیون‌های تسویه‌شده (paid) — pending تعلق نگرفته
                (SELECT COALESCE(SUM(commission_amount), 0) FROM referral_commissions WHERE status = 'paid') as total_commissions,
                (SELECT COALESCE(SUM(commission_amount), 0) FROM referral_commissions WHERE status = 'paid') as total_commission"
        );
        $stmt->execute();
        return $this->fetchAssoc($stmt);
    }

    /**
     * کاربران برتر
     *
     * 🛡️ FIX-S31-37c: این تجمیع سنگین (JOIN تراکنش‌ها + دو زیرکوئری کمیسیون
     * به‌ازای هر کاربر) در هر بارگذاری داشبورد اجرا می‌شد — نتیجهٔ تجمیع‌شده
     * ۱۰ ثانیه کش می‌شود (کاهش بار DB در هر بارگذاری داشبورد؛ TTL صریحِ
     * ثانیه‌محور — FIX-S32R2-4؛ ادعای قدیمیِ «۱۰ دقیقه» قرائتِ fallback بود).
     * 🛡️ FIX-S31-36g: کمیسیون ارجاع فقط با status='paid' (تسویه‌شده) جمع
     * می‌شود — pending هنوز تعلق نگرفته (ENUM: pending|paid|cancelled).
     */
    /** @return list<array<string, mixed>> */
    public function getTopUsers(int $limit = 20): array
    {
        // FIX-S32R2-4 (Section 32 closure — بستن بخش ۳۲): همان کلاس باگِ
        // FIX-S32R2-3 (UserService::getAdminStats) — cache() در اپِ بوت‌شده
        // CacheManager است که remember() را «ثانیه» می‌گیرد، اما fallback آن
        // (Core\Cache) آرگومان دومِ remember را «دقیقه» تفسیر می‌کرد ⇒ این
        // کلید در مسیر fallback به‌جای ۱۰ ثانیه تا ۱۰ دقیقه کهنه می‌ماند.
        // قصدِ کانونی TTL کوتاهِ ۱۰ ثانیه‌ای است (تازگی KPI)؛ الگوی get +
        // setSeconds روی هر دو نوع بازگشتیِ cache() ثانیه‌محور و یکسان است
        // (Core\Cache و CacheManager هر دو setSeconds با قرارداد exact-seconds
        // دارند — FIX-8a). پسوند کلید هم از «10m» گمراه‌کننده به «10s» تصحیح
        // شد تا مدخل‌های کهنِ دقیقه‌محور بازیابی نشوند.
        $cacheKey = "kpi:top_users:10s:{$limit}";
        $cached = cache()->get($cacheKey);
        if (is_array($cached)) {
            // مسیر عادی round-trip (JSON با assoc=true) — list<array> عیناً برمی‌گردد
            return $cached;
        }
        if (is_object($cached)) {
            // مسیر دفاعی serialize/stdClass — ردیف‌ها به آرایهٔ associ برگردند
            return array_map(static fn($row) => (array) $row, (array) $cached);
        }
        // S32-4b (بازبینی مالی مستقل): نوع‌های درآمدیِ واقعاً نوشته‌شده —
        // ('task_reward','reward','earning') هیچ نویسنده‌ای نداشت؛
        // task_reward برای legacy-tolerance ماند.
        // (کامنت بیرون SQL — Database/prepare خط‌ها را می‌شکند و -- داخل SQL باقی‌مانده را می‌بلعد.)
        $stmt = $this->db->prepare(
            "SELECT u.id, u.full_name, u.email, u.level_slug,
                        COALESCE(SUM(CASE WHEN t.status = 'completed' AND t.type IN ('escrow_partial_payout','referral_commission','level_earning_bonus','task_reward') THEN t.amount ELSE 0 END), 0) as task_earnings,
                        COALESCE((SELECT SUM(rc.commission_amount) FROM referral_commissions rc WHERE rc.referrer_id = u.id AND rc.status = 'paid'), 0) as commission_earnings,
                        (COALESCE(SUM(CASE WHEN t.status = 'completed' AND t.type IN ('escrow_partial_payout','referral_commission','level_earning_bonus','task_reward') THEN t.amount ELSE 0 END), 0)
                         + COALESCE((SELECT SUM(rc.commission_amount) FROM referral_commissions rc WHERE rc.referrer_id = u.id AND rc.status = 'paid'), 0)) as total_amount
                 FROM users u
                 LEFT JOIN transactions t ON t.user_id = u.id
                 WHERE u.deleted_at IS NULL
                 GROUP BY u.id, u.full_name, u.email, u.level_slug
                 ORDER BY total_amount DESC
                 LIMIT ?"
        );
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        $rows = $this->fetchAssocList($stmt);
        try {
            cache()->setSeconds($cacheKey, $rows, 10);
        } catch (\Throwable) {
            // best-effort — شکست کش نباید آمار را خراب کند
        }
        return $rows;
    }

    /**
     * آمار لاتاری
     *
     * 🛡️ FIX-S31-36e: LEFT JOIN دورها×شرکت‌ها شمارشِ دورها را متورم می‌کرد (هر
     * دوره به‌ازایِ هر شرکت ×۱). اکنون دورها و شرکت‌ها با دو کوئری جدا و
     * بدون تورم شمرده می‌شوند؛ «رأی امروز» هم از lottery_votes واقعی خوانده
     * می‌شود (جدول موجود است — قبلاً مقدار ثابتِ ۰ بود).
     */
    /** @return array<string, mixed> */
    public function getLotteryStats(): array
    {
        $rounds = $this->db->prepare(
            "SELECT 
                COUNT(*) as total_rounds,
                COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) as active_rounds,
                -- FIX-QA5-1: شمارندهٔ «برنده قرعهکشی» صفحهٔ اصلی = دوره‌های تمام‌شده‌ای که برندهٔ قطعی دارند
                COALESCE(SUM(CASE WHEN status = 'completed' AND winner_user_id IS NOT NULL THEN 1 ELSE 0 END), 0) as completed_rounds
             FROM lottery_rounds
             WHERE deleted_at IS NULL AND COALESCE(is_deleted, 0) = 0"
        );
        $rounds->execute();
        $roundStats = $this->fetchAssoc($rounds);

        $parts = $this->db->prepare(
            "SELECT 
                COUNT(*) as participations,
                COALESCE(AVG(chance_score), 0) as avg_chance_score
             FROM lottery_participations
             WHERE COALESCE(is_deleted, 0) = 0"
        );
        $parts->execute();
        $partStats = $this->fetchAssoc($parts);

        // 🛡️ FIX-S31-36e: رأی‌های امروز — شمارش واقعی از lottery_votes
        $votes = $this->db->prepare(
            "SELECT COUNT(*) FROM lottery_votes
             WHERE COALESCE(is_deleted, 0) = 0 AND created_at >= CURDATE()"
        );
        $votes->execute();
        $votesToday = int_value($votes->fetchColumn() ?: 0);

        $stats = array_merge($roundStats, $partStats);
        $stats['total_participants'] = int_value($partStats['participations'] ?? 0);
        $stats['votes_today'] = $votesToday;

        return $stats;
    }

    /**
     * ثبت‌نام روزانه
     */
    /** @return list<array<string, mixed>> */
    public function getDailyRegistrations(int $days = 30): array
    {
        $stmt = $this->db->prepare(
            "SELECT DATE(created_at) as date, COUNT(*) as count 
             FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY) AND deleted_at IS NULL
             GROUP BY DATE(created_at) ORDER BY date ASC"
        );
        $stmt->execute([$days]);
        return $this->fetchAssocList($stmt);
    }

    /**
     * درآمد روزانه
     */
    /** @return list<array<string, mixed>> */
    public function getDailyRevenue(int $days = 30, ?string $currency = null): array
    {
        $curr = strtoupper($currency ?: 'IRT');
        // S32-4b (بازبینی مالی مستقل): کارمزدهای واقعاً نوشته‌شده اضافه شدند —
        // platform_fee (برداشت) و escrow_dispute_platform_fee (داور).
        $stmt = $this->db->prepare(
            "SELECT DATE(created_at) as date, COALESCE(SUM(amount), 0) as total
             FROM transactions 
             WHERE type IN ('commission_site','tax','fee','platform_fee','escrow_dispute_platform_fee') AND status = 'completed' AND currency = ?
             AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY DATE(created_at) ORDER BY date ASC"
        );
        $stmt->execute([$curr, $days]);
        return $this->fetchAssocList($stmt);
    }

    /**
     * واریز و برداشت روزانه
     */
    /** @return array{deposits: list<array<string, mixed>>, withdrawals: list<array<string, mixed>>} */
    public function getDailyDepositsWithdrawals(int $days = 30, ?string $currency = null): array
    {
        $curr = strtoupper($currency ?: 'IRT');
        $deposits = $this->db->prepare(
            "SELECT DATE(created_at) as date, COALESCE(SUM(amount), 0) as total
             FROM transactions WHERE type = 'deposit' AND status = 'completed' AND currency = ?
             AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY DATE(created_at) ORDER BY date ASC"
        );
        $deposits->execute([$curr, $days]);

        $withdrawals = $this->db->prepare(
            "SELECT DATE(created_at) as date, COALESCE(SUM(amount), 0) as total
             FROM transactions WHERE type = 'withdraw' AND status = 'completed' AND currency = ?
             AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
             GROUP BY DATE(created_at) ORDER BY date ASC"
        );
        $withdrawals->execute([$curr, $days]);

        return [
            'deposits' => $deposits->fetchAll(\PDO::FETCH_ASSOC) ?: [],
            'withdrawals' => $withdrawals->fetchAll(\PDO::FETCH_ASSOC) ?: []
        ];
    }

    /**
     * تسک‌های تکمیل‌شده روزانه
     */
    /** @return list<array<string, mixed>> */
    public function getDailyCompletedTasks(int $days = 30): array
    {
        $stmt = $this->db->prepare(
            "SELECT date, SUM(count) as count FROM (
                SELECT DATE(completed_at) as date, COUNT(*) as count FROM social_task_executions WHERE status = 'completed' AND completed_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY DATE(completed_at)
                UNION ALL
                SELECT DATE(completed_at) as date, COUNT(*) as count FROM seo_executions WHERE status = 'completed' AND completed_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY DATE(completed_at)
                UNION ALL
                SELECT DATE(approved_at) as date, COUNT(*) as count FROM custom_task_submissions WHERE status = 'approved' AND approved_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY DATE(approved_at)
            ) combined
            GROUP BY date ORDER BY date ASC"
        );
        $stmt->execute([$days, $days, $days]);
        return $this->fetchAssocList($stmt);
    }

    /**
     * دریافت KPI های کلیدی
     */
    /** @return array<string, mixed> */
    public function getKeyKpis(): array
    {
        return [
            'kyc_completion_rate' => $this->getKycCompletionRate(),
            'user_activity_ratio' => $this->getUserActivityRatio(),
            'task_completion_rate' => $this->getTaskCompletionRate(),
            'churn_rate' => $this->getChurnRate(),
            'conversion_rate' => $this->getConversionRate(),
            'monthly_user_growth' => $this->getMonthlyUserGrowth(12),
        ];
    }

    /**
     * داشبورد خلاصه
     */
    /** @return array<string, mixed> */
    public function getDashboardSummary(): array
    {
        return [
            'key_kpis' => $this->getKeyKpis(),
            'kyc_completion_rate' => $this->getKycCompletionRate(),
            'avg_kyc_time_hours' => $this->getAverageKycVerificationTime(),
            'avg_transaction_per_user' => $this->getAverageTransactionPerUser(),
            'avg_task_duration' => $this->getAverageTaskDuration(),
            'churn_rate' => $this->getChurnRate(),
            'conversion_rate' => $this->getConversionRate(),
        ];
    }
}
