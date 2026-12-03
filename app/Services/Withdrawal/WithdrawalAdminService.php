<?php

declare(strict_types=1);

namespace App\Services\Withdrawal;

use App\Services\SagaOrchestrator;
use App\Contracts\WalletServiceInterface;
use App\Models\Withdrawal;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;
// 🧹 FIX-S18-6B: use NotificationService حذف شد — اعلان‌ها فقط از درِ واحد notification.requested
use Core\Database;
use Core\Container;
use App\Services\OutboxService;
use App\Events\WithdrawalApprovedEvent;

/**
 * WithdrawalAdminService - نسخه اتمیک با الگوی ساگا
 */
class WithdrawalAdminService
{
    public function __construct(
        private Database $db,
        private WalletServiceInterface $wallet,
        private Withdrawal $model,
        private LoggerInterface $logger,
        private AppSettings $appSettings,
        private SagaOrchestrator $sagaOrchestrator,
        private ?OutboxService $outbox = null,
        private ?\App\Domain\Financial\Services\LedgerService $ledgerService = null
    ) {
    }

    /**
     * Centralized toObject (root-cause normalization).
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) {
            /** @var \stdClass $data */
            return $data;
        }
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }

    /** @return array<string, mixed> */
    public function adminApprove(int $withdrawalId, int $adminId, ?string $paymentReference = null): array
    {
        try {
            $this->db->beginTransaction();
            $withdrawal = $this->model->lockForUpdate($withdrawalId);
            if (!$withdrawal || (string)$withdrawal->status !== 'pending') {
                $this->db->rollback();
                return ['success' => false, 'message' => 'درخواست نامعتبر'];
            }

            // 🛡️ FIX #8f (P2) — Separation of Duties: ادمین نمی‌تواند برداشت خودش را
            // تأیید کند (روی مسیر وب و CLI هر دو اعمال می‌شود).
            if ((int)$withdrawal->user_id === $adminId) {
                $this->db->rollback();
                $this->logger->error('withdrawal.approve.self_approval_blocked', [
                    'withdrawal_id' => $withdrawalId,
                    'admin_id'      => $adminId,
                ]);
                return ['success' => false, 'message' => 'تأیید برداشت خودت به‌عنوان ادمین مجاز نیست؛ ادمین دیگری آن را بررسی کند'];
            }

            // 🛡️ FIX #2 (P1): برداشت رمزارز بدون مقصدِ ثبت‌شده قابل تأیید نیست — پول از
            // کیف خارج می‌شد در حالی که سیستم نمی‌دانست به کجا باید ارسال شود.
            // 🛡️ FIX-CH19: تأیید ادمین هم از validator کانونی شبکه‌ای عبور می‌کند —
            // قبلاً فقط خالی‌نبودن چک می‌شد و آدرس ناسازگار تا پرداخت خارجی پیش می‌رفت.
            $isCrypto = strtolower((string)$withdrawal->currency) === 'usdt';
            $storedAddress = trim(str_value($withdrawal->wallet_address ?? ''));
            if ($isCrypto) {
                if ($storedAddress === '') {
                    $this->db->rollback();
                    return ['success' => false, 'message' => 'این برداشت رمزارز مقصد (آدرس کیف پول) ثبت‌شده ندارد؛ درخواست را رد کنید تا مبلغ به کاربر برگردد'];
                }
                $storedNetwork = strtoupper(trim(str_value($withdrawal->crypto_network ?? '')));
                try {
                    \App\Support\CryptoAddressValidator::assertValid($storedNetwork, $storedAddress);
                } catch (\Throwable $addrError) {
                    $this->db->rollback();
                    return ['success' => false, 'message' => 'آدرس ثبت‌شده با شبکهٔ برداشت سازگار نیست: ' . str_value($addrError->getMessage())];
                }
            }

            // 🛡️ RE-REVIEW FIX (#8e UX): با UNIQUE شدن tracking_code، شمارهٔ پیگیریِ
            // تکراری باید پیام گویا بدهد، نه SQLSTATE خام. بررسی قبل از تسویه انجام
            // می‌شود تا هیچ اثر مالی‌ای نگذارد.
            $incomingRef = trim((string)($paymentReference ?? ''));
            if ($incomingRef !== '') {
                $dupOwner = $this->db->fetchColumn(
                    'SELECT id FROM withdrawals WHERE tracking_code = ? AND id <> ? LIMIT 1',
                    [$incomingRef, $withdrawalId]
                );
                if ($dupOwner !== null && $dupOwner !== false) {
                    $this->db->rollback();
                    return ['success' => false, 'message' => 'این شماره پیگیری قبلاً برای برداشت #' . (int)$dupOwner . ' ثبت شده است؛ شمارهٔ پیگیری یکتا وارد کنید'];
                }
            }

            // 🛡️ FIX #7 (P2): کارمزد قبل از تسویهٔ نهایی محاسبه می‌شود تا جدول
            // fee/final_amount با همان تراکنشِ اصلی بنشیند.
            $fee = $this->calculateFee((string)$withdrawal->amount, (string)$withdrawal->currency);
            $finalAmount = bcsub((string)$withdrawal->amount, $fee, 8);
            if (bccomp($finalAmount, '0', 8) < 0) {
                $finalAmount = '0';
            }

            $ok = $this->wallet->completeWithdrawal(
                (int)$withdrawal->user_id,
                (string)$withdrawal->amount,
                (string)$withdrawal->currency,
                (string)$withdrawal->transaction_id
            );
            if (!$ok) {
                throw new \RuntimeException('خطا در تسویه نهایی کیف پول');
            }

            $this->model->updateStatus($withdrawalId, 'completed', null, $adminId);
            $this->db->query(
                "UPDATE withdrawals
                 SET fee = ?, final_amount = ?, tracking_code = COALESCE(NULLIF(tracking_code, ''), ?), updated_at = NOW()
                 WHERE id = ?",
                [$fee, $finalAmount, (string)($paymentReference ?? ''), $withdrawalId]
            );

            // 🛡️ FIX #7 (P2 — Ledger Recording / Issue #13 hardening):
            // ۱) قید دفترکل درآمد کارمزد: برداشت به مبلغ کامل از locked_reserve به
            //    withdrawal_payout منتقل شده؛ سهم کارمزد باید از withdrawal_payout به
            //    platform_revenue برود تا مجموعِ دو طرفِ payout + درآمد = مبلغ برداشت
            //    بماند و ادمین مبلغِ final_amount را واریز کند.
            // ۲) ردیف transactions نوع platform_fee دیگر best-effort نیست — خطای آن
            //    کل تأیید را rollback می‌کند (ناهماهنگی مالی بدتر از شکست عملیات است).
            if (bccomp($fee, '0', 8) > 0) {
                if ($this->ledgerService !== null) {
                    $this->ledgerService->recordDoubleEntry(
                        (string)$withdrawal->transaction_id,
                        'withdrawal_payout',
                        'platform_revenue',
                        $fee,
                        strtolower((string)$withdrawal->currency),
                        'کارمزد برداشت',
                        ['withdrawal_id' => $withdrawalId, 'final_amount' => $finalAmount]
                    );
                }
                try {
                    // 🛡️ FIX #7 (P2-deep): transactions.transaction_id ستونِ NOT NULL بدون
                    // default است — INSERT قبلی آن را نمی‌داد و همیشه بی‌سروصدا fail
                    // می‌شد (خطا catch و بلعیده می‌شد). شناسهٔ قطعیِ platform_fee_wd_{id}
                    // هم یکتاست و هم برای reconciliation قابل ردیابی است.
                    $this->db->query(
                        "INSERT INTO transactions (transaction_id, user_id, amount, currency, type, description, status, ref_id, ref_type, created_at)
                         VALUES (?, ?, ?, ?, 'platform_fee', ?, 'completed', ?, 'withdrawal', NOW())",
                        [
                            'platform_fee_wd_' . $withdrawalId,
                            (int)$withdrawal->user_id,
                            $fee,
                            (string)$withdrawal->currency,
                            "کارمزد پلتفرم برای برداشت #{$withdrawalId}",
                            (string)$withdrawalId,
                        ]
                    );
                } catch (\Throwable $feeErr) {
                    $this->logger->error('withdrawal.approve.fee_ledger_failed', ['withdrawal_id' => $withdrawalId, 'error' => $feeErr->getMessage()]);
                    throw $feeErr;
                }
            }

            // 🔒 AUDIT-FIX (financial review R5-P2 — transactional outbox): رویداد
            // تأیید برداشت باید «داخل همان تراکنش ریشه» و قبل از commit ثبت شود؛
            // ثبتِ بعد از commit یعنی اگر insert شکست بخورد payout انجام‌شده بدون
            // event می‌ماند (و exception بعد از commit پاسخ شکست به ادمین می‌داد
            // درحالی‌که عملیات مالی commit شده بود). false = شکست قطعی → exception
            // → rollback کل عملیات (پول حرکت نمی‌کند).
            if ($this->outbox) {
                $recorded = $this->outbox->record(
                    'withdrawal',
                    (string)$withdrawalId,
                    WithdrawalApprovedEvent::class,
                    [
                        'user_id' => (int)$withdrawal->user_id,
                        'withdrawal_id' => $withdrawalId,
                        'amount' => (string)$withdrawal->amount,
                        'currency' => (string)$withdrawal->currency,
                        'approved_by' => $adminId,
                    ]
                );
                if ($recorded !== true) {
                    throw new \RuntimeException('ثبت رویداد outbox تأیید برداشت ناموفق بود — عملیات rollback می‌شود');
                }
            }

            $this->db->commit();
            $result = [
                'success' => true,
                'message' => 'برداشت با موفقیت تأیید شد',
                'withdrawal_id' => $withdrawalId,
                'user_id' => (int)$withdrawal->user_id,
                'amount' => (string)$withdrawal->amount,
                'currency' => (string)$withdrawal->currency,
                'fee' => $fee,
                'final_amount' => $finalAmount,
                'admin_id' => $adminId,
            ];

            // FIX-DUPLICATE-NOTIFICATION + FIX-S18-6: اعلانِ تأیید برداشت فقط از
            // مسیر رویداد WithdrawalApprovedEvent → WithdrawalListener ارسال می‌شود
            // (شنونده خودش از درِ واحد notification.requested استفاده می‌کند).
            // فراخوانی مستقیم NotificationService حذف شد — هم به‌دلیل وحدت اعلان‌ها
            // و هم چون متد تخصصی withdrawalApproved در FIX-S18-6S حذف شده بود و
            // فراخوانی آن در fallback فقط Error بی‌صدا تولید می‌کرد.
            if (!$this->outbox) {
                // محیط بدون outbox (صف در دسترس نیست): اعلان قابل ارسال نیست؛
                // fail-loud نه — فقط ردپای عملیاتی برای پایش بماند.
                $this->logger->warning('withdrawal.approve.notify_skipped_no_outbox', [
                    'withdrawal_id' => $withdrawalId,
                    'user_id' => (int)$withdrawal->user_id,
                ]);
            }
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('withdrawal.approve.failed', ['withdrawal_id' => $withdrawalId, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'     => 'withdrawal.adminApprove',
                'withdrawal_id' => $withdrawalId,
                'admin_id'      => $adminId,
            ]);
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * 🛡️ Fix: تبدیل reject به Saga Pattern برای consistency با approve
     *
     * قبلی: transaction دستی (بدون compensation mechanism)
     * جدید: Saga با دو step: refund → update_status (با compensation)
     */
    /**
     * Auto-resolve stuck withdrawals (safe: only pending + older than X hours).
     * Used by StuckWithdrawalReviewCommand.
     */
    /** @return array<string, mixed> */
    public function autoResolveStuck(int $adminId, bool $stableOnly = true, int $limit = 50, ?int $stableMinutes = null): array
    {
        // FIX-C125 (یافتهٔ ۱۲۵): سقف و کف سخت برای limit — قبلاً مقدار خام CLI
        // بدون clamp وارد LIMIT ? می‌شد (LIMIT منفی = خطای SQL؛ مقدار نجومی =
        // فان‌اوت مالی انبوه). هم‌سو با سایر مسیرها: ۱..۵۰۰.
        $limit = max(1, min(500, $limit));

        // FIX-C149 (یافتهٔ ۱۴۹): آستانهٔ پایداری به‌صورت دقیق از CLI قابل تنظیم
        // است (قبلاً --stable=30 boolean تفسیر می‌شد). بازهٔ مجاز: ۶۰ دقیقه تا
        // ۷ روز؛ خارج از بازه به پیش‌فرض safe برمی‌گردد.
        if ($stableMinutes !== null) {
            $stableMinutes = max(60, min(10080, $stableMinutes));
            $hours = (int)ceil($stableMinutes / 60);
        } else {
            $hours = $stableOnly ? 48 : 24;
        }

        $rows = $this->db->fetchAll(
            "SELECT id, user_id, amount, currency, status, created_at
             FROM withdrawals
             WHERE status = 'pending'
               AND created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)
             ORDER BY created_at ASC
             LIMIT ?",
            [$hours, $limit]
        );

        $pending = $rows;
        $resolved = 0;
        $failed   = 0;

        foreach ($pending as $w) {
            $wObj = $w;
            $wId = (int)($wObj->id ?? 0);
            if ($wId <= 0) continue;

            try {
                // ── P0-21 FIX: عبور از ساگای کامل reject به‌جای UPDATE خام ──────
                // نسخهٔ قبلی فقط status را rejected می‌کرد؛ مبلغ hold شده هرگز با
                // cancelWithdrawal به کیف پول برنمی‌گشت و پول کاربر برای همیشه
                // قفل می‌ماند. اکنون همان مسیر adminReject (refund_hold →
                // update_status با جبران) برای resolve خودکار استفاده می‌شود.
                $res = $this->adminReject($wId, $adminId, 'auto_resolved_stuck_' . $hours . 'h');
                if (is_array($res) && !empty($res['success'])) {
                    $resolved++;
                } else {
                    $this->logger->error('withdrawal.autoResolveStuck.reject_failed', [
                        'withdrawal_id' => $wId,
                        'message' => is_array($res) ? ($res['message'] ?? null) : null,
                    ]);
                    $failed++;
                }
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollback();
                \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                    'operation'     => 'withdrawal.autoResolveStuck',
                    'withdrawal_id' => $wId,
                ]);
                $failed++;
            }
        }

        return [
            'scanned' => count($pending),
            'resolved' => $resolved,
            'fixed' => $resolved,
            'escalated' => 0,
            'failed' => $failed,
            'errors' => $failed,
        ];
    }

    /** @return array<string, mixed> */
    public function adminReject(int $withdrawalId, int $adminId, ?string $reason = null): array
    {
        $w = $this->toObject($this->model->find($withdrawalId));
        if (!$w || !isset($w->id) || $w->status !== 'pending') return ['success' => false, 'message' => 'درخواست نامعتبر'];

        $orchestrator = $this->sagaOrchestrator;

        // BUGFIX-SAGA-TX-ROOT: قبلاً فقط مرحله‌ی دوم (update_status) با
        // beginTransaction/commit مجزا محافظت می‌شد و مرحله‌ی اول (refund_hold)
        // کاملاً بدون تراکنش بود. اگر update_status بعد از refund_hold موفق fail
        // می‌شد، وجه به کیف پول کاربر برگردانده شده بود ولی وضعیت درخواست همچنان
        // pending می‌ماند (وضعیت ناقص). اکنون کل Saga در یک تراکنش واحد اجرا می‌شود.
        //
        // FIX-R36-W3 (F-A6a-04): هر دو compensation قدیمی زیر تک‌ریشهٔ tx حذف شدند.
        // SagaOrchestrator::compensate زیر همین تراکنشِ محکوم (doomed tx) روی
        // SAVEPOINT اجرا می‌شود و استثنای rethrowشده «همه‌چیز» — از جمله خودِ
        // refund گام ۱ و هر نوشتهٔ compensation — را rollback می‌کند؛ یعنی جبران‌ها
        // no-op بودند و کامنت‌هایشان («refund قبلاً انجام شده…» / «دوباره وجه را
        // برمی‌گردانیم») دنیای partial-commit را توصیف می‌کردند که اینجا وجود ندارد.
        // بدتر: compensation گام ۲ دقیقاً cancelWithdrawal را «دوباره» صدا می‌زد —
        // یعنی تکرارِ refund بود نه برگرداندنِ آن؛ اگر این saga روزی بدون tx-root
        // استفاده می‌شد، شاخهٔ !$hasOuterTransaction همان refund دوباره را COMMIT
        // می‌کرد (double refund پس از retry ادمین). اکنون rollback اتمیکِ tx-root
        // تنها مکانیزم جبران است و هیچ compensation مرده‌ای باقی نیست.
        $result = $this->db->transactional(function () use ($orchestrator, $withdrawalId, $adminId, $reason) {
        return $orchestrator
            ->setSaga('withdrawal_rejection', ['withdrawal_id' => $withdrawalId, 'admin_id' => $adminId, 'reason' => $reason])
            ->addStep(
                'refund_hold',
                function($ctx) {
                    // S4-M4 FIX (S33-B4 audit): the saga re-read used a plain find()
                    // — two concurrent adminRejects both saw `pending` and both
                    // refunded the hold (double refund). The row is now locked
                    // FOR UPDATE inside the transaction; the loser sees the new
                    // status and fails cleanly.
                    $w = $this->toObject($this->db->fetch(
                        "SELECT * FROM withdrawals WHERE id = ? FOR UPDATE",
                        [$ctx['withdrawal_id']]
                    ));
                    if (!$w || $w->status !== 'pending') throw new \Core\Exceptions\InvalidStateException('درخواست نامعتبر');

                    $ok = $this->wallet->cancelWithdrawal(
                        (int)$w->user_id,
                        (string)$w->amount,
                        (string)$w->currency,
                        (string)$w->transaction_id
                    );
                    if (!$ok) throw new \Core\Exceptions\ApplicationException('خطا در بازگشت وجه');

                    return array_merge($ctx, [
                        'user_id' => (int)$w->user_id,
                        'amount' => (string)$w->amount,
                        'currency' => (string)$w->currency,
                    ]);
                },
                // FIX-R36-W3 (F-A6a-04): compensation حذف شد (null) — زیر tx-root کل saga
                // با rollback اتمیک برمی‌گردد؛ جبرانِ درون-تراکنشی no-op بود و کامنت
                // قدیمی گمراه‌کننده. null یعنی SagaOrchestrator اصلاً savepointِ جبران
                // نسازد و لاگ گمراه‌کنندهٔ saga.compensate هم تولید نشود.
                null
            )
            ->addStep(
                'update_status',
                function($ctx) {
                    // S4-M4 FIX: check the UPDATE result — an unconditional
                    // "success" here masked a lost status write.
                    $updated = $this->model->updateStatus($ctx['withdrawal_id'], 'rejected', $ctx['reason'], $ctx['admin_id']);
                    if (!$updated) {
                        throw new \Core\Exceptions\ApplicationException('به‌روزرسانی وضعیت برداشت ناموفق بود');
                    }
                    return $ctx;
                },
                // FIX-R36-W3 (F-A6a-04): compensation حذف شد (null) — فراخوانی دوبارهٔ
                // cancelWithdrawal اینجا «تکرار refund» بود نه برگرداندن آن؛ زیر
                // tx-root اثرش با rollback پاک می‌شد (no-op) و بدون tx-root یک
                // refund دوم واقعی commit می‌شد (double refund). جبرانِ درست،
                // rollback اتمیکِ کل saga است.
                null
            )
            ->execute();
        });

        if (is_array($result)) { $this->notifyWithdrawalRejected($result); }

        return [
            'success' => true,
            'message' => 'برداشت رد شد و موجودی بازگردانده شد',
            'withdrawal_id' => $withdrawalId,
            'admin_id' => $adminId,
            'user_id' => (int)$w->user_id,
            'result' => $result,
        ];
    }

    /**
     * FIX-S34-B14-F05 (گزارش بخش ۱۴): quote کارمزد/خالص قابل‌پرداخت برای صفحهٔ بررسی
     * ادمین — پیش از ثبت تصمیم پرداخت، اپراتور باید مقدار دقیق net را ببیند، نه فقط
     * مبلغ ناخالص درخواست (که با number_format بدون اعشار گمراه‌کننده نمایش داده می‌شد).
     * همان منطق calculateFee واقعی هنگام approve (درصد + ثابت با سقف مبلغ).
     *
     * @return array{fee: string, net: string}
     */
    public function quoteFee(string $amount, string $currency): array
    {
        $fee = $this->calculateFee($amount, $currency);
        $net = bcsub($amount, $fee, 8);
        if (bccomp($net, '0', 8) < 0) {
            $net = '0';
        }
        return ['fee' => $fee, 'net' => $net];
    }

    private function calculateFee(string $amount, string $currency): string
    {
        $currencyKey = strtolower((string)$currency);
        $percent = $this->normalizeNonNegativeMoney(
            $this->appSettings->get("withdrawal_fee_percent_{$currencyKey}", '0')
        );
        $fixed = $this->normalizeNonNegativeMoney(
            $this->appSettings->get("withdrawal_fee_fixed_{$currencyKey}", '0')
        );

        $percentFee = '0';
        if (bccomp($percent, '0', 8) > 0) {
            $percentFee = bcdiv(bcmul($amount, $percent, 8), '100', 8);
        }

        $fee = bcadd($percentFee, $fixed, 8);
        // FIX-R19-A3-10: کارمزد هرگز نمی‌تواند از مبلغِ خودِ برداشت بیشتر شود —
        // درصد ادمینیِ >۱۰۰ قبلاً final_amount را صفر می‌کرد ولی پای لجرِ fee
        // (withdrawal_payout → platform_revenue) بزرگ‌تر از خود برداشت می‌شد و
        // وحدت دوسطریِ هر ردیف برداشت به‌هم می‌خورد.
        if (bccomp($fee, $amount, 8) > 0) {
            return $amount;
        }
        return $fee;
    }

    private function normalizeNonNegativeMoney(mixed $value): string
    {
        $value = is_scalar($value) ? trim((string)$value) : '0';
        if ($value === '' || !is_numeric($value) || bccomp($value, '0', 8) < 0) {
            return '0';
        }
        return $value;
    }

    /**
     * FIX-S18-6 (unity): اعلان ردشدن برداشت — تنها مسیر زندهٔ اعلان reject.
     * قبلاً متد تخصصی withdrawalRejected (حذف‌شده در FIX-S18-6S) صدا زده می‌شد →
     * Error در هر reject → اعلان کاربر هرگز نمی‌رسید و فقط خطا لاگ می‌شد.
     * جایگزین: الگوی رسمی outbox با درِ واحد notification.requested.
     *
     * @param array<string, mixed> $result
     */
    private function notifyWithdrawalRejected(array $result): void
    {
        try {
            if (!empty($result['user_id']) && isset($result['amount'])) {
                $reason = str_value($result['reason'] ?? 'درخواست برداشت رد شد');
                $this->outbox?->record('notification', int_value($result['user_id']), 'notification.requested', [
                    'user_id'    => int_value($result['user_id']),
                    'type'       => 'withdrawal_rejected',
                    'title'      => 'درخواست برداشت شما رد شد',
                    'message'    => 'درخواست برداشت #' . int_value($result['withdrawal_id'] ?? 0)
                        . ' به مبلغ ' . str_value($result['amount']) . ' رد شد. دلیل: ' . $reason,
                    'data'       => [
                        'withdrawal_id' => int_value($result['withdrawal_id'] ?? 0),
                        'amount'        => str_value($result['amount']),
                        'reason'        => $reason,
                    ],
                    'action_url' => '/wallet/history',
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('withdrawal.reject.notification_failed', [
                'withdrawal_id' => $result['withdrawal_id'],
                'user_id' => $result['user_id'],
                'error' => $e->getMessage(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, int_value($result['user_id']), [
                'operation' => 'withdrawal.reject.notification',
                'withdrawal_id' => $result['withdrawal_id'],
            ]);
        }
    }
}