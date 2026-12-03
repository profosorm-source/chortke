<?php

declare(strict_types=1);

/**
 * 🛡️ FIX-FILEACCESS (D4-N1) — تست زندهٔ مالکیت فایل روی DB واقعی (chortk):
 * هر چهار متد اصلاح‌شدهٔ FileAccess با ردیف‌های seed واقعی صدا زده می‌شوند؛
 * ادعا: پاسخ درست (true/false) و «هیچ استثنای SQL» (قبلاً Unknown column).
 * همچنین رفتار کوئری‌های قدیمی (ستون شبح) به‌عنوان شاهد بازتولید می‌شود.
 *
 * اجرا: env DB بالا → /home/z/tools/php tools/fileaccess-ownership-live-test.php
 * خروجی مورد انتظار: 14 OK / 0 FAIL
 */

require_once __DIR__ . '/../bootstrap/app.php';

if (strtolower(str_value(config('app.env', 'local'))) === 'production') {
    fwrite(STDERR, "refusing to run db-test script in production environment\n");
    exit(1);
}

use Core\Container;
use Core\Database;
use App\Models\FileAccess;

$c = Container::getInstance();
$db = $c->make(Database::class);
$model = $c->make(FileAccess::class);

$OK = 0; $FAIL = 0;
/** @param mixed $cond */
function check(string $label, $cond): void
{
    global $OK, $FAIL;
    if ($cond) { $OK++; echo "OK  {$label}\n"; }
    else { $FAIL++; echo "FAIL  {$label}\n"; }
}

$U_OWNER = 990001;   // سازندهٔ آگهی / واریزکننده / طرف اول اختلاف
$U_EXEC  = 990003;   // مجری / فرستندهٔ پیام اختلاف
$U_OTHER = 990009;   // بیگانه

$fReceipt = 'aaaabbbbccccdddd.jpg';
$fTaskSmp = '1111222233334444.png';
$fAdSmp   = '2222333344445555.png';
$fDispute = '5555666677778888.jpg';

// ── شاهد: کوئری‌های قدیمی روی DB واقعی استثنا می‌دادند (ستون شبح) ──
$oldGhostErrors = [];
foreach ([
    ['manual_deposits', "SELECT user_id FROM manual_deposits WHERE receipt_image = ? LIMIT 1", [$fReceipt]],
    ['task_executions.ads_id', "SELECT te.id FROM task_executions te JOIN ads a ON a.id = te.ads_id LIMIT 1", []],
    ['task_executions.dispute_evidence', "SELECT te.id FROM task_executions te WHERE te.dispute_evidence = ? LIMIT 1", [$fDispute]],
] as [$tag, $sql, $params]) {
    try { $db->query($sql, $params); }
    catch (\Throwable $e) { $oldGhostErrors[$tag] = $e->getMessage(); }
}
check('شاهد ۱: کوئری قدیمی receipt_image روی DB واقعی خطا می‌دهد', isset($oldGhostErrors['manual_deposits']) && str_contains($oldGhostErrors['manual_deposits'], 'ceipt_image'));
check('شاهد ۲: کوئری قدیمی te.ads_id روی DB واقعی خطا می‌دهد', isset($oldGhostErrors['task_executions.ads_id']) && str_contains($oldGhostErrors['task_executions.ads_id'], 'ads_id'));
check('شاهد ۳: کوئری قدیمی te.dispute_evidence روی DB واقعی خطا می‌دهد', isset($oldGhostErrors['task_executions.dispute_evidence']) && str_contains($oldGhostErrors['task_executions.dispute_evidence'], 'dispute_evidence'));

