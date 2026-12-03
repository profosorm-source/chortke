<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\UserLevel;
use App\Services\Settings\AppSettings;

class UserLevelQueryService
{
    private UserLevel $levelModel;
    private \Core\Database $db;

    public function __construct(
        UserLevel $levelModel,
        \Core\Database $db
    ) {
        $this->levelModel = $levelModel;
        $this->db = $db;
    }

    /**
     * @return array<int, object>
     */
    public function getUserLevels(): array
    {
        return $this->levelModel->getAllActive();
    }

    public function getUserBonuses(int $userId): \stdClass
    {
        // 🛡️ FIX-X133 (B4 — راند 37): این متد قبلاً استاب جعلی بود — برای همهٔ
        // کاربران مقادیر ثابت ۱۰٪/۵٪ برمی‌گرداند بدون نگاه به سطح واقعی →
        // صفحهٔ سطح به همه دروغ می‌گفت. اکنون مزایا از ردیف واقعی user_levels
        // سطح فعلی کاربر خوانده می‌شود (سطح بدون ردیف = همه صفر — صفر ادعا).
        $db = $this->db;
        $row = $db->fetch(
            "SELECT l.earning_bonus_percent, l.referral_bonus_percent,
                    l.daily_task_limit_bonus, l.withdrawal_limit_bonus,
                    l.priority_support, l.special_badge
             FROM users u
             JOIN user_levels l ON l.slug = u.level_slug AND l.is_active = 1
             WHERE u.id = ? LIMIT 1",
            [$userId]
        );

        return (object)[
            'earning_bonus_percent'   => (float)($row->earning_bonus_percent ?? 0),
            'referral_bonus_percent'  => (float)($row->referral_bonus_percent ?? 0),
            'withdrawal_limit_bonus'  => (float)($row->withdrawal_limit_bonus ?? 0),
            'daily_task_limit_bonus'  => (int)($row->daily_task_limit_bonus ?? 0),
            'priority_support'        => (bool)($row->priority_support ?? false),
            'special_badge'           => (bool)($row->special_badge ?? false),
        ];
    }

    /**
     * 🛡️ FIX-X139 (D3 — راند 37): درصد واقعی پاداش درآمد سطح فعلی کاربر.
     * نقطهٔ اتصال واحد برای همهٔ مسیرهای پرداخت درآمد (تسک اجتماعی/سفارشی).
     */
    public function getEarningBonusPercent(int $userId): float
    {
        try {
            $db = $this->db;
            $pct = $db->fetchColumn(
                "SELECT l.earning_bonus_percent FROM users u
                 JOIN user_levels l ON l.slug = u.level_slug AND l.is_active = 1
                 WHERE u.id = ? LIMIT 1",
                [$userId]
            );
            return $pct === null ? 0.0 : max(0.0, (float)$pct);
        } catch (\Throwable $e) {
            return 0.0; // fail-closed: بدون تنظیم سطح، هیچ پاداشی پرداخت نمی‌شود
        }
    }

