<?php

declare(strict_types=1);

namespace App\Services\SocialTask;

use App\Contracts\LoggerInterface;

/**
 * PlayIntegrityService — attestation واقعی اندروید، سرور-به-سرور.
 *
 * 🛡️ FIX-F21-01 گزینهٔ C (تصمیم مالک): attestation فقط «سیگنال تقویتی» است،
 * نه شرط عبور. دلیل (روایت مالک): اتکای انحصاری به Play Integrity/App Attest
 * برای کاربران کافه‌بازار و دستگاه‌های بدون GMS شکست می‌خورد؛ پس نبود/شکست
 * attestation هرگز جریان دوربین را fail نمی‌کند — فقط در ستون
 * attestation_status ثبت می‌شود تا fraud-guard/بررسی دستی از آن استفاده کند.
 *
 * جریان کلاسیک Play Integrity (no-GMS-safe):
 *  ۱) کلاینت اندروید با IntegrityManager یک token می‌گیرد و در درخواست
 *     requestHash را برابر sha256(nonce) (hex lowercase) می‌گذارد.
 *  ۲) کلاینت همان nonce را در فیلد nonce چالش دوربین دارد؛ توکن را در
 *     attestation.token می‌فرستد.
 *  ۳) سرور توکن را با API key عملیاتی به Google decode می‌دهد و
 *     requestDetails.requestHash را با sha256(nonce) همین چالش مقایسه می‌کند
 *     → توکن نمی‌تواند بین چالش‌ها بازیافت شود (replay-proof، چون nonce
 *     یک‌بارمصرف است).
 *
 * کلید عملیاتی: پنل ادمین → تنظیمات → کلید play_integrity_api_key (اولویت)،
 * fallback: env PLAY_INTEGRITY_API_KEY از config/services.php. خالی = سرویس
 * غیرفعال (status=disabled) — رفتار فعلی بدون هیچ فراخوانی شبکه.
 *
 * 🎯 D5 (تصمیم مالک ۲۰۲۶-۱۰-۲۶ — «الان کلید گوگل ندارم»): حالت mock برای
 * محیط بدون کلید — فقط وقتی APP_ENV در local|testing باشد «و» سوییچ پنل
 * play_integrity_mock روشن باشد فعال می‌شود (دو گارد مستقل؛ در production
 * هرگز). قرارداد توکن mock: «mock-integrity.<sha256(nonce)>» — کلاینت باید
 * خودش sha256(nonce) چالش را بسازد (دقیقاً مثل requestHash واقعی) پس همان
 * منطق مقیدسازی/راستی‌آزمایی verify طی می‌شود؛ فقط transport گوگل با پاسخ
 * ساختگی جایگزین می‌شود. راهنمای کامل: docs/PLAY-INTEGRITY-SETUP-fa.md
 */
final class PlayIntegrityService
{
    private const DECODE_URL = 'https://playintegrity.googleapis.com/v1/integrity:decodeIntegrityToken?key=';
    private const TIMEOUT_SECONDS = 5;
    private const CONNECT_TIMEOUT_SECONDS = 3;

