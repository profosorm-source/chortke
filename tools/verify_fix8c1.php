<?php
/**
 * FIX-8c1 verification — ۵ یافتهٔ منطق/مالی Medium (REVIEW_FINDINGS.md:149-154 — دامنهٔ 8-c1)
 *
 * اثبات‌های کلیدی روی DB/Redis زنده:
 *  (A)  DisputeCommandService::resolveByAgreement — اسکرو در «یک تراکنش» آزاد/برگشت می‌شود
 *       (in_escrow و disputed؛ کیف=لجر؛ فراخوان دوم fail تمیز؛ شکست اسکرو fail-closed)
 *  (B)  InfluencerCommandService — رد سفارش/کرون: claim وضعیت + refund اتمیک
 *       (شکست refund → سفارش گیر نمی‌کند، وضعیت دست‌نخورده؛ حلقهٔ کرون با یک شکست نمی‌میرد)
 *  (C)  AdNotificationDispatcher — بچ گیرندگان دقیقاً به «واحدهای شارژشده» (consume['units']) برش می‌خورد
 *  (D)  Core\IdempotencyKey — helper فقط تراکنشِ خودش را rollback می‌کند؛ عملِ شکست کامل rollback،
 *       کلید retryable، بدون اجرای دوباره
 *  (E)  ScheduledPaymentService — اولین قفلِ کیف = قفل Redis درون withdraw (هم‌تراز الگوی غالب
 *       کدبیس)؛ بدون قفل ردیفِ DB پیش از آن (اثبات رفتاری: حین انتظار برای Redis، قفل ردیفِ
 *       کیف آزاد است) + مسیر موفق/موجودی‌ناکافی اتمیک
 *
 * جداسازی: سناریوهای مالی یا داخل تراکنشِ rollback-شونده‌اند یا با ردیف‌های یکتا
 * (TAG = verify8c1_*) روی DB زنده اجرا و در انتها صفر ردپا پاک می‌شوند.
 * پیش‌نیاز: پاک‌سازی ردپای اجرای نیمه‌کارهٔ قبلیِ همین تسک (tag قدیمی verify8c_*) —
 * کاربران/دستگاه‌ها/سفارش‌ها/اختلاف‌های سینتتیک جامانده که گاردهای «دادهٔ واقعی» را مسموم می‌کردند.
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
use Core\Database;
use Mockery as m;

$PASS = 0;
$FAIL = 0;

function ok(bool $cond, string $label): void
{
    global $PASS, $FAIL;
    if ($cond) {
        $PASS++;
        echo "  [PASS] {$label}\n";
    } else {
        $FAIL++;
        echo "  [FAIL] {$label}\n";
    }
}

function section(string $title): void
{
    echo "\n=== {$title} ===\n";
}

// هر استثنای فرار → exit 1 (الگوی 8-e/8-b)
set_exception_handler(function (\Throwable $e) {
    fwrite(STDERR, "FATAL: " . get_class($e) . ": {$e->getMessage()}\n" . $e->getTraceAsString() . "\n");
    exit(1);
});

$container = Container::getInstance();
/** @var Database $db */
$db = $container->make(Database::class);
$TAG = 'verify8c1';

// ── ابزار مشترک ─────────────────────────────────────────────────────────────

/** رجیستری ردیف‌های ساخته‌شده — پاک‌سازی دقیق با شناسه (بدون اتکای صرف به LIKE) */
$registry = [
    'users'       => [],
    'storyOrders' => [],
    'escrows'     => [],
    'holds'       => [],
    'disputes'    => [],
    'ads'         => [],
    'adEventsAd'  => [],
];
$idList = fn(array $xs): string => implode(',', array_map('intval', $xs)) ?: '0';

/** ساخت کاربر + کیف پول سینتتیک */
$verify8c1Seq = 0;
// 🛡 FIX 8-c1-verify: $TAG باید در use باشد — بدون آن ایمیل‌ها پیشوند نمی‌گرفتند و
// پاک‌سازی/رزیدوی مبتنی بر پیشوند (collectUserIdsByPrefix/residue) هیچ‌وقت آن‌ها را نمی‌یافت.
$makeUserWallet = function (Database $db, string $balanceIrt = '0', string $lockedIrt = '0') use (&$registry, &$verify8c1Seq, $TAG): int {
    $verify8c1Seq++;
    $email = "{$TAG}_u{$verify8c1Seq}_" . bin2hex(random_bytes(4)) . '@test.local';
    $db->execute("INSERT INTO users (email, status, role, created_at, updated_at) VALUES (?, 'active', 'user', NOW(), NOW())", [$email]);
    $userId = (int)$db->getPdo()->lastInsertId();
    $db->execute(
        "INSERT INTO wallets (user_id, balance_irt, locked_irt, balance_usdt, locked_usdt, is_frozen, created_at, updated_at)
         VALUES (?, ?, ?, 0, 0, 0, NOW(), NOW())",
        [$userId, $balanceIrt, $lockedIrt]
    );
    $registry['users'][] = $userId;
    return $userId;
};

/** ردیف hold کیف (الگوی دقیق findEscrowHoldTransaction: withdraw/pending/مبلغ/metadata/ref_id) */
$makeEscrowHold = function (Database $db, int $buyerId, int $orderId, string $amount) use (&$registry): string {
    $txId = 'hold8c1_' . bin2hex(random_bytes(8));
    $db->execute(
        "INSERT INTO transactions (transaction_id, user_id, type, currency, amount, balance_before, balance_after, status, ref_id, ref_type, metadata, ip_address, device_fingerprint, created_at, updated_at)
         VALUES (?, ?, 'withdraw', 'irt', ?, '0', '0', 'pending', ?, 'influencer_order', '{\"type\":\"influencer_escrow\"}', '127.0.0.1', 'verify8c1', NOW(), NOW())",
        [$txId, $buyerId, $amount, $orderId]
    );
    $registry['holds'][] = $txId;
    return $txId;
};

/**
 * پاهای لجرِ «موجودی اولیه» برای کیف‌های سینتتیک (الگوی verify_fix6a):
 * debit external_payment / credit wallet:{id} — تا verifyConsistency (credit−debit)
 * با موجودی seed شده همخوان شود. ردیف میزبان با device_fingerprint='verify8c1' تگ
 * می‌شود تا پاک‌سازی نهایی آن‌ها را بربخشد (داخل tx هم باشد یا commit شده).
 */
$seedLedgerLegs = function (Database $db, int $userId, string $amount): void {
    $txKey = "{$TAG}seed_" . bin2hex(random_bytes(6));
    // 🛡 FIX 8-c1-verify: fingerprint «یکتا per-user» — اگر همهٔ ردیف‌های seed یک fingerprint
    // مشترک می‌گرفتند، GraphAnalysisService::detectSybilNetwork (COUNT(DISTINCT user_id)>1
    // روی transactions ۳۰ روز) کاربران تست را «sybil» می‌شمرد و assert_fraud_allowed مسیر
    // scheduled_payment را block می‌کرد (در اجرای اول همین شد).
    $fp = "{$TAG}seed_{$userId}";
    $db->execute(
        "INSERT INTO transactions (transaction_id, user_id, type, currency, amount, status, ip_address, device_fingerprint, created_at, updated_at)
         VALUES (?, ?, 'deposit', 'irt', ?, 'completed', '127.0.0.1', ?, NOW(), NOW())",
        [$txKey, $userId, $amount, $fp]
    );
    $db->execute(
        "INSERT INTO ledger_entries (transaction_id, account, debit, credit, currency, description, created_at, updated_at)
         VALUES (?, 'external_payment', ?, 0, 'irt', 'verify8c1 seed', NOW(), NOW())",
        [$txKey, $amount]
    );
    $db->execute(
        "INSERT INTO ledger_entries (transaction_id, account, debit, credit, currency, description, created_at, updated_at)
         VALUES (?, ?, 0, ?, 'irt', 'verify8c1 seed', NOW(), NOW())",
        [$txKey, "wallet:{$userId}", $amount]
    );
};

$makeEscrow = function (Database $db, int $orderId, int $buyerId, int $sellerId, string $amount, string $status = 'in_escrow', string $orderType = 'influencer_order') use (&$registry): int {
    $db->execute(
        "INSERT INTO escrow_transactions (order_id, order_type, buyer_id, seller_id, amount, currency, status, held_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, 'irt', ?, NOW(), NOW(), NOW())",
        [(string)$orderId, $orderType, $buyerId, $sellerId, $amount, $status]
    );
    $escrowId = (int)$db->getPdo()->lastInsertId();
    $registry['escrows'][] = $escrowId;
    return $escrowId;
};

$makeStoryOrder = function (Database $db, int $buyerId, int $sellerId, string $price, string $earning, string $status, ?string $createdAt = null) use (&$registry): int {
    $db->execute(
        "INSERT INTO story_orders (customer_id, influencer_id, influencer_user_id, status, price, currency, influencer_earning, site_fee_percent, site_fee_amount, created_at, updated_at)
         VALUES (?, 0, ?, ?, ?, 'irt', ?, 20, ?, COALESCE(?, NOW()), NOW())",
        [$buyerId, $sellerId, $status, $price, $earning, bcsub($price, $earning, 4), $createdAt]
    );
    $orderId = (int)$db->getPdo()->lastInsertId();
    $registry['storyOrders'][] = $orderId;
    return $orderId;
};

// 🛡 FIX 8-c1-verify: $TAG در use (همان مشکل ایمیل — reason بدون پیشوند، cleanup/residue را می‌شکند)
$makeDispute = function (Database $db, int $orderId, int $buyerId, int $sellerId) use (&$registry, $TAG): int {
    $db->execute(
        "INSERT INTO disputes (ref_type, ref_id, user_id, target_user_id, status, reason, created_at, updated_at)
         VALUES ('influencer_order', ?, ?, ?, 'open_peer', '{$TAG} توافق آزمایشی', NOW(), NOW())",
        [$orderId, $buyerId, $sellerId]
    );
    $disputeId = (int)$db->getPdo()->lastInsertId();
    $registry['disputes'][] = $disputeId;
    return $disputeId;
};

