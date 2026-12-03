<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\LoggerInterface;
use App\Contracts\WalletServiceInterface;
use App\Contracts\CircuitBreakerInterface;
use App\Models\PaymentLog;
use App\Services\OutboxService;
use App\Services\SagaOrchestrator;
use App\Services\Shared\IdempotencyService;
use Core\Database;
use Core\RateLimiter;
use Core\ValueObjects\Money;

/**
 * PaymentCommandService — ایجاد و پردازش callback پرداخت آنلاین
 *
 * @phpstan-type CallbackData array<string, scalar|null>
 * @phpstan-type PaymentResult array<string, mixed>
 * @phpstan-type GatewayVerification array<string, mixed>
 * @phpstan-type AmountValidation array{valid: bool, errors: array<string, string>}
 *
 * مسئولیت‌های این کلاس:
 *   - create()   : ارسال درخواست به درگاه و ثبت در payment_logs
 *   - callback() : تأیید برگشت از درگاه، واریز به wallet، ارسال event
 *
 * این کلاس از PaymentService بزرگ جدا شده تا Single Responsibility رعایت شود.
 * PaymentService اکنون Facade‌ای است که به این سرویس و سرویس‌های کوچک‌تر delegate می‌کند.
 */
class PaymentCommandService
{
    private LoggerInterface $logger;
    private PaymentLog $log;
    private PaymentGatewayFactory $gatewayFactory;
    private IdempotencyService $idempotencyService;
    private Database $db;
        private WalletServiceInterface $walletService;
    private SagaOrchestrator $sagaOrchestrator;
    private ?CircuitBreakerInterface $circuitBreaker;
    private ?RateLimiter $rateLimiter;
    private ?OutboxService $outbox;

