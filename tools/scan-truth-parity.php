<?php
/**
 * scan-truth-parity.php — FIX-X84: گیت هم‌راستاسازی قواعد «دو منبع حقیقت»
 * ---------------------------------------------------------------------------
 * زمینه (راندهای ۲۳/۲۴): کلاس‌های باگ تکرارشونده که از ناهم‌راستایی دو منبع
 * حقیقت می‌آیند — X73 (نقشهٔ StateMachineService ↔ نقشهٔ مدل CryptoDeposit)،
 * X75 (الزام validator ↔ فیلدهایی که UI واقعاً می‌فرستد)، X83 (ویو/متد مردهٔ
 * اعلان‌ها با کلیدهای متفاوت)، X76 (دو مسیر تأیید برداشت با مهرهای متفاوت).
 *
 * این گیت سه بررسی خودکار می‌کند و با کد خروج ۱ در صورت نقض، شکست می‌خورد:
 *
 *   A) توازن گذار وضعیت‌ها: نقشهٔ گذار هر مدل (ثابت TRANSITIONS یا آرایهٔ
 *      درون‌خطی) باید با نقشهٔ StateMachineService برای همان entity برابر باشد.
 *
 *   B) متد عمومی مردهٔ کنترلر: هر متد public کنترلرها باید در routes یا
 *      هر جای پروژه ارجاع داشته باشد (کشف خودکار کلاس X83).
 *      فرار موجه: کامنت @gate-ok بالای متد + توضیح.
 *
 *   C) [اطلاعاتی] فیلد required در validator که هیچ ویو/JS آن را ارسال
 *      نمی‌کند — کاندیدای الگوی X75؛ نیازمند بازبینی انسانی.
 *
 * استفاده: php tools/scan-truth-parity.php
 */

declare(strict_types=1);

$ROOT = dirname(__DIR__);
$FAIL = 0;
$PASS = 0;
$INFO = 0;

function ok(string $msg): void    { global $PASS; $PASS++; echo "  [PASS]      {$msg}\n"; }
function fail(string $msg): void  { global $FAIL; $FAIL++; echo "  [FAIL]      {$msg}\n"; }
function info(string $msg): void  { global $INFO; $INFO++; echo "  [CANDIDATE] {$msg}\n"; }

/** استخراج یک بلوک PHP آرایه از متن — توکنایزر-محور (FIX-R36-W3 F-A24b-10) */
function extract_php_array_block(string $src, string $anchor, int $offset = 0): ?array
{
    // FIX-R36-W3 (F-A24b-10): اسکنر دستیِ قبلی (شمارش [ ] + in-string) کامنت و
    // heredoc را نمی‌شناخت — یک «'» داخل کامنت می‌توانست scan را desync کند و span
    // ناخواسته‌ای دستِ eval بدهد. اکنون تطبیق anchor و جمع‌کردن literal در سطح
    // توکن انجام می‌شود (PhpToken) و هر span خارج از allowlistِ literal-آرایه
    // ⇒ null بدون هیچ eval.
    if (!class_exists(\PhpToken::class)) return null;
    $all = \PhpToken::tokenize($src);

    $skip = fn($t) => $t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG]);

    // امضای anchor: توکن‌سازی خود anchor و تطبیق توکن‌به‌توکن (به‌جز whitespace/comment)
    $aTokens = \PhpToken::tokenize('<?php ' . $anchor);
    $aSig = [];
    foreach ($aTokens as $t) {
        if ($skip($t)) continue;
        $aSig[] = $t->text;
    }
    if ($aSig === []) return null;

    $sig = [];
    foreach ($all as $i => $t) {
        if ($skip($t)) continue;
        $sig[] = [$i, $t->text];
    }

    $n = count($aSig);
    $startIdx = -1;
    foreach ($sig as $k => [$idx, $text]) {
        if ($all[$idx]->pos < $offset) continue;
        if ($k + $n > count($sig)) break;
        $match = true;
        for ($j = 0; $j < $n; $j++) {
            if ($sig[$k + $j][1] !== $aSig[$j]) { $match = false; break; }
        }
        if ($match) { $startIdx = $sig[$k + $n - 1][0]; break; } // آخرین توکن anchor
    }
    if ($startIdx < 0) return null;

    // اولین '[' بعد از anchor — هر چیز غیر whitespace/comment دیگری ⇒ الگوی مستند نیست
    $open = -1;
    for ($i = $startIdx + 1, $m = count($all); $i < $m; $i++) {
        if ($all[$i]->text === '[') { $open = $i; break; }
        if (!$skip($all[$i])) return null;
    }
    if ($open < 0) return null;

    // جمع‌کردن توکن‌ها تا بستن عمق ۰ + گارد allowlist literal-آرایه
    $allowedSingles = ['[', ']', '(', ')', ',', '=>', '-'];
    $allowedIdents = ['true', 'false', 'null', 'array'];
    $literal = '';
    $depth = 0;
    for ($i = $open, $m = count($all); $i < $m; $i++) {
        $t = $all[$i];
        if ($t->text === '[') {
            $depth++;
        } elseif ($t->text === ']') {
            $depth--;
            if ($depth === 0) { $literal .= ']'; break; }
        }
        if ($t->is([T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_WHITESPACE])) {
            // مجاز
        } elseif ($t->is(T_STRING)) {
            if (!in_array(strtolower($t->text), $allowedIdents, true)) return null;
        } elseif (!in_array($t->text, $allowedSingles, true) && !$t->is(T_DOUBLE_ARROW) && !$t->is(T_ARRAY)) {
            return null;
        }
        $literal .= $t->text;
    }
    if ($depth !== 0 || $literal === '') return null;
    try {
        $val = eval('return ' . $literal . ';');
        return is_array($val) ? $val : null;
    } catch (\Throwable $e) {
        return null;
    }
}

