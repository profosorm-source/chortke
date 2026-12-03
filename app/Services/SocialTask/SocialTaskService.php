<?php

declare(strict_types=1);

namespace App\Services\SocialTask;

use App\Models\SocialTaskModel;
use App\Services\Gamification\TrustService;
use App\Enums\ModuleContext;
use App\Enums\ScoreDomain;
use App\Services\ScoreService;
use App\Services\Shared\IdempotencyService;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;
use App\Services\User\UserService;
use App\Services\OutboxService;
use App\Services\Interaction\RatingService as InteractionRatingService;
use App\Services\SocialAccountService;
use App\Models\SocialTaskAnalyticsModel;
use App\Services\AntiFraud\TaskExecutionEvaluatorService;

/**
 * SocialTaskService
 *
 * هماهنگ‌کننده اصلی ماژول SocialTask.
 */
/**
 * @phpstan-type SocialTaskInput array<string, mixed>
 * @phpstan-type SocialTaskFilters array<string, mixed>
 * @phpstan-type SocialTaskResult array{success: bool, message: string, ...}
 * @phpstan-type StartExecutionResult array{success: bool, message: string, execution_id?: int, status?: string, expected_time?: int, target_url?: mixed, task_type?: string, rate_limit_seconds?: int}
 * @phpstan-type SocialTaskListResult array{tasks: list<\stdClass>, restriction_level: string, trust_score: float}
 * @phpstan-type AdminListResult array{0: list<\stdClass>, 1: int}
 * @phpstan-type ExecutionRow object{id: int|string, ad_id: int|string, executor_id: int|string, status: string, task_type?: string|null, decision?: string|null}
 * @phpstan-type AdRow object{id: int|string, user_id: int|string, price_per_task: int|float|string, currency: string, status: string}
 */
class SocialTaskService
{
    // تسک‌های یوتیوب جدا هستند
    private const EXCLUDED_PLATFORMS_FROM_SOCIAL = ['youtube'];

