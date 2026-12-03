<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Models\LotteryRound;
use App\Models\PredictionGame;

/**
 * StateMachineService - State machine enforcement for all modules
 * ✅ Prevents invalid state transitions
 * ✅ Validates business logic constraints
 * ✅ Ensures data consistency
 */
class StateMachineService
{
    /**
     * SocialAd valid state transitions
     */
    private const SOCIAL_AD_TRANSITIONS = [
        'pending'   => ['active', 'rejected'],
        'active'    => ['paused', 'cancelled'],
        'paused'    => ['active', 'cancelled'],
        'cancelled' => [],
        'rejected'  => [],
    ];

    /**
     * VitrineListing state machine
     */
    private const VITRINE_TRANSITIONS = [
        'pending'   => ['active', 'rejected'],
        'active'    => ['in_escrow', 'cancelled'],
        'in_escrow' => ['sold', 'disputed', 'cancelled'],
        'disputed'  => ['sold', 'cancelled'],
        'sold'      => [],
        'rejected'  => [],
        'cancelled' => [],
    ];

    /**
     * Influencer state machine
     */
    // FIX-X84a: هم‌راستا با InfluencerModel::TRANSITIONS (منبع حقیقت)
    // قبلاً «pending → verified مستقیم» و «rejected → pending» داشت که با
    // مدل و جریان واقعی (pending_admin_review) نمی‌خواند — تلهٔ دو-منبع-حقیقت.
    private const INFLUENCER_TRANSITIONS = [
        'pending'              => ['pending_admin_review', 'rejected'],
        'pending_admin_review' => ['verified', 'rejected'],
        'verified'             => ['suspended'],
        'suspended'            => ['verified'],
        'rejected'             => [],
    ];

    /**
     * Dispute state machine
     */
    // FIX-X84a: هم‌راستا با DisputeModel::TRANSITIONS (منبع حقیقت؛ وضعیت‌های
    // «resolved/appealed» قبلی حتی در مدل وجود نداشتند — تلهٔ X73-کلاس)
    private const DISPUTE_TRANSITIONS = [
        'open'                    => ['under_review', 'resolved_for_executor', 'resolved_for_advertiser', 'closed'],
        'under_review'            => ['resolved_for_executor', 'resolved_for_advertiser', 'closed'],
        'open_peer'               => ['resolved_peer', 'escalated'],
        'resolved_peer'           => ['closed'],
        'escalated'               => ['resolved_admin'],
        'resolved_admin'          => ['closed'],
        'closed'                  => [],
        'resolved_for_executor'   => [],
        'resolved_for_advertiser' => [],
    ];

    /**
     * Withdrawal state machine (Critical Financial Flow)
     */
    private const WITHDRAWAL_TRANSITIONS = [
        'pending'    => ['processing', 'rejected', 'cancelled'],
        'processing' => ['completed', 'rejected', 'cancelled'],
        'completed'  => [],
        'rejected'   => [],
        'cancelled'  => [],
    ];

    /**
     * KYC state machine (Compliance and Trust)
     */
    private const KYC_TRANSITIONS = [
        'pending'      => ['under_review', 'rejected'],
        'under_review' => ['verified', 'rejected'],
        'verified'     => ['suspended', 'expired'],
        'suspended'    => ['verified', 'rejected'],
        'rejected'     => ['pending'],
        'expired'      => ['pending'],
    ];

