<?php

/**
 * verify_fix8b.php — راستی‌آزمایی فیکس‌های امنیتی Medium (راند 8-b)
 *
 *  M1 : VerificationService — گارد SSRF سخت (loopback/RFC1918/link-local/metadata/
 *       IPv6-local/...) + دنبال‌کردن دستی ریدایرکت با re-validation هر hop.
 *       تست مستقیمِ گارد با resolver تزریقی DNS — بدون هیچ درخواست شبکهٔ واقعی.
 *  M2 : CaptchaService — ورودی کلاینت‌کنترل «events» نرمال‌سازی/باند می‌شود؛
 *       ورودی آشغال = شکست موجه کپچا، هرگز TypeError → 500.
 *  M3 : BannerService — allowlist واقعی به‌جای placeholder (بررسی منطق گارد +
 *       سورس).
 *  M4 : EmailService — ضد log-injection (تک‌خط JSON + حذف CRLF/کنترل‌کاراکتر)
 *       و پردازش واقعی صف با درایور log (markAsSent بعد از لاگ، بدون silent-fail).
 *  M5 : AdminCustomTaskService::forceApproveSubmissionByAdmin — گارد وضعیت داخل
 *       تراکنش زیر SELECT ... FOR UPDATE؛ فراخوانی دوم = ردِ تمیز (دوبار-پرداخت
 *       بسته شد).
 *  M6 : InfluencerCommandService::rateInfluencer — گارد مالکیت/وضعیت/بازه/تکرار.
 *  M7 : views/admin/notifications/index.php — URL نسبی قابل استفاده، window.* وایر
 *       شده به data-click، حذفِ بدون-روت = toast شفاف (assert سورس/روت).
 *
 * اجرا:  php tools/verify_fix8b.php
 * همهٔ سناریوهای DB داخل تراکنشِ rollback-شده روی DB زنده‌اند — صفر ردپا.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');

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

// هر استثنای فرار = شکست سخت (exit 1) — نه هنگ نیمه‌کاره
set_exception_handler(function (\Throwable $e): void {
    fwrite(STDERR, "\n[UNCAUGHT] " . get_class($e) . ': ' . $e->getMessage() . "\n"
        . '  @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
});

$container = Container::getInstance();
$db        = $container->make(\Core\Database::class);

$pass = 0;
$fail = 0;

$check = function (bool $cond, string $label) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";
    } else {
        $fail++;
        echo "  FAIL  {$label}\n";
    }
};

/** رشتهٔ تصادفی یکتا برای ردیف‌های آزمایشی */
$uniq = fn(string $prefix = ''): string => $prefix . bin2hex(random_bytes(6));

echo "════════════════════════════════════════════════════════════\n";
echo " PART A — M1: VerificationService SSRF hard guard\n";
echo "════════════════════════════════════════════════════════════\n";

$verifyService = $container->make(\App\Services\VerificationService::class);

// resolver تزریقی: هیچ DNS/شبکهٔ واقعی صدا زده نمی‌شود؛ نام‌های شناخته‌شده نقشه دارند
$hostIpMap = [
    'public.example'    => ['93.184.216.34'],
    'mixed.example'     => ['93.184.216.34', '10.0.0.5'],   // یکی از نتایج خصوصی
    'rebind.example'    => ['10.0.0.5'],
    'v6public.example'  => ['2606:2800:220:1:248:1893:25c8:1946'],
    'v6private.example' => ['fd12::1'],
];
$verifyService->setDnsResolverForTesting(function (string $host) use ($hostIpMap): array {
    return $hostIpMap[strtolower($host)] ?? ['93.184.216.34'];
});

$guard = new ReflectionMethod($verifyService, 'isSafePublicHttpUrl');
$guard->setAccessible(true);
$isSafe = fn(string $url): bool => (bool) $guard->invoke($verifyService, $url);

// ── A1: همهٔ URLهای ممنوع باید fail-closed شوند ──
$blockedUrls = [
    // loopback IPv4
    'http://127.0.0.1/x',
    'http://127.8.8.8/',
    // RFC1918
    'http://10.1.2.3/',
    'http://172.16.0.5/',
    'http://172.31.255.254/',
    'http://192.168.1.1/',
    // metadata / link-local
    'http://169.254.169.254/latest/meta-data/',
    'http://169.254.170.2/v2/credentials/',
    // this-network / CGNAT / multicast / reserved
    'http://0.0.0.0/',
    'http://0.1.2.3/',
    'http://100.64.0.1/',
    'http://224.0.0.1/',
    'http://240.0.0.1/',
    // IPv6
    'http://[::1]/',
    'http://[::]/',
    'http://[fc00::1]/',
    'http://[fe80::1]/',
    'http://[ff02::1]/',
    // IPv4-mapped IPv6 دور زدنی نیست
    'http://[::ffff:10.0.0.1]/',
    'http://[::ffff:127.0.0.1]/',
    // نام‌های داخلی
    'http://localhost/',
    'http://foo.localhost/',
    'http://metadata.google.internal/computeMetadata/v1/',
    'http://instance-data/',
    'http://box.local/',
    // DNS که به IP خصوصی resolve می‌شود
    'http://rebind.example/',
    // چند-A-record: یکی خصوصی = کل host ممنوع
    'http://mixed.example/',
    // IPv6 خصوصی از DNS
    'http://v6private.example/',
    // bypass های کلاسیک
    'http://user@127.0.0.1/',
    'http://user:pass@10.0.0.9/',
    'http://127.0.0.1:8080/',
    'http://8.8.8.8:8080/',
    'https://example.com:8443/',
    'ftp://example.com/',
    'file:///etc/passwd',
    'gopher://127.0.0.1:70/',
    // کنترل‌کاراکتر در URL
    "http://example.com/\r\nX-Injected: 1",
    "http://exa\x00mple.com/",
];

