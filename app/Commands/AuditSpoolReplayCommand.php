<?php

declare(strict_types=1);

namespace App\Commands;

use App\Contracts\CommandInterface;
use Core\Container;
use App\Models\AuditTrail as AuditTrailModel;
use App\Contracts\LoggerInterface;

/**
 * 🛡️ T32-1 (باقیماندهٔ مستند بخش ۳۲ — CHANGES-S31 §8 ردیف ۱) —
 * بازپخش کرانِ audit_spool.jsonl (بستنِ TODO ارجاع FIX-S31-23).
 *
 * Usage: php cli.php audit:spool-replay [--limit=N]
 *
 * مشکل: شنونده‌های audit (PersistAuditRecordListener / AuditCircuitBreakerState)
 * هنگام قطعی DB رکورد را در storage/logs/audit_spool.jsonl اسپول می‌کنند (سقف
 * ۲۰MB) — ولی هیچ مسیری آن را برنمی‌گرداند: دادهٔ حسابرسی یا ابدی در فایل
 * می‌ماند یا پس از سقف دور ریخته می‌شود (حذف فیزیکی audit ممنوع انطباقی است).
 *
 * راه‌حل این فرمان (الگوی consume-prefix زیر قفل):
 *  ۱) فایل با flock LOCK_EX باز می‌شود (نویسنده‌های شنونده نیز LOCK_EX می‌گیرند
 *     ⇒ الصاق‌های جدید در پنجرهٔ بازپخش بلوک/صف می‌شوند، نه از دست می‌روند).
 *  ۲) حداکثر N خط (پیش‌فرض ۵۰۰ = «کران») خوانده و «خط‌به‌خط» با اعتبارسنجی
 *     سخت‌گیرانهٔ schema مستقیماً از طریق AuditTrailModel::createEntry درج
 *     می‌شوند — هرگز از AuditTrail::record() (dispatch دوبارهٔ رویداد = risk
 *     re-spool در DBِ هنوز-قطع + شلوغی زنجیرهٔ شنونده‌ها).
 *  ۳) خطِ نامعتبر (نشانهٔ دستکاری/فایل خراب) سکوت نمی‌شود و زنجیره را نمی‌شکند:
 *     به audit_spool_rejects.jsonl قرنطینه می‌شود و بازپخش ادامه می‌یابد.
 *  ۴) شکست createEntry (DB هنوز قطع) ⇒ توقف فوری؛ خطوط مصرف‌نشده دست‌نخورده
 *     می‌مانند (مصرف پیش‌خور ONLY پس از موفقیت کاملِ همان بچ — بدون تکرار).
 *  ۵) پس از بچ موفق: ftruncate + بازنویسیِ فقط «باقی‌مانده» (از بایتِ بعد از
 *     آخرین خط موفق) ⇒ at-most-once مصرف، بدون گم‌شدگی.
 *
 * خروجی (قرارداد FIX-C141): 0 = موفق/خالی؛ 1 = شکست DB وسط کار؛
 * 2 = موفق ولی ردیف(های) قرنطینه‌شده وجود دارد؛ 3 = اسپول سقف‌گذر (هشدار).
 */
class AuditSpoolReplayCommand implements CommandInterface
{
    private const SPOOL_PATH = 'logs/audit_spool.jsonl';
    private const REJECT_PATH = 'logs/audit_spool_rejects.jsonl';
    private const DEFAULT_LIMIT = 500;
    private const MAX_LIMIT = 5000;
    private const SPOOL_CAP_BYTES = 20 * 1024 * 1024;

    // 🛡️ FIX-S31RR2-F (طبقه‌بندی خطا): کدهای درایوریِ «گذرا/سراسری/اسکیما» — شکستِ
    // با این کدها هرگز «خطِ سم» تلقی نمی‌شود (قرنطینه = حذف از زنجیرهٔ حسابرسی):
    // 1205 lock-wait، 1213 deadlock، 1040/1041 اتصال، 2006/2013 رفته‌سرویس،
    // 1317 قطع کوئری، 1114/1021/1030/5/28/30/24 منابع/دیسک، 1053 shutdown،
    // 1146/1054/1049 خطای اسکیما (جدول/ستون/DB غایب — drift باید fail-loud بماند).
    private const TRANSIENT_DB_DRIVER_CODES = [
        1205, 1213, 1040, 1041, 1053, 1114, 1021, 1030, 1317, 2006, 2013, 5, 24, 28, 30,
        1146, 1054, 1049,
    ];

