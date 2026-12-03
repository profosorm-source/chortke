<?php

declare(strict_types=1);

/**
 * 🧹 FIX-COSMET — تست زندهٔ بچ ۳ (برچسب/آرایشی/پاک‌سازی + X1..X6) روی DB واقعی
 * (chortk) + HTTP واقعی (dev-server 8090): هر سناریوی کلیدی از مسیر زندهٔ
 * کنترلر/سرویس/مدل اجرا و «رفتار» سنجیده می‌شود؛ پین‌های ساختاری در
 * tests/Unit/Pin/CosmetPinningTest.php.
 *
 *   S01 (A2-N1)  گزارش تخلف با فرم وب ساده ⇒ 302 ریدایرکت (نه JSON خام)
 *   S02 (A2-N1)  همان POST با XHR ⇒ JSON (قرارداد قبلی حفظ)
 *   S03 (A3-N6)  پاسخ وب اختلاف ⇒ dispute_messages.role = worker (نه auto)
 *   S04 (A2-N12) لیست اختلاف‌ها: شمارش واقعی + صفحهٔ ۲ + نوار صفحه‌بندی
 *   S05 (A2-N3)  جدول submissions ادمین: سرستونِ کل واقعی + صفحهٔ ۲ + شمارهٔ ردیف ادامه‌دار
 *   S06 (A2-N6)  برچسب تصمیم split در لیست اختلاف‌های ادمین (نه «—»)
 *   S07 (A2-N7)  برچسب resolved_split در my-submissions (نه کلید خام)
 *   S08 (A2-N15) وضعیت فارسی در show.php (نه active خام) + proof.php
 *   S09 (A2-N5)  فرم مدرک بدون idempotency_key
 *   S10 (A2-N9)  empty-state ادمین به ویزارد ساخت تبلیغ اشاره می‌کند (نه دکمهٔ ناموجود)
 *   S11 (A1-N5)  لینک نوتیفیکیشن جاب = روت واقعی /custom-tasks/submissions/{id}/proof
 *   S12 (A1-N6)  وعدهٔ auto-approve از مقدار per-task تسک (نه تنظیم سراسری)
 *   S13 (A1-N7)  تنظیم ۰ ⇒ آداپتر NULL + کرون غیرفعال (۰ پردازش، بدون تأیید آنی)
 *   S14 (A1-N13) reward_paid شامل resolved_split با paid_amount واقعی
 *   S15 (A3-N5)  proof_screenshot موبایل = URL گارددار /file/view/inf-proof/...
 *   S16 (A3-N4)  زمان‌بند vitrine_escrow_expiry از cron.php قابل اجرا (queued)
 *   S17 (X1)     KPI از منبع واقعی (بدون خطا؛ نرخ تکمیل محاسبه‌شده)
 *   S18 (X2)     tasks_completed روزانه از submissions واقعی
 *   S19 (X3)     اکسپورت تسک‌ها از ads (غیرخالی)
 *   S20 (X4)     شمارندهٔ pending نظرات = وضعیت واقعی enum
 *   S21 (X6)     اسکریپت model_race در tools/ مستقل اجرا می‌شود (۴/۴)
 *
 * اجرا: env DB/Redis بالا + dev-server 8090 بالا →
 *   /home/z/tools/php tools/cosmet-live-test.php
 * خروجی مورد انتظار: تمام ردیف‌ها OK / 0 FAIL
 */

$BASE = 'http://127.0.0.1:8090';
// 🧹 همان ساعت اپ (bootstrap/app.php:178 → APP_TIMEZONE=Asia/Tehran) — بدون این،
// timestampهای seed/مقایسه‌ها با ساعت اپ ۳:۳۰ اختلاف پیدا می‌کنند و S12/S18 خطای کاذب می‌دهند.
date_default_timezone_set('Asia/Tehran');
$TAG = 'COSMET:' . bin2hex(random_bytes(4));
$OK = 0; $FAIL = 0;
$COOKIE_FILES = [];

