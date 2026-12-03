<?php
declare(strict_types=1);
// یک‌بار برای همیشه: پاک‌سازی seedهای به‌جامانده از ابزارهای live روی DB تست (chortk)
// CTPHASE3 (فاز ۳ قدیمی) + V22BE2E (اگر مانده باشد) — بازگرداندن state تمیز برای سوئیت Unit.
require_once __DIR__ . '/../bootstrap/app.php';

use Core\Database;
$c = Core\Container::getInstance();
$db = $c->make(Database::class);

$db->query("SET FOREIGN_KEY_CHECKS=0");
// الگوها ثابت‌های هاردکد داخلی‌اند (بدون ورودی کاربر) — الحاق امن به SQL
foreach (["CTPHASE3:%", "V22BE2E:%", "M22E2E:%"] as $pat) {
    $db->query("DELETE FROM disputes WHERE ref_type='custom_task_submission' AND ref_id IN (SELECT id FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE '$pat'))");
    $db->query("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE '$pat')");
    $db->query("DELETE FROM escrow_transactions WHERE order_type='custom_task_budget' AND order_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE '$pat')");
    $db->query("DELETE FROM outbox_events WHERE aggregate_id IN (SELECT CAST(id AS CHAR) FROM ads WHERE title LIKE '$pat')");
    $db->query("DELETE FROM ads WHERE title LIKE '$pat'");
}
foreach (["ctphase3_%@example.test", "v22be2e-%@test", "m22e2e-%@test"] as $pat) {
    foreach (['transactions', 'user_score_events', 'user_score_adjustments', 'user_scores', 'scores', 'audit_trail', 'notifications', 'wallets', 'idempotency_keys'] as $tbl) {
        try { $db->query("DELETE FROM {$tbl} WHERE user_id IN (SELECT id FROM users WHERE email LIKE '$pat')"); } catch (\Throwable $t) {}
    }
    try { $db->query("DELETE FROM outbox_events WHERE aggregate_type='notification' AND aggregate_id IN (SELECT CAST(id AS CHAR) FROM users WHERE email LIKE '$pat')"); } catch (\Throwable $t) {}
    $db->query("DELETE FROM users WHERE email LIKE '$pat'");
}
$db->query("SET FOREIGN_KEY_CHECKS=1");

$ads = $db->fetch("SELECT COUNT(*) AS c FROM ads")->c ?? '?';
$users = $db->fetch("SELECT COUNT(*) AS c FROM users WHERE email LIKE '%@test' OR email LIKE '%@example.test'")->c ?? '?';
echo "cleanup done — remaining ads={$ads}, test users={$users}\n";
