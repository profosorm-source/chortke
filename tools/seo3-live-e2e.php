<?php
/**
 * 🛡️ FIX-SEO3-01..03 — E2E زندهٔ سه تصمیم (۲۰۲۶-۱۱-۰۹) روی سرور dev + DB واقعی.
 *
 *   ① تصمیم ۱ — فعال‌سازی report/rate سئو + نمایش:
 *      API گاردشده (SEO_RATE/REPORT_GUARDED؛ مالک؛ مجریِ completed؛ dedupe)
 *      + روت‌های وب با session/CSRF واقعی + فیلدهای avg_rating/rating_count در
 *      GET /seo/ads.
 *   ② تصمیم ۲ — حذف نسل اول فاز ۱: جدول seo_task_clicks روی DB زنده وجود
 *      ندارد (DROP migration اجرا شده) + فایل‌های PHP حذف‌شده.
 *   ③ تصمیم ۳ — poll نشان اثبات: اندپوینت proof-status روی هر سه حالت
 *      (none ← click ← landing) با badge سرور-ساخته؛ هم‌ارز API proof_state.
 *
 * اجرا: php tools/seo3-live-e2e.php   (سرور dev روی 8090؛ DB سرور = chortk
 * طبق .env — با CHORTKE_E2E_DB قابل تغییر؛ seedها در پایان پاک می‌شوند)
 */
declare(strict_types=1);

require __DIR__ . '/../bootstrap/testing.php';

$e2eDb = getenv('CHORTKE_E2E_DB') ?: 'chortk';
$pdo = new PDO("mysql:host=127.0.0.1;dbname={$e2eDb}", 'chortke', 'chortke_dev', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "✓ {$name}\n"; }
    else { $fail++; echo "✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

/** @return array{status:int, body:array<string,mixed>, raw:string} */
function call(string $method, string $path, ?array $json = null, array $headers = []): array
{
    $ch = curl_init('http://127.0.0.1:8090' . $path);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
    ];
    if ($json !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE);
        $headers['Content-Type'] = 'application/json';
    }
    $flat = [];
    foreach ($headers as $k => $v) {
        $flat[] = "{$k}: {$v}";
    }
    $opts[CURLOPT_HTTPHEADER] = $flat;
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => json_decode($raw, true) ?: [], 'raw' => $raw];
}

/** @return array{status:int, location:string} */
function goRedirect(string $path): array
{
    $ch = curl_init('http://127.0.0.1:8090' . $path);
    $hdrs = '';
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT => 15, CURLOPT_NOBODY => true, CURLOPT_HEADER => true,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$hdrs): int { $hdrs .= $line; return strlen($line); },
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    preg_match('/^Location:\s*(.+)$/mi', $hdrs, $m);
    return ['status' => $code, 'location' => trim((string)($m[1] ?? ''))];
}

// ══ seed ══════════════════════════════════════════════════════════
$stamp = time();
@exec('/home/z/services/redis-7.2.5/src/redis-cli -p 6379 FLUSHALL 2>/dev/null');
$pdo->exec("INSERT INTO system_settings (`key`, `value`, `group`) VALUES ('captcha_enabled', '0', 'security') ON DUPLICATE KEY UPDATE `value`='0'");
$pdo->exec("DELETE FROM interactions WHERE interactable_type='seo_task' AND interactable_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-seo3-%')");
$pdo->exec("DELETE FROM seo_executions WHERE target_keyword LIKE 'e2e-seo3-%'");
$pdo->exec("DELETE FROM seo_landing_proof_tests WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-seo3-%')");
$pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-seo3-%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-seo3-%@%'");
$pdo->exec("DELETE FROM api_tokens WHERE name LIKE 'e2e-seo3-%'");

$pdo->prepare("INSERT INTO users (email, username, password, role, status, created_at) VALUES ('e2e-seo3-advertiser@test', 'e2e_seo3_adv', '\$2y\$10\$x', 'user', 'active', NOW())")->execute();
$advId = (int)$pdo->lastInsertId();

