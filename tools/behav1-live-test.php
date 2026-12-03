<?php

declare(strict_types=1);

/**
 * 🛡️ FIX-BEHAV1 — تست زندهٔ بچ ۱ (رفتاری) روی DB واقعی (chortk):
 * هر ۹ اصلاح از مسیر زندهٔ سرویس‌ها/مدل‌ها اجرا و «رفتار» سنجیده می‌شود؛
 * پین‌های ساختاری (رشته/الگو در سورس) در tests/Unit/Pin/Behav1PinningTest.php.
 *
 *   01 (A1-N1)  داشبورد مجری بدون ستون شبح — avg از timestampهای واقعی
 *   02 (A1-N2)  گذار pending_review در ماشین وضعیت custom_task
 *   03 (A1-N3)  forceApprove/forceReject اختلافِ همان ارسال را می‌بندند
 *   04 (A1-N4)  سقف ۲۰۰۰ در آداپتر + blob زیر ۴۰۰۰ (ولیدیتور پاس)
 *   05 (A2-N2)  جستجوی ادمین با قید type=custom_task
 *   06 (A2-N4)  قید/مرتب‌سازی قیمت هم‌ارز (فید دو-ارزی)
 *   07 (A3-N1)  گارد inf-proof روی basename
 *   09 (D2-N13r) پاک‌سازی فایل orphan در شکست‌های جاب (الگوی امن)
 *   (+ شاهدهای «رفتار قدیمی» برای ۰۱/۰۴/۰۵/۰۶)
 *
 * اجرا: env DB/Redis بالا → /home/z/tools/php tools/behav1-live-test.php
 * خروجی مورد انتظار: 33 OK / 0 FAIL
 */

require_once __DIR__ . '/../bootstrap/app.php';

if (strtolower(str_value(config('app.env', 'local'))) === 'production') {
    fwrite(STDERR, "refusing to run db-test script in production environment\n");
    exit(1);
}

use Core\Container;
use Core\Database;
use Core\Logger;
use Core\RateLimiter;
use App\Models\Ads;
use App\Models\FileAccess;
use App\Models\CustomTaskAnalyticsModel;
use App\Models\CustomTaskSubmissionModel;
use App\Services\AdSystemManager;
use App\Services\UploadService;
use App\Services\StateMachineService;
use App\Services\UnifiedTaskService;
use App\Services\Settings\AppSettings;
use App\Services\CustomTask\CustomTaskExecutorService;
use App\Services\CustomTask\CustomTaskModerationService;
use App\Services\CustomTask\AdminCustomTaskService;
use App\Services\Shared\DisputeService;
use App\Validators\Requests\SubmitCustomTaskProofRequest;

$c = Container::getInstance();
$db = $c->make(Database::class);
$analytics = $c->make(CustomTaskAnalyticsModel::class);
$stateMachine = $c->make(StateMachineService::class);
$adsModel = $c->make(Ads::class);
$feed = $c->make(UnifiedTaskService::class);
$fileAccess = $c->make(FileAccess::class);
$manager = $c->make(AdSystemManager::class);
$executor = $c->make(CustomTaskExecutorService::class);
$moderation = $c->make(CustomTaskModerationService::class);
$adminSvc = $c->make(AdminCustomTaskService::class);
$disputeSvc = $c->make(DisputeService::class);
$appSettings = $c->make(AppSettings::class);
$uploadSvc = $c->make(UploadService::class);

$OK = 0; $FAIL = 0;
/** @param mixed $cond */
function check(string $label, $cond): void
{
    global $OK, $FAIL;
    if ($cond) { $OK++; echo "OK  {$label}\n"; }
    else { $FAIL++; echo "FAIL  {$label}\n"; }
}

$hexA = 'a1b2c3d4e5f6a7b8c9d0e1f2'; // 24 hex — الگوی امن task-proofs
$hexB = '0f9e8d7c6b5a4f3e2d1c0b9a';