foreach ($blockedUrls as $i => $badUrl) {
    $check(
        $isSafe($badUrl) === false,
        sprintf('A1.%02d blocked: %s', $i + 1, str_replace("\r\n", '\\r\\n', strlen($badUrl) > 60 ? substr($badUrl, 0, 57) . '...' : $badUrl))
    );
}

// ── A2: URLهای خارجی قانونی باید سالم بمانند (رفتار عمومی دست‌نخورده) ──
$allowedUrls = [
    'https://public.example/',
    'http://public.example/page?x=1',
    'https://v6public.example/',
    'http://8.8.8.8/',                    // IP literal عمومی — بدون DNS
    'http://93.184.216.34/',
    'https://public.example/a/b/c?token=abc&x=%20y',
];
foreach ($allowedUrls as $i => $goodUrl) {
    $check(
        $isSafe($goodUrl) === true,
        sprintf('A2.%02d allowed (legit external): %s', $i + 1, $goodUrl)
    );
}

// ── A3: ریدایرکت دستی — follow_location=0 + گارد هر hop + سقف ۳ hop (سورس) ──
$vsSrc = (string) file_get_contents(BASE_PATH . '/app/Services/VerificationService.php');
$fppc  = '';
if (preg_match('/private function fetchPublicProofContent.*?\n    \}/s', $vsSrc, $m) === 1) {
    $fppc = (string) $m[0];
}
$check($fppc !== '', 'A3.1 fetchPublicProofContent() extracted from source');
$check(
    preg_match("/'follow_location'\s*=>\s*0/", $fppc) === 1,
    "A3.2 redirect auto-follow disabled ('follow_location' => 0)"
);
$check(
    preg_match('/\$maxRedirects\s*=\s*3;/', $fppc) === 1,
    'A3.3 manual redirect cap = maxRedirects 3 hops'
);
$check(
    preg_match('/for \(\$hop = 0; \$hop <= \$maxRedirects; \$hop\+\+\)[\s\S]*?isSafePublicHttpUrl\(\$url\)/', $fppc) === 1,
    'A3.4 guard re-validates EVERY hop target before any network call'
);
$check(
    preg_match('/isSafePublicHttpUrl\(\$url\)[\s\S]*?file_get_contents\(\$url/', $fppc) === 1,
    'A3.5 guard runs BEFORE the actual fetch (fail-closed ordering)'
);
$check(
    preg_match('/isValidProofUrl.*?isSafePublicHttpUrl\(\$url\)/s', $vsSrc) === 1,
    'A3.6 proof-URL validation passes the same hard guard (old localhost allowlist removed)'
);
$check(
    preg_match("/'localhost'/", preg_match('/private function isValidProofUrl.*?\n    \}/s', $vsSrc, $mm) === 1 ? (string) $mm[0] : '') !== 1,
    'A3.7 localhost no longer present in the proof-URL allowlist itself'
);

// ── A4: absolutizeRedirectTarget — مسیر نسبی resolve می‌شود و کنترل‌کاراکتر رد ──
$abs = new ReflectionMethod($verifyService, 'absolutizeRedirectTarget');
$abs->setAccessible(true);
$check(
    $abs->invoke($verifyService, '/next?x=1', 'https://public.example/dir/page') === 'https://public.example/next?x=1',
    'A4.1 relative Location resolved against current URL (then re-guarded)'
);
$check(
    $abs->invoke($verifyService, 'photo.jpg', 'https://public.example/dir/page') === 'https://public.example/dir/photo.jpg',
    'A4.2 path-relative Location resolved against current directory'
);
$check(
    $abs->invoke($verifyService, "//public.example/abs", 'https://public.example/') === 'https://public.example/abs',
    'A4.3 scheme-relative Location absolutized (final URL still passes the guard)'
);
$check(
    $abs->invoke($verifyService, "/x\r\nSet-Cookie: 1", 'https://public.example/') === null,
    'A4.4 CRLF in Location header value rejected'
);
$check(
    $abs->invoke($verifyService, '', 'https://public.example/') === null,
    'A4.5 empty Location rejected'
);

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART B — M2: CaptchaService garbage «events» → graceful failure\n";
echo "════════════════════════════════════════════════════════════\n";

$captcha = $container->make(\App\Services\CaptchaService::class);

/** درخواست موقت با بدنهٔ کنترل‌شده — هم‌الگوی اپلیکیشن (Request::body) */
$app        = app();
$origReq    = $app->request;
$setRequest = function (array $body) use ($app): void {
    $req = new \Core\Request();
    $req->method = 'POST';
    $req->uri    = '/verify-captcha-test';
    $req->body   = $body; // parseBody() از snapshot عمومی $body استفاده می‌کند
    $app->request = $req;
};

$verifyBehavioral = new ReflectionMethod($captcha, 'verifyBehavioral');
$verifyBehavioral->setAccessible(true);

$normalize = new ReflectionMethod($captcha, 'normalizeBehavioralEvents');
$normalize->setAccessible(true);

