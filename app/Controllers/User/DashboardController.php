<?php

namespace App\Controllers\User;

use App\Services\User\UserDashboardService;

/**
 * DashboardController
 *
 * وابستگی‌ها از طریق constructor injection (Container auto-wire):
 *   UserDashboardService → inject می‌شود
 *   BaseUserController   → parent::__construct(null, null, null, null, $logger) از Container می‌گیرد
 */
class DashboardController extends BaseUserController
{
    private UserDashboardService $dashboardService;

    public function __construct(UserDashboardService $dashboardService, ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->dashboardService = $dashboardService;
    }

   public function index(): void
{
    $userId = (int)$this->userId();
    if (!$userId) {
        $this->response->redirect(url('/login'));
        return;
    }

    // داده پیش‌فرض برای جلوگیری از Undefined key/property
    $data = [
        'wallet' => (object)[
            'balance_irt' => 0,
            'balance_usdt' => 0,
            'locked_irt' => 0,
        ],
        'tasks' => (object)[
            'completed' => 0,
            'pending' => 0,
            'rejected' => 0,
            'total' => 0,
            'earned' => 0,
        ],
        'transactions' => (object)[
            'total_deposits_irt' => 0,
            'total_withdraws_irt' => 0,
            'pending_count' => 0,
            'recent' => [],
        ],
        'campaigns' => (object)[
            'total' => 0,
            'recent' => [],
        ],
        'level' => (object)[
            'name' => 'SILVER',
            'slug' => 'silver',
            'progress' => 0,
            'is_max' => false,
            'current' => null,
            'next' => null,
            'details' => [],
        ],
        'referral' => (object)[
            'referred_count' => 0,
            'total_earned_irt' => 0,
            'pending_irt' => 0,
            'paid_count' => 0,
        ],
        'notifications' => (object)[
            'unread_count' => 0,
            'latest' => [],
        ],
        'charts' => (object)[
            'earnings' => ['labels' => [], 'values' => []],
            'platforms' => ['labels' => [], 'values' => []],
        ],
    ];

    $recentTaskExecutions = [];
    // M-15b (بخش ۳۲): خطای سرویس دیگر صفرهای گمراه‌کننده نیست — فلگ خطا به
    // ویو پاس می‌شود تا بنر «داده‌ها موقتاً در دسترس نیست» نمایش دهد.
    $dashboardError = false;
    // Task 4-c (یافتهٔ ۱): دادهٔ ویجت‌های کارت کلیدی (سرمایه‌گذاری/لاتاری/پیج‌ها)
    $widgetData = [];

    try {
        $dashboardValue = $this->dashboardService->getFullDashboardData($userId);
        $dashboardData = is_array($dashboardValue) ? $dashboardValue : [];
        $stats = is_array($dashboardData['stats'] ?? null) ? $dashboardData['stats'] : [];
        $recentTaskExecutions = is_array($dashboardData['recent_executions'] ?? null)
            ? $dashboardData['recent_executions']
            : [];
        $widgetData = is_array($dashboardData['widgets'] ?? null)
            ? $dashboardData['widgets']
            : [];

        if (!empty($stats)) {
            // ... rest of data mapping logic ...
            // (I'll simplify the mapping here or keep it robust)
            if (isset($stats['wallet'])) {
                $data['wallet'] = is_object($stats['wallet']) ? $stats['wallet'] : (object)$stats['wallet'];
            }

            // Existing mapping for stats
            if (isset($stats['tasks'])) {
                $data['tasks'] = is_object($stats['tasks']) ? $stats['tasks'] : (object)$stats['tasks'];
            }

            if (isset($stats['transactions'])) {
                $data['transactions'] = is_object($stats['transactions']) ? $stats['transactions'] : (object)$stats['transactions'];
            } else {
                $data['transactions'] = (object)[
                    'total_deposits_irt' => float_value($stats['today_deposit'] ?? 0),
                    'total_withdraws_irt' => float_value($stats['today_withdraw'] ?? 0),
                    'pending_count' => int_value($stats['pending_tx'] ?? 0),
                    'recent' => $stats['last_transactions'] ?? [],
                ];
            }
            
            // Map other fields from stats if present
            foreach (['campaigns', 'level', 'referral', 'notifications', 'charts'] as $key) {
                if (isset($stats[$key])) {
                    $data[$key] = is_object($stats[$key]) ? $stats[$key] : (object)$stats[$key];
                }
            }
        }
    } catch (\Throwable $e) {
        // M-15b (بخش ۳۲): قبلاً فقط لاگ می‌شد و موجودی/تسک‌ها با «۰» رندر می‌شدند
        // (عدد نادرست برای دادهٔ مالی). اکنون فلگ خطا ست می‌شود و ویو بنر خطا
        // نشان می‌دهد؛ مقادیر پیش‌فرض فقط fallback نمایشی باقی می‌مانند.
        $this->logger->error('dashboard.data.load.failed', ['error' => $e->getMessage()]);
        $dashboardError = true;

        // Task 4-c (یافتهٔ ۱): ویجت‌ها دامنهٔ خطای جدا دارند — حتی وقتی stats خطا
        // داد، کارت‌های سرمایه‌گذاری/لاتاری/پیج‌ها دادهٔ واقعی نشان می‌دهند.
        try {
            $widgetData = $this->dashboardService->getWidgetData($userId);
        } catch (\Throwable $widgetError) {
            $widgetData = [];
        }
    }

    $wallet = $data['wallet'];
    $tasks = $data['tasks'];
    $transactions = $data['transactions'];
    $campaigns = $data['campaigns'];
    $level = $data['level'];
    $referral = $data['referral'];
    $charts = $data['charts'];

    // 🛡️ FIX-X145: خواندن مجموع XP و ضریب سطح از منبع واقعی (score_events + user_levels)
    $levelXp = 0.0;
    $levelXpMultiplier = 1.0;
    try {
        $lvlProgress = app(\App\Services\User\UserLevelQueryService::class)->getProgress($userId);
        $levelXp = (float)($lvlProgress->total_xp ?? 0);
        $levelXpMultiplier = (float)($lvlProgress->xp_multiplier ?? 1.0);

        // 🛡️ X190 (راند ۴۸) — DASH-LEVEL-PROGRESS-HONEST: کارت سطح داشبورد «تا سطح بعد»
        // همیشه ۰٪ می‌دید — UserDashboardService::stats.level را با progress=0 و next=null
        // هاردکد برمی‌گرداند و کنترلر آن را روی دادهٔ زنده می‌گذاشت. حالا نام فارسی،
        // درصد واقعی (همان معیار موتور ارتقا — B1/X134) و سطح بعدی از همان getProgress
        // (منبع واحد حقیقتِ صفحهٔ سطح) روی بلوک level نوشته می‌شود.
        $dashLevel = $data['level'] instanceof \stdClass ? $data['level'] : new \stdClass(); // 🛡️ FIX-PS-C2
        $dashLevel->name     = (string)($lvlProgress->current->name ?? ($dashLevel->name ?? 'SILVER'));
        $dashLevel->slug     = (string)($lvlProgress->current->slug ?? ($dashLevel->slug ?? 'silver'));
        $dashLevel->progress = (int)($lvlProgress->progress ?? 0);
        $dashLevel->is_max   = (bool)($lvlProgress->is_max ?? false);
        $dashLevel->current  = $lvlProgress->current ?? null;
        $dashLevel->next     = $lvlProgress->next ?? null;
        $dashLevel->details  = is_array($lvlProgress->details ?? null) ? $lvlProgress->details : [];
        $data['level'] = $dashLevel;
    } catch (\Throwable $lvlError) {
        // بدون پیشرفت = صفر؛ داشبورد هرگز به‌خاطر این کارت نمی‌شکند
    }

    $this->view('user/dashboard', [
        'title' => 'داشبورد',

        // M-15b (بخش ۳۲): فلگ خطا برای بنر «داده‌ها موقتاً در دسترس نیست»
        'dashboardError' => $dashboardError,

        // 🛡️ FIX-X145 (B3 — راند 37): نمایش مجموع XP و ضریب سطح در داشبورد —
        // کاربر قبلاً هیچ‌جا مجموع امتیاز خودش را نمی‌دید (حلقهٔ انگیزشی ناقص).
        'levelXp' => $levelXp,
        'levelXpMultiplier' => $levelXpMultiplier,

        'walletBalance' => $wallet->balance_irt ?? 0,
        'walletBalanceUsdt' => $wallet->balance_usdt ?? 0,

        'tasksCompleted' => $tasks->completed ?? 0,
        'tasksPending' => $tasks->pending ?? 0,
        'tasksRejected' => $tasks->rejected ?? 0,
        'tasksTotal' => $tasks->total ?? 0,
        'tasksEarned' => $tasks->earned ?? 0,

        'totalDeposits' => $transactions->total_deposits_irt ?? 0,
        'totalWithdraws' => $transactions->total_withdraws_irt ?? 0,
        'pendingTxCount' => $transactions->pending_count ?? 0,
        'recentTransactions' => $transactions->recent ?? [],

        'recentAds' => $campaigns->recent ?? [],

        // L-01 (بخش ۳۲): متغیرهای ارسالی ولی استفاده‌نشدهٔ ویو (levelSlug،
        // levelCurrent، levelNext، levelDetails، notifCount، topNotifications،
        // openTicketCount، lockedBalance، activeCampaigns، referralEarnings،
        // referralPending) حذف شدند — ویو هیچ‌کدام را رندر نمی‌کند.
        'currentLevel' => $level->name ?? 'SILVER',
        'levelProgress' => $level->progress ?? 0,
        'levelIsMax' => $level->is_max ?? false,

        'referralCount' => $referral->referred_count ?? 0,

        'chartLabels' => $charts->earnings['labels'] ?? [],
        'chartData' => $charts->earnings['values'] ?? [],
        'platformLabels' => $charts->platforms['labels'] ?? [],
        'platformData' => $charts->platforms['values'] ?? [],

        'totalEarnings' => $tasks->earned ?? 0,
        'recentTaskExecutions' => $recentTaskExecutions,

        // Task 4-c (یافتهٔ ۱ — ویجت‌های مرده): سه کارت کلیدی داشبورد قبلاً هیچ
        // منبع داده‌ای نداشتند (سرمایه‌گذاری فعال/لاتاری فعال/پیج‌های اجتماعی).
        // نام متغیرها دقیقاً همان چیست که ویو با گارد ?? می‌خواند؛ بدون داده → null/[]
        // تا حالت خالی صادقانهٔ خود ویو رندر شود (نه «داده نمونه» جعلی).
        'activeInvestment' => $widgetData['active_investment'] ?? null,
        'lotteryRound' => $widgetData['lottery_round'] ?? null,
        'todayDailyNumber' => $widgetData['today_daily_number'] ?? null,
        'userTodayVote' => $widgetData['user_today_vote'] ?? null,
        'todayVoteCounts' => is_array($widgetData['today_vote_counts'] ?? null) ? $widgetData['today_vote_counts'] : [],
        'totalDailyVotes' => (int)($widgetData['total_daily_votes'] ?? 0),
        'socialPages' => is_array($widgetData['social_pages'] ?? null) ? $widgetData['social_pages'] : [],
    ]);
}
}
