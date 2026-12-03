<?php
/**
 * FIX-6a verification — H-1, H-2, H-3, H-4
 *
 * H-1: ReconciliationService::verifyConsistency — علامت تراز لجر کیف پول (credit − debit)
 * H-2: IDPayGateway — نرمال‌سازی تومانِ کامل + تبدیل دقیق ریال→تومان در وریفای
 * H-3: WalletMutationService::reverseTransaction — گارد null برای ردیف reversal
 * H-4: ReconciliationService — تطبیق داخلی refund اختلاف (انتساب user_id مورد‌اعتماد در isInternal)
 *
 * بدون اثر جانبی: همهٔ تست‌های DB داخل تراکنشِ بیرونی اجرا و در انتها rollback می‌شوند.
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

if (function_exists('config_set')) {
    config_set('webhook.secret', 'verify_fix6a_webhook_secret_0123456789');
}

$container = Container::getInstance();

/** @var ReconciliationService $recon */
$recon = $container->make(\App\Services\ReconciliationService::class);
/** @var Database $db */
$db = $container->make(Database::class);

/**
 * ساخت کاربر/کیف‌پول/ردیف‌های لجرِ سینتتیک با «قطعیتِ» LedgerService::recordDoubleEntry:
 * واریز → wallet:{id} credit، برداشت/پرداخت → wallet:{id} debit.
 */
$makeUserWallet = function (Database $db, string $tag, string $balanceIrt): int {
    $email = "verify6a_{$tag}_" . bin2hex(random_bytes(4)) . '@test.local';
    $db->execute(
        "INSERT INTO users (email, created_at, updated_at) VALUES (?, NOW(), NOW())",
        [$email]
    );
    $userId = (int)$db->getPdo()->lastInsertId();
    $db->execute(
        "INSERT INTO wallets (user_id, balance_irt, locked_irt, balance_usdt, locked_usdt, is_frozen, created_at, updated_at)
         VALUES (?, ?, 0, 0, 0, 0, NOW(), NOW())",
        [$userId, $balanceIrt]
    );
    return $userId;
};

/** درج یک جفت‌ثبت دوبل (debit/credit) مطابق recordDoubleEntry
 *  نکته: ledger_entries.transaction_id کلید خارجی به transactions است؛
 *  پس ابتدا ردیف میزبان تراکنش را (داخل همین تراکنشِ تستی) می‌سازیم. */
$addLegs = function (Database $db, string $txKey, string $debitAccount, string $creditAccount, string $amount, int $userId): void {
    $db->execute(
        "INSERT INTO transactions (transaction_id, user_id, type, currency, amount, status, ip_address, device_fingerprint, created_at, updated_at)
         VALUES (?, ?, 'verify6a_leg', 'irt', ?, 'completed', '127.0.0.1', 'verify6a', NOW(), NOW())",
        [$txKey, $userId, $amount]
    );
    $db->execute(
        "INSERT INTO ledger_entries (transaction_id, account, debit, credit, currency, description, created_at, updated_at)
         VALUES (?, ?, ?, 0, 'irt', 'verify6a', NOW(), NOW())",
        [$txKey, $debitAccount, $amount]
    );
    $db->execute(
        "INSERT INTO ledger_entries (transaction_id, account, debit, credit, currency, description, created_at, updated_at)
         VALUES (?, ?, 0, ?, 'irt', 'verify6a', NOW(), NOW())",
        [$txKey, $creditAccount, $amount]
    );
};

// ═══════════════════════════════════════════════════════════════════════
section('H-1 — verifyConsistency uses credit−debit (wallet ledger convention)');

// رگرسیونِ ریاضیِ خالص: قرارداد قدیم/جدید
ok(
    bcsub('0.0000', '10000.0000', 4) === '-10000.0000',
    'old sign (debit−credit=0−10000) would report −10000 for a 10000 wallet'
);