    private \App\Contracts\LoggerInterface $logger;
    private SocialTaskModel $model;
    private SocialAccountService $socialAccountService;
    private \Core\Database $db;
    private TrustService $trust;
    private SilentAntiFraudService $antiFraud;
    private UserService $userService;
    private \Core\Container $container;
    private \App\Services\Ads\AdsBudgetSettlementService $adsBudgetSettlementService;
    private \App\Services\AdSystemManager $adSystemManager;
    private InteractionRatingService $interactionRatingService;
    private ScoreService $scoreService;
    private IdempotencyService $idempotencyService;
    private ?\App\Jobs\SocialTask\StartSocialTaskExecutionJob $startExecutionJob;
    private ?\App\Jobs\SocialTask\SubmitSocialTaskExecutionJob $submitExecutionJob;
    private ?\App\Jobs\SocialTask\ApproveSocialTaskExecutionJob $approveJob;
    private ?\App\Jobs\SocialTask\RejectSocialTaskExecutionJob $rejectJob;

    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        SocialTaskModel $model,
        TrustService $trust,
        SilentAntiFraudService $antiFraud,
        UserService $userService,
        SocialAccountService $socialAccountService,
        InteractionRatingService $interactionRatingService,
        ScoreService $scoreService,
        IdempotencyService $idempotencyService,
        \Core\Container $container,
        \App\Services\Ads\AdsBudgetSettlementService $adsBudgetSettlementService,
        \App\Services\AdSystemManager $adSystemManager,
        ?\App\Contracts\OutboxServiceInterface $outbox = null,
        ?\App\Jobs\SocialTask\StartSocialTaskExecutionJob $startExecutionJob = null,
        ?\App\Jobs\SocialTask\SubmitSocialTaskExecutionJob $submitExecutionJob = null,
        ?\App\Jobs\SocialTask\ApproveSocialTaskExecutionJob $approveJob = null,
        ?\App\Jobs\SocialTask\RejectSocialTaskExecutionJob $rejectJob = null,
    ) {
        unset($outbox);
        $this->logger = $logger;
        $this->model = $model;
        $this->db = $model->getDb();
        $this->trust = $trust;
        $this->antiFraud = $antiFraud;
        $this->userService = $userService;
        $this->socialAccountService = $socialAccountService;
        $this->interactionRatingService = $interactionRatingService;
        $this->scoreService = $scoreService;
        $this->idempotencyService = $idempotencyService;
        $this->container = $container;
        $this->adsBudgetSettlementService = $adsBudgetSettlementService;
        $this->adSystemManager = $adSystemManager;
        $this->startExecutionJob = $startExecutionJob;
        $this->submitExecutionJob = $submitExecutionJob;
        $this->approveJob = $approveJob;
        $this->rejectJob = $rejectJob;
    }

    /** @return SocialTaskResult */
    private function normalizeSocialResult(mixed $result, string $fallback = 'عملیات تسک اجتماعی انجام نشد'): array
    {
        if (!is_array($result)) {
            throw new \UnexpectedValueException('Social-task command must return an associative result array');
        }
        foreach (array_keys($result) as $key) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException('Social-task command result must use string keys');
            }
        }
        $result['success'] = (bool)($result['success'] ?? false);
        $result['message'] = is_string($result['message'] ?? null) ? $result['message'] : $fallback;
        /** @var SocialTaskResult $result */
        return $result;
    }

    /** @param array<string, mixed> $result */
    private function resultMessage(array $result, string $fallback): string
    {
        return is_string($result['message'] ?? null) ? $result['message'] : $fallback;
    }

    /** @param SocialTaskInput $input */
    private function inputString(array $input, string $key, string $default = ''): string
    {
        $value = $input[$key] ?? null;
        return is_scalar($value) ? trim((string)$value) : $default;
    }

    /** @param SocialTaskInput $input */
    private function inputDecimal(array $input, string $key, string $default = '0'): string
    {
        $value = $input[$key] ?? null;
        if (!is_scalar($value)) return $default;
        $value = trim((string)$value);
        return $value !== '' && is_numeric($value) ? $value : $default;
    }

    /** @param SocialTaskInput $input */
    private function inputPositiveInt(array $input, string $key, int $default = 0): int
    {
        $value = $input[$key] ?? null;
        return is_scalar($value) && is_numeric((string)$value) ? max(0, (int)$value) : $default;
    }

    /** @return ExecutionRow */
    private function requireExecutionRow(object $execution): object
    {
        $values = get_object_vars($execution);
        foreach (['id', 'ad_id', 'executor_id', 'status'] as $key) {
            if (!array_key_exists($key, $values) || !is_scalar($values[$key])) {
                throw new \UnexpectedValueException("Invalid social-task execution row: {$key}");
            }
        }
        /** @var ExecutionRow $execution */
        return $execution;
    }

    /** @return AdRow */
    private function requireAdRow(object $ad): object
    {
        $values = get_object_vars($ad);
        foreach (['id', 'user_id', 'price_per_task', 'currency', 'status'] as $key) {
            if (!array_key_exists($key, $values) || !is_scalar($values[$key])) {
                throw new \UnexpectedValueException("Invalid social-task ad row: {$key}");
            }
        }
        /** @var AdRow $ad */
        return $ad;
    }

    /**
     * لیست تسک‌های فعال برای کاربر با اعمال فیلتر نامحسوس
     */
    /**
         * @param SocialTaskFilters $filters
         * @return SocialTaskListResult
         */
    public function getTasksForExecutor(int $userId, array $filters = [], int $limit = 20): array
    {
        $restriction = $this->antiFraud->getRestrictionLevel($userId);
        $effectiveLimit = $this->antiFraud->filterTaskCount($userId, $limit);

        // Construction of Clean Filter Map for centralized Filterable Trait processing
        $mappedFilters = [];

        $platform = $this->inputString($filters, 'platform');
        if ($platform !== '') $mappedFilters['platform'] = $platform;
        $taskType = $this->inputString($filters, 'task_type');
        if ($taskType !== '') $mappedFilters['task_type'] = $taskType;
        $minimumReward = $this->inputDecimal($filters, 'min_reward');
        if (bccomp($minimumReward, '0', 8) > 0) $mappedFilters['min_reward'] = $minimumReward;
        $maximumReward = $this->inputDecimal($filters, 'max_reward');
        if (bccomp($maximumReward, '0', 8) > 0) $mappedFilters['max_reward'] = $maximumReward;

        $medianReward = $this->model->getMedianReward();
        // FIX-MARKET-CAP: وقتی جدول ads خالی است (محیط تازه/بدون بنر)، میانه 0 برمی‌گردد
        // و budget_cap به «price <= 0» تبدیل می‌شد → کل بازار تسک‌ها بی‌دلیل خالی نمایش
        // داده می‌شد. cap فقط وقتی اعمال شود که میانه معتبر (> 0) باشد.
        if ($medianReward > 0 && empty($filters['is_mobile'])) {
            $mappedFilters['budget_cap'] = $medianReward;
        }

        $search = $this->inputString($filters, 'search');
        if ($search !== '') $mappedFilters['search'] = $search;

        $orderBy = match ($this->inputString($filters, 'sort', 'random')) {
            'price_desc' => 'sa.price_per_task DESC',
            'price_asc'  => 'sa.price_per_task ASC',
            'newest'     => 'sa.created_at DESC',
            default      => 'RAND()',
        };

        // High level secure dispatch to overhauled Model method
        $tasks = $this->model->getActiveAds(
            $userId,
            $mappedFilters,
            $orderBy,
            $effectiveLimit,
            self::EXCLUDED_PLATFORMS_FROM_SOCIAL
        );

        // ✅ FIX N+1 QUERY: Fetch trust score once, not per task
        $userObj = $this->userService->findById($userId);
        $userTrustScore = $userObj ? $this->trust->getTrustScore($userObj, ModuleContext::SOCIAL_TASKS) : 50.0;

        foreach ($tasks as &$task) {
            if (!$task instanceof \stdClass || !isset($task->price_per_task) || !is_scalar($task->price_per_task)) {
                throw new \UnexpectedValueException('Active social-task query returned an invalid row');
            }
            // FIX-R60-T28-15: ارزِ پاداش از ردیف تسک می‌آید — هاردکدِ IRT در
            // adjustedReward مبلغ USDT را با مقیاس/رندِ ریالی می‌شکست.
            $taskCurrency = isset($task->currency) && is_scalar($task->currency)
                ? strtoupper(str_value($task->currency))
                : 'IRT';
            $task->display_reward = $this->antiFraud->adjustedReward($userId, (string)$task->price_per_task, $taskCurrency);
            $task->trust_display = $userTrustScore;
        }
unset($task);

        return [
            'tasks' => $tasks,
            'restriction_level' => is_string($restriction['level'] ?? null) ? $restriction['level'] : 'normal',
            'trust_score' => $userTrustScore, // Use same cached value
        ];
    }

    /**
     * @param SocialTaskInput $data
     * @return SocialTaskResult
     */
    public function createTask(int $advertiserId, array $data): array
    {
        $platform = $this->inputString($data, 'platform', 'instagram');
        if (in_array($platform, self::EXCLUDED_PLATFORMS_FROM_SOCIAL, true)) {
            return ['success' => false, 'message' => 'تسک YouTube از SocialTask جدا است.'];
        }

        $taskType = $this->inputString($data, 'task_type', 'follow');
        $targetUrl = $this->inputString($data, 'target_url', $this->inputString($data, 'link', ''));
        $reward = $this->inputDecimal($data, 'reward_amount', $this->inputDecimal($data, 'price_per_task', '0'));
        $quantity = $this->inputPositiveInt($data, 'total_quantity', $this->inputPositiveInt($data, 'total_count', 0));
        $currency = $this->inputString($data, 'currency', 'irt');

        if ($targetUrl === '' || bccomp($reward, '0', 8) <= 0 || $quantity <= 0) {
            return ['success' => false, 'message' => 'اطلاعات مالی یا هدف تسک معتبر نیست.'];
        }

        // Financial hold, ad creation and escrow binding are one atomic flow in
        // AdSystemManager. The outer idempotency key makes a repeated HTTP request
        // replay the same result instead of allocating a second campaign hold.
        $idempotencyKey = $this->inputString($data, 'idempotency_key');
        if ($idempotencyKey === '') {
            return ['success' => false, 'message' => 'کلید یکتای ایجاد تسک الزامی است.'];
        }
        $payload = [
            'platform' => $platform,
            'task_type' => $taskType,
            'target_url' => $targetUrl,
            'reward_amount' => $reward,
            'total_quantity' => $quantity,
            'currency' => $currency,
        ];
        try {
            $result = $this->idempotencyService->execute(
                'social_task.create',
                $advertiserId,
                $payload,
                function () use ($advertiserId, $platform, $taskType, $targetUrl, $reward, $quantity, $currency, $data): array {
                    $created = $this->adSystemManager->create('social_task', $advertiserId, [
                        'platform' => $platform,
                        'task_type' => $taskType,
                        'title' => $this->inputString($data, 'title', "تسک {$taskType}"),
                        'description' => $this->inputString($data, 'description', ''),
                        'link' => $targetUrl,
                        'target_url' => $targetUrl,
                        'price_per_task' => $reward,
                        'total_count' => $quantity,
                        'total_budget' => bcmul($reward, (string)$quantity, 8),
                        'currency' => $currency,
                    ]);
                    $adId = $created['ad_id'];
                    return [
                        'success' => true,
                        'message' => 'تسک اجتماعی ایجاد شد و بودجه در escrow مرکزی نگهداری شد.',
                        'task_id' => (int)$adId,
                        'ad_id' => (int)$adId,
                    ];
                },
                $idempotencyKey
            );
            return $this->normalizeSocialResult($result);
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $advertiserId, [
                'operation' => 'social_task.createTask',
            ]);
            return ['success' => false, 'message' => 'خطا در ایجاد تسک: ' . $e->getMessage()];
        }
    }

    private function startExecutionJob(): \App\Jobs\SocialTask\StartSocialTaskExecutionJob
    {
        if ($this->startExecutionJob !== null) {
            return $this->startExecutionJob;
        }
        $job = $this->container->make(\App\Jobs\SocialTask\StartSocialTaskExecutionJob::class);
        if (!$job instanceof \App\Jobs\SocialTask\StartSocialTaskExecutionJob) {
            throw new \RuntimeException('StartSocialTaskExecutionJob container binding is invalid');
        }
        return $job;
    }

    private function submitExecutionJob(): \App\Jobs\SocialTask\SubmitSocialTaskExecutionJob
    {
        if ($this->submitExecutionJob !== null) {
            return $this->submitExecutionJob;
        }
        $job = $this->container->make(\App\Jobs\SocialTask\SubmitSocialTaskExecutionJob::class);
        if (!$job instanceof \App\Jobs\SocialTask\SubmitSocialTaskExecutionJob) {
            throw new \RuntimeException('SubmitSocialTaskExecutionJob container binding is invalid');
        }
        return $job;
    }

    private function approveExecutionJob(): \App\Jobs\SocialTask\ApproveSocialTaskExecutionJob
    {
        if ($this->approveJob !== null) {
            return $this->approveJob;
        }
        $job = $this->container->make(\App\Jobs\SocialTask\ApproveSocialTaskExecutionJob::class);
        if (!$job instanceof \App\Jobs\SocialTask\ApproveSocialTaskExecutionJob) {
            throw new \RuntimeException('ApproveSocialTaskExecutionJob container binding is invalid');
        }
        return $job;
    }

    private function rejectExecutionJob(): \App\Jobs\SocialTask\RejectSocialTaskExecutionJob
    {
        if ($this->rejectJob !== null) {
            return $this->rejectJob;
        }
        $job = $this->container->make(\App\Jobs\SocialTask\RejectSocialTaskExecutionJob::class);
        if (!$job instanceof \App\Jobs\SocialTask\RejectSocialTaskExecutionJob) {
            throw new \RuntimeException('RejectSocialTaskExecutionJob container binding is invalid');
        }
        return $job;
    }

    /**
         * @param SocialTaskInput $data
         * @return SocialTaskResult
         */
    public function executeTask(int $userId, array $data): array
    {
        return $this->startExecution($userId, $this->inputPositiveInt($data, 'ad_id', $this->inputPositiveInt($data, 'task_id', 0)), $data);
    }

    /** @return SocialTaskResult */
    public function adminRejectAd(int $adminId, int $adId, string $reason): array
    {
        // PRIMARY: admin SocialTask reject delegates to unified Ads settlement so campaign escrow is refunded.
        $reason = trim((string)$reason) !== '' ? trim((string)$reason) : 'رد از پنل تخصصی SocialTask';
        try {
            $result = $this->adsBudgetSettlement()->applyAdminAction($adId, 'reject', $adminId, $reason);
            return [
                'success' => (bool)($result['success'] ?? false),
                'message' => $this->resultMessage($result, !empty($result['success']) ? 'تبلیغ با موفقیت رد شد' : 'رد تبلیغ انجام نشد'),
                'refund' => $result['refund_amount'] ?? 0,
            ];
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, [
                'operation' => 'social_task.adminRejectAd',
                'ad_id'     => $adId,
            ]);
            return ['success' => false, 'message' => 'خطا در رد تبلیغ: ' . $e->getMessage()];
        }
    }

    /** @return SocialTaskResult */
    public function adminCancelAd(int $adminId, int $adId): array
    {
        // PRIMARY: cancel delegates to unified Ads settlement. The old Saga path referenced a non-existing context and
        // dispatched refund events without reliably settling social_task_budget escrow.
        try {
            $result = $this->adsBudgetSettlement()->applyAdminAction($adId, 'cancel', $adminId, 'لغو از پنل تخصصی SocialTask');
            return [
                'success' => (bool)($result['success'] ?? false),
                'message' => $this->resultMessage($result, !empty($result['success']) ? 'تبلیغ لغو شد' : 'لغو تبلیغ انجام نشد'),
                'refund' => $result['refund_amount'] ?? 0,
                'currency' => 'irt',
            ];
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, [
                'operation' => 'social_task.adminCancelAd',
                'ad_id'     => $adId,
            ]);
            return ['success' => false, 'message' => 'خطا در لغو تبلیغ: ' . $e->getMessage()];
        }
    }

    /** @return SocialTaskResult */
    public function adminFlagExecution(int $adminId, int $executionId, string $note = ''): array
    {
        try {
            $exec = $this->model->getExecutionById($executionId);
            if (!$exec) return ['success' => false, 'message' => 'اجرا یافت نشد'];
            $exec = $this->requireExecutionRow($exec);

            if (in_array($exec->status, ['expired', 'cancelled'], true)) {
                return ['success' => false, 'message' => 'این اجرا قابل علامت‌گذاری نیست'];
            }

            $this->model->flagExecution($executionId, $note);
            return ['success' => true, 'message' => 'اجرا برای بررسی علامت‌گذاری شد'];
        } catch (\Throwable $e) {
            // LOW-12: Log exceptions inside catch blocks to preserve diagnostic records
            $this->logger->error('social.execution.flagging_failed', [
                'execution_id' => $executionId,
                'admin_id'     => $adminId,
                'error'        => $e->getMessage()
            ]);
            return ['success' => false, 'message' => 'خطا در علامت‌گذاری اجرا'];
        }
    }

    /** @return SocialTaskResult */
    public function adminOverrideExecution(int $adminId, int $executionId, string $decision, string $reason): array
    {
        try {
            if (!in_array($decision, ['approved', 'soft_approved', 'rejected'], true)) {
                return ['success' => false, 'message' => 'تصمیم معتبر نیست'];
            }

            $reason = trim((string)$reason);
            if ($reason === '') return ['success' => false, 'message' => 'دلیل override الزامی است'];

            // 🛡️ S27D-F1 (FIX-R18B — restore): override ادمین از همان موتور تراکنشی
            // escrow-محورِ مسیر عادی می‌گذرد — handleAdminOverride روی جاب‌های
            // Approve/Reject. پیش از این override فقط status را آپدیت می‌کرد و
            // رویداد فانتوم social_task.reward_approved را «از هیچ‌جا» emit می‌کرد
            // (مجری هرگز پول واقعی از اسکرو نمی‌گرفت؛ listener مسیر deposit از
            // جیب پلتفرم بود بدون burn کارمزد). اکنون: approve/soft_approved →
            // پاداش از اسکرو با fee-burn (fail-closed بدون اسکرو)، rejected →
            // رد تراکنشی با متادیتای override. کلیدهای idempotency
            // socialTaskReward/socialTaskFee از پرداخت مضاعف جلوگیری می‌کنند.
            if ($decision === 'rejected') {
                return $this->normalizeSocialResult($this->rejectExecutionJob()->handleAdminOverride($executionId, $adminId, $reason));
            }

            return $this->normalizeSocialResult($this->approveExecutionJob()->handleAdminOverride($executionId, $adminId, $decision, $reason));
        } catch (\Throwable $e) {
            $this->logger->error('social.admin_override_execution_failed', [
                'admin_id' => $adminId,
                'execution_id' => $executionId,
                'error' => $e->getMessage()
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, [
                'operation'    => 'social_task.adminOverrideExecution',
                'execution_id' => $executionId,
                'decision'     => $decision,
            ]);
            return ['success' => false, 'message' => 'خطا در override تصمیم'];
        }
    }

    /** @return SocialTaskResult */
    public function adminAdjustTrust(int $adminId, int $userId, float $delta, string $reason): array
    {
        try {
            $reason = trim((string)$reason);
            if ($reason === '') return ['success' => false, 'message' => 'دلیل الزامی است'];
            if ($delta == 0.0) return ['success' => false, 'message' => 'مقدار تغییر نمی‌تواند صفر باشد'];

            $executorObj = $this->userService->findById($userId);
            if (!$executorObj) {
                return ['success' => false, 'message' => 'کاربر یافت نشد'];
            }

            $domain = ScoreDomain::dynamicDomain(ScoreDomain::PREFIX_TRUST, ModuleContext::SOCIAL_TASKS);
            $oldTrust = $this->scoreService->getScore('user', $userId, $domain);
            $applied = $this->scoreService->applyDelta(
                'user', $userId, $domain, $delta, 'manual_adjustment',
                ['reason' => $reason, 'admin_id' => $adminId],
                'social_task:manual_trust:' . $adminId . ':' . $userId . ':' . hash('sha256', $reason . '|' . $delta)
            );
            if (!$applied) throw new \RuntimeException('اعمال تغییر امتیاز اعتماد ناموفق بود');
            $newTrust = $this->scoreService->getScore('user', $userId, $domain);

            return ['success' => true, 'message' => 'امتیاز اعتماد با موفقیت تغییر کرد', 'old_trust' => $oldTrust, 'new_trust' => $newTrust];
        } catch (\Throwable $e) {
            $this->logger->error('social.admin_adjust_trust_failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, [
                'operation' => 'social_task.adminAdjustTrust',
                'user_id'   => $userId,
                'delta'     => $delta,
            ]);
            return ['success' => false, 'message' => 'خطا در تغییر امتیاز اعتماد'];
        }
    }


    /**
     * FIX-R36-W1 (F-A10-01): سقف منطقی هر سیگنال ادعایی کلاینت «در هر فراخوانی».
     * پمپاژ (مثلاً active_time=1e9 در یک POST) عملاً ناممکن می‌شود؛ جمعِ تجمعی
     * هم در مسیر submit با clamp به serverElapsed کنترل می‌شود (SubmitSocialTaskExecutionJob).
     */
    private const BEHAVIOR_SIGNAL_CALL_CAPS = [
        'tap_count' => 500, 'swipe_count' => 500, 'scroll_count' => 800,
        'touch_pauses' => 300, 'touch_timing_variance' => 1000,
        'scroll_speed_variance' => 1000, 'scroll_pauses' => 300,
        'session_duration' => 600, 'active_time' => 600, 'expected_time' => 7200,
        'reconnect_count' => 50, 'app_blur_count' => 100,
        'max_blur_duration' => 7200000, 'avg_action_delay_ms' => 600000,
        'hesitation_count' => 300, 'natural_delay_count' => 300,
    ];

    /** FIX-R36-W1 (F-A10-01): سقف تعداد فراخوانی ثبت سیگنال به‌ازای هر اجرا */

    /**
     * FIX-R60-T28-15: نوع تسکِ یک اجرا از دید سرور — برای تزریق به تحلیل
     * رفتار (قاعدهٔ bot_no_interaction نباید تسک‌های منفعلِ تماشا را ربات
     * بشمارد). خواندن best-effort: اجرای ناموجود = رشتهٔ خالی.
     */
    public function getExecutionTaskType(int $executionId): string
    {
        try {
            $exec = $this->model->getExecutionById($executionId, false);
            if ($exec instanceof \stdClass && isset($exec->task_type) && is_scalar($exec->task_type)) {
                return str_value($exec->task_type);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('social_task.task_type_lookup_failed', ['execution_id' => $executionId, 'error' => $e->getMessage()]);
        }
        return '';
    }

    private const BEHAVIOR_SIGNAL_MAX_CALLS = 40;

    /** @param SocialTaskInput $signals */
    public function recordBehaviorSignals(int $executionId, int $userId, array $signals): bool
    {
        // 🛡️ FIX-10a-F3 (R10 audit P2): خواندن/ادغام/نوشتن behavior_data اکنون اتمیک است —
        // قفلِ ردیف اجرا (FOR UPDATE) درون یک تراکنش. پیش از این، شمارندهٔ _call_count و
        // JSONِ سیگنال‌ها با read/modify/write بی‌قفل به‌روز می‌شدند و درخواست‌های همزمان
        // می‌توانستند سقفِ ضد-پمپاژ (BEHAVIOR_SIGNAL_MAX_CALLS) را دور بزنند یا merge
        // سیگنال‌های همدیگر را گم کنند. تراکنش روی deadlock بازآزمایی می‌شود
        // (Database::transactional) و کلید مالکیتِ اجرا درون قفل بررسی می‌شود.
        try {
            return (bool)$this->db->transactional(function () use ($executionId, $userId, $signals) {
                $exec = $this->model->getExecutionById($executionId, true); // FOR UPDATE — قفل ردیف
                if (!$exec) return false;
                $exec = $this->requireExecutionRow($exec);
                if ((int)$exec->executor_id !== $userId) return false;

                $behaviorData = $this->model->getBehaviorData($executionId);
                $prevData = $behaviorData ? (array)(json_decode($behaviorData, true) ?? []) ?: [] : [];

                // FIX-R36-W1 (F-A10-01): سقف تعداد فراخوانی — رقابت در تعداد درخواست‌های
                // پمپاژ هم بدون ترمز نباشد؛ فراتر از سقف، سیگنال جدیدی ثبت نمی‌شود (fail-closed).
                // FIX-10a-F3: اکنون این شمارش زیر قفل ردیف است و رقابتی نیست.
                $callCount = int_value($prevData['_call_count'] ?? 0) + 1;
                if ($callCount > self::BEHAVIOR_SIGNAL_MAX_CALLS) {
                    $this->logger->warning('social.behavior_signal_call_cap', [
                        'execution_id' => $executionId,
                        'user_id'      => $userId,
                    ]);
                    return false;
                }

                $merged = $this->mergeBehaviorSignals($prevData, $signals);
                $merged['_call_count'] = $callCount;
                $encoded = json_encode($merged, JSON_UNESCAPED_UNICODE);
                if (!is_string($encoded)) return false;
                $this->model->updateExecutionBehavior($executionId, $encoded);

                return true;
            });
        } catch (\Throwable $e) {
            $this->logger->warning('social.behavior_signal_record_failed', [
                'execution_id' => $executionId,
                'user_id'      => $userId,
                'error'        => $e->getMessage(),
            ]);
            return false;
        }
    }

        /**
         * @param SocialTaskInput $context
         * @return StartExecutionResult
         */
    public function startExecution(int $userId, int $adId, array $context = []): array
    {
        // FIX-R36-W2-F (F-A14-02): گیت شایستگیِ درآمد تسک اجتماعی — تا امروز شروع
        // اجرا هیچ رابطه‌ای با حساب‌های اجتماعیِ ثبت‌شدهٔ کاربر نداشت (ثبت هندلِ
        // شخص ثالث با متریک‌های خوداظهاری ممکن بود و درآمد هم بدون هیچ حسابی
        // باز بود). اکنون شروع اجرای تسکِ پلتفرم X فقط با حسابِ «تایید‌شده»
        // (status='verified' — گام اثبات مالکیت = بازبینی ادمین در
        // SocialAccountService::verify) مجاز است؛ حسابِ در-انتظار/رد‌شده با پیام
        // روشن مسدود می‌شود (وضعیت pending-verification برای کاربر قابل‌مشاهده است).
        $eligibility = $this->enforceVerifiedAccountEligibility($userId, $adId);
        if ($eligibility !== null) {
            /** @var StartExecutionResult $eligibility */
            return $eligibility;
        }

        $job = $this->startExecutionJob();
        /** @var SocialTaskResult $normalized */
        $normalized = $this->normalizeSocialResult($job->handle($userId, $adId, $context));
        /** @var array<string, mixed> $normalizedValues */
        $normalizedValues = $normalized;
        $result = [
            'success' => $normalized['success'],
            'message' => $normalized['message'],
        ];
        /** @var StartExecutionResult $result */
        if (isset($normalizedValues['execution_id']) && is_int($normalizedValues['execution_id'])) {
            $result['execution_id'] = $normalizedValues['execution_id'];
        }
        if (isset($normalizedValues['status']) && is_string($normalizedValues['status'])) {
            $result['status'] = $normalizedValues['status'];
        }
        if (isset($normalizedValues['expected_time']) && is_int($normalizedValues['expected_time'])) {
            $result['expected_time'] = $normalizedValues['expected_time'];
        }
        if (array_key_exists('target_url', $normalizedValues)) {
            $result['target_url'] = $normalizedValues['target_url'];
        }
        if (isset($normalizedValues['task_type']) && is_string($normalizedValues['task_type'])) {
            $result['task_type'] = $normalizedValues['task_type'];
        }
        if (isset($normalizedValues['rate_limit_seconds']) && is_int($normalizedValues['rate_limit_seconds'])) {
            $result['rate_limit_seconds'] = $normalizedValues['rate_limit_seconds'];
        }

        if ($result['success']) {
            $executionId = isset($result['execution_id']) ? $result['execution_id'] : null;
            if (!is_int($executionId) || $executionId <= 0) {
                throw new \UnexpectedValueException('Successful social-task start result must contain a positive execution_id');
            }
            $result['execution_id'] = $executionId;
        }

        return $result;
    }

    /**
     * FIX-R36-W2-F (F-A14-02): گیت شایستگی حساب اجتماعی برای شروع اجرای تسک.
     *
     * @return array<string, mixed>|null null = مجاز به ادامه؛ در غیر این صورت
     *         نتیجهٔ fail آمادهٔ JSON با پیام فارسیِ روشن (ثبت‌نشنده / در-انتظار-تایید / رد‌شده).
     */
    private function enforceVerifiedAccountEligibility(int $userId, int $adId): ?array
    {
        try {
            $ad = $this->model->getAdById($adId);
        } catch (\Throwable $e) {
            $this->logger->warning('social_task.eligibility_ad_lookup_failed', [
                'user_id' => $userId,
                'ad_id'   => $adId,
                'error'   => $e->getMessage(),
            ]);
            // fail-open برای خودِ یافتنِ تبلیغ: جابِ شروعِ اجرا خودش «یافت نشد» را
            // استاندارد برمی‌گرداند؛ گیت فقط مسئول پلتفرم‌دارانِ واقعی است.
            return null;
        }

        if (!is_object($ad)) {
            return null;
        }

        $platform = strtolower(trim(is_scalar($ad->platform ?? null) ? (string)$ad->platform : ''));
        if ($platform === '' || in_array($platform, self::EXCLUDED_PLATFORMS_FROM_SOCIAL, true)) {
            return null;
        }

        foreach ($this->socialAccountService->getVerifiedByUser($userId) as $account) {
            if (strtolower(trim((string)$account->platform)) === $platform) {
                return null; // حساب تایید‌شده روی این پلتفرم دارد
            }
        }

        // حالت‌های «چرا مسدود شد» — پیام‌های مجزا تا وضعیت pending-verification
        // برای کاربر شفاف باشد (نه یک «خطای عمومی»).
        foreach ($this->socialAccountService->getByUser($userId) as $account) {
            if (strtolower(trim((string)$account->platform)) !== $platform) {
                continue;
            }
            $status = (string)($account->status ?? '');
            if ($status === 'rejected') {
                return ['success' => false, 'message' => 'حساب اجتماعی شما در این پلتفرم رد شده است. پس از اصلاح و تایید مجدد می‌توانید تسک‌های این پلتفرم را انجام دهید.'];
            }
            return ['success' => false, 'message' => 'حساب اجتماعی شما در این پلتفرم هنوز تایید نشده است. پس از تایید ادمین می‌توانید تسک‌های این پلتفرم را انجام دهید و درآمد کسب کنید.'];
        }

        return ['success' => false, 'message' => 'برای انجام تسک‌های این پلتفرم ابتدا باید حساب اجتماعی خود را ثبت کنید و تاییدیه مالکیت دریافت کنید.'];
    }


    /**
     * Section 8.2 — Idempotent shim. Repeated submits for the same
     * (userId, executionId) return the same cached result.
     */
    /**
         * @param SocialTaskInput $payload
         * @return SocialTaskResult
         */
    public function submitExecution(int $userId, int $executionId, array $payload = []): array
    {
        $job = $this->submitExecutionJob();
        return $this->normalizeSocialResult($job->handle($userId, $executionId, $payload));
    }

    /**
     * API compatibility alias used by SocialTaskApiController routes.
     */
    /**
         * @param SocialTaskInput $context
         * @return SocialTaskResult
         */
    public function startTask(int $userId, int $adId, array $context = []): array
    {
        return $this->startExecution($userId, $adId, $context);
    }

    /**
     * API compatibility alias used by SocialTaskApiController routes.
     */
    /**
         * @param SocialTaskInput $payload
         * @return SocialTaskResult
         */
    public function submitTask(int $userId, int $executionId, array $payload = []): array
    {
        return $this->submitExecution($userId, $executionId, $payload);
    }


    /** @return SocialTaskResult */
    public function advertiserApprove(int $advertiserId, int $executionId): array
    {
        $job = $this->approveExecutionJob();
        return $this->normalizeSocialResult($job->handle($advertiserId, $executionId));
    }


    /** @return SocialTaskResult */
    public function advertiserReject(int $advertiserId, int $executionId, string $reason): array
    {
        $job = $this->rejectExecutionJob();
        return $this->normalizeSocialResult($job->handle($advertiserId, $executionId, $reason));
    }


        public function getAdById(int $adId): ?object
    {
        return $this->model->getAdById($adId);
    }

    /** @return list<\App\Models\SocialAccount> */
    public function getUserAccounts(int $userId): array
    {
        return $this->socialAccountService->getByUser($userId);
    }

    /** @return SocialTaskResult */
    public function addAccount(int $userId, string $platform, string $username, string $accessToken = ''): array
    {
        return $this->normalizeSocialResult($this->socialAccountService->register($userId, [
            'platform' => $platform,
            'account_handle' => $username,
            'access_token' => $accessToken,
        ]));
    }

    public function getExecutionById(int $executionId): ?object
    {
        return $this->model->getExecutionById($executionId);
    }

    public function getExecutionWithAd(int $executionId, int $userId): ?\stdClass
    {
        return $this->model->getExecutionWithAd($executionId, $userId);
    }

    public function getExecutorStats(int $userId): object
    {
        return $this->model->getExecutorStats($userId) ?: (object)['total' => 0, 'approved' => 0, 'soft_approved' => 0, 'rejected' => 0, 'avg_score' => 0, 'success_rate' => 0];
    }

    public function getAdvertiserAdStats(int $advertiserId, int $adId): ?object
    {
        return $this->model->getAdvertiserAdStats($adId, $advertiserId);
    }

    /** @return list<\stdClass> */
    public function getExecutorHistory(int $userId, int $limit = 20, int $offset = 0): array
    {
        return $this->model->getExecutorHistory($userId, $limit, $offset);
    }

    /**
     * R25-C: تعداد کل ردیف‌های تاریخچهٔ مجری — برای صفحه‌بندی واقعی
     * (جایگزین هیوریستیک count===20 در ویو). FROM/JOIN/WHERE عیناً
     * هم‌سان با getExecutorHistory است (SocialTaskAnalyticsModel::getExecutorHistory)
     * تا total همیشه با ردیف‌های نمایش‌داده‌شده یکی باشد.
     */
    public function countExecutorHistory(int $userId): int
    {
        return (int)($this->db->fetchColumn(
            "SELECT COUNT(*)
             FROM social_task_executions ste
             JOIN ads sa ON sa.id = ste.ad_id
             WHERE ste.executor_id = ?",
            [$userId]
        ) ?: 0);
    }

    /**
     * FIX-R15C (M#1): processAutoApprovals حذف شد — dead code با تلهٔ واقعی.
     * grep کل پروژه: صفر caller (فقط تعریف). متد submitted→approved را بعد از 72h
     * بدون تسویهٔ escrow/payment انجام می‌داد؛ اگر روزی از cron صدا زده می‌شد
     * خروجی اجرا بدون پول تسویه می‌شد. مسیر واقعی auto-approve امتیازیِ
     * SubmitSocialTaskExecutionJob (score-based) و settlement واقعی در
     * SocialTaskApprovalReminderJob است — این متد جایگزین‌نشده حذف شد.
     */




    private function sanitizeSearch(string $str): string
    {
        return (string)preg_replace('/[^\p{L}\p{N}\s]/u', '', $str) ?: '';
    }

    /**
     * @param SocialTaskInput $prev
     * @param SocialTaskInput $new
     * @return SocialTaskInput
     */
    private function mergeBehaviorSignals(array $prev, array $new): array
    {
        foreach ($new as $key => $value) {
            // FIX-CAMERA-E2E-BEACON (بازبینی وریفایر دوربین ۲۰۲۶-۱۰-۲۶): کلاینت مرجع
            // (usersocialtasksexecute.js) در هر بیکن «اسنپشات تجمعی» می‌فرستد —
            // session_duration=activeTime (کل ثانیه‌های جلسه)، tap_count/scroll_count
            // شمارندهٔ کل از شروع صفحه. ادغامِ جمعیِ قبلی مقدارها را ×تعداد-بیکن باد
            // می‌کرد (نمونهٔ زنده: بیکن‌های ۴+۲۰+۴۰+۴۳ → session_duration=۱۰۷ برای
            // جلسهٔ واقعی ~۴۴s) و دو عارضهٔ مشخص داشت:
            //  ۱) farm_exact_timing (abs(session−expected)≤3) برای کلاینت واقعیِ
            //     وب/موبایل‌وب عملاً هرگز روشن نمی‌شد → camera_required از دست
            //     می‌رفت (شکست سیم‌کشی ماشهٔ وریفایر برای کاربران صادق).
            //  ۲) scroll_count/hesitation_count تورم می‌گرفتند → false-positive در
            //     farm_linear_scroll و human_hesitation (که دوربین را بی‌اثر می‌کند).
            // مسیر submit همین امروز array_merge (جایگزینی = اسنپشات) است؛ اینجا
            // نیز همان semantics برقرار می‌شود تا دو مسیر سازگار بمانند. سقف‌های
            // ضد-پمپاژ (BEHAVIOR_SIGNAL_CALL_CAPS) همچنان روی «مقدار ورودی هر
            // فراخوانی» اعمال می‌شوند و clamp سروری active_time در submit پابرجاست.
            if (is_numeric($value) && isset(self::BEHAVIOR_SIGNAL_CALL_CAPS[(string)$key])) {
                $value = min((float)$value, (float)self::BEHAVIOR_SIGNAL_CALL_CAPS[(string)$key]);
            }
            $prev[$key] = $value;
        }
        return $prev;
    }

    /**
     * گزارش تخلف تسک شبکه اجتماعی (سوشیال تسک)
     */
    /** @return SocialTaskResult */
    public function reportTask(int $reporterId, int $adId, string $reason, string $description = ''): array
    {
        $ad = $this->model->getAdById($adId);
        if (!$ad) {
            return ['success' => false, 'message' => 'تسک یافت نشد'];
        }

        // 🛡️ FIX-SOCREPORT-01 (تصمیم «گزینه B» کارفرما — ۲۰۲۶-۱۱-۰۹): قرارداد
        // گزارش سوشیال قوی شد. تا این بچ، قرارداد ضعیفِ وب حفظ می‌شد (فقط
        // «آگهی موجود» + دلیل) و هر کاربر لاگین‌شده می‌توانست به هر کمپین
        // سوشیال — حتی بدون کوچک‌ترین اجرا — گزارش بدهد (گزارش‌بمب/نویز در
        // آلارم ۵گانهٔ ادمین). اکنون قرینهٔ گارد گزارش سئو (ReportSeoTaskJob:
        // «فقط مجری این تسک») + هم‌الگوی گاردهای rateTask همین سرویس:
        //   ۱) مالک کمپین به تسک خودش گزارش نمی‌دهد (تضاد منافع — قرینهٔ rate)؛
        //   ۲) گزارش‌دهنده باید اجرایی از همین تسک داشته باشد — 🛡️
        //      FIX-SOCREPORT2-01 (داوری کارفرما ۲۰۲۶-۱۱-۰۹): اجرا باید
        //      «غیر-pending/غیر-cancelled» باشد، عین متن توافق گزینه B.
        //      pending در جریان زنده گذراست (INSERT→in_progress در همان
        //      تراکنش StartSocialTaskExecutionJob) و cancelled تنها از بلاکِ
        //      FraudGuard می‌آید — یعنی این فیلتر در عمل حسابِ لو-rفته در
        //      ضدتقلب را از کانال گزارش می‌بندد. در عوضِ آن، ردیف‌های
        //      in_progress/submitted/approved/…/rejected همه مجاز می‌مانند. برخلاف
        //      سئو، سوشیال کانال dispute برای اجرای ردشده ندارد (سیستم اختلاف
        //      فقط order/story_order/influencer_order/custom_task_submission را
        //      می‌پوشاند)؛ ردشدهها قربانیان اصلی الگوی «اجرا کن و بی‌پاداش رد
        //      کن»اند و گزارش تنها کانال شکایت آنهاست. غریبهٔ بی‌اجرا ۴۲۲ می‌گیرد.
        if ((int)($ad->user_id ?? 0) === $reporterId) {
            return ['success' => false, 'message' => 'گزارش دادن تسک خودتان مجاز نیست'];
        }

        $anyExecution = $this->db->fetch(
            "SELECT id FROM social_task_executions
             WHERE ad_id = ? AND executor_id = ?
               AND status NOT IN ('pending','cancelled')
             LIMIT 1",
            [$adId, $reporterId]
        );
        if (!$anyExecution) {
            return ['success' => false, 'message' => 'فقط مجری این تسک می‌تواند گزارش ثبت کند'];
        }

        // FIX-R36-W3 (F-A10-10): قبلاً پس از گادِ وجود آگهی، بی‌قیدوشرط
        // «سرویس گزارش‌دهی موقتا در دسترس نیست» برمی‌گشت (استاب مرده) — مسیر
        // گزارش‌دهی درون‌اپیِ تسک اجتماعی هیچ‌چیز ثبت نمی‌کرد. اکنون به
        // Interaction\ReportService (مسیر کانونی، با dedupe اتمیک W2-E2 و آلارم
        // آستانهٔ ضد-flood) تفویض می‌شود؛ هم‌قراردادِ همان rateTask است:
        // interactableType='social_task' + ModuleContext::SOCIAL_TASKS.
        $trimmedReason = trim($reason);
        $trimmedDescription = trim($description);
        if ($trimmedReason === '' && $trimmedDescription === '') {
            return ['success' => false, 'message' => 'دلیل گزارش الزامی است'];
        }

        try {
            /** @var \App\Services\Interaction\ReportService $reportService */
            $reportService = $this->container->make(\App\Services\Interaction\ReportService::class);
            $ok = $reportService->submit(
                $reporterId,
                'social_task',
                $adId,
                ModuleContext::SOCIAL_TASKS,
                $trimmedReason !== '' ? $trimmedReason : 'other',
                $trimmedDescription !== '' ? $trimmedDescription : null
            );
        } catch (\Throwable $e) {
            $this->logger->error('social_task.report_failed', [
                'ad_id' => $adId,
                'reporter_id' => $reporterId,
                'error' => $e->getMessage(),
            ]);
            return ['success' => false, 'message' => 'ثبت گزارش ناموفق بود؛ بعداً تلاش کنید'];
        }

        return $ok
            ? ['success' => true, 'message' => 'گزارش شما ثبت شد و بررسی خواهد شد']
            : ['success' => false, 'message' => 'ثبت گزارش ناموفق بود؛ بعداً تلاش کنید'];
    }

    /**
     * امتیازدهی به تسک شبکه اجتماعی (سوشیال تسک)
     */
    /** @return SocialTaskResult */
    public function rateTask(int $raterId, int $adId, int $stars, string $comment = ''): array
    {
        $ad = $this->model->getAdById($adId);
        if (!$ad) {
            return ['success' => false, 'message' => 'تسک یافت نشد'];
        }

        // 🛡️ S27D-F3 (FIX-R18B — restore): گاردهای امتیازدهی تسک — ۱) مالکِ
        // کمپین به تسک خودش امتیاز نمی‌دهد (تضاد منافع/تورم امتیاز)؛ ۲) فقط
        // مجریِ «اجراهای تأییدشدهٔ» همین تسک حق امتیاز دارد. هر دو گارد پیش از
        // تفویض به RatingService — پین‌شده در S27SubserviceGuardsTest.
        if ((int)($ad->user_id ?? 0) === $raterId) {
            return ['success' => false, 'message' => 'امتیاز دادن به تسک خودتان مجاز نیست'];
        }

        $approvedExecution = $this->db->fetch(
            "SELECT id FROM social_task_executions
             WHERE ad_id = ? AND executor_id = ? AND status = 'approved'
             LIMIT 1",
            [$adId, $raterId]
        );
        if (!$approvedExecution) {
            return ['success' => false, 'message' => 'فقط مجریِ اجرای تأییدشده می‌تواند به این تسک امتیاز بدهد'];
        }

        $stars = max(1, min(5, $stars));

        try {
            // استفاده از InteractionRatingService موجود از طریق Container
            $ratingService = $this->interactionRatingService;
            // FIX-R15C: کامنت به لایهٔ rating منتقل شد (قبلاً drop می‌شد)
            $ok = $ratingService->rate(
                $raterId,
                'social_task',
                $adId,
                ModuleContext::SOCIAL_TASKS,
                $stars,
                $comment
            );

            if (!$ok) {
                return ['success' => false, 'message' => 'خطا در ثبت امتیاز'];
            }

            // 🛡️ FIX-DEAD-EVENT: رویداد social_task.rated هیچ listener ای ندارد؛
            // ثبت امتیاز از طریق InteractionRatingService (با پروجکشن امتیاز داخلی)
            // انجام می‌شود → رکورد بی‌اثر حذف شد.

            return ['success' => true, 'message' => 'امتیاز با موفقیت ثبت شد'];
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $raterId, [
                'operation' => 'social_task.rateTask',
                'ad_id'     => $adId,
            ]);
            return ['success' => false, 'message' => 'خطای سیستمی: ' . $e->getMessage()];
        }
    }
    public function getExecutionForUser(int $executionId, int $userId): ?object
    {
        return $this->model->getExecutionWithAd($executionId, $userId);
    }

    public function getExecutionForAdvertiser(int $userId, int $executionId): ?object
    {
        return $this->model->getExecutionWithAdForAdvertiser($executionId, $userId);
    }

    /** @return list<\stdClass> */
    public function getMyAds(int $userId, int $limit = 20, int $offset = 0): array
    {
        return $this->model->getByAdvertiser($userId, $limit, $offset);
    }

    /** @return list<\stdClass> */
    public function getAdExecutions(int $adId, int $limit = 20, int $offset = 0): array
    {
        return $this->model->getExecutionsByAd($adId, $limit, $offset);
    }

    /** @return SocialTaskResult */
    public function toggleAdStatus(int $userId, int $adId, string $status): array
    {
        $valid = ['active', 'paused', 'cancelled'];
        if (!in_array($status, $valid)) {
            return ['success' => false, 'message' => 'وضعیت درخواستی معتبر نیست'];
        }

        $ad = $this->model->getAdById($adId);
        if (!$ad) return ['success' => false, 'message' => 'آگهی یافت نشد یا دسترسی غیرمجاز'];
        $ad = $this->requireAdRow($ad);
        if ((int)$ad->user_id !== $userId) return ['success' => false, 'message' => 'آگهی یافت نشد یا دسترسی غیرمجاز'];

        // 🛡️ FIX H-12 (admin-approval bypass): این مسیر فقط مالک کمپین است و
        // نباید هرگز به action «approve» (تنظیم reviewed_by + فعال‌سازی) برسد.
        // فعال‌سازی مجدد توسط تبلیغ‌دهنده فقط برای کمپین «paused» (که قبلاً
        // توسط ادمین تأیید شده) مجاز است؛ کمپین‌های در انتظار بررسی / پیش‌نویس /
        // ردشده / منقضی از این مسیر فعال نمی‌شوند. مسیر ادمین همان
        // adminChangeAdStatus است که reviewed_by را با شناسه ادمین ثبت می‌کند.
        $action = match ($status) {
            'active' => (string)$ad->status === 'paused' ? 'resume' : null,
            'paused' => 'pause',
            'cancelled' => 'cancel',
        };

        if ($action === null) {
            $currentStatus = (string)$ad->status;
            if (in_array($currentStatus, ['pending', 'pending_review', 'draft'], true)) {
                return ['success' => false, 'message' => 'این کمپین در انتظار تأیید مدیریت است؛ تا بررسی ادمین امکان فعال‌سازی وجود ندارد.'];
            }
            return ['success' => false, 'message' => 'این کمپین در وضعیت فعلی قابل فعال‌سازی مجدد نیست.'];
        }

        // ADVERTISER_ONLY compatibility path: keep owner check above, delegate the actual status/refund mechanics.
        $result = $this->adsBudgetSettlement()->applyAdminAction($adId, $action, $userId, 'تغییر وضعیت توسط تبلیغ‌دهنده SocialTask');
        return [
            'success' => (bool)($result['success'] ?? false),
            'message' => $this->resultMessage($result, !empty($result['success']) ? "وضعیت آگهی به {$status} تغییر یافت" : 'تغییر وضعیت انجام نشد'),
        ];
    }

    /** @return array{total_executions: int, approved_count: int, avg_rating: float, rating_count: int} */
    public function getAdvertiserSummary(int $userId): array
    {
        $stats = $this->model->getWeeklyExecutionStats($userId); // Simplification for dashboard
        $rating = $this->model->getAvgRating($userId, 'executor');

        return [
            'total_executions' => $stats->total ?? 0,
            'approved_count' => $stats->good_tasks ?? 0,
            'avg_rating' => round(floatval($rating->avg_stars ?? 0), 2),
            'rating_count' => (int) ($rating->total_ratings ?? 0),
        ];
    }

    /**
         * @param SocialTaskFilters $filters
         * @return array{total: int, items: list<\stdClass>}
         */
    public function searchSocialTasks(array $filters, int $limit, int $offset): array
    {
        // Using the native DB builder via the model, adhering to query standards.
        $query = $this->model->getDb()->table('social_ads')
            ->select('id', 'title', 'description', 'platform', 'task_type', 'reward', 'status', 'created_at')
            ->where('status', '=', 'active');

        $queryText = $this->inputString($filters, 'q');
        if ($queryText !== '') {
            $like = '%' . $this->sanitizeSearch($queryText) . '%';
            $query->where(function($sub) use ($like) {
                $sub->where('title', 'LIKE', $like)->orWhere('description', 'LIKE', $like);
            });
        }

        $platform = $this->inputString($filters, 'platform');
        if ($platform !== '') $query->where('platform', '=', $platform);
        $taskType = $this->inputString($filters, 'task_type');
        if ($taskType !== '') $query->where('task_type', '=', $taskType);
        $minimumReward = $this->inputDecimal($filters, 'min_reward');
        if (bccomp($minimumReward, '0', 8) > 0) $query->where('reward', '>=', $minimumReward);
        $maximumReward = $this->inputDecimal($filters, 'max_reward');
        if (bccomp($maximumReward, '0', 8) > 0) $query->where('reward', '<=', $maximumReward);

        // Calculate Order By sequence
        $sort = $this->inputString($filters, 'sort', 'newest');
        [$sortCol, $sortDir] = match ($sort) {
            'oldest' => ['created_at', 'ASC'],
            'reward_high' => ['reward', 'DESC'],
            'reward_low' => ['reward', 'ASC'],
            default => ['created_at', 'DESC'],
        };

        return [
            'total' => $query->count(), // Atomic query counting
            'items' => (clone $query)->orderBy($sortCol, $sortDir)
                ->limit($limit)
                ->offset($offset)
                ->get()
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Admin helpers — delegated from SocialTaskModel / raw queries
    // ─────────────────────────────────────────────────────────────

    /**
         * @param SocialTaskFilters $filters
         * @return AdminListResult
         */
    public function getAdsForAdmin(array $filters, int $limit, int $offset): array
    {
        $params = [];
        $statusFilter = '';
        $platformFilter = '';
        $searchFilter = '';

        $status = $this->inputString($filters, 'status');
        if ($status !== '') {
            $statusFilter = " AND a.status = ?";
            $params[] = $status;
        }
        $platform = $this->inputString($filters, 'platform');
        if ($platform !== '') {
            $platformFilter = " AND a.platform = ?";
            $params[] = $platform;
        }
        $search = $this->inputString($filters, 'search');
        if ($search !== '') {
            $searchFilter = " AND (a.title LIKE ? OR a.description LIKE ?)";
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $listParams = array_merge($params, [$limit, $offset]);

        $q = $this->db->query(
            "SELECT a.*, u.full_name as user_name, u.email as user_email
             FROM ads a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE a.type IN ('social','social_task') AND a.deleted_at IS NULL
             {$statusFilter} {$platformFilter} {$searchFilter}
             ORDER BY a.created_at DESC LIMIT ? OFFSET ?",
            $listParams
        );
        $ads = $q->fetchAll(\PDO::FETCH_OBJ) ?: [];

        $countRow = $this->db->fetch(
            "SELECT COUNT(*) as c FROM ads a
             WHERE a.type IN ('social','social_task') AND a.deleted_at IS NULL
             {$statusFilter} {$platformFilter} {$searchFilter}",
            $params
        );
        $total = (int)($countRow?->c ?? 0);
        return [$ads, $total];
    }

    /**
     * @return array{total: int, active: int, pending: int, completed: int, rejected: int, total_budget: float}
     * 🛡️ FIX-QA10-ADMIN-STATS-CONTRACT (جاروی QA مستقل D1–D6، ۲۰۲۶-۱۰-۲۶):
     *  ۱) فیلتر نوع با getAdsForAdmin (لیست) هم‌تراز شد — قبلاً فقط 'social_task'
     *     بود ولی لیستِ ادمین و گیتِ شروع اجرا هر دو 'social' را هم تسک اجتماعی
     *     می‌دانند؛ نتیجه: KPIهای ادمین آگهی‌های legacy را نمی‌شمرد و آمارِ لیست
     *     با آمارِ کارت‌ها ناسازگار بود (همان آگهی در لیست بود ولی در جزئیات 404).
     *  ۲) کلیدهای rejected و total_budget که ویوی index از ابتدا می‌خواند افزوده
     *     شدند (قبلاً فقط completed برمی‌گشت که هیچ ویویی نمی‌خواند).
     */
    public function getAdStatsForAdmin(): array
    {
        $row = $this->db->fetch(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status = 'pending_review' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                COALESCE(SUM(total_budget), 0) as total_budget
             FROM ads WHERE type IN ('social','social_task') AND deleted_at IS NULL"
        );
        return [
            'total' => (int)($row?->total ?? 0),
            'active' => (int)($row?->active ?? 0),
            'pending' => (int)($row?->pending ?? 0),
            'completed' => (int)($row?->completed ?? 0),
            'rejected' => (int)($row?->rejected ?? 0),
            'total_budget' => (float)($row?->total_budget ?? 0),
        ];
    }

    public function getAdByIdForAdmin(int $adId): ?\stdClass
    {
        // 🛡️ FIX-QA10-ADMIN-STATS-CONTRACT (جاروی QA مستقل D1–D6، ۲۰۲۶-۱۰-۲۶):
        // فیلتر نوع با getAdsForAdmin (لیستی که به همین صفحه لینک می‌دهد) هم‌تراز شد —
        // قبلاً فقط 'social_task' بود و آگهی‌های legacy نوع 'social' (مثل دادهٔ سیدر)
        // در لیست دیده می‌شدند ولی صفحهٔ جزئیات‌شان 404 می‌شد (ریپرو: ad id=1/2).
        return $this->db->fetch(
            "SELECT a.*, u.full_name as user_name, u.email as user_email
             FROM ads a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE a.id = ? AND a.type IN ('social','social_task') AND a.deleted_at IS NULL",
            [$adId]
        ) ?: null;
    }

    /**
         * @param SocialTaskFilters $filters
         * @return AdminListResult
         */
    public function getExecutionsForAdmin(array $filters, int $limit, int $offset): array
    {
        $params = [];
        $statusFilter = '';
        $platformFilter = '';
        $flagFilter = '';
        $searchFilter = '';

        if (!empty($filters['decision'])) {
            $statusFilter = " AND e.status = ?";
            $params[] = $filters['decision'];
        }
        if (!empty($filters['platform'])) {
            $platformFilter = " AND a.platform = ?";
            $params[] = $filters['platform'];
        }
        // 🛡️ FIX-ADMIN-EXEC-FILTERS (بازبینی D1 ۲۰۲۶-۱۰-۲۶): فیلترهای flag و
        // search که کنترلر/ویو از ابتدا می‌فرستادند در SQL نادیده گرفته می‌شدند
        // (بند مرده — فرم فیلتر عملاً کاری نمی‌کرد). حالا واقعاً اعمال می‌شوند:
        // flag=1 → فقط فلگ‌شده‌ها؛ search → نام/ایمیل اجراکننده یا عنوان آگهی
        // (LIKE با escape کاراکترهای wildcard).
        if (($filters['flag'] ?? '') !== '') {
            $flagFilter = " AND e.flag_review = ?";
            $params[] = (int_value($filters['flag'])) === 1 ? 1 : 0;
        }
        $search = trim(str_value($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $searchFilter = " AND (u.full_name LIKE ? OR u.email LIKE ? OR a.title LIKE ?)";
            array_push($params, $like, $like, $like);
        }

        $listParams = array_merge($params, [$limit, $offset]);

        // 🎯 D1 (تصمیم مالک ۲۰۲۶-۱۰-۲۶): حکم وریفایر دوربین در ستون «دوربین»
        // لیست — آخرین رکورد completed هر اجرا (ایندکس fk_camera_exec موجود
        // است؛ سطرها ≤۳۰ و سقف ۱ رکورد در هر سطر → بار قابل‌چشم‌پوشی).
        $q = $this->db->query(
            "SELECT e.*, a.title as ad_title, u.full_name as executor_name, u.email as executor_email,
                   (SELECT scr.server_verdict FROM social_camera_requests scr
                     WHERE scr.execution_id = e.id AND scr.status = 'completed'
                     ORDER BY scr.id DESC LIMIT 1) AS camera_verdict
             FROM social_task_executions e
             LEFT JOIN ads a ON a.id = e.ad_id
             LEFT JOIN users u ON u.id = e.executor_id
             WHERE 1=1 {$statusFilter} {$platformFilter} {$flagFilter} {$searchFilter}
             ORDER BY e.created_at DESC LIMIT ? OFFSET ?",
            $listParams
        );
        $executions = $q->fetchAll(\PDO::FETCH_OBJ) ?: [];

        $countRow = $this->db->fetch(
            "SELECT COUNT(*) as c FROM social_task_executions e
             LEFT JOIN ads a ON a.id = e.ad_id
             LEFT JOIN users u ON u.id = e.executor_id
             WHERE 1=1 {$statusFilter} {$platformFilter} {$flagFilter} {$searchFilter}",
            $params
        );
        $total = (int)($countRow?->c ?? 0);
        return [$executions, $total];
    }

    /** @return array{total:int,approved:int,rejected:int,submitted:int,pending:int,soft_approved:int,flagged:int,avg_score:float} */
    public function getExecutionStatsForAdmin(): array
    {
        $row = $this->db->fetch(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END) as submitted,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                AVG(final_score) as avg_score,
                SUM(CASE WHEN flag_review = 1 THEN 1 ELSE 0 END) as flagged
             FROM social_task_executions"
        );
        return [
            'total'         => (int)($row?->total ?? 0),
            'approved'      => (int)($row?->approved ?? 0),
            'rejected'      => (int)($row?->rejected ?? 0),
            'submitted'     => (int)($row?->submitted ?? 0),
            'pending'       => (int)($row?->pending ?? 0),
            // «در انتظار» = submitted (در پنجره تأیید خودکار ۷۲ ساعته) + pending (در انتظار بررسی)
            'soft_approved' => (int)($row?->submitted ?? 0) + (int)($row?->pending ?? 0),
            'flagged'       => (int)($row?->flagged ?? 0),
            'avg_score'     => round((float)($row?->avg_score ?? 0), 1),
        ];
    }

    public function getExecutionByIdForAdmin(int $id): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT e.*, a.title as ad_title, u.full_name as executor_name, u.email as executor_email
             FROM social_task_executions e
             LEFT JOIN ads a ON a.id = e.ad_id
             LEFT JOIN users u ON u.id = e.executor_id
             WHERE e.id = ?",
            [$id]
        ) ?: null;
    }

    /**
     * 🎯 D1 (تصمیم مالک ۲۰۲۶-۱۰-۲۶): آخرین رکورد وریفایر دوربین برای کارت
     * «حکم دوربین» در صفحهٔ جزئیات اجرا (پنل ادمین). آخرین رکورد با هر
     * وضعیتی برمی‌گردد تا ادمین چالش‌های شکست‌خورده/منقضی را هم ببیند؛
     * SELECT * چون ستون‌های تحلیلی (server_analysis/findings) هم برای
     * بازبینی لازم است. ORDER BY id DESC = «آخرین capture برنده است» —
     * هم‌ semantics با SocialTaskExecutionModel::getCameraRequest.
     */
    public function getCameraRequestForAdmin(int $executionId): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT * FROM social_camera_requests
             WHERE execution_id = ? ORDER BY id DESC LIMIT 1",
            [$executionId]
        ) ?: null;
    }

    /** @return list<\stdClass> */
    public function getLowTrustUsersForAdmin(int $limit, int $offset): array
    {
        // FIX-R15C: total_execs/rejected_execs قبلاً «0» ساختگی بودند — حالا شمارش
        // واقعی از social_task_executions (executor_id) با LEFT JOIN.
        return $this->db->query(
            "SELECT
                u.id AS user_id,
                u.username,
                u.full_name,
                u.email,
                COALESCE(u.fraud_score, 0) AS trust_score,
                COUNT(e.id) AS total_execs,
                COALESCE(SUM(e.status = 'rejected'), 0) AS rejected_execs,
                u.updated_at
             FROM users u
             LEFT JOIN social_task_executions e ON e.executor_id = u.id
             WHERE u.status = 'active'
             GROUP BY u.id, u.username, u.full_name, u.email, u.fraud_score, u.updated_at
             ORDER BY COALESCE(u.fraud_score, 0) ASC, u.created_at DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll(\PDO::FETCH_OBJ) ?: [];
    }

    public function countLowTrustUsersForAdmin(): int
    {
        return (int)($this->db->fetch("SELECT COUNT(*) as c FROM users WHERE status = 'active'")->c ?? 0);
    }

    /** @return array{total_users: int, high_trust: int, mid_trust: int, low_trust: int, avg_trust: float} */
    public function getTrustStatsForAdmin(): array
    {
        // FIX-R15C: قبلاً high/mid/low و avg ثابت ساختگی بودند (0/total/0/50.0).
        // حالا bucket واقعی از users.fraud_score — fraud_score بالاتر = اعتماد کمتر:
        //   high_trust: < 20 ، mid: 20..59 ، low: >= 60
        $row = $this->db->fetch(
            "SELECT
                COUNT(*) AS total_users,
                SUM(CASE WHEN COALESCE(fraud_score,0) < 20 THEN 1 ELSE 0 END) AS high_trust,
                SUM(CASE WHEN COALESCE(fraud_score,0) >= 20 AND COALESCE(fraud_score,0) < 60 THEN 1 ELSE 0 END) AS mid_trust,
                SUM(CASE WHEN COALESCE(fraud_score,0) >= 60 THEN 1 ELSE 0 END) AS low_trust,
                COALESCE(AVG(COALESCE(fraud_score,0)), 0) AS avg_fraud
             FROM users WHERE status = 'active'"
        );
        $total = (int)($row->total_users ?? 0);
        return [
            'total_users' => $total,
            'high_trust' => (int)($row->high_trust ?? 0),
            'mid_trust' => (int)($row->mid_trust ?? 0),
            'low_trust' => (int)($row->low_trust ?? 0),
            'avg_trust' => round(100.0 - (float)($row->avg_fraud ?? 0), 2),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function getTrustHistoryForAdmin(int $userId): array
    {
        return [];
    }

    /**
     * @return array<string, float|int>
     * 🛡️ FIX-QA10-ADMIN-STATS-CONTRACT (جاروی QA مستقل D1–D6، ۲۰۲۶-۱۰-۲۶):
     * خروجی قبلی (array_merge دو آمار با کلیدهای total/active/...) با قرارداد
     * ویوی stats نمی‌خواند — ویو total_ads/active_ads/pending_ads/*_execs/
     * low_trust_users/avg_trust می‌خواند و چون آرایه به‌صورت property هم
     * خوانده می‌شد، هر ۱۰ کارتِ صفحهٔ «آمار کلی» همیشه صفر بود (ریپرو: curl
     * /admin/social-tasks/stats → 10×0). اکنون دقیقاً قرارداد ویو ساخته می‌شود:
     * آمار آگهی از getAdStatsForAdmin، اجراها از getExecutionStatsForAdmin و
     * Trust از getTrustStatsForAdmin (FIX-R15C — bucket واقعی fraud_score).
     */
    public function getFullStatsForAdmin(): array
    {
        $ads   = $this->getAdStatsForAdmin();
        $execs = $this->getExecutionStatsForAdmin();
        $trust = $this->getTrustStatsForAdmin();

        return [
            'total_ads'      => $ads['total'],
            'active_ads'     => $ads['active'],
            'pending_ads'    => $ads['pending'],
            'total_execs'    => $execs['total'],
            'approved_execs' => $execs['approved'],
            'rejected_execs' => $execs['rejected'],
            'flagged_execs'  => $execs['flagged'],
            'avg_score'      => $execs['avg_score'],
            'low_trust_users' => $trust['low_trust'],
            'avg_trust'      => $trust['avg_trust'],
        ];
    }

    /** @return SocialTaskResult */
    public function adminChangeAdStatus(int $adminId, int $adId, string $status): array
    {
        $ad = $this->model->getAdById($adId);
        if (!$ad) return ['success' => false, 'message' => 'تبلیغ یافت نشد'];

        $status = strtolower(trim((string)$status));
        $action = match ($status) {
            'paused' => 'pause',
            'active', 'approved' => ((string)($ad->status ?? '') === 'paused' ? 'resume' : 'approve'),
            'cancelled' => 'cancel',
            'rejected' => 'reject',
            default => null,
        };
        if ($action === null) {
            return ['success' => false, 'message' => 'وضعیت درخواستی معتبر نیست'];
        }

        try {
            $result = $this->adsBudgetSettlement()->applyAdminAction(
                $adId,
                $action,
                $adminId,
                'تغییر وضعیت از پنل تخصصی SocialTask'
            );
            return [
                'success' => (bool)($result['success'] ?? false),
                'message' => $this->resultMessage($result, !empty($result['success']) ? 'وضعیت تبلیغ تغییر یافت' : 'تغییر وضعیت انجام نشد'),
            ];
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, [
                'operation' => 'social_task.adminChangeAdStatus',
                'ad_id'     => $adId,
                'status'    => $status,
            ]);
            return ['success' => false, 'message' => 'خطا در تغییر وضعیت تبلیغ: ' . $e->getMessage()];
        }
    }

    private function adsBudgetSettlement(): \App\Services\Ads\AdsBudgetSettlementService
    {
        // Lazy: AdsBudgetSettlementService وابستگی سنگین دارد و فقط در مسیر Admin Action لازم است
        return $this->adsBudgetSettlementService;
    }

    /**
     * به‌روزرسانی حساب اجتماعی کاربر (مالکیت کنترل می‌شود).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateUserAccount(int $userId, int $accountId, array $data): array
    {
        return $this->socialAccountService->updateByUser($accountId, $userId, $data);
    }

    /**
     * حذف حساب اجتماعی کاربر (مالکیت کنترل می‌شود).
     *
     * @return array{success: bool, message: string}
     */
    public function deleteUserAccount(int $userId, int $accountId): array
    {
        return $this->socialAccountService->delete($accountId, $userId);
    }

    /** @return array{0: list<\stdClass>, 1: int} */
    public function getUserAds(int $userId, int $limit, int $offset): array
    {
        $ads = $this->model->getByAdvertiser($userId, $limit, $offset);
        $total = $this->model->countByAdvertiser($userId);
        return [$ads, $total];
    }

    /**
     * ایجاد تبلیغ اجتماعی توسط تبلیغ‌دهنده.
     *
     * @param SocialTaskInput $data
     * @return SocialTaskResult
     */
    public function createUserAd(int $userId, array $data): array
    {
        return $this->createTask($userId, $data);
    }

    /** @return SocialTaskResult */
    public function pauseUserAd(int $userId, int $adId): array
    {
        return $this->toggleAdStatus($userId, $adId, 'paused');
    }

    /** @return SocialTaskResult */
    public function resumeUserAd(int $userId, int $adId): array
    {
        return $this->toggleAdStatus($userId, $adId, 'active');
    }

    /** @return SocialTaskResult */
    public function cancelUserAd(int $userId, int $adId): array
    {
        return $this->toggleAdStatus($userId, $adId, 'cancelled');
    }

    /** @return array{0: list<\stdClass>, 1: int} */
    public function getAvailableTasksForExecutor(int $limit, int $offset, ?int $executorId = null): array
    {
        // FIX-R36-W3 (F-A19b-05): executorId برای گارد ضدتکرار به مدل پاس می‌شود
        // (لیست API نباید وظایف دارای اجرای pending/completed همان کاربر را بیاورد).
        return $this->model->getAvailableTasks($limit, $offset, $executorId);
    }

    /** @return array{0: list<\stdClass>, 1: int} */
    public function getUserExecutionHistory(int $userId, int $limit, int $offset): array
    {
        $history = $this->model->getExecutorHistory($userId, $limit, $offset);
        $total = $this->model->countExecutorHistory($userId);
        return [$history, $total];
    }

}
