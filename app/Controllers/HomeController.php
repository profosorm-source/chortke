<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use App\Services\Analytics\AnalyticsService;
use App\Services\BannerService;
use App\Services\InfluencerService;
use App\Models\LotteryRound;

class HomeController extends BaseController
{
    private AnalyticsService $analyticsService;
    private BannerService $bannerService;
    private InfluencerService $influencerService;
    private LotteryRound $lotteryModel;

    public function __construct(
        AnalyticsService $analyticsService,
        BannerService $bannerService,
        InfluencerService $influencerService,
        LotteryRound $lotteryModel
    ) {
        parent::__construct();
        $this->analyticsService  = $analyticsService;
        $this->bannerService     = $bannerService;
        $this->influencerService = $influencerService;
        $this->lotteryModel      = $lotteryModel;
    }

    public function index(): mixed
    {
        // Public homepage must never stay unavailable because an optional
        // dashboard/marketing data source is slow or temporarily unavailable.
        // Each dynamic block is loaded independently with safe fallbacks.
        $stats = (object)[
            'users'        => 0,
            'tasks'        => 0,
            'transactions' => 0,
            'winners'      => 0,
        ];
        $banners = [];
        $influencers = [];
        $winners = [];

        try {
            // 🛡️ FIX-QA5-1 (راند ۱۰): قبلاً getDashboardSummary(['users','task',…])
            // صدا زده می‌شد ولی امضای متد هیچ آرگومانی نمی‌گیرد و ساختار خروجی آن
            // (key_kpis/kyc_completion_rate/…) هیچ‌کدام از کلیدهای انتظاری اینجا
            // (users.total و…) را ندارد → آمار صفحهٔ اصلی برای همیشه «۰» می‌ماند.
            // اکنون از متدهای متریک واقعی AnalyticsService با کلیدهای تضمین‌شده
            // (getUserMetrics/getTaskMetrics/getTransactionMetrics/getLotteryStats)
            // استفاده می‌شود.
            $userMetrics   = $this->analyticsService->getUserMetrics();
            $taskMetrics   = $this->analyticsService->getTaskMetrics();
            $financials    = $this->analyticsService->getTransactionMetrics();
            $financialsUsdt = $this->analyticsService->getTransactionMetrics('usdt');
            $lotteryStats  = $this->analyticsService->getLotteryStats();

            // H-04 (گزارش بخش ۳۲): شمارندهٔ «تراکنش‌ها» قبلاً جمع سه کلید
            // همیشه-صفر (deposits/withdrawals/payments count از کلیدهای ناموجودِ
            // mv_dashboard_stats) بود. اکنون total_transactions واقعی (IRT+USDT،
            // هر دو کش‌شده) خوانده می‌شود.
            $txCount = int_value($financials['total_transactions'] ?? 0)
                + int_value($financialsUsdt['total_transactions'] ?? 0);

            $stats = (object)[
                // برچسب ویو «کاربر فعال» است؛ اگر فعال تعریف‌نشده بود به کل کاربران برمی‌گردیم
                'users'        => int_value($userMetrics['active_users'] ?? $userMetrics['total_users'] ?? 0),
                'tasks'        => int_value($taskMetrics['completed_total'] ?? 0),
                'transactions' => $txCount,
                'winners'      => int_value($lotteryStats['completed_rounds'] ?? 0),
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('home.analytics_unavailable', ['error' => $e->getMessage()]);
        }

        // R33: اسلاگ جایگاه بنر صفحهٔ اصلی با جدول banner_placements هم‌تراز شد —
        // قبلاً 'home' درخواست می‌شد که در placements وجود ندارد ⇒ ویجت بنر صفحهٔ
        // اصلی برای هیچ بنری رندر نمی‌شد و کلیکِ آن (fetch صفحهٔ اصلی) هم مرده بود.
        $bannerData = $this->bannerService->getActiveBanners('home_hero');
        $banners = $bannerData['banners'] ?? [];

        try {
            $rawInfluencers = $this->influencerService->listVerifiedProfiles([], 'priority', 10);
            $influencers = array_map(function($inf) {
                return (object)[
                    'id'                 => $inf->id ?? 0,
                    'instagram_username' => $inf->username ?? '',
                    'follower_count'     => $inf->follower_count ?? 0,
                    'story_price'        => $inf->story_price_24h ?? 0,
                    'avatar'             => $inf->profile_image ?? null,
                ];
            }, is_array($rawInfluencers) ? $rawInfluencers : []);
        } catch (\Throwable $e) {
            $this->logger->warning('home.influencers_unavailable', ['error' => $e->getMessage()]);
        }

        try {
            $rawWinners = $this->lotteryModel->getCompletedRounds(5);
            $winners = array_map(function($w) {
                return (object)[
                    'id'           => $w->id ?? 0,
                    'full_name'    => $w->winner_name ?? 'کاربر',
                    'prize_amount' => $w->prize_amount ?? 0,
                    'created_at'   => $w->end_date ?? date('Y-m-d'),
                ];
            }, is_array($rawWinners) ? $rawWinners : []);
        } catch (\Throwable $e) {
            $this->logger->warning('home.lottery_winners_unavailable', ['error' => $e->getMessage()]);
        }

        $isLoggedIn = auth() !== null;

        $faqs = [
            [
                'question' => 'چرتکه چیست؟',
                'answer'   => 'چرتکه یک پلتفرم حرفه‌ای کسب درآمد آنلاین است. با انجام تسک‌های شبکه‌های اجتماعی، سرمایه‌گذاری، قرعه‌کشی روزانه، تولید محتوا و معرفی دوستان درآمد واقعی کسب کنید.',
            ],
            [
                'question' => 'چگونه ثبت‌نام کنم؟',
                'answer'   => 'با کلیک روی دکمه «ثبت‌نام» و وارد کردن نام، ایمیل، شماره موبایل و رمز عبور در کمتر از ۳۰ ثانیه عضو شوید. ثبت‌نام کاملاً رایگان است.',
            ],
            [
                'question' => 'حداقل مبلغ برداشت چقدر است؟',
                'answer'   => 'حداقل مبلغ برداشت بر اساس تنظیمات فعلی سایت تعیین می‌شود. برای اطلاع دقیق از مبلغ به بخش کیف پول در پنل کاربری خود مراجعه کنید.',
            ],
            [
                'question' => 'آیا سرمایه‌گذاری ریسک دارد؟',
                'answer'   => 'بله، سرمایه‌گذاری همواره ریسک سود و ضرر دارد. لطفاً قبل از سرمایه‌گذاری هشدارهای ریسک را به دقت مطالعه کنید. سیستم هیچ تضمینی برای سود نمی‌دهد.',
            ],
            [
                'question' => 'سیستم قرعه‌کشی چگونه کار می‌کند؟',
                'answer'   => 'هر روز ۳ عدد تصادفی تولید می‌شود و شما یکی را انتخاب می‌کنید. سیستم وزن‌دهی خودکار و عادلانه برنده نهایی را انتخاب می‌کند. هیچ کاربری حذف نمی‌شود و امید همه تا آخر حفظ می‌شود.',
            ],
            [
                'question' => 'چگونه احراز هویت انجام دهم؟',
                'answer'   => 'در بخش پروفایل، تصویر کارت ملی و سلفی با دست‌نوشته آپلود کنید. پس از بررسی توسط تیم ما، حساب شما تأیید خواهد شد و دسترسی کامل خواهید داشت.',
            ],
            [
                'question' => 'آیا می‌توانم با تتر (USDT) کار کنم؟',
                'answer'   => 'بله. بخش سرمایه‌گذاری بر اساس تتر عمل می‌کند. همچنین اگر سایت در حالت تتری فعال باشد، تمام بخش‌ها با تتر کار خواهند کرد.',
            ],
        ];

        // view() در این پروژه خودش خروجی را echo می‌کند و string هم برمی‌گرداند.
        // اگر آن string را از action برگردانیم، Router دوباره echo می‌کند و صفحه دوبار رندر می‌شود.
        view('welcome', [
            'stats'        => $stats,
            'banners'      => $banners,
            'influencers'  => $influencers,
            'winners'      => $winners,
            'faqs'         => $faqs,
        ]);
        return null;
    }
}
