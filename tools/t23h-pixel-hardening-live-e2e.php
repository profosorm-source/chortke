<?php

/**
 * 🛡️ FIX-T23H (بچ T23H — سخت‌سازی پیکسل اثبات فرود؛ گزینهٔ ۲ کارفرما) —
 * E2E زنده روی سرور dev (HTTP واقعی) + DB واقعی:
 *
 *   A) مسیر سالم مرورگر: go با UA کروم (مهر کلیک + شواهد click_ip/UA در DB) →
 *      پیکسل پس از ~۱.۳ ثانیه با همان UA + Referer هم‌مقصد ⇒ verified؛
 *      landing_verified_at/landing_proof_channel در DB + مصرف توکن.
 *   B) جعل UA: کلیک با کروم، پیکسل با فایرفاکس ⇒ client_mismatch (بدون مهر فرود).
 *   C) پیکسل با UA غیرمرورگری (curl) ⇒ non_browser_client.
 *   D) بازپخش فوری اسکریپتی (بدون تاخیر) ⇒ too_fast.
 *   E) کلیکِ بدون UA (اسکریپت) ⇒ اثبات فرود ناممکن (client_mismatch) —
 *      پیکسلِ حتی با UA مرورگریِ درست.
 *   F) ردیف legacy (مهر قبل از بچ، click_user_agent=NULL) ⇒ fail-open + verified.
 *   G) ناهنجاری IP (click_ip ≠ IP پیکسل) ⇒ فقط سیگنال — همچنان verified.
 *   H) ردیف تست تبلیغ‌دهنده: UA غیرمرورگری رد؛ UA مرورگری + Referer ⇒ دریافت.
 *   + پیکسل همیشه GIF 42 بایتی برمی‌گرداند (صفحهٔ تبلیغ‌دهنده هرگز نمی‌شکند).
 *
 * اجرا: php tools/t23h-pixel-hardening-live-e2e.php   (سرور dev روی 8090؛
 * seedها pre-clean و post-clean می‌شوند)
 */
declare(strict_types=1);

require __DIR__ . '/../bootstrap/testing.php';

use App\Models\Ads;
use App\Services\SeoLandingProofService;

$e2eDb = getenv('CHORTKE_E2E_DB') ?: 'chortk';
$e2eUser = getenv('CHORTKE_E2E_DB_USER') ?: 'root';
$e2ePass = getenv('CHORTKE_E2E_DB_PASS') !== false ? (string)getenv('CHORTKE_E2E_DB_PASS') : '';
$pdo = new PDO("mysql:host=127.0.0.1;dbname={$e2eDb}", $e2eUser, $e2ePass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "OK  {$name}\n"; }
    else { $fail++; echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

const UA_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const UA_FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:132.0) Gecko/20100101 Firefox/132.0';
const LANDING = 'https://target.example/landing';

/** درخواست HTTP خام به سرور dev؛ خروجی: [status, headers, body, size] */
function req(string $method, string $path, ?string $ua = null, ?string $referer = null): array
{
    $ch = curl_init('http://127.0.0.1:8090' . $path);
    $headers = '';
    $body = '';
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADER => false,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            $headers .= $line;
            return strlen($line);
        },
    ]);
    if ($ua !== null) {
        curl_setopt($ch, CURLOPT_USERAGENT, $ua);
    }
    if ($referer !== null) {
        curl_setopt($ch, CURLOPT_REFERER, $referer);
    }
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $headers, 'body' => $body, 'size' => strlen($body)];
}

/** درخواست go (مهمان — الگوی go_url موبایل) — مهر کلیک با UA/IP همین درخواست */
function go(int $execId, string $token, ?string $ua): array
{
    return req('GET', "/seo/{$execId}/go/{$token}", $ua, null);
}

/** درخواست پیکسل — همیشه باید 200 + GIF 42 بایت باشد */
function pixel(string $token, ?string $ua, ?string $referer): array
{
    return req('GET', '/seo/px/' . $token, $ua, $referer);
}

// ─── pre-clean (idempotent) ─────────────────────────────────────────
$pdo->exec("DELETE FROM seo_executions WHERE target_keyword = 'e2e-t23h'");
$pdo->exec("DELETE FROM seo_landing_proof_tests WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-t23h-%')");
$pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-t23h-%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-t23h-%@%'");