    /**
     * 🛡️ FIX-X139 (D3 — راند 37): درصد واقعی پاداش کمیسیون معرفی سطح فعلی کاربر.
     */
    public function getReferralBonusPercent(int $userId): float
    {
        try {
            $db = $this->db;
            $pct = $db->fetchColumn(
                "SELECT l.referral_bonus_percent FROM users u
                 JOIN user_levels l ON l.slug = u.level_slug AND l.is_active = 1
                 WHERE u.id = ? LIMIT 1",
                [$userId]
            );
            return $pct === null ? 0.0 : max(0.0, (float)$pct);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /**
     * 🛡️ FIX-X137 (D4 — راند 37): ضریب XP کاربران سطح‌بالا (جانشین سالمِ
     * vip_task_multiplier مرده). اگر سطح فعلی کاربر به آستانهٔ تنظیم‌شده رسیده
     * باشد، مقدار تنظیم xp_level_multiplier (پیش‌فرض ۱.۵) برگردانده می‌شود.
     */
    public function getLevelXpMultiplier(int $userId): float
    {
        try {
            $mult = float_value(\setting('xp_level_multiplier', 1.5) ?: 1.5);
            if ($mult <= 1.0) return 1.0;
            $minSort = float_value(\setting('xp_level_multiplier_min_sort', 30) ?? 30);
            $db = $this->db;
            $sort = $db->fetchColumn(
                "SELECT l.sort_order FROM users u
                 JOIN user_levels l ON l.slug = u.level_slug AND l.is_active = 1
                 WHERE u.id = ? LIMIT 1",
                [$userId]
            );
            return ($sort !== null && (float)$sort >= $minSort) ? $mult : 1.0;
        } catch (\Throwable $e) {
            return 1.0;
        }
    }

    public function getProgress(int $userId): object
    {
        $db = $this->db;
        // 🛡️ FIX-X150 (B7 — راند 37): گیت‌های واقعی کاربر (روز فعال / تسک / درآمد)
        // هم خوانده می‌شوند تا جزئیات پیشرفت با همان شروطی که موتور ارتقا
        // (getEligibleLevel) اعمال می‌کند یکسان باشد — نه فقط XP.
        $user = $db->fetch(
            "SELECT u.level_slug, u.monthly_active_days, u.level_expires_at, u.level_type,
                    COALESCE(u.active_days_count, 0) AS active_days_count,
                    COALESCE(s.total_tasks, 0) AS total_tasks,
                    COALESCE(s.total_earned, 0) AS total_earned
             FROM users u
             LEFT JOIN user_stats s ON s.user_id = u.id
             WHERE u.id = ?
             LIMIT 1",
            [$userId]
        );

        // 🛡️ FIX-R50-N13 (راند ۵۰ — یافتهٔ N13): گیت‌های «تسک/درآمد» پیش از این فقط از
        // user_stats خوانده می‌شدند — جدولی که طبق T27-09 هیچ کدی به‌روزش نمی‌کند و
        // عملاً همیشه صفر است؛ موتور سطح از transactions می‌خواند
        // (UserLevelCommandService::getUserGateStats). اکنون نوار پیشرفت با همان منبع
        // و همان معنای max() موتور محاسبه می‌شود تا نمایش با شروط ارتقا ناسازگار
        // (صفر/ناخوانا) نباشد.
        // S32-4b (بازبینی مالی مستقل): نوع‌های درآمدیِ واقعاً نوشته‌شده — قبلاً
        // ('task_reward','reward','earning') بود که هیچ کدی نمی‌نویسد؛ گیت‌های
        // سطح همیشه صفر بودند. task_reward برای legacy-tolerance ماند.
        // (کامنت بیرون SQL — Database خط‌ها را می‌شکند و -- داخل SQL باقی‌مانده را می‌بلعد.)
        $txStats = $db->fetch(
            "SELECT COUNT(*) AS cnt,
                    COALESCE(SUM(CASE WHEN currency = 'irt'  THEN amount ELSE 0 END), 0) AS irt,
                    COALESCE(SUM(CASE WHEN currency = 'usdt' THEN amount ELSE 0 END), 0) AS usdt
             FROM transactions
             WHERE user_id = ? AND status = 'completed' AND type IN ('escrow_partial_payout','referral_commission','level_earning_bonus','task_reward')",
            [$userId]
        );
        $engineCompletedTasks = max((int)($user->total_tasks ?? 0), (int)($txStats->cnt ?? 0));
        $engineTotalEarning   = max((float)($user->total_earned ?? 0), (float)($txStats->irt ?? 0));
        
        $currentSlug = $user->level_slug ?? 'bronze';
        $currentLevel = $this->levelModel->findBySlug($currentSlug);
        
        if (!$currentLevel) {
            $currentLevel = (object)[
                'name' => ucfirst($currentSlug),
                'slug' => $currentSlug,
                'color' => '#c0c0c0',
                'icon' => 'workspace_premium'
            ];
        }

        $nextLevel = $this->levelModel->getNextLevel($currentSlug);

        // 🛡️ FIX-X134 (B1 — راند 37): نوار پیشرفت قبلاً «روزهای فعالیت ماهانه» را
        // می‌سنجید در حالی که موتور ارتقا (UserLevelCommandService::checkUpgrade)
        // فقط xp_global در برابر min_score را می‌خواند — یعنی نوارِ پیشرفت با
        // معیار واقعی ارتقا هیچ نسبتی نداشت و کاربر XP جمع می‌کرد ولی نوارش
        // تکان نمی‌خورد (قاتل انگیزه). اکنون دقیقاً همان یک معیارِ موتور اندازه‌گیری می‌شود.
        $totalXp = 0.0;
        try {
            $xpCol = $this->db->fetchColumn(
                "SELECT COALESCE(SUM(delta), 0) FROM score_events
                 WHERE entity_type = 'user' AND entity_id = ? AND domain = 'xp_global'",
                [$userId]
            );
            $totalXp = (float)($xpCol ?? 0);
        } catch (\Throwable $e) {
            $totalXp = 0.0;
        }

        $details = [];
        $overallProgress = 0;

        // 🛡️ FIX-X192 (راند ۴۹ — تصمیم کاربر: «فرمول نسبی»): درصد پیشرفت از مطلق
        // (XP ÷ حداقل سطح بعد) به نسبی تغییر کرد:
        //   (XP − حداقل سطح فعلی) ÷ (حداقل سطح بعد − حداقل سطح فعلی)
        // یعنی «پیشرفت داخل همین پله» — مثل استارتاپ: ورود به هر سطح، باک را از صفر
        // شروع می‌کند و هم‌زمان «چقدر تا پلهٔ بعدی مانده» صادقانه دیده می‌شود.
        // XP کمتر از حداقلِ سطح فعلی (سناریوی دستیِ ادمین) = ۰٪ صادقانه، نه منفی.
        $currentMin = (float)($currentLevel->min_score ?? 0);

        if ($nextLevel) {
            $minScore = (float)($nextLevel->min_score ?? 0);
            $stepSpan = $minScore - $currentMin;

            if ($stepSpan > 0) {
                $rawPercent = (($totalXp - $currentMin) / $stepSpan) * 100;
            } else {
                // دادهٔ ناسازگار (حداقل سطح بعد ≤ حداقل سطح فعلی): سقوط امن به فرمول مطلق
                $rawPercent = $minScore > 0 ? ($totalXp / $minScore) * 100 : 100;
            }
            $percent = (int)floor(max(0, min(100, $rawPercent)));

            $percent = max(0, min(100, $percent));

            $details = [
                (object)[
                    // X192: ردیف XP هم‌تراز با فرمول نسبی شد — «current» یعنی پیشرفت
                    // داخل همین پله (نه XP کل؛ XP کل جدا در total_xp برمی‌گردد و در
                    // کارت سطح نمایش داده می‌شود)، «required» یعنی ظرفیت همین پله.
                    'label' => 'XP این پله (تا سطح بعد)',
                    'current' => max(0.0, $totalXp - $currentMin),
                    'required' => $stepSpan > 0 ? $stepSpan : $minScore,
                    'percent' => $percent,
                ],
            ];

            // 🛡️ FIX-X150 (B7): گیت‌های دیگر سطح بعدی — فقط وقتی آستانه‌شان > ۰ است
            // (صفر = شرط غیرفعال، مثل موتور ارتقا). پیشرفت کلی = ضعیف‌ترین معیار
            // تا نوار «کلی» هرگز بهتر از واقعیت به نظر نرسد.
            $allPercents = [$percent];

            $minActiveDays = (int)($nextLevel->min_active_days ?? 0);
            if ($minActiveDays > 0) {
                $userDays = (int)($user->active_days_count ?? 0);
                $dPercent = (int)max(0, min(100, floor(($userDays / $minActiveDays) * 100)));
                $details[] = (object)[
                    'label' => 'روزهای فعال',
                    'current' => $userDays,
                    'required' => $minActiveDays,
                    'percent' => $dPercent,
                ];
                $allPercents[] = $dPercent;
            }

            $minTasks = (int)($nextLevel->min_completed_tasks ?? 0);
            if ($minTasks > 0) {
                // FIX-R50-N13: از معیار موتور (max آمار قدیمی، تعداد تراکنش‌های پاداش)
                $userTasks = $engineCompletedTasks;
                $tPercent = (int)max(0, min(100, floor(($userTasks / $minTasks) * 100)));
                $details[] = (object)[
                    'label' => 'تسک‌های تکمیل‌شده',
                    'current' => $userTasks,
                    'required' => $minTasks,
                    'percent' => $tPercent,
                ];
                $allPercents[] = $tPercent;
            }

            $minEarning = (float)($nextLevel->min_total_earning ?? 0);
            if ($minEarning > 0) {
                // FIX-R50-N13: از معیار موتور (max آمار قدیمی، مجموع پاداش‌های IRT)
                $userEarning = $engineTotalEarning;
                $ePercent = (int)max(0, min(100, floor(($userEarning / $minEarning) * 100)));
                $details[] = (object)[
                    'label' => 'درآمد کل (تومان)',
                    'current' => $userEarning,
                    'required' => $minEarning,
                    'percent' => $ePercent,
                ];
                $allPercents[] = $ePercent;
            }

            $percent = (int)min($allPercents);

            $percent = max(0, min(100, $percent));

            $overallProgress = $percent;
        } else {
            // 🛡️ X192 (راند ۴۹): سطح آخر (بدون «بعدی») = ۱۰۰٪ صادقانه —
            // «۰٪ ابدی» برای کاربر الماسی حس باگ می‌داد؛ بالا رسیدن باید دیده شود.
            $overallProgress = 100;
        }

        return (object)[
            'current' => $currentLevel,
            'next' => $nextLevel,
            'is_max' => !$nextLevel,
            'progress' => $overallProgress,
            'details' => $details,
            'total_xp' => $totalXp,
            'xp_multiplier' => $this->getLevelXpMultiplier($userId),
            'monthly_active_days' => $user->monthly_active_days ?? 0,
            // 🛡️ FIX-R50-N19 (راند ۵۰ — یافتهٔ N19): fallback قبلی 'earned' عضو
            // ENUM('auto','purchased','manual') ستون users.level_type نیست — مقداری
            // که هرگز از DB نمی‌آید و مقایسه‌های downstream را کور می‌کرد. عضو
            // درستِ معادلِ «سطحِ کسب‌شده» = 'auto' (+ migration بنکفیل NULL ها).
            'level_type' => $user->level_type ?? 'auto',
            'level_expires_at' => $user->level_expires_at ?? null
        ];
    }

    public function applyEarningBonus(int $userId, string $baseAmount): string
    {
        // 🛡️ FIX-X133: اکنون بر پایهٔ getUserBonuses واقعی (بالا) کار می‌کند.
        $bonuses = $this->getUserBonuses($userId);
        if ($bonuses->earning_bonus_percent <= 0) return $baseAmount;
        
        $percentStr = (string)$bonuses->earning_bonus_percent;
        $money = \Core\ValueObjects\Money::of($baseAmount, 'IRT');
        $bonusAmount = $money->percentage($percentStr);
        return $money->add($bonusAmount)->getAmount();
    }
}
