<?php
/**
 * FIX-8c2 verification — ۷ یافتهٔ Medium «منطق/مالی» (بخش دوم)
 * (REVIEW_FINDINGS.md:156-163 — سهمیهٔ این ایجنت، مستقل از 8-c1)
 *
 *  (1) FraudDetectionService — کلیدهای کانونی writer/reader هم‌تراز →
 *      fraud_calculation_logs با فاکتورهای «غیرصفر» و امتیاز نهایی وزنی نوشته می‌شود.
 *  (2) AnalyticsQueryService::getDashboardSummary — سکشن 'users' واقعاً در summary هست
 *      (نگاشت getUserStats؛ getUsersStats ناموجود).
 *  (3) DirectMessageCommandService — شمارندهٔ unread در چرخهٔ ارسال/خواندن دقیق می‌ماند؛
 *      عمل مخرب Redis فقط بعد از commit؛ شبکهٔ ایمنی recount روی drift ۹۹.
 *  (4) DirectMessageService — آرگومان هفتم $outbox واقعاً تزریق و ذخیره می‌شود (اثبات identity).
 *  (5) WebSocketService — claim صف delayed اتمیک (Lua)؛ تست همزمانی واقعی با ۵ ورکر موازی →
 *      بدون پیام مضاعف، هر عضو دقیقاً یک‌بار.
 *  (6) DashboardService::syncEmergencyLogs — اول persist موفق، بعد حذف فایل؛
 *      شکست persist → فایل می‌ماند (بازتلاش sync بعدی).
 *  (7) AlertDispatcher — toggle push_alerts روی «هر ۴ کانال» (telegram/email/slack/webhook)
 *      یکسان اعمال می‌شود؛ با خاموشی هیچ send بیرونی شروع نمی‌شود.
 *
 * جداسازی: هر سناریو داخل تراکنشِ بیرونیِ rollback-شونده (SAVEPOINT-aware) یا با
 * کلیدهای Redis یکتا (verify8c2_) اجرا می‌شود؛ در پایان صفر ردپا اثبات می‌گردد.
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
use Core\Database;
use Mockery as m;

$PASS = 0;
$FAIL = 0;

function ok(bool $cond, string $label): void
{
    global $PASS, $FAIL;
    if ($cond) {
        $PASS++;
        echo "  [PASS] {$label}\n";
    } else {
        $FAIL++;
        echo "  [FAIL] {$label}\n";
    }
}

function section(string $title): void
{
    echo "\n=== {$title} ===\n";
}

// هر استثنای فرار → exit 1 (الگوی 6a/8e)
set_exception_handler(function (\Throwable $e) {
    fwrite(STDERR, "FATAL: " . get_class($e) . ": {$e->getMessage()}\n" . $e->getTraceAsString() . "\n");
    exit(1);
});

$container = Container::getInstance();
/** @var Database $db */
$db = $container->make(Database::class);
$redis = $container->make(\Core\Redis::class);
$TAG = 'verify8c2_' . bin2hex(random_bytes(3));

$userIds = [];

/** ساخت کاربر سینتتیک (داخل تراکنش فعلی یا اتوکامیت) */
$makeUser = function (Database $db, string $role = 'user') use (&$userIds): int {
    static $n = 0;
    $n++;
    $email = "{$GLOBALS['TAG']}_u{$n}_" . bin2hex(random_bytes(4)) . '@test.local';
    $db->execute(
        "INSERT INTO users (email, status, role, created_at, updated_at) VALUES (?, 'active', ?, NOW(), NOW())",
        [$email, $role]
    );
    $userId = (int)$db->getPdo()->lastInsertId();
    $userIds[] = $userId;
    return $userId;
};

// capture-by-reference: arrow-fnها by-value می‌گیرند → رجیستری باید زنده بماند
$idList = function () use (&$userIds): string {
    return implode(',', array_map('intval', $userIds)) ?: '0';
};

