<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\PaymentGateway;
use App\Contracts\LoggerInterface;
use App\Exceptions\PaymentGatewayConnectionException;
use App\Exceptions\PaymentVerificationException;
use Core\CircuitBreaker;

/**
 * IDPayGateway - درگاه آیدی‌پی
 *
 * قرارداد واحد پول (W4-D، قانون کانونی تک‌ارز):
 *   مبلغ داخلی سایت همیشه «تومان» (IRT) است. واحد مستند درگاه IDPay «ریال» است،
 *   بنابراین تنها نقطهٔ تبدیل، مرز همین آداپتور است:
 *     createPayment  → خروجی: تومان ×۱۰ = ریال (bcmul دقیق، بدون float)
 *     verifyPayment  → ورودی: ریالِ بانک ÷۱۰ = تومان (bcdiv scale 4) و مقایسهٔ
 *                      نهایی همیشه در تومان انجام می‌شود.
 *   هیچ تبدیل دیگری در هیچ لایهٔ دیگری مجاز نیست (PaymentCommandService مبلغ را
 *   بدون مقیاس به این آداپتور می‌دهد و از آن می‌گیرد).
 *   FIX-CFG058 (یافتهٔ CFG-058): همین سیاست، حالت رسمی قرارداد
 *   PaymentGatewayInterface است — واحد کانونی قرارداد تومانِ numeric-string و
 *   تنها استثنای تبدیل، مرز همین آداپتور است.
 *
 * Retry Strategy:
 * - Connection timeouts: Retry 3x with exponential backoff
 * - Server errors (5xx): Retry 3x with exponential backoff
 * - Invalid API key (4xx): Do NOT retry
 */
