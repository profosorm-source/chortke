<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ads;
use App\Models\BannerPlacement;
use App\Contracts\WalletServiceInterface;
use App\Contracts\LoggerInterface;
use App\Services\UploadService;
use Core\Database;
use Core\EventDispatcher;
use App\Services\Ads\AdsBudgetSettlementService;

class BannerService
{
    private Ads $bannerModel;
    private BannerPlacement $placementModel;
    private UploadService $uploadService;

    private \Core\Cache $cache;
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private AdsBudgetSettlementService $adsBudgetSettlementService;

    /**
     * ROOT-CAUSE HELPER (principled, consistent across project)
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) {
            return null;
        }
        /** @var \stdClass $obj */
        $obj = is_object($data) ? $data : (object)(is_array($data) ? $data : (array)$data);
        return $obj;
    }

    public function __construct(
        \Core\Cache $cache,
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        Ads $bannerModel,
        BannerPlacement $placementModel,
        WalletServiceInterface $walletService,
        UploadService $uploadService,
        ?\App\Contracts\OutboxServiceInterface $outboxService = null,
        ?\Core\TransactionWrapper $transactionWrapper = null,
        ?AdsBudgetSettlementService $adsBudgetSettlementService = null,
        ?\App\Domain\Financial\Services\FinancialEscrowService $financialEscrowService = null
    ) {
        unset($outboxService, $transactionWrapper);
        $this->cache = $cache;
        $this->db = $db;
        $this->logger = $logger;

        $this->bannerModel = $bannerModel;
        $this->placementModel = $placementModel;
        $this->uploadService = $uploadService;
        // 🧹 DI-CLEANUP (2026-08-24): FinancialEscrowService با تزریق سازنده تأمین
        // می‌شود (کانتینر آن را autowire می‌کند؛ بدون چرخه — اعتبارسنجی‌شده).
        // ساخت دستی خارج از کانتینر بدون آن = پیکربندی ناقص → fail-fast
        // (به‌جای دور زدن کانتینر با app() در بدنه‌ی سازنده).
        $this->adsBudgetSettlementService = $adsBudgetSettlementService ?? new AdsBudgetSettlementService(
            $db,
            $logger,
            new \App\Services\Settings\AppSettings($cache, $logger, new \App\Models\Setting($db)),
            $financialEscrowService ?? throw new \LogicException('FinancialEscrowService باید تزریق شود — ساخت دستی BannerService خارج از کانتینر ناقص است.'),
            $walletService
        );
    }

    /**
     * دریافت بنرهای فعال با اعمال به‌روزرسانی دسته‌جمعی آماری
     */
    /** @return array{banners: list<\stdClass>, placement: object} */
    public function getActiveBanners(string $placement): array
    {
        $placementObj = $this->toObject($this->placementModel->findBySlug($placement));
        if (!$placementObj || !isset($placementObj->id) || !$placementObj->is_active) {
            return ['banners' => [], 'placement' => (object)[]];
        }

        $banners = $this->bannerModel->getActiveBannersByPlacement($placement);

        // R33: max_banners در جدول banner_placements وجود ندارد (درست‌کردن ستون
        // نیازمند migration جدول‌ناخن‌مطابق است — بک‌لاگ R30) ⇒ هر رندر صفحهٔ
        // اصلی Warning «Undefined property» می‌داد. null-safe با پیش‌فرض 5
        // (= limit پیش‌فرض getActiveBannersByPlacement).
        $maxBanners = (int)($placementObj->max_banners ?? 5);
        if (\count($banners) > $maxBanners) {
            $banners = \array_slice($banners, 0, $maxBanners);
        }

        // H-06 Fix: به‌روزرسانی بافر شده بازدیدها در Redis جهت جلوگیری از Lock Contention در دیتابیس
        $bannerIds = array_map(fn($b) => (int)$b->id, $banners);
        if ($bannerIds !== []) {
            $redis = $this->cache->redis();
            if ($redis !== null) {
                foreach ($bannerIds as $id) {
                    $redis->hIncrBy($this->cache->redisKey('banner_impressions_buffer'), (string)$id, 1);
                }
            } else {
                // Phase 4: real delivery budget consumption for served impressions.
                foreach ($bannerIds as $id) {
                    $this->adsBudgetSettlementService->consumeDeliveryBudget((int)$id, 'banner', 'impression', 1, null, [
                        'placement' => $placement,
                        'source' => 'banner_service.getActiveBanners',
                    ]);
                }
            }
        }

        return [
            'banners' => $banners,
            'placement' => $placementObj,
        ];
    }

    

    /**
     * خرید و ثبت بنر توسط کاربر به صورت تراکنشی و ایمن (Atomicity)
     */
    /**
     * 🛡️ Fix: استفاده از TransactionWrapper به جای transaction دستی
     * قبلی: beginTransaction/commit/rollBack دستی (بدون compensation mechanism)
     * جدید: TransactionWrapper با Saga-like rollback
     */
    

    /**
     * لغو بنر در حال انتظار و برگشت وجه به صورت ایمن
     */
    

    

    

    

    /** @return array<string, mixed> */
    public function trackClick(int $bannerId): array
    {
        $banner = $this->toObject($this->bannerModel->find($bannerId));
        if (!$banner || !isset($banner->id) || !$banner->is_active) {
            return ['success' => false, 'redirect' => '/'];
        }

        $userId = auth() ? user_id() : null;
        $ip = get_client_ip();

        try {
            // Phase 4: click is both analytics and real budget consumption.
            // The finance service owns its transaction, escrow lock and idempotent accounting.
            $this->adsBudgetSettlementService->consumeDeliveryBudget($bannerId, 'banner', 'click', 1, $userId, [
                'source' => 'banner_service.trackClick',
                'ip' => $ip,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('banner.trackClick.failed', [
                'error' => $e->getMessage(),
                'banner_id' => $bannerId
            ]);
        }

        $redirectUrl = $banner->link ?: '/';
        if (!$this->validateRedirectUrl($redirectUrl)) {
            $this->logger->warning('banner.unsafe_redirect', ['url' => $redirectUrl, 'banner_id' => $bannerId]);
            $redirectUrl = '/';
        }

        return ['success' => true, 'redirect' => $redirectUrl];
    }

    /**
     * بررسی امنیت URL هدایت برای جلوگیری از Open Redirect و XSS (javascript: و غیره)
     *
     * 🛡️ Security-Medium #3 (round 8-b): allowlist واقعی به‌جای placeholderها
     * (trusted-partner.com / example.com حذف شدند — دامنه‌های ساختگیِ ناشناخته
     * fail-closed می‌شوند). مبنای جدید:
     *   ۱) مسیرهای نسبی داخلی (شروع با «/» اما نه «//») — همان‌origin سایت؛
     *   ۲) host پیکربندی‌شدهٔ سایت از config('app.url')؛
     *   ۳) host درخواست جاری؛
     *   ۴) دامنه‌های اضافهٔ اپراتور از ENV «ALLOWED_REDIRECT_DOMAINS» (اختیاری)؛
     *   ۵) شمای deep-link اپلیکیشن موبایل از config (بدون هاردکد).
     * host ناشناخته = رد (fail-closed).
     */
    private function validateRedirectUrl(string $url): bool
    {
        if (empty($url) || $url === '/') {
            return true;
        }

        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) || str_contains($url, '\\')) {
            return false;
        }

        // ── مسیرهای نسبی داخلی: امن (همان origin) اما نه «//» (protocol-relative
        // که توسط مرورگر به host خارجی resolve می‌شود) ──
        $urlStartsWithSlash = str_starts_with($url, '/');
        if ($urlStartsWithSlash && !str_starts_with($url, '//')) {
            return true;
        }

        $parsed = parse_url($url);
        $mobileScheme = strtolower((string)(is_scalar(config('app.mobile.scheme', 'chortke')) ? config('app.mobile.scheme', 'chortke') : ''));
        // اصلاح کلیدی معماری کلاینت موبایل (Mobile Banner Deep Link Shield):
        // دریافت پویا و بدون هاردکد شمای اختصاصی اپلیکیشن موبایل از لایه کانفیگ جهت سازگاری با تغییرات برندینگ و دامنه‌های تولیدی
        if (!isset($parsed['scheme']) || !in_array(strtolower($parsed['scheme']), ['http', 'https', $mobileScheme], true)) {
            return false;
        }

        // user:pass@host — دور زدن allowlist با userinfo ممنوع
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $host = strtolower($parsed['host'] ?? '');
        if (empty($host)) {
            return false;
        }

        // 🛡️ Whitelist واقعی: دامنه‌های پیکربندی‌شدهٔ سایت + host جاری + ENV اپراتور
        $allowedDomains = [];

        $appUrlHost = strtolower((string)(parse_url((string)(is_scalar(config('app.url', '')) ? config('app.url', '') : ''), PHP_URL_HOST) ?? ''));
        if ($appUrlHost !== '') {
            $allowedDomains[] = $appUrlHost;
        }

        // FIX-R36-W3 (F-A12-11): host هدر درخواست دیگر member allowlist نیست — Host
        // ورودیِ کلاینت است و عضویتِ آن در allowlist یعنی هر host دلخواهی برای
        // redirect بنر پذیرفته می‌شد. مرجع‌های مجاز: host پیکربندی‌شدهٔ app.url +
        // ENV ALLOWED_REDIRECT_DOMAINS (نقطهٔ رسمی توسعه برای اپراتور).

        // دامنه‌های اضافهٔ مجازِ اپراتور (ENV با کاما جدا می‌شود) — پیش‌فرض خالی
        $extra = str_value(env('ALLOWED_REDIRECT_DOMAINS', ''));
        foreach (array_filter(array_map('trim', explode(',', $extra))) as $extraDomain) {
            if (!is_string($extraDomain)) {
                continue;
            }
            $extraDomain = strtolower($extraDomain);
            if ($extraDomain !== '') {
                $allowedDomains[] = $extraDomain;
            }
        }

        $allowedDomains = array_values(array_unique(array_filter($allowedDomains)));

        // To prevent sub-domain spoofing or @ bypass, check that the host matches or ends with one of the allowed domains
        foreach ($allowedDomains as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        // host ناشناخته → fail-closed
        return false;
    }

    public function deactivateExpired(): int
    {
        // Phase 5: از query خام legacy که فقط status را عوض می‌کرد استفاده نمی‌کنیم؛
        // reconciliation جدید، escrow/refund مانده بودجه را هم همزمان انجام می‌دهد.
        $result = $this->adsBudgetSettlementService->reconcileLifecycle(200);
        $count = (is_numeric($result['completed'] ?? null) ? (int)$result['completed'] : 0) + (is_numeric($result['expired'] ?? null) ? (int)$result['expired'] : 0);
        if ($count > 0) {
            $this->logger->info('banners_expired', ['message' => "{$count} تبلیغ/بنر منقضی یا تمام‌شده reconcile شد", 'result' => $result]);
        }
        return $count;
    }

    public function deactivateExpiredBanners(): int
    {
        return $this->deactivateExpired();
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    public function updatePlacement(int $id, array $data): array
    {
        $placement = $this->toObject($this->placementModel->find($id));
        if (!$placement) {
        return ['success' => false, 'message' => 'جایگاه یافت نشد'];
        }

        $result = $this->placementModel->update($id, $data);
        if (!$result) {
            return ['success' => false, 'message' => 'خطا در بروزرسانی'];
        }

        $this->logger->info('placement_updated', ['message' => "جایگاه {$placement->slug} بروزرسانی شد"]);
        return ['success' => true, 'message' => 'جایگاه با موفقیت بروزرسانی شد'];
    }

    /** @return array<string, mixed> */
    public function togglePlacement(int $id): array
    {
        $placement = $this->toObject($this->placementModel->find($id));
        if (!$placement) {
        return ['success' => false, 'message' => 'جایگاه یافت نشد'];
        }

        $newStatus = $placement->is_active ? 0 : 1;
        $this->placementModel->update($id, ['is_active' => $newStatus]);
        $statusText = $newStatus ? 'فعال' : 'غیرفعال';

        return ['success' => true, 'is_active' => $newStatus, 'message' => "جایگاه {$statusText} شد"];
    }

    /** @param array<string, mixed> $file
     *  @return array<string, mixed> */
    protected function uploadBannerImage(array $file): array
    {
        $result = $this->uploadService->upload(
            $file,
            'banners',
            ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
            2 * 1024 * 1024 // 2MB
        );

        return ['success' => true, 'path' => $result['path'], 'filename' => $result['filename']];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    protected function validateBanner(array $data, bool $isUpdate = false): array
    {
        $errors = [];

        if (!$isUpdate) {
            if (empty($data['title'])) {
                $errors['title'] = 'عنوان بنر الزامی است';
            }
            if (empty($data['placement'])) {
                $errors['placement'] = 'جایگاه بنر الزامی است';
            }
        }

        if (!empty($data['title']) && \mb_strlen((string)(is_scalar($data['title']) ? $data['title'] : '')) > 255) {
            $errors['title'] = 'عنوان حداکثر 255 کاراکتر';
        }

        if (!empty($data['link'])) {
            if (!filter_var((string)(is_scalar($data['link']) ? $data['link'] : ''), FILTER_VALIDATE_URL) || !$this->validateRedirectUrl((string)(is_scalar($data['link']) ? $data['link'] : ''))) {
                $errors['link'] = 'لینک معتبر نیست (باید با http یا https شروع شود)';
            }
        }

        $validPlacements = ['header', 'footer', 'sidebar', 'homepage', 'dashboard_user', 'dashboard_admin'];
        if (!empty($data['placement']) && !\in_array($data['placement'], $validPlacements)) {
            $errors['placement'] = 'جایگاه نامعتبر است';
        }

        if (!empty($data['start_date']) && !empty($data['end_date'])) {
            if (\strtotime((string)(is_scalar($data['end_date']) ? $data['end_date'] : '')) <= \strtotime((string)(is_scalar($data['start_date']) ? $data['start_date'] : ''))) {
                $errors['end_date'] = 'تاریخ پایان باید بعد از تاریخ شروع باشد';
            }
        }
        return $errors;
    }

    /** @param array<string, mixed> $filters
     *  @return array<string, mixed> */
    public function searchBanners(string $q, array $filters, int $limit, int $offset): array
    {
        $query = $this->db->table('ads')->where('type', '=', 'banner')->whereNull('deleted_at');

        if (!empty($q)) {
            // FIX-R36-W3 (F-A12-04): wildcardهای LIKE (% _ \) escape شدند — هم‌الگوی
            // FIX-R15C؛ ترم خام یعنی «%» در ورودی همهٔ بنرها را match می‌کرد.
            $like = '%' . addcslashes($q, "\\%_") . '%';
            $query->where(function($sub) use ($like) {
                $sub->where('title', 'LIKE', $like)->orWhere('link', 'LIKE', $like);
            });
        }

        if (!empty($filters['placement'])) {
            $query->where('placement', '=', str_value($filters['placement']));
        }
        if (!empty($filters['status'])) {
            $query->where('status', '=', str_value($filters['status']));
        }
        if (isset($filters['is_active'])) {
            $query->where('is_active', '=', (int)(is_numeric($filters['is_active']) ? $filters['is_active'] : 0));
        }

        return [
            'total' => $query->count(),
            'items' => (clone $query)->orderBy('created_at', 'DESC')->limit($limit)->offset($offset)->get()
        ];
    }

    /**
     * تمام Placements حاصل کریں
     */
    /** @return list<\stdClass> */
    public function getAllPlacements(): array
    {
        return $this->placementModel->all();
    }

    

    

    /**
     * تمام فعال Placements حاصل کریں
     */
    

    /**
     * تخلیه بافر بازدیدها از Redis به دیتابیس
     * باید توسط کرون‌جاب دوره‌ای (مثلاً هر ۵ دقیقه) صدا زده شود
     */
    public function flushImpressionsBuffer(): int
    {
        $redis = $this->cache->redis();
        if ($redis === null) {
            return 0;
        }
        $key = $this->cache->redisKey('banner_impressions_buffer');
        $processingKey = $key . ':processing:' . uniqid('', true);

        // Finding #9 Fix: Atomic Redis drain via key rename prevents race conditions between concurrent workers
        try {
            if (!$redis->rename($key, $processingKey)) {
                return 0;
            }
            // FIX-R36-W3 (F-A12-12): کلید processing باید TTL داشته باشد — اگر ورکر
            // بین rename و del کرش کند، کلید بی‌TTL orphan می‌ماند (نشت + از دست
            // رفتن همیشگی آن batch ایمپرشن). سقف ۶ ساعت = حاشیهٔ کافی برای کندترین
            // flush؛ کرون هر چند دقیقه کلید تازه می‌سازد.
            try { $redis->expire($processingKey, 21600); } catch (\Throwable $ignore) {}
        } catch (\Throwable $e) {
            return 0;
        }

        $rawData = $redis->hGetAll($processingKey);
        $data = is_array($rawData) ? $rawData : [];

        if ($data === []) {
            try { $redis->del($processingKey); } catch (\Throwable $ignore) {}
            return 0;
        }

        $processed = 0;
        foreach ((array)$data as $bannerId => $count) {
            $count = (int)$count;
            if ($count <= 0) continue;

            $result = $this->adsBudgetSettlementService->consumeDeliveryBudget((int)$bannerId, 'banner', 'impression', $count, null, [
                'source' => 'banner_service.flushImpressionsBuffer',
                'buffer_count' => $count,
            ]);

            if (empty($result['success']) && (($result['code'] ?? '') !== 'budget_exhausted')) {
                // If settlement failed, return unconsumed count back to primary Redis buffer
                $redis->hIncrBy($key, (string)$bannerId, $count);
            } else {
                $processed++;
            }
        }

        try { $redis->del($processingKey); } catch (\Throwable $ignore) {}
        return $processed;
    }

    /**
     * Banner stats حاصل کریں
     */
    /** @return array<string, mixed> */
    public function getStats(): array
    {
        $totalBanners = $this->db->table('ads')->where('type', '=', 'banner')->whereNull('deleted_at')->count();
        $activeBanners = $this->db->table('ads')->where('type', '=', 'banner')->where('is_active', '=', true)->whereNull('deleted_at')->count();
        $pendingBanners = $this->db->table('ads')->where('type', '=', 'banner')->where('status', '=', 'pending')->whereNull('deleted_at')->count();
        $summary = $this->toObject($this->db->fetch("SELECT COALESCE(SUM(impressions),0) AS total_impressions, COALESCE(SUM(clicks),0) AS total_clicks FROM ads WHERE type = 'banner' AND deleted_at IS NULL"));
        $totalImpressions = (int)($summary->total_impressions ?? 0);
        $totalClicks = (int)($summary->total_clicks ?? 0);

        return [
            'total' => $totalBanners,
            'active' => $activeBanners,
            'pending' => $pendingBanners,
            'total_banners' => $totalBanners,
            'active_banners' => $activeBanners,
            'total_impressions' => $totalImpressions,
            'total_clicks' => $totalClicks,
            'ctr' => $totalImpressions > 0 ? round(($totalClicks / $totalImpressions) * 100, 2) : 0,
        ];
    }
}