// ── seed ردیف‌ها (IDهای کاربر آزمایشی ۹۹۰۰۰x؛ جداول FK ندارند) ──
try {
    // رسید واریز (ستون زنده: receipt_path با پیشوند پوشه — قرارداد RECEIPT_PATH_PATTERN)
    $db->query(
        "INSERT INTO manual_deposits (user_id, amount, currency, tracking_code, status, receipt_path, created_at)
         VALUES (?, 10000, 'irt', 'FA-FILEACCESS-1', 'pending', ?, NOW())",
        [$U_OWNER, "receipts/{$fReceipt}"]
    );

    // دو آگهی با sample_image (یکی تسک سفارشی، یکی نوع دیگر) — ستون‌های NOT NULL حداقلی
    $db->query(
        "INSERT INTO ads (user_id, title, type, status, is_active, total_budget, remaining_budget, total_count, remaining_count, pending_count, completed_count, sample_image, created_at, updated_at)
         VALUES (?, 'FA تست تسک سفارشی', 'custom_task', 'active', 1, 1000, 1000, 10, 10, 0, 0, ?, NOW(), NOW())",
        [$U_OWNER, "task-samples/{$fTaskSmp}"]
    );
    $customAdId = (int)$db->lastInsertId();

    $db->query(
        "INSERT INTO ads (user_id, title, type, status, is_active, total_budget, remaining_budget, total_count, remaining_count, pending_count, completed_count, sample_image, created_at, updated_at)
         VALUES (?, 'FA تست آگهی دیگر', 'banner', 'active', 1, 2000, 2000, 5, 5, 0, 0, ?, NOW(), NOW())",
        [$U_OWNER, "ad-tasks/{$fAdSmp}"]
    );
    $adAdId = (int)$db->lastInsertId();

    // ارسال تسک سفارشی توسط مجری (ستون زنده: worker_id؛ task_id→ads.id)
    $db->query(
        "INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, idempotency_key, created_at, updated_at)
         VALUES (?, ?, 'approved', 500, 'irt', 'FA-FILEACCESS-SUB-1', NOW(), NOW())",
        [$customAdId, $U_EXEC]
    );

    // اجرای آگهی توسط مجری (ستون واقعی: advertisement_id)
    $db->query(
        "INSERT INTO task_executions (user_id, advertisement_id, executor_id, reward_amount, reward_currency, idempotency_key, status, created_at, updated_at)
         VALUES (?, ?, ?, 300, 'irt', 'FA-FILEACCESS-EXEC-1', 'approved', NOW(), NOW())",
        [$U_OWNER, $adAdId, $U_EXEC]
    );

    // پروندهٔ اختلاف + پیام دارای پیوست (مخزن واقعی: dispute_messages.attachment)
    $db->query(
        "INSERT INTO disputes (ref_type, ref_id, user_id, target_user_id, status, reason, created_at, updated_at)
         VALUES ('story_order', 1, ?, ?, 'open', 'FA تست مالکیت پیوست اختلاف', NOW(), NOW())",
        [$U_OWNER, $U_EXEC]
    );
    $disputeId = (int)$db->lastInsertId();
    $db->query(
        "INSERT INTO dispute_messages (dispute_id, user_id, message, attachment, created_at)
         VALUES (?, ?, 'FA پیام با پیوست', ?, NOW())",
        [$disputeId, $U_EXEC, "dispute-evidence/{$fDispute}"]
    );

    // ── A) FIX-FILEACCESS-01: receipt ──
    try {
        check('A1 receipt: مالک (پارامتر basename، ستون با پیشوند پوشه) → true', $model->checkReceiptOwnership($fReceipt, $U_OWNER) === true);
        check('A2 receipt: کاربر دیگر → false', $model->checkReceiptOwnership($fReceipt, $U_OTHER) === false);
        check('A3 receipt: نام ناموجود → false (بدون خطا)', $model->checkReceiptOwnership('00000000dead.jpg', $U_OWNER) === false);
    } catch (\Throwable $e) { $FAIL++; echo "FAIL  A receipt exception: {$e->getMessage()}\n"; }

    // ── B) FIX-FILEACCESS-02: task-samples ──
    try {
        check('B1 task-sample: سازنده (ads.user_id) → true', $model->checkTaskSampleOwnership($fTaskSmp, $U_OWNER) === true);
        check('B2 task-sample: مجریِ ارسال‌شده (worker_id) → true', $model->checkTaskSampleOwnership($fTaskSmp, $U_EXEC) === true);
        check('B3 task-sample: بیگانه → false', $model->checkTaskSampleOwnership($fTaskSmp, $U_OTHER) === false);
        check('B4 task-sample: نمونهٔ آگهی غیرِ سفارشی → false (فیلتر type=custom_task)', $model->checkTaskSampleOwnership($fAdSmp, $U_EXEC) === false);
    } catch (\Throwable $e) { $FAIL++; echo "FAIL  B task-sample exception: {$e->getMessage()}\n"; }

    // ── C) FIX-FILEACCESS-03: ad-tasks ──
    try {
        check('C1 ad-task: تبلیغ‌دهنده (ads.user_id) → true', $model->checkAdTaskSampleOwnership($fAdSmp, $U_OWNER) === true);
        check('C2 ad-task: مجری (task_executions.executor_id از advertisement_id) → true', $model->checkAdTaskSampleOwnership($fAdSmp, $U_EXEC) === true);
        check('C3 ad-task: بیگانه → false', $model->checkAdTaskSampleOwnership($fAdSmp, $U_OTHER) === false);
    } catch (\Throwable $e) { $FAIL++; echo "FAIL  C ad-task exception: {$e->getMessage()}\n"; }

    // ── D) FIX-FILEACCESS-04: dispute-evidence ──
    try {
        check('D1 dispute: طرف پرونده (disputes.user_id) → true', $model->checkDisputeEvidenceOwnership($fDispute, $U_OWNER) === true);
        check('D2 dispute: فرستنده/طرف دوم (target_user_id) → true', $model->checkDisputeEvidenceOwnership($fDispute, $U_EXEC) === true);
        check('D3 dispute: بیگانه → false', $model->checkDisputeEvidenceOwnership($fDispute, $U_OTHER) === false);
        check('D4 dispute: نام ناموجود → false (بدون خطا)', $model->checkDisputeEvidenceOwnership('99990000beef.jpg', $U_OWNER) === false);
    } catch (\Throwable $e) { $FAIL++; echo "FAIL  D dispute exception: {$e->getMessage()}\n"; }

    // ── رگرسیون: متد N10 (اصلاح قبلی) همچنان سالم ──
    try {
        check('R1 رگرسیون N10: task-proofs از custom_task_submissions.proof_file (بیگانه → false بدون خطا)', $model->checkTaskProofOwnership('1234567890abcdef.jpg', $U_OTHER) === false);
    } catch (\Throwable $e) { $FAIL++; echo "FAIL  R1 N10 regression exception: {$e->getMessage()}\n"; }
} finally {
    // ── پاکسازی seed ──
    foreach ([
        "DELETE FROM manual_deposits WHERE tracking_code = 'FA-FILEACCESS-1'",
        "DELETE FROM custom_task_submissions WHERE idempotency_key = 'FA-FILEACCESS-SUB-1'",
        "DELETE FROM task_executions WHERE idempotency_key = 'FA-FILEACCESS-EXEC-1'",
        "DELETE FROM dispute_messages WHERE attachment = 'dispute-evidence/{$fDispute}'",
        "DELETE FROM disputes WHERE reason = 'FA تست مالکیت پیوست اختلاف'",
        "DELETE FROM ads WHERE title IN ('FA تست تسک سفارشی', 'FA تست آگهی دیگر')",
    ] as $sql) {
        try { $db->query($sql); } catch (\Throwable $e) { /* پاکسازی_best_effort */ }
    }
}

echo "\n==== FileAccess ownership live test: {$OK} OK / {$FAIL} FAIL ====\n";
exit($FAIL === 0 ? 0 : 1);
