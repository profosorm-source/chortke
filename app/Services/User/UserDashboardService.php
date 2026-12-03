<?php

declare(strict_types=1);

namespace App\Services\User;

use Core\Database;
use App\Contracts\LoggerInterface;

use Core\Cache;

class UserDashboardService
{
    private function toObject(mixed $row): ?\stdClass
    {
        if ($row instanceof \stdClass) return $row;
        if (is_array($row)) return (object)$row;
        return null;
    }

    /** @return list<\stdClass> */
    private function toObjectArray(mixed $rows): array
    {
        if (!is_array($rows)) return [];
        $result = [];
        foreach ($rows as $row) {
            $object = $this->toObject($row);
            if ($object === null) throw new \UnexpectedValueException('Dashboard query returned an invalid row.');
            $result[] = $object;
        }
        return $result;
    }






    private \Core\Cache $cache;
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \Core\Cache $cache,
        \Core\Database $db,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {        $this->cache = $cache;
        $this->db = $db;
        // S5-L13 FIX: logger اختیاری برای حفظ سازگاری سازنده‌های دستی موجود
        $this->logger = $logger ?? new \App\Support\FallbackLogger();

        
        }

    /** @return array<string, mixed> */
    public function getStats(int $userId): array
    {
        $cacheKey = "user_dashboard_stats:{$userId}";
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            if (!is_array($cached)) throw new \UnexpectedValueException('Dashboard cache must contain an array.');
            return $cached;
        }

        // Optimized: Consolidated transaction statistics into a single query
        $todayStart = \date('Y-m-d 00:00:00');
        $todayEnd   = \date('Y-m-d 00:00:00', \strtotime('+1 day'));

        // 1. Transactions Summary
        //
        // BUGFIX-DASHBOARD-NAMED-PARAMS-2026-06:
        //   Core\Database->bindValue() binds each named parameter exactly
        //   once via PDO::bindValue(). With ATTR_EMULATE_PREPARES = false
        //   (set in createPdoConnection() for security), MySQL requires
        //   ONE bound value per occurrence — not per name. The previous
        //   query reused :start and :end in two SUM(CASE …) branches and
        //   was therefore failing every call with
        //     SQLSTATE[HY093]: Invalid parameter number
        //   which the surrounding try/catch swallowed silently, leaving
        //   the dashboard "earnings" chart and other metrics permanently
        //   at zero. We rewrite the query with positional ? placeholders
        //   that the binder can satisfy unambiguously.
        // S32-4b (بازبینی مالی مستقل) — نوع‌های درآمدیِ واقعاً نوشته‌شده و فیلتر
        // ارز «irt»: قبلاً ('task_reward','commission') بدون فیلتر ارز بود؛ هیچ
        // کدی آن نوع‌ها را نمی‌نویسد (پرداخت تسک: escrow_partial_payout؛ کمیسیون
        // ارجاع: referral_commission؛ پاداش سطح: level_earning_bonus) ⇒ «درآمد
        // ۳۰ روزه» همیشه صفر بود و کلیدهای _irt با USDT مخلوط می‌شدند.
        // task_reward صرفاً برای legacy-tolerance نگه داشته شد. (کامنت‌ها بیرون
        // SQLاند — Database خط‌های SQL را می‌شکند و -- داخل SQL باقی‌مانده را می‌بلعد.)
        $txSummary = $this->toObject($this->db->fetch("
            SELECT
                SUM(CASE WHEN type = 'deposit'  AND status = 'completed' AND currency = 'irt' AND created_at >= ? AND created_at < ? THEN amount ELSE 0 END) as today_deposit,
                SUM(CASE WHEN type = 'withdraw' AND status = 'completed' AND currency = 'irt' AND created_at >= ? AND created_at < ? THEN amount ELSE 0 END) as today_withdraw,
                COUNT(CASE WHEN status IN ('pending', 'processing') THEN 1 END) as pending_tx,
                SUM(CASE WHEN type IN ('escrow_partial_payout','referral_commission','level_earning_bonus','task_reward') AND status = 'completed' AND currency = 'irt' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN amount ELSE 0 END) as earnings_30d,
                SUM(CASE WHEN type = 'deposit'  AND status = 'completed' AND currency = 'irt' THEN amount ELSE 0 END) as total_deposits_irt,
                SUM(CASE WHEN type = 'withdraw' AND status = 'completed' AND currency = 'irt' THEN amount ELSE 0 END) as total_withdraws_irt
            FROM transactions
            WHERE user_id = ?",
            [$todayStart, $todayEnd, $todayStart, $todayEnd, $userId]
        ));
        if ($txSummary === null) $txSummary = new \stdClass();