    private LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        // 🛡️ FIX-PI-FALLBACK-LOGGER (بازبینی D5 ۲۰۲۶-۱۰-۲۶): fallback قدیمی
        // `new \App\Services\LogService()` فقط Psr\Log\LoggerInterface را
        // implement می‌کند نه قرارداد پروژه (App\Contracts\LoggerInterface) —
        // ساختِ بدون آرگومان (مثل تست‌ها/اسکریپت‌ها) همیشه TypeError می‌داد
        // (باگ نهفته؛ در production کانتینر لاگر تزریق می‌کرد و پنهان مانده بود).
        // FallbackLogger همان قرارداد را دارد، بدون وابستگی است و دقیقاً برای
        // همین سناریو (نبودِ لاگر اصلی بدون کرش) طراحی شده است.
        $this->logger = $logger ?? new \App\Support\FallbackLogger();
    }

    /** کلید عملیاتی موجود است؟ (پنل ادمین اول، سپس env) */
    public function isEnabled(): bool
    {
        // 🛡️ F21-01 (ممیزی 2026-10-23): سوییچ پنل باید واقعاً رعایت شود —
        // مانیفست بستهٔ گزینهٔ C: «فقط وقتی سوییچ پنل روشن و کلید غیرخالی باشد».
        // قبلاً سوییچ play_integrity_enabled نادیده گرفته می‌شد.
        $switch = filter_var(
            setting('play_integrity_enabled', false),
            FILTER_VALIDATE_BOOLEAN
        );
        if (!$switch) {
            return false;
        }
        return $this->apiKey() !== '';
    }

    /**
     * 🎯 D5: حالت mock فعال است؟ — فقط local|testing + سوییچ پنل
     * play_integrity_mock. گارد محیط اول است تا در production حتی با روشن‌شدن
     * اشتباهی سوییچ، mock هرگز فعال نشود (عمق دفاع).
     */
    public function isMockEnabled(): bool
    {
        $env = str_value(config('app.env', 'production'));
        if (!in_array($env, ['local', 'testing'], true)) {
            return false;
        }
        return filter_var(setting('play_integrity_mock', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function apiKey(): string
    {
        $panel = trim(str_value(setting('play_integrity_api_key', '')));
        if ($panel !== '') {
            return $panel;
        }
        return trim(str_value(config('services.play_integrity.api_key', '')));
    }

    /**
     * راستی‌آزمایی توکن Integrity. هرگز استثنا پرتاب نمی‌کند — خروجی همیشه
     * آرایهٔ وضعیت است (قرارداد «سیگنال تقویتی، غیرمسدودکننده»).
     *
     * خروجی:
     *  - status: verified | failed | disabled | unavailable
     *  - request_hash_match: bool|null
     *  - device_verdicts: list<string> (MEETS_* Levels)
     *  - licensing: string|null
     *  - error: string|null (فقط برای لاگ/ممیزی؛ به کلاینت جزئیات درز نمی‌کند)
     */
    /** @return array<string, mixed> */
    public function verify(string $token, string $challengeNonce): array
    {
        $result = [
            'status'            => 'failed',
            'request_hash_match' => null,
            'device_verdicts'   => [],
            'licensing'         => null,
            'error'             => null,
        ];

        $token = trim($token);
        if ($token === '' || $challengeNonce === '') {
            $result['error'] = 'empty_token_or_nonce';
            return $result;
        }
        // 🎯 D5: mock فقط وقتی کلید گوگل نیست (یا حتی هست ولی mock صریحاً روشن
        // است) و محیط local|testing است — عملاً «بدون کلید» مسیر تست‌پذیر می‌شود.
        $mock = $this->isMockEnabled();
        if (!$this->isEnabled() && !$mock) {
            $result['status'] = 'disabled';
            return $result;
        }

        $decoded = $mock ? $this->decodeMockToken($token) : $this->decodeToken($token);
        if ($decoded === null) {
            // شبکه/کلید/سرویس گوگل — تفاوت «نتوانستیم راستی‌آزمایی کنیم» با «جعلی»
            // (در mock: توکن خارج از قرارداد mock-integrity.<hash>)
            $result['status'] = 'unavailable';
            $result['error'] = $mock ? 'mock_decode_failed' : 'decode_failed';
            $this->logger->warning('play_integrity.decode_unavailable');
            return $result;
        }

        $requestDetails = $decoded['requestDetails'] ?? null;
        if (!is_array($requestDetails)) {
            $result['error'] = 'missing_request_details';
            return $result;
        }

        // مقیدسازی توکن به همین چالش: requestHash باید sha256(nonce) باشد.
        $expectedHash = hash('sha256', $challengeNonce);
        $requestHash = str_value($requestDetails['requestHash'] ?? '');
        $result['request_hash_match'] = hash_equals($expectedHash, $requestHash);
        if (!$result['request_hash_match']) {
            $result['error'] = 'request_hash_mismatch';
            $this->logger->warning('play_integrity.request_hash_mismatch', [
                'challenge' => substr($challengeNonce, 0, 8) . '…',
            ]);
            return $result;
        }

        $deviceIntegrity = $decoded['deviceIntegrity'] ?? null;
        $device = is_array($deviceIntegrity) ? ($deviceIntegrity['deviceRecognitionVerdict'] ?? []) : [];
        if (is_array($device)) {
            $result['device_verdicts'] = array_values(array_filter(
                array_map(static fn ($v): string => is_string($v) ? $v : '', $device)
            ));
        }
        $accountDetails = $decoded['accountDetails'] ?? null;
        $licensing = is_array($accountDetails) ? ($accountDetails['appLicensingVerdict'] ?? null) : null;
        if (is_string($licensing)) {
            $result['licensing'] = $licensing;
        }

        $result['status'] = 'verified';
        return $result;
    }

    /** @return array<string, mixed>|null */
    private function decodeToken(string $token): ?array
    {
        $ch = curl_init(self::DECODE_URL . urlencode($this->apiKey()));
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['integrity_token' => $token], JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = (int) curl_errno($ch);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            return null;
        }
        // خطای کلید/سهمیهٔ گوگل (4xx) = راستی‌آزمایی ممکن نیست؛ بدون تلاش مجدد
        $json = json_decode((string) $body, true);
        if (!is_array($json) || $code >= 400) {
            $this->logger->warning('play_integrity.decode_http_error', ['http_code' => $code]);
            return null;
        }
        return $json;
    }

    /**
     * 🎯 D5: transport ساختگی هم‌شکل پاسخ گوگل — فقط در local|testing و با
     * سوییچ play_integrity_mock (گارد در isMockEnabled). توکن باید دقیقاً
     * «mock-integrity.<hex sha256(nonce)>» باشد؛ requestHash از خود توکن
     * برداشته می‌شود تا همان مسیر مقایسهٔ hash_equalsِ verify طی شود و تست
     * واقعاً منطق مقیدسازی را بسنجد (نه یک پاسخ همیشگی verified).
     *
     * @return array<string, mixed>|null null = توکن خارج از قرارداد mock
     */
    private function decodeMockToken(string $token): ?array
    {
        if (!str_starts_with($token, 'mock-integrity.')) {
            return null;
        }
        $requestHash = substr($token, strlen('mock-integrity.'));
        if ($requestHash === '' || !ctype_xdigit($requestHash)) {
            return null;
        }
        return [
            'requestDetails'  => ['requestHash' => strtolower($requestHash)],
            'deviceIntegrity' => [
                'deviceRecognitionVerdict' => ['MEETS_BASIC_INTEGRITY', 'MEETS_DEVICE_INTEGRITY'],
            ],
            'accountDetails'  => ['appLicensingVerdict' => 'LICENSED'],
        ];
    }
}