try {
    // B1 — نرمال‌ساز: هر ورودی آشغالی خروجی امن می‌دهد، هرگز TypeError
    $garbageInputs = [
        'plain-string',                                   // رشتهٔ غیر JSON
        '{"time":[1,2]}',                                 // JSON ولی object نه array
        123, null, true, 1.5,                             // اسکالرهای خام
        [['time' => ['nested']], 'x', null, 42, ['time' => '5']], // عناصر آشغال
        ['time' => 1],                                    // array با کلیدهای رشته‌ای
    ];
    foreach ($garbageInputs as $i => $g) {
        $out = $normalize->invoke($captcha, $g);
        $okShape = is_array($out);
        if ($okShape) {
            foreach ($out as $ev) {
                $okShape = $okShape
                    && is_array($ev)
                    && is_string($ev['type'])
                    && is_float($ev['time'])
                    && is_float($ev['x'])
                    && is_float($ev['y']);
            }
        }
        $check($okShape, 'B1.' . ($i + 1) . ' normalizeBehavioralEvents(garbage#' . $i . ') → safe list shape, no TypeError');
    }

    // B2 — JSON-string معتبر decode می‌شود؛ سقف سخت ۵۰۰ رویداد
    $out = $normalize->invoke($captcha, '[{"type":"click","time":1,"x":2,"y":3}]');
    $check(is_array($out) && count($out) === 1 && $out[0]['time'] === 1.0, 'B2.1 JSON-string events decoded and normalized (time cast to float)');
    $out = $normalize->invoke($captcha, array_fill(0, 600, ['type' => 'click', 'time' => 1, 'x' => 0, 'y' => 0]));
    $check(count($out) === 500, 'B2.2 hard cap: 600 raw events → max 500 normalized (flood guard)');
    $out = $normalize->invoke($captcha, [['type' => str_repeat('t', 300), 'time' => 5, 'x' => 1, 'y' => 1]]);
    $check($out[0]['type'] !== '' && mb_strlen($out[0]['type']) <= 64, 'B2.3 oversized event type bounded to ≤64 chars');

    // B3 — مسیر زندهٔ verifyBehavioral: ورودی آشغال = false موجه (قبلاً TypeError → 500)
    //      حداقل ۵ عنصر خام تا از گارد count<5 قدیمی هم می‌گذشت و به محاسبهٔ
    //      $events[$i]['time'] - $events[$i-1]['time'] می‌رسید.
    $legacyCrashEvents = [
        ['time' => ['array-not-scalar']],   // قبلاً: array در تفریق → TypeError
        'bare-scalar',                       // قبلاً: رشته به‌عنوان آرایه
        null,
        12345,
        ['time' => 'not-numeric'],           // قبلاً: مقدار غیرعددی
        [['deeply' => 'nested']],
    ];
    $setRequest(['behavioral_score' => 80, 'events' => $legacyCrashEvents]);
    $check(
        $verifyBehavioral->invoke($captcha, 'tok.sig', 'state.sig') === false,
        'B3.1 legacy-crash events (≥5 raw, array time) → verifyBehavioral returns false gracefully (no TypeError/500)'
    );

    // B4 — events اسکالر/غیرآرایه‌ای از کلاینت → false موجه
    $setRequest(['behavioral_score' => 80, 'events' => 'absolute-garbage']);
    $check(
        $verifyBehavioral->invoke($captcha, 'tok.sig', 'state.sig') === false,
        'B4.1 scalar «events» input → graceful false (insufficient events), no TypeError'
    );

    // B5 — رویدادهای «سالم‌شکل» از تحلیل timing رد می‌شوند و به parse توکن می‌رسند —
    //      باز هم خروجی false موجه (توکن ساختگی) بدون هیچ استثنا.
    $validShapeEvents = [];
    $t = 0;
    for ($i = 0; $i < 6; $i++) {
        $validShapeEvents[] = ['type' => 'click', 'time' => $t, 'x' => $i * 17, 'y' => $i * 23];
        $t += 200;
    }
    $setRequest(['behavioral_score' => 80, 'events' => $validShapeEvents]);
    $check(
        $verifyBehavioral->invoke($captcha, 'garbage-payload.nonsense-signature', 'garbage.nonsense') === false,
        'B5.1 well-formed events flow through timing analysis → graceful false on bad token (path intact)'
    );

    // B6 — API عمومی verify() با ورودی آشغال — بدون استثنا
    $check($captcha->verify('', 'resp') === false, 'B6.1 verify("" , ...) → false (empty token)');
    $check($captcha->verify('no-dot-garbage', 'resp') === false, 'B6.2 verify(non-behavioral garbage) → false (session miss), no exception');
} finally {
    $app->request = $origReq; // بازگرداندن درخواست واقعی اپلیکیشن
}
$check($app->request === $origReq, 'B7 original application Request object restored (no test leakage)');

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART C — M3: BannerService real redirect allowlist (logic + source)\n";
echo "════════════════════════════════════════════════════════════\n";