echo "═══ بررسی A — توازن گذار وضعیت‌ها (StateMachineService ↔ مدل‌ها) ═══\n";

$svcSrc = file_get_contents($ROOT . '/app/Services/StateMachineService.php');
$svcConstMap = [
    'social_ad'              => 'SOCIAL_AD_TRANSITIONS',
    'vitrine_listing'        => 'VITRINE_TRANSITIONS',
    'influencer_profile'     => 'INFLUENCER_TRANSITIONS',
    'dispute'                => 'DISPUTE_TRANSITIONS',
    'withdrawal'             => 'WITHDRAWAL_TRANSITIONS',
    'kyc'                    => 'KYC_TRANSITIONS',
    'lottery'                => 'LOTTERY_TRANSITIONS',
    'custom_task'            => 'CUSTOM_TASK_TRANSITIONS',
    'custom_task_submission' => 'CUSTOM_TASK_SUBMISSION_TRANSITIONS',
    'investment'             => 'INVESTMENT_TRANSITIONS',
    'prediction_game'        => 'PREDICTION_GAME_TRANSITIONS',
    'escrow'                 => 'ESCROW_TRANSITIONS',
    'crypto_deposit'         => 'CRYPTO_DEPOSIT_TRANSITIONS',
];
$svcMaps = [];
foreach ($svcConstMap as $entity => $const) {
    $m = extract_php_array_block($svcSrc, "const {$const} =");
    if ($m === null) { fail("ثابت {$const} در StateMachineService خوانده نشد"); continue; }
    $svcMaps[$entity] = $m;
}

// مدل‌ها با ثابت TRANSITIONS (بدون نیاز به نمونه‌سازی/DB)
$modelEntities = [
    'App\\Models\\Dispute'         => 'dispute',
    'App\\Models\\InfluencerModel' => 'influencer_profile',
    'App\\Models\\VitrineListing'  => 'vitrine_listing',
];

// مدل‌هایی که نقشه را درون‌خطی دارند (الگوی CryptoDeposit::updateStatus)
$inlineModelMaps = [
    'App\\Models\\CryptoDeposit' => ['entity' => 'crypto_deposit', 'anchor' => '$allowedTransitions ='],
];

foreach ($modelEntities as $cls => $entity) {
    if (!class_exists($cls)) { require $ROOT . '/vendor/autoload.php'; break; }
}

foreach ($modelEntities as $cls => $entity) {
    if (!class_exists($cls)) { fail("کلاس {$cls} یافت نشد"); continue; }
    $modelMap = (new ReflectionClass($cls))->getConstant('TRANSITIONS');
    if (!is_array($modelMap) || !$modelMap) { fail("{$cls}: ثابت TRANSITIONS خالی/نامعتبر"); continue; }
    $svcMap = $svcMaps[$entity] ?? null;
    if ($svcMap === null) { fail("entity «{$entity}» در StateMachineService نداریم (مدل {$cls} بی‌پوشش)"); continue; }

    $statuses = array_unique(array_merge(array_keys($modelMap), array_keys($svcMap)));
    $diffs = [];
    foreach ($statuses as $from) {
        $mTos = array_values((array)($modelMap[$from] ?? []));
        $sTos = array_values((array)($svcMap[$from] ?? []));
        sort($mTos); sort($sTos);
        if ($mTos !== $sTos) {
            $diffs[] = "{$from}: model=[" . implode(',', $mTos) . "] svc=[" . implode(',', $sTos) . "]";
        }
    }
    if ($diffs) {
        foreach ($diffs as $d) fail("{$entity} ↔ " . basename(str_replace('\\','/',$cls)) . " ناهم‌راستا → {$d}");
    } else {
        ok("{$entity}: نقشهٔ مدل و سرویس یکدست (" . count($statuses) . " وضعیت)");
    }
}

