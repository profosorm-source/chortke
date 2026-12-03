<?php

/**
 * 🕐 Sentry Cron Jobs
 * 
 * این فایل باید به cron اضافه بشه:
 * 
 * *\/5 * * * * php /path/to/cron/sentry-monitor.php
 */

// 🧹 FIX-COSMET-22 (A3-N8/کم): گارد CLI — این تنها اسکریپت زندهٔ storage/cron بود
// که bootstrap را بدون گارد صدا می‌زد (هر سه خواهر — email_queue.php:8،
// vitrine_auto_confirm.php:12، backup_database.php:9 — دارند؛ هم‌الگوی توضیح
// FIX-CRON-B در cron.php). با پیکربندی nginx/docroot اشتباه، نقطهٔ ورودِ
// DB-باز بدون دفاع-در-عمق در دسترس وب بود.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Access denied: این اسکریپت فقط از طریق CLI قابل اجراست.');
}

require_once __DIR__ . '/../../bootstrap/app.php';

use Core\Database;
use App\Services\Sentry\Alerting\AlertRulesEngine;
use App\Services\Sentry\Alerting\EscalationManager;
use App\Services\Sentry\Audit\AdvancedAuditTrail;
use App\Services\Sentry\Analytics\DashboardService;

$logger = logger();
$db = Database::getInstance();

// 🛡️ FIX-S31-16: قفل هم‌پوشانی — دو نمونهٔ هم‌زمان کرون (overlap در بار بالا)
// قبلاً بدون گارد اجرا می‌شدند: پاکسازی/آمار دوبل و race روی unmute.
$lockPath = sys_get_temp_dir() . '/chortke_sentry_cron.lock';
$cronLock = fopen($lockPath, 'c');
if ($cronLock === false || !flock($cronLock, LOCK_EX | LOCK_NB)) {
    // نمونهٔ دیگری در حال اجراست — بدون خطا خارج شو (اجرای بعدی همان کار را می‌کند)
    if (is_resource($cronLock)) {
        fclose($cronLock);
    }
    exit(0);
}

// FIX-S31-16: اجرای «روزانه» با کلید آخرین-اجرا کنترل می‌شود، نه «آیا الان ساعت
// ۲ است» — قبلاً در طول ساعت ۲ هر تیک ۵-دقیقه‌ای بلوک پاکسازی را تکرار می‌کرد
// (۱۲ اجرای سنگین) و آمار نیمه‌شب ۱۲ بار بازمحاسبه می‌شد.
$dailyGate = static function (string $key, string $hour): bool {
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
        $cache->set($cacheKey, $today, 1440); // یک روز
    } catch (\Throwable) {
        // بی‌کش: حداکثر چند اجرای تکراری در همان ساعت — قابل قبول
    }
    return true;
};

/**
 * 🛡️ FIX-S31-38 (متوسط): بلعِ فایل اضطراری storage/logs/sentry_emergency.jsonl.
 * این کار قبلاً در DashboardService::syncEmergencyLogs روی «هر GET داشبورد ادمین»
 * انجام می‌شد و فایل همان‌جا unlink می‌شد — غیراتمی: دو درخواست هم‌زمان خطوط را
 * گم می‌کردند و صرفِ بازدیدِ ادمین، صف اضطراریِ آفلاین را مصرف می‌کرد. الگوریتم فعلی:
 *   (۱) ادعای اتمی: rename فایل به .processing «قبل از» هر کاری؛
 *   (۲) persist با همان متدهای SentryModel که نسخهٔ قبلی استفاده می‌کرد
 *       (findExistingIssue/findReopenableIssue/reopenIssue/createIssue/
 *       updateIssueStats/storeEventRecord)؛
 *   (۳) unlink فقط پس از موفقیت کامل؛ شکست ⇒ فایل می‌ماند و تیک بعدی بازتلاش
 *       می‌کند؛ پس از ۳ شکست به .failed پارک می‌شود تا بررسی دستی (داده هرگز
 *       بی‌سروصدا حذف نمی‌شود).
 */