/**
 * پاک‌سازی ردپا: (۱) اجرای نیمه‌کارهٔ قبلی همین تسک (tag قدیمی verify8c_* که cleanup آن
 * اجرا نشد) و (۲) سناریوهای خودِ این اسکریپت (TAG=verify8c1) — بر اساس شناسه‌های
 * رجیستری + نشانگرهای متنی.
 */
$collectUserIdsByPrefix = function (Database $db, string $like): array {
    return array_map('intval', array_column(
        $db->fetchAll("SELECT id FROM users WHERE email LIKE ?", [$like]) ?: [],
        'id'
    ));
};
$cleanupUsers = function (array $userIds) use ($db, $idList): void {
    if (!$userIds) {
        return;
    }
    $userIds = array_map('intval', $userIds);
    $userList = $idList($userIds);
    $orderIds = array_map('intval', array_column(
        $db->fetchAll("SELECT id FROM story_orders WHERE customer_id IN ({$userList}) OR influencer_user_id IN ({$userList})") ?: [],
        'id'
    ));
    $escrowIds = array_map('intval', array_column(
        $db->fetchAll("SELECT id FROM escrow_transactions WHERE buyer_id IN ({$userList}) OR seller_id IN ({$userList})") ?: [],
        'id'
    ));
    $escrowList = $idList($escrowIds);
    $orderList = $idList($orderIds);
    $adIds = array_map('intval', array_column(
        $db->fetchAll("SELECT id FROM ads WHERE user_id IN ({$userList})") ?: [],
        'id'
    ));
    $adList = $idList($adIds);

    // لجر + تراکنش‌های وابسته به کاربران سینتتیک
    $db->execute("DELETE le FROM ledger_entries le JOIN transactions t ON t.transaction_id = le.transaction_id WHERE t.user_id IN ({$userList})", []);
    foreach (['escrow_audit', 'escrow_logs'] as $tbl) {
        try {
            if ($escrowList !== '0') {
                $db->execute("DELETE FROM `{$tbl}` WHERE escrow_id IN ({$escrowList})", []);
            }
        } catch (\Throwable) {
        }
    }
    if ($adList !== '0') {
        $db->execute("DELETE FROM ad_delivery_events WHERE ad_id IN ({$adList})", []);
        $db->execute("DELETE FROM ads WHERE id IN ({$adList})", []);
    }
    $db->execute("DELETE FROM transactions WHERE user_id IN ({$userList})", []);
    if ($escrowList !== '0') {
        $db->execute("DELETE FROM escrow_transactions WHERE id IN ({$escrowList})", []);
    }
    if ($orderList !== '0') {
        $db->execute("DELETE FROM story_orders WHERE id IN ({$orderList})", []);
    }
    $db->execute("DELETE FROM disputes WHERE user_id IN ({$userList}) OR target_user_id IN ({$userList})", []);
    $db->execute("DELETE FROM notifications WHERE user_id IN ({$userList})", []);
    $db->execute("DELETE FROM outbox_events WHERE payload LIKE ?", ["%{$GLOBALS['TAGCLEAN']}%"]);
    $db->execute("DELETE FROM idempotency_keys WHERE user_id IN ({$userList}) OR `key` LIKE ?", [$GLOBALS['TAGCLEAN'] . '%']);
    $db->execute("DELETE FROM scheduled_payments WHERE user_id IN ({$userList})", []);
    foreach (['fraud_calculation_logs', 'user_fraud_flags', 'velocity_limits', 'fraud_alerts', 'fraud_logs'] as $tbl) {
        try {
            $db->execute("DELETE FROM `{$tbl}` WHERE user_id IN ({$userList})", []);
        } catch (\Throwable) {
        }
    }
    $db->execute("DELETE FROM user_devices WHERE user_id IN ({$userList})", []);
    $db->execute("DELETE FROM wallets WHERE user_id IN ({$userList})", []);
    $db->execute("DELETE FROM users WHERE id IN ({$userList})", []);
};

// پاک‌سازی ردپای اجرای نیمه‌کارهٔ قبلی (verify8c_537997_* و مشابه) + اجراهای قبلی خودمان
$GLOBALS['TAGCLEAN'] = 'verify8c';
$legacyIds = array_merge(
    $collectUserIdsByPrefix($db, 'verify8c\_%'),
    $collectUserIdsByPrefix($db, 'verify8c1\_%')
);
$cleanupUsers($legacyIds);
$db->execute("DELETE FROM disputes WHERE reason LIKE 'verify8c%'", []);
$db->execute("DELETE FROM idempotency_keys WHERE `key` LIKE 'verify8c%' OR action LIKE 'verify8c%'", []);
$db->execute("DELETE FROM ads WHERE title LIKE 'verify8c\\_%'", []);
$db->execute("DELETE FROM outbox_events WHERE payload LIKE '%verify8c%'", []);
$db->execute("DELETE FROM notifications WHERE title LIKE '%verify8c%'", []);

// 🛡 FIX-A24b-04: هیچ sweep سراسری روی lock:wallet:* / lock:idempotency_lock:* انجام
// نمی‌شود — این‌ها قفل‌های توزیع‌شدهٔ زندهٔ سیستم‌اند (اولین گارد هم‌زمانیِ کیف/ایدهمپوتنسی)
// و حذف‌شان در استارتاپ، پنجرهٔ double-spend/double-settle برای worker/cron های هم‌زمان
// باز می‌کند. قفل‌ها TTLدارند (DistributedLockService: defaultTTL=30s) و ماندهٔ اجرای
// کرش‌شده خودبه‌خود منقضی می‌شود؛ در رقابت هم DistributedLockService خودش wait/retry
// می‌کند. تنها کلیدی که پاک می‌شود قفلِ خودِ سناریوی (C) این تست است
// (AdNotificationDispatcher با TTL 300s) — همان کلیدی که این اسکریپت acquire می‌کند.
try {
    $redis = $container->make(\Core\Redis::class);
    if ($redis->isAvailable()) {
        $redis->del('lock:ad_notification_process');
    }
} catch (\Throwable) {
    // Redis در دسترس نیست — تست‌های وابسته به Redis خودشان fail می‌شوند
}

// پاک‌سازی نهایی (پس از همهٔ سناریوها) — صفر ردپا
// 🛡 FIX 8-c1-verify: $registry باید «با ارجاع» گرفته شود — capture by-value یعنی
// داخل closure همیشه رجیستریِ خالیِ لحظهٔ تعریف دیده می‌شد و پاک‌سازی مبتنی بر
// رجیستری عملاً no-op بود (ریشهٔ ۶ ردپای FAIL در اجرای اول).
$finalCleanup = function () use ($db, &$registry, $idList, $cleanupUsers, $collectUserIdsByPrefix, $TAG): void {
    $GLOBALS['TAGCLEAN'] = $TAG;
    $ownIds = array_unique(array_merge($registry['users'], $collectUserIdsByPrefix($db, "{$TAG}\\_%")));
    $cleanupUsers($ownIds);

    $holdList = implode(',', array_map(fn($x) => $db->getPdo()->quote((string)$x), $registry['holds'])) ?: "''";
    $db->execute("DELETE le FROM ledger_entries le JOIN transactions t ON t.transaction_id = le.transaction_id WHERE le.transaction_id IN ({$holdList})", []);
    $db->execute("DELETE FROM transactions WHERE transaction_id IN ({$holdList})", []);

    $escrowList = $idList($registry['escrows']);
    $orderList = $idList($registry['storyOrders']);
    $disputeList = $idList($registry['disputes']);
    $adList = $idList($registry['ads']);
    if ($adList !== '0') {
        $db->execute("DELETE FROM ad_delivery_events WHERE ad_id IN ({$adList})", []);
        $db->execute("DELETE FROM ads WHERE id IN ({$adList})", []);
    }
    if ($escrowList !== '0') {
        foreach (['escrow_audit', 'escrow_logs'] as $tbl) {
            try {
                $db->execute("DELETE FROM `{$tbl}` WHERE escrow_id IN ({$escrowList})", []);
            } catch (\Throwable) {
            }
        }
        $db->execute("DELETE FROM escrow_transactions WHERE id IN ({$escrowList})", []);
    }
    if ($orderList !== '0') {
        $db->execute("DELETE FROM story_orders WHERE id IN ({$orderList})", []);
    }
    if ($disputeList !== '0') {
        $db->execute("DELETE FROM disputes WHERE id IN ({$disputeList})", []);
    }
    $db->execute("DELETE FROM idempotency_keys WHERE `key` LIKE ?", [$TAG . '%']);
    $db->execute("DELETE FROM outbox_events WHERE payload LIKE ?", ["%{$TAG}%"]);
    $db->execute("DELETE FROM notifications WHERE title LIKE ?", ["%{$TAG}%"]);
    $db->execute("DELETE FROM transactions WHERE device_fingerprint = 'verify8c1' OR device_fingerprint LIKE '{$TAG}seed\\_%' OR device_fingerprint = 'verify8c'", []);
    $db->execute("DELETE le FROM ledger_entries le JOIN transactions t ON t.transaction_id = le.transaction_id WHERE t.device_fingerprint = 'verify8c1' OR t.device_fingerprint LIKE '{$TAG}seed\\_%' OR t.device_fingerprint = 'verify8c'", []);
};

$GLOBALS['TAGCLEAN'] = $TAG;

