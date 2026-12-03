<?php
/**
 * 🛡️ FIX-T23-01..04 — E2E زندهٔ بخش ۲۳ (سئو) روی سرور dev + DB واقعی.
 *
 *   ① T23-01: مسیر go در «کلیک اول» (مهمان — الگوی go_url اپ موبایل) مهر کلیک
 *      می‌زند و پارامتر ckp را به Location الصاق می‌کند (قبلاً شیء stale باعث
 *      می‌شد ckp فقط در عبور دوم بیاید که UI تولیدش نمی‌کند) + off بدون ckp.
 *   ② T23-02: پیکسل فقط با گیت حالت آگهی (pixel) + Referer هم‌مقصدِ صفحهٔ فرود
 *      تأیید می‌کند؛ curl بی‌Referer / دامنهٔ خارجی / آگهی off|postback رد.
 *      پست‌بک امضاشده همچنان سبز (رگرسیون).
 *   ③ T23-03: فهرست کاربر-محور — آگهی خود کاربر و کمپین مرده دیده نمی‌شود
 *      (مدل مستقیم + مسیر HTTP فهرست API).
 *   ④ T23-04: فیلدهای پاداش واقعی در API (min/max_payout + target_duration)
 *      و کلیدهای قدیمی فقط alias.
 *
 * اجرا: php tools/t23-live-e2e.php   (سرور dev روی 8090 باید بالا باشد؛
 * DB سرور = chortke طبق .env — seedها پس از موفقیت کامل پاک می‌شوند)
 */
declare(strict_types=1);

require __DIR__ . '/../bootstrap/testing.php';

use App\Models\Ads;
use App\Services\SeoLandingProofService;

$e2eDb = getenv('CHORTKE_E2E_DB') ?: 'chortke';
$pdo = new PDO("mysql:host=127.0.0.1;dbname={$e2eDb}", 'chortke', 'chortke_dev', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "✓ {$name}\n"; }
    else { $fail++; echo "✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

/** @return array{status:int, body:array<string,mixed>, headers:string} */
function call(string $method, string $path, ?array $json = null, array $headers = []): array
{
    $ch = curl_init('http://127.0.0.1:8090' . $path);
    $hdrs = [];
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs): int {
            $hdrs[] = $line;
            return strlen($line);
        },
    ];
    if ($json !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE);
        $headers['Content-Type'] = 'application/json';
    }
    foreach ($headers as $k => $v) {
        $opts[CURLOPT_HTTPHEADER][] = "{$k}: {$v}";
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode($raw, true) ?: [], 'headers' => implode('', $hdrs), 'raw' => $raw];
}

// ══ seed ══════════════════════════════════════════════════════════
$stamp = time();
// Redis QA ریست می‌شود (rate-limiter ثبت‌نام از اجراهای قبلی اشباع نشده باشد)
@exec('/home/z/services/redis-7.2.5/src/redis-cli -p 6379 FLUSHALL 2>/dev/null');
// کپچا در محیط QA موقتاً خاموش می‌شود (ثبت‌نام API برای seed) — در پایان بازنشانی
$captchaExisted = (int)$pdo->query("SELECT COUNT(*) FROM system_settings WHERE `key`='captcha_enabled'")->fetchColumn();
$pdo->exec("INSERT INTO system_settings (`key`, `value`, `group`) VALUES ('captcha_enabled', '0', 'security') ON DUPLICATE KEY UPDATE `value`='0'");
$pdo->exec("DELETE FROM seo_executions WHERE target_keyword LIKE 'e2e-t23-%'");
$pdo->exec("DELETE FROM seo_landing_proof_tests WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-t23-%')");
$pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-t23-%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-t23-%@%'");
$pdo->exec("DELETE FROM api_tokens WHERE name LIKE 'e2e-t23-%'");

$pdo->prepare("INSERT INTO users (email, username, password, role, status, created_at) VALUES ('e2e-t23-advertiser@test', 'e2e_t23_adv', '\$2y\$10\$x', 'user', 'active', NOW())")->execute();
$advId = (int)$pdo->lastInsertId();