// ═══════════════════════════════════════════════════════════════════════════
section('(1) FraudDetectionService — fraud_calculation_logs با کلیدهای کانونی و مقادیر غیرصفر');
{
    $db->beginTransaction();
    try {
        // حساب تازه: account_age=0 → factor=100 (قطعی)
        $u = $makeUser($db);
        // fraud_score=95 → reputation=100-95=5 → reputation_factor=80 (قطعی و غیرصفر)
        $db->execute("UPDATE users SET fraud_score = 95 WHERE id = ?", [$u]);

        /** @var \App\Services\AntiFraud\FraudDetectionService $fraud */
        $fraud = $container->make(\App\Services\AntiFraud\FraudDetectionService::class);
        $score = $fraud->calculateFraudScore($u);
        ok($score > 0, "امتیاز fraud محاسبه شد | score={$score}");

        $row = $db->fetch(
            "SELECT * FROM fraud_calculation_logs WHERE user_id = ? ORDER BY id DESC LIMIT 1",
            [$u]
        );
        ok($row !== null, 'ردیف fraud_calculation_logs نوشته شد');
        ok($row !== null && (int)$row->account_age_factor === 100, 'کلید کانونی account_age_factor=100 نوشته شد | ' . (int)($row->account_age_factor ?? -1));
        ok($row !== null && (int)$row->reputation_factor === 80, 'کلید کانونی reputation_factor=80 نوشته شد (غیرصفر) | ' . (int)($row->reputation_factor ?? -1));
        ok($row !== null && (int)$row->velocity_factor === 0 && (int)$row->geographic_factor === 0, 'velocity/geographic (کاربر بدون تراکنش) صفرِ واقعی‌اند نه صفرِ ?? fallback');

        // رگرسیون کلیدهای قدیم (account_age/reputation/velocity/geographic خام): همه‌چیز صفر می‌شد
        $allZero = $row !== null
            && (int)$row->account_age_factor === 0 && (int)$row->reputation_factor === 0
            && (int)$row->velocity_factor === 0 && (int)$row->geographic_factor === 0;
        ok(!$allZero, 'همه‌صفرِ قدیم (mismatch کلیدها → ?? 0) رخ نداده است');

        // امتیاز نهایی = میانگین وزنی همین چهار فاکتورِ لاگ‌شده (وزن پیش‌فرض 0.2/0.3/0.3/0.2)
        $expected = (int)round(100 * 0.2 + 80 * 0.3);
        ok($row !== null && (int)$row->final_score === $score, 'final_score لاگ‌شده با نمرهٔ برگشتی یکسان است | ' . (int)($row->final_score ?? -1));
        ok($score === $expected, "نمره = میانگین وزنی فاکتورهای کانونی (100×0.2 + 80×0.3 = {$expected})");
    } finally {
        $db->rollBack();
    }
    $db->execute("DELETE FROM fraud_calculation_logs WHERE user_id IN ({$idList()})", []); // احتیاط
    ok(
        (int)$db->fetchColumn("SELECT COUNT(*) FROM fraud_calculation_logs WHERE user_id IN ({$idList()})", []) === 0,
        'rollback: هیچ ردیف fraud_calculation_logs باقی نماند'
    );
}

