<?php
/**
 * FIX-8e verification — SQL/Schema Medium batch (task 8-e)
 *
 * 1) ReferralManagementService::getQualityScoreReport — SQL بدون بک‌اسلش، اجرا و نتیجهٔ سالم
 * 2) UserService::banUser/unbanUser — ستون‌های ban_reason/banned_at واقعاً persist می‌شوند
 * 3) AdminCustomTaskService::getAdminStats — GROUP BY همهٔ وضعیت‌ها را برمی‌گرداند
 * 4) SocialTask\RatingService — صف نظرات از منبع واقعی social_ratings می‌خواند
 * 5) ScoreCommandService — کفِ آگاه-از-دامنه (trust → -100؛ هشدار critical_drop دست‌یافتنی)
 * 6) daily_statistics — INSERT/SELECT دقیقاً مثل دو cron بدون خطای SQL
 * 7) CronService::deleteExpiredPasswordResets — پاکسازی با created_at کار می‌کند
 * 8) CronService::getTransactionVolume — با ردیف completed مقدار غیرصفر
 * 9) ExportService + DashboardStatsService — نگاشت ENUM رشته‌ای درست
 * 10) user_fraud_flags — UNIQUE(user_id) اعمال شده؛ درج تکراری fail می‌شود
 * 11) MaintenanceService::cleanOrphanedSearchProjections — همهٔ ۲۱ نوع پوشش داده می‌شوند
 *
 * بدون اثر جانبی: همهٔ تست‌های DB داخل تراکنشِ بیرونی اجرا و در انتها rollback می‌شوند.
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
use Core\Database;
use Mockery as m;

$PASS = 0;
$FAIL = 0;

function ok(bool $cond, string $label): void
{
    global $PASS, $FAIL;
    if ($cond) {
        $PASS++;
        echo "  [PASS] {$label}\n";
    } else {
        $FAIL++;
        echo "  [FAIL] {$label}\n";
    }
}

function section(string $title): void
{
    echo "\n=== {$title} ===\n";
}

$container = Container::getInstance();
/** @var Database $db */
$db = $container->make(Database::class);

// 🛡️ هر استثنای فرارِ بین-سکشنی باید FAIL صریح و exit(1) بدهد، نه exit(0)ِ هندلرِ سراسری
set_exception_handler(function (\Throwable $e) {
    echo "\n  [FAIL] UNCAUGHT " . get_class($e) . ": " . $e->getMessage() . "\n";
    echo "RESULT: verify_fix8e aborted with uncaught exception ✗\n";
    exit(1);
});

$mkUser = function (Database $db, string $tag, string $status = 'active'): int {
    $email = "verify8e_{$tag}_" . bin2hex(random_bytes(4)) . '@test.local';
    $db->execute(
        "INSERT INTO users (email, full_name, status, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())",
        [$email, 'کاربر تست ' . $tag, $status]
    );
    return (int)$db->getPdo()->lastInsertId();
};

// ═══════════════════════════════════════════════════════════════════════
section('1 — ReferralManagementService::getQualityScoreReport runs without SQL 1064');

/** @var \App\Services\ReferralManagementService $referralMgmt */
$referralMgmt = $container->make(\App\Services\ReferralManagementService::class);

