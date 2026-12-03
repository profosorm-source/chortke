<?php

declare(strict_types=1);

/**
 * 📱 FIX-MOBCTR — تست زندهٔ بچ ۲ (قرارداد API موبایل) روی سرور dev واقعی
 * (127.0.0.1:8090) + DB واقعی chortk + آپلود multipart واقعی (is_uploaded_file
 * فقط از HTTP واقعی پاس می‌شود — همان دلیل انتخاب این مسیر به‌جای bootstrap).
 *
 * سناریوها (یافته‌های A3-N3 + A1-N15 + A1-N8 + A3-N7):
 *   ۰۱ (A3-N3)  لیست tasks: proof_type + proof_description در هر ردیف
 *   ۰۲ (A3-N7)  meta صفحه‌بندی tasks (total/last_page/from/to) با per_page=3
 *   ۰۳ (A3-N3)  start: پاسخ proof_type + proof_description دارد
 *   ۰۴ (A1-N15) تسک text با «فقط note» بدون هیچ URL ⇒ 200 (قبلاً بن‌بست قراردادی)
 *   ۰۵ (A1-N15) note کوتاه (<10) ⇒ 422 با پیام اسکیما؛ URL لازم نشد
 *   ۰۶ (A3-N3)  تسک code با کانال کد ⇒ 200 + proof_code در DB
 *   ۰۷ (A3-N3)  تسک url بدون لینک ⇒ 422 فیلد proof_link؛ با لینک ⇒ 200
 *   ۰۸ (A3-N3)  تسک screenshot بدون فایل ⇒ 422 فیلد proof_file
 *   ۰۹ (A3-N3)  تسک screenshot با PNG واقعی (multipart) ⇒ 200 + الگوی امن
 *               task-proofs/24hex.png + هش sha256 سرور + فایل روی دیسک
 *   ۱۰ (A3-N3)  تسک file با PDF واقعی (multipart کانال خصوصی) ⇒ 200
 *   ۱۱ (A3-N3)  تسک video با فقط لینک ⇒ 200
 *   ۱۲ (A1-N8)  data پاسخ submit = کلیدهای واقعی جاب (auto_approve_info پر)
 *   ۱۳ (A3-N3)  my/submissions: proof_type در ردیف‌ها + meta.total
 *   ۱۴ (A3-N3)  detail: proof_type + proof_code + proof_description
 *   ۱۵ (A3-N3)  رشته‌های فایل JSON (proof_file/proof_file_hash) نادیده ⇒ DB بدون فایل
 *   ۱۶ (A3-N7)  tasks بعد از ۶ start: meta.total=1 و ردیف‌های شروع‌شده غایب
 *   ۱۷          اجرای دوم submit روی همان submission ⇒ 422 INVALID_STATE
 *   ۱۸          submission کاربر دیگر ⇒ 404 SUBMISSION_NOT_FOUND
 *   ۱۹          شاهد قدیمی: میزبان لوکال ⇒ 422 proof_link (رفتار حفظ‌شده)
 *   ۲۰          شاهد قدیمی: URL خراب ⇒ 422 proof_link
 *   ۲۱ (A1-N15) شاهد قدیمیِ معکوس: تسک url بدون لینک از قبل 422 بود و هست
 *               (پارامتریک کردن الزام لینک رفتار url را خراب نکرده)
 *
 * اجرا: env DB/Redis بالا + dev-server 8090 بالا →
 *   /home/z/tools/php tools/mobctr-live-test.php
 * خروجی مورد انتظار: تمام ردیف‌ها OK / 0 FAIL
 */

$BASE = 'http://127.0.0.1:8090';
$TAG = 'MOBCTR:' . bin2hex(random_bytes(4));
$OK = 0; $FAIL = 0;

function check(string $label, bool $ok, string $detail = ''): void {
    global $OK, $FAIL;
    if ($ok) { $OK++; echo "OK   {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n"; }
    else { $FAIL++; echo "FAIL {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n"; }
}

