<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Contracts\LoggerInterface;
use App\Services\Shared\DashboardStatsService;

/**
 * MetricsController - Exposes Prometheus metrics
 */
class MetricsController extends \App\Controllers\BaseController
{
    private DashboardStatsService $metricsService;

    private \Core\Redis $redis;
    private \Core\Queue $queue;
    private \Core\CircuitBreaker $circuitBreaker;

    public function __construct(
        LoggerInterface $logger,
        DashboardStatsService $metricsService,
        ?\Core\Redis $redis = null,
        ?\Core\Queue $queue = null,
        ?\Core\CircuitBreaker $circuitBreaker = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        // 🧹 DI-CLEANUP (2026-08-24): به‌جای Service Locator؛ غیبت = پیکربندی ناقص → fail-closed.
        $this->redis          = $redis          ?? throw new \RuntimeException('Redis باید تزریق شود — ساخت دستی MetricsController خارج از کانتینر ناقص است.');
        $this->queue          = $queue          ?? throw new \RuntimeException('Queue باید تزریق شود — ساخت دستی MetricsController خارج از کانتینر ناقص است.');
        $this->circuitBreaker = $circuitBreaker ?? throw new \RuntimeException('CircuitBreaker باید تزریق شود — ساخت دستی MetricsController خارج از کانتینر ناقص است.');
        $this->metricsService = $metricsService;
    }

    public function metrics(): void
    {
        // FIX-S31-11: احراز هویت مشترک (قبلاً این منطق در این فایل دوبار و در
        // HealthCheckController بار سوم کپی شده بود — تغییر سیاست فقط یک‌جا)
        if (!$this->isMonitoringAccessAllowed()) {
            $this->response->setStatusCode(403);
            $this->response->setContent('Forbidden');
            return;
        }

        header('Content-Type: text/plain; charset=utf-8');

        // Total HTTP Requests
        $requestsCount = $this->metricsService->getRecentRequestsCount(5);
        
        // 🛡️ FIX-S31-11: مقدار «پنجرهٔ ۵ دقیقهٔ اخیر» است — کم و زیاد می‌شود؛ TYPE
        // counter باعث rate() غلط در Prometheus می‌شد. نام صادقانهٔ پنجره‌ای.
        echo "# HELP app_requests_last5m HTTP requests in the last 5 minutes (window gauge)\n";
        echo "# TYPE app_requests_last5m gauge\n";
        echo "app_requests_last5m " . $requestsCount . "\n";

        // Application Errors
        $errorCount = $this->metricsService->getRecentErrorsCount('error', 5);
        $criticalCount = $this->metricsService->getRecentErrorsCount('critical', 5);

        echo "# HELP app_errors_last5m Application errors in the last 5 minutes (window gauge)\n";
        echo "# TYPE app_errors_last5m gauge\n";
        echo "app_errors_last5m{level=\"error\"} " . $errorCount . "\n";
        echo "app_errors_last5m{level=\"critical\"} " . $criticalCount . "\n";

        // Active Users
        $activeUsers = $this->metricsService->getActiveUsersCount();
        
        echo "# HELP app_active_users Current active users\n";
        echo "# TYPE app_active_users gauge\n";
        echo "app_active_users " . $activeUsers . "\n";

        // DB Status
        echo "# HELP app_db_up Database availability\n";
        echo "# TYPE app_db_up gauge\n";

        if ($this->metricsService->isDatabaseUp()) {
            echo "app_db_up 1\n";
        } else {
            echo "app_db_up 0\n";
        }

        // 🛡️ FIX P1 (Redis Monitoring): metrics کامل Redis برای observability
        // شامل memory usage، evictions، connected clients، session keys
        $this->emitRedisMetrics();
    }

