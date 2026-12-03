<?php
/**
 * FIX-8c verification — منطق/مالی Mediums (REVIEW_FINDINGS.md:149-166)
 *
 * اثبات‌های کلیدی روی DB/Redis زنده:
 *  (1)  resolveByAgreement اسکرو را اتمیک آزاد/برگشت می‌دهد (کیف=لجر؛ فراخوان دوم fail تمیز؛ شکست اسکرو fail-closed)
 *  (2)  مسیر refund اینفلوئنسر اتمیک است (شکست refund → سفارش گیر نمی‌کند) + موفقیت واقعی از اسکرو
 *  (3)  شمارنده unread دقیق می‌ماند (ارسال+خواندن) + شبکهٔ ایمنی recount روی drift
 *  (4)  AdNotificationDispatcher بچ گیرندگان را به «واحدهای شارژشده» محدود می‌کند
 *  (5)  fraud_calculation_logs فاکتورهای غیرصفر با کلیدهای کانونی می‌نویسد/می‌خواند
 *  (6)  خلاصهٔ AnalyticsQueryService سکشن users دارد
 *  (7)  helper idempotency تراکنشِ غیرمالکِ خودش را rollback نمی‌کند (عملِ شکست کامل برمی‌گردد؛ کلید retryable)
 *  (+)  DashboardService persist-first، AlertDispatcher toggle همه‌کاناله، WebSocket claim اتمیک Lua،
 *       ScheduledPaymentService بدون قفل ردیفِ کیف قبل از قفل Redis
 *
 * جداسازی: هر سناریو یا داخل تراکنشِ بیرونیِ rollback-شونده است یا با ردیف‌های
 * یکتا (prefix verify8c_) روی DB زنده اجرا و در انتها صفر ردپا پاک می‌شود.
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

// هر استثنای فرار → exit 1 (الگوی 8-e)
set_exception_handler(function (\Throwable $e) {
    fwrite(STDERR, "FATAL: " . get_class($e) . ": {$e->getMessage()}\n" . $e->getTraceAsString() . "\n");
    exit(1);
});

$container = Container::getInstance();
/** @var Database $db */
$db = $container->make(Database::class);
$TAG = 'verify8c_' . bin2hex(random_bytes(3));

// ── ابزار مشترک ─────────────────────────────────────────────────────────────

/** رجیستری ردیف‌های ساخته‌شده — مبنا پاک‌سازی دقیق با شناسه (بدون اتکا به LIKE) */
$registry = [
    'users'       => [],
    'storyOrders' => [],
    'escrows'     => [],
    'holds'       => [],
    'disputes'    => [],
    'ads'         => [],
];
$idList = fn(array $xs): string => implode(',', array_map('intval', $xs)) ?: '0';

