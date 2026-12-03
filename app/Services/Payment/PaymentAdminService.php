<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\LoggerInterface;
use App\Models\PaymentLog;
use Core\Database;

/**
 * PaymentAdminService — عملیات ادمین روی پرداخت‌ها
 *
 * مسئولیت‌ها:
 *   - getPendingVerificationPayments() : لیست پرداخت‌های در انتظار تأیید دستی
 *   - manuallyVerifyPayment()          : تأیید دستی توسط ادمین
 */
class PaymentAdminService
{
    private LoggerInterface $logger;
    private PaymentLog $log;
    private Database $db;
    private PaymentCommandService $commandService;
    private PaymentGatewayFactory $gatewayFactory;

    private function toObject(mixed $data): ?\stdClass
    {
        if ($data instanceof \stdClass) return $data;
        if (is_array($data)) return (object)$data;
        return null;
    }

    public function __construct(
        LoggerInterface $logger,
        PaymentLog $log,
        Database $db,
        PaymentCommandService $commandService,
        PaymentGatewayFactory $gatewayFactory
    ) {
        $this->logger         = $logger;
        $this->log            = $log;
        $this->db             = $db;
        $this->commandService = $commandService;
        $this->gatewayFactory = $gatewayFactory;
    }

    /** @return list<\stdClass> */
    public function getPendingVerificationPayments(): array
    {
        return $this->db->fetchAll(
            "SELECT pl.*, u.email, u.mobile
             FROM payment_logs pl
             JOIN users u ON u.id = pl.user_id
             WHERE pl.status = 'pending_verification'
             ORDER BY pl.created_at ASC"
        );
    }

