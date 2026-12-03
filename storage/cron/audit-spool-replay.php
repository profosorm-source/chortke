<?php

/**
 * 🕐 T32-1 — بازپخش کرانِ audit_spool.jsonl (کرون)
 *
 * این فایل باید به cron اضافه شود (هر ۵ دقیقه):
 *
 * *\/5 * * * * php /path/to/storage/cron/audit-spool-replay.php
 *
 * منطق اصلی در \App\Commands\AuditSpoolReplayCommand (فرمان CLI
 * audit:spool-replay) است — این پوسته فقط: گارد CLI، قفل ضد هم‌پوشانی،
 * و خلاصهٔ JSON برای لاگ کرون. کران ۵۰۰ خط/اجرا را کامل می‌کند؛ برای
 * تخلیهٔ سریع‌ترِ اسپولِ عظیم، --limit=N (تا ۵۰۰۰) بدهید.
 */

// گارد CLI — هم‌الگوی FIX-COSMET-22 در sentry-monitor.php (دسترسی وب ممنوع)
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Access denied: این اسکریپت فقط از طریق CLI قابل اجراست.');
}

require_once __DIR__ . '/../../bootstrap/app.php';

use Core\Container;

// قفل هم‌پوشانی (هم‌الگوی FIX-S31-16 در sentry-monitor.php) — دو نمونهٔ
// هم‌زمان کرون نباید روی یک فایل spool مصرف پیش‌خور انجام دهند.
$lockPath = sys_get_temp_dir() . '/chortke_audit_spool_replay.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    if (is_resource($lock)) {
        fclose($lock);
    }
    exit(0); // نمونهٔ دیگری در حال اجراست — اجرای بعدی همان کار را می‌کند
}

try {
    $command = Container::getInstance()->make(\App\Commands\AuditSpoolReplayCommand::class);
    $exitCode = $command->run(isset($argv) ? array_slice($argv, 1) : []);
    echo json_encode([
        'at' => date('c'),
        'exit_code' => $exitCode,
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit($exitCode);
} catch (\Throwable $e) {
    // fail-loud برای اپراتور کرون — اسپول دست‌نخورده می‌ماند
    error_log('[T32-1] audit-spool-replay cron crashed: ' . $e->getMessage());
    exit(1);
} finally {
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
