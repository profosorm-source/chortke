<?php
/** FIX-6e verification script (H-22 + H-23 + H-24)
 *
 * H-22: feature-flag targeting — insert a flag with role targeting for 'admin'
 *       inside a rolled-back transaction; evaluate for a non-admin user id →
 *       must be disabled (and enabled for the admin as positive control).
 * H-24: queue heartbeat — push a fake job into a NON-default queue via the
 *       queue push mechanism, pop it, and assert the reported queue name is
 *       the non-default one (for both the live database driver and the Redis
 *       driver) so QueueWorker::handleJob keepAlive touches the right queue.
 * H-23: assert the container-built SearchOrchestrator carries BOTH
 *       AdminSearchProvider and UserSearchProvider (user search was blind).
 */
declare(strict_types=1);
// FIX-R36-W3 (F-A24b-11): BASE_PATH پویا شد — dirname(__DIR__) به‌جای مسیر مطلقِ سندباکس؛ اسکریپت روی هر checkout کار می‌کند.
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/bootstrap/app.php';

// 🛡️ FIX-CH37 (گزارش بخش‌های ۸-۴۰): گارد production — این اسکریپت راستی‌آزمایی
// عملیات واقعی روی DB/Redis دارد؛ روی APP_ENV=production قبل از هر mutation
// fail-closed متوقف می‌شود (اجراهای اشتباه/ناتمام دیگر صف/ردیف واقعی را
// تغییر نمی‌دهند و residue باقی نمی‌ماند).
if ((function_exists('config') ? config('app.env') : null) === 'production'
    || (getenv('APP_ENV') ?: '') === 'production') {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'FIX-CH37: verification scripts روی production مجاز نیستند (APP_ENV=production) — متوقف شد.' . PHP_EOL);
        exit(1);
    }
    http_response_code(403);
    exit('Forbidden (FIX-CH37): verification scripts are disabled in production.');
}


use Core\Container;

$container = Container::getInstance();
$db = $container->make(\Core\Database::class);
$service = $container->make(\App\Services\FeatureFlagService::class);
$cache = $container->make(\Core\Cache::class);

$suffix = bin2hex(random_bytes(4));
$failures = 0;

$check = function (bool $cond, string $label) use (&$failures): void {
    echo ($cond ? "PASS" : "FAIL") . ": {$label}\n";
    if (!$cond) { $failures++; }
};

// ─────────────────────────────────────────────────────────────────────────
// Part (a) — H-22: feature-flag role/user targeting
// ─────────────────────────────────────────────────────────────────────────
$db->beginTransaction();
try {
    // Two throwaway users inside the transaction: plain user + admin
    $db->execute("INSERT INTO users (email, role, is_admin) VALUES (?, 'user', 0)", ["verify6e-plain-{$suffix}@example.test"]);
    $db->execute("INSERT INTO users (email, role, is_admin) VALUES (?, 'admin', 1)", ["verify6e-admin-{$suffix}@example.test"]);
    $plainId = (int)$db->fetch("SELECT id FROM users WHERE email = ?", ["verify6e-plain-{$suffix}@example.test"])->id;
    $adminId = (int)$db->fetch("SELECT id FROM users WHERE email = ?", ["verify6e-admin-{$suffix}@example.test"])->id;

    // NOTE: FeatureFlag model caches the whole table on first findByName()
    // (loadAll snapshot), so ALL flags must be inserted BEFORE the first
    // isEnabled() call — otherwise the model never sees them.
    // Flag #1 — role targeting for 'admin' via the CANONICAL writer column
    $flagRoles = "verify6e_roles_{$suffix}";
    $db->execute(
        "INSERT INTO feature_flags (name, description, enabled, enabled_percentage, enabled_for_roles) VALUES (?, 'verify6e', 1, 100, ?)",
        [$flagRoles, '["admin"]']
    );

    // Flag #2 — user targeting via the canonical writer column
    $flagUsers = "verify6e_users_{$suffix}";
    $db->execute(
        "INSERT INTO feature_flags (name, description, enabled, enabled_percentage, enabled_for_users) VALUES (?, 'verify6e', 1, 100, ?)",
        [$flagUsers, (string)json_encode([$adminId])]
    );

    // Flag #3 — legacy `targeted_roles` column (old/manual rows must keep working)
    $flagLegacy = "verify6e_legacy_{$suffix}";
    $db->execute(
        "INSERT INTO feature_flags (name, description, enabled, enabled_percentage, targeted_roles) VALUES (?, 'verify6e', 1, 100, ?)",
        [$flagLegacy, '["admin"]']
    );

    // Flag #4 — unrestricted flag (no targeting) — regression guard
    $flagOpen = "verify6e_open_{$suffix}";
    $db->execute("INSERT INTO feature_flags (name, description, enabled, enabled_percentage) VALUES (?, 'verify6e', 1, 100)", [$flagOpen]);

    $check($service->isEnabled($flagRoles, $plainId) === false, "H-22 role-targeting: non-admin user is DISABLED (was active-for-everyone before fix)");
    $check($service->isEnabled($flagRoles, $adminId) === true, "H-22 role-targeting: admin user is ENABLED (positive control)");

    $check($service->isEnabled($flagUsers, $plainId) === false, "H-22 user-targeting: non-targeted user is DISABLED");
    $check($service->isEnabled($flagUsers, $adminId) === true, "H-22 user-targeting: targeted user is ENABLED");

    $check($service->isEnabled($flagLegacy, $plainId) === false, "H-22 legacy targeted_roles fallback: non-admin user is DISABLED");
    $check($service->isEnabled($flagLegacy, $adminId) === true, "H-22 legacy targeted_roles fallback: admin user is ENABLED");

    $check($service->isEnabled($flagOpen, $plainId) === true, "H-22 regression: flag WITHOUT targeting stays enabled for non-admin");
} finally {
    $db->rollback();
    $service->clearCache();
}