function ingestEmergencyLogs(): void
{
    $log = logger();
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
            return; // تیک بعدی دوباره تلاش می‌کند
        }
    }

    if (!is_file($processingFile)) {
        return; // چیزی برای بلع نیست
    }

    try {
        // 🛡️ FIX-S31-38 (تکمیل): خطای خواندن فایل دیگر «موفقیت» تلقی نمی‌شود —
        // قبلاً (string)@file_get_contents خطای خواندن را به '' تبدیل می‌کرد و
        // بلوک persist رد می‌شد اما unlink پایانی اجرا می‌شد ⇒ ردیف‌های فایلِ
        // ناخوانا (مثلاً پس از تغییر مجوز) بی‌سروصدا حذف می‌شدند. اکنون شکست
        // خواندن → throw → مسیر شمارش تلاش/پارک .failed (داده هرگز گم نمی‌شود).
        $rawContent = file_get_contents($processingFile);
        if ($rawContent === false) {
            throw new \RuntimeException("Cannot read emergency processing file: {$processingFile}");
        }

        // 🛡️ FIX-R31R2 (DUP — بازپخش بدون تکرار): پیش‌خورِ مصرف‌شدهٔ بایت-دقیق.
        // قبلاً کل فایل explode می‌شد و اگر storeEventRecord وسط فایل شکست
        // می‌خورد، تیک بعدی «از خط اول» بازتلاش می‌کرد ⇒ رخدادهای ذخیره‌شده
        // دوباره درج می‌شدند (تکرار قطعی پس از هر شکست میانی — حداقل یک‌بار نه
        // دقیقاً-یک‌بار). حالا فقط بایت‌های پس از آخرین خطِ موفق در فایل می‌مانند.
        $consumedBytes = 0;
        $persisted = 0;

        if (trim($rawContent) !== '') {
            $model = app(\App\Models\SentryModel::class);

            // همان fingerprint گروه‌بندیِ DashboardService::syncEmergencyLogs قدیمی
            $fingerprint = hash('sha256', 'emergency_database_bootstrap_failed');
            $environment = 'production'; // Fixed fallback for core bootstrap

            $existing = $model->findExistingIssue($fingerprint, $environment);
            if ($existing) {
                $issueId = (int)$existing->id;
            } else {
                // 🛡️ FIX-X229 (راند 60): بازگشایی ایسوی resolved با همان fingerprint —
                // وگرنه INSERT تکراری → Duplicate 1062 → بلع ساکت.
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

            // پیمایش خامِ بایت-محور (نه explode کل فایل) تا checkpoint دقیق ممکن باشد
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
                        // 🛡️ FIX-R31R2 (شمارش ایسوی تازه): قبلاً برای ایسوی تازه‌سازی‌شده
                        // فقط count=1ِ createIssue می‌ماند (گاردِ if($existing) آمار را
                        // برای خطوط زنده به‌روز نمی‌کرد) و همگام با پس‌پرداخت دوباره
                        // ناسازگار می‌شد. اکنون خطِ اولِ ایسوی تازه خودش count=1 است
                        // (INSERT) و خطوط بعدی updateIssueStats می‌گیرند — هم‌ارز مسیر
                        // طبیعی storeEvent (count == تعداد رخداد).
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
                // خطوط خالی/نامعتبر هم «مصرف‌شده» تلقی می‌شوند — بلع مجدد بی‌نهایت نباید
                $consumedBytes = $next;
                $offset = $next;
            }

            $log->info('sentry.emergency.ingested', [
                'channel' => 'cron-sentry',
                'lines' => $persisted,
                'issue_id' => $issueId,
            ]);
        }

        // حذف فقط پس از موفقیت کامل persist (همهٔ خطوط ذخیره شدند)
        @unlink($processingFile);
        if (is_file($attemptsFile)) {
            @unlink($attemptsFile);
        }
    } catch (\Throwable $e) {
        // 🛡️ FIX-R31R2 (DUP): خطوطِ «موفق» همین تیک حذف می‌شوند تا بازتلاش فقط
        // از نقطهٔ شکست ادامه یابد — از دست رفتن داده‌ای نیست (فایل خام معیار
        // offset است) و تکراری هم درج نمی‌شود.
        if (isset($rawContent) && is_string($rawContent) && isset($consumedBytes) && $consumedBytes > 0) {
            $rest = substr($rawContent, $consumedBytes);
            @file_put_contents($processingFile, ($rest === false ? $rawContent : $rest));
        }
        // شمارش تلاش؛ پس از ۳ شکست به .failed پارک می‌شود تا داده گم نشود
        $attempts = 0;
        if (is_file($attemptsFile)) {
            $attempts = (int)@file_get_contents($attemptsFile);
        }
        $attempts++;
        @file_put_contents($attemptsFile, (string)$attempts);
        if ($attempts >= 3) {
            $target = $failedFile;
            if (is_file($target)) {
                $target .= '.' . date('YmdHis'); // بدون overwrite روی پارکِ قبلی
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

try {
    $logger->info('Sentry cron job started', [
        'channel' => 'cron-sentry',
    ]);

    // ==========================================
    // 0. Ingest Emergency Logs (هر ۵ دقیقه — پیش از هر کار دیگر)
    // 🛡️ FIX-S31-38: بلع فایل اضطراری sentry_emergency.jsonl (پیشتر در
    // DashboardService::syncEmergencyLogs روی GET داشبورد انجام می‌شد)
    // ==========================================
    ingestEmergencyLogs();

    // ==========================================
    // 1. Evaluate Alert Rules (هر 5 دقیقه)
    // ==========================================
    try {
        $alertRules = app(AlertRulesEngine::class);
        $triggered = $alertRules->evaluateAllRules();

        if (!empty($triggered)) {
            $logger->info('Triggered alert rules', [
                'channel' => 'cron-sentry',
                'count' => count($triggered),
            ]);
        }
    } catch (\Throwable $e) {
        $logger->error('sentry.alert_rules.evaluation.failed', [
            'channel' => 'cron-sentry',
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
    }

    // ==========================================
    // 2. Process Escalations (هر 5 دقیقه)
    // ==========================================
    try {
        $escalation = app(EscalationManager::class);
        $escalated = $escalation->processEscalations();
        
        if (!empty($escalated)) {
            $logger->info('Escalated ' . count($escalated) . ' alerts');
        }

        // Auto-resolve alerts
        $resolved = $escalation->autoResolveAlerts();
        if ($resolved > 0) {
            $logger->info("Auto-resolved {$resolved} alerts");
        }
    } catch (\Throwable $e) {
        $logger->error('Escalation processing failed', ['error' => $e->getMessage()]);
    }

    // ==========================================
    // 3. Cleanup Old Data (یک بار در روز - 2 صبح)
    // ==========================================
    // FIX-S31-16: گیت روزانه از dailyGate می‌آید — متغیر ساعت مرده حذف شد.
    if ($dailyGate('cleanup', '2')) {
        try {
            // 🛡️ FIX-S31-16: DELETE بچ‌بچ ۵۰۰۰تایی — یک DELETE بدون LIMIT روی
            // جدول پرنوشتن قفل طولانی می‌گرفت و ثبت خطا را کند می‌کرد.
            // پاکسازی Events قدیمی (90 روز)
            $deletedEvents = 0;
            do {
                $batch = $db->query(
                    "DELETE FROM sentry_events 
                     WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)
                     LIMIT 5000"
                )->rowCount();
                $deletedEvents += $batch;
                if ($batch === 5000) {
                    usleep(200000); // ۲۰۰ms نفس بین بچ‌ها
                }
            } while ($batch === 5000);
            $deleted = $deletedEvents;
            
            if ($deleted > 0) {
                $logger->info("Deleted {$deleted} old events");
            }

            // پاکسازی Performance Transactions قدیمی (30 روز)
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
            $deleted = $deletedTx;
            
            if ($deleted > 0) {
                $logger->info("Deleted {$deleted} old transactions");
            }

            // پاکسازی Audit Trail (retention policy)
            $audit = app(AdvancedAuditTrail::class);
            $deleted = $audit->cleanupOldRecords();
            if ($deleted > 0) {
                $logger->info("Deleted {$deleted} old audit records");
            }

            // 🛡️ FIX-R31R2 (زنجیرهٔ حسابرسی — سیم‌کشی تولید): verifyChainIntegrity
            // بعد از FIX-S31-03 کامل بازنویسی شد ولی «هیچ» فراخوان تولیدی نداشت —
            // فقط تست واحد آن را می‌دید (قابلیت خفته). حالا هر روز پس از cleanup
            // (که خودش ردیف آرشیو می‌برد) یک‌بار کل زنجیرهٔ audit_trail راستی‌آزمایی
            // می‌شود؛ خطا/شاخه ⇒ لاگ error با جزئیات برای پیگیری ادمین (fail-loud).
            try {
                // متد instance است (نه static) — با DB همین کرون ساخته می‌شود؛
                // limit=0 یعنی راستی‌آزمایی «کل» زنجیره (قرارداد FIX-S31-03).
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
                    $warn = count($integrity['warnings'] ?? []);
                    $logger->info('audit_trail.chain.integrity_ok', [
                        'channel' => 'cron-sentry',
                        'checked' => $integrity['checked'] ?? 0,
                        'warnings' => $warn,
                    ]);
                }
            } catch (\Throwable $integrityEx) {
                $logger->error('audit_trail.chain.verify_crashed', [
                    'channel' => 'cron-sentry',
                    'error' => $integrityEx->getMessage(),
                ]);
            }

        } catch (\Throwable $e) {
            $logger->error('Cleanup failed', ['error' => $e->getMessage()]);
        }
    }

    // ==========================================
    // 4. Calculate Daily Statistics (نیمه‌شب)
    // ==========================================
    if ($dailyGate('stats', '0')) {
        try {
            $yesterday = date('Y-m-d', strtotime('-1 day'));
            
            // محاسبه آمار روزانه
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

            // ذخیره در daily_statistics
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

            $logger->info('Daily statistics calculated for ' . $yesterday);

        } catch (\Throwable $e) {
            $logger->error('Statistics calculation failed', ['error' => $e->getMessage()]);
        }
    }

    // ==========================================
    // 5. Health Check Monitoring (هر 5 دقیقه)
    // ==========================================
    // 🛡️ FIX-S31RR2-I: کول‌داون ۳۰دقیقه‌ایِ هشدار Health-Score — قبلاً هر تیکِ
    // ۵دقیقه‌ای تا وقتی score < 60 بود یک system_alerts + پوشِ کانال بیرونی
    // می‌ساخت (throttle ارسالِ high=300s/critical=60s هر دو ≤ فاصلهٔ تیک ⇒
    // عملاً بی‌کول‌داون = طوفان هشدار/ردیف). همان کلید کش با فرمان
    // sentry:monitor (زمان‌بند اصلی) مشترک است — یک پوش در هر ۳۰ دقیقه.
    $healthAlertGate = static function (): bool {
        try {
            $cache = \Core\Cache::getInstance();
            $key = 'cron:sentry:health_alert:cooldown';
            if ($cache->get($key) === 'sent') {
                return false;
            }
            $cache->setSeconds($key, 'sent', 1800);
            return true;
        } catch (\Throwable) {
            return false; // بی‌کش: محافظه‌کارانه — ارسال نکن
        }
    };
    try {
        $dashboard = app(DashboardService::class);
        $health = $dashboard->calculateHealthScore();

        // اگر Health Score پایین بیاد، alert بفرست
        if ($health['score'] < 60 && $healthAlertGate()) {
            $alertDispatcher = app(\App\Services\Sentry\Alerting\AlertDispatcher::class);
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
        $logger->error('Health check failed', ['error' => $e->getMessage()]);
    }

    // ==========================================
// 6. Unmute Expired Issues (هر ساعت)
// ==========================================
// 🛡️ FIX-R31R2 (پنجرهٔ unmute): قبلاً شرط date('i') < 5 بود — تیکِ تأخیری‌تر از
// دقیقهٔ ۵ (بار/قفل/فاصلهٔ کرون) کل ساعتِ آن را می‌پراند. حالا گیت کشِ «هر ساعت
// یک‌بار» همان الگوی dailyGate است و دقیقه اهمیتی ندارد.
$unmuteGate = static function (): bool {
    try {
        $cache = \Core\Cache::getInstance();
        $key = 'cron:sentry:unmute:hour:' . date('YmdH');
        if ($cache->get($key) === 'done') {
            return false;
        }
        $cache->setSeconds($key, 'done', 3600);
        return true;
    } catch (\Throwable) {
        // بی‌کش: fallback به پنجرهٔ دقیقه‌ای قدیمی (حداکثر یک اجرا در ساعت معمولاً)
        return (int) date('i') < 5;
    }
};
if ($unmuteGate()) {
    try {
        // 🛡️ FIX-S31-15: JSON_EXTRACT مقدار را با کوتیشن JSON برمی‌گرداند —
        // مقایسهٔ رشته‌ای با NOW() روی MariaDB تقریباً همیشه true می‌شد و
        // issueهای mute در اولین تیک از بی‌صدا خارج می‌شدند. JSON_UNQUOTE +
        // CAST به DATETIME مقایسهٔ واقعی می‌سازد؛ ردیف‌های بدون muted_until
        // (NULL) در مقایسه فیلتر می‌شوند (موتِ دائمی دستی).
        $unmuted = $db->query(
            "UPDATE sentry_issues
             SET status = 'unresolved'
             WHERE status = 'muted'
             AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.muted_until')) IS NOT NULL
             AND CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.muted_until')) AS DATETIME) < NOW()"
        )->rowCount();

        if ($unmuted > 0) {
            $logger->info('sentry.issues.unmuted', [
                'channel' => 'cron-sentry',
                'count' => $unmuted,
            ]);
        }
    } catch (\Throwable $e) {
        $logger->error('sentry.issues.unmute.failed', [
            'channel' => 'cron-sentry',
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
    }
}

$logger->info('sentry.cron.completed', [
    'channel' => 'cron-sentry',
]);

// FIX-S31-16: آزادسازی قفل هم‌پوشانی
if (is_resource($cronLock)) {
    flock($cronLock, LOCK_UN);
    fclose($cronLock);
}

} catch (\Throwable $e) {
    if (is_resource($cronLock)) {
        flock($cronLock, LOCK_UN);
        fclose($cronLock);
    }
    $logger->critical('sentry.cron.failed', [
        'channel' => 'cron-sentry',
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    exit(1);
}

exit(0);