        // 2. Wallet Info
        $walletInfo = $this->toObject($this->db->fetch("
            SELECT balance_irt, balance_usdt, locked_irt 
            FROM wallets 
            WHERE user_id = :uid LIMIT 1",
            ['uid' => $userId]
        ));
        if (!$walletInfo) {
            $walletInfo = (object)[
                'balance_irt' => 0.0,
                'balance_usdt' => 0.0,
                'locked_irt' => 0.0
            ];
        }

        // 3. Social Task Executions Statistics
        // S32-4b: جمع «درآمد تسک» فقط ردیف‌های IRT — ویو آن را «تومان» برچسب
        // می‌زند؛ ستون reward_currency (default 'irt') موجود است.
        $taskSummary = $this->toObject($this->db->fetch("
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                COALESCE(SUM(CASE WHEN status = 'approved' AND reward_currency = 'irt' THEN reward_amount ELSE 0 END), 0) as earned
            FROM social_task_executions
            WHERE executor_id = :uid",
            ['uid' => $userId]
        ));

        if ($taskSummary === null) $taskSummary = new \stdClass();

        // 4. Referral System Info
        // S5-L13 FIX (S33-B5 audit): متریک‌های واقعی — paid_count از کمیسیون‌های
        // پرداخت‌شده، pending_irt از کمیسیون‌های در انتظار (قبلاً صفر/کپی جعلی بودند).
        $referralSummary = $this->toObject($this->db->fetch("
            SELECT
                COUNT(*) as paid_count,
                COALESCE(SUM(commission_amount), 0) as total_earned_irt
            FROM referral_commissions
            WHERE referrer_id = :uid AND status = 'paid'",
            ['uid' => $userId]
        ));

        if ($referralSummary === null) $referralSummary = new \stdClass();

        $pendingIrt = (string)$this->db->fetchColumn("
            SELECT COALESCE(SUM(commission_amount), 0)
            FROM referral_commissions
            WHERE referrer_id = :uid AND status = 'pending'",
            ['uid' => $userId]
        );

        $referredCount = (int)$this->db->fetchColumn("
            SELECT COUNT(*) FROM users WHERE referred_by = :uid",
            ['uid' => $userId]
        );

        // 5. Campaigns (Active Ads) Info
        $campaignsCount = (int)$this->db->fetchColumn("
            SELECT COUNT(*) 
            FROM ads 
            WHERE user_id = :uid",
            ['uid' => $userId]
        );

        $recentCampaigns = $this->toObjectArray($this->db->fetchAll("
            SELECT id, title, platform, task_type, remaining_count, status, created_at
            FROM ads
            WHERE user_id = :uid
            ORDER BY id DESC LIMIT 5",
            ['uid' => $userId]
        ));

        // 6. User Level Slug
        $userLevel = $this->toObject($this->db->fetch("
            SELECT level_slug, level_expires_at, level_type 
            FROM users 
            WHERE id = :uid LIMIT 1",
            ['uid' => $userId]
        ));

        if ($userLevel === null) $userLevel = new \stdClass();

        // S5-L13 FIX (S33-B5 audit): progress همیشه صفر بود — اکنون از موتور
        // واقعی پیشرفت سطح (getProgress) خوانده می‌شود؛ در خرابی، صفر صادقانه
        // + لاگ (نه نمایش جعلی).
        $levelProgress = 0;
        try {
            $levelProgress = int_value($this->toObject(app(\App\Services\User\UserLevelQueryService::class)->getProgress($userId))->progress ?? 0);
        } catch (\Throwable $levelProgressError) {
            // S5-L13: خرابی = صفر صادقانه + لاگ؛ صفرِ نمایشی جعلی نیست چون از واقعیت خبر ندارد
            $this->logger->warning('dashboard.level_progress_unavailable', ['error' => $levelProgressError->getMessage()]);
        }