foreach ($inlineModelMaps as $cls => $meta) {
    if (!class_exists($cls)) { fail("کلاس {$cls} یافت نشد"); continue; }
    $realPath = $ROOT . '/app/Models/' . basename(str_replace('\\', '/', $cls)) . '.php';
    if (!is_file($realPath)) { fail("فایل مدل {$realPath} یافت نشد"); continue; }
    $src = file_get_contents($realPath);
    $offset = 0; $found = false;
    while (($inline = extract_php_array_block($src, $meta['anchor'], $offset)) !== null) {
        $found = true;
        $entity = $meta['entity'];
        $svcMap = $svcMaps[$entity] ?? null;
        if ($svcMap === null) { fail("{$entity}: نقشهٔ سرویس موجود نیست"); break; }
        $statuses = array_unique(array_merge(array_keys($inline), array_keys($svcMap)));
        $diffs = [];
        foreach ($statuses as $from) {
            $mTos = array_values((array)($inline[$from] ?? []));
            $sTos = array_values((array)($svcMap[$from] ?? []));
            sort($mTos); sort($sTos);
            if ($mTos !== $sTos) $diffs[] = "{$from}: model=[" . implode(',', $mTos) . "] svc=[" . implode(',', $sTos) . "]";
        }
        if ($diffs) {
            foreach ($diffs as $d) fail("{$entity} (نقشهٔ درون‌خطی {$cls}) ناهم‌راستا → {$d}");
        } else {
            ok("{$entity}: نقشهٔ درون‌خطی {$cls} با سرویس یکدست (" . count($statuses) . " وضعیت)");
        }
        break; // اولین نقشهٔ درون‌خطی کافی است
    }
    if (!$found) fail("{$cls}: نقشهٔ درون‌خطی با anchor «{$meta['anchor']}» یافت نشد");
}

echo "\n═══ بررسی B — متد عمومی مردهٔ کنترلر (کشف خودکار کلاس X83) ═══\n";

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/app/Controllers'));
$controllerFiles = [];
foreach ($rii as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php') $controllerFiles[] = $f->getPathname();
}
sort($controllerFiles);

// ایندکس متنی کل پروژه برای جستجوی ارجاع
$indexFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT));
$index = [];
foreach ($indexFiles as $f) {
    if (!$f->isFile()) continue;
    $p = $f->getPathname();
    if (strpos($p, $ROOT . '/chortke') === 0) { /* پروژهٔ اصلی */ }
    $ext = strtolower($f->getExtension());
    if (!in_array($ext, ['php','js','vue','css','html','sh'], true)) continue;
    if (strpos($p, '/vendor/') !== false || strpos($p, '/node_modules/') !== false) continue;
    if (strpos($p, '/storage/') !== false || strpos($p, '/backups/') !== false) continue;
    $index[] = $p;
}

function method_referenced(string $method, array $index): bool
{
    $q = "'" . $method . "'";
    $qd = '"' . $method . '"';
    $call = '->' . $method . '(';
    $static = '::' . $method . '(';
    foreach ($index as $p) {
        $c = file_get_contents($p);
        if (strpos($c, $call) !== false || strpos($c, $static) !== false) return true;
        // ارجاع به‌صورت رشتهٔ quoted: [X::class, 'm'] یا action('m')
        if (strpos($c, $q) !== false || strpos($c, $qd) !== false) return true;
    }
    return false;
}