$secret = bin2hex(random_bytes(32));
$mkAd = static function (string $title, string $mode, int $ownerId) use ($pdo, $secret, $advId): int {
    $pdo->prepare("INSERT INTO ads (user_id, title, type, status, is_active, currency, site_url, target_url, link, keyword, budget, min_payout, max_payout, total_budget, remaining_budget, target_duration, seo_landing_proof_mode, seo_postback_secret, created_at)
                   VALUES (?, ?, 'seo', 'active', 1, 'irt', 'https://target.example/landing', 'https://target.example/landing', 'https://target.example/landing', 'e2e-seo3', 100000, 1000, 5000, 100000, 100000, 60, ?, ?, NOW())")
        ->execute([$ownerId ?: $advId, $title, $mode, $mode === 'off' ? null : $secret]);
    return (int)$pdo->lastInsertId();
};

// کاربر اجراکننده از طریق API واقعی (توکن با اسکوپ‌های لازم)
$r = call('POST', '/api/v1/auth/register', [
    'full_name' => 'تستر سئو۳', 'email' => 'e2e-seo3-worker@test.local', 'password' => 'E2eStr0ngPass!x9',
    'password_confirmation' => 'E2eStr0ngPass!x9', 'terms' => true,
]);
$workerId = (int)($r['body']['data']['user_id'] ?? 0);
$check('seed: register worker', $workerId > 0, "HTTP {$r['status']}");
sleep(1);
$otp = (string)$pdo->query("SELECT code FROM user_verifications WHERE user_id={$workerId} AND type='email' ORDER BY id DESC LIMIT 1")->fetchColumn();
call('POST', '/api/v1/auth/email/verify-code', ['email' => 'e2e-seo3-worker@test.local', 'code' => $otp]);
$r = call('POST', '/api/v1/auth/token', [
    'email' => 'e2e-seo3-worker@test.local', 'password' => 'E2eStr0ngPass!x9',
    'token_name' => 'e2e-seo3', 'scopes' => 'seo.read,seo.write,user.read,user.write',
]);
$apiToken = (string)($r['body']['data']['token'] ?? '');
$check('seed: API token', $apiToken !== '', "HTTP {$r['status']}");
$auth = ['Authorization' => 'Bearer ' . $apiToken, 'X-Requested-With' => 'XMLHttpRequest'];

// آگهی‌ها: پیکسلی (متعلق به تبلیغ‌دهنده) + آگهی «خودِ» کاربر (گارد مالک)
$adPixel = $mkAd('e2e-seo3-pixel-ad', 'pixel', 0);
$adOff = $mkAd('e2e-seo3-off-ad', 'off', 0);
$adOwn = $mkAd('e2e-seo3-own-ad', 'off', $workerId);

$mkExec = static function (int $adId, int $uid, string $status, bool $preStamped = false) use ($pdo): int {
    $tok = bin2hex(random_bytes(24));
    $pdo->prepare("INSERT INTO seo_executions (ad_id, user_id, status, ip_address, target_keyword, started_at, click_token, click_token_expires_at, click_counted_at, created_at)
                   VALUES (?, ?, ?, '127.0.0.1', 'e2e-seo3', NOW(), ?, DATE_ADD(NOW(), INTERVAL 900 SECOND), " . ($preStamped ? 'NOW()' : 'NULL') . ", NOW())")
        ->execute([$adId, $uid, $status, $tok]);
    return (int)$pdo->lastInsertId();
};

// session وبِ دست‌ساز برای کاربر — در Redis (درایور session=redis، کلید
// chortke:session:<sid>) با فرمت serialize پیش‌فرض PHP؛ بدون _fingerprint تا
// در اولین خواندن با UA فعلی ست شود (mismatch نشود)؛ _initiated موجود تا
// session_regenerate_id (چرخش id در وسط E2E) رخ ندهد.
$redis = new Redis();
$redis->connect('127.0.0.1', 6379);
$mkWebSession = static function (int $uid) use ($pdo, $redis): array {
    $sid = bin2hex(random_bytes(16));
    $csrf = bin2hex(random_bytes(32));
    $data = '_initiated|b:1;_last_regenerate|i:' . time() . ';user_id|i:' . $uid
        . ';logged_in|b:1;last_activity|i:' . time() . ';_csrf_token|s:64:"' . $csrf . '";';
    $redis->setex("chortke:session:{$sid}", 7200, $data);
    $redis->setex("chortke:session:{$sid}:created", 86400, (string)time());
    // 🛡️ S7-FIX (fail-closed): بدون ردیف is_active=1 در user_sessions، اعتبارسنجی
    // دوره‌ای AuthMiddleware نشست را ابطال می‌کند — ردیف معتبر seed می‌کنیم
    // (هم‌ارز کاری که login واقعی می‌کند).
    $pdo->prepare("INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent, is_active, created_at, last_activity)
                   VALUES (?, ?, '127.0.0.1', 'e2e-seo3', 1, NOW(), NOW())")->execute([$uid, $sid]);
    return [$sid, $csrf];
};
[$sessId, $csrf] = $mkWebSession($workerId);
$webCookie = ['Cookie' => 'CHORTKE_SESSION=' . $sessId, 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'http://127.0.0.1:8090', 'Referer' => 'http://127.0.0.1:8090/seo/history'];
$webCsrf = ['X-CSRF-Token' => $csrf];

// ══ ① تصمیم ۱ — API گاردشده ═══════════════════════════════════════
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'seo_task', 'id' => $adPixel, 'rating' => 4, 'context' => 'global'], $auth);
$check('API rate بدون اجرا → 422 گارد', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SEO_RATE_GUARDED'), "HTTP {$r['status']} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

$r = call('POST', '/api/v1/interactions/report', ['type' => 'seo_task', 'id' => $adPixel, 'reason' => 'تست گارد', 'context' => 'global'], $auth);
$check('API report بدون اجرا → 422 گارد', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SEO_REPORT_GUARDED'), "HTTP {$r['status']}");

$r = call('POST', '/api/v1/interactions/rate', ['type' => 'seo_task', 'id' => $adOwn, 'rating' => 5, 'context' => 'global'], $auth);
$check('API rate آگهی خود کاربر → 422 (تضاد منافع)', $r['status'] === 422 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'خودتان'), "HTTP {$r['status']}");

// مجریِ اجرای completed → ثبت + به‌روزرسانی
$execDone = $mkExec($adPixel, $workerId, 'completed');
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'seo_task', 'id' => $adPixel, 'rating' => 4, 'context' => 'global'], $auth);
$check('API rate با اجرای completed → 200 + average_rating', $r['status'] === 200 && array_key_exists('average_rating', ($r['body']['data'] ?? [])), "HTTP {$r['status']}");
// گارد ضد rating-bomb: ۱ رأی در دقیقه — برای تستِ به‌روزرسانی، پنجره را باز می‌کنیم
// (کلید RateLimiter با prefix کش ذخیره می‌شود: chortke:rating_bomb:…)
$redis->del("chortke:rl:fw:rating_bomb:{$workerId}:seo_task:{$adPixel}", "chortke:rating_bomb:{$workerId}:seo_task:{$adPixel}", "rating_bomb:{$workerId}:seo_task:{$adPixel}");
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'seo_task', 'id' => $adPixel, 'rating' => 5, 'context' => 'global'], $auth);
$rowCount = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='seo_task' AND interactable_id={$adPixel} AND user_id={$workerId} AND interaction_type='rating'")->fetchColumn();
$check('API rate دوباره = به‌روزرسانی همان ردیف (نه رأی دوم)', $r['status'] === 200 && $rowCount === 1, "rows={$rowCount}");