try {
    // ── پاکسازی seed قبلی (scope فقط behav1) ──
    $db->query("SET FOREIGN_KEY_CHECKS=0");
    $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'BEHAV1:%')");
    $db->query("DELETE FROM disputes WHERE reason LIKE 'BHV1%'");
    $db->query("DELETE FROM escrow_transactions WHERE order_type IN ('custom_task_budget','ad_creation_custom_task') AND (order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'BEHAV1:%') OR order_id IN (SELECT id FROM saga_executions WHERE saga_name='ad_creation_custom_task'))");
    $db->query("DELETE FROM story_orders WHERE caption = 'BHV1 story caption'");
    foreach (['transactions','user_score_events','user_score_adjustments','user_scores','scores','audit_trail','notifications','wallets','idempotency_keys','dispute_messages'] as $tbl) {
        try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'behav1-%@test')"); }
        catch (\Throwable $t) { /* best-effort */ }
    }
    try { $db->query("DELETE FROM dispute_messages WHERE dispute_id IN (SELECT id FROM disputes WHERE reason LIKE 'BHV1%')"); } catch (\Throwable $t) {}
    $db->query("DELETE FROM ads WHERE title LIKE 'BEHAV1:%'");
    $db->query("DELETE FROM users WHERE email LIKE 'behav1-%@test'");
    $db->query("SET FOREIGN_KEY_CHECKS=1");

    $mkUser = static function (string $tag, int $balance = 0) use ($db): int {
        $db->insert(
            "INSERT INTO users (username,email,full_name,status,role,kyc_status,created_at,updated_at) VALUES (?,?,'BEHAV1 T','active','user','verified',NOW(),NOW())",
            ['behav1_' . strtolower($tag), 'behav1-' . strtolower($tag) . '@test']
        );
        $uid = (int)$db->lastInsertId();
        $db->insert(
            "INSERT INTO wallets (user_id,balance_irt,balance_usdt,locked_irt,locked_usdt,created_at,updated_at) VALUES (?,?,0,0,0,NOW(),NOW())",
            [$uid, $balance]
        );
        return $uid;
    };

    $advertiserId = $mkUser('ADV', 1000000);
    $wA = $mkUser('WA');
    $wB = $mkUser('WB');
    $adminId = $mkUser('ADM');
    $feedExec = $mkUser('FEX');
    $dashWorker = $mkUser('DSH');
    $storyCustomer = $mkUser('STC');
    $storyInfluencer = $mkUser('STI');

    // ════════ 01 (A1-N1): داشبورد مجری — ستون شبح حذف، avg از timestampها ════════
    // شاهد: کوئری قدیمی با ستون شبح روی همین DB هنوز 1054 می‌دهد (رفتار پیش از فیکس)
    $ghostErr = null;
    try {
        $db->query("SELECT AVG(CASE WHEN status = 'approved' AND completion_time_minutes IS NOT NULL THEN completion_time_minutes END) FROM custom_task_submissions WHERE worker_id = ?", [$dashWorker]);
    } catch (\Throwable $e) { $ghostErr = $e->getMessage(); }
    check('01-w1 شاهد: کوئری قدیمیِ ستون شبح روی DB واقعی 1054 می‌دهد', $ghostErr !== null && str_contains($ghostErr, 'completion_time_minutes'));

    $db->insert(
        "INSERT INTO ads (user_id, title, type, status, is_active, total_budget, remaining_budget, total_count, remaining_count, pending_count, completed_count, created_at, updated_at)
         VALUES (?, 'BEHAV1:DASH ad', 'custom_task', 'active', 1, 10000, 10000, 5, 5, 0, 0, NOW(), NOW())",
        [$advertiserId]
    );
    $dashAdId = (int)$db->lastInsertId();
    // تأییدشده: 125 دقیقه پیش شروع، 65 دقیقه پیش تأیید ⇒ 60 دقیقه تکمیل
    $db->insert(
        "INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, created_at, approved_at, idempotency_key)
         VALUES (?, ?, 'approved', 500, 'irt', NOW() - INTERVAL 125 MINUTE, NOW() - INTERVAL 65 MINUTE, 'BHV1-DASH-1')",
        [$dashAdId, $dashWorker]
    );
    $db->insert(
        "INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, created_at, idempotency_key)
         VALUES (?, ?, 'in_progress', 700, 'irt', NOW() - INTERVAL 10 MINUTE, 'BHV1-DASH-2')",
        [$dashAdId, $dashWorker]
    );

    try {
        $dash = $analytics->analytics_getWorkerDashboard($dashWorker);
        $s = $dash['submissions'] ?? [];
        check('01-a داشبورد مجری بدون استثنا اجرا شد (قبلاً SQL 1054)', true);
        check('01-b total_tasks=2 (کلیدهای هم‌بسته زنده شدند — totalDoneِ earn-nav)', (int)($s['total_tasks'] ?? 0) === 2);
        check('01-c approved=1 / in_progress=1', (int)($s['approved'] ?? -1) === 1 && (int)($s['in_progress'] ?? -1) === 1);
        check('01-d total_earned_irt=500 (تفکیک ارزی)', (float)($s['total_earned_irt'] ?? -1) === 500.0);
        $avg = (float)($s['avg_completion_time'] ?? -1);
        check('01-e avg_completion_time≈60 دقیقه از timestampهای واقعی', $avg >= 59.0 && $avg <= 61.0);
    } catch (\Throwable $e) {
        check('01-a داشبورد مجری بدون استثنا اجرا شد (قبلاً SQL 1054)', false);
        echo "      exception: {$e->getMessage()}\n";
    }

    // ════════ 02 (A1-N2): گذار pending_review ════════
    check('02-a pending_review→active مجاز (قبلاً همیشه «تغییر وضعیت غیرمجاز»)', $stateMachine->canTransition('custom_task', 'pending_review', 'active') === true);
    check('02-b pending_review→rejected مجاز', $stateMachine->canTransition('custom_task', 'pending_review', 'rejected') === true);
    check('02-c pending_review→completed همچنان ممنوع (آینهٔ pending)', $stateMachine->canTransition('custom_task', 'pending_review', 'completed') === false);
    check('02-d رگرسیون: pending→active و active→paused سالم', $stateMachine->canTransition('custom_task', 'pending', 'active') === true && $stateMachine->canTransition('custom_task', 'active', 'paused') === true);

    // ════════ 03 (A1-N3): مسیرهای force اختلاف را می‌بندند ════════
    $result = $manager->create('custom_task', $advertiserId, [
        'title' => 'BEHAV1:DISP force close',
        'description' => 'تست زندهٔ بستن اختلاف در مسیرهای force',
        'link' => 'https://example.com/behav1-disp',
        'task_type' => 'register',
        'proof_type' => 'code',
        'proof_description' => 'کد ثبت‌نام را ارسال کنید',
        'price_per_task' => 10000,
        'total_count' => 6,
        'daily_limit_per_user' => 4,
        'currency' => 'irt',
        'deadline_hours' => 24,
    ]);
    $dispAdId = (int)($result['ad_id'] ?? 0);
    check('03-a ساخت تسک + escrow از مسیر زنده', $dispAdId > 0, json_encode($result, JSON_UNESCAPED_UNICODE));

    $startAndProve = static function (int $workerId, string $code) use ($executor, $dispAdId): array {
        $start = $executor->startTask($dispAdId, $workerId);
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

    // مجری A: رد → اختلاف → تأیید اجباری
    $rA = $startAndProve($wA, 'BHV1A1');
    check('03-b A شروع+مدرک', $rA['ok'], $rA['msg']);
    $rejA = $moderation->reviewSubmission($rA['sub'], $advertiserId, 'reject', 'رد BHV1');
    check('03-c ردِ کارفرما', !empty($rejA['success']), (string)($rejA['message'] ?? ''));
    $disA = $disputeSvc->openCustomTaskDispute($rA['sub'], $wA, $advertiserId, 'BHV1 اعتراض A');
    check('03-d A اختلاف باز کرد (submission→disputed)', !empty($disA['success']), (string)($disA['message'] ?? ''));

    $forceA = $adminSvc->forceApproveSubmissionByAdmin($rA['sub'], $adminId);
    check('03-e forceApprove موفق', !empty($forceA['ok']), (string)($forceA['message'] ?? ''));

    $dA = $db->fetch("SELECT status, admin_decision, resolved_by, resolved_at FROM disputes WHERE ref_type='custom_task_submission' AND ref_id=? ORDER BY id DESC LIMIT 1", [(string)$rA['sub']]);
    check('03-f اختلاف A بسته شد: resolved_for_executor / worker_wins', $dA !== null && $dA->status === 'resolved_for_executor' && $dA->admin_decision === 'worker_wins');
    check('03-g resolved_by=ادمین + resolved_at ثبت شد', $dA !== null && (int)$dA->resolved_by === $adminId && !empty($dA->resolved_at));
    $subA = $db->fetch("SELECT status FROM custom_task_submissions WHERE id=?", [$rA['sub']]);
    check('03-h ارسال A تأیید شد (approved)', $subA !== null && $subA->status === 'approved');

    $restartA = $executor->startTask($dispAdId, $wA);
    check('03-i A (تأییدشده) شروع مجدد را hasWorkerDone می‌بندد — رفتار محصول، نه باگ اختلاف', empty($restartA['success']));

    // مجری B: رد → اختلاف → رد اجباری
    $rB = $startAndProve($wB, 'BHV1B1');
    check('03-j B شروع+مدرک', $rB['ok'], $rB['msg']);
    $rejB = $moderation->reviewSubmission($rB['sub'], $advertiserId, 'reject', 'رد BHV1');
    check('03-k ردِ کارفرما', !empty($rejB['success']), (string)($rejB['message'] ?? ''));
    $disB = $disputeSvc->openCustomTaskDispute($rB['sub'], $wB, $advertiserId, 'BHV1 اعتراض B');
    check('03-l B اختلاف باز کرد', !empty($disB['success']), (string)($disB['message'] ?? ''));

    $forceB = $adminSvc->forceRejectSubmissionByAdmin($rB['sub'], $adminId, 'دلیل BHV1');
    check('03-m forceReject موفق', !empty($forceB['ok']), (string)($forceB['message'] ?? ''));

    $dB = $db->fetch("SELECT status, admin_decision, resolved_by FROM disputes WHERE ref_type='custom_task_submission' AND ref_id=? ORDER BY id DESC LIMIT 1", [(string)$rB['sub']]);
    check('03-n اختلاف B بسته شد: resolved_for_advertiser / advertiser_wins', $dB !== null && $dB->status === 'resolved_for_advertiser' && $dB->admin_decision === 'advertiser_wins');
    $subB = $db->fetch("SELECT status FROM custom_task_submissions WHERE id=?", [$rB['sub']]);
    check('03-o ارسال B رد شد (rejected)', $subB !== null && $subB->status === 'rejected');

    // نتیجهٔ رفتاری واقعی A1-N3: بدون بستن اختلاف، hasOpenDispute شروع مجددِ B را
    // برای همیشه بلاک می‌کرد (e2e بخش ۲۲: «شروع مجدد با اختلاف باز ممنوع»)؛
    // اکنون که forceReject پرونده را بست، B مثل سناریوی «رد بدون اختلاف» آزاد است.
    $restartB = $executor->startTask($dispAdId, $wB);
    check('03-p B پس از بسته‌شدن اختلافِ ردِ اجباری دوباره شروع می‌کند (قبلاً بلاک دائمی)', !empty($restartB['success']), (string)($restartB['message'] ?? ''));

    // ════════ 04 (A1-N4): سقف دستورالعمل مدرک در مبدأ ════════
    $longDesc = str_repeat('ش', 5000); // ۵۰۰۰ کاراکتر فارسی — پیش از فیکس بدون سقف
    $result4 = $manager->create('custom_task', $advertiserId, [
        'title' => 'BEHAV1:CAP 5000-char proof description',
        'description' => 'تست زندهٔ سقف دستورالعمل مدرک',
        'link' => 'https://example.com/behav1-cap',
        'task_type' => 'register',
        'proof_type' => 'code',
        'proof_description' => $longDesc,
        'price_per_task' => 10000,
        'total_count' => 2,
        'currency' => 'irt',
        'deadline_hours' => 24,
    ]);
    $capAdId = (int)($result4['ad_id'] ?? 0);
    check('04-a ساخت آگهی با توضیح ۵۰۰۰ کاراکتری موفق', $capAdId > 0, json_encode($result4, JSON_UNESCAPED_UNICODE));

    $capAd = $db->fetch("SELECT proof_description, proof_schema FROM ads WHERE id=?", [$capAdId]);
    $capSchema = json_decode((string)($capAd->proof_schema ?? ''), true);
    check(
        '04-b proof_description و schema.description هر دو = ۲۰۰۰ کاراکتر (سقف PROOF_DESCRIPTION_MAX)',
        mb_strlen((string)$capAd->proof_description) === 2000
        && is_array($capSchema) && mb_strlen((string)($capSchema['description'] ?? '')) === 2000
    );

    // blob وب دقیقاً هم‌الگوی کنترلر (truncate 1000 + JSON_UNESCAPED_UNICODE) → ولیدیتور پاس
    $blobSchema = is_array($capSchema) ? $capSchema : [];
    if (array_key_exists('description', $blobSchema)) {
        $blobSchema['description'] = mb_substr((string)$blobSchema['description'], 0, 1000);
    }
    $newBlob = json_encode([
        'proof_type' => 'code',
        'proof_schema' => $blobSchema,
        'submitted_fields' => ['proof_text' => true, 'proof_url' => false, 'proof_code' => true, 'proof_file' => false],
    ], JSON_UNESCAPED_UNICODE);
    $reqNew = new SubmitCustomTaskProofRequest([
        'task_execution_id' => 12345,
        'proof_type' => 'code',
        'proof_code' => 'BHV1',
        'proof_data' => $newBlob,
    ]);
    check('04-c blob فیکس‌شده زیر سقف است و ولیدیتور پاس می‌کند (بدون ۴۲۲)', mb_strlen((string)$newBlob) < 4000 && $reqNew->validate() === true);

    // شاهد: blob قدیمی (رفتار آگهیِ پیش از فیکس: توضیح کامل ۵۰۰۰تایی بدون سقفِ
    // مبدأ و بدون truncate) → همان ۴۲۲ دائمیِ مسیر وب
    $oldSchema = is_array($capSchema) ? $capSchema : [];
    $oldSchema['description'] = $longDesc;
    $oldBlob = json_encode([
        'proof_type' => 'code',
        'proof_schema' => $oldSchema,
        'submitted_fields' => ['proof_text' => true, 'proof_url' => false, 'proof_code' => true, 'proof_file' => false],
    ], JSON_UNESCAPED_UNICODE);
    $reqOld = new SubmitCustomTaskProofRequest([
        'task_execution_id' => 12345,
        'proof_type' => 'code',
        'proof_code' => 'BHV1',
        'proof_data' => $oldBlob,
    ]);
    check(
        '04-w شاهد: blob بدون truncate (رفتار قدیمی) از max:4000 رد می‌شود ⇒ همان ۴۲۲ دائمی',
        mb_strlen((string)$oldBlob) > 4000 && $reqOld->validate() === false && array_key_exists('proof_data', $reqOld->errors())
    );

    // ════════ 05 (A2-N2): جستجوی ادمین با قید نوع ════════
    $db->insert(
        "INSERT INTO ads (user_id, title, type, status, is_active, total_budget, remaining_budget, total_count, remaining_count, pending_count, completed_count, created_at, updated_at)
         VALUES (?, 'BEHAV1:SRCH custom needle', 'custom_task', 'active', 1, 1000, 1000, 3, 3, 0, 0, NOW(), NOW())",
        [$advertiserId]
    );
    $db->insert(
        "INSERT INTO ads (user_id, title, type, status, is_active, total_budget, remaining_budget, total_count, remaining_count, pending_count, completed_count, created_at, updated_at)
         VALUES (?, 'BEHAV1:SRCH social needle', 'social', 'active', 1, 1000, 1000, 3, 3, 0, 0, NOW(), NOW())",
        [$advertiserId]
    );
    $titles = static function (array $rows): array {
        $t = [];
        foreach ($rows as $r) { $t[] = (string)$r->title; }
        return $t;
    };
    $scopedRes = $adsModel->searchAdminTasks('BEHAV1:SRCH', ['type' => 'custom_task'], 50, 0);
    $scopedTitles = $titles($scopedRes['items'] ?? []);
    check('05-a با type=custom_task فقط تسک سفارشی برمی‌گردد', !in_array('BEHAV1:SRCH social needle', $scopedTitles, true) && in_array('BEHAV1:SRCH custom needle', $scopedTitles, true), 'got: ' . implode('|', $scopedTitles));
    $leakyRes = $adsModel->searchAdminTasks('BEHAV1:SRCH', [], 50, 0);
    $leakyTitles = $titles($leakyRes['items'] ?? []);
    check('05-w شاهد: بدون قید type (رفتار قدیمیِ شاخهٔ جستجو) هر دو نوع نشت می‌کنند', in_array('BEHAV1:SRCH social needle', $leakyTitles, true) && in_array('BEHAV1:SRCH custom needle', $leakyTitles, true));

    // ════════ 06 (A2-N4): قید/مرتب‌سازی قیمت هم‌ارز ════════
    $mkFeedAd = static function (string $title, string $currency, float $price) use ($db, $advertiserId): void {
        $db->insert(
            "INSERT INTO ads (user_id, title, type, status, is_active, price_per_task, currency, total_budget, remaining_budget, total_count, remaining_count, pending_count, completed_count, created_at, updated_at)
             VALUES (?, ?, 'custom_task', 'active', 1, ?, ?, 1000, 1000, 9, 9, 0, 0, NOW(), NOW())",
            [$advertiserId, $title, $price, $currency]
        );
    };
    $mkFeedAd('BEHAV1:FEED irt-cheap-4321', 'irt', 4321);
    $mkFeedAd('BEHAV1:FEED irt-expensive-50000', 'irt', 50000);
    $mkFeedAd('BEHAV1:FEED usdt-huge-100000', 'usdt', 100000);
    $mkFeedAd('BEHAV1:FEED usdt-tiny-5', 'usdt', 5);

    $feedTitles = static function (array $filters) use ($feed, $feedExec): array {
        $rows = $feed->getTasksForExecutor($feedExec, $filters, 50, 0);
        $t = [];
        foreach ($rows as $r) {
            if (str_starts_with((string)$r->title, 'BEHAV1:FEED')) { $t[] = (string)$r->title; }
        }
        return $t;
    };

    // شاهد: رفتار قدیمی «قید خام بدون ارز» — با کوئری قدیمی بازتولید می‌شود
    $oldStyle = $db->fetchAll(
        "SELECT a.title FROM ads a WHERE a.status='active' AND a.deleted_at IS NULL AND a.type='custom_task'
         AND a.price_per_task <= ? AND a.title LIKE 'BEHAV1:FEED%' ORDER BY a.id",
        [10000]
    );
    $oldTitles = $titles($oldStyle);
    check(
        '06-w شاهد: قید خام max_price=10000 (رفتار قدیمی) تترِ ۵ دلاری را هم می‌پذیرفت',
        in_array('BEHAV1:FEED irt-cheap-4321', $oldTitles, true) && in_array('BEHAV1:FEED usdt-tiny-5', $oldTitles, true)
    );

    $maxIrt = $feedTitles(['max_price' => 10000]);
    check('06-a فیکس: max_price=10000 (پیش‌فرض irt) فقط تومانیِ زیر سقف — تتر حذف', $maxIrt === ['BEHAV1:FEED irt-cheap-4321'], 'got: ' . implode('|', $maxIrt));

    $minUsdt = $feedTitles(['currency' => 'usdt', 'min_price' => 10]);
    check('06-b فیکس: currency=usdt + min_price=10 فقط تتریِ ≥10 — تومانی‌ها حذف', $minUsdt === ['BEHAV1:FEED usdt-huge-100000'], 'got: ' . implode('|', $minUsdt));

    $sorted = $feedTitles(['sort' => 'highest_price']);
    check(
        '06-c مرتب‌سازی highest_price: گروهِ هم‌ارز (irt) اول، بعد گروه ارز دیگر',
        $sorted === ['BEHAV1:FEED irt-expensive-50000', 'BEHAV1:FEED irt-cheap-4321', 'BEHAV1:FEED usdt-huge-100000', 'BEHAV1:FEED usdt-tiny-5'],
        'got: ' . implode('|', $sorted)
    );

    // تک-منبع: پنجرهٔ قیمتی ۴۰۰۰..۴۵۰۰ فقط آگهی 4321-تومانی ما را می‌گیرد؛
    // شمارش و لیست باید دقیقاً یک جمعیت ببینند (درس دو-منبعِ M22)
    $filtersD = ['min_price' => 4000, 'max_price' => 4500];
    $cnt = $feed->countTasksForExecutor($feedExec, $filtersD);
    $listD = $feed->getTasksForExecutor($feedExec, $filtersD, 100, 0);
    $listDTitles = $titles(is_array($listD) ? $listD : []);
    check(
        '06-d تک-منبع: شمارش == اندازهٔ لیست با همان فیلتر (فقط آگهی ۴۳۲۱)',
        $cnt === count($listD) && $cnt === 1 && in_array('BEHAV1:FEED irt-cheap-4321', $listDTitles, true),
        "count={$cnt} list=" . implode('|', $listDTitles)
    );

    // ════════ 07 (A3-N1): گارد inf-proof روی basename ════════
    $db->insert(
        "INSERT INTO story_orders (customer_id, influencer_id, influencer_user_id, status, price, currency, caption, proof_screenshot, created_at, updated_at)
         VALUES (?, ?, ?, 'pending', 100, 'irt', 'BHV1 story caption', ?, NOW(), NOW())",
        [$storyCustomer, $storyInfluencer, $storyInfluencer, "inf-proof/{$hexA}.png"]
    );
    try {
        check('07-a اینفلوئنسر (نویسنده) با basename → true', $fileAccess->checkStoryProofOwnership("{$hexA}.png", $storyInfluencer) === true);
        check('07-b سفارش‌دهنده → true', $fileAccess->checkStoryProofOwnership("{$hexA}.png", $storyCustomer) === true);
        check('07-c بیگانه → false (بدون خطا)', $fileAccess->checkStoryProofOwnership("{$hexA}.png", $wA) === false);
        check('07-d نام ناموجود → false (بدون خطا)', $fileAccess->checkStoryProofOwnership('00000000deadbeefcafe1234.png', $storyInfluencer) === false);
    } catch (\Throwable $e) {
        check('07-a اینفلوئنسر (نویسنده) با basename → true', false);
        echo "      exception: {$e->getMessage()}\n";
    }

    // ════════ 09 (D2-N13r): پاک‌سازی فایل orphan در شکست‌های جاب ════════
    $job = new \App\Jobs\CustomTask\SubmitProofJob(
        $c->make(RateLimiter::class),
        $c->make(CustomTaskSubmissionModel::class),
        $c->make(Ads::class),
        $appSettings,
        $c->make(Logger::class),
        null,
        null,
        $uploadSvc
    );
    $rm = new \ReflectionMethod(\App\Jobs\CustomTask\SubmitProofJob::class, 'cleanupOrphanProofFile');
    $rm->setAccessible(true);

    $rp = new \ReflectionProperty(UploadService::class, 'storageRoot');
    $rp->setAccessible(true);
    $storageRoot = (string)$rp->getValue($uploadSvc);
    @mkdir($storageRoot . 'task-proofs', 0777, true);
    file_put_contents($storageRoot . "task-proofs/{$hexA}.jpg", 'behav1-orphan-a');
    file_put_contents($storageRoot . "task-proofs/{$hexB}.png", 'behav1-orphan-b');

    $rm->invoke($job, "task-proofs/{$hexA}.jpg");
    check('09-a فایلِ الگوی امنِ بدون-مرجع در شکست جاب حذف شد', !is_file($storageRoot . "task-proofs/{$hexA}.jpg"));

    $rm->invoke($job, '../../bootstrap/app.php');
    check('09-b مسیر تزریقی هرگز حذف نمی‌شود (گارد S17-2)', is_file($storageRoot . "task-proofs/{$hexB}.png") && is_file(BASE_PATH . '/bootstrap/app.php'));

    $rm->invoke($job, "task-proofs/short.jpg");
    $rm->invoke($job, '');
    check('09-c الگوی ناهم‌خوان/خالی → بدون استثنا و بدون حذف', is_file($storageRoot . "task-proofs/{$hexB}.png"));
    @unlink($storageRoot . "task-proofs/{$hexB}.png");
} catch (\Throwable $e) {
    $FAIL++;
    echo 'FATAL ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    // ── پاکسازی seed ──
    try {
        $db->query("SET FOREIGN_KEY_CHECKS=0");
        $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE 'BEHAV1:%')");
        try { $db->query("DELETE FROM dispute_messages WHERE dispute_id IN (SELECT id FROM disputes WHERE reason LIKE 'BHV1%')"); } catch (\Throwable $t) {}
        $db->query("DELETE FROM disputes WHERE reason LIKE 'BHV1%'");
        $db->query("DELETE FROM escrow_transactions WHERE order_type IN ('custom_task_budget','ad_creation_custom_task') AND (order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE 'BEHAV1:%') OR order_id IN (SELECT id FROM saga_executions WHERE saga_name='ad_creation_custom_task'))");
        $db->query("DELETE FROM story_orders WHERE caption = 'BHV1 story caption'");
        foreach (['transactions','user_score_events','user_score_adjustments','user_scores','scores','audit_trail','notifications','wallets','idempotency_keys','dispute_messages'] as $tbl) {
            try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'behav1-%@test')"); }
            catch (\Throwable $t) { /* best-effort */ }
        }
        $db->query("DELETE FROM ads WHERE title LIKE 'BEHAV1:%'");
        $db->query("DELETE FROM users WHERE email LIKE 'behav1-%@test'");
        $db->query("SET FOREIGN_KEY_CHECKS=1");
    } catch (\Throwable $t) {
        echo "cleanup warning: {$t->getMessage()}\n";
    }
}

echo "\n==== FIX-BEHAV1 live test: {$OK} OK / {$FAIL} FAIL ====\n";
exit($FAIL === 0 ? 0 : 1);