    /**
     * Lottery state machine
     */
    // Canonical runtime vocabulary is defined by LotteryRound. The drawing/finished
    // pair remains read-compatible for old rows and old callers, but new code must
    // converge on voting/calculating/completed.
    private const LOTTERY_TRANSITIONS = [
        LotteryRound::STATUS_UPCOMING    => [LotteryRound::STATUS_ACTIVE, LotteryRound::STATUS_CANCELLED],
        LotteryRound::STATUS_ACTIVE     => [LotteryRound::STATUS_VOTING, LotteryRound::STATUS_CALCULATING, LotteryRound::STATUS_COMPLETED, LotteryRound::STATUS_CANCELLED, 'drawing'],
        LotteryRound::STATUS_VOTING     => [LotteryRound::STATUS_CALCULATING, LotteryRound::STATUS_COMPLETED, LotteryRound::STATUS_CANCELLED],
        LotteryRound::STATUS_CALCULATING => [LotteryRound::STATUS_COMPLETED, LotteryRound::STATUS_CANCELLED],
        LotteryRound::STATUS_COMPLETED  => [],
        LotteryRound::STATUS_CANCELLED   => [],
        'drawing'                        => ['finished', LotteryRound::STATUS_COMPLETED, LotteryRound::STATUS_CANCELLED],
        'finished'                       => [],
    ];

    /**
     * CustomTask state machine
     * FIX-X87b: گذار active/paused → rejected اضافه شد. rejectTask() منطق
     * استرداد بودجهٔ باقیمانده را برای همین سناریو دارد (و از مسیر ادمین
     * AdTaskController هم صدا زده می‌شود) ولی نقشه اجازه نمی‌داد → رد تسکِ
     * فعال همیشه ناموفق می‌ماند (الگوی دو-منبع-حقیقت).
     */
    private const CUSTOM_TASK_TRANSITIONS = [
        // 🛡️ FIX-BEHAV1-02 (A1-N2): آداپتر (CustomTaskAdapter:93) برای تسک‌های
        // requires_admin_review وضعیتِ آغازین ads را pending_review می‌نویسد؛
        // این کلید در نقشه نبود ⇒ approveTask/rejectTask ادمین
        // (AdTaskController:114 → :148/:156) روی چنین تسک‌هایی همیشه
        // «تغییر وضعیت غیرمجاز» برمی‌گرداند و تسکِ نیازمند بازبینی هرگز
        // قابل-تأیید/رد نبود. مجازها آینهٔ «pending» است (همان دو مقصد
        // زنده/رد؛ ads.status از نوع VARCHAR(20) است — بدون مایگریشن).
        'pending'      => ['active', 'rejected'],
        'pending_review' => ['active', 'rejected'],
        'active'       => ['paused', 'completed', 'cancelled', 'rejected'],
        'paused'       => ['active', 'cancelled', 'rejected'],
        'cancelled'    => [],
        'rejected'     => [],
        'completed'    => [],
    ];

    /**
     * CustomTaskSubmission state machine
     */
    private const CUSTOM_TASK_SUBMISSION_TRANSITIONS = [
        'pending'     => ['in_progress', 'cancelled', 'expired'],
        'in_progress' => ['submitted', 'cancelled', 'expired'],
        'submitted'   => ['approved', 'rejected', 'disputed', 'expired'],
        'approved'    => [],
        'rejected'    => ['disputed'],
        'cancelled'   => [],
        'expired'     => [],
        'disputed'    => ['approved', 'rejected'],
    ];

    /**
     * Investment state machine
     */
    private const INVESTMENT_TRANSITIONS = [
        'active'    => ['frozen', 'closed', 'suspended'],
        'frozen'    => ['active', 'closed'],
        'closed'    => [],
        'suspended' => ['active', 'closed'],
    ];

    /**
     * PredictionGame state machine
     */
    private const PREDICTION_GAME_TRANSITIONS = [
        PredictionGame::STATUS_OPEN      => [PredictionGame::STATUS_CLOSED, PredictionGame::STATUS_FINISHED, PredictionGame::STATUS_CANCELLED],
        PredictionGame::STATUS_CLOSED    => [PredictionGame::STATUS_FINISHED, PredictionGame::STATUS_CANCELLED],
        PredictionGame::STATUS_FINISHED  => [],
        PredictionGame::STATUS_CANCELLED => [],
    ];

