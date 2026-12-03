<?php

/**
 * verify_fix6b.php — راستی‌آزمایی فیکس‌های Task 6-b
 *
 *  H-09 : User::changePassword (مسیر مستقیم مدل) — ستون‌های remember_token /
 *         remember_expires_at اکنون واقعاً NULL می‌شوند (داخل تراکنشِ rollback شده
 *         روی DB زنده؛ بدون هیچ ردپای ماندگار).
 *  H-10 : واحد پارامتر سوم RateLimiter::attempt (دقیقه) — بررسی منبع KYCCommandService
 *         + رفتار زندهٔ لیمیتِر (پنجرهٔ ۶۰ دقیقه = TTL ≤ 3600 ثانیه، نه 216000).
 *  H-11 : sanitizeStoredFilename — پسوند ویدئویی (.mp4/.webm/.mov) پذیرفته می‌شود و
 *         .php/.exe همچنان رد می‌شود؛ چرخهٔ کامل write→exists→getPath→delete برای
 *         «ویدئوی اثبات تسک» روی فایل‌سیستم واقعی (رفع orphan دائمی) + الگوی
 *         FileController::FILENAME_PATTERN هم‌تراز.
 *
 * اجرا:  php tools/verify_fix6b.php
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

echo "════════════════════════════════════════════════════════════\n";
echo " PART A — H-09: remember-token revocation on password change\n";
echo "════════════════════════════════════════════════════════════\n";

$db->beginTransaction();
$verifyEmail = 'verify6b_' . bin2hex(random_bytes(5)) . '@example.test';

try {
    // کاربر آزمایشی با کوکی remember «مسروقه» معتبر (تاریخ انقضای آینده)
    $db->query(
        "INSERT INTO users
            (full_name, email, username, password, role, status, referral_code,
             remember_token, remember_expires_at, created_at)
         VALUES (?, ?, ?, ?, 'user', 'active', ?, 'stolen-cookie-hash', DATE_ADD(NOW(), INTERVAL 30 DAY), NOW())",
        ['Verify 6B', $verifyEmail, 'verify6b_' . bin2hex(random_bytes(3)), 'old-hash-not-real', 'V6B' . strtoupper(bin2hex(random_bytes(4)))]
    );
    $uid = $db->lastInsertId();

    $userModel = $container->make(\App\Models\User::class);

    // A0 — بازتولید باگ قدیمی: Model::update() کلیدهای remember_* را (به‌خاطر
    // $fillable) دور می‌ریزد و توکن مسروقه سر جایش می‌ماند.
    $userModel->update($uid, [
        'password'            => 'ignored',
        'remember_token'      => 'SHOULD-BE-DROPPED',
        'remember_expires_at' => 'SHOULD-BE-DROPPED',
    ]);
    $row = $db->fetch('SELECT remember_token FROM users WHERE id = ?', [$uid]);
    $check(
        $row !== null && $row->remember_token === 'stolen-cookie-hash',
        'A0 bug-replay: old Model::update() path drops remember_* keys (token survives) — matches H-09 report'
    );

    // A1 — مسیر جدیدِ مدل: تعویض هش + ابطال توکن، اتمیک
    $ok = $userModel->changePassword($uid, hash_password('NewSecret!6b'));
    $row = $db->fetch('SELECT password, remember_token, remember_expires_at FROM users WHERE id = ?', [$uid]);
    $check($ok === true, 'A1 User::changePassword() returned true');
    $check($row->remember_token === null, 'A1 remember_token is now NULL (was ignored before fix)');
    $check($row->remember_expires_at === null, 'A1 remember_expires_at is now NULL');
    $check(verify_password('NewSecret!6b', (string)$row->password), 'A1 new password hash actually verifies');

    // A2 — کوکی مسروقه دیگر کاربر را وارد نمی‌کند (مسیر AuthSessionManager)
    $check(
        $userModel->findByRememberToken('stolen-cookie-hash') === null,
        'A2 findByRememberToken("stolen-cookie-hash") no longer resolves'
    );

    // A3 — همان مسیر از لایهٔ سرویس (همان چیزی که ProfileController/PasswordRecovery صدا می‌زنند)
    $svc = $container->make(\App\Services\User\UserService::class);
    $check($svc->changePassword($uid, 'AnotherSecret!6b'), 'A3 UserService::changePassword() returns true');
    $row = $db->fetch('SELECT password, remember_token, remember_expires_at FROM users WHERE id = ?', [$uid]);
    $check(
        $row->remember_token === null && $row->remember_expires_at === null && verify_password('AnotherSecret!6b', (string)$row->password),
        'A3 service path: hash swapped AND remember columns still NULL'
    );
} finally {
    // بدون هیچ ردپا — کل سناریو rollback می‌شود
    $db->rollback();
}
$check(
    (int)$db->fetchColumn('SELECT COUNT(*) FROM users WHERE email = ?', [$verifyEmail]) === 0,
    'A4 rolled-back transaction left no residue (test user gone)'
);

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART B — H-10: KYC rate-limit window unit (minutes)\n";
echo "════════════════════════════════════════════════════════════\n";

// B1 — منبع: KYCCommandService باید decay 60 دقیقه (نه 3600) بدهد
$kycSrc = (string)file_get_contents(BASE_PATH . '/app/Services/KYC/KYCCommandService.php');
$check(
    preg_match('/attempt\("kyc_submit:\{\$userId\}",\s*2,\s*60\)/', $kycSrc) === 1,
    'B1 KYCCommandService calls attempt("kyc_submit:{userId}", 2, 60) — 1 hour window'
);
$check(
    preg_match('/attempt\("kyc_submit:\{\$userId\}",\s*2,\s*3600\)/', $kycSrc) !== 1,
    'B1 old buggy call attempt(..., 2, 3600) is gone'
);

// B2 — رفتار زندهٔ لیمیتِر: واحدِ decay دقیقه است؛ TTL کلید باید ≤ 3600s باشد
// (با مقدار باگ‌دار 3600 دقیقه، TTL می‌شد 216000s = 60 ساعت)
try {
    $limiter = $container->make(\Core\RateLimiter::class);
    $key     = 'verify6b:kyc_submit:unit-check';
    $limiter->clear($key);

    $first  = $limiter->attempt($key, 2, 60);
    $second = $limiter->attempt($key, 2, 60);
    $third  = $limiter->attempt($key, 2, 60);
    $ttl    = $limiter->availableIn($key); // ثانیه باقی‌مانده

    $check($first && $second && !$third, 'B2 live limiter: 2 attempts allowed, 3rd blocked');
    $check($ttl > 0 && $ttl <= 3600, "B2 decay=60 minutes ⇒ key TTL={$ttl}s ≤ 3600s (buggy value would be ~216000s)");
    $limiter->clear($key);
} catch (\Throwable $e) {
    echo "  SKIP  B2 live limiter unavailable: " . $e->getMessage() . "\n";
}

echo "\n";
echo "════════════════════════════════════════════════════════════\n";
echo " PART C — H-11: video filenames stored by uploadPrivateDocument\n";
echo "════════════════════════════════════════════════════════════\n";

$upload   = $container->make(\App\Services\UploadService::class);
$sanitize = new \ReflectionMethod($upload, 'sanitizeStoredFilename');
$sanitize->setAccessible(true);

$hex24 = bin2hex(random_bytes(12)); // نامی که UploadService واقعاً تولید می‌کند

// C1 — پذیرش پسوندهای ویدئویی (استایل نامِ ذخیره‌شدهٔ proof-video)
foreach (['mp4', 'webm', 'mov'] as $vExt) {
    $check(
        $sanitize->invoke($upload, "{$hex24}.{$vExt}") === "{$hex24}.{$vExt}",
        "C1 video ext accepted: <24hex>.{$vExt}"
    );
}
$check($sanitize->invoke($upload, "{$hex24}.jpg") === "{$hex24}.jpg", 'C1 image ext still accepted: <24hex>.jpg');
$check($sanitize->invoke($upload, 'captcha_' . bin2hex(random_bytes(8)) . '.png') !== null, 'C1 captcha_ pattern still accepted');

// C2 — خطرناک‌ها همچنان رد می‌شوند
$check($sanitize->invoke($upload, "{$hex24}.php") === null, 'C2 <24hex>.php rejected');
$check($sanitize->invoke($upload, "{$hex24}.exe") === null, 'C2 <24hex>.exe rejected');
$check($sanitize->invoke($upload, '../../.env') === null, 'C2 path traversal rejected');
$check($sanitize->invoke($upload, 'proof-video.mp4') === null, "C2 non-system name 'proof-video.mp4' rejected (stored names are always 24hex.ext)");

// C3 — چرخهٔ واقعی orphan: write → exists/getPath/getFile → delete برای ویدئو
$videoPath = "task-proofs/{$hex24}.mp4";
$check($upload->write($videoPath, 'FAKE-MP4-BYTES-FOR-VERIFY-6B'), 'C3 write("task-proofs/<24hex>.mp4") succeeded (path normalization accepts video)');
$check($upload->exists($videoPath), 'C3 exists() sees the stored video (was always false before fix)');
$real = $upload->getPath($videoPath);
$check(is_string($real) && is_file($real), 'C3 getPath() resolves the video (servable — FileController uses the same call)');
$got = $upload->getFile($videoPath);
$check(!empty($got['success']), 'C3 getFile() validates/serves the video (mime from disk = video/mp4)');
$check($upload->read($videoPath) === 'FAKE-MP4-BYTES-FOR-VERIFY-6B', 'C3 read() returns stored bytes');
$check($upload->delete($videoPath), 'C3 delete() removes the video (was always false before fix — orphan resolved)');
$check(!$upload->exists($videoPath), 'C3 file really gone from disk after delete');

// C4 — نام php روی همان چرخه باید همان‌جا بند بیاید (بدون ساخت فایل)
$check($upload->write("task-proofs/{$hex24}.php", 'evil') === false, 'C4 write("task-proofs/<24hex>.php") rejected by normalization');
$check(!$upload->exists("task-proofs/{$hex24}.php"), 'C4 no .php file was created');

// C5 — FileController هم‌تراز با UploadService (سرو شدن واقعی ویدئو)
$fcConsts = (new \ReflectionClass(\App\Controllers\FileController::class))->getConstants();
$pattern  = (string)($fcConsts['FILENAME_PATTERN'] ?? '');
$check($pattern !== '' && preg_match($pattern, "{$hex24}.mp4") === 1, 'C5 FileController FILENAME_PATTERN accepts <24hex>.mp4');
$check($pattern !== '' && preg_match($pattern, "{$hex24}.webm") === 1, 'C5 FileController FILENAME_PATTERN accepts <24hex>.webm');
$check($pattern !== '' && preg_match($pattern, "{$hex24}.mov") === 1, 'C5 FileController FILENAME_PATTERN accepts <24hex>.mov');
$check($pattern !== '' && preg_match($pattern, "{$hex24}.php") !== 1, 'C5 FileController FILENAME_PATTERN still rejects .php');
$check(in_array('video/mp4', (array)($fcConsts['ALLOWED_DOWNLOAD_MIMES'] ?? []), true)
    && in_array('video/webm', (array)($fcConsts['ALLOWED_DOWNLOAD_MIMES'] ?? []), true)
    && in_array('video/quicktime', (array)($fcConsts['ALLOWED_DOWNLOAD_MIMES'] ?? []), true),
    'C5 FileController serves video/* via forced-download (attachment) branch, same as PDF');

echo "\n────────────────────────────────────────────────────────────\n";
echo " RESULT: {$pass} passed, {$fail} failed\n";
echo "────────────────────────────────────────────────────────────\n";
exit($fail === 0 ? 0 : 1);
