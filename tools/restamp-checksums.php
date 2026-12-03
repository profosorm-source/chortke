<?php

declare(strict_types=1);

/**
 * ═══════════════════════════════════════════════════════════════════
 * 🛡️ FIX-S19-5 (S19) + FIX-S20 (بچ S20) + W4-B — ابزار ری‌استمپ checksum
 * مایگریشن‌های ویرایش‌شدهٔ هر موجِ مجاز
 * ═══════════════════════════════════════════════════════════════════
 *
 * پیش‌زمینه: رانر مایگریشن (MigrationService) برای هر فایلِ «اجراشده»
 * sha256ِ محتوا را در جدول schema_migrations نگه می‌دارد و ویرایشِ فایل
 * اجراشده = خطای «Migration checksum mismatch ... tampered». فایل‌های
 * ویرایش‌شدهٔ هر موج (اجازهٔ کتبی کلاینت) باید پیش از نخستین اجرای
 * migrate پس از اعمال آن موج، با محتوای جدید هم‌تراز (restamp) شوند.
 *
 * موج فعلی — W4-B (ویرایش ۴ مایگریشن تاریخی، کلاینت‌تأیید):
 *   • F-A24c-03 — 2026_08_30_0004_user_scores_unique_projection.sql:
 *     بلوک dedupe (DELETE + re-INSERT) داخل تراکنش صریح (START TRANSACTION/COMMIT)،
 *     ALTER بیرون تراکنش — کرش میانهٔ dedupe دیگر user_scores را خالی نمی‌گذارد.
 *   • F-A24c-04 — 2026_06_16_0005_seed_initial_data.php: exit(1) در catch →
 *     throw RuntimeException (الگوی 0006/09_03_0001). نُت: کامنتِ قبلیِ همین
 *     ابزار این فایل را «FIX-S19-3-fixed» می‌خواند که درِفتِ مستندات بود —
 *     exit(1) آن فایل تا W4-B زنده بود (F-A24c-04) و اکنون حذف شده است.
 *   • F-A24c-05 — 2026_09_17_0001_drop_dead_schema_items.php: تصحیح کامنت
 *     (فایل 2026_06_16_0007 موجود است؛ شاخهٔ !is_file() طراحی دفاعی سالم و حفظ‌شده).
 *   • F-A24c-06 — 2026_08_03_0002_remove_task_disputes.sql: کامنتِ توضیحی یک‌خطی
 *     بالای DROP (creator خارج از زنجیرهٔ مایگریشن، cf. F-A2-09).
 *
 * ران‌های قبلی (S19/S20) از whitelist حذف شده‌اند: checksum آن فایل‌ها از
 * موج‌های خودشان هم‌تراز شده و در نصب‌های موجود قبلاً current است؛ این ابزار
 * هرگز نباید فایل خارج از whitelistِ موج فعلی را لمس کند.
 *
 * چرا ابزار جداگانه و نه یک مایگریشن جدید؟ اسکن checksum در ابتدای
 * runMigrations و «پیش از» اجرای هر مایگریشن pending انجام می‌شود؛
 * یعنی یک مایگریشنِ ری‌استمپ هرگز فرصت اجرا پیدا نمی‌کرد. این اسکریپت
 * مستقل، پیش از migrate اجرا می‌شود.
 *
 * ایمنی:
 *   • فقط فایل‌های whitelist همین بچ را لمس می‌کند (هرگز نمی‌تواند
 *     دستکاریِ فایل دیگری را بپوشاند).
 *   • فقط اگر ردیفِ اجراشده موجود باشد و sha256 واقعاً فرق کرده باشد
 *     UPDATE می‌زند؛ نصب تازه (فایل هنوز اجرا نشده) را دست نمی‌زند.
 *   • Idempotent: اجرای مکرر = no-op.
 *
 * مصرف:
 *   php tools/restamp-checksums.php          (همان DBِ فایل .env)
 *
 * Generated: 2026-09-17 (W4-B update: 2026-09-22)
 */

require_once __DIR__ . '/../bootstrap/app.php';

use Core\Application;
use Core\Database;

$targets = [
    // W4-B (F-A24c-03..06): چهار مایگریشن تاریخیِ ویرایش‌شدهٔ موجِ مجاز فعلی
    // (دفترچهٔ هر مورد در کامنت بالای فایل و worklog W4-B ثبت است)
    '2026_08_30_0004_user_scores_unique_projection.sql', // F-A24c-03: تراکنش صریح دور بلوک dedupe
    '2026_06_16_0005_seed_initial_data.php',             // F-A24c-04: exit(1) → RuntimeException
    '2026_09_17_0001_drop_dead_schema_items.php',        // F-A24c-05: تصحیح کامنتِ نادرست
    '2026_08_03_0002_remove_task_disputes.sql',          // F-A24c-06: کامنت توضیحی DROP
];

$app = Application::getInstance();
$db  = $app->db()->getPdo();

$migrationsDir = __DIR__ . '/../database/migrations';

try {
    $tableExists = (bool)$db->query("SHOW TABLES LIKE 'schema_migrations'")->fetchColumn();
    if (!$tableExists) {
        echo "schema_migrations table not found — fresh install, nothing to re-stamp.\n";
        exit(0);
    }

    $stmt = $db->prepare('SELECT checksum FROM schema_migrations WHERE migration = ?');
    $upd  = $db->prepare('UPDATE schema_migrations SET checksum = ? WHERE migration = ?');

    $restamped = 0;
    $skipped   = 0;
    $pending   = 0;

    foreach ($targets as $name) {
        $path = $migrationsDir . '/' . $name;
        if (!is_file($path)) {
            fwrite(STDERR, "ERROR: target file missing: {$name}\n");
            exit(1);
        }

        $actual = hash_file('sha256', $path);
        $stmt->execute([$name]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);

        if (!$row) {
            echo "  = {$name}: not executed yet (fresh install path) — skipped\n";
            $pending++;
            continue;
        }

        $stored = (string)($row->checksum ?? '');
        if ($stored === '' || $stored === $actual) {
            echo "  = {$name}: checksum already current — no change\n";
            $skipped++;
            continue;
        }

        $upd->execute([$actual, $name]);
        echo "  ~ {$name}: re-stamped (" . substr($stored, 0, 12) . '… → ' . substr($actual, 0, 12) . "…)\n";
        $restamped++;
    }

    echo "\nrestamp complete: restamped={$restamped}, already_current={$skipped}, not_executed={$pending}\n";
    echo "You can now run migrations normally (php migrate.php / installer).\n";
    exit($restamped >= 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'restamp failed: ' . $e->getMessage() . "\n");
    exit(1);
}
