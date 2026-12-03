<?php

declare(strict_types=1);

namespace App\Commands;

use App\Contracts\CommandInterface;
use Core\Container;
use Core\Database;
use App\Services\Sentry\Alerting\AlertDispatcher;
use App\Services\Sentry\Alerting\EscalationManager;
use App\Services\Sentry\Audit\AdvancedAuditTrail;
use App\Services\Sentry\Analytics\DashboardService;

/**
 * 🛡️ FIX-S31RR2-H (هم‌کلاس FIX-S31-23): هستهٔ نگهداشت Sentry در زمان‌بندِ اصلی.
 *
 * مشکل: بلوک‌های حیاتی پایش (بلعِ صف اضطراری sentry_emergency.jsonl،
 * escalation/auto-resolve، پاکسازی ۹۰/۳۰روزه + راستی‌آزمایی زنجیرهٔ audit،
 * آمار روزانه، unmute ساعتی، هشدار Health-Score) فقط در
 * storage/cron/sentry-monitor.php سیم‌کشی شده بودند که «نصب دستیِ crontab»
 * می‌خواهد — روی استقرارِ پیش‌فرض (cron.php تنها) هرگز اجرا نمی‌شدند و
 * صف اضطراری دوباره بی‌سقف رشد می‌کرد (دقیقاً همان شکست‌محوری‌ای که
 * FIX-S31-23 برای بازپخش اسپول audit رفع کرد). این فرمان همان بلوک‌ها را
 * با همان قراردادها (گیت‌های کشِ روزانه/ساعتی، flock ضد هم‌پوشانی) در
 * زمان‌بند Kernel (هر ۵ دقیقه) اجرایی می‌کند.
 *
 * Usage: php cli.php sentry:monitor
 *
 * قراردادهای حفظ‌شده از اسکریپت میراثی:
 *  - قفلِ flock با «همان مسیر فایل» (chortke_sentry_cron.lock) ⇒ نصبِ هم‌زمانِ
 *    crontabِ دستیِ sentry-monitor.php و زمان‌بند، هرگز هم‌پوشان نمی‌شود.
 *  - کلیدهای گیت کش (cron:sentry:daily:*) مشترک‌اند ⇒ دوبل‌اجرا نمی‌سازد.
 *  - ارزیابی قواعد هشدار عمداً اینجا نیست — Kernel آن را هر ۱ دقیقه
 *    (alert_rule_engine) اجرا می‌کند؛ تکرار ۵دقیقه‌ایِ اسکریپت قدیمی زائد بود.
 *
 * خروجی: 0 = موفق؛ 1 = شکست کلی (قفل گرفته نشد/استثنای مهلک).
 * همهٔ خروجی از logger (echo در closure مشترک CLI/وب ممنوع — FIX-P3-CMD-164).
 */
class SentryMonitorCommand implements CommandInterface
{
    private const LOCK_PATH = 'chortke_sentry_cron.lock';

    /** 🛡️ FIX-S31RR2-I: کول‌داونِ هشدار Health-Score — قبلاً هر تیک ۵دقیقه‌ایِ
     * اسکریپت میراثی، تا وقتی score < 60 بود یک system_alerts + پوشِ کانال
     * بیرونی می‌ساخت (throttle ارسالِ high=300s/critical=60s هر دو ≤ فاصلهٔ
     * تیک ⇒ عملاً بدون کول‌داون). اکنون حداکثر یک پوش در هر ۳۰ دقیقه. */
    private const HEALTH_ALERT_COOLDOWN_SECONDS = 1800;