$secret = bin2hex(random_bytes(32));
$mkAd = static function (string $title, string $mode, int $remaining = 100000, int $ownerId = 0) use ($pdo, $secret, $advId): int {
    $pdo->prepare("INSERT INTO ads (user_id, title, type, status, is_active, currency, site_url, target_url, link, keyword, budget, min_payout, max_payout, total_budget, remaining_budget, target_duration, seo_landing_proof_mode, seo_postback_secret, created_at)
                   VALUES (?, ?, 'seo', 'active', 1, 'irt', 'https://target.example/landing', 'https://target.example/landing', 'https://target.example/landing', 'e2e', 100000, 1000, 5000, 100000, ?, 60, ?, ?, NOW())")
        ->execute([$ownerId ?: $advId, $title, $remaining, $mode, $mode === 'off' ? null : $secret]);
    return (int)$pdo->lastInsertId();
};
$adPixel = $mkAd('e2e-t23-pixel-ad', 'pixel');
$adPostback = $mkAd('e2e-t23-postback-ad', 'postback');
$adOff = $mkAd('e2e-t23-off-ad', 'off');
$adDead = $mkAd('e2e-t23-dead-ad', 'pixel', 100); // بودجه < حداقل پاداش ⇒ مرده

// کاربر اجراکننده از طریق API واقعی ثبت می‌شود (برای تست فهرست API)
$r = call('POST', '/api/v1/auth/register', [
    'full_name' => 'تستر تی۲۳', 'email' => "e2e-t23-worker@test.local", 'password' => 'E2eStr0ngPass!x9',
    'password_confirmation' => 'E2eStr0ngPass!x9', 'terms' => true,
]);
$check('seed: register worker → 201', $r['status'] === 201, "HTTP {$r['status']}");
$workerId = (int)($r['body']['data']['user_id'] ?? 0);
$check('seed: worker user_id', $workerId > 0, "user_id={$workerId}");
sleep(1);
$otp = (string)$pdo->query("SELECT code FROM user_verifications WHERE user_id={$workerId} AND type='email' ORDER BY id DESC LIMIT 1")->fetchColumn();
$check('seed: OTP ثبت شد', $otp !== '', 'code=' . $otp);
$r = call('POST', '/api/v1/auth/email/verify-code', ['email' => 'e2e-t23-worker@test.local', 'code' => $otp]);
$check('seed: verify-code → 200', $r['status'] === 200, "HTTP {$r['status']}");
$r = call('POST', '/api/v1/auth/token', [
    'email' => 'e2e-t23-worker@test.local', 'password' => 'E2eStr0ngPass!x9',
    'token_name' => 'e2e-t23', 'scopes' => 'seo.read,seo.write',
]);
$check('seed: token → 201', $r['status'] === 201, "HTTP {$r['status']}");
$apiToken = (string)($r['body']['data']['token'] ?? '');
$check('seed: توکن صادر شد', $apiToken !== '');
$auth = ['Authorization' => 'Bearer ' . $apiToken];

// آگهی سالمِ «خودِ» کاربر — نباید در فهرستِ خودش ظاهر شود
$adOwn = $mkAd('e2e-t23-own-ad', 'off', 100000, $workerId);

$mkExec = static function (int $adId, int $uid, bool $preStamped = false) use ($pdo): array {
    $tok = bin2hex(random_bytes(24));
    $pdo->prepare("INSERT INTO seo_executions (ad_id, user_id, status, ip_address, target_keyword, started_at, click_token, click_token_expires_at, click_counted_at, created_at)
                   VALUES (?, ?, 'started', '127.0.0.1', 'e2e-t23', NOW(), ?, DATE_ADD(NOW(), INTERVAL 900 SECOND), " . ($preStamped ? 'NOW()' : 'NULL') . ", NOW())")
        ->execute([$adId, $uid, $tok]);
    return [(int)$pdo->lastInsertId(), $tok];
};

// ══ ① T23-01: go در کلیک اول ckp می‌چسباند ══════════════════════════
[$execGo, $tokGo] = $mkExec($adPixel, $workerId);
$ch = curl_init("http://127.0.0.1:8090/seo/{$execGo}/go/{$tokGo}");
$hdrs = '';
curl_setopt_array($ch, [
    CURLOPT_TIMEOUT => 15, CURLOPT_NOBODY => true, CURLOPT_HEADER => true,
    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs): int {
        $hdrs .= $line;
        return strlen($line);
    },
]);
curl_exec($ch);
$goCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$check('go کلیک اول: HTTP 302', $goCode === 302, "code={$goCode}");
$check('go کلیک اول: ckp در Location الصاق شد (باگ stale برطرف)', str_contains($hdrs, 'ckp=' . $tokGo), substr($hdrs, 0, 200));
$row = $pdo->query("SELECT click_counted_at FROM seo_executions WHERE id={$execGo}")->fetch(PDO::FETCH_ASSOC);
$check('go کلیک اول: مهر کلیک در DB', $row['click_counted_at'] !== null);

// عبور دوم idempotent — بدون شمارش مجدد، ckp همچنان
$ch = curl_init("http://127.0.0.1:8090/seo/{$execGo}/go/{$tokGo}");
$hdrs2 = '';
curl_setopt_array($ch, [
    CURLOPT_TIMEOUT => 15, CURLOPT_NOBODY => true, CURLOPT_HEADER => true,
    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs2): int {
        $hdrs2 .= $line;
        return strlen($line);
    },
]);
curl_exec($ch);
curl_close($ch);
$check('go عبور دوم: 302 + ckp (idempotent)', str_contains($hdrs2, 'ckp=' . $tokGo));
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM seo_executions WHERE id={$execGo} AND click_counted_at IS NOT NULL")->fetchColumn();
$check('go عبور دوم: بدون رکورد تکراری/شمارش مجدد', $cnt === 1);