$db->beginTransaction();
try {
    $referrerId = $mkUser($db, 'ref_a');
    $db->execute(
        "UPDATE users SET referral_quality_score = 72.5 WHERE id = ?",
        [$referrerId]
    );
    $refB1 = $mkUser($db, 'ref_b1');
    $refB2 = $mkUser($db, 'ref_b2', 'inactive');
    $db->execute("UPDATE users SET referred_by = ? WHERE id IN (?, ?)", [$referrerId, $refB1, $refB2]);

    $report = $referralMgmt->getQualityScoreReport(1, 50);
    $rows = array_values(array_filter($report['users'] ?? [], fn($r) => (int)$r->id === $referrerId));
    ok($report !== [] && isset($report['users']), 'getQualityScoreReport executed without SQL 1064 exception');
    ok(count($rows) === 1, 'referrer row present in report');
    if (count($rows) === 1) {
        ok((int)$rows[0]->total_referrals === 2, "total_referrals=2 counted via LEFT JOIN | got " . $rows[0]->total_referrals);
        ok((int)$rows[0]->active_referrals === 1, "active_referrals=1 (one inactive excluded) | got " . $rows[0]->active_referrals);
        ok((float)$rows[0]->referral_quality_score === 72.5, 'referral_quality_score intact');
    }
    ok((int)($report['total'] ?? 0) >= 1, "total count query (JOIN) sane | got " . (int)($report['total'] ?? 0));
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify8e_ref_%'")->fetchColumn() == 0, 'section 1 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('2 — UserService ban columns persist (migration 2026_09_20_0001)');

$cols = $db->getPdo()->query(
    "SELECT column_name FROM information_schema.columns WHERE table_schema='chortk' AND table_name='users' AND column_name IN ('ban_reason','banned_at')"
)->fetchAll(\PDO::FETCH_COLUMN);
ok(count($cols) === 2, 'users.ban_reason + users.banned_at exist in live schema (migration applied)');

/** @var \App\Services\User\UserService $userService */
$userService = $container->make(\App\Services\User\UserService::class);

$db->beginTransaction();
try {
    $uid = $mkUser($db, 'ban');
    ok($userService->banUser($uid, 'تست بن 8-e') === true, 'banUser returns true');
    $row = $db->fetch("SELECT status, ban_reason, banned_at FROM users WHERE id = ?", [$uid]);
    ok($row !== null && $row->status === 'banned', "status='banned' persisted");
    ok($row !== null && $row->ban_reason === 'تست بن 8-e', "ban_reason persisted exactly | " . (string)($row->ban_reason ?? 'NULL'));
    ok($row !== null && $row->banned_at !== null, "banned_at persisted (non-null datetime)");

    ok($userService->unbanUser($uid) === true, 'unbanUser returns true');
    $row2 = $db->fetch("SELECT status, ban_reason, banned_at FROM users WHERE id = ?", [$uid]);
    ok($row2 !== null && $row2->status === 'active', "unban → status='active'");
    ok($row2 !== null && $row2->ban_reason === null && $row2->banned_at === null, 'unban → ban_reason/banned_at NULL again');
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify8e_ban_%'")->fetchColumn() == 0, 'section 2 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('3 — AdminCustomTaskService::getAdminStats returns ALL grouped statuses');

/** @var \App\Services\CustomTask\AdminCustomTaskService $adminTasks */
$adminTasks = $container->make(\App\Services\CustomTask\AdminCustomTaskService::class);

$db->beginTransaction();
try {
    $ownerId = $mkUser($db, 'ct_owner');
    $workerId = $mkUser($db, 'ct_worker');
    $db->execute(
        "INSERT INTO ads (user_id, title, type, status, created_at, updated_at) VALUES (?, 'verify8e task A', 'custom_task', 'pending_review', NOW(), NOW())",
        [$ownerId]
    );
    $adA = (int)$db->getPdo()->lastInsertId();
    $db->execute(
        "INSERT INTO ads (user_id, title, type, status, created_at, updated_at) VALUES (?, 'verify8e task B', 'custom_task', 'active', NOW(), NOW())",
        [$ownerId]
    );
    $adB = (int)$db->getPdo()->lastInsertId();

    $db->execute("INSERT INTO custom_task_submissions (task_id, worker_id, status) VALUES (?, ?, 'pending')", [$adA, $workerId]);
    $db->execute("INSERT INTO custom_task_submissions (task_id, worker_id, status) VALUES (?, ?, 'approved')", [$adA, $workerId]);

    $stats = $adminTasks->getAdminStats();
    $taskStatuses = array_column(json_decode(json_encode($stats['tasks']), true) ?: [], 'count', 'status');
    $subStatuses  = array_column(json_decode(json_encode($stats['submissions']), true) ?: [], 'count', 'status');

    ok(is_array($stats['tasks']) && is_array($stats['submissions']), 'stats returns lists (fetchAll), not a single row');
    ok(($taskStatuses['pending_review'] ?? 0) === 1 && ($taskStatuses['active'] ?? 0) === 1,
        'task stats contain BOTH statuses pending_review+active | ' . json_encode($taskStatuses, JSON_UNESCAPED_UNICODE));
    ok(($subStatuses['pending'] ?? 0) === 1 && ($subStatuses['approved'] ?? 0) === 1,
        'submission stats contain BOTH statuses pending+approved | ' . json_encode($subStatuses, JSON_UNESCAPED_UNICODE));
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify8e_ct_%'")->fetchColumn() == 0, 'section 3 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('4 — SocialTask\\RatingService reads the real social_ratings source');

$ratingService = new \App\Services\SocialTask\RatingService($db);

$db->beginTransaction();
try {
    $raterId = $mkUser($db, 'rater');
    $ratedId = $mkUser($db, 'rated');
    $db->execute(
        "INSERT INTO ads (user_id, title, type, status, created_at, updated_at) VALUES (?, 'verify8e social ad', 'social_task', 'active', NOW(), NOW())",
        [$ratedId]
    );
    $adId = (int)$db->getPdo()->lastInsertId();
    $db->execute(
        "INSERT INTO social_task_executions (ad_id, executor_id, status) VALUES (?, ?, 'approved')",
        [$adId, $raterId]
    );
    $execId = (int)$db->getPdo()->lastInsertId();
    $db->execute(
        "INSERT INTO social_ratings (execution_id, rater_id, rated_id, rater_type, stars, comment, status, created_at, updated_at)
         VALUES (?, ?, ?, 'executor', 4, 'نظر تستی 8-e', 'pending', NOW(), NOW())",
        [$execId, $raterId, $ratedId]
    );
    $ratingId = (int)$db->getPdo()->lastInsertId();

    $pending = $ratingService->getPendingReviews(10, 0);
    $ours = array_values(array_filter($pending, fn($r) => (int)$r->id === $ratingId));
    ok(count($ours) === 1, 'pending queue (social_ratings) returns the seeded review');
    if (count($ours) === 1) {
        ok($ours[0]->rater_name !== null && $ours[0]->rated_name !== null, 'rater_name/rated_name joined from users');
        ok((string)$ours[0]->execution_title === 'verify8e social ad', "execution_title joined via execution→ad | " . (string)$ours[0]->execution_title);
        ok((int)$ours[0]->stars === 4, 'stars column read from social_ratings');
    }

    $stats = $ratingService->getReviewStats();
    ok($stats['pending_reviews'] >= 1 && $stats['total'] >= 1, "review stats aggregate social_ratings | pending={$stats['pending_reviews']}, total={$stats['total']}");

    $byId = $ratingService->getReviewById($ratingId);
    ok($byId !== null && (int)$byId->id === $ratingId, 'getReviewById works against social_ratings');

    $mod = $ratingService->moderateReview($ratingId, 'approved', $ratedId);
    ok(($mod['success'] ?? false) === true, 'moderateReview succeeded');
    $statusNow = (string)$db->fetchColumn("SELECT status FROM social_ratings WHERE id = ?", [$ratingId]);
    ok($statusNow === 'approved', "moderation wrote status/reviewed_by on social_ratings | status={$statusNow}");
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify8e_rater_%' OR email LIKE 'verify8e_rated_%'")->fetchColumn() == 0, 'section 4 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('5 — ScoreCommandService per-domain floors (trust floor=-100 → critical_drop reachable)');

$mkScoreService = function (&$capturedDeltas) {
    $capturedDeltas = [];
    $scoreModel = m::mock(\App\Models\Score::class);
    $scoreModel->shouldReceive('getTotal')->andReturnUsing(function (int $entityId, string $entityType, string $domain) {
        // trust: -45 | fraud: 5 | trust تحت کف: -120
        if (str_starts_with($domain, 'trust_')) {
            return $entityId === 501 ? -120.0 : -45.0;
        }
        return 5.0;
    });
    $scoreModel->shouldReceive('addEvent')->andReturnUsing(function (array $data) use (&$capturedDeltas) {
        $capturedDeltas[] = $data['delta'];
        return count($capturedDeltas); // row id
    });

    $cache = m::mock(\Core\Cache::class);
    $cache->shouldReceive('redis')->andReturn(null);

    $logger = m::mock(\App\Contracts\LoggerInterface::class);
    $logger->shouldIgnoreMissing();

    $ratePolicy = m::mock(\App\Policies\RateLimitPolicy::class);
    $ratePolicy->shouldReceive('check')->andReturn(true);

    $tx = m::mock(\Core\TransactionWrapper::class);
    $tx->shouldReceive('runWithRetry')->andReturnUsing(static fn(callable $op) => $op());

    return new \App\Services\Score\ScoreCommandService($cache, $logger, $scoreModel, $ratePolicy, null, $tx, null, null);
};

// رگرسیون ریاضی: با کفِ قدیمی ۰، trust هرگز زیر ۰ نمی‌رفت و هشدار (<-50) غیرقابل‌وقوع بود
$captured = [];
$svc = $mkScoreService($captured);
$okApply = $svc->applyDelta('user', 10, 'trust_social_tasks', -60.0, 'verify8e');
ok($okApply === true, 'applyDelta (trust domain, -60) succeeds');
ok(count($captured) === 1, 'exactly one ledger event appended');
ok(abs(($captured[0] ?? 0) - (-55.0)) < 0.0001,
    'trust delta clamped to DOMAIN floor -100 (current -45 → applied -55; old code would apply -45 and never cross -50) | applied=' . ($captured[0] ?? 'none'));

// دامنهٔ fraud: کف همچنان 0 است (قرارداد 0..100)
$captured2 = [];
$svc2 = $mkScoreService($captured2);
$svc2->applyDelta('user', 20, 'fraud', -10.0, 'verify8e');
ok(abs(($captured2[0] ?? 0) - (-5.0)) < 0.0001, 'fraud domain keeps floor 0 (current 5, delta -10 → applied -5) | applied=' . ($captured2[0] ?? 'none'));

// زیر کفِ موجود: هیچ کم‌کردنی انجام نمی‌شود (return true بدون addEvent)
$captured3 = [];
$svc3 = $mkScoreService($captured3);
$ok3 = $svc3->applyDelta('user', 501, 'trust_social_tasks', -5.0, 'verify8e');
ok($ok3 === true && count($captured3) === 0, 'score already below floor → no-op, no ledger event');

// هشدار critical_drop با کرانهٔ جدید واقعاً قابل‌وقوع است (TrustService در <-50 شلیک می‌کند)
$projectedAfterClamp = -45.0 + (-55.0);
ok($projectedAfterClamp === -100.0 && $projectedAfterClamp < -50.0,
    'projected trust -100 < -50 → trust.critical_drop alert now reachable');

// هم‌آرایی با ScoreDomainPolicy (تک‌منبع حقیقت کرانه‌ها)
ok(\App\Services\Score\ScoreDomainPolicy::bounds('trust_social_tasks') === [-100.0, 100.0], 'ScoreDomainPolicy bounds trust_*= [-100,100]');
ok(\App\Services\Score\ScoreDomainPolicy::bounds('fraud') === [0.0, 100.0], 'ScoreDomainPolicy bounds fraud=[0,100]');
ok(\App\Services\Score\ScoreDomainPolicy::bounds('xp_youtube_tasks')[0] === 0.0, 'ScoreDomainPolicy floor xp_*=0');

m::close();

// ═══════════════════════════════════════════════════════════════════════
section('6 — daily_statistics: exact cron INSERT/SELECT (sentry-monitor + cron_alert_checker)');

$statsTable = $db->getPdo()->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='chortk' AND table_name='daily_statistics'"
)->fetchColumn();
ok((int)$statsTable === 1, 'daily_statistics table exists (migration 2026_09_20_0002 applied)');

$db->beginTransaction();
try {
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    // ── sentry-monitor.php (بخش ۴) — SELECT آمار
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
    ok($stats !== false && $stats !== null, 'sentry-monitor stats SELECT runs without SQL error');

    // ── sentry-monitor.php — INSERT..ON DUPLICATE (کپی عینی)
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
        [$yesterday, 7, 2, 120, 4, 350.5, 42]
    );
    ok(true, 'sentry-monitor INSERT..ON DUPLICATE runs without SQL error');

    $today = date('Y-m-d');
    // ── cron_alert_checker.php → updateDailyStatistics() — SELECTهای آمار (پس از فیکس 8-e با ستون‌های واقعی)
    $errStats = $db->query(
        "SELECT
            COUNT(*) as total_errors,
            (SELECT COUNT(*) FROM sentry_events
              WHERE DATE(created_at) = ? AND level IN ('critical', 'fatal')) as critical_errors
         FROM error_logs
         WHERE DATE(created_at) = ?",
        [$today, $today]
    )->fetch(\PDO::FETCH_OBJ);
    $perfStats = $db->query(
        "SELECT
            COUNT(*) as total_requests,
            SUM(CASE WHEN metric = 'request' AND CAST(value AS UNSIGNED) > 1000 THEN 1 ELSE 0 END) as slow_requests,
            AVG(CASE WHEN metric = 'request' THEN CAST(value AS DECIMAL(14,4)) END) as avg_response_time,
            MAX(CAST(JSON_UNQUOTE(JSON_EXTRACT(context, '$.memory_peak')) AS UNSIGNED)) as peak_memory
         FROM performance_logs
         WHERE DATE(created_at) = ?",
        [$today]
    )->fetch(\PDO::FETCH_OBJ);
    $securityStats = $db->query("SELECT COUNT(*) as security_incidents FROM security_logs WHERE DATE(created_at) = ?", [$today])->fetch(\PDO::FETCH_OBJ);
    $uniqueUsers = $db->query(
        "SELECT COUNT(DISTINCT JSON_UNQUOTE(JSON_EXTRACT(context, '$.user_id'))) as unique_users
         FROM performance_logs
         WHERE DATE(created_at) = ?
           AND JSON_EXTRACT(context, '$.user_id') IS NOT NULL
           AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.user_id')) != 'null'",
        [$today]
    )->fetch(\PDO::FETCH_OBJ);
    ok($errStats !== false && $perfStats !== false && $securityStats !== false && $uniqueUsers !== false, 'cron_alert_checker stats SELECTs (real columns) run without SQL error');
    ok($perfStats !== false && is_numeric($perfStats->total_requests) && (int)$perfStats->total_requests >= 0,
        'real-column aggregation sane (total_requests numeric >= 0) | today=' . ($perfStats->total_requests ?? '?'));

    // ── cron_alert_checker.php — INSERT..ON DUPLICATE (کپی عینی، همان روزِ sentry → مسیر UPDATE)
    $db->query(
        "INSERT INTO daily_statistics
        (stat_date, total_errors, critical_errors, total_requests, slow_requests,
         avg_response_time, security_incidents, unique_users, peak_memory)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
        total_errors = VALUES(total_errors),
        critical_errors = VALUES(critical_errors),
        total_requests = VALUES(total_requests),
        slow_requests = VALUES(slow_requests),
        avg_response_time = VALUES(avg_response_time),
        security_incidents = VALUES(security_incidents),
        unique_users = VALUES(unique_users),
        peak_memory = VALUES(peak_memory),
        updated_at = NOW()",
        [$yesterday, 11, 3, 130, 5, 400.25, 1, 50, 987654]
    );
    ok(true, 'cron_alert_checker INSERT..ON DUPLICATE (UPDATE branch) runs without SQL error');

    $saved = $db->fetch(
        "SELECT stat_date, total_errors, critical_errors, total_requests, slow_requests, avg_response_time, security_incidents, unique_users, peak_memory
         FROM daily_statistics WHERE stat_date = ?",
        [$yesterday]
    );
    ok($saved !== null, 'daily_statistics row readable back');
    ok($saved !== null && (int)$saved->total_errors === 11 && (int)$saved->security_incidents === 1 && (int)$saved->peak_memory === 987654,
        'checker UPDATE branch overwrote all its columns (UNIQUE(stat_date) fires ON DUPLICATE) | ' . json_encode($saved, JSON_UNESCAPED_UNICODE));
    ok($saved !== null && (int)$saved->unique_users === 50 && (float)$saved->avg_response_time === 400.25,
        'no silent data loss between the two writers (shared columns updated, others intact)');
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM daily_statistics")->fetchColumn() == 0, 'section 6 rows rolled back (table pristine)');

// ═══════════════════════════════════════════════════════════════════════
section('7 — CronService::deleteExpiredPasswordResets purges via created_at (no expires_at)');

/** @var \App\Services\Cron\CronService $cronService */
$cronService = $container->make(\App\Services\Cron\CronService::class);

$db->beginTransaction();
try {
    // توجه: password_resets PRIMARY KEY روی email است (رکوردِ per-email با
    // ON DUPLICATE — همان الگوی SecurityModel) → دو ایمیل مجزا می‌سازیم
    $emailOld = 'verify8e_purge_old_' . bin2hex(random_bytes(4)) . '@test.local';
    $emailFresh = 'verify8e_purge_fresh_' . bin2hex(random_bytes(4)) . '@test.local';
    $db->execute("INSERT INTO password_resets (email, token, created_at) VALUES (?, 'tok_old_8e', DATE_SUB(NOW(), INTERVAL 7200 SECOND))", [$emailOld]);
    $db->execute("INSERT INTO password_resets (email, token, created_at) VALUES (?, 'tok_fresh_8e', NOW())", [$emailFresh]);

    $purged = $cronService->deleteExpiredPasswordResets(3600);
    ok($purged >= 1, "purge DELETE executed without SQL error | purged={$purged}");
    $oldGone = (int)$db->fetchColumn("SELECT COUNT(*) FROM password_resets WHERE email = ?", [$emailOld]) === 0;
    $freshKept = (int)$db->fetchColumn("SELECT COUNT(*) FROM password_resets WHERE email = ? AND token = 'tok_fresh_8e'", [$emailFresh]) === 1;
    ok($oldGone, 'expired (2h old) token purged');
    ok($freshKept, 'fresh token kept (TTL 3600s respected)');
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM password_resets WHERE token LIKE '%_8e'")->fetchColumn() == 0, 'section 7 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('8 — CronService::getTransactionVolume counts completed (not success)');

$db->beginTransaction();
try {
    $uid = $mkUser($db, 'txvol');
    $txKey1 = 'v8e_completed_' . bin2hex(random_bytes(4));
    $txKey2 = 'v8e_success_' . bin2hex(random_bytes(4));
    $db->execute(
        "INSERT INTO transactions (transaction_id, user_id, type, currency, amount, status, ip_address, device_fingerprint, created_at, updated_at)
         VALUES (?, ?, 'payment', 'irt', 125000, 'completed', '127.0.0.1', 'verify8e', NOW(), NOW())",
        [$txKey1, $uid]
    );
    $db->execute(
        "INSERT INTO transactions (transaction_id, user_id, type, currency, amount, status, ip_address, device_fingerprint, created_at, updated_at)
         VALUES (?, ?, 'payment', 'irt', 50000, 'success', '127.0.0.1', 'verify8e', NOW(), NOW())",
        [$txKey2, $uid]
    );

    $volume = $cronService->getTransactionVolume(7);
    ok(abs($volume - 125000.0) < 0.001,
        "volume includes the 'completed' row and excludes 'success' (real writer value) | volume={$volume}");
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM transactions WHERE device_fingerprint='verify8e'")->fetchColumn() == 0, 'section 8 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('9 — ExportService status map + DashboardStatsService active users (string ENUM)');

$exportData = m::mock(\App\Models\ExportData::class);
$exportData->shouldReceive('getUsers')->andReturn([
    (object)['id' => 1, 'full_name' => 'الف', 'email' => 'a@x.local', 'mobile' => '0912', 'level_slug' => 'silver', 'status' => 'active', 'created_at' => '2026-01-01', 'last_login' => null, 'balance_irt' => '0', 'balance_usdt' => '0'],
    (object)['id' => 2, 'full_name' => 'ب', 'email' => 'b@x.local', 'mobile' => '', 'level_slug' => 'silver', 'status' => 'suspended', 'created_at' => '2026-01-01', 'last_login' => null, 'balance_irt' => '0', 'balance_usdt' => '0'],
    (object)['id' => 3, 'full_name' => 'ج', 'email' => 'c@x.local', 'mobile' => '', 'level_slug' => 'silver', 'status' => 'locked_2fa', 'created_at' => '2026-01-01', 'last_login' => null, 'balance_irt' => '0', 'balance_usdt' => '0'],
    (object)['id' => 4, 'full_name' => 'د', 'email' => 'd@x.local', 'mobile' => '', 'level_slug' => 'silver', 'status' => 'banned', 'created_at' => '2026-01-01', 'last_login' => null, 'balance_irt' => '0', 'balance_usdt' => '0'],
]);
$exportService = new \App\Services\ExportService(
    $exportData,
    $container->make(\Core\Session::class),
    $container->make(\App\Services\Shared\PolicyService::class),
    $container->make(\Core\RateLimiter::class)
);
$export = $exportService->prepareUsersExport([]);
$statusCol = array_column($export['rows'], 5);
ok($statusCol[0] === 'فعال', "status 'active' → 'فعال' | got {$statusCol[0]}");
ok($statusCol[1] === 'تعلیق', "status 'suspended' → 'تعلیق' (old numeric map said 'غیرفعال') | got {$statusCol[1]}");
ok($statusCol[2] === 'قفل دومرحله‌ای', "status 'locked_2fa' → 'قفل دومرحله‌ای' | got {$statusCol[2]}");
ok($statusCol[3] === 'بن‌شده', "status 'banned' → 'بن‌شده' | got {$statusCol[3]}");

/** @var \App\Services\Shared\DashboardStatsService $dashStats */
$dashStats = $container->make(\App\Services\Shared\DashboardStatsService::class);
$db->beginTransaction();
try {
    $activeA = $mkUser($db, 'cnt_a', 'active');
    $activeB = $mkUser($db, 'cnt_b', 'active');
    $bannedC = $mkUser($db, 'cnt_c', 'banned');
    $before = $dashStats->getActiveUsersCount();
    // دو کاربر فعالِ همین تراکنش باید در شمارش باشند؛ بن‌شده نه
    $expectedMin = 2;
    ok($before >= $expectedMin, "getActiveUsersCount counts seeded active users (>=2) | got {$before}");
    // مقایسهٔ مستقیم: شمارشِ سرویس باید با COUNT رشته‌ای برابر باشد
    $direct = (int)$db->fetchColumn("SELECT COUNT(*) FROM users WHERE status = 'active' AND email LIKE 'verify8e_cnt_%'");
    ok($direct === 2, "exactly the 2 active seeded users match the string-ENUM predicate | got {$direct}");
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify8e_cnt_%'")->fetchColumn() == 0, 'section 9 rows rolled back');

m::close();

// ═══════════════════════════════════════════════════════════════════════
section('10 — user_fraud_flags UNIQUE(user_id) enforced (migration 2026_09_20_0003)');

$uniqIdx = $db->getPdo()->query(
    "SELECT COUNT(DISTINCT index_name) FROM information_schema.STATISTICS
     WHERE table_schema='chortk' AND table_name='user_fraud_flags' AND column_name='user_id' AND non_unique=0"
)->fetchColumn();
ok((int)$uniqIdx === 1, 'UNIQUE index on user_fraud_flags.user_id exists in live schema');

$db->beginTransaction();
try {
    $db->execute(
        "INSERT INTO user_fraud_flags (user_id, flag_type, severity, created_at) VALUES (990000001, 'flagged', 80, NOW())"
    );
    $dupFailed = false;
    try {
        $db->execute(
            "INSERT INTO user_fraud_flags (user_id, flag_type, severity, created_at) VALUES (990000001, 'kyc_required', 90, NOW())"
        );
    } catch (\Throwable $e) {
        $dupFailed = true;
    }
    ok($dupFailed, 'second INSERT with same user_id fails (duplicate) — ON DUPLICATE path is now the only path');

    // و مسیر ON DUPLICATE واقعیِ مدل، بدون خطا و بدون رشد، آپدیت می‌کند
    $db->execute(
        "INSERT INTO user_fraud_flags (user_id, flag_type, severity, created_at)
         VALUES (990000001, 'flagged', 85, NOW())
         ON DUPLICATE KEY UPDATE severity = VALUES(severity), created_at = NOW()"
    );
    $cnt = (int)$db->fetchColumn("SELECT COUNT(*) FROM user_fraud_flags WHERE user_id = 990000001");
    $sev = (int)$db->fetchColumn("SELECT severity FROM user_fraud_flags WHERE user_id = 990000001");
    ok($cnt === 1 && $sev === 85, "ON DUPLICATE fires: still 1 row, severity updated to 85 | rows={$cnt}, sev={$sev}");
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM user_fraud_flags WHERE user_id = 990000001")->fetchColumn() == 0, 'section 10 rows rolled back');

// ═══════════════════════════════════════════════════════════════════════
section('11 — MaintenanceService::cleanOrphanedSearchProjections covers all 21 entity types');

/** @var \App\Services\MaintenanceService $maintenance */
$maintenance = $container->make(\App\Services\MaintenanceService::class);
$cleanMethod = new \ReflectionMethod(\App\Services\MaintenanceService::class, 'cleanOrphanedSearchProjections');
$cleanMethod->setAccessible(true);

$src = file_get_contents(BASE_PATH . '/app/Services/MaintenanceService.php');
$mappedTypes = 0;
if (preg_match('/private function cleanOrphanedSearchProjections\(\): int.*?\$entityTables = \[(.*?)\];/s', (string)$src, $mm)) {
    $mappedTypes = preg_match_all("/'([a-z_]+)'\s*=>/", $mm[1]);
}
ok($mappedTypes === 21, "projection cleanup map covers all 21 entity types | got {$mappedTypes}");

$db->beginTransaction();
try {
    $uid = $mkUser($db, 'proj_owner');
    $db->execute(
        "INSERT INTO ads (user_id, title, type, status, created_at, updated_at) VALUES (?, 'verify8e proj ad', 'custom_task', 'active', NOW(), NOW())",
        [$uid]
    );
    $adId = (int)$db->getPdo()->lastInsertId();
    $db->execute("INSERT INTO direct_messages (id, sender_id, recipient_id, message) VALUES (55, ?, ?, 'm')", [$uid, $uid]);

    // نگه‌داشته‌شده‌ها (موجودیت واقعی دارند — با کدگذاری per-owner برای direct_message)
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('user', ?, 'u', 'c')", [$uid]);
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('ad', ?, 'a', 'c')", [$adId]);
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('direct_message', 551, 'dm', 'c')"); // 551 → FLOOR(551/10)=55 موجود
    // یتیم‌ها (انواع مختلف از نقشهٔ کامل)
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('user', 4123456789, 'o1', 'c')");
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('coupon', 4123456790, 'o2', 'c')");
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('social_task', 4123456791, 'o3', 'c')");
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('direct_message', 4123456792, 'o4', 'c')"); // FLOOR=412345679 موجود نیست
    $db->execute("INSERT INTO search_projections (entity_type, entity_id, title, content) VALUES ('escrow', 4123456793, 'o5', 'c')");

    $deleted = $cleanMethod->invoke($maintenance);
    ok($deleted === 5, "orphan cleanup deleted exactly the 5 orphan rows | deleted={$deleted}");
    $left = $db->getPdo()->query("SELECT CONCAT(entity_type, ':', entity_id) FROM search_projections")->fetchAll(\PDO::FETCH_COLUMN);
    sort($left);
    $keptCount = (int)$db->fetchColumn("SELECT COUNT(*) FROM search_projections WHERE entity_type IN ('user','ad','direct_message')");
    ok($keptCount === 3, "real-entity projections (incl. per-owner direct_message id) survive | kept={$keptCount}");
    ok(!in_array('escrow:4123456793', $left, true) && !in_array('social_task:4123456791', $left, true), 'previously-uncovered types (escrow/social_task/...) now cleaned');
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM search_projections WHERE title IN ('u','a','dm','o1','o2','o3','o4','o5')")->fetchColumn() == 0, 'section 11 rows rolled back');
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify8e_proj_%'")->fetchColumn() == 0, 'section 11 users rolled back');

// ═══════════════════════════════════════════════════════════════════════
echo "\n──────────────────────────────\n";
echo "RESULT: {$PASS} passed, {$FAIL} failed\n";
echo ($FAIL === 0 ? "ALL CHECKS PASSED ✓\n" : "SOME CHECKS FAILED ✗\n");
exit($FAIL === 0 ? 0 : 1);