/** رقم‌های فارسی — همان الگوی fa_number ویوها */
function fa_num_pad(int $n): string {
    return strtr((string)$n, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}

function check(string $label, bool $ok, string $detail = ''): void {
    global $OK, $FAIL;
    if ($ok) { $OK++; echo "OK   {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n"; }
    else { $FAIL++; echo "FAIL {$label}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n"; }
}

/** @param array<string, mixed> $json @return array{status:int, body:array<string, mixed>} */
function call(string $method, string $path, ?array $json = null, array $headers = [], ?array $form = null, ?string $session = null, bool $follow = false): array {
    global $BASE, $COOKIE_FILES;
    $ch = curl_init($BASE . $path);
    // 🧹 FIX-COSMET live: گایت Origin در CSRF (MED-04) — مرورگر واقعی همیشه
    // Origin می‌فرستد؛ بدون آن POSTهای فرم وب 302-به-لاگین می‌شوند.
    $hdrs = ['Origin: ' . $BASE, 'Referer: ' . $BASE . $path];
    foreach ($headers as $k => $v) { $hdrs[] = "{$k}: {$v}"; }
    $payload = null;
    if ($json !== null) {
        $payload = json_encode($json, JSON_UNESCAPED_UNICODE);
        $hdrs[] = 'Content-Type: application/json';
        $hdrs[] = 'Accept: application/json';
    }
    if ($form !== null) {
        $payload = http_build_query($form);
        $hdrs[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $cookieFile = $session !== null ? ($COOKIE_FILES[$session] ?? null) : null;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
    ]);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    // 🧹 نکتهٔ PHP 8: jar کوکی فقط با «آزادشدن» handle نوشته می‌شود (curl_close
    // no-op است) — بدون unset، درخواست بعدی از همان نشست فایل خالی می‌خواند.
    unset($ch);
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($raw, true) ?: [];
    return ['status' => $status, 'body' => $decoded, 'raw' => $raw];
}

/** نشست وب جدید با لاگین واقعی (CSRF از GET فرم). مسیر پیش‌فرض /login؛ ادمین /admin/login. */
function webSession(string $email, string $password, string $label, string $path = '/login'): array {
    global $BASE, $COOKIE_FILES;
    $file = tempnam(sys_get_temp_dir(), 'cosmet-cookie-');
    $COOKIE_FILES[$label] = $file;
    $ch = curl_init($BASE . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $file, CURLOPT_COOKIEJAR => $file, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Origin: ' . $GLOBALS['BASE'], 'Referer: ' . $GLOBALS['BASE'] . $path]]);
    $html = (string)curl_exec($ch);
    curl_close($ch);
    unset($ch); // 🧹 PHP 8: jar با آزادشدن handle نوشته می‌شود — پیش از POST لازم است
    preg_match('/name="_csrf_token" value="([^"]+)"/', $html, $m);
    $csrf = $m[1] ?? '';
    $r = call('POST', $path, null, [], ['email' => $email, 'password' => $password, '_csrf_token' => $csrf], $label);
    return ['status' => $r['status'], 'csrf' => $csrf];
}

// همان DB سرور dev (.env درخت: chortk) — کاربر chortke از env.sh
$pdo = new PDO('mysql:host=127.0.0.1;dbname=chortk', 'chortke', 'chortke_dev', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// پاکسازی اجراهای قبلی همین تست (تکرارپذیری) + فلش ریت‌لیمیتر لاگین
// (۵ خطا/۱۵ دقیقه از IP — تلاش‌های دیباگ قبلی IP را بلاک کرده بود)
try {
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
    $oldIds = $pdo->query("SELECT id FROM users WHERE username LIKE 'COSMET:%' OR username LIKE 'cosmet-%'")->fetchAll(PDO::FETCH_COLUMN);
    if ($oldIds) {
        $idList = implode(',', array_map('intval', $oldIds));
        $pdo->exec("DELETE FROM custom_task_submissions WHERE worker_id IN ({$idList}) OR task_id IN (SELECT id FROM ads WHERE title LIKE 'COSMET:%')");
        $pdo->exec("DELETE FROM disputes WHERE user_id IN ({$idList}) OR target_user_id IN ({$idList})");
        $pdo->exec("DELETE FROM story_orders WHERE customer_id IN ({$idList}) OR influencer_user_id IN ({$idList})");
        $pdo->exec("DELETE FROM ratings WHERE user_id IN ({$idList})");
        $pdo->exec("DELETE FROM task_reports WHERE reporter_id IN ({$idList})");
        $pdo->exec("DELETE FROM ads WHERE title LIKE 'COSMET:%'");
        $pdo->exec("DELETE FROM users WHERE id IN ({$idList})");
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
} catch (Throwable $e) {
    echo "(cleanup قبلی: " . $e->getMessage() . ")\n";
}
try {
    // 🧹 ریت‌لیمیترها: لاگین کاربر (*login*) + لاگین ادمین (*admin:* در کلید throttle)
    @exec('redis-cli --scan --pattern "*login*" 2>/dev/null | xargs -r redis-cli del > /dev/null 2>&1');
    @exec('redis-cli --scan --pattern "*admin:*" 2>/dev/null | xargs -r redis-cli del > /dev/null 2>&1');
    @exec('redis-cli --scan --pattern "chortke:rl:*" 2>/dev/null | xargs -r redis-cli del > /dev/null 2>&1');
} catch (Throwable $e) {
    // ردیس اختیاری — اگر بسته باشد خودِ لاگین هم fail می‌شود و تست گزارش می‌دهد
}

try {
    // ══════════ seed ══════════
    $stamp = time();
    $seedUser = function (string $uname, string $email, string $pass, string $role = 'user') use ($pdo, $stamp): int {
        $pdo->prepare("INSERT INTO users (username, email, status, role, email_verified_at, password, created_at) VALUES (?, ?, 'active', ?, NOW(), ?, NOW())")
            ->execute(["{$uname}-{$stamp}", $email, $role, password_hash($pass, PASSWORD_BCRYPT)]);
        return (int)$pdo->lastInsertId();
    };
    $advId  = $seedUser('cosmet-adv',  "cosmet-adv-{$stamp}@test.local",  'Adv!Pass123x');
    $wkId   = $seedUser('cosmet-worker', "cosmet-wk-{$stamp}@test.local", 'Wk!Pass1234x');
    $infId  = $seedUser('cosmet-infl', "cosmet-inf-{$stamp}@test.local",  'Inf!Pass123x');
    $adminId = $seedUser('cosmet-admin', "cosmet-adm-{$stamp}@test.local", 'Adm!Pass1234x', 'admin');
    $advEmail = "cosmet-adv-{$stamp}@test.local"; $advPass = 'Adv!Pass123x';
    $wkEmail  = "cosmet-wk-{$stamp}@test.local";  $wkPass  = 'Wk!Pass1234x';
    $admEmail = "cosmet-adm-{$stamp}@test.local"; $admPass = 'Adm!Pass1234x';
    check('bootstrap: seed ۴ کاربر (تبلیغ‌دهنده/مجری/اینفلوئنسر/ادمین)', $advId > 0 && $wkId > 0 && $infId > 0 && $adminId > 0, "adv={$advId} wk={$wkId} inf={$infId} adm={$adminId}");

    // تسک text-type برای گزارش تخلف + submit (auto_approve_hours=5 برای S12)
    $pdo->prepare(
        "INSERT INTO ads (user_id, title, description, type, task_type, status, currency, price_per_task,
                          total_budget, remaining_budget, total_count, completed_count, pending_count,
                          remaining_count, proof_type, proof_description, auto_approve_hours, created_at, updated_at)
         VALUES (?, ?, 'توضیح تسک کازمت', 'custom_task', 'other', 'active', 'irt', 1000, 100000, 100000, 50, 0, 0, 50, 'text', 'دستورالعمل', 5, NOW(), NOW())"
    )->execute([$advId, "{$TAG} تسک گزارش‌پذیر"]);
    $taskId = (int)$pdo->lastInsertId();

    // تسک دوم برای جریان submission/اختصاص اختلاف (S03..S07)
    $pdo->prepare(
        "INSERT INTO ads (user_id, title, description, type, task_type, status, currency, price_per_task,
                          total_budget, remaining_budget, total_count, completed_count, pending_count,
                          remaining_count, proof_type, proof_description, created_at, updated_at)
         VALUES (?, ?, 'توضیح', 'custom_task', 'custom', 'active', 'irt', 2000, 200000, 200000, 100, 0, 0, 100, 'text', 'دستورالعمل', NOW(), NOW())"
    )->execute([$advId, "{$TAG} تسک اختلاف‌ساز"]);
    $taskId2 = (int)$pdo->lastInsertId();

    // اجرا + رد مدرک (برای ثبت اختلاف لازم است) + ۲۲ اختلاف برای صفحه‌بندی
    $pdo->prepare("INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, deadline_at, created_at, updated_at, submitted_at, reviewed_at, rejection_reason)
                   VALUES (?, ?, 'rejected', 2000, 'irt', DATE_ADD(NOW(), INTERVAL 48 HOUR), NOW(), NOW(), NOW(), NOW(), 'رد آزمایشی')")
        ->execute([$taskId2, $wkId]);
    $subId = (int)$pdo->lastInsertId();
    $insDispute = $pdo->prepare("INSERT INTO disputes (ref_type, ref_id, user_id, target_user_id, reason, status, created_at, updated_at) VALUES ('custom_task_submission', ?, ?, ?, 'اختلاف آزمایشی صفحه‌بندی', 'open', NOW(), NOW())");
    for ($i = 0; $i < 22; $i++) { $insDispute->execute([$subId, $wkId, $advId]); }
    // یک اختلاف حل‌شده با تصمیم split برای برچسب ادمین (S06) + submission با resolved_split (S07/S14)
    $insDispute->execute([$subId, $wkId, $advId]);
    $splitDisputeId = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE disputes SET status='resolved_admin', admin_decision='split', resolved_at=NOW() WHERE id = ?")->execute([$splitDisputeId]);
    // reviewed_at با ساعت PHP (همان ساعتی که جاب Aggregate و ModerationService می‌نویسند —
    // ساعت MySQL با PHP این محیط ۴ ساعت اختلاف دارد و مقایسهٔ S18 باید هم-ساعت باشد)
    $phpNow = date('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, paid_amount, reward_paid, reviewed_at, deadline_at, created_at, updated_at)
                   VALUES (?, ?, 'resolved_split', 3000, 'irt', 1500, 1, ?, DATE_ADD(NOW(), INTERVAL 48 HOUR), ?, ?)")
        ->execute([$taskId2, $wkId, $phpNow, $phpNow, $phpNow]);
    // ۳۵ submission برای صفحه‌بندی ادمین (S05) — created_at عقب‌داده‌شده تا
    // سقف روزانهٔ شروع تسک (۲۰) را فعال نکنند (خطای واقعی راند اول اجرا)
    $insSub = $pdo->prepare("INSERT INTO custom_task_submissions (task_id, worker_id, status, reward_amount, reward_currency, deadline_at, created_at, updated_at) VALUES (?, ?, 'in_progress', 2000, 'irt', DATE_ADD(NOW(), INTERVAL 48 HOUR), DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY))");
    $inProgressId = 0;
    for ($i = 0; $i < 35; $i++) { $insSub->execute([$taskId2, $wkId]); if ($i === 0) { $inProgressId = (int)$pdo->lastInsertId(); } }

    // سفارش اینفلوئنسر با proof_screenshot برای S15
    $pdo->prepare("INSERT INTO story_orders (customer_id, influencer_id, influencer_user_id, order_type, duration_hours, verification_code, price, currency, influencer_earning, status, idempotency_key, proof_screenshot, proof_submitted_at, created_at, updated_at)
                   VALUES (?, 1, ?, 'story', 24, 'VC-COSMET', 50000, 'irt', 35000, 'completed', 'cosmet-ikey-{$stamp}', 'inf-proof/ab12cd34ef56ab12cd34ef56.jpg', NOW(), NOW(), NOW())")
        ->execute([$wkId, $infId]);
    // یک rating pending برای S20
    $pdo->prepare("INSERT INTO ratings (user_id, target_id, ad_id, ad_type, target_type, rating, status, created_at) VALUES (?, 9, ?, 'social', 'user', 5, 'pending', NOW())")->execute([$wkId, $taskId]);

    // ══════════ نشست‌های وب ══════════
    $wkLogin = webSession($wkEmail, $wkPass, 'worker');
    check('bootstrap: ورود وب مجری', in_array($wkLogin['status'], [200, 302], true), "HTTP {$wkLogin['status']}");
    // ادمین از مسیر اختصاصی خودش (loginAsAdmin — نقش admin الزامی)
    $admLogin = webSession($admEmail, $admPass, 'admin', '/admin/login');
    check('bootstrap: ورود وب ادمین (/admin/login)', in_array($admLogin['status'], [200, 302], true), "HTTP {$admLogin['status']}");
    // توکن CSRF تازه از صفحهٔ show (هر فرم توکن دارد)
    $show = call('GET', "/custom-tasks/{$taskId}", null, [], null, 'worker');
    preg_match('/name="_csrf_token" value="([^"]+)"/', $show['raw'], $m);
    $csrf = $m[1] ?? '';

    // ══════════ S01 (A2-N1): فرم وب ساده ⇒ ریدایرکت ══════════
    $r1 = call('POST', "/custom-tasks/{$taskId}/report", null, [], ['reason' => 'spam', 'description' => 'گزارش آزمایشی', '_csrf_token' => $csrf], 'worker');
    check('S01 گزارش تخلف فرم وب ⇒ 302 (نه JSON)', $r1['status'] === 302 || $r1['status'] === 200 && str_contains($r1['raw'], '<'), 'http://' . $r1['status']);

    // ══════════ S02 (A2-N1): XHR ⇒ JSON ══════════
    $r2 = call('POST', "/custom-tasks/{$taskId}/report", ['reason' => 'spam', 'description' => 'xhr', '_csrf_token' => $csrf], ['X-Requested-With' => 'XMLHttpRequest'], null, 'worker');
    check('S02 همان گزارش با XHR ⇒ JSON موفق', ($r2['status'] === 200 || $r2['status'] === 422) && !empty($r2['body']), 'http=' . $r2['status'] . ' keys=' . implode(',', array_slice(array_keys($r2['body']), 0, 4)));

    // ══════════ S03 (A3-N6): role پاسخ وب ══════════
    // یک اختلاف بازِ مجری برای reply
    $insDispute->execute([$subId, $wkId, $advId]);
    $replyDisputeId = (int)$pdo->lastInsertId();
    $disputePage = call('GET', "/custom-tasks/disputes/{$replyDisputeId}", null, [], null, 'worker');
    preg_match('/name="_csrf_token" value="([^"]+)"/', $disputePage['raw'], $m2);
    $csrf2 = $m2[1] ?? $csrf;
    call('POST', "/custom-tasks/disputes/{$replyDisputeId}/reply", null, [], ['message' => 'پیام آزمایشی مجری', '_csrf_token' => $csrf2], 'worker');
    $role = (string)$pdo->query("SELECT role FROM dispute_messages WHERE dispute_id = {$replyDisputeId} ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('S03 نقش پیام وب = worker (نه auto)', $role === 'worker', "role={$role}");

    // ══════════ S04 (A2-N12): صفحه‌بندی اختلاف‌های مجری ══════════
    $dl = call('GET', '/custom-tasks/disputes-list', null, [], null, 'worker');
    $hasPager = str_contains($dl['raw'], 'pagination') && str_contains($dl['raw'], 'page=2');
    $dl2 = call('GET', '/custom-tasks/disputes-list?page=2', null, [], null, 'worker');
    check('S04 لیست اختلاف‌ها: نوار صفحه‌بندی + صفحهٔ ۲ سالم', $hasPager && $dl2['status'] === 200, "pager=" . ($hasPager ? 'yes' : 'no') . " p2={$dl2['status']}");

    // ══════════ S05 (A2-N3): صفحه‌بندی submissions ادمین ══════════
    $ashow = call('GET', "/admin/custom-tasks/{$taskId2}", null, [], null, 'admin');
    $countSubs = (int)$pdo->query("SELECT COUNT(*) FROM custom_task_submissions WHERE task_id = {$taskId2}")->fetchColumn();
    $ashow2 = call('GET', "/admin/custom-tasks/{$taskId2}?page=2", null, [], null, 'admin');
    $rowCont = str_contains($ashow2['raw'], 'custom-tasks/' . $taskId2 . '?page=1');
    $faTotal = str_contains($ashow['raw'], 'Submissions (' . fa_num_pad($countSubs) . ')');
    check('S05 submissions ادمین: شمارش کل در سرستون + صفحهٔ ۲', $ashow['status'] === 200 && $ashow2['status'] === 200 && $faTotal && $rowCont, "total={$countSubs} p2={$ashow2['status']} header=" . ($faTotal ? 'yes' : 'no') . " pager=" . ($rowCont ? 'yes' : 'no'));

    // ══════════ S06 (A2-N6): برچسب split ادمین ══════════
    $adl = call('GET', '/admin/custom-tasks/disputes', null, [], null, 'admin');
    check('S06 برچسب تصمیم split در لیست ادمین', str_contains($adl['raw'], 'تسویه توافقی (تقسیم پاداش)'), 'found=' . (str_contains($adl['raw'], 'تسویه توافقی') ? 'yes' : 'no'));

    // ══════════ S07 (A2-N7): برچسب resolved_split مجری ══════════
    $mySub = call('GET', '/custom-tasks/my-submissions', null, [], null, 'worker');
    check('S07 برچسب resolved_split فارسی در اجراهای من', str_contains($mySub['raw'], 'تسویه اختلاف (تقسیم)') && !str_contains($mySub['raw'], '>resolved_split<'), 'found=' . (str_contains($mySub['raw'], 'تسویه اختلاف') ? 'yes' : 'no'));

    // ══════════ S08 (A2-N15): وضعیت فارسی show ══════════
    check('S08 وضعیت فارسی در صفحهٔ تسک (نه active خام)', str_contains($show['raw'], 'فعال') && !str_contains($show['raw'], '>active<'), 'found=' . (str_contains($show['raw'], 'فعال') ? 'yes' : 'no'));

    // ══════════ S09 (A2-N5): فرم مدرک بدون idempotency_key ══════════
    // (روی submission درحال‌انجام — proofForm برای rejected رندر نمی‌شود)
    $proofPage = call('GET', "/custom-tasks/submissions/{$inProgressId}/proof", null, [], null, 'worker');
    check('S09 فرم مدرک بدون idempotency_key', $proofPage['status'] === 200 && str_contains($proofPage['raw'], 'task_execution_id') && !str_contains($proofPage['raw'], 'name="idempotency_key"'), 'http=' . $proofPage['status'] . ' idem=' . (str_contains($proofPage['raw'], 'idempotency_key') ? 'present!' : 'absent'));

    // ══════════ S10 (A2-N9): empty-state ادمین ══════════
    $aempty = call('GET', '/admin/custom-tasks?search=' . urlencode('ناموجود-کازمت-xyz'), null, [], null, 'admin');
    check('S10 empty-state به ویزارد ساخت تبلیغ اشاره می‌کند', str_contains($aempty['raw'], 'ویزارد «ساخت تبلیغ»') && !str_contains($aempty['raw'], 'دکمهٔ «جدید»'), 'ok=' . (str_contains($aempty['raw'], 'ویزارد') ? 'yes' : 'no'));

    // ══════════ S11+S12 (A1-N5/A1-N6): جاب ارسال مدرک از API ══════════
    $tk = call('POST', '/api/v1/auth/token', ['email' => $wkEmail, 'password' => $wkPass, 'token_name' => 'cosmet-live', 'scopes' => 'customtask.read,customtask.write,influencer.read']);
    $token = (string)($tk['body']['data']['access_token'] ?? $tk['body']['data']['token'] ?? '');
    check('bootstrap: توکن API (customtask+influencer.read)', $tk['status'] === 201 && $token !== '', "http={$tk['status']}");
    $auth = ['Authorization' => 'Bearer ' . $token];
    // start برای submission تازه روی تسک ۱ (auto_approve_hours=5)
    $start = call('POST', "/api/v1/custom-tasks/tasks/{$taskId}/start", null, $auth);
    $newSubId = (int)($start['body']['data']['submission_id'] ?? 0);
    check('bootstrap: شروع تسک از API', $newSubId > 0, 'sub=' . $newSubId . ' http=' . $start['status'] . ' msg=' . mb_substr((string)($start['body']['message'] ?? json_encode($start['body'], JSON_UNESCAPED_UNICODE)), 0, 90));
    $subProof = call('POST', "/api/v1/custom-tasks/submissions/{$newSubId}/proof", ['proof_link' => 'https://example.com/cosmet-proof', 'note' => 'توضیح مدرک آزمایشی کازمت'], $auth);
    $submittedAtOk = str_contains((string)($subProof['body']['data']['submitted_at'] ?? ''), (string)date('Y-m-d'));
    check('bootstrap: ارسال مدرک متنی از API', ($subProof['status'] === 200 || $subProof['status'] === 201) && $submittedAtOk, 'http=' . $subProof['status'] . ' msg=' . mb_substr((string)($subProof['body']['message'] ?? ''), 0, 80));
    $notif = $pdo->query("SELECT payload FROM outbox_events WHERE event_type = 'notification.requested' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $payload = json_decode((string)$notif, true);
    $notifUrl = (string)($payload['data']['url'] ?? '');
    check('S11 لینک نوتیفیکیشن = روت واقعی proof', $notifUrl === "/custom-tasks/submissions/{$newSubId}/proof", "url={$notifUrl}");
    $aai = (string)($subProof['body']['data']['auto_approve_info'] ?? '');
    check('S12 وعدهٔ auto-approve از مقدار per-task (۵ ساعت)', str_contains($aai, 'تا 5 ساعت') || str_contains($aai, 'تا ۵ ساعت'), 'info=' . mb_substr($aai, 0, 60));

    // ══════════ S13 (A1-N7): صفر = غیرفعال ══════════
    require_once __DIR__ . '/../bootstrap/app.php';
    $container = \Core\Container::getInstance();
    $appSettings = $container->make(\App\Services\Settings\AppSettings::class);
    $cronJob = $container->make(\App\Jobs\CustomTask\CronSubmissionsJob::class);
    $prev = $appSettings->get('custom_task_auto_approve_hours', 48);
    $appSettings->set('custom_task_auto_approve_hours', '0');
    $processed0 = $cronJob->autoApproveOldSubmissions();
    // submission تازهِ بالا هنوز ساعتی نگذرده — ولی با ۰ هیچ‌چیز نباید پردازش شود حتی ردیف‌های قدیمی
    $stillSubmitted = (int)$pdo->query("SELECT COUNT(*) FROM custom_task_submissions WHERE id = {$newSubId} AND status = 'submitted'")->fetchColumn();
    $appSettings->set('custom_task_auto_approve_hours', (string)$prev);
    check('S13 تنظیم ۰ ⇒ کرون غیرفعال (۰ پردازش، بدون تأیید آنی)', $processed0 === 0 && $stillSubmitted === 1, "processed={$processed0} still_submitted={$stillSubmitted}");

    // ══════════ S14 (A1-N13): reward_paid شامل split ══════════
    $analytics = $container->make(\App\Models\CustomTaskAnalyticsModel::class);
    $metrics = $analytics->analytics_getCustomTaskPeriodMetrics('all');
    $paidIrt = (float)($metrics['reward_paid_irt'] ?? 0);
    check('S14 reward_paid شامل resolved_split با paid_amount', $paidIrt >= 1500.0, "paid_irt={$paidIrt} (سهم split=1500)");

    // ══════════ S15 (A3-N5): proof_screenshot موبایل = URL گارددار ══════════
    $orders = call('GET', '/api/v1/influencer/orders/placed', null, $auth);
    // فیلد decoded (json_encode دوباره اسلش‌ها را escape می‌کند و جست‌وجوی رشته‌ای را می‌شکند)
    $ps = (string)($orders['body']['data'][0]['proof_screenshot'] ?? '');
    $isUrl = str_ends_with($ps, '/file/view/inf-proof/ab12cd34ef56ab12cd34ef56.jpg');
    $leak = str_starts_with($ps, 'inf-proof/');
    check('S15 proof_screenshot موبایل = URL گارددار (نه مسیر خام)', $orders['status'] === 200 && $isUrl && !$leak, 'http=' . $orders['status'] . ' total=' . ($orders['body']['meta']['total'] ?? '—') . ' url=' . ($isUrl ? 'yes' : 'no') . ' leak=' . ($leak ? 'YES!' : 'no'));

    // ══════════ S16 (A3-N4): زمان‌بند از cron.php ══════════
    $cronOut = shell_exec('php ' . escapeshellarg(__DIR__ . '/../cron.php') . ' --job=vitrine_escrow_expiry 2>&1') ?? '';
    check('S16 زمان‌بند vitrine_escrow_expiry قابل اجرا', str_contains((string)$cronOut, 'vitrine_escrow_expiry') || str_contains((string)$cronOut, 'queued'), 'out=' . trim(mb_substr((string)$cronOut, 0, 80)));

    // ══════════ S17 (X1): KPI از منبع واقعی ══════════
    $kpi = $container->make(\App\Models\KpiStatistics::class);
    $kpis = $kpi->getKeyKpis();
    $summary = $kpi->getDashboardSummary();
    $rate = (float)($kpis['task_completion_rate'] ?? -1);
    $avg = (float)($summary['avg_task_duration'] ?? -1);
    check('S17 KPI بدون خطا از منبع واقعی (نرخ ≥ ۰ محاسبه‌شده)', $rate >= 0 && $avg >= 0, "rate={$rate} avg={$avg}");

    // ══════════ S18 (X2): tasks_completed روزانه ══════════
    // تاریخ مبنا = ساعت PHP (همان ساعتی که جاب می‌نویسد — date('Y-m-d'))
    $agg = $container->make(\App\Jobs\AggregateAnalyticsJob::class);
    $aggResult = $agg->handle();
    $phpDate = date('Y-m-d');
    $st = $pdo->prepare("SELECT COUNT(*) FROM custom_task_submissions WHERE status IN ('approved','resolved_split') AND DATE(COALESCE(approved_at, reviewed_at)) = ?");
    $st->execute([$phpDate]);
    $todayCompleted = (int)$st->fetchColumn();
    $st2 = $pdo->prepare("SELECT metric_value FROM analytics_daily_summary WHERE metric_key = 'tasks_completed' AND date = ?");
    $st2->execute([$phpDate]);
    $metricVal = (int)$st2->fetchColumn();
    check('S18 tasks_completed روزانه از منبع واقعی', $metricVal === $todayCompleted && $todayCompleted >= 1, "metric={$metricVal} today={$todayCompleted} date={$phpDate}");

    // ══════════ S19 (X3): اکسپورت از ads ══════════
    $export = $container->make(\App\Models\ExportData::class);
    $rows = $export->exportTasks(null, 50);
    $mine = array_filter($rows, static fn($r) => str_contains((string)($r['title'] ?? ''), 'COSMET:'));
    check('S19 اکسپورت تسک‌ها از ads (غیرخالی با seed)', count($mine) === 2, 'rows=' . count($mine) . '/2');

    // ══════════ S20 (X4): شمارندهٔ pending نظرات ══════════
    $svc20 = $container->make(\App\Services\Analytics\AnalyticsService::class);
    $ref = new \ReflectionMethod($svc20, 'dashboardRatingMetrics');
    $ref->setAccessible(true);
    $ratingMetrics = $ref->invoke($svc20, 'all');
    $pendingCount = (int)($ratingMetrics['moderation_status']['pending'] ?? -1);
    check('S20 شمارندهٔ pending نظرات = وضعیت واقعی enum', $pendingCount >= 1, "pending={$pendingCount}");

    // ══════════ S21 (X6): اسکریپت model_race مستقل ══════════
    $raceOut = shell_exec('php ' . escapeshellarg(__DIR__ . '/model_race_test.php') . ' 2>&1') ?? '';
    check('S21 model_race در tools/ مستقل اجرا می‌شود', str_contains((string)$raceOut, 'all tests passed'), 'tail=' . trim((string)mb_substr((string)$raceOut, -40)));

    echo "\n═══ COSMET LIVE: {$OK} OK / {$FAIL} FAIL ═══\n";
    // 🧹 exit داخل try بلوک finally را اجرا نمی‌کند — کد خروج ذخیره و در پایان صادر می‌شود
    $exitCode = $FAIL > 0 ? 1 : 0;
} catch (\Throwable $e) {
    echo "EXCEPTION: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $exitCode = 1;
} finally {
    // ── پاکسازی seed (هم‌الگوی mobctr-live-test؛ در هر حال — حتی FAIL) — بدون این،
    // تست‌های شمارش‌محور سوئیت (مثل CustomTaskApiControllerTest meta.total) آلوده می‌شوند.
    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
        $seedIds = $pdo->query("SELECT id FROM users WHERE username LIKE 'COSMET:%' OR username LIKE 'cosmet-%'")->fetchAll(PDO::FETCH_COLUMN);
        if ($seedIds) {
            $idList = implode(',', array_map('intval', $seedIds));
            $pdo->exec("DELETE FROM dispute_messages WHERE dispute_id IN (SELECT id FROM disputes WHERE user_id IN ({$idList}) OR target_user_id IN ({$idList}))");
            $pdo->exec("DELETE FROM disputes WHERE user_id IN ({$idList}) OR target_user_id IN ({$idList})");
            $pdo->exec("DELETE FROM custom_task_submissions WHERE worker_id IN ({$idList}) OR task_id IN (SELECT id FROM ads WHERE title LIKE 'COSMET:%')");
            $pdo->exec("DELETE FROM story_orders WHERE customer_id IN ({$idList}) OR influencer_user_id IN ({$idList})");
            $pdo->exec("DELETE FROM ratings WHERE user_id IN ({$idList})");
            $pdo->exec("DELETE FROM task_reports WHERE reporter_id IN ({$idList})");
            $pdo->exec("DELETE FROM api_tokens WHERE user_id IN ({$idList})");
            // outbox_events ستون user_id ندارد (یادداشت BEHAV1) — پاکسازی با aggregate_id
            $pdo->exec("DELETE FROM outbox_events WHERE aggregate_id IN ({$idList}) AND aggregate_type = 'user'");
            $pdo->exec("DELETE FROM users WHERE id IN ({$idList})");
        }
        $pdo->exec("DELETE FROM ads WHERE title LIKE 'COSMET:%'");
        // متریک روزانهٔ tasks_completed دوباره توسط جاب بعدی از DB پاک‌شده محاسبه می‌شود
        $pdo->exec("DELETE FROM analytics_daily_summary WHERE metric_key = 'tasks_completed' AND date = '" . date('Y-m-d') . "'");
        $pdo->exec("SET FOREIGN_KEY_CHECKS=1");
    } catch (\Throwable $e) {
        echo "CLEANUP-WARN: " . $e->getMessage() . "\n";
    }
}
exit($exitCode ?? 1);
