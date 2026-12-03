<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Models\Wallet;
use App\Models\Transaction;
use App\Domain\Financial\Services\LedgerService;
use Core\Database;
use App\Services\Settings\AppSettings;
use App\Exceptions\BusinessException;
use App\Contracts\LoggerInterface;
use Core\ValueObjects\Money;

class WalletMutationService
{
    /**
     * FIX-F-03: انواع خروجی دامنه که از مسیر reverse عمومی محافظت می‌شوند.
     * برگرداندن این تراکنش‌ها بدون تغییر وضعیت خودِ زیرسیستم (بازی/قرعه/escrow)
     * واگرایی کیف پول ↔ لجر ↔ دامنه می‌سازد؛ بازگشت فقط از جریان اختصاصی هر زیرسیستم.
     * @var list<string>
     */
    private const PROTECTED_DOMAIN_PAYOUT_TYPES = [
        'prediction_payout',
        'lottery_prize',
        'vitrine_sale',
        'custom_deal_payout',
    ];

    private Database $db;
    private Wallet $walletModel;
    private Transaction $transactionModel;
    private LedgerService $ledgerService;
    private AppSettings $appSettings;
    private LoggerInterface $logger;
    /** @var list<string> */
    private array $supportedCurrencies;

    public function __construct(
        Database $db,
        Wallet $walletModel,
        Transaction $transactionModel,
        LedgerService $ledgerService,
        AppSettings $appSettings,
        LoggerInterface $logger,
    ) {
        $this->db = $db;
        $this->walletModel = $walletModel;
        $this->transactionModel = $transactionModel;
        $this->ledgerService = $ledgerService;
        $this->appSettings = $appSettings;
        $this->logger = $logger;
        $this->supportedCurrencies = ['irt', 'usdt'];
        $configuredCurrencies = $appSettings->get('wallet_supported_currencies');
        if (is_array($configuredCurrencies) && $configuredCurrencies !== []) {
            $currencies = [];
            foreach ($configuredCurrencies as $configuredCurrency) {
                if (!is_string($configuredCurrency)) {
                    continue;
                }
                $configuredCurrency = strtolower(trim($configuredCurrency));
                if (in_array($configuredCurrency, ['irt', 'usdt'], true)) {
                    $currencies[] = $configuredCurrency;
                }
            }
            if ($currencies !== []) {
                /** @var list<string> $currencies */
                $this->supportedCurrencies = array_values(array_unique($currencies));
            }
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function idempotencyKey(array $metadata): ?string
    {
        $key = $metadata['idempotency_key'] ?? null;
        if ($key === null || $key === '') {
            return null;
        }
        if (!is_string($key)) {
            throw new \InvalidArgumentException('کلید idempotency باید رشته باشد');
        }

        $key = trim($key);
        return $key === '' ? null : $key;
    }

    /**
     * Root fix: the idempotency pre-check (SELECT ... findByIdempotencyKey) is not a fence — two
     * concurrent requests can both pass it. `transactions.idempotency_key` carries a UNIQUE index,
     * so the database is the real arbiter: the loser gets a duplicate-key violation and must be
     * treated as "already processed" instead of surfacing a system error to the user.
     */
    private function isDuplicateKeyViolation(\Throwable $e): bool
    {
        if ($e instanceof \PDOException) {
            if ((string)$e->getCode() === '23000') {
                return true;
            }
            $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
            if (in_array($driverCode, [1062, 1586], true)) {
                return true;
            }
        }
        return str_contains(strtolower($e->getMessage()), 'duplicate entry');
    }

    /**
     * Root fix: withdraw/pay had no idempotency handling at all, so a retried request could lock
     * or debit the balance twice and create duplicate rows. This builds the canonical "already
     * processed" response from the winning transaction, matching processDeposit's behaviour.
     *
     * @return array<string, mixed>
     */
    private function existingTransactionResult(\stdClass $existing, int $userId, string $currency): array
    {
        return [
            'success'        => true,
            'transaction_id' => $existing->transaction_id,
            'message'        => 'این تراکنش قبلاً پردازش شده است',
            'new_balance'    => $this->walletModel->getBalance($userId, $currency),
            'amount'         => $existing->amount,
            'currency'       => $existing->currency,
            'status'         => $existing->status,
            'balance_before' => $existing->balance_before,
            'balance_after'  => $existing->balance_after,
            'duplicate'      => true,
        ];
    }

    private function balanceField(string $currency): string
    {
        return strtolower((string)$currency) === 'usdt' ? 'balance_usdt' : 'balance_irt';
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function processDeposit(int $userId, string $amount, string $currency, array $metadata, string $requestId, string $ipAddress, string $deviceFingerprint): array
    {
        $currency = strtolower($currency);
        $idempotencyKey = $this->idempotencyKey($metadata);

        \App\Services\Sentry\SentryExceptionHandler::addBreadcrumb(
            'Wallet deposit started',
            'wallet',
            'info',
            ['user_id' => $userId, 'amount' => $amount, 'currency' => $currency, 'type' => $metadata['type'] ?? 'deposit']
        );
        
        // 🛡️ SECURITY: Validation for positive amount (D-03, D-04)
        if (bccomp($amount, '0', 8) <= 0) {
            throw new \InvalidArgumentException('مبلغ واریز باید مقدار مثبت باشد');
        }

        $spanId = \App\Services\Sentry\SentryExceptionHandler::startSpan(
            'wallet.deposit',
            "Deposit {$amount} {$currency} for user {$userId}"
        );

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            // 🛡️ SECURITY: Idempotency Check (D-05) under transaction boundary
            if ($idempotencyKey !== null) {
                $existingTransaction = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingTransaction) {
                    if ($startedTransaction) $this->db->commit();
                    return [
                        'success'        => true,
                        'transaction_id' => $existingTransaction->transaction_id,
                        'message'        => 'این تراکنش قبلاً پردازش شده است',
                        'new_balance'    => $this->walletModel->getBalance($userId, $currency),
                        'amount'         => $existingTransaction->amount,
                        'currency'       => $existingTransaction->currency,
                        'status'         => $existingTransaction->status,
                        'balance_before' => $existingTransaction->balance_before,
                        'balance_after'  => $existingTransaction->balance_after,
                    ];
                }
            }

            $wallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$wallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }

            $refundTypes = ['withdrawal_refund', 'refund', 'deposit_refund', 'scheduled_payment_refund'];
            // S4-L2 FIX (S33-B4 audit): دورزدن frozen-check فقط با ست‌کردن
            // metadata['type'] ممکن بود. انحرافِ مسیر refund برای کیف پول مسدود
            // اکنون نیازمند لنگرِ ممیزی است (ref_id + ref_type) — همهٔ مسیرهای
            // داخلیِ واقعی (dispute/influencer) هر دو را پاس می‌دهند.
            // FIX F-A6a-01: رفاند لنگردار «بدهیِ ما به کاربر» است — اجازهٔ credit
            // به کیف مسدود با فلگ credit-only (dِبیت از کیف مسدود همچنان مسدود؛
            // بند frozen در Wallet::updateBalance فقط برای همین مسیر کنار می‌رود).
            $metadataType = $metadata['type'] ?? 'deposit';
            $isAnchoredRefund = in_array($metadataType, $refundTypes, true)
                && !empty($metadata['ref_id'])
                && !empty($metadata['ref_type']);
            if (!$isAnchoredRefund) {
                if ((bool)($wallet->is_frozen ?? 0)) {
                    throw new \Core\Exceptions\InvalidStateException('کیف پول شما مسدود شده است');
                }
            }

            $balanceField = $this->balanceField($currency);
            $balanceBefore = (string)($wallet->$balanceField ?? '0');

            // Atomic DB Update (FIX F-A6a-01: refund لنگردار به کیف مسدود مجاز است)
            if (!$this->walletModel->updateBalance($userId, $amount, $currency, $isAnchoredRefund)) {
                throw new \Core\Exceptions\ApplicationException('خطا در بروزرسانی موجودی');
            }

            // Fetch new balance to ensure log consistency (تحت قفل FOR UPDATE)
            $balanceAfter = $this->walletModel->getBalanceForUpdate($userId, $currency);

            $transaction = $this->transactionModel->createTransaction([
                'user_id'                => $userId,
                'type'                   => $metadata['type'] ?? 'deposit',
                'currency'               => $currency,
                'amount'                 => $amount,
                'balance_before'         => $balanceBefore,
                'balance_after'          => $balanceAfter,
                'status'                 => 'completed',
                'description'            => $metadata['description'] ?? 'واریز وجه',
                'gateway'                => $metadata['gateway']                ?? null,
                'gateway_transaction_id' => $metadata['gateway_transaction_id'] ?? null,
                'ref_id'                 => $metadata['ref_id']                 ?? null,
                'ref_type'               => $metadata['ref_type']               ?? null,
                'request_id'             => $requestId,
                'ip_address'             => $ipAddress,
                'device_fingerprint'     => $deviceFingerprint,
                'idempotency_key'        => $idempotencyKey,
                'metadata'               => json_encode(array_merge($metadata, [
                    'request_id' => $requestId, 'ip' => $ipAddress,
                    'device' => $deviceFingerprint,
                    'timestamp' => date('Y-m-d H:i:s'),
                ]), JSON_UNESCAPED_UNICODE),
            ]);

            if (!$transaction) {
                throw new \Core\Exceptions\ApplicationException('خطا در ثبت تراکنش');
            }

            // A normal deposit is funded externally. Internal settlements may
            // debit only explicitly allowlisted clearing accounts; arbitrary
            // account names from request metadata are never accepted.
            $requestedDebitAccount = $metadata['ledger_debit_account'] ?? null;
            $ledgerDebitAccount = is_string($requestedDebitAccount)
                && in_array($requestedDebitAccount, ['escrow_payout', 'prediction_pool', 'lottery_pool', 'investment_pool'], true)
                    ? $requestedDebitAccount
                    : 'external_payment';

            // Ledger check: ensure consistency (D-07)
            $this->ledgerService->recordDoubleEntry(
                $transaction->transaction_id,
                $ledgerDebitAccount,
                "wallet:{$userId}",
                $amount,
                $currency,
                is_string($metadata['description'] ?? null) ? $metadata['description'] : 'واریز وجه',
                [
                    'gateway' => $metadata['gateway'] ?? null,
                    'ref_id' => $metadata['ref_id'] ?? null,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'funding_source' => $ledgerDebitAccount,
                ]
            );

            if ($startedTransaction) $this->db->commit();

            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok', 'balance_after' => $balanceAfter]);

            return [
                'success'        => true,
                'transaction_id' => $transaction->transaction_id,
                'message'        => 'واریز با موفقیت انجام شد',
                'new_balance'    => $balanceAfter,
                'amount'         => $amount,
                'currency'       => $currency,
                'status'         => 'completed',
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
            ];
        } catch (\Throwable $e) {
            // Root fix: a duplicate idempotency key means a concurrent request already performed
            // this exact deposit. Roll back our half-applied attempt and return the winner's
            // transaction, which is what the pre-check would have returned had it not raced.
            if ($idempotencyKey !== null && $startedTransaction && $this->isDuplicateKeyViolation($e)) {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
                $existingTransaction = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingTransaction) {
                    \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok', 'deduplicated' => true]);
                    $this->logger->info('wallet.deposit.idempotent_replay', [
                        'user_id'         => $userId,
                        'idempotency_key' => $idempotencyKey,
                    ]);
                    return [
                        'success'        => true,
                        'transaction_id' => $existingTransaction->transaction_id,
                        'message'        => 'این تراکنش قبلاً پردازش شده است',
                        'new_balance'    => $this->walletModel->getBalance($userId, $currency),
                        'amount'         => $existingTransaction->amount,
                        'currency'       => $existingTransaction->currency,
                        'status'         => $existingTransaction->status,
                        'balance_before' => $existingTransaction->balance_before,
                        'balance_after'  => $existingTransaction->balance_after,
                    ];
                }
            }

            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'error', 'error' => $e->getMessage()]);
            $this->logger->warning('wallet.mutation.error', ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation'  => 'processDeposit',
                'amount'     => $amount,
                'currency'   => $currency,
                'request_id' => $requestId,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function processWithdraw(int $userId, string $amount, string $currency, array $metadata, string $requestId, string $ipAddress, string $deviceFingerprint): array
    {
        $currency = strtolower($currency);
        $idempotencyKey = $this->idempotencyKey($metadata);

        \App\Services\Sentry\SentryExceptionHandler::addBreadcrumb(
            'Wallet withdraw started',
            'wallet',
            'info',
            ['user_id' => $userId, 'amount' => $amount, 'currency' => $currency]
        );

        $spanId = \App\Services\Sentry\SentryExceptionHandler::startSpan(
            'wallet.withdraw',
            "Withdraw {$amount} {$currency} for user {$userId}"
        );

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            $wallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$wallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }
            if ((bool)($wallet->is_frozen ?? 0)) {
                throw new \Core\Exceptions\InvalidStateException('کیف پول شما مسدود شده است');
            }

            // FIX-M12-16 (گزارش ماژول ۱۲): گارد روزانهٔ اتمیک درون قفلِ کیف پول —
            // قرارداد interface «روزی یک برداشت + fraudGuard» را گاردِ داخلی primitive
            // اعلام می‌کرد ولی پیاده‌سازی نداشت (فقط مسیر عمومی بیرون گارد داشت؛ دو
            // درخواست هم‌زمان مستقیم هر دو pending می‌شدند). اکنون با flag opt-in
            // (تا holdهای داخلیِ عمداً با semantics متفاوت نشکنند) و با
            // canWithdrawTodayForUpdate داخل همان قفل، دو برداشت هم‌زمان در یک روز
            // دقیقاً یکی pending و دیگری رد می‌شود. fraudGuard همچنان وظیفهٔ command
            // کاربر است (در interface مستند شد).
            if (!empty($metadata['enforce_daily_withdraw_guard'])
                && !$this->walletModel->canWithdrawTodayForUpdate($userId)) {
                throw new \Core\Exceptions\InvalidStateException('شما امروز یکبار برداشت کرده‌اید');
            }

            // Idempotency check under the wallet lock: a duplicate request must not lock funds twice.
            if ($idempotencyKey !== null) {
                $existingTransaction = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingTransaction) {
                    if ($startedTransaction) $this->db->commit();
                    \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok', 'deduplicated' => true]);
                    return $this->existingTransactionResult($existingTransaction, $userId, $currency);
                }
            }

            $balanceField = $this->balanceField($currency);
            $balanceBefore = (string)($wallet->$balanceField ?? '0');
            
            // Atomic lock balance update
            if (!$this->walletModel->lockBalance($userId, $amount, $currency)) {
                throw new \Core\Exceptions\InsufficientBalanceException('موجودی کافی نیست یا کیف پول قفل شده است');
            }

            $balanceAfter = $this->walletModel->getBalanceForUpdate($userId, $currency);

            // 🛡️ FIX-R66-C1 (کشف ساگای سه‌کانال R66): مهرِ last_withdrawal_at فقط
            // برای برداشتِ نقدی واقعی (پرچم enforce_daily_withdraw_guard — تنها
            // مسیر WithdrawalUserService). تا این رفع، هر فراخوانِ دیگرِ این
            // primitive (شرط پیش‌بینی، بلیت قرعه‌کشی، سرمایه‌گذاری، شارژ بودجهٔ
            // کمپین) هم مهر می‌زد و قاعدهٔ «روزی یک برداشت» به‌اشتباه سهمیهٔ
            // کاربر را با یک شرط ساده مصرف می‌کرد: کاربر صبح شرط می‌بست، شب
            // برداشت نقدی‌اش با «شما امروز یکبار برداشت کرده‌اید» رد می‌شد.
            // گارد روزانه بالاتر فقط با همین پرچم اجرا می‌شود؛ مهر هم هم‌قرارداد
            // همان مسیر شد. نمایش «آخرین برداشت» کیف نیز اکنون آخرین برداشتِ
            // نقدی را نشان می‌دهد (معنای صحیح فیلد).
            if (!empty($metadata['enforce_daily_withdraw_guard'])) {
                $this->walletModel->updateLastWithdrawal($userId);
            }

            $transaction = $this->transactionModel->createTransaction([
                'user_id'            => $userId,
                'type'               => 'withdraw',
                'currency'           => $currency,
                'amount'             => $amount,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'status'             => 'pending',
                'description'        => $metadata['description'] ?? 'برداشت وجه',
                'ref_id'             => $metadata['ref_id'] ?? null,
                'ref_type'           => $metadata['ref_type'] ?? null,
                'request_id'         => $requestId,
                'ip_address'         => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                'idempotency_key'    => $idempotencyKey,
                'metadata'           => json_encode(array_merge($metadata, [
                    'request_id' => $requestId, 'ip' => $ipAddress,
                    'device' => $deviceFingerprint,
                ]), JSON_UNESCAPED_UNICODE),
            ]);

            if (!$transaction) {
                throw new \Core\Exceptions\ApplicationException('خطا در ثبت تراکنش');
            }

            // A withdrawal request is a reserve operation, not an external
            // payout yet. Record the actual balance -> locked transition so
            // later complete/cancel/escrow settlement can reconcile it.
            $this->ledgerService->recordDoubleEntry(
                $transaction->transaction_id,
                "wallet:{$userId}",
                'locked_reserve',
                $amount,
                $currency,
                is_string($metadata['description'] ?? null) ? $metadata['description'] : 'رزرو موجودی برای برداشت',
                ['hold_transaction' => $transaction->transaction_id]
            );

            if ($startedTransaction) $this->db->commit();
            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok']);

            return [
                'success'        => true,
                'transaction_id' => $transaction->transaction_id,
                'message'        => 'درخواست برداشت ثبت شد',
                'new_balance'    => $balanceAfter,
                'amount'         => $amount,
                'currency'       => $currency,
                'status'         => 'pending',
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
            ];
        } catch (\Throwable $e) {
            if ($idempotencyKey !== null && $startedTransaction && $this->isDuplicateKeyViolation($e)) {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
                $existingTransaction = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingTransaction) {
                    \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok', 'deduplicated' => true]);
                    return $this->existingTransactionResult($existingTransaction, $userId, $currency);
                }
            }
            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'error', 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation'  => 'processWithdraw',
                'amount'     => $amount,
                'currency'   => $currency,
                'request_id' => $requestId,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function processPay(int $userId, string $amount, string $currency, array $metadata, string $requestId, string $ipAddress, string $deviceFingerprint): array
    {
        $currency = strtolower($currency);
        $idempotencyKey = $this->idempotencyKey($metadata);

        // FIX-R19-A2-5: defense-in-depth — positive-amount assertion (same as processDeposit D-03/D-04);
        // a negative/zero amount here would bcmul(-1) into an unintended credit.
        if (bccomp($amount, '0', 8) <= 0) {
            throw new \InvalidArgumentException('مبلغ پرداخت باید مقدار مثبت باشد');
        }

        $spanId = \App\Services\Sentry\SentryExceptionHandler::startSpan(
            'wallet.pay',
            "Pay {$amount} {$currency} for user {$userId}"
        );

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            $wallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$wallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }
            if ((bool)($wallet->is_frozen ?? 0)) {
                throw new \Core\Exceptions\InvalidStateException('کیف پول شما مسدود شده است');
            }

            // Idempotency check under the wallet lock: a duplicate request must not debit twice.
            if ($idempotencyKey !== null) {
                $existingTransaction = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingTransaction) {
                    if ($startedTransaction) $this->db->commit();
                    \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok', 'deduplicated' => true]);
                    return $this->existingTransactionResult($existingTransaction, $userId, $currency);
                }
            }

            $balanceField = $this->balanceField($currency);
            $balanceBefore = (string)($wallet->$balanceField ?? '0');
            
            $negativeAmount = bcmul($amount, '-1', 8);
            
            // Atomic balance update
            if (!$this->walletModel->updateBalance($userId, $negativeAmount, $currency)) {
                throw new \Core\Exceptions\InsufficientBalanceException('موجودی کافی نیست یا کیف پول مسدود شده است');
            }
            
            $balanceAfter = $this->walletModel->getBalanceForUpdate($userId, $currency);

            $transaction = $this->transactionModel->createTransaction([
                'user_id'            => $userId,
                'type'               => $metadata['type'] ?? 'payment',
                'currency'           => $currency,
                'amount'             => $negativeAmount,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'status'             => 'completed',
                'description'        => $metadata['description'] ?? 'پرداخت هزینه',
                'ref_id'             => $metadata['ref_id'] ?? null,
                'ref_type'           => $metadata['ref_type'] ?? null,
                'request_id'         => $requestId,
                'ip_address'         => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                'idempotency_key'    => $idempotencyKey,
                'metadata'           => json_encode(array_merge($metadata, [
                    'request_id' => $requestId, 'ip' => $ipAddress,
                    'device' => $deviceFingerprint,
                ]), JSON_UNESCAPED_UNICODE),
            ]);

            if (!$transaction) {
                throw new \Core\Exceptions\ApplicationException('خطا در ثبت تراکنش پرداخت');
            }

            $this->ledgerService->recordDoubleEntry(
                $transaction->transaction_id,
                "wallet:{$userId}",
                "platform_revenue",
                $amount,
                $currency,
                is_string($metadata['description'] ?? null) ? $metadata['description'] : 'پرداخت هزینه',
                [
                    'type' => $metadata['type'] ?? 'payment',
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                ]
            );

            if ($startedTransaction) $this->db->commit();
            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok']);

            return [
                'success'        => true,
                'transaction_id' => $transaction->transaction_id,
                'message'        => 'پرداخت با موفقیت انجام شد',
                'new_balance'    => $balanceAfter,
                'amount'         => $amount,
                'currency'       => $currency,
                'status'         => 'completed',
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
            ];
        } catch (\Throwable $e) {
            if ($idempotencyKey !== null && $startedTransaction && $this->isDuplicateKeyViolation($e)) {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
                $existingTransaction = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingTransaction) {
                    \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok', 'deduplicated' => true]);
                    return $this->existingTransactionResult($existingTransaction, $userId, $currency);
                }
            }
            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'error', 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation'  => 'processPay',
                'amount'     => $amount,
                'currency'   => $currency,
                'request_id' => $requestId,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }
    
    public function processTransfer(int $fromUserId, int $toUserId, string $amount, string $currency, string $description, ?string $idempotencyKey = null): object
    {
        $currency = strtolower((string)$currency);

        // FIX-R19-A2-5: defense-in-depth — positive-amount assertion (same as processDeposit);
        // a negative amount would flip via bcmul(-1) and credit the sender.
        if (bccomp($amount, '0', 8) <= 0) {
            throw new \InvalidArgumentException('مبلغ انتقال باید مقدار مثبت باشد');
        }

        \App\Services\Sentry\SentryExceptionHandler::addBreadcrumb(
            'Wallet transfer started',
            'wallet',
            'info',
            ['from' => $fromUserId, 'to' => $toUserId, 'amount' => $amount, 'currency' => $currency]
        );

        $spanId = \App\Services\Sentry\SentryExceptionHandler::startSpan(
            'wallet.transfer',
            "Transfer {$amount} {$currency} from user {$fromUserId} to {$toUserId}"
        );

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            // 🛡️ SECURITY FIX: قفل‌گذاری همگام و جلوگیری از Deadlock با رعایت ترتیب اولویت شناسه‌ها
            $firstId  = min($fromUserId, $toUserId);
            $secondId = max($fromUserId, $toUserId);

            $firstWallet  = $this->walletModel->findByUserIdForUpdate($firstId);
            $secondWallet = $this->walletModel->findByUserIdForUpdate($secondId);

            $fromWallet = ($fromUserId === $firstId) ? $firstWallet : $secondWallet;
            $toWallet   = ($toUserId === $firstId) ? $firstWallet : $secondWallet;

            if (!$fromWallet || !$toWallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }

            if ((bool)($fromWallet->is_frozen ?? 0) || (bool)($toWallet->is_frozen ?? 0)) {
                throw new \Core\Exceptions\InvalidStateException('کیف پول یکی از کاربران مسدود شده است');
            }

            $balanceField = $this->balanceField($currency);
            $fromBalanceBefore = (string)($fromWallet->$balanceField ?? '0');
            $toBalanceBefore   = (string)($toWallet->$balanceField ?? '0');
            
            $negativeAmount = bcmul($amount, '-1', 8);

            // Perform updates and check results
            if (!$this->walletModel->updateBalance($fromUserId, $negativeAmount, $currency)) {
                throw new \Core\Exceptions\InsufficientBalanceException('موجودی فرستنده کافی نیست');
            }
            $fromBalanceAfter = $this->walletModel->getBalanceForUpdate($fromUserId, $currency);

            if (!$this->walletModel->updateBalance($toUserId, $amount, $currency)) {
                throw new \Core\Exceptions\ApplicationException('خطا در افزایش موجودی گیرنده');
            }
            $toBalanceAfter = $this->walletModel->getBalanceForUpdate($toUserId, $currency);

            $ipAddress = function_exists('get_client_ip') ? get_client_ip() : '127.0.0.1';
            $deviceFingerprint = function_exists('generate_device_fingerprint') ? generate_device_fingerprint() : 'system_internal';

            $fromTransaction = $this->transactionModel->createTransaction([
                'user_id'            => $fromUserId,
                'type'               => 'transfer',
                'currency'           => $currency,
                'amount'             => $negativeAmount,
                'balance_before'     => $fromBalanceBefore,
                'balance_after'      => $fromBalanceAfter,
                'status'             => 'completed',
                'description'        => $description ?: "انتقال به کاربر {$toUserId}",
                'ip_address'         => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                // FIX-R19-A2-6: persist the explicit idempotency key (passed from WalletService::transfer)
                // so the sender leg carries the same UNIQUE backstop as deposit/pay/withdraw.
                'idempotency_key'    => $idempotencyKey,
                'metadata'           => json_encode(['to_user_id' => $toUserId]),
            ]);

            $toTransaction = $this->transactionModel->createTransaction([
                'user_id'            => $toUserId,
                'type'               => 'transfer',
                'currency'           => $currency,
                'amount'             => $amount,
                'balance_before'     => $toBalanceBefore,
                'balance_after'      => $toBalanceAfter,
                'status'             => 'completed',
                'description'        => $description ?: "دریافت از کاربر {$fromUserId}",
                'ip_address'         => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                // FIX-R19-A2-6: recipient leg gets a deterministic derived key (":recv" suffix)
                // — transactions.idempotency_key is a global UNIQUE column, so the two legs
                // cannot share the raw key; the suffix is unambiguous (raw keys are 64-char
                // sha256 hex) and keeps replay protection on the credit row as well.
                'idempotency_key'    => $idempotencyKey !== null ? $idempotencyKey . ':recv' : null,
                'metadata'           => json_encode(['from_user_id' => $fromUserId]),
            ]);

            // S4-M2 FIX (S33-B4 audit): a missing sender/recipient row used to
            // skip the double-entry ledger SILENTLY (success with null tx ids).
            // Both legs must exist for a completed transfer — otherwise abort.
            if (!$fromTransaction || empty($fromTransaction->transaction_id) || !$toTransaction || empty($toTransaction->transaction_id)) {
                throw new \Core\Exceptions\ApplicationException('ثبت تراکنش انتقال ناموفق بود؛ انتقال بدون لجر رد شد');
            }
            $this->ledgerService->recordDoubleEntry(
                $fromTransaction->transaction_id,
                "wallet:{$fromUserId}",
                "wallet:{$toUserId}",
                $amount,
                $currency,
                $description ?: "انتقال وجه از {$fromUserId} به {$toUserId}",
                [
                    'from_user_id' => $fromUserId,
                    'to_user_id' => $toUserId,
                    'from_balance_before' => $fromBalanceBefore,
                    'from_balance_after' => $fromBalanceAfter,
                    'to_balance_before' => $toBalanceBefore,
                    'to_balance_after' => $toBalanceAfter,
                ]
            );

            if ($startedTransaction) $this->db->commit();

            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'ok']);
            return (object)$fromTransaction;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::finishSpan($spanId, ['status' => 'error', 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $fromUserId, [
                'operation'    => 'processTransfer',
                'from_user_id' => $fromUserId,
                'to_user_id'   => $toUserId,
                'amount'       => $amount,
                'currency'     => $currency,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * Finalize the lifecycle of a pending wallet hold after another atomic
     * primitive (for example escrow spendLockedFunds) already reduced locked
     * balance. Calling completeWithdrawal here would deduct locked funds twice.
     */
    public function finalizeLockedSpend(string $transactionId, int $userId): bool
    {
        $transaction = $this->transactionModel->findByTransactionId($transactionId);
        if (!$transaction || (int)$transaction->user_id !== $userId) {
            return false;
        }
        if ($transaction->status === 'completed') {
            return true;
        }
        if (!in_array((string)$transaction->status, ['pending', 'processing'], true) || (string)$transaction->type !== 'withdraw') {
            return false;
        }

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) {
                $this->db->beginTransaction();
            }
            if (!$this->transactionModel->updateStatusByTransactionId($transactionId, $userId, 'completed', ['pending', 'processing'])) {
                throw new \Core\Exceptions\ApplicationException('خطا در نهایی‌کردن وضعیت hold کیف پول');
            }
            if ($startedTransaction) {
                $this->db->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->warning('wallet.mutation.error', ['operation' => 'finalizeLockedSpend', 'transaction_id' => $transactionId, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /** Finalize the lifecycle after releaseLockedFunds already refunded the hold. */
    public function finalizeLockedRefund(string $transactionId, int $userId): bool
    {
        $transaction = $this->transactionModel->findByTransactionId($transactionId);
        if (!$transaction || (int)$transaction->user_id !== $userId) return false;
        if (in_array((string)$transaction->status, ['cancelled', 'failed'], true)) return true;
        if (!in_array((string)$transaction->status, ['pending', 'processing'], true) || (string)$transaction->type !== 'withdraw') return false;
        $started = !$this->db->inTransaction();
        try {
            if ($started) $this->db->beginTransaction();
            if (!$this->transactionModel->updateStatusByTransactionId($transactionId, $userId, 'cancelled', ['pending', 'processing'])) {
                throw new \Core\Exceptions\ApplicationException('خطا در نهایی‌کردن refund hold کیف پول');
            }
            if ($started) $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($started && $this->db->inTransaction()) $this->db->rollback();
            throw $e;
        }
    }

    public function completeWithdrawal(string $transactionId, int $userId): bool
    {
        $transaction = $this->transactionModel->findByTransactionId($transactionId);
        if (!$transaction || (int)$transaction->user_id !== $userId) {
            return false;
        }

        if ($transaction->status === 'completed') return true;
        if (!in_array($transaction->status, ['pending', 'processing'], true) || $transaction->type !== 'withdraw') {
            return false;
        }

        $currency = strtolower((string)($transaction->currency ?? 'irt'));
        $amount = (string)($transaction->amount ?? '0');

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            $this->walletModel->deductLocked($userId, $amount, $currency);

            // S4-M5: گذار CAS — اگر هم‌زمان فراخوان دیگری همین hold را تکمیل/لغو
            // کرده باشد، اینجا بازنده می‌شود و کل تراکنش (از جمله deductLocked)
            // rollback می‌شود؛ دوبار برداشت از locked برای یک hold ناممکن است.
            if (!$this->transactionModel->updateStatusByTransactionId($transactionId, $userId, 'completed', ['pending', 'processing'])) {
                throw new \Core\Exceptions\ApplicationException('خطا در بروزرسانی وضعیت تراکنش');
            }

            $this->ledgerService->recordDoubleEntry(
                $transactionId,
                'locked_reserve',
                'withdrawal_payout',
                $amount,
                $currency,
                'تسویه برداشت',
                ['withdrawal_transaction' => $transactionId]
            );

            if ($startedTransaction) $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('wallet.mutation.error', ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation'      => 'settleWithdrawal',
                'transaction_id' => $transactionId,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollback();
            throw $e;
        }
    }

    public function cancelWithdrawal(string $transactionId, int $userId): bool
    {
        $transaction = $this->transactionModel->findByTransactionId($transactionId);
        if (!$transaction || (int)$transaction->user_id !== $userId) {
            return false;
        }

        if (in_array($transaction->status, ['cancelled', 'failed'], true)) return true;
        if (!in_array($transaction->status, ['pending', 'processing'], true) || $transaction->type !== 'withdraw') {
            return false;
        }

        $currency = strtolower((string)($transaction->currency ?? 'irt'));
        $amount = (string)($transaction->amount ?? '0');

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            $this->walletModel->unlockBalance($userId, $amount, $currency);

            // S4-M5: گذار CAS — رقابت complete/cancel روی یک hold فقط یک‌بار
            // برنده می‌شود؛ بازنده کل rollback می‌شود (unlock اعمال نمی‌شود).
            if (!$this->transactionModel->updateStatusByTransactionId($transactionId, $userId, 'cancelled', ['pending', 'processing'])) {
                throw new \Core\Exceptions\ApplicationException('خطا در بروزرسانی وضعیت تراکنش');
            }

            $this->ledgerService->recordDoubleEntry(
                $transactionId,
                'locked_reserve',
                "wallet:{$userId}",
                $amount,
                $currency,
                'لغو برداشت و بازگشت وجه قفل‌شده',
                ['withdrawal_transaction' => $transactionId]
            );

            if ($startedTransaction) $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('wallet.mutation.error', ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation'      => 'cancelWithdrawal',
                'transaction_id' => $transactionId,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollback();
            throw $e;
        }
    }

    /**
     * مصرف نهایی وجه قفل‌شده بدون برگشت آن به available balance.
     *
     * قرارداد مالی:
     *   locked -= amount
     *   balance بدون تغییر
     *   ledger: locked_reserve -> settlement account
     *
     * این تنها primitive مجاز برای escrow payout است. در مقابل،
     * releaseLockedFunds یک refund واقعی است و locked -> balance انجام می‌دهد.
     *
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    public function spendLockedFunds(
        int $userId,
        string $amount,
        string $currency,
        array $metadata,
        string $requestId,
        string $ipAddress,
        string $deviceFingerprint
    ): array {
        $currency = strtolower($currency);
        $idempotencyKey = $this->idempotencyKey($metadata);
        if (bccomp($amount, '0', 8) <= 0) {
            throw new \InvalidArgumentException('مبلغ مصرف موجودی قفل‌شده باید بیشتر از صفر باشد');
        }

        $allowedSettlementAccounts = ['escrow_payout', 'platform_revenue', 'prediction_pool', 'lottery_pool', 'investment_pool'];
        $settlementAccount = $metadata['ledger_credit_account'] ?? 'escrow_payout';
        if (!is_string($settlementAccount) || !in_array($settlementAccount, $allowedSettlementAccounts, true)) {
            throw new \InvalidArgumentException('حساب تسویهٔ دفتر کل نامعتبر است');
        }
        $description = isset($metadata['description']) && is_string($metadata['description'])
            ? $metadata['description']
            : 'مصرف نهایی موجودی قفل‌شده';

        $lockField = $this->balanceField($currency) === 'balance_usdt' ? 'locked_usdt' : 'locked_irt';
        $balanceField = $this->balanceField($currency);
        $startedTransaction = !$this->db->inTransaction();

        try {
            if ($startedTransaction) {
                $this->db->beginTransaction();
            }

            if ($idempotencyKey !== null) {
                $existing = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existing) {
                    if ($startedTransaction) {
                        $this->db->commit();
                    }
                    return [
                        'success' => true,
                        'transaction_id' => $existing->transaction_id,
                        'amount' => (string)$existing->amount,
                        'currency' => (string)$existing->currency,
                        'balance_before' => (string)($existing->balance_before ?? '0'),
                        'balance_after' => (string)($existing->balance_after ?? '0'),
                        'idempotent_replay' => true,
                    ];
                }
            }

            $wallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$wallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }

            $balanceBefore = (string)($wallet->$balanceField ?? '0');
            $lockedBefore = (string)($wallet->$lockField ?? '0');
            if (bccomp($lockedBefore, $amount, 8) < 0) {
                throw new \Core\Exceptions\InsufficientBalanceException('موجودی قفل‌شده برای تسویه کافی نیست');
            }

            // deductLocked is an atomic WHERE locked >= amount mutation and does
            // not credit available balance.
            $this->walletModel->deductLocked($userId, $amount, $currency);

            $afterWallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$afterWallet) {
                throw new \Core\Exceptions\ApplicationException('کیف پول پس از تسویه یافت نشد');
            }
            $balanceAfter = (string)($afterWallet->$balanceField ?? '0');
            $lockedAfter = (string)($afterWallet->$lockField ?? '0');

            $transaction = $this->transactionModel->createTransaction([
                'user_id' => $userId,
                'type' => $metadata['type'] ?? 'locked_funds_spend',
                'currency' => $currency,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'status' => 'completed',
                'description' => $description,
                'ref_id' => $metadata['ref_id'] ?? null,
                'ref_type' => $metadata['ref_type'] ?? null,
                'request_id' => $requestId,
                'ip_address' => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                'idempotency_key' => $idempotencyKey,
                'metadata' => json_encode(array_merge($metadata, [
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'locked_before' => $lockedBefore,
                    'locked_after' => $lockedAfter,
                    'request_id' => $requestId,
                    'timestamp' => date('Y-m-d H:i:s'),
                ]), JSON_UNESCAPED_UNICODE),
            ]);
            if (!$transaction) {
                throw new \Core\Exceptions\ApplicationException('خطا در ثبت تراکنش تسویهٔ موجودی قفل‌شده');
            }

            if (!$this->ledgerService->recordDoubleEntry(
                $transaction->transaction_id,
                'locked_reserve',
                $settlementAccount,
                $amount,
                $currency,
                $description,
                [
                    'ref_id' => $metadata['ref_id'] ?? null,
                    'ref_type' => $metadata['ref_type'] ?? null,
                    'locked_before' => $lockedBefore,
                    'locked_after' => $lockedAfter,
                ]
            )) {
                throw new \Core\Exceptions\ApplicationException('ثبت دفتر کل تسویهٔ موجودی قفل‌شده ناموفق بود');
            }

            if ($startedTransaction) {
                $this->db->commit();
            }

            return [
                'success' => true,
                'transaction_id' => $transaction->transaction_id,
                'amount' => $amount,
                'currency' => $currency,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'locked_before' => $lockedBefore,
                'locked_after' => $lockedAfter,
                'idempotent_replay' => false,
            ];
        } catch (\Throwable $e) {
            // FIX-R36-W3 (F-A6a-03): on the IdempotencyKey timeout-retry path the retry
            // re-inserts the wallet transaction and hits the transactions.idempotency_key
            // UNIQUE backstop. That duplicate-key violation must map to the canonical
            // "already processed" replay envelope (processDeposit pattern), not a generic
            // system error — money is safe (UNIQUE + rollback) but the retry semantics
            // degraded without this branch.
            if ($idempotencyKey !== null && $startedTransaction && $this->isDuplicateKeyViolation($e)) {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
                $existingReplay = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingReplay) {
                    $this->logger->info('wallet.spend_locked.idempotent_replay', [
                        'user_id'         => $userId,
                        'idempotency_key' => $idempotencyKey,
                    ]);
                    return [
                        'success' => true,
                        'transaction_id' => $existingReplay->transaction_id,
                        'amount' => (string)$existingReplay->amount,
                        'currency' => (string)$existingReplay->currency,
                        'balance_before' => (string)($existingReplay->balance_before ?? '0'),
                        'balance_after' => (string)($existingReplay->balance_after ?? '0'),
                        'idempotent_replay' => true,
                    ];
                }
            }
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->warning('wallet.mutation.error', [
                'operation' => 'spendLockedFunds',
                'user_id' => $userId,
                'amount' => $amount,
                'currency' => $currency,
                'error' => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'spendLockedFunds',
                'amount' => $amount,
                'currency' => $currency,
                'ref_id' => $metadata['ref_id'] ?? null,
            ]);
            throw $e;
        }
    }

    /**
     * 🛡️ FIX-CH01 (گزارش بخش‌های ۸-۴۰): بازگرداندن درآمد مصرف‌شدهٔ hold به‌صورت
     * دو-لگِ قابل‌ممیزی — primitive داخلی و فقط-برای-تماس‌های داخلی.
     *
     * پیشینه: FinancialEscrowService::topUpHeldBudget قبلاً wallet->deposit را با
     * ledger_debit_account=platform_revenue صدا می‌زد، اما allowlist deposit فقط
     * escrow_payout/prediction_pool/lottery_pool/investment_pool را می‌شناسد ⇒
     * بی‌صدا به external_payment تبدیل می‌شد؛ و relock بعدی (balance→locked) با
     * SQL خام بدون leg دفترکل انجام می‌شد ⇒ reconcile wallet/ledger drift می‌گرفت.
     *
     * اکنون هر دو انتقال در «یک مرز اتمیک» و با دو ردیف تراکنش + دو leg دفترکل:
     *   leg 1: platform_revenue → wallet:buyer  (type=escrow_budget_topup)
     *   leg 2: wallet:buyer → locked_reserve    (type=escrow_budget_relock)
     * حسابرسی: حساب‌ها HARDCODED هستند و هرگز از metadata کلاینت نمی‌آیند.
     * idempotency: کلید پایه برای leg 1، کلید پایه + ':relock' برای leg 2.
     * نکتهٔ frozen: leg 1 با فلگ credit-only (الگوی F-A6a-01) اجازهٔ credit به کیف
     * مسدود را دارد؛ leg 2 خالصِ جابه‌جایی balance→locked است و درآمد قابل‌خرج
     * جدیدی نمی‌سازد.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function topUpHeldBudgetFromRevenue(
        int $userId,
        string $amount,
        string $currency,
        string $description,
        string $idempotencyKey,
        array $metadata = [],
        string $requestId = 'system',
        string $ipAddress = 'system',
        string $deviceFingerprint = 'escrow-budget-relock'
    ): array {
        $currency = strtolower($currency);
        if (bccomp($amount, '0', 8) <= 0) {
            throw new \InvalidArgumentException('مبلغ بازگرداندن بودجه hold باید مثبت باشد');
        }
        if ($idempotencyKey === '') {
            throw new \InvalidArgumentException('کلید idempotency برای بازگرداندن بودجه hold الزامی است');
        }

        $balanceField = $this->balanceField($currency);
        $lockField = $balanceField === 'balance_usdt' ? 'locked_usdt' : 'locked_irt';
        $startedTransaction = !$this->db->inTransaction();

        try {
            if ($startedTransaction) {
                $this->db->beginTransaction();
            }

            // ── idempotency: replay کامل (leg 1 از قبل هست) ⇒ no-op اتمیک ──
            $existing = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
            if ($existing) {
                if ($startedTransaction) {
                    $this->db->commit();
                }
                return [
                    'success' => true,
                    'transaction_id' => $existing->transaction_id,
                    'idempotent_replay' => true,
                    'balance_before' => (string)($existing->balance_before ?? '0'),
                    'balance_after' => (string)($existing->balance_after ?? '0'),
                ];
            }

            $wallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$wallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }
            $balanceBefore = (string)($wallet->$balanceField ?? '0');

            // ── leg 1: platform_revenue → wallet:buyer (credit-only؛ frozen مجاز) ──
            if (!$this->walletModel->updateBalance($userId, $amount, $currency, true)) {
                throw new \Core\Exceptions\ApplicationException('خطا در بازگرداندن بودجه مصرف‌شده (leg 1)');
            }
            $afterLeg1 = $this->walletModel->getBalanceForUpdate($userId, $currency);

            $leg1 = $this->transactionModel->createTransaction([
                'user_id' => $userId,
                'type' => 'escrow_budget_topup',
                'currency' => $currency,
                'amount' => $amount,
                'balance_before' => $balanceBefore,
                'balance_after' => $afterLeg1,
                'status' => 'completed',
                'description' => $description,
                'ref_id' => $metadata['ref_id'] ?? null,
                'ref_type' => $metadata['ref_type'] ?? null,
                'request_id' => $requestId,
                'ip_address' => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                'idempotency_key' => $idempotencyKey,
                'metadata' => json_encode(array_merge($metadata, [
                    'funding_source' => 'platform_revenue',
                    'request_id' => $requestId,
                    'timestamp' => date('Y-m-d H:i:s'),
                ]), JSON_UNESCAPED_UNICODE),
            ]);
            if (!$leg1) {
                throw new \Core\Exceptions\ApplicationException('ثبت تراکنش بازگرداندن بودجه (leg 1) ناموفق بود');
            }
            if (!$this->ledgerService->recordDoubleEntry(
                $leg1->transaction_id,
                'platform_revenue',
                "wallet:{$userId}",
                $amount,
                $currency,
                $description,
                [
                    'funding_source' => 'platform_revenue',
                    'ref_id' => $metadata['ref_id'] ?? null,
                    'ref_type' => $metadata['ref_type'] ?? null,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $afterLeg1,
                ]
            )) {
                throw new \Core\Exceptions\ApplicationException('ثبت leg 1 دفتر کل بازگرداندن بودجه ناموفق بود');
            }

            // ── leg 2: wallet:buyer → locked_reserve (balance -= amount ; locked += amount) ──
            $balanceMid = (string)($this->walletModel->findByUserIdForUpdate($userId)->$balanceField ?? '0');
            $lockedBefore = (string)($this->walletModel->findByUserIdForUpdate($userId)->$lockField ?? '0');
            $relockField = $balanceField === 'balance_usdt' ? 'locked_usdt' : 'locked_irt';
            $relocked = $this->db->execute(
                "UPDATE wallets
                 SET {$balanceField} = {$balanceField} - ?, {$relockField} = {$relockField} + ?, updated_at = NOW()
                 WHERE user_id = ? AND {$balanceField} >= ?",
                [$amount, $amount, $userId, $amount]
            );
            if ($relocked !== 1) {
                throw new \Core\Exceptions\ApplicationException('بازسازی موجودی قفل‌شده escrow انجام نشد (موجودی کافی نیست).');
            }
            $afterWallet = $this->walletModel->findByUserIdForUpdate($userId);
            $balanceAfter = (string)($afterWallet->$balanceField ?? '0');
            $lockedAfter = (string)($afterWallet->$lockField ?? '0');

            $leg2 = $this->transactionModel->createTransaction([
                'user_id' => $userId,
                'type' => 'escrow_budget_relock',
                'currency' => $currency,
                'amount' => $amount,
                'balance_before' => $balanceMid,
                'balance_after' => $balanceAfter,
                'status' => 'completed',
                'description' => $description,
                'ref_id' => $metadata['ref_id'] ?? null,
                'ref_type' => $metadata['ref_type'] ?? null,
                'request_id' => $requestId,
                'ip_address' => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                'idempotency_key' => $idempotencyKey . ':relock',
                'metadata' => json_encode(array_merge($metadata, [
                    'relock_of' => $idempotencyKey,
                    'locked_before' => $lockedBefore,
                    'locked_after' => $lockedAfter,
                    'request_id' => $requestId,
                    'timestamp' => date('Y-m-d H:i:s'),
                ]), JSON_UNESCAPED_UNICODE),
            ]);
            if (!$leg2) {
                throw new \Core\Exceptions\ApplicationException('ثبت تراکنش relock بودجه (leg 2) ناموفق بود');
            }
            if (!$this->ledgerService->recordDoubleEntry(
                $leg2->transaction_id,
                'locked_reserve',
                "wallet:{$userId}",
                $amount,
                $currency,
                $description,
                [
                    'relock_of' => $idempotencyKey,
                    'ref_id' => $metadata['ref_id'] ?? null,
                    'ref_type' => $metadata['ref_type'] ?? null,
                    'locked_before' => $lockedBefore,
                    'locked_after' => $lockedAfter,
                ]
            )) {
                throw new \Core\Exceptions\ApplicationException('ثبت leg 2 دفتر کل relock ناموفق بود');
            }

            if ($startedTransaction) {
                $this->db->commit();
            }

            return [
                'success' => true,
                'transaction_id' => $leg1->transaction_id,
                'relock_transaction_id' => $leg2->transaction_id,
                'idempotent_replay' => false,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'locked_before' => $lockedBefore,
                'locked_after' => $lockedAfter,
            ];
        } catch (\Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->warning('wallet.mutation.error', [
                'operation' => 'topUpHeldBudgetFromRevenue',
                'user_id' => $userId,
                'amount' => $amount,
                'currency' => $currency,
                'error' => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'topUpHeldBudgetFromRevenue',
                'amount' => $amount,
                'currency' => $currency,
            ]);
            throw $e;
        }
    }

    /**
     * آزادسازی وجوه قفل‌شده و برگشت به موجودی قابل برداشت.
     *
     * Signature هماهنگ با processDeposit / processWithdraw / processPay
     * (پارامترهای requestId, ipAddress, deviceFingerprint اجباری شده‌اند).
     *
     * عملیات: lockedField - amount, balanceField + amount, ثبت transaction, ثبت ledger
     *
     * مناسب برای refund اسکرو، بازگشت بودجه تبلیغات، refund سفارش و سایر موارد.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function releaseLockedFunds(
        int $userId,
        string $amount,
        string $currency,
        array $metadata,
        string $requestId,
        string $ipAddress,
        string $deviceFingerprint
    ): array {
        $currency = strtolower($currency);
        $idempotencyKey = $this->idempotencyKey($metadata);
        if (bccomp($amount, '0', 8) <= 0) {
            return ['success' => false, 'message' => 'مبلغ باید بیشتر از صفر باشد'];
        }

        $lockField = $this->balanceField($currency) === 'balance_usdt' ? 'locked_usdt' : 'locked_irt';
        $balanceField = $this->balanceField($currency);
        $description = isset($metadata['description']) && is_string($metadata['description'])
            ? $metadata['description']
            : 'آزادسازی وجوه قفل‌شده';

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            // قفل‌گذاری ردیف کیف پول
            $wallet = $this->walletModel->findByUserIdForUpdate($userId);
            if (!$wallet) {
                throw new \Core\Exceptions\NotFoundException('کیف پول یافت نشد');
            }

            $balanceBefore = (string)($wallet->$balanceField ?? '0');
            $lockedBefore = (string)($wallet->$lockField ?? '0');

            // بررسی موجودی قفل‌شده کافی
            if (bccomp($lockedBefore, $amount, 8) < 0) {
                throw new \Core\Exceptions\InsufficientBalanceException('موجودی قفل‌شده برای آزادسازی کافی نیست');
            }

            // عملیات اتمیک: unlock + credit
            if (!$this->walletModel->unlockBalance($userId, $amount, $currency)) {
                throw new \Core\Exceptions\ApplicationException('خطا در آزادسازی موجودی قفل‌شده');
            }

            $balanceAfter = $this->walletModel->getBalanceForUpdate($userId, $currency);

            $transaction = $this->transactionModel->createTransaction([
                'user_id'            => $userId,
                'type'               => $metadata['type'] ?? 'locked_funds_release',
                'currency'           => $currency,
                'amount'             => $amount,
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'status'             => 'completed',
                'description'        => $description,
                'ref_id'             => $metadata['ref_id'] ?? null,
                'ref_type'           => $metadata['ref_type'] ?? null,
                'request_id'         => $requestId,
                'ip_address'         => $ipAddress,
                'device_fingerprint' => $deviceFingerprint,
                'idempotency_key'    => $idempotencyKey,
                'metadata'           => json_encode(array_merge($metadata, [
                    'balance_before' => $balanceBefore,
                    'locked_before'  => $lockedBefore,
                    'request_id'     => $requestId,
                    'timestamp'      => date('Y-m-d H:i:s'),
                ]), JSON_UNESCAPED_UNICODE),
            ]);

            // S4-M1 FIX (S33-B4 audit): a null/false transaction row previously
            // skipped the ledger leg SILENTLY and still returned success with
            // transaction_id=null — money moved with no ledger entry. Fail the
            // operation instead (spendLockedFunds pattern): the surrounding
            // transaction rolls back and nothing is half-recorded.
            if (!$transaction || empty($transaction->transaction_id)) {
                throw new \Core\Exceptions\ApplicationException('ثبت تراکنش آزادسازی ناموفق بود؛ عملیات بدون لجر رد شد');
            }
            $this->ledgerService->recordDoubleEntry(
                $transaction->transaction_id,
                'locked_reserve',
                "wallet:{$userId}",
                $amount,
                $currency,
                $description,
                ['ref_id' => $metadata['ref_id'] ?? null, 'ref_type' => $metadata['ref_type'] ?? null]
            );

            if ($startedTransaction) $this->db->commit();

            return [
                'success'        => true,
                'transaction_id' => $transaction->transaction_id,
                'amount'         => $amount,
                'currency'       => $currency,
                'balance_before' => $balanceBefore,
                'balance_after'  => $balanceAfter,
            ];
        } catch (\Throwable $e) {
            // FIX-R36-W3 (F-A6a-03): same duplicate-key → idempotent-replay mapping as
            // spendLockedFunds/processDeposit — the transactions.idempotency_key UNIQUE
            // backstop must surface as "already processed", never as a system error.
            if ($idempotencyKey !== null && $startedTransaction && $this->isDuplicateKeyViolation($e)) {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
                $existingReplay = $this->transactionModel->findByIdempotencyKey($idempotencyKey, $userId);
                if ($existingReplay) {
                    $this->logger->info('wallet.release_locked.idempotent_replay', [
                        'user_id'         => $userId,
                        'idempotency_key' => $idempotencyKey,
                    ]);
                    return $this->existingTransactionResult($existingReplay, $userId, $currency);
                }
            }
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'releaseLockedFunds',
                'amount'    => $amount,
                'currency'  => $currency,
                'ref_id'    => $metadata['ref_id'] ?? null,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->warning('wallet.mutation.error', ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    public function reverseTransaction(string $transactionId, ?int $adminId = null, string $reason = ''): bool
    {
        $transaction = $this->transactionModel->findByTransactionId($transactionId);
        if (!$transaction || $transaction->status !== 'completed') {
            return false;
        }

        // H-02: تراکنش‌های تحت مدیریت Escrow نباید از مسیر reverse عمومی برگردانده شوند.
        // hold متناظر آن‌ها ممکن است قبلاً در payout/refund مصرف شده باشد؛ اعتباردهی مجدد
        // اینجا وجهِ تسویه‌شده را دوباره برمی‌گرداند و invariant کیف پول/escrow را می‌شکند.
        // مسیر درست، refund/dispute خودِ زیرسیستم escrow است.
        if ($this->transactionModel->isEscrowManaged($transaction)) {
            $this->logger->warning('wallet.reversal.escrow_managed_blocked', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'ref_type'       => $transaction->ref_type ?? null,
            ]);
            return false;
        }

        // FIX-F-03: خروجی‌های دامنه (domain payouts) از مسیر reverse عمومی محافظت
        // می‌شوند. قبلاً فقط escrow گارد داشت؛ ادمین می‌توانست prediction_payout /
        // lottery_prize / vitrine_sale / custom_deal_payout تسویه‌شده را برگرداند و
        // کیف پول + لجر جابه‌جا شود در حالی که وضعیت بازی/قرعه/معامله دست‌نخورده
        // می‌ماند (واگرایی مالی). بازگشت این نوع‌ها فقط از طریق جریان اختصاصی خود
        // زیرسیستم (refund/dispute/adjust) مجاز است.
        $txType = strtolower((string)($transaction->type ?? ''));
        if (in_array($txType, self::PROTECTED_DOMAIN_PAYOUT_TYPES, true)) {
            $this->logger->warning('wallet.reversal.domain_payout_blocked', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'type'           => $txType,
                'ref_type'       => $transaction->ref_type ?? null,
            ]);
            return false;
        }

        // FIX-M12-01 (گزارش ماژول ۱۲): برگشتِ transfer هرگز تک‌leg نیست — برگشتِ
        // یک‌طرفه، پول گیرنده را حفظ و فقط فرستنده را credit می‌کرد (جمع ماندهٔ
        // کاربران بیشتر از کل سیستم می‌شد). مسیر انتقال به primitive اختصاصی
        // pair-aware می‌رود که هر دو leg را CAS و effect معکوس را یک‌جا اعمال می‌کند.
        if ($txType === 'transfer') {
            return $this->reverseTransferPair($transaction, $adminId, $reason);
        }

        $userId = (int)$transaction->user_id;
        $currency = strtolower((string)($transaction->currency ?? 'irt'));
        $amount = (string)($transaction->amount ?? '0');
        
        $absoluteAmount = bccomp($amount, '0', 8) < 0 ? bcmul($amount, '-1', 8) : $amount;
        $shouldCreditUser = bccomp($amount, '0', 8) < 0 || $transaction->type === 'withdraw';

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            // H-01: ادعای اتمیک (compare-and-swap) — دقیقاً یک فراخوان مجاز به reversal است.
            // جلوی ریسمان double-reversal در حالت هم‌زمان/retry را می‌گیرد که پیش‌تر
            // به دلیل تغییر وضعیت در انتهای کار وجود داشت.
            if (!$this->transactionModel->claimForReversal($transactionId, $userId, $adminId)) {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                $this->logger->warning('wallet.reversal.already_claimed', [
                    'transaction_id' => $transactionId,
                    'admin_id'       => $adminId,
                ]);
                return false;
            }

            // S4-L4 FIX (S33-B4 audit): snapshot حسابداری باید با خوان قفل‌شده
            // گرفته شود؛ خوان ساده در هم‌زمانی با mutation های دیگر کیف پول،
            // balance_before/after ناسازگار در لجر می‌نوشت.
            $balanceBefore = $this->walletModel->getBalanceForUpdate($userId, $currency);

            if ($shouldCreditUser) {
                $this->walletModel->updateBalance($userId, $absoluteAmount, $currency);
                $debitAccount = 'reversal_settlement';
                $creditAccount = "wallet:{$userId}";
            } else {
                $negativeAmount = bcmul($absoluteAmount, '-1', 8);
                $this->walletModel->updateBalance($userId, $negativeAmount, $currency);
                $debitAccount = "wallet:{$userId}";
                $creditAccount = 'reversal_settlement';
            }

            $balanceAfter = $this->walletModel->getBalanceForUpdate($userId, $currency);

            $reversalTransaction = $this->transactionModel->createTransaction([
                'user_id'            => $userId,
                'type'               => 'reversal',
                'currency'           => $currency,
                'amount'             => ($shouldCreditUser ? $absoluteAmount : bcmul($absoluteAmount, '-1', 8)),
                'balance_before'     => $balanceBefore,
                'balance_after'      => $balanceAfter,
                'status'             => 'completed',
                'description'        => $reason ?: "بازگشت تراکنش {$transactionId}",
                'ref_id'             => $transactionId,
                'ref_type'           => 'transaction_reversal',
                'ip_address'         => function_exists('get_client_ip') ? get_client_ip() : '127.0.0.1',
                // FIX-M28-02 (یافتهٔ موازی M28): فالبک ثابت 'system_reversal' برای همهٔ
                // کاربران یک اثرانگشت مشترک می‌ساخت (خوشهٔ sybil کاذب در getDeviceSharing)
                // — نشانگر per-user شد؛ مسیر اصلی همان generate_device_fingerprint است.
                'device_fingerprint' => function_exists('generate_device_fingerprint') ? generate_device_fingerprint() : ('system_reversal_' . $userId),
                'metadata'           => json_encode([
                    'original_transaction_id' => $transactionId,
                    'admin_id' => $adminId,
                    'reason' => $reason,
                ], JSON_UNESCAPED_UNICODE),
            ]);

            // H-3 FIX: createTransaction می‌تواند null برگرداند (شکست persist بدون exception).
            // بدون این گارد، موجودی کیف پول تغییر می‌کرد ولی ردیف تراکنشِ reversal ساخته
            // نمی‌شد و لجر با transaction_id='unknown' ثبت می‌شد — یعنی پول از دفتر کل
            // جابه‌جا می‌شد بدون هیچ ردیف تراکنشِ قابل ردیابی.
            // الگوی همان فایل در releaseLockedFunds (S4-M1): شکستِ ثبت → استثنا →
            // rollback در catch پایین، کل reversal (موجودی + لجر) را برمی‌گرداند.
            if (!$reversalTransaction || empty($reversalTransaction->transaction_id)) {
                throw new \Core\Exceptions\ApplicationException('ثبت تراکنش بازگشت ناموفق بود؛ عملیات reversal بدون ردیف تراکنش رد شد');
            }

            $this->ledgerService->recordDoubleEntry(
                $reversalTransaction->transaction_id,
                $debitAccount,
                $creditAccount,
                $absoluteAmount,
                $currency,
                $reason ?: "بازگشت تراکنش {$transactionId}",
                ['original_transaction_id' => $transactionId]
            );

            // وضعیت completed -> reversed پیش‌تر توسط claimForReversal() به‌صورت اتمیک ثبت شده است.
            if ($startedTransaction) $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('wallet.mutation.error', ['file' => __FILE__, 'line' => __LINE__, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation'      => 'reverseTransaction',
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
            ]);
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollback();
            throw $e;
        }
    }

    /**
     * FIX-M12-01 (گزارش ماژول ۱۲): برگشت اتمیک «هر دو leg» انتقال P2P.
     *
     * قرارداد:
     *  - هر دو leg باید completed و از طریق کلید مشتق‌شده (:recv) قابل resolve باشند؛
     *    در غیر این صورت fail-closed (برگشت نصفه هرگز مجاز نیست).
     *  - claim اتمیک (CAS completed→reversed) روی هر دو leg داخل یک تراکنش؛
     *    شکست claim دوم ⇒ rollback کل (شامل claim اول) — retry/ت concurrency اثر مضاعف ندارد.
     *  - effect: گیرنده debit و فرستنده credit (پول برمی‌گردد به مبدأ)؛
     *    فقط «یک» journal دوبل جدید (debit wallet:{B} / credit wallet:{A}) با ارجاع
     *    به هر دو leg ثبت می‌شود — journal دوم برای recipient ساخته نمی‌شود (double-entry
     *    اصلی متوازن است و journal تکراری اثر دوبل می‌ساخت).
     *  - دو ردیف reversal تراکنش (آینهٔ pair) برای تاریخچهٔ هر دو کاربر ساخته می‌شود.
     */
    private function reverseTransferPair(\stdClass $transaction, ?int $adminId, string $reason): bool
    {
        $transactionId = (string)($transaction->transaction_id ?? '');
        $meta = json_decode((string)($transaction->metadata ?? '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $key = (string)($transaction->idempotency_key ?? '');

        // resolve جهت leg جاری + کلید خواهر (قرارداد processTransfer: sender=K، recipient=K:recv)
        if (array_key_exists('to_user_id', $meta)) {
            $senderLeg = $transaction;
            $senderKey = $key;
            $recipientKey = $key !== '' ? $key . ':recv' : '';
        } elseif (array_key_exists('from_user_id', $meta)) {
            $senderLeg = null;
            $recipientKey = $key;
            $senderKey = ($key !== '' && str_ends_with($key, ':recv')) ? substr($key, 0, -5) : '';
        } else {
            // انتقال قدیمی/بدون linkage — برگشتِ pair قابل resolve نیست ⇒ fail-closed
            $this->logger->warning('wallet.reversal.transfer_pair_unresolvable', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'has_key'        => $key !== '',
            ]);
            return false;
        }

        if ($senderKey === '' || $recipientKey === '') {
            $this->logger->warning('wallet.reversal.transfer_pair_unresolvable', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'reason'         => 'missing_idempotency_key',
            ]);
            return false;
        }

        $recipientLeg = $this->transactionModel->findByExactIdempotencyKey($recipientKey);
        if ($senderLeg === null) {
            $senderLeg = $this->transactionModel->findByExactIdempotencyKey($senderKey);
        }
        if (!$recipientLeg || empty($recipientLeg->transaction_id)) {
            $this->logger->warning('wallet.reversal.transfer_sibling_missing', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'missing'        => 'recipient_leg',
            ]);
            return false;
        }
        if (!$senderLeg || empty($senderLeg->transaction_id)) {
            $this->logger->warning('wallet.reversal.transfer_sibling_missing', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'missing'        => 'sender_leg',
            ]);
            return false;
        }

        $senderTx = $senderLeg;
        $recipientTx = $recipientLeg;
        if ((string)$senderTx->status !== 'completed' || (string)$recipientTx->status !== 'completed') {
            // یکی از legها دیگر completed نیست — وضعیت جفت برای برگشتِ کامل معتبر نیست
            $this->logger->warning('wallet.reversal.transfer_pair_not_completed', [
                'transaction_id' => $transactionId,
                'sender_status'  => $senderTx->status ?? null,
                'recipient_status' => $recipientTx->status ?? null,
                'admin_id'       => $adminId,
            ]);
            return false;
        }

        $currency = strtolower((string)($senderTx->currency ?? 'irt'));
        // مبلغ جفت: قدرمطلق leg فرستنده (منفی) — هر دو leg باید هم‌مقدار باشند
        $pairAmount = ltrim((string)$senderTx->amount, '-');
        if (bccomp(ltrim((string)$recipientTx->amount, '-'), $pairAmount, 8) !== 0) {
            $this->logger->warning('wallet.reversal.transfer_pair_amount_mismatch', [
                'transaction_id' => $transactionId,
                'sender_amount'  => (string)$senderTx->amount,
                'recipient_amount' => (string)$recipientTx->amount,
                'admin_id'       => $adminId,
            ]);
            return false;
        }

        $senderUserId = (int)$senderTx->user_id;
        $recipientUserId = (int)$recipientTx->user_id;
        $senderTxId = (string)$senderTx->transaction_id;
        $recipientTxId = (string)$recipientTx->transaction_id;

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) $this->db->beginTransaction();

            // CAS هر دو leg داخل یک تراکنش — اگر leg دوم claim نشود، claim اول هم rollback می‌شود
            if (!$this->transactionModel->claimForReversal($senderTxId, $senderUserId, $adminId)) {
                if ($startedTransaction && $this->db->inTransaction()) $this->db->rollback();
                $this->logger->warning('wallet.reversal.transfer_claim_lost', [
                    'transaction_id' => $senderTxId, 'admin_id' => $adminId,
                ]);
                return false;
            }
            if (!$this->transactionModel->claimForReversal($recipientTxId, $recipientUserId, $adminId)) {
                if ($startedTransaction && $this->db->inTransaction()) $this->db->rollback();
                $this->logger->warning('wallet.reversal.transfer_claim_lost', [
                    'transaction_id' => $recipientTxId, 'admin_id' => $adminId,
                ]);
                return false;
            }

            // effect معکوس جفت: گیرنده debit، فرستنده credit — با snapshot قفل‌شده
            $recipientBalanceBefore = $this->walletModel->getBalanceForUpdate($recipientUserId, $currency);
            if (!$this->walletModel->updateBalance($recipientUserId, bcmul($pairAmount, '-1', 8), $currency)) {
                throw new \Core\Exceptions\ApplicationException('کسر موجودی گیرنده در برگشت انتقال ناموفق بود');
            }
            $recipientBalanceAfter = $this->walletModel->getBalanceForUpdate($recipientUserId, $currency);

            $senderBalanceBefore = $this->walletModel->getBalanceForUpdate($senderUserId, $currency);
            if (!$this->walletModel->updateBalance($senderUserId, $pairAmount, $currency)) {
                throw new \Core\Exceptions\ApplicationException('بازگردانی موجودی فرستنده در برگشت انتقال ناموفق بود');
            }
            $senderBalanceAfter = $this->walletModel->getBalanceForUpdate($senderUserId, $currency);

            $ipAddress = function_exists('get_client_ip') ? get_client_ip() : '127.0.0.1';
            $pairMeta = function (string $originId, string $otherId) use ($adminId, $reason): string {
                $encoded = json_encode([
                    'original_transaction_id' => $originId,
                    'pair_transaction_id'     => $otherId,
                    'reversal_kind'           => 'transfer_pair',
                    'admin_id'                => $adminId,
                    'reason'                  => $reason,
                ], JSON_UNESCAPED_UNICODE);
                // FIX-PSTAN: json_encode می‌تواند false بدهد؛ قرارداد string با fallback حفظ می‌شود
                return $encoded === false ? '{}' : $encoded;
            };

            // دو ردیف reversal (آینهٔ pair) برای تاریخچهٔ هر دو کاربر
            $senderReversal = $this->transactionModel->createTransaction([
                'user_id' => $senderUserId, 'type' => 'reversal', 'currency' => $currency,
                'amount' => $pairAmount,
                'balance_before' => $senderBalanceBefore, 'balance_after' => $senderBalanceAfter,
                'status' => 'completed',
                'description' => $reason ?: "بازگشت انتقال {$recipientTxId}",
                'ref_id' => $senderTxId, 'ref_type' => 'transaction_reversal',
                // FIX-M28-02 (یافتهٔ موازی M28): نشانگر ثابت مشترک → per-user؛ وگرنه هر
                // دو طرفِ هر برگشت انتقال + همهٔ برگشت‌های سیستم یک «دستگاه» واحد دیده
                // می‌شدند و sybil (+85) کل گروه را می‌بست.
                'ip_address' => $ipAddress, 'device_fingerprint' => 'system_reversal_' . $senderUserId,
                'metadata' => $pairMeta($senderTxId, $recipientTxId),
            ]);
            $recipientReversal = $this->transactionModel->createTransaction([
                'user_id' => $recipientUserId, 'type' => 'reversal', 'currency' => $currency,
                'amount' => bcmul($pairAmount, '-1', 8),
                'balance_before' => $recipientBalanceBefore, 'balance_after' => $recipientBalanceAfter,
                'status' => 'completed',
                'description' => $reason ?: "بازگشت انتقال {$senderTxId}",
                'ref_id' => $recipientTxId, 'ref_type' => 'transaction_reversal',
                'ip_address' => $ipAddress, 'device_fingerprint' => 'system_reversal_' . $recipientUserId,
                'metadata' => $pairMeta($recipientTxId, $senderTxId),
            ]);
            if (!$senderReversal || empty($senderReversal->transaction_id) || !$recipientReversal || empty($recipientReversal->transaction_id)) {
                throw new \Core\Exceptions\ApplicationException('ثبت ردیف‌های برگشت انتقال ناموفق بود؛ کل pair reversal rollback می‌شود');
            }

            // فقط «یک» journal دوبل برای کل pair (ارجاع به هر دو leg)
            $this->ledgerService->recordDoubleEntry(
                $senderReversal->transaction_id,
                "wallet:{$recipientUserId}",
                "wallet:{$senderUserId}",
                $pairAmount,
                $currency,
                $reason ?: "برگشت اتمیک انتقال {$senderTxId} ← {$recipientTxId}",
                [
                    'sender_transaction_id' => $senderTxId,
                    'recipient_transaction_id' => $recipientTxId,
                    'recipient_reversal_transaction_id' => $recipientReversal->transaction_id,
                ]
            );

            if ($startedTransaction) $this->db->commit();

            $this->logger->info('wallet.reversal.transfer_pair_completed', [
                'sender_transaction_id' => $senderTxId,
                'recipient_transaction_id' => $recipientTxId,
                'amount' => $pairAmount,
                'currency' => $currency,
                'admin_id' => $adminId,
            ]);
            return true;
        } catch (\Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollback();
            $this->logger->warning('wallet.reversal.transfer_pair_failed', [
                'transaction_id' => $transactionId,
                'admin_id'       => $adminId,
                'error'          => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $senderUserId, [ // FIX-PSTAN: ?? مرده بود — متغیر پیش از try مقداردهی شده
                'operation' => 'reverseTransferPair',
                'transaction_id' => $transactionId,
            ]);
            return false;
        }
    }
}
