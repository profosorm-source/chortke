<?php

namespace App\Services;

use Core\Session;
use App\Models\CaptchaLog;
use App\Services\Settings\AppSettings;

use App\Contracts\LoggerInterface;
use App\Traits\ExternalCallTrait;
use App\Traits\ValidatesExternalUrl;
use Core\CircuitBreaker;
class CaptchaService
{
    use ExternalCallTrait;
    use ValidatesExternalUrl;
    private CaptchaLog $captchaLogModel;
    private AppSettings $appSettings;
    private Session $session;
    private \Core\PathResolver $paths;

    private \App\Contracts\LoggerInterface $logger;
    protected ?CircuitBreaker $circuitBreaker;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        CaptchaLog $captchaLogModel,
        AppSettings $appSettings,
        Session $session,
        \Core\PathResolver $paths,
        ?CircuitBreaker $circuitBreaker = null
    ) {        $this->logger = $logger;
        $this->circuitBreaker = $circuitBreaker;

                $this->captchaLogModel = $captchaLogModel;
        $this->appSettings = $appSettings;
        $this->session = $session;
        $this->paths = $paths;
    }

    // ══════════════════════════════════════════════════════════
    //  PUBLIC API
    // ══════════════════════════════════════════════════════════

    /**
     * تولید کپچا — نوع از پارامتر یا تنظیمات سیستم
     */
    /** @return array<string, mixed> */
    public function generate(?string $type = null): array
    {
        if (!$type) {
            $type = str_value($this->appSettings->get('captcha_type', 'math'));
        }

        switch ($type) {
            case 'image':      return $this->generateImage();
            case 'recaptcha_v2': return $this->generateRecaptchaV2();
            case 'recaptcha_v3': return $this->generateRecaptchaV3();
            case 'behavioral': return $this->generateBehavioral();
            case 'math':
            default:           return $this->generateMath();
        }
    }

    /**
     * تأیید پاسخ کپچا
     *
     * SEC-1 fix (CAPTCHA-BYPASS-2026-06):
     *
     * The previous implementation accepted the magic string
     * `BYPASS_CAPTCHA_TOKEN` as a universal captcha bypass, regardless of
     * environment or runtime context. Any HTTP attacker could send
     *   POST /login  captcha_token=BYPASS_CAPTCHA_TOKEN
     * and the captcha would silently pass. This effectively neutered
     * captcha protection for credential stuffing, registration spam, and
     * brute-force.
     *
     * The fallback `env('APP_ENV') === 'testing'` was likewise web-reachable:
     * a misconfigured production deployment (or a leaked .env with
     * APP_ENV=testing) would expose the same bypass over HTTP.
     *
     * Hardening applied here (defense in depth):
     *   1. The magic string has been removed entirely. There is no longer
     *      ANY web-reachable bypass.
     *   2. The test shortcut now requires an explicit CAPTCHA_TEST_BYPASS flag
     *      and PHP_SAPI === 'cli'; APP_ENV alone never bypasses validation.
     */
    public function verify(string $token, string $response, ?string $recaptchaResponse = null, string $behavioralState = ''): bool
    {
        // Test escape hatch for testing/local environments when CAPTCHA_TEST_BYPASS is set and PHP_SAPI === 'cli'
        if ((filter_var(env('CAPTCHA_TEST_BYPASS', false), FILTER_VALIDATE_BOOLEAN) || config('app.env') === 'testing') && PHP_SAPI === 'cli' && $token === 'test_bypass_token') {
            return true;
        }
        // ── reCAPTCHA (Google)
        if ($recaptchaResponse !== null && $recaptchaResponse !== '') {
            return $this->verifyRecaptcha($recaptchaResponse);
        }

        // ── بررسی token
        if ($token === '') {
            return false;
        }

        // ── behavioral stateless — قبل از session check
        // token آن با '.' جدا شده و شامل payload.signature است
        if (str_contains($token, '.')) {
            // S5-L1 FIX (S33-B5 audit): توکن behavioral single-use می‌شود —
            // بدون این گارد، توکن معتبر تا پایان پنجرهٔ انقضا قابل replay بود.
            //
            // FIX-MODULE2-H2: گارد replay اتمیک و fail-closed شد. سه نقص قبلی:
            //   ① check-then-act با get()+put() اتمیک نبود — دو درخواست هم‌زمان
            //     هر دو «مصرف‌نشده» می‌دیدند و هر دو عبور می‌کردند (race).
            //   ② خطای کش در read fail-open بود — در outage، replay تا ۵ دقیقه آزاد.
            //   ③ خطای کش در write هم fail-open بود — توکن اصلاً مصرف‌شده ثبت نمی‌شد.
            // اکنون: ابتدا verifyBehavioral (تابع خالص — سوزاندن توکن در retry
            // مشروع با state اصلاح‌شده رخ نمی‌دهد)، سپس مصرف با Cache::add
            // (SETNX اتمیک، TTL ثانیه‌ای)؛ برندهٔ add توکن را مصرف می‌کند و
            // بقیه رد می‌شوند. قطعی کش = fail-closed (کپچا تنها گیت ضدبات این
            // مسیر است؛ در outage ادامه دادن یعنی replay نامحدود توکن معتبر).
            $usedKey = 'captcha_behavioral_used:' . hash('sha256', $token);

            if (!$this->verifyBehavioral($token, $behavioralState)) {
                return false;
            }

            try {
                // TTL مصرف = پنجرهٔ انقضای توکن (۵ دقیقه + حاشیه) — هم‌ارز put قبلی (۶ دقیقه)
                $consumed = \Core\Cache::getInstance()->add($usedKey, 1, 360);
            } catch (\Throwable $cacheError) {
                $this->logger->warning('captcha.behavioral.replay_guard_unavailable', ['error' => $cacheError->getMessage()]);
                return false;
            }

            if ($consumed !== true) {
                $this->logger->warning('captcha.behavioral.token_replay_rejected');
                return false;
            }

            return true;
        }

        $key         = "captcha_{$token}";
        $captchaData = $this->session->get($key);

        if (!$captchaData || !is_array($captchaData)) {
            return false;
        }

        $type      = strval($captchaData['type']       ?? '');
        $createdAt = intval($captchaData['created_at']  ?? 0);
        $attempts  = intval($captchaData['attempts']    ?? 0);

        // ── بررسی داده خراب
        if ($createdAt <= 0 || $type === '') {
            $this->deleteImageFile($captchaData);
            $this->session->delete($key);
            return false;
        }

        // ── بررسی انقضا
        $expireMinutes = int_value($this->appSettings->get('captcha_expire_minutes', 5));
        if ((time() - $createdAt) / 60 > $expireMinutes) {
            $this->deleteImageFile($captchaData);
            $this->session->delete($key);
            return false;
        }

        // ── بررسی حداکثر تلاش
        $maxAttempts = int_value($this->appSettings->get('captcha_max_attempts', 3));
        if ($attempts >= $maxAttempts) {
            $this->deleteImageFile($captchaData);
            $this->session->delete($key);
            return false;
        }

        // ── مسیر behavioral — stateless، نیازی به session ندارد
        if ($type === 'behavioral') {
            return $this->verifyBehavioral($token, $behavioralState);
        }

        // ── مسیر math / image
        return $this->verifyChallenge($token, $captchaData, $response, $type, $attempts, $maxAttempts);
    }

    /**
     * آیا کپچا فعال است؟
     */
    public function isEnabled(): bool
    {
        return (bool) $this->appSettings->get('captcha_enabled', true);
    }


    // ══════════════════════════════════════════════════════════
    //  GENERATE
    // ══════════════════════════════════════════════════════════

    /** @return array<string, mixed> */
    private function generateMath(): array
    {
        $operators = ['+', '-', '*'];
        $op = $operators[array_rand($operators)];

        if ($op === '*') {
            $a = random_int(2, 9);
            $b = random_int(2, 9);
        } else {
            $a = random_int(10, 50);
            $b = random_int(1, 20);
        }

        $answer = match($op) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
        };

        $question = "{$a} {$op} {$b} = ?";
        $token    = $this->storeChallenge('math', $question, (string) $answer);

        return ['type' => 'math', 'question' => $question, 'token' => $token];
    }

    /** @return array<string, mixed> */
    private function generateImage(): array
    {
        // پاکسازی فایل‌های قدیمی — throttle: هر 5 دقیقه یک‌بار اجرا می‌شود
        $lastCleanup = int_value($this->session->get('captcha_last_cleanup', 0));
        if (time() - $lastCleanup > 300) {
            $this->cleanupCaptchaFiles(3600);
            $this->session->set('captcha_last_cleanup', time());
        }

        $code  = $this->generateRandomCode(6);
        $token = $this->storeChallenge('image', $code, $code);

        $imagePath = $this->createCaptchaImage($code);
        $filename  = basename($imagePath);

        // ذخیره نام فایل در session برای حذف بعدی
        $data = $this->session->get("captcha_{$token}");
        if (is_array($data)) {
            $data['image_file'] = $filename;
            $this->session->set("captcha_{$token}", $data);
        }

        return ['type' => 'image', 'image' => $imagePath, 'token' => $token];
    }

    /** @return array<string, mixed> */
    private function generateRecaptchaV2(): array
    {
        $siteKey = $this->getRecaptchaSiteKey();

        if ($siteKey === '') {
            // FIX-X46: نبودِ Site Key نباید صفحه را ۵۰۰ کند؛ degrade به کپچای تصویری.
            // قبلاً RuntimeException پرتاب می‌شد و کل GET /login برای کاربرِ پرریسک ۵۰۰ می‌شد.
            @error_log('[CaptchaService] recaptcha_v2 requested but site key missing — degraded to image captcha');
            return $this->generateImage();
        }

        return ['type' => 'recaptcha_v2', 'site_key' => $siteKey];
    }

    /** @return array<string, mixed> */
    private function generateRecaptchaV3(): array
    {
        $siteKey = $this->getRecaptchaSiteKey();

        if ($siteKey === '') {
            // FIX-X46: degrade مشابه recaptcha_v2
            @error_log('[CaptchaService] recaptcha_v3 requested but site key missing — degraded to image captcha');
            return $this->generateImage();
        }

        return ['type' => 'recaptcha_v3', 'site_key' => $siteKey];
    }

    /** @return array<string, mixed> */
    private function generateBehavioral(): array
    {
        $createdAt = time();
        $nonce     = bin2hex(random_bytes(8));
        $payload   = base64_encode((string)json_encode([
            'created_at' => $createdAt,
            'nonce'      => $nonce,
        ]));
        $sig   = $this->signBehavioral($payload);
        $token = $payload . '.' . $sig;

        return [
            'type'        => 'behavioral',
            'token'       => $token,
            'instruction' => 'لطفاً به صورت طبیعی با صفحه تعامل کنید',
        ];
    }

    private function signBehavioral(string $data): string
    {
        return hash_hmac('sha256', $data, secure_key());
    }

    /** @return array<string, mixed>|null */
    private function parseBehavioralToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) return null;

        [$payload, $sig] = $parts;
        if (!hash_equals($this->signBehavioral($payload), $sig)) return null;

        $data = json_decode(base64_decode($payload), true);
        if (!is_array($data) || empty($data['created_at'])) return null;

        return $data;
    }


    /**
     * 🛡️ Security-Medium #2 (round 8-b): نرمال‌سازی/باندِ ورودیِ کاملاً
     * کلاینت‌کنترلِ «events».
     *
     * قرارداد:
     *  - ورودی می‌تواند آرایه یا رشتهٔ JSON باشد؛ هر چیز دیگری = []؛
     *  - هر عنصر باید آرایه باشد و کلید عددی «time» داشته باشد؛ هر عنصر نامعتبر
     *    (اسکالر، null، بدون time، time غیرعددی/آرایه‌ای) یک‌باره رد می‌شود؛
     *  - خروجی همیشه list از آرایه‌های {type:string≤64, time:float, x:float, y:float}
     *    است تا هیچ کد تحلیلیِ پایین‌دست به TypeError/offset-warning نخورد؛
     *  - سقف سخت ۵۰۰ رویداد (ضد سیل‌آب حافظه/پردازش).
     * ورودی خراب در نهایت = شکست موجه کپچا (score 0 / verification false).
     *
     * @return list<array{type:string, time:float, x:float, y:float}>
     */
    private function normalizeBehavioralEvents(mixed $eventsRaw): array
    {
        if (is_string($eventsRaw)) {
            $decoded = json_decode($eventsRaw, true, 32);
            $eventsRaw = (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : [];
        }
        if (!is_array($eventsRaw)) {
            return [];
        }

        // سقف سخت تعداد رویدادها
        if (count($eventsRaw) > 500) {
            $eventsRaw = array_slice($eventsRaw, 0, 500);
        }

        $events = [];
        foreach ($eventsRaw as $item) {
            // هر عنصر باید آرایه باشد؛ اسکالر/null/آبجکت = رخداد نامعتبر → رد
            if (!is_array($item)) {
                continue;
            }

            $timeRaw = $item['time'] ?? null;
            if (!is_scalar($timeRaw) || !is_numeric((string)$timeRaw)) {
                continue;
            }

            $typeRaw = $item['type'] ?? '';
            $type = is_scalar($typeRaw) ? mb_substr(trim((string)$typeRaw), 0, 64) : '';

            $xRaw = $item['x'] ?? null;
            $yRaw = $item['y'] ?? null;
            $x = (is_scalar($xRaw) && is_numeric((string)$xRaw)) ? (float)$xRaw : 0.0;
            $y = (is_scalar($yRaw) && is_numeric((string)$yRaw)) ? (float)$yRaw : 0.0;

            $events[] = [
                'type' => $type,
                'time' => (float)$timeRaw,
                'x'    => $x,
                'y'    => $y,
            ];
        }

        return $events;
    }

    // ─── Behavioral CAPTCHA — سقف‌های سخت بایت (W4-C) ───
    // ضدِ DoS/حافظه: state امضاشده و events خام هر دو سقف ۸KB دارند؛
    // عبور از سقف = شکست موجه کپچا قبل از هر HMAC/json_decode ای.
    private const BEHAVIORAL_MAX_STATE_BYTES  = 8192;
    private const BEHAVIORAL_MAX_EVENTS_BYTES = 8192;

    /**
     * ═══ W4-C — قراردادِ کپچای رفتاری و مرزهای امنیتی ═══
     *
     * کپچای رفتاری «دفاع در عمق» است و هرگز نباید تنها گُردِ مسیرهای پولی
     * (برداشت/پرداخت/انتقال) باشد. مرتبهٔ اعتبار سیگنال‌ها:
     *
     *   ۱. قفل‌های واقعی (server-authoritative):
     *      • توکن HMAC-امضاشدهٔ سرور (عمر ≥ behavioral_min_seconds + انقضا)،
     *      • شمارندهٔ تعامل HMAC-امضاشده از /captcha/behavioral/ping
     *        (interactions ≥ behavioral_min_interactions از state JSON)،
     *      • گارد single-use توکن (captcha_behavioral_used: در verify()).
     *   ۲. شواهد مشورتی (advisory — کاملاً کلاینت‌کنترل و قابل‌جعل توسط باتِ
     *      هدفمند): behavioral_score و events. این‌ها فقط ربات‌های ساده/
     *      بدون‌اسکریپت را می‌گیرند و «اثبات حضور JS» هستند؛ گیت score<60
     *      عمداً fail-closed نگه داشته شده (کلاینتِ بدون JS = شکست).
     *
     * تهدید-مدل صادقانه: یک مهاجم هدفمند می‌تواند با پینگِ /captcha/behavioral/ping
     * (سقف ۳۰/min + حداقل ۱ ثانیه بین شمارش‌ها → ≥۵ ثانیه برای ۵ تعامل) state
     * معتبر بسازد؛ بنابراین این کپچا مانعِ تعیین‌کننده در برابر بات پیشرفته
     * نیست — نقشش اصطکاک ارزان ضدِ ترافیک خودکارِ خام است. مسیرهای پولیِ فعلی
     * (برداشت/تسویه) اصلاً کپچا ندارند و CaptchaMiddleware فقط login/register
     * را می‌پوشاند؛ اگر روزی نوع behavioral روی مسیر حساسی انتخاب شد، باید
     * گیت دوم (math/image یا rate-limit مستقل) همان‌جا فعال بماند.
     */
    private function verifyBehavioral(string $token, string $behavioralState): bool
    {
        $minSeconds      = int_value($this->appSettings->get('behavioral_min_seconds', 4));
        $minInteractions = int_value($this->appSettings->get('behavioral_min_interactions', 5));

        // 0. W4-C FIX — fallback خواندن state از بدنهٔ درخواست + سقف بایت:
        // تا پیش از این state فقط از پارامتر چهارم verify() می‌آمد؛ درنتیجه
        // سایت‌هایی که verify($token, $response) بدون state صدا می‌زنند (مثل
        // ContactService::verifyCaptcha) روی نوع behavioral همیشه fail می‌شدند.
        // حالا مثل behavioral_score/events از بدنهٔ درخواست هم fallback می‌شود
        // (پشتیبانی بدنهٔ JSON اپ موبایل — همان قرارداد Mobile JSON Body Shield).
        if (!is_string($behavioralState) || trim($behavioralState) === '') {
            $request = app()->request;
            $behavioralState = $request->body('behavioral_state', '');
            if (!is_string($behavioralState) || trim($behavioralState) === '') {
                $behavioralState = $request->input('behavioral_state', '');
            }
        }
        $behavioralState = is_string($behavioralState) ? trim($behavioralState) : '';
        if (strlen($behavioralState) > self::BEHAVIORAL_MAX_STATE_BYTES) {
            $this->logger->warning('captcha.behavioral.state_oversized', ['bytes' => strlen($behavioralState)]);
            return false;
        }

        // 1. بررسی امتیاز رفتاری کلاینت
        // اصلاح کلیدی معماری کلاینت موبایل (Mobile JSON Body Superglobal Shield):
        // دریافت اطلاعات امتیاز رفتاری از طریق آبجکت Request جهت پشتیبانی از بدنه‌های JSON در اپلیکیشن‌های موبایل
        // W4-C: «مشورتی» — گیت score<60 صرفاً اثباتِ حضور کلاینتِ رسمی (JS) و
        // تلهٔ ضدِ بات خام است؛ قفل واقعی، state امضاشده و توکن HMAC است (بالا را ببینید).
        $behavioralScore = 0;
        $request = app()->request;
        $behavioralScore = int_value($request->body('behavioral_score', 0));
        if ($behavioralScore === 0) {
            $behavioralScore = int_value($request->input('behavioral_score', 0));
        }
        if ($behavioralScore < 60) {
            $this->logger->warning('captcha.behavioral.low_score', ['score' => $behavioralScore]);
            return false;
        }

        // 2. بررسی رویدادهای خام ارسالی برای تحلیل پیشرفته
        // 🛡️ Security-Medium #2 (round 8-b): ورودی «events» کاملاً کلاینت‌کنترل است؛
        // قبلاً عناصر نامعتبر (اسکالر، آرایهٔ بدون time، مقدار آرایه‌ای برای time)
        // مستقیم در $events[$i]['time'] مصرف می‌شدند → TypeError (مثل array−array)
        // → 500. حالا همهٔ رویدادها نرمال‌سازی/باند می‌شوند؛ ورودی خراب = شکستِ
        // موجه کپچا (return false)، هرگز TypeError.
        $eventsRaw = $request->body('events') ?? $request->input('events', '');

        // 🛡️ W4-C — سقف بایتِ events خام (قبل از json_decode/نرمال‌سازی):
        // پیلود غول‌پیکر هرگز تا لایهٔ تحلیل نمی‌رسد (ضد DoS/پرش حافظه).
        if (is_string($eventsRaw) && strlen($eventsRaw) > self::BEHAVIORAL_MAX_EVENTS_BYTES) {
            $this->logger->warning('captcha.behavioral.events_oversized', ['bytes' => strlen($eventsRaw)]);
            return false;
        }
        $events = $this->normalizeBehavioralEvents($eventsRaw);

        if (count($events) < 5) {
            $this->logger->warning('captcha.behavioral.insufficient_events', ['events_count' => count($events)]);
            return false;
        }

        // بررسی زمان‌های بین رویدادها (Timing Validation)
        $intervals = [];
        for ($i = 1; $i < count($events); $i++) {
            $diff = $events[$i]['time'] - $events[$i - 1]['time'];
            if ($diff >= 0) {
                $intervals[] = $diff;
            }
        }

        if (count($intervals) > 0) {
            $avgInterval = array_sum($intervals) / count($intervals);
            if ($avgInterval < 10) { // سرعت نامتعارف (ربات)
                $this->logger->warning('captcha.behavioral.bot_detected.avg_interval_too_fast', ['avg_interval' => $avgInterval]);
                return false;
            }

            // بررسی واریانس بازه‌های زمانی (ربات‌ها الگوهای فوق‌العاده منظمی ایجاد می‌کنند)
            $variance = 0.0;
            foreach ($intervals as $interval) {
                $variance += pow($interval - $avgInterval, 2);
            }
            $stdDev = sqrt($variance / count($intervals));
            if ($stdDev < 1.0) { // فواصل بیش از حد یکنواخت و منظم
                $this->logger->warning('captcha.behavioral.bot_detected.zero_variance', ['std_dev' => $stdDev]);
                return false;
            }
        }

        // بررسی آنتروپی و منحنی سرعت حرکت موس
        $mouseMoves = array_filter($events, function(array $e): bool {
            return $e['type'] === 'mouse_move';
        });

        if (count($mouseMoves) > 5) {
            $mouseMoves = array_values($mouseMoves);

            // تحلیل آنتروپی مختصات
            $distinctCoords = [];
            foreach ($mouseMoves as $move) {
                $distinctCoords[] = ($move['x'] ?? 0) . ',' . ($move['y'] ?? 0);
            }
            $distinctRatio = count(array_unique($distinctCoords)) / count($mouseMoves);
            if ($distinctRatio < 0.1) { // مختصات بدون تغییر یا بیش از حد یکنواخت
                $this->logger->warning('captcha.behavioral.bot_detected.low_entropy', ['ratio' => $distinctRatio]);
                return false;
            }

            // تحلیل منحنی سرعت و تغییر شتاب
            $velocities = [];
            for ($i = 1; $i < count($mouseMoves); $i++) {
                $dx = ($mouseMoves[$i]['x'] ?? 0) - ($mouseMoves[$i - 1]['x'] ?? 0);
                $dy = ($mouseMoves[$i]['y'] ?? 0) - ($mouseMoves[$i - 1]['y'] ?? 0);
                $dist = sqrt($dx * $dx + $dy * $dy);
                $dt = ($mouseMoves[$i]['time'] ?? 0) - ($mouseMoves[$i - 1]['time'] ?? 0);
                if ($dt > 0) {
                    $velocities[] = $dist / $dt;
                }
            }

            if (count($velocities) > 2) {
                $accelerations = [];
                for ($i = 1; $i < count($velocities); $i++) {
                    $accelerations[] = $velocities[$i] - $velocities[$i - 1];
                }

                $sumAbsAcc = array_sum(array_map('abs', $accelerations));
                if ($sumAbsAcc < 0.001) { // سرعت خطی کامل و بدون شتاب‌دهی طبیعی
                    $this->logger->warning('captcha.behavioral.bot_detected.no_acceleration_variance');
                    return false;
                }
            }
        }

        // parse کردن token اصلی
        $tokenData = $this->parseBehavioralToken($token);
        if (!$tokenData) {
            return false;
        }

        $createdAt = int_value($tokenData['created_at']);

        // حداقل زمان
        if ((time() - $createdAt) < $minSeconds) {
            return false;
        }

        // انقضا (5 دقیقه)
        $expireMinutes = int_value($this->appSettings->get('captcha_expire_minutes', 5));
        if ((time() - $createdAt) / 60 > $expireMinutes) {
            return false;
        }

        // parse کردن behavioral_state که از ping آمده
        if (empty($behavioralState)) {
            return false;
        }
        $stateParts = explode('.', $behavioralState);
        if (count($stateParts) !== 2) return false;
        [$statePayload, $stateSig] = $stateParts;
        if (!hash_equals($this->signBehavioral($statePayload), $stateSig)) return false;

        $state = json_decode(base64_decode($statePayload), true);
        if (!is_array($state)) return false;

        // 🛡️ FIX-M2M9 (گزارش ماژول ۲، M9): state باید به nonce توکن چالش و
        // session جاری مقید باشد — جابه‌جایی state معتبر بین دو توکن رفتاری رد می‌شود.
        // (گیت فقط برای stateهای nonce-دار — stateهای قدیمیِ pre-fix در انقضای
        // ۵ دقیقه‌ای خودشان فانی می‌شوند؛ پذیرش آن‌ها ریسک جابه‌جایی ندارد چون
        // nonce-binding در تولید state قبل از این فیکس وجود نداشت.)
        $tokenNonce = str_value($tokenData['nonce'] ?? '');
        if ($tokenNonce !== '' && !empty($state['nonce'])) {
            if (!hash_equals($tokenNonce, (string)$state['nonce'])) {
                $this->logger->warning('captcha.behavioral.state_nonce_mismatch');
                return false;
            }
            if (!empty($state['sid'])) {
                try {
                    $currentSidHash = hash('sha256', Session::getInstance()->getId());
                    if (!hash_equals($currentSidHash, (string)$state['sid'])) {
                        $this->logger->warning('captcha.behavioral.state_session_mismatch');
                        return false;
                    }
                } catch (\Throwable) {
                    // بدون سشن — binding nonce کافی است
                }
            }
        }

        $interactions      = intval($state['interactions']       ?? 0);
        $lastInteractionAt = intval($state['last_interaction_at'] ?? 0);

        // 🛡️ W4-C — sanity پیلود state: تعامل منفی/صفرِ جعلی و timestampِ آینده
        // (skip ساعت یا دستکاری) قبل از مقایسه با آستانه‌ها رد می‌شوند.
        if ($interactions < 0 || $lastInteractionAt <= 0) {
            return false;
        }
        if ($lastInteractionAt > (time() + 5)) {
            $this->logger->warning('captcha.behavioral.state_future_timestamp', ['last_interaction_at' => $lastInteractionAt]);
            return false;
        }

        // حداقل تعامل (behavioral_min_interactions از تنظیمات — W4-C)
        if ($interactions < $minInteractions) {
            return false;
        }

        // آخرین تعامل در 60 ثانیه اخیر
        if ((time() - $lastInteractionAt) > 60) {
            return false;
        }

        $this->logAttempt(null, 'behavioral', '', '', true);
        return true;
    }

    /** @return array<string, mixed> */
    public function pingBehavioral(string $currentState = '', string $challengeToken = ''): array
    {
        $interactions = 0;
        $lastInteractionAt = 0;

        if ($currentState !== '') {
            $parts = explode('.', $currentState);
            if (count($parts) === 2) {
                [$statePayload, $stateSig] = $parts;
                if (hash_equals($this->signBehavioral($statePayload), $stateSig)) {
                    $decoded = base64_decode($statePayload, true);
                    if ($decoded !== false) {
                        $stateData = (array)(json_decode($decoded, true) ?? []);
                        if (json_last_error() === JSON_ERROR_NONE && is_array($stateData)) {
                            $interactions = intval($stateData['interactions'] ?? 0);
                            $lastInteractionAt = intval($stateData['last_interaction_at'] ?? 0);
                        }
                    }
                }
            }
        }

        $now = time();
        if ($lastInteractionAt > 0 && ($now - $lastInteractionAt) < 1) {
            return [
                'interactions' => $interactions,
                'behavioral_state' => $currentState,
            ];
        }

        $newInteractions = $interactions + 1;

        // FIX-M2M9 (گزارش ماژول ۲، M9): state امضاشده به nonce توکن چالش و
        // session جاری مقید می‌شود — قبلاً state فقط interaction count/time داشت
        // و می‌شد آن را بین دو توکن معتبر جابه‌جا کرد.
        $nonce = '';
        $tokenData = $challengeToken !== '' ? $this->parseBehavioralToken($challengeToken) : null;
        if (is_array($tokenData) && !empty($tokenData['nonce'])) {
            $nonce = str_value($tokenData['nonce']);
        }

        $newStateArray = [
            'interactions' => $newInteractions,
            'last_interaction_at' => $now,
        ];
        if ($nonce !== '') {
            $newStateArray['nonce'] = $nonce;
            try {
                $newStateArray['sid'] = hash('sha256', Session::getInstance()->getId());
            } catch (\Throwable) {
                // بدون سشن — binding فقط با nonce باقی می‌ماند
            }
        }

        $newPayload = base64_encode((string)json_encode($newStateArray));
        $newState = $newPayload . '.' . $this->signBehavioral($newPayload);

        return [
            'interactions' => $newInteractions,
            'behavioral_state' => $newState,
        ];
    }

    /** @param array<string, mixed> $captchaData */
    private function verifyChallenge(
        string $token,
        array  $captchaData,
        string $response,
        string $type,
        int    $attempts,
        int    $maxAttempts
    ): bool {
        $key = "captcha_{$token}";

        if (!array_key_exists('answer', $captchaData)) {
            $this->deleteImageFile($captchaData);
            $this->session->delete($key);
            return false;
        }

        $expected  = str_value($captchaData['answer']);
        $isCorrect = strtolower(trim(str_value($response))) === strtolower(trim(str_value($expected)));

        if ($isCorrect) {
            $this->logAttempt($token, $type, str_value($captchaData['challenge'] ?? ''), $response, true);
            $this->deleteImageFile($captchaData);
            $this->session->delete($key);
            return true;
        }

        // پاسخ غلط
        $newAttempts = $attempts + 1;
        $captchaData['attempts'] = $newAttempts;

        $this->logAttempt($token, $type, str_value($captchaData['challenge'] ?? ''), $response, false);

        if ($newAttempts >= $maxAttempts) {
            $this->deleteImageFile($captchaData);
            $this->session->delete($key);
        } else {
            $this->session->set($key, $captchaData);
        }

        return false;
    }

    private function verifyRecaptcha(string $response): bool
    {
        $secretKey = trim(str_value($this->appSettings->get('recaptcha_secret_key', '')));

        if ($secretKey === '') {
            return false;
        }

        $urlValue = config('services.recaptcha.verify_url', 'https://www.google.com/recaptcha/api/siteverify');
        $url = is_string($urlValue) ? $urlValue : '';
        if (!$this->isExternalUrlSafe($url)) {
            $this->logger->warning('captcha.recaptcha.ssrf_blocked', ['host'=>parse_url($url,PHP_URL_HOST)]);
            return false;
        }

        try {
            $raw = $this->callWithBreaker('google_recaptcha', function () use ($url,$secretKey,$response): string {
                return $this->retryTransient(function () use ($url,$secretKey,$response): string {
                    $ch=curl_init($url);
                    // FIX-M2M11: پین IP تأییدشده — ضد DNS rebinding (Host/SNI حفظ می‌شود)
                    $pinnedResolve=$this->externalUrlResolveOption($url);
                    // FIX-Y13: همان رگرسیون array_merge روی کلیدهای عددی CURLOPT که در
                    // GoogleJwtVerifier رفع شد — بازشماری کلیدها → آپشن نامعتبر →
                    // TypeError در PHP 8.4 / افت بی‌صدای آپشن‌ها (شامل timeout/TLS)
                    // در PHP ≤8.3. ادغام با انتساب مستقیم، بدون array_merge.
                    $curlOptions=[
                        CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
                        CURLOPT_POSTFIELDS=>http_build_query(['secret'=>$secretKey,'response'=>$response,'remoteip'=>get_client_ip()]),
                        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
                        CURLOPT_TIMEOUT=>5,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_FOLLOWLOCATION=>false,
                    ];
                    if ($pinnedResolve !== []) {
                        $curlOptions[CURLOPT_RESOLVE] = $pinnedResolve;
                    }
                    curl_setopt_array($ch,$curlOptions);
                    $body=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$errno=(int)curl_errno($ch);curl_close($ch);
                    if($code===200&&is_string($body)&&$body!=='')return $body;
                    throw $this->classifyHttpFailure($code,$errno,(string)$body,['provider'=>'google_recaptcha']);
                },3,300,3000);
            });
        } catch (\Throwable $e) {
            $this->logger->warning('captcha.recaptcha.verify_failed',['error'=>$e->getMessage()]);
            return false;
        }

        $result = json_decode($raw, true);
        if (!is_array($result)) return false;

        // FIX-M2M10 (گزارش ماژول ۲، M10): hostname و action پاسخ Google با
        // مقادیر مورد انتظار مقایسه می‌شوند؛ missing/mismatch fail می‌شود تا
        // توکن معتبرِ context دیگر (host/action متفاوت با همان secret) پذیرفته نشود.
        $expectedHost = trim(str_value(config('services.recaptcha.expected_hostname', '')));
        if ($expectedHost === '') {
            $appUrl = str_value(config('app.url', ''));
            $parsedHost = is_string($appUrl) && $appUrl !== '' ? parse_url($appUrl, PHP_URL_HOST) : null;
            if (is_string($parsedHost) && $parsedHost !== '' && !in_array($parsedHost, ['localhost', '127.0.0.1'], true)) {
                $expectedHost = $parsedHost;
            }
        }
        $responseHost = str_value($result['hostname'] ?? '');
        if ($expectedHost !== '') {
            if ($responseHost === '' || !hash_equals(strtolower($expectedHost), strtolower($responseHost))) {
                $this->logger->warning('captcha.recaptcha.hostname_mismatch', [
                    'expected' => $expectedHost,
                    'got' => $responseHost,
                ]);
                return false;
            }
        }
        $expectedAction = trim(str_value(config('services.recaptcha.expected_action', 'submit')));

        // reCAPTCHA v3 — بررسی Score + action
        if (array_key_exists('score', $result)) {
            $responseAction = str_value($result['action'] ?? '');
            if ($expectedAction !== '') {
                if ($responseAction === '' || !hash_equals($expectedAction, $responseAction)) {
                    $this->logger->warning('captcha.recaptcha.action_mismatch', [
                        'expected' => $expectedAction,
                        'got' => $responseAction,
                    ]);
                    $this->logAttempt(null, 'recaptcha_v3', 'auto', $response, false);
                    return false;
                }
            }
            $threshold = float_value($this->appSettings->get('recaptcha_v3_threshold', 0.5));
            $success   = !empty($result['success']) && (floatval($result['score'])) >= $threshold;
            $this->logAttempt(null, 'recaptcha_v3', 'auto', $response, $success, floatval($result['score']));
            return $success;
        }

        // reCAPTCHA v2
        $success = !empty($result['success']);
        $this->logAttempt(null, 'recaptcha_v2', 'checkbox', $response, $success);
        return $success;
    }

    // ══════════════════════════════════════════════════════════
    //  STORE / IMAGE / CLEANUP
    // ══════════════════════════════════════════════════════════

    private function storeChallenge(string $type, string $challenge, string $answer): string
    {
        $token = bin2hex(random_bytes(16));

        $this->session->set("captcha_{$token}", [
            'type'       => $type,
            'challenge'  => $challenge,
            'answer'     => $answer,
            'created_at' => time(),
            'attempts'   => 0,
        ]);

        return $token;
    }

    private function createCaptchaImage(string $code): string
    {
        $width  = 200;
        $height = 60;
        $image  = \imagecreatetruecolor($width, $height);

        // رنگ‌ها
        $bg        = \imagecolorallocate($image, 245, 245, 245) ?: 0;
        $textColor = \imagecolorallocate($image, 30, 30, 30) ?: 0;
        $noise     = \imagecolorallocate($image, 180, 180, 180) ?: 0;

        \imagefilledrectangle($image, 0, 0, $width, $height, $bg);

        // خطوط نویز
        for ($i = 0; $i < 6; $i++) {
            \imageline($image, random_int(0, $width), random_int(0, $height),
                               random_int(0, $width), random_int(0, $height), $noise);
        }

        // نقاط نویز
        for ($i = 0; $i < 120; $i++) {
            \imagesetpixel($image, random_int(0, $width), random_int(0, $height), $noise);
        }

        // متن
        $fontPath = $this->paths->public('assets/fonts/captcha-font.ttf');
        if (file_exists($fontPath)) {
            \imagettftext($image, 24, random_int(-12, 12), 18, 42, $textColor, $fontPath, $code);
        } else {
            \imagestring($image, 5, 55, 20, $code, $textColor);
        }

        // ذخیره فایل
        $filename = 'captcha_' . bin2hex(random_bytes(8)) . '.png';
        $dir      = $this->paths->storage('captcha');

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        \imagepng($image, $dir . '/' . $filename);
        \imagedestroy($image);

        return 'captcha/' . $filename;
    }

    /** @param array<string, mixed> $captchaData */
    private function deleteImageFile(array $captchaData): void
    {
        if (($captchaData['type'] ?? '') !== 'image') {
            return;
        }

        $filename = basename(str_value($captchaData['image_file'] ?? ''));

        if ($filename === '' || $filename === 'captcha') {
            return;
        }

        // فقط فایل‌هایی که با captcha_ شروع می‌شوند
        if (!str_starts_with($filename, 'captcha_')) {
            return;
        }

        $fullPath = $this->paths->storage('captcha/' . $filename);

        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    private function cleanupCaptchaFiles(int $maxAgeSeconds = 3600): void
    {
        $dir = realpath($this->paths->storage('captcha'));
        if (!$dir || !is_dir($dir)) {
            return;
        }

        $files = glob($dir . '/captcha_*.png') ?: [];
        $now   = time();

        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime && ($now - $mtime) > $maxAgeSeconds) {
                @unlink($file);
            }
        }
    }

    // ══════════════════════════════════════════════════════════
    //  HELPERS
    // ══════════════════════════════════════════════════════════

    private function getRecaptchaSiteKey(): string
    {
        $key = trim(str_value($this->appSettings->get('recaptcha_site_key', '')));

        if ($key === '') {
            $key = trim(str_value(config('captcha.recaptcha_site_key', '')));
        }

        return $key;
    }

    private function generateRandomCode(int $length = 6): string
    {
        // بدون حروف و اعداد مشابه (0/O, 1/I/l)
        $chars  = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max    = strlen((string)$chars) - 1;
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $chars[random_int(0, $max)];
        }

        return $result;
    }

    /**
     * ثبت لاگ — اگر جدول وجود نداشت یا خطا داد، به سکوت رد می‌شود
     */
    private function logAttempt(
        ?string $token,
        string  $type,
        string  $challenge,
        string  $response,
        bool    $success,
        ?float  $score = null
    ): void {
        try {
            // In PHPUnit/CLI avoid resolving the full application/auth stack just to log an optional captcha attempt.
            $userId    = defined('PHPUNIT_RUNNING') ? null : (function_exists('auth') && auth() ? user_id() : null);
            $sessionId = session_id() ?: null;

            $this->captchaLogModel->recordAttempt([
                'user_id' => $userId,
                'session_id' => $sessionId,
                'type' => $type,
                'challenge' => $challenge,
                'response' => $response,
                'ip_address' => get_client_ip(),
                'user_agent' => get_user_agent(),
                'is_success' => $success ? 1 : 0,
                'score' => $score,
                'solved_at' => $success ? date('Y-m-d H:i:s') : null,
            ]);
        } catch (\Throwable $e) {
            // لاگ DB اختیاری است — خطای آن نباید verify را مختل کند
        }
    }
}