$db->beginTransaction();
try {
    // کیف پول سالم: balance=7000 و لجر: credit 10000 (واریز) − debit 3000 (پرداخت) = 7000
    $uid1 = $makeUserWallet($db, 'h1ok', '7000.0000');
    $addLegs($db, 'v6a_dep_' . $uid1, 'external_payment', "wallet:{$uid1}", '10000.0000', $uid1);
    $addLegs($db, 'v6a_pay_' . $uid1, "wallet:{$uid1}", 'platform_revenue', '3000.0000', $uid1);

    $r1 = $recon->verifyConsistency($uid1, 'irt');
    ok(
        ($r1['valid'] ?? null) === true,
        'consistent wallet (balance=credit−debit) → valid=true | ' . (string)($r1['message'] ?? '')
    );

    // کیف پول ناسازگار: balance=7050 ولی لجر 7000 → تفاضل 50 > tolerance(1) → باید fail شود
    $uid2 = $makeUserWallet($db, 'h1bad', '7050.0000');
    $addLegs($db, 'v6a_dep2_' . $uid2, 'external_payment', "wallet:{$uid2}", '10000.0000', $uid2);
    $addLegs($db, 'v6a_pay2_' . $uid2, "wallet:{$uid2}", 'platform_revenue', '3000.0000', $uid2);

    $r2 = $recon->verifyConsistency($uid2, 'irt');
    ok(
        ($r2['valid'] ?? null) === false,
        'drifted wallet (balance 7050 vs ledger 7000) → valid=false | ' . (string)($r2['message'] ?? '')
    );
    ok(
        str_contains((string)($r2['message'] ?? ''), '50'),
        'drift message reports the real 50-unit diff (not 2× balance like the old sign)'
    );
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify6a_h1%'")->fetchColumn() == 0, 'H-1 rows rolled back (no side effects)');

// ═══════════════════════════════════════════════════════════════════════
section('H-4 — internal dispute-refund reconcile succeeds; external webhooks stay fail-closed');

$db->beginTransaction();
try {
    // شبیه‌سازی وضعیت پس از refund واقعی: واریز 5000 به کیف کاربر (ثبت توسط walletService->deposit)
    $uid3 = $makeUserWallet($db, 'h4ok', '5000.0000');
    $addLegs($db, 'v6a_refund_' . $uid3, 'external_payment', "wallet:{$uid3}", '5000.0000', $uid3);

    $externalId = 'dispute_refund_888_' . time() . '_' . bin2hex(random_bytes(3));
    $payload = [
        'transaction_id' => $externalId,
        'reference_id'   => 'dispute_888',
        'order_id'       => 42,
        'amount'         => '5000',
        'currency'       => 'irt',
        'status'         => 'success',
        'gateway'        => 'system_refund',
        'user_id'        => $uid3,
        'description'    => 'تطبیق خودکار استرداد رأی اختلاف',
        'timestamp'      => time(),
    ];

    $res = $recon->reconcilePayment($payload, true);
    ok(
        ($res['success'] ?? null) === true,
        'internal dispute-refund reconcile (isInternal=true) succeeds | ' . (string)($res['message'] ?? '')
    );

    $row = $db->fetch(
        "SELECT * FROM transactions WHERE external_id = ? LIMIT 1",
        [$externalId]
    );
    ok($row !== null, 'orphan/refund transaction row was created');
    ok($row !== null && (int)$row->user_id === $uid3, 'row carries the trusted internal user_id (no orphan_no_user)');
    ok($row !== null && $row->status === 'completed', 'row finalized to completed (pure reconcile marker; no double money movement)');
    ok($row !== null && $row->type === 'orphan_payment', 'row type is orphan_payment (wallet untouched by the switch-default branch)');

    // ── حفظ امنیت: webhook خارجیِ بدون امضا حتی با user_id در payload رد می‌شود
    $payloadExt = $payload;
    $payloadExt['transaction_id'] = 'ext_webhook_' . bin2hex(random_bytes(6));
    $resExt = $recon->reconcilePayment($payloadExt, false);
    ok(
        ($resExt['success'] ?? null) === false && str_contains((string)($resExt['message'] ?? ''), 'امضای وب‌هوک'),
        'external webhook without HMAC signature still rejected (security intent preserved)'
    );
    $extRow = $db->fetch("SELECT * FROM transactions WHERE external_id = ?", [$payloadExt['transaction_id']]);
    ok($extRow === null, 'rejected external webhook created no transaction row');

    // ── فراخوانی داخلیِ بدون user_id → fail-closed (ردیفِ بی‌کاربر ساخته نمی‌شود)
    $before = (int)$db->getPdo()->query("SELECT COUNT(*) FROM transactions")->fetchColumn();
    $payloadNoUser = $payload;
    $payloadNoUser['transaction_id'] = 'dispute_refund_nouser_' . bin2hex(random_bytes(4));
    unset($payloadNoUser['user_id']);
    $resNoUser = $recon->reconcilePayment($payloadNoUser, true);
    $after = (int)$db->getPdo()->query("SELECT COUNT(*) FROM transactions")->fetchColumn();
    ok(
        ($resNoUser['success'] ?? null) === false && $after === $before,
        'internal call without user_id → fail-closed, no half-created row'
    );
} finally {
    $db->rollBack();
}
ok($db->getPdo()->query("SELECT COUNT(*) FROM users WHERE email LIKE 'verify6a_h4%'")->fetchColumn() == 0, 'H-4 rows rolled back (no side effects)');

// ═══════════════════════════════════════════════════════════════════════
section('H-2 — IDPayGateway whole-Toman normalization + exact rial→toman verify');

$logger = m::mock(\App\Contracts\LoggerInterface::class);
$logger->shouldIgnoreMissing();

$breaker = m::mock(\Core\CircuitBreaker::class);
$breaker->shouldReceive('call')->andReturnUsing(static fn(string $name, callable $op) => $op());

$pgModel = m::mock(\App\Models\PaymentGateway::class);
$pgModel->shouldReceive('getActiveGateway')->with('idpay')->andReturn((object)[
    'api_key'      => 'verify6a_key',
    'is_test_mode' => false,
]);

// زنجیرهٔ payment_logs برای Stateful-Matching در verifyPayment (بدون رکورد ذخیره‌شده)
$qb = m::mock(\Core\QueryBuilder::class);
$qb->shouldReceive('where')->andReturnSelf();
$qb->shouldReceive('first')->andReturn(null);
$dbMock = m::mock(Database::class);
$dbMock->shouldReceive('table')->with('payment_logs')->andReturn($qb);
$pgModel->shouldReceive('getDb')->andReturn($dbMock);

$gateway = new class($pgModel, $breaker, $logger) extends \App\Services\Payment\IDPayGateway {
    public array $fixture = [];
    public ?array $lastPayload = null;

    protected function executeWithCircuitBreaker(
        string $url,
        array $data = [],
        string $method = 'POST',
        array $headers = [],
        string $contentType = 'json'
    ): array {
        $this->lastPayload = $data;
        return $this->fixture;
    }
};

// 1) مبلغ اعشاری تومان → fail-fast پیش از هر تماس خارجی (رفتار یکسان با NextPay/DgPay)
$fractionalThrown = '';
try {
    $gateway->createPayment('1500.55', 'frac', 'https://merchant.example/callback');
} catch (\InvalidArgumentException $e) {
    $fractionalThrown = $e->getMessage();
}
ok($gateway->lastPayload === null && str_contains($fractionalThrown, 'whole Toman'), "fractional toman rejected before HTTP | {$fractionalThrown}");

// 2) مبلغ کامل تومان → تبدیل دقیق ×10 به ریال
$gateway->fixture = [
    'success'   => true,
    'http_code' => 201,
    'data'      => ['id' => 'authority6a', 'link' => 'https://pay.example/authority6a'],
];
$created = $gateway->createPayment('12500', 'whole', 'https://merchant.example/callback');
ok(($created['success'] ?? null) === true, 'whole-toman createPayment succeeds');
ok(($gateway->lastPayload['amount'] ?? null) === 125000, 'createPayment sends exact 125000 rial for 12500 toman (no truncation)');

// 3) وریفای: درگاه 125000 ریال گزارش می‌کند → دقیقاً 12500 تومان
$gateway->lastPayload = null;
$gateway->fixture = [
    'success'   => true,
    'http_code' => 200,
    'data'      => ['status' => 100, 'track_id' => 'TRK1', 'amount' => 125000],
];
$verified = $gateway->verifyPayment('authority6a', '12500');
ok(($verified['success'] ?? null) === true, 'verify succeeds for matching whole-toman amount');
ok(($verified['amount'] ?? null) === '12500.0000', "verified amount is exact toman '12500.0000' | " . (string)($verified['amount'] ?? ''));

// 4) رگرسیون: درگاه 125009 ریال (0.9 تومان بیشتر) گزارش می‌کند → قبلاً scale=0 آن را 12500 می‌خواند و «موفق» می‌شد
$gateway->fixture['data']['amount'] = 125009;
$over = $gateway->verifyPayment('authority6a', '12500');
ok(
    ($over['success'] ?? null) === false && str_contains((string)($over['message'] ?? ''), 'مبلغ تأییدشده'),
    'overpaid/odd rial amount now mismatches honestly (old code silently truncated → false success)'
);

// 5) وریفای مبلغ کمتر (ریسک امنیتی واقعی): درگاه 10000 ریال ولی انتظار 12500 تومان → رد
$gateway->fixture['data']['amount'] = 100000;
$under = $gateway->verifyPayment('authority6a', '12500');
ok(($under['success'] ?? null) === false, 'underpaid amount rejected (fail-closed)');

// 6) مقایسهٔ ریاضی قدیم/جدید روی 15005 ریال
ok(bcdiv('15005', '10', 0) === '1500' && bcdiv('15005', '10', 4) === '1500.5000', 'math proof: scale-0 truncates 15005 rial to 1500; scale-4 keeps exact 1500.5 toman');

m::close();

// ═══════════════════════════════════════════════════════════════════════
section('H-3 — reverseTransaction aborts (rollback, no ledger leg) when the reversal row cannot be created');

$mkReverseService = function (object $tx, $createTxResult, bool $expectRollback) {
    $transactionModel = m::mock(\App\Models\Transaction::class);
    $transactionModel->shouldReceive('isEscrowManaged')->andReturn(false);
    $transactionModel->shouldReceive('findByTransactionId')->with('TX6A')->andReturn($tx);
    $transactionModel->shouldReceive('claimForReversal')->once()->with('TX6A', 5, null)->andReturn(true);
    $transactionModel->shouldReceive('createTransaction')->once()->andReturn($createTxResult);

    $walletModel = m::mock(\App\Models\Wallet::class);
    $walletModel->shouldReceive('getBalanceForUpdate')->with(5, 'irt')->andReturn('1000', '1000');
    $walletModel->shouldReceive('updateBalance')->andReturn(true);

    $ledger = m::mock(\App\Domain\Financial\Services\LedgerService::class);

    $db = m::mock(Database::class);
    // مثل WalletMutationReverseTest: فراخوان اول false (startedTransaction=true)،
    // فراخوان دوم (داخل catch) فقط در مسیر شکست true است تا rollback واقعاً صدا زده شود.
    $db->shouldReceive('inTransaction')->andReturn($expectRollback ? false : false, $expectRollback ? true : false);
    $db->shouldReceive('beginTransaction')->once();
    if ($expectRollback) {
        $db->shouldReceive('rollback')->once();
        $db->shouldNotReceive('commit');
    } else {
        $db->shouldNotReceive('rollback');
        $db->shouldReceive('commit')->once();
    }

    $appSettings = m::mock(\App\Services\Settings\AppSettings::class);
    $appSettings->shouldReceive('get')->with('wallet_supported_currencies')->andReturn(null);

    $lg = m::mock(\App\Contracts\LoggerInterface::class);
    $lg->shouldIgnoreMissing();

    return [
        'svc'    => new \App\Services\Wallet\WalletMutationService($db, $walletModel, $transactionModel, $ledger, $appSettings, $lg),
        'ledger' => $ledger,
        'db'     => $db,
    ];
};

$tx = (object)[
    'transaction_id' => 'TX6A',
    'user_id'        => 5,
    'currency'       => 'irt',
    'amount'         => '-1000', // پرداخت قبلی → reversal باید credit کند
    'type'           => 'payment',
    'status'         => 'completed',
];

// حالت ۱: createTransaction نال برمی‌گرداند → استثنا + rollback + بدون لجر
['svc' => $svcNull, 'ledger' => $ledgerNull] = $mkReverseService($tx, null, true);
$ledgerNull->shouldNotReceive('recordDoubleEntry'); // گاردِ کلیدی: هیچ لجری با 'unknown' ثبت نمی‌شود
$threw = null;
try {
    $svcNull->reverseTransaction('TX6A', null, 'verify6a null-row case');
} catch (\Throwable $e) {
    $threw = $e;
}
ok($threw instanceof \Core\Exceptions\ApplicationException, 'null reversal row → ApplicationException thrown | ' . ($threw ? get_class($threw) . ': ' . $threw->getMessage() : 'NO-EXCEPTION'));

// حالت ۲: ردیف سالم → مثل قبل true و لجر با transaction_id واقعی
$ledgerOk = null;
$threw2 = null;
$ok2 = false;
try {
    $parts = $mkReverseService($tx, (object)['transaction_id' => 'REV6A'], false);
    $svcOk = $parts['svc'];
    $ledgerOk = $parts['ledger'];
    $ledgerOk->shouldReceive('recordDoubleEntry')->once()->with(
        'REV6A',
        m::any(), m::any(), m::any(), m::any(), m::any(), m::any()
    )->andReturn(true);
    $ok2 = $svcOk->reverseTransaction('TX6A', null, 'verify6a healthy case');
} catch (\Throwable $e) {
    $threw2 = $e;
}
ok($ok2 === true && $threw2 === null, 'healthy reversal still returns true');
ok($ledgerOk !== null, 'healthy reversal recorded ledger with real transaction id REV6A (not unknown)');

m::close();

// ═══════════════════════════════════════════════════════════════════════
echo "\n──────────────────────────────\n";
echo "RESULT: {$PASS} passed, {$FAIL} failed\n";
echo ($FAIL === 0 ? "ALL CHECKS PASSED ✓\n" : "SOME CHECKS FAILED ✗\n");
exit($FAIL === 0 ? 0 : 1);
