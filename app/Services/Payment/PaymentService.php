<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\OutboxServiceInterface;

/**
 * PaymentService — Facade
 *
 * این کلاس فقط یک نقطه ورود واحد برای backward-compatibility است.
 * منطق واقعی به سه سرویس جداگانه منتقل شده:
 *
 *   PaymentCommandService  → create(), callback()
 *   PaymentAdminService    → getPendingVerificationPayments(), manuallyVerifyPayment()
 *   PaymentDepositService  → approveManualDeposit()
 *
 * 🛡️ FIX-R16B: fulfillCryptoDeposit() از فاساد هم حذف شد (قرارداد «تنها مسیر
 *   اعتباردهی واریز کریپتو: CryptoDepositService::approve()» — پینِ S25).
 * کد جدید باید مستقیماً یکی از سرویس‌های بالا را inject کند.
 */
/** @phpstan-type PaymentResult array<string, mixed> */
class PaymentService
{
    private PaymentCommandService $commandService;
    private PaymentAdminService $adminService;
    private PaymentDepositService $depositService;
    private ?\App\Contracts\LoggerInterface $logger = null;

    public function __construct(
        PaymentCommandService $commandService,
        PaymentAdminService $adminService,
        PaymentDepositService $depositService,
        ?OutboxServiceInterface $outbox = null,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        unset($outbox);
        $this->commandService = $commandService;
        $this->adminService   = $adminService;
        $this->depositService = $depositService;
        $this->logger         = $logger;
    }

    // ─── PaymentCommandService ────────────────────────────────────────────────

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
        try {
            return $this->commandService->create($userId, $gatewayName, $amount, $bankCardId, $idempotencyKey, $clientIp, $userAgent);
        } catch (\Core\Exceptions\BusinessException $e) {
            // FIX-R18-M5: پیام‌های بیزینسی عمداً کاربر-محب‌اند (قرارداد FIX-X163) — عبور.
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            // FIX-R18-M5: متن استثنای داخلی هرگز به کاربر نمی‌رسد؛ جزئیات فقط سمت سرور لاگ می‌شود
            // (Logger از قبل redaction دارد).
            $this->logUnexpected('payment.create.facade', $e);
            return ['success' => false, 'message' => 'خطا در ایجاد پرداخت. لطفاً بعداً دوباره تلاش کنید.'];
        }
    }

    /**
     * @param array<string, mixed> $callbackData
     * @return PaymentResult
     */
    public function callback(
        string $gatewayName,
        array $callbackData,
        ?int $sessionUserId = null,
        string $clientIp = '',
        string $userAgent = ''
    ): array {
        try {
            return $this->commandService->callback($gatewayName, $callbackData, $sessionUserId, $clientIp, $userAgent);
        } catch (\Core\Exceptions\BusinessException $e) {
            // FIX-R18-M5: پیام‌های بیزینسی کاربر-محب — عبور.
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            // FIX-R18-M5: متن استثنای داخلی هرگز به کاربر نمی‌رسد؛ جزئیات فقط سمت سرور لاگ می‌شود.
            $this->logUnexpected('payment.callback.facade', $e);
            return ['success' => false, 'message' => 'خطا در پردازش پرداخت. لطفاً بعداً دوباره تلاش کنید.'];
        }
    }

    /** FIX-R18-M5: ثبت جزئیات استثنای غیرمنتظره فقط در لاگ سمت سرور. */
    private function logUnexpected(string $operation, \Throwable $e): void
    {
        try {
            ($this->logger ?? logger())->error('payment.facade.unexpected_exception', [
                'operation' => $operation,
                'exception' => get_class($e),
                'error'     => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
        } catch (\Throwable $ignored) {
            // لاگ‌گیر هرگز جریان پاسخ را نمی‌شکند.
        }
    }

    // ─── PaymentAdminService ──────────────────────────────────────────────────

    /** @return list<\stdClass> */
    public function getPendingVerificationPayments(): array
    {
        return $this->adminService->getPendingVerificationPayments();
    }

    /** @return PaymentResult */
    public function manuallyVerifyPayment(int $paymentId, int $adminId): array
    {
        return $this->adminService->manuallyVerifyPayment($paymentId, $adminId);
    }

    // P3 DEAD-CODE FIX (S33 audit): reconcilePendingPayments() با زنجیرهٔ مرده‌اش حذف شد.

    // ─── PaymentDepositService ────────────────────────────────────────────────

    /** @return PaymentResult */
    public function approveManualDeposit(int $depositId, int $adminId, ?string $note = null): array
    {
        // C03-باگ۳: یادداشت ادمین تا PaymentDepositService می‌رسد (admin_note).
        $result = $this->depositService->approveManualDeposit($depositId, $adminId, $note);

        // 🔒 AUDIT-FIX (financial review R5-P2 — transactional outbox): ثبتِ رویداد
        // payment.completed به داخل تراکنش ریشه منتقل شد (PaymentDepositService::
        // record_outbox_events) تا اتمیک با خود واریز باشد. ثبتِ پس از commit حذف
        // شد — اگر insert بعد از commit شکست می‌خورد، واریز انجام‌شده بدون event
        // می‌ماند و retry ای هم وجود نداشت.

        return $result;
    }

    // 🛡️ FIX-R16B: fulfillCryptoDeposit() روی فاساد حذف شد؛ تکمیلِ واریز کریپتو
    // فقط داخل CryptoDepositService::approve() است (بدون مسیر اعتباردهی دوم).
}