    /**
     * 🛡️ FIX P1: انتشار Prometheus metrics مربوط به Redis
     * در صورت عدم دسترسی به Redis، metricها با مقدار 0 یا unavailable منتشر می‌شوند
     * (Prometheus بهتر است metric را با مقدار 0 ببیند تا اصلاً نبیند — جلوگیری از false alert)
     */
    private function emitRedisMetrics(): void
    {
        $redisUp = 0;
        $memoryUsed = 0;
        $memoryMax = 0;
        $memoryPct = 0.0;
        $evictedKeys = 0;
        $connectedClients = 0;
        $sessionKeys = 0;
        $cacheDriver = 'file';

        try {
            $cache = \Core\Cache::getInstance();
            $cacheDriver = $cache->driver();
            $redis = $cache->redis();

            if ($redis && $cacheDriver === 'redis') {
                // PING test
                $redis->ping();
                $redisUp = 1;

                // Memory metrics
                $memory = $redis->info('memory');
                $memoryUsed = (int)($memory['used_memory'] ?? 0);
                $memoryMax = (int)($memory['maxmemory'] ?? 0);
                if ($memoryMax > 0) {
                    $memoryPct = round(($memoryUsed / $memoryMax) * 100, 2);
                }

                // Evictions (counter)
                $stats = $redis->info('stats');
                $evictedKeys = (int)($stats['evicted_keys'] ?? 0);

                // Connected clients
                $clients = $redis->info('clients');
                $connectedClients = (int)($clients['connected_clients'] ?? 0);

                // Session keys — count keys matching 'chortke:session:*' via SCAN (non-blocking)
                $sessionKeys = $this->countSessionKeys($redis);
            }
        } catch (\Throwable $e) {
            // Redis unavailable — metrics stay at 0 / fallback values
        }

        echo "# HELP redis_up Redis availability\n";
        echo "# TYPE redis_up gauge\n";
        echo "redis_up " . $redisUp . "\n";

        echo "# HELP redis_memory_used_bytes Memory used by Redis\n";
        echo "# TYPE redis_memory_used_bytes gauge\n";
        echo "redis_memory_used_bytes " . $memoryUsed . "\n";

        echo "# HELP redis_memory_max_bytes Configured maxmemory (0 = unlimited)\n";
        echo "# TYPE redis_memory_max_bytes gauge\n";
        echo "redis_memory_max_bytes " . $memoryMax . "\n";

        echo "# HELP redis_memory_usage_percent Memory usage as percentage of maxmemory\n";
        echo "# TYPE redis_memory_usage_percent gauge\n";
        echo "redis_memory_usage_percent " . $memoryPct . "\n";

        echo "# HELP redis_evicted_keys_total Total keys evicted by maxmemory policy since startup\n";
        echo "# TYPE redis_evicted_keys_total counter\n";
        echo "redis_evicted_keys_total " . $evictedKeys . "\n";

        echo "# HELP redis_connected_clients Number of connected clients\n";
        echo "# TYPE redis_connected_clients gauge\n";
        echo "redis_connected_clients " . $connectedClients . "\n";

        echo "# HELP redis_session_keys Approximate count of active session keys\n";
        echo "# TYPE redis_session_keys gauge\n";
        echo "redis_session_keys " . $sessionKeys . "\n";

        echo "# HELP redis_cache_driver Active cache driver (redis or file)\n";
        echo "# TYPE redis_cache_driver gauge\n";
        // 1 if Redis, 0 if file fallback (useful for distributed-system monitoring)
        echo "redis_cache_driver{driver=\"" . $cacheDriver . "\"} " . ($cacheDriver === 'redis' ? 1 : 0) . "\n";

        // 🛡️ FIX-S31-11: متریک‌های per-process حذف شدند — db_queries_tracked/
        // skipped/errors مربوط به «همین پردازش PHP» بودند؛ هر scrape یک درخواست
        // تازه است و مقادیر همیشه نزدیک صفر (نویز گمراه‌کننده). تنظیمات tracking
        // (enabled/sample_rate) config واقعی‌اند و می‌مانند.
        try {
            $stats = \Core\Database::getTrackingStats();
            echo "# HELP db_query_tracking_enabled Is Sentry query tracking active in this process\n";
            echo "# TYPE db_query_tracking_enabled gauge\n";
            echo "db_query_tracking_enabled " . ($stats['enabled'] ? 1 : 0) . "\n";
            echo "# HELP db_query_tracking_sample_rate Configured sample rate (0.0 to 1.0)\n";
            echo "# TYPE db_query_tracking_sample_rate gauge\n";
            echo "db_query_tracking_sample_rate " . $stats['sample_rate'] . "\n";
        } catch (\Throwable $e) {
            // Silent — metrics endpoint must not fail
        }
    }