class IDPayGateway extends BasePaymentGateway
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?object
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) return $data;
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }


    private ?\stdClass $config;
    private string $apiBaseUrl;
    private PaymentGateway $paymentGatewayModel;

    public function __construct(
        \App\Models\PaymentGateway   $paymentGatewayModel,
        CircuitBreaker               $circuitBreaker,
        \App\Contracts\LoggerInterface $logger
    ) {
        parent::__construct($logger, $circuitBreaker);
        $this->paymentGatewayModel = $paymentGatewayModel;
        $this->config = $paymentGatewayModel->getActiveGateway('idpay');
        $configuredBase = config('payment.idpay.api_url', 'https://api.idpay.ir/v1.1');
        $this->apiBaseUrl = rtrim(is_string($configuredBase) ? $configuredBase : 'https://api.idpay.ir/v1.1', '/');
    }

    protected function getGatewayConfig(): ?object
    {
        return $this->config;
    }

    /**
     * نیا پیمنٹ بنائیں
     * 
     * Retry Logic:
     * - Connection timeouts: ✅ Retry
     * - Server errors (5xx): ✅ Retry
     * - Invalid API key: ❌ Do not retry
     */
    public function createPayment(string $amount, string $description, string $callbackUrl, array $options = []): array
    {
        if (!$this->config) {
            return [
                'success' => false,
                'message' => 'درگاه آیدی‌پی غیرفعال است'
            ];
        }

        // Input validation (should not retry)
        // H-2 FIX: نرمال‌سازی یکسان با NextPay/DgPay (normalizePositiveTomanAmount).
        // قبلاً هیچ whole-Toman گاردی وجود نداشت؛ مبلغِ اعشاری تومان (مثل 1500.55)
        // در تبدیل ×10 با scale=0 بی‌صدا قطع می‌شد → کاربر مبلغی متفاوت از رکورد
        // تراکنش می‌پرداخت و وریفای همیشه mismatch می‌گرفت. اکنون مبلغِ اعشاری
        // پیش از هر تماس خارجی، fail-fast رد می‌شود و تبدیل تومان→ریال دقیق است.
        $amount = $this->normalizePositiveTomanAmount($amount);

        $orderId = \uniqid('idpay_');

        // IDPay expects amount in Rial, input is in Toman (IRT)
        // Conversion: Toman → Rial (1 Toman = 10 Rial) via BCMath (Rule #5)
        // H-2 FIX: با ورودیِ «تومانِ کامل» ضرب در ۱۰ همیشه دقیق است (هیچ ریالی قطع نمی‌شود).
        $data = [
            'order_id' => $orderId,
            'amount' => (int)bcmul(str_value($amount), '10', 0),
            'desc' => $description,
            'callback' => $callbackUrl,
            'phone' => $options['mobile'] ?? $options['phone'] ?? '',
            'mail' => $options['email'] ?? '',
        ];

        $url = $this->apiBaseUrl . '/payment';

        $headers = [
            'X-API-KEY: ' . $this->config->api_key,
            'X-SANDBOX: ' . ($this->effectiveTestMode() ? '1' : '0') // S4-M6
        ];

        try {
            // 🔄 Execute with Circuit Breaker + retry and exponential backoff
            $response = $this->executeWithCircuitBreaker($url, $data, 'POST', $headers);

            // IDPay returns 201 on success
            if (!$response['success'] || $response['http_code'] !== 201) {
                return [
                    'success' => false,
                    'message' => 'خطا در اتصال به درگاه'
                ];
            }

            $result = is_array($response['data'] ?? null) ? $response['data'] : [];

            $rawId = $result['id'] ?? null;
            $rawLink = $result['link'] ?? null;
            if ((is_string($rawId) || is_int($rawId)) && is_string($rawLink) && $rawLink !== '') {
                $authority = (string)$rawId;
                $this->logger->info('payment.idpay.payment_created', [
                    'id' => $this->maskAuthority($authority),
                    'amount_toman' => (int)$amount
                ]);

                return [
                    'success' => true,
                    'authority' => $authority,
                    'url' => $rawLink,
                    'message' => 'موفق',
                    // 💾 Save order_id to ensure verification retrieves and sends the SAME order_id
                    'order_id' => $orderId 
                ];
            }

            return [
                'success' => false,
                'message' => is_string($result['error_message'] ?? null) ? $result['error_message'] : 'خطای نامشخص'
            ];

        } catch (PaymentGatewayConnectionException $e) {
            // Connection failed after retries
            $this->logger->error('payment.idpay.connection_failed', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'message' => 'خطا در برقراری ارتباط با درگاه (بعد از تلاش مجدد)'
            ];
        } catch (\Exception $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'payment.idpay.createPayment']);
            $this->logger->error('payment.idpay.request_failed', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'message' => 'خطا در برقراری ارتباط با درگاه'
            ];
        }
    }

    /**
     * پرداخت کی تصدیق کریں
     * 
     * Retry Logic:
     * - Connection timeouts: ✅ Retry
     * - Server errors (5xx): ✅ Retry
     * - Invalid transaction: ❌ Do not retry
     */
    public function verifyPayment(string $authority, string $amount): array
    {
        if (!$this->config) {
            return [
                'success' => false,
                'message' => 'درگاه آیدی‌پی غیرفعال است'
            ];
        }

        // Input validation (should not retry)
        if (empty($authority)) {
            throw new \InvalidArgumentException('Authority cannot be empty');
        }

        // S4-L1 FIX (S33-B4 audit): بلاک ifِ خالیِ قبلی (اعتبارسنجی صوری مبلغ)
        // حذف و با گارد واقعی جایگزین شد.
        // H-2 FIX: نرمال‌سازی یکسان با DgPay/NextPay — مبلغ مورد انتظار باید
        // «تومانِ کاملِ» مثبت باشد؛ با createPayment هم‌قرارداد می‌شود تا مقایسهٔ
        // وریفای دقیق بماند (ردِ fail-closed مبلغِ ناسازگار، بدون حدس‌زدن).
        $amount = $this->normalizePositiveTomanAmount($amount);

        // 🕵️ Stateful Matching: Retrieve the EXACT same order_id originally sent during createPayment
        $orderId = null;
        try {
            $log = $this->toObject($this->paymentGatewayModel->getDb()->table('payment_logs')
                ->where('authority', '=', $authority)
                ->first());

            if ($log && isset($log->id) && !empty($log->response_data)) {
                $savedRes = \json_decode((string)$log->response_data, true);
                $orderId = is_array($savedRes) && is_scalar($savedRes['order_id'] ?? null)
                    ? (string)$savedRes['order_id']
                    : null;
            }
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'payment.idpay.verifyPayment']);
            $this->logger->error('payment.idpay.order_id_lookup_exception', ['error' => $e->getMessage()]);
        }

        // Failover to current tracking ID if historical record lookup falls short
        if (!$orderId) {
            $orderId = $authority;
        }

        $data = [
            'id' => $authority,
            'order_id' => $orderId,
        ];

        $url = $this->apiBaseUrl . '/payment/verify';

        $headers = [
            'X-API-KEY: ' . $this->config->api_key,
            'X-SANDBOX: ' . ($this->effectiveTestMode() ? '1' : '0') // S4-M6
        ];

        try {
            // 🔄 Execute with Circuit Breaker + retry and exponential backoff
            $response = $this->executeWithCircuitBreaker($url, $data, 'POST', $headers);

            // IDPay returns 200 on success
            if (!$response['success'] || $response['http_code'] !== 200) {
                throw new PaymentVerificationException(
                    'Failed to verify payment',
                    $authority,
                    ['http_code' => $response['http_code']]
                );
            }

            $result = is_array($response['data'] ?? null) ? $response['data'] : [];

            $rawStatus = $result['status'] ?? null;
            // FIX-S33-R02: تجزیهٔ سخت‌گیرانه — is_numeric("100.9") قبلاً می‌گذشت و
            // (int) آن 100 (کد موفق) می‌شد؛ اکنون فقط رقمِ محض/int بومی پذیرفته است
            $status = self::parseGatewayStatusCode($rawStatus);
            if (in_array($status, [100, 101], true)) {
                $rawTrackId = $result['track_id'] ?? null;
                $trackId = is_scalar($rawTrackId) ? (string)$rawTrackId : $authority;
                $this->logger->info('payment.idpay.verified', [
                    'authority' => $this->maskAuthority($authority),
                    'track_id' => $trackId
                ]);

                $rawAmount = $result['amount'] ?? null;
                // S4-L1 FIX (S33-B4 audit): fallback به مبلغ اعلامی فراخواننده حذف شد —
                // اگر درگاه مبلغ پرداخت‌شده را گزارش نکند، وریفای fail-closed است
                // (نمی‌توان مبلغِ قابل‌اعتبار را از ورودی حدس زد).
                if (!is_int($rawAmount) && !(is_string($rawAmount) && is_numeric($rawAmount))) {
                    $this->logger->error('payment.idpay.amount_missing_in_verify', [
                        'authority' => $this->maskAuthority($authority),
                    ]);
                    return [
                        'success' => false,
                        'message' => 'مبلغ پرداخت‌شده توسط درگاه تأیید نشد'
                    ];
                }
                // H-2 FIX: تبدیل دقیق ریال→تومان با scale 4 (scale رسمی fiat در Money).
                // bcdiv قبلی با scale=0 اعشار را قطع می‌کرد (مثلاً 15005 ریال → 1500 تومان
                // به‌جای 1500.5)؛ نتیجه مبلغِ کمتر از پرداختیِ واقعی بود و مقایسهٔ upstream
                // (bccomp scale 4) مبلغِ درست را mismatch می‌گرفت → پول کاربر در درگاه گیر می‌کرد.
                // چون createPayment فقط «تومانِ کامل» می‌پذیرد، rawAmount مضربِ ۱۰ ریال است
                // و حاصلِ این تقسیم همیشه یک تومانِ کاملِ دقیق است؛ برای ردیف‌های قدیمیِ
                // اعشاری، اختلاف این‌جا صادقانه mismatch گزارش می‌شود نه قطعِ بی‌صدا.
                $verifiedAmount = bcdiv((string)$rawAmount, '10', 4);

                // H-2 FIX: مقایسهٔ داخلیِ مبلغ وریفاشده با مبلغ اعلامی فراخواننده
                // (هم‌تراز با DgPayGateway). مسیر ادمین (PaymentAdminService::manuallyVerifyPayment)
                // فقط success را چک می‌کند و مقایسهٔ upstream (performPreVerification) را
                // ندارد؛ این گارد از تأییدِ مبلغِ متفاوت در هر مسیری جلوگیری می‌کند.
                if (bccomp($verifiedAmount, $amount, 4) !== 0) {
                    return ['success' => false, 'message' => 'مبلغ تأییدشده با مبلغ درخواست مطابقت ندارد'];
                }

                return [
                    'success' => true,
                    'ref_id' => $trackId,
                    'amount' => $verifiedAmount,
                    'message' => 'پرداخت با موفقیت انجام شد'
                ];
            }

            return [
                'success' => false,
                'message' => is_string($result['error_message'] ?? null) ? $result['error_message'] : 'تراکنش ناموفق'
            ];

        } catch (PaymentGatewayConnectionException | \Core\Exceptions\CircuitBreakerOpenException $e) {
            // Connection failed after retries
            $this->logger->error('payment.idpay.verification_connection_failed', ['error' => $e->getMessage()]);
            // FIX-R34-A: خطای ترنسپورت (timeout/DNS/TLS/5xx پس از retry) و مدارِ بازِ
            // Circuit Breaker قطعی نیستند؛ پرچم transient=true به مصرف‌کنندهٔ
            // ادمین/کرون (PaymentAdminService::manuallyVerifyPayment) می‌گوید ردیف را
            // در pending_verification نگه دارد، نه failed. بقیهٔ مصرف‌کننده‌ها فقط
            // success/message/amount را می‌خوانند — کلید افزودنیِ سازگار با گذشته است.
            return [
                'success'   => false,
                'transient' => true,
                'message'   => 'خطا در تأیید پرداخت (خطای شبکه)'
            ];
        } catch (PaymentVerificationException $e) {
            $this->logger->warning('payment.idpay.verification_failed', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'message' => 'خطا در تأیید پرداخت'
            ];
        } catch (\Exception $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'payment.idpay.verifyPayment']);
            $this->logger->error('payment.idpay.verify_failed', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'message' => 'خطا در تأیید پرداخت'
            ];
        }
    }

    public function refundPayment(string $authority): array
    {
        // IDPay refund support - implement if needed
        return [
            'success' => false,
            'message' => 'بازگشت پرداخت در این درگاه پشتیبانی نمی‌شود'
        ];
    }

    public function getName(): string
    {
        return 'idpay';
    }

    public function getGatewayName(): string
    {
        return 'idpay';
    }

    public function isActive(): bool
    {
        return $this->config !== null;
    }
}