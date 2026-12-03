<?php

declare(strict_types=1);

namespace App\Jobs\Prediction;

use App\Contracts\WalletServiceInterface;
use App\Domain\Financial\Services\LedgerService;
use App\Models\PredictionBet;
use App\Models\PredictionGame;
use App\Models\Transaction;
use App\Services\AuditTrail;
use App\Services\ScoreService;
use App\Services\StateMachineService;
use Core\Database;
use Core\ValueObjects\Money;

class SettleGameJob
{
    #[ \Core\Attributes\Inject ]
    private Database $db;

    #[ \Core\Attributes\Inject ]
    private StateMachineService $stateMachine;

    #[ \Core\Attributes\Inject ]
    private PredictionBet $betModel;

    #[ \Core\Attributes\Inject ]
    private AuditTrail $auditTrail;

    #[ \Core\Attributes\Inject ]
    private ?ScoreService $scoreService = null;

    #[ \Core\Attributes\Inject ]
    private WalletServiceInterface $walletService;

    #[ \Core\Attributes\Inject ]
    private Transaction $transactionModel;

    #[ \Core\Attributes\Inject ]
    private LedgerService $ledgerService;

    public function __construct(
        Database $db,
        StateMachineService $stateMachine,
        PredictionBet $betModel,
        AuditTrail $auditTrail,
        WalletServiceInterface $walletService,
        Transaction $transactionModel,
        LedgerService $ledgerService,
        ?ScoreService $scoreService = null
    ) {
        $this->db = $db;
        $this->stateMachine = $stateMachine;
        $this->betModel = $betModel;
        $this->auditTrail = $auditTrail;
        $this->walletService = $walletService;
        $this->transactionModel = $transactionModel;
        $this->ledgerService = $ledgerService;
        if ($scoreService !== null) {
            $this->scoreService = $scoreService;
        }
    }