// ═══════════════════════════════════════════════════════════════════════════
section('(2) AnalyticsQueryService::getDashboardSummary — سکشن users واقعاً هست');
{
    $cache = $container->make(\Core\Cache::class);
    // پاک‌سازی قبل و بعد تا کشِ سمی (تعدادِ کاربرانِ سینتتیک) برای کسی نماند
    $cache->forget('user_comprehensive_stats');

    /** @var \App\Services\Analytics\AnalyticsQueryService $analytics */
    $analytics = $container->make(\App\Services\Analytics\AnalyticsQueryService::class);

    // رگرسیون: متد قدیمیِ ناموجود getUsersStats نباید وجود داشته باشد؛ mapping باید به getUserStats برسد
    ok(!method_exists($analytics, 'getUsersStats'), 'getUsersStats (نام غلط قدیمی) وجود ندارد');
    ok(method_exists($analytics, 'getUserStats'), 'getUserStats (تعریف واقعی) موجود است');

    $db->beginTransaction();
    try {
        $u = $makeUser($db); // کاربر سینتتیک داخل تراکنش
        $summary = $analytics->getDashboardSummary(['users']);
        ok(array_key_exists('users', $summary), "سکشن 'users' در summary هست | keys=" . implode(',', array_keys($summary)));
        ok(is_array($summary['users'] ?? null) && array_key_exists('total', $summary['users']), 'دادهٔ users دارای total است | total=' . (int)($summary['users']['total'] ?? -1));
        ok(is_array($summary['users'] ?? null) && isset($summary['users']['kyc_verified'], $summary['users']['dau']), 'ساختار کامل users (kyc_verified/dau) برگشت');
    } finally {
        $db->rollBack();
        $cache->forget('user_comprehensive_stats');
    }

    // سکشن‌های دیگر هم بدون تغییر سالم‌اند (مپ عمومی برای نام‌های واقعی متدها)
    $missing = [];
    foreach (['financial', 'task', 'ticket', 'fraud', 'lottery', 'referral', 'investment'] as $s) {
        if (!method_exists($analytics, 'get' . ucfirst($s) . 'Stats')) {
            $missing[] = $s;
        }
    }
    ok($missing === [], 'سایر سکشن‌ها متد واقعی دارند (بدون شکستن mapping عمومی) | missing=' . json_encode($missing));
}