// C1 — سورس: placeholderها حذف شده‌اند و گارد مبتنی بر config/host/ENV است
$bsSrc = (string) file_get_contents(BASE_PATH . '/app/Services/BannerService.php');
$vrMethod = '';
if (preg_match('/private function validateRedirectUrl.*?\n    \}/s', $bsSrc, $m) === 1) {
    $vrMethod = (string) $m[0];
}
$check($vrMethod !== '', 'C1.1 validateRedirectUrl() extracted');
$check(
    !str_contains($vrMethod, 'trusted-partner.com') && !str_contains($vrMethod, 'example.com'),
    'C1.2 placeholder domains (trusted-partner.com / example.com) removed from allowlist'
);
$check(
    str_contains($vrMethod, "config('app.url'") || str_contains($vrMethod, "config('app.url',"),
    'C1.3 allowlist built from configured site domain (config app.url)'
);
$check(
    str_contains($vrMethod, "header('host')") || str_contains($vrMethod, "app()->request->header"),
    'C1.4 current request host included in allowlist'
);
$check(
    str_contains($vrMethod, 'ALLOWED_REDIRECT_DOMAINS'),
    'C1.5 operator override hook (ENV ALLOWED_REDIRECT_DOMAINS) present, default empty'
);
$check(
    str_contains($vrMethod, "str_starts_with(\$url, '/')") && str_contains($vrMethod, "'//'"),
    'C1.6 relative internal paths allowed; protocol-relative «//» rejected'
);
$check(
    str_contains($vrMethod, "isset(\$parsed['user'])") && str_contains($vrMethod, 'javascript') === false,
    'C1.7 userinfo (@) bypass rejected (unknown scheme/javascript: fail-closed earlier)'
);

// C2 — منطق زندهٔ گارد با بازتاب متد (بدون شبکه؛ فقط رشته‌ها)
$banner = $container->make(\App\Services\BannerService::class);
$vr = new ReflectionMethod($banner, 'validateRedirectUrl');
$vr->setAccessible(true);
$isAllowedRedirect = fn(string $u): bool => (bool) $vr->invoke($banner, $u);

$check($isAllowedRedirect('/admin/dashboard') === true,  'C2.1 internal relative path allowed (same-origin)');
$check($isAllowedRedirect('/user/wallet?tab=irt') === true, 'C2.2 internal relative path with query allowed');
$check($isAllowedRedirect('//evil.example/x') === false, 'C2.3 protocol-relative //host rejected');
$check($isAllowedRedirect('javascript:alert(1)') === false, 'C2.4 javascript: scheme rejected');
$check($isAllowedRedirect('data:text/html;base64,PHNjcmlwdD4=') === false, 'C2.5 data: scheme rejected');
$check($isAllowedRedirect("https://good.site/\r\nSet-Cookie: x") === false, 'C2.6 CRLF injection rejected');
$check($isAllowedRedirect('https://user@internal.host/') === false, 'C2.7 userinfo bypass rejected');
$check($isAllowedRedirect('https://trusted-partner.com/camp') === false, 'C2.8 placeholder host now FAIL-CLOSED (was silently allowed)');

// host پیکربندی‌شدهٔ سایت (APP_URL=http://localhost در این محیط) مجاز است؛
// زیر-دامنه‌اش هم با قاعدهٔ endswith مجاز، ولی دامنهٔ ناشناخته رد می‌شود.
$appUrlHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
if ($appUrlHost !== '') {
    $check($isAllowedRedirect("https://{$appUrlHost}/anywhere") === true, "C2.9 configured site host ({$appUrlHost}) allowed");
    $check($isAllowedRedirect("https://sub.{$appUrlHost}/x") === true, "C2.10 subdomain of configured host allowed (endswith rule)");
}
$check($isAllowedRedirect('https://totally-unknown-domain-8b.test/x') === false, 'C2.11 unknown external host fail-closed');

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART D — M4: EmailService log-injection + processQueue(log driver)\n";
echo "════════════════════════════════════════════════════════════\n";

$email = $container->make(\App\Services\EmailService::class);
$mailLog = (string) storage_path('logs') . '/mail.log';

$logSnapshot = is_file($mailLog) ? (string) file_get_contents($mailLog) : null;

// درایور log برای مدت این بخش فعال می‌شود؛ در پایان restore (به smtp از .env)
$envRef = null;
$globalEnv = null;
$setLogDriver = function () use (&$globalEnv): void {
    global $env;
    $globalEnv = $env;
    $env['MAIL_DRIVER'] = 'log';
};
$restoreDriver = function () use (&$globalEnv): void {
    global $env;
    $env = $globalEnv; // مقدار .env (smtp) برمی‌گردد
};