// آگهی off — آدرس دست‌نخورده
[$execOff, $tokOff] = $mkExec($adOff, $workerId);
$ch = curl_init("http://127.0.0.1:8090/seo/{$execOff}/go/{$tokOff}");
$hdrs3 = '';
curl_setopt_array($ch, [
    CURLOPT_TIMEOUT => 15, CURLOPT_NOBODY => true, CURLOPT_HEADER => true,
    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs3): int {
        $hdrs3 .= $line;
        return strlen($line);
    },
]);
curl_exec($ch);
curl_close($ch);
$check('go آگهی off: 302 بدون ckp', str_contains($hdrs3, '302') && !str_contains($hdrs3, 'ckp='), substr($hdrs3, 0, 200));

// ══ ② T23-02: پیکسل با گیت حالت + Referer ═════════════════════════
// اجرای مهرشده + Referer هم‌مقصد → تأیید
[$execPx, $tokPx] = $mkExec($adPixel, $workerId, true);
$r = call('GET', '/seo/px/' . $tokPx, null, ['Referer' => 'https://target.example/landing']);
$check('پیکسل: GIF 42 بایتی (رفتار پایدار)', strlen($r['raw']) === 42 && str_starts_with($r['raw'], 'GIF8'));
usleep(300000);
$row = $pdo->query("SELECT landing_verified_at, landing_proof_channel, click_token FROM seo_executions WHERE id={$execPx}")->fetch(PDO::FETCH_ASSOC);
$check('پیکسل با Referer هم‌مقصد: مهر فرود + کانال pixel', $row['landing_verified_at'] !== null && $row['landing_proof_channel'] === 'pixel');
$check('پیکسل: توکن پاک شد (یک‌بارمصرف)', $row['click_token'] === null);

// اجرای مهرشده بدون Referer → رد (curl ساده)
[$execPx2, $tokPx2] = $mkExec($adPixel, $workerId, true);
call('GET', '/seo/px/' . $tokPx2);
usleep(300000);
$row = $pdo->query("SELECT landing_verified_at FROM seo_executions WHERE id={$execPx2}")->fetch(PDO::FETCH_ASSOC);
$check('پیکسل بدون Referer: تأیید نشد (تقلب بی‌هزینه بسته شد)', $row['landing_verified_at'] === null);