// گزارش با اجرای started
$execStarted = $mkExec($adOff, $workerId, 'started');
$r = call('POST', '/api/v1/interactions/report', ['type' => 'seo_task', 'id' => $adOff, 'reason' => 'سایت خراب است', 'description' => 'تست', 'context' => 'global'], $auth);
$check('API report با اجرای started → 200', $r['status'] === 200, "HTTP {$r['status']}");
$r = call('POST', '/api/v1/interactions/report', ['type' => 'seo_task', 'id' => $adOff, 'reason' => 'سایت خراب است', 'context' => 'global'], $auth);
$repCount = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='seo_task' AND interactable_id={$adOff} AND user_id={$workerId} AND interaction_type='report'")->fetchColumn();
$check('API report تکراری = idempotent (یک ردیف)', $r['status'] === 200 && $repCount === 1, "rows={$repCount}");

// فهرست ads فیلدهای بازخورد را دارد
$r = call('GET', '/api/v1/seo/ads', null, $auth);
$adsRows = $r['body']['data'] ?? [];
$byId = [];
foreach ($adsRows as $row) { $byId[(int)$row['id']] = $row; }
$check('GET /seo/ads: avg_rating + rating_count برای آگهی دارای رأی', isset($byId[$adPixel]) && (float)$byId[$adPixel]['avg_rating'] === 5.0 && (int)$byId[$adPixel]['rating_count'] === 1, json_encode($byId[$adPixel] ?? null, JSON_UNESCAPED_UNICODE));
$check('GET /seo/ads: آگهی بدون رأی = 0/0 صادقانه', isset($byId[$adOff]) && (int)$byId[$adOff]['rating_count'] === 0);
$check('GET /seo/ads: آگهی خود کاربر در فهرست نیست (T23-03 پا برجا)', !isset($byId[$adOwn]));