        // 7. Recent Transactions List
        $lastTransactions = $this->toObjectArray($this->db->fetchAll("
            SELECT id, type, currency, amount, status, created_at
            FROM transactions
            WHERE user_id = :uid
            ORDER BY id DESC LIMIT 10",
            ['uid' => $userId]
        ));

        // 8. BUGFIX-DASHBOARD-CHARTS-2026-06:
        //    Earnings time-series for the last 30 days.
        //
        //    The dashboard view (views/user/dashboard.php) wires four
        //    Chart.js canvases — "درآمد", "تسک‌ها", "پلتفرم", "مالی" —
        //    against `$chartLabels` / `$chartData` and `$platformLabels`
        //    / `$platformData`. The Controller reads those from
        //    `$stats['charts']['earnings']` and `$stats['charts']['platforms']`,
        //    but the service NEVER populated that key. The view therefore
        //    fell back to 30 zeros and the chart rendered as a flat line
        //    (reported by E2E as "income tab is empty"). We fill the gap
        //    here with one extra query per chart, each constrained to the
        //    user's own rows and bounded to 30 days for speed.
        $earningsRows = $this->toObjectArray($this->db->fetchAll("
            SELECT DATE(created_at) AS d,
                   COALESCE(SUM(amount), 0) AS v
              FROM transactions
             WHERE user_id   = :uid
               AND type      IN ('escrow_partial_payout','referral_commission','level_earning_bonus','task_reward')
               AND status    = 'completed'
               AND currency  = 'irt'
               AND created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
             GROUP BY DATE(created_at)
             ORDER BY DATE(created_at) ASC",
            ['uid' => $userId]
        ));

