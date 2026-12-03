<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Health\HealthCheckService;

/**
 * StatusController
 *
 * صفحهٔ عمومی «وضعیت سیستم» (/status)
 * - نتیجهٔ readiness probes (دیتابیس/ردیس/صف/دیسک/ Circuit Breaker/درگاه‌ها) را
 *   با کش ۳۰ ثانیه‌ای نمایش می‌دهد تا هم محافظت‌شده باشد و هم بدون فشار روی سرویس‌ها.
 * - اطلاعات حساس (نام هاست، پیام‌های خطای خام و …) از خروجی عمومی حذف می‌شود؛
 *   فقط وضعیت/تأخیر/شمارنده‌های بی‌خطر نمایش داده می‌شوند.
 *
 * @phpstan-type StatusComponent array{key:string,label:string,icon:string,status:string,details:array<int,array{label:string,value:string}>}
 * @phpstan-type StatusSnapshot array{overall:string,components:list<StatusComponent>,generated_at:string,platform_age_days:int}
 */
class StatusController extends BaseController
{
    private HealthCheckService $healthService;

    /** مدت کش نتیجهٔ پروب‌ها (ثانیه) */
    private const CACHE_TTL = 30;

    public function __construct(HealthCheckService $healthService, ?\App\Contracts\LoggerInterface $logger = null)
    {
        parent::__construct(null, null, null, null, $logger);
        $this->healthService = $healthService;
    }

    public function index(): \Core\Response
    {
        $snapshot = $this->getSnapshot();

        return $this->response->view('pages/status', [
            'title'       => 'وضعیت سیستم | چرتکه',
            'overall'     => $snapshot['overall'],
            'components'  => $snapshot['components'],
            'generatedAt' => $snapshot['generated_at'],
            'uptimeDays'  => $snapshot['platform_age_days'],
        ]);
    }

    /**
     * API عمومی JSON وضعیت سیستم (/status/api)
     *
     * همان اسنپ‌شات پاک‌سازی‌شدهٔ صفحهٔ /status را به‌صورت JSON برمی‌گرداند تا
     * مانیتورینگ خارجی/داشبورد/به‌روزرسانی زندهٔ صفحه بتواند مصرفش کند.
     * - کش ۳۰ ثانیه‌ای مشترک با صفحهٔ HTML (بدون فشار اضافه به سرویس‌ها)
     * - هدرهای Cache-Control مناسب + بدون اطلاعات حساس
     */
    public function api(): void
    {
        $snapshot = $this->getSnapshot();

        $okCount    = count(array_filter($snapshot['components'], fn ($c) => $c['status'] === 'ok'));
        $totalCount = count($snapshot['components']);

        // کش سمت کلایند/پراکسی — هم‌تراز با کش ۳۰ ثانیه‌ای سمت سرور
        $this->response->setHeader('Cache-Control', 'public, max-age=30, stale-while-revalidate=60');

        $this->response->json([
            'success'        => true,
            'overall'        => $snapshot['overall'],
            'ok_count'       => $okCount,
            'total_count'    => $totalCount,
            // FIX-S31-47: کلید قبلی uptime_days گمراه‌کننده بود — مقدارش «روز از
            // اولین ثبت‌نام» است نه uptime پایداری. نام صادقانه + کلید قدیمی برای
            // سازگاری مشتری‌های موجود.
            'platform_age_days' => $snapshot['platform_age_days'],
            'uptime_days'    => $snapshot['platform_age_days'],
            'generated_at'   => $snapshot['generated_at'],
            'components'     => $snapshot['components'],
        ]);
    }

