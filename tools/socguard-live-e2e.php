<?php
/**
 * 🛡️ FIX-SOCGUARD-01 — E2E زندهٔ بستن حفرهٔ «عدم گارد social_task در API عمومی
 * تعاملات» (۲۰۲۶-۱۱-۰۹) روی سرور dev + DB واقعی.
 *
 * پیش از فیکس: POST /api/v1/interactions/rate|report با type=social_task بی‌گارد
 * مستقیم به Rating/ReportService می‌رفت — و همین API تنها مسیر زندهٔ سوشیال بود
 * (روت وب ۴۲۲ و اندپوینت اپ ندارد).
 *
 * سنجه‌ها:
 *   ① گارد rate: بدون اجرای approved → 422 SOCIAL_RATE_GUARDED؛ مالک → ۴۲۲
 *      تضاد منافع؛ id ناموجود → ۴۲۲ «تسک یافت نشد»
 *   ② مسیر موفق: مجریِ اجرای approved → 200 + average_rating + کامنت در
 *      context JSON (FIX-R15C) + به‌روزرسانی همان ردیف (نه رأی دوم)
 *   ③ گارد report: id ناموجود → 422 SOCIAL_REPORT_GUARDED؛ مجریِ دارای اجرا →
 *      200؛ تکراری → idempotent (dedupe ۲۴ساعته)؛ 🛡️ FIX-SOCREPORT-01 (تصمیم
 *      «گزینه B» ۲۰۲۶-۱۱-۰۹): قرارداد قوی — غریبهٔ بی‌اجرا → ۴۲۲؛ مالک → ۴۲۲؛
 *      مجریِ ردشده → ۲۰۰ (سوشیال کانال dispute ندارد؛ گزارش تنها کانال قربانی)؛
 *      🛡️ FIX-SOCREPORT2-01 (داوری ۲۰۲۶-۱۱-۰۹): اجراهای pending/cancelled → 422
 *      (فیلتر وضعیتِ عین متن توافق؛ pending گذراست و cancelled از FraudGuard)
 *   ④ سایر type ها مسیر مستقیم قبلی؛ شاخهٔ seo_task دست‌نخورده
 *      (چک «وبِ سوشیال غیرفعال» با FIX-SOCRATE-VOTE-EXEC-01 منسوخ شد → بخش ⑥)
 *   ⑥ 🛡️ FIX-SOCRATE-VOTE-EXEC-01: رأی‌دهی از داخل صفحهٔ اجرای سوشیال —
 *      فرم روی صفحهٔ اجرای approved + ثبت ۲۰۰ + به‌روزرسانی همان ردیف +
 *      اجرای در جریان بدون فرم/۴۲۲ + ستارهٔ نامعتبر ۴۲۲ + اجرای غیرخود ۴۰۴
 *      + GET مسیر رأی → ۳۰۲ به صفحهٔ اجرا
 *
 * اجرا: php tools/socguard-live-e2e.php   (سرور dev روی 8090؛ DB = chortk)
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

// ══ seed ══════════════════════════════════════════════════════════
$stamp = time();
@exec('/home/z/services/redis-7.2.5/src/redis-cli -p 6379 FLUSHALL 2>/dev/null');
$pdo->exec("INSERT INTO system_settings (`key`, `value`, `group`) VALUES ('captcha_enabled', '0', 'security') ON DUPLICATE KEY UPDATE `value`='0'");
$pdo->exec("DELETE FROM interactions WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-socguard-%@%')");
$pdo->exec("DELETE FROM interactions WHERE interactable_type='social_task' AND interactable_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-socguard-%')");
$pdo->exec("DELETE FROM social_task_executions WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-socguard-%')");
$pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-socguard-%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-socguard-%@%'");
$pdo->exec("DELETE FROM api_tokens WHERE name LIKE 'e2e-socguard-%'");
$pdo->exec("DELETE FROM user_sessions WHERE user_agent='e2e-socguard'");

$mkUser = static function (string $slug, string $fullName) use ($pdo, &$check): array {
    $r = call('POST', '/api/v1/auth/register', [
        'full_name' => $fullName, 'email' => "e2e-socguard-{$slug}@test.local", 'password' => 'E2eStr0ngPass!x9',
        'password_confirmation' => 'E2eStr0ngPass!x9', 'terms' => true,
    ]);
    $uid = (int)($r['body']['data']['user_id'] ?? 0);
    $check("seed: register {$slug}", $uid > 0, "HTTP {$r['status']}");
    sleep(1);
    $otp = (string)$pdo->query("SELECT code FROM user_verifications WHERE user_id={$uid} AND type='email' ORDER BY id DESC LIMIT 1")->fetchColumn();
    call('POST', '/api/v1/auth/email/verify-code', ['email' => "e2e-socguard-{$slug}@test.local", 'code' => $otp]);
    $r = call('POST', '/api/v1/auth/token', [
        'email' => "e2e-socguard-{$slug}@test.local", 'password' => 'E2eStr0ngPass!x9',
        'token_name' => "e2e-socguard-{$slug}", 'scopes' => 'user.read,user.write',
    ]);
    $tok = (string)($r['body']['data']['token'] ?? '');
    $check("seed: API token {$slug}", $tok !== '', "HTTP {$r['status']}");
    return ['id' => $uid, 'auth' => ['Authorization' => 'Bearer ' . $tok, 'X-Requested-With' => 'XMLHttpRequest']];
};

$worker = $mkUser('worker', 'تستر سوشگارد');
$adv = $mkUser('advertiser', 'تبلیغ‌دهنده سوشگارد');
$stranger = $mkUser('stranger', 'غریبه سوشگارد');
$blocked = $mkUser('blocked', 'مجری لغوشده سوشگارد');
$viewer = $mkUser('viewer', 'بیننده بازار سوشگارد'); // 🛡️ FIX-SOCRATE-DISPLAY-01: کاربر تازه بدون اجرا/مالکیت — فهرست را کامل می‌بیند
$workerId = $worker['id'];

$mkAd = static function (string $title, int $ownerId) use ($pdo): int {
    $pdo->prepare("INSERT INTO ads (user_id, title, description, type, platform, status, is_active, currency,
                   budget, price_per_task, total_budget, remaining_budget, target_url, link, keyword, created_at)
                   VALUES (?, ?, 'e2e', 'social', 'instagram', 'active', 1, 'irt', 100000, 5000, 100000, 100000,
                   'https://social.example/post', 'https://social.example/post', 'e2e-socguard', NOW())")
        ->execute([$ownerId, $title]);
    return (int)$pdo->lastInsertId();
};
$adSocial = $mkAd('e2e-socguard-campaign', $adv['id']); // کمپینِ تبلیغ‌دهنده
$adOwn = $mkAd('e2e-socguard-own', $workerId);          // کمپینِ خودِ کاربر (گارد مالک)

// آگهی سئو برای رگرسیون شاخهٔ seo_task (بدون اجرا → باید ۴۲۲ بگیرد)
$pdo->prepare("INSERT INTO ads (user_id, title, description, type, status, is_active, currency, site_url, target_url, link, keyword,
               budget, min_payout, max_payout, total_budget, remaining_budget, target_duration, created_at)
               VALUES (?, 'e2e-socguard-seo', 'e2e', 'seo', 'active', 1, 'irt', 'https://t.example/l', 'https://t.example/l',
               'https://t.example/l', 'e2e-socguard', 100000, 1000, 5000, 100000, 100000, 60, NOW())")
    ->execute([$adv['id']]);
$adSeo = (int)$pdo->lastInsertId();

$mkApprovedExec = static function (int $adId, int $uid) use ($pdo): int {
    $pdo->prepare("INSERT INTO social_task_executions (ad_id, executor_id, status, ip_address, user_agent, started_at, expected_time, created_at)
                   VALUES (?, ?, 'approved', '127.0.0.1', 'e2e', NOW(), 60, NOW())")->execute([$adId, $uid]);
    return (int)$pdo->lastInsertId();
};

// ══ ① گارد rate ═══════════════════════════════════════════════════
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => $adSocial, 'rating' => 4, 'context' => 'social_tasks'], $worker['auth']);
$check('① rate بدون اجرای approved → 422 SOCIAL_RATE_GUARDED', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SOCIAL_RATE_GUARDED'), "HTTP {$r['status']} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));
$check('① پیام گارد = فقط مجریِ اجرای تأییدشده', str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'تأییدشده'), '');

$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => $adOwn, 'rating' => 5, 'context' => 'social_tasks'], $worker['auth']);
$check('① rate کمپین خود کاربر (مالک) → 422 تضاد منافع', $r['status'] === 422 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'خودتان'), "HTTP {$r['status']}");

$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => 999999, 'rating' => 3, 'context' => 'social_tasks'], $worker['auth']);
$check('① rate با id ناموجود → 422 «تسک یافت نشد»', $r['status'] === 422 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'یافت نشد'), "HTTP {$r['status']}");

$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => $adSocial, 'rating' => 5, 'context' => 'social_tasks'], $stranger['auth']);
$check('① rate کاربر بی‌ربط (بدون اجرا) → 422 (گارد قوی)', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SOCIAL_RATE_GUARDED'), "HTTP {$r['status']}");

// ══ ② مسیر موفق: مجریِ اجرای approved ═══════════════════════════════
$mkApprovedExec($adSocial, $workerId);
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => $adSocial, 'rating' => 4, 'comment' => 'تعامل خوبی داشت', 'context' => 'social_tasks'], $worker['auth']);
$check('② rate با اجرای approved → 200 + average_rating', $r['status'] === 200 && array_key_exists('average_rating', ($r['body']['data'] ?? [])), "HTTP {$r['status']} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

$row = $pdo->query("SELECT value, context FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id={$workerId} AND interaction_type='rating' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$ctx = json_decode((string)($row['context'] ?? ''), true) ?: [];
$check('② کامنت در context JSON ذخیره شد (FIX-R15C)', ($ctx['comment'] ?? '') === 'تعامل خوبی داشت' && ($ctx['module'] ?? '') === 'social_tasks' && (int)($row['value'] ?? 0) === 4, json_encode($row, JSON_UNESCAPED_UNICODE));

// به‌روزرسانی همان ردیف — پنجرهٔ ضد rating-bomb (۱/دقیقه) را باز می‌کنیم
@exec('/home/z/services/redis-7.2.5/src/redis-cli --scan --pattern "*rating_bomb*{$workerId}*" 2>/dev/null | xargs -r /home/z/services/redis-7.2.5/src/redis-cli -p 6379 DEL >/dev/null 2>&1');
foreach (["chortke:rl:fw:rating_bomb:{$workerId}:social_task:{$adSocial}", "chortke:rating_bomb:{$workerId}:social_task:{$adSocial}", "rating_bomb:{$workerId}:social_task:{$adSocial}"] as $k) {
    @exec('/home/z/services/redis-7.2.5/src/redis-cli -p 6379 DEL ' . escapeshellarg($k) . ' >/dev/null 2>&1');
}
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => $adSocial, 'rating' => 2, 'context' => 'social_tasks'], $worker['auth']);
$rowCount = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id={$workerId} AND interaction_type='rating'")->fetchColumn();
$score = (int)$pdo->query("SELECT value FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id={$workerId} AND interaction_type='rating' LIMIT 1")->fetchColumn();
$check('② rate دوباره = به‌روزرسانی همان ردیف (نه رأی دوم)', $r['status'] === 200 && $rowCount === 1 && $score === 2, "rows={$rowCount} score={$score} HTTP {$r['status']}");

// ══ ③ گارد report ═════════════════════════════════════════════════
$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => 999999, 'reason' => 'تست گارد', 'context' => 'social_tasks'], $worker['auth']);
$check('③ report با id ناموجود → 422 SOCIAL_REPORT_GUARDED', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SOCIAL_REPORT_GUARDED'), "HTTP {$r['status']}");

$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial, 'reason' => 'متن گمراه‌کننده دارد', 'description' => 'توضیح', 'context' => 'social_tasks'], $worker['auth']);
$repCount = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id={$workerId} AND interaction_type='report'")->fetchColumn();
$check('③ report آگهی معتبر (مجریِ دارای اجرای approved) → 200', $r['status'] === 200 && $repCount === 1, "HTTP {$r['status']} rows={$repCount}");

$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial, 'reason' => 'متن گمراه‌کننده دارد', 'context' => 'social_tasks'], $worker['auth']);
$repCount = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id={$workerId} AND interaction_type='report'")->fetchColumn();
$check('③ report تکراری = idempotent (dedupe ۲۴ساعته، یک ردیف)', $r['status'] === 200 && $repCount === 1, "rows={$repCount} HTTP {$r['status']}");

// 🛡️ FIX-SOCREPORT-01 (تصمیم «گزینه B» کارفرما — ۲۰۲۶-۱۱-۰۹): قرارداد قوی —
// غریبهٔ بدون اجرا دیگر نمی‌تواند گزارش بدهد (قبلاً ۲۰۰ می‌گرفت — قرارداد ضعیف).
// rate برای همین کاربر بالا ۴۲۲ گرفت؛ حالا report هم متقارن شد.
$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial, 'reason' => 'از غریبه', 'context' => 'social_tasks'], $stranger['auth']);
$strRows = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id=" . (int)$stranger['id'] . " AND interaction_type='report'")->fetchColumn();
$check('③ report کاربر بی‌ربط (بدون اجرا) → 422 SOCIAL_REPORT_GUARDED (قرارداد قوی)', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SOCIAL_REPORT_GUARDED') && $strRows === 0, "HTTP {$r['status']} rows={$strRows} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

// مالک کمپین به تسک خودش گزارش نمی‌دهد (تضاد منافع — قرینهٔ rate)
$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial, 'reason' => 'گزارش مالک', 'context' => 'social_tasks'], $adv['auth']);
$check('③ report مالک کمپین (تسک خودش) → 422 تضاد منافع', $r['status'] === 422 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'خودتان'), "HTTP {$r['status']}");

// مجریِ ردشده (قربانی الگوی «اجرا کن و بی‌پاداش رد کن») — سوشیال برخلاف سئو
// کانال dispute ندارد؛ گزارش تنها کانال شکایت اوست → با اجرای rejected مجاز
$pdo->prepare("INSERT INTO social_task_executions (ad_id, executor_id, status, ip_address, user_agent, started_at, expected_time, created_at)
               VALUES (?, ?, 'rejected', '127.0.0.1', 'e2e', NOW(), 60, NOW())")->execute([$adSocial, $stranger['id']]);
$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial, 'reason' => 'کارم را بی‌دلیل رد کرد', 'context' => 'social_tasks'], $stranger['auth']);
$strRows2 = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id=" . (int)$stranger['id'] . " AND interaction_type='report'")->fetchColumn();
$check('③ report مجریِ ردشده → 200 (گزارش تنها کانال قربانیِ بدون dispute)', $r['status'] === 200 && $strRows2 === 1, "HTTP {$r['status']} rows={$strRows2} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

// 🛡️ FIX-SOCREPORT2-01 (داوری کارفرما ۲۰۲۶-۱۱-۰۹): فیلتر وضعیتِ اسپک گزینه B —
// اجرای مجاز برای گزارش «غیر-pending/غیر-cancelled» است. pending در جریان زنده
// گذراست (INSERT→in_progress در همان تراکنش) و cancelled تنها از بلاک
// FraudGuard می‌آید؛ هر دو اینجا مستقیم seed می‌شوند تا پینِ فیلتر قطعی باشد.
// دو کمپین جدا تا هر چک فقط یک وضعیت را ببیند (بدون وابستگی به ترتیب).
$pdo->prepare("INSERT INTO social_task_executions (ad_id, executor_id, status, ip_address, user_agent, started_at, expected_time, created_at)
               VALUES (?, ?, 'pending', '127.0.0.1', 'e2e', NOW(), 60, NOW())")->execute([$adSocial, $blocked['id']]);
$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial, 'reason' => 'از صاحب اجرای pending', 'context' => 'social_tasks'], $blocked['auth']);
$blkRows = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial} AND user_id=" . (int)$blocked['id'] . " AND interaction_type='report'")->fetchColumn();
$check('③ report مجریِ صاحب اجرای pending → 422 (FIX-SOCREPORT2-01)', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SOCIAL_REPORT_GUARDED') && $blkRows === 0, "HTTP {$r['status']} rows={$blkRows} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

$adSocial2 = $mkAd('e2e-socguard-campaign2', $adv['id']);
$pdo->prepare("INSERT INTO social_task_executions (ad_id, executor_id, status, ip_address, user_agent, started_at, expected_time, created_at)
               VALUES (?, ?, 'cancelled', '127.0.0.1', 'e2e', NOW(), 60, NOW())")->execute([$adSocial2, $blocked['id']]);
$r = call('POST', '/api/v1/interactions/report', ['type' => 'social_task', 'id' => $adSocial2, 'reason' => 'از صاحب اجرای cancelled', 'context' => 'social_tasks'], $blocked['auth']);
$blkRows2 = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adSocial2} AND user_id=" . (int)$blocked['id'] . " AND interaction_type='report'")->fetchColumn();
$check('③ report مجریِ صاحب اجرای cancelled → 422 (FIX-SOCREPORT2-01)', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SOCIAL_REPORT_GUARDED') && $blkRows2 === 0, "HTTP {$r['status']} rows={$blkRows2} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

// ══ ④ سایر type ها + رگرسیون‌ها ═══════════════════════════════════
$r = call('POST', '/api/v1/interactions/rate', ['type' => 'vitrine_listing', 'id' => 1, 'rating' => 4, 'context' => 'global'], $worker['auth']);
$check('④ type دیگر (vitrine_listing) مسیر مستقیم → 200 بدون سرویس گارد', $r['status'] === 200, "HTTP {$r['status']}");

$r = call('POST', '/api/v1/interactions/rate', ['type' => 'seo_task', 'id' => $adSeo, 'rating' => 5, 'context' => 'global'], $worker['auth']);
$check('④ رگرسیون سئو: rate بدون اجرا → 422 SEO_RATE_GUARDED', $r['status'] === 422 && (($r['body']['error']['code'] ?? '') === 'SEO_RATE_GUARDED'), "HTTP {$r['status']}");

// 🛡️ FIX-SOCRATE-VOTE-EXEC-01: چکِ «④ رأی وب غیرفعال → 422» اینجا بود و با
// فعال‌سازی رأی‌دهی وب حذف شد — پوشش کامل و گاردشده در بخش ⑥ آمده است.

// ══ ⑤ SOCRATE-DISPLAY: نمایش ستارهٔ رأی کاربران (FIX-SOCRATE-DISPLAY-01) ══
// کمپین سوشیالِ دارای رأی → میانگین + تعداد در فهرست API (avg_rating/
// rating_count)، روی کارت فید وب /tasks و در پنل تبلیغ‌دهنده /ads/{id}.
// نوع social_task لازم است چون getAvailableTasks فقط همین نوع را فهرست می‌کند.
$mkSocialTaskAd = static function (string $title) use ($pdo, $adv): int {
    $pdo->prepare("INSERT INTO ads (user_id, title, description, type, platform, status, is_active, currency,
                   budget, price_per_task, total_budget, remaining_budget, total_count, completed_count, pending_count,
                   remaining_count, target_url, link, keyword, created_at)
                   VALUES (?, ?, 'e2e', 'social_task', 'instagram', 'active', 1, 'irt', 100000, 5000, 100000, 100000, 20, 0, 0,
                   20, 'https://social.example/post', 'https://social.example/post', 'e2e-socguard', NOW())")
        ->execute([$adv['id'], $title]);
    return (int)$pdo->lastInsertId();
};
$adRated = $mkSocialTaskAd('e2e-socguard-rated');
$adPlain = $mkSocialTaskAd('e2e-socguard-plain');
$mkApprovedExec($adRated, $workerId);

$r = call('POST', '/api/v1/interactions/rate', ['type' => 'social_task', 'id' => $adRated, 'rating' => 5, 'comment' => 'کمپین واقعی بود', 'context' => 'social_tasks'], $worker['auth']);
$check('⑤ seed: rate کمپین نمایشی → 200', $r['status'] === 200, "HTTP {$r['status']} " . json_encode($r['body'], JSON_UNESCAPED_UNICODE));

// توکن دارای social.read برای بیننده (مسیر /api/v1/social/tasks گیت social.read دارد)
$r = call('POST', '/api/v1/auth/token', [
    'email' => 'e2e-socguard-viewer@test.local', 'password' => 'E2eStr0ngPass!x9',
    'token_name' => 'e2e-socguard-viewer-soc', 'scopes' => 'social.read',
]);
$viewerSocTok = (string)($r['body']['data']['token'] ?? '');
$check('⑤ seed: توکن social.read بیننده', $viewerSocTok !== '', "HTTP {$r['status']}");
$viewerSocAuth = ['Authorization' => 'Bearer ' . $viewerSocTok, 'X-Requested-With' => 'XMLHttpRequest'];

$r = call('GET', '/api/v1/social/tasks', null, $viewerSocAuth);
$rows = is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
$byId = [];
foreach ($rows as $row) { $byId[(int)($row['id'] ?? 0)] = $row; }
$rr = $byId[$adRated] ?? null;
$pr = $byId[$adPlain] ?? null;
$check('⑤ API: کمپین دارای رأی → avg_rating=5 + rating_count=1', $r['status'] === 200 && $rr !== null && (float)($rr['avg_rating'] ?? -1) === 5.0 && (int)($rr['rating_count'] ?? -1) === 1, "HTTP {$r['status']} row=" . json_encode($rr, JSON_UNESCAPED_UNICODE));
$check('⑤ API: کمپین بدون رأی → صفر صادقانه (نه حذف کلید)', $pr !== null && (float)($pr['avg_rating'] ?? -1) === 0.0 && (int)($pr['rating_count'] ?? -1) === 0, json_encode($pr, JSON_UNESCAPED_UNICODE));

// سشن دست‌ساز برای بیننده (فید وب) و تبلیغ‌دهنده (پنل) — الگوی بخش ④
$mkSession = static function (int $uid) use ($pdo): array {
    $redis = new Redis();
    $redis->connect('127.0.0.1', 6379);
    $sid = bin2hex(random_bytes(16));
    $csrf = bin2hex(random_bytes(32));
    $redis->setex("chortke:session:{$sid}", 7200, '_initiated|b:1;_last_regenerate|i:' . time() . ';user_id|i:' . $uid
        . ';logged_in|b:1;last_activity|i:' . time() . ';_csrf_token|s:64:"' . $csrf . '";');
    $redis->setex("chortke:session:{$sid}:created", 86400, (string)time());
    $pdo->prepare("INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent, is_active, created_at, last_activity)
                   VALUES (?, ?, '127.0.0.1', 'e2e-socguard', 1, NOW(), NOW())")->execute([$uid, $sid]);
    return ['Cookie' => 'CHORTKE_SESSION=' . $sid, 'X-CSRF-Token' => $csrf, 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => 'http://127.0.0.1:8090', 'Referer' => 'http://127.0.0.1:8090/tasks'];
};
$r = call('GET', '/tasks?type=social', null, $mkSession((int)$viewer['id']));
$check('⑤ وب: کارت سوشیالِ دارای رأی در فید بازار با نشان «رأی کاربران»', $r['status'] === 200 && str_contains($r['raw'], 'رأی کاربران') && str_contains($r['raw'], 'e2e-socguard-rated'), "HTTP {$r['status']} len=" . strlen($r['raw']));

$r = call('GET', '/ads/' . $adRated, null, $mkSession((int)$adv['id']));
$check('⑤ پنل تبلیغ‌دهنده: کارت بازخورد مجریان + کامنت آخرین رأی', $r['status'] === 200 && str_contains($r['raw'], 'socialCommunityRating') && str_contains($r['raw'], 'کمپین واقعی بود'), "HTTP {$r['status']} len=" . strlen($r['raw']));

// ══ ⑥ SOCRATE-VOTE-EXEC: رأی‌دهی از داخل صفحهٔ اجرا (FIX-SOCRATE-VOTE-EXEC-01) ══
// قرینهٔ فرم سئو در show-execution — {id} شناسهٔ «اجرا» است (هم‌قرارداد /execute
// و /submit). رأی از همان سرویس گاردشدهٔ SocialTaskService::rateTask ثبت می‌شود
// (مالک رد + مجریِ تأییدشده) — وب گارد را دور نمی‌زند، فقط UX اضافه می‌کند.
// کاربر ششم جدید ثبت نمی‌شود (سقف rate-limit ثبت‌نام) — stranger بازاستفاده
// می‌شود؛ کمپین‌ها (adVote/adVoteOpen) تازه‌اند و از اجرایش مستقل‌اند.
$adVote = $mkSocialTaskAd('e2e-socguard-votexec');
$adVoteOpen = $mkSocialTaskAd('e2e-socguard-votexec-open');
$voterId = (int)$stranger['id'];
$execVote = $mkApprovedExec($adVote, $voterId);
$pdo->prepare("INSERT INTO social_task_executions (ad_id, executor_id, status, ip_address, user_agent, started_at, expected_time, created_at)
               VALUES (?, ?, 'in_progress', '127.0.0.1', 'e2e', NOW(), 60, NOW())")->execute([$adVoteOpen, $voterId]);
$execOpen = (int)$pdo->lastInsertId();
$voterWeb = $mkSession($voterId);

$r = call('GET', "/social-tasks/{$execVote}/execute", null, $voterWeb);
// url() در dev مطلق است (http://127.0.0.1:8090/...) — پس فقط مسیر را تطبیق می‌دهیم
$check('⑥ وب: صفحهٔ اجرای تأییدشده فرم امتیاز دارد (قرینهٔ سئو)', $r['status'] === 200 && str_contains($r['raw'], 'socRateCard') && str_contains($r['raw'], 'data-rate-url=') && str_contains($r['raw'], "/social-tasks/{$execVote}/rate"), "HTTP {$r['status']} len=" . strlen($r['raw']));

$r = call('GET', "/social-tasks/{$execOpen}/execute", null, $voterWeb);
$check('⑥ وب: صفحهٔ اجرای در جریان فرم امتیاز ندارد', $r['status'] === 200 && !str_contains($r['raw'], 'socRateCard'), "HTTP {$r['status']} len=" . strlen($r['raw']));

$r = call('POST', "/social-tasks/{$execVote}/rate", ['stars' => 4, 'comment' => 'از داخل صفحهٔ اجرا رأی دادم'], $voterWeb);
$voteRow = $pdo->query("SELECT value, context FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adVote} AND user_id={$voterId} AND interaction_type='rating' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$voteCtx = json_decode((string)($voteRow['context'] ?? ''), true) ?: [];
$check('⑥ وب: ثبت رأی ۴ ستاره از صفحهٔ اجرا → ۲۰۰ + ردیف interactions + کامنت', $r['status'] === 200 && (int)($voteRow['value'] ?? 0) === 4 && ($voteCtx['comment'] ?? '') === 'از داخل صفحهٔ اجرا رأی دادم', "HTTP {$r['status']} " . json_encode($voteRow, JSON_UNESCAPED_UNICODE));

$r = call('GET', "/social-tasks/{$execVote}/execute", null, $voterWeb);
$check('⑥ وب: پس از رأی — «امتیاز فعلی شما» + «میانگین رأی مجریان» روی صفحه', $r['status'] === 200 && str_contains($r['raw'], 'امتیاز فعلی شما') && str_contains($r['raw'], 'میانگین رأی مجریان'), "HTTP {$r['status']} len=" . strlen($r['raw']));

// به‌روزرسانی همان ردیف (نه رأی دوم) — پاک‌سازی پنجرهٔ ضد rating-bomb مثل بخش ۲
foreach (["chortke:rl:fw:rating_bomb:{$voterId}:social_task:{$adVote}", "chortke:rating_bomb:{$voterId}:social_task:{$adVote}", "rating_bomb:{$voterId}:social_task:{$adVote}"] as $k) {
    @exec('/home/z/services/redis-7.2.5/src/redis-cli -p 6379 DEL ' . escapeshellarg($k) . ' >/dev/null 2>&1');
}
$r = call('POST', "/social-tasks/{$execVote}/rate", ['stars' => 5], $voterWeb);
$voteRows = (int)$pdo->query("SELECT COUNT(*) FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adVote} AND user_id={$voterId} AND interaction_type='rating'")->fetchColumn();
$voteVal = (int)$pdo->query("SELECT value FROM interactions WHERE interactable_type='social_task' AND interactable_id={$adVote} AND user_id={$voterId} AND interaction_type='rating' LIMIT 1")->fetchColumn();
$check('⑥ وب: رأی دوباره = به‌روزرسانی همان ردیف (نه رأی دوم)', $r['status'] === 200 && $voteRows === 1 && $voteVal === 5, "rows={$voteRows} value={$voteVal} HTTP {$r['status']}");

$r = call('POST', "/social-tasks/{$execOpen}/rate", ['stars' => 5], $voterWeb);
$check('⑥ وب: رأی به اجرای در جریان → ۴۲۲ «پس از تأیید»', $r['status'] === 422 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'پس از تأیید'), "HTTP {$r['status']} " . substr($r['raw'], 0, 120));

$r = call('POST', "/social-tasks/{$execVote}/rate", ['stars' => 9], $voterWeb);
$check('⑥ وب: ستارهٔ نامعتبر (۹) → ۴۲۲ «امتیاز نامعتبر»', $r['status'] === 422 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'نامعتبر'), "HTTP {$r['status']} " . substr($r['raw'], 0, 120));

$r = call('POST', "/social-tasks/{$execVote}/rate", ['stars' => 5], $mkSession((int)$worker['id']));
$check('⑥ وب: رأی به اجرای دیگری (غیر مالک اجرا) → ۴۰۴ «یافت نشد»', $r['status'] === 404 && str_contains((string)json_encode($r['body'], JSON_UNESCAPED_UNICODE), 'یافت نشد'), "HTTP {$r['status']} " . substr($r['raw'], 0, 120));

$r = call('GET', "/social-tasks/{$execVote}/rate", null, $voterWeb);
$check('⑥ وب: GET مسیر رأی → ۳۰۲ به صفحهٔ اجرا (فرم داخل صفحه است)', $r['status'] === 301 || $r['status'] === 302, "HTTP {$r['status']}");

// ══ ⑦ SOCRATE-MOBILE: ستاره‌ها در سطح API اپ موبایل (FIX-SOCRATE-MOBILE-01) ══
// showAd غیرمالک (sanitize + my_rating) + showAd مالک + myAds — اعداد قطعی‌اند
// چون worker به adRated رأی ۵ ستاره داده (بخش ⑤) و adPlain بی‌رأی است.
// مسیرهای /social/* گیت social.read دارند (قرینهٔ توکن بیننده در بخش ⑤).
$mkSocToken = static function (string $slug, string $email) use (&$check): array {
    $r = call('POST', '/api/v1/auth/token', [
        'email' => $email, 'password' => 'E2eStr0ngPass!x9',
        'token_name' => "e2e-socguard-soc-{$slug}", 'scopes' => 'social.read',
    ]);
    $tok = (string)($r['body']['data']['token'] ?? '');
    $check("⑦ seed: توکن social.read {$slug}", $tok !== '', "HTTP {$r['status']}");
    return ['Authorization' => 'Bearer ' . $tok, 'X-Requested-With' => 'XMLHttpRequest'];
};
$workerSocAuth = $mkSocToken('worker', 'e2e-socguard-worker@test.local');
$advSocAuth = $mkSocToken('advertiser', 'e2e-socguard-advertiser@test.local');

$r = call('GET', '/api/v1/social/ads/' . $adRated, null, $workerSocAuth);
$d = $r['body']['data'] ?? [];
$check('⑦ API: showAd غیرمالک → avg_rating=5 + rating_count=1 + my_rating=5 (رأی بخش ⑤)', $r['status'] === 200 && (float)($d['avg_rating'] ?? -1) === 5.0 && (int)($d['rating_count'] ?? -1) === 1 && (int)($d['my_rating'] ?? -1) === 5, "HTTP {$r['status']} " . json_encode($d, JSON_UNESCAPED_UNICODE));
$check('⑦ API: showAd غیرمالک sanitize (گارد IDOR سالم) — بدون budget/فیلد مالکانه', $r['status'] === 200 && !array_key_exists('budget', $d) && !array_key_exists('total_budget', $d), json_encode(array_keys($d)));

$r = call('GET', '/api/v1/social/ads/' . $adPlain, null, $workerSocAuth);
$d = $r['body']['data'] ?? [];
$check('⑦ API: showAd کمپین بدون رأی → صفر صادقانه + my_rating=null (نه حذف کلید)', $r['status'] === 200 && (float)($d['avg_rating'] ?? -1) === 0.0 && (int)($d['rating_count'] ?? -1) === 0 && array_key_exists('my_rating', $d) && $d['my_rating'] === null, "HTTP {$r['status']} " . json_encode($d, JSON_UNESCAPED_UNICODE));

$r = call('GET', '/api/v1/social/ads/' . $adRated, null, $advSocAuth);
$d = $r['body']['data'] ?? [];
$check('⑦ API: showAd مالک → پاسخ کامل (budget حاضر) + avg_rating=5/rating_count=1 و بدون my_rating', $r['status'] === 200 && (float)($d['avg_rating'] ?? -1) === 5.0 && (int)($d['rating_count'] ?? -1) === 1 && !array_key_exists('my_rating', $d) && array_key_exists('budget', $d), "HTTP {$r['status']} avg=" . json_encode($d['avg_rating'] ?? null));

$r = call('GET', '/api/v1/social/ads', null, $advSocAuth);
$rows = is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [];
$byId = [];
foreach ($rows as $row) { $byId[(int)($row['id'] ?? 0)] = $row; }
$rr = $byId[$adRated] ?? null;
$pr = $byId[$adPlain] ?? null;
$check('⑦ API: myAds تبلیغ‌دهنده → کمپین دارای رأی avg=5/count=1 و کمپین بی‌رأی 0/0', $r['status'] === 200 && $rr !== null && (float)($rr['avg_rating'] ?? -1) === 5.0 && (int)($rr['rating_count'] ?? -1) === 1 && $pr !== null && (float)($pr['avg_rating'] ?? -1) === 0.0 && (int)($pr['rating_count'] ?? -1) === 0, "HTTP {$r['status']} rated=" . json_encode($rr['avg_rating'] ?? null, JSON_UNESCAPED_UNICODE) . " plain=" . json_encode($pr['avg_rating'] ?? null, JSON_UNESCAPED_UNICODE));

// ══ cleanup ═════════════════════════════════════════════════════════
$pdo->exec("DELETE FROM interactions WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'e2e-socguard-%@%')");
$pdo->exec("DELETE FROM social_task_executions WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-socguard-%')");
$pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-socguard-%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-socguard-%@%'");
$pdo->exec("DELETE FROM api_tokens WHERE name LIKE 'e2e-socguard-%'");
$pdo->exec("DELETE FROM user_sessions WHERE user_agent='e2e-socguard'");
$pdo->exec("INSERT INTO system_settings (`key`, `value`, `group`) VALUES ('captcha_enabled', '1', 'security') ON DUPLICATE KEY UPDATE `value`='1'");
$left = (int)$pdo->query("SELECT COUNT(*) FROM ads WHERE title LIKE 'e2e-socguard-%'")->fetchColumn()
    + (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE 'e2e-socguard-%@%'")->fetchColumn();
$check('cleanup: seedها پاک شدند', $left === 0, "left={$left}");

echo "\n══ socguard-live-e2e: {$pass} گذ، {$fail} شکست ══\n";
exit($fail > 0 ? 1 : 0);