// Referer از دامنهٔ دیگر → رد
[$execPx3, $tokPx3] = $mkExec($adPixel, $workerId, true);
call('GET', '/seo/px/' . $tokPx3, null, ['Referer' => 'https://executor-own-page.example/hotlink']);
usleep(300000);
$row = $pdo->query("SELECT landing_verified_at FROM seo_executions WHERE id={$execPx3}")->fetch(PDO::FETCH_ASSOC);
$check('پیکسل با Referer خارجی: تأیید نشد', $row['landing_verified_at'] === null);

// آگهی off با پیکسل → گیت حالت
[$execOffPx, $tokOffPx] = $mkExec($adOff, $workerId, true);
call('GET', '/seo/px/' . $tokOffPx, null, ['Referer' => 'https://target.example/landing']);
usleep(300000);
$row = $pdo->query("SELECT landing_verified_at FROM seo_executions WHERE id={$execOffPx}")->fetch(PDO::FETCH_ASSOC);
$check('پیکسل روی آگهی off: رد (گیت حالت آگهی)', $row['landing_verified_at'] === null);

// آگهی postback با پیکسل → گیت حالت
[$execPbPx, $tokPbPx] = $mkExec($adPostback, $workerId, true);
call('GET', '/seo/px/' . $tokPbPx, null, ['Referer' => 'https://target.example/landing']);
usleep(300000);
$row = $pdo->query("SELECT landing_verified_at FROM seo_executions WHERE id={$execPbPx}")->fetch(PDO::FETCH_ASSOC);
$check('پیکسل روی آگهی postback: رد (کانال باید مطابق حالت باشد)', $row['landing_verified_at'] === null);

// پست‌بک امضاشده همچنان سبز (رگرسیون)
[$execPb, $tokPb] = $mkExec($adPostback, $workerId, true);
$ts = (string)time();
$sig = SeoLandingProofService::computePostbackSignature($secret, $tokPb, $ts);
$r = call('GET', "/api/v1/seo/postback?token={$tokPb}&ts={$ts}&sig={$sig}");
$check('پست‌بک امضاشده: 200 + verified', $r['status'] === 200 && ($r['body']['status'] ?? '') === 'verified', json_encode($r['body']));
// امضای غلط روی اجرای تازه (توکن اجرای قبل با تأیید پاک شده است)
[$execPbBad, $tokPbBad] = $mkExec($adPostback, $workerId, true);
$r = call('GET', "/api/v1/seo/postback?token={$tokPbBad}&ts={$ts}&sig=" . str_repeat('0', 64));
$check('پست‌بک امضای غلط: 422 + bad_signature', $r['status'] === 422 && ($r['body']['status'] ?? '') === 'bad_signature', json_encode($r['body']));

// تست یکپارچگی تبلیغ‌دهنده: پیکسل تست با Referer از صفحهٔ خودش
db_connect_for_tests();
$svc = new SeoLandingProofService(new \App\Models\SeoExecution(db()), new \App\Models\SeoLandingProofTest(db()), new Ads(db()), db(), logger());
$t = $svc->startIntegrationTest($adPixel, $advId);
$check('تست: صدور توکن', !empty($t['ok']) && isset($t['token']));
call('GET', '/seo/px/' . $t['token'], null, ['Referer' => 'https://my-preview.example/try']);
usleep(200000);
$st = $svc->integrationTestStatus($adPixel, $advId, $t['token']);
$check('تست: پیکسل تست با Referer دریافت شد', ($st['status'] ?? '') === 'received' && ($st['channel'] ?? '') === 'pixel', json_encode($st));
// تست پیکسل بدون Referer → رد
$t2 = $svc->startIntegrationTest($adPixel, $advId);
call('GET', '/seo/px/' . $t2['token']);
usleep(200000);
$st2 = $svc->integrationTestStatus($adPixel, $advId, $t2['token']);
$check('تست: پیکسل تست بدون Referer دریافت نشد', ($st2['status'] ?? '') === 'pending', json_encode($st2));