        // Build a dense 30-day series (fill zero on days with no rows so the
        // line chart shows a continuous x-axis, not a sparse one).
        /** @var array<string, float> $earningsByDate */
        $earningsByDate = [];
        if (is_array($earningsRows)) {
            foreach ($earningsRows as $r) {
                $earningsByDate[$r->d] = (float)$r->v;
            }
        }
        $earningsLabels = [];
        $earningsValues = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = \date('Y-m-d', \strtotime("-{$i} day") ?: time());
            $earningsLabels[] = \date('m-d', \strtotime($day) ?: time());
            $earningsValues[] = $earningsByDate[$day] ?? 0.0;
        }

        // 9. Platform breakdown for the doughnut chart — based on social
        //    task executions joined to ads to get the platform.
        //    We tolerate missing tables / columns by guarding with a try.
        $platformLabels = [];
        $platformValues = [];
        try {
            $platformRows = $this->toObjectArray($this->db->fetchAll("
                SELECT sa.platform AS p, COUNT(*) AS n
                  FROM social_task_executions ste
             LEFT JOIN ads sa ON sa.id = ste.ad_id
                 WHERE ste.executor_id = :uid
                   AND ste.status = 'approved'
              GROUP BY sa.platform
              ORDER BY n DESC
                 LIMIT 6",
                ['uid' => $userId]
            ));
            if (is_array($platformRows)) {
                foreach ($platformRows as $row) {
                    $platformLabels[] = (string)($row->p ?: 'سایر');
                    $platformValues[] = (int)$row->n;
                }
            }
        } catch (\Throwable $e) {
            // ads or social_task_executions might be missing on a
            // partially-migrated install — the view has its own fallback.
        }

        $stats = [
            'today_deposit'      => floatval($txSummary->today_deposit ?? 0),
            'today_withdraw'     => floatval($txSummary->today_withdraw ?? 0),
            'pending_tx'         => (int)($txSummary->pending_tx ?? 0),
            'earnings_30d'       => floatval($txSummary->earnings_30d ?? 0),
            'last_transactions'  => $lastTransactions,

            'wallet' => [
                'balance_irt' => (float)$walletInfo->balance_irt,
                'balance_usdt' => (float)$walletInfo->balance_usdt,
                'locked_irt' => (float)$walletInfo->locked_irt,
            ],
            'tasks' => [
                'completed' => (int)($taskSummary->completed ?? 0),
                'pending' => (int)($taskSummary->pending ?? 0),
                'rejected' => (int)($taskSummary->rejected ?? 0),
                'total' => (int)($taskSummary->total ?? 0),
                'earned' => floatval($taskSummary->earned ?? 0),
            ],
            'transactions' => [
                'total_deposits_irt' => floatval($txSummary->total_deposits_irt ?? 0),
                'total_withdraws_irt' => floatval($txSummary->total_withdraws_irt ?? 0),
                'pending_count' => (int)($txSummary->pending_tx ?? 0),
                'recent' => $lastTransactions,
            ],
            'campaigns' => [
                'total' => $campaignsCount,
                'recent' => $recentCampaigns,
            ],
            'level' => [
                'name' => strtoupper($userLevel->level_slug ?? 'silver'),
                'slug' => strtolower($userLevel->level_slug ?? 'silver'),
                'progress' => $levelProgress,
                'is_max' => ($userLevel->level_slug ?? 'silver') === 'diamond',
                'current' => $userLevel->level_slug ?? 'silver',
                'next' => null,
                'details' => [],
            ],
            'referral' => [
                'referred_count' => $referredCount,
                'total_earned_irt' => floatval($referralSummary->total_earned_irt ?? 0),
                'pending_irt' => floatval($pendingIrt),
                'paid_count' => (int)($referralSummary->paid_count ?? 0),
            ],
            // BUGFIX-DASHBOARD-CHARTS-2026-06: was missing, view fell back to zeros.
            'charts' => [
                'earnings'  => ['labels' => $earningsLabels, 'values' => $earningsValues],
                'platforms' => ['labels' => $platformLabels, 'values' => $platformValues],
            ],
        ];

        // FIX-8a: آمار داشبورد باید ۵ دقیقه کش شود (یافتهٔ Medium: ۶۰ یعنی ۶۰ دقیقه چون
        // Core\Cache::set دقیقه می‌گیرد؛ قصد ۳۰۰ ثانیه بود) — putSeconds دقیقِ ثانیه‌ای.
        $this->cache->putSeconds($cacheKey, $stats, 300); // ۵ دقیقه

        return $stats;
    }

    /**
     * Task 4-c (یافتهٔ ۱ — ویجت‌های مرده): دادهٔ سه ویجت کارت‌های کلیدی داشبورد —
     * سرمایه‌گذاری فعال، دورهٔ لاتاری فعال (به‌همراه عدد روزانه، رأی کاربر و
     * شمارش رأی‌ها) و پیج‌های اجتماعی ثبت‌شدهٔ کاربر. تا امروز هیچ منبعی این
     * متغیرها را پاس نمی‌داد و ویو همیشه حالت خالی/«داده نمونه» را می‌دید
     * (مثلاً «پلن فعالی ندارید» برای کاربرِ دارای پلن فعال).
     *
     * منابع داده عمداً همان متدهای صفحات مربوطه‌اند (بدون SQL تکراری):
     *   Investment::getActiveByUser (همان هاب سرمایه‌گذاری)،
     *   LotteryRound::getActiveRound + LotteryDailyNumber::getToday +
     *   LotteryVote::getUserVote/getVoteCounts/getTotalVotes (همان صفحهٔ لاتاری)،
     *   SocialAccountService::getByUser (همان صفحهٔ پیج‌های اجتماعی).
     * تنها کوئریِ بدون متدِ آماده، عنوان پلن (investment_plans.title) است.
     *
     * @return array<string, mixed>
     */
    public function getWidgetData(int $userId): array
    {
        $widget = [
            'active_investment'  => null,
            'lottery_round'      => null,
            'today_daily_number' => null,
            'user_today_vote'    => null,
            'today_vote_counts'  => [],
            'total_daily_votes'  => 0,
            'social_pages'       => [],
        ];

        // ۱) سرمایه‌گذاری فعال — همان InvestmentController::hubData
        try {
            $investment = app(\App\Models\Investment::class)->getActiveByUser($userId);
            if ($investment instanceof \stdClass) {
                $investment = clone $investment;
                // نگاشت به قرارداد ویوی داشبورد (views/user/dashboard.php):
                // جدول investments ستون plan_name/end_date/profit_amount ندارد؛
                // عنوان پلن از investment_plans، پایان از expires_at و سود/زیان
                // از همان فرمول هاب (current_balance − amount) پر می‌شود.
                $planId = (int)($investment->plan_id ?? 0);
                $planTitle = '';
                if ($planId > 0) {
                    $plan = $this->toObject($this->db->fetch(
                        "SELECT title FROM investment_plans WHERE id = :pid AND deleted_at IS NULL LIMIT 1",
                        ['pid' => $planId]
                    ));
                    $planTitle = trim(str_value($plan->title ?? ''));
                }
                $investment->plan_name = $planTitle !== '' ? $planTitle : 'پلن سرمایه‌گذاری';
                $investment->end_date = $investment->expires_at ?? null;
                $investment->expected_profit = floatval($investment->current_balance ?? 0) - floatval($investment->amount ?? 0);
                $widget['active_investment'] = $investment;
            }
        } catch (\Throwable $e) {
            // ویجت اختیاری است — خرابی منبع نباید بقیهٔ داشبورد را بکشد (ویو null را تحمل می‌کند)
            $this->logger->warning('dashboard.widget.investment_unavailable', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }

        // ۲) لاتاری فعال + عدد روزانهٔ امروز + شمارش رأی‌ها — همان LotteryController::index.
        //    بخش عمومی (رُند/عدد روز/شمار رأی‌ها) کوتاه کش می‌شود؛ رأیِ خود کاربر
        //    همیشه تازه خوانده می‌شود تا بلافاصله پس از رأی‌دادن وضعیت درست باشد.
        $lottery = null;
        try {
            $lottery = $this->cache->rememberSeconds('dashboard:lottery_widget', 120, function (): array {
                $round = app(\App\Models\LotteryRound::class)->getActiveRound();
                $todayNumber = null;
                $voteCounts = [];
                $totalVotes = 0;
                if ($round instanceof \stdClass) {
                    $round = clone $round;
                    // آماری که روی رکورد رُند نیست از مدل مشارکت می‌آید (view با ?? 0 تحمل می‌کرد)
                    $round->participants_count = app(\App\Models\LotteryParticipation::class)->countByRound((int)$round->id);
                    $todayNumber = app(\App\Models\LotteryDailyNumber::class)->getToday((int)$round->id);
                    if ($todayNumber instanceof \stdClass) {
                        $voteCounts = app(\App\Models\LotteryVote::class)->getVoteCounts((int)$todayNumber->id);
                        $totalVotes = app(\App\Models\LotteryVote::class)->getTotalVotes((int)$todayNumber->id);
                    }
                }
                return [
                    'round' => $round,
                    'today_number' => $todayNumber,
                    'vote_counts' => is_array($voteCounts) ? $voteCounts : [],
                    'total_votes' => (int)$totalVotes,
                ];
            });
        } catch (\Throwable $e) {
            $this->logger->warning('dashboard.widget.lottery_unavailable', ['error' => $e->getMessage()]);
        }

        if (is_array($lottery)) {
            // کش Core\Cache مقدارهای stdClass را در round-trip به آرایهٔ انجمنی
            // برمی‌گرداند (safeUnserialize → json_decode assoc)؛ قرارداد ویو شیءگرا
            // است پس هر دو شکل (تازه=stdClass، کش=آرایه) به stdClass نرمال می‌شوند.
            $asRow = static function (mixed $row): ?\stdClass {
                if ($row instanceof \stdClass) {
                    return $row;
                }
                return is_array($row) ? (object)$row : null;
            };
            $round = $asRow($lottery['round'] ?? null);
            $todayNumber = $asRow($lottery['today_number'] ?? null);
            $widget['lottery_round'] = $round;
            $widget['today_daily_number'] = $todayNumber;
            $voteCounts = $lottery['vote_counts'] ?? [];
            $normalizedCounts = [];
            foreach (is_array($voteCounts) ? $voteCounts : [] as $numKey => $count) {
                $normalizedCounts[(string)$numKey] = (int)$count;
            }
            $widget['today_vote_counts'] = $normalizedCounts;
            $widget['total_daily_votes'] = (int)($lottery['total_votes'] ?? 0);

            // دادهٔ per-user (بدون کش): رأی امروز + «بلیط شما» (هر مشارکت = ۱ بلیط)
            try {
                if ($widget['today_daily_number'] !== null) {
                    $widget['user_today_vote'] = app(\App\Models\LotteryVote::class)->getUserVote(
                        $userId,
                        (int)$widget['today_daily_number']->id
                    );
                }
                if ($widget['lottery_round'] !== null) {
                    $widget['lottery_round']->user_tickets = app(\App\Models\LotteryParticipation::class)
                        ->findByUserAndRound($userId, (int)$widget['lottery_round']->id) !== null ? 1 : 0;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('dashboard.widget.user_vote_unavailable', ['user_id' => $userId, 'error' => $e->getMessage()]);
            }
        }

        // ۳) پیج‌های ثبت‌شده — همان SocialAccountController::index (SocialAccountService::getByUser)
        try {
            $accounts = app(\App\Services\SocialAccountService::class)->getByUser($userId);
            $pages = [];
            foreach (is_array($accounts) ? $accounts : [] as $account) {
                if (!is_object($account)) {
                    continue;
                }
                $pages[] = (object)[
                    'id'       => (int)($account->id ?? 0),
                    'platform' => (string)($account->platform ?? ''),
                    'username' => (string)($account->username ?? ''),
                    // نام ستون جدول follower_count است؛ ویو followers_count می‌خواند
                    'followers_count' => (int)($account->follower_count ?? 0),
                    'status'   => (string)($account->status ?? 'pending'),
                ];
            }
            $widget['social_pages'] = $pages;
        } catch (\Throwable $e) {
            $this->logger->warning('dashboard.widget.social_pages_unavailable', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }

        return $widget;
    }

    /**
     * Get all dashboard data in a single call to minimize round-trips
     */
    /** @return array<string, mixed> */
    public function getFullDashboardData(int $userId): array
    {
        return [
            'stats' => $this->getStats($userId),
            'recent_executions' => $this->getRecentTaskExecutions($userId, 5),
            'ticket_count' => $this->getOpenTicketCount($userId),
            // Task 4-c (یافتهٔ ۱): ویجت‌های کارت‌های کلیدی (سرمایه‌گذاری/لاتاری/پیج‌ها)
            'widgets' => $this->getWidgetData($userId),
        ];
    }

    /** @return list<\stdClass> */
    public function getRecentTaskExecutions(int $userId, int $limit = 5, int $offset = 0): array
    {
        $safeLimit = max(1, min(100, $limit));
        $safeOffset = max(0, $offset);

        // MED-03: Join against ads to surface critical visual metadata pointers to layout views
        return $this->db->fetchAll(
            "SELECT ste.*, sa.title AS ad_title, sa.platform AS ad_platform, sa.task_type AS ad_task_type
             FROM social_task_executions ste
             LEFT JOIN ads sa ON sa.id = ste.ad_id
             WHERE ste.executor_id = :uid
             ORDER BY ste.created_at DESC
             LIMIT :limit OFFSET :offset",
            [
                'uid' => $userId,
                'limit' => $safeLimit,
                'offset' => $safeOffset,
            ]
        );
    }

    public function getOpenTicketCount(int $userId): int
    {
        $cacheKey = "user_open_tickets:{$userId}";
        // S5-L10 FIX (S33-B5 audit): قرارداد miss در این کدبیس null-محور است
        // (CacheManager::get default null)؛ مقایسهٔ فقط با false باعث می‌شد
        // missِ null همیشه ۰ برگرداند و شمارنده هرگز از DB پر نشود.
        $cachedCount = $this->cache->get($cacheKey);
        if ($cachedCount !== null && $cachedCount !== false) {
            return int_value($cachedCount);
        }

        $count = (int) $this->db->fetchColumn(
            "SELECT COUNT(*) FROM tickets WHERE user_id = :uid AND status IN ('open', 'pending')",
            ['uid' => $userId]
        );

        // LOW-03: Cache open tickets count to lower synchronous execution impacts on shell load
        // FIX-8a: پنجرهٔ ۵ دقیقه‌ای intended — قبلاً set(..., 60) = ۶۰ دقیقه کش کهنه.
        $this->cache->putSeconds($cacheKey, $count, 300); // ۵ دقیقه

        return $count;
    }
}