    /**
     * اسنپ‌شات عمومی و «پاک‌سازی‌شده» از وضعیت سرویس‌ها (کش ۳۰ ثانیه)
     *
     * @return StatusSnapshot
     */
    private function getSnapshot(): array
    {
        try {
            $cached = cache()->get('public_status_snapshot');
            if (is_array($cached)
                && is_string($cached['overall'] ?? null)
                && is_array($cached['components'] ?? null)
                && is_string($cached['generated_at'] ?? null)
                && is_int($cached['platform_age_days'] ?? null)) {
                /** @var StatusSnapshot $cached */
                return $cached;
            }
        } catch (\Throwable) {
            // کش در دسترس نیست — مستقیم پروب می‌زنیم
        }

        // 🛡️ FIX-S31-09: قفل ضد stampede — فقط یک درخواست اسنپ‌شات را می‌سازد؛
        // بقیه تا پایان بازسازی، همان نسخهٔ (به‌روز/کمی‌کهنه) را می‌خوانند. وقتی
        // کش قطع است دقیقاً سیستم ضعیف است و DoS تقویت‌شده (اجرای پروب‌ها در
        // هر درخواست عمومی) نباید ممکن باشد.
        // 🛡️ FIX-S31RR2-B (مالکیت قفل): الگوی قبلی add()/forget() بدون توکن بود —
        // بازسازیِ کندتر از TTLِ ۱۰ثانیه‌ای قفل را منقضی می‌کرد، درخواست دوم قفل
        // را می‌گرفت و finallyِ درخواست اول قفلِ «وارث» را حذف می‌کرد ⇒ بازسازی‌های
        // هم‌پوشان. اکنون lock()/unlock() هسته استفاده می‌شود که توکن‌دار است
        // (Core\Cache::lock با مالکیت md5-random و unlock با مقایسهٔ اتمیک Lua —
        // فقط برندهٔ قفل خودش را آزاد می‌کند).
        $lockKey = 'public_status_snapshot:lock';
        $gotLock = false;
        try {
            $gotLock = cache()->lock($lockKey, 10, 0); // قفل کوتاه ۱۰ ثانیه‌ای، توکن‌دار
        } catch (\Throwable) {
            $gotLock = true; // کش قطع است — بازسازی مجاز (حالت قبلی)
        }
        if (!$gotLock) {
            // بازسازی توسط درخواست دیگر در جریان است — قبول نسخهٔ فعلی (هرچه هست)
            return $this->fallbackSnapshot();
        }

        try {
            $snapshot = $this->buildSnapshot();
            try {
                // 🛡️ FIX-S31-08: Cache::set بر حسب «دقیقه» است — مقدار ۳۰ یعنی
                // ۳۰ دقیقه! کامنت/هدر max-age=30 و footer-status.js همه ۳۰ «ثانیه»
                // فرض می‌کردند. TTL اکنون واقعاً ۳۰ ثانیه است.
                // 🛡️ FIX-S31-REVIEW-N1: cache() در اپِ بوت‌شده CacheManager است که
                // متد setSeconds ندارد — فراخوانی قبلی \Error می‌داد که بی‌صدا
                // بلعیده می‌شد و اسنپ‌شات هرگز کش نمی‌شد (هر درخواست عمومی
                // پروب کامل). CacheManager::set واحد TTL را «ثانیه» می‌گیرد؛
                // همان قرارداد CacheInterface::set.
                cache()->set('public_status_snapshot', $snapshot, self::CACHE_TTL);
                // 🛡️ FIX-S31-REVIEW-B6: نسخهٔ last_good با TTL طولانی‌تر — در
                // رقابتِ قفل (بازسازی توسط درخواست دیگر)، درخواست‌های هم‌زمان
                // به‌جای «unknown/۰ از ۰» نسخهٔ کمی‌کهنهٔ معتبر می‌گیرند؛ همان
                // چیزی که docblock از ابتدا ادعا می‌کرد (تطبیق رفتار با قرارداد).
                cache()->set('public_status_snapshot:last_good', $snapshot, 300);
            } catch (\Throwable) {
                // بی‌خطر — فقط کش
            }
            return $snapshot;
        } finally {
            try {
                // 🛡️ FIX-S31RR2-B: unlock توکن‌دار — اگر قفل منقضی شده و وارثِ جدید
                // آن را گرفته، این فراخوان فقط false برمی‌گرداند و قفلِ دیگری را
                // آزاد نمی‌کند (برخلاف forgetِ بی‌توکن).
                cache()->unlock($lockKey);
            } catch (\Throwable) {
                // قفل خودش با TTL می‌گذرد
            }
        }
    }

    /**
     * نسخهٔ امنِ بدون-کش برای وقتی که بازسازی توسط درخواست دیگری در جریان است:
     * هیچ عدد داخلی ندارد؛ فقط وضعیت‌های سطح-بالا.
     * @return StatusSnapshot
     */
    private function fallbackSnapshot(): array
    {
        // 🛡️ FIX-S31-REVIEW-B6: اول «آخرین اسنپ‌شات معتبر» (TTL ۵ دقیقه) را امتحان
        // می‌کنیم — پیش‌تر همیشه unknown/خالی برمی‌گشت و docblockِ «نسخهٔ کمی‌کهنه»
        // ناسازگار با رفتار بود؛ در پنجرهٔ ~۳۰ثانیه‌ایِ بازسازی، صفحهٔ عمومی لحظه‌ای
        // «در حال بررسی» نمی‌شود.
        try {
            $lastGood = cache()->get('public_status_snapshot:last_good');
            // 🛡️ FIX-S31RR2-D: همان اعتبارسنجی چهارفیلدیِ getSnapshot — قبلاً فقط
            // overall/components چک می‌شد و مقدارِ ناقصِ کش‌شده به undefined-key
            // در index()/api() می‌رسید.
            if (is_array($lastGood)
                && is_string($lastGood['overall'] ?? null)
                && is_array($lastGood['components'] ?? null)
                && is_string($lastGood['generated_at'] ?? null)
                && is_int($lastGood['platform_age_days'] ?? null)) {
                /** @var StatusSnapshot $lastGood */
                return $lastGood;
            }
        } catch (\Throwable) {
            // کش در دسترس نیست — ساختار پایین
        }
        return [
            'overall'      => 'unknown',
            'components'   => [],
            'generated_at' => date('Y-m-d H:i:s'),
            'platform_age_days' => $this->platformAgeDays(),
        ];
    }