try {
    $setLogDriver();

    // D1 — ارسال مستقیم با CRLF داخل مقادیر کنترل‌شده توسط کاربر
    $evilSubject = "برداشت شما\r\nBcc: victim@evil.test\r\nFrom: fake@spoof.test";
    $evilName    = "Ali\r\nX-Hacked: 1";
    $sent = $email->sendDirect('user@example.test', $evilName, $evilSubject, '<p>hi</p>');
    $check($sent === true, 'D1.1 sendDirect with MAIL_DRIVER=log returns true (mail.log written)');

    $appended = is_file($mailLog) ? (string) file_get_contents($mailLog) : '';
    $appended = ($logSnapshot !== null && str_starts_with($appended, $logSnapshot))
        ? substr($appended, strlen($logSnapshot))
        : $appended;
    $newLines = array_values(array_filter(explode("\n", $appended), fn($l) => $l !== ''));
    $check(count($newLines) === 1, 'D1.2 injected record produced EXACTLY ONE log line (no CRLF line-splitting)');
    $check(!str_contains($appended, "\r"), 'D1.3 appended chunk contains NO raw CR (carriage-return injection neutralized)');
    $lastLine = $newLines[0] ?? '';
    $decoded  = json_decode($lastLine, true);
    $check(is_array($decoded), 'D1.4 record is a single-line valid JSON (structured entry)');
    $check(
        is_array($decoded) && !str_contains((string)($decoded['subject'] ?? ''), "\n") && !str_contains((string)($decoded['subject'] ?? ''), "\r"),
        'D1.5 subject field inside JSON carries no raw CRLF'
    );
    $check(
        is_array($decoded) && str_contains((string)($decoded['subject'] ?? ''), 'Bcc: victim@evil.test'),
        'D1.6 injected header text is INERT inside the JSON string (escaped, single line — cannot forge a log line)'
    );
    $check(
        is_array($decoded) && str_contains((string)($decoded['to_name'] ?? ''), 'X-Hacked') && !str_contains((string)($decoded['to_name'] ?? ''), "\n"),
        'D1.7 to_name CRLF stripped/neutralized too'
    );

    // D2 — processQueue با درایور log: ردیف صف واقعاً markAsSent می‌شود (silent-fail حذف شد)
    $db->beginTransaction();
    try {
        $queueEmail = $uniq('q8b_') . '@example.test';
        // priority در اسکیمای زنده INT است (0..2؛ 1 = normal — هم‌نگاشت EmailDeliveryStore)
        $db->execute(
            "INSERT INTO email_queue (to_email, user_id, subject, body, status, attempts, priority, scheduled_at, created_at, updated_at)
             VALUES (?, NULL, ?, ?, 'pending', 0, 1, NOW(), NOW(), NOW())",
            [$queueEmail, 'صف ایمیل — تست 8-b', '<p>queued-body</p>']
        );
        $queueRowId = (int) $db->lastInsertId();

        $stats = $email->processQueue(10);
        $check(is_array($stats) && ($stats['sent'] ?? 0) >= 1, 'D2.1 processQueue() with log driver reports sent≥1 (was: silent SMTP fail)');
        $row = $db->fetch('SELECT status, attempts, last_error FROM email_queue WHERE id = ?', [$queueRowId]);
        $check($row !== null && $row->status === 'sent', 'D2.2 queued row marked sent after log-driver write (never stuck in pending/sending)');

        $appended2 = (string) file_get_contents($mailLog);
        $appended2 = ($logSnapshot !== null && str_starts_with($appended2, $logSnapshot))
            ? substr($appended2, strlen($logSnapshot))
            : $appended2;
        $lines2 = array_values(array_filter(explode("\n", $appended2), fn($l) => $l !== ''));
        $queueLineFound = false;
        foreach ($lines2 as $l) {
            $d = json_decode($l, true);
            if (is_array($d) && (($d['to'] ?? '') === $queueEmail)) {
                $queueLineFound = true;
                break;
            }
        }
        $check($queueLineFound, 'D2.3 queued email actually logged via log driver (single-line JSON record)');
    } finally {
        $db->rollback(); // ردیف صف و هر تغییر وضعیت دیگر — بدون ردپا
    }
} finally {
    $restoreDriver();
    // بازگرداندن mail.log به اندازهٔ snapshot (log فایل runtime است — صفر ردپا)
    if ($logSnapshot === null) {
        if (is_file($mailLog)) { @unlink($mailLog); }
    } elseif (is_file($mailLog) && file_get_contents($mailLog) !== $logSnapshot) {
        @file_put_contents($mailLog, $logSnapshot, LOCK_EX);
    }
}

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART E — M5: forceApprove TOCTOU (guard inside tx + FOR UPDATE)\n";
echo "════════════════════════════════════════════════════════════\n";

// E1 — سورس: ترتیب beginTransaction → findForUpdate → status-guard (بررسی قبل از
//      تراکنش حذف شده است)
$actsSrc = (string) file_get_contents(BASE_PATH . '/app/Services/CustomTask/AdminCustomTaskService.php');
$fa = '';
if (preg_match('/public function forceApproveSubmissionByAdmin.*?\n    \}/s', $actsSrc, $m) === 1) {
    $fa = (string) $m[0];
}
$check($fa !== '', 'E1.1 forceApproveSubmissionByAdmin() source extracted');
$posBegin  = strpos($fa, '$this->db->beginTransaction()');
$posLock   = strpos($fa, 'submission_findByIdForUpdate');
$posGuard  = strpos($fa, "in_array(\$sub->status");
$check($posBegin !== false && $posLock !== false && $posGuard !== false, 'E1.2 all three landmarks present');
$check($posBegin < $posLock && $posLock < $posGuard, 'E1.3 ordering: beginTransaction → SELECT..FOR UPDATE → status guard (TOCTOU closed)');
$check(
    !str_contains($fa, 'in_array($submission->status'),
    'E1.4 stale pre-transaction status guard is GONE (old TOCTOU decision point removed)'
);

$adminSvc = $container->make(\App\Services\CustomTask\AdminCustomTaskService::class);