    /**
     * FIX-S31-11: احراز هویت مشترک مانیتورینگ (IP allow-list یا توکن هدر).
     */
    private function isMonitoringAccessAllowed(): bool
    {
        $allowedIpsConfig = config('health.allowed_ips', ['127.0.0.1', '::1']);
        $allowedIps = is_array($allowedIpsConfig) ? array_filter($allowedIpsConfig) : [];
        // 🛡️ FIX-S15-6 + FIX-R19-A4-5: توکن فقط از هدر خوانده می‌شود — fallback
        // ?token= منسوخ است (توکن در URL به لاگ‌های access/proxy و history می‌ریزد).
        $token = str_value($this->request->header('X-Health-Token',
            $this->request->header('X-Monitoring-Token', '')));
        // 🛡️ FIX-S31-11 (تکمیل): پشتیبانی از «Authorization: Bearer <token>» —
        // هم‌تراز با HealthCheckController::validateAccess؛ بدون این شاخه،
        // اسکرِیپِری که با Bearer کار می‌کند فقط مسیرهای /health/* را می‌دید و
        // /metrics و /admin/health را 403 می‌گرفت (عدم هم‌ارزی دو گیت).
        if ($token === '' && str_starts_with(str_value($this->request->header('Authorization', '')), 'Bearer ')) {
            $token = substr(str_value($this->request->header('Authorization', '')), 7);
        }
        $expectedToken = config('health.check_token');

        $isIpAllowed = in_array($this->request->ip(), $allowedIps, true);
        $isTokenValid = !empty($expectedToken) && $token !== '' && hash_equals(str_value($expectedToken), $token);

        return $isIpAllowed || $isTokenValid;
    }

    /**
     * FIX-S31-10: لاگ critical با throttle کش‌شده — ضد اسپم به Sentry/هشدار.
     * @param array<string, mixed> $context
     */
    private function logCriticalThrottled(string $key, int $throttleSeconds, array $context = []): void
    {
        try {
            $cacheKey = 'metrics:critical_throttle:' . $key;
            $cache = \Core\Cache::getInstance();
            if ($cache->get($cacheKey) === null) {
                $cache->setSeconds($cacheKey, 1, $throttleSeconds);
                $this->logger->critical($key, $context);
            }
        } catch (\Throwable) {
            // کش در دسترس نیست — لاگ نقد بدون throttle (بهتر از گم‌شدن هشدار)
            $this->logger->critical($key, $context);
        }
    }


