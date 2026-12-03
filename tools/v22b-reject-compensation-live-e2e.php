<?php

declare(strict_types=1);

/**
 * 🧾 FIX-V22-02 (بچ V22B — گزینهٔ A، تصمیم محصولی کارفرما ۲۰۲۶-۱۱-۰۸) —
 * تست زندهٔ تسویهٔ جبرانی ارسال‌های submitted هنگام رد تسک توسط ادمین.
 *
 * سناریوها روی DB واقعی (chortk) + Redis با سرویس‌های زندهٔ کانتینر:
 *   1) تسک با escrow واقعی (AdSystemManager) + دو submitted + یک in_progress
 *      → rejectTask:
 *        - هر دو submitted «approved + reward_paid=1 + txId + reviewed_by=admin»
 *          و پاداششان از همان escrow پرداخت شد (کیف مجری‌ها) — نه ردِ بی‌پاداش؛
 *        - in_progress منقضی شد (کار ناتمام)؛
 *        - escrow فقط «باقیِ» بودجه را به کارفرما برگرداند (refunded/amount=0)
 *          و locked کارفرما صفر شد؛
 *        - ads → rejected با شمارنده‌های صفر؛ پاسخ settled_* دارد؛
 *        - تکرار رد روی تسک پایانی fail-closed است؛
 *        - TaskCompletedEvent per-submission از outbox منتشر شد (XP/trust).
 *   2) گارد دوبل‌پرداخت per-worker: دو submitted از همان مجری (دادهٔ
 *      ناسالم — درج مستقیم) → فقط قدیمی‌ترین تسویه؛ دیگری «رد تسک توسط
 *      مدیریت»؛ کیف فقط یک پاداش خورد.
 *   3) fail-closed بدون escrow (تسک legacy درج‌شده): rejectTask شکست می‌خورد
 *      و «هیچ چیز» عوض نمی‌شود (rollback کامل: submission همچنان submitted،
 *      تسک همچنان active) — گزینهٔ A بدون پولِ واقعی تسویه نمی‌کند.
 *
 * اجرا: env DB/Redis بالا → php tools/v22b-reject-compensation-live-e2e.php
 */

require_once __DIR__ . '/../bootstrap/app.php';

if (strtolower(str_value(config('app.env', 'local'))) === 'production') {
    fwrite(STDERR, "refusing to run db-test script in production environment\n");
    exit(1);
}

use Core\Container;
use Core\Database;
use App\Services\AdSystemManager;
use App\Services\CustomTask\CustomTaskExecutorService;
use App\Services\CustomTask\AdminCustomTaskService;

$c = Container::getInstance();
$db = $c->make(Database::class);
$manager = $c->make(AdSystemManager::class);
$executor = $c->make(CustomTaskExecutorService::class);
$adminCustom = $c->make(AdminCustomTaskService::class);

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "OK  $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
$scalar = static function (string $sql, array $p = []): mixed {
    global $db;
    $row = $db->fetch($sql, $p);
    return $row === null || $row === false ? null : ($row->v ?? $row);
};

const PRICE = 10000;