// E2 — سناریوی زنده: تأیید موفق + فراخوانی دوم = ردِ تمیز (بدون پرداخت دوباره)
$db->beginTransaction();
try {
    $advertiserEmail = $uniq('adv8b_') . '@example.test';
    $workerEmail     = $uniq('wrk8b_') . '@example.test';
    $adminEmail      = $uniq('adm8b_') . '@example.test';
    $rc = fn(): string => 'R8B' . strtoupper(bin2hex(random_bytes(4)));

    $db->execute(
        "INSERT INTO users (full_name, email, username, password, role, status, referral_code, created_at)
         VALUES (?, ?, ?, 'x', 'user', 'active', ?, NOW())",
        ['Adv 8B', $advertiserEmail, $uniq('adv8b'), $rc()]
    );
    $advertiserId = (int) $db->lastInsertId();

    $db->execute(
        "INSERT INTO users (full_name, email, username, password, role, status, referral_code, created_at)
         VALUES (?, ?, ?, 'x', 'user', 'active', ?, NOW())",
        ['Worker 8B', $workerEmail, $uniq('wrk8b'), $rc()]
    );
    $workerId = (int) $db->lastInsertId();

    $db->execute(
        "INSERT INTO users (full_name, email, username, password, role, status, referral_code, created_at)
         VALUES (?, ?, ?, 'x', 'admin', 'active', ?, NOW())",
        ['Admin 8B', $adminEmail, $uniq('adm8b'), $rc()]
    );
    $adminId = (int) $db->lastInsertId();

    // کیف پول تبلیغ‌دهنده: بودجهٔ قفل‌شدهٔ escrow؛ کیف مجری: صفر
    $db->execute(
        "INSERT INTO wallets (user_id, balance_irt, balance_usdt, locked_irt, locked_usdt, is_frozen, created_at, updated_at)
         VALUES (?, 0, 0, 50000.00000000, 0, 0, NOW(), NOW())",
        [$advertiserId]
    );
    $db->execute(
        "INSERT INTO wallets (user_id, balance_irt, balance_usdt, locked_irt, locked_usdt, is_frozen, created_at, updated_at)
         VALUES (?, 0, 0, 0, 0, 0, NOW(), NOW())",
        [$workerId]
    );

    // تسک سفارشی (کارمزد صفر → شاخهٔ consumeHeldBudget skip می‌شود)
    $db->execute(
        "INSERT INTO ads (user_id, title, type, task_type, price_per_task, total_budget, remaining_budget,
                          budget, total_count, remaining_count, pending_count, completed_count,
                          currency, site_commission_percent, status, is_active, created_at, updated_at)
         VALUES (?, 'تسک تست 8-b', 'custom_task', 'custom_task', 50000, 100000, 100000,
                 100000, 10, 10, 1, 0,
                 'irt', 0, 'active', 1, NOW(), NOW())",
        [$advertiserId]
    );
    $taskId = (int) $db->lastInsertId();

    // escrow بودجهٔ تسک
    $db->execute(
        "INSERT INTO escrow_transactions (order_id, order_type, buyer_id, seller_id, amount, currency,
                                          status, held_at, created_at, updated_at)
         VALUES (?, 'custom_task_budget', ?, ?, 50000, 'irt', 'in_escrow', NOW(), NOW(), NOW())",
        [$taskId, $advertiserId, $workerId]
    );
    $escrowId = (int) $db->lastInsertId();

    // ارسالِ در انتظار تأیید اجباری
    $db->execute(
        "INSERT INTO custom_task_submissions (task_id, worker_id, user_id, status, reward_amount, reward_currency,
                                              reward_paid, submitted_at, created_at, updated_at)
         VALUES (?, ?, ?, 'submitted', 50000, 'irt', 0, NOW(), NOW(), NOW())",
        [$taskId, $workerId, $workerId]
    );
    $submissionId = (int) $db->lastInsertId();

    // ── E2.1 تأیید اجباری موفق (مسیر واقعی: escrow → کیف مجری) ──
    $res1 = $adminSvc->forceApproveSubmissionByAdmin($submissionId, $adminId);
    $check(($res1['ok'] ?? false) === true, 'E2.1 first forceApprove succeeds (ok=true): ' . (string)($res1['message'] ?? ''));

    $subRow = $db->fetch('SELECT status, reward_paid, reviewed_by FROM custom_task_submissions WHERE id = ?', [$submissionId]);
    $check($subRow !== null && $subRow->status === 'approved' && (int) $subRow->reward_paid === 1, 'E2.2 submission approved + reward_paid=1');

    $workerBal = (string) $db->fetchColumn('SELECT balance_irt FROM wallets WHERE user_id = ?', [$workerId]);
    $check(bccomp($workerBal, '50000', 8) === 0, "E2.3 worker wallet credited exactly once (balance={$workerBal})");

    $advWallet = $db->fetch('SELECT balance_irt, locked_irt FROM wallets WHERE user_id = ?', [$advertiserId]);
    $check($advWallet !== null && bccomp((string) $advWallet->locked_irt, '0', 8) === 0, 'E2.4 advertiser locked budget consumed exactly once (locked=0)');

    $escrowRow = $db->fetch('SELECT status, amount FROM escrow_transactions WHERE id = ?', [$escrowId]);
    $check($escrowRow !== null && $escrowRow->status === 'released', 'E2.5 escrow released after single settlement');

    // ── E2.6 فراخوانی دوم = گارد وضعیت زیر قفل → رد تمیز، بدون پرداخت دوباره ──
    $res2 = $adminSvc->forceApproveSubmissionByAdmin($submissionId, $adminId);
    $check(
        ($res2['ok'] ?? true) === false && ($res2['message'] ?? '') === 'وضعیت نامعتبر.',
        'E2.6 second forceApprove FAILS CLEANLY (ok=false, «وضعیت نامعتبر.»)'
    );
    $workerBal2 = (string) $db->fetchColumn('SELECT balance_irt FROM wallets WHERE user_id = ?', [$workerId]);
    $check(bccomp($workerBal2, '50000', 8) === 0, "E2.7 NO double-pay: worker balance still {$workerBal2} (not 100000)");
    $advLocked2 = (string) $db->fetchColumn('SELECT locked_irt FROM wallets WHERE user_id = ?', [$advertiserId]);
    $check(bccomp($advLocked2, '0', 8) === 0, 'E2.8 no extra escrow consumption on second call');

    // ── E2.9 submissionِ از قبل تأییدشده (باگ قدیمی TOCTOU: خوانش stale) ──
    $db->execute(
        "INSERT INTO custom_task_submissions (task_id, worker_id, user_id, status, reward_amount, reward_currency,
                                              reward_paid, reward_transaction_id, submitted_at, created_at, updated_at)
         VALUES (?, ?, ?, 'approved', 50000, 'irt', 1, 'escrow_partial_release_legacy', NOW(), NOW(), NOW())",
        [$taskId, $workerId, $workerId]
    );
    $approvedSubId = (int) $db->lastInsertId();
    $workerBalBefore = (string) $db->fetchColumn('SELECT balance_irt FROM wallets WHERE user_id = ?', [$workerId]);
    $res3 = $adminSvc->forceApproveSubmissionByAdmin($approvedSubId, $adminId);
    $check(
        ($res3['ok'] ?? true) === false && ($res3['message'] ?? '') === 'وضعیت نامعتبر.',
        'E2.9 re-approve of an already-approved submission rejected under the row lock'
    );
    $workerBalAfter = (string) $db->fetchColumn('SELECT balance_irt FROM wallets WHERE user_id = ?', [$workerId]);
    $check(bccomp($workerBalBefore, $workerBalAfter, 8) === 0, 'E2.10 already-paid submission untouched (no second payout)');
} finally {
    $db->rollback(); // همهٔ seed/پرداخت‌ها — صفر ردپا
}
$check(
    (int) $db->fetchColumn('SELECT COUNT(*) FROM custom_task_submissions WHERE id = ?', [$submissionId ?? 0]) === 0,
    'E3 rollback left zero residue (seeded submissions/users/wallets/escrow gone)'
);

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART F — M6: rateInfluencer ownership/status/bounds/duplicate guards\n";
echo "════════════════════════════════════════════════════════════\n";

