<?php
/**
 * FIX-6d verification script (H-16 / H-17 / H-18)
 *
 * (a) H-17: Notification::create اکنون scheduled_at را در DB ذخیره می‌کند —
 *     روی دیتابیس زنده داخل تراکنش Rollback-شده + گیتِ شمارندهٔ unread.
 * (b) H-18: وایت‌لیست validateScreenshotPath در برابر ورودی‌های مخرب/سالم.
 * (c) H-16: updateBugReportStatus/Priority در جدول bug_reports می‌نویسند و
 *     تیکتِ هم‌شناسه را خراب نمی‌کنند؛ مسیر تیکت‌های واقعی سر جایش است.
 *
 * الگوی bootstrap از tools/verify_fix_c1.php کپی شده است.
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
$db        = $container->make(\Core\Database::class);

$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $label . "\n";
    if (!$ok) { $failures++; }
};

// ─────────────────────────────────────────────────────────────────────────────
// (b) H-18 — validator اسکرین‌شات (بدون DB)
// ─────────────────────────────────────────────────────────────────────────────
echo "== H-18: TicketService::validateScreenshotPath ==\n";
$validate = [\App\Services\TicketService::class, 'validateScreenshotPath'];

$evil = [
    'javascript:alert(1)'              => null,
    '/etc/passwd'                      => null,
    'uploads/x.php'                    => null,
    '<img src=x onerror=alert(1)>'     => null,
    '../../config.php'                 => null,
    '//evil.com/x.png'                 => null,
    'bug-reports/a.png" onerror="x'    => null,
    "java\tscript:alert(1).png"        => null,
    'bug-reports\evil.png'             => null,
    'uploads/site-images/x.png'        => null, // خارج از پوشهٔ اسکرین‌شات باگ
    ''                                 => null,
    null                               => null,
];
foreach ($evil as $input => $expected) {
    $got = $validate($input);
    $check($got === $expected, 'evil: ' . var_export($input, true) . ' → ' . var_export($got, true));
}

$legit = [
    'uploads/bugshots/abc123.png'                  => 'uploads/bugshots/abc123.png',
    'bug-reports/a1b2c3d4e5f6a1b2c3d4e5f6.jpg'     => 'bug-reports/a1b2c3d4e5f6a1b2c3d4e5f6.jpg',
    'uploads/bug-reports/a1b2c3d4e5f6a1b2c3d4.png' => 'uploads/bug-reports/a1b2c3d4e5f6a1b2c3d4.png',
    'bugshots/ok.webp'                             => 'bugshots/ok.webp',
];
foreach ($legit as $input => $expected) {
    $got = $validate($input);
    $check($got === $expected, 'legit: ' . var_export($input, true) . ' → ' . var_export($got, true));
}

// ─────────────────────────────────────────────────────────────────────────────
// (a) + (c) — DB tests داخل تراکنشِ Rollback-شده
// ─────────────────────────────────────────────────────────────────────────────
// notifications.user_id دارای FK به users است → از کاربرِ واقعیِ موجود استفاده می‌شود
// (ردیف‌ها در پایان rollback می‌شوند)
$realUser = $db->fetch('SELECT id FROM users ORDER BY id ASC LIMIT 1');
if ($realUser === null) {
    fwrite(STDERR, "FAIL: no users in DB to satisfy FK for notifications test\n");
    exit(1);
}
$uid      = (int)$realUser->id;
$notified = (int)($db->fetch('SELECT id FROM users ORDER BY id DESC LIMIT 1')->id ?? $uid);
$nowStamp = date('Y-m-d H:i:s');
$futureAt = '2099-01-01 00:00:00';
$dueAt    = date('Y-m-d H:i:s', time() - 300);

$db->beginTransaction();
try {
    // ─── (c) H-16 ────────────────────────────────────────────────────────────
    echo "== H-16: bug-report status/priority on bug_reports (same-id corruption) ==\n";

    // تیکت واقعی با id مشخص
    $db->execute(
        "INSERT INTO tickets (id, user_id, ticket_id, subject, priority, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, 'low', 'open', NOW(), NOW())",
        [777001, $uid, 'V6D-' . bin2hex(random_bytes(4)), 'verify6d ticket']
    );
    $ticketId = 777001;
    // گزارش باگ «هم‌شناسه» — دقیقاً سناریوی خراب‌شدنِ تیکت کاربر دیگر
    $db->execute(
        "INSERT INTO bug_reports (id, user_id, page_url, category, description, status, priority, created_at, updated_at)
         VALUES (?, ?, '', 'other', 'verify6d bug report', 'open', 'low', NOW(), NOW())",
        [$ticketId, $uid]
    );
    $bugId = $ticketId;

    $service = $container->make(\App\Services\TicketService::class);

    // 1) تغییر وضعیت گزارش باگ → bug_reports
    $ok = $service->updateBugReportStatus($bugId, 'in_progress');
    $check($ok === true, 'updateBugReportStatus(bug, in_progress) returns true');
    $bugRow = $db->fetch('SELECT status, priority FROM bug_reports WHERE id = ?', [$bugId]);
    $check($bugRow !== null && $bugRow->status === 'in_progress', "bug_reports.status = in_progress (got " . ($bugRow->status ?? 'NULL') . ")");

    // 2) تیکتِ هم‌شناسه دست‌نخورده مانده باشد
    $tRow = $db->fetch('SELECT status, priority FROM tickets WHERE id = ?', [$ticketId]);
    $check($tRow !== null && $tRow->status === 'open', "same-id tickets.status still 'open' (got " . ($tRow->status ?? 'NULL') . ")");

    // 3) اولویت گزارش باگ → bug_reports
    $ok = $service->updateBugReportPriority($bugId, 'urgent');
    $check($ok === true, 'updateBugReportPriority(bug, urgent) returns true');
    $bugRow = $db->fetch('SELECT status, priority FROM bug_reports WHERE id = ?', [$bugId]);
    $check($bugRow !== null && $bugRow->priority === 'urgent', "bug_reports.priority = urgent (got " . ($bugRow->priority ?? 'NULL') . ")");
    $tRow = $db->fetch('SELECT priority FROM tickets WHERE id = ?', [$ticketId]);
    $check($tRow !== null && $tRow->priority === 'low', "same-id tickets.priority still 'low'");

    // 4) مقدار خارج از enum ستون bug_reports → false بدون تغییر
    $ok = $service->updateBugReportStatus($bugId, 'pending');
    $check($ok === false, "updateBugReportStatus(bug, 'pending') rejected (bug_reports enum)");
    $bugRow = $db->fetch('SELECT status FROM bug_reports WHERE id = ?', [$bugId]);
    $check($bugRow !== null && $bugRow->status === 'in_progress', 'bug_reports.status unchanged after rejection');

    // 5) مسیر تیکت واقعی سر جایش است (updateStatus روی tickets)
    $ok = $service->updateStatus($ticketId, 'answered');
    $check($ok === true, 'updateStatus(ticket, answered) returns true');
    $tRow = $db->fetch('SELECT status FROM tickets WHERE id = ?', [$ticketId]);
    $check($tRow !== null && $tRow->status === 'answered', "tickets.status = answered (got " . ($tRow->status ?? 'NULL') . ")");
    $bugRow = $db->fetch('SELECT status FROM bug_reports WHERE id = ?', [$bugId]);
    $check($bugRow !== null && $bugRow->status === 'in_progress', 'bug_reports row NOT touched by ticket updateStatus');

    // 6) مسیر اولویت تیکت (critical → urgent نگاشت قبلی حفظ شود)
    $ok = $service->updatePriority($ticketId, 'critical');
    $check($ok === true, 'updatePriority(ticket, critical) returns true');
    $tRow = $db->fetch('SELECT priority FROM tickets WHERE id = ?', [$ticketId]);
    $check($tRow !== null && $tRow->priority === 'urgent', "tickets.priority mapped to 'urgent' (got " . ($tRow->priority ?? 'NULL') . ")");

    // ─── (a) H-17 ────────────────────────────────────────────────────────────
    echo "== H-17: notification INSERT persists scheduled_at + unread gate ==\n";

    $notif = $container->make(\App\Models\Notification::class);

    // baseline شمارندهٔ unread کاربر آزمایشی (دادهٔ قبلیِ جدول زنده می‌تواند nonzero باشد)
    $base = $notif->countUnread($notified);

    // 1) نوتیف فوری (بدون scheduled_at) → ستون NULL
    $immediateId = $notif->create([
        'user_id' => $notified, 'type' => 'system', 'title' => 'verify6d immediate', 'message' => 'm',
    ]);
    $check(is_int($immediateId) && $immediateId > 0, 'immediate notification created (id=' . var_export($immediateId, true) . ')');
    $row = $db->fetch('SELECT scheduled_at, is_read FROM notifications WHERE id = ?', [$immediateId]);
    $check($row !== null && $row->scheduled_at === null, 'immediate notification scheduled_at IS NULL in DB');

    // 2) نوتیف زمان‌بندی‌شدهٔ آینده → ذخیرهٔ دقیق مقدار
    $futureId = $notif->create([
        'user_id' => $notified, 'type' => 'system', 'title' => 'verify6d future', 'message' => 'm',
        'scheduled_at' => $futureAt,
    ]);
    $row = $db->fetch('SELECT scheduled_at FROM notifications WHERE id = ?', [$futureId]);
    $check($row !== null && $row->scheduled_at === $futureAt, "scheduled notification stored with scheduled_at='{$futureAt}' (got " . var_export($row->scheduled_at ?? null, true) . ")");

    // 3) گیت شمارندهٔ unread — بج نوتیفِ آینده را نمی‌شمارد (سنجش با دلتا نسبت به baseline)
    $c1 = $notif->countUnread($notified);
    $check($c1 === $base + 1, "countUnread after immediate = baseline+1 ({$base}+1, got {$c1})");
    $c2 = $notif->countUnread($notified);
    $check($c2 === $base + 1, "countUnread ignores future-scheduled unread (still " . ($base + 1) . ", got {$c2})");

    // 4) لیست کاربر هم نوتیفِ آینده را برنمی‌گرداند
    $listIds = array_map(static fn($r) => (int)$r->id, $notif->getUserNotifications($notified));
    $check(in_array($immediateId, $listIds, true) && !in_array($futureId, $listIds, true), 'getUserNotifications: immediate in list, future excluded');

    // 5) دیسپچر زمان‌بندی: ردیف سررسیدشده انتخاب می‌شود، آینده نه
    $dueId = $notif->create([
        'user_id' => $notified, 'type' => 'system', 'title' => 'verify6d due', 'message' => 'm',
        'scheduled_at' => $dueAt,
    ]);
    $pendingIds = array_map(static fn($r) => (int)$r->id, $notif->getPendingScheduled(100));
    $check(in_array($dueId, $pendingIds, true), 'getPendingScheduled includes due scheduled_at (cron will dispatch)');
    $check(!in_array($futureId, $pendingIds, true), 'getPendingScheduled excludes future scheduled_at');
    $c3 = $notif->countUnread($notified);
    $check($c3 === $base + 2, "countUnread counts due (deliverable) = baseline+2 ({$base}+2, got {$c3})");

    // 6) H-18 choke-point: submitBugReport مقدار مخرب screenshot را نمی‌پذیرد
    echo "== H-18: submitBugReport choke-point (evil screenshot → NULL) ==\n";
    $res = $service->submitBugReport($uid, [
        'category'    => 'other',
        'description' => 'verify6d xss attempt',
        'screenshot'  => 'javascript:alert(1)',
    ]);
    $evilStored = $db->fetch(
        'SELECT screenshot_path FROM bug_reports WHERE user_id = ? ORDER BY id DESC LIMIT 1',
        [$uid]
    );
    $check(!empty($res['success']), 'submitBugReport with evil screenshot still succeeds (report stored)');
    $check($evilStored !== null && $evilStored->screenshot_path === null, 'stored screenshot_path is NULL for evil input (got ' . var_export($evilStored === null ? 'ROW-MISSING' : $evilStored->screenshot_path, true) . ')');

    $res2 = $service->submitBugReport($uid, [
        'category'    => 'other',
        'description' => 'verify6d legit screenshot',
        'screenshot'  => 'bug-reports/a1b2c3d4e5f6a1b2c3d4e5f6.png',
    ]);
    $legitStored = $db->fetch(
        'SELECT screenshot_path FROM bug_reports WHERE user_id = ? ORDER BY id DESC LIMIT 1',
        [$uid]
    );
    $check(!empty($res2['success']) && $legitStored !== null && $legitStored->screenshot_path === 'bug-reports/a1b2c3d4e5f6a1b2c3d4e5f6.png', 'legit upload-flow path stored unchanged');
} finally {
    $db->rollBack();
}

// اثبات rollback — هیچ ردیف آزمایشی باقی نمانده باشد
$leftBug = $db->fetchColumn('SELECT COUNT(*) FROM bug_reports WHERE user_id = ?', [$uid]);
$leftT   = $db->fetchColumn('SELECT COUNT(*) FROM tickets WHERE user_id = ?', [$uid]);
$leftN   = $db->fetchColumn('SELECT COUNT(*) FROM notifications WHERE user_id = ?', [$notified]);
$check((int)$leftBug === 0 && (int)$leftT === 0 && (int)$leftN === 0, 'rollback cleaned all test rows (bug_reports/tickets/notifications)');

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "RESULT: {$failures} FAILURE(S)\n");
    exit(1);
}
echo "RESULT: ALL PASS — FIX-6d (H-16 / H-17 / H-18) verified\n";
