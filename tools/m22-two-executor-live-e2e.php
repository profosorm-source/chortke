<?php

declare(strict_types=1);

/**
 * 🧾 FIX-M22-CLOSE — تست دومجریهٔ زنده (توصیهٔ فصل ۶ گزارش بخش ۲۲):
 * «موارد T22-03 و T22-07 بر پایهٔ خواندن کد استخراج شده‌اند و با تست
 *  دو‌مجری/دو‌ارسال باید تأیید شوند.»
 *
 * سناریو روی DB واقعی (chortk) با سرویس‌های زندهٔ کانتینر:
 *   A) دو مجری مستقل (T22-03): A و B هر دو start→proof→approve می‌شوند؛
 *      هر دو پاداش می‌گیرند و هر دو رویداد امتیازی trust (source=task_completed)
 *      می‌گیرند — قبلاً کلید idempotency فقط taskId بود و مجری دوم skip می‌شد.
 *   B) بستن دوبل‌پرداخت (T22-07):
 *      - C: start→proof→reject → تأییدِ همان ارسالِ ردشده بلاک؛
 *      - C: شروع مجدد → proof → approve → دقیقاً یک پرداخت (نه دو)؛
 *      - D: start→proof→reject → اختلاف باز → شروع مجدد تا بسته‌شدن اختلاف ممنوع.
 *   C) ناوردایی پول: جمع اعتبار مجری‌ها == ۳×پاداش؛ escrow partial_released ≥ همان؛
 *      هر ارسال تأییدشده دقیقاً یک reward_transaction_id دارد.
 *
 * اجرا: env DB (root@chortk) + Redis بالا →
 *   /home/z/tools/php tools/m22-two-executor-live-e2e.php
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
use App\Services\CustomTask\CustomTaskModerationService;
use App\Services\Shared\DisputeService;

$c = Container::getInstance();
$db = $c->make(Database::class);
$manager = $c->make(AdSystemManager::class);
$executor = $c->make(CustomTaskExecutorService::class);
$moderation = $c->make(CustomTaskModerationService::class);
$dispute = $c->make(DisputeService::class);

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "OK  $name\n"; }
    else { $fail++; echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};

const PRICE = 10000;

try {
    // ── پاک‌سازی seed قبلی (کاربران E2E قبلی تراکنش/اسکرو دارند → FK را موقتاً خاموش می‌کنیم؛ scope فقط ردیف‌های m22e2e است) ──
    $db->query("SET FOREIGN_KEY_CHECKS=0");
    $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'M22E2E:%')");
    $db->query("DELETE FROM escrow_transactions WHERE order_type IN ('custom_task_budget','ad_creation_custom_task') AND (order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'M22E2E:%') OR order_id IN (SELECT id FROM saga_executions WHERE saga_name='ad_creation_custom_task'))");
    $db->query("DELETE FROM disputes WHERE ref_type='custom_task_submission' AND ref_id IN (SELECT id FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'M22E2E:%'))");
    $db->query("DELETE FROM ads WHERE title LIKE 'M22E2E:%'");
    foreach (['transactions','user_score_events','user_score_adjustments','user_scores','scores','audit_trail','outbox_events','notifications','wallets','idempotency_keys'] as $tbl) {
        try {
            $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'm22e2e-%@test')");
        } catch (\Throwable $t) {
            // جدول ممکن است وجود نداشته باشد یا ستون user_id نداشته باشد — best-effort
        }
    }
    $db->query("DELETE FROM saga_executions WHERE saga_name='ad_creation_custom_task' AND id IN (SELECT order_id FROM escrow_transactions WHERE 1=0)"); // no-op for typing clarity
    $db->query("DELETE FROM users WHERE email LIKE 'm22e2e-%@test'");
    $db->query("SET FOREIGN_KEY_CHECKS=1");

    $mkUser = static function (string $tag, int $balance) use ($db): int {
        $db->insert(
            "INSERT INTO users (username,email,full_name,status,role,kyc_status,created_at,updated_at) VALUES (?,?,'M22 E2E','active','user','verified',NOW(),NOW())",
            ['m22e2e_' . strtolower($tag), 'm22e2e-' . strtolower($tag) . '@test']
        );
        $uid = (int)$db->lastInsertId();
        $db->insert(
            "INSERT INTO wallets (user_id,balance_irt,balance_usdt,locked_irt,locked_usdt,created_at,updated_at) VALUES (?,?,0,0,0,NOW(),NOW())",
            [$uid, $balance]
        );
        return $uid;
    };

    $advertiserId = $mkUser('ADV', 1000000);
    $wA = $mkUser('WA', 0);
    $wB = $mkUser('WB', 0);
    $wC = $mkUser('WC', 0);
    $wD = $mkUser('WD', 0);

    // ── ساخت تسک از مسیر زندهٔ AdSystemManager (escrow واقعی) ──
    $result = $manager->create('custom_task', $advertiserId, [
        'title' => 'M22E2E: two-executor money flow',
        'description' => 'تست دومجریهٔ زندهٔ بستن بخش ۲۲',
        'link' => 'https://example.com/m22e2e',
        'task_type' => 'register', // allowlist آداپتر: register (نه signup)
        'proof_type' => 'code',
        'proof_description' => 'کد ثبت‌نام را ارسال کنید',
        'price_per_task' => PRICE,
        'total_count' => 4,
        'daily_limit_per_user' => 4, // بدون این، پیش‌فرض آداپتر = ۱ است و شروع مجدد C (T22-07) ممکن نمی‌شود
        'currency' => 'irt',
        'deadline_hours' => 24,
    ]);
    $adId = (int)($result['ad_id'] ?? 0);
    $check('AdSystemManager::create task+escrow', $adId > 0, json_encode($result, JSON_UNESCAPED_UNICODE));

    $escrow0 = $db->fetch("SELECT id,amount,status FROM escrow_transactions WHERE order_id=? AND order_type='custom_task_budget' LIMIT 1", [(string)$adId]);
    $check('escrow custom_task_budget created', $escrow0 !== null && $escrow0 !== false, 'order_id=' . $adId);

    $startAndProve = static function (int $workerId, string $code) use ($executor, $db, $adId): array {
        $start = $executor->startTask($adId, $workerId);
        if (empty($start['success'])) {
            return ['ok' => false, 'stage' => 'start', 'msg' => (string)($start['message'] ?? ''), 'sub' => 0];
        }
        $subId = (int)$start['submission_id'];
        $proof = $executor->submitProof($subId, $workerId, [
            'task_execution_id' => $subId,
            'proof_code' => $code,
            'proof_text' => 'کد ثبت‌نام: ' . $code, // متن کوتاه داوطلبانه — D2-edge
        ]);
        return ['ok' => !empty($proof['success']), 'stage' => 'proof', 'msg' => (string)($proof['message'] ?? ''), 'sub' => $subId];
    };

    // ══ A) دو مجری مستقل — T22-03 ══
    $rA = $startAndProve($wA, 'M22A1');
    $check('worker A start+proof', $rA['ok'], $rA['msg']);
    $rB = $startAndProve($wB, 'M22B1');
    $check('worker B start+proof (هم‌زمان با A — همان تسک)', $rB['ok'], $rB['msg']);

    $appA = $moderation->reviewSubmission($rA['sub'], $advertiserId, 'approve');
    $check('approve A', !empty($appA['success']), (string)($appA['message'] ?? ''));
    $appB = $moderation->reviewSubmission($rB['sub'], $advertiserId, 'approve');
    $check('approve B (مجری دوم — قبلاً idempotent_skip)', !empty($appB['success']), (string)($appB['message'] ?? ''));

    $walletA = (float)($db->fetch("SELECT balance_irt FROM wallets WHERE user_id=?", [$wA])->balance_irt ?? -1);
    $walletB = (float)($db->fetch("SELECT balance_irt FROM wallets WHERE user_id=?", [$wB])->balance_irt ?? -1);
    $check('A paid exactly ' . PRICE, abs($walletA - PRICE) < 0.001, "wallet={$walletA}");
    $check('B paid exactly ' . PRICE, abs($walletB - PRICE) < 0.001, "wallet={$walletB}");

    // رویداد TaskCompleted از مسیر outbox (async — همان الگوی کرون تولیدِ
    // outbox_publish_interval) انتشار می‌یابد؛ مثل تولید پردازشش می‌کنیم.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/cli.php') . ' outbox:publish --limit=100 2>&1', $outboxOut, $outboxRc);
    $check('outbox:publish اجرا شد (exit=0)', $outboxRc === 0, 'rc=' . $outboxRc);

    $trustA = (int)$db->fetch("SELECT COUNT(*) AS c FROM score_events WHERE entity_type='user' AND entity_id=? AND reason='task_completed'", [$wA])->c;
    $trustB = (int)$db->fetch("SELECT COUNT(*) AS c FROM score_events WHERE entity_type='user' AND entity_id=? AND reason='task_completed'", [$wB])->c;
    $check('T22-03: A got trust event (per-submission key)', $trustA >= 1, "count={$trustA}");
    $check('T22-03: B got trust event too (کلید قدیمی فقط taskId بود)', $trustB >= 1, "count={$trustB}");

    // ══ B) بستن دوبل‌پرداخت — T22-07 ══
    $rC1 = $startAndProve($wC, 'M22C1');
    $check('worker C start+proof (نوبت اول)', $rC1['ok'], $rC1['msg']);
    $rejC = $moderation->reviewSubmission($rC1['sub'], $advertiserId, 'reject', 'مدرک ناقص — E2E');
    $check('reject C#1', !empty($rejC['success']), (string)($rejC['message'] ?? ''));

    $reApproveRejected = $moderation->reviewSubmission($rC1['sub'], $advertiserId, 'approve');
    $check('تأیید ارسالِ ردشده بلاک است (گارد وضعیت)', empty($reApproveRejected['success']), (string)($reApproveRejected['message'] ?? ''));

    $rC2 = $startAndProve($wC, 'M22C2');
    $check('C شروع مجدد پس از رد (بدون اختلاف باز) مجاز است', $rC2['ok'], $rC2['msg']);
    $appC = $moderation->reviewSubmission($rC2['sub'], $advertiserId, 'approve');
    $check('approve C#2', !empty($appC['success']), (string)($appC['message'] ?? ''));

    $walletC = (float)($db->fetch("SELECT balance_irt FROM wallets WHERE user_id=?", [$wC])->balance_irt ?? -1);
    $check('T22-07: C دقیقاً یک بار پرداخت شد (نه دو بار)', abs($walletC - PRICE) < 0.001, "wallet={$walletC}");

    $paidRows = (int)$db->fetch(
        "SELECT COUNT(*) AS c FROM custom_task_submissions WHERE task_id=? AND reward_paid=1", [$adId]
    )->c;
    $check('دقیقاً ۳ ارسال reward_paid=1 (A+B+C)', $paidRows === 3, "count={$paidRows}");

    // D: رد + اختلاف باز → شروع مجدد ممنوع
    $rD1 = $startAndProve($wD, 'M22D1');
    $check('worker D start+proof', $rD1['ok'], $rD1['msg']);
    $rejD = $moderation->reviewSubmission($rD1['sub'], $advertiserId, 'reject', 'ردهٔ E2E برای تست اختلاف');
    $check('reject D', !empty($rejD['success']), (string)($rejD['message'] ?? ''));

    $dis = $dispute->openCustomTaskDispute($rD1['sub'], $wD, $advertiserId, 'اعتراض به رد — E2E');
    $check('D اختلاف باز کرد (مسیر اعتراض مجاز است)', !empty($dis['success']), (string)($dis['message'] ?? ''));

    $rD2 = $executor->startTask($adId, $wD);
    $check('T22-07: شروع مجدد D با اختلاف باز بلاک است', empty($rD2['success']), (string)($rD2['message'] ?? ''));

    // ══ C) ناوردایی پول ══
    $adAfter = $db->fetch("SELECT completed_count,pending_count,total_count,status FROM ads WHERE id=?", [$adId]);
    $check('completed_count=3', (int)$adAfter->completed_count === 3, 'completed=' . $adAfter->completed_count);

    $escrowAfter = $db->fetch("SELECT amount,partial_released,status FROM escrow_transactions WHERE order_id=? AND order_type='custom_task_budget' LIMIT 1", [(string)$adId]);
    $released = (float)($escrowAfter->partial_released ?? 0);
    $check('escrow partial_released >= 3×پاداش', $released >= 3 * PRICE, "released={$released}");

    $noTx = (int)$db->fetch(
        "SELECT COUNT(*) AS c FROM custom_task_submissions WHERE task_id=? AND reward_paid=1 AND (reward_transaction_id IS NULL OR reward_transaction_id='')", [$adId]
    )->c;
    $check('هر ۳ ارسال تأییدشده reward_transaction_id دارند', $noTx === 0, "missing={$noTx}");

    $walletD = (float)($db->fetch("SELECT balance_irt FROM wallets WHERE user_id=?", [$wD])->balance_irt ?? -1);
    $check('D (ردشده + اختلاف باز) پرداختی نگرفته', abs($walletD) < 0.001, "wallet={$walletD}");

    // تکرار تأیید A (idempotency پاداش)
    $againA = $moderation->reviewSubmission($rA['sub'], $advertiserId, 'approve');
    $check('تأیید مجدد ارسالِ تأییدشده بلاک است', empty($againA['success']), (string)($againA['message'] ?? ''));
    $walletA2 = (float)($db->fetch("SELECT balance_irt FROM wallets WHERE user_id=?", [$wA])->balance_irt ?? -1);
    $check('A پس از تأیید مجدد همچنان ' . PRICE . ' (بدون دوبل‌پرداخت)', abs($walletA2 - PRICE) < 0.001, "wallet={$walletA2}");
} catch (\Throwable $e) {
    $fail++;
    echo 'FATAL ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
}

echo "\n==== M22 two-executor live E2E: {$pass} OK / {$fail} FAIL ====\n";
exit($fail === 0 ? 0 : 1);