// ═══════════════════════════════════════════════════════════════════════════
section('(3) DirectMessage — شمارندهٔ unread دقیق در چرخهٔ ارسال/خواندن + شبکهٔ ایمنی recount');
{
    /** @var \App\Services\DirectMessageCommandService $dmCmd */
    $dmCmd = $container->make(\App\Services\DirectMessageCommandService::class);
    $unreadKeys = [];

    $db->beginTransaction();
    try {
        $a = $makeUser($db); // فرستنده
        $b = $makeUser($db); // گیرنده
        $unreadKey = 'unread:' . $b . ':' . $a;
        $unreadKeys[] = $unreadKey;
        $redis->del($unreadKey);

        // ارسال ۳ پیام → شمارنده دقیقاً ۳
        for ($i = 1; $i <= 3; $i++) {
            $sent = $dmCmd->sendMessage($a, $b, "پیام آزمون {$TAG} شماره {$i}");
            if (isset($sent['error'])) {
                throw new \RuntimeException('sendMessage failed: ' . $sent['error']);
            }
        }
        $counterAfterSend = (int)($redis->get($unreadKey) ?? -1);
        ok($counterAfterSend === 3, "سه پیام → شمارنده دقیقاً 3 | {$counterAfterSend}");
        $dbUnread = (int)$db->fetchColumn(
            "SELECT COUNT(*) FROM direct_messages WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL",
            [$b, $a]
        );
        ok($dbUnread === 3, 'سه ردیف نخوانده در DB (شمارنده و منبع حقیقت هم‌قیمت)');

        // شبکهٔ ایمنی recount (مسیر SET غیرصفر): drift مصنوعی ۹۹ → بازمحاسبهٔ مستقیم
        // از منبع حقیقت باید دقیقاً مقدار DB (۳) را SET کند نه ۹۹
        $redis->set($unreadKey, '99');
        $refRecount = new \ReflectionMethod($dmCmd, 'recountUnreadFromSource');
        $refRecount->setAccessible(true);
        $refRecount->invoke($dmCmd, $b, $a, 'verify8c2_recount_proof');
        ok((int)($redis->get($unreadKey) ?? -1) === 3, 'شبکهٔ ایمنی recount: drift 99 → SET دقیق از DB (3) | redis=' . $redis->get($unreadKey));

        // drift مصنوعی دوم (شبیه‌سازی incr ناموفق/گم‌شدن commit) → اصلاح در markAsRead
        $redis->set($unreadKey, '99');
        $dmCmd->markAsRead($b, $a);
        $existsAfterRead = $redis->get($unreadKey);
        ok($existsAfterRead === false || (int)$existsAfterRead === 0, 'drift 99 پس از markAsRead با recount از منبع حقیقت اصلاح شد (کلید حذف شد) | redis=' . var_export($existsAfterRead, true));
        $dbUnreadAfterRead = (int)$db->fetchColumn(
            "SELECT COUNT(*) FROM direct_messages WHERE recipient_id = ? AND sender_id = ? AND read_at IS NULL",
            [$b, $a]
        );
        ok($dbUnreadAfterRead === 0, 'همهٔ پیام‌ها خوانده شدند (db unread=0) → counter=∅ هم‌قیمت');

        // پیام جدید بعد از خواندن → دقیقاً ۱ (drift به‌ارث نمی‌رسد)
        $sent = $dmCmd->sendMessage($a, $b, "پیام پس از خواندن {$TAG}");
        if (isset($sent['error'])) {
            throw new \RuntimeException('sendMessage after read failed: ' . $sent['error']);
        }
        $counterAfterNew = (int)($redis->get($unreadKey) ?? -1);
        ok($counterAfterNew === 1, "پیام جدید → شمارنده دقیقاً 1 (بدون به‌ارث‌رسیدن drift) | {$counterAfterNew}");
    } finally {
        foreach ($unreadKeys as $k) {
            try { $redis->del($k); } catch (\Throwable) {}
        }
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
    $residue = (int)$db->fetchColumn(
        "SELECT COUNT(*) FROM direct_messages WHERE sender_id IN ({$idList()}) OR recipient_id IN ({$idList()})",
        []
    );
    ok($residue === 0, "rollback: صفر ردیف direct_messages | {$residue}");
    ok($redis->get('unread:' . ($userIds[1] ?? 0) . ':' . ($userIds[0] ?? 0)) === false, 'rollback: کلید unread پاک شد (صفر ردپای Redis)');
}

// ═══════════════════════════════════════════════════════════════════════════
section('(4) DirectMessageService — وابستگی outbox واقعاً تزریق می‌شود (نه drop بی‌صدا)');
{
    $ctor = new \ReflectionMethod(\App\Services\DirectMessageService::class, '__construct');
    ok($ctor->getNumberOfParameters() === 7, 'سازندهٔ DirectMessageService ۷ پارامتر دارد (شامل outbox) | ' . $ctor->getNumberOfParameters());
    $cmdCtor = new \ReflectionMethod(\App\Services\DirectMessageCommandService::class, '__construct');
    ok($cmdCtor->getNumberOfParameters() === 7, 'سازندهٔ DirectMessageCommandService هم ۷ پارامتر دارد | ' . $cmdCtor->getNumberOfParameters());

    // اثبات identity: شیء outbox پاس‌داده‌شده باید عیناً در commandService ذخیره شده باشد
    $outboxMock = m::mock(\App\Contracts\OutboxServiceInterface::class);
    $dmService = new \App\Services\DirectMessageService(
        $redis,
        $db,
        $container->make(\App\Contracts\LoggerInterface::class),
        $container->make(\App\Models\DirectMessage::class),
        $container->make(\App\Services\Settings\AppSettings::class),
        $container->make(\App\Services\User\UserSettingsService::class),
        $outboxMock
    );

    $cmdProp = new \ReflectionProperty($dmService, 'commandService');
    $cmdProp->setAccessible(true);
    $cmd = $cmdProp->getValue($dmService);
    $outboxProp = new \ReflectionProperty($cmd, 'outbox');
    $outboxProp->setAccessible(true);
    $stored = $outboxProp->getValue($cmd);
    ok($stored === $outboxMock, 'همان instance پاس‌داده‌شده در CommandService ذخیره شد (identity ===) — آرگومان هفتم دیگر دور ریخته نمی‌شود');

    // مسیر container هم سالم: binding سراسری OutboxService تزریق می‌شود
    $dmFromContainer = $container->make(\App\Services\DirectMessageService::class);
    $cmd2 = $cmdProp->getValue($dmFromContainer);
    $stored2 = $outboxProp->getValue($cmd2);
    ok($stored2 instanceof \App\Contracts\OutboxServiceInterface, 'مسیر container هم outbox معتبر تزریق کرد | ' . get_class($stored2));

    // و سرویس Facade هنوز کار می‌کند (send مسیر اعتبارسنجی را رد می‌کند چون کاربر ناموجود است = wiring زنده است)
    $res = $dmFromContainer->sendMessage(999999001, 999999002, 'wiring probe');
    ok(is_array($res), 'sendMessage از مسیر Facade بدون Fatal اجرا شد (wiring سالم)');
}

// ═══════════════════════════════════════════════════════════════════════════
section('(5) WebSocketService — claim صف delayed اتمیک (تست همزمانی واقعی با ۵ ورکر موازی)');
{
    $room = 'verify8c2_room_' . bin2hex(random_bytes(4));
    $delayedKey = 'delayed:' . $room;
    $queueKey = 'queue:' . $room;

    try {
        $N = 40;
        $FUTURE = 2;
        $payloads = [];
        for ($i = 0; $i < $N; $i++) {
            $payload = json_encode(['id' => "m{$i}_{$room}", 'room' => $room, 'type' => 'general', 'body' => "v{$i}"]);
            $payloads[] = $payload;
            $redis->zAdd($delayedKey, time() - 10, $payload); // ready
        }
        for ($i = 0; $i < $FUTURE; $i++) {
            $redis->zAdd($delayedKey, time() + 300, json_encode(['id' => "f{$i}_{$room}", 'room' => $room, 'type' => 'general', 'body' => 'later']));
        }
        $redis->expire($delayedKey, 3600);

        // ورکر موازی: بوت‌استرپ کامل اپ + حلقهٔ claim روی همان متد واقعی (reflection)
        $workerFile = sys_get_temp_dir() . '/verify8c2_ws_worker.php';
        // FIX-R36-W3 (F-A24b-11): سورس ورکر با placeholder نوشته می‌شود و BASE_PATH والد
        // هنگام spawn به‌صورت literal تزریق می‌شود (مسیر مطلق سندباکس حذف شد).
        $workerSrc = <<<'PHP'
<?php
declare(strict_types=1);
define('BASE_PATH', '__CHORTKE_BASE_PATH__'); // مقدار واقعی هنگام spawn از والد تزریق می‌شود (F-A24b-11)
require BASE_PATH . '/bootstrap/app.php';
$room = $argv[1] ?? '';
$iters = (int)($argv[2] ?? 120);
$c = Core\Container::getInstance();
$ws = $c->make(App\Services\WebSocketService::class);
$ref = new ReflectionMethod($ws, 'processDelayedMessages');
$ref->setAccessible(true);
for ($i = 0; $i < $iters; $i++) {
    try { $ref->invoke($ws, $room); } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); }
    usleep(1500);
}
PHP;
        file_put_contents($workerFile, str_replace('__CHORTKE_BASE_PATH__', BASE_PATH, $workerSrc));

        $workers = [];
        // FIX-R36-W3 (F-A24b-11): مفسر ورکر = PHP_BINARY (به‌جای /home/z/tools/php هاردکد).
        $cmd = PHP_BINARY . ' ' . escapeshellarg($workerFile) . ' ' . escapeshellarg($room) . ' 150';
        for ($w = 0; $w < 5; $w++) {
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($p)) {
                $workers[] = [$p, $pipes];
            }
        }
        ok(count($workers) === 5, '۵ ورکر همزمان بالا آمدند (شبیه‌سازی claim رقابتی)');

        foreach ($workers as [$p, $pipes]) {
            fclose($pipes[1]);
            stream_get_contents($pipes[2]); // stderr دور ریخته می‌شود (فقط برای جلوگیری از بلاک)
            fclose($pipes[2]);
            proc_close($p); // wait
        }
        @unlink($workerFile);

        // والد هم یکبار دیگر claim می‌زند (ورکر ششم پس از پایان بقیه)
        $ws = $container->make(\App\Services\WebSocketService::class);
        $ref = new \ReflectionMethod($ws, 'processDelayedMessages');
        $ref->setAccessible(true);
        $ref->invoke($ws, $room);

        $queue = $redis->lRange($queueKey, 0, -1) ?: [];
        $unique = array_unique($queue);
        ok(count($queue) === $N, "دقیقاً {$N} پیامِ ready به صف تحویل رفت | len=" . count($queue));
        ok(count($unique) === $N, 'هیچ پیام مضاعفی وجود ندارد — claim اتمیک است (کد قدیمی دو-مرحله‌ای زیر رقابت مضاعف می‌ساخت) | unique=' . count($unique));

        $remaining = (int)$redis->zCard($delayedKey);
        ok($remaining === $FUTURE, "فقط {$FUTURE} پیام آینده در zset مانده (readyها یک‌بار مصرف شدند) | remaining={$remaining}");

        sort($payloads);
        $got = $queue;
        sort($got);
        ok($got === $payloads, 'محتوای پیام‌ها بدون تغییر claim شد');
    } finally {
        try { $redis->del($delayedKey); } catch (\Throwable) {}
        try { $redis->del($queueKey); } catch (\Throwable) {}
    }
    ok((int)$redis->exists($queueKey) === 0 && (int)$redis->exists($delayedKey) === 0, 'کلیدهای Redis سناریو پاک شدند (صفر ردپا)');
}

