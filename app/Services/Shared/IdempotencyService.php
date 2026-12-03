<?php

declare(strict_types=1);

namespace App\Services\Shared;

use App\Contracts\LoggerInterface;
use App\Services\DistributedLockService;
use Core\Exceptions\TransientException;
use Core\IdempotencyKey;
use Core\TransactionWrapper;

/**
 * IdempotencyService — تنها نقطه ورود به سیستم Idempotency در لایه Application
 *
 * همه سرویس‌های مالی باید از این کلاس استفاده کنند نه مستقیماً از Core\IdempotencyKey.
 *
 * متدها:
 *   execute()               — ساده‌ترین حالت: فقط idempotency بدون lock
 *   executeWithTransaction() — idempotency + DB transaction با retry
 *   executeWithLock()        — idempotency + distributed lock + DB transaction (برای wallet/withdrawal)
 */
class IdempotencyService
{
    private IdempotencyKey $idempotencyKey;
    private TransactionWrapper $transactionWrapper;
    private LoggerInterface $logger;
    private ?DistributedLockService $lockService;

    public function __construct(
        IdempotencyKey $idempotencyKey,
        TransactionWrapper $transactionWrapper,
        LoggerInterface $logger,
        ?DistributedLockService $lockService = null
    ) {
        $this->idempotencyKey   = $idempotencyKey;
        $this->transactionWrapper = $transactionWrapper;
        $this->logger           = $logger;
        $this->lockService      = $lockService;
    }

    /**
     * ساده‌ترین حالت: فقط idempotency — بدون distributed lock یا transaction retry.
     *
     * @template T
     * @param string        $scope
     * @param int           $actorId
     * @param array<string, mixed> $payload       داده‌هایی که عمل را منحصربه‌فرد می‌کنند
     * @param callable(): T $callback
     * @param string|null   $explicitKey   در صورت ارسال، جایگزین payload-based key می‌شود
     * @return T
     */
    public function execute(
        string $scope,
        int $actorId,
        array $payload,
        callable $callback,
        ?string $explicitKey = null
    ): mixed {
        $key = $this->resolveKey($scope, $payload, $explicitKey);
        return $this->idempotencyKey->run($scope, $actorId, $key, $callback, $payload);
    }

    /**
     * idempotency + DB transaction با automatic retry برای deadlock.
     *
     * @template T
     * @param string        $scope
     * @param int           $actorId
     * @param array<string, mixed> $payload
     * @param callable(): T $callback
     * @param string|null   $explicitKey
     * @param int           $maxRetries
     * @return T
     */
    public function executeWithTransaction(
        string $scope,
        int $actorId,
        array $payload,
        callable $callback,
        ?string $explicitKey = null,
        int $maxRetries = 3
    ): mixed {
        $key = $this->resolveKey($scope, $payload, $explicitKey);

        return $this->transactionWrapper->runIdempotentWithRetry(
            $this->idempotencyKey,
            $scope . '_' . $key,
            $actorId,
            $scope,
            $callback,
            $maxRetries,
            // FIX-C01-2: payload عملیات به wrapInstance پاس داده می‌شود تا
            // برخوردسنجی URI/method/payload در این مسیر هم فعال باشد.
            $payload
        );
    }