    /**
     * Payment persistence and gateway adapters may return arrays in unit tests;
     * production database rows are always normalized to stdClass before field access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data instanceof \stdClass) return $data;
        if (is_array($data)) return (object)$data;
        return null;
    }

    public function __construct(
        LoggerInterface $logger,
        PaymentLog $log,
        PaymentGatewayFactory $gatewayFactory,
        IdempotencyService $idempotencyService,
        Database $db,
        WalletServiceInterface $walletService,
        SagaOrchestrator $sagaOrchestrator,
        ?CircuitBreakerInterface $circuitBreaker = null,
        ?RateLimiter $rateLimiter = null,
        ?OutboxService $outbox = null
    ) {
        $this->logger             = $logger;
        $this->log                = $log;
        $this->gatewayFactory     = $gatewayFactory;
        $this->idempotencyService = $idempotencyService;
        $this->db                 = $db;
        $this->walletService      = $walletService;
        $this->sagaOrchestrator   = $sagaOrchestrator;
        $this->circuitBreaker     = $circuitBreaker;
        $this->rateLimiter        = $rateLimiter;
        $this->outbox             = $outbox;
    }

    // ─── Public API ───────────────────────────────────────────────────────────

    /** @return PaymentResult */
    public function create(
        int $userId,
        string $gatewayName,
        string $amount,
        int $bankCardId,
        string $idempotencyKey,
        string $clientIp = '',
        string $userAgent = ''
    ): array {
        $gatewayName = strtolower(trim($gatewayName));
        $val = $this->validateAmount($amount);
        if (!$val['valid']) {
            return ['success' => false, 'message' => 'مبلغ نامعتبر است', 'errors' => $val['errors']];
        }
        $amount = Money::fromString($amount, 'irt')->getAmount();

        $gw = $this->gateway($gatewayName);
        if (!$gw) {
            // circuit open → پیام واضح، یا درگاه نامعتبر → پیام عمومی
            if ($this->circuitBreaker?->isOpen("payment_gateway:{$gatewayName}")) {
                return $this->gatewayUnavailableResponse($gatewayName);
            }
            return ['success' => false, 'message' => 'درگاه پرداخت نامعتبر است'];
        }

        \App\Services\Sentry\SentryExceptionHandler::addBreadcrumb(
            'Payment create initiated',
            'payment',
            'info',
            ['user_id' => $userId, 'gateway' => $gatewayName, 'amount' => $amount]
        );

        // X157 (ادامهٔ X155): ساخت پرداخت «دستور تکرارپذیر» است — کاربر ممکن است پرداخت
        // قبلی را رها کند و بعداً همان مبلغ را دوباره بسازد. وقتی کلاینت کلید نمی‌فرستد
        // (فقط مسیر API مستقیم؛ فرم وب همیشه nonce per-render دارد)، کلید قطعی
        // (gateway:amount) باعث بازپخش پاسخ create قبلی می‌شد (authority/nonce قدیمی).
        // اکنون fallback در هر تلاش یکتاست؛ retry با همان کلید کلاینت idempotent می‌ماند.
        $clientPart = ($idempotencyKey !== '') ? $idempotencyKey : uniqid('auto_', true);
        $idemKey = "payment_create_{$userId}_" . hash('sha256', "{$gatewayName}:{$amount}:{$clientPart}");

        return $this->idempotencyService->execute(
            'payment_create',
            $userId,
            ['amount' => $amount, 'gw' => $gatewayName],
            function () use ($userId, $gatewayName, $amount, $bankCardId, $clientIp, $userAgent, $gw) {
                // S4-M3 FIX (S33-B4 audit): قبلاً فراخوانی HTTP درگاه (تا ~۶۰ ثانیه
                // با ۳ retry) داخل تراکنشِ باز و زیر قفل FOR UPDATE انجام می‌شد →
                // گرسنگی قفل/کانکشن روی pool DB. اکنون سه فاز با تراکنش‌های کوتاه:
                //   فاز ۱ (tx کوتاه): اعتبارسنجی کارت + تولید nonce/callback → commit
                //   فاز ۲ (بدون tx): تماس HTTP درگاه — هیچ قفل/تراکنشی نگه داشته نمی‌شود
                //   فاز ۳ (tx کوتاه): ثبت ردیف پرداخت با authority دریافتی
                // سمانتیک خطا دست‌نخورده است: هر شکستی = هیچ ردیفی ثبت نمی‌شود.
                try {
                    // ── فاز ۱: tx کوتاه اعتبارسنجی ─────────────────────────
                    $this->db->beginTransaction();
                    try {
                        if ($bankCardId > 0) {
                            $card = $this->toObject($this->db->selectOne(
                                "SELECT * FROM bank_cards WHERE id = ? AND user_id = ? AND is_verified = 1 AND deleted_at IS NULL FOR UPDATE",
                                [$bankCardId, $userId]
                            ));
                            if (!$card) {
                                throw new \RuntimeException('کارت بانکی انتخاب شده تأیید نشده یا معتبر نیست.');
                            }
                        }

                        // H-06/H-08: nonce را پیش از ساخت callback URL تولید کن و آن را به‌صورت
                        // پارامتر کوئریِ استاندارد و rawurlencode‌شده به URL بازگشت بیفزای تا از طریق
                        // ریدایرکت درگاه به callback حمل شود و در آن‌جا با nonceِ ذخیره‌شده تطبیق یابد.
                        // پیش از این، nonce پس از فراخوانی درگاه ساخته می‌شد و هرگز به URL بازگشت
                        // نمی‌رسید؛ در نتیجه گاردِ nonce در checkPaymentIntegrity هر callback معتبری را رد می‌کرد.
                        $nonce = bin2hex(random_bytes(16));
                        $callbackUrl = $this->buildCallbackUrl($gatewayName, $nonce);
                    } catch (\Throwable $e) {
                        if ($this->db->inTransaction()) {
                            $this->db->rollback();
                        }
                        throw $e;
                    }
                    $this->db->commit(); // S4-M3: قفل/تراکنش پیش از HTTP بسته می‌شود

                    // ── فاز ۲: HTTP درگاه — خارج از تراکنش و قفل ────────────
                    if (method_exists($gw, 'requestPayment')) {
                        $gwResponse = $gw->requestPayment($amount, $callbackUrl, [
                            'user_id'   => $userId,
                            'client_ip' => $clientIp,
                            'mobile'    => '',
                        ]);
                    } else {
                        $gwResponse = $gw->createPayment((string)$amount, 'شارژ کیف پول', $callbackUrl, [
                            'user_id'   => $userId,
                            'client_ip' => $clientIp,
                            'mobile'    => '',
                        ]);
                        if (!empty($gwResponse['url']) && empty($gwResponse['redirect_url'])) {
                            $gwResponse['redirect_url'] = $gwResponse['url'];
                        }
                    }

                    if (empty($gwResponse['success']) || empty($gwResponse['authority'])) {
                        throw new \RuntimeException($gwResponse['message'] ?? 'خطا در ارتباط با درگاه پرداخت');
                    }

                    $authority = strval($gwResponse['authority']);

                    // ── فاز ۳: tx کوتاه ثبت پرداخت ──────────────────────────
                    // یادداشت رقابتی: کارت ممکن است بین فاز ۱ و ۳ حذف شود؛ چون
                    // bank_card_id صرفاً اطلاعات توصیفی است (هیچ جابه‌جایی پولی به
                    // کارت وابسته نیست)، بازخوانی سبکِ بدون قفل کفایت می‌کند.
                    if ($bankCardId > 0) {
                        $cardStillValid = $this->db->selectOne(
                            "SELECT id FROM bank_cards WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
                            [$bankCardId, $userId]
                        );
                        if (!$cardStillValid) {
                            throw new \RuntimeException('کارت بانکی انتخاب شده دیگر معتبر نیست.');
                        }
                    }

                    $this->db->beginTransaction();
                    try {
                        // FIX-S33-R01 (گزارش بخش ۱۳): order_id آیدی‌پی/نکست‌پی که درگاه در
                        // پاسخ create برمی‌گرداند باید هم‌زمان با authority ثبت شود؛
                        // IDPayGateway::verifyPayment آن را از response_data همین ردیف
                        // می‌خواند و در غیابش به authority fallback می‌کرد — یعنی create با
                        // سفارش A و verify با سفارش B (ناسازگاری قرارداد create/verify).
                        $responseData = [];
                        $gwOrderId = $gwResponse['order_id'] ?? null;
                        if (is_scalar($gwOrderId) && (string)$gwOrderId !== '') {
                            $responseData['order_id'] = (string)$gwOrderId;
                        }
                        $logId = $this->log->create([
                            'user_id'         => $userId,
                            'gateway'         => $gatewayName,
                            'authority'       => $authority,
                            'amount'          => $amount,
                            'bank_card_id'    => $bankCardId > 0 ? $bankCardId : null,
                            'status'          => 'pending',
                            'request_data'    => json_encode([
                                'callback_nonce' => $nonce,
                                'client_ip'      => $clientIp,
                                'user_agent'     => $userAgent,
                            ], JSON_UNESCAPED_UNICODE),
                            'response_data'   => $responseData === [] ? null : json_encode($responseData, JSON_UNESCAPED_UNICODE),
                            'idempotency_key' => $nonce,
                            'created_at'      => date('Y-m-d H:i:s'),
                        ]);
                    } catch (\Throwable $e) {
                        if ($this->db->inTransaction()) {
                            $this->db->rollback();
                        }
                        throw $e;
                    }
                    $this->db->commit();

                    $this->logStart($gatewayName, ['payment_id' => $logId, 'authority' => $authority, 'amount' => $amount]);

                    return [
                        'success'        => true,
                        'payment_id'     => $logId,
                        'authority'      => $authority,
                        'payment_url'    => is_string($gwResponse['redirect_url'] ?? null) ? $gwResponse['redirect_url'] : '',
                        'callback_nonce' => $nonce,
                    ];
                } catch (\Throwable $e) {
                    $this->logError($gatewayName, $e->getMessage(), ['user_id' => $userId, 'amount' => $amount]);
                    \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                        'operation' => 'payment.create',
                        'gateway'   => $gatewayName,
                        'amount'    => $amount,
                    ]);
                    // FIX-R2-17: پیام خام استثنا (شامل DSN/جزئیات provider/SQL) به
                    // کاربر نمی‌رسد — استثنا پیش‌تر همین‌جا catch شده و sanitization
                    // لایه‌های بالاتر هرگز روی آن اجرا نمی‌شد. جزئیات در لاگ/Sentry
                    // هست؛ پاسخِ کاربر پیام عمومی + کد همبستگی است.
                    $correlationId = 'pay_create_' . substr(bin2hex(random_bytes(6)), 0, 10);
                    $this->logger->error('payment.create.generic_response', [
                        'correlation_id' => $correlationId,
                        'user_id'        => $userId,
                        'gateway'        => $gatewayName,
                    ]);
                    return ['success' => false, 'message' => 'خطا در ایجاد پرداخت. لطفاً بعداً دوباره تلاش کنید.', 'error_code' => $correlationId];
                }
            },
            $idemKey
        );
    }

    /**
     * @param array<string, mixed> $callbackData
     * @param array<string, mixed>|null $preVerifiedResult
     * @return PaymentResult
     */
    public function callback(
        string $gatewayName,
        array $callbackData,
        ?int $sessionUserId = null,
        string $clientIp = '',
        string $userAgent = '',
        bool $isInternal = false,
        ?array $preVerifiedResult = null
    ): array {
        $gatewayName = strtolower(trim((string)$gatewayName));
        if (!preg_match('/^[a-z0-9_-]{2,30}$/', $gatewayName)) {
            $this->logger->critical('payment.callback.invalid_gateway_name', ['gateway' => $gatewayName]);
            return ['success' => false, 'message' => 'درگاه پرداخت نامعتبر است'];
        }

        $callbackData = $this->sanitizeCallbackPayload($callbackData);

        if ($clientIp === '') {
            $clientIp = get_client_ip();
        }

        // FIX-R18-M2b: مسیر server-to-server داخلی (کرون ReconcilePaymentsJob) IP عمومی
        // ندارد؛ IPِ CLI هرگز با whitelist تولید مطابقت نمی‌کند و reconcile واقعی به
        // «دسترسی غیرمجاز» می‌خورد (پرداخت‌های pending مشروع failed می‌شدند). برای این
        // مسیرِ فقط-داخلی، rate-limit عمومی و whitelist callback دور زده می‌شود؛
        // endpoint عمومی HTTP هر دو گارد را حفظ می‌کند. متد verifyIpWhitelist و گارد
        // fail-closed production آن دست‌نخورده باقی می‌ماند (pin S23-⑩).
        // 🧹 FIX-M22-CLOSE (F2): فراخوانندهٔ داخلی (ReconcilePaymentsJob →
        // ProcessPaymentCallbackJob) صفر دیسپچر بود و حذف شد؛ پارامتر isInternal و
        // گاردهایش به‌عنوان قرارداد عمومی متد حفظ شده‌اند (فراخوان آیندهٔ داخلی، اگر
        // روزی ساخته شود، همان قرارداد را خواهد داشت).
        if (!$isInternal) {
            $rateLimitError = $this->checkRateLimit($gatewayName, $clientIp);
            if ($rateLimitError) return $rateLimitError;
        } else {
            $this->logger->info('payment.callback.internal_verify_path', ['gateway' => $gatewayName]);
        }

        $authority = strval($callbackData['authority'] ?? $callbackData['Authority'] ??
            $callbackData['trans_id'] ?? $callbackData['id'] ??
            $callbackData['token'] ?? ''
        );

        $authError = $this->validateAuthorityFormat($gatewayName, $authority);
        if ($authError) return $authError;

        $pay = $this->toObject($this->log->where('authority', $authority)->first());
        if (!$pay) {
            return ['success' => false, 'message' => 'پرداخت یافت نشد'];
        }

        // FIX-S33-C2 (گزارش بخش ۱۳): whitelist IP ارائه‌دهنده فقط برای مسیرهای
        // «بدون nonce معتبر» (webhook سرور-به-سرور) معنا دارد؛ callback مرورگری از
        // IP خودِ کاربر می‌آید و با پیکربندیِ پیش‌فرضِ whitelist، ردِ «دسترسی غیرمجاز»
        // می‌خورد (پرداخت سالم هرگز تکمیل نمی‌شد). اکنون درخواستِ حاملِ nonce معتبرِ
        // ذخیره‌شده (بازگشت مرورگرِ ریدایرکت‌شده از درگاه) از whitelist عبور می‌کند —
        // امنیت واقعی همان nonce + verify سمت‌سرور + integrity-check است؛ درخواست
        // بدون nonce (S2S) همچنان زیر whitelist و گارد fail-closed تولید می‌ماند
        // (متد verifyIpWhitelist و pin S23-⑩ دست‌نخورده).
        if (!$isInternal) {
            $storedRequestDataForIp = @(array)(json_decode($pay->request_data ?? '', true) ?? []) ?: [];
            $storedNonceForIp = $storedRequestDataForIp['callback_nonce'] ?? null;
            $storedNonceForIp = is_scalar($storedNonceForIp) ? strval($storedNonceForIp) : '';
            $callbackNonceForIp = $callbackData['nonce'] ?? null;
            $callbackNonceForIp = is_scalar($callbackNonceForIp) ? strval($callbackNonceForIp) : '';
            $hasValidNonceForIp = $storedNonceForIp !== '' && hash_equals($storedNonceForIp, $callbackNonceForIp);
            if (!$hasValidNonceForIp) {
                $ipError = $this->verifyIpWhitelist($gatewayName, $clientIp);
                if ($ipError) return $ipError;
            }
        }

        $integrityError = $this->checkPaymentIntegrity($pay, $gatewayName, $authority, $callbackData, $sessionUserId);
        if ($integrityError) return $integrityError;

        \App\Services\Sentry\SentryExceptionHandler::addBreadcrumb(
            'Payment callback received',
            'payment',
            'info',
            ['gateway' => $gatewayName, 'authority' => substr($authority, 0, 6) . '***', 'user_id' => (int)$pay->user_id]
        );

        $idemKey = "payment_cb:{$gatewayName}:{$authority}";
        $userId  = (int)$pay->user_id;

        $gw = $this->gateway($gatewayName);
        if (!$gw) {
            if ($this->circuitBreaker?->isOpen("payment_gateway:{$gatewayName}")) {
                return $this->gatewayUnavailableResponse($gatewayName);
            }
            return ['success' => false, 'message' => 'درگاه نامعتبر است'];
        }

        if (!$gw->verifyCallback($callbackData)) {
            return ['success' => false, 'message' => 'امضای بازگشت پرداخت معتبر نیست'];
        }

        $status = $this->normalizeCallbackStatus($callbackData['Status'] ?? $callbackData['status'] ?? null);
        // FIX-R18-M3: نتیجهٔ verify قبلاً-گرفته‌شده (مسیر ادمین/داخلی) در صورت وجود
        // استفاده می‌شود و فراخوانی دومِ verifyPayment به درگاه حذف می‌شود — دو verify
        // متوالی می‌توانستند نتیجهٔ واگرا بدهند و ردیفِ موفق را بعد از موفقیت failed کنند.
        // اعتبارسنجیِ مبلغِ همان gate اصلی اینجا دوباره اعمال می‌شود (دروازهٔ پول دست‌نخورده).
        $verify = $preVerifiedResult !== null
            ? $this->validatePreVerifiedResult($pay, $preVerifiedResult)
            : $this->performPreVerification($gw, $pay, $gatewayName, $authority, $status);

        if (is_array($verify) && isset($verify['success']) && $verify['success'] === false
            && ($verify['message'] ?? '') === 'مبلغ پرداخت شده با مبلغ درگاه مطابقت ندارد') {
            $this->logger->critical('payment.callback.gateway_amount_mismatch', [
                'gateway'        => $gatewayName,
                'authority'      => $authority,
                'expected'       => $pay->amount ?? null,
                'gateway_amount' => $verify['gateway_amount'] ?? null,
            ]);
            return $verify;
        }

        if (isset($verify['is_pending_review'])) {
            return ['success' => false, 'message' => 'خطا در ارتباط با درگاه. درخواست شما در صف بررسی قرار گرفت.'];
        }

        $result = $this->idempotencyService->execute(
            'payment_callback',
            $userId,
            array_merge($callbackData, ['authority' => $authority]),
            function () use ($gatewayName, $callbackData, $authority, $pay, $status, $verify) {
                try {
                    // BUGFIX-PAYMENT-CALLBACK-TX-ROOT: متدهای کمکی زیر (lockPaymentRecord
                    // با FOR UPDATE، verifyLockedPaymentStatus، handleCancelledPayment،
                    // updatePaymentVerificationStatus) فرض می‌کردند یک تراکنش بیرونی از
                    // قبل باز است و مستقیم $this->db->commit() صدا می‌زدند — اما
                    // IdempotencyKey::wrapInstance() تراکنش idempotency-check خودش را
                    // (در check()) قبل از اجرای این callback می‌بندد، پس این callback
                    // اصلاً داخل هیچ تراکنشی اجرا نمی‌شد. نتیجه: هر بار که این مسیرهای
                    // commit() زودهنگام صدا زده می‌شدند، یک RuntimeException واقعی
                    // ("No active transaction to commit") پرتاب می‌شد که توسط catch
                    // عمومی زیر بی‌صدا به پیام «خطای سیستمی» تبدیل می‌شد — یعنی FOR UPDATE
                    // هم هرگز قفل واقعی نمی‌گرفت (چون بدون تراکنش فعال بی‌اثر است) و هم
                    // کل مسیر تأیید پرداخت عملاً همیشه fail می‌کرد. اکنون کل این بلوک در
                    // یک Transaction Root واقعی اجرا می‌شود.
                    return $this->db->transactional(function () use ($gatewayName, $callbackData, $authority, $pay, $status, $verify) {
                        $lockedPay = $this->lockPaymentRecord($pay, $gatewayName, $authority);
                        if (!$lockedPay) return ['success' => false, 'message' => 'خطا در قفل کردن رکورد پرداخت'];

                        $statusError = $this->verifyLockedPaymentStatus($lockedPay, $gatewayName, $authority, $pay);
                        if ($statusError) return $statusError;

                        if ($verify === null || in_array($status, ['nok', 'cancel', '0', 'failed'], true)) {
                            return $this->handleCancelledPayment($pay, $gatewayName, $authority, $callbackData);
                        }

                        $verifyResult = $this->updatePaymentVerificationStatus($pay, $verify, $gatewayName, $authority);
                        if (!$verifyResult['success']) {
                            return $verifyResult['error_response'];
                        }

                        $sagaResult = $this->executePaymentSaga($pay, $gatewayName, $authority, $verify);
                        if (!$sagaResult['success']) {
                            return ['success' => false, 'message' => $sagaResult['message']];
                        }

                        $this->dispatchPostPaymentEvents($pay, $gatewayName, $authority, $verify);

                        return ['success' => true, 'message' => 'پرداخت با موفقیت تکمیل شد', 'ref_id' => $verify['ref_id'] ?? null];
                    });
                } catch (\Throwable $e) {
                    $this->logger->critical('payment.callback.exception', [
                        'gateway'   => $gatewayName, 'authority' => $authority,
                        'user_id'   => $pay->user_id, 'amount'    => $pay->amount,
                        'exception' => get_class($e),  'message'   => $e->getMessage(),
                    ]);
                    \App\Services\Sentry\SentryExceptionHandler::captureException($e, (int)($pay->user_id ?? 0), [
                        'operation' => 'payment.callback',
                        'gateway'   => $gatewayName,
                        'authority' => $authority,
                        'amount'    => $pay->amount ?? null,
                    ]);
                    if (env('APP_ENV') === 'testing') throw $e;
                    return ['success' => false, 'message' => 'خطای سیستمی در پردازش پرداخت'];
                }
            },
            $idemKey
        );
        return is_array($result) ? $result : ['success' => false, 'message' => 'پاسخ idempotency پرداخت نامعتبر است'];
    }

    // ─── Private helpers ──────────────────────────────────────────────────────

    private function gateway(string $name): ?\App\Contracts\PaymentGatewayInterface
    {
        // ── Circuit Breaker pre-check ────────────────────────────────────────
        // قبل از ساخت instance و هر HTTP call، وضعیت مدار بررسی می‌شود.
        // کلید CB باید با کلیدی که BasePaymentGateway.executeWithCircuitBreaker()
        // استفاده می‌کند یکسان باشد: 'payment_gateway:{gatewayName}'
        if ($this->circuitBreaker !== null) {
            $cbKey = "payment_gateway:{$name}";
            if ($this->circuitBreaker->isOpen($cbKey)) {
                $this->logger->warning('payment.gateway.circuit_open', [
                    'gateway' => $name,
                    'circuit' => $cbKey,
                ]);
                // null برمی‌گرداند تا caller پیام مناسب به user نشان دهد
                return null;
            }
        }

        try {
            return $this->gatewayFactory->create($name);
        } catch (\Core\Exceptions\CircuitBreakerOpenException $e) {
            // CB از داخل gateway پرتاب شده (race condition بین check و call)
            $this->logger->warning('payment.gateway.circuit_open_race', [
                'gateway' => $name,
                'error'   => $e->getMessage(),
            ]);
            return null;
        } catch (\Exception $e) {
            $this->logger->error('payment.gateway_creation_failed', [
                'gateway' => $name,
                'error'   => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation' => 'payment.gateway_creation',
                'gateway'   => $name,
            ]);
            return null;
        }
    }

    /**
     * پیام خطای مناسب هنگامی که circuit باز است.
     * در create() و callback() استفاده می‌شود.
     */
    /** @return PaymentResult */
    private function gatewayUnavailableResponse(string $name): array
    {
        return [
            'success' => false,
            'message' => "درگاه پرداخت {$name} موقتاً در دسترس نیست. لطفاً چند دقیقه دیگر تلاش کنید.",
            'error_code' => 'GATEWAY_CIRCUIT_OPEN',
        ];
    }

    /** @return array{valid: bool, errors: array<string, string>} */
    /** @return AmountValidation */
    protected function validateAmount(string $amount): array
    {
        // FIX-S33-R05: هم‌قراردادی سه لایهٔ واحد پول — PaymentGatewayInterface اعشار
        // را ممنوع می‌کند و آداپتورها (normalizePositiveTomanAmount) مبلغ اعشاری را
        // fail-fast رد می‌کنند؛ الگوی سرویس قبلاً دو رقم اعشار می‌پذیرفت و مبلغ
        // «از validate رد می‌شد ولی دیرهنگام در آداپتور با پیام عمومی» می‌مرد.
        // اکنون هر سه لایه فقط تومانِ صحیح می‌پذیرند.
        if (!preg_match('/^(?:0|[1-9]\d*)$/', $amount) || bccomp($amount, '0', 2) <= 0) {
            return ['valid' => false, 'errors' => ['amount' => 'مبلغ باید عدد صحیح تومان و بدون اعشار باشد']];
        }

        // FIX-R36-W3 (F-A1-05): سقف حداکثر مبلغ هر شارژ آنلاین — تا پیش از این تنها
        // «مثبت + حداکثر ۲ رقم اعشار» بررسی می‌شد و سقف پلتفرمی نداشت (مثلاً
        // 9999999999999.99 پاس می‌شد و فقط لیمیتِ سمت درگاه بازدارنده بود). سقفِ
        // per-transaction انفجارِ خطای پیکربندی/اکانت درگاهِ نفوذشده را محدود می‌کند
        // (هم‌خانوادهٔ سقف‌های موجود مثل payment.max_withdrawal_daily در SettingsCatalog).
        // از config خوانده می‌شود (قابل‌تنظیم با PAYMENT_MAX_DEPOSIT_AMOUNT)؛ مقدار
        // خالی/غیرعددی = غیرفعال (فرارِ عملیاتی، پیش‌فرض ۱۰۰٬۰۰۰٬۰۰۰ تومان).
        $maxAmount = trim(str_value(config('payment.max_deposit_amount', '100000000')));
        if (is_numeric($maxAmount) && bccomp($amount, $maxAmount, 2) > 0) {
            return ['valid' => false, 'errors' => ['amount' => 'مبلغ شارژ بیش از سقف مجاز هر تراکنش است']];
        }

        return ['valid' => true, 'errors' => []];
    }

    private function normalizeCallbackStatus(mixed $status): string
    {
        return is_scalar($status) ? strtolower(trim((string)$status)) : '';
    }

    /**
     * @param array<string, mixed> $payload
     * @return CallbackData
     */
    private function sanitizeCallbackPayload(array $payload): array
    {
        $allowedScalar = [];
        foreach ((array)$payload as $key => $value) {
            $key = preg_replace('/[^A-Za-z0-9_:-]/', '', (string)$key);
            if ($key === '') continue;
            if (is_scalar($value) || $value === null) {
                $allowedScalar[$key] = is_string($value) ? mb_substr(trim((string)$value), 0, 500) : $value;
            }
        }
        return $allowedScalar;
    }

    /** @return ?PaymentResult */
    private function checkRateLimit(string $gatewayName, string $clientIp): ?array
    {
        if (!$this->rateLimiter) return null;
        $ip    = $clientIp ?: 'unknown';
        $configured = config('rate_limits.payment.callback', ['max_attempts' => 20, 'decay_minutes' => 1, 'fail_closed' => true]);
        $cbCfg = is_array($configured) ? $configured : [];
        $maxAttempts = is_numeric($cbCfg['max_attempts'] ?? null) ? (int)$cbCfg['max_attempts'] : 20;
        $decayMinutes = is_numeric($cbCfg['decay_minutes'] ?? null) ? (int)$cbCfg['decay_minutes'] : 1;
        if (!$this->rateLimiter->attempt(
            'payment_callback:' . $gatewayName . ':' . $ip,
            $maxAttempts,
            $decayMinutes,
            (bool)($cbCfg['fail_closed'] ?? true)
        )) {
            return ['success' => false, 'message' => 'تعداد درخواست‌های بازگشت پرداخت بیش از حد مجاز است'];
        }
        return null;
    }

    /** @return ?PaymentResult */
    private function verifyIpWhitelist(string $gatewayName, string $clientIp): ?array
    {
        $allowedIPs = [];
        try {
            $gatewayRow = $this->toObject($this->db->selectOne(
                "SELECT callback_ips FROM payment_gateways WHERE name = :name LIMIT 1",
                ['name' => $gatewayName]
            ));
            if ($gatewayRow !== null && !empty($gatewayRow->callback_ips)) {
                $decoded = (array)(json_decode($gatewayRow->callback_ips, true) ?? []);
                if (is_array($decoded)) $allowedIPs = $decoded;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('paymentcommand.operation_failed', ['error' => $e->getMessage()]);
        }

        if ($allowedIPs === []) {
            $configuredAllowedIps = config('payment.' . $gatewayName . '.callback_ips', []);
            $allowedIPs = is_array($configuredAllowedIps)
                ? array_values(array_filter($configuredAllowedIps, static fn(mixed $ip): bool => is_string($ip) && $ip !== ''))
                : [];
        }

        $isTesting = (defined('PHPUNIT_COMPOSER_INSTALL') || defined('__PHPUNIT_PHAR__') || env('APP_ENV') === 'testing')
                     && empty($_SERVER['FORCE_IP_WHITELIST']);

        if (env('APP_ENV') === 'production' && empty($allowedIPs)) {
            throw new \RuntimeException('IP whitelist must be configured in production');
        }

        if (!$isTesting && !empty($allowedIPs)) {
            $isMatch = false;
            foreach ($allowedIPs as $allowedIP) {
                if (str_contains($allowedIP, '*')) {
                    // FIX-R19-A3-8: هر قطعهٔ wildcard به اکتت عددی دقیق (\d{1,3}) تبدیل می‌شود؛
                    // '.*' قبلاً نقطه/کاراکتر اضافه را هم می‌پذیرفت (over-match ردیف‌های بدشکل).
                    // قطعهٔ نامعتبر ⇒ کل ردیف fail-closed نادیده گرفته می‌شود.
                    $regexParts = [];
                    $isValidEntry = true;
                    foreach (explode('.', $allowedIP) as $ipSegment) {
                        if ($ipSegment === '*') {
                            $regexParts[] = '(\d{1,3})';
                        } elseif ($ipSegment !== '' && ctype_digit($ipSegment)) {
                            $regexParts[] = $ipSegment;
                        } else {
                            $isValidEntry = false;
                            break;
                        }
                    }
                    if ($isValidEntry && preg_match('/^' . implode('\\.', $regexParts) . '$/', $clientIp)) {
                        $isMatch = true;
                        break;
                    }
                } elseif ($clientIp === $allowedIP) {
                    $isMatch = true;
                    break;
                }
            }
            if (!$isMatch) return ['success' => false, 'message' => 'دسترسی غیرمجاز است'];
        }
        return null;
    }

    /** @return ?PaymentResult */
    private function validateAuthorityFormat(string $gatewayName, string $authority): ?array
    {
        $isTesting = (defined('PHPUNIT_COMPOSER_INSTALL') || defined('__PHPUNIT_PHAR__') || env('APP_ENV') === 'testing')
                     && empty($_SERVER['FORCE_IP_WHITELIST']);
        $pattern = '/^[A-Za-z0-9\-_]{10,100}$/';
        if (!$isTesting) {
            $patterns = [
                'zarinpal' => '/^[A-Z0-9]{36}$/',
                'idpay'    => '/^[a-f0-9]{32}$/',
                'nextpay'  => '/^[0-9a-f\-]{20,50}$/i',
                'dgpay'    => '/^[A-Za-z0-9]{20,40}$/',
            ];
            $pattern = $patterns[$gatewayName] ?? $pattern;
        }
        if ($authority === '' || !preg_match($pattern, $authority)) {
            return ['success' => false, 'message' => 'کد رهگیری نامعتبر است'];
        }
        return null;
    }

    /**
     * H-06/H-08: ساخت URL بازگشت (callback) با builder استاندارد و rawurlencode پارامترها.
     * nonce به‌صورت پارامتر کوئری حمل می‌شود تا از طریق ریدایرکت درگاه به callback بازگردد و
     * با nonceِ ذخیره‌شده در رکورد پرداخت تطبیق داده شود.
     */
    private function buildCallbackUrl(string $gatewayName, string $nonce): string
    {
        $base = url("/payment/callback/{$gatewayName}");
        $query = http_build_query(['nonce' => $nonce], '', '&', PHP_QUERY_RFC3986);
        $separator = (strpos($base, '?') === false) ? '?' : '&';
        return $base . $separator . $query;
    }

    /**
     * @param CallbackData $callbackData
     * @return ?PaymentResult
     */
    private function checkPaymentIntegrity(
        \stdClass $pay,
        string $gatewayName,
        string $authority,
        array $callbackData,
        ?int $sessionUserId
    ): ?array {
        if ((string)($pay->gateway ?? $gatewayName) !== $gatewayName) {
            return ['success' => false, 'message' => 'درگاه پرداخت نامعتبر است'];
        }

        $createdAt = strtotime($pay->created_at ?? '');
        if ($createdAt > 0 && (time() - $createdAt) > 7200) {
            // FIX-C2 (2026-09): بن‌بست ابدی pending_verification — وضعیت
            // «pending_verification» یعنی وریفای درگاه به‌دلیل خطای شبکه/timeout
            // ناموفق بوده و کرون (هر ۱۰ دقیقه تا ۲۴ ساعت) و ادمین به‌صورت مشروع
            // در حال retry تکمیل آن هستند. گات ۲ساعتهٔ callback فقط برای وضعیت‌های
            // عادی معنا دارد؛ در غیر این صورت همهٔ تلاش‌های تکمیل (کرون + مسیر ادمین)
            // با پیام «زمان به پایان رسیده» رد می‌شد و پول کاربر برای همیشه در
            // درگاه گیر می‌کرد. برای این وضعیت پنجرهٔ تکمیل ۲۵ ساعته بر اساس
            // آخرین تلاش (updated_at که در هر update رکورد refresh می‌شود) اعمال
            // می‌شود و پس از آن به‌صورت قطعی رد می‌گردد (هم‌راستا با بودجهٔ retry
            // ۲۴ ساعتهٔ کرون payment_pending_verification_retry + حاشیهٔ امن).
            if ((string)($pay->status ?? '') === 'pending_verification') {
                $lastAttemptAt = max(
                    $createdAt,
                    strtotime($pay->updated_at ?? '') ?: $createdAt
                );
                if ($lastAttemptAt > 0 && (time() - $lastAttemptAt) > 90000) {
                    $this->logger->warning('payment.callback.pending_verification_expired', ['gateway' => $gatewayName, 'authority' => $authority]);
                    return ['success' => false, 'message' => 'زمان مجاز برای بررسی و تکمیل این تراکنشِ معلق (۲۵ ساعت) به پایان رسیده است'];
                }
            } else {
                $this->logger->warning('payment.callback.expired', ['gateway' => $gatewayName, 'authority' => $authority]);
                return ['success' => false, 'message' => 'زمان مجاز برای تکمیل این تراکنش (۲ ساعت) به پایان رسیده است'];
            }
        }

        $storedRequestData = @(array)(json_decode($pay->request_data ?? '', true) ?? []) ?: [];
        $expectedNonceValue = $storedRequestData['callback_nonce'] ?? null;
        $callbackNonceValue = $callbackData['nonce'] ?? null;
        $expectedNonce     = is_scalar($expectedNonceValue) ? strval($expectedNonceValue) : '';
        $callbackNonce     = is_scalar($callbackNonceValue) ? strval($callbackNonceValue) : '';
        if ($expectedNonce !== '' && !hash_equals($expectedNonce, $callbackNonce)) {
            $this->logger->critical('payment.callback.invalid_nonce', ['gateway' => $gatewayName, 'authority' => $authority]);
            return ['success' => false, 'message' => 'نشانه بازگشت پرداخت نامعتبر است'];
        }

        if ($sessionUserId === null && $expectedNonce === '') {
            return ['success' => false, 'message' => 'callback نامعتبر است'];
        }

        $userId = (int)$pay->user_id;
        if ($sessionUserId !== null && $sessionUserId !== $userId) {
            $this->logger->critical('payment.callback.user_mismatch', [
                'gateway' => $gatewayName, 'authority' => $authority,
                'session_user_id' => $sessionUserId, 'payment_user_id' => $userId,
            ]);
            return ['success' => false, 'message' => 'کاربر جلسه فعلی با پرداخت تطابق ندارد'];
        }

        // W4-D (قانون کانونی تک‌ارز): رکورد داخلی همیشه «تومان» است، اما درگاه‌هایی
        // که مرز بانکی‌شان ریالی است (IDPay/DgPay — خروجی ×۱۰) ممکن است در POSTِ
        // کالبک، مبلغ را به «ریال» اکو کنند (مبلغ ×۱۰). این گیت فقط صافیِ پیش‌دستی
        // است؛ مقایسهٔ نهایی و معتبرِ واحد، سمت‌سرور در verifyPayment انجام می‌شود
        // (performPreVerification — bccomp scale 4 در تومان). پس این‌جا هر دو مقیاس
        // پذیرفته می‌شود (تومانِ رکورد یا ریال = تومان×۱۰) و هر چیزِ دیگری رد.
        $callbackAmount = isset($callbackData['amount'])
            ? strval($callbackData['amount'])
            : (isset($callbackData['Amount']) ? strval($callbackData['Amount']) : null);

        $expectedAmount = (string)$pay->amount;
        $expectedInRial = bcmul($expectedAmount, '10', 2);
        $isKnownScale   = is_numeric($callbackAmount)
            && (bccomp($callbackAmount, $expectedAmount, 2) === 0
                || bccomp($callbackAmount, $expectedInRial, 2) === 0);
        if ($callbackAmount !== null && !$isKnownScale) {
            $this->logger->critical('payment.callback.amount_mismatch', [
                'gateway' => $gatewayName, 'authority' => $authority,
                'expected' => $pay->amount ?? null, 'received' => $callbackAmount,
            ]);
            return ['success' => false, 'message' => 'مبلغ پرداخت شده با مبلغ تراکنش مطابقت ندارد'];
        }

        if ($pay->status === 'completed') {
            return ['success' => false, 'message' => 'این پرداخت قبلاً تکمیل شده است', 'ref_id' => $pay->ref_id ?? null];
        }

        if (!in_array($pay->status, ['pending', 'failed', 'pending_verification'], true)) {
            return ['success' => false, 'message' => 'وضعیت پرداخت نامعتبر است'];
        }

        return null;
    }

    /**
     * FIX-R18-M3: اعتبارسنجیِ نتیجهٔ verify قبلاً-گرفته‌شده بدون فراخوانی مجدد درگاه.
     * دقیقاً همان دروازه‌های performPreVerification برای مبلغ اعمال می‌شود
     * (اسکالر بودن amount + تطبیق bccomp با مبلغ ثبت‌شده) تا تردکردن نتیجه از
     * مسیر ادمین هیچ گارد پولی را دور نزند.
     *
     * @param array<string, mixed> $verify
     * @return array<string, mixed>
     */
    private function validatePreVerifiedResult(\stdClass $pay, array $verify): array
    {
        if ($verify !== [] && isset($verify['amount'])) {
            if (!is_scalar($verify['amount'])) {
                return [
                    'success' => false,
                    'message' => 'مبلغ بازگشتی درگاه نامعتبر است',
                ];
            }
            if (bccomp((string)$verify['amount'], (string)$pay->amount, 4) !== 0) {
                return [
                    'success'        => false,
                    'message'        => 'مبلغ پرداخت شده با مبلغ درگاه مطابقت ندارد',
                    'gateway_amount' => $verify['amount'],
                ];
            }
        }
        return $verify;
    }

    /** @return ?GatewayVerification */
    private function performPreVerification(
        \App\Contracts\PaymentGatewayInterface $gw,
        \stdClass $pay,
        string $gatewayName,
        string $authority,
        string $status
    /** @return ?GatewayVerification */
    ): ?array {
        if (in_array($status, ['nok', 'cancel', '0', 'failed'], true)) return null;
        try {
            $verify = $gw->verifyPayment($authority, (string)$pay->amount);
            if ($verify !== null && isset($verify['amount'])) {
                if (!is_scalar($verify['amount'])) {
                    return [
                        'success' => false,
                        'message' => 'مبلغ بازگشتی درگاه نامعتبر است',
                    ];
                }
                if (bccomp((string)$verify['amount'], (string)$pay->amount, 4) !== 0) {
                    return [
                        'success'        => false,
                        'message'        => 'مبلغ پرداخت شده با مبلغ درگاه مطابقت ندارد',
                        'gateway_amount' => $verify['amount'],
                    ];
                }
            }
            return $verify;
        } catch (\Throwable $e) {
            // FIX-S33-H1 (گزارش بخش ۱۳ — توسعهٔ H1): نوشتنِ وضعیتِ دیررس «بدون گاردِ
            // وضعیت» می‌توانست ردیفِ completed (تکمیل‌شده توسط فرایند هم‌زمانِ سریع‌تر)
            // را به pending_verification تنزل دهد. اکنون با CAS شرطی: فقط از
            // pending/failed/pending_verification به pending_verification؛ در غیر این
            // صورت وضعیت دست‌نخورده می‌ماند و پاسخ بر اساس وضعیت واقعی تولید می‌شود.
            $casRows = $this->db->execute(
                "UPDATE payment_logs SET status = 'pending_verification' WHERE id = ? AND status IN ('pending', 'failed', 'pending_verification')",
                [(int)$pay->id]
            );
            if ((int)$casRows === 0) {
                $fresh = $this->toObject($this->log->where('id', '=', $pay->id)->first());
                $freshStatus = is_object($fresh) ? (string)($fresh->status ?? '') : '';
                if ($freshStatus === 'completed') {
                    return ['success' => false, 'message' => 'این پرداخت قبلاً تکمیل شده است', 'ref_id' => $fresh->ref_id ?? null];
                }
                return ['success' => false, 'message' => 'این پرداخت قبلاً پردازش شده است'];
            }
            return ['is_pending_review' => true];
        }
    }

    private function lockPaymentRecord(\stdClass $pay, string $gatewayName, string $authority): ?\stdClass
    {
        $locked = $this->toObject($this->toObject($this->log->where('id', '=', $pay->id)->lockForUpdate()->first()));
        return $locked;
    }

    /** @return ?PaymentResult */
    private function verifyLockedPaymentStatus(\stdClass $lockedPay, string $gatewayName, string $authority, \stdClass $pay): ?array
    {
        if (!in_array($lockedPay->status, ['pending', 'failed', 'pending_verification'], true)) {
            // BUGFIX-PAYMENT-CALLBACK-TX-ROOT: commit() زودهنگام حذف شد؛ کل عملیات
            // اکنون توسط db->transactional() در callback() مدیریت می‌شود.
            if ($lockedPay->status === 'completed') {
                return ['success' => false, 'message' => 'این پرداخت قبلاً تکمیل شده است', 'ref_id' => $lockedPay->ref_id];
            }
            return ['success' => false, 'message' => 'این پرداخت قبلاً پردازش شده یا لغو شده است'];
        }
        return null;
    }

    /**
     * @param CallbackData $callbackData
     * @return PaymentResult
     */
    private function handleCancelledPayment(\stdClass $pay, string $gatewayName, string $authority, array $callbackData): array
    {
        $this->log->update((int)$pay->id, [
            'status'        => 'cancelled',
            'response_data' => \json_encode($callbackData, JSON_UNESCAPED_UNICODE),
        ]);
        return ['success' => false, 'message' => 'پرداخت لغو شد یا در انتظار تایید باقی ماند'];
    }

    /**
     * @param GatewayVerification $verify
     * @return PaymentResult
     */
    private function updatePaymentVerificationStatus(\stdClass $pay, array $verify, string $gatewayName, string $authority): array
    {
        $paymentStatus      = ($verify['success'] ?? false) === true ? 'verified' : 'failed';
        $pendingVerification = false;
        $verificationSucceeded = ($verify['success'] ?? false) === true;
        $verificationMessage = is_string($verify['message'] ?? null) ? $verify['message'] : '';
        // FIX-R36-W2 (F-A1-02): منبع حقیقتِ طبقه‌بندی گذرا/قطعی پرچم ماشین‌خوانِ
        // transient=true است — همان پرچمی که R34 در هر ۴ درگاه (IDPay/ZarinPal/
        // NextPay/DgPay) روی خطای ترنسپورت (PaymentGatewayConnectionException |
        // CircuitBreakerOpenException) تولید می‌کند و PaymentAdminService::
        // manuallyVerifyPayment از قبل مصرف می‌کند. regexِ پیام فقط به‌عنوان
        // fallback برای آداپترهای قدیمیِ بدون پرچم باقی می‌ماند تا تغییر wordingِ
        // آینده، ردِ گذرا را به failed قطعیِ مسیر callback تبدیل نکند
        // (خروجی‌های استثنایی خام از قبل در performPreVerification مسیر
        // pending_verification را می‌گیرند — فقط نتایجِ success=false برگشتی
        // به این طبقه‌بندی وابسته‌اند).
        if (!$verificationSucceeded
            && (!empty($verify['transient'])
                || preg_match('/(timeout|network|connection|اتصال|شبکه)/iu', $verificationMessage))) {
            $paymentStatus       = 'pending_verification';
            $pendingVerification = true;
        }

        $this->log->update((int)$pay->id, [
            'status'        => $paymentStatus,
            'ref_id'        => $verify['ref_id'] ?? null,
            'paid_at'       => ($verify['success'] ?? false) === true ? date('Y-m-d H:i:s') : null,
            'response_data' => \json_encode($verify, JSON_UNESCAPED_UNICODE),
        ]);

        if (($verify['success'] ?? false) !== true) {
            // BUGFIX-PAYMENT-CALLBACK-TX-ROOT: commit()های زودهنگام حذف شدند؛ کل
            // عملیات اکنون توسط db->transactional() در callback() مدیریت می‌شود.
            if ($pendingVerification) {
                $this->createPendingVerificationReview($pay, $verify);
                return ['success' => false, 'error_response' => ['success' => false, 'message' => 'پرداخت در انتظار بررسی دستی است. نتیجه ظرف 24 ساعت اعلام می‌شود.']];
            }
            return ['success' => false, 'error_response' => ['success' => false, 'message' => $verificationMessage !== '' ? $verificationMessage : 'تأیید پرداخت ناموفق']];
        }

        return ['success' => true];
    }

    /**
     * @param GatewayVerification $verify
     * @return PaymentResult
     */
    private function executePaymentSaga(\stdClass $pay, string $gatewayName, string $authority, array $verify): array
    {
        $saga = $this->sagaOrchestrator;
        $result = $saga
            ->setSaga('online_payment_fulfillment', ['payment_id' => $pay->id, 'user_id' => $pay->user_id])
            ->addStep('credit_wallet', function ($ctx) use ($pay, $gatewayName, $authority, $verify) {
                $res = $this->walletService->deposit((int)$pay->user_id, (string)$pay->amount, 'irt', [
                    'type'                   => 'gateway_deposit',
                    'gateway'                => $gatewayName,
                    'gateway_transaction_id' => $authority,
                    'ref_id'                 => $verify['ref_id'] ?? null,
                ]);
                if (empty($res['success'])) throw new \Core\Exceptions\ApplicationException(is_string($res['message'] ?? null) ? $res['message'] : 'خطا در واریز به کیف پول');
                return ['tx_id' => $res['transaction_id']];
            }, function ($err, $res) {
                if (isset($res['tx_id'])) {
                    $this->walletService->reverseTransaction($res['tx_id'], null, 'سیستمی: لغو واریز درگاه');
                }
            })
            ->addStep('update_log', function ($ctx) use ($pay) {
                $this->log->update((int)$pay->id, ['status' => 'completed']);
                return $ctx;
            })
            ->execute();

        return ['success' => true, 'context' => $result];
    }

    /** @param GatewayVerification $verify */
    private function dispatchPostPaymentEvents(\stdClass $pay, string $gatewayName, string $authority, array $verify): void
    {
        if ($this->outbox) {
            // FIX-OBS-001: نتیجهٔ record() قبلاً بررسی نمی‌شد؛ false یعنی payment
            // تکمیل‌شده بدون رویداد outbox (HandlePaymentCompleted: اعلان + XP +
            // کمیسیون رفرال هرگز اجرا نمی‌شد). اکنون شکست = استثنا؛ callback retry
            // پس از رفع خطای DB مسیر را دوباره می‌رود و sagaِ idempotent است.
            $recorded = $this->outbox->record('payment', (string)$pay->id, 'payment.completed', [
                'user_id'   => (int)$pay->user_id,
                'ref_id'    => is_scalar($verify['ref_id'] ?? null) ? (string)$verify['ref_id'] : $authority,
                'amount'    => (string)$pay->amount,
                'currency'  => 'IRT',
                'gateway'   => $gatewayName,
                'authority' => $authority,
            ]);
            if (!$recorded) {
                $this->logger->critical('payment.outbox_record_failed', [
                    'payment_id' => (int)$pay->id,
                    'user_id'    => (int)$pay->user_id,
                    'gateway'    => $gatewayName,
                ]);
                throw new \RuntimeException('ثبت رویداد outbox برای تکمیل پرداخت ناموفق بود؛ callback باید دوباره تلاش شود.');
            }
            // FIX-DUPLICATE-NOTIFY: پاکت notification.deposit_success حذف شد —
            // HandlePaymentCompleted خودش اعلان deposit_success ارسال می‌کند
            // (+XP + کمیسیون رفرال)؛ پاکتِ جدا اعلان تکراری تولید می‌کرد.
        }
    }

    /** @param GatewayVerification $verify */
    private function createPendingVerificationReview(\stdClass $pay, array $verify): void
    {
        $existingResponse = @(array)(json_decode($pay->response_data ?? '', true) ?? []);
        if (!is_array($existingResponse)) $existingResponse = [];

        $existingResponse['pending_verification']   = true;
        $existingResponse['verification_error']     = $verify['message'] ?? 'Unknown verification failure';
        $existingResponse['verification_timestamp'] = date('Y-m-d H:i:s');
        $existingResponse['verification_attempts']  = ($existingResponse['verification_attempts'] ?? 0) + 1;

        $this->log->update((int)$pay->id, [
            'response_data' => \json_encode($existingResponse, JSON_UNESCAPED_UNICODE),
        ]);

        $this->logger->warning('payment.callback.pending_verification', [
            'gateway'        => $pay->gateway,
            'authority'      => $pay->authority,
            'user_id'        => $pay->user_id,
            'amount'         => $pay->amount,
            'verify_message' => $verify['message'] ?? 'unknown',
        ]);
    }

    /** @param array<string, mixed> $ctx */
    private function logStart(string $op, array $ctx): void  { $this->logger->info("payment.{$op}.started", $ctx); }
    /** @param array<string, mixed> $ctx */
    private function logError(string $op, string $err, array $ctx = []): void
    {
        $this->logger->error("payment.{$op}.failed", array_merge($ctx, ['error' => $err]));
    }
}
