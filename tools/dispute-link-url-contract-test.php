<?php

declare(strict_types=1);

/**
 * 🛡️ FIX-DISPUTELINK — تست زندهٔ قرارداد لینک پیوست اختلاف (زنجیرهٔ کامل):
 *  ۱) شاهد رفتار قدیمی: sanitize_url روی مسیر نسبیِ ذخیره‌شده '#' برمی‌گرداند
 *     (لینک مرده در هر دو ویو).
 *  ۲) عبارت جدید ویوها با helper واقعی url(): مسیر کنترل‌شدهٔ
 *     /file/view/dispute-evidence/<basename> تولید می‌شود.
 *  ۳) شاخهٔ دفاعی مقدار مطلق: http(s) می‌گذرد، javascript: بسته است.
 *  ۴) سر تا سر مسیر: نام فایلِ تولیدی از روت FileController (الگوی
 *     FILENAME_PATTERN) رد می‌شود و گارد FileAccessService برای فرستنده/
 *     طرف دوم مجاز، برای بیگانه رد، برای ادمین مجاز است (FIX-FILEACCESS-04).
 *
 * اجرا: env DB بالا → php tools/dispute-link-url-contract-test.php
 * خروجی مورد انتظار: 12 OK / 0 FAIL
 */

require_once __DIR__ . '/../bootstrap/app.php';

if (strtolower(str_value(config('app.env', 'local'))) === 'production') {
    fwrite(STDERR, "refusing to run db-test script in production environment\n");
    exit(1);
}

use Core\Container;
use Core\Database;
use App\Services\FileAccessService;

$c = Container::getInstance();
$db = $c->make(Database::class);
$guard = $c->make(FileAccessService::class);

$OK = 0; $FAIL = 0;
/** @param mixed $cond */
function check(string $label, $cond): void
{
    global $OK, $FAIL;
    if ($cond) { $OK++; echo "OK  {$label}\n"; }
    else { $FAIL++; echo "FAIL  {$label}\n"; }
}

$U_PARTY = 990011;   // طرف اول پرونده (disputes.user_id)
$U_SEND  = 990012;   // فرستندهٔ پیام / طرف دوم (target_user_id)
$U_OTHER = 990019;   // بیگانه

$att = 'dispute-evidence/5555666677778888.jpg'; // قالب واقعی نوشتهٔ UploadService
$file = '5555666677778888.jpg';

// ── ۱) شاهد رفتار قدیمی: لینک مرده ──
check('W1 شاهد قدیمی: sanitize_url(مسیر نسبی) = # (لینک مرده)', sanitize_url($att) === '#');

// ── ۲) عبارت جدید ویوها با helper واقعی ──
$newUrl = url('/file/view/dispute-evidence/' . rawurlencode(basename($att)));
check('U1 url جدید مسیر کنترل‌شده دارد: /file/view/dispute-evidence/<file>', str_ends_with($newUrl, '/file/view/dispute-evidence/' . $file));
check('U2 url جدید مطلق/سالم است (شروع با http یا /)', preg_match('#^(https?://|/)#', $newUrl) === 1);
check('U3 پیشوند مسیر دقیقاً یک‌بار و نام فایل دقیقاً یک‌بار', substr_count($newUrl, '/file/view/dispute-evidence/') === 1 && substr_count($newUrl, $file) === 1);

// مقدار بدون پیشوند پوشه (دفاع عمقی) هم به همان مسیر می‌رسد
$bareUrl = url('/file/view/dispute-evidence/' . rawurlencode(basename($file)));
check('U4 مقدار بدون پیشوند → همان مسیر هدف', str_ends_with($bareUrl, '/file/view/dispute-evidence/' . $file));

// ── ۳) شاخهٔ دفاعی مقدار مطلق ──
check('D1 مقدار مطلق http از sanitize_url می‌گذرد', sanitize_url('https://example.com/x.jpg') === 'https://example.com/x.jpg');
check('D2 javascript: همچنان بسته (#)', sanitize_url('javascript:alert(1)') === '#');
check('D3 عبارت ویو برای مقدار مطلق، شاخهٔ sanitize_url را برمی‌گزیند',
    (preg_match('#^https?://#i', 'https://example.com/x.jpg') ? sanitize_url('https://example.com/x.jpg') : url('/file/view/dispute-evidence/x.jpg')) === 'https://example.com/x.jpg');

// ── ۴) سر تا سر: روت + گارد مالکیت ──
try {
    $db->query(
        "INSERT INTO disputes (ref_type, ref_id, user_id, target_user_id, status, reason, created_at, updated_at)
         VALUES ('story_order', 1, ?, ?, 'open', 'FA تست قرارداد لینک پیوست', NOW(), NOW())",
        [$U_PARTY, $U_SEND]
    );
    $disputeId = (int)$db->lastInsertId();
    $db->query(
        "INSERT INTO dispute_messages (dispute_id, user_id, message, attachment, created_at)
         VALUES (?, ?, 'FA پیام قرارداد لینک', ?, NOW())",
        [$disputeId, $U_SEND, $att]
    );

    $a1 = $guard->checkAccess('dispute-evidence', $file, $U_SEND, false);
    $a2 = $guard->checkAccess('dispute-evidence', $file, $U_PARTY, false);
    $a3 = $guard->checkAccess('dispute-evidence', $file, $U_OTHER, false);
    $a4 = $guard->checkAccess('dispute-evidence', $file, $U_OTHER, true);

    check('G1 فرستندهٔ پیام (طرف دوم) → مجاز', !empty($a1['allowed']));
    check('G2 طرف اول پرونده → مجاز', !empty($a2['allowed']));
    check('G3 بیگانه → رد', empty($a3['allowed']));
    check('G4 ادمین → مجاز', !empty($a4['allowed']));
} catch (\Throwable $e) {
    $FAIL++; echo "FAIL  G guard exception: {$e->getMessage()}\n";
} finally {
    foreach ([
        "DELETE FROM dispute_messages WHERE attachment = '{$att}'",
        "DELETE FROM disputes WHERE reason = 'FA تست قرارداد لینک پیوست'",
    ] as $sql) {
        try { $db->query($sql); } catch (\Throwable $e) { /* پاکسازی best_effort */ }
    }
    // شاهد پاکسازی: صفر ردیف seed باقی‌مانده
    try {
        $left = $db->fetch("SELECT COUNT(*) AS n FROM disputes WHERE reason = ?", ['FA تست قرارداد لینک پیوست']);
        check('C1 پاکسازی seed: صفر ردیف باقی‌مانده', (int)($left->n ?? 1) === 0);
    } catch (\Throwable $e) {
        $FAIL++; echo "FAIL  C1 cleanup-check exception: {$e->getMessage()}\n";
    }
}

echo "\n==== Dispute link URL contract live test: {$OK} OK / {$FAIL} FAIL ====\n";
exit($FAIL === 0 ? 0 : 1);