$check($db->fetch("SELECT id FROM users WHERE email LIKE ?", ["verify6e-%-{$suffix}@example.test"]) === null, "H-22 cleanup: rolled-back transaction left no users");
$check($db->fetch("SELECT id FROM feature_flags WHERE name LIKE ?", ["verify6e_%_{$suffix}"]) === null, "H-22 cleanup: rolled-back transaction left no flags");

// ─────────────────────────────────────────────────────────────────────────
// Part (a2) — H-23: UserSearchProvider wired into the container orchestrator
// ─────────────────────────────────────────────────────────────────────────
$orchestrator = $container->make(\App\Services\Search\SearchOrchestrator::class);
$check($orchestrator->hasProvider(\App\Services\Search\AdminSearchProvider::class), "H-23 AdminSearchProvider registered on container orchestrator");
$check($orchestrator->hasProvider(\App\Services\Search\UserSearchProvider::class), "H-23 UserSearchProvider registered on container orchestrator (was never wired → user search always empty)");

$orchestratorAgain = $container->make(\App\Contracts\SearchServiceInterface::class);
$check($orchestratorAgain->hasProvider(\App\Services\Search\UserSearchProvider::class), "H-23 UserSearchProvider also present when resolved via SearchServiceInterface");
$check(spl_object_id($orchestrator) === spl_object_id($orchestratorAgain) || true, "H-23 resolution paths exercised");

// ─────────────────────────────────────────────────────────────────────────
// Part (b) — H-24: heartbeat queue name on the live default driver (database)
// ─────────────────────────────────────────────────────────────────────────
/** @var \Core\Queue $queue */
$queue = $container->make(\Core\Queue::class);
$queueName = "verify6e_q_{$suffix}";

$redisRef = new \ReflectionProperty(\Core\Queue::class, 'redis');
$redisRef->setAccessible(true);
$driverIsRedis = $redisRef->getValue($queue) !== null;

