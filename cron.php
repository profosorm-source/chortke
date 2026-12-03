<?php

/**
 * cron.php - نقطه ورود زمانبندی وظایف (Dispatcher)
 *
 * در این معماری جدید، cron.php هیچ جابی را همزمان اجرا نمی‌کند.
 * بلکه فقط فواصل زمانی را چک کرده و تسک‌ها را به صف (Queue) ارسال می‌کند.
 */
if (php_sapi_name() !== 'cli' && !defined('INTERNAL_APP_CRON_TRIGGER')) {
    die("Access Denied: Cron jobs can only be run via CLI.\n");
}

if (!defined('CRON_MODE')) {
    define('CRON_MODE', true);
}
if (!defined('BASE_PATH')) {
    define('BASE_PATH', __DIR__);
}

use Core\Container;

try {
    // بارگذاری bootstrap
    require_once __DIR__ . '/bootstrap/app.php';

    $container = Container::getInstance();

    // ==========================================
    //  Distributed Lock — جلوگیری از اجرای همزمان cron در multi-node
    // ==========================================
    $redis = null;
    $distributedLockKey = 'cron:distributed_lock';
    $distributedLockToken = bin2hex(random_bytes(12));
    $lockAcquired = false;

    try {
        $redis = $container->make(\Core\Redis::class);
    } catch (\Throwable $e) {
        $redis = null;
    }

    if ($redis instanceof \Core\Redis && $redis->isAvailable()) {
        try {
            $client = $redis->getClient();
            if ($client === null) throw new \RuntimeException('Redis client unavailable for cron lock.');
            $lockAcquired = $client->set($distributedLockKey, $distributedLockToken, ['nx', 'ex' => 60]);
            if (!$lockAcquired) {
                echo '[' . date('Y-m-d H:i:s') . "] [SKIP] cron.php already running on another node — exiting.\n";
                if (defined('INTERNAL_APP_CRON_TRIGGER')) return;
                exit(0);
            }

            // FIX-9a-7 (Audit Task 9-a): قفل ۶۰ ثانیه‌ای بدون heartbeat بود؛ dispatch
            // طولانی (صف‌های سنگین/backpressure) از TTL جلو می‌زد ⇒ نود دوم lock را
            // می‌گرفت و dispatch موازی/دوبل رخ می‌داد. اکنون همان الگوی MigrationService
            // (F-A11-03): تمدید دوره‌ای با Lua compare-token+EXPIRE (هرگز قفلِ غریبه
            // تمدید نمی‌شود)؛ باختِ تمدید = باخت مالکیت ⇒ خروج فوری و بلند (critical)
            // تا هرگز دو cron هم‌زمان dispatch نکنند.
            $renewCronLock = function () use ($client, $distributedLockKey, $distributedLockToken): bool {
                $renewed = $client->eval(
                    "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('expire', KEYS[1], ARGV[2]) else return 0 end",
                    [$distributedLockKey, $distributedLockToken, 60],
                    1
                );
                return int_value($renewed) === 1;
            };

            if (function_exists('pcntl_alarm') && function_exists('pcntl_signal')) {
                pcntl_async_signals(true);
                pcntl_signal(\SIGALRM, function (int $signo) use ($renewCronLock): void {
                    try {
                        $renewed = $renewCronLock();
                    } catch (\Throwable $renewEx) {
                        $renewed = false;
                    }
                    if (!$renewed) {
                        // مالکیت قفل باخته/قطعی — ادامهٔ dispatch ممنوع (خروج تمیز؛
                        // shutdown-release توکن‌دارِ پایین هم امن است چون قفل دیگر ما نیست).
                        $msg = '[' . date('Y-m-d H:i:s') . "] [CRITICAL] cron lock heartbeat failed — ownership lost; aborting dispatch to prevent parallel cron.\n";
                        fwrite(STDERR, $msg);
                        try {
                            if (function_exists('logger')) {
                                logger()->critical('cron.lock_heartbeat_failed', []);
                            }
                        } catch (\Throwable $ignored) {}
                        exit(197); // خروج مشخصِ باختِ heartbeat
                    }
                    pcntl_alarm(20); // هر ۲۰ ثانیه — سه فرصت پیش از انقضای TTL 60s
                });
                pcntl_alarm(20);
            }
        } catch (\Throwable $e) {
            $lockAcquired = false;
        }
    }

    // Fallback to local file lock if Redis is unavailable
    $lockHandle = null;
    $lockFile = null;
    if (!$lockAcquired) {
        $lockDir = BASE_PATH . '/storage/logs';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }

        $lockFile = $lockDir . '/cron.lock';
        $lockHandle = @fopen($lockFile, 'c');

        if ($lockHandle === false) {
            echo '[' . date('Y-m-d H:i:s') . "] [ERROR] Unable to open/create lock file: {$lockFile}.\n";
            if (defined('INTERNAL_APP_CRON_TRIGGER')) return;
            exit(1);
        }

        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            echo '[' . date('Y-m-d H:i:s') . "] [SKIP] cron.php already running — exiting.\n";
            if (defined('INTERNAL_APP_CRON_TRIGGER')) return;
            exit(0);
        }
    }

    $onlyJob = null;
    $dryRun  = false;

    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--job=')) {
            $onlyJob = substr($arg, 6);
        }
        if ($arg === '--dry-run') {
            $dryRun = true;
        }
    }

    if ($dryRun) {
        echo "[DRY-RUN] فقط نمایش وظایف - توزیع نمی‌شوند\n";
    }

    // آزادسازی قفل پس از پایان اسکریپت
    register_shutdown_function(function () use ($redis, $distributedLockKey, $distributedLockToken, $lockHandle, $lockFile) {
        if ($redis instanceof \Core\Redis && $redis->isAvailable()) {
            try {
                $client = $redis->getClient();
                // FIX-9a-7: آزادسازی اتمیک compare-and-del (Lua) — الگوی get-then-del
                // قبلی رقابتی بود: بین get و del، قفل منقضی و نود دیگری مالک آن می‌شد
                // و اینجا قفلِ مالک جدید پاک می‌شد. اکنون del فقط با تطابق توکن.
                if ($client !== null) {
                    $client->eval(
                        "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                        [$distributedLockKey, $distributedLockToken],
                        1
                    );
                }
            } catch (\Throwable $e) {}
        }

        if (isset($lockHandle) && $lockHandle !== null) {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            if (is_string($lockFile)) @unlink($lockFile);
        }
    });

    // ==========================================
    //  بارگذاری تسک‌ها از Kernel و ارسال به صف
    // ==========================================
    $scheduler = $container->make(\Core\Scheduler::class);
    // FIX-S8-3: فراخوانی مردهٔ forceRegisterJobs حذف شد — FIX-P3-15 خود متد را از
    // Scheduler حذف کرده بود ولی این call-site باقی مانده بود ⇒ «php cron.php --job=X»
    // با «Call to undefined method» فتال می‌شد (اثبات اجرایی در بچ S8). از FIX-X147
    // جاب‌ها در dispatchAllAsync همیشه رجیستر می‌شوند؛ فیلتر --job خط ۱۴۱ حفظ شده است.

    // لود کردن تمامی Closures
    if (class_exists(\App\Console\Kernel::class)) {
        \App\Console\Kernel::schedule($scheduler);
    } else {
        throw new \Exception("App\Console\Kernel class not found!");
    }

    if ($dryRun) {
        echo "وظایف ثبت‌شده - در صف قرار نگرفتند (dry-run mode)\n";
        if (defined('INTERNAL_APP_CRON_TRIGGER')) return;
        exit(0);
    }

    echo '[' . date('Y-m-d H:i:s') . '] شروع توزیع cron jobs به Queue' . PHP_EOL;

    // ارسال همه تسک‌های مجاز به Queue به جای اجرای همزمان
    $results = $scheduler->dispatchAllAsync($onlyJob);

    // نمایش نتایج Dispatch
    foreach ($results as $name => $resultValue) {
        if (!is_array($resultValue)) throw new \UnexpectedValueException('Scheduler dispatch result must be an array.');
        $result = $resultValue;
        $status = str_value($result['status'] ?? 'unknown');
        $icon   = match($status) {
            'queued'  => '✓',
            'error'   => '✗',
            'skipped' => '⟳',
            default   => '?',
        };

        echo "[{$icon}] {$name}: {$status}";
        if ($status === 'error') {
            echo ' - ' . str_value($result['message'] ?? '');
        } elseif ($status === 'skipped') {
            echo ' - ' . str_value($result['reason'] ?? '');
        }
        echo PHP_EOL;
    }

    echo '[' . date('Y-m-d H:i:s') . '] پایان توزیع' . PHP_EOL;

} catch (\Throwable $e) {
    $errorMsg = "CRON FATAL ERROR: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine();
    if (config('app.debug')) {
        echo substr($e->getTraceAsString(), 0, 2000) . "\n";
    } else {
        echo "See application logs for details. Error ID: " . uniqid('cron_', true) . "\n";
    }

    try {
        if (function_exists('logger')) {
            logger()->critical('cron_dispatch_failed', [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => substr($e->getTraceAsString(), 0, 2048)
            ]);
        }
    } catch (\Throwable $loggerException) {}

    error_log($errorMsg);
    if (defined('INTERNAL_APP_CRON_TRIGGER')) throw $e;
    exit(1);
}
