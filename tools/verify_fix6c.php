<?php
/**
 * FIX 6-c verification (H-12 / H-13 / H-15)
 * -----------------------------------------
 * H-12: SocialTaskService::resumeUserAd (owner path) must NOT be able to
 *       self-activate a pending_review campaign (admin-approval bypass).
 * H-13: AdSystemManager::toggleAdStatus (AdsController::toggleStatus route)
 *       must NOT be able to activate/toggle a campaign awaiting review.
 * H-15: AdminCustomTaskService::forceRejectSubmissionByAdmin on an APPROVED
 *       submission must reverse the paid reward (worker -> advertiser) and
 *       decrement completed_count inside the same DB transaction.
 *
 * Everything runs against the LIVE database inside outer transactions that
 * are rolled back at the end (only the standalone positive-control for H-12
 * writes and cleans up after itself).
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

$container = Container::getInstance();
$db = $container->make(Database::class);

$pass = 0;
$fail = 0;
$cleanupAdIds = [];

function check(bool $cond, string $label, string $extra = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  {$label}\n";
    } else {
        $fail++;
        echo "FAIL  {$label}" . ($extra !== '' ? " — {$extra}" : '') . "\n";
    }
}

/** Insert a synthetic ads row and return its id (caller manages tx/cleanup). */
function insertAd(Database $db, array $overrides = []): int
{
    $row = array_merge([
        'user_id' => 2,
        'title' => 'VERIFY-6C synthetic campaign',
        'description' => 'verify_fix6c',
        'type' => 'social_task',
        'status' => 'pending_review',
        'is_active' => 1,
        'currency' => 'irt',
        'price_per_task' => '1000',
        'total_budget' => '3000',
        'remaining_budget' => '3000',
        'total_count' => 3,
        'remaining_count' => 3,
        'pending_count' => 0,
        'completed_count' => 0,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ], $overrides);
    $cols = array_keys($row);
    $sql = 'INSERT INTO ads (`' . implode('`,`', $cols) . '`) VALUES (' . rtrim(str_repeat('?,', count($cols)), ',') . ')';
    $db->execute($sql, array_values($row));
    return (int)$db->fetchColumn('SELECT LAST_INSERT_ID()');
}

$walletBalance = function (int $userId) use ($db): string {
    $v = $db->fetch('SELECT balance_irt FROM wallets WHERE user_id = ?', [$userId]);
    return is_object($v) ? (string)($v->balance_irt ?? '0') : '0';
};

// ─── Bootstrap services ──────────────────────────────────────────────────────
$socialSvc = $container->make(\App\Services\SocialTask\SocialTaskService::class);
$adManager = $container->make(\App\Services\AdSystemManager::class);
$adminTaskSvc = $container->make(\App\Services\CustomTask\AdminCustomTaskService::class);
$wallets = $container->make(\App\Contracts\WalletServiceInterface::class); // same singleton injected into AdminCustomTaskService

// Two distinct live users for the H-15 wallet legs (seed DB has users 1..5)
$users = $db->fetchAll('SELECT id FROM users ORDER BY id ASC LIMIT 2');
$advertiserId = (int)($users[0]->id ?? 1);
$workerId = (int)($users[1]->id ?? 2);
if ($advertiserId === $workerId) {
    $workerId = $advertiserId + 1;
}
echo "H-15 legs: advertiser=#{$advertiserId} worker=#{$workerId}\n";

