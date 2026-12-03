<?php
/**
 * seed_test_data.php — دادهٔ تست واقعی برای اجرای لوکال چرتکه
 * (ایجاد تسک اجتماعی فعال، کیف‌پول، و رمز شناخته‌شدهٔ کاربر تست)
 *
 * اصول: فقط رکوردهای تست با شناسه‌های مشخص؛ اجرای تکراری = idempotent.
 * مصرف: php scripts/seed_test_data.php
 */
declare(strict_types=1);

require __DIR__ . '/../bootstrap/app.php';

use Core\Database;

$db = Database::getInstance();
// collation-server در my.cnf روی utf8mb4_unicode_ci است؛ SET NAMES چند-گزاره‌ای در لایهٔ DB مجاز نیست
$SET = "";

// ── ۰) رمز شناخته‌شده برای کاربر تست (id=1) + کاربر دوم متمایز (id=2) ──
// FIX-E2E-LOGIN-CONTRACT (بازبینی D1–D6، ۲۰۲۶-۱۰-۲۶): مقدار قبلی «Test@12345» با
// قراردادِ سیدر مهاجرتی (2026_06_16_0005: user@/support@ = 123456) ناسازگار بود و
// همهٔ تست‌های لاگین‌محورِ E2E/Integration (از جمله S12) را در محیطِ seed شده می‌انداخت.
// این ابزار باید همان رمز canonical مهاجرت را بنشاند تا محیط و نصبِ تازه هم‌قرارداد باشند.
$hash = hash_password('123456');
$db->query("UPDATE users SET password = ?, status = 'active' WHERE id = 1", [$hash]);
$db->query("UPDATE users SET password = ?, status = 'active' WHERE id = 2", [$hash]);

// ── ۱) کیف‌پول کاربران تست ──
foreach ([1, 2] as $uid) {
    $db->query(
        "INSERT INTO wallets (user_id, balance_irt, balance_usdt, locked_irt, locked_usdt, is_frozen)
         VALUES (?, 5000000.00000000, 0.00000000, 0, 0, 0)
         ON DUPLICATE KEY UPDATE balance_irt = GREATEST(balance_irt, 5000000.00000000)",
        [$uid]
    );
}

// ── ۲) دو تسک اجتماعی فعال در جدول unified «ads» (type=social — منبعِ واقعی
//      StartSocialTaskExecutionJob؛ جدول social_tasks قدیمی/منسوخ است) ──
$tasks = [
    ['title' => 'دنبال‌کردن صفحهٔ اینستاگرام تست', 'platform' => 'instagram',
     'url' => 'https://instagram.com/example', 'price' => 5000.0, 'count' => 100, 'task_type' => 'follow'],
    ['title' => 'عضویت در کانال تلگرام تست', 'platform' => 'telegram',
     'url' => 'https://t.me/example', 'price' => 3000.0, 'count' => 100, 'task_type' => 'join_channel'],
];
foreach ($tasks as $t) {
    $budget = $t['price'] * $t['count'];
    $exists = $db->fetch("SELECT id FROM ads WHERE title = ? AND type = 'social' LIMIT 1", [$t['title']]);
    if ($exists) {
        $db->query(
            "UPDATE ads SET status='active', remaining_budget=?, total_budget=?, remaining_count=?, price_per_task=? WHERE id=?",
            [$budget, $budget, $t['count'], $t['price'], (int)$exists->id]
        );
        echo "task refreshed: {$t['title']} (id={$exists->id})\n";
        continue;
    }
    $db->query(
        "INSERT INTO ads (user_id, title, description, type, platform, task_type, target_url,
            price_per_task, total_budget, remaining_budget, spent_budget, total_count, remaining_count,
            pending_count, completed_count, clicks_count, status, created_at, updated_at)
         VALUES (3, ?, ?, 'social', ?, ?, ?, ?, ?, ?, 0, ?, ?, 0, 0, 0, 'active', NOW(), NOW())",
        [$t['title'], 'تسک آزمایشی محیط لوکال', $t['platform'], $t['task_type'], $t['url'], $t['price'], $budget, $budget, $t['count'], $t['count']]
    );
    echo "task created: {$t['title']} (id=" . $db->lastInsertId() . ")\n";
}

// ── ۳) گزارش ──
$row = $db->fetch("SELECT
    (SELECT COUNT(*) FROM users WHERE status='active') u,
    (SELECT COUNT(*) FROM social_tasks WHERE status='active') t,
    (SELECT COUNT(*) FROM wallets) w");
printf("seed OK: active_users=%d active_tasks=%d wallets=%d\n", (int)$row->u, (int)$row->t, (int)$row->w);