    private Container $container;

    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * 🛡️ FIX-S31RR2-A (کلاس FIX-P3-CMD-164): این فرمان در زمان‌بندِ Kernel
     * (audit_spool_replay، هر ۵ دقیقه) ثبت شده و همان closure از CronControllerِ
     * وبِ ادمین هم اجرا می‌شود — echo در بدنه، خروجیِ JSON صفحه را خراب می‌کرد و
     * «headers already sent» می‌ساخت. خروجی انسانی فقط در CLI واقعی؛ در مسیر وب
     * به error_log (لاگ سرور) می‌رود — همان الگوی FIX-P3-CMD-161 در SystemCleanup.
     */
    private function out(string $message): void
    {
        if (PHP_SAPI === 'cli' && defined('STDOUT')) {
            fwrite(STDOUT, $message);
            fflush(STDOUT);
        } else {
            error_log(rtrim($message, "\n"));
        }
    }

    /**
     * 🛡️ FIX-S31RR2-F: آیا استثنای درج «گذرا/سراسری» است (قفل، اتصال، منابع،
     * اسکیما)؟ چنین شکستی ربطی به «دادهٔ همین ردیف» ندارد و قرنطینه‌کردنش
     * رکوردِ سالمِ حسابرسی را از زنجیره حذف می‌کرد (رفعِ ریسک C1-heuristic).
     * فقط خطاهای ردیف‌محور (constraint/format — SQLSTATE 22xxx/23xxx یا کدهای
     * 1062/1451/1452/1406/1264/1265/1366/1048) مسیر candidate-poison می‌روند؛
     * ناشناخته‌ها همچون C1 با «آزمونِ خطِ بعدی» تمییز می‌شوند (رفتار حفظ شد).
     */
    private function isTransientDbFailure(\Throwable $e): bool
    {
        if ($e instanceof \PDOException) {
            $driverCode = isset($e->errorInfo[1]) && is_int($e->errorInfo[1]) ? $e->errorInfo[1] : 0;
            if (in_array($driverCode, self::TRANSIENT_DB_DRIVER_CODES, true)) {
                return true;
            }
            $sqlState = (string)$e->getCode();
            // 40001 serialization/deadlock، 08S01 connection، 70100 interrupted
            if (in_array($sqlState, ['40001', '08S01', '70100'], true)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $args */
    public function run(array $args = []): int
    {
        $limit = self::DEFAULT_LIMIT;
        foreach ($args as $arg) {
            if (is_string($arg) && preg_match('/^--limit=(\d+)$/', $arg, $m) === 1) {
                $limit = (int)$m[1];
            }
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $path = storage_path(self::SPOOL_PATH);
        if (!is_file($path) || (int)@filesize($path) === 0) {
            $this->out("[audit:spool-replay] spool خالی است — کاری نیست.\n");
            return 0;
        }

        $capTripped = (int)@filesize($path) > self::SPOOL_CAP_BYTES;
        if ($capTripped) {
            // شنونده‌ها از لحظهٔ گذر سقف رکورد دور می‌ریزند — هشدار بلند برای اپراتور
            error_log('[T32-1] audit_spool.jsonl از سقف ۲۰MB گذشته — رکوردهای جدید دور ریخته می‌شوند؛ بازپخش را متراکم‌تر اجرا کنید');
        }

        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            error_log('[T32-1] audit_spool.jsonl قابل باز شدن نیست');
            return 1;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            $this->out("[audit:spool-replay] قفل فایل گرفته نشد — تلاش مجدد در تیک بعدی.\n");
            return 1;
        }

        try {
            return $this->replayUnderLock($handle, $path, $limit, $capTripped);
        } finally {
            @fflush($handle);
            flock($handle, LOCK_UN);
            fclose($handle);
            @chmod($path, 0600);
        }
    }

    private function replayUnderLock(mixed $handle, string $path, int $limit, bool $capTripped): int
    {
        /** @var \App\Models\AuditTrail $model */
        $model = $this->container->make(AuditTrailModel::class);

        rewind($handle);
        $consumedBytes = 0; // مجموع بایتِ خطوطِ «درج‌شده یا قرنطینه‌شده» — نه خطِ شکسته
        $inserted = 0;
        $quarantined = 0;
        $processedLines = 0;
        $dbFailed = false;
        // 🛡️ FIX-S31-REVIEW-C1: تشخیص «خطِ سم» در برابر «DB قطع» — خطِ اولِ شکسته
        // موقتاً کنار گذاشته می‌شود و خطِ بعدی آزمایش می‌شود: اگر بعدی هم شکست
        // → DB-wide → توقف (رفتار قبلی). اگر بعدی موفق → خطِ اول واقعاً سم است
        // (constraint/format خاصِ همان ردیف) → قرنطینه با حفظ کامل داده و ادامه.
        // پیش‌تر چنین خطی «برای همیشه» سرِ صف می‌ماند و همهٔ رکوردهای جدیدِ
        // اسپول‌شده را بلاک می‌کرد (head-of-line blocking).
        $poisonCandidate = null; // [line, bytes] | null

        while ($processedLines < $limit) {
            $line = fgets($handle);
            if ($line === false) {
                break; // EOF
            }
            $processedLines++;

            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                $this->quarantine($line, 'json_decode failed');
                $quarantined++;
                $consumedBytes += strlen($line);
                continue;
            }

            $entry = $this->buildAuditEntry($decoded);
            if ($entry === null) {
                $this->quarantine($line, 'schema validation failed');
                $quarantined++;
                $consumedBytes += strlen($line);
                continue;
            }

            try {
                // create() سه شکل بازگشت دارد: int (ID درج)، true (جدول بدون
                // auto-increment)، false (شکست) — فقط false/تهی شکست است.
                $id = $model->createEntry($entry);
                $persistFailed = ($id === false || $id === null);
                $exception = null;
            } catch (\Throwable $e) {
                $persistFailed = true;
                $exception = $e;
            }

            if ($persistFailed) {
                // 🛡️ FIX-S31RR2-F: شکستِ «گذرا/سراسری/اسکیما» هرگز قرنطینه نمی‌شود —
                // قفل/اتصال/منابع/جدول‌غایب ربطی به دادهٔ همین ردیف ندارد؛ توقفِ
                // محافظه‌کارانه (رفتار C1 برای DB قطع) با خطوطِ دست‌نخورده در اسپول.
                if ($exception !== null && $this->isTransientDbFailure($exception)) {
                    $dbFailed = true;
                    \App\Services\Sentry\SentryExceptionHandler::captureException($exception, null, [
                        'operation' => 'app.Commands.AuditSpoolReplayCommand.replayUnderLock',
                        'note' => 'transient_or_schema_failure_not_quarantined',
                    ]);
                    break;
                }
                if ($poisonCandidate === null) {
                    // اولین شکستِ متوالی — هنوز معلوم نیست خط سم است یا DB قطع؛
                    // خطِ بعدی را آزمایش می‌کنیم (خطِ خودش مصرف نمی‌شود).
                    $poisonCandidate = [$line, strlen($line)];
                    continue;
                }
                // دومین شکستِ متوالی — تمایز قطعی با آزمونِ زنده‌بودن DB:
                // DB قطع → توقف (رفتار قبلی)؛ DB زنده → هر دو خط «سم»‌اند.
                if ($this->isDbAlive()) {
                    $this->quarantine($poisonCandidate[0], 'db_persist_failed_poison_line');
                    $this->quarantine($line, 'db_persist_failed_poison_line');
                    $quarantined += 2;
                    $consumedBytes += $poisonCandidate[1] + strlen($line);
                    $poisonCandidate = null;
                    error_log('[audit:spool-replay] دو خطِ سمِ متوالی قرنطینه شدند — داده در audit_spool_rejects.jsonl محفوظ است');
                    continue;
                }
                $dbFailed = true;
                if ($exception !== null) {
                    \App\Services\Sentry\SentryExceptionHandler::captureException($exception, null, [
                        'operation' => 'app.Commands.AuditSpoolReplayCommand.replayUnderLock',
                    ]);
                }
                break;
            }

            // این خط موفق درج شد — اگر خطِ قبلی شکسته بود، «سم» بودنش تأیید شد:
            // DB پاسخ‌گو است ولی آن ردیف خاص درج نمی‌شود → قرنطینه + ادامه.
            if ($poisonCandidate !== null) {
                $this->quarantine($poisonCandidate[0], 'db_persist_failed_poison_line');
                $quarantined++;
                $consumedBytes += $poisonCandidate[1];
                $poisonCandidate = null;
                error_log('[audit:spool-replay] خطِ سم (درج‌نشدنی) قرنطینه شد — داده در audit_spool_rejects.jsonl محفوظ است');
            }
            $inserted++;
            $consumedBytes += strlen($line);
        }

        // حالت لبه: فقط یک خط در اسپول بود و شکست خورد (EOF پیش از خطِ آزمایشی
        // دوم) — قطع DB از سمِ آن خط قابل‌تمایز نیست؛ خط دست‌نخورده می‌ماند و
        // اجرای بعدی دوباره می‌سنجد (رفتار محافظه‌کارانهٔ قبلی حفظ شد).
        $poisonCandidate = null;

        // باقی‌مانده = از بایتِ بعد از آخرین خطِ «مصرف‌شده» (درج یا قرنطینه) تا
        // EOF — در هر دو حالتِ توقف این مختصات درست است: در توقفِ کران، همهٔ
        // خطوط خوانده‌شده مصرف شده‌اند؛ در شکست DB، خطِ شکسته خوانده اما
        // مصرف‌نشده است و consumedBytes دقیقاً «قبل از» آن می‌ایستد (بدون
        // تکرار، بدون گم‌شدگی — مصرف پیش‌خور فقط پس از موفقیت کاملِ بچ).
        fseek($handle, $consumedBytes);
        $rest = stream_get_contents($handle) ?: '';
        $remainingBytes = strlen($rest);
        if ($consumedBytes > 0) {
            ftruncate($handle, 0);
            rewind($handle);
            // 🛡️ FIX-S31RR2-N (نوشتن کامل): fwrite ممکن است «کوتاه» بنویسد (مقدار
            // برگشتی int است نه false) — نوشتنِ ناقصِ $rest یعنی گم‌شدگیِ خاموشِ
            // رکوردهای حسابرسی. حلقهٔ write-all + راستی‌آزمایی طول.
            $written = 0;
            $restLen = strlen($rest);
            while ($written < $restLen) {
                $chunk = fwrite($handle, substr($rest, $written));
                if ($chunk === false || $chunk === 0) {
                    // شکست بازنویسی = داده در خطر — fail-loud برای اپراتور
                    error_log('[T32-1] بازنویسی audit_spool.jsonl ناموفق بود');
                    return 1;
                }
                $written += $chunk;
            }
            fflush($handle);
        }

        // 🛡️ FIX-S31RR2-A: خلاصهٔ اجرا — echo ممنوع در مسیر مشترک CLI/وب (CronController).
        $this->out(sprintf(
            "[audit:spool-replay] درج=%d قرنطینه=%d باقی‌مانده=%dB سقف۲۰MB=%s شکست‌DB=%s\n",
            $inserted,
            $quarantined,
            $remainingBytes,
            $capTripped ? 'بله' : 'خیر',
            $dbFailed ? 'بله' : 'خیر'
        ));

        if ($dbFailed) {
            return 1;
        }
        if ($capTripped) {
            return 3;
        }
        return $quarantined > 0 ? 2 : 0;
    }

    /**
     * اعتبارسنجی سخت‌گیرانهٔ خط اسپول (ضد تزریق رکورد جعلی از فایل دستکاری‌شده).
     * کلیدهای مجاز دقیقاً همان چیزی است که شنونده‌ها می‌نویسند؛ هر انحراف = رد.
     *
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>|null
     */
    private function buildAuditEntry(array $decoded): ?array
    {
        $allowed = ['request_id', 'event', 'actor_id', 'user_id', 'context', 'ip', 'ua', 'created_at', 'reason'];
        if (count(array_diff(array_keys($decoded), $allowed)) > 0 || !isset($decoded['event'])) {
            return null;
        }

        $event = str_value($decoded['event'] ?? '');
        if ($event === '' || mb_strlen($event) > 255 || preg_match('/[\x00-\x1F\x7F]/', $event) === 1) {
            return null;
        }

        $userId = $decoded['user_id'] ?? null;
        if ($userId !== null && !is_int($userId)) {
            return null;
        }
        $actorId = $decoded['actor_id'] ?? null;
        if ($actorId !== null && !is_int($actorId)) {
            return null;
        }

        $context = $decoded['context'] ?? [];
        if (!is_array($context)) {
            return null;
        }
        $contextJson = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($contextJson === false) {
            return null;
        }
        if (strlen($contextJson) > 65535) {
            return null; // سقف ستون TEXT
        }

        $ip = str_value($decoded['ip'] ?? '127.0.0.1');
        if ($ip === '' || strlen($ip) > 45) {
            $ip = '127.0.0.1';
        }
        $ua = str_value($decoded['ua'] ?? '-');
        if ($ua === '') {
            $ua = '-';
        }
        $ua = mb_substr($ua, 0, 255);

        $createdAt = str_value($decoded['created_at'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt) !== 1) {
            return null; // timestamp ساختگی/آینده در فایل دستکاری‌شده پذیرفته نمی‌شود
        }
        // اعتبارسنجیِ «مقدار» تاریخ (نه فقط شکل) — «2026-13-99 99:99:99» شکلِ
        // درست دارد ولی تاریخ جعلی است؛ اگر رد نشود INSERT خطا می‌خورد و کل
        // بازپخش به‌اشتباه «شکست DB» تلقی می‌شود (رفتار مشاهده‌شده در تست).
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $createdAt);
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $createdAt) {
            return null;
        }

        $requestId = $decoded['request_id'] ?? null;
        if ($requestId !== null && (!is_string($requestId) || strlen($requestId) > 64)) {
            return null;
        }

        // «reason» فقط متادیتای تشخیصیِ شکست است — در رکورد بازپخش‌شده ثبت
        // نمی‌شود تا ردیف نهایی با رویداد اصلی (آنچه در مسیر خوش‌بخت ثبت می‌شد)
        // هم‌ارز بماند.
        return [
            'request_id' => $requestId,
            'event' => $event,
            'user_id' => $userId,
            'actor_id' => $actorId,
            'context' => $contextJson,
            'ip_address' => $ip,
            'user_agent' => $ua,
            'created_at' => $createdAt,
        ];
    }

