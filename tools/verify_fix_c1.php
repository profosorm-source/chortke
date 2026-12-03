<?php
/** FIX-C1 verification script: save → markAsSent must close the DB row */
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
$store = $container->make(\App\Services\EmailDeliveryStore::class);

// 1) Save a test email
$emailId = $store->save([
    'to'      => 'fixc1-test@example.com',
    'subject' => 'FIX-C1 verification',
    'body'    => '<p>test</p>',
    'priority'=> 'normal',
]);
if (!$emailId) { fwrite(STDERR, "FAIL: save returned false\n"); exit(1); }
echo "saved email_id={$emailId}\n";

// 2) Resolve DB id through the store's private logic via findAndLock (job path)
$locked = $store->findAndLock($emailId);
if (!$locked) { fwrite(STDERR, "FAIL: findAndLock returned null\n"); exit(1); }
echo "locked OK (status={$locked['status']})\n";

// 3) markAsSent with the UNIQ id (the job path) — must close DB row
$store->markAsSent($emailId);

// 4) Verify DB row is 'sent' (not 'pending')
$db = $container->make(\Core\Database::class);
$row = $db->fetch("SELECT id, status, to_email FROM email_queue WHERE to_email = ? ORDER BY id DESC LIMIT 1", ['fixc1-test@example.com']);
if (!$row) { fwrite(STDERR, "FAIL: DB row not found\n"); exit(1); }
echo "db row: id={$row->id} status={$row->status}\n";

// 5) Verify cron getPending no longer sees it
$pendingIds = array_map(fn($r) => (int)$r->id, $store->getPending(50));
if (in_array((int)$row->id, $pendingIds, true)) {
    fwrite(STDERR, "FAIL: row still pending for cron → double-send would occur\n");
    exit(1);
}
echo "PASS: row closed, cron will NOT re-send (FIX-C1 verified)\n";

// cleanup test row
$db->execute("DELETE FROM email_queue WHERE to_email = ?", ['fixc1-test@example.com']);
echo "cleanup done\n";