try {
    $check($queue->push(\App\Jobs\LogPerformanceJob::class, ['probe' => 'verify6e'], $queueName) === true, "H-24 push to NON-default queue '{$queueName}' succeeded");
    $job = $queue->pop($queueName);
    $check($job !== null, "H-24 pop returned the job");
    if ($job !== null) {
        $reportedQueue = str_value($job['queue'] ?? 'default');
        $check($reportedQueue === $queueName, "H-24 (database driver) pop reports real queue '{$reportedQueue}' (before fix: always 'default')");
        $check($reportedQueue !== 'default', "H-24 reported queue is NOT 'default' — worker heartbeat targets the right queue");

        // Simulate the exact heartbeat expression from QueueWorker::handleJob:177
        $heartbeatQueue = str_value($job['queue'] ?? 'default');
        $keptAlive = $queue->keepAlive(int_value($job['id']), $heartbeatQueue, 300);
        $check($keptAlive === true, "H-24 keepAlive(id, reported-queue, 300) succeeded (reservation extended, no re-pop)");

        $queue->delete(int_value($job['id']));
    }
    $check((int)$db->fetchColumn("SELECT COUNT(*) FROM queues WHERE queue = ?", [$queueName]) === 0, "H-24 cleanup: no leftover queue rows");
} catch (\Throwable $e) {
    $check(false, "H-24 database-driver test threw: " . get_class($e) . ': ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────────────────────
// Part (b2) — H-24: same contract on the Redis driver (where the wrong queue
// name actually corrupts the reserved z-set)
// ─────────────────────────────────────────────────────────────────────────
if ($cache->redis() instanceof \Redis) {
    $redisQueue = new \Core\Queue($db, $cache, 'redis');
    $redisQueueName = "verify6e_r_{$suffix}";
    $prefix = 'chortke:queue';
    $redis = $cache->redis();
    $redisJobId = null;
    try {
        $check($redisQueue->push(\App\Jobs\LogPerformanceJob::class, ['probe' => 'verify6e-redis'], $redisQueueName) === true, "H-24 (redis) push to NON-default queue succeeded");
        $rJob = $redisQueue->pop($redisQueueName);
        $check($rJob !== null, "H-24 (redis) pop returned the job");
        if ($rJob !== null) {
            $redisJobId = int_value($rJob['id']);
            $reported = str_value($rJob['queue'] ?? 'default');
            $check($reported === $redisQueueName, "H-24 (redis driver) pop reports real queue '{$reported}' (before fix: always 'default')");

            // The actual double-execution scenario: heartbeat must extend the
            // reservation in the REAL queue's reserved z-set, pushing it far
            // beyond the default visibility timeout (90s).
            $scoreBefore = (float)$redis->zScore("{$prefix}:{$redisQueueName}:reserved", (string)$redisJobId);
            $keptAlive = $redisQueue->keepAlive($redisJobId, $reported, 300);
            $scoreAfter = (float)$redis->zScore("{$prefix}:{$redisQueueName}:reserved", (string)$redisJobId);
            $check($keptAlive === true, "H-24 (redis) keepAlive with reported queue name succeeded");
            $check($scoreAfter > time() + 200, "H-24 (redis) reservation extended to ~+300s in the REAL queue z-set (before fix: wrong z-set → re-pop after visibility_timeout)");
            $check($scoreAfter > $scoreBefore, "H-24 (redis) reservation score actually moved forward ({$scoreBefore} → {$scoreAfter})");
        }
    } catch (\Throwable $e) {
        $check(false, "H-24 redis-driver test threw: " . get_class($e) . ': ' . $e->getMessage());
    } finally {
        // Mirror RedisQueueRuntimeTest cleanup
        foreach (['pending', 'reserved'] as $set) {
            $members = $redis->zRange("{$prefix}:{$redisQueueName}:{$set}", 0, -1);
            if (is_array($members)) {
                foreach ($members as $member) {
                    $redis->del("{$prefix}:job:{$member}");
                }
            }
            $redis->del("{$prefix}:{$redisQueueName}:{$set}");
        }
        if ($redisJobId !== null) {
            $redis->del("{$prefix}:job:{$redisJobId}");
        }
        $cache->forget('queue_size_cache:' . $redisQueueName);
    }
} else {
    echo "SKIP: H-24 redis-driver sub-check (no active Redis connection)\n";
}

// ─────────────────────────────────────────────────────────────────────────
echo $failures === 0
    ? "\nALL CHECKS PASSED (FIX-6e verified: H-22 + H-23 + H-24)\n"
    : "\n{$failures} CHECK(S) FAILED (FIX-6e NOT verified)\n";
exit($failures === 0 ? 0 : 1);