    private function quarantine(string $line, string $why): void
    {
        try {
            $path = storage_path(self::REJECT_PATH);
            $payload = json_encode([
                'rejected_at' => date('Y-m-d H:i:s'),
                'why' => $why,
                // 🛡️ FIX-S31RR2-G: سقف برش ۴۰۹۶→۱۳۱۰۷۲ نویسه — سطر اسپول تا
                // ~۶۵KB (سقف context TEXT در buildAuditEntry) مجاز است؛ برشِ
                // ۴۰۹۶ «حفظ کامل داده در rejects» را نیمه‌کار رها می‌کرد.
                'line' => mb_substr($line, 0, 131072),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($payload !== false) {
                @file_put_contents($path, $payload . PHP_EOL, FILE_APPEND | LOCK_EX);
                @chmod($path, 0600);
            }
        } catch (\Throwable) {
            // قرنطینه هرگز نباید بازپخش را بشکند
        }
    }

    /**
     * 🛡️ FIX-S31-REVIEW-C1: آزمونِ سبکِ زنده‌بودن DB — برای تمایزِ «قطع DB» از
     * «ردیفِ درج‌نشدنی (سم)» هنگام شکست‌های متوالی createEntry.
     */
    private function isDbAlive(): bool
    {
        try {
            $db = $this->container->make(\Core\Database::class);
            return ((string)$db->fetchColumn('SELECT 1')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }
}