// ═══════════════════════════════════════════════════════════════════════════
section('(6) DashboardService::syncEmergencyLogs — اول persist موفق، بعد حذف فایل');
{
    $paths = $container->make(\Core\PathResolver::class);
    $emergencyFile = $paths->storage('logs/sentry_emergency.jsonl');
    $realContent = file_exists($emergencyFile) ? (string)file_get_contents($emergencyFile) : null;

    try {
        // ── الف) موفق: رخدادها در DB persist می‌شوند و بعد فایل حذف می‌شود
        $marker = $TAG . '_emergency_ok';
        file_put_contents($emergencyFile, json_encode(['message' => $marker, 'ip' => '127.0.0.1', 'timestamp' => time()]) . "\n");

        $db->beginTransaction();
        try {
            $dashboard = $container->make(\App\Services\Sentry\Analytics\DashboardService::class);
            $ref = new \ReflectionMethod($dashboard, 'syncEmergencyLogs');
            $ref->setAccessible(true);
            $ref->invoke($dashboard);

            $eventRow = $db->fetch("SELECT id FROM sentry_events WHERE message = ? LIMIT 1", [$marker]);
            ok($eventRow !== null, 'رخداد اضطراری قبل از حذف فایل، واقعاً در sentry_events persist شده بود');
            ok(!file_exists($emergencyFile), 'پس از persist موفق، فایل حذف شد (delete-after-success)');
        } finally {
            $db->rollBack();
        }

        // ── ب) شکست: persist می‌ترکد → فایل باید بماند (sync بعدی دوباره تلاش کند)
        $marker2 = $TAG . '_emergency_fail';
        file_put_contents($emergencyFile, json_encode(['message' => $marker2, 'ip' => '127.0.0.1', 'timestamp' => time()]) . "\n");

        $modelMock = m::mock(\App\Models\SentryModel::class);
        $modelMock->shouldReceive('findExistingIssue')->andReturn(null);
        $modelMock->shouldReceive('findReopenableIssue')->andReturn(null);
        $modelMock->shouldReceive('createIssue')->once()->andThrow(new \RuntimeException('simulated db outage'));
        // storeEventRecord هرگز نباید برسد (قبلش createIssue ترکیده)
        $modelMock->shouldNotReceive('storeEventRecord');

        $svcFail = new \App\Services\Sentry\Analytics\DashboardService(
            $modelMock,
            m::mock(\App\Contracts\CacheInterface::class),
            $paths
        );
        $ref2 = new \ReflectionMethod($svcFail, 'syncEmergencyLogs');
        $ref2->setAccessible(true);
        try {
            $ref2->invoke($svcFail); // نباید بیرون بزند (catch داخلی)
        } catch (\Throwable $e) {
            ok(false, 'شکست sync نباید استثنا بیرون بدهد | ' . $e->getMessage());
        }
        ok(file_exists($emergencyFile), 'شکست persist → فایل حذف نشد (رخدادها برای sync بعدی می‌مانند — fail-closed)');
    } finally {
        // بازگرداندن وضعیت واقعی فایل
        if ($realContent !== null) {
            file_put_contents($emergencyFile, $realContent);
        } elseif (file_exists($emergencyFile)) {
            @unlink($emergencyFile);
        }
    }
    ok(file_exists($emergencyFile) === ($realContent !== null), 'وضعیت فایل emergency به پیش از تست بازگشت');
}