/** @param array<string, mixed> $json @return array{status:int, body:array<string, mixed>} */
function call(string $method, string $path, ?array $json = null, array $headers = [], ?array $multipart = null, ?string $multipartName = null): array {
    global $BASE;
    $ch = curl_init($BASE . $path);
    $hdrs = ['Accept: application/json'];
    foreach ($headers as $k => $v) { $hdrs[] = "{$k}: {$v}"; }
    $payload = null;
    if ($json !== null) {
        $payload = json_encode($json, JSON_UNESCAPED_UNICODE);
        $hdrs[] = 'Content-Type: application/json';
    }
    if ($multipart !== null) {
        // multipart واقعی — فایل با CURLStringFile (بدون وابستگی به دیسک کلاینت)
        $payload = $multipart;
        if ($multipartName !== null) {
            $payload[$multipartName] = new CURLStringFile(
                (string)$multipart[$multipartName . '__content'],
                (string)$multipart[$multipartName . '__name'],
                (string)($multipart[$multipartName . '__mime'] ?? 'application/octet-stream')
            );
            unset($payload[$multipartName . '__content'], $payload[$multipartName . '__name'], $payload[$multipartName . '__mime']);
        }
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 25,
    ]);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($raw, true) ?: [];
    return ['status' => $status, 'body' => $decoded];
}