// ══ ③ T23-03: فهرست کاربر-محور (مدل مستقیم) ════════════════════════
db_connect_for_tests();
$adsModel = new Ads(db());
$list = $adsModel->searchActiveSeoTasksForUser($workerId, '', 50, 0);
$ids = array_map(static fn($row): int => (int)$row->id, $list['items']);
$check('فهرست: آگهی سالم تبلیغ‌دهنده دیده می‌شود', in_array($adPixel, $ids, true) && in_array($adOff, $ids, true), json_encode($ids));
$check('فهرست: آگهی خود کاربر حذف شد', !in_array($adOwn, $ids, true));
$check('فهرست: کمپین مرده (بودجه < حداقل پاداش) حذف شد', !in_array($adDead, $ids, true));
$listSearch = $adsModel->searchActiveSeoTasksForUser($workerId, 'e2e-t23-postback', 50, 0);
$check('فهرست: جستجو با کلیدواژه کار می‌کند', count($listSearch['items']) === 1 && (int)$listSearch['items'][0]->id === $adPostback);

// ══ ④ T23-03 + T23-04: فهرست API ══════════════════════════════════
$r = call('GET', '/api/v1/seo/ads?page=1&per_page=50', null, $auth);
$check('API فهرست: 200', $r['status'] === 200, "HTTP {$r['status']}");
$rows = $r['body']['data'] ?? [];
$byId = [];
foreach ($rows as $rowApi) {
    $byId[(int)$rowApi['id']] = $rowApi;
}
$check('API فهرست: آگهی سالم هست', isset($byId[$adPixel]));
$check('API فهرست: آگهی خود کاربر نیست', !isset($byId[$adOwn]));
$check('API فهرست: کمپین مرده نیست', !isset($byId[$adDead]));
if (isset($byId[$adPixel])) {
    $rowApi = $byId[$adPixel];
    $check('API: بازهٔ پاداش واقعی (min=1000, max=5000)', (float)$rowApi['min_payout'] === 1000.0 && (float)$rowApi['max_payout'] === 5000.0, json_encode($rowApi));
    $check('API: target_duration=60', (int)$rowApi['target_duration'] === 60);
    $check('API: price_per_click فقط alias است (deprecated)', (float)$rowApi['price_per_click'] === 1000.0);
    $check('API: estimated_time فقط alias است (deprecated)', (int)$rowApi['estimated_time'] === 60);
}

// ══ پاک‌سازی ══════════════════════════════════════════════════════
// بازنشانی کپچا به وضعیت قبل (خاموش‌سازی فقط برای seed ثبت‌نام بود)
if ($captchaExisted === 0) {
    $pdo->exec("DELETE FROM system_settings WHERE `key`='captcha_enabled'");
} else {
    $pdo->exec("UPDATE system_settings SET `value`='1' WHERE `key`='captcha_enabled'");
}
if ($fail === 0) {
    $pdo->exec("DELETE FROM seo_executions WHERE target_keyword = 'e2e-t23'");
    $pdo->exec("DELETE FROM seo_landing_proof_tests WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-t23-%')");
    $pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-t23-%'");
    $pdo->exec("DELETE FROM api_tokens WHERE user_id = {$workerId}");
    $pdo->exec("DELETE FROM user_verifications WHERE user_id = {$workerId}");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-t23-%@%'");
    echo "── seedها پاک شدند\n";
} else {
    echo "── به‌خاطر شکست‌ها seedها برای دیباگ باقی ماندند\n";
}

echo "\n════ نتیجه: {$pass} ✓ / {$fail} ✗ ════\n";
exit($fail === 0 ? 0 : 1);

function db_connect_for_tests(): void
{
    // bootstrap/testing.php اپ را با config تست بالا آورده است؛ db() آماده است.
}