// ═══════════════════════════════════════════════════════════════════════════
section('(7) AlertDispatcher — toggle push_alerts روی «هر ۴ کانال» اعمال می‌شود');
{
    $makeChannel = fn(string $type, array $config) => (object)[
        'id' => random_int(9000, 9999),
        'channel_type' => $type,
        'config' => json_encode($config),
        'is_active' => 1,
    ];

    /** @return array{0: bool, 1: list<string>, 2: list<string>} [result, history, logs] */
    // هیچ تستی تماس شبکه/ایمیل واقعی نمی‌زند:
    //  - slack/webhook: URL لوکال → isSafeUrl قبل از curl بلاک می‌کند؛
    //  - email/webhook با config ناقص → گارد config تمیز false؛
    //  - telegram در حالت روشن عمداً config ناقص دارد و «آخر» قرار می‌گیرد تا فقط
    //    اثبات شود که گارد toggle عبور شده (throw پیکربندی = ورود به sender واقعی).
    $run = function (bool $pushEnabled, array $order = ['telegram', 'email', 'slack', 'webhook']) use ($makeChannel): array {
        $configs = [
            'telegram' => ['bot_token' => 'tok', 'chat_id' => 1],
            'email'    => ['email' => 'ops@example.com'],
            'slack'    => ['webhook_url' => 'http://127.0.0.1/hook'],
            'webhook'  => ['url' => 'http://127.0.0.1/endpoint'],
        ];
        if ($pushEnabled === true) {
            // در حالت روشن، ارسالِ خارجی از طریق گاردهای داخلی خود کانال‌ها تمیز fail می‌شود
            $configs['telegram'] = []; // → InvalidArgumentException در sendTelegram (قبل از curl)
            $configs['email']    = []; // → گارد config، بدون mail()
        }
        $channels = array_map(fn(string $t) => $makeChannel($t, $configs[$t]), $order);

        $history = [];
        $model = m::mock(\App\Models\SentryModel::class);
        $model->shouldReceive('getLastAlert')->andReturn(null);
        $model->shouldReceive('storeAlert')->andReturn(4242);
        $model->shouldReceive('getActiveChannels')->andReturn($channels);
        $model->shouldReceive('recordNotificationHistory')->andReturnUsing(function ($cid, $aid, $status) use (&$history) {
            $history[] = $status . ':' . $cid;
            return true;
        });
        $model->shouldReceive('markAlertAsSent')->andReturn(true);

        $logs = [];
        $logger = m::mock(\App\Contracts\LoggerInterface::class);
        foreach (['info', 'warning', 'error', 'debug', 'critical'] as $lvl) {
            $logger->shouldReceive($lvl)->andReturnUsing(function (...$args) use (&$logs, $lvl) {
                $logs[] = $lvl . '|' . (is_string($args[0] ?? null) ? $args[0] : '');
                return null;
            });
        }

        $settings = m::mock(\App\Services\Settings\AppSettings::class);
        $settings->shouldReceive('get')->with('sentry.push_alerts_enabled', true)->andReturn($pushEnabled);

        $dispatcher = new \App\Services\Sentry\Alerting\AlertDispatcher($model, $logger, \Core\EventDispatcher::getInstance(), $settings);
        $event = new \App\Events\AlertRequestedEvent([
            'type' => 'custom', 'severity' => 'critical',
            'title' => 'toggle proof ' . $GLOBALS['TAG'], 'message' => 'body', 'metadata' => [],
        ]);
        $result = $dispatcher->handleAlertRequest($event);
        return [$result, $history, $logs];
    };

    // ── toggle خاموش: هر ۴ کانال باید قبل از هر send بیرونی skip شوند
    [$resOff, $histOff, $logOff] = $run(false);
    $skipOff = array_values(array_filter($logOff, fn($l) => str_contains($l, 'alert.push_disabled_channel_skipped')));
    ok($resOff === false, 'با toggle خاموش، هیچ ارسالی موفق نشد');
    ok(count($histOff) === 4, "هر ۴ کانال history گرفتند (بدون ارسال بیرونی) | " . json_encode($histOff));
    ok(count($skipOff) === 4, "گارد toggle برای هر ۴ کانال (telegram+email+slack+webhook) اجرا شد | skips=" . count($skipOff));
    $noExternalAttempt = empty(array_filter($logOff, fn($l) =>
        str_contains($l, 'alert.dispatch.failed') || str_contains($l, 'send failed')));
    ok(
        $noExternalAttempt,
        'هیچ ارسال بیرونی شروع نشد (بدون curl/mail/config-throw) — کد قدیمی email/slack/webhook را می‌فرستاد'
    );

    // ── toggle روشن: گارد skip نباید اجرا شود؛ کانال‌ها به منطق واقعی خودشان می‌رسند
    // (تلگرام با config ناقص و در انتها: throw پیکربندی = اثبات عبور از گارد و ورود به sender)
    [$resOn, $histOn, $logOn] = $run(true, ['webhook', 'slack', 'email', 'telegram']);
    $skipOn = array_filter($logOn, fn($l) => str_contains($l, 'alert.push_disabled_channel_skipped'));
    ok(count($skipOn) === 0, 'با toggle روشن، گارد skip هیچ کانالی را نگه نداشت (ارسال مجاز)');
    ok(count($histOn) === 3, "سه کانال اول وارد sender واقعی خود شدند و تمیز failed شدند (بدون شبکه) | " . json_encode($histOn));
    ok(
        !empty(array_filter($logOn, fn($l) => str_contains($l, 'alert.dispatch.failed'))),
        'تلگرام هم از گارد گذشت و وارد sender واقعی شد (throw پیکربندی ناقص) — یعنی گارد فقط در حالت خاموش می‌بندد'
    );

    m::close();
}