// ═════════════════════════════════════════════════════════════════════════════
// H-12 — SocialTaskService (owner path must never reach 'approve')
// ═════════════════════════════════════════════════════════════════════════════
$db->beginTransaction();
try {
    $ownerId = $workerId;
    $adId = insertAd($db, ['user_id' => $ownerId, 'type' => 'social_task', 'status' => 'pending_review', 'is_active' => 1]);

    // 1. owner resume on pending_review → blocked
    $r = $socialSvc->resumeUserAd($ownerId, $adId);
    check(($r['success'] ?? true) === false && str_contains((string)($r['message'] ?? ''), 'تأیید مدیریت'),
        'H-12: resumeUserAd on pending_review is blocked', json_encode($r, JSON_UNESCAPED_UNICODE));

    // status must be untouched
    $st = (string)$db->fetchColumn('SELECT status FROM ads WHERE id = ?', [$adId]);
    check($st === 'pending_review', 'H-12: pending_review status untouched after blocked resume', "status={$st}");

    // 2. owner resume on a review-gated variant ('pending') → blocked
    $db->execute('UPDATE ads SET status = ? WHERE id = ?', ['pending', $adId]);
    $r = $socialSvc->toggleAdStatus($ownerId, $adId, 'active');
    check(($r['success'] ?? true) === false, 'H-12: owner toggle→active on pending is blocked', json_encode($r, JSON_UNESCAPED_UNICODE));

    // 3. owner resume on already-live ('approved') ad must not re-approve either
    $db->execute('UPDATE ads SET status = ? WHERE id = ?', ['approved', $adId]);
    $r = $socialSvc->toggleAdStatus($ownerId, $adId, 'active');
    check(($r['success'] ?? true) === false, 'H-12: owner toggle→active on approved does not re-approve', json_encode($r, JSON_UNESCAPED_UNICODE));

    // 4. admin path still approves pending_review campaigns (reviewed_by = real admin id)
    $db->execute('UPDATE ads SET status = ? WHERE id = ?', ['pending_review', $adId]);
    $fakeAdminId = 424242;
    $r = $socialSvc->adminChangeAdStatus($fakeAdminId, $adId, 'active');
    $reviewedBy = (int)$db->fetchColumn('SELECT COALESCE(reviewed_by, 0) FROM ads WHERE id = ?', [$adId]);
    $st = (string)$db->fetchColumn('SELECT status FROM ads WHERE id = ?', [$adId]);
    check(($r['success'] ?? false) === true && $reviewedBy === $fakeAdminId && $st === 'active',
        'H-12: admin approval path still works (reviewed_by=admin)', json_encode(['r' => $r, 'reviewed_by' => $reviewedBy, 'status' => $st], JSON_UNESCAPED_UNICODE));

    // 5. owner cancel of own pending_review campaign still allowed (no budget left → pure status close)
    $db->execute('UPDATE ads SET status = ?, reviewed_by = NULL, remaining_budget = 0 WHERE id = ?', ['pending_review', $adId]);
    $r = $socialSvc->cancelUserAd($ownerId, $adId);
    check(($r['success'] ?? false) === true, 'H-12: owner cancel still allowed', json_encode($r, JSON_UNESCAPED_UNICODE));
} finally {
    $db->rollback();
}

// 6. positive control (standalone, cleaned up): legit resume of PAUSED campaign
try {
    $adId = insertAd($db, ['user_id' => $workerId, 'type' => 'social_task', 'status' => 'paused', 'is_active' => 0]);
    $cleanupAdIds[] = $adId;
    $r = $socialSvc->resumeUserAd($workerId, $adId);
    $st = (string)$db->fetchColumn('SELECT status FROM ads WHERE id = ?', [$adId]);
    $rev = (int)$db->fetchColumn('SELECT COALESCE(reviewed_by, 0) FROM ads WHERE id = ?', [$adId]);
    check(($r['success'] ?? false) === true && $st === 'active',
        'H-12: legit resume of PAUSED campaign still works', json_encode(['r' => $r, 'status' => $st], JSON_UNESCAPED_UNICODE));
    check($rev === 0, 'H-12: resume does not stamp reviewed_by (owner id never recorded as reviewer)', "reviewed_by={$rev}");
} finally {
    foreach ($cleanupAdIds as $id) {
        $db->execute('DELETE FROM ads WHERE id = ?', [$id]);
    }
}