/** ساخت کاربر + کیف پول سینتتیک (اتوکامیت یا داخل تراکنش فعلی) */
$makeUserWallet = function (Database $db, string $tag, string $balanceIrt = '0', string $lockedIrt = '0') use (&$registry): int {
    static $n = 0;
    $n++;
    $email = "{$tag}_u{$n}_" . bin2hex(random_bytes(4)) . '@test.local';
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

/** ردیف hold کیف (الگوی دقیق findEscrowHoldTransaction: withdraw/pending/مبلغ/متادیتا/ref_id) */
$makeEscrowHold = function (Database $db, int $buyerId, int $orderId, string $amount) use (&$registry): string {
    $txId = 'hold8c_' . bin2hex(random_bytes(8));
    $db->execute(
        "INSERT INTO transactions (transaction_id, user_id, type, currency, amount, balance_before, balance_after, status, ref_id, ref_type, metadata, ip_address, device_fingerprint, created_at, updated_at)
         VALUES (?, ?, 'withdraw', 'irt', ?, '0', '0', 'pending', ?, 'influencer_order', '{\"type\":\"influencer_escrow\"}', '127.0.0.1', 'verify8c', NOW(), NOW())",
        [$txId, $buyerId, $amount, $orderId]
    );
    $registry['holds'][] = $txId;
    return $txId;
};

$makeEscrow = function (Database $db, int $orderId, int $buyerId, int $sellerId, string $amount, string $status = 'in_escrow') use (&$registry): int {
    $db->execute(
        "INSERT INTO escrow_transactions (order_id, order_type, buyer_id, seller_id, amount, currency, status, held_at, created_at, updated_at)
         VALUES (?, 'influencer_order', ?, ?, ?, 'irt', ?, NOW(), NOW(), NOW())",
        [$orderId, $buyerId, $sellerId, $amount, $status]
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

$makeDispute = function (Database $db, int $orderId, int $buyerId, int $sellerId) use (&$registry): int {
    $db->execute(
        "INSERT INTO disputes (ref_type, ref_id, user_id, target_user_id, status, reason, created_at, updated_at)
         VALUES ('influencer_order', ?, ?, ?, 'open_peer', 'verify8c توافق آزمایشی', NOW(), NOW())",
        [$orderId, $buyerId, $sellerId]
    );
    $disputeId = (int)$db->getPdo()->lastInsertId();
    $registry['disputes'][] = $disputeId;
    return $disputeId;
};

/** پاک‌سازی کامل ردپای سناریوها (با شناسه‌های رجیستری + نشانگرهای متنی verify8c) */
$cleanup = function () use ($db, $registry, $idList): void {
    $userIds = $idList($registry['users']);
    $orderIds = $idList($registry['storyOrders']);
    $escrowIds = $idList($registry['escrows']);
    $disputeIds = $idList($registry['disputes']);
    $adIds = $idList($registry['ads']);
    $holdList = implode(',', array_map(fn($x) => $db->getPdo()->quote((string)$x), $registry['holds'])) ?: "''";

    // لجر + تراکنش‌ها (holdهای فیکسچر + تراکنش‌های تولیدی WalletService با نشانگر verify8c)
    // 🛡 FIX-A24b-03: مارکر «idempotency_key LIKE '%8c%'» حذف شد — زیررشتهٔ ۲-کاراکتری
    // «8c» در کلیدهای idempotency واقعی (هگز تصادفی) هم ظاهر می‌شود و پاک‌سازی، تراکنش
    // غیرتستی را می‌زد؛ اکنون همان انضباط 8c1: فقط پیشوند-اسکوپ 'verify8c%'.
    $db->execute("DELETE le FROM ledger_entries le
                  JOIN transactions t ON t.transaction_id = le.transaction_id
                  WHERE le.transaction_id IN ({$holdList})
                     OR t.device_fingerprint = 'verify8c'
                     OR t.idempotency_key LIKE 'verify8c%'
                     OR t.idempotency_key LIKE '{$TAG}%'", []);
    $db->execute("DELETE FROM ledger_entries WHERE transaction_id IN ({$holdList})", []);
    $db->execute("DELETE FROM transactions WHERE transaction_id IN ({$holdList})
                  OR device_fingerprint = 'verify8c'
                  OR idempotency_key LIKE 'verify8c%'
                  OR idempotency_key LIKE '{$TAG}%'", []);

    if ($escrowIds !== '0') {
        $db->execute("DELETE FROM escrow_transactions WHERE id IN ({$escrowIds})", []);
    }
    $db->execute("DELETE FROM escrow_transactions WHERE order_type = 'influencer_order' AND (buyer_id IN ({$userIds}) OR seller_id IN ({$userIds}))", []);
    if ($disputeIds !== '0') {
        $db->execute("DELETE FROM disputes WHERE id IN ({$disputeIds})", []);
    }
    if ($orderIds !== '0') {
        $db->execute("DELETE FROM story_orders WHERE id IN ({$orderIds})", []);
    }
    $db->execute("DELETE FROM story_orders WHERE customer_id IN ({$userIds}) OR influencer_user_id IN ({$userIds})", []);
    if ($adIds !== '0') {
        $db->execute("DELETE FROM ads WHERE id IN ({$adIds})", []);
    }
    $db->execute("DELETE FROM outbox_events WHERE payload LIKE '%verify8c%'", []);
    $db->execute("DELETE FROM idempotency_keys WHERE `key` LIKE '%verify8c%' OR `action` LIKE '%verify8c%'", []);
    $db->execute("DELETE FROM notifications WHERE title LIKE '%verify8c%' OR message LIKE '%verify8c%'", []);
    $db->execute("DELETE FROM user_conversations WHERE user1_id IN ({$userIds}) OR user2_id IN ({$userIds})", []);
    $db->execute("DELETE FROM direct_messages WHERE sender_id IN ({$userIds}) OR recipient_id IN ({$userIds})", []);
    $db->execute("DELETE FROM user_devices WHERE user_id IN ({$userIds})", []);
    $db->execute("DELETE FROM wallets WHERE user_id IN ({$userIds})", []);
    $db->execute("DELETE FROM users WHERE id IN ({$userIds})", []);
    // ردپای اجراهای نیمه‌کاره قبلی (ایمیل با هر پسوند verify8c_)
    $db->execute("DELETE FROM ads WHERE title LIKE 'verify8c\\_%'", []);
};

// 🛡 FIX-A24b-04: هیچ sweep سراسری روی lock:wallet:* / lock:idempotency_lock:* انجام
// نمی‌شود — این‌ها قفل‌های توزیع‌شدهٔ زندهٔ سیستم‌اند (اولین گارد هم‌زمانیِ کیف/ایدهمپوتنسی)
// و حذف‌شان در استارتاپ، پنجرهٔ double-spend/double-settle برای worker/cron های هم‌زمان
// باز می‌کند. قفل‌ها TTLدارند (DistributedLockService: defaultTTL=30s) و ماندهٔ اجرای
// کرش‌شده خودبه‌خود منقضی می‌شود؛ در رقابت هم DistributedLockService خودش wait/retry
// می‌کند. تنها کلیدی که پاک می‌شود قفلِ خودِ سناریوی (4) این تست است
// (AdNotificationDispatcher با TTL 300s) — همان کلیدی که این اسکریپت acquire می‌کند.
try {
    $redis = $container->make(\Core\Redis::class);
    if ($redis->isAvailable()) {
        foreach (['lock:ad_notification_process'] as $k) {
            $redis->del($k);
        }
    }
} catch (\Throwable) {
    // Redis در دسترس نیست — تست‌های وابسته به Redis خودشان fail می‌شوند
}

$cleanup();

// ═══════════════════════════════════════════════════════════════════════════
section('(7a) IdempotencyKey — begin ناموفق → helper هیچ rollbackای نمی‌زند (مالک تراکنش دست‌نخورده)');
// قرارداد جدید: rollback فقط وقتی مجاز است که سطحِ خودِ helper هنوز روی پشته باشد.
// شبیه‌سازی: beginTransaction خود helper می‌ترکد در حالی که تراکنش «مالکِ بیرونی» فعال است —
// کد قدیمی (فقط گارد inTransaction) تراکنش مالک را rollback می‌کرد.
{
    $dbMock = m::mock(Database::class);
    $dbMock->shouldReceive('transactionLevel')->andReturn(1);      // سطحِ قبل از begin (مالک فعال)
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
        $idem->check("{$TAG}_key_beginfail", 987001, 'verify8c.begin_fail', ['x' => 1]);
    } catch (\Throwable $e) {
        $threw = $e;
    }
    ok($threw instanceof \RuntimeException, 'خطای begin به‌صورت RuntimeException به بالا propagate می‌شود | ' . ($threw ? $threw->getMessage() : 'NO-EXCEPTION'));
    m::close();
}

// ═══════════════════════════════════════════════════════════════════════════
section('(7b) IdempotencyKey — throw بعد از commitِ خودِ helper در تراکنش مالک → rollback مالکِ بیرونی ممنوع');
// سناریوی ریشهٔ یافته: مسیرهای «commit(); throw …» در check() — کلید تکراری با دادهٔ متفاوت
// (collision 409) بعد از commitِ helper پرتاب می‌شود؛ کد قدیمی در catch، تراکنشِ مالک را
// rollback می‌کرد و کارِ مالک (رِوی که قبل از check کرده بود) نابود می‌شد.
{
    $db->beginTransaction();
    try {
        $beforeLevel = $db->transactionLevel(); // = 1 (مالک)
        $db->execute("INSERT INTO users (email, status, role, created_at, updated_at) VALUES (?, 'active', 'user', NOW(), NOW())", ["{$TAG}_owner@test.local"]);
        $ownerRowId = (int)$db->getPdo()->lastInsertId();

        $idem = $container->make(\Core\IdempotencyKey::class);
        $key = "{$TAG}_collision_key";

        // بار اول: ساخت کلید با دادهٔ X
        $first = $idem->check($key, 987002, 'verify8c.collision', ['amount' => 100]);
        ok(($first['is_duplicate'] ?? null) === false, 'check اول کلید را می‌سازد (is_duplicate=false)');

        // در همان تراکنش مالک، ردیف مالک هنوز باید باشد و سطح تراکنش هم‌چنان ۱ باشد
        ok($db->transactionLevel() === $beforeLevel, 'سطح تراکنشِ مالک پس از checkِ اول حفظ شده');

        // بار دوم: همان کلید با دادهٔ متفاوت → بعد از commitِ helper استثنای collision
        $collisionThrown = '';
        try {
            $idem->check($key, 987002, 'verify8c.collision', ['amount' => 999]);
        } catch (\RuntimeException $e) {
            $collisionThrown = $e->getMessage();
        }
        ok(str_contains($collisionThrown, 'Idempotency Collision'), 'دادهٔ متفاوت با همان کلید → استثنای Collision (409) | ' . $collisionThrown);

        // ⬅ هستهٔ فیکس: استثنای بالا نباید تراکنشِ مالک را rollback کرده باشد
        ok($db->inTransaction() && $db->transactionLevel() === $beforeLevel, 'تراکنشِ مالک همچنان فعال و در همان سطح است (helper آن را نینداخت)');

        $stillThere = $db->fetch("SELECT id FROM users WHERE id = ?", [$ownerRowId]);
        ok($stillThere !== null, 'ردیفِ مالک که قبل از check ساخته شده بود هنوز موجود است (rollback بیرونی رخ نداده)');

        // سلامت تراکنش مالک: یک tx تو در تو باید بتواند commit شود (isRollbackOnly مسموم نشده)
        $db->transactional(function ($tx) use ($TAG): void {
            $tx->execute("SELECT 1", []);
        });
        ok(true, 'nested transactional داخل تراکنش مالک سالم commit شد (isRollbackOnly=false)');
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

// ═══════════════════════════════════════════════════════════════════════════
section('(7c) IdempotencyService::executeWithTransaction — عملِ شکست کامل rollback، کلید retryable، بدون اجرای دوباره');
// بدون تراکنش بیرونی: wrapper مالکیت تراکنش را دارد (الگوی واقعی مالی)؛ ردیف‌ها با cleanup پاک می‌شوند.
{
    $idemService = $container->make(\App\Services\Shared\IdempotencyService::class);
    $victimTable = 'idempotency_keys';
    $victimMarker = "{$TAG}_victim_" . bin2hex(random_bytes(4));
    $key = "{$TAG}_op_key";
    $attempts = 0;

    $failingOp = function () use ($db, $victimTable, $victimMarker, &$attempts): string {
        $attempts++;
        return $db->transactional(function () use ($db, $victimTable, $victimMarker): string {
            $db->execute("INSERT INTO {$victimTable} (`key`, user_id, action, status, created_at, expires_at)
                          VALUES (?, 987003, 'verify8c.victim', 'pending', NOW(), DATE_ADD(NOW(), INTERVAL 90 DAY))", [$victimMarker]);
            // عمل مالی «نیمه‌اجرا» بعد از نوشتن شکست می‌خورد
            throw new \Core\Exceptions\TransientException('verify8c simulated transient provider failure');
        });
    };

    $threw = null;
    try {
        $idemService->executeWithTransaction('verify8c_scope', 987003, ['op' => 'pay'], $failingOp, $key);
    } catch (\Throwable $e) {
        $threw = $e;
    }
    ok($threw instanceof \Core\Exceptions\TransientException, 'استثنای عملِ شکست‌خورده بدون تغییر propagate شد | ' . ($threw ? get_class($threw) : 'NO'));
    ok($attempts === 1, 'عمل دقیقاً یک‌بار اجرا شد (بدون retry مضاعف)');

    $victimLeft = $db->fetch("SELECT id FROM {$victimTable} WHERE `key` = ?", [$victimMarker]);
    ok($victimLeft === null, 'نوشتهٔ عملِ شکست‌خورده کامل rollback شد (failing op rolls back fully)');

    $keyRow = $db->fetch("SELECT status, result FROM idempotency_keys WHERE `key` = ?", ['verify8c_scope_' . $key]);
    ok($keyRow !== null && $keyRow->status === 'failed_retryable', 'کلید به failed_retryable علامت خورد (قابل تلاش دوباره) | status=' . (string)($keyRow->status ?? 'MISSING'));

    // اجرای دوباره با همان کلید در بازهٔ cooldown → همان معناشناسی خطا، بدون اجرای callback
    $secondRan = false;
    $secondThrew = '';
    try {
        $idemService->executeWithTransaction('verify8c_scope', 987003, ['op' => 'pay'], function () use (&$secondRan): string {
            $secondRan = true;
            return 'SHOULD-NOT-RUN';
        }, $key);
    } catch (\RuntimeException $e) {
        $secondThrew = $e->getMessage();
    }
    ok($secondRan === false, 'callback دوم اجرا نشد (no double execution)');
    ok(str_contains($secondThrew, 'previously failed'), 'فراخوان دوم همان خطای idempotent را می‌گیرد | ' . $secondThrew);

    // گذر از RETRY_DELAY_SECONDS (60s) با کهنه‌کردن created_at → کلید دوباره قابل استفاده
    $db->execute("UPDATE idempotency_keys SET created_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE `key` = ?", ['verify8c_scope_' . $key]);
    $thirdResult = $idemService->executeWithTransaction('verify8c_scope', 987003, ['op' => 'pay'], fn(): string => 'RETRY-SUCCESS', $key);
    ok($thirdResult === 'RETRY-SUCCESS', 'پس از گذر delay، retry با همان کلید موفق اجرا شد (retryable)');
    $finalStatus = (string)($db->fetch("SELECT status FROM idempotency_keys WHERE `key` = ?", ['verify8c_scope_' . $key])->status ?? '');
    ok($finalStatus === 'completed', 'وضعیت نهایی کلید completed است | ' . $finalStatus);

    $db->execute("DELETE FROM idempotency_keys WHERE `key` = ?", ['verify8c_scope_' . $key]);
}

// ═══════════════════════════════════════════════════════════════════════════
section('(1) resolveByAgreement — favor_influencer: آزادسازی اتمیک اسکرو، کیف=لجر، فراخوان دوم fail تمیز');
{
    $buyer  = $makeUserWallet($db, $TAG, '0', '1000.0000');  // خریدار: پولش قفل است
    $seller = $makeUserWallet($db, $TAG, '0', '0');

    $orderId = $makeStoryOrder($db, $buyer, $seller, '1000.0000', '800.0000', 'in_escrow');
    $escrowId = $makeEscrow($db, $orderId, $buyer, $seller, '1000.00000000', 'in_escrow');
    $holdTxId = $makeEscrowHold($db, $buyer, $orderId, '1000.00000000');
    $disputeId = $makeDispute($db, $orderId, $buyer, $seller);

    $svc = $container->make(\App\Services\Dispute\DisputeCommandService::class);
    $result = $svc->resolveByAgreement($disputeId, $buyer, 'توافق طرفین: سفارش انجام شد', 'favor_influencer');
    ok(($result['success'] ?? null) === true, 'resolveByAgreement موفق | ' . (string)($result['message'] ?? ''));

    $escrowRow = $db->fetch("SELECT status FROM escrow_transactions WHERE id = ?", [$escrowId]);
    ok($escrowRow !== null && $escrowRow->status === 'released', 'اسکرو به released رفت (آزادی وجه در همان تراکنش) | ' . (string)($escrowRow->status ?? 'MISSING'));

    $disputeRow = $db->fetch("SELECT status, resolution_note, resolved_by FROM disputes WHERE id = ?", [$disputeId]);
    ok($disputeRow !== null && $disputeRow->status === 'resolved_peer', 'dispute به resolved_peer رفت | ' . (string)($disputeRow->status ?? 'MISSING'));
    ok($disputeRow !== null && (int)$disputeRow->resolved_by === $buyer, 'resolved_by = طرفِ توافق‌کننده');

    $orderRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderId]);
    ok($orderRow !== null && $orderRow->status === 'completed', 'سفارش هم‌تراز با سرنوشت اسکرو (completed) | ' . (string)($orderRow->status ?? 'MISSING'));

    $walletBuyer = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer]);
    $walletSeller = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$seller]);
    ok((string)$walletBuyer->locked_irt === '0.00000000' && (string)$walletBuyer->balance_irt === '0.00000000', 'کیف خریدار: locked 1000→0 بدون برگشت به balance (پول به فروشنده آزاد شد)');
    ok(bccomp((string)$walletSeller->balance_irt, '800', 4) === 0, 'سهم اینفلوئنسر دقیقاً 800 واریز شد | ' . (string)$walletSeller->balance_irt);

    // دو-ورودیت دفتر کل: موجودی کیف = credit − debit همان حساب wallet:{id}
    $recon = $container->make(\App\Services\ReconciliationService::class);
    $rSeller = $recon->verifyConsistency($seller, 'irt');
    $rBuyer = $recon->verifyConsistency($buyer, 'irt');
    ok(($rSeller['valid'] ?? null) === true, 'ledger consistency فروشنده (wallet=credit−debit) | ' . (string)($rSeller['message'] ?? ''));
    ok(($rBuyer['valid'] ?? null) === true, 'ledger consistency خریدار | ' . (string)($rBuyer['message'] ?? ''));

    $holdRow = $db->fetch("SELECT status FROM transactions WHERE transaction_id = ?", [$holdTxId]);
    ok($holdRow !== null && $holdRow->status === 'completed', 'hold خریدار نهایی (completed) شد — بدون پولِ معلق');

    // ── فراخوان دوم: پروندهٔ حل‌شده → fail تمیز، بدون هیچ حرکت پول جدید
    $txCountBefore = (int)$db->fetchColumn("SELECT COUNT(*) FROM transactions");
    $second = $svc->resolveByAgreement($disputeId, $buyer, 'دوباره', 'favor_influencer');
    $txCountAfter = (int)$db->fetchColumn("SELECT COUNT(*) FROM transactions");
    ok(($second['success'] ?? null) === false, 'resolve دوم روی پروندهٔ بسته‌شده با شکست تمیز رد می‌شود | ' . (string)($second['message'] ?? ''));
    ok($txCountBefore === $txCountAfter, 'فراخوان دوم هیچ تراکنش/حرکت پولی جدیدی نساخت (بدون پرداخت دوبل)');

    // ── fail-closed: dispute بدون اسکرو → هیچ چیز persist نمی‌شود
    $o2 = $makeStoryOrder($db, $buyer, $seller, '700.0000', '560.0000', 'in_escrow');
    $d2 = $makeDispute($db, $o2, $buyer, $seller);
    $sellerBalBefore = (string)$db->fetch("SELECT balance_irt FROM wallets WHERE user_id = ?", [$seller])->balance_irt;
    $escrowCountBefore = (int)$db->fetchColumn("SELECT COUNT(*) FROM escrow_transactions");
    $dispute2Before = (string)$db->fetch("SELECT status FROM disputes WHERE id = ?", [$d2])->status;

    $failRes = null;
    $failThrew = null;
    try {
        $failRes = $svc->resolveByAgreement($d2, $buyer, 'توافق بی‌اسکرو', 'favor_influencer');
    } catch (\Throwable $e) {
        $failThrew = $e;
    }
    $failGraceful = is_array($failRes) && ($failRes['success'] ?? null) === false;
    ok($failGraceful || $failThrew !== null, 'شکست اسکرو به صورت شکست صریح ظاهر می‌شود (پیام یا استثنا)');
    $dispute2After = (string)$db->fetch("SELECT status FROM disputes WHERE id = ?", [$d2])->status;
    $order2After = (string)$db->fetch("SELECT status FROM story_orders WHERE id = ?", [$o2])->status;
    $escrowCountAfter = (int)$db->fetchColumn("SELECT COUNT(*) FROM escrow_transactions");
    $sellerBalAfter = (string)$db->fetch("SELECT balance_irt FROM wallets WHERE user_id = ?", [$seller])->balance_irt;
    ok($dispute2After === $dispute2Before, 'fail-closed: dispute همچنان open_peer است | ' . $dispute2After);
    ok($order2After === 'in_escrow', 'fail-closed: سفارش دست‌نخورده | ' . $order2After);
    ok($escrowCountBefore === $escrowCountAfter, 'fail-closed: هیچ ردیف اسکروی جدیدی ساخته نشد');
    ok($sellerBalAfter === $sellerBalBefore, 'fail-closed: هیچ پولی جابه‌جا نشد | ' . $sellerBalAfter);
}

// ═══════════════════════════════════════════════════════════════════════════
section('(1b) resolveByAgreement — favor_customer: برگشت وجه escrow به خریدار (locked→balance)');
{
    $buyer  = $makeUserWallet($db, $TAG, '0', '500.0000');
    $seller = $makeUserWallet($db, $TAG, '0', '0');

    $orderId = $makeStoryOrder($db, $buyer, $seller, '500.0000', '400.0000', 'in_escrow');
    $escrowId = $makeEscrow($db, $orderId, $buyer, $seller, '500.00000000', 'in_escrow');
    $holdTxId = $makeEscrowHold($db, $buyer, $orderId, '500.00000000');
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

// ═══════════════════════════════════════════════════════════════════════════
section('(2) InfluencerCommandService::respondToOrder — شکست refund → سفارش گیر نمی‌کند؛ موفقیت → refund واقعی اسکرو');
{
    $influencerSvc = $container->make(\App\Services\Influencer\InfluencerCommandService::class);

    // (a) سناریوی شکست: سفارش pending بدون اسکرو → refund می‌ترکد → کل تراکنش rollback → وضعیت دست‌نخورده
    $buyer = $makeUserWallet($db, $TAG, '0', '300.0000');
    $seller = $makeUserWallet($db, $TAG, '0', '0');
    $orderFail = $makeStoryOrder($db, $buyer, $seller, '300.0000', '240.0000', 'pending');
    // عمداً هیچ escrow_transactions ای برای این سفارش نمی‌سازیم

    $resFail = $influencerSvc->respondToOrder($orderFail, $seller, 'reject', 'برای تست شکست');
    ok(($resFail['success'] ?? null) === false, 'ردِ سفارش با شکست refund → شکست صریح به caller | ' . (string)($resFail['message'] ?? ''));
    $statusAfterFail = (string)$db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderFail])->status;
    ok($statusAfterFail === 'pending', 'سفارش گیر نکرد: وضعیت همچنان pending (نیمه‌وضعیت ممنوع) | ' . $statusAfterFail);

    // (b) سناریوی موفق: رد سفارش با اسکرو سالم → پول واقعاً به خریدار برمی‌گردد
    $buyer2 = $makeUserWallet($db, $TAG, '0', '450.0000');
    $seller2 = $makeUserWallet($db, $TAG, '0', '0');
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

    // (c) مسیر کرون: سفارش منقضی با اسکرو → auto-reject + refund اتمیک؛ سفارش منقضی بی‌اسکرو → دست‌نخورده
    $expiredCountBefore = (int)$db->fetchColumn(
        "SELECT COUNT(*) FROM story_orders WHERE status IN ('pending','paid','pending_acceptance') AND created_at <= DATE_SUB(NOW(), INTERVAL 12 HOUR)"
    );
    if ($expiredCountBefore === 0) {
        $buyer3 = $makeUserWallet($db, $TAG, '0', '200.0000');
        $seller3 = $makeUserWallet($db, $TAG, '0', '0');
        $buyer4 = $makeUserWallet($db, $TAG, '0', '100.0000');
        $seller4 = $makeUserWallet($db, $TAG, '0', '0');
        $oldStamp = date('Y-m-d H:i:s', time() - 13 * 3600);
        $orderExpOk = $makeStoryOrder($db, $buyer3, $seller3, '200.0000', '160.0000', 'pending', $oldStamp);
        $makeEscrow($db, $orderExpOk, $buyer3, $seller3, '200.00000000', 'in_escrow');
        $makeEscrowHold($db, $buyer3, $orderExpOk, '200.00000000');
        $orderExpFail = $makeStoryOrder($db, $buyer4, $seller4, '100.0000', '80.0000', 'pending', $oldStamp);
        // بی‌اسکرو → refund می‌ترکد → claim هم rollback می‌شود

        $count = $influencerSvc->processExpiredPendingAcceptance();
        $expOkRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderExpOk]);
        $expFailRow = $db->fetch("SELECT status FROM story_orders WHERE id = ?", [$orderExpFail]);
        $w3 = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer3]);
        $w4 = $db->fetch("SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?", [$buyer4]);
        ok($count >= 1, 'کرون سفارش‌های منقضی را پردازش کرد | count=' . $count);
        ok($expOkRow !== null && $expOkRow->status === 'refunded' && bccomp((string)$w3->balance_irt, '200', 4) === 0, 'کرون: سفارش منقضیِ دارای اسکرو → refunded + وجه برگشت | status=' . (string)($expOkRow->status ?? '?') . ' balance=' . (string)$w3->balance_irt);
        ok($expFailRow !== null && $expFailRow->status === 'pending' && (string)$w4->locked_irt === '100.00000000', 'کرون: سفارش منقضیِ بی‌اسکرو → گیر نکرد (هم‌چنان pending، locked دست‌نخورده) | status=' . (string)($expFailRow->status ?? '?'));
    } else {
        echo "  [PASS-note] کرون processExpiredPendingAcceptance برای پرهیز از دست‌زدن به {$expiredCountBefore} سفارش واقعیِ منقضی اجرا نشد (مسیر refundCustomer همان مسیر تأییدشدهٔ respondToOrder است)\n";
    }
}