// ═════════════════════════════════════════════════════════════════════════════
section('(A) resolveByAgreement — favor_influencer روی escrow سالم: آزادسازی اتمیک، کیف=لجر');
{
    $buyer  = $makeUserWallet($db, '0', '1000.0000'); // خریدار: وجه سفارش قفل است
    $seller = $makeUserWallet($db, '0', '0');

    $orderId   = $makeStoryOrder($db, $buyer, $seller, '1000.0000', '800.0000', 'in_escrow');
    $escrowId  = $makeEscrow($db, $orderId, $buyer, $seller, '1000.00000000', 'in_escrow');
    $holdTxId  = $makeEscrowHold($db, $buyer, $orderId, '1000.00000000');
    $disputeId = $makeDispute($db, $orderId, $buyer, $seller);

    /** @var \App\Services\Dispute\DisputeCommandService $svc */
    $svc = $container->make(\App\Services\Dispute\DisputeCommandService::class);
    $result = $svc->resolveByAgreement($disputeId, $buyer, 'توافق طرفین: سفارش انجام شد', 'favor_influencer');
    ok(($result['success'] ?? null) === true, 'resolveByAgreement موفق | ' . (string)($result['message'] ?? ''));

    $escrowRow = $db->fetch("SELECT status, amount FROM escrow_transactions WHERE id = ?", [$escrowId]);
    ok($escrowRow !== null && $escrowRow->status === 'released', 'اسکرو در همان تراکنش released شد | ' . (string)($escrowRow->status ?? 'MISSING'));

    $disputeRow = $db->fetch("SELECT status, resolved_by, resolved_at FROM disputes WHERE id = ?", [$disputeId]);
    ok($disputeRow !== null && $disputeRow->status === 'resolved_peer', 'dispute به resolved_peer رفت | ' . (string)($disputeRow->status ?? 'MISSING'));
    ok($disputeRow !== null && (int)$disputeRow->resolved_by === $buyer, 'resolved_by = طرفِ توافق‌کننده');

    $orderRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderId]);
    ok($orderRow !== null && $orderRow->status === 'completed', 'سفارش هم‌تراز با سرنوشت اسکرو (completed) | ' . (string)($orderRow->status ?? 'MISSING'));

    $wBuyer  = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer]);
    $wSeller = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$seller]);
    ok(bccomp((string)$wBuyer->locked_irt, '0', 4) === 0 && bccomp((string)$wBuyer->balance_irt, '0', 4) === 0, 'کیف خریدار: locked 1000→0 (وجه به فروشنده آزاد شد، نه برگشت به خودش)');
    ok(bccomp((string)$wSeller->balance_irt, '800', 4) === 0, 'سهم اینفلوئنسر دقیقاً 800 واریز شد | ' . (string)$wSeller->balance_irt);

    $holdRow = $db->fetch("SELECT status FROM transactions WHERE transaction_id = ?", [$holdTxId]);
    ok($holdRow !== null && $holdRow->status === 'completed', 'hold خریدار نهایی (completed) شد — بدون پولِ معلق');

    // دو-ورودیت دفتر کل: موجودی کیف = credit − debit حساب wallet:{id}
    $recon = $container->make(\App\Services\ReconciliationService::class);
    $rSeller = $recon->verifyConsistency($seller, 'irt');
    $rBuyer  = $recon->verifyConsistency($buyer, 'irt');
    ok(($rSeller['valid'] ?? null) === true, 'ledger consistency فروشنده (wallet=credit−debit) | ' . (string)($rSeller['message'] ?? ''));
    ok(($rBuyer['valid'] ?? null) === true, 'ledger consistency خریدار | ' . (string)($rBuyer['message'] ?? ''));

    // فراخوان دوم: پروندهٔ بسته‌شده → fail تمیز و بدون هیچ حرکت پولی جدید
    $txCountBefore = (int)$db->fetchColumn("SELECT COUNT(*) FROM transactions");
    $second = $svc->resolveByAgreement($disputeId, $buyer, 'دوباره', 'favor_influencer');
    $txCountAfter = (int)$db->fetchColumn("SELECT COUNT(*) FROM transactions");
    ok(($second['success'] ?? null) === false, 'resolve دوم روی پروندهٔ بسته‌شده شکست تمیز | ' . (string)($second['message'] ?? ''));
    ok($txCountBefore === $txCountAfter, 'فراخوان دوم هیچ تراکنش/حرکت پولی جدیدی نساخت (بدون پرداخت دوبل)');
}

// ═════════════════════════════════════════════════════════════════════════════
section('(A-b) resolveByAgreement — favor_customer: برگشت کامل وجه قفل‌شده به خریدار');
{
    $buyer  = $makeUserWallet($db, '0', '500.0000');
    $seller = $makeUserWallet($db, '0', '0');

    $orderId   = $makeStoryOrder($db, $buyer, $seller, '500.0000', '400.0000', 'in_escrow');
    $escrowId  = $makeEscrow($db, $orderId, $buyer, $seller, '500.00000000', 'in_escrow');
    $holdTxId  = $makeEscrowHold($db, $buyer, $orderId, '500.00000000');
    $disputeId = $makeDispute($db, $orderId, $buyer, $seller);

    $svc = $container->make(\App\Services\Dispute\DisputeCommandService::class);
    $result = $svc->resolveByAgreement($disputeId, $seller, 'توافق طرفین: سفارش انجام نشد', 'favor_customer');
    ok(($result['success'] ?? null) === true, 'favor_customer موفق | ' . (string)($result['message'] ?? ''));

    $escrowRow = $db->fetch("SELECT status FROM escrow_transactions WHERE id = ?", [$escrowId]);
    ok($escrowRow !== null && $escrowRow->status === 'refunded', 'اسکرو به refunded رفت | ' . (string)($escrowRow->status ?? 'MISSING'));

    $w = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer]);
    ok(bccomp((string)$w->balance_irt, '500', 4) === 0 && bccomp((string)$w->locked_irt, '0', 4) === 0, 'وجه قفل‌شده 500 کامل به balance خریدار برگشت | balance=' . (string)$w->balance_irt . ' locked=' . (string)$w->locked_irt);

    $holdRow = $db->fetch("SELECT status FROM transactions WHERE transaction_id = ?", [$holdTxId]);
    ok($holdRow !== null && $holdRow->status === 'cancelled', 'hold خریدار cancelled شد (چرخهٔ refund کامل)');

    $recon = $container->make(\App\Services\ReconciliationService::class);
    $r = $recon->verifyConsistency($buyer, 'irt');
    ok(($r['valid'] ?? null) === true, 'ledger consistency خریدار پس از refund | ' . (string)($r['message'] ?? ''));

    $disputeRow = $db->fetch("SELECT status FROM disputes WHERE id = ?", [$disputeId]);
    ok($disputeRow !== null && $disputeRow->status === 'resolved_peer', 'dispute resolved_peer | ' . (string)($disputeRow->status ?? 'MISSING'));
    $orderRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderId]);
    ok($orderRow !== null && $orderRow->status === 'refunded', 'سفارش refunded | ' . (string)($orderRow->status ?? 'MISSING'));
}

// ═════════════════════════════════════════════════════════════════════════════
section('(A-c) resolveByAgreement روی escrow «disputed» (جریان واقعی buyerDispute) — هر دو رأی تسویه می‌شوند');
{
    // favor_influencer روی اسکروی disputed → مسیر resolveDisputedEscrow (refundPercent=0)
    $buyer  = $makeUserWallet($db, '0', '700.0000');
    $seller = $makeUserWallet($db, '0', '0');
    $orderId   = $makeStoryOrder($db, $buyer, $seller, '700.0000', '560.0000', 'dispute');
    $escrowId  = $makeEscrow($db, $orderId, $buyer, $seller, '700.00000000', 'disputed');
    $makeEscrowHold($db, $buyer, $orderId, '700.00000000');
    $disputeId = $makeDispute($db, $orderId, $buyer, $seller);

    $svc = $container->make(\App\Services\Dispute\DisputeCommandService::class);
    $result = $svc->resolveByAgreement($disputeId, $buyer, 'توافق: کار انجام شد', 'favor_influencer');
    ok(($result['success'] ?? null) === true, 'favor_influencer روی اسکروی disputed موفق | ' . (string)($result['message'] ?? ''));
    $escrowRow = $db->fetch("SELECT status, amount FROM escrow_transactions WHERE id = ?", [$escrowId]);
    ok($escrowRow !== null && $escrowRow->status === 'released' && bccomp((string)$escrowRow->amount, '0', 8) === 0, 'اسکروی disputed آزاد شد (amount=0) | ' . (string)($escrowRow->status ?? 'MISSING'));
    $wS = $db->fetch("SELECT balance_irt FROM wallets WHERE user_id = ?", [$seller]);
    $wB = $db->fetch("SELECT locked_irt FROM wallets WHERE user_id = ?", [$buyer]);
    ok(bccomp((string)$wS->balance_irt, '700', 4) === 0 && bccomp((string)$wB->locked_irt, '0', 4) === 0, 'کل وجه 700 به فروشنده آزاد شد و locked خریدار صفر شد');
    $dRow = $db->fetch("SELECT status FROM disputes WHERE id = ?", [$disputeId]);
    ok($dRow !== null && $dRow->status === 'resolved_peer', 'dispute resolved_peer (مسیر disputed)');
    $oRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderId]);
    ok($oRow !== null && $oRow->status === 'completed', 'سفارش completed (مسیر disputed)');

    // favor_customer روی اسکروی disputed → مسیر resolveDisputedEscrow (refundPercent=100)
    $buyer2  = $makeUserWallet($db, '0', '600.0000');
    $seller2 = $makeUserWallet($db, '0', '0');
    $orderId2   = $makeStoryOrder($db, $buyer2, $seller2, '600.0000', '480.0000', 'dispute');
    $escrowId2  = $makeEscrow($db, $orderId2, $buyer2, $seller2, '600.00000000', 'disputed');
    $hold2      = $makeEscrowHold($db, $buyer2, $orderId2, '600.00000000');
    $disputeId2 = $makeDispute($db, $orderId2, $buyer2, $seller2);

    $result2 = $svc->resolveByAgreement($disputeId2, $seller2, 'توافق: کار انجام نشد', 'favor_customer');
    ok(($result2['success'] ?? null) === true, 'favor_customer روی اسکروی disputed موفق | ' . (string)($result2['message'] ?? ''));
    $escrowRow2 = $db->fetch("SELECT status, amount FROM escrow_transactions WHERE id = ?", [$escrowId2]);
    ok($escrowRow2 !== null && $escrowRow2->status === 'refunded' && bccomp((string)$escrowRow2->amount, '0', 8) === 0, 'اسکروی disputed به خریدار برگشت | ' . (string)($escrowRow2->status ?? 'MISSING'));
    $wB2 = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer2]);
    ok(bccomp((string)$wB2->balance_irt, '600', 4) === 0 && bccomp((string)$wB2->locked_irt, '0', 4) === 0, '600 کامل به balance خریدار برگشت (locked→balance)');
    $holdRow2 = $db->fetch("SELECT status FROM transactions WHERE transaction_id = ?", [$hold2]);
    ok($holdRow2 !== null && $holdRow2->status === 'cancelled', 'hold خریدار cancelled (مسیر disputed)');
}

