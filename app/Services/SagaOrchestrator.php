<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Models\SagaExecution;
use Core\Container;

/**
 * Saga Orchestrator - نسخه نهایی و فوق‌بهینه (با الگوی Savepoint و مهار بن‌بست تراکنش‌های تو در تو)
 * مدیریت تراکنش‌های توزیع‌شده با قابلیت Recovery خودکار و سازگاری کامل با تراکنش‌های بیرونی.
 */
class SagaOrchestrator
{
    // FIX-M6-07: واژگان کانونیک وضعیت — تنها منبع حقیقت وضعیت‌های نوشته‌شده
    // توسط همین orchestrator (SagaExecution::STATUS_* نیز از این‌ها مشتق
    // می‌شود؛ «running/failed» قدیمی فقط برای ردیف‌های legacy حفظ شده‌اند).
    public const STATUS_STARTED            = 'started';
    public const STATUS_COMPLETED          = 'completed';
    public const STATUS_COMPENSATED        = 'compensated';
    public const STATUS_COMPENSATION_FAILED = 'compensation_failed';

    /**
     * FIX-M6-07 (قرارداد recovery — مستندسازی صادقانه):
     * این orchestrator best-effort است: stateها (گام‌ها + کلاسِ compensate +
     * نتایج) در saga_executions.saveState() پایدار می‌شوند، اما بازیابی/ادامه
     * پس از crash پروسه در این نسخه حذف شده (جبران فقط in-process). saga
     * نیمه‌تمام با status='started' در DB می‌ماند و:
     *   ۱. HealthCheckService::probeSaga() با started>0 وضعیت degraded می‌دهد
     *      (سطح alert سیستم‌مانیتورینگ).
     *   ۲. SagaExecution::countRunning()/countFailed() حالا این ردیف‌ها را
     *      می‌بینند (started + running / failed + compensation_failed).
     *   ۳. متادیتای executed_steps برای ممیزی دستی/reconciliation قابل خواندن است.
     * worker recovery با lease و handlerهای نام‌دار نیازمند migration وضعیت
     * گام‌ها به شناسه‌های resolvable است — خارج از دامنهٔ این فیکس.
     */


    /** @var array<int, array{name: string, execute: callable, compensate: callable|null}> */
    private array $steps = [];
    /** @var array<int, array{name: string, compensate: callable|null, result: mixed}> */
    private array $executedSteps = [];
    private ?string $sagaName = null;
    /** @var array<string, mixed> */
    private array $payload = [];
    private ?string $executionId = null;

    public function __construct(
        private Database $db,
        private LoggerInterface $logger
    ) {}

    /** @param array<string, mixed> $payload */
    public function setSaga(string $name, array $payload = []): self
    {
        $this->sagaName = $name;
        $this->payload = $payload;
        $this->executionId = bin2hex(random_bytes(16));
        $this->steps = [];
        
        $this->logger->info("saga.init", ['name' => $name, 'execution_id' => $this->executionId]);

        $this->db->prepare(
            "INSERT INTO saga_executions (id, saga_name, status, payload, executed_steps, created_at, updated_at) 
             VALUES (?, ?, 'started', ?, '[]', NOW(), NOW())"
        )->execute([$this->executionId, $name, json_encode($payload)]);

        return $this;
    }

    public function addStep(string $name, callable $execute, ?callable $compensate = null): self
    {
        $this->steps[] = ['name' => $name, 'execute' => $execute, 'compensate' => $compensate];
        return $this;
    }