// ═════════════════════════════════════════════════════════════════════════════
// H-13 — AdSystemManager::toggleAdStatus (owner toggle route)
// ═════════════════════════════════════════════════════════════════════════════
$db->beginTransaction();
try {
    $ownerId = $workerId;

    // 1. pending_review + is_active=1 → blocked
    $adId = insertAd($db, ['user_id' => $ownerId, 'type' => 'banner', 'status' => 'pending_review', 'is_active' => 1]);
    $r = $adManager->toggleAdStatus($adId, $ownerId);
    check(($r['success'] ?? true) === false && str_contains((string)($r['message'] ?? ''), 'بررسی/تأیید مدیریت'),
        'H-13: toggle on pending_review (is_active=1) is blocked', json_encode($r, JSON_UNESCAPED_UNICODE));

    // 2. the actual exploit: pending_review + is_active=0 (previous "pause" half-toggle) → blocked
    $db->execute('UPDATE ads SET is_active = 0 WHERE id = ?', [$adId]);
    $r = $adManager->toggleAdStatus($adId, $ownerId);
    $st = (string)$db->fetchColumn('SELECT status FROM ads WHERE id = ?', [$adId]);
    check(($r['success'] ?? true) === false && $st === 'pending_review',
        'H-13: double-toggle exploit on pending_review (is_active=0) is blocked', json_encode(['r' => $r, 'status' => $st], JSON_UNESCAPED_UNICODE));

    // 3. other review-gated / non-live states → blocked
    foreach (['pending' => 0, 'draft' => 1, 'rejected' => 1, 'exhausted' => 1] as $status => $active) {
        $db->execute('UPDATE ads SET status = ?, is_active = ? WHERE id = ?', [$status, $active, $adId]);
        $r = $adManager->toggleAdStatus($adId, $ownerId);
        check(($r['success'] ?? true) === false, "H-13: toggle on '{$status}' is blocked", json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    // 4. positive: paused → resumed
    $db->execute('UPDATE ads SET status = ?, is_active = 0 WHERE id = ?', ['paused', $adId]);
    $r = $adManager->toggleAdStatus($adId, $ownerId);
    $row = $db->fetch('SELECT status, is_active FROM ads WHERE id = ?', [$adId]);
    check(($r['success'] ?? false) === true && $row->status === 'active' && (int)$row->is_active === 1,
        'H-13: paused campaign can still be resumed by owner', json_encode(['r' => $r, 'row' => $row], JSON_UNESCAPED_UNICODE));

    // 5. positive: active → paused
    $r = $adManager->toggleAdStatus($adId, $ownerId);
    $row = $db->fetch('SELECT status, is_active FROM ads WHERE id = ?', [$adId]);
    check(($r['success'] ?? false) === true && $row->status === 'paused' && (int)$row->is_active === 0,
        'H-13: active campaign can still be paused by owner', json_encode(['r' => $r, 'row' => $row], JSON_UNESCAPED_UNICODE));

    // 6. positive: approved (live) → paused
    $db->execute('UPDATE ads SET status = ?, is_active = 1 WHERE id = ?', ['approved', $adId]);
    $r = $adManager->toggleAdStatus($adId, $ownerId);
    check(($r['success'] ?? false) === true, 'H-13: approved (live) campaign can be paused by owner', json_encode($r, JSON_UNESCAPED_UNICODE));

    // 7. other user cannot toggle someone else's campaign
    $db->execute('UPDATE ads SET status = ?, is_active = 0 WHERE id = ?', ['paused', $adId]);
    $r = $adManager->toggleAdStatus($adId, $advertiserId === $ownerId ? $advertiserId + 5 : $advertiserId);
    check(($r['success'] ?? true) === false, 'H-13: non-owner cannot toggle', json_encode($r, JSON_UNESCAPED_UNICODE));
} finally {
    $db->rollback();
}

// ═════════════════════════════════════════════════════════════════════════════
// H-15 — forceRejectSubmissionByAdmin on APPROVED submission reverses money
// ═════════════════════════════════════════════════════════════════════════════
$makeApprovedSubmission = function (int $advertiserId, int $workerId, string $reward) use ($db): array {
    $adId = insertAd($db, [
        'user_id' => $advertiserId,
        'type' => 'custom_task',
        'status' => 'active',
        'is_active' => 1,
        'price_per_task' => $reward,
        'total_budget' => '3000',
        'remaining_budget' => '2000',
        'total_count' => 3,
        'remaining_count' => 2,
        'pending_count' => 0,
        'completed_count' => 1,
        'currency' => 'irt',
        'site_commission_percent' => '10',
    ]);
    $db->execute(
        'INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, reward_paid, submitted_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW(), NOW())',
        [$adId, $workerId, 'approved', $reward, 'irt']
    );
    $subId = (int)$db->fetchColumn('SELECT LAST_INSERT_ID()');
    return [$adId, $subId];
};

$db->beginTransaction();
try {
    // wallets exist (rolled back afterwards)
    $wallets->getOrCreateWallet($advertiserId);
    $wallets->getOrCreateWallet($workerId);
    // synthetic top-up so the clawback can succeed (all inside the rolled-back tx)
    $db->execute('UPDATE wallets SET balance_irt = balance_irt + 5000 WHERE user_id = ?', [$workerId]);

    [$adId, $subId] = $makeApprovedSubmission($advertiserId, $workerId, '1000');

    $workerBefore = $walletBalance($workerId);
    $advertiserBefore = $walletBalance($advertiserId);

    $r = $adminTaskSvc->forceRejectSubmissionByAdmin($subId, 424242, 'verify 6-c');
    check(($r['ok'] ?? false) === true && str_contains((string)($r['message'] ?? ''), 'برگشت داده شد'),
        'H-15: force-reject of APPROVED submission succeeds with reversal message', json_encode($r, JSON_UNESCAPED_UNICODE));

    $workerAfter = $walletBalance($workerId);
    $advertiserAfter = $walletBalance($advertiserId);
    check(bccomp(bcsub($workerBefore, $workerAfter, 8), '1000', 8) === 0,
        'H-15: reward clawed back from worker wallet (−1000)', "before={$workerBefore} after={$workerAfter}");
    check(bccomp(bcsub($advertiserAfter, $advertiserBefore, 8), '1000', 8) === 0,
        'H-15: reward returned to advertiser wallet (+1000)', "before={$advertiserBefore} after={$advertiserAfter}");

    $sub = $db->fetch('SELECT status, reward_paid, reviewed_by FROM custom_task_submissions WHERE id = ?', [$subId]);
    check($sub !== null && $sub->status === 'rejected' && (int)$sub->reward_paid === 0 && (int)$sub->reviewed_by === 424242,
        'H-15: submission flipped to rejected, reward_paid=0, reviewed_by=admin', json_encode($sub, JSON_UNESCAPED_UNICODE));

    $task = $db->fetch('SELECT completed_count, remaining_budget, status FROM ads WHERE id = ?', [$adId]);
    check($task !== null && (int)$task->completed_count === 0 && $task->status === 'active' && bccomp((string)$task->remaining_budget, '2000', 8) === 0,
        'H-15: completed_count decremented (1→0), budget bookkeeping untouched, status active', json_encode($task, JSON_UNESCAPED_UNICODE));

    // wallet ledger rows for the two legs exist
    $legs = (int)$db->fetchColumn(
        "SELECT COUNT(*) FROM transactions WHERE ref_id = ? AND ref_type = 'custom_task_submission' AND type IN ('custom_task_reward_clawback','custom_task_reward_reversal')",
        [$subId]
    );
    check($legs === 2, 'H-15: both wallet legs recorded (clawback + reversal)', "legs={$legs}");
} finally {
    $db->rollback();
}

// fail-closed: worker without enough balance → rejection refused, nothing changed
$db->beginTransaction();
try {
    $wallets->getOrCreateWallet($advertiserId);
    $wallets->getOrCreateWallet($workerId);
    $db->execute('UPDATE wallets SET balance_irt = 0 WHERE user_id = ?', [$workerId]);

    [$adId, $subId] = $makeApprovedSubmission($advertiserId, $workerId, '1000');
    $subBefore = $db->fetch('SELECT status, reward_paid FROM custom_task_submissions WHERE id = ?', [$subId]);
    $taskBefore = (int)$db->fetchColumn('SELECT completed_count FROM ads WHERE id = ?', [$adId]);

    $r = $adminTaskSvc->forceRejectSubmissionByAdmin($subId, 424242, 'verify 6-c fail-closed');
    check(($r['ok'] ?? true) === false && str_contains((string)($r['message'] ?? ''), 'خطا در رد درخواست'),
        'H-15: reversal impossible (insufficient worker balance) → clear failure', json_encode($r, JSON_UNESCAPED_UNICODE));

    $subAfter = $db->fetch('SELECT status, reward_paid FROM custom_task_submissions WHERE id = ?', [$subId]);
    $taskAfter = (int)$db->fetchColumn('SELECT completed_count FROM ads WHERE id = ?', [$adId]);
    check($subAfter->status === $subBefore->status && (int)$subAfter->reward_paid === (int)$subBefore->reward_paid && $taskAfter === $taskBefore,
        'H-15: fail-closed rollback left submission/task untouched', json_encode(['before' => $subBefore, 'after' => $subAfter], JSON_UNESCAPED_UNICODE));
} finally {
    $db->rollback();
}

// regression: force-reject of a plain 'submitted' submission still works (no wallet movement)
$db->beginTransaction();
try {
    $wallets->getOrCreateWallet($advertiserId);
    $wallets->getOrCreateWallet($workerId);
    $adId = insertAd($db, [
        'user_id' => $advertiserId, 'type' => 'custom_task', 'status' => 'active', 'is_active' => 1,
        'price_per_task' => '1000', 'total_budget' => '3000', 'remaining_budget' => '3000',
        'total_count' => 3, 'remaining_count' => 3, 'pending_count' => 1, 'completed_count' => 0,
        'currency' => 'irt', 'site_commission_percent' => '10',
    ]);
    $db->execute(
        'INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, reward_paid, submitted_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 0, NOW(), NOW(), NOW())',
        [$adId, $workerId, 'submitted', '1000', 'irt']
    );
    $subId = (int)$db->fetchColumn('SELECT LAST_INSERT_ID()');

    $workerBefore = $walletBalance($workerId);
    $advertiserBefore = $walletBalance($advertiserId);

    $r = $adminTaskSvc->forceRejectSubmissionByAdmin($subId, 424242, 'verify 6-c submitted');
    $pendingAfter = (int)$db->fetchColumn('SELECT pending_count FROM ads WHERE id = ?', [$adId]);
    check(($r['ok'] ?? false) === true && $pendingAfter === 0,
        'H-15: force-reject of submitted submission unchanged (pending_count decremented)', json_encode(['r' => $r, 'pending' => $pendingAfter], JSON_UNESCAPED_UNICODE));

    $workerAfter = $walletBalance($workerId);
    $advertiserAfter = $walletBalance($advertiserId);
    check(bccomp(bcsub($workerBefore, $workerAfter, 8), '0', 8) === 0 && bccomp(bcsub($advertiserAfter, $advertiserBefore, 8), '0', 8) === 0,
        'H-15: no wallet movement for non-paid submission');
} finally {
    $db->rollback();
}

echo "\n==============================\n";
echo "TOTAL: " . ($pass + $fail) . " | PASS: {$pass} | FAIL: {$fail}\n";
exit($fail === 0 ? 0 : 1);