// ═════════════════════════════════════════════════════════════════════════════
section('(A-d) resolveByAgreement fail-closed — اختلاف بدون اسکرو: هیچ چیزی persist نمی‌شود');
{
    $buyer  = $makeUserWallet($db, '0', '100.0000');
    $seller = $makeUserWallet($db, '0', '0');
    $o2 = $makeStoryOrder($db, $buyer, $seller, '100.0000', '80.0000', 'in_escrow');
    $d2 = $makeDispute($db, $o2, $buyer, $seller);
    // عمداً هیچ escrow_transactions ای برای این سفارش ساخته نمی‌شود

    $sellerBalBefore = (string)$db->fetch("SELECT balance_irt FROM wallets WHERE user_id = ?", [$seller])->balance_irt;
    $escrowCountBefore = (int)$db->fetchColumn("SELECT COUNT(*) FROM escrow_transactions WHERE buyer_id = ? OR seller_id = ?", [$buyer, $seller]);
    $disputeBefore = (string)$db->fetch("SELECT status FROM disputes WHERE id = ?", [$d2])->status;

    $svc = $container->make(\App\Services\Dispute\DisputeCommandService::class);
    $failRes = null;
    try {
        $failRes = $svc->resolveByAgreement($d2, $buyer, 'توافق بی‌اسکرو', 'favor_influencer');
    } catch (\Throwable $e) {
        ok(false, 'شکست اسکرو نباید به‌صورت استثنای خام به کنترلر برسد | ' . get_class($e) . ': ' . $e->getMessage());
    }
    ok(is_array($failRes) && ($failRes['success'] ?? null) === false, 'شکست اسکرو → پیام صادقانهٔ شکست به caller (بدون استثنای خام) | ' . (string)($failRes['message'] ?? ''));

    $disputeAfter = (string)$db->fetch("SELECT status FROM disputes WHERE id = ?", [$d2])->status;
    $orderAfter   = (string)$db->fetch("SELECT status FROM story_orders WHERE id = ?", [$o2])->status;
    $escrowCountAfter = (int)$db->fetchColumn("SELECT COUNT(*) FROM escrow_transactions WHERE buyer_id = ? OR seller_id = ?", [$buyer, $seller]);
    $sellerBalAfter = (string)$db->fetch("SELECT balance_irt FROM wallets WHERE user_id = ?", [$seller])->balance_irt;
    ok($disputeAfter === $disputeBefore, 'fail-closed: dispute همچنان open_peer | ' . $disputeAfter);
    ok($orderAfter === 'in_escrow', 'fail-closed: سفارش دست‌نخورده | ' . $orderAfter);
    ok($escrowCountBefore === $escrowCountAfter, 'fail-closed: هیچ ردیف اسکروی جدیدی ساخته نشد');
    ok($sellerBalAfter === $sellerBalBefore, 'fail-closed: هیچ پولی جابه‌جا نشد');
}

// ═════════════════════════════════════════════════════════════════════════════
section('(B) InfluencerCommandService::respondToOrder — شکست refund → سفارش گیر نمی‌کند؛ موفقیت → refund واقعی');
{
    $influencerSvc = $container->make(\App\Services\Influencer\InfluencerCommandService::class);

    // (a) سناریوی شکست: سفارش pending بدون اسکرو → refund می‌ترکد → rollback کامل → وضعیت دست‌نخورده
    $buyer  = $makeUserWallet($db, '0', '300.0000');
    $seller = $makeUserWallet($db, '0', '0');
    $orderFail = $makeStoryOrder($db, $buyer, $seller, '300.0000', '240.0000', 'pending');
    // عمداً بدون escrow_transactions → refundInfluencerOrderFunds شکست می‌خورد

    $resFail = $influencerSvc->respondToOrder($orderFail, $seller, 'reject', 'برای تست شکست');
    ok(($resFail['success'] ?? null) === false, 'ردِ سفارش با شکست refund → شکست صریح به caller | ' . (string)($resFail['message'] ?? ''));
    $statusAfterFail = (string)$db->fetch("SELECT status, rejection_reason FROM story_orders WHERE id = ?", [$orderFail])->status ?? '';
    $statusRow = $db->fetch("SELECT status, rejection_reason FROM story_orders WHERE id = ?", [$orderFail]);
    ok($statusRow !== null && $statusRow->status === 'pending', 'سفارش گیر نکرد: وضعیت همچنان pending (نیمه‌وضعیت ممنوع) | ' . (string)($statusRow->status ?? ''));
    ok($statusRow !== null && ($statusRow->rejection_reason === null || $statusRow->rejection_reason === ''), 'rejection_reason هم rollback شده (وضعیت کاملاً پیش از عملیات)');

    // (b) سناریوی موفق: رد سفارش با اسکرو سالم → پول واقعاً به خریدار برمی‌گردد
    $buyer2  = $makeUserWallet($db, '0', '450.0000');
    $seller2 = $makeUserWallet($db, '0', '0');
    $orderOk = $makeStoryOrder($db, $buyer2, $seller2, '450.0000', '360.0000', 'pending');
    $escrowId2 = $makeEscrow($db, $orderOk, $buyer2, $seller2, '450.00000000', 'in_escrow');
    $holdTxId2 = $makeEscrowHold($db, $buyer2, $orderOk, '450.00000000');

    $resOk = $influencerSvc->respondToOrder($orderOk, $seller2, 'reject', 'تست موفق');
    ok(($resOk['success'] ?? null) === true, 'ردِ سفارش با refund موفق | ' . (string)($resOk['message'] ?? ''));

    $orderRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderOk]);
    ok($orderRow !== null && $orderRow->status === 'refunded', 'وضعیت نهایی سفارش refunded | ' . (string)($orderRow->status ?? 'MISSING'));
    $escrowRow = $db->fetch("SELECT status FROM escrow_transactions WHERE id = ?", [$escrowId2]);
    ok($escrowRow !== null && $escrowRow->status === 'refunded', 'اسکرو سفارش ردشده refunded شد | ' . (string)($escrowRow->status ?? 'MISSING'));
    $w2 = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer2]);
    ok(bccomp((string)$w2->balance_irt, '450', 4) === 0 && bccomp((string)$w2->locked_irt, '0', 4) === 0, 'وجه 450 به کیف خریدار برگشت (locked→balance) | balance=' . (string)$w2->balance_irt);
    $holdRow2 = $db->fetch("SELECT status FROM transactions WHERE transaction_id = ?", [$holdTxId2]);
    ok($holdRow2 !== null && $holdRow2->status === 'cancelled', 'hold خریدار cancelled شد');

    $recon = $container->make(\App\Services\ReconciliationService::class);
    $r2 = $recon->verifyConsistency($buyer2, 'irt');
    ok(($r2['valid'] ?? null) === true, 'ledger consistency خریدار پس از refund سفارش ردشده | ' . (string)($r2['message'] ?? ''));

    // (c) گارد claim: سفارشی که وضعیتش رقیب عوض کرده → رد، بدون هیچ refund ای
    $buyer3  = $makeUserWallet($db, '0', '50.0000');
    $seller3 = $makeUserWallet($db, '0', '0');
    $orderAccepted = $makeStoryOrder($db, $buyer3, $seller3, '50.0000', '40.0000', 'accepted');
    $resRace = $influencerSvc->respondToOrder($orderAccepted, $seller3, 'reject', 'تست رقابت');
    ok(($resRace['success'] ?? null) === false, 'رد سفارش در وضعیت غیرقابل‌رد (accepted) رد می‌شود | ' . (string)($resRace['message'] ?? ''));
    ok((string)$db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderAccepted])->status === 'accepted', 'وضعیت سفارش accepted دست‌نخورده ماند');
}