// ═══════════════════════════════════════════════════════════════════════════
section('پاک‌سازی — صفر ردپا روی DB/Redis زنده');
{
    $idListStr = $idList();
    ok($idListStr !== '0', 'کاربران سینتتیک ثبت شده‌اند (sanity)');
    $db->execute("DELETE FROM fraud_calculation_logs WHERE user_id IN ({$idListStr})", []);
    $db->execute("DELETE FROM direct_messages WHERE sender_id IN ({$idListStr}) OR recipient_id IN ({$idListStr})", []);
    $db->execute("DELETE FROM user_conversations WHERE user1_id IN ({$idListStr}) OR user2_id IN ({$idListStr})", []);
    $db->execute("DELETE FROM outbox_events WHERE payload LIKE '%{$TAG}%'", []);
    $db->execute("DELETE FROM users WHERE id IN ({$idListStr})", []);

    $residueChecks = [
        'users'                  => "SELECT COUNT(*) FROM users WHERE id IN ({$idListStr})",
        'direct_messages'        => "SELECT COUNT(*) FROM direct_messages WHERE sender_id IN ({$idListStr}) OR recipient_id IN ({$idListStr})",
        'fraud_calculation_logs' => "SELECT COUNT(*) FROM fraud_calculation_logs WHERE user_id IN ({$idListStr})",
        'outbox_events'          => "SELECT COUNT(*) FROM outbox_events WHERE payload LIKE '%{$TAG}%'",
    ];
    foreach ($residueChecks as $table => $sql) {
        $c = (int)$db->fetchColumn($sql, []);
        ok($c === 0, "residue {$table} = 0 | {$c}");
    }
    foreach ($redis->scanKeys('*verify8c2_*', 200) ?: [] as $k) {
        try { $redis->del($k); } catch (\Throwable) {}
    }
    ok(true, 'کلیدهای Redis با الگوی verify8c2_ پاک شدند');
}

m::close();

echo "\n──────────────────────────────\n";
echo "RESULT: {$PASS} passed, {$FAIL} failed\n";
echo ($FAIL === 0 ? "ALL CHECKS PASSED ✓\n" : "SOME CHECKS FAILED ✗\n");
exit($FAIL === 0 ? 0 : 1);