// همان DB سرور dev (.env درخت: chortk) — کاربر chortke از env.sh
$pdo = new PDO('mysql:host=127.0.0.1;dbname=chortk', 'chortke', 'chortke_dev', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

try {
    // ── seed: کارفرما + ۷ تسک (۶ نوع مدرک + یک text اضافی برای صفحه‌بندی) ──
    $pdo->prepare("INSERT INTO users (username, email, status, role, email_verified_at, created_at) VALUES (?, ?, 'active', 'user', NOW(), NOW())")
        ->execute(["{$TAG}-adv", "{$TAG}-adv@test.local"]);
    $advId = (int)$pdo->lastInsertId();

    $types = ['text', 'code', 'url', 'screenshot', 'file', 'video', 'text'];
    $taskIds = [];
    // remaining_count = total_count — incrementPendingCount روی NULL/0 بی‌خطا کار کند
    $ins = $pdo->prepare(
        "INSERT INTO ads (user_id, title, description, type, task_type, status, currency, price_per_task,
                          total_budget, remaining_budget, total_count, completed_count, pending_count,
                          remaining_count, proof_type, proof_description, created_at, updated_at)
         VALUES (?, ?, 'توضیح تسک', 'custom_task', 'other', 'active', 'irt', 1000, 100000, 100000, 50, 0, 0, 50, ?, ?, NOW(), NOW())"
    );
    foreach ($types as $i => $pt) {
        $ins->execute([$advId, "{$TAG} تسک " . ($i + 1), $pt, "دستورالعمل مدرک نوع {$pt}"]);
        $taskIds[$pt . ($i === 6 ? '-extra' : '')] = (int)$pdo->lastInsertId();
    }

    // ── کاربر موبایل: seed مستقیم (register مسیر HTTP‌اش کپچای ریسک‌محور دارد که
    // bypass آن فقط CLI است — CaptchaService L90) + توکن از API با رمز واقعی.
    // هش bcrypt همان چیزی است که verify_user_password در ApiTokenService می‌سنجد.
    $stamp = time();
    $email = "mobctr-{$stamp}@test.local";
    $pass = 'M0bctr!Passx9';
    $pdo->prepare("INSERT INTO users (username, email, status, role, email_verified_at, password, created_at) VALUES (?, ?, 'active', 'user', NOW(), ?, NOW())")
        ->execute(["mobctr-{$stamp}", $email, password_hash($pass, PASSWORD_BCRYPT)]);
    $workerId = (int)$pdo->lastInsertId();
    check('bootstrap: seed کاربر موبایل', $workerId > 0, "id={$workerId}");

    $r = call('POST', '/api/v1/auth/token', [
        'email' => $email, 'password' => $pass, 'token_name' => 'mobctr-live',
        'scopes' => 'customtask.read,customtask.write',
    ]);
    check('bootstrap: token با اسکوپ customtask → 201', $r['status'] === 201, "HTTP {$r['status']}");
    $token = (string)($r['body']['data']['access_token'] ?? $r['body']['data']['token'] ?? '');
    $auth = ['Authorization' => 'Bearer ' . $token];
    check('bootstrap: توکن غیرخالی', $token !== '');

    // کاربر دوم (مالک نبودن) — فقط برای probe مالکیت
    $pdo->prepare("INSERT INTO users (username, email, status, role, email_verified_at, created_at) VALUES (?, ?, 'active', 'user', NOW(), NOW())")
        ->execute(["{$TAG}-other", "{$TAG}-other@test.local"]);
    $otherId = (int)$pdo->lastInsertId();

    // ── ۰۱/۰۲: لیست + meta (قبل از هر start؛ ۷ تسک قابل-شروع) ──
    $r = call('GET', '/api/v1/custom-tasks/tasks?per_page=3', null, $auth);
    check('01 tasks: HTTP 200', $r['status'] === 200, "HTTP {$r['status']}");
    $rows = (array)($r['body']['data']['tasks'] ?? []);
    $meta = (array)($r['body']['meta'] ?? []);
    check('01 tasks: proof_type در ردیف‌ها', isset($rows[0]['proof_type']) && is_string((string)$rows[0]['proof_type']), (string)($rows[0]['proof_type'] ?? '?'));
    check('01 tasks: proof_description در ردیف‌ها', str_contains((string)($rows[0]['proof_description'] ?? ''), 'دستورالعمل'));
    check('02 tasks: meta.total=7', (int)($meta['total'] ?? -1) === 7, 'total=' . (string)($meta['total'] ?? '?'));
    check('02 tasks: meta.last_page=3 (ceil(7/3))', (int)($meta['last_page'] ?? -1) === 3, 'last_page=' . (string)($meta['last_page'] ?? '?'));
    check('02 tasks: meta.from/to/per_page/current_page', (int)($meta['from'] ?? -1) === 1 && (int)($meta['to'] ?? -1) === 3 && (int)($meta['per_page'] ?? -1) === 3 && (int)($meta['current_page'] ?? -1) === 1);
    check('02 tasks: ۳ ردیف در صفحهٔ اول', count($rows) === 3, 'rows=' . count($rows));

    // ── ۰۳: start تسک text ⇒ proof_type در پاسخ ──
    $r = call('POST', '/api/v1/custom-tasks/tasks/' . $taskIds['text'] . '/start', null, $auth);
    check('03 start: HTTP 200', $r['status'] === 200, "HTTP {$r['status']} " . substr((string)($r['body']['message'] ?? ''), 0, 50));
    $subText = (int)($r['body']['data']['submission_id'] ?? 0);
    check('03 start: submission_id > 0', $subText > 0, "id={$subText}");
    check('03 start: proof_type=text در پاسخ', (string)($r['body']['data']['proof_type'] ?? '') === 'text', (string)($r['body']['data']['proof_type'] ?? '?'));
    check('03 start: proof_description در پاسخ', str_contains((string)($r['body']['data']['proof_description'] ?? ''), 'دستورالعمل'));
    check('03 start: deadline در پاسخ (قرارداد قبلی حفظ شد)', !empty($r['body']['data']['deadline']));

    // ── ۰۵ (قبل از ۰۴ چون 422 قبل از 200 را می‌سنجیم تا ترتیب لاگ خوانا باشد) ──
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subText}/proof", ['note' => 'کوتاه'], $auth);
    check('05 text: note کوتاه ⇒ 422 پیام اسکیما', $r['status'] === 422 && str_contains((string)($r['body']['message'] ?? ''), '۱۰ کاراکتر'), "HTTP {$r['status']}");
    // شاهد قدیمی ۱۹: میزبان لوکال
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subText}/proof", ['proof_link' => 'http://127.0.0.1/x.png', 'note' => 'یادداشت طولانی معتبر'], $auth);
    check('19 text: میزبان لوکال ⇒ 422 فیلد proof_link', $r['status'] === 422 && isset($r['body']['data']['errors']['proof_link']), "HTTP {$r['status']}");
    // شاهد قدیمی ۲۰: URL خراب
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subText}/proof", ['proof_link' => 'not-a-url', 'note' => 'یادداشت طولانی معتبر'], $auth);
    check('20 text: URL خراب ⇒ 422 فیلد proof_link', $r['status'] === 422 && isset($r['body']['data']['errors']['proof_link']), "HTTP {$r['status']}");

    // ── ۰۴/۱۲/۱۵: تسک text فقط note (+ رشته‌های فایل جعلی) ⇒ 200 ──
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subText}/proof", [
        'note' => 'توضیح کامل انجام تسک سفارشی بدون هیچ لینکی',
        'proof_file' => 'task-proofs/someone-else.png',
        'proof_file_hash' => str_repeat('a', 64),
    ], $auth);
    check('04 text: فقط note ⇒ 200 (A1-N15 رفع)', $r['status'] === 200, "HTTP {$r['status']} " . substr((string)($r['body']['message'] ?? ''), 0, 60));
    check('12 submit: data.submission_id/status/submitted_at', (int)($r['body']['data']['submission_id'] ?? 0) === $subText && (string)($r['body']['data']['status'] ?? '') === 'submitted' && !empty($r['body']['data']['submitted_at']));
    check('12 submit: auto_approve_info پر (A1-N8 رفع)', str_contains((string)($r['body']['data']['auto_approve_info'] ?? ''), 'خودکار'), substr((string)($r['body']['data']['auto_approve_info'] ?? ''), 0, 40));
    $row = $pdo->query("SELECT proof_text, proof_url, proof_file, proof_file_hash, proof_code, status FROM custom_task_submissions WHERE id={$subText}")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('04 text: DB proof_text نوشته شد', str_contains((string)($row['proof_text'] ?? ''), 'بدون هیچ لینکی'));
    check('04 text: DB proof_url خالی', array_key_exists('proof_url', $row) && $row['proof_url'] === null);
    check('15 text: رشته‌های فایل JSON نادیده (DB بدون فایل)', array_key_exists('proof_file', $row) && $row['proof_file'] === null && $row['proof_file_hash'] === null && $row['status'] === 'submitted');

    // ── ۱۷: submit دوم روی همان اجرا ⇒ INVALID_STATE ──
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subText}/proof", ['note' => 'تلاش مجدد با متن طولانی معتبر'], $auth);
    check('17 text: submit دوم ⇒ 422 INVALID_STATE', $r['status'] === 422 && (string)($r['body']['error_code'] ?? '') === 'INVALID_STATE', "HTTP {$r['status']}");

    // ── ۰۶: code ──
    $r = call('POST', '/api/v1/custom-tasks/tasks/' . $taskIds['code'] . '/start', null, $auth);
    $subCode = (int)($r['body']['data']['submission_id'] ?? 0);
    check('03 start(code): proof_type=code', (string)($r['body']['data']['proof_type'] ?? '') === 'code');
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subCode}/proof", ['code' => 'TRK-MOBCTR-8877'], $auth);
    check('06 code: کانال کد ⇒ 200', $r['status'] === 200, "HTTP {$r['status']} " . substr((string)($r['body']['message'] ?? ''), 0, 50));
    $row = $pdo->query("SELECT proof_code FROM custom_task_submissions WHERE id={$subCode}")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('06 code: DB proof_code', ($row['proof_code'] ?? '') === 'TRK-MOBCTR-8877');

    // ── ۰۷/۲۱: url ──
    $r = call('POST', '/api/v1/custom-tasks/tasks/' . $taskIds['url'] . '/start', null, $auth);
    $subUrl = (int)($r['body']['data']['submission_id'] ?? 0);
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subUrl}/proof", ['note' => 'بدون لینک برای تسک لینکی'], $auth);
    check('21 url: بدون لینک ⇒ 422 (الزام حفظ شد)', $r['status'] === 422 && isset($r['body']['data']['errors']['proof_link']), "HTTP {$r['status']}");
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subUrl}/proof", ['proof_link' => 'https://cdn.example.com/mobctr/proof.html'], $auth);
    check('07 url: لینک معتبر ⇒ 200', $r['status'] === 200, "HTTP {$r['status']}");
    $row = $pdo->query("SELECT proof_url FROM custom_task_submissions WHERE id={$subUrl}")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('07 url: DB proof_url', ($row['proof_url'] ?? '') === 'https://cdn.example.com/mobctr/proof.html');

    // ── ۰۸/۰۹: screenshot (بدون فایل / PNG واقعی) ──
    $r = call('POST', '/api/v1/custom-tasks/tasks/' . $taskIds['screenshot'] . '/start', null, $auth);
    $subShot = (int)($r['body']['data']['submission_id'] ?? 0);
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subShot}/proof", ['note' => 'بدون فایل پیوست'], $auth);
    check('08 screenshot: بدون فایل ⇒ 422 فیلد proof_file', $r['status'] === 422 && isset($r['body']['data']['errors']['proof_file']) && str_contains((string)(($r['body']['data']['errors']['proof_file'][0] ?? '')), 'اسکرین‌شات'), "HTTP {$r['status']}");

    // PNG واقعی (1x1 قرمز) — multipart از مرورگر واقعی با CURLStringFile
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subShot}/proof", null, $auth, [
        'note' => 'اسکرین‌شات پنل کاربری',
        'proof_file__content' => $pngBytes,
        'proof_file__name' => 'panel.png',
        'proof_file__mime' => 'image/png',
    ], 'proof_file');
    check('09 screenshot: PNG multipart ⇒ 200', $r['status'] === 200, "HTTP {$r['status']} " . substr((string)($r['body']['message'] ?? ''), 0, 50));
    $row = $pdo->query("SELECT proof_file, proof_file_hash FROM custom_task_submissions WHERE id={$subShot}")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('09 screenshot: DB الگوی امن task-proofs/24hex.png', preg_match('#^task-proofs/[0-9a-f]{24}\.png$#', (string)($row['proof_file'] ?? '')) === 1, (string)($row['proof_file'] ?? '?'));
    // upload() تصویر را re-encode می‌کند (حذف metadata — گام ۱۰.۵ سرویس) پس هشِ
    // سرور باید با «فایل ذخیره‌شده» بخواند، نه بایت‌های خام کلاینت.
    $diskPath = dirname(__DIR__) . '/storage/uploads/task-proofs/' . basename((string)($row['proof_file'] ?? ''));
    check('09 screenshot: فایل واقعاً روی دیسک (PNG معتبر پس از re-encode)', is_file($diskPath) && (getimagesize($diskPath)[0] ?? 0) === 1);
    check('09 screenshot: هش sha256 سرور = هش فایل ذخیره‌شده', is_file($diskPath) && ($row['proof_file_hash'] ?? '') === (string)hash_file('sha256', $diskPath));

    // ── ۱۰: file (PDF واقعی، کانال خصوصی) ──
    $r = call('POST', '/api/v1/custom-tasks/tasks/' . $taskIds['file'] . '/start', null, $auth);
    $subFile = (int)($r['body']['data']['submission_id'] ?? 0);
    $pdfBytes = "%PDF-1.7\n%MOBCTR-LIVE-PROOF\n%%EOF\n";
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subFile}/proof", null, $auth, [
        'proof_file__content' => $pdfBytes,
        'proof_file__name' => 'report.pdf',
        'proof_file__mime' => 'application/pdf',
    ], 'proof_file');
    check('10 file: PDF multipart ⇒ 200 (کانال خصوصی)', $r['status'] === 200, "HTTP {$r['status']} " . substr((string)($r['body']['message'] ?? ''), 0, 50));
    $row = $pdo->query("SELECT proof_file, proof_file_hash FROM custom_task_submissions WHERE id={$subFile}")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('10 file: DB الگوی امن pdf', preg_match('#^task-proofs/[0-9a-f]{24}\.pdf$#', (string)($row['proof_file'] ?? '')) === 1, (string)($row['proof_file'] ?? '?'));

    // ── ۱۱: video فقط لینک ──
    $r = call('POST', '/api/v1/custom-tasks/tasks/' . $taskIds['video'] . '/start', null, $auth);
    $subVideo = (int)($r['body']['data']['submission_id'] ?? 0);
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$subVideo}/proof", ['proof_link' => 'https://aparat.com/v/mobctr'], $auth);
    check('11 video: فقط لینک ⇒ 200', $r['status'] === 200, "HTTP {$r['status']} " . substr((string)($r['body']['message'] ?? ''), 0, 50));

    // ── ۱۳: my/submissions + meta ──
    $r = call('GET', '/api/v1/custom-tasks/my/submissions?per_page=3', null, $auth);
    check('13 mySubmissions: HTTP 200', $r['status'] === 200, "HTTP {$r['status']}");
    $myRows = (array)($r['body']['data']['submissions'] ?? []);
    $myMeta = (array)($r['body']['meta'] ?? []);
    check('13 mySubmissions: proof_type در ردیف‌ها', count($myRows) > 0 && isset($myRows[0]['proof_type']) && is_string((string)$myRows[0]['proof_type']), (string)($myRows[0]['proof_type'] ?? '?'));
    check('13 mySubmissions: meta.total=6 (شش اجرا)', (int)($myMeta['total'] ?? -1) === 6, 'total=' . (string)($myMeta['total'] ?? '?'));
    check('13 mySubmissions: meta.last_page=2 (ceil(6/3))', (int)($myMeta['last_page'] ?? -1) === 2);

    // ── ۱۴: detail ──
    $r = call('GET', "/api/v1/custom-tasks/submissions/{$subCode}", null, $auth);
    check('14 detail: HTTP 200', $r['status'] === 200);
    $d = (array)($r['body']['data']['submission'] ?? []);
    check('14 detail: proof_type=code', (string)($d['proof_type'] ?? '') === 'code');
    check('14 detail: proof_code echo', ($d['proof_code'] ?? '') === 'TRK-MOBCTR-8877');
    check('14 detail: proof_description', str_contains((string)($d['proof_description'] ?? ''), 'دستورالعمل'));

    // ── ۱۸: مالکیت — رکورد دیگری به‌نام کاربر دوم ──
    $pdo->prepare("INSERT INTO custom_task_submissions (task_id, worker_id, status, created_at, updated_at) VALUES (?, ?, 'in_progress', NOW(), NOW())")
        ->execute([$taskIds['text'], $otherId]);
    $foreignSub = (int)$pdo->lastInsertId();
    $r = call('GET', "/api/v1/custom-tasks/submissions/{$foreignSub}", null, $auth);
    check('18 detail: اجرای دیگران ⇒ 404', $r['status'] === 404 && (string)($r['body']['error_code'] ?? '') === 'SUBMISSION_NOT_FOUND', "HTTP {$r['status']}");
    $r = call('POST', "/api/v1/custom-tasks/submissions/{$foreignSub}/proof", ['note' => 'تلاش برای اجرای دیگران'], $auth);
    check('18 proof: اجرای دیگران ⇒ 404', $r['status'] === 404, "HTTP {$r['status']}");

    // ── ۱۶: tasks بعد از ۶ start ⇒ total=1 و شروع‌شده‌ها غایب ──
    $r = call('GET', '/api/v1/custom-tasks/tasks', null, $auth);
    $meta = (array)($r['body']['meta'] ?? []);
    $rows = (array)($r['body']['data']['tasks'] ?? []);
    $visibleIds = array_map(static fn($t) => (int)($t['id'] ?? 0), $rows);
    check('16 tasks: meta.total=1 پس از شش start', (int)($meta['total'] ?? -1) === 1, 'total=' . (string)($meta['total'] ?? '?'));
    check('16 tasks: تنها تسک باقی‌مانده = text اضافی', $visibleIds === [$taskIds['text-extra']], 'visible=' . implode(',', $visibleIds));
} catch (\Throwable $e) {
    $FAIL++;
    echo "FAIL exception: " . $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine() . "\n";
} finally {
    // ── پاکسازی seed (فقط ردیف‌های همین تگ؛ مسیر فایل‌ها «قبل از» حذف ردیفها) ──
    try {
        $proofFiles = $pdo->prepare(
            "SELECT s.proof_file FROM custom_task_submissions s
             WHERE s.proof_file IS NOT NULL
               AND (s.task_id IN (SELECT id FROM ads WHERE title LIKE ?)
                    OR s.worker_id IN (SELECT id FROM users WHERE username LIKE ? OR email LIKE ?))"
        );
        $proofFiles->execute(["{$TAG}%", "{$TAG}%", "mobctr-%@test.local"]);
        $paths = $proofFiles->fetchAll(PDO::FETCH_COLUMN) ?: [];

        $pdo->prepare("DELETE FROM custom_task_submissions WHERE task_id IN (SELECT id FROM ads WHERE title LIKE ?)")->execute(["{$TAG}%"]);
        $pdo->prepare("DELETE FROM custom_task_submissions WHERE worker_id IN (SELECT id FROM users WHERE username LIKE ? OR email LIKE ?)")->execute(["{$TAG}%", "mobctr-%@test.local"]);
        $pdo->prepare("DELETE FROM user_verifications WHERE user_id IN (SELECT id FROM users WHERE email LIKE ?)")->execute(["mobctr-%@test.local"]);
        foreach ($paths as $pf) {
            @unlink(dirname(__DIR__) . '/storage/uploads/' . (string)$pf);
        }
        $pdo->prepare("DELETE FROM ads WHERE title LIKE ?")->execute(["{$TAG}%"]);
        $pdo->prepare("DELETE FROM users WHERE username LIKE ?")->execute(["{$TAG}%"]);
        $pdo->prepare("DELETE FROM users WHERE email LIKE ?")->execute(["mobctr-%@test.local"]);
    } catch (\Throwable $e) {
        echo "CLEANUP-WARN: " . $e->getMessage() . "\n";
    }
}

echo "\n==== MOBCTR live: {$OK} OK / {$FAIL} FAIL ====\n";
exit($FAIL > 0 ? 1 : 0);