    /**
     * کامل‌ترین حالت: idempotency + distributed lock + DB transaction با retry.
     *
     * برای عملیات حساس مالی (wallet deposit/withdraw، withdrawal request) که:
     *   - باید concurrent requests روی یک user_id بلاک شوند
     *   - باید deadlock retry داشته باشند
     *   - باید idempotent باشند
     *
     * @template T
     * @param string                 $scope
     * @param int                    $actorId
     * @param array<string, mixed> $payload
     * @param callable(): T          $callback
     * @param string|null            $explicitKey
     * @param string                 $lockResource   نام resource برای distributed lock (مثلاً "wallet:mut:42")
     * @param int                    $lockTtl        TTL قفل بر حسب ثانیه
     * @param int                    $lockWaitTimeout حداکثر انتظار برای قفل (ثانیه)
     * @param int                    $dbRetries
     * @param callable(): void|null   $beforeCallback فقط برای کلید جدید، پیش از تراکنش DB
     * @return T
     * @throws TransientException    اگر قفل در زمان مشخص گرفته نشود
     */
    public function executeWithLock(
        string $scope,
        int $actorId,
        array $payload,
        callable $callback,
        ?string $explicitKey = null,
        string $lockResource = '',
        int $lockTtl = 15,
        int $lockWaitTimeout = 10,
        int $dbRetries = 3,
        ?callable $beforeCallback = null
    ): mixed {
        $key = $this->resolveKey($scope, $payload, $explicitKey);

        // 🛡️ Architectural Fix: Acquire distributed lock FIRST before opening DB transaction on idempotency_keys
        // This prevents lock contention & lock wait timeouts between DB transactions and Redis locks!
        // FIX-R36-W2 (F-A11-01 wiring): operation توکن fence را می‌پذیرد و پیش از هر نوشتنی
        // اعتبارسنجی‌اش می‌کند — holder منقضی‌شده (TTL past) با fence کهنه‌تر رد می‌شود.
        // پیام عمداً شامل «Failed to acquire lock» نیست تا طبق قرارداد FIX-X163 همان
        // استثنای callback دست‌نخورده به بالا پاس داده شود (ردِ قطعی، نه ری‌تری شلوغی).
        $operation = function (mixed $fence = null) use ($scope, $actorId, $key, $callback, $payload, $dbRetries, $lockResource, $beforeCallback) {
            if (is_int($fence) && $fence > 0 && $this->lockService !== null && $lockResource !== '') {
                if (!$this->lockService->guardFence($lockResource, $fence)) {
                    throw new \RuntimeException("idempotency.stale_lock_fence: fencing token rejected for resource {$lockResource}");
                }
            }
            $result = $this->idempotencyKey->run($scope, $actorId, $key, function () use ($callback, $dbRetries, $beforeCallback) {
                if ($beforeCallback !== null) {
                    $beforeCallback();
                }
                return $this->transactionWrapper->runWithRetry($callback, $dbRetries);
            }, $payload);

            // FIX-F-05: fence فقط «قبل از کار» چک می‌شد؛ holderای که از TTL بگذرد،
            // گایت ابتدایی را پاس می‌کرد و بعد از takeoverِ holder جدید می‌نوشت.
            // بازبینیِ post-commit همین‌جا — دقیقاً روی مسیر جهش‌های مالی (wallet/
            // withdrawal) که از executeWithLock می‌گذرند — اجرای کهنه را آشکار می‌کند.
            // نکته: guardFence مصرف‌کننده است (applied_fence را جلو می‌برد) و در
            // فراخوانی دوم با همان fence false می‌دهد؛ سنجش post-commit باید
            // «فقط‌خواندنی» باشد: currentFence > fence یعنی holder جدید takeover کرده.
            // استثنا بعد از commit است؛ کلید idempotency COMPLETED شده پس replayِ
            // retry همان نتیجهٔ واقعی را برمی‌گرداند (اثر مضاعف ندارد) و هشدار
            // critical برای آشتی‌سازی صادر می‌شود.
            if (is_int($fence) && $fence > 0 && $this->lockService !== null && $lockResource !== '') {
                if ($this->lockService->currentFence($lockResource) > $fence) {
                    $this->logger->critical('idempotency.stale_fence_after_commit', [
                        'scope'    => $scope,
                        'actor_id' => $actorId,
                        'resource' => $lockResource,
                    ]);
                    throw new \RuntimeException(
                        "idempotency.stale_fence_after_commit: fencing token for {$lockResource} was superseded while the mutation executed; the committed result stays replayable through the idempotency key.",
                        503
                    );
                }
            }

            return $result;
        };

        if ($lockResource === '' || $this->lockService === null) {
            return $operation();
        }

        try {
            return $this->lockService->synchronized($lockResource, $operation, $lockTtl, $lockWaitTimeout);
        } catch (\RuntimeException $lockError) {
            // 🛡️ FIX-X163 (راند 40): این catch فقط برای «خرابیِ کسبِ قفل» نوشته شده بود،
            // ولی استثناهای کسب‌وکاریِ callback (InsufficientBalanceException /
            // InvalidStateException / InvalidArgumentException و...) نیز از
            // RuntimeException ارث می‌برند (AppException→BusinessException) و اینجا
            // بی‌رحمانه به TransientException «سیستم شلوغ است» تبدیل می‌شدند — یعنی
            // کاربرِ کم‌بودجه پیام گمراه‌کنندهٔ ۵۰۳ می‌دید و پیام صادقانهٔ سرویسِ
            // میزبان هرگز به بالا نمی‌رسید. اکنون فقط خرابی‌های واقعی قفل wrap
            // می‌شوند؛ استثنای callback دست‌نخورده عبور می‌کند.
            $lockErrorMsg = (string)$lockError->getMessage();
            $isLockFailure = str_contains($lockErrorMsg, 'Failed to acquire lock')
                || str_contains($lockErrorMsg, 'was acquired without a release token');
            if (!$isLockFailure) {
                throw $lockError;
            }
            if (str_contains($lockErrorMsg, 'Failed to acquire lock')) {
                // Lock backend در دسترس نیست → fallback به DB-only (بدون distributed lock)
                $this->logger->warning('idempotency.lock_unavailable_fallback', [
                    'scope'    => $scope,
                    'actor_id' => $actorId,
                    'resource' => $lockResource,
                    'error'    => $lockError->getMessage(),
                ]);
                return $operation();
            }
            throw new TransientException(
                'سیستم در حال حاضر شلوغ است، لطفاً لحظاتی بعد تلاش کنید',
                503,
                $lockError
            );
        }
    }