    /**
     * 🛡️ FIX-S31-09: صفحهٔ عمومی فقط «وضعیت سطح‌بالا» نشان می‌دهد — هیچ عدد
     * ظرفیت داخلی (تأخیر DB، تعداد کوئری کند، عمق صف، درصد دیسک، شمار
     * outbox/saga/failed jobs) افشا نمی‌شود؛ این‌ها اطلاعات شناسایی/ظرفیت
     * برای مهاجم‌اند و ارزش کاربری‌شان برای صفحهٔ عمومی صفر است. عدد کامل در
     * پنل ادمین (سلامت سیستم) موجود می‌ماند.
     * پراب‌ها: readiness (وابستگی‌های حیاتی نود) + dependencies (سراسری —
     * پس از FIX-S31-06 از readiness جدا شده). seed_credentials هرگز در
     * خروجی عمومی نیست.
     * @return StatusSnapshot
     */
    private function buildSnapshot(): array
    {
        $checks = [];
        $status = 'ok';

        try {
            $ready = $this->healthService->checkReadiness();
            $checks = is_array($ready['checks'] ?? null) ? $ready['checks'] : [];
            $status = is_string($ready['status'] ?? null) ? $ready['status'] : 'ok';
        } catch (\Throwable) {
            $status = 'degraded';
        }

        // وابستگی‌های سراسری (درگاه‌ها/outbox/saga/DLQ) — پنجره‌زمانی‌شده
        try {
            $deps = $this->healthService->checkDependencies();
            $depChecks = is_array($deps['checks'] ?? null) ? $deps['checks'] : [];

            // 🛡️ FIX-S31-REVIEW-B3: seed_credentials (وجودِ رمز پیش‌فرض روی حساب‌های
            // seed) سیگنالِ «بهداشت امنیتی داخلی» است، نه وضعیتِ سرویسِ قابل‌نمایش
            // به کاربر عمومی — پیش‌تر status کلِ dependencies را degraded می‌کرد و
            // از مسیرِ overall، صفحهٔ عمومی را هم degraded می‌کرد؛ یعنی «نشت
            // غیرمستقیمِ وجودِ رمز پیش‌فرض در production» (همان پیامدِ گزارشِ
            // S31-09). از تجمیعِ عمومی حذف می‌شود و فقط در خروجیِ ادمینی
            // /health/distributed باقی می‌ماند.
            unset($depChecks['seed_credentials']);
            $depStatus = 'ok';
            foreach ($depChecks as $depCheck) {
                $one = is_array($depCheck) ? str_value($depCheck['status'] ?? 'ok') : 'ok';
                $depStatus = $this->worstStatus($depStatus, $one);
            }
            if ($depStatus !== 'ok' && $status === 'ok') {
                $status = $depStatus;
            }
            $checks = array_merge($checks, $depChecks);
        } catch (\Throwable) {
            $checks['external_gateways'] = ['status' => 'unknown'];
        }

        /** @var list<StatusComponent> $components */
        $components = [];

        // ── دیتابیس ──
        $db = $checks['database'] ?? [];
        $components[] = $this->component('database', 'دیتابیس', 'storage', $db['status'] ?? 'unknown', []);

        // ── ردیس (کش) ──
        $redis = $checks['redis'] ?? [];
        $components[] = $this->component('redis', 'سیستم کش (Redis)', 'bolt', $redis['status'] ?? 'unknown', []);

        // ── صف کارها ──
        $queue = $checks['queue'] ?? [];
        $components[] = $this->component('queue', 'صف پردازش', 'low_priority', $queue['status'] ?? 'unknown', []);

        // ── دیسک ──
        $disk = $checks['disk'] ?? [];
        $components[] = $this->component('disk', 'فضای ذخیره‌سازی', 'database_upload', $disk['status'] ?? 'unknown', []);

        // ── درگاه‌های پرداخت ──
        $gw = $checks['external_gateways'] ?? [];
        $components[] = $this->component('gateways', 'درگاه‌های پرداخت', 'payment', $gw['status'] ?? 'unknown', []);

        // ── سرویس ایمیل ──
        $components[] = $this->component('email', 'صف ارسال ایمیل', 'mail', $this->emailQueueStatus(), []);

        // ── صف رویدادها (Outbox) ──
        $outbox = $checks['outbox'] ?? [];
        $outboxStatus = is_array($outbox) ? ($outbox['status'] ?? 'unknown') : 'unknown';
        $components[] = $this->component('outbox', 'صف رویدادها (Outbox)', 'outbox', $outboxStatus, []);

        // ── پردازش توزیع‌شده (Saga / DLQ) ──
        $saga = $checks['saga'] ?? [];
        $dlq  = $checks['dlq'] ?? [];
        $sagaStatus = is_array($saga) ? ($saga['status'] ?? 'unknown') : 'unknown';
        $dlqStatus  = is_array($dlq) ? ($dlq['status'] ?? 'unknown') : 'unknown';
        $distStatus = $this->worstStatus($sagaStatus, $dlqStatus);
        $components[] = $this->component('distributed', 'پردازش توزیع‌شده (Saga/DLQ)', 'hub', $distStatus, []);

        // اگر هر جزئی error بود ولی overall ok بود، سخت‌گیرانه‌تر برو
        foreach ($components as $c) {
            if ($c['status'] === 'error' && $status === 'ok') {
                $status = 'degraded';
            }
        }

        return [
            'overall'      => $status,
            'components'   => $components,
            'generated_at' => date('Y-m-d H:i:s'),
            'platform_age_days' => $this->platformAgeDays(),
        ];
    }