    /**
     * M-31 FIX: entity -> physical table allowlist used by executeTransition().
     * Previously ONLY 'custom_task' was mapped here, so although canTransition()/
     * getAllowedTransitions() described valid transitions for every module, the ATOMIC,
     * FOR UPDATE-locked executeTransition() rejected every other entity ('Entity/table mapping
     * is not allowed'). That meant withdrawals, KYC, disputes, escrow, investments, prediction
     * games, crypto deposits, vitrine listings, etc. had no serializable, race-safe transition
     * enforcement path at all. The map is a fixed, code-controlled allowlist (compared with
     * hash_equals against the caller-supplied table) so it does not widen SQL-injection surface.
     * @var array<string, string>
     */
    private const ENTITY_TABLES = [
        'social_ad'              => 'social_ads',
        'vitrine_listing'        => 'vitrine_listings',
        'influencer_profile'     => 'influencer_profiles',
        'dispute'                => 'disputes',
        'withdrawal'             => 'withdrawals',
        'kyc'                    => 'kyc_verifications',
        'lottery'                => 'lottery_rounds',
        'custom_task'            => 'ads',
        'custom_task_submission' => 'custom_task_submissions',
        'investment'             => 'investments',
        'prediction_game'        => 'prediction_games',
        'escrow'                 => 'escrow_transactions',
        'crypto_deposit'         => 'crypto_deposits',
    ];

    /**
     * Escrow state machine
     */
    private const ESCROW_TRANSITIONS = [
        // A pending hold may already have a matching locked wallet reservation.
        // Expiry/cancellation must therefore be allowed to refund it atomically.
        'pending'   => ['in_escrow', 'refunded', 'disputed', 'cancelled'],
        'in_escrow' => ['released', 'refunded', 'disputed'],
        // 🛡️ FIX-S36-B15-C02: وضعیت partial به ماشین حالت اضافه شد — مدل Escrow و
        // wrapper مالی هر دو partial را refundable می‌دانند (AUDIT-FIX R5-P1) ولی
        // این گارد گذار آن را نمی‌شناخت ⇒ refund اسکروی جزئی با
        // «Invalid transition from partial to refunded» می‌مرد. اکنون گذارهای
        // partial همراستا با دو لایهٔ دیگر یکسان شده است.
        'partial'   => ['released', 'refunded', 'disputed'],
        'disputed'  => ['released', 'refunded'],
        'released'  => [],
        'refunded'  => [],
        'cancelled' => [],
    ];