    /**
     * شمارش تقریبی session keys با SCAN (non-blocking)
     * در keyspace بزرگ، ممکن است cursorهای متعددی نیاز باشد
     */
    private function countSessionKeys(\Redis $redis): int
    {
        $count = 0;
        try {
            $iterator = null;
            $pattern = 'chortke:session:*';
            // محدود به ۱۰۰۰ کلید برای جلوگیری از overhead در metrics endpoint
            $maxIterations = 10;
            while ($maxIterations-- > 0) {
                $keys = $redis->scan($iterator, $pattern, 200);
                if ($keys === false || $keys === []) {
                    break;
                }
                $count += count($keys);
                if ($iterator === 0 || $iterator === '0') {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // best-effort count
        }
        return $count;
    }

    /**
     * Comprehensive System Health Check
     * Validates infrastructure dependencies and returns JSON status
     */
    public function health(): void
    {
        // FIX-S31-11: متد مشترک احراز هویت مانیتورینگ
        if (!$this->isMonitoringAccessAllowed()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
            exit;
        }

        header('Content-Type: application/json; charset=utf-8');

        $health = [
            'status' => 'pass',
            'timestamp' => date('Y-m-d\TH:i:sP'),
            'checks' => [],
            'metrics' => []
        ];

        // 1. Database
        $dbStatus = $this->metricsService->isDatabaseUp() ? 'pass' : 'fail';
        $health['checks']['database'] = ['status' => $dbStatus];
        if ($dbStatus === 'fail') $health['status'] = 'fail';

        // 2. Redis
        $redisStatus = 'fail';
        try {
            $redis = $this->redis;
            if ($redis->isAvailable()) {
                $client = $redis->getClient();
                if ($client !== null) {
                    $client->ping();
                    $redisStatus = 'pass';
                }
            }
        } catch (\Throwable $e) {
            // FIX-R36-W3 (F-A18-06): پیام خام Redis در payload نمی‌رود (درگاه /admin/health
            // با $admin گیت دارد ولی family F-A11-19/F-A16-05) — کد ثابت + جزئیات فقط لاگ.
            $this->logger->warning('healthcheck.redis_probe_failed', ['error' => $e->getMessage()]);
            $health['checks']['redis']['error'] = 'unavailable';
        }
        $health['checks']['redis']['status'] = $redisStatus;
        // 🛡️ FIX-S31-10: قطع Redis قبلاً فقط در checks ثبت می‌شد و وضعیت کلی
        // «pass» می‌ماند (اطمینان کاذب برای مدیر). اکنون warn واقعی است.
        // 🛡️ FIX-R31R2 (NEW-1): «بدترین وضعیت» دیگر ترتیب‌محور نیست — قبلاً هر
        // ارتقا با گارد `=== 'pass'` قفل بود ⇒ اگر Redis اول warn می‌کرد، خطای
        // سختِ بعدی صف دیگر به fail ارتقا نمی‌یافت (خروجی ۲۰۰ به‌جای ۵۰۳).
        // رتبه‌بندی صریح: fail > warn > pass — در هر ترتیبی.
        // 🛡️ FIX-S31R3 (یافتهٔ تست مرورگر واقعی): عبارت سه‌تایی بازنویسیِ R31R2
        // «$redisStatus === 'fail' ? 'fail' : 'warn'» حتی برای Redisِ سالمِ
        // «pass» هم warn تولید می‌کرد ⇒ وضعیت کلی /admin/health همیشه warnِ
        // کاذب بود (هر ۵ چک pass، کلی warn!). نگاشت صحیح مطابق قصد FIX-S31-10
        // (قطع Redis ⇒ حداقل warn؛ نه fail — فایل-کش fallback زنده است و 503
        // باید برای خطای سخت DB بماند): pass→pass، غیر pass→warn.
        $health['status'] = self::worstStatus($health['status'], $redisStatus === 'pass' ? 'pass' : 'warn');

        // 3. Queue Depth & DLQ
        $queueStatus = 'pass';
        try {
            $queue = $this->queue;
            $report = $queue->getQueueStatusReport();
            
            $totalPending = 0;
            $totalFailed = 0;
            foreach ($report as $stats) {
                if (!is_array($stats)) {
                    continue;
                }
                $totalPending += int_value($stats['pending'] ?? $stats['pending_jobs'] ?? 0);
                $totalFailed += int_value($stats['failed'] ?? $stats['failed_jobs'] ?? 0);
            }
            
            $health['metrics']['queue'] = [
                'total_pending' => $totalPending,
                'total_failed' => $totalFailed,
                'details' => $report
            ];

            // Alerting integration: if DLQ is accumulating too fast
            if ($totalFailed > 100) {
                $queueStatus = 'warn';
                $health['checks']['queue']['message'] = 'High number of jobs in Dead Letter Queue (DLQ)';
                // Integrates with Sentry / Logger
                // 🛡️ FIX-S31-10: هر scrape (هر ~۱۵ث Prometheus) critical تازه نمی‌سازد
                $this->logCriticalThrottled('dlq.accumulation.alert', 900, ['total_failed' => $totalFailed]);
            }
        } catch (\Throwable $e) {
            $queueStatus = 'fail';
            // FIX-R36-W3 (F-A18-06): پیام خام Queue/DB در payload نمی‌رود — کد ثابت + لاگ.
            $this->logger->warning('healthcheck.queue_probe_failed', ['error' => $e->getMessage()]);
            $health['checks']['queue']['error'] = 'unavailable';
        }
        $health['checks']['queue']['status'] = $queueStatus;
        // 🛡️ FIX-S31-10: شکست صف هم وضعیت کلی را پایین می‌آورد
        // 🛡️ FIX-R31R2 (NEW-1): رتبه‌بندی صریح به‌جای گارد ترتیبی
        $health['status'] = self::worstStatus($health['status'], $queueStatus);

        // 4. Disk Space Check — 🛡️ FIX-S31-10: مسیر برنامه نه ریشهٔ کانتینر
        // (disk_free_space('/') volume اپ را نمی‌سنجید).
        $diskStatus = 'pass';
        try {
            $appRoot = defined('BASE_PATH') ? BASE_PATH : (getcwd() ?: '/');
            $diskFree = disk_free_space($appRoot);
            $diskTotal = disk_total_space($appRoot);
            if ($diskFree !== false && $diskTotal !== false) {
                $freePercentage = ($diskFree / $diskTotal) * 100;
                $health['metrics']['disk'] = [
                    'free_bytes' => $diskFree,
                    'total_bytes' => $diskTotal,
                    'free_percentage' => round($freePercentage, 2)
                ];
                
                if ($freePercentage < 10) {
                    $diskStatus = 'warn';
                    $health['checks']['disk']['message'] = 'Low disk space (< 10%)';
                    $this->logCriticalThrottled('system.disk.low_space', 900, ['free_percentage' => round($freePercentage, 2)]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('metrics.operation_failed', ['error' => $e->getMessage()]);
        }
        $health['checks']['disk']['status'] = $diskStatus;
        // 🛡️ FIX-R31R2 (NEW-1): رتبه‌بندی صریح به‌جای گارد ترتیبی
        $health['status'] = self::worstStatus($health['status'], $diskStatus);

        // 5. External Services Health & Circuit Breakers
        // 🛡️ FIX-S31-10: نام‌های ثابتِ ساختگی (sms_gateway/payment_gateway/bank_api)
        // که CircuitBreaker واقعی پروژه هرگز ثبت نکرده — همیشه CLOSED گزارش می‌شد.
        // منبع واحد: فهرست مشترک HealthCheckService::monitoredBreakerServices().
        try {
            $cb = $this->circuitBreaker;
            $cbStates = [];
            $anyOpen = false;
            foreach (\App\Services\Health\HealthCheckService::monitoredBreakerServices() as $service) {
                if ($cb->isOpen($service)) {
                    $cbStates[$service] = 'OPEN (Failing)';
                    $anyOpen = true;
                } else {
                    $cbStates[$service] = 'CLOSED (Healthy)';
                }
            }
            $health['checks']['circuit_breakers'] = [
                'status' => $anyOpen ? 'warn' : 'pass',
                'states' => $cbStates
            ];
            // 🛡️ FIX-R31R2 (NEW-1): رتبه‌بندی صریح به‌جای گارد ترتیبی
            $health['status'] = self::worstStatus($health['status'], $anyOpen ? 'warn' : 'pass');
        } catch (\Throwable $e) {
            $this->logger->warning('metrics.operation_failed', ['error' => $e->getMessage()]);
        }

        // Overall HTTP status code based on health
        if ($health['status'] === 'fail') {
            http_response_code(503);
        }

        echo json_encode($health, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    /**
     * 🛡️ FIX-R31R2 (NEW-1): منبع واحدِ «بدترینِ» دو وضعیت سلامت — رتبه‌بندی
     * fail > warn > pass (خنثی/ناشناخته = pass). ترتیبِ ارزیابی چک‌ها دیگر
     * روی نتیجهٔ نهایی اثر ندارد: خطای سخت همیشه از warn قبلی عبور می‌کند.
     */
    private static function worstStatus(string $current, string $candidate): string
    {
        $rank = static fn (string $s): int => match ($s) {
            'fail' => 3,
            'warn' => 2,
            default => 1,
        };
        return $rank($candidate) > $rank($current) ? $candidate : $current;
    }
}