    private Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /** @param array<string, mixed> $args */
    public function run(array $args = []): int
    {
        $logger = \function_exists('logger') ? logger() : new \App\Support\FallbackLogger();
        $db = Database::getInstance();

        // FIX-S31-16 (همان قرارداد اسکریپت میراثی): قفل هم‌پوشانی — مسیر فایل
        // عیناً همان است تا اجرای زمان‌بند و crontabِ دستیِ قدیمی هرگز هم‌زمان
        // نشوند (نمونهٔ دوم بی‌صدا خارج می‌شود).
        $lockPath = sys_get_temp_dir() . '/' . self::LOCK_PATH;
        $cronLock = @fopen($lockPath, 'c');
        if ($cronLock === false || !flock($cronLock, LOCK_EX | LOCK_NB)) {
            if (is_resource($cronLock)) {
                @fclose($cronLock);
            }
            // نمونهٔ دیگری در حال اجراست — بدون خطا (اجرای بعدی همان کار را می‌کند)
            return 0;
        }

        try {
            $logger->info('sentry.monitor.started', ['channel' => 'cron-sentry']);

            // ==========================================
            // 0. Ingest Emergency Logs (هر ۵ دقیقه — پیش از هر کار دیگر)
            // 🛡️ FIX-S31-38: بلع فایل اضطراری (منطقهٔ FIX-R31R2 حفظ شد)
            // ==========================================
            try {
                $this->ingestEmergencyLogs();
            } catch (\Throwable $e) {
                $logger->error('sentry.emergency.ingest.failed', [
                    'channel' => 'cron-sentry', 'error' => $e->getMessage(),
                ]);
            }

            // ==========================================
            // 1. Process Escalations + Auto-resolve (هر ۵ دقیقه)
            // ==========================================
            try {
                $escalation = $this->container->make(EscalationManager::class);
                $escalated = $escalation->processEscalations();
                if (!empty($escalated)) {
                    $logger->info('sentry.escalations.processed', [
                        'channel' => 'cron-sentry', 'count' => count($escalated),
                    ]);
                }
                $resolved = $escalation->autoResolveAlerts();
                if ($resolved > 0) {
                    $logger->info('sentry.alerts.auto_resolved', [
                        'channel' => 'cron-sentry', 'count' => $resolved,
                    ]);
                }
            } catch (\Throwable $e) {
                $logger->error('sentry.escalation.failed', [
                    'channel' => 'cron-sentry', 'error' => $e->getMessage(),
                ]);
            }

            // ==========================================
            // 2. Cleanup Old Data (یک‌بار در روز — گیت کش، همان کلید اسکریپت میراثی)
            // ==========================================
            if ($this->dailyGate('cleanup', '2')) {
                try {
                    // FIX-S31-16: DELETE بچ‌بچ ۵۰۰۰تایی — قفل طولانی ممنوع.
                    $deletedEvents = 0;
                    do {
                        $batch = $db->query(
                            "DELETE FROM sentry_events
                             WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)
                             LIMIT 5000"
                        )->rowCount();
                        $deletedEvents += $batch;
                        if ($batch === 5000) {
                            usleep(200000);
                        }
                    } while ($batch === 5000);
                    if ($deletedEvents > 0) {
                        $logger->info('sentry.events.cleaned', [
                            'channel' => 'cron-sentry', 'deleted' => $deletedEvents,
                        ]);
                    }

                    $deletedTx = 0;
                    do {
                        $batch = $db->query(
                            "DELETE FROM performance_transactions
                             WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
                             LIMIT 5000"
                        )->rowCount();
                        $deletedTx += $batch;
                        if ($batch === 5000) {
                            usleep(200000);
                        }
                    } while ($batch === 5000);
                    if ($deletedTx > 0) {
                        $logger->info('sentry.transactions.cleaned', [
                            'channel' => 'cron-sentry', 'deleted' => $deletedTx,
                        ]);
                    }

                    $audit = $this->container->make(AdvancedAuditTrail::class);
                    $deleted = $audit->cleanupOldRecords();
                    if ($deleted > 0) {
                        $logger->info('sentry.audit.cleaned', [
                            'channel' => 'cron-sentry', 'deleted' => $deleted,
                        ]);
                    }

                    // FIX-R31R2 (زنجیرهٔ حسابرسی — سیم‌کشی تولید): راستی‌آزمایی
                    // روزانهٔ کل زنجیره پس از cleanup (limit=0 = کل زنجیره).
                    try {
                        $auditModel = new \App\Models\AuditTrail($db);
                        $integrity = $auditModel->verifyChainIntegrity(0);
                        $isHealthy = ($integrity['success'] ?? false) === true;
                        if (!$isHealthy) {
                            $logger->error('audit_trail.chain.integrity_failed', [
                                'channel' => 'cron-sentry',
                                'errors' => $integrity['errors'] ?? [],
                                'warnings' => $integrity['warnings'] ?? [],
                                'checked' => $integrity['checked'] ?? 0,
                            ]);
                        } else {
                            $logger->info('audit_trail.chain.integrity_ok', [
                                'channel' => 'cron-sentry',
                                'checked' => $integrity['checked'] ?? 0,
                                'warnings' => count($integrity['warnings'] ?? []),
                            ]);
                        }
                    } catch (\Throwable $integrityEx) {
                        $logger->error('audit_trail.chain.verify_crashed', [
                            'channel' => 'cron-sentry', 'error' => $integrityEx->getMessage(),
                        ]);
                    }
                } catch (\Throwable $e) {
                    $logger->error('sentry.cleanup.failed', [
                        'channel' => 'cron-sentry', 'error' => $e->getMessage(),
                    ]);
                }
            }

            // ==========================================
            // 3. Calculate Daily Statistics (نیمه‌شب — گیت کش مشترک)
            // ==========================================
            if ($this->dailyGate('stats', '0')) {
                try {
                    $yesterday = date('Y-m-d', strtotime('-1 day'));
                    $stats = $db->query(
                        "SELECT
                            COUNT(DISTINCT issue_id) as total_errors,
                            SUM(CASE WHEN level IN ('critical', 'fatal') THEN 1 ELSE 0 END) as critical_errors,
                            (SELECT COUNT(*) FROM performance_transactions WHERE DATE(created_at) = ?) as total_requests,
                            (SELECT COUNT(*) FROM performance_transactions WHERE DATE(created_at) = ? AND duration > 1000) as slow_requests,
                            (SELECT AVG(duration) FROM performance_transactions WHERE DATE(created_at) = ?) as avg_response_time,
                            (SELECT COUNT(DISTINCT user_id) FROM user_sessions WHERE DATE(last_activity) = ?) as unique_users
                         FROM sentry_events
                         WHERE DATE(created_at) = ?",
                        [$yesterday, $yesterday, $yesterday, $yesterday, $yesterday]
                    )->fetch(\PDO::FETCH_OBJ);

                    $db->query(
                        "INSERT INTO daily_statistics (
                            stat_date, total_errors, critical_errors, total_requests,
                            slow_requests, avg_response_time, unique_users
                        ) VALUES (?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            total_errors = VALUES(total_errors),
                            critical_errors = VALUES(critical_errors),
                            total_requests = VALUES(total_requests),
                            slow_requests = VALUES(slow_requests),
                            avg_response_time = VALUES(avg_response_time),
                            unique_users = VALUES(unique_users)",
                        [
                            $yesterday,
                            $stats->total_errors ?? 0,
                            $stats->critical_errors ?? 0,
                            $stats->total_requests ?? 0,
                            $stats->slow_requests ?? 0,
                            $stats->avg_response_time ?? 0,
                            $stats->unique_users ?? 0,
                        ]
                    );
                    $logger->info('sentry.stats.calculated', [
                        'channel' => 'cron-sentry', 'for' => $yesterday,
                    ]);
                } catch (\Throwable $e) {
                    $logger->error('sentry.stats.failed', [
                        'channel' => 'cron-sentry', 'error' => $e->getMessage(),
                    ]);
                }
            }

            // ==========================================
            // 4. Health Check Monitoring (هر ۵ دقیقه — با کول‌داون)
            // ==========================================
            try {
                $dashboard = $this->container->make(DashboardService::class);
                $health = $dashboard->calculateHealthScore();

                if ($health['score'] < 60 && $this->healthAlertGate()) {
                    $alertDispatcher = $this->container->make(AlertDispatcher::class);
                    $alertDispatcher->dispatch([
                        'type' => 'system',
                        'severity' => $health['score'] < 40 ? 'critical' : 'high',
                        'title' => '⚠️ System Health Score Low',
                        'message' => "Health score dropped to {$health['score']} (Grade: {$health['grade']})",
                        'metadata' => [
                            'health_score' => $health['score'],
                            'components' => $health['components'],
                        ],
                    ]);
                }
            } catch (\Throwable $e) {
                $logger->error('sentry.health_check.failed', [
                    'channel' => 'cron-sentry', 'error' => $e->getMessage(),
                ]);
            }

            // ==========================================
            // 5. Unmute Expired Issues (هر ساعت — گیت کش، همان الگوی میراثی)
            // ==========================================
            if ($this->unmuteGate()) {
                try {
                    // FIX-S31-15: JSON_UNQUOTE + CAST برای مقایسهٔ واقعیِ DATETIME.
                    $unmuted = $db->query(
                        "UPDATE sentry_issues
                         SET status = 'unresolved'
                         WHERE status = 'muted'
                         AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.muted_until')) IS NOT NULL
                         AND CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.muted_until')) AS DATETIME) < NOW()"
                    )->rowCount();
                    if ($unmuted > 0) {
                        $logger->info('sentry.issues.unmuted', [
                            'channel' => 'cron-sentry', 'count' => $unmuted,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $logger->error('sentry.issues.unmute.failed', [
                        'channel' => 'cron-sentry', 'error' => $e->getMessage(),
                    ]);
                }
            }

            $logger->info('sentry.monitor.completed', ['channel' => 'cron-sentry']);
            return 0;
        } catch (\Throwable $e) {
            $logger->critical('sentry.monitor.failed', [
                'channel' => 'cron-sentry',
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return 1;
        } finally {
            if (is_resource($cronLock)) {
                @flock($cronLock, LOCK_UN);
                @fclose($cronLock);
            }
        }
    }

    /**
     * FIX-S31-16 (همان قرارداد اسکریپت میراثی): گیت روزانهٔ مبتنی بر کلید کشِ
     * مشترک — نصبِ هم‌زمانِ crontabِ دستی و زمان‌بند، بلوک روزانه را فقط
     * یک‌بار در روز اجرا می‌کند (کلید cron:sentry:daily:{key} مشترک است).
     * Core\Cache::set بر حسب دقیقه است ⇒ 1440 = یک روز.
     */
    private function dailyGate(string $key, string $hour): bool
    {
        $cache = \Core\Cache::getInstance();
        $cacheKey = "cron:sentry:daily:{$key}";
        $today = date('Ymd');
        try {
            $last = $cache->get($cacheKey);
            if (is_string($last) && $last === $today) {
                return false; // امروز انجام شد
            }
        } catch (\Throwable) {
            // کش در دسترس نیست — fallback به ساعت
        }
        $currentHour = (int)date('H');
        if ((int)$hour !== $currentHour) {
            return false;
        }
        try {
            $cache->set($cacheKey, $today, 1440);
        } catch (\Throwable) {
            // بی‌کش: حداکثر چند اجرای تکراری در همان ساعت — قابل قبول
        }
        return true;
    }

    /**
     * 🛡️ FIX-S31RR2-I: گیتِ کول‌داونِ هشدار Health-Score (۳۰ دقیقه).
     */
    private function healthAlertGate(): bool
    {
        try {
            $cache = \Core\Cache::getInstance();
            $key = 'cron:sentry:health_alert:cooldown';
            if ($cache->get($key) === 'sent') {
                return false;
            }
            $cache->setSeconds($key, 'sent', self::HEALTH_ALERT_COOLDOWN_SECONDS);
            return true;
        } catch (\Throwable) {
            // بی‌کش: fallback محافظه‌کارانه — ارسال نکن (طوفان هشدار بدتر از
            // جاافتادنِ یک هشدار است؛ تیک بعدی دوباره می‌سنجد)
            return false;
        }
    }

    /**
     * FIX-R31R2 (پنجرهٔ unmute): گیت کشِ «هر ساعت یک‌بار» — دقیقه اهمیتی ندارد.
     */
    private function unmuteGate(): bool
    {
        try {
            $cache = \Core\Cache::getInstance();
            $key = 'cron:sentry:unmute:hour:' . date('YmdH');
            if ($cache->get($key) === 'done') {
                return false;
            }
            $cache->setSeconds($key, 'done', 3600);
            return true;
        } catch (\Throwable) {
            // بی‌کش: fallback به پنجرهٔ دقیقه‌ای قدیمی
            return (int)date('i') < 5;
        }
    }

    /**
     * 🛡️ FIX-S31-38 + FIX-R31R2: بلعِ اتمیِ storage/logs/sentry_emergency.jsonl —
     * منطق عیناً از storage/cron/sentry-monitor.php منتقل شد (claim با rename،
     * پیش‌خورِ بایت-دقیق، پارکِ .failed پس از ۳ شکست — داده هرگز گم نمی‌شود).
     */
    private function ingestEmergencyLogs(): void
    {
        $log = \function_exists('logger') ? logger() : new \App\Support\FallbackLogger();
        $emergencyFile = storage_path('logs/sentry_emergency.jsonl');
        $processingFile = $emergencyFile . '.processing';
        $failedFile = $emergencyFile . '.failed';
        $attemptsFile = $processingFile . '.attempts';

        // ادعای اتمی فایل تازه؛ اگر .processing از تیک قبلی مانده، اول همان بازتلاش
        // می‌شود تا rename روی فایل قبلی overwrite نکند (گم‌شدن داده).
        if (!is_file($processingFile) && is_file($emergencyFile)) {
            if (!@rename($emergencyFile, $processingFile)) {
                $log->warning('sentry.emergency.claim_failed', [
                    'channel' => 'cron-sentry',
                    'file' => $emergencyFile,
                ]);
                return;
            }
        }

        if (!is_file($processingFile)) {
            return; // چیزی برای بلع نیست
        }

        try {
            $rawContent = file_get_contents($processingFile);
            if ($rawContent === false) {
                throw new \RuntimeException("Cannot read emergency processing file: {$processingFile}");
            }

            $consumedBytes = 0;
            $persisted = 0;

            if (trim($rawContent) !== '') {
                $model = $this->container->make(\App\Models\SentryModel::class);

                $fingerprint = hash('sha256', 'emergency_database_bootstrap_failed');
                $environment = 'production'; // Fixed fallback for core bootstrap

                $existing = $model->findExistingIssue($fingerprint, $environment);
                if ($existing) {
                    $issueId = (int)$existing->id;
                } else {
                    $resolvedIssue = $model->findReopenableIssue($fingerprint, $environment);
                    if ($resolvedIssue) {
                        $model->reopenIssue((int)$resolvedIssue->id);
                        $existing = $resolvedIssue;
                        $issueId = (int)$resolvedIssue->id;
                    } else {
                        $issueId = $model->createIssue([
                            'fingerprint' => $fingerprint,
                            'level' => 'critical',
                            'title' => 'Critical: Database Connection Bootstrap Failure',
                            'culprit' => 'Core\\Application::__construct',
                            'environment' => $environment,
                            'release' => 'unknown',
                            'metadata' => [
                                'exception_type' => 'RuntimeException',
                                'source' => 'emergency_log',
                            ],
                        ]);
                    }
                }

                $len = strlen($rawContent);
                $offset = 0;
                while ($offset < $len) {
                    $nl = strpos($rawContent, "\n", $offset);
                    $line = ($nl === false) ? substr($rawContent, $offset) : substr($rawContent, $offset, $nl - $offset);
                    $next = ($nl === false) ? $len : $nl + 1;

                    $trimmed = trim($line);
                    if ($trimmed !== '') {
                        $data = (array)(json_decode($trimmed, true) ?? []);
                        if (!empty($data) && isset($data['message'])) {
                            if ($existing || $persisted > 0) {
                                $model->updateIssueStats($issueId, 'critical');
                            }

                            $model->storeEventRecord([
                                'event_id' => bin2hex(random_bytes(16)),
                                'issue_id' => $issueId,
                                'level' => 'critical',
                                'message' => $data['message'],
                                'exception_type' => 'RuntimeException',
                                'stack_trace' => json_encode([
                                    'frames' => [[
                                        'file' => 'Application.php',
                                        'line' => 0,
                                        'function' => '__construct',
                                    ]],
                                ]),
                                'breadcrumbs' => json_encode([]),
                                'user_context' => json_encode([]),
                                'request_context' => json_encode([
                                    'ip' => $data['ip'] ?? 'unknown',
                                    'via' => 'offline_emergency_queue',
                                ]),
                                'device_context' => json_encode([]),
                                'tags' => json_encode(['automated' => true, 'subsystem' => 'core']),
                                'extra' => json_encode([
                                    'trace' => $data['trace'] ?? 'No trace provided',
                                    'offline_time' => isset($data['timestamp']) ? date('Y-m-d H:i:s', intval($data['timestamp'])) : 'unknown',
                                ]),
                                'environment' => $environment,
                                'release_version' => 'unknown',
                                'user_id' => null,
                                'ip_address' => $data['ip'] ?? null,
                                'user_agent' => 'Backend Internal Sync',
                            ]);
                            $persisted++;
                        }
                    }
                    // خطوط خالی/نامعتبر هم «مصرف‌شده» تلقی می‌شوند
                    $consumedBytes = $next;
                    $offset = $next;
                }

                $log->info('sentry.emergency.ingested', [
                    'channel' => 'cron-sentry',
                    'lines' => $persisted,
                    'issue_id' => $issueId,
                ]);
            }

            // حذف فقط پس از موفقیت کامل persist
            @unlink($processingFile);
            if (is_file($attemptsFile)) {
                @unlink($attemptsFile);
            }
        } catch (\Throwable $e) {
            if (isset($rawContent) && is_string($rawContent) && isset($consumedBytes) && $consumedBytes > 0) {
                $rest = substr($rawContent, $consumedBytes);
                @file_put_contents($processingFile, ($rest === false ? $rawContent : $rest));
            }
            $attempts = 0;
            if (is_file($attemptsFile)) {
                $attempts = (int)@file_get_contents($attemptsFile);
            }
            $attempts++;
            @file_put_contents($attemptsFile, (string)$attempts);
            if ($attempts >= 3) {
                $target = $failedFile;
                if (is_file($target)) {
                    $target .= '.' . date('YmdHis');
                }
                @rename($processingFile, $target);
                @unlink($attemptsFile);
                $log->error('sentry.emergency.ingest.parked', [
                    'channel' => 'cron-sentry',
                    'file' => $target,
                    'error' => $e->getMessage(),
                ]);
            } else {
                $log->error('sentry.emergency.ingest.failed', [
                    'channel' => 'cron-sentry',
                    'attempt' => $attempts,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
