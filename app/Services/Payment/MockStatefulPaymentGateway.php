<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\LoggerInterface;
use App\Contracts\PaymentGatewayInterface;
use Core\Cache;
use Core\CircuitBreaker;

/**
 * MockStatefulPaymentGateway — درگاه آزمونِ «با حافظه» (R70 / سگای ۸)
 *
 * چرا: MockPaymentGateway همیشه-موفق است (double بدون state — قرارداد مستند
 * سگای ۶ A3/A4) و بنابراین زنجیرهٔ سمت‌سرورِ PaymentCommandService را نمی‌توان
 * روی آن در برابر «دستکاری مبلغ callback» و «authority جعلی» به‌صورت واقعی
 * آزمود. این کلاس همان قرارداد PaymentGatewayInterface را با state واقعی
 * (Cache/Redis با TTL) پیاده می‌کند تا آزمون‌های یکپارچه بتوانند سناریوهای
 * تقلب را بازتولید کنند:
 *
 *   - createPayment: رکورد pending با authority یکتا (پیشوند MOCKSA_) و پنجرهٔ
 *     پرداخت TTL دار (پیش‌فرض ۹۰۰ ثانیه؛ options['window_seconds'] در بازهٔ
 *     ۶۰..۳۶۰۰)؛ مبلغ با BasePaymentGateway::normalizePositiveTomanAmount()
 *     نرمال و در برابر مقدار منفی/صفر/اعشاری/غیرعددی fail-closed می‌شود
 *     (FIX-CFG058 — واحد کانونی تومان).
 *   - verifyPayment: تنها منبع حقیقت (FIX-CFG059) — authority ناشناخته ⇒ رد؛
 *     مبلغِ verify باید بیت‌به‌بیت با مبلغ create بخواند (bccomp scale 8 —
 *     «مبلغ دستکاری‌شدهٔ callback» رد می‌شود)؛ تأیید دوم همان authority ⇒
 *     ALREADY_VERIFIED (تأیید تکراری هرگز ref_id تازه نمی‌دهد ⇒ دوبل-credit
 *     در مرز درگاه مسدود است)؛ گذار با claim اتمیک Cache::add انجام می‌شود
 *     تا دو verify هم‌زمان هرگز هر دو موفق نشوند.
 *   - refundPayment: طبق قرارداد FIX-CFG059 — فقط پس از verify، idempotent بر
 *     اساس authority (تکرار همان نتیجه را بازپخش می‌کند، وجه دوبار برنمی‌گردد).
 *   - verifyCallback: عیناً قرارداد BasePaymentGateway (گیت امضای HMAC /
 *     درگاه بدون-امضا) — stateless می‌ماند چون قراردادِ CFG-059 الزام می‌کند
 *     اعتبارسنجی مبلغ/authority در verify سمت‌سرور انجام شود، نه در callback.
 *
 * گارد پروداکشن: در PaymentGatewayFactory مثل 'mock' فقط در non-production
 * قابل resolve است (S4-H3) — این کلاس پول واقعی جابه‌جا نمی‌کند.
 *
 * پشتیبانی آزمون: getPaymentStatus() فقط برای آزمون/دیباگ است و در هیچ مسیر
 * محصولی فراخوانده نمی‌شود.
 */
class MockStatefulPaymentGateway extends BasePaymentGateway
{
    /** پنجرهٔ پرداخت پیش‌فرض (ثانیه) — مانند مهلت رایج درگاه‌های ایرانی (~۱۵ دقیقه). */
    public const WINDOW_DEFAULT_SECONDS = 900;

    public const WINDOW_MIN_SECONDS = 60;

    public const WINDOW_MAX_SECONDS = 3600;

    /** ماندگاری رکورد پس از verify/refund برای تشخیص تکراری و بازپرداخت idempotent. */
    public const RETENTION_AFTER_TERMINAL_SECONDS = 86400;

    /** TTL ادعای گذار (verify/refund) برای یک‌بارمصرف‌بودن اتمیک. */
    private const CLAIM_TTL_SECONDS = 60;

    private const STATUS_PENDING = 'pending';

    private const STATUS_VERIFIED = 'verified';

    private const STATUS_REFUNDED = 'refunded';

    private Cache $cache;

    public function __construct(LoggerInterface $logger, CircuitBreaker $circuitBreaker, ?Cache $cache = null)
    {
        parent::__construct($logger, $circuitBreaker);
        $this->cache = $cache ?? new Cache();
    }

    /**
     * کلید رکورد پرداخت در کش.
     */
    private function recordKey(string $authority): string
    {
        return 'payment:mock_stateful:' . $authority;
    }

    /**
     * کلید ادعای گذار (verify/refund) — یک‌بارمصرف با Cache::add.
     */
    private function claimKey(string $authority, string $transition): string
    {
        return 'payment:mock_stateful:claim:' . $transition . ':' . $authority;
    }