// ═════════════════════════════════════════════════════════════════════════════
section('(B-c) کرون processExpiredPendingAcceptance — refund اتمیک + حلقه با یک شکست نمی‌میرد');
{
    $hours = (int)(is_numeric(setting('story_accept_deadline_hours', 12)) ? setting('story_accept_deadline_hours', 12) : 12);
    $expiredBefore = (int)$db->fetchColumn(
        "SELECT COUNT(*) FROM story_orders WHERE status IN ('pending','paid','pending_acceptance') AND created_at <= DATE_SUB(NOW(), INTERVAL ? HOUR)",
        [$hours]
    );
    if ($expiredBefore > 0) {
        echo "  [PASS-note] اجرای زندهٔ کرون با {$expiredBefore} سفارش واقعیِ منقضی انجام نشد (حفظ دادهٔ واقعی) — مسیر refund همان respondToOrder بخش (B) است.\n";
    } else {
        $influencerSvc = $container->make(\App\Services\Influencer\InfluencerCommandService::class);
        $oldStamp = date('Y-m-d H:i:s', time() - max($hours + 2, 13) * 3600);

        $buyerA  = $makeUserWallet($db, '0', '200.0000');
        $sellerA = $makeUserWallet($db, '0', '0');
        $orderA = $makeStoryOrder($db, $buyerA, $sellerA, '200.0000', '160.0000', 'pending', $oldStamp);
        $makeEscrow($db, $orderA, $buyerA, $sellerA, '200.00000000', 'in_escrow');
        $makeEscrowHold($db, $buyerA, $orderA, '200.00000000');

        $buyerB  = $makeUserWallet($db, '0', '100.0000');
        $sellerB = $makeUserWallet($db, '0', '0');
        $orderB = $makeStoryOrder($db, $buyerB, $sellerB, '100.0000', '80.0000', 'pending', $oldStamp);
        // بدون اسکرو → refundB می‌ترکد → claim هم rollback؛ حلقه باید ادامه یابد

        $count = $influencerSvc->processExpiredPendingAcceptance();
        $rowA = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderA]);
        $rowB = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderB]);
        $wA = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyerA]);
        $wB = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyerB]);
        ok($count >= 1, 'کرون سفارش‌های منقضی را پردازش کرد | count=' . $count);
        ok($rowA !== null && $rowA->status === 'refunded' && bccomp((string)$wA->balance_irt, '200', 4) === 0, 'کرون: سفارش منقضیِ دارای اسکرو → refunded + وجه برگشت | status=' . (string)($rowA->status ?? '?') . ' balance=' . (string)$wA->balance_irt);
        ok($rowB !== null && $rowB->status === 'pending' && (string)$wB->locked_irt === '100.00000000', 'کرون: سفارش منقضیِ بی‌اسکرو → گیر نکرد (هم‌چنان pending، locked دست‌نخورده) | status=' . (string)($rowB->status ?? '?'));
        ok($count >= 1 && $rowB !== null && $rowB->status === 'pending', 'شکست refundِ سفارش B حلقهٔ کرون را نکشت (سفارش A همچنان پردازش و تسویه شد)');
    }
}

// ═════════════════════════════════════════════════════════════════════════════
section('(C) AdNotificationDispatcher — بچ گیرندگان دقیقاً به «واحدهای شارژشده» برش می‌خورد');
{
    $db->beginTransaction();
    try {
        // ۱۰۰ گیرندهٔ سینتتیک (پس از pre-cleanup، کل کاندیدهای FCM زنده همین‌ها هستند)
        $GLOBALS['TAGCLEAN'] = $TAG;
        $seq = 0;
        $values = [];
        for ($i = 1; $i <= 100; $i++) {
            $values[] = "('{$TAG}_aduser{$i}_" . bin2hex(random_bytes(3)) . "@test.local', 'active', 'user', NOW(), NOW())";
        }
        $db->execute("INSERT INTO users (email, status, role, created_at, updated_at) VALUES " . implode(',', $values), []);
        $minId = (int)$db->fetchColumn("SELECT MIN(id) FROM users WHERE email LIKE ?", ["{$TAG}_aduser%"]);
        $maxId = (int)$db->fetchColumn("SELECT MAX(id) FROM users WHERE email LIKE ?", ["{$TAG}_aduser%"]);
        $adUserIds = range($minId, $maxId);
        $registry['users'] = array_merge($registry['users'], $adUserIds);
        $devValues = array_map(fn($uid) => "({$uid}, 'fcm_{$TAG}_token_{$uid}_abcdefghijklmnop', 'android', NOW(), NOW(), NOW())", $adUserIds);
        $db->execute("INSERT INTO user_devices (user_id, fcm_token, platform, last_activity, created_at, updated_at) VALUES " . implode(',', $devValues), []);
        ok(count($adUserIds) === 100, '۱۰۰ گیرندهٔ سینتتیک با FCM آماده شد | ids=' . $minId . '..' . $maxId);

        // کمپین نوتیفیکیشن فعال (adA) — برای سناریوهای mock
        $db->execute(
            "INSERT INTO ads (user_id, title, type, status, total_budget, remaining_budget, spent_budget, restrictions, link, currency, created_at, updated_at)
             VALUES (?, ?, 'notification', 'active', 1000000, 1000000, 0, ?, '#', 'irt', NOW(), NOW())",
            [$minId, "{$TAG}_campaign_mock", json_encode(['push_body' => 'بدنهٔ آزمایشی verify8c1', 'last_processed_user_id' => 0], JSON_UNESCAPED_UNICODE)]
        );
        $adId = (int)$db->getPdo()->lastInsertId();
        $registry['ads'][] = $adId;

        $expectedBatch = array_map('intval', array_column(
            $db->fetchAll(
                "SELECT DISTINCT u.id FROM users u
                 JOIN user_devices ud ON u.id = ud.user_id
                 WHERE ud.fcm_token IS NOT NULL AND LENGTH(ud.fcm_token) > 10 AND u.status = 'active' AND u.id > 0
                 ORDER BY u.id ASC LIMIT 100", []
            ) ?: [], 'id'
        ));
        ok(count($expectedBatch) === 100 && $expectedBatch === $adUserIds, 'بچِ ۱۰۰ گیرنده‌ای دقیقاً برابر کاربران سینتتیک است (کاندیدای دیگری در DB نیست)');

        $makeDispatcher = function (array $consumeResult, array &$sentBatches, array &$consumeCalls) use ($container, $db, $adId, $TAG) {
            $db->execute(
                "UPDATE ads SET restrictions = ? WHERE id = ?",
                [json_encode(['push_body' => 'بدنهٔ آزمایشی verify8c1', 'last_processed_user_id' => 0], JSON_UNESCAPED_UNICODE), $adId]
            );
            $notificationService = m::mock(\App\Services\Notification\NotificationService::class);
            $notificationService->shouldReceive('sendBulk')->andReturnUsing(function (...$args) use (&$sentBatches) {
                $sentBatches[] = ['ad_id' => (int)($args[4]['ad_id'] ?? 0), 'ids' => array_map('intval', $args[0])];
                return count($args[0]);
            });
            $budget = m::mock(\App\Services\Ads\AdsBudgetSettlementService::class);
            $budget->shouldReceive('consumeDeliveryBudget')->andReturnUsing(function (...$args) use (&$consumeCalls, $consumeResult) {
                $consumeCalls[] = ['units' => $args[3], 'idem' => $args[6] ?? null];
                return $consumeResult;
            });
            $budget->shouldReceive('refundRemainingBudget')->andReturn(true);
            return new \App\Services\AdNotificationDispatcher(
                $container->make(\App\Contracts\LoggerInterface::class),
                $container->make(\Core\Cache::class),
                $container->make(Database::class),
                $notificationService,
                $budget
            );
        };

        // حالت ۱: شارژ فقط ۶۰ واحد از ۱۰۰ → باید دقیقاً ۶۰ گیرندهٔ اولِ همان بچ ارسال شود
        $sentBatches = [];
        $consumeCalls = [];
        $d1 = $makeDispatcher(['success' => true, 'duplicate' => false, 'units' => 60, 'amount' => '60'], $sentBatches, $consumeCalls);
        $stats1 = $d1->processAdNotifications();
        ok(count($consumeCalls) === 1 && (float)$consumeCalls[0]['units'] === 100.0, 'consumeDeliveryBudget با units=100 (کل بچ) درخواست شد | units=' . (string)($consumeCalls[0]['units'] ?? '-'));
        ok(count($sentBatches) === 1 && count($sentBatches[0]['ids']) === 60, 'ارسال دقیقاً به ۶۰ گیرندهٔ پرداخت‌شده محدود شد (قبلاً ۱۰۰ نوتیف با شارژ ۶۰) | sent=' . (string)count($sentBatches[0]['ids'] ?? []));
        ok(($sentBatches[0]['ids'] ?? []) === array_slice($expectedBatch, 0, 60), 'برش روی ۶۰ گیرندهٔ اولِ همان بچِ keyset (u.id ASC) است');
        ok((int)($stats1['total_sent'] ?? 0) === 60, 'آمار total_sent=60 | ' . (string)($stats1['total_sent'] ?? -1));

        // حالت ۲: شارژ کامل ۱۰۰ → هر ۱۰۰ گیرنده
        $sentBatches = [];
        $consumeCalls = [];
        $d2 = $makeDispatcher(['success' => true, 'duplicate' => false, 'units' => 100, 'amount' => '100'], $sentBatches, $consumeCalls);
        $d2->processAdNotifications();
        ok(count($sentBatches) === 1 && count($sentBatches[0]['ids']) === 100, 'با شارژ کامل ۱۰۰ واحد، هر ۱۰۰ گیرنده ارسال می‌شوند | sent=' . (string)count($sentBatches[0]['ids'] ?? []));

        // حالت ۳: بچ duplicate → هیچ ارسالی
        $sentBatches = [];
        $consumeCalls = [];
        $d3 = $makeDispatcher(['success' => true, 'duplicate' => true, 'units' => 100], $sentBatches, $consumeCalls);
        $stats3 = $d3->processAdNotifications();
        ok(count($sentBatches) === 0 && (int)($stats3['total_sent'] ?? 0) === 0, 'duplicate=true → بدون ارسال مجدد (idempotency بچ)');

        // حالت ۴: شارژ صفر → بدون ارسال
        $sentBatches = [];
        $consumeCalls = [];
        $d4 = $makeDispatcher(['success' => true, 'duplicate' => false, 'units' => 0], $sentBatches, $consumeCalls);
        $stats4 = $d4->processAdNotifications();
        ok(count($sentBatches) === 0 && (int)($stats4['total_sent'] ?? 0) === 0, 'charged_units=0 → بدون ارسال (هیچ گیرنده‌ای بی‌پول نمی‌گیرد)');

        m::close();

        // ── حالت ۵ (انتگرال با consume واقعی): بودجه فقط ۲ واحد → دقیقاً ۲ گیرنده
        $advertiser = $makeUserWallet($db, '0', '200.0000');
        $db->execute(
            "INSERT INTO ads (user_id, title, type, status, total_budget, remaining_budget, spent_budget, restrictions, link, currency, site_commission_percent, created_at, updated_at)
             VALUES (?, ?, 'notification', 'active', 50, 50, 0, ?, '#', 'irt', 0, NOW(), NOW())",
            [$advertiser, "{$TAG}_campaign_real", json_encode(['push_body' => 'بدنهٔ آزمایشی verify8c1', 'last_processed_user_id' => 0], JSON_UNESCAPED_UNICODE)]
        );
        $adB = (int)$db->getPdo()->lastInsertId();
        $registry['ads'][] = $adB;
        $unitCost = (string)$container->make(\App\Services\Ads\AdsBudgetSettlementService::class)->deliveryUnitCost('notification', 'delivery');
        $budget50 = bcmul('2', $unitCost, 4);
        $db->execute("UPDATE ads SET total_budget = ?, remaining_budget = ? WHERE id = ?", [$budget50, $budget50, $adB]);
        $escrowB = $makeEscrow($db, $adB, $advertiser, $advertiser, '200.00000000', 'in_escrow', 'notification_ad_budget');
        // اسکروی adA خنثی می‌شود تا فقط adB پردازش شود
        $db->execute("UPDATE ads SET status = 'completed', is_active = 0, remaining_budget = 0 WHERE id = ?", [$adId]);

        $sentBatches = [];
        $notificationService = m::mock(\App\Services\Notification\NotificationService::class);
        $notificationService->shouldReceive('sendBulk')->andReturnUsing(function (...$args) use (&$sentBatches) {
            $sentBatches[] = ['ad_id' => (int)($args[4]['ad_id'] ?? 0), 'ids' => array_map('intval', $args[0])];
            return count($args[0]);
        });
        $dispatcherReal = new \App\Services\AdNotificationDispatcher(
            $container->make(\App\Contracts\LoggerInterface::class),
            $container->make(\Core\Cache::class),
            $container->make(Database::class),
            $notificationService,
            $container->make(\App\Services\Ads\AdsBudgetSettlementService::class)
        );
        $stats5 = $dispatcherReal->processAdNotifications();

        ok(count($sentBatches) === 1 && $sentBatches[0]['ad_id'] === $adB, 'بچ واقعی دقیقاً یک‌بار برای adB ارسال شد | batches=' . count($sentBatches));
        ok(count($sentBatches[0]['ids'] ?? []) === 2, 'شارژ واقعی فقط ۲ واحد → دقیقاً ۲ گیرنده (نه ۱۰۰) | sent=' . (string)count($sentBatches[0]['ids'] ?? []));
        ok(($sentBatches[0]['ids'] ?? []) === array_slice($expectedBatch, 0, 2), '۲ گیرندهٔ پرداخت‌شده = اولین گیرندگان keyset');
        $eventRow = $db->fetch("SELECT units, amount FROM ad_delivery_events WHERE ad_id = ? ORDER BY id DESC LIMIT 1", [$adB]);
        ok($eventRow !== null && (float)$eventRow->units === 2.0, 'ad_delivery_events: units=2 (شارژ واقعی) | ' . (string)($eventRow->units ?? '-'));
        $adRowB = $db->fetch("SELECT remaining_budget, status FROM ads WHERE id = ?", [$adB]);
        ok($adRowB !== null && bccomp((string)$adRowB->remaining_budget, '0', 4) === 0, 'بودجهٔ adB دقیقاً به صفر رسید (هیچ ارسال بی‌بودجه‌ای رخ نداد)');
        $wAdv = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$advertiser]);
        ok(bccomp((string)$wAdv->locked_irt, bcsub('200', $budget50, 4), 4) === 0, 'کیف آگهی‌دهنده دقیقاً به‌اندازهٔ ۲ واحد بدهکار شد | locked=' . (string)$wAdv->locked_irt);
        ok((int)($stats5['total_sent'] ?? -1) === 2, 'total_sent=2 | ' . (string)($stats5['total_sent'] ?? -1));

        m::close();
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        try {
            $redis2 = $container->make(\Core\Redis::class);
            if ($redis2->isAvailable()) {
                $redis2->del('lock:ad_notification_process');
            }
        } catch (\Throwable) {
        }
    }
    // ردیف‌های بخش C داخل تراکنش بودند؛ رجیستری را از شناسه‌های in-tx خالی می‌کنیم
    $registry['ads'] = array_values(array_diff($registry['ads'], [$adId ?? 0, $adB ?? 0]));
    $registry['users'] = array_values(array_filter($registry['users'], fn($id) => $id < ($minId ?? PHP_INT_MAX) || !in_array($id, $adUserIds ?? [], true)));
}