    /**
     * CryptoDeposit state machine
     */
    private const CRYPTO_DEPOSIT_TRANSITIONS = [
        // FIX-X73: گذار مستقیم pending→verified اضافه شد تا با نقشهٔ مجاز
        // CryptoDepositModel::updateStatus (C-13) یکدست باشد. قبلاً UI ادمین
        // («تأیید» سریع روی ردیف pending) با پیام «تغییر وضعیت ... مجاز نیست»
        // شکست می‌خورد چون فقط مسیر manual_review→verified مجاز بود در حالی‌که
        // مدلِ دامنه گذار مستقیم را مجاز می‌دانست. هر دو مسیر اکنون مجازند.
        'pending'       => ['auto_verified', 'manual_review', 'verified', 'rejected'],
        'manual_review' => ['verified', 'rejected'],
        'auto_verified' => [],
        'verified'      => [],
        'rejected'      => [],
    ];
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger
    ) {    $this->db = $db;
    $this->logger = $logger;

        
        }

    // ─────────────────────────────────────────────────────────────────────────
    // Public Universal API
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Generic dynamic state validator for ANY supported entity
     */
    public function canTransition(string $entity, string $currentStatus, string $newStatus): bool
    {
        $allowed = $this->getAllowedTransitions($entity, $currentStatus);
        $valid = in_array($newStatus, $allowed, true);

        if (!$valid) {
            $this->logger->warning('state_transition_violation', [
                'entity'  => $entity,
                'from'    => $currentStatus,
                'to'      => $newStatus,
                'allowed' => $allowed
            ]);
        }

        return $valid;
    }

    

    

    

    

    /**
     * Get allowed next states
     * @return list<string>
     */
    public function getAllowedTransitions(string $entity, string $currentStatus): array
    {
        return match($entity) {
            'social_ad'              => self::SOCIAL_AD_TRANSITIONS[$currentStatus] ?? [],
            'vitrine_listing'        => self::VITRINE_TRANSITIONS[$currentStatus] ?? [],
            'influencer_profile'     => self::INFLUENCER_TRANSITIONS[$currentStatus] ?? [],
            'dispute'                => self::DISPUTE_TRANSITIONS[$currentStatus] ?? [],
            'withdrawal'             => self::WITHDRAWAL_TRANSITIONS[$currentStatus] ?? [],
            'kyc'                    => self::KYC_TRANSITIONS[$currentStatus] ?? [],
            'lottery'                => self::LOTTERY_TRANSITIONS[$currentStatus] ?? [],
            'custom_task'            => self::CUSTOM_TASK_TRANSITIONS[$currentStatus] ?? [],
            'custom_task_submission' => self::CUSTOM_TASK_SUBMISSION_TRANSITIONS[$currentStatus] ?? [],
            'investment'             => self::INVESTMENT_TRANSITIONS[$currentStatus] ?? [],
            'prediction_game'        => self::PREDICTION_GAME_TRANSITIONS[$currentStatus] ?? [],
            'escrow'                 => self::ESCROW_TRANSITIONS[$currentStatus] ?? [],
            'crypto_deposit'         => self::CRYPTO_DEPOSIT_TRANSITIONS[$currentStatus] ?? [],
            default                  => []
        };
    }

    

    /**
     * Executing a state transition in Serializable Transaction with FOR UPDATE locking.
     *
     * @param callable(string): mixed $onSuccess
     * @return array{success: bool, message: string, data?: mixed}
     */
    public function executeTransition(
        string $entity,
        string $table,
        int $id,
        string $newStatus,
        callable $onSuccess
    ): array {
        $expectedTable = self::ENTITY_TABLES[$entity] ?? null;
        if ($expectedTable === null || !hash_equals($expectedTable, $table)) {
            throw new \InvalidArgumentException('Entity/table mapping is not allowed for state transition');
        }

        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) {
                $this->db->exec("SET TRANSACTION ISOLATION LEVEL SERIALIZABLE");
                $this->db->beginTransaction();
            }

            // Lock entity record FOR UPDATE
            $stmt = $this->db->prepare("SELECT status FROM {$table} WHERE id = :id FOR UPDATE");
            $stmt->execute(['id' => $id]);
            $record = $stmt->fetch(\PDO::FETCH_OBJ);

            if (!is_object($record)) {
                if ($startedTransaction) {
                    $this->db->rollback();
                }
                return ['success' => false, 'message' => 'رکورد مورد نظر یافت نشد.'];
            }
            $recordValues = get_object_vars($record);
            $currentStatus = $recordValues['status'] ?? null;
            if (!is_string($currentStatus) || $currentStatus === '') {
                throw new \UnexpectedValueException('State transition row has an invalid status');
            }

            if (!$this->canTransition($entity, $currentStatus, $newStatus)) {
                if ($startedTransaction) {
                    $this->db->rollback();
                }
                return [
                    'success' => false,
                    'message' => "تغییر وضعیت غیرمجاز از {$currentStatus} به {$newStatus}."
                ];
            }

            $callbackResult = $onSuccess($currentStatus);

            $updateStmt = $this->db->prepare("UPDATE {$table} SET status = :status, updated_at = NOW() WHERE id = :id");
            $updateStmt->execute(['status' => $newStatus, 'id' => $id]);

            if ($startedTransaction) {
                $this->db->commit();
            }

            return [
                'success' => true,
                'message' => 'تغییر وضعیت با موفقیت انجام شد.',
                'data' => $callbackResult
            ];

        } catch (\Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('state_machine.transition_failed', [
                'entity' => $entity,
                'id' => $id,
                'new_status' => $newStatus,
                'error' => $e->getMessage()
            ]);
            return ['success' => false, 'message' => 'خطای سرور.'];
        }
    }
}
