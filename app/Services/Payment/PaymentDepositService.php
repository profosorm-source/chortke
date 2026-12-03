<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\LoggerInterface;
use App\Contracts\WalletServiceInterface;
use App\Services\SagaOrchestrator;
use Core\Database;

/**
 * PaymentDepositService — واریزهای خارجی (دستی و کریپتو)
 *
 * مسئولیت‌ها:
 *   - approveManualDeposit()  : تأیید ادمین روی واریز دستی + saga
 *
 * 🛡️ FIX-R16B (re-applied — P0 «مسیر اعتباردهی دوم»):
 *   fulfillCryptoDeposit() حذف شد و نباید بازگردد. قرارداد نهایی واریز کریپتو:
 *   تنها نقطهٔ اعتباردهی، CryptoDepositService::approve() است (کرون auto-verify
 *   و ادمین هر دو به آن می‌رسند) که با کلید idempotency ثابت
 *   IdempotencyKeys::cryptoDepositApprove() و گیت verification_status داخل یک
 *   تراکنش، کیف پول را شارژ و ستون legacy «status» را همان‌جا 'completed'
 *   می‌کند (S4-H2 — لحظهٔ واحد وضعیت). متد قبلیِ «تکمیلِ جدا» یک مسیر دوم
 *   بالقوهٔ دابل‌کردیت بود و pin تست S25MoneyFixesTest حذفِ آن را قفل کرده است.
 */