// ═════════════════════════════════════════════════════════════════════════════
section('(D-a) IdempotencyKey — begin ناموفق → helper هیچ rollbackای نمی‌زند (مالکِ تراکنش دست‌نخورده)');
{
    $dbMock = m::mock(Database::class);
    $dbMock->shouldReceive('transactionLevel')->andReturn(1);      // سطحِ پیش از begin — مالکِ بیرونی فعال
    $dbMock->shouldReceive('beginTransaction')->andThrow(new \RuntimeException('PDO BeginTransaction failed: simulated'));
    $dbMock->shouldReceive('inTransaction')->andReturn(true);       // تراکنش مالک فعال است
    $dbMock->shouldNotReceive('rollback');                          // ⬅ گارد کلیدی فیکس
    $dbMock->shouldNotReceive('commit');

    $cacheMock = m::mock(\Core\Cache::class);
    $cacheMock->shouldReceive('lock')->andReturn(true);
    $cacheMock->shouldReceive('unlock')->andReturn(true);

    $idem = new \Core\IdempotencyKey($dbMock, $cacheMock);
    $threw = null;
    try {
        $idem->check("{$TAG}_key_beginfail", 987001, 'verify8c1.begin_fail', ['x' => 1]);
    } catch (\Throwable $e) {
        $threw = $e;
    }
    ok($threw instanceof \RuntimeException, 'خطای begin به‌صورت RuntimeException propagate می‌شود | ' . ($threw ? $threw->getMessage() : 'NO-EXCEPTION'));
    m::close();
}