    /** @return array<string, mixed> */
public function handle(int $gameId, string $result, int $adminId): array
    {
        if (!in_array($result, ['home', 'away', 'draw'], true)) {
            throw new \InvalidArgumentException('نتیجه باید home، away یا draw باشد.');
        }

        try {
            $this->db->beginTransaction();

            $game = $this->db->fetch("SELECT * FROM prediction_games WHERE id = ? FOR UPDATE", [$gameId]);
            if (!$game) {
                throw new \RuntimeException('بازی یافت نشد.');
            }
            if (!in_array((string)$game->status, [PredictionGame::STATUS_OPEN, PredictionGame::STATUS_CLOSED], true)) {
                throw new \RuntimeException('این بازی قابل تسویه نیست (وضعیت فعلی: ' . $game->status . ')');
            }
            if ((int)($game->winners_paid ?? 0) === 1) {
                throw new \RuntimeException('جوایز این بازی قبلاً تعیین تکلیف شده است.');
            }
            if (!$this->stateMachine->canTransition('prediction_game', (string)$game->status, PredictionGame::STATUS_FINISHED)) {
                throw new \RuntimeException('تغییر وضعیت بازی به finished مجاز نیست.');
            }

            $affected = $this->db->execute("UPDATE prediction_games SET winners_paid = 1 WHERE id = ? AND winners_paid = 0", [$gameId]);
            if ($affected === 0) {
                throw new \RuntimeException('جوایز این بازی قبلاً پرداخت شده است.');
            }

            $pendingBets = $this->betModel->getPendingByGame($gameId);
            $totalPool = $this->sumBets($pendingBets);
            $winnerBets = array_values(array_filter($pendingBets, static fn($bet): bool => (string)$bet->prediction === $result));
            $winnerPool = $this->sumBets($winnerBets);
            $loserPool = Money::fromString($totalPool)->subtract(Money::fromString($winnerPool))->getAmount();
            $bonusPool = (string)($game->bonus_pool_usdt ?? '0');
            $commissionPercent = (string)($game->commission_percent ?? '5');

            $summary = [
                'game_id' => $gameId,
                'result' => $result,
                'total_pool' => $totalPool,
                'winner_pool' => $winnerPool,
                'loser_pool' => $loserPool,
                'bonus_pool' => $bonusPool,
                'commission_pct' => $commissionPercent,
                'settlement_policy' => 'stake_return_plus_loser_pool_profit',
                'site_fee_amount' => '0',
                'rollover_amount' => '0',
                'profit_pool' => '0',
                'winners_paid' => 0,
                'losers_marked' => 0,
            ];

            $this->auditTrail->record('prediction.settle_start', $adminId, [
                'game_id' => $gameId,
                'result' => $result,
                'total_pool' => $totalPool,
                'winner_pool' => $winnerPool,
            ]);

            if (empty($pendingBets) || bccomp($totalPool, '0', 8) <= 0) {
                $summary['settlement_policy'] = 'empty_pool';
            } elseif (bccomp($winnerPool, '0', 8) > 0) {
                // 🛡️ FIX-CH05: fail-closed روی commission خارج از قرارداد — بازی‌های
                // legacy با درصد منفی/باز می‌توانستند site fee منفی (پرداخت بیش از
                // استخر) بسازند. درصد به [0,100] clamp نمی‌شود؛ خارج از بازه =
                // شکست صریح تسویه بدون هیچ پرداخت (rollback توسط caller).
                if (!is_numeric($commissionPercent)
                    || bccomp($commissionPercent, '0', 8) < 0
                    || bccomp($commissionPercent, '100', 8) > 0) {
                    throw new \Core\Exceptions\ApplicationException(
                        "commission_percent بازی #{$gameId} خارج از قرارداد [0,100] است ({$commissionPercent}) — تسویه fail-closed رد شد."
                    );
                }
                $commissionRatio = bcdiv($commissionPercent, '100', 8);
                $siteFee = bccomp($loserPool, '0', 8) > 0
                    ? Money::fromString($loserPool)->multiply($commissionRatio)->getAmount()
                    : '0';
                $profitFromLosers = Money::fromString($loserPool)->subtract(Money::fromString($siteFee))->getAmount();
                $profitPool = Money::fromString($profitFromLosers)->add(Money::fromString($bonusPool))->getAmount();

                $summary['site_fee_amount'] = $siteFee;
                $summary['profit_pool'] = $profitPool;

                $totalPaidOut = '0';
                foreach ($winnerBets as $bet) {
                    $amount = (string)$bet->amount_usdt;
                    $ratio = bcdiv($amount, $winnerPool, 12);
                    $profitShare = bccomp($profitPool, '0', 8) > 0
                        ? Money::fromString($profitPool)->multiply($ratio)->getAmount()
                        : '0';
                    $payout = Money::fromString($amount)->add(Money::fromString($profitShare))->getAmount();

                    // Last-winner rounding guard: never pay more than stake+profit pool.
                    $maxPayoutPool = Money::fromString($winnerPool)->add(Money::fromString($profitPool))->getAmount();
                    $newTotalPaid = Money::fromString($totalPaidOut)->add(Money::fromString($payout))->getAmount();
                    if (bccomp($newTotalPaid, $maxPayoutPool, 8) > 0) {
                        $overflow = bcsub($newTotalPaid, $maxPayoutPool, 8);
                        $payout = bcsub($payout, $overflow, 8);
                        $newTotalPaid = $maxPayoutPool;
                    }

                    $this->completeBetHold($bet, $gameId);
                    $txId = $this->payWinner($bet, $payout, $gameId);
                    $this->betModel->markWon((int)$bet->id, $payout, $txId);
                    $totalPaidOut = $newTotalPaid;
                    $summary['winners_paid']++;

                    $this->scoreService?->applyDelta('user', (int)$bet->user_id, 'prediction_accuracy', 5.0, 'prediction_win_' . $gameId);
                }

                foreach ($pendingBets as $bet) {
                    if ((string)$bet->prediction === $result) {
                        continue;
                    }
                    $this->completeBetHold($bet, $gameId);
                    $this->betModel->markLost((int)$bet->id);
                    $summary['losers_marked']++;
                    $this->scoreService?->applyDelta('user', (int)$bet->user_id, 'prediction_accuracy', -2.0, 'prediction_loss_' . $gameId);
                }

                if (bccomp($loserPool, '0', 8) === 0) {
                    $summary['all_winners'] = true;
                }
            } else {
                // No correct prediction: all bets are real losses. Split goes to next-game reserve / site costs.
                // FIX-F-09: دو اصلاح —
                //  ۱) درصدها نامحدود بودند (مثلاً ۱۵۰ یا منفی) → siteFee منفی یا تخصیص
                //     بیش از استخر؛ اکنون هر درصد به بازهٔ [0,100] محدود می‌شود.
                //  ۲) prediction_no_winner_site_percent تعریف‌شده بود ولی هرگز خوانده
                //     نمی‌شد (سهم سایت همیشه «باقیمانده» بود)؛ اکنون وقتی تنظیم شده و
                //     جمع آن با rollover_percent سازگار (≈۱۰۰) است، واقعاً مصرف می‌شود؛
                //     ناسازگاری پیکربندی = لاگ هشدار + fallback به rollover-محور.
                $rolloverPercent = $this->getClampedPercentSetting('prediction_no_winner_rollover_percent', '50');
                $configuredSitePercent = $this->getRawNumericSettingOrNull('prediction_no_winner_site_percent');

                if ($configuredSitePercent !== null) {
                    $sitePercentSum = (float)bcadd($configuredSitePercent, $rolloverPercent, 8);
                    if (abs($sitePercentSum - 100.0) <= 0.001) {
                        $effectiveSitePercent = $configuredSitePercent;
                        $rolloverPercent = bcsub('100', $configuredSitePercent, 8);
                    } else {
                        $this->logSettlementWarning('prediction.allocation_split_mismatch', [
                            'game_id' => $gameId,
                            'rollover_percent' => $rolloverPercent,
                            'site_percent' => $configuredSitePercent,
                        ]);
                        $effectiveSitePercent = bcsub('100', $rolloverPercent, 8);
                    }
                } else {
                    $effectiveSitePercent = bcsub('100', $rolloverPercent, 8);
                }

                $rolloverFromCurrent = Money::fromString($totalPool)->multiply(bcdiv($rolloverPercent, '100', 8))->getAmount();
                $siteFee = Money::fromString($totalPool)->multiply(bcdiv($effectiveSitePercent, '100', 8))->getAmount();
                $rolloverAmount = Money::fromString($rolloverFromCurrent)->add(Money::fromString($bonusPool))->getAmount();

                foreach ($pendingBets as $bet) {
                    $this->completeBetHold($bet, $gameId);
                    $this->betModel->markLost((int)$bet->id);
                    $summary['losers_marked']++;
                    $this->scoreService?->applyDelta('user', (int)$bet->user_id, 'prediction_accuracy', -2.0, 'prediction_loss_' . $gameId);
                }

                $this->addRolloverReserve($rolloverAmount);
                $summary['settlement_policy'] = 'no_winner_50_site_50_rollover';
                $summary['site_fee_amount'] = $siteFee;
                $summary['rollover_amount'] = $rolloverAmount;
                $summary['no_winners'] = true;
            }

            $this->db->execute(
                "UPDATE prediction_games
                  SET result = ?, status = '" . PredictionGame::STATUS_FINISHED . "', finished_at = NOW(), paid_at = NOW(), settled_by = ?,
                     site_fee_usdt = ?, rollover_amount_usdt = ?, settlement_policy = ?, settlement_summary = ?, updated_at = NOW()
                 WHERE id = ?",
                [
                    $result,
                    $adminId,
                    $summary['site_fee_amount'],
                    $summary['rollover_amount'],
                    $summary['settlement_policy'],
                    json_encode($summary, JSON_UNESCAPED_UNICODE),
                    $gameId,
                ]
            );

            // Financial allocations are part of settlement correctness, not a
            // best-effort audit concern. A missing transaction_id or ledger row
            // must roll back the whole settlement instead of silently losing the
            // platform/rollover accounting trail.
            $this->recordPoolAllocation(
                $adminId,
                $gameId,
                (string)$summary['site_fee_amount'],
                'prediction_platform_fee',
                'platform_revenue',
                "کارمزد پلتفرم از بازی پیش‌بینی #{$gameId}"
            );
            $this->recordPoolAllocation(
                $adminId,
                $gameId,
                (string)$summary['rollover_amount'],
                'prediction_rollover',
                'prediction_rollover_reserve',
                "ذخیره رول‌اور برای بازی پیش‌بینی #{$gameId}"
            );

            $this->db->commit();

            // 🛡️ Fail-Safe Audit Log Fix (Issue #6): Audit logging after commit must not convert a successful settlement into an exception response!
            try {
                $this->auditTrail->record('prediction.settled', $adminId, [
                    'game_id' => $gameId,
                    'result' => $result,
                    'summary' => $summary,
                    'timestamp' => microtime(true),
                ]);
            } catch (\Throwable $auditErr) {
                // Non-critical audit error: log warning without breaking successful settlement response
                error_log('[SettleGameJob] Audit trail recording failed: ' . $auditErr->getMessage());
            }

            return ['success' => true, 'summary' => $summary];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

        /** @param array<string, mixed> $bets */
    /** @param array<string, mixed> $bets */
    /** @param list<\stdClass> $bets */
    private function sumBets(array $bets): string
    {
        $sum = '0';
        foreach ($bets as $bet) {
            $sum = bcadd($sum, (string)$bet->amount_usdt, 8);
        }
        return $sum;
    }

    private function completeBetHold(\stdClass $bet, int $gameId): void
    {
        $txId = $this->findPaymentTransactionId($bet, $gameId);
        if (!$txId) {
            throw new \RuntimeException('تراکنش نگهداری مبلغ پیش‌بینی یافت نشد.');
        }
        $walletService = $this->walletService;
        $spent = $walletService->spendLockedFunds(
            (int)$bet->user_id,
            (string)$bet->amount_usdt,
            'usdt',
            [
                'type' => 'prediction_stake_settlement',
                'description' => "انتقال مبلغ پیش‌بینی بازی #{$gameId} به استخر تسویه",
                'ref_id' => $gameId,
                'ref_type' => 'prediction_game',
                'bet_id' => (int)$bet->id,
                'ledger_credit_account' => 'prediction_pool',
                'idempotency_key' => "prediction_stake_settlement_{$bet->id}_{$gameId}",
            ]
        );
        if (empty($spent['success'])) {
            throw new \RuntimeException('مصرف مبلغ نگهداری‌شده پیش‌بینی انجام نشد.');
        }
        if (!$walletService->finalizeLockedSpend((int)$bet->user_id, $txId)) {
            throw new \RuntimeException('نهایی‌سازی تراکنش نگهداری پیش‌بینی انجام نشد.');
        }
    }

    private function findPaymentTransactionId(\stdClass $bet, int $gameId): ?string
    {
        if (!empty($bet->payment_transaction_id)) {
            return (string)$bet->payment_transaction_id;
        }

        $row = $this->db->fetch(
            "SELECT transaction_id FROM transactions
             WHERE user_id = ? AND type = 'withdraw' AND currency = 'usdt'
               AND status IN ('pending','processing','completed','cancelled')
               AND ABS(amount - ?) < 0.00000001
               -- M-tier FIX: the prediction_bet_hold marker must be scoped to THIS game.
               -- Previously it was a standalone OR, so a hold for a DIFFERENT game with an
               -- identical amount could be matched and paid against the wrong transaction.
               AND (ref_id = ? OR (metadata LIKE ? AND metadata LIKE ?))
             ORDER BY id DESC LIMIT 1",
            [
                (int)$bet->user_id,
                (string)$bet->amount_usdt,
                (string)$gameId,
                '%"game_id":' . (int)$gameId . '%',
                '%"type":"prediction_bet_hold"%',
            ]
        );

        return $row->transaction_id ?? null;
    }

    private function payWinner(\stdClass $bet, string $payout, int $gameId): ?string
    {
        if (bccomp($payout, '0', 8) <= 0) {
            return null;
        }
        $walletService = $this->walletService;
        $res = $walletService->depositInTransaction((int)$bet->user_id, $payout, 'usdt', [
            'type' => 'prediction_payout',
            'description' => "پاداش پیش‌بینی بازی #{$gameId}",
            'game_id' => $gameId,
            'bet_id' => (int)$bet->id,
            'ref_id' => $gameId,
            'ref_type' => 'prediction_game',
            'ledger_debit_account' => 'prediction_pool',
            'idempotency_key' => "prediction_payout_{$bet->id}_{$gameId}",
        ]);
        if (empty($res['success'])) {
            $message = $res['message'] ?? null;
            throw new \RuntimeException(is_string($message) ? $message : 'پرداخت پاداش پیش‌بینی انجام نشد.');
        }
        $txId = $res['transaction_id'] ?? null;
        return is_scalar($txId) ? (string)$txId : null;
    }

    private function recordPoolAllocation(
        int $adminId,
        int $gameId,
        string $amount,
        string $type,
        string $creditAccount,
        string $description
    ): void {
        if (bccomp($amount, '0', 8) <= 0) {
            return;
        }

        // 🛡️ FIX-CH03 (دفاع در عمق): کنشگر صفر هرگز به transactions.user_id نمی‌رود
        // (FK به users(id))؛ از کاربر سیستمیِ fail-closed resolve می‌شود.
        if ($adminId <= 0) {
            $adminId = \App\Support\SystemAccount::resolveAdminId(
                $this->db,
                \Core\Container::getInstance()->make(\App\Services\Settings\AppSettings::class)
            );
        }

        $transaction = $this->transactionModel->createTransaction([
            'user_id' => $adminId,
            'type' => $type,
            'currency' => 'usdt',
            'amount' => $amount,
            'balance_before' => null,
            'balance_after' => null,
            'status' => 'completed',
            'description' => $description,
            'ref_id' => $gameId,
            'ref_type' => 'prediction_game',
            'request_id' => "prediction_settlement_{$gameId}",
            'ip_address' => 'system',
            'device_fingerprint' => 'prediction-settlement',
            'idempotency_key' => "{$type}_{$gameId}",
            'metadata' => [
                'game_id' => $gameId,
                'allocation_type' => $type,
            ],
        ]);
        if (!$transaction) {
            throw new \RuntimeException('ثبت تراکنش تخصیص استخر پیش‌بینی ناموفق بود.');
        }

        if (!$this->ledgerService->recordDoubleEntry(
            (string)$transaction->transaction_id,
            'prediction_pool',
            $creditAccount,
            $amount,
            'usdt',
            $description,
            ['game_id' => $gameId, 'allocation_type' => $type]
        )) {
            throw new \RuntimeException('ثبت دفتر کل تخصیص استخر پیش‌بینی ناموفق بود.');
        }
    }

    // FIX-PSTAN: getNumericSetting حذف شد — متد خصوصی بدون هیچ فراخوانی بود (جایش getClampedPercentSetting فعال است).

    /**
     * FIX-F-09: درصد تنظیمات با گیرهٔ بازهٔ [0,100] — مقدار غیرعددی = پیش‌فرض؛
     * مقدار خارج از بازه = گیره + لاگ هشدار (دیگر siteFee منفی/تخصیص مازاد نمی‌سازد).
     */
    private function getClampedPercentSetting(string $key, string $default): string
    {
        $raw = $this->db->fetchColumn("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1", [$key]);
        $value = ($raw === null || (string)$raw === '') ? $default : (string)$raw;
        if (!is_numeric($value)) {
            return $default;
        }
        if (bccomp($value, '0', 8) < 0 || bccomp($value, '100', 8) > 0) {
            $clamped = bccomp($value, '0', 8) < 0 ? '0' : '100';
            $this->logSettlementWarning('prediction.percent_setting_clamped', [
                'setting_key' => $key,
                'raw_value' => $value,
                'clamped_value' => $clamped,
            ]);
            return $clamped;
        }
        return $value;
    }

    /** FIX-F-09: مقدار خام عددی یک تنظیم؛ ناموجود/غیرعددی = null (مصرف‌کننده تصمیم می‌گیرد) */
    private function getRawNumericSettingOrNull(string $key): ?string
    {
        $raw = $this->db->fetchColumn("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1", [$key]);
        if ($raw === null || (string)$raw === '' || !is_numeric((string)$raw)) {
            return null;
        }
        return (string)$raw;
    }

    /**
     * FIX-F-09: لاگ هشدار تسویه که هرگز جریان را نمی‌شکند
     * @param array<string, mixed> $context
     */
    private function logSettlementWarning(string $event, array $context): void
    {
        try {
            if (function_exists('logger')) {
                logger()->warning($event, $context);
            }
        } catch (\Throwable) {
            // intentional: non-blocking settlement warning
        }
    }

    private function addRolloverReserve(string $amount): void
    {
        if (bccomp($amount, '0', 8) <= 0) {
            return;
        }
        // FIX-R36-W3 (F-A6b-11): the previous read-modify-write (SELECT value → bcadd →
        // INSERT..ON DUPLICATE KEY UPDATE value = VALUES(value)) was a lost-update race —
        // two concurrent no-winner settlements both read the same base and the last write
        // overwrote the other's contribution (unlike the M-17-fixed consume side). The
        // accumulation is now performed atomically inside the DB engine, mirroring the
        // already-fixed PredictionGame::addRolloverReserve model primitive.
        $this->db->query(
            "INSERT INTO system_settings (`key`, `value`, `group`, `type`, `description`, is_public, created_at, updated_at)
             VALUES ('prediction_rollover_reserve_usdt', ?, 'prediction', 'numeric', 'ذخیره انتقالی پیش‌بینی‌ها برای بازی‌های بعدی', 0, NOW(), NOW())
             ON DUPLICATE KEY UPDATE `value` = CAST(`value` AS DECIMAL(30,8)) + CAST(VALUES(`value`) AS DECIMAL(30,8)), updated_at = NOW()",
            [$amount]
        );
    }
}
