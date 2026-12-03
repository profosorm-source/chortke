<?php
/** FIX-C2 verification: pending_verification older than 2h must NOT be hard-blocked */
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
$svc = $container->make(\App\Services\Payment\PaymentCommandService::class);

$rm = new \ReflectionMethod($svc, 'checkPaymentIntegrity');
$rm->setAccessible(true);

$mkPay = static function (string $status, string $createdAt, string $updatedAt): \stdClass {
    $p = new \stdClass();
    $p->id = 999901;
    $p->gateway = 'zarinpal';
    $p->status = $status;
    $p->created_at = $createdAt;
    $p->updated_at = $updatedAt;
    $p->authority = 'A0000000000000000000000000000000fixc2';
    $p->user_id = 1;
    $p->amount = '10000';
    $p->request_data = json_encode([]);
    return $p;
};

$threeHoursAgo = date('Y-m-d H:i:s', time() - 10800);

// Case 1: normal status (pending) 3h old → MUST be blocked by 2h gate (security kept)
$pay1 = $mkPay('pending', $threeHoursAgo, $threeHoursAgo);
$r1 = $rm->invoke($svc, $pay1, 'zarinpal', $pay1->authority, [], 1);
echo "case1 (pending, 3h): " . (is_array($r1) && str_contains((string)($r1['message'] ?? ''), '۲ ساعت') ? 'BLOCKED ✓' : 'NOT-BLOCKED ✗') . "\n";

// Case 2: pending_verification 3h old, last attempt 5 min ago → MUST pass integrity (cron retries are legit)
$pay2 = $mkPay('pending_verification', $threeHoursAgo, date('Y-m-d H:i:s', time() - 300));
$r2 = $rm->invoke($svc, $pay2, 'zarinpal', $pay2->authority, [], 1);
echo "case2 (pending_verification, fresh attempt): " . (!is_array($r2) || empty($r2['success']) === true && !str_contains((string)($r2['message'] ?? ''), 'زمان') ? 'PASSED ✓' : 'BLOCKED ✗ — ' . json_encode($r2, JSON_UNESCAPED_UNICODE)) . "\n";

// Case 3: pending_verification with last attempt 26h ago → MUST be rejected (new 25h window)
$pay3 = $mkPay('pending_verification', date('Y-m-d H:i:s', time() - 190000), date('Y-m-d H:i:s', time() - 94000));
$r3 = $rm->invoke($svc, $pay3, 'zarinpal', $pay3->authority, [], 1);
echo "case3 (pending_verification, stale 26h): " . (is_array($r3) && str_contains((string)($r3['message'] ?? ''), '۲۵ ساعت') ? 'BLOCKED ✓' : 'NOT-BLOCKED ✗ — ' . json_encode($r3, JSON_UNESCAPED_UNICODE)) . "\n";
