<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use Core\Container;
use Core\EventDispatcher;
use Core\Queue;

/**
 * QueueWorker - executes queued jobs and centralizes retry/DLQ handling.
 *
 * Core\Queue فقط storage abstraction باقی می‌ماند؛ اجرای Jobها اینجا انجام می‌شود.
 */
class QueueWorker
{


    private bool $shouldQuit = false;

    private \App\Contracts\LoggerInterface $logger;
    private Queue $queue;

    #[\Core\Attributes\Inject]
    private Container $container;

    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        Queue $queue
    ) {        $this->logger = $logger;
        $this->queue = $queue;
        $this->container = Container::getInstance();

                $this->registerGracefulShutdownHandler();
    }

    private function registerGracefulShutdownHandler(): void
    {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            $handler = function ($signo) {
                $this->logger->info('queue_worker.graceful_shutdown_initiated', ['signal' => $signo]);
                $this->shouldQuit = true;
            };
            pcntl_signal(SIGTERM, $handler);
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGQUIT, $handler);
        }
    }

    /**
     * آیا ورکر درخواست توقف دریافت کرده؟ (برای حلقهٔ دیمن در QueueWorkCommand)
     */
    public function shouldQuit(): bool
    {
        return $this->shouldQuit;
    }

    /**
     * تنظیم سقف تلاش‌های صف در زمان اجرا (فلگ --tries ورکرها در supervisor)
     */
    public function setMaxAttempts(int $attempts): void
    {
        $this->queue->setMaxAttempts($attempts);
    }

    /**
     * @param list<string>|null $allowedJobs
     * @return array<string, mixed>
     */
    public function work(?string $queueName = null, int $limit = 10, ?array $allowedJobs = null): array
    {
        $processed = 0;
        $failed = 0;
        $skipped = 0;
        $limit = max(1, min(500, $limit));
        $allowedJobs ??= $this->defaultAllowedJobs();

        for ($i = 0; $i < $limit; $i++) {
            if ($this->shouldQuit) {
                $this->logger->info('queue_worker.stopped_gracefully', ['processed' => $processed]);
                break;
            }

            // Memory Guard: خروج تمیز اگه مصرف RAM از سقف رد شد (Supervisor ریستارت میکنه)
            $memoryLimit = int_value(config('queue.memory_limit_mb', 128)) * 1024 * 1024;
            if (memory_get_usage(true) > $memoryLimit) {
                $this->logger->warning('queue_worker.memory_limit_reached', [
                    'usage_mb' => round(memory_get_usage(true) / 1024 / 1024, 1),
                    'limit_mb' => $memoryLimit / 1024 / 1024,
                    'processed' => $processed,
                ]);
                break;
            }

            $job = $this->queue->pop($queueName);
            if (!$job) {
                break; // No more jobs
            }

            try {
                // اجرای خطی و همگام جاب‌ها - مقیاس‌پذیری افقی (Horizontal Scaling) 
                // باید از طریق اجرای چندین Worker به صورت موازی (مثلاً با Supervisor) انجام شود.
                // Record attempt for the system-wide retry budget tracking
                \Core\RetryPolicy::recordAttempt('queue:' . ($queueName ?: 'default'));
                $this->handleJob($job, $allowedJobs);
                if ($this->queue->delete(int_value($job['id']), $this->reservationToken($job))) {
                    $processed++;
                } else {
                    // مالکیت رزرو از دست رفته است؛ worker قدیمی نباید job جدید را ack کند.
                    $skipped++;
                    $this->logger->warning('queue_worker.ack_ownership_lost', [
                        'job_id' => $job['id'], // FIX-PSTAN: گارد isset در ابتدای بلوک وجودش را تضمین کرده؛ ?? مرده بود
                    ]);
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->handleFailure($job, $e, $queueName);
            } finally {
                $this->performMemoryCleanup();
            }
        }

        return [
            'processed_jobs' => $processed,
            'failed_jobs' => $failed,
            'skipped_jobs' => $skipped,
        ];
    }

    /**
     * @param array<string, mixed> $job
     * @param list<string> $allowedJobs
     */
    private function handleJob(array $job, array $allowedJobs): void
    {
        $jobClass = str_value($job['job'] ?? '');
        $data = is_array($job['data'] ?? null) ? $job['data'] : [];
        $meta = is_array($job['meta'] ?? null) ? $job['meta'] : [];

        Container::resetTraceStack();

        $correlationId = is_string($meta['correlation_id'] ?? null) ? $meta['correlation_id'] : null;
        $traceId = is_string($meta['trace_id'] ?? null) ? $meta['trace_id'] : null;
        
        if ($traceId) {
            // Worker — trace ID already propagated via job payload // Propagate distributed trace context
        }

        if ($correlationId && method_exists($this->logger, 'withContext')) {
            $this->logger->withContext([
                'correlation_id' => $correlationId,
                'trace_id' => $traceId,
                'queue_job_id' => $job['id'] ?? null,
            ]);
        }

        if ($jobClass === 'dispatch_event') {
            $dispatcher = $this->container->make(EventDispatcher::class);
            $eventTtl = max($this->visibilityTimeout() * 2, 300);
            if (isset($job['id']) && int_value($job['id']) > 0) {
                // FIX-M6-03: همان گیتِ lease-lost مسیر جاب معمول — بدون مالکیتِ
                // زنده، دیسپچ رویداد (= side effect) ممنوع است.
                $eventKeptAlive = true;
                try {
                    $eventKeptAlive = $this->queue->keepAlive(
                        int_value($job['id']),
                        str_value($job['queue'] ?? 'default'),
                        $eventTtl,
                        $this->reservationToken($job)
                    );
                } catch (\Throwable $e) {
                    $eventKeptAlive = true;
                }
                if ($eventKeptAlive === false) {
                    $this->logger->warning('queue_worker.lease_lost_before_event_dispatch', [
                        'job_id' => $job['id'],
                        'queue' => $job['queue'] ?? 'default',
                    ]);
                    throw new \RuntimeException(
                        'Queue lease lost before event dispatch; refusing to run side effects.',
                        0
                    );
                }
            }
            $heartbeatActive = $this->startVisibilityHeartbeat($job, $eventTtl);
            try {
                $dispatcher->processQueuedEvent($job);
            } finally {
                if ($heartbeatActive) {
                    $this->stopVisibilityHeartbeat();
                }
            }
            return;
        }

        if (!in_array($jobClass, $allowedJobs, true)) {
            throw new \RuntimeException("Queue job not allowed: {$jobClass}");
        }

        if (!class_exists($jobClass)) {
            throw new \RuntimeException("Queue job not found: {$jobClass}");
        }

        $handler = $this->container->make($jobClass);

        if (!method_exists($handler, 'handle')) {
            throw new \RuntimeException("Queue job has no handle method: {$jobClass}");
        }

        // 🛡️ Long-running Job Visibility Contract (FIX-R18-M9, جایگزین Issue #9):
        //
        //   * هر Job می‌تواند بدترین زمان اجرای خود را با پراپرتی عمومی
        //     `public int $timeoutSeconds = N;` اعلام کند.
        //   * Worker پیش از اجرا، visibility جاب را روی
        //     max(queue.visibility_timeout, timeoutSeconds*2, 300) ثانیه extended می‌کند
        //     تا sweep خودترمیمِ Queue::popSingleQueue (بازپاپِ reserved منقضی) هرگز
        //     یک جابِ زنده را دوباره تحویل نگیرد و اجرای موازی/دوبله رخ ندهد.
        //   * اگر TTL محاسبه‌شده از visibility پیکربندی بلندتر باشد (جاب طولانی)،
        //     Worker یک heartbeat مبتنی بر pcntl_alarm نصب می‌کند که هر
        //     visibility/3 ثانیه keepAlive را touch می‌کند؛ پس جاب‌های طولانی‌تر از
        //     TTL هم امن‌اند. بدون pcntl، فقط گسترش TTL اولیه اعمال می‌شود.
        $keepAliveTtl = $this->resolveKeepAliveTtl($handler);

        if (isset($job['id']) && int_value($job['id']) > 0) {
            $keptAlive = true;
            try {
                $keptAlive = $this->queue->keepAlive(
                    int_value($job['id']),
                    str_value($job['queue'] ?? 'default'),
                    $keepAliveTtl,
                    $this->reservationToken($job)
                );
            } catch (\Throwable $e) {
                // خطای Redis/transport outcome مبهم دارد؛ اجرا مثل قبل ادامه می‌یابد
                // (heartbeat و ack/fail توکن‌دار در پایین‌دست محافظت می‌کنند).
                $keptAlive = true;
            }

            // FIX-M6-03: keepAlive === false یعنی مالکیت رزرو از دست رفته است
            // (visibility منقضی، sweep جاب را به worker دیگری داده). اجرای handler
            // در این حالت = اثر جانبی موازی با مالک جدید. پیش از هر side-effect
            // اجرا را متوقف می‌کنیم (cancel-at-entry).
            if ($keptAlive === false) {
                $this->logger->warning('queue_worker.lease_lost_before_execution', [
                    'job_id' => $job['id'], // FIX-PSTAN: گارد isset ابتدای بلوک وجودش را تضمین کرده؛ ?? مرده بود
                    'queue' => $job['queue'] ?? 'default',
                    'job' => $jobClass,
                ]);
                throw new \RuntimeException(
                    "Queue lease lost before execution (job {$jobClass}); refusing to run side effects.",
                    0
                );
            }
        }

        $heartbeatActive = $this->startVisibilityHeartbeat($job, $keepAliveTtl);

        try {
            $this->invokeHandler($handler, $data, $jobClass);
        } finally {
            if ($heartbeatActive) {
                $this->stopVisibilityHeartbeat();
            }
        }
    }

    /**
     * Invoke a queued job using one explicit payload contract.
     *
     * Queue::push stores data as an array. Jobs with a single array payload keep
     * receiving the whole payload, while scalar/multi-argument jobs may use either
     * a positional list or an associative map keyed by parameter name.
     *
     * @param array<int|string, mixed> $data
     */
    private function invokeHandler(object $handler, array $data, string $jobClass): mixed
    {
        $method = new \ReflectionMethod($handler, 'handle');
        $parameters = $method->getParameters();

        if ($parameters === []) {
            return $method->invokeArgs($handler, []);
        }

        if (count($parameters) === 1) {
            $parameter = $parameters[0];
            $name = $parameter->getName();
            $type = $parameter->getType();

            if ($type instanceof \ReflectionNamedType && $type->getName() === 'array') {
                $value = array_key_exists($name, $data) && is_array($data[$name])
                    ? $data[$name]
                    : $data;
                return $method->invokeArgs($handler, [$value]);
            }

            if (array_is_list($data)) {
                $value = $data[0] ?? null;
            } elseif (array_key_exists($name, $data)) {
                $value = $data[$name];
            } else {
                $value = $data;
            }

            return $method->invokeArgs($handler, [$this->coerceJobArgument($value, $parameter)]);
        }

        $args = [];
        $isPositional = array_is_list($data);
        foreach ($parameters as $index => $parameter) {
            $name = $parameter->getName();
            $hasValue = $isPositional
                ? array_key_exists($index, $data)
                : array_key_exists($name, $data);

            if (!$hasValue) {
                if ($parameter->isDefaultValueAvailable()) {
                    $args[] = $parameter->getDefaultValue();
                    continue;
                }
                if ($parameter->allowsNull()) {
                    $args[] = null;
                    continue;
                }
                throw new \InvalidArgumentException("Queue job {$jobClass} is missing argument: {$name}");
            }

            $value = $isPositional ? $data[$index] : $data[$name];
            $args[] = $this->coerceJobArgument($value, $parameter);
        }

        return $method->invokeArgs($handler, $args);
    }

    private function coerceJobArgument(mixed $value, \ReflectionParameter $parameter): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            if ($type instanceof \ReflectionNamedType) {
                return match ($type->getName()) {
                    'int' => is_numeric($value) ? (int)$value : $value,
                    'float' => is_numeric($value) ? (float)$value : $value,
                    'string' => is_scalar($value) ? (string)$value : $value,
                    'bool' => is_bool($value) ? $value : (bool)$value,
                    'array' => is_array($value) ? $value : $value,
                    default => $value,
                };
            }
            return $value;
        }

        if ($type->getName() === 'stdClass' && is_array($value)) {
            return (object)$value;
        }

        return $value;
    }

    /**
     * FIX-R18-M9: TTL نگه‌داشتن visibility برای یک جاب.
     * قرارداد: Job با `public int $timeoutSeconds` بدترین زمان اجرا را اعلام می‌کند؛
     * TTL = max(visibility_timeout پیکربندی, timeoutSeconds*2, 300).
     */
    private function resolveKeepAliveTtl(object $handler): int
    {
        $visibility = $this->visibilityTimeout();
        $jobTimeout = 0;
        if (isset($handler->timeoutSeconds) && is_int($handler->timeoutSeconds) && $handler->timeoutSeconds > 0) {
            $jobTimeout = $handler->timeoutSeconds;
        }

        return max($visibility, $jobTimeout * 2, 300);
    }

    private function visibilityTimeout(): int
    {
        return max(1, int_value(config('queue.visibility_timeout', 90)));
    }

    /** @param array<string, mixed> $job */
    private function reservationToken(array $job): ?string
    {
        $token = $job['reservation_token'] ?? null;
        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * FIX-R18-M9: نصب heartbeat دوره‌ای مبتنی بر alarm برای جاب‌های طولانی.
     * هر visibility/3 ثانیه (حداقل 10s) keepAlive touch می‌شود تا reserved جاب
     * منقضی نشود. Handler فقط keepAlive را صدا می‌زند و دوباره alarm را می‌سازد؛
     * هیچ state دیگری را لمس نمی‌کند. در نبود pcntl (یا job کوتاه) false برمی‌گرداند.
     *
     * @param array<string, mixed> $job
     */
    private function startVisibilityHeartbeat(array $job, int $keepAliveTtl): bool
    {
        if (!function_exists('pcntl_alarm') || !function_exists('pcntl_signal')) {
            return false; // (a)+(b) only — heartbeat اختیاری است
        }

        $jobId = int_value($job['id'] ?? 0);
        if ($jobId <= 0) {
            return false;
        }

        // جاب کوتاه (TTL == visibility پایه) نیازی به heartbeat ندارد.
        if ($keepAliveTtl <= $this->visibilityTimeout()) {
            return false;
        }

        $queue = str_value($job['queue'] ?? 'default');
        $interval = max(10, (int)ceil($this->visibilityTimeout() / 3));
        $reservationToken = $this->reservationToken($job);

        pcntl_async_signals(true);
        pcntl_signal(\SIGALRM, function (int $signo) use ($jobId, $queue, $interval, $keepAliveTtl, $reservationToken): void {
            try {
                $renewed = $this->queue->keepAlive($jobId, $queue, $keepAliveTtl, $reservationToken);

                // FIX-M6-03: false = lease باخته شده (توکن/عضویت reserved دیگر ما
                // نیست). تمدید بعدی هم بی‌فایده است؛ alarm را مسلح نمی‌کنیم و
                // فقدان lease را بحرانی ثبت می‌کنیم. handler جاری PHP نمی‌تواند
                // وسط کار abort شود، اما ack/fail توکن‌دارِ پایین‌دست رد می‌شود و
                // «اثر جانبی موازی» با لاگ قابل‌پیگیری می‌ماند.
                if ($renewed === false) {
                    $this->logger->critical('queue_worker.lease_lost_during_execution', [
                        'job_id' => $jobId,
                        'queue' => $queue,
                    ]);
                    return; // بدون re-arm — heartbeat این جاب پایان یافته است
                }
            } catch (\Throwable $e) {
                // نبودِ جاب/خطای Redis نباید اجرای جاب اصلی را قطع کند؛
                // keepAlive بعدی دوباره تلاش می‌کند.
                $this->logger->warning('queue_worker.visibility_heartbeat_failed', [
                    'job_id' => $jobId,
                    'queue' => $queue,
                    'error' => $e->getMessage(),
                ]);
            }
            // re-arm برای تیک بعدی
            pcntl_alarm($interval);
        });
        pcntl_alarm($interval);

        return true;
    }

    /** FIX-R18-M9: لغو alarm و بازگرداندن handler پیش‌فرض SIGALRM پس از پایان جاب. */
    private function stopVisibilityHeartbeat(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
        if (function_exists('pcntl_signal')) {
            pcntl_signal(\SIGALRM, \SIG_DFL);
        }
    }

    /** @param array<string, mixed> $job */
    private function handleFailure(array $job, \Throwable $e, ?string $queueName = null): void
    {
        $attempts = int_value($job['attempts'] ?? 0);
        $jobClass = str_value($job['job'] ?? '');
        $context = 'queue:' . ($queueName ?: 'default');

        $this->logger->error('queue_job_failed', [
            'job_id' => $job['id'] ?? null,
            'job' => $jobClass,
            'attempts' => $attempts,
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => config('app.debug') ? substr($e->getTraceAsString(), 0, 2048) : null,
        ]);

        try {
            $isFatal = $this->isFatalException($e);

            if ($isFatal || $attempts >= $this->queue->getMaxAttempts()) {
                // Poison Message Handler Logic: In-place classification
                $classificationResult = $this->classifyError($e);
                $errorClass = $classificationResult['class'];
                $status = $classificationResult['status'];
                $nextRetryAt = null;

                // Smart retry for transient errors that hit max attempts
                if ($errorClass === 'transient') {
                    // Maximum of 3 extra smart retries inside the DLQ
                    $failureData = is_array($job['data'] ?? null) ? $job['data'] : [];
                    $dlqRetries = int_value($failureData['_dlq_retry_count'] ?? 0);
                    if ($dlqRetries < 3) {
                        $status = 'retrying';
                        // Exponential backoff: 1h, 4h, 12h
                        $backoffHours = [1, 4, 12];
                        $nextRetryAt = time() + ($backoffHours[$dlqRetries] * 3600);
                    } else {
                        $status = 'dead_letter'; // Give up after DLQ retries exhausted
                    }
                } elseif ($errorClass === 'business') {
                    $this->logger->critical('queue_poison_message_quarantined', [
                        'job_id' => $job['id'] ?? null,
                        'job' => $jobClass,
                        'error' => $e->getMessage()
                    ]);
                }

                // 🛡️ FIX-CH10: شکستِ قطعی (terminal، بدون smart-retry بعدی) ⇒
                // جبرانِ durable جاب‌های جبران‌پذیر — دقیقاً پیش از ثبت DLQ.
                // شکستِ خودِ جبران فقط لاگ می‌شود تا مسیر DLQ سالم بماند.
                if ($status !== 'retrying' && class_exists($jobClass)) {
                    try {
                        $finalHandler = $this->container->make($jobClass);
                        if ($finalHandler instanceof \App\Contracts\FinalFailureAwareInterface) {
                            $finalHandler->onFinalFailure(is_array($job['data'] ?? null) ? $job['data'] : [], $e);
                        }
                    } catch (\Throwable $compensateError) {
                        $this->logger->error('queue_worker.final_failure_compensation_failed', [
                            'job' => $jobClass,
                            'error' => $compensateError->getMessage(),
                        ]);
                    }
                }

                $this->queue->fail(
                    int_value($job['id']),
                    $e,
                    str_value($errorClass),
                    str_value($status),
                    $nextRetryAt,
                    $this->reservationToken($job)
                );
                
                $this->logger->warning('queue_job_sent_to_dlq', [
                    'job_id' => $job['id'] ?? null,
                    'job' => $jobClass,
                    'reason' => $isFatal ? 'fatal_error' : 'max_attempts_reached',
                    'classification' => $errorClass,
                    'status' => $status
                ]);

                // Sentry Integration: Capture DLQ failures for monitoring/alerting
                try {
                    \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                        'queue_job_id' => $job['id'] ?? null,
                        'queue_job_class' => $jobClass,
                        'attempts' => $attempts,
                        'dlq_status' => $status
                    ]);
                } catch (\Throwable $sentryError) {
                    $this->logger->debug('queue_worker.sentry_capture_failed', ['error' => $sentryError->getMessage()]);
                    // Fail silently for sentry
                }
                return;
            }

            // System-wide Retry Budget check to prevent Queue Retry Storm
            if (!\Core\RetryPolicy::acquireRetryBudget($context)) {
                $this->logger->critical('queue_job_aborted_budget', [
                    'job_id' => $job['id'] ?? null,
                    'job' => $jobClass,
                    'context' => $context
                ]);
                $this->queue->fail(
                    int_value($job['id']),
                    new \RuntimeException("Queue Retry Storm protection: system-wide retry budget exhausted for context {$context}. " . $e->getMessage(), 503, $e),
                    'unknown',
                    'pending_analysis',
                    null,
                    $this->reservationToken($job)
                );
                return;
            }

            // Calculate customized retry delay if defined on the job handler
            $delay = 0;
            if (class_exists($jobClass)) {
                try {
                    $handler = $this->container->make($jobClass);
                    if (method_exists($handler, 'retryAfter')) {
                        $delay = (int) $handler->retryAfter($attempts);
                    } elseif (property_exists($handler, 'backoff')) {
                        $delay = (int) $handler->backoff;
                    }
                } catch (\Throwable $inspectErr) {
                    $this->logger->debug('queue_worker.retry_after_inspection_failed', [
                        'job' => $jobClass,
                        'error' => $inspectErr->getMessage(),
                    ]);
                    // Fail-safe to default exponential delay if instantiation fails
                }
            }

            $this->queue->release(int_value($job['id']), $delay, $this->reservationToken($job));
            $this->logger->warning('queue_job_released_retry', [
                'job_id' => $job['id'] ?? null,
                'job' => $jobClass,
                'attempts' => $attempts,
                'delay_applied' => $delay,
            ]);
        } catch (\Throwable $failError) {
            $this->logger->critical('queue_failure_handler_failed', [
                'job_id' => $job['id'] ?? null,
                'job' => $jobClass,
                'error' => $failError->getMessage(),
            ]);
        }
    }

    /**
     * Determines if an exception should immediately send the job to DLQ
     * without attempting any further retries.
     */
    private function isFatalException(\Throwable $e): bool
    {
        // نکته: \App\Exceptions\BusinessException فرزندِ \Core\Exceptions\BusinessException
        // است، بنابراین بررسی نوع پایه هر دو را (و نیز زیرکلاس‌های Domain/
        // InsufficientBalance/InvalidState را) پوشش می‌دهد.
        if ($e instanceof \Core\Exceptions\ValidationException ||
            $e instanceof \Core\Exceptions\BusinessException ||
            $e instanceof \InvalidArgumentException ||
            $e instanceof \TypeError) {
            return true;
        }

        if ($e instanceof \PDOException) {
            // Check for SQLSTATE 23000: Integrity constraint violation
            if (isset($e->errorInfo[0]) && $e->errorInfo[0] === '23000') {
                return true;
            }
            // Check for syntax errors which won't fix themselves (42000)
            if (isset($e->errorInfo[0]) && $e->errorInfo[0] === '42000') {
                return true;
            }
        }

        return false;
    }

    /**
     * Poison Message Handler: Classify the error to determine DLQ routing
     */
    /** @return array<string, mixed> */
    private function classifyError(\Throwable $e): array
    {
        $class = get_class($e);
        $message = strtolower($e->getMessage());

        // 1. Business Logic Errors -> Quarantined
        // نوع پایه بررسی می‌شود تا App\...\BusinessException و زیرکلاس‌های
        // Domain/InsufficientBalance/InvalidState نیز طبقه‌بندی شوند.
        if ($e instanceof \Core\Exceptions\BusinessException ||
            $e instanceof \Core\Exceptions\ValidationException) {
            return ['class' => 'business', 'status' => 'quarantined'];
        }

        // 2. Transient Errors (Network, DB Lock, Timeout) -> Retrying
        if ($e instanceof \PDOException) {
            $sqlState = $e->errorInfo[0] ?? '';
            // Deadlock, Connection Timeout, Server Has Gone Away
            if (in_array($sqlState, ['40001', 'HY000', '08S01']) || str_contains($message, 'timeout') || str_contains($message, 'lock')) {
                return ['class' => 'transient', 'status' => 'retrying'];
            }
        }
        if (str_contains($message, 'timeout') || str_contains($message, 'connection') || str_contains($message, 'network')) {
            return ['class' => 'transient', 'status' => 'retrying'];
        }

        // 3. Permanent Errors (Syntax, Type, Not Found) -> Dead Letter
        if ($e instanceof \TypeError || 
            $e instanceof \ParseError || 
            $e instanceof \InvalidArgumentException ||
            str_contains($message, 'not found') || 
            str_contains($message, 'syntax error')) {
            return ['class' => 'permanent', 'status' => 'dead_letter'];
        }

        // Default
        return ['class' => 'unknown', 'status' => 'pending_analysis'];
    }

    /**
     * FIX-C130 (یافتهٔ ۱۳۰): گیت allowlist مشترک برای «همهٔ» مسیرهای بازصف‌کردن
     * (ورکر، compensation و بازپخش دستی dlq:retry / FailedJob::retry) — قبلاً
     * مسیرهای دستی بدون allowlist هر کلاسِ داخل payload را push می‌کردند.
     * fail-loud روی config خراب، fallback مشترک وقتی config غایب است.
     */
    public static function isJobAllowed(string $jobClass): bool
    {
        $configured = config('queue.allowed_jobs');
        if ($configured !== null) {
            if (!is_array($configured) || array_filter($configured, 'is_string') !== $configured) {
                throw new \UnexpectedValueException('queue.allowed_jobs must be a list of class strings.');
            }
            return in_array($jobClass, array_values($configured), true);
        }
        return in_array($jobClass, self::fallbackAllowedJobs(), true);
    }

    /** @return list<string> */
    private function defaultAllowedJobs(): array
    {
        $configured = config('queue.allowed_jobs');
        if ($configured !== null) {
            if (!is_array($configured) || array_filter($configured, 'is_string') !== $configured) {
                throw new \UnexpectedValueException('queue.allowed_jobs must be a list of class strings.');
            }
            return array_values($configured);
        }

        // FIX-R36-W3 (F-A11-07): single source of truth for the missing-config
        // fallback — DlqWorker's compensation allowlist now delegates here too,
        // so the two workers can never drift apart (before: QueueWorker kept
        // requeueing from this hardcoded list while DlqWorker went fail-closed
        // for every compensation the moment config('queue.allowed_jobs')
        // disappeared).
        return self::fallbackAllowedJobs();
    }

    /**
     * FIX-R36-W3 (F-A11-07): shared hardcoded allowlist used when
     * config('queue.allowed_jobs') is absent — consumed by both QueueWorker
     * (requeue eligibility) and DlqWorker (compensation eligibility).
     *
     * @return list<string>
     */
    public static function fallbackAllowedJobs(): array
    {
        return [
            \App\Jobs\ApplyWeeklyProfitLossJob::class,
            \App\Jobs\LogPerformanceJob::class,
            \App\Jobs\PersistBulkInAppNotificationJob::class,
            \App\Jobs\SendEmailJob::class,
            \App\Jobs\UpdateFraudScoreJob::class,
            \App\Jobs\InvestmentProfitDistributionJob::class,
            \App\Jobs\NotificationCleanupJob::class,
            \App\Jobs\EscrowTimeoutJob::class,
            \App\Jobs\CacheWarmupJob::class,
            // FIX-DEAD-JOB (راند ۹۱): ScoreRecalculationJob پران شد (بدون تولیدکننده؛
            // «اصلاح» applyDelta محور، لجر را هم آلوده می‌کرد) — جانشین: scores:rebuild
            \App\Jobs\PredictionGameSettlementJob::class,
            \App\Jobs\VitrineListingExpiryJob::class,
            \App\Jobs\InfluencerOrderTimeoutJob::class,
            \App\Jobs\SocialTaskApprovalReminderJob::class,
            \App\Jobs\AggregateAnalyticsJob::class,
            \App\Jobs\RunCronTaskJob::class,
        ];
    }

    /**
     * پاکسازی کامل حافظه پس از اجرای هر جاب در پروسه‌های طولانی (Long-running Queue Workers)
     */
    private function performMemoryCleanup(): void
    {
        $container = $this->container;

        // ۱. پاکسازی آبجکت‌های Scoped
        if (method_exists($container, 'flushScoped')) {
            $container->flushScoped();
        }

        // ۲. پاکسازی نمونه‌های سینگلتون اضافی برای ممانعت از نشت حافظه
        if (method_exists($container, 'flushSingletonInstances')) {
            $container->flushSingletonInstances();
        }

        // ۳. پاکسازی کش رفلکشن کانتینر
        if (method_exists($container, 'cleanupReflectionCache')) {
            $container->cleanupReflectionCache();
        }

        if ($container->has(\Core\Application::class)) {
            try {
                $app = $container->make(\Core\Application::class);
                if (is_object($app) && method_exists($app, 'forgetUser')) {
                    $app->forgetUser();
                }
            } catch (\Throwable $ignored) {
                // Application not bound in CLI container
            }
        }

        // ۴. بازگردانی وضعیت شنونده‌های رویداد به حالت اولیه بوت‌استرپ
        if ($container->has(EventDispatcher::class)) {
            try {
                $dispatcher = $container->make(EventDispatcher::class);
                if (method_exists($dispatcher, 'restoreBootstrapState')) {
                    $dispatcher->restoreBootstrapState();
                }
            } catch (\Throwable $ignored) {
                $this->logger->warning('queue_worker.cleanup.restore_state_failed', ['error' => $ignored->getMessage()]);
            }
        }

        // ۵. پاکسازی قفل‌های بجامانده در سیستم کش
        if ($container->has(\Core\Cache::class)) {
            try {
                $cache = $container->make(\Core\Cache::class);
                if (method_exists($cache, 'flushAllLocks')) {
                    $cache->flushAllLocks();
                }
            } catch (\Throwable $ignored) {
                $this->logger->debug('queue_worker.cleanup.flush_locks_failed', ['error' => $ignored->getMessage()]);
            }
        }

        // ۶. اجرای رفتگر برای بازپس‌گیری حافظه‌های چرخه‌ای
        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }

        // ۷. تازه‌سازی پیکربندی‌ها برای تغییرات feature flag یا config
        if (function_exists('config_reload')) {
            config_reload();
        }

        // ۸. ریست queryDepth استاتیک Database — جلوگیری از انباشت شمارنده
        try {
            $dbRef = new \ReflectionProperty(\Core\Database::class, 'queryDepth');
            // PHP 8.1+: setAccessible(true) is a no-op, deprecated since PHP 8.5.
            if (PHP_VERSION_ID < 80100) {
                $dbRef->setAccessible(true);
            }
            $dbRef->setValue(null, 0);
        } catch (\Throwable $e) {
            $this->logger->warning('queue_worker.cleanup.db_depth_reset_failed', ['error' => $e->getMessage()]);
        }
    }
}