    /**
     * @param array<int, array{label:string,value:string}> $details
     * @return array{key:string,label:string,icon:string,status:string,details:array<int,array{label:string,value:string}>}
     */
    private function component(string $key, string $label, string $icon, string $status, array $details): array
    {
        return [
            'key'     => $key,
            'label'   => $label,
            'icon'    => $icon,
            'status'  => $this->normalizeStatus($status),
            'details' => $details,
        ];
    }

    private function normalizeStatus(string $status): string
    {
        return match ($status) {
            'ok', 'healthy', 'operational' => 'ok',
            'degraded', 'warning'          => 'degraded',
            'error', 'down', 'critical'    => 'error',
            'disabled'                     => 'disabled',
            default                        => 'unknown',
        };
    }

    /**
     * بدترین وضعیت بین دو پروب (برای ترکیب Saga/DLQ در یک کارت)
     * ترتیب شدت: error > degraded > disabled > unknown > ok
     */
    private function worstStatus(string $a, string $b): string
    {
        $severity = ['ok' => 0, 'unknown' => 1, 'disabled' => 2, 'degraded' => 3, 'error' => 4];
        $sa = $severity[$a] ?? 1;
        $sb = $severity[$b] ?? 1;
        return $sa >= $sb ? $a : $b;
    }

    /** وضعیت صف ایمیل — بی‌خطر برای نمایش عمومی */
    private function emailQueueStatus(): string
    {
        $pending = $this->emailQueuePending();
        if ($pending === null) {
            return 'unknown';
        }
        // بیش از ۵۰۰ ایمیل در انتظار = صف عقب‌افتاده
        return $pending > 500 ? 'degraded' : 'ok';
    }

    private function emailQueuePending(): ?int
    {
        static $memo = null;
        if ($memo !== null) {
            return $memo;
        }
        try {
            // FIX-RAW-SQL: مالکیت SQL با مدل — کنترلر فقط delegate می‌کند
            $memo = (new \App\Models\EmailQueue(db()))->countPendingOrSending();
        } catch (\Throwable) {
            // خطا را کش نمی‌کنیم تا تلاش بعدی شانس داشته باشد
            return null;
        }
        return $memo;
    }

    /**
     * FIX-S31-47: نام صادقانه — «روز از اولین ثبت‌نام کاربر» است نه uptime.
     */
    private function platformAgeDays(): int
    {
        try {
            // FIX-RAW-SQL: مالکیت SQL با مدل — کنترلر فقط delegate می‌کند
            $first = (new \App\Models\User(db()))->findEarliestCreatedAt();
            if (is_string($first) && $first !== '') {
                $days = (int)floor((time() - strtotime($first)) / 86400);
                return max(1, $days);
            }
        } catch (\Throwable) {
        }
        return 1;
    }
}