// ═══════════════════════════════════════════════════════════════════════════
section('(3) DirectMessage — شمارندهٔ unread دقیق در چرخهٔ ارسال/خواندن + شبکهٔ ایمنی recount');
{
    $db->beginTransaction();
    $redis = $container->make(\Core\Redis::class);
    $unreadKeys = [];
    try {
        $dmCmd = $container->make(\App\Services\DirectMessageCommandService::class);
        $a = $makeUserWallet($db, $TAG); // فرستنده
        $b = $makeUserWallet($db, $TAG); // گیرنده

        $unreadKey = 'unread:' . $b . ':' . $a;
        $unreadKeys[] = $unreadKey;
        $redis->del($unreadKey);

        // ارسال ۳ پیام → شمارنده دقیقاً ۳
        for ($i = 1; $i <= 3; $i++) {
            $sent = $dmCmd->sendMessage($a, $b, "verify8c پیام شماره {$i}");
            if (isset($sent['error'])) {
                throw new \RuntimeException('sendMessage failed: ' . $sent['error']);
            }
        }
        $counterAfterSend = (int)$redis->get($unreadKey);
        ok($counterAfterSend === 3, 'سه پیام → شمارنده دقیقاً 3 | ' . $counterAfterSend);
        ok($redis->get($unreadKey) === (string)$counterAfterSend, 'هیچ واگرایی بعد از ارسال نیست');

        // drift مصنوعی (مثل شکست incr یا commit) → شبکهٔ ایمنی markAsRead باید اصلاحش کند
        $redis->set($unreadKey, '99');
        $dmCmd->markAsRead($b, $a);
        $existsAfterRead = $redis->get($unreadKey);
        $dbUnread = (int)$db->fetchColumn(
            "SELECT COUNT(*) FROM direct_messages WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL AND (deleted_by IS NULL OR deleted_by <> ?)",
            [$b, $a, $b]
        );
        ok($existsAfterRead === false || (int)$existsAfterRead === $dbUnread, 'drift 99 پس از markAsRead با recount از منبع حقیقت اصلاح شد (کلید حذف/دقیق) | redis=' . var_export($existsAfterRead, true) . ' db=' . $dbUnread);
        ok($dbUnread === 0, 'همهٔ پیام‌ها خوانده شدند (db unread=0)');

        // پیام جدید بعد از خواندن → دقیقاً ۱
        $sent = $dmCmd->sendMessage($a, $b, 'verify8c پیام پس از خواندن');
        if (isset($sent['error'])) {
            throw new \RuntimeException('sendMessage failed: ' . $sent['error']);
        }
        $counterAfterNew = (int)$redis->get($unreadKey);
        ok($counterAfterNew === 1, 'پیام جدید → شمارنده دقیقاً 1 (بدون به‌ارث‌رسیدن drift) | ' . $counterAfterNew);

        // سازگاری همیشگی: مقدار redis == شمارش DB در هر نقطه
        $dbUnread2 = (int)$db->fetchColumn(
            "SELECT COUNT(*) FROM direct_messages WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL",
            [$b, $a]
        );
        ok($counterAfterNew === $dbUnread2, 'شمارنده و DB هم‌قیمت‌اند | redis=' . $counterAfterNew . ' db=' . $dbUnread2);
    } finally {
        foreach ($unreadKeys as $k) {
            try { $redis->del($k); } catch (\Throwable) {}
        }
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

// ═══════════════════════════════════════════════════════════════════════════
section('(4) AdNotificationDispatcher — بچ گیرندگان دقیقاً به «واحدهای شارژشده» برش می‌خورد');
{
    // ۱۰۰ گیرندهٔ سینتتیک (کل کاندیدهای FCM در DB صفر است → بچ کاملاً ماست)
    $adUserIds = [];
    $values = [];
    for ($i = 1; $i <= 100; $i++) {
        $values[] = "('{$TAG}_aduser{$i}_" . bin2hex(random_bytes(3)) . "@test.local', 'active', 'user', NOW(), NOW())";
    }
    $db->execute("INSERT INTO users (email, status, role, created_at, updated_at) VALUES " . implode(',', $values), []);
    $minId = (int)$db->fetchColumn("SELECT MIN(id) FROM users WHERE email LIKE ?", ["{$TAG}_aduser%"]);
    $maxId = (int)$db->fetchColumn("SELECT MAX(id) FROM users WHERE email LIKE ?", ["{$TAG}_aduser%"]);
    $adUserIds = range($minId, $maxId);
    $registry['users'] = array_merge($registry['users'], $adUserIds);
    $devValues = array_map(fn($uid) => "({$uid}, 'fcm_verify8c_token_{$uid}_abcdefghijklmnop', 'android', NOW(), NOW(), NOW())", $adUserIds);
    $db->execute("INSERT INTO user_devices (user_id, fcm_token, platform, last_activity, created_at, updated_at) VALUES " . implode(',', $devValues), []);

    // کمپین نوتیفیکیشن فعال
    $db->execute(
        "INSERT INTO ads (user_id, title, type, status, total_budget, remaining_budget, spent_budget, restrictions, link, currency, created_at, updated_at)
         VALUES (?, ?, 'notification', 'active', 1000000, 1000000, 0, ?, '#', 'irt', NOW(), NOW())",
        [$minId, "{$TAG}_campaign", json_encode(['push_body' => 'بدنهٔ آزمایشی verify8c'], JSON_UNESCAPED_UNICODE)]
    );
    $adId = (int)$db->getPdo()->lastInsertId();
    $registry['ads'][] = $adId;

    // بچ مورد انتظار: همان SQL سرویس
    $expectedBatch = array_map('intval', array_column(
        $db->fetchAll(
            "SELECT DISTINCT u.id FROM users u
             JOIN user_devices ud ON u.id = ud.user_id
             WHERE ud.fcm_token IS NOT NULL AND LENGTH(ud.fcm_token) > 10 AND u.status = 'active' AND u.id > 0
             ORDER BY u.id ASC LIMIT 100", []
        ) ?: [], 'id'
    ));
    ok(count($expectedBatch) === 100, 'بچِ ۱۰۰ گیرنده‌ای آماده شد (مطابق کوئری خود سرویس) | n=' . count($expectedBatch));

    $makeDispatcher = function (array $consumeResult, array &$sentBatches, array &$consumeCalls) use ($container, $db, $adId) {
        // هر سناریو باید بچِ تازه بگیرد: نشانگر keyset را به صفر برمی‌گردانیم
        $db->execute(
            "UPDATE ads SET restrictions = ? WHERE id = ?",
            [json_encode(['push_body' => 'بدنهٔ آزمایشی verify8c', 'last_processed_user_id' => 0], JSON_UNESCAPED_UNICODE), $adId]
        );
        $notificationService = m::mock(\App\Services\Notification\NotificationService::class);
        $notificationService->shouldReceive('sendBulk')->andReturnUsing(function (...$args) use (&$sentBatches) {
            $sentBatches[] = array_map('intval', $args[0]);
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
    ok(count($consumeCalls) === 1 && (float)$consumeCalls[0]['units'] === 100.0, 'consumeDeliveryBudget با units=100 درخواست شد | units=' . (string)($consumeCalls[0]['units'] ?? '-'));
    ok(count($sentBatches) === 1 && count($sentBatches[0]) === 60, 'ارسال دقیقاً به ۶۰ گیرندهٔ پرداخت‌شده محدود شد (قبلاً ۱۰۰ نوتیف با شارژ ۶۰) | sent=' . (string)count($sentBatches[0] ?? []));
    ok(($sentBatches[0] ?? []) === array_slice($expectedBatch, 0, 60), 'برش روی ۶۰ گیرندهٔ اولِ همان بچِ keyset (u.id ASC) است');
    ok((int)($stats1['total_sent'] ?? 0) === 60, 'آمار total_sent=60 | ' . (string)($stats1['total_sent'] ?? -1));

    // حالت ۲: شارژ کامل ۱۰۰ → هر ۱۰۰ گیرنده
    $sentBatches = [];
    $consumeCalls = [];
    $d2 = $makeDispatcher(['success' => true, 'duplicate' => false, 'units' => 100, 'amount' => '100'], $sentBatches, $consumeCalls);
    $d2->processAdNotifications();
    ok(count($sentBatches) === 1 && count($sentBatches[0]) === 100, 'با شارژ کامل ۱۰۰ واحد، هر ۱۰۰ گیرنده ارسال می‌شوند | sent=' . (string)count($sentBatches[0] ?? []));

    // حالت ۳: بچ duplicate (قبلاً شارژ شده) → هیچ ارسالی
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
}

// ═══════════════════════════════════════════════════════════════════════════
section('(5) FraudDetectionService — fraud_calculation_logs با کلیدهای کانونی و مقادیر غیرصفر');
{
    $db->beginTransaction();
    try {
        $fresh = $makeUserWallet($db, $TAG); // حساب تازه: account_age=0 → factor=100
        // fraud_score=95 → reputation = 100-95 = 5 → reputation_factor=80 (قطعی و غیرصفر)
        $db->execute("UPDATE users SET fraud_score = 95 WHERE id = ?", [$fresh]);
        $fraud = $container->make(\App\Services\AntiFraud\FraudDetectionService::class);
        $score = $fraud->calculateFraudScore($fresh);
        ok($score > 0, 'امتیاز fraud محاسبه شد | score=' . $score);

        $logRow = $db->fetch(
            "SELECT * FROM fraud_calculation_logs WHERE user_id = ? ORDER BY id DESC LIMIT 1",
            [$fresh]
        );
        ok($logRow !== null, 'ردیف fraud_calculation_logs نوشته شد');
        ok($logRow !== null && (int)$logRow->account_age_factor === 100, 'account_age_factor=100 (حساب تازه) — قبلاً همیشه صفر ثبت می‌شد | ' . (string)($logRow->account_age_factor ?? '-'));
        ok($logRow !== null && (int)$logRow->reputation_factor === 80, 'reputation_factor=80 (شهرت 100-95=5) — کلید هم‌نام ستون writer | ' . (string)($logRow->reputation_factor ?? '-'));
        ok($logRow !== null && (int)$logRow->final_score === $score, 'final_score منطبق بر نمرهٔ بازگشتی | log=' . (string)($logRow->final_score ?? '-') . ' vs ' . $score);
        ok($logRow !== null && $score === 44, 'نمرهٔ قطعی فرمول وزنی: 100×0.2 + 80×0.3 = 44 | ' . $score);

        // reader: مدل همان ستون‌ها را می‌خواند (هم‌ترازی writer/reader)
        $velocityModel = $container->make(\App\Models\VelocityAndScoreModel::class);
        ok(method_exists($velocityModel, 'logFraudCalculation'), 'writer (VelocityAndScoreModel::logFraudCalculation) با ستون‌های کانونی موجود است');
        $allZero = $logRow !== null
            && (int)$logRow->account_age_factor === 0
            && (int)$logRow->reputation_factor === 0
            && (int)$logRow->velocity_factor === 0
            && (int)$logRow->geographic_factor === 0;
        ok(!$allZero, 'دیگر «همه‌صفر» ثبت نمی‌شود (mismatch کلیدی ریشه‌کن شد)');
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

// ═══════════════════════════════════════════════════════════════════════════
section('(6) AnalyticsQueryService — سکشن users در summary');
{
    $analytics = $container->make(\App\Services\Analytics\AnalyticsQueryService::class);
    $summaryUsers = $analytics->getDashboardSummary(['users']);
    ok(array_key_exists('users', $summaryUsers), "getDashboardSummary(['users']) سکشن users را برمی‌گرداند | keys=" . implode(',', array_keys($summaryUsers)));
    ok(is_array($summaryUsers['users'] ?? null) && $summaryUsers['users'] !== [], 'محتوای سکشن users دادهٔ واقعی است (آرایهٔ غیرخالی)');

    $summaryAll = $analytics->getDashboardSummary([]);
    ok(array_key_exists('users', $summaryAll), 'خلاصهٔ کامل (بدون فیلتر) هم users دارد | keys=' . implode(',', array_keys($summaryAll)));
    ok(!method_exists($analytics, 'getUsersStats'), 'ریشهٔ باگ: getUsersStats هیچ‌گاه وجود خارجی نداشت (getUserStats کانونی است)');
    ok(method_exists($analytics, 'getUserStats'), 'getUserStats متد واقعی و هم‌نام با مصرف‌کننده‌هاست');
}

// ═══════════════════════════════════════════════════════════════════════════
section('(+) DashboardService::syncEmergencyLogs — اول persist موفق، بعد حذف فایل');
{
    $emergencyFile = $container->make(\Core\PathResolver::class)->storage('logs/sentry_emergency.jsonl');
    $realContent = file_exists($emergencyFile) ? (string)file_get_contents($emergencyFile) : null;

    $marker = 'verify8c_emergency_' . bin2hex(random_bytes(4));
    file_put_contents($emergencyFile, json_encode(['message' => $marker, 'ip' => '127.0.0.1', 'timestamp' => time()]) . "\n");

    // موفق: ردیف در DB (داخل تراکنش) و بعدش فایل حذف می‌شود
    $db->beginTransaction();
    try {
        $dashboard = $container->make(\App\Services\Sentry\Analytics\DashboardService::class);
        $ref = new \ReflectionMethod($dashboard, 'syncEmergencyLogs');
        $ref->setAccessible(true);
        $ref->invoke($dashboard);

        ok(!file_exists($emergencyFile), 'پس از persist موفق، فایل حذف شد (delete-after-success)');
        $eventRow = $db->fetch("SELECT id FROM sentry_events WHERE message = ? LIMIT 1", [$marker]);
        ok($eventRow !== null, 'رخداد اضطراری قبل از حذف، واقعاً در sentry_events persist شده بود');
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // فایل حذف‌شدهٔ ما بازسازی نمی‌شود (خودمان ساختیم)؛ محتوای واقعیِ پیشین بازیابی می‌شود
        if ($realContent !== null) {
            file_put_contents($emergencyFile, $realContent);
        }
    }

    // شکست: createIssue می‌ترکد → فایل باید بماند (تلاش دوباره در sync بعدی)
    $modelMock = m::mock(\App\Models\SentryModel::class);
    $modelMock->shouldReceive('findExistingIssue')->andReturn(null);
    $modelMock->shouldReceive('findReopenableIssue')->andReturn(null);
    $modelMock->shouldReceive('createIssue')->andThrow(new \RuntimeException('simulated db outage'));
    $loggerMock = m::mock(\App\Contracts\LoggerInterface::class);
    $loggerMock->shouldIgnoreMissing();

    file_put_contents($emergencyFile, json_encode(['message' => $marker . '_fail', 'ip' => '127.0.0.1', 'timestamp' => time()]) . "\n");
    $svcFail = new \App\Services\Sentry\Analytics\DashboardService($modelMock, m::mock(\App\Contracts\CacheInterface::class), $container->make(\Core\PathResolver::class));
    $ref2 = new \ReflectionMethod($svcFail, 'syncEmergencyLogs');
    $ref2->setAccessible(true);
    try {
        $ref2->invoke($svcFail);
    } catch (\Throwable) {
        // هرگز نباید بیرون بزند
    }
    ok(file_exists($emergencyFile), 'شکست persist → فایل حذف نشد (رخدادها برای sync بعدی می‌مانند)');
    if ($realContent !== null) {
        file_put_contents($emergencyFile, $realContent);
    } else {
        @unlink($emergencyFile);
    }
    m::close();
}

// ═══════════════════════════════════════════════════════════════════════════
section('(+) AlertDispatcher — toggle push_alerts روی «همهٔ» کانال‌ها اعمال می‌شود');
{
    $makeChannel = fn(string $type) => (object)['id' => 77, 'channel_type' => $type, 'config' => json_encode(['bot_token' => 't', 'chat_id' => 1, 'url' => 'https://x']), 'is_active' => 1];

    $run = function (bool $pushEnabled) use ($makeChannel) {
        $history = [];
        $model = m::mock(\App\Models\SentryModel::class);
        $model->shouldReceive('getLastAlert')->andReturn(null);
        $model->shouldReceive('storeAlert')->andReturn(123);
        $model->shouldReceive('getActiveChannels')->andReturn([$makeChannel('telegram'), $makeChannel('slack')]);
        $model->shouldReceive('recordNotificationHistory')->andReturnUsing(function ($cid, $aid, $status) use (&$history) {
            $history[] = $status;
            return true;
        });
        $model->shouldReceive('markAlertAsSent')->andReturn(true);

        $logged = [];
        $logger = m::mock(\App\Contracts\LoggerInterface::class);
        foreach (['info', 'warning', 'error', 'debug'] as $lvl) {
            $logger->shouldReceive($lvl)->andReturnUsing(function (...$args) use (&$logged, $lvl) {
                $logged[] = $lvl . ':' . (is_string($args[0] ?? null) ? $args[0] : '');
                return null;
            });
        }

        $settings = m::mock(\App\Services\Settings\AppSettings::class);
        $settings->shouldReceive('get')->with('sentry.push_alerts_enabled', true)->andReturn($pushEnabled);

        $dispatcher = new \App\Services\Sentry\Alerting\AlertDispatcher($model, $logger, \Core\EventDispatcher::getInstance(), $settings);
        $event = new \App\Events\AlertRequestedEvent([
            'type' => 'custom', 'severity' => 'critical',
            'title' => 'verify8c toggle test', 'message' => 'body', 'metadata' => [],
        ]);
        $result = $dispatcher->handleAlertRequest($event);
        return [$result, $history, $logged];
    };

    // toggle OFF: کانال‌های telegram و slack (قبلاً slack نادیده می‌گرفت toggle را)
    [$resOff, $histOff, $logOff] = $run(false);
    $skipLogs = count(array_filter($logOff, fn($l) => str_contains($l, 'alert.push_disabled_channel_skipped')));
    ok($resOff === false, 'با toggle خاموش، dispatch به هیچ کانالی نمی‌رسد');
    ok($histOff === ['failed', 'failed'], 'هر دو کانال (telegram+slack) بدون ارسال خارجی علامت failed خوردند | ' . json_encode($histOff));
    ok($skipLogs === 2, 'گارد toggle در sendToChannel برای هر دو کانال log شد | skips=' . $skipLogs);

    // toggle ON: اجرا از گارد عبور می‌کند و به match کانال‌ها می‌رسد (برای نوع ناشناخته false بدون skip-log)
    [$resOn, $histOn, $logOn] = $run(true);
    $skipLogsOn = count(array_filter($logOn, fn($l) => str_contains($l, 'alert.push_disabled_channel_skipped')));
    ok($skipLogsOn === 0, 'با toggle روشن، گارد skip اجرا نمی‌شود (ارسال مجاز)');
    ok($histOn === ['failed', 'failed'], 'کانال‌ها به مرحلهٔ ارسال واقعی رسیدند (نوع ناشناخته → failed تمیز) | ' . json_encode($histOn));
    m::close();
}

// ═══════════════════════════════════════════════════════════════════════════
section('(+) WebSocketService — claim صف delayed اتمیک (Lua) → بدون پیام مضاعف');
{
    $redis = $container->make(\Core\Redis::class);
    $room = 'verify8c_room_' . bin2hex(random_bytes(3));
    $delayedKey = 'delayed:' . $room;
    $queueKey = 'queue:' . $room;
    try {
        $ws = $container->make(\App\Services\WebSocketService::class);

        $msgs = [];
        for ($i = 0; $i < 3; $i++) {
            $payload = json_encode(['id' => "m{$i}_{$room}", 'room' => $room, 'type' => 'general', 'body' => "v{$i}"]);
            $msgs[] = $payload;
            $redis->zAdd($delayedKey, time() - 10, $payload); // ready
        }
        $future = json_encode(['id' => "future_{$room}", 'room' => $room, 'type' => 'general', 'body' => 'later']);
        $redis->zAdd($delayedKey, time() + 300, $future); // آینده
        $redis->expire($delayedKey, 3600);

        $ref = new \ReflectionMethod($ws, 'processDelayedMessages');
        $ref->setAccessible(true);
        $ref->invoke($ws, $room);
        $ref->invoke($ws, $room); // فراخوان دوم (مثل پروسهٔ رقیب بعد از claim اول)

        $queue = $redis->lRange($queueKey, 0, -1) ?: [];
        $unique = array_unique($queue);
        ok(count($queue) === 3, 'دقیقاً ۳ پیامِ ready به صف تحویل رفت | len=' . count($queue));
        ok(count($unique) === 3, 'هیچ پیام مضاعفی وجود ندارد (claim اتمیک، نه دو-مرحله‌ای) | unique=' . count($unique));
        sort($msgs);
        $got = $queue;
        sort($got);
        ok($got === $msgs, 'محتوای پیام‌ها بدون تغییر claim شد');

        $remaining = (int)$redis->zCard($delayedKey);
        ok($remaining === 1, 'فقط پیام آینده در zset مانده (readyها یک‌بار مصرف شدند) | remaining=' . $remaining);
        ok($redis->zScore($delayedKey, $future) !== null, 'پیام آینده claim نشد (score-bound درست)');
    } finally {
        $redis->del($delayedKey);
        $redis->del($queueKey);
    }
}

// ═══════════════════════════════════════════════════════════════════════════
section('(+) ScheduledPaymentService — هیچ قفل ردیف کیف (FOR UPDATE) قبل از قفل Redis درون withdraw نیست');
{
    $ref = new \ReflectionMethod(\App\Services\ScheduledPaymentService::class, 'processDuePayments');
    $src = (string)file_get_contents($ref->getFileName());
    $start = (int)$ref->getStartLine();
    $end = (int)$ref->getEndLine();
    // حذف کامنت‌ها (متنِ توضیحِ فیکس خودش «FOR UPDATE» دارد) — فقط کدِ اجرایی سنجیده می‌شود
    $body = implode("\n", array_slice(explode("\n", $src), $start - 1, $end - $start + 1));
    $codeOnly = preg_replace('/\/\*.*?\*\//s', '', $body);
    $codeOnly = preg_replace('/^\s*\/\/.*$/m', '', (string)$codeOnly);

    $preWithdrawPart = ($pos = mb_strpos((string)$codeOnly, 'walletService->withdraw')) !== false ? mb_substr((string)$codeOnly, 0, $pos) : (string)$codeOnly;
    ok(!str_contains($preWithdrawPart, 'FOR UPDATE'), 'بدنهٔ حلقهٔ پردازش تا قبل از withdraw() هیچ FOR UPDATE ای ندارد (اولین قفلِ کیف = قفل Redis داخل withdraw)');
    ok(str_contains($body, 'walletService->withdraw'), 'برداشت از مسیر walletService->withdraw (قفل Redis-first) انجام می‌شود');
    ok(str_contains($body, 'idempotency_key'), 'کلید idempotency هر پرداختِ زمان‌بندی‌شده صریح است');
}

// ═══════════════════════════════════════════════════════════════════════════
section('پاک‌سازی — صفر ردپا روی DB زنده');
{
    $cleanup();
    $userIds = $idList($registry['users']);
    $residueChecks = [
        'users'            => "SELECT COUNT(*) FROM users WHERE id IN ({$userIds})",
        'wallets'          => "SELECT COUNT(*) FROM wallets WHERE user_id IN ({$userIds})",
        'story_orders'     => "SELECT COUNT(*) FROM story_orders WHERE customer_id IN ({$userIds}) OR influencer_user_id IN ({$userIds})",
        'escrows'          => "SELECT COUNT(*) FROM escrow_transactions WHERE buyer_id IN ({$userIds}) OR seller_id IN ({$userIds})",
        'disputes'         => "SELECT COUNT(*) FROM disputes WHERE reason LIKE '%verify8c%'",
        'idempotency_keys' => "SELECT COUNT(*) FROM idempotency_keys WHERE `key` LIKE '%verify8c%'",
        'direct_messages'  => "SELECT COUNT(*) FROM direct_messages WHERE sender_id IN ({$userIds}) OR recipient_id IN ({$userIds})",
        'transactions'     => "SELECT COUNT(*) FROM transactions WHERE device_fingerprint = 'verify8c' OR idempotency_key LIKE 'verify8c%'",
        'outbox_events'    => "SELECT COUNT(*) FROM outbox_events WHERE payload LIKE '%verify8c%'",
        'ads'              => "SELECT COUNT(*) FROM ads WHERE title LIKE 'verify8c\\_%'",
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