// ══ ① تصمیم ۱ — روت‌های وب (session + CSRF واقعی) ═════════════════
// (گارد ضد rating-bomb برای مسیر وب هم باز — همان پنجرهٔ ۱ دقیقه‌ای)
$redis->del("chortke:rl:fw:rating_bomb:{$workerId}:seo_task:{$adPixel}", "chortke:rating_bomb:{$workerId}:seo_task:{$adPixel}", "rating_bomb:{$workerId}:seo_task:{$adPixel}");
$r = call('POST', "/seo/{$execDone}/rate", ['stars' => 4, 'comment' => 'وب: تجربهٔ خوب', '_csrf_token' => $csrf], $webCookie + $webCsrf);
$check('WEB rate با session/CSRF → 200', $r['status'] === 200 && !empty($r['body']['success']), "HTTP {$r['status']} " . substr($r['raw'], 0, 120));
$webRow = $pdo->query("SELECT value, context FROM interactions WHERE interactable_type='seo_task' AND interactable_id={$adPixel} AND user_id={$workerId} AND interaction_type='rating'")->fetch(PDO::FETCH_ASSOC);
$check('WEB rate همان ردیف را به ۴ برگرداند + کامنت R15C ذخیره شد', (int)$webRow['value'] === 4 && str_contains((string)$webRow['context'], 'وب: تجربهٔ خوب'), json_encode($webRow, JSON_UNESCAPED_UNICODE));

$r = call('POST', "/seo/{$execStarted}/report", ['reason' => 'محتوا نمی‌خواند', '_csrf_token' => $csrf], $webCookie + $webCsrf);
$check('WEB report با اجرای started → 200', $r['status'] === 200 && !empty($r['body']['success']), "HTTP {$r['status']} " . substr($r['raw'], 0, 120));

$execStarted2 = $mkExec($adOff, $workerId, 'started');
$r = call('POST', "/seo/{$execStarted2}/rate", ['stars' => 5, '_csrf_token' => $csrf], $webCookie + $webCsrf);
$check('WEB rate برای اجرای غیر completed → 422', $r['status'] === 422, "HTTP {$r['status']}");

$r = call('POST', "/seo/{$execDone}/rate", ['stars' => 9, '_csrf_token' => $csrf], $webCookie + $webCsrf);
$check('WEB rate با ستارهٔ خارج از بازه → پیام نامعتبر', str_contains($r['raw'], 'امتیاز نامعتبر'), substr($r['raw'], 0, 120));

$r = call('POST', "/seo/{$execDone}/rate", ['stars' => 5], $webCookie); // بدون CSRF
$check('WEB rate بدون توکن CSRF → رد', $r['status'] !== 200, "HTTP {$r['status']}");

$r = call('GET', "/seo/execution/{$execStarted2}/proof-status", null, $webCookie);
$check('WEB proof-status بدون مهر → none', $r['status'] === 200 && ($r['body']['proof_state'] ?? '') === 'none' && !empty($r['body']['badge']['text']), "HTTP {$r['status']} " . substr($r['raw'], 0, 150));

$r = call('GET', "/seo/execution/{$execStarted2}/proof-status");
$check('WEB proof-status بدون session → ریدایرکت ورود (302)', $r['status'] === 302 || $r['status'] === 200 && empty($r['body']['success']), "HTTP {$r['status']}");

