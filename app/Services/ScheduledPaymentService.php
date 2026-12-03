<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\WalletServiceInterface;
use App\Services\Wallet\WalletMutationService;
use Core\Database;
use App\Models\ScheduledPayment;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Contracts\LoggerInterface;

class ScheduledPaymentService
{



    private \App\Services\Shared\IdempotencyService $idempotencyService;

    private \Core\TransactionWrapper $transactionWrapper;
    private \App\Contracts\LoggerInterface $logger;
    private ScheduledPayment $scheduledPaymentModel;
    private WalletServiceInterface $walletService;
    private ReconciliationService $reconciliationService;
    private ?\App\Contracts\ValidatorFactoryInterface $validatorFactory;
    private ?WalletMutationService $walletMutationService;
    public function __construct(
        \Core\TransactionWrapper $transactionWrapper,
        \App\Contracts\LoggerInterface $logger,
        ScheduledPayment $scheduledPaymentModel,
        WalletServiceInterface $walletService,
        ReconciliationService $reconciliationService,
        \App\Contracts\ValidatorFactoryInterface $validatorFactory,
        \App\Services\Shared\IdempotencyService $idempotencyService,
        ?WalletMutationService $walletMutationService = null
    ) {        $this->transactionWrapper = $transactionWrapper;
        $this->logger = $logger;
        $this->scheduledPaymentModel = $scheduledPaymentModel;
        $this->walletService = $walletService;
        $this->reconciliationService = $reconciliationService;

        
        $this->validatorFactory = $validatorFactory;
        $this->idempotencyService = $idempotencyService;
        $this->walletMutationService = $walletMutationService;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createSchedule(array $data): ?object
    {
        if ($this->validatorFactory === null) {
            return null;
        }
        $validator = $this->validatorFactory->make($data, [
            'user_id' => 'required|integer|min:1',
            'amount' => 'required|numeric|min:1',
            'next_run_at' => 'required|date'
        ]);

        if ($validator->fails()) {
            return null;
        }

        $userId = int_value($data['user_id'] ?? 0);
        
        // Ensure idempotency for creating schedules
        $explicitKeyRaw = $data['idempotency_key'] ?? null;
        // X159: ایجاد زمان‌بندی «دستور تکرارپذیر» است — دو زمان‌بندی هم‌مبلغ با تاریخ
        // اجرای یکسان مشروع است. کلید خالی/ناموجود کلاینت نباید به کلید payload قطعی
        // برخورد کند (بازپخش پاسخ create قبلی)؛ fallback در هر تلاش یکتاست.
        $explicitKey = (is_string($explicitKeyRaw) && trim($explicitKeyRaw) !== '')
            ? $explicitKeyRaw
            : 'sched_create_' . $userId . '_' . uniqid('', true);

        return $this->idempotencyService->executeWithTransaction(
            'scheduled_payment.create',
            $userId,
            $data,
            function() use ($data) {
                return $this->scheduledPaymentModel->createSchedule($data);
            },
            $explicitKey
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function processDuePayments(int $limit = 50): array
    {
        $processed = 0;
        $failed = 0;
        $details = [];

        // P2-1 FIX (P2 queue — subbatch-2 audit): تراکنش سراسری بیرونی حذف شد —
        // قبلاً کل حلقه داخل یک tx فعال بود و:
        //  (۱) runWithRetry داخلیِ هر پرداخت «توهم تراکنش» بود (TransactionWrapper
        //      داخل tx فعال، beginTransaction را no-op می‌کند — بدون savepoint)،
        //  (۲) قفل FOR UPDATE کیف پولِ اولین کاربر تا پایان «همهٔ» پرداخت‌ها
        //      نگه داشته می‌شد (زنجیرهٔ قفل بین‌کاربری/DoS کرون).
        // اکنون هر پرداخت واحدِ اتمیک خودش است (tx کوتاه + قفل کوتاه).

        $due = $this->scheduledPaymentModel->getDuePayments($limit);
        if (empty($due)) {
            return ['processed' => 0, 'failed' => 0, 'details' => []];
        }

        // ✅ N+1 FIX: یک query برای پیدا کردن wallet‌های frozen قبل از loop
        // (tx کوتاهِ خواندنی — بدون نگه‌داشتن قفل حین پردازش)
        $dueUserIds   = array_unique(array_map(fn($p) => (int)$p->user_id, $due));
        $placeholders = implode(',', array_fill(0, count($dueUserIds), '?'));
        $frozenRows   = $this->getTransactionWrapper()->run(fn($db) => $db->fetchAll(
            "SELECT user_id FROM wallets WHERE user_id IN ({$placeholders}) AND is_frozen = 1",
            $dueUserIds
        )) ?: [];
        $frozenSet = array_flip(array_column($frozenRows, 'user_id'));
        // ──────────────────────────────────────────────────────────

        foreach ($due as $payment) {
                // R34 FIX (paused dead-end): وضعیت ردیف از SELECT * می‌آید
                $isPaused = ((string)($payment->status ?? 'active') === 'paused');

                // R34 FIX (paused dead-end): پرداختِ paused با کیفِ «هنوز» فروزن →
                // بدون تراکنش و بدون شمارش failed رد شو. شمرده‌نشدن عمدی است تا حلقهٔ
                // drain کرنل (while ($p+$f) >= $limit) روی ردیف‌های بدون‌پیشرفت نچرخد؛
                // اسکن روزانهٔ بعدی دوباره همین بررسی را انجام می‌دهد (خود-درمانی تنبل).
                if ($isPaused && isset($frozenSet[(int)$payment->user_id])) {
                    $details[] = ['id' => $payment->id, 'status' => 'paused', 'reason' => 'wallet_still_frozen'];
                    continue;
                }

                try {
                    $this->getTransactionWrapper()->runWithRetry(function($db) use ($payment, $frozenSet, $isPaused, &$processed, &$failed, &$details) {
                        // FIX-R36-W3 (F-A1-06): claim اتمیک اسلات سررسید — حلقهٔ دفاع-در-عمق.
                        // SKIP LOCKED در getDuePayments بیرون از tx است (autocommit ⇒ قفل فوری
                        // آزاد می‌شود) و گارد ورکر-موازی‌اش بی‌اثر بود؛ اکنون نخستین statement
                        // داخل tx هر پرداخت، اسلات (id + next_run_at عیناً از snapshot) را با
                        // SELECT ... FOR UPDATE claim می‌کند: اگر ورکر موازی همین اسلات را
                        // پردازش/جلو بزند، خوانِ قفل‌دار پس از commit او مِچ نمی‌شود و بدون
                        // کسر و بدون شمارش رد می‌شویم (هم‌الگوی resume_race_lost). با rollback
                        // پرداخت، قفل claim هم آزاد می‌شود؛ ضد-دوبار-کسرِ اصلی همان کلید
                        // idempotency قطعی است.
                        if (!$this->scheduledPaymentModel->claimDueSlot((int)$payment->id, (string)$payment->next_run_at)) {
                            $details[] = ['id' => $payment->id, 'status' => 'skipped', 'reason' => 'due_slot_claim_lost'];
                            return;
                        }

                        // بررسی از map — بدون query اضافه
                        if (isset($frozenSet[(int)$payment->user_id])) {
                            $this->scheduledPaymentModel->updateStatus((int)$payment->id, 'paused');

                            // R34: اعلان پاز (الگوی SP-03) — قبلاً پازِ فریز کاملاً بی‌صدا بود.
                            // try/catch تا شکستِ اعلان، پازِ پرداخت را به failed تبدیل نکند
                            // (هم‌الگوی اعلان بیرونیِ SP-03 که Throwable را قورت می‌دهد).
                            try {
                                $db->query("INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES (?, ?, ?, ?, 'high', NOW())", [
                                    (int)$payment->user_id,
                                    'scheduled_payment_paused',
                                    'توقف موقت پرداخت زمان‌بندی‌شده',
                                    'به دلیل مسدود بودن موقت کیف پول شما، پرداخت زمان‌بندی‌شده متوقف شد. پس از رفع مسدودیت به‌صورت خودکار ادامه می‌یابد.'
                                ]);
                            } catch (\Throwable $pauseNotifyEx) {
                                $this->logger->warning('scheduled_payment.pause_notify_failed', [
                                    'payment_id' => $payment->id,
                                    'error'      => $pauseNotifyEx->getMessage(),
                                ]);
                            }

                            $details[] = ['id' => $payment->id, 'status' => 'paused', 'reason' => 'wallet_frozen'];
                            $failed++;
                            return;
                        }

                        // R34 FIX (paused dead-end — self-heal): پرداختِ paused با کیفِ سالم —
                        // همین‌جا بیدار می‌شود. CAS: فقط اگر هنوز paused باشد (لغو/تکمیل هم‌زمان
                        // ⇒ rowCount=0 ⇒ بدون هیچ کسری رد می‌شود). خودِ CAS داخل همین tx است؛
                        // اگر کسر/تسویه بعدی rollback شود، resume هم rollback و ردیف paused می‌ماند.
                        if ($isPaused) {
                            if (!$this->scheduledPaymentModel->resumePaused((int)$payment->id)) {
                                $details[] = ['id' => $payment->id, 'status' => 'skipped', 'reason' => 'resume_race_lost'];
                                return;
                            }

                            // اعلان resume (الگوی SP-03) — شکستِ اعلان نباید resume/کسر را
                            // rollback کند (وگرنه پرداخت برای همیشه روی همان سررسید گیر می‌کند).
                            try {
                                $db->query("INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES (?, ?, ?, ?, 'normal', NOW())", [
                                    (int)$payment->user_id,
                                    'scheduled_payment_resumed',
                                    'ادامهٔ پرداخت زمان‌بندی‌شده',
                                    'مسدودیت کیف پول شما رفع شد و پرداخت زمان‌بندی‌شدهٔ شما دوباره فعال شد؛ اجرای این سررسید طبق برنامه ادامه می‌یابد.'
                                ]);
                            } catch (\Throwable $resumeNotifyEx) {
                                $this->logger->warning('scheduled_payment.resume_notify_failed', [
                                    'payment_id' => $payment->id,
                                    'error'      => $resumeNotifyEx->getMessage(),
                                ]);
                            }
                        }

                        // 🔐 M-28 FIX: reject unknown scheduling frequencies BEFORE charging so an
                        // invalid value can never charge the user and then loop forever on an
                        // unadvanced next_run_at. Fail-fast and mark the payment failed.
                        $freq = strtolower((string)$payment->frequency);
                        if (!in_array($freq, ['daily', 'weekly', 'monthly', 'one_time', 'once'], true)) {
                            $this->scheduledPaymentModel->updateStatus((int)$payment->id, 'failed');
                            $details[] = ['id' => $payment->id, 'status' => 'failed', 'reason' => 'invalid_frequency'];
                            $failed++;
                            return;
                        }

                        // 🔒 FIX 8-c (M — lock-order inversion): قفل روی ردیف کیف پول اینجا
                        // حذف شد. ترتیب قبلی «DB row lock → Redis lock» بود (برخلاف الگوی
                        // غالب کدبیس در WalletMutationService/IdempotencyService::executeWithLock:
                        // «اول قفل توزیع‌شده Redis، بعد تراکنش/قفل ردیف»). نتیجهٔ inversion:
                        // این حلقه با FOR UPDATE منتظر Redis lock کاربر می‌ماند (تا ۱۰ ثانیه
                        // lockWaitTimeout) در حالی که مسیرهای دیگر با Redis در دست، منتظر همان
                        // قفل ردیف بودند → stall متقابل. اکنون اولین قفل واقعیِ کیف، Redis lock
                        // درون withdraw() است و processWithdraw خودش زیر همان قفل
                        // findByUserIdForUpdate + lockBalance (fail-closed موجودی ناکافی) را
                        // انجام می‌دهد؛ پس حذف این FOR UPDATE هیچ گارد TOCTOU را از بین نمی‌برد.
                        if (!$this->walletService->hasBalance((int)$payment->user_id, (string)$payment->amount, $payment->currency)) {
                            $this->scheduledPaymentModel->updateStatus((int)$payment->id, 'failed');

                            // Sending official Failure Notification (SP-03 🆕)
                            $db->query("INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES (?, ?, ?, ?, 'high', NOW())", [
                                (int)$payment->user_id,
                                'scheduled_payment_failed',
                                'شکست در کسر پرداخت زمان‌بندی‌شده',
                                'موجودی کیف پول شما برای اجرای پرداخت زمان‌بندی‌شده کافی نبود.'
                            ]);

                            $details[] = ['id' => $payment->id, 'status' => 'failed', 'reason' => 'insufficient_funds'];
                            $failed++;
                            return;
                        }

                        assert_fraud_allowed((int)$payment->user_id, 'scheduled_payment', ['amount' => $payment->amount]);
                        $txId = $this->walletService->withdraw(
                            (int)$payment->user_id,
                            (string)$payment->amount,
                            $payment->currency,
                            [
                                'type' => 'scheduled_payment',
                                'description' => $payment->description ?? 'Scheduled payment charge',
                                'scheduled_payment_id' => $payment->id,
                                'idempotency_key' => hash('sha256', 'sched_payment|' . $payment->id . '|' . $payment->next_run_at)
                            ]
                        );

                        if (!is_array($txId)) {
                            throw new \RuntimeException('Failed to execute atomic wallet withdrawal: Unknown error');
                        }
                        $transactionId = $txId['transaction_id'] ?? null;
                        if (empty($txId['success']) || !is_scalar($transactionId) || empty($transactionId)) {
                            throw new \RuntimeException('Failed to execute atomic wallet withdrawal: ' . ($txId['message'] ?? 'Unknown error'));
                        }

                        // 🔐 FIX-R18-M1: processWithdraw فقط یک hold ساخته است
                        // (balance → locked_reserve + transactions.status='pending'). تا پیش از این
                        // فیکس هیچ consumer ای برای type='scheduled_payment' وجود نداشت و پول
                        // برای همیشه در locked_reserve حبس می‌شد (Black-hole). اکنون در همان
                        // تراکنشِ هر پرداخت، hold از طریق primitiveهای رسمیِ WalletMutationService
                        // تسویه می‌شود (locked_reserve → حساب تسویهٔ پلتفرم با ردیف دفتر کل
                        // دوطرفه) و وضعیت hold با CAS به completed می‌رود. شکستِ تسویه = کل
                        // تراکنش rollback (hold هرگز persist نمی‌شود) → catch بیرونی پرداخت را
                        // failed علامت می‌زند؛ locked_reserve صامت باقی نمی‌ماند.
                        $this->settleScheduledPaymentHold(
                            (int)$payment->user_id,
                            (string)$payment->amount,
                            (string)$payment->currency,
                            (int)$payment->id,
                            (string)$transactionId,
                            (string)$payment->next_run_at
                        );

                        $nextRun = $this->calculateNextRun((string)$payment->frequency, (string)$payment->next_run_at);
                        $frequency = strtolower((string)$payment->frequency);
                        $status = in_array($frequency, ['one_time', 'once'], true) ? 'completed' : 'active';
                        $this->scheduledPaymentModel->updateNextRun((int)$payment->id, $nextRun, $status);

                        // ✅ **تطبیق scheduled payment با wallet و ledger**
                        // تأیید: آیا scheduled payment واقعاً از wallet کاهش پیدا کرد؟
                        try {
                            $reconciliation = $this->reconciliationService->verifyConsistency(
                                (int)$payment->user_id,
                                (string)$payment->currency
                            );

                            if (!$reconciliation['valid']) {
                                $this->logger->warning('scheduled_payment.reconciliation_failed', [
                                    'payment_id' => $payment->id,
                                    'user_id' => $payment->user_id,
                                    'amount' => $payment->amount,
                                    'message' => $reconciliation['message'],
                                ]);
                            }
                        } catch (\Throwable $reconcileEx) {
                            $this->logger->error('scheduled_payment.reconciliation_exception', [
                                'payment_id' => $payment->id,
                                'error' => $reconcileEx->getMessage()
                            ]);
                        }

                        $processed++;
                        $details[] = ['id' => $payment->id, 'status' => $status];
                    });
                } catch (\Exception $e) {
                    $reason = $e->getMessage();
                    // FIX-M12-18 (گزارش ماژول ۱۲): snapshot اسلاتِ claimed — CAS ثبتِ
                    // failure به آن قید می‌شود تا rollbackِ A + claim/commitِ B دیگر
                    // توسط A بازنویسی نشود (نقض مالکیت state).
                    $claimedSlotNextRunAt = (string)$payment->next_run_at;

                    // FIX-R36-W2 (F-A1-03): تفکیک خطای گذرا از ردِ قطعی. تا پیش از این فیکس
                    // «هر» استثنا — از جمله قفل توزیع‌شده/بن‌بست DB/لغزش زیرساخت که
                    // runWithRetry خودش ۳ بار رویشان تلاش کرده — پرداختِ زمان‌بندی‌شده را
                    // قطعی failed می‌کرد؛ ردیف failed هرگز دوباره انتخاب نمی‌شود و هیچ مسیر
                    // بازگشتی/ادمینی هم ندارد ⇒ یک لغزش گذرا، تعهد تکرارشوندهٔ کاربر را برای
                    // همیشه خاموش می‌کرد (مسیر آنلاین همین تفکیک را با FIX-C2/R34 دارد).
                    // اکنون خطای گذرا: ردیف و status دست‌نخورده می‌ماند، فقط next_run_at با
                    // backoff محدود جلو می‌رود و شمارندهٔ تلاش در metadata ثبت می‌شود؛ رد
                    // قطعی فقط برای خطای قطعی یا پس از اتمام بودجهٔ تلاش (۳ تلاش).
                    // taxonomy = هم‌تراز قرارداد موجود IdempotencyKey::isRetryableException
                    // (core/IdempotencyKey.php:546): TransientException/PDOException/
                    // RateLimitedFailure/ProviderUnavailable گذرا؛ BusinessException (شامل
                    // InsufficientBalance و گارد تقلب) قطعی؛ پیش‌فرض قطعی (fail-closed).
                    $budgetExhausted = false;
                    if ($this->isTransientProcessingError($e)) {
                        $retry = $this->scheduleTransientRetry((int)$payment->id, $e);

                        if ($retry['outcome'] === 'retry_scheduled') {
                            $retryAttempt = $retry['attempt'];
                            $retryNextRun = $retry['next_run_at'];
                            $details[] = ['id' => $payment->id, 'status' => 'retry_scheduled', 'reason' => 'transient_error', 'attempt' => $retryAttempt];
                            // شمرده‌شدن عمدی به‌عنوان پیشرفت batch: next_run_at از پنجرهٔ due
                            // خارج شده ⇒ چرخهٔ drain کرنل (Kernel:704-724) نمی‌چرخد.
                            $failed++;
                            $this->logger->warning('scheduled_payment.process.transient_retry', [
                                'payment_id'  => $payment->id,
                                'user_id'     => $payment->user_id,
                                'attempt'     => $retryAttempt,
                                'budget'      => self::TRANSIENT_RETRY_BUDGET,
                                'next_run_at' => $retryNextRun,
                                'error'       => $e->getMessage(),
                            ]);
                            continue;
                        }

                        if ($retry['outcome'] === 'untracked') {
                            // نوشتن metadata/CAS ناموفق یا ردیف هم‌زمان تغییر وضعیت داده —
                            // fail-safe: ردیف دست‌نخورده می‌ماند (در صورت active ماندن، اسکن
                            // بعدی خودش دوباره تلاش می‌کند) و وضعیت قطعی صادر نمی‌شود.
                            $details[] = ['id' => $payment->id, 'status' => 'retry_untracked', 'reason' => 'transient_error'];
                            $failed++;
                            $this->logger->critical('scheduled_payment.process.transient_untracked', [
                                'payment_id' => $payment->id,
                                'user_id'    => $payment->user_id,
                                'error'      => $e->getMessage(),
                                'write_error'=> $retry['error'] ?? null,
                            ]);
                            continue;
                        }

                        // outcome === 'budget_exhausted' → افتادن به مسیر رد قطعیِ استاندارد زیر
                        $reason = 'transient_retry_budget_exhausted';
                        $budgetExhausted = true;
                    }

                    // FIX-M12-18: ثبت failure فقط با CAS — update صفر یعنی اجرای دیگری
                    // همین اسلات را claim/جلو برده؛ state او هرگز به failed بازنویسی نمی‌شود
                    // و اعلان شکست هم برای آن اجرا نمی‌شود (race lost ≠ failure قطعی).
                    $failureRecorded = $this->scheduledPaymentModel->updateStatusWithGuard(
                        (int)$payment->id,
                        'failed',
                        $claimedSlotNextRunAt
                    );
                    if (!$failureRecorded) {
                        $details[] = ['id' => $payment->id, 'status' => 'failure_write_race_lost', 'reason' => $reason];
                        $failed++;
                        $this->logger->warning('scheduled_payment.process.failure_write_race_lost', [
                            'payment_id' => $payment->id,
                            'user_id' => $payment->user_id,
                            'claimed_slot' => $claimedSlotNextRunAt,
                            'error' => $e->getMessage(),
                        ]);
                        continue;
                    }

                    // SP-03: اگر موجودی بین پیش‌چک و اجرای withdraw زیر قفل Redis تمام
                    // شده باشد (InsufficientBalanceException از processWithdraw)، همان
                    // اعلان رسمی شکست کسر، خارج از تراکنشِ rollback‌شده ارسال می‌شود.
                    if ($e instanceof \Core\Exceptions\InsufficientBalanceException) {
                        $reason = 'insufficient_funds';
                        try {
                            $this->getTransactionWrapper()->run(fn($db) => $db->query(
                                "INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES (?, ?, ?, ?, 'high', NOW())",
                                [
                                    (int)$payment->user_id,
                                    'scheduled_payment_failed',
                                    'شکست در کسر پرداخت زمان‌بندی‌شده',
                                    'موجودی کیف پول شما برای اجرای پرداخت زمان‌بندی‌شده کافی نبود.'
                                ]
                            ));
                        } catch (\Throwable $notifyEx) {
                            $this->logger->warning('scheduled_payment.notify_failed', [
                                'payment_id' => $payment->id,
                                'error' => $notifyEx->getMessage(),
                            ]);
                        }
                    } elseif ($budgetExhausted) {
                        // FIX-R36-W2 (F-A1-03): اعلان رسمی پس از اتمام بودجهٔ تلاش‌های گذرا
                        // (هم‌الگوی SP-03، بیرون tx؛ شکست اعلان هرگز مسیر را نمی‌شکند).
                        try {
                            $this->getTransactionWrapper()->run(fn($db) => $db->query(
                                "INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES (?, ?, ?, ?, 'high', NOW())",
                                [
                                    (int)$payment->user_id,
                                    'scheduled_payment_failed',
                                    'توقف پرداخت زمان‌بندی‌شده پس از چند تلاش',
                                    'پرداخت زمان‌بندی‌شدهٔ شما به دلیل خطاهای موقتی سیستم در چند تلاش متوالی اجرا نشد و متوقف شد؛ لطفاً پس از رفع مشکل دوباره آن را فعال کنید.'
                                ]
                            ));
                        } catch (\Throwable $notifyEx) {
                            $this->logger->warning('scheduled_payment.notify_failed', [
                                'payment_id' => $payment->id,
                                'error' => $notifyEx->getMessage(),
                            ]);
                        }
                    }

                    $details[] = ['id' => $payment->id, 'status' => 'failed', 'reason' => $reason];
                    $failed++;
                    $this->logger->error('scheduled_payment.process.failed', [
                        'payment_id' => $payment->id,
                        'user_id' => $payment->user_id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

        return ['processed' => $processed, 'failed' => $failed, 'details' => $details];
    }

    /**
     * تسویهٔ نهایی hold پرداخت زمان‌بندی‌شده — باید داخل همان تراکنشِ پرداخت صدا زده شود.
     *
     * FIX-R18-M1 — تصمیم طراحی: جدول scheduled_payments هیچ ستون payee/beneficiary
     * ندارد (فقط user_id مبدأ، مبلغ، دورهٔ تکرار). یعنی «ذی‌نفعِ» مقصد عملاً تعریف‌نشده
     * است؛ بنابراین طبق قرارداد ممیزی R18، مسیر امنِ حداقلی انتخاب شد:
     *   locked_reserve → platform_revenue (حساب تسویهٔ پلتفرم)
     * با متادیتای کامل (scheduled_payment_id، hold_transaction_id) و لاگ هشدار، تا
     * دفتر کل همیشه متوازن بماند، پول در locked_reserve حبس نشود و مسیر قابل
     * ممیزی/برگشت باشد تا محصول بعداً beneficiary واقعی را تعریف کند.
     *
     * قرارداد شکست: هر استثنایی در تسویه → throw → کل تراکنشِ همان پرداخت
     * (ساخت hold + تسویه) rollback می‌شود؛ یعنی hold یتیم در locked_reserve
     * باقی نمی‌ماند و catch بیرونی پرداخت را failed + اعلان شکست می‌دهد.
     */
    private function settleScheduledPaymentHold(
        int $userId,
        string $amount,
        string $currency,
        int $paymentId,
        string $holdTransactionId,
        string $runKey
    ): void {
        $metadata = [
            'type'                  => 'scheduled_payment_settlement',
            'description'           => 'تسویه hold پرداخت زمان‌بندی‌شده به حساب تسویهٔ پلتفرم',
            // فقط حساب‌های allowlist شدهٔ spendLockedFunds مجازند؛
            // platform_revenue = «حساب تسویهٔ پلتفرم» تا تعریفِ beneficiary.
            'ledger_credit_account' => 'platform_revenue',
            'ref_id'                => (string)$paymentId,
            'ref_type'              => 'scheduled_payment',
            'scheduled_payment_id'  => $paymentId,
            'hold_transaction_id'   => $holdTransactionId,
            'settlement_note'       => 'scheduled_payment_beneficiary_undefined',
            'idempotency_key'       => 'sched_settle_' . hash('sha256', 'sched_settle|' . $paymentId . '|' . $runKey),
        ];

        try {
            if ($this->walletMutationService !== null) {
                // مسیر اصلی: مستقیم روی mutation primitive — همان DB tx بیرونی را به
                // ارث می‌برد و دوباره قفل توزیع‌شدهٔ wallet:mut:{userId} نمی‌گیرد؛
                // گرفتنِ دوبارهٔ آن قفل اینجا دقیقاً همان inversion قفل (row lock → Redis
                // lock) بود که FIX 8-c از این فایل حذف کرد. قفل ردیفِ کیف از
                // processWithdraw هنوز تا commit همین tx در دست ماست.
                $requestId = function_exists('get_request_id') ? get_request_id() : uniqid('req_');
                $ip        = function_exists('get_client_ip') ? get_client_ip() : '127.0.0.1';
                $device    = function_exists('generate_device_fingerprint') ? generate_device_fingerprint() : 'cron';
                $spend     = $this->walletMutationService->spendLockedFunds(
                    $userId,
                    $amount,
                    $currency,
                    $metadata,
                    $requestId,
                    $ip,
                    $device
                );
                if (empty($spend['success'])) {
                    throw new \Core\Exceptions\ApplicationException('تسویه hold پرداخت زمان‌بندی‌شده ناموفق بود');
                }

                // CAS: transactions.status pending → completed. خصمِ locked توسط
                // spendLockedFunds انجام شده است؛ اینجا فقط چرخهٔ حیات hold بسته می‌شود.
                if (!$this->walletMutationService->finalizeLockedSpend($holdTransactionId, $userId)) {
                    throw new \Core\Exceptions\ApplicationException('نهایی‌سازی وضعیت hold پرداخت زمان‌بندی‌شده ناموفق بود');
                }
            } else {
                // مسیر جایگزین (فقط برای ساخت‌های دستی/legacy بدون تزریق mutation service):
                // همان primitive از طریق interface. از نظر پولی معادل است، فقط قفل
                // توزیع‌شده دوباره گرفته می‌شود.
                $spend = $this->walletService->spendLockedFunds($userId, $amount, $currency, $metadata);
                if (empty($spend['success'])) {
                    throw new \Core\Exceptions\ApplicationException('تسویه hold پرداخت زمان‌بندی‌شده ناموفق بود');
                }
                if (!$this->walletService->finalizeLockedSpend($userId, $holdTransactionId)) {
                    throw new \Core\Exceptions\ApplicationException('نهایی‌سازی وضعیت hold پرداخت زمان‌بندی‌شده ناموفق بود');
                }
            }

            // هشدارِ آگاه‌سازی: beneficiary تعریف‌نشده است و وجه به حساب تسویهٔ پلتفرم رفت.
            $this->logger->warning('scheduled_payment.hold_settled_to_platform_revenue', [
                'payment_id'           => $paymentId,
                'user_id'              => $userId,
                'hold_transaction_id'  => $holdTransactionId,
                'amount'               => $amount,
                'currency'             => $currency,
                'settlement_account'   => 'platform_revenue',
                'note'                 => 'scheduled_payments schema has no beneficiary/payee column; settled to platform settlement account pending product decision',
            ]);
        } catch (\Throwable $settleEx) {
            // Guard: تسویهٔ ناموفق هرگز نباید hold صامت در locked_reserve باقی بگذارد.
            // throw از اینجا کل تراکنشِ همان پرداخت را rollback می‌کند (ساخت hold هم
            // برمی‌گردد) و catch بیرونی وضعیت پرداخت را failed می‌زند.
            $this->logger->error('scheduled_payment.settlement_failed', [
                'payment_id'          => $paymentId,
                'user_id'             => $userId,
                'hold_transaction_id' => $holdTransactionId,
                'error'               => $settleEx->getMessage(),
                'note'                => 'per-payment transaction rolled back — hold never persisted',
            ]);
            throw $settleEx;
        }
    }

    private function calculateNextRun(string $frequency, string $currentRun): string
    {
        $current = new \DateTimeImmutable($currentRun);

        return match (strtolower((string)$frequency)) {
            'weekly' => $current->modify('+1 week')->format('Y-m-d H:i:s'),
            'monthly' => $current->modify('+1 month')->format('Y-m-d H:i:s'),
            'daily' => $current->modify('+1 day')->format('Y-m-d H:i:s'),
            'one_time', 'once' => $current->format('Y-m-d H:i:s'),
            // 🔐 M-28 FIX: an unknown frequency previously returned the SAME next_run_at
            // (+0 seconds) while status stayed 'active', so the payment was re-selected every
            // cycle forever. Fail-fast on an unrecognized frequency (defense-in-depth; the
            // caller now validates frequency before charging).
            default => throw new \InvalidArgumentException("frequency نامعتبر برای پرداخت زمان‌بندی‌شده: {$frequency}"),
        };
    }

    /**
     * دریافت نمونه تراکنش لفافه‌بندی شده
     */
    public function getTransactionWrapper(): \Core\TransactionWrapper
    {
        return $this->transactionWrapper;
    }

    // ─── FIX-R36-W2 (F-A1-03): retry گذرای خطاهای زیرساختی ────────────────────

    /** بودجهٔ تلاش‌های گذرا قبل از ردِ قطعی (تعداد تلاش‌های اسکن روزانه). */
    private const TRANSIENT_RETRY_BUDGET = 3;

    /** Backoff دقیقه‌ای بر اساس شمارهٔ تلاش (۱ تا بودجه) — خارج‌کردن ردیف از پنجرهٔ due.
     * @var list<int> */
    private const TRANSIENT_BACKOFF_MINUTES = [10, 30, 60];

    /**
     * FIX-R36-W2 (F-A1-03): آیا این استثنا «گذرا»ست و ارزش تلاش مجدد دارد؟
     * taxonomy عمداً با قرارداد موجود IdempotencyKey::isRetryableException
     * (core/IdempotencyKey.php:546) هم‌تراز است:
     *  - گذرا: TransientException (خرابی قفل توزیع‌شدهٔ IdempotencyService)،
     *    RateLimitedFailure، ProviderUnavailable، PDOException (بن‌بست/lock-wait/
     *    لغزش اتصال؛ بعد از اتمام retry داخلیِ runWithRetry به اینجا می‌رسد) و
     *    RuntimeException با پیام قراردادیِ «Failed to acquire lock»
     *    (DistributedLockService::synchronized — هم‌پیامی که IdempotencyService
     *    آن را به TransientException می‌پیچد یا fallback می‌کند).
     *  - قطعی: BusinessException (موجودی ناکافی، گارد تقلب)، ValidationException،
     *    InvalidArgumentException و هر چیز ناشناخته (fail-closed، هم‌تراز
     *    default=false در isRetryableException — «عملیات مالی دوباره اجرا نشود»).
     */
    private function isTransientProcessingError(\Throwable $e): bool
    {
        if ($e instanceof \Core\Exceptions\TransientException
            || $e instanceof \Core\Exceptions\RateLimitedFailure
            || $e instanceof \Core\Exceptions\ProviderUnavailable
            || $e instanceof \PDOException
        ) {
            return true;
        }

        if ($e instanceof \RuntimeException
            && str_contains($e->getMessage(), 'Failed to acquire lock')
        ) {
            return true;
        }

        return false;
    }

    /**
     * FIX-R36-W2 (F-A1-03): ثبت تلاش گذرا و زمان‌بندی تلاش بعدی.
     *
     * در یک tx کوتاهِ جدا (تراکنشِ پرداخت rollback شده): خواندن تازهٔ metadata با
     * FOR UPDATE + CAS وضعیت (فقط active/paused — ردیفِ لغوشده/پایان‌یافتهٔ
     * هم‌زمان هرگز «دوباره زنده» نمی‌شود)، شمارندهٔ transient_retries +1، ثبت خطا
     * و جلو بردن next_run_at با backoff. ردیف failed/completed نمی‌شود؛ اسکن بعدی
     * (کرون روزانهٔ scheduled_payments) خودش retry را برمی‌دارد. idempotency_key
     * کسر (sched_payment|id|next_run_at) پس از جلو پریدن next_run_at برای تلاشِ
     * بعدی تازه است و تلاشِ قبلی چون rollback شده هیچ ردیفی از خود باقی نگذاشته.
     *
     * @return array{outcome: 'retry_scheduled', attempt: int, next_run_at: string}|array{outcome: 'budget_exhausted', attempt: int}|array{outcome: 'untracked', error: string}
     */
    private function scheduleTransientRetry(int $paymentId, \Throwable $e): array
    {
        try {
            /** @var array{outcome: 'retry_scheduled', attempt: int, next_run_at: string}|array{outcome: 'budget_exhausted', attempt: int}|array{outcome: 'untracked', error: string} $result */
            $result = $this->getTransactionWrapper()->run(function ($db) use ($paymentId, $e) {
                $metadataRaw = $db->fetchColumn(
                    "SELECT metadata FROM scheduled_payments WHERE id = ? AND status IN ('active','paused') FOR UPDATE",
                    [$paymentId]
                );
                // PDO fetchColumn: false = ردیف غایب/واجد شرط نیست (لغو هم‌زمان) —
                // چیزی برای retry نمی‌ماند. NULL (متادیتای خالی) = ردیف واجد شرط با
                // پایهٔ صفرِ تلاش — نباید با «عدم واجد شرایط» اشتباه شود وگرنه بودجهٔ
                // تلاش هرگز ثبت نمی‌شد و retry بی‌کران می‌شد.
                if ($metadataRaw === false) {
                    return ['outcome' => 'untracked', 'error' => 'row_not_eligible_for_retry'];
                }

                $meta = [];
                if (is_string($metadataRaw) && $metadataRaw !== '') {
                    $decoded = json_decode($metadataRaw, true);
                    if (is_array($decoded)) {
                        $meta = $decoded;
                    }
                }
                $attempt = (int)($meta['transient_retries'] ?? 0) + 1;

                if ($attempt > self::TRANSIENT_RETRY_BUDGET) {
                    // بودجه تمام — وضعیت توسط caller به failed قطعی + اعلان می‌رود.
                    return ['outcome' => 'budget_exhausted', 'attempt' => $attempt];
                }

                $meta['transient_retries']    = $attempt;
                $meta['last_transient_error'] = mb_substr($e->getMessage(), 0, 500);
                $meta['last_transient_at']    = date('Y-m-d H:i:s');

                $backoffIndex = min($attempt, count(self::TRANSIENT_BACKOFF_MINUTES)) - 1;
                $minutes      = self::TRANSIENT_BACKOFF_MINUTES[$backoffIndex];
                $nextRun      = date('Y-m-d H:i:s', strtotime('+' . (int)$minutes . ' minutes'));

                $updated = $db->execute(
                    "UPDATE scheduled_payments SET next_run_at = ?, metadata = ?, updated_at = NOW()
                     WHERE id = ? AND status IN ('active','paused')",
                    [$nextRun, json_encode($meta, JSON_UNESCAPED_UNICODE), $paymentId]
                );
                if ($updated <= 0) {
                    return ['outcome' => 'untracked', 'error' => 'retry_cas_lost_concurrent_status_change'];
                }

                return ['outcome' => 'retry_scheduled', 'attempt' => $attempt, 'next_run_at' => $nextRun];
            });
            return $result;
        } catch (\Throwable $writeEx) {
            return ['outcome' => 'untracked', 'error' => mb_substr($writeEx->getMessage(), 0, 300)];
        }
    }
}