    public function execute(): mixed
    {
        $context = $this->payload;
        $context['saga_execution_id'] = $this->executionId;
        $this->executedSteps = [];

        try {
            foreach ($this->steps as $step) {
                $this->logger->info("saga.step.run", ['saga' => $this->sagaName, 'step' => $step['name']]);
                
                $result = call_user_func($step['execute'], $context);
                
                if (is_array($result)) {
                    $context = array_merge($context, $result);
                }

                $this->executedSteps[] = [
                    'name' => $step['name'],
                    'compensate' => $step['compensate'],
                    'result' => $result
                ];

                $this->saveState();
            }

            $this->updateStatus('completed');
            return $context;

        } catch (\Throwable $e) {
            $this->logger->error("saga.error", ['saga' => $this->sagaName, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'    => 'saga.execute',
                'saga_name'    => $this->sagaName,
                'execution_id' => $this->executionId,
                'failed_step'  => end($this->executedSteps)['name'] ?? 'unknown',
            ]);
            // FIX-S26-P2-3: نتیجهٔ جبران در وضعیت منعکس می‌شود — شکست هر جبران
            // دیگر «compensated» دروغین ثبت نمی‌شود بلکه compensation_failed است
            // (اسکیما status VARCHAR(20) است و بدون مایگریشن پذیرفته می‌شود).
            $compensationFullySucceeded = $this->compensate($e, $context);
            $this->updateStatus($compensationFullySucceeded ? 'compensated' : 'compensation_failed');

            if ($e instanceof \RuntimeException) {
                throw $e;
            }
            // FIX-S34-B14-F14 (گزارش بخش ۱۴): شکستِ فنیِ زیرساخت با کلاس صریح
            // TechnicalException پیچیده می‌شود (extends RuntimeException — سازگاری کامل
            // با catchهای موجود) تا مرزِ «پیام فنی/پیام امن کاربر» در کنترلرها قابل
            // تفکیک باشد؛ متن کامل فقط در لاگ/Sentry می‌ماند.
            throw new \App\Exceptions\TechnicalException(
                'Saga transaction failed and compensated: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * ─── رفع باگ بن‌بست تراکنش‌های تو در تو (Nested Transaction Deadlock Fix) ────
     * بررسی هوشمندانه وضعیت تراکنش بیرونی (inTransaction):
     * اگر کنترلر بیرونی قبلاً تراکنش باز کرده باشد، به‌جای شلیک مجدد beginTransaction (که ارور می‌دهد)،
     * از مکانیزم SAVEPOINT استفاده می‌شود تا زیرتراکنش جبرانی بدون فروپاشی تراکنش اصلی مهار شود.
     *
     * FIX-S26-P2-3: بازگشت bool (true = همهٔ جبران‌های اجراشده موفق). نام
     * savepoint با اندیس یکتای گام در زنجیرهٔ معکوس ساخته می‌شود؛ نامِ مشتق از
     * ۲۰ نویسهٔ اولِ نام گام، دو گامِ هم‌پیشوند را روی یک savepoint نگاشت می‌کرد
     * (SAVEPOINT دوم، اولی را بازتعریف می‌کرد و ROLLBACK TO به مقصد اشتباه
     * می‌رفت). پس از موفقیت هم RELEASE می‌شود تا savepoint جمع نشود.
     *
     * @param array<string, mixed> $context
     */
    private function compensate(\Throwable $error, array $context): bool
    {
        $allSucceeded = true;
        $reversedSteps = array_reverse($this->executedSteps, true);
        foreach ($reversedSteps as $stepIndex => $step) {
            if ($step['compensate']) {
                $stepCleanName = preg_replace('/[^a-zA-Z0-9_]/', '_', $step['name']);
                // اندیس گام تضمین یکتایی نام savepoint می‌کند (حداکثر طول ~۳۵ < ۶۴)
                $savepointName = "saga_comp_{$stepIndex}_" . substr($stepCleanName ?? 'step', 0, 20);
                $hasOuterTransaction = $this->db->inTransaction();

                try {
                    $this->logger->warning("saga.compensate", ['step' => $step['name']]);
                    
                    if (!$hasOuterTransaction) {
                        $this->db->beginTransaction();
                    } else {
                        $this->db->prepare("SAVEPOINT {$savepointName}")->execute();
                    }

                    $result = call_user_func($step['compensate'], $error, $step['result'] ?? $context);
                    
                    if (!$hasOuterTransaction) {
                        $this->db->commit();
                    } else {
                        $this->db->prepare("RELEASE SAVEPOINT {$savepointName}")->execute();
                    }
                    
                } catch (\Throwable $ce) {
                    $allSucceeded = false;
                    // FIX-R36-W3 (F-A11-12): خودِ ROLLBACK TO SAVEPOINT می‌تواند
                    // throw کند (savepoint آزادشده/نامعلوم پس از خطای tx بیرونی) —
                    // استثنای جدید از compensate() بیرون می‌زد،
                    // updateStatus('compensation_failed') هرگز اجرا نمی‌شد (saga
                    // برای همیشه در started گیر می‌کرد) و خطای اصلی هم گم می‌شد.
                    // اکنون rollback در try/catch خودش است: هر شکستش فقط ثبت
                    // می‌شود و حلقهٔ جبرانِ گام‌های بعدی + ثبت وضعیت ادامه می‌یابد.
                    try {
                        if (!$hasOuterTransaction && $this->db->inTransaction()) {
                            $this->db->rollback();
                        } elseif ($hasOuterTransaction) {
                            $this->db->prepare("ROLLBACK TO SAVEPOINT {$savepointName}")->execute();
                        }
                    } catch (\Throwable $rbError) {
                        $this->logger->critical("saga.compensate.rollback_failed", [
                            'step' => $step['name'],
                            'error' => $rbError->getMessage(),
                        ]);
                        \App\Services\Sentry\SentryExceptionHandler::captureException($rbError, null, [
                            'operation'    => 'saga.compensate.rollback_failed',
                            'saga_name'    => $this->sagaName,
                            'execution_id' => $this->executionId,
                            'step'         => $step['name'],
                        ]);
                    }
                    $this->logger->critical("saga.compensate.failed", ['step' => $step['name'], 'error' => $ce->getMessage()]);
                    \App\Services\Sentry\SentryExceptionHandler::captureException($ce, null, [
                        'operation'    => 'saga.compensate.failed',
                        'saga_name'    => $this->sagaName,
                        'execution_id' => $this->executionId,
                        'step'         => $step['name'],
                    ]);
                }
            }
        }
        return $allSucceeded;
    }

    private function saveState(): void
    {
        // 🛡️ ARCHITECTURE FIX (Saga Recovery Guard): استخراج کامل متادیتای مراحل
        // حفظ متادیتای گام‌ها برای دیباگ/ممیزی (Worker بازیابی جدا حذف شده؛ جبران فقط in-process است)
        // FIX-M6-07: شناسهٔ ترتیبی گام هم ذخیره می‌شود تا ردیف‌های startedِ نیمه‌تمام
        // برای reconciliation دستی/آینده قابل ارجاع دقیق باشند.
        $state = array_values(array_map(function($index, $s) {
            $comp = $s['compensate'] ?? null;
            $type = 'unknown';
            $class = null;

            if (is_array($comp) && isset($comp[0])) {
                $type = 'class';
                $class = is_object($comp[0]) ? get_class($comp[0]) : $comp[0];
            } elseif (is_string($comp) && str_contains($comp, '::')) {
                $type = 'class';
                $class = explode('::', $comp)[0];
            } elseif ($comp instanceof \Closure) {
                $type = 'closure';
            }

            return [
                'step_index' => $index,
                'name' => $s['name'],
                'type' => $type,
                'class' => $class,
                'result' => $s['result'] ?? null
            ];
        }, array_keys($this->executedSteps), $this->executedSteps));

        $this->db->prepare("UPDATE saga_executions SET executed_steps = ?, updated_at = NOW() WHERE id = ?")
                 ->execute([json_encode($state), $this->executionId]);
    }

    private function updateStatus(string $status): void
    {
        $this->db->prepare("UPDATE saga_executions SET status = ?, updated_at = NOW() WHERE id = ?")
                 ->execute([$status, $this->executionId]);
    }
}
