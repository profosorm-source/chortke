<?php
/**
 * flush-redis-db.php — F-P3-E2E-06 fallback for run-e2e-http-nightly.sh
 *
 * Purpose: the nightly E2E run must start with a clean Redis limiter/cache
 * state. When redis-cli is unusable (broken loader path after a sandbox
 * rebuild), this helper performs the same FLUSHDB through the phpredis
 * extension. Loud by design: exit 0 = flushed, exit 1 = failed (the shell
 * wrapper escalates to a visible ERROR line in the run log).
 *
 * Connection settings are read from the app .env (REDIS_HOST/PORT/PASSWORD/DB).
 * The password is never echoed or logged.
 */

declare(strict_types=1);

$envFile = dirname(__DIR__, 2) . '/.env';
$env = [];
if (is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($lines)) {
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $env[trim($key)] = trim(trim($value), "\"'");
        }
    }
}

$host = $env['REDIS_HOST'] ?? '127.0.0.1';
$port = (int)($env['REDIS_PORT'] ?? 6379);
$pass = (string)($env['REDIS_PASSWORD'] ?? '');
$db   = (int)($env['REDIS_DB'] ?? 0);

try {
    if (!class_exists(\Redis::class)) {
        throw new RuntimeException('phpredis extension is not available in this PHP build');
    }

    $redis = new \Redis();
    if (!$redis->connect($host, $port, 2.0)) {
        throw new RuntimeException("connect failed for {$host}:{$port}");
    }

    // Sandbox Redis builds may run without requirepass — AUTH only when needed.
    if ($pass !== '') {
        try {
            $redis->auth($pass);
        } catch (\RedisException) {
            // Server has no requirepass set; proceed unauthenticated.
        }
    }

    if ($db > 0 && !$redis->select($db)) {
        throw new RuntimeException("could not select DB {$db}");
    }

    if (!$redis->flushDB()) {
        throw new RuntimeException('flushDB returned false');
    }

    echo "[flush-redis-db] OK host={$host}:{$port} db={$db}\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[flush-redis-db] FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