$deadTotal = 0;
foreach ($controllerFiles as $file) {
    $src = file_get_contents($file);
    if (!preg_match('/class\s+(\w+)(\s+extends\s+[\w\\\\]+)?/', $src, $cm)) continue;
    $clsShort = $cm[1];
    // فقط کنترلرهای واقعی
    if (strpos($clsShort, 'Controller') === false) continue;
    $rel = str_replace($ROOT . '/', '', $file);
    // متدهای public
    if (!preg_match_all('/((?:@gate-ok[^\n]*\n\s*)+?)?public\s+function\s+(\w+)\s*\(/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
    $methods = [];
    foreach ($mm as $m) {
        $name = $m[2][0];
        $gateOk = strpos($m[0][0], '@gate-ok') !== false;
        $offset = $m[0][1];
        if (str_starts_with($name, '__')) continue; // magic/construct
        $methods[] = ['name' => $name, 'gateOk' => $gateOk, 'offset' => $offset];
    }
    if (!$methods) continue;
    $lineOf = function (int $off) use ($src) { return substr_count($src, "\n", 0, $off) + 1; };
    foreach ($methods as $m) {
        $name = $m['name'];
        // تعریف خودش را از ایندکس حذف کن: جستجو در همان فایل، تعریف را نادیده بگیر
        $refd = false;
        $call = '->' . $name . '('; $static = '::' . $name . '(';
        $q = "'" . $name . "'"; $qd = '"' . $name . '"';
        foreach ($index as $p) {
            $c = file_get_contents($p);
            $positions = [];
            foreach ([$call, $static, $q, $qd] as $needle) {
                $pos = strpos($c, $needle);
                if ($pos !== false) $positions[] = $pos;
            }
            if (!$positions) continue;
            if (realpath($p) === realpath($file)) {
                // در همان فایل: اگر تنها hit، «تعریف تابع» باشد مرجع نیست
                $defPos = strpos($c, 'function ' . $name . '(');
                $hitPos = min($positions);
                if ($defPos !== false && count($positions) === 1 && abs($hitPos - $defPos) <= strlen('function ')) {
                    continue; // فقط تعریف بود؛ در فایل‌های دیگر هم نبود
                }
            }
            $refd = true; break;
        }
        if ($refd) continue;
        if ($m['gateOk']) {
            info("{$rel}:{$lineOf($m['offset'])} — {$clsShort}::{$name}() بدون ارجاع ولی مجوز @gate-ok");
            continue;
        }
        fail("{$rel}:{$lineOf($m['offset'])} — متد عمومی مرده: {$clsShort}::{$name}() (الگوی X83 — حذف یا اتصال یا @gate-ok)");
        $deadTotal++;
    }
}

echo "\n═══ بررسی C — [اطلاعاتی] فیلد required بدون فرستندهٔ UI (الگوی X75) ═══\n";

$valDir = $ROOT . '/app/Validators/Requests';
$viewFiles = [];
$rii2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/views'));
foreach ($rii2 as $f) if ($f->isFile() && $f->getExtension() === 'php') $viewFiles[] = $f->getPathname();
$jsFiles = [];
$rii3 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/public/assets/js'));
foreach ($rii3 as $f) if ($f->isFile() && $f->getExtension() === 'js') $jsFiles[] = $f->getPathname();
$haystack = '';
foreach (array_merge($viewFiles, $jsFiles) as $p) $haystack .= file_get_contents($p);

foreach (glob($valDir . '/*.php') as $vf) {
    $src = file_get_contents($vf);
    if (!preg_match('/function\s+rules\(\)\s*:\s*array\s*\{(.*?)\n\s*\}/s', $src, $rm)) continue;
    $rulesBody = $rm[1];
    if (!preg_match_all("/'(\w+)'\s*=>\s*'([^']*)'/", $rulesBody, $fm, PREG_SET_ORDER)) continue;
    foreach ($fm as $m) {
        [$full, $field, $rule] = $m;
        if (strpos($rule, 'required') === false) continue;
        if (strpos($rule, 'nullable') !== false) continue;
        $submitted = (strpos($haystack, 'name="' . $field . '"') !== false)
            || (strpos($haystack, "name='{$field}'") !== false)
            || (strpos($haystack, "fd.append('" . $field . "'") !== false)
            || (strpos($haystack, "fd.append(\"" . $field . "\"") !== false)
            || (strpos($haystack, "'" . $field . "':") !== false)
            || (strpos($haystack, '"' . $field . '":') !== false);
        if (!$submitted) {
            info(basename($vf) . " — فیلد required «{$field}» از هیچ ویو/JS ارسال نمی‌شود (بازبینی انسانی: فراخوانی داخلی یا باگ X75)");
        }
    }
}

echo "\n════════ نتیجهٔ گیت: PASS={$PASS}  FAIL={$FAIL}  CANDIDATE={$INFO} ════════\n";
if ($FAIL > 0) {
    echo "گیت قرمز است — موارد FAIL باید اصلاح یا با @gate-ok مستند شوند.\n";
    exit(1);
}
echo "گیت سبز است.\n";
exit(0);