class PaymentDepositService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }


    private LoggerInterface $logger;
    private Database $db;
    private WalletServiceInterface $walletService;
    private SagaOrchestrator $sagaOrchestrator;
    /** 🔒 AUDIT-FIX (R5-P2): outbox برای ثبت رویداد داخل تراکنش ریشه (nullable برای سازگاری) */
    private ?\App\Contracts\OutboxServiceInterface $outbox = null;

    public function __construct(
        LoggerInterface $logger,
        Database $db,
        WalletServiceInterface $walletService,
        SagaOrchestrator $sagaOrchestrator,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        $this->logger           = $logger;
        $this->db               = $db;
        $this->walletService    = $walletService;
        $this->sagaOrchestrator = $sagaOrchestrator;
        $this->outbox           = $outbox;
    }

    /** @return array<string, mixed> */
    public function approveManualDeposit(int $depositId, int $adminId, ?string $note = null): array
    {
        $existing = $this->toObject($this->db->selectOne(
            "SELECT status, transaction_id, user_id FROM manual_deposits WHERE id = ?",
            [$depositId]
        ));
        if (!$existing) {
            return ['success' => false, 'message' => 'واریزی یافت نشد', 'deposit_id' => $depositId];
        }
        // C03-باگ۷: تأیید واریز حسابِ خودِ ادمین ممنوع (fail-closed — الگوی ویترین).
        if ((int)($existing->user_id ?? 0) === $adminId) {
            $this->logger->warning('manual_deposit.self_approval_blocked', ['deposit_id' => $depositId, 'admin_id' => $adminId]);
            return ['success' => false, 'message' => 'ادمین نمی‌تواند واریز حساب شخصی خودش را تأیید کند', 'deposit_id' => $depositId];
        }
        if (($existing->status ?? '') === 'approved') {
            $this->logger->info('manual_deposit.approve_idempotent_already_approved', ['deposit_id' => $depositId, 'admin_id' => $adminId]);
            return [
                'success' => true,
                'message' => 'این واریزی قبلاً تایید شده است',
                'deposit_id' => $depositId,
                'tx_id' => $existing->transaction_id ?? null,
            ];
        }

        $saga = $this->sagaOrchestrator;

        // BUGFIX-SAGA-TX-ROOT: مشابه FinancialEscrowService — بدون Transaction Root،
        // اگر مرحله credit_wallet بعد از موفقیت update_status خطا بدهد، جبران‌سازی
        // Closure-based توسط Worker بازیابی (SagaRecoveryWorker سابق — هرگز زمان‌بندی نشد و حذف شد) قابل بازیابی
        // نیست. کل Saga داخل یک تراکنش اتمیک اجرا می‌شود.
        $result = $this->db->transactional(function () use ($saga, $depositId, $adminId, $note) {
        return $saga
            ->setSaga('manual_deposit_approval', ['deposit_id' => $depositId, 'admin_id' => $adminId])
            ->addStep('update_status', function ($ctx) use ($note) {
                $deposit = $this->toObject($this->db->selectOne(
                    "SELECT status FROM manual_deposits WHERE id = ? FOR UPDATE",
                    [$ctx['deposit_id']]
                ));
                if (!$deposit) throw new \Core\Exceptions\NotFoundException('واریزی یافت نشد');
                if ($deposit->status === 'approved') throw new \Core\Exceptions\InvalidStateException('این واریزی قبلاً تایید شده است');
                if ($deposit->status === 'rejected') throw new \Core\Exceptions\InvalidStateException('این واریزی قبلاً رد شده است');

                // C03-باگ۳: یادداشت ادمین (admin_note) و ممیزی کامل (reviewed_by/reviewed_at).
                $sql = "UPDATE manual_deposits SET status = 'approved', approved_at = NOW(), admin_id = ?, reviewed_by = ?";
                $params = [$ctx['admin_id'], $ctx['admin_id']];
                if ($note !== null && $note !== '') {
                    $sql .= ", admin_note = ?";
                    $params[] = $note;
                }
                $sql .= " WHERE id = ?";
                $params[] = $ctx['deposit_id'];
                $this->db->prepare($sql)->execute($params);

                $deposit = $this->toObject($this->db->selectOne("SELECT * FROM manual_deposits WHERE id = ?", [$ctx['deposit_id']]));
                return array_merge($ctx, (array)$deposit);
            }, function ($err, $res) {
                // C03-باگ۸: جبران فقط وقتی تراکنش بیرونی نیست؛ داخل TX بیرونی
                // rollback همه‌چیز را برمی‌گرداند و جبرانِ جداگانه گمراه‌کننده است
                // (اگر خارج از TX اجرا شود، روی واریزِ نیمه‌کاره خطرناک می‌شود).
                if (!isset($res['deposit_id']) || $this->db->inTransaction()) {
                    return;
                }
                $this->db->prepare(
                    "UPDATE manual_deposits SET status = 'pending', approved_at = NULL WHERE id = ?"
                )->execute([$res['deposit_id']]);
            })
            ->addStep('credit_wallet', function ($ctx) {
                $res = $this->walletService->deposit(
                    intval($ctx['user_id']),
                    strval($ctx['amount']),
                    $ctx['currency'] ?? 'irt',
                    [
                        'type'            => 'manual_deposit',
                        'ref_id'          => $ctx['deposit_id'],
                        'idempotency_key' => 'manual_deposit_approve_' . strval($ctx['deposit_id']),
                    ]
                );
                if (empty($res['success'])) throw new \Core\Exceptions\ApplicationException((is_string($res['message'] ?? null) ? $res['message'] : 'خطا در واریز به کیف پول'));
                $this->db->prepare(
                    "UPDATE manual_deposits SET transaction_id = ? WHERE id = ?"
                )->execute([$res['transaction_id'], $ctx['deposit_id']]);
                return ['tx_id' => $res['transaction_id']];
            }, function ($err, $res) {
                // C03-باگ۸: همان گارد تراکنش بیرونی — داخل TX رول‌بک کافی است
                // و reverse ممکن است تراکنشِ رول‌بک‌شده را دوباره برگرداند.
                if (!isset($res['tx_id']) || $this->db->inTransaction()) {
                    return;
                }
                $this->walletService->reverseTransaction($res['tx_id'], null, 'سیستمی: لغو تایید دستی');
            })
            // 🔒 AUDIT-FIX (financial review R5-P2 — transactional outbox): رویداد
            // payment.completed باید «داخل همان تراکنش ریشه» ثبت شود. قبلاً پس از
            // commit در PaymentService ثبت می‌شد؛ اگر insert شکست می‌خورد، واریز
            // انجام‌شده بدون event می‌ماند (XP/کمیسیون/اعلان هرگز اجرا نمی‌شد) و
            // هیچ retry ای هم وجود نداشت. ثبت داخل TX = اتمیک با خود واریز؛
            // rollback هر مرحله، ردیف outbox را هم برمی‌گرداند.
            ->addStep('record_outbox_events', function ($ctx) {
                if ($this->outbox === null || !isset($ctx['user_id'])) {
                    return $ctx;
                }
                $amount = strval($ctx['amount'] ?? '0');
                $userId = intval($ctx['user_id']);
                if ($userId <= 0 || bccomp($amount, '0', 8) <= 0) {
                    return $ctx;
                }
                $recorded = $this->outbox->record('deposit', intval($ctx['deposit_id']), 'payment.completed', [
                    'user_id'        => $userId,
                    'amount'         => $amount,
                    'currency'       => strval($ctx['currency'] ?? 'irt'),
                    'transaction_id' => strval($ctx['tx_id'] ?? ''),
                    'gateway'        => 'manual',
                ]);
                if ($recorded !== true) {
                    throw new \Core\Exceptions\ApplicationException('ثبت رویداد outbox واریز دستی ناموفق بود — عملیات rollback می‌شود');
                }
                return $ctx;
            })
            ->execute();
        });

        if (!is_array($result)) throw new \UnexpectedValueException('Manual deposit saga must return an array.');
        return [
            'success'    => true,
            'message'    => 'واریز دستی تأیید شد',
            'deposit_id' => $depositId,
            'tx_id'      => $result['tx_id'] ?? null,
            // 🛡️ FIX-EVENT-PAYLOAD: فیلدهای زیر برای ثبت صحیح رویدادهای پس از
            // تأیید (payment.completed / notification.deposit_success) در
            // PaymentService لازم‌اند — قبلاً از context ساگا دور ریخته می‌شدند.
            'user_id'    => (int)($result['user_id'] ?? 0),
            'amount'     => (string)($result['amount'] ?? '0'),
            'currency'   => (string)($result['currency'] ?? 'irt'),
        ];
    }

    // 🛡️ FIX-R16B: fulfillCryptoDeposit() عمداً در این سرویس وجود ندارد.
    // «تکمیل» واریز کریپتوِ وریفای‌شده (status='completed' + confirmed_at)
    // فقط و فقط داخل CryptoDepositService::approve() و در همان تراکنشِ
    // اعتباردهی انجام می‌شود؛ هیچ متد جداگانه‌ای نباید آن را تکرار کند.
}
