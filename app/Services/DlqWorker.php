<?php

declare(strict_types=1);

namespace App\Services;

use Core\Container;
use Core\Queue;
use App\Contracts\LoggerInterface;

class DlqWorker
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
                $this->logger->info('dlq_worker.graceful_shutdown_initiated', ['signal' => $signo]);
                $this->shouldQuit = true;
            };
            pcntl_signal(SIGTERM, $handler);
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGQUIT, $handler);
        }
    }

    /**
     * آیا ورکر درخواست توقف دریافت کرده؟ (برای حلقهٔ دیمن در DlqWorkCommand)
     */
    public function shouldQuit(): bool
    {
        return $this->shouldQuit;
    }

    /**
     * اجرای ورکر DLQ برای پردازش پیام‌های مرده
     */
    /** @return array<string, mixed> */
    public function work(int $limit = 10): array
    {
        $processed = 0;
        $compensated = 0;
        $archived = 0;
        $limit = max(1, min(500, $limit));

        for ($i = 0; $i < $limit; $i++) {
            if ($this->shouldQuit) {
                $this->logger->info('dlq_worker.stopped_gracefully', ['processed' => $processed]);
                break;
            }

            // ۱. برداشتن جاب از جدول failed_jobs
            $job = $this->queue->popDlq();
            if (!$job) {
                break; // دیگر جابی در DLQ نیست
            }

            try {
                $status = $this->processDlqJob($job);
                $processed++;
                if ($status === 'compensated') {
                    $compensated++;
                } elseif ($status === 'archived') {
                    $archived++;
                }
            } catch (\Throwable $e) {
                $this->logger->critical('dlq_worker.unhandled_exception', [
                    'dlq_job_id' => $job['id'] ?? null,
                    'error' => $e->getMessage()
                ]);
                // رزرو را آزاد کن تا ردیف در 'processing' قفل نشود و گم نشود
                // FIX-C04: آزادسازی گیت‌شده با توکن مالکیت — ورکر stall‌شده نمی‌تواند
                // رزرو ورکر جدید را آزاد/نابود کند.
                if (isset($job['id']) && is_int($job['id'])) {
                    try {
                        $claimToken = is_string($job['claim_token'] ?? null) ? $job['claim_token'] : null;
                        $this->queue->releaseDlqReservation($job['id'], $claimToken);
                    } catch (\Throwable $releaseError) {
                        $this->logger->error('dlq_worker.reservation_release_failed', [
                            'dlq_job_id' => $job['id'],
                            'error' => $releaseError->getMessage()
                        ]);
                    }
                }
            } finally {
                $this->performMemoryCleanup();
            }
        }

        return [
            'processed' => $processed,
            'compensated' => $compensated,
            'archived' => $archived
        ];
    }

    /**
     * ماشین وضعیت DLQ — تصمیم نهایی برای هر ردیف failed_jobs:
     *
     *   ۱. پیام سمی قطعی (Validation/TypeError/Parse): آرشیو و حذف.
     *   ۲. وضعیت‌های قابل بازیابی (retrying/pending_analysis) تا سقف ۳ چرخهٔ DLQ:
     *      بازگرداندن به صف اصلی با تاخیر نمایی و حافظهٔ تلاش پایدار
     *      (data.attempts + _dlq_retry_count + ستون retry_count).
     *   ۳. وضعیت پایانی (dead_letter) یا اتمام سقف: اجرای compensate() در صورت
     *      وجود، سپس آرشیو و اطلاع به ادمین.
     *
     * ترتیب عملیات: ابتدا صف، سپس حذف ردیف (at-least-once) — اگر ورکر بین
     * این دو بخوابد، ردیف رزروشده توسط بازیابی زامبی popDlq برمی‌گردد.
     */
    /** @param array<string, mixed> $job */
    private function processDlqJob(array $job): string
    {
        $jobId = int_value($job['id'] ?? 0);
        $jobClassValue = $job['job'] ?? '';
        $jobClass = is_string($jobClassValue) ? $jobClassValue : '';
        $dataValue = $job['data'] ?? [];
        $data = is_array($dataValue) ? $dataValue : [];
        $exceptionValue = $job['exception'] ?? '';
        $exceptionStr = is_scalar($exceptionValue) ? (string)$exceptionValue : '';
        $status = is_string($job['status'] ?? null) ? (string)$job['status'] : 'pending_analysis';

        // FIX-C04: توکن مالکیت رزرو برای گیت‌کردن همهٔ deleteها
        $claimToken = is_string($job['claim_token'] ?? null) && $job['claim_token'] !== ''
            ? $job['claim_token']
            : null;

        // حافظهٔ تلاش DLQ — یک منبع حقیقت واحد برای هر سه کلید
        $retryMemory = max(
            int_value($job['retry_count'] ?? ($job['attempts'] ?? 0)),
            (int)($data['attempts'] ?? 0)
        );

        // تشخیص اینکه آیا خطا سینتکس یا ولی‌دیشن است (Poison Message قطعی)
        if (str_contains($exceptionStr, 'ValidationException') || 
            str_contains($exceptionStr, 'TypeError') || 
            str_contains($exceptionStr, 'ParseError')) {
            
            // پیام سمی غیرقابل بازیابی
            $this->queue->deleteFailedJob($jobId, $claimToken);
            $this->queue->archiveDlqJob($job, 'unrecoverable_poison_message');
            return 'archived';
        }

        // بازیابی هوشمند: فقط وضعیت‌های قابل بازیابی و تا سقف ۳ چرخهٔ DLQ
        // (سقف با QueueWorker::handleFailure هم‌راستا است — رفع حلقهٔ بی‌نهایت)
        $requeueable = in_array($status, ['retrying', 'pending_analysis'], true);
        if ($requeueable && $retryMemory < 3) {
            $delay = (int)pow(2, $retryMemory) * 60; // 1, 2, 4 دقیقه
            $data['attempts'] = $retryMemory + 1; // آپدیت تعداد تلاش‌ها در دیتای جاب
            $data['_dlq_retry_count'] = $retryMemory + 1; // شمارندهٔ پایدار برای QueueWorker

            // FIX-R2-13: نام صف اصلی حفظ می‌شود — popDlq مقدار queue ردیف را
            // برمی‌گرداند اما اینجا null پاس داده می‌شد و resolveQueueName جاب‌های
            // صف سفارشی را به صف پیش‌فرض می‌فرستاد (routing/SLA خراب می‌شد).
            $originalQueue = is_string($job['queue'] ?? null) && trim((string)$job['queue']) !== ''
                ? trim((string)$job['queue'])
                : null;

            // بازگردانی به صف اصلی با تاخیر (ابتدا صف، سپس حذف ردیف — at-least-once)
            $this->queue->push($jobClass, $data, $originalQueue, $delay);
            $this->queue->deleteFailedJob($jobId, $claimToken);

            $this->logger->info('dlq_worker.requeued_with_backoff', [
                'job' => $jobClass,
                'delay_seconds' => $delay,
                'next_attempt' => $data['attempts'],
                'dlq_status' => $status
            ]);
            
            $this->queue->archiveDlqJob($job, 'requeued_to_main_with_backoff');
            return 'requeued';
        }

        // وضعیت پایانی (dead_letter) یا اتمام سقف بازیابی: تلاش برای اجرای جبران (Compensation)
        if (class_exists($jobClass)) {
            // FIX (Round-18 P2): همان گیت allowlist صف (QueueWorker::handleJob) —
            // کلاسِ جابِ دست‌کاری‌شده در ردیف failed_jobs هرگز instantiate نمی‌شود؛
            // جابِ غیرمجاز → لاگ + آرشیو به‌عنوان failed، بدون make().
            if (!$this->isAllowedJob($jobClass)) {
                $this->logger->warning('dlq_worker.compensation_blocked_by_allowlist', [
                    'job' => $jobClass,
                    'dlq_job_id' => $jobId,
                ]);
                $this->queue->deleteFailedJob($jobId, $claimToken);
                $this->queue->archiveDlqJob($job, 'compensation_blocked_disallowed_job');
                return 'archived';
            }

            try {
                $handler = $this->container->make($jobClass);
                
                // ۲. تلاش برای اجرای جبران (Compensation)
                if (method_exists($handler, 'compensate')) {
                    $this->logger->info('dlq_worker.running_compensation', ['job' => $jobClass]);
                    $handler->compensate($data, new \RuntimeException($exceptionStr));
                    
                    $this->queue->deleteFailedJob($jobId, $claimToken);
                    $this->queue->archiveDlqJob($job, 'compensated_successfully');
                    return 'compensated';
                }
            } catch (\Throwable $e) {
                $this->logger->error('dlq_worker.compensation_failed', [
                    'job' => $jobClass,
                    'error' => $e->getMessage()
                ]);
            }
        }

        // اگر نه Poison Message قطعی بود و نه متد جبرانی داشت،
        // فقط آرشیو می‌کنیم و برای مدیر نوتیفیکیشن می‌فرستیم.
        $this->notifyAdmin($job);
        $this->queue->deleteFailedJob($jobId, $claimToken);
        $this->queue->archiveDlqJob($job, 'archived_pending_manual_review');
        return 'archived';
    }

    /**
     * FIX (Round-18 P2): allowlist gate identical to QueueWorker's
     * (config('queue.allowed_jobs')). Malformed config = fail-loud:
     * DLQ compensation must never instantiate an unverified class.
     * FIX-R36-W3 (F-A11-07): *missing* config now falls back to the same
     * shared hardcoded allowlist QueueWorker uses (unified source) instead of
     * a DlqWorker-only silent fail-closed.
     */
    private function isAllowedJob(string $jobClass): bool
    {
        // FIX-C130: منبع واحد allowlist — همان QueueWorker::isJobAllowed()
        // (fail-loud روی config خراب؛ fallback مشترک وقتی config غایب است).
        return \App\Services\QueueWorker::isJobAllowed($jobClass);
    }

    /** @param array<string, mixed> $job */
    private function notifyAdmin(array $job): void
    {
        // در صورت نیاز ارسال ایمیل یا پیامک به ادمین برای بررسی دستی
        $this->logger->alert('dlq_worker.admin_action_required', [
            'dlq_job_id' => $job['id'],
            'job_class' => $job['job'],
            'failed_at' => $job['failed_at']
        ]);

        // FIX-R36-W3 (F-A11-08): «اطلاع به ادمین» قبلاً فقط یک alert لاگ بود —
        // پیام‌های «archived_pending_manual_review» تا بازبینیِ دستیِ لاگ دیده
        // نمی‌شدند. اکنون اعلان in-app به ادمین‌ها هم best-effort ارسال می‌شود؛
        // شکستِ اعلان هرگز آرشیو/جریان DLQ را نمی‌شکند (لاگ warning + ادامه).
        try {
            /** @var \App\Contracts\NotificationServiceInterface $notifications */
            $notifications = $this->container->make(\App\Contracts\NotificationServiceInterface::class);
            $notifications->sendToAdmins(
                'dlq_pending_manual_review',
                'پیام مردهٔ صف نیازمند بازبینی دستی',
                'یک پیام مرده بدون جبرانِ موفق آرشیو شد و به بازبینی دستی نیاز دارد.',
                [
                    'dlq_job_id' => is_scalar($job['id'] ?? null) ? (string)$job['id'] : '',
                    'job_class'  => is_scalar($job['job'] ?? null) ? (string)$job['job'] : '',
                    'failed_at'  => is_scalar($job['failed_at'] ?? null) ? (string)$job['failed_at'] : '',
                ],
                'high'
            );
        } catch (\Throwable $notifyError) {
            $this->logger->warning('dlq_worker.admin_notification_failed', [
                'dlq_job_id' => $job['id'] ?? null,
                'error' => $notifyError->getMessage(),
            ]);
        }
    }

    /**
     * پاکسازی کامل حافظه پس از اجرای هر جاب در پروسه‌های طولانی (Long-running Queue Workers)
     */
    private function performMemoryCleanup(): void
    {
        $container = $this->container;

        if (method_exists($container, 'flushScoped')) {
            $container->flushScoped();
        }

        if (method_exists($container, 'flushSingletonInstances')) {
            $container->flushSingletonInstances();
        }

        if (method_exists($container, 'cleanupReflectionCache')) {
            $container->cleanupReflectionCache();
        }

        if ($container->has(\Core\Application::class)) {
            try {
                $app = $container->make(\Core\Application::class);
                if (method_exists($app, 'forgetUser')) {
                    $app->forgetUser();
                }
            } catch (\Throwable $ignored) { /* intentional: non-blocking operation */ }
        }

        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }
}