try {
    // ── پاک‌سازی seed قبلی (FK موقتاً خاموش؛ scope فقط V22BE2E) ──
    $db->query("SET FOREIGN_KEY_CHECKS=0");
    $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'V22BE2E:%')");
    $db->query("DELETE FROM escrow_transactions WHERE order_type='custom_task_budget' AND order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'V22BE2E:%')");
    $db->query("DELETE FROM disputes WHERE ref_type='custom_task_submission' AND ref_id IN (SELECT id FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'V22BE2E:%'))");
    // outbox_events ستون user_id ندارد — پاک‌سازی بر پایهٔ aggregate_id (رویدادهای تسک + اعلان کاربران seed)
    $db->query("DELETE FROM outbox_events WHERE aggregate_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'V22BE2E:%')");
    $db->query("DELETE FROM outbox_events WHERE aggregate_type='notification' AND aggregate_id IN (SELECT CAST(id AS CHAR) FROM users WHERE email LIKE 'v22be2e-%@test')");
    $db->query("DELETE FROM ads WHERE title LIKE 'V22BE2E:%'");
    foreach (['transactions', 'user_score_events', 'user_score_adjustments', 'user_scores', 'scores', 'audit_trail', 'notifications', 'wallets', 'idempotency_keys'] as $tbl) {
        try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'v22be2e-%@test')"); } catch (\Throwable $t) { /* best-effort */ }
    }
    $db->query("DELETE FROM users WHERE email LIKE 'v22be2e-%@test'");
    $db->query("SET FOREIGN_KEY_CHECKS=1");

    $mkUser = static function (string $tag, int $balance, string $role = 'user') use ($db): int {
        $db->insert(
            "INSERT INTO users (username,email,full_name,status,role,kyc_status,created_at,updated_at) VALUES (?,?,'V22B E2E','active',?,'verified',NOW(),NOW())",
            ['v22be2e_' . strtolower($tag), 'v22be2e-' . strtolower($tag) . '@test', $role]
        );
        $uid = (int)$db->lastInsertId();
        $db->insert(
            "INSERT INTO wallets (user_id,balance_irt,balance_usdt,locked_irt,locked_usdt,created_at,updated_at) VALUES (?,?,0,0,0,NOW(),NOW())",
            [$uid, $balance]
        );
        return $uid;
    };

    $adminId = $mkUser('ADMIN', 0, 'admin');
    $adv = $mkUser('ADV', 1000000);
    $wA = $mkUser('WA', 0);
    $wB = $mkUser('WB', 0);
    $wC = $mkUser('WC', 0);

    // ═══ ۱) سناریوی اصلی: دو submitted + یک in_progress → rejectTask ═══
    $result = $manager->create('custom_task', $adv, [
        'title' => 'V22BE2E: reject compensation',
        'description' => 'تست زندهٔ تسویهٔ جبرانی گزینهٔ A هنگام رد تسک توسط ادمین',
        'link' => 'https://example.com/v22b',
        'task_type' => 'register',
        'proof_type' => 'code',
        'proof_description' => 'کد ثبت‌نام را ارسال کنید',
        'price_per_task' => PRICE,
        'total_count' => 5,
        'daily_limit_per_user' => 5,
        'currency' => 'irt',
        'deadline_hours' => 24,
    ]);
    $task1 = (int)($result['ad_id'] ?? 0);
    $check('task1 ایجاد شد (escrow واقعی)', $task1 > 0, json_encode($result, JSON_UNESCAPED_UNICODE));

    $startAndProve = static function (int $workerId, string $code) use ($executor, $task1): array {
        $start = $executor->startTask($task1, $workerId);
        if (empty($start['success'])) {
            return ['ok' => false, 'msg' => (string)($start['message'] ?? ''), 'sub' => 0];
        }
        $subId = (int)$start['submission_id'];
        $proof = $executor->submitProof($subId, $workerId, [
            'task_execution_id' => $subId,
            'proof_code' => $code,
            'proof_text' => 'کد ثبت‌نام: ' . $code,
        ]);
        return ['ok' => !empty($proof['success']), 'msg' => (string)($proof['message'] ?? ''), 'sub' => $subId];
    };

    $rA = $startAndProve($wA, 'V22BA1');
    $check('WA start+proof (submitted)', $rA['ok'], $rA['msg']);
    $rB = $startAndProve($wB, 'V22BB1');
    $check('WB start+proof (submitted)', $rB['ok'], $rB['msg']);
    $startC = $executor->startTask($task1, $wC);
    $subC = (int)($startC['submission_id'] ?? 0);
    $check('WC start (in_progress بدون مدرک)', !empty($startC['success']), (string)($startC['message'] ?? ''));

    $escrow0 = $db->fetch("SELECT id,amount,status FROM escrow_transactions WHERE order_id=? AND order_type='custom_task_budget' LIMIT 1", [(string)$task1]);
    $totalBudget = (float)($escrow0->amount ?? 0);
    $check('escrow قفل کل بودجه', $totalBudget >= 5 * PRICE, "amount={$totalBudget}");

    $advLockedBefore = (float)($scalar("SELECT locked_irt AS v FROM wallets WHERE user_id=?", [$adv]) ?? -1);
    $check('کارفرما کل بودجه را locked دارد', $advLockedBefore >= 5 * PRICE, "locked={$advLockedBefore}");

    $res = $adminCustom->rejectTask($task1, $adminId, 'تخلف تسک — E2E V22B');
    $check('rejectTask موفق', !empty($res['success']), json_encode($res, JSON_UNESCAPED_UNICODE));
    $check('پاسخ: settled_submissions=2', (int)($res['settled_submissions'] ?? -1) === 2, json_encode($res['settled_submissions'] ?? null));
    // مقایسهٔ decimal خوش‌فرم (bcadd scale 8) نه برابری رشته‌ای خام
    $check('پاسخ: settled_amount=2×PRICE', bccomp((string)($res['settled_amount'] ?? '-1'), (string)(2 * PRICE), 8) === 0, (string)($res['settled_amount'] ?? ''));
    $check('پاسخ: refund_amount>0 (فقط باقی بودجه)', (float)($res['refund_amount'] ?? 0) > 0, (string)($res['refund_amount'] ?? ''));
    $check('پاسخ: پیام شامل تسویه', str_contains((string)($res['message'] ?? ''), 'تسویه'), (string)($res['message'] ?? ''));

    $sA = $db->fetch("SELECT status,reward_paid,reward_transaction_id,reviewed_by FROM custom_task_submissions WHERE id=?", [$rA['sub']]);
    $sB = $db->fetch("SELECT status,reward_paid,reward_transaction_id,reviewed_by FROM custom_task_submissions WHERE id=?", [$rB['sub']]);
    $check('WA submission: approved+paid+tx+reviewed_by=admin',
        ($sA->status ?? '') === 'approved' && (int)($sA->reward_paid ?? 0) === 1
        && !empty($sA->reward_transaction_id) && (int)($sA->reviewed_by ?? 0) === $adminId,
        json_encode($sA, JSON_UNESCAPED_UNICODE));
    $check('WB submission: approved+paid+tx+reviewed_by=admin',
        ($sB->status ?? '') === 'approved' && (int)($sB->reward_paid ?? 0) === 1
        && !empty($sB->reward_transaction_id) && (int)($sB->reviewed_by ?? 0) === $adminId,
        json_encode($sB, JSON_UNESCAPED_UNICODE));

    $sC = $db->fetch("SELECT status FROM custom_task_submissions WHERE id=?", [$subC]);
    $check('WC submission: expired (کار ناتمام)', ($sC->status ?? '') === 'expired', (string)($sC->status ?? ''));

    $walletA = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wA]) ?? -1);
    $walletB = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wB]) ?? -1);
    $check('کیف WA دقیقاً PRICE (پاداش از بودجهٔ تسک)', abs($walletA - PRICE) < 0.001, "wallet={$walletA}");
    $check('کیف WB دقیقاً PRICE', abs($walletB - PRICE) < 0.001, "wallet={$walletB}");

    $escrow1 = $db->fetch("SELECT amount,partial_released,status FROM escrow_transactions WHERE order_id=? AND order_type='custom_task_budget' LIMIT 1", [(string)$task1]);
    $check('escrow: refunded + amount=0 (فقط باقی به کارفرما)', ($escrow1->status ?? '') === 'refunded' && (float)($escrow1->amount ?? -1) === 0.0, json_encode($escrow1));
    $check('escrow: partial_released ≥ 2×PRICE', (float)($escrow1->partial_released ?? 0) >= 2 * PRICE, (string)($escrow1->partial_released ?? ''));

    $advAfter = $db->fetch("SELECT balance_irt,locked_irt FROM wallets WHERE user_id=?", [$adv]);
    $check('کارفرما: locked=0 (همه تعیین تکلیف شد)', (float)($advAfter->locked_irt ?? -1) === 0.0, json_encode($advAfter));

    $ad1 = $db->fetch("SELECT status,pending_count FROM ads WHERE id=?", [$task1]);
    $check('ads: rejected + pending_count=0', ($ad1->status ?? '') === 'rejected' && (int)($ad1->pending_count ?? -1) === 0, json_encode($ad1));

    $repeat = $adminCustom->rejectTask($task1, $adminId, 'دوباره');
    $check('تکرار رد روی تسک پایانی fail-closed', empty($repeat['success']), (string)($repeat['message'] ?? ''));

    // TaskCompletedEvent از outbox (async) — همان الگوی m22-two-executor
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/cli.php') . ' outbox:publish --limit=100 2>&1', $out, $rc);
    $trustA = (int)($scalar("SELECT COUNT(*) AS v FROM score_events WHERE entity_type='user' AND entity_id=? AND reason='task_completed'", [$wA]) ?? 0);
    $trustB = (int)($scalar("SELECT COUNT(*) AS v FROM score_events WHERE entity_type='user' AND entity_id=? AND reason='task_completed'", [$wB]) ?? 0);
    $check('رویداد trust/XP برای WA (per-submission)', $trustA >= 1, "count={$trustA}");
    $check('رویداد trust/XP برای WB', $trustB >= 1, "count={$trustB}");

    // ── هارنس: شبیه‌سازی دستگاه‌های متفاوت ──
    // در CLI همهٔ تراکنش‌ها یک device_fingerprint مشترک می‌گیرند؛ پس از تسویه‌های
    // سناریوی ۱ سه کاربر seed روی همان fingerprint قرار می‌گیرند و گارد sybil
    // (VelocityAndScoreModel::getDeviceSharing، سقف ≥۳ حساب — رفتار درست محصول)
    // برداشت بعدی کارفرما را می‌بندد. هر کاربر seed یک fingerprint یکتا می‌گیرد
    // تا شرایط واقعی (دستگاه جداگانه هر نفر) مدل شود — گارد دست‌نخورده می‌ماند.
    $db->query(
        "UPDATE transactions SET device_fingerprint = CONCAT('v22b-dev-', user_id)
         WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'v22be2e-%@test')"
    );

    // ═══ ۲) گارد دوبل‌پرداخت per-worker (دادهٔ ناسالم — درج مستقیم) ═══
    $result2 = $manager->create('custom_task', $adv, [
        'title' => 'V22BE2E: dup guard',
        'description' => 'دو submitted از همان مجری',
        'link' => 'https://example.com/v22b2',
        'task_type' => 'register',
        'proof_type' => 'code',
        'proof_description' => 'کد ثبت‌نام را ارسال کنید',
        'price_per_task' => PRICE,
        'total_count' => 5,
        'daily_limit_per_user' => 5,
        'currency' => 'irt',
        'deadline_hours' => 24,
    ]);
    $task2 = (int)($result2['ad_id'] ?? 0);
    $check('task2 ایجاد شد', $task2 > 0, json_encode($result2, JSON_UNESCAPED_UNICODE));

    $rA2 = $startAndProve2 = (static function () use ($executor, $task2, $wA): array {
        $start = $executor->startTask($task2, $wA);
        if (empty($start['success'])) { return ['ok' => false, 'msg' => (string)($start['message'] ?? ''), 'sub' => 0]; }
        $subId = (int)$start['submission_id'];
        $proof = $executor->submitProof($subId, $wA, ['task_execution_id' => $subId, 'proof_code' => 'V22BA2', 'proof_text' => 'کد V22BA2']);
        return ['ok' => !empty($proof['success']), 'msg' => (string)($proof['message'] ?? ''), 'sub' => $subId];
    })();
    $check('WA start+proof روی task2', $rA2['ok'], $rA2['msg']);
    $orig = $rA2['sub'];

    // درج مستقیم duplicate (bypass تمام گاردها — شبیه‌سازی دادهٔ ناسالم)
    $cols = [];
    foreach ($db->query("SHOW COLUMNS FROM custom_task_submissions")->fetchAll(\PDO::FETCH_OBJ) as $col) {
        if ($col->Field === 'id') { continue; }
        // ستون‌های GENERATED (مثل proof_file_basename از مایگریشن V22A) قابل درج مستقیم نیستند
        if (isset($col->Extra) && str_contains((string)$col->Extra, 'GENERATED')) { continue; }
        $cols[] = $col->Field;
    }
    $colList = implode(',', $cols);
    $selList = $colList;
    $selList = str_replace('idempotency_key', "CONCAT(COALESCE(idempotency_key,'k'),'-dup') AS idempotency_key", $selList);
    $selList = str_replace('created_at', "NOW() AS created_at", $selList);
    $selList = str_replace('updated_at', "NOW() AS updated_at", $selList);
    $db->query("INSERT INTO custom_task_submissions ({$colList}) SELECT {$selList} FROM custom_task_submissions WHERE id=?", [$orig]);
    $dupId = (int)$db->lastInsertId();
    $check('duplicate submitted درج شد (bypass)', $dupId > 0, "dup={$dupId}");
    if ($dupId > $orig) {
        $db->query("UPDATE custom_task_submissions SET created_at=DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id=?", [$orig]); // قدیمی‌تر بودن اصل قطعی شود
    }

    $walletABefore = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wA]) ?? -1);
    $res2 = $adminCustom->rejectTask($task2, $adminId, 'E2E V22B dup');
    $check('rejectTask task2 موفق', !empty($res2['success']), json_encode($res2, JSON_UNESCAPED_UNICODE));
    $check('settled_submissions=1 (نه ۲)', (int)($res2['settled_submissions'] ?? -1) === 1, json_encode($res2['settled_submissions'] ?? null));

    $origAfter = $db->fetch("SELECT status,reward_paid FROM custom_task_submissions WHERE id=?", [$orig]);
    $dupAfter = $db->fetch("SELECT status,rejection_reason FROM custom_task_submissions WHERE id=?", [$dupId]);
    $check('اصلی (قدیمی‌تر): approved+paid', ($origAfter->status ?? '') === 'approved' && (int)($origAfter->reward_paid ?? 0) === 1, json_encode($origAfter));
    $check('duplicate: rejected با «رد تسک توسط مدیریت»',
        ($dupAfter->status ?? '') === 'rejected' && str_contains((string)($dupAfter->rejection_reason ?? ''), 'رد تسک توسط مدیریت'),
        json_encode($dupAfter, JSON_UNESCAPED_UNICODE));

    $walletAAfter = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wA]) ?? -1);
    $check('کیف WA فقط یک پاداش از task2 (نه دوبل)', abs(($walletAAfter - $walletABefore) - PRICE) < 0.001, "delta=" . ($walletAAfter - $walletABefore));

    // دوباره یکتاسازی fingerprint تراکنش‌های جدیدِ سناریوی ۲ (همان دلیل بالا — برای startTask سناریوی ۳)
    $db->query(
        "UPDATE transactions SET device_fingerprint = CONCAT('v22b-dev-', user_id)
         WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'v22be2e-%@test')"
    );

    // ═══ ۳) fail-closed بدون escrow (تسک legacy) ═══
    $db->insert(
        "INSERT INTO ads (user_id,title,description,type,task_type,proof_type,proof_description,price_per_task,currency,total_budget,remaining_budget,total_count,remaining_count,pending_count,completed_count,status,deadline_hours,created_at,updated_at)
         VALUES (?, 'V22BE2E: no escrow', 'تسک بدون escrow', 'custom_task', 'register', 'code', 'کد', ?, 'irt', 50000, 50000, 5, 5, 0, 0, 'active', 24, NOW(), NOW())",
        [$adv, PRICE]
    );
    $task3 = (int)$db->lastInsertId();
    $start3 = $executor->startTask($task3, $wA);
    $sub3 = (int)($start3['submission_id'] ?? 0);
    $proof3 = $sub3 > 0 ? $executor->submitProof($sub3, $wA, ['task_execution_id' => $sub3, 'proof_code' => 'V22B3', 'proof_text' => 'کد V22B3']) : ['success' => false];
    $check('task3 (بدون escrow): start+proof', !empty($proof3['success']), json_encode($start3) . json_encode($proof3));

    $res3 = $adminCustom->rejectTask($task3, $adminId, 'E2E بدون escrow');
    $check('rejectTask بدون escrow شکست می‌خورد (fail-closed)', empty($res3['success']), (string)($res3['message'] ?? ''));
    $check('پیام شکست شامل escrow', str_contains((string)($res3['message'] ?? ''), 'escrow'), (string)($res3['message'] ?? ''));
    $sub3After = $db->fetch("SELECT status FROM custom_task_submissions WHERE id=?", [$sub3]);
    $ad3After = $db->fetch("SELECT status FROM ads WHERE id=?", [$task3]);
    $check('rollback کامل: submission همچنان submitted', ($sub3After->status ?? '') === 'submitted', (string)($sub3After->status ?? ''));
    $check('rollback کامل: ads همچنان active', ($ad3After->status ?? '') === 'active', (string)($ad3After->status ?? ''));
} catch (\Throwable $e) {
    $fail++;
    echo 'FATAL ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
}