    /** @return array<string, mixed> */
    public function manuallyVerifyPayment(int $paymentId, int $adminId): array
    {
        $pay = $this->toObject($this->log->where('id', '=', $paymentId)->first());

        if (!$pay || !isset($pay->id) || $pay->status !== 'pending_verification') {
            return ['success' => false, 'message' => 'Invalid payment record'];
        }

        try {
            $gw = $this->makeGateway((string)$pay->gateway);
            if (!$gw) {
                return ['success' => false, 'message' => 'Invalid gateway'];
            }

            $verify = $gw->verifyPayment((string)$pay->authority, (string)$pay->amount);
        } catch (\Throwable $e) {
            $this->logger->error('payment.manual_verify.exception', [
                'payment_id' => $paymentId,
                'gateway'    => $pay->gateway,
                'authority'  => $pay->authority,
                'error'      => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'Error communicating with gateway: ' . $e->getMessage()];
        }

        if (!empty($verify['success'])) {
            $storedRequestData = @(array)(json_decode($pay->request_data ?? '', true) ?? []) ?: [];
            $callbackNonceValue = $storedRequestData['callback_nonce'] ?? null;
            $bypassNonce       = is_scalar($callbackNonceValue) ? strval($callbackNonceValue) : 'BYPASS_NONCE';

            // FIX-R18-M3: نتیجهٔ verify بالا به مسیر fulfillment ترد می‌شود تا
            // PaymentCommandService::callback برای بار دوم verifyPayment را صدا نزند
            // (دو verify متوالی می‌توانستند واگرا شوند و ردیف موفق را failed کنند).
            // گیت‌های verification_status/idempotency داخل callback دست‌نخورده‌اند؛
            // validatePreVerifiedResult همان بررسی مبلغ را دوباره اعمال می‌کند.
            //
            // FIX-R36-W1 (F-A1-01): isInternal=true — این مسیر fulfillment داخلیِ
            // سرور است (اکشن ادمینِ احراز-هویت‌شده + کرون payment_pending_verification_retry
            // در Kernel:103-139)، نه callback عمومی درگاه. مقدار قبلی (false) رِسکیوِ
            // R34 را پشت گیت fail-closed whitelist callback می‌خواند («دسترسی غیرمجاز»)
            // و pending_verification در پروداکشن هرگز تکمیل نمی‌شد. سایر گیت‌های
            // داخل callback (integrity/authority/idempotency/verification_status)
            // همچنان فعال‌اند — فقط rate-limit و whitelistِ endpoint عمومی دور
            // زده می‌شود (همان قرارداد FIX-R18-M2b برای مسیرهای فقط-داخلی).
            return $this->commandService->callback((string)$pay->gateway, [
                'authority' => (string)$pay->authority,
                'nonce'     => $bypassNonce,
                'status'    => 'OK',
            ], (int)$pay->user_id, '', '', true, $verify);
        }

        // FIX-R34-A (2026-09): تفکیک خطای گذرا از ردِ قطعیِ درگاه.
        // ConnectionException (timeout/DNS/5xx) و مدارِ بازِ Circuit Breaker از
        // درگاه‌ها با success=false + transient=true می‌آیند: ردیف باید در
        // pending_verification بماند تا کرون payment_pending_verification_retry
        // (بودجهٔ ۲۴ ساعته، app/Console/Kernel.php:103-139) و مسیر ادمین به retry
        // ادامه دهند. علامت‌گذاری failed در اولین outage شبکهٔ ≥۱۰ دقیقه‌ای پول
        // کاربر را برای همیشه گیر می‌انداخت (ناقض FIX-C2 و هم‌راستا با regexِ
        // خطای شبکهٔ callback در PaymentCommandService::updatePaymentVerificationStatus).
        // وضعیت هرگز عوض نمی‌شود و بدون تأیید واقعی درگاه هم verified/failed نمی‌شود.
        if (!empty($verify['transient'])) {
            $existingResponse = @(array)(json_decode($pay->response_data ?? '', true) ?? []) ?: [];
            $existingResponse['pending_verification']   = true;
            $existingResponse['verification_error']     = is_string($verify['message'] ?? null)
                ? $verify['message'] : 'خطای شبکه در تأیید پرداخت';
            $existingResponse['verification_timestamp'] = date('Y-m-d H:i:s');
            $existingResponse['verification_attempts']  = ($existingResponse['verification_attempts'] ?? 0) + 1;

            // فقط response_data (merge) — status دست‌نخورده؛ merge کلید order_idِ
            // IDPay در response_data را نیز حفظ می‌کند (IDPayGateway آن را می‌خواند).
            $this->log->update($paymentId, [
                'response_data' => json_encode($existingResponse, JSON_UNESCAPED_UNICODE),
            ]);

            $this->logger->warning('payment.manual_verify.transient_retry', [
                'payment_id' => $paymentId,
                'gateway'    => $pay->gateway,
                'authority'  => $pay->authority,
                'attempts'   => $existingResponse['verification_attempts'],
                'error'      => $existingResponse['verification_error'],
            ]);

            return ['success' => false, 'message' => 'خطای موقت درگاه؛ تراکنش در صف تأیید خودکار باقی ماند'];
        }

        // FIX-R36-W3 (F-A1-08): merge به‌جای بازنویسی wholesale — برچِ قطعی قبلاً کل
        // response_data را با خروجی verify جایگزین می‌کرد و تاریخچهٔ
        // verification_attempts/verification_error و order_idِ ذخیره‌شدهٔ IDPay را
        // نابود می‌کرد (شکستِ audit-trail «چرا پس از N تلاش failed شد»). اکنون خروجی
        // تازهٔ درگاه روی دادهٔ موجود merge می‌شود (کلیدهای تازه برنده‌اند؛ کلیدهای
        // تاریخی که در verify نیستند حفظ می‌شوند) — هم‌راستا با شاخهٔ گذرای merge-only.
        $existingResponse = @(array)(json_decode($pay->response_data ?? '', true) ?? []) ?: [];
        $mergedResponse = array_merge($existingResponse, (array)$verify);

        // FIX-S33-H1 (گزارش بخش ۱۳): نوشتنِ failed «بدون CAS» پس از فراخوانی HTTP
        // درگاه می‌توانست ردیفی که هم‌زمان (کرون/callback موفق) completed شده را
        // تنزل دهد. اکنون write فقط وقتی انجام می‌شود که وضعیت هنوز
        // pending_verification باشد؛ در غیر این صورت وضعیت واقعی گزارش می‌شود.
        $casRows = $this->db->execute(
            "UPDATE payment_logs SET status = 'failed', response_data = ? WHERE id = ? AND status = 'pending_verification'",
            [json_encode($mergedResponse, JSON_UNESCAPED_UNICODE), $paymentId]
        );
        if ((int)$casRows === 0) {
            $fresh = $this->toObject($this->log->where('id', '=', $paymentId)->first());
            $freshStatus = is_object($fresh) ? (string)($fresh->status ?? '') : '';
            if ($freshStatus === 'completed') {
                $this->logger->info('payment.manual_verify.concurrent_completion_detected', [
                    'payment_id' => $paymentId,
                ]);
                return ['success' => true, 'message' => 'این پرداخت هم‌زمان تکمیل شده است'];
            }
            return ['success' => false, 'message' => 'وضعیت پرداخت تغییر کرده و تغییر قطعی روی آن اعمال نشد'];
        }

        return ['success' => false, 'message' => $verify['message'] ?? 'Manual verification failed'];
    }

    // P3 DEAD-CODE FIX (S33 audit): reconcilePendingPayments() به‌همراه
    // ReconcilePaymentsJob حذف شد — زنجیرهٔ کامل بی‌فراخوان بود (هیچ route/
    // cron/controller آن را صدا نمی‌زند؛ کرون reconcile موجود مال تبلیغات است).

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function makeGateway(string $name): ?\App\Contracts\PaymentGatewayInterface
    {
        try {
            return $this->gatewayFactory->create($name);
        } catch (\Throwable) {
            return null;
        }
    }
}