    // ─── Helper ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $payload */
    private function resolveKey(string $scope, array $payload, ?string $explicitKey): string
    {
        if ($explicitKey !== null && $explicitKey !== '') {
            return $explicitKey;
        }
        return $this->idempotencyKey->keyFromPayload($scope, $payload);
    }

    // ─── FIX-M1BR01: replay فقط‌خواندنی ─────────────────────────────────────

    /**
     * FIX-M1BR01 (سناریوی مرورگری M1-BR-01): اگر عملیاتی با این کلید قبلاً
     * «completed» شده باشد، نتیجهٔ ذخیره‌شده را بدون هیچ side-effect ای برمی‌گرداند؛
     * در غیر این صورت null.
     *
     * مصرف‌کنندهٔ canonیکال: WalletService::transfer — پیش از گارد velocity/تقلب.
     * retryِ همان کلیدِ کلاینت پس از گم‌شدن پاسخ (commit واقعی + پاسخ گمشده)
     * باید همان نتیجهٔ اصلی را ببیند، نه پیام «محدودیت‌های امنیتی».
     * چون peek فقط‌خواندنی است، گارد تقلب برای هر عملیاتِ تازه دقیقاً مانند قبل
     * کار می‌کند — تنها مسیر replay پیش از آن کوتاه می‌شود.
     *
     * @return array<string, mixed>|null نتیجهٔ ذخیره‌شده (با idempotent_replay=true) یا null
     */
    /**
     * FIX-M12-02: بازپخشِ آگاه به payload — اگر expectedPayload داده شود و ردیفِ
     * completed با آن نخواند، نشانگر mismatch برمی‌گردد تا caller قرارداد 409 را
     * اجرا کند (نباید نتیجهٔ عملیاتِ متفاوتِ قبلی بی‌صدا بازپخش شود).
     *
     * @param array<string, mixed> $expectedPayload
     * @return array<string, mixed>|null
     */
    public function replayIfCompleted(string $scope, int $actorId, string $key, ?array $expectedPayload = null): ?array
    {
        return $this->idempotencyKey->peekCompleted($scope, $actorId, $key, $expectedPayload);
    }

    /**
     * 🛡️ FIX-T30R2-V1 (N4): بازپخش فقط-خواندنی برای جریان‌های executeWithTransaction
     * (فرمول کلید خام `{scope}_{explicitKey}` — بدون هشِ مسیر run()).
     * مصرف کانونی: TicketCommandService::create/reply — replay پیش از مصرف
     * سهمیهٔ ریت‌لیمیت (الگوی WalletService::transfer — FIX-M1BR01): دبل‌سابمیت/ریتریِ
     * همان کلید، نتیجهٔ کش‌شده را بدون سوزاندن سهمیه می‌گیرد.
     *
     * @param array<string, mixed>|null $expectedPayload
     * @return array<string, mixed>|null
     */
    public function replayIfCompletedTransaction(string $scope, int $actorId, string $explicitKey, ?array $expectedPayload = null): ?array
    {
        if ($explicitKey === '') {
            return null;
        }
        return $this->idempotencyKey->peekCompletedRaw($scope . '_' . $explicitKey, $actorId, $expectedPayload);
    }

    // ─── Admin / Maintenance helpers ─────────────────────────────────────────

    /**
     * حذف کلیدهای منقضی‌شده از جدول idempotency_keys.
     *
     * @param bool $dryRun  اگر true باشد فقط تعداد را برمی‌گرداند بدون حذف
     * @return int          تعداد ردیف‌های حذف‌شده (یا قابل‌حذف در حالت dry-run)
     */
    public function cleanup(bool $dryRun = false): int
    {
        return $this->idempotencyKey->cleanup($dryRun);
    }

    /**
     * آمار کلیدهای ثبت‌شده به تفکیک وضعیت.
     */
    /** @return array<string, mixed> */
    public function getStats(): array
    {
        return $this->idempotencyKey->getStats();
    }

    // ─── Delegation helpers ───────────────────────────────────────────────────

    /** @param array<string, mixed> $context */
    public function generateFromPayload(string $action, array $context): string
    {
        return IdempotencyKey::generateFromPayload($action, $context);
    }

    /** @param array<string, mixed> $payload */
    public function keyFromPayload(string $scope, array $payload): string
    {
        return $this->idempotencyKey->keyFromPayload($scope, $payload);
    }
}