    /**
     * خواندن رکورد؛ null اگر نبود/منقضی شد.
     *
     * @return array<string, mixed>|null
     */
    private function readRecord(string $authority): ?array
    {
        $raw = $this->cache->get($this->recordKey($authority));
        if (!is_array($raw)) {
            return null;
        }
        return $raw;
    }

    /**
     * نوشتن رکورد با TTL ثانیه‌ای.
     *
     * @param array<string, mixed> $record
     */
    private function writeRecord(string $authority, array $record, int $ttlSeconds): bool
    {
        return $this->cache->setSeconds($this->recordKey($authority), $record, $ttlSeconds);
    }

    /**
     * وضعیت خام رکورد را برای آزمون/دیباگ برمی‌گرداند (مسیر محصول از آن
     * استفاده نمی‌کند — پشتیبانی سگای ۸ و تست‌های pin).
     *
     * @return array<string, mixed>|null
     */
    public function getPaymentStatus(string $authority): ?array
    {
        $authority = trim($authority);
        if ($authority === '') {
            return null;
        }
        return $this->readRecord($authority);
    }

    /**
     * ایجاد پرداخت با state واقعی.
     *
     * FIX-CFG058: مبلغ numeric-string تومان؛ خطای اعتبارسنجی در پاکت
     * success=false برمی‌گردد (قرارداد createPayment — نه استثنا).
     */
    public function createPayment(string $amount, string $description, string $callbackUrl, array $options = []): array
    {
        try {
            $normalized = $this->normalizePositiveTomanAmount($amount);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('payment.mock_stateful.create_invalid_amount', [
                'reason' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'مبلغ نامعتبر است: ' . $e->getMessage()];
        }

        $window = int_value($options['window_seconds'] ?? self::WINDOW_DEFAULT_SECONDS); // 🛡️ R76/PHPStan: cast ایمن mixed→int
        $window = max(self::WINDOW_MIN_SECONDS, min(self::WINDOW_MAX_SECONDS, $window));

        $authority = 'MOCKSA_' . bin2hex(random_bytes(10));
        $record = [
            'amount'         => $normalized,
            'status'         => self::STATUS_PENDING,
            'description'    => $description,
            'callback_url'   => $callbackUrl,
            'created_at'     => date('c'),
            'verified_at'    => null,
            'ref_id'         => null,
            'refund_id'      => null,
            'window_seconds' => $window,
            'user_id'        => isset($options['user_id']) && is_numeric($options['user_id']) ? (int)$options['user_id'] : null,
        ];
        $this->writeRecord($authority, $record, $window);

        $this->logger->info('payment.mock_stateful.created', [
            'authority_masked' => substr($authority, 0, 12) . '…',
            'amount' => $normalized,
            'window_seconds' => $window,
        ]);

        return [
            'success'        => true,
            'authority'      => $authority,
            'url'            => 'https://mock-stateful.pay/pay?authority=' . urlencode($authority),
            'message'        => 'پرداخت آزمایشی stateful ساخته شد',
            'window_seconds' => $window,
        ];
    }

    /**
     * تأیید سمت‌سرور با state — تنها منبع حقیقت پرداخت.
     *
     * @param string $authority شناسه پرداخت
     * @param string $amount مبلغ تراکنش به تومان جهت تطابق
     * @return array<string, mixed> شامل success/ref_id/amount/status (+code در رد)
     * @throws \InvalidArgumentException authority خالی یا مبلغ نامعتبر (قرارداد interface)
     */
    public function verifyPayment(string $authority, string $amount): array
    {
        $authority = trim($authority);
        if ($authority === '') {
            throw new \InvalidArgumentException('Authority نمی‌تواند خالی باشد');
        }
        $normalized = $this->normalizePositiveTomanAmount($amount);

        $record = $this->readRecord($authority);
        if ($record === null) {
            // authority جعلی یا منقضی‌شده — رد قطعی (نه transient)
            $this->logger->warning('payment.mock_stateful.verify_unknown_authority', [
                'authority_masked' => substr($authority, 0, 12) . '…',
            ]);
            return [
                'success' => false,
                'code'    => 'AUTHORITY_NOT_FOUND',
                'message' => 'شناسه پرداخت ناشناخته یا منقضی است',
            ];
        }

        $status = str_value($record['status'] ?? ''); // 🛡️ R76/PHPStan: cast ایمن mixed→string
        if ($status === self::STATUS_VERIFIED) {
            // تأیید تکراری — ref_id تازه نمی‌دهد؛ دوبل-credit در مرز درگاه مسدود
            return [
                'success' => false,
                'code'    => 'ALREADY_VERIFIED',
                'ref_id'  => $record['ref_id'],
                'message' => 'این پرداخت قبلاً تأیید شده است',
            ];
        }
        if ($status === self::STATUS_REFUNDED) {
            return [
                'success' => false,
                'code'    => 'ALREADY_REFUNDED',
                'message' => 'این پرداخت بازگردانده شده است',
            ];
        }

        // تطابق مبلغ — مقایسه در تومان با bccomp (FIX-CFG058)؛ مقدار مورد
        // انتظار در پاسخ لو داده نمی‌شود (بدون oracle برای مهاجم).
        if (bccomp($normalized, str_value($record['amount'] ?? '0'), 8) !== 0) { // 🛡️ R76/PHPStan: cast ایمن mixed→string
            $this->logger->warning('payment.mock_stateful.verify_amount_mismatch', [
                'authority_masked' => substr($authority, 0, 12) . '…',
            ]);
            return [
                'success' => false,
                'code'    => 'AMOUNT_MISMATCH',
                'message' => 'مبلغ تأییدشده با مبلغ درخواست مطابقت ندارد',
            ];
        }

        // گذار اتمیک: اولین verify برنده می‌شود؛ رقیبِ هم‌زمان transient می‌گیرد
        // و در تلاش بعدی به شاخهٔ ALREADY_VERIFIED می‌رسد.
        if (!$this->cache->add($this->claimKey($authority, 'verify'), '1', self::CLAIM_TTL_SECONDS)) {
            return [
                'success'   => false,
                'code'      => 'CONCURRENT_VERIFY',
                'transient' => true,
                'message'   => 'تأیید هم‌زمان دیگری در جریان است؛ دوباره تلاش کنید',
            ];
        }

        $refId = 'MOCKREF_' . strtoupper(bin2hex(random_bytes(8)));
        $record['status'] = self::STATUS_VERIFIED;
        $record['ref_id'] = $refId;
        $record['verified_at'] = date('c');
        $this->writeRecord($authority, $record, self::RETENTION_AFTER_TERMINAL_SECONDS);

        $this->logger->info('payment.mock_stateful.verified', [
            'authority_masked' => substr($authority, 0, 12) . '…',
            'amount' => $normalized,
        ]);

        return [
            'success' => true,
            'ref_id'  => $refId,
            'amount'  => $normalized,
            'status'  => self::STATUS_VERIFIED,
            'message' => 'پرداخت با موفقیت تأیید شد',
        ];
    }

    /**
     * بازپرداخت idempotent — فقط پس از verify (FIX-CFG059).
     */
    public function refundPayment(string $authority): array
    {
        $authority = trim($authority);
        $record = $authority === '' ? null : $this->readRecord($authority);
        if ($record === null) {
            return ['success' => false, 'code' => 'AUTHORITY_NOT_FOUND', 'message' => 'شناسه پرداخت ناشناخته است'];
        }

        $status = str_value($record['status'] ?? ''); // 🛡️ R76/PHPStan: cast ایمن mixed→string
        if ($status === self::STATUS_PENDING) {
            return ['success' => false, 'code' => 'NOT_VERIFIED', 'message' => 'بازپرداخت فقط پس از تأیید پرداخت ممکن است'];
        }
        if ($status === self::STATUS_REFUNDED) {
            // idempotent — همان نتیجه بازپخش می‌شود، وجه دوبار برنمی‌گردد
            return [
                'success'   => true,
                'refund_id' => $record['refund_id'],
                'message'   => 'این پرداخت قبلاً بازگردانده شده بود (نتیجهٔ idempotent)',
            ];
        }

        if (!$this->cache->add($this->claimKey($authority, 'refund'), '1', self::CLAIM_TTL_SECONDS)) {
            return [
                'success'   => false,
                'code'      => 'CONCURRENT_REFUND',
                'transient' => true,
                'message'   => 'بازپرداخت هم‌زمان دیگری در جریان است؛ دوباره تلاش کنید',
            ];
        }

        $refundId = 'MOCKRFD_' . strtoupper(bin2hex(random_bytes(6)));
        $record['status'] = self::STATUS_REFUNDED;
        $record['refund_id'] = $refundId;
        $this->writeRecord($authority, $record, self::RETENTION_AFTER_TERMINAL_SECONDS);

        $this->logger->info('payment.mock_stateful.refunded', [
            'authority_masked' => substr($authority, 0, 12) . '…',
        ]);

        return ['success' => true, 'refund_id' => $refundId, 'message' => 'بازپرداخت ثبت شد'];
    }

    /**
     * این درگاه state در پرداخت دارد اما callback آن همچنان بدون-امضاست؛
     * قرارداد Base (گیت امضا فقط با ادعای امضا) عیناً برقرار می‌ماند.
     */
    protected function usesSignedCallbacks(): bool
    {
        return false;
    }

    /**
     * بدون ردیف پیکربندی DB — mock فقط non-production است (گارد factory).
     */
    protected function getGatewayConfig(): ?object
    {
        return null;
    }

    public function getName(): string
    {
        return 'mock_stateful';
    }

    public function getGatewayName(): string
    {
        return 'mock_stateful';
    }

    public function isActive(): bool
    {
        return true;
    }
}