// ═════════════════════════════════════════════════════════════════════════════
section('(D-b) IdempotencyKey — throw پس از commitِ خودِ helper (collision) → تراکنشِ مالک سالم می‌ماند');
{
    $db->beginTransaction();
    try {
        $beforeLevel = $db->transactionLevel(); // = 1 (مالک)
        $db->execute("INSERT INTO users (email, status, role, created_at, updated_at) VALUES (?, 'active', 'user', NOW(), NOW())", ["{$TAG}_owner@test.local"]);
        $ownerRowId = (int)$db->getPdo()->lastInsertId();
        $registry['users'][] = $ownerRowId;

        $idem = $container->make(\Core\IdempotencyKey::class);
        $key = "{$TAG}_collision_key_" . bin2hex(random_bytes(3));

        $first = $idem->check($key, 987002, 'verify8c1.collision', ['amount' => 100]);
        ok(($first['is_duplicate'] ?? null) === false, 'check اول کلید را می‌سازد (is_duplicate=false)');
        ok($db->transactionLevel() === $beforeLevel, 'سطح تراکنشِ مالک پس از checkِ اول حفظ شده');

        $collisionThrown = '';
        try {
            $idem->check($key, 987002, 'verify8c1.collision', ['amount' => 999]);
        } catch (\RuntimeException $e) {
            $collisionThrown = $e->getMessage();
        }
        ok(str_contains($collisionThrown, 'Idempotency Collision'), 'دادهٔ متفاوت با همان کلید → استثنای Collision (409) | ' . $collisionThrown);

        // ⬅ هستهٔ فیکس: استثنای بالا نباید تراکنشِ مالک را rollback کرده باشد
        ok($db->inTransaction() && $db->transactionLevel() === $beforeLevel, 'تراکنشِ مالک همچنان فعال و در همان سطح است (helper آن را نینداخت)');
        $stillThere = $db->fetch("SELECT id FROM users WHERE id = ?", [$ownerRowId]);
        ok($stillThere !== null, 'ردیفِ مالک (ساختهٔ پیش از check) هنوز موجود است — rollback بیرونی رخ نداده');

        $db->transactional(function ($tx): void {
            $tx->execute("SELECT 1", []);
        });
        ok(true, 'nested transactional داخل تراکنش مالک سالم commit شد (isRollbackOnly مسموم نشده)');

        // (D-b2) کلید ساخته‌شده توسط helper داخل تراکنش مالک، با rollbackِ «مالک» باید محو شود
        // (commitِ savepointِ helper یک commitِ واقعی نیست و ردیف کلید با مالک می‌آید و می‌رود)
        $idem->check("{$TAG}_nested_key_" . bin2hex(random_bytes(3)), 987004, 'verify8c1.nested', ['q' => 1]);
        $nestedKeyVisible = $db->fetchColumn("SELECT COUNT(*) FROM idempotency_keys WHERE `key` LIKE '{$TAG}_nested_key_%'");
        ok($nestedKeyVisible >= 1, 'کلیدِ ساخته‌شده در تراکنش مالک (تا commit مالک) قابل مشاهده است');
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    $nestedLeft = (int)$db->fetchColumn("SELECT COUNT(*) FROM idempotency_keys WHERE `key` LIKE '{$TAG}_nested_key_%'");
    ok($nestedLeft === 0, 'پس از rollback مالک، ردیف کلیدِ nested هم محو شد (helper بی‌сروصدا commit نکرده) | left=' . $nestedLeft);
    $ownerLeft = (int)$db->fetchColumn("SELECT COUNT(*) FROM users WHERE email = ?", ["{$TAG}_owner@test.local"]);
    ok($ownerLeft === 0, 'rollback مالک کامل بود (ردیف مالک هم محو شد) — قواعد مالکیت تراکنش برقرار است');
}

// ═════════════════════════════════════════════════════════════════════════════
section('(D-c) IdempotencyService::executeWithTransaction — عملِ شکست کامل rollback، کلید retryable، بدون اجرای دوباره');
{
    $idemService = $container->make(\App\Services\Shared\IdempotencyService::class);
    $victimMarker = "{$TAG}_victim_" . bin2hex(random_bytes(4));
    $key = "{$TAG}_op_key_" . bin2hex(random_bytes(3));
    $attempts = 0;

    $failingOp = function () use ($db, $victimMarker, &$attempts): string {
        $attempts++;
        return $db->transactional(function () use ($db, $victimMarker): string {
            $db->execute("INSERT INTO idempotency_keys (`key`, user_id, action, status, created_at, expires_at)
                          VALUES (?, 987003, 'verify8c1.victim', 'pending', NOW(), DATE_ADD(NOW(), INTERVAL 90 DAY))", [$victimMarker]);
            // عمل مالی «نیمه‌اجرا» بعد از نوشتن شکست می‌خورد
            throw new \Core\Exceptions\TransientException('verify8c1 simulated transient provider failure');
        });
    };

    $threw = null;
    try {
        $idemService->executeWithTransaction('verify8c1_scope', 987003, ['op' => 'pay'], $failingOp, $key);
    } catch (\Throwable $e) {
        $threw = $e;
    }
    ok($threw instanceof \Core\Exceptions\TransientException, 'استثنای عملِ شکست‌خورده بدون تغییر propagate شد | ' . ($threw ? get_class($threw) : 'NO'));
    ok($attempts === 1, 'عمل دقیقاً یک‌بار اجرا شد (بدون retry مضاعف)');

    $victimLeft = $db->fetch("SELECT id FROM idempotency_keys WHERE `key` = ?", [$victimMarker]);
    ok($victimLeft === null, 'نوشتهٔ عملِ شکست‌خورده کامل rollback شد (failing op rolls back fully)');

    $keyRow = $db->fetch("SELECT status, result FROM idempotency_keys WHERE `key` = ?", ['verify8c1_scope_' . $key]);
    ok($keyRow !== null && $keyRow->status === 'failed_retryable', 'کلید به failed_retryable علامت خورد (قابل تلاش دوباره) | status=' . (string)($keyRow->status ?? 'MISSING'));

    // اجرای دوباره با همان کلید در بازهٔ cooldown → همان معناشناسی خطا، بدون اجرای callback
    $secondRan = false;
    $secondThrew = '';
    try {
        $idemService->executeWithTransaction('verify8c1_scope', 987003, ['op' => 'pay'], function () use (&$secondRan): string {
            $secondRan = true;
            return 'SHOULD-NOT-RUN';
        }, $key);
    } catch (\RuntimeException $e) {
        $secondThrew = $e->getMessage();
    }
    ok($secondRan === false, 'callback دوم اجرا نشد (no double execution)');
    ok(str_contains($secondThrew, 'previously failed'), 'فراخوان دوم همان خطای idempotent را می‌گیرد | ' . $secondThrew);

    // گذر از RETRY_DELAY_SECONDS (60s) با کهنه‌کردن created_at → کلید دوباره قابل استفاده
    $db->execute("UPDATE idempotency_keys SET created_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE `key` = ?", ['verify8c1_scope_' . $key]);
    $thirdResult = $idemService->executeWithTransaction('verify8c1_scope', 987003, ['op' => 'pay'], fn(): string => 'RETRY-SUCCESS', $key);
    ok($thirdResult === 'RETRY-SUCCESS', 'پس از گذر delay، retry با همان کلید موفق اجرا شد (retryable)');
    $finalStatus = (string)($db->fetch("SELECT status FROM idempotency_keys WHERE `key` = ?", ['verify8c1_scope_' . $key])->status ?? '');
    ok($finalStatus === 'completed', 'وضعیت نهایی کلید completed است | ' . $finalStatus);

    // موفقیتِ replay: فراخوان بعدی نتیجهٔ کش‌شده را برمی‌گرداند و callback اجرا نمی‌شود
    $replayRan = false;
    $replayResult = $idemService->executeWithTransaction('verify8c1_scope', 987003, ['op' => 'pay'], function () use (&$replayRan): string {
        $replayRan = true;
        return 'NOPE';
    }, $key);
    ok($replayResult === 'RETRY-SUCCESS' && $replayRan === false, 'کلید completed → replay نتیجهٔ کش‌شده بدون اجرای دوباره');
    $db->execute("DELETE FROM idempotency_keys WHERE `key` = ?", ['verify8c1_scope_' . $key]);
}

// ═════════════════════════════════════════════════════════════════════════════
section('(E-a) ScheduledPaymentService — ساختار: هیچ قفل ردیفِ کیف قبل از قفل Redis (الگوی غالب کدبیس)');
{
    $ref = new \ReflectionMethod(\App\Services\ScheduledPaymentService::class, 'processDuePayments');
    $src = (string)file_get_contents($ref->getFileName());
    $start = (int)$ref->getStartLine();
    $end = (int)$ref->getEndLine();
    $body = implode("\n", array_slice(explode("\n", $src), $start - 1, $end - $start + 1));
    // حذف کامنت‌ها (متنِ توضیحِ فیکس خودش «FOR UPDATE» دارد) — فقط کدِ اجرایی سنجیده می‌شود
    $codeOnly = preg_replace('/\/\*.*?\*\//s', '', $body);
    $codeOnly = preg_replace('/^\s*\/\/.*$/m', '', (string)$codeOnly);

    $preWithdrawPart = ($pos = mb_strpos((string)$codeOnly, 'walletService->withdraw')) !== false ? mb_substr((string)$codeOnly, 0, $pos) : (string)$codeOnly;
    ok(!str_contains($preWithdrawPart, 'FOR UPDATE'), 'بدنهٔ حلقهٔ پردازش تا قبل از withdraw() هیچ FOR UPDATE ای ندارد (اولین قفلِ کیف = قفل Redis داخل withdraw)');
    ok(str_contains($body, 'walletService->withdraw'), 'برداشت از مسیر walletService->withdraw انجام می‌شود');

    // الگوی غالب کدبیس در executeWithLock: بستنِ idempotencyKey->run (تراکنش DB) داخل $operation
    // و اجرای همان $operation زیر lockService->synchronized — یعنی در زمانِ اجرا «اول قفل Redis»
    // گرفته می‌شود و بعد تراکنش/قفل ردیف DB باز می‌شود.
    $lockSrc = (string)file_get_contents((new \ReflectionClass(\App\Services\Shared\IdempotencyService::class))->getFileName());
    $lockMethod = '';
    if (preg_match('/function executeWithLock.*?^\    \}/ms', $lockSrc, $mm)) {
        $lockMethod = (string)$mm[0];
    }
    $opPos = mb_strpos($lockMethod, '$operation = function ()');
    $runPos = mb_strpos($lockMethod, 'idempotencyKey->run(');
    $syncPos = mb_strpos($lockMethod, 'lockService->synchronized(');
    ok($opPos !== false && $runPos !== false && $syncPos !== false && $opPos < $runPos && $runPos < $syncPos,
        'executeWithLock: تراکنش DB (idempotencyKey->run) داخل عملیاتِ بسته‌بندی‌شده است و قفل Redis همان عملیات را می‌پوشاند (اول قفل Redis در زمان اجرا)');
    ok(preg_match('/lockService->synchronized\(\$lockResource,\s*\$operation/', $lockMethod) === 1,
        'synchronized دقیقاً همان $operation حاوی idempotencyKey->run را اجرا می‌کند (تراکنش زیر قفل توزیع‌شده)');
    ok(str_contains($lockMethod, "lockResource === ''"), 'مسیر بدون lockResource مستثناست (رفتار حفظ‌شده)');
}

// ═════════════════════════════════════════════════════════════════════════════
section('(E-b) ScheduledPaymentService — اجرای زندهٔ اتمیک: موفق (کسر+لجر) و موجودی‌ناکافی (fail + اعلان)');
{
    $db->beginTransaction();
    try {
        $payer = $makeUserWallet($db, '100.0000', '0');
        $seedLedgerLegs($db, $payer, '100.0000'); // لجر پایه: credit−debit = 100 = موجودی کیف
        $db->execute(
            "INSERT INTO scheduled_payments (user_id, amount, currency, frequency, next_run_at, status, description, processed_count, created_at, updated_at)
             VALUES (?, '30.00000000', 'irt', 'daily', DATE_SUB(NOW(), INTERVAL 1 HOUR), 'active', 'verify8c1 happy', 0, NOW(), NOW())",
            [$payer]
        );
        $payId = (int)$db->getPdo()->lastInsertId();

        $broke = $makeUserWallet($db, '0.0000', '0');
        $db->execute(
            "INSERT INTO scheduled_payments (user_id, amount, currency, frequency, next_run_at, status, description, processed_count, created_at, updated_at)
             VALUES (?, '30.00000000', 'irt', 'daily', DATE_SUB(NOW(), INTERVAL 2 HOUR), 'active', 'verify8c1 broke', 0, NOW(), NOW())",
            [$broke]
        );
        $brokeId = (int)$db->getPdo()->lastInsertId();

        $dueBefore = (int)$db->fetchColumn("SELECT COUNT(*) FROM scheduled_payments WHERE status = 'active' AND next_run_at <= NOW()");
        ok($dueBefore === 2, 'دقیقاً دو پرداختِ سررسید‌شده در DB است (هر دو سینتتیک) | ' . $dueBefore);

        $svc = $container->make(\App\Services\ScheduledPaymentService::class);
        $stats = $svc->processDuePayments();

        ok((int)($stats['processed'] ?? 0) === 1, 'پرداختِ موفق دقیقاً یک‌بار پردازش شد | processed=' . (string)($stats['processed'] ?? -1));
        ok((int)($stats['failed'] ?? 0) === 1, 'پرداختِ بی‌موجودی fail شد | failed=' . (string)($stats['failed'] ?? -1));

        $wPayer = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$payer]);
        // processWithdraw الگوی reserve است: lockBalance (balance→locked) + تراکنش pending +
        // پاهای لجرِ گذار balance→locked — پس کسر 30 اتمیک یعنی balance 100→70 و locked 0→30.
        ok(bccomp((string)$wPayer->balance_irt, '70', 4) === 0 && bccomp((string)$wPayer->locked_irt, '30', 4) === 0, 'کسر 30 اتمیک (الگوی reserve): balance 100→70 و locked 0→30 | balance=' . (string)$wPayer->balance_irt . ' locked=' . (string)$wPayer->locked_irt);

        $payRow = $db->fetch("SELECT status, next_run_at, last_run_at, processed_count FROM scheduled_payments WHERE id = ?", [$payId]);
        ok($payRow !== null && $payRow->status === 'active' && $payRow->processed_count === 1, 'پرداخت روزانه فعال ماند و شمارنده advance شد | status=' . (string)($payRow->status ?? '?'));
        ok($payRow !== null && strtotime((string)$payRow->next_run_at) > time(), 'next_run_at به فردا advance شد (بدون loop بی‌پایان) | ' . (string)($payRow->next_run_at ?? '?'));

        $brokeRow = $db->fetch("SELECT status FROM scheduled_payments WHERE id = ?", [$brokeId]);
        ok($brokeRow !== null && $brokeRow->status === 'failed', 'پرداختِ بی‌موجودی به failed رفت | ' . (string)($brokeRow->status ?? '?'));
        $notifCount = (int)$db->fetchColumn("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'scheduled_payment_failed'", [$broke]);
        ok($notifCount >= 1, 'اعلان رسمی SP-03 برای شکست کسر ثبت شد | count=' . $notifCount);

        $withdrawTx = $db->fetch(
            "SELECT t.transaction_id, t.status FROM transactions t WHERE t.user_id = ? AND t.type = 'withdraw' ORDER BY t.id DESC LIMIT 1",
            [$payer]
        );
        ok($withdrawTx !== null && $withdrawTx->status === 'pending', 'تراکنشِ برداشتِ پرداخت زمان‌بندی‌شده (hold) ثبت شد | ' . (string)($withdrawTx->status ?? 'MISSING'));

        $recon = $container->make(\App\Services\ReconciliationService::class);
        $r = $recon->verifyConsistency($payer, 'irt');
        ok(($r['valid'] ?? null) === true, 'ledger consistency پرداخت‌کننده پس از کسر | ' . (string)($r['message'] ?? ''));
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

// ═════════════════════════════════════════════════════════════════════════════
section('(E-c) ScheduledPaymentService — اثبات رفتاری «بدون stall»: حین انتظار برای قفل Redis، قفل ردیفِ کیف آزاد است');
{
    // ردیف‌ها باید commit باشند تا پروسهٔ probe (اتصال جدا) آن‌ها را ببیند
    $payer = $makeUserWallet($db, '500.0000', '0');
    $seedLedgerLegs($db, $payer, '500.0000'); // لجر پایه (commit می‌شود) — تا reconcile داخلی سرویس هم warn نگیرد
    $db->execute(
        "INSERT INTO scheduled_payments (user_id, amount, currency, frequency, next_run_at, status, description, processed_count, created_at, updated_at)
         VALUES (?, '10.00000000', 'irt', 'daily', DATE_SUB(NOW(), INTERVAL 1 HOUR), 'active', 'verify8c1 stall-probe', 0, NOW(), NOW())",
        [$payer]
    );
    $payId = (int)$db->getPdo()->lastInsertId();

    $locks = $container->make(\App\Services\DistributedLockService::class);
    $resource = "wallet:mut:{$payer}";
    $lock = $locks->acquire($resource, 30, 0);
    if (!($lock['acquired'] ?? false)) {
        ok(false, 'گرفتن قفل Redis کیف برای شبیه‌سازی مسیر رقیب ناموفق بود');
    } else {
        $probeFile = tempnam(sys_get_temp_dir(), 'v8c1probe_');
        // 🛡 FIX: credential هاردکد (root/رمز-خالی + DSN unix_socket) حذف شد —
        // اتصال probe از همان config('database') والد ساخته و با putenv به
        // زیرپروسه منتقل می‌شود (بدون نمایش credential در argv/process list).
        $probeDb = config('database');
        putenv('V8C1_PROBE_DSN=' . sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $probeDb['host'], $probeDb['port'], $probeDb['name'], $probeDb['charset'] ?? 'utf8mb4'));
        putenv('V8C1_PROBE_USER=' . (string)$probeDb['user']);
        putenv('V8C1_PROBE_PASS=' . (string)$probeDb['pass']);
        $php = PHP_BINARY;
        $code = <<<'PHPC'
$sleep = (int)$argv[1]; $uid = (int)$argv[2]; $out = $argv[3];
sleep($sleep);
try {
    $pdo = new PDO(getenv('V8C1_PROBE_DSN'), getenv('V8C1_PROBE_USER'), getenv('V8C1_PROBE_PASS'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');
    $t = microtime(true);
    try {
        $pdo->beginTransaction();
        $pdo->query("SELECT id FROM wallets WHERE user_id = {$uid} FOR UPDATE")->fetch();
        $ms = (microtime(true) - $t) * 1000;
        $pdo->rollBack();
        file_put_contents($out, json_encode(['acquired' => true, 'ms' => $ms]));
    } catch (Throwable $e) {
        file_put_contents($out, json_encode(['acquired' => false, 'ms' => (microtime(true) - $t) * 1000, 'err' => $e->getMessage()]));
    }
} catch (Throwable $e) {
    file_put_contents($out, json_encode(['acquired' => false, 'ms' => -1, 'err' => $e->getMessage()]));
}
PHPC;
        $proc = popen(escapeshellarg($php) . ' -r ' . escapeshellarg($code) . ' 1 ' . (int)$payer . ' ' . escapeshellarg($probeFile), 'r');
        // کرون: تا ۱۰ ثانیه منتظر قفل Redis می‌ماند (قفل دست ماست) — در این پنجره probe ردیف کیف را می‌سنجد
        $svc = $container->make(\App\Services\ScheduledPaymentService::class);
        $stats = $svc->processDuePayments();
        pclose($proc);
        putenv('V8C1_PROBE_DSN'); // unset — پاک‌سازی credential از محیط والد
        putenv('V8C1_PROBE_USER');
        putenv('V8C1_PROBE_PASS');
        $locks->release($resource, (string)$lock['token']);

        $probe = is_file($probeFile) ? json_decode((string)file_get_contents($probeFile), true) : null;
        @unlink($probeFile);

        ok($probe !== null, 'پروسهٔ probe نتیجه داد | ' . json_encode($probe));
        ok(($probe['acquired'] ?? false) === true, 'حین انتظار کرون برای قفل Redis، قفل ردیفِ کیف آزاد بود (investion رفع شد؛ کدِ قدیمی با FOR UPDATE اولیه اینجا blocked می‌شد)');
        ok((float)($probe['ms'] ?? 9999) < 1500, 'پروبِ قفل ردیف سریع بود (بدون انتظار DB) | ms=' . (string)($probe['ms'] ?? '-'));
        ok((int)($stats['processed'] ?? 0) === 1, 'پس از timeout قفل (fallback DB-onlyِ executeWithLock)، پرداخت بدون گیرکردن کامل شد | processed=' . (string)($stats['processed'] ?? -1));
        $row = $db->fetch("SELECT status, next_run_at FROM scheduled_payments WHERE id = ?", [$payId]);
        $w = $db->fetch("SELECT balance_irt FROM wallets WHERE user_id = ?", [$payer]);
        ok($row !== null && strtotime((string)$row->next_run_at) > time() && bccomp((string)$w->balance_irt, '490', 4) === 0, 'پرداخت advance و کسر 10 انجام شد (بدون نیمه‌وضعیت) | balance=' . (string)$w->balance_irt);
    }
}

// ═════════════════════════════════════════════════════════════════════════════
section('پاک‌سازی — صفر ردپا روی DB زنده');
{
    $finalCleanup();
    $userIds = $idList($registry['users']);
    $residueChecks = [
        'users'            => "SELECT COUNT(*) FROM users WHERE id IN ({$userIds}) OR email LIKE '{$TAG}\\_%'",
        'wallets'          => "SELECT COUNT(*) FROM wallets WHERE user_id IN ({$userIds})",
        'user_devices'     => "SELECT COUNT(*) FROM user_devices WHERE user_id IN ({$userIds})",
        'story_orders'     => "SELECT COUNT(*) FROM story_orders WHERE customer_id IN ({$userIds}) OR influencer_user_id IN ({$userIds})",
        'escrows'          => "SELECT COUNT(*) FROM escrow_transactions WHERE buyer_id IN ({$userIds}) OR seller_id IN ({$userIds})",
        'disputes'         => "SELECT COUNT(*) FROM disputes WHERE reason LIKE '%{$TAG}%'",
        'scheduled_pays'   => "SELECT COUNT(*) FROM scheduled_payments WHERE user_id IN ({$userIds})",
        'idempotency_keys' => "SELECT COUNT(*) FROM idempotency_keys WHERE `key` LIKE '{$TAG}%' OR `key` LIKE 'verify8c%'",
        'transactions'     => "SELECT COUNT(*) FROM transactions WHERE user_id IN ({$userIds}) OR device_fingerprint = 'verify8c1' OR device_fingerprint = 'verify8c' OR device_fingerprint LIKE '{$TAG}seed\\_%'",
        'ads'              => "SELECT COUNT(*) FROM ads WHERE title LIKE '{$TAG}\\_%' OR title LIKE 'verify8c\\_%'",
        'outbox_events'    => "SELECT COUNT(*) FROM outbox_events WHERE payload LIKE '%{$TAG}%'",
        'notifications'    => "SELECT COUNT(*) FROM notifications WHERE title LIKE '%{$TAG}%'",
    ];
    foreach ($residueChecks as $table => $sql) {
        $c = (int)$db->fetchColumn($sql);
        ok($c === 0, "residue {$table} = 0 | {$c}");
    }
}

m::close();
echo "\n──────────────────────────────\n";
echo "RESULT: {$PASS} passed, {$FAIL} failed\n";
echo ($FAIL === 0 ? "ALL CHECKS PASSED ✓\n" : "SOME CHECKS FAILED ✗\n");
exit($FAIL === 0 ? 0 : 1);