try {
    // ─── seed ───────────────────────────────────────────────────────
    $pdo->prepare("INSERT INTO users (email, username, password, role, status, created_at) VALUES ('e2e-t23h-advertiser@test', 'e2e_t23h_adv', '\$2y\$10\$x', 'user', 'active', NOW())")->execute();
    $advId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO users (email, username, password, role, status, created_at) VALUES ('e2e-t23h-worker@test', 'e2e_t23h_wrk', '\$2y\$10\$x', 'user', 'active', NOW())")->execute();
    $workerId = (int)$pdo->lastInsertId();
    $check('seed: دو کاربر (تبلیغ‌دهنده + مجری)', $advId > 0 && $workerId > 0, "adv={$advId} worker={$workerId}");

    $pdo->prepare("INSERT INTO ads (user_id, title, type, status, is_active, currency, site_url, target_url, link, keyword, budget, min_payout, max_payout, total_budget, remaining_budget, target_duration, seo_landing_proof_mode, seo_postback_secret, created_at)
                   VALUES (?, 'e2e-t23h-pixel-ad', 'seo', 'active', 1, 'irt', ?, ?, ?, 'e2e', 100000, 1000, 5000, 100000, 100000, 60, 'pixel', NULL, NOW())")
        ->execute([$advId, LANDING, LANDING, LANDING]);
    $adId = (int)$pdo->lastInsertId();
    $check('seed: آگهی سئو با حالت pixel', $adId > 0, "ad={$adId}");

    /** اجرای started با توکن زنده؛ $stampedAgoSeconds=null یعنی مهرنشده */
    $mkExec = static function (int $uid, ?int $stampedAgoSeconds = null) use ($pdo, $adId): array {
        $tok = bin2hex(random_bytes(24));
        $stampSql = $stampedAgoSeconds === null ? 'NULL' : ("DATE_SUB(NOW(), INTERVAL {$stampedAgoSeconds} SECOND)");
        $pdo->prepare("INSERT INTO seo_executions (ad_id, user_id, status, ip_address, target_keyword, started_at, click_token, click_token_expires_at, click_counted_at, created_at)
                       VALUES (?, ?, 'started', '127.0.0.1', 'e2e-t23h', NOW(), ?, DATE_ADD(NOW(), INTERVAL 900 SECOND), {$stampSql}, NOW())")
            ->execute([$adId, $uid, $tok]);
        return [(int)$pdo->lastInsertId(), $tok];
    };

    /** وضعیت فرود از DB: [landing_verified_at, click_token, click_ip, click_user_agent] */
    $execState = static function (int $id): array {
        global $pdo;
        $row = $pdo->query("SELECT landing_verified_at, landing_proof_channel, click_token, click_ip, click_user_agent FROM seo_executions WHERE id={$id}")->fetch(PDO::FETCH_ASSOC);
        return $row === false ? [] : $row;
    };

    // ══ A) مسیر سالم مرورگر — verified ═════════════════════════════
    [$execA, $tokA] = $mkExec($workerId);
    $g = go($execA, $tokA, UA_CHROME);
    $check('A: go با UA کروم → 302', $g['status'] === 302, "HTTP {$g['status']}");
    $st = $execState($execA);
    $check('A: مهر کلیک + شواهد در DB (click_ip + click_user_agent)', $st['click_ip'] === '127.0.0.1' && $st['click_user_agent'] === UA_CHROME, json_encode($st, JSON_UNESCAPED_SLASHES));
    usleep(1300000); // ≥ PIXEL_MIN_INTERVAL_SECONDS — مسیر واقعی مرورگر
    $p = pixel($tokA, UA_CHROME, LANDING);
    $check('A: پیکسل → 200 + GIF 42 بایت', $p['status'] === 200 && $p['size'] === 42, "HTTP {$p['status']} size={$p['size']}");
    $st = $execState($execA);
    $check('A: فرود تأیید شد (landing_verified_at + channel=pixel + توکن مصرف)', $st['landing_verified_at'] !== null && $st['landing_proof_channel'] === 'pixel' && $st['click_token'] === null, json_encode($st));

    // ══ B) جعل UA — کلیک با کروم، پیکسل با فایرفاکس ════════════════
    [$execB, $tokB] = $mkExec($workerId);
    go($execB, $tokB, UA_CHROME);
    usleep(1300000);
    $p = pixel($tokB, UA_FIREFOX, LANDING);
    $check('B: پیکسل با UA دیگر → GIF (خطای نامرئی)', $p['status'] === 200 && $p['size'] === 42, "HTTP {$p['status']}");
    $st = $execState($execB);
    $check('B: client_mismatch — بدون مهر فرود، توکن زنده ماند', $st['landing_verified_at'] === null && $st['click_token'] !== null, json_encode($st));

    // ══ C) پیکسل با UA غیرمرورگری ══════════════════════════════════
    [$execC, $tokC] = $mkExec($workerId);
    go($execC, $tokC, UA_CHROME);
    usleep(1300000);
    $p = pixel($tokC, 'curl/8.9.1', LANDING);
    $check('C: پیکسل با curl/8.9.1 → GIF', $p['status'] === 200 && $p['size'] === 42, "HTTP {$p['status']}");
    $st = $execState($execC);
    $check('C: non_browser_client — بدون مهر فرود', $st['landing_verified_at'] === null && $st['click_token'] !== null, json_encode($st));

    // ══ D) بازپخش فوری — بدون تاخیر انسانی ═════════════════════════
    [$execD, $tokD] = $mkExec($workerId);
    go($execD, $tokD, UA_CHROME);
    $p = pixel($tokD, UA_CHROME, LANDING); // فوراً — زیر ۱ ثانیه
    $check('D: پیکسل فوری → GIF', $p['status'] === 200 && $p['size'] === 42, "HTTP {$p['status']}");
    $st = $execState($execD);
    $check('D: too_fast — بازپخش اسکریپتی بسته شد', $st['landing_verified_at'] === null && $st['click_token'] !== null, json_encode($st));

    // ══ E) کلیکِ بدون UA (اسکریپت) — اثبات فرود ناممکن ═════════════
    [$execE, $tokE] = $mkExec($workerId);
    go($execE, $tokE, null); // بدون هدر UA
    $st = $execState($execE);
    $check('E: کلیک بدون UA ⇒ click_user_agent رشتهٔ خالی', ($st['click_user_agent'] ?? 'X') === '', var_export($st['click_user_agent'], true));
    usleep(1300000);
    pixel($tokE, UA_CHROME, LANDING);
    $st = $execState($execE);
    $check('E: پیکسل (حتی با UA مرورگری) رد — client_mismatch', $st['landing_verified_at'] === null && $st['click_token'] !== null, json_encode($st));

    // ══ F) ردیف legacy (مهرِ قبل از بچ، شواهد NULL) — fail-open ═════
    [$execF, $tokF] = $mkExec($workerId, 5); // مهر ۵ ثانیه پیش — بدون go/شواهد
    usleep(200000);
    pixel($tokF, UA_CHROME, LANDING);
    $st = $execState($execF);
    $check('F: legacy با شواهد NULL ⇒ fail-open + verified', $st['landing_verified_at'] !== null && $st['click_token'] === null, json_encode($st));

    // ══ G) ناهنجاری IP — فقط سیگنال، رد نمی‌کند ════════════════════
    [$execG, $tokG] = $mkExec($workerId);
    go($execG, $tokG, UA_CHROME);
    $pdo->exec("UPDATE seo_executions SET click_ip = '9.9.9.9' WHERE id = {$execG}");
    usleep(1300000);
    pixel($tokG, UA_CHROME, LANDING);
    $st = $execState($execG);
    $check('G: click_ip≠IP پیکسل ⇒ همچنان verified (لاگ-only)', $st['landing_verified_at'] !== null && $st['click_token'] === null, json_encode($st));

    // ══ H) ردیف تست تبلیغ‌دهنده ════════════════════════════════════
    // نکتهٔ ستون: seo_landing_proof_tests.expires_at از نوع DATETIME است (بدون
    // تبدیل خودکار timezone بین سشن‌ها) — پس از «زمان اپ» (Asia/Tehran) به‌صورت
    // literal درج می‌شود تا مقایسهٔ expires_at > NOW() در سشن تهران درست باشد
    // (درج با NOW() سشن UTC همین سناریو را به‌درستی شکست می‌داد — درس E2E).
    $testTok = bin2hex(random_bytes(24));
    $testExpires = date('Y-m-d H:i:s', time() + 600); // زمان اپ = timezone سشن سرور dev
    $pdo->prepare("INSERT INTO seo_landing_proof_tests (ad_id, token, created_at, expires_at) VALUES (?, ?, NOW(), ?)")->execute([$adId, $testTok, $testExpires]);
    pixel($testTok, 'Wget/1.21.4', LANDING);
    $recv = (int)$pdo->query("SELECT COUNT(*) FROM seo_landing_proof_tests WHERE token = '{$testTok}' AND received_at IS NOT NULL")->fetchColumn();
    $check('H: تست با UA غیرمرورگری رد شد', $recv === 0, "received={$recv}");
    pixel($testTok, UA_CHROME, LANDING);
    $recv = (int)$pdo->query("SELECT COUNT(*) FROM seo_landing_proof_tests WHERE token = '{$testTok}' AND received_at IS NOT NULL")->fetchColumn();
    $check('H: تست با UA مرورگری + Referer ⇒ دریافت شد', $recv === 1, "received={$recv}");

    // ══ رگرسیون: ثابت‌های قرارداد ══════════════════════════════════
    $check('رگرسیون: PIXEL_MIN_INTERVAL_SECONDS = 1', SeoLandingProofService::PIXEL_MIN_INTERVAL_SECONDS === 1);
    $check('رگرسیون: پارامتر ckp تغییری نکرده', SeoLandingProofService::URL_PARAM === 'ckp');
} finally {
    // ─── post-clean (همیشه — حتی پس از شکست) ──────────────────────
    $pdo->exec("DELETE FROM seo_executions WHERE target_keyword = 'e2e-t23h'");
    $pdo->exec("DELETE FROM seo_landing_proof_tests WHERE ad_id IN (SELECT id FROM ads WHERE title LIKE 'e2e-t23h-%')");
    $pdo->exec("DELETE FROM ads WHERE title LIKE 'e2e-t23h-%'");
    $pdo->exec("DELETE FROM users WHERE email LIKE 'e2e-t23h-%@%'");
    $left = (int)$pdo->query("SELECT COUNT(*) FROM seo_executions WHERE target_keyword = 'e2e-t23h'")->fetchColumn();
    echo $left === 0 ? "cleanup: seed ها پاک شدند\n" : "cleanup-WARN: {$left} ردیف مانده\n";
}

echo "\n{$pass} PASS / {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