$influencerSvc = $container->make(\App\Services\Influencer\InfluencerCommandService::class);

$db->beginTransaction();
try {
    $buyerEmail    = $uniq('buy8b_') . '@example.test';
    $strangerEmail = $uniq('str8b_') . '@example.test';
    $rc = fn(): string => 'R8B' . strtoupper(bin2hex(random_bytes(4)));

    $db->execute(
        "INSERT INTO users (full_name, email, username, password, role, status, referral_code, created_at)
         VALUES (?, ?, ?, 'x', 'user', 'active', ?, NOW())",
        ['Buyer 8B', $buyerEmail, $uniq('buy8b'), $rc()]
    );
    $buyerId = (int) $db->lastInsertId();

    $db->execute(
        "INSERT INTO users (full_name, email, username, password, role, status, referral_code, created_at)
         VALUES (?, ?, ?, 'x', 'user', 'active', ?, NOW())",
        ['Stranger 8B', $strangerEmail, $uniq('str8b'), $rc()]
    );
    $strangerId = (int) $db->lastInsertId();

    $db->execute(
        "INSERT INTO story_orders (customer_id, influencer_id, influencer_user_id, price, currency, status, created_at, updated_at)
         VALUES (?, 0, 0, 100000, 'irt', 'completed', NOW(), NOW())",
        [$buyerId]
    );
    $orderId = (int) $db->lastInsertId();

    // F1 — غریبه (غیر خریدار) رد می‌شود
    $r = $influencerSvc->rateInfluencer($strangerId, $orderId, 5);
    $check(
        ($r['success'] ?? true) === false && ($r['message'] ?? '') === 'فقط خریدار سفارش می‌تواند به آن امتیاز بدهد',
        'F1 non-owner (stranger) rejected with pinned ownership message'
    );

    // F2 — سفارشِ در وضعیت غیرقابل امتیاز رد می‌شود
    $db->execute("UPDATE story_orders SET status = 'pending' WHERE id = ?", [$orderId]);
    $r = $influencerSvc->rateInfluencer($buyerId, $orderId, 5);
    $check(
        ($r['success'] ?? true) === false && ($r['message'] ?? '') === 'امتیاز دادن فقط پس از تکمیل سفارش مجاز است',
        'F2 non-completed order (pending) rejected with pinned status message'
    );
    $db->execute("UPDATE story_orders SET status = 'refunded' WHERE id = ?", [$orderId]);
    $r = $influencerSvc->rateInfluencer($buyerId, $orderId, 5);
    $check(($r['success'] ?? true) === false, 'F2b refunded order rejected too (rating only after completion)');

    // F3 — بازهٔ امتیاز ۱..۵ — خارج از بازه رد می‌شود (clamp بی‌صدا حذف شد)
    $db->execute("UPDATE story_orders SET status = 'completed' WHERE id = ?", [$orderId]);
    $r = $influencerSvc->rateInfluencer($buyerId, $orderId, 0);
    $check(
        ($r['success'] ?? true) === false && ($r['message'] ?? '') === 'امتیاز باید بین ۱ تا ۵ ستاره باشد',
        'F3 stars=0 rejected (bounds guard)'
    );
    $r = $influencerSvc->rateInfluencer($buyerId, $orderId, 6);
    $check(
        ($r['success'] ?? true) === false && ($r['message'] ?? '') === 'امتیاز باید بین ۱ تا ۵ ستاره باشد',
        'F3b stars=6 rejected (bounds guard)'
    );

    // F4 — سفارش ناموجود
    $r = $influencerSvc->rateInfluencer($buyerId, 987654321, 5);
    $check(($r['success'] ?? true) === false && ($r['message'] ?? '') === 'سفارش یافت نشد', 'F4 nonexistent order rejected');

    // F5 — خریدارِ قانونی: یک بار ثبت موفق
    $r = $influencerSvc->rateInfluencer($buyerId, $orderId, 4, 'عالی بود');
    $check(($r['success'] ?? false) === true, 'F5 legit buyer rates once (success=true): ' . (string)($r['message'] ?? ''));
    $rating = $db->fetch(
        "SELECT value, interaction_type FROM interactions
         WHERE user_id = ? AND interactable_type = 'story_order' AND interactable_id = ? AND interaction_type = 'rating'",
        [$buyerId, $orderId]
    );
    $check($rating !== null && (int) $rating->value === 4, 'F5b rating row persisted (value=4)');

    // F6 — امتیاز تکراری برای همان سفارش رد می‌شود
    $r = $influencerSvc->rateInfluencer($buyerId, $orderId, 5);
    $check(
        ($r['success'] ?? true) === false && ($r['message'] ?? '') === 'این سفارش قبلاً امتیاز گرفته است',
        'F6 duplicate rating rejected (one rating per order)'
    );
    $cnt = (int) $db->fetchColumn(
        "SELECT COUNT(*) FROM interactions
         WHERE user_id = ? AND interactable_type = 'story_order' AND interactable_id = ? AND interaction_type = 'rating'",
        [$buyerId, $orderId]
    );
    $check($cnt === 1, "F6b exactly one rating row exists (count={$cnt}) — value NOT overwritten");
} finally {
    $db->rollback();
}
$check(
    (int) $db->fetchColumn('SELECT COUNT(*) FROM interactions WHERE interactable_type = ? AND interactable_id = ?', ['story_order', $orderId ?? 0]) === 0,
    'F7 rollback left zero residue (test rating rows gone)'
);

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART G — M7: admin notifications view (relative URLs + wiring + delete)\n";
echo "════════════════════════════════════════════════════════════\n";

