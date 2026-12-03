<?php

declare(strict_types=1);

/**
 * 🧾 FIX-N22-01/FIX-N22-02 (بازبینی ۲۲ — بچ N22FIX) — تست زندهٔ دو اصلاح:
 *
 * N22-01 (فیلتر کیفی تسویهٔ جبرانی مسیر تقلب — rejectTask با fraudReported=true):
 *   1) تسک متقلب با escrow واقعی + مجری مشکوک (fraud_score=85) + مجری سالم با
 *      دستگاه‌های متمایز → فقط مجری سالم تسویه؛ مجری مشکوک با دلیل «فیلتر کیفی»
 *      رد؛ escrow فقط باقی بودجه را به کارفرما برگرداند؛ پاسخ fraud_filtered_*.
 *   2) مزرعهٔ دو-حسابی (همان IP + همان اثر انگشت روی همان تسک) → هیچ تسویه‌ای؛
 *      هر دو با دلیل روشن رد؛ پول قفل‌شده به کارفرما مسترد (نه پرداخت مزرعه).
 *   3) رگرسیون زنده: ردِ مستقیم ادمین (بدون fraudReported) حتی برای کاربر
 *      بسیار مشکوک بدون فیلتر تسویه می‌کند — قرارداد گزینهٔ A بچ V22B.
 *
 * N22-02 (دید/راه بازگشت ردیف‌های پارک‌شدهٔ sweep):
 *   4) ارسالِ submitted با auto_approve_attempts=10: در صفحهٔ پارک (مدل) دیده
 *      می‌شود؛ از کوئری sweep حذف است؛ reset آن را برمی‌گرداند؛ دور بعدی sweep
 *      واقعی آن را تأیید و پرداخت می‌کند (حلقهٔ کامل راه بازگشت).
 *
 * اجرا: env DB/Redis بالا → php tools/n22fix-fraud-filter-and-parked-live-e2e.php
 */

require_once __DIR__ . '/../bootstrap/app.php';

if (strtolower(str_value(config('app.env', 'local'))) === 'production') {
    fwrite(STDERR, "refusing to run db-test script in production environment\n");
    exit(1);
}

use Core\Container;
use Core\Database;
use App\Models\CustomTaskSubmissionModel;
use App\Services\AdSystemManager;
use App\Services\CustomTask\CustomTaskExecutorService;
use App\Services\CustomTask\AdminCustomTaskService;
use App\Jobs\CustomTask\CronSubmissionsJob;

$c = Container::getInstance();
$db = $c->make(Database::class);
$manager = $c->make(AdSystemManager::class);
$executor = $c->make(CustomTaskExecutorService::class);
$adminCustom = $c->make(AdminCustomTaskService::class);
$subModel = $c->make(CustomTaskSubmissionModel::class);
$cronJob = $c->make(CronSubmissionsJob::class);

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

// پاک‌سازی seedهای N22E2E (همان بلوک ابتدای اسکریپت — در پایان هم اجرا می‌شود
// تا سوئیت‌های بعدی روی DB تمیز اجرا شوند؛ الگوی tools/v22b-purge-live-seeds)
$cleanup = static function () use ($db): void {
    $db->query("SET FOREIGN_KEY_CHECKS=0");
    $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'N22E2E:%')");
    $db->query("DELETE FROM escrow_transactions WHERE order_type='custom_task_budget' AND order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'N22E2E:%')");
    $db->query("DELETE FROM outbox_events WHERE aggregate_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'N22E2E:%')");
    $db->query("DELETE FROM outbox_events WHERE aggregate_type='notification' AND aggregate_id IN (SELECT CAST(id AS CHAR) FROM users WHERE email LIKE 'n22e2e-%@test')");
    $db->query("DELETE FROM ads WHERE title LIKE 'N22E2E:%'");
    foreach (['transactions', 'user_score_events', 'user_score_adjustments', 'user_scores', 'scores', 'audit_trail', 'notifications', 'wallets', 'idempotency_keys'] as $tbl) {
        try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'n22e2e-%@test')"); } catch (\Throwable $t) { /* best-effort */ }
    }
    $db->query("DELETE FROM users WHERE email LIKE 'n22e2e-%@test'");
    $db->query("SET FOREIGN_KEY_CHECKS=1");
};