// پاک‌سازی پس از موفقیت کامل: seedها DB مشترک تست را برای سوئیت‌های دیگر
// آلوده نمی‌کنند (مثل CustomTaskApiControllerTest::test_tasks_list... که
// meta.total را با تعداد واقعی ads می‌سنجد). در صورت شکست، داده برای
// دیباگ حفظ می‌شود (اجرای بعدی ابتدا پاک می‌کند).
if ($fail === 0) {
    try {
        $db->query("SET FOREIGN_KEY_CHECKS=0");
        $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'V22BE2E:%')");
        $db->query("DELETE FROM escrow_transactions WHERE order_type='custom_task_budget' AND order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'V22BE2E:%')");
        $db->query("DELETE FROM outbox_events WHERE aggregate_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'V22BE2E:%')");
        $db->query("DELETE FROM ads WHERE title LIKE 'V22BE2E:%'");
        foreach (['transactions', 'user_score_events', 'user_score_adjustments', 'user_scores', 'scores', 'audit_trail', 'notifications', 'wallets', 'idempotency_keys'] as $tbl) {
            try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'v22be2e-%@test')"); } catch (\Throwable $t) { /* best-effort */ }
        }
        $db->query("DELETE FROM outbox_events WHERE aggregate_type='notification' AND aggregate_id IN (SELECT CAST(id AS CHAR) FROM users WHERE email LIKE 'v22be2e-%@test')");
        $db->query("DELETE FROM users WHERE email LIKE 'v22be2e-%@test'");
        $db->query("SET FOREIGN_KEY_CHECKS=1");
        echo "seed cleanup: done\n";
    } catch (\Throwable $t) {
        echo 'seed cleanup failed: ' . $t->getMessage() . "\n";
    }
} else {
    echo "seed data kept for debugging (title LIKE 'V22BE2E:%')\n";
}

echo "\n==== V22B live E2E: {$pass} OK / {$fail} FAIL ====\n";
exit($fail === 0 ? 0 : 1);