$viewSrc  = (string) file_get_contents(BASE_PATH . '/views/admin/notifications/index.php');
$routesAdm = (string) file_get_contents(BASE_PATH . '/routes/admin.php');
$adminNotifCtrl = (string) file_get_contents(BASE_PATH . '/app/Controllers/Admin/NotificationController.php');

// G1 — sanitize_url دیگر تنها مسیر نیست: URL نسبی → url() escape شده
$check(
    preg_match("/\\\$notifLinkTrim\[0\] === '\/'/", $viewSrc) === 1,
    'G1.1 relative internal URLs now detected and kept usable (no more «#» for internal links)'
);
$check(
    str_contains($viewSrc, 'e(url($notifLinkTrim))'),
    'G1.2 relative URL rendered through url() + e() (escaped, same-origin)'
);
$check(
    str_contains($viewSrc, "sanitize_url(\$notifLinkTrim)") || str_contains($viewSrc, 'sanitize_url'),
    'G1.3 absolute URLs still pass through sanitize_url (http/https only)'
);
$check(
    preg_match("/str_starts_with\(\\\$notifLinkTrim, '\/\/'\)/", $viewSrc) === 1,
    'G1.4 protocol-relative «//» not treated as internal relative URL'
);

// G2 — توابع اکشن روی window وایر شده‌اند (inlineactions فقط window.* را resolve می‌کند)
$check(
    preg_match('/window\.markAsRead\s*=\s*function/', $viewSrc) === 1,
    'G2.1 window.markAsRead exposed (data-click="markAsRead" now resolves — was IIFE-dead)'
);
$check(
    preg_match('/window\.deleteNotification\s*=\s*function/', $viewSrc) === 1,
    'G2.2 window.deleteNotification exposed (data-click="deleteNotification" now resolves)'
);
$check(
    str_contains($viewSrc, '/mark-read/'),
    'G2.3 markAsRead posts to the REAL route /admin/notifications/mark-read/{id}'
);
$check(
    preg_match("#post\('/admin/notifications/mark-read/\{id\}'#", $routesAdm) === 1,
    'G2.4 routes/admin.php really registers POST mark-read/{id} → NotificationController::markAsRead'
);
$check(
    !preg_match("#/admin/notifications/delete#", $routesAdm) && !preg_match("/function delete\(/", $adminNotifCtrl),
    'G2.5 confirmed: NO server-side delete route/method for notifications (matches the in-view decision)'
);

// G3 — حذفِ بدون بک‌اند = toast شفاف «پیاده‌سازی نشده» به‌جای POST مرده
$check(
    str_contains($viewSrc, 'پیاده‌سازی نشده'),
    'G3.1 delete button shows graceful «not implemented» toast instead of a dead POST'
);
$check(
    !preg_match("#NOTIF_BASE\s*\+\s*'/delete/'#", $viewSrc),
    'G3.2 no dead POST to nonexistent /admin/notifications/delete/{id}'
);
$check(
    preg_match("/data-click=\"deleteNotification\"/", $viewSrc) === 1 && preg_match("/data-click=\"markAsRead\"/", $viewSrc) === 1,
    'G3.3 view still declares data-click handlers matching the exposed window functions'
);
$check(
    str_contains($viewSrc, 'notifications.js') && str_contains($viewSrc, '$adminNotifJs'),
    'G3.4 inline wiring script loads AFTER notifications.js (window overrides land last)'
);

echo "\n────────────────────────────────────────────────────────────\n";
echo " RESULT: {$pass} passed, {$fail} failed\n";
echo "────────────────────────────────────────────────────────────\n";
exit($fail === 0 ? 0 : 1);