// کاربر دیگر → 404 (مالکیت) — با ایمیل تأییدشده (گارد تأیید وضعیت حساب AuthMiddleware)
$pdo->prepare("INSERT INTO users (email, username, password, role, status, email_verified_at, created_at) VALUES ('e2e-seo3-other@test', 'e2e_seo3_other', '\$2y\$10\$x', 'user', 'active', NOW(), NOW())")->execute();
$otherId = (int)$pdo->lastInsertId();
[$sessOther] = $mkWebSession($otherId);
$r = call('GET', "/seo/execution/{$execStarted2}/proof-status", null, ['Cookie' => 'CHORTKE_SESSION=' . $sessOther, 'X-Requested-With' => 'XMLHttpRequest']);
$check('WEB proof-status اجرای دیگری → 404', $r['status'] === 404, "HTTP {$r['status']}");

// ══ ② تصمیم ۲ — حذف نسل اول ═══════════════════════════════════════
$tbl = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='seo_task_clicks'")->fetchColumn();
$check('جدول seo_task_clicks روی DB زنده حذف شده (DROP migration)', $tbl === 0);
$check('فایل SeoClickService.php حذف شده', !is_file(__DIR__ . '/../app/Services/Seo/SeoClickService.php'));
$check('فایل SeoTaskClick.php حذف شده', !is_file(__DIR__ . '/../app/Models/SeoTaskClick.php'));
$chain = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
$check('مایگریشن DROP در زنجیرهٔ اجراشده ثبت است', $chain >= 243, "chain={$chain}");

// ══ ③ تصمیم ۳ — proof-status روی چرخهٔ go/pixel ════════════════════
$execLive = $mkExec($adPixel, $workerId, 'started');
$r = call('GET', "/seo/execution/{$execLive}/proof-status", null, $webCookie);
$check('③ قبل از go: state=none + badge قرمز', ($r['body']['proof_state'] ?? '') === 'none' && str_contains((string)($r['body']['badge']['cls'] ?? ''), 'st-danger'), substr($r['raw'], 0, 200));

$g = goRedirect("/seo/{$execLive}/go/" . $pdo->query("SELECT click_token FROM seo_executions WHERE id={$execLive}")->fetchColumn());
$check('③ go: 302 با ckp', $g['status'] === 302 && str_contains($g['location'], 'ckp='), $g['location']);
$r = call('GET', "/seo/execution/{$execLive}/proof-status", null, $webCookie);
$check('③ بعد از go: state=click + badge زرد (کلیک اثبات‌شده)', ($r['body']['proof_state'] ?? '') === 'click' && str_contains((string)($r['body']['badge']['text'] ?? ''), 'کلیک اثبات‌شده'), substr($r['raw'], 0, 200));

$ckp = $pdo->query("SELECT click_token FROM seo_executions WHERE id={$execLive}")->fetchColumn();
$r = call('GET', '/seo/px/' . $ckp, null, ['Referer' => 'https://target.example/landing']);
$r = call('GET', "/seo/execution/{$execLive}/proof-status", null, $webCookie);
$check('③ بعد از پیکسل: state=landing + badge سبز (سقف کامل)', ($r['body']['proof_state'] ?? '') === 'landing' && str_contains((string)($r['body']['badge']['text'] ?? ''), 'سقف کامل'), substr($r['raw'], 0, 200));

// هم‌ارزی API: proof_state همان استنتاج را می‌دهد
$r = call('GET', "/api/v1/seo/executions/{$execLive}", null, $auth);
$check('③ API executions: proof_state=landing (هم‌ارز وب)', ($r['body']['data']['proof_state'] ?? '') === 'landing', substr($r['raw'], 0, 150));

// ══ پاک‌سازی seed ═══════════════════════════════════════════════════
$pdo->exec("DELETE FROM interactions WHERE interactable_type='seo_task' AND interactable_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-seo3-%')");
$pdo->exec("DELETE FROM seo_executions WHERE target_keyword LIKE 'e2e-seo3-%'");
$pdo->exec("DELETE FROM seo_landing_proof_tests WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-seo3-%')");
$pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-seo3-%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-seo3-%@%'");
$pdo->exec("DELETE FROM api_tokens WHERE name LIKE 'e2e-seo3-%'");
$redis->del("chortke:session:{$sessId}", "chortke:session:{$sessId}:created", "chortke:session:{$sessOther}", "chortke:session:{$sessOther}:created");
$pdo->exec("DELETE FROM user_sessions WHERE user_agent='e2e-seo3'");
$pdo->exec("UPDATE system_settings SET `value`='1' WHERE `key`='captcha_enabled'");

echo "\n══════════════════════════════════\nSEO3 E2E: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