try {
    // ── پاک‌سازی seed قبلی (FK موقتاً خاموش؛ scope فقط N22E2E) ──
    $db->query("SET FOREIGN_KEY_CHECKS=0");
    $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'N22E2E:%')");
    $db->query("DELETE FROM escrow_transactions WHERE order_type='custom_task_budget' AND order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'N22E2E:%')");
    $db->query("DELETE FROM outbox_events WHERE aggregate_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'N22E2E:%')");
    $db->query("DELETE FROM outbox_events WHERE aggregate_type='notification' AND aggregate_id IN (SELECT CAST(id AS CHAR) FROM users WHERE email LIKE 'n22e2e-%@test')");
    $db->query("DELETE FROM ads WHERE title LIKE 'N22E2E:%'");
    foreach (['transactions', 'user_score_events', 'user_score_adjustments', 'user_scores', 'scores', 'audit_trail', 'notifications', 'wallets', 'idempotency_keys'] as $tbl) {
        try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'n22e2e-%@test')"); } catch (\Throwable $t) { /* best-effort */ }
    }
    $db->query("DELETE FROM users WHERE email LIKE 'n22e2e-%@test'");
    $db->query("SET FOREIGN_KEY_CHECKS=1");

    $mkUser = static function (string $tag, int $balance, string $role = 'user') use ($db): int {
        $db->insert(
            "INSERT INTO users (username,email,full_name,status,role,kyc_status,created_at,updated_at) VALUES (?,?,'N22 E2E','active',?,'verified',NOW(),NOW())",
            ['n22e2e_' . strtolower($tag), 'n22e2e-' . strtolower($tag) . '@test', $role]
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

    $mkTask = static function (string $title, int $autoApproveHours = 0, ?int $advertiser = null) use ($manager, $adv): int {
        $result = $manager->create('custom_task', $advertiser ?? $adv, [
            'title' => $title,
            'description' => 'تست زندهٔ بچ N22FIX — فیلتر کیفی مسیر تقلب و ردیف‌های پارک‌شدهٔ sweep',
            'link' => 'https://example.com/n22fix',
            'task_type' => 'register',
            'proof_type' => 'code',
            'proof_description' => 'کد ثبت‌نام را ارسال کنید',
            'price_per_task' => PRICE,
            'total_count' => 5,
            'daily_limit_per_user' => 5,
            'currency' => 'irt',
            'deadline_hours' => 24,
        ]);
        if (!empty($autoApproveHours)) {
            db()->table('ads')->where('id', '=', (int)($result['ad_id'] ?? 0))->update(['auto_approve_hours' => $autoApproveHours]);
        }
        return (int)($result['ad_id'] ?? 0);
    };

    $startAndProve = static function (int $taskId, int $workerId, string $code) use ($executor): array {
        $start = $executor->startTask($taskId, $workerId);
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

    // در CLI همه‌جا IP=0.0.0.0 و اثر انگشت md5('Unknown') است (PLACEHOLDER — بدون
    // سیگنال). دستگاه‌های متمایز/مشترک با درج مستقیم شبیه‌سازی می‌شوند — همان
    // الگوی هارنس V22B برای transactions.
    $setDevice = static function (array $subIds, ?string $ip, ?string $fp) use ($db): void {
        foreach ($subIds as $sid) {
            $db->query("UPDATE custom_task_submissions SET worker_ip = ?, worker_fingerprint = ? WHERE id = ?", [$ip, $fp, (int)$sid]);
        }
    };

    // ═══ ۱) مسیر تقلب: مجری مشکوک فیلتر، مجری سالم تسویه ═══
    $wSus = $mkUser('WSUS', 0);
    $wOk = $mkUser('WOK', 0);
    $db->query("UPDATE users SET fraud_score = 85 WHERE id = ?", [$wSus]);
    $check('seed: fraud_score مجری مشکوک = 85', (int)($scalar("SELECT fraud_score AS v FROM users WHERE id=?", [$wSus]) ?? -1) === 85);

    $task1 = $mkTask('N22E2E: fraud filter');
    $check('task1 ایجاد شد (escrow واقعی)', $task1 > 0, "id={$task1}");
    $rSus = $startAndProve($task1, $wSus, 'N22SUS1');
    $rOk = $startAndProve($task1, $wOk, 'N22OK1');
    $check('مجری مشکوک start+proof', $rSus['ok'], $rSus['msg']);
    $check('مجری سالم start+proof', $rOk['ok'], $rOk['msg']);
    $setDevice([$rSus['sub']], '10.30.0.1', 'fp-n22-sus');
    $setDevice([$rOk['sub']], '10.30.0.2', 'fp-n22-ok');

    $res1 = $adminCustom->rejectTask($task1, $adminId, 'گزارش شده به دلیل تقلب', true);
    $check('S1: rejectTask مسیر تقلب موفق', !empty($res1['success']), json_encode($res1, JSON_UNESCAPED_UNICODE));
    $check('S1: فقط مجری سالم تسویه (settled=1)', (int)($res1['settled_submissions'] ?? -1) === 1, json_encode($res1['settled_submissions'] ?? null));
    $check('S1: یک ارسال در فیلتر کیفی', (int)($res1['fraud_filtered_submissions'] ?? -1) === 1, json_encode($res1['fraud_filtered_submissions'] ?? null));
    $check('S1: id فیلترشده = ارسال مجری مشکوک', ($res1['fraud_filtered_submission_ids'] ?? [0]) === [$rSus['sub']], json_encode($res1['fraud_filtered_submission_ids'] ?? null));
    $check('S1: پیام شامل «فیلتر کیفی»', str_contains((string)($res1['message'] ?? ''), 'فیلتر کیفی'), (string)($res1['message'] ?? ''));
    $check('S1: پیام شامل «تقلب»', str_contains((string)($res1['message'] ?? ''), 'تقلب'), (string)($res1['message'] ?? ''));

    $rowSus = $db->fetch("SELECT status,reward_paid,rejection_reason,reviewed_by FROM custom_task_submissions WHERE id=?", [$rSus['sub']]);
    $check('S1: ارسال مجری مشکوک rejected + بی‌پاداش + دلیل فیلتر',
        ($rowSus->status ?? '') === 'rejected'
        && (int)($rowSus->reward_paid ?? 1) === 0
        && str_contains((string)($rowSus->rejection_reason ?? ''), 'فیلتر کیفی')
        && (int)($rowSus->reviewed_by ?? 0) === $adminId,
        json_encode($rowSus, JSON_UNESCAPED_UNICODE));
    $rowOk = $db->fetch("SELECT status,reward_paid,reward_transaction_id FROM custom_task_submissions WHERE id=?", [$rOk['sub']]);
    $check('S1: ارسال مجری سالم approved + paid + tx',
        ($rowOk->status ?? '') === 'approved' && (int)($rowOk->reward_paid ?? 0) === 1 && !empty($rowOk->reward_transaction_id),
        json_encode($rowOk, JSON_UNESCAPED_UNICODE));

    $walletSus = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wSus]) ?? -1);
    $walletOk = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wOk]) ?? -1);
    $check('S1: کیف مجری مشکوک صفر (پرداخت نشد)', $walletSus === 0.0, "wallet={$walletSus}");
    $check('S1: کیف مجری سالم = PRICE', abs($walletOk - PRICE) < 0.001, "wallet={$walletOk}");

    $esc1 = $db->fetch("SELECT amount,status,partial_released FROM escrow_transactions WHERE order_id=? AND order_type='custom_task_budget' LIMIT 1", [(string)$task1]);
    $check('S1: escrow refunded + amount=0 (باقی به کارفرما)', ($esc1->status ?? '') === 'refunded' && (float)($esc1->amount ?? -1) === 0.0, json_encode($esc1));
    $check('S1: escrow partial_released ≥ PRICE', (float)($esc1->partial_released ?? 0) >= PRICE, (string)($esc1->partial_released ?? ''));

    // ═══ ۲) مزرعهٔ دو-حسابی: هم‌دستسی دستگاه ⇒ هیچ تسویه‌ای ═══
    $wD = $mkUser('WD', 0);
    $wE = $mkUser('WE', 0);
    $task2 = $mkTask('N22E2E: device collusion');
    $check('task2 ایجاد شد', $task2 > 0, "id={$task2}");
    $rD = $startAndProve($task2, $wD, 'N22D1');
    $rE = $startAndProve($task2, $wE, 'N22E1');
    $check('WD start+proof', $rD['ok'], $rD['msg']);
    $check('WE start+proof', $rE['ok'], $rE['msg']);
    // هر دو از یک دستگاه (همان IP + همان اثر انگشت) — الگوی مزرعهٔ چند-حسابی
    $setDevice([$rD['sub'], $rE['sub']], '10.40.0.7', 'fp-n22-farm');

    $res2 = $adminCustom->rejectTask($task2, $adminId, 'گزارش شده به دلیل تقلب', true);
    $check('S2: rejectTask موفق', !empty($res2['success']), json_encode($res2, JSON_UNESCAPED_UNICODE));
    $check('S2: هیچ تسویه‌ای (settled=0)', (int)($res2['settled_submissions'] ?? -1) === 0, json_encode($res2['settled_submissions'] ?? null));
    $check('S2: هر دو ارسال در فیلتر (fraud_filtered=2)', (int)($res2['fraud_filtered_submissions'] ?? -1) === 2, json_encode($res2['fraud_filtered_submissions'] ?? null));
    $check('S2: پیام «هیچ تسویه‌ای»', str_contains((string)($res2['message'] ?? ''), 'هیچ تسویه‌ای'), (string)($res2['message'] ?? ''));

    $farmReasons = $db->fetchAll("SELECT rejection_reason FROM custom_task_submissions WHERE id IN (?,?)", [$rD['sub'], $rE['sub']]);
    $farmAllFlagged = true;
    foreach ((array)$farmReasons as $fr) {
        if (!str_contains((string)($fr->rejection_reason ?? ''), 'فیلتر کیفی')) { $farmAllFlagged = false; }
    }
    $check('S2: هر دو با دلیل «فیلتر کیفی» رد شدند', $farmAllFlagged, json_encode($farmReasons, JSON_UNESCAPED_UNICODE));
    $walletD = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wD]) ?? -1);
    $walletE = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wE]) ?? -1);
    $check('S2: کیف هر دو مزرعه‌باز صفر', $walletD === 0.0 && $walletE === 0.0, "D={$walletD} E={$walletE}");
    $esc2 = $db->fetch("SELECT amount,status FROM escrow_transactions WHERE order_id=? AND order_type='custom_task_budget' LIMIT 1", [(string)$task2]);
    $check('S2: escrow refunded (پول قفل نمی‌ماند)', ($esc2->status ?? '') === 'refunded', json_encode($esc2));

    // ═══ ۳) رگرسیون: رد مستقیم ادمین بدون فیلتر (گزینهٔ A دست‌نخورده) ═══
    $wF = $mkUser('WF', 0);
    $db->query("UPDATE users SET fraud_score = 95 WHERE id = ?", [$wF]);
    $task3 = $mkTask('N22E2E: default path');
    $check('task3 ایجاد شد', $task3 > 0, "id={$task3}");
    $rF = $startAndProve($task3, $wF, 'N22F1');
    $check('WF start+proof', $rF['ok'], $rF['msg']);
    $setDevice([$rF['sub']], '10.50.0.3', 'fp-n22-f');

    $res3 = $adminCustom->rejectTask($task3, $adminId, 'تخلف تسک — رد مستقیم');
    $check('S3: رد مستقیم موفق', !empty($res3['success']), json_encode($res3, JSON_UNESCAPED_UNICODE));
    $check('S3: مجری مشکوک هم تسویه شد (settled=1 — گزینهٔ A)', (int)($res3['settled_submissions'] ?? -1) === 1, json_encode($res3['settled_submissions'] ?? null));
    $check('S3: کلیدهای فیلتر در پاسخ نیست', !array_key_exists('fraud_filtered_submissions', $res3), json_encode(array_keys($res3)));
    $walletF = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wF]) ?? -1);
    $check('S3: کیف WF = PRICE (پرداخت شد)', abs($walletF - PRICE) < 0.001, "wallet={$walletF}");

    // ═══ ۴) N22-02: ردیف پارک‌شده — دید، حذف از sweep، بازگشت، تأیید واقعی ═══
    // کارفرمای جدا: گارد velocity کمیت‌های مالی، چهارمین کمیت پیاپیِ همان کارفرما را می‌بندد (رفتار درست محصول)
    $adv2 = $mkUser('ADV2', 1000000);
    $wG = $mkUser('WG', 0);
    $task4 = $mkTask('N22E2E: parked row', 1, $adv2); // auto_approve_hours اختصاصی = ۱ ساعت
    $check('task4 ایجاد شد (auto_approve_hours=1)', $task4 > 0, "id={$task4}");
    $rG = $startAndProve($task4, $wG, 'N22G1');
    $check('WG start+proof', $rG['ok'], $rG['msg']);
    // شبیه‌سازی ۱۰ شکست متوالی sweep + قدیمی‌بودن ارسال
    $db->query("UPDATE custom_task_submissions SET auto_approve_attempts = 10, submitted_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = ?", [$rG['sub']]);

    $parkedRows = $subModel->submission_getParkedForAutoApprove(100, 0);
    $parkedIds = array_map(static fn($r): int => (int)$r->id, (array)$parkedRows);
    $check('S4: ردیف پارک‌شده در فهرست دیده می‌شود', in_array((int)$rG['sub'], $parkedIds, true), json_encode($parkedIds));
    $check('S4: شمارش پارک‌شده‌ها ≥ 1', $subModel->submission_countParkedForAutoApprove() >= 1, 'count=0');
    $parkedRow = null;
    foreach ((array)$parkedRows as $pr) {
        if ((int)$pr->id === (int)$rG['sub']) { $parkedRow = $pr; }
    }
    $check('S4: اطلاعات داوری همراه ردیف (عنوان تسک + مجری)',
        $parkedRow !== null && !empty($parkedRow->task_title) && (int)($parkedRow->worker_id ?? 0) === $wG,
        json_encode($parkedRow, JSON_UNESCAPED_UNICODE));

    $sweepIds = array_map(static fn($r): int => (int)$r->id, (array)$subModel->getOldSubmissionsForAutoApproval(48));
    $check('S4: ردیف پارک‌شده از sweep حذف است', !in_array((int)$rG['sub'], $sweepIds, true), json_encode($sweepIds));

    $check('S4: بازنشانی CAS موفق', $subModel->submission_resetAutoApproveAttempts((int)$rG['sub']) === true, 'reset=false');
    $check('S4: شمارنده صفر شد', (int)($scalar("SELECT auto_approve_attempts AS v FROM custom_task_submissions WHERE id=?", [$rG['sub']]) ?? -1) === 0, 'attempts!=0');

    $sweepIdsAfter = array_map(static fn($r): int => (int)$r->id, (array)$subModel->getOldSubmissionsForAutoApproval(48));
    $check('S4: ردیف به صف sweep برگشت', in_array((int)$rG['sub'], $sweepIdsAfter, true), json_encode($sweepIdsAfter));
    $parkedIdsAfter = array_map(static fn($r): int => (int)$r->id, (array)$subModel->submission_getParkedForAutoApprove(100, 0));
    $check('S4: ردیف دیگر «پارک‌شده» نیست', !in_array((int)$rG['sub'], $parkedIdsAfter, true), json_encode($parkedIdsAfter));

    // دور بعدی sweep واقعی: ردیف تأیید و پرداخت می‌شود (حلقهٔ کامل راه بازگشت)
    $approvedCount = $cronJob->autoApproveOldSubmissions();
    $rowG = $db->fetch("SELECT status,reward_paid,reward_transaction_id,auto_approved_at FROM custom_task_submissions WHERE id=?", [$rG['sub']]);
    $check('S4: sweep واقعی ردیف بازگردانده‌شده را تأیید کرد',
        ($rowG->status ?? '') === 'approved' && (int)($rowG->reward_paid ?? 0) === 1 && !empty($rowG->reward_transaction_id) && !empty($rowG->auto_approved_at),
        json_encode($rowG, JSON_UNESCAPED_UNICODE));
    $walletG = (float)($scalar("SELECT balance_irt AS v FROM wallets WHERE user_id=?", [$wG]) ?? -1);
    $check('S4: کیف WG = PRICE (پرداخت از escrow)', abs($walletG - PRICE) < 0.001, "wallet={$walletG}");
    $check('S4: sweep دست‌کم یک تأیید داشت', $approvedCount >= 1, "approved={$approvedCount}");

    // ═══ جمع‌بندی ═══
    echo "\n==== N22FIX live E2E: PASS={$pass} FAIL={$fail} ====\n";
    // پاک‌سازی نهایی seedها (شواهد در لاگ ذخیره شد) — DB برای سوئیت‌های بعدی تمیز می‌ماند
    $cleanup();
    echo "==== seedهای N22E2E پاک شدند ====\n";
    exit($fail === 0 ? 0 : 1);
} catch (\Throwable $e) {
    echo "EXCEPTION: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    exit(1);
}
