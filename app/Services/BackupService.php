<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BackupLog;
use App\Contracts\LoggerInterface;
use Core\PathResolver;

/**
 * BackupService — سرویس پشتیبان‌گیری و بازیابی دیتابیس
 *
 * ویژگی‌ها:
 * - ایجاد پشتیبان دستی یا خودکار
 * - بازیابی از فایل پشتیبان
 * - مدیریت پشتیبان‌های قدیمی
 * - فشرده‌سازی فایل‌های پشتیبان
 */
class BackupService
{
    private BackupLog $backupLogModel;
    private string $backupDir;

    private \App\Contracts\LoggerInterface $logger;

    /**
     * [X344] کشِ مسیر باینری‌های حل‌شده در سطح نمونه (معادل درخواست) — جلوگیری از execهای تکراری
     * 🛡️ FIX-PS-C2
     *
     * @var array<string, string>
     */
    private array $binaryPathCache = [];

    /** [FIX-R89-DR] اتصال DB برای گارد وجود پایگاه دادهٔ مقصد (lazy — سازندهٔ ۳-آرگومانی سازگار با تست‌ها حفظ می‌شود) */
    private ?\Core\Database $dbConn = null;

    /**
     * [FIX-R91-B] سرویس آپلود آف‌سایت — تزریق اختیاری (الگوی خانه r88/r90) تا هیچ ساخت
     * دستی/تستی قبلی نشکند؛ container autowire آن را پر می‌کند. null = آپلود آف‌سایت skip.
     */
    private ?OffsiteBackupService $offsite = null;

    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        BackupLog $backupLogModel,
        PathResolver $paths,
        ?OffsiteBackupService $offsite = null
    ) {
        $this->logger = $logger;
        $this->backupLogModel = $backupLogModel;
        $this->backupDir = $paths->storage('backups');
        $this->offsite = $offsite;

        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0700, true);
        }
        @chmod($this->backupDir, 0700);
    }

    // ─────────────────────────────────────────────────────────────
    // [X344] حل‌گر مسیر باینری ابزارهای خارجی
    // ریشهٔ باگ: در محیط‌هایی که mysqldump/mysql روی PATH پروسهٔ PHP نیستند
    // (مثلاً PATH فاقد /home/z/opt/root/usr/bin)، exec با نام ساده کد ۱۲۷
    // می‌دهد و createBackup عملاً مرده بود. راه‌حل سه‌لایه:
    //   ۱) پیکربندی اگر مسیر مطلقِ اجرایی باشد → استفادهٔ مستقیم؛
    //      اگر مسیر مطلق ولی اجرایی‌ناپذیر باشد → fail-closed (بدون fallback)
    //   ۲) نام ساده → «command -v» (ویندوز: «where») برای حل از PATH
    //   ۳) فهرست کاندیداهای شناخته‌شده — اولین is_executable برنده است
    // نتیجه در سطح نمونه کش می‌شود تا در هر درخواست حداکثر یک جست‌وجو انجام شود.
    // ─────────────────────────────────────────────────────────────

    /**
     * حل مسیر باینری ابزار؛ در هر شکست InfrastructureException دوستانه پرتاب می‌شود (fail-closed).
     */
    private function resolveBinaryPath(string $tool, ?string $configKey = null): string
    {
        $configuredRaw = $configKey !== null ? config($configKey, $tool) : null;
        $configured = is_string($configuredRaw) ? $configuredRaw : '';

        $cacheKey = $tool . "\x00" . (string)$configKey . "\x00" . $configured;
        if (array_key_exists($cacheKey, $this->binaryPathCache)) {
            return (string)$this->binaryPathCache[$cacheKey];
        }

        $resolved = $this->discoverBinaryPath($tool, $configKey, $configured);
        $this->binaryPathCache[$cacheKey] = $resolved;

        return $resolved;
    }

    private function discoverBinaryPath(string $tool, ?string $configKey, string $configured): string
    {
        if ($configured === '') {
            // پیکربندی خالی → همان نام ابزار
            $configured = $tool;
        }

        // ۰) نویسه‌های خطرناک پوسته در مقدار پیکربندی مجاز نیستند
        if (!$this->isSafeConfiguredPath($configured)) {
            throw new \Core\Exceptions\InfrastructureException(
                "پیکربندی ابزار «{$configKey}» حاوی نویسه‌های نامعتبر است."
            );
        }

        // ۱) مسیر مطلقِ پیکربندی‌شده
        if ($this->isAbsolutePath($configured)) {
            if (is_file($configured) && is_executable($configured)) {
                return $configured;
            }
            // مسیر مطلقِ صریح اما ناموجود/اجرایی‌ناپذیر → fail-closed بدون fallback
            throw new \Core\Exceptions\InfrastructureException(
                "ابزار «{$tool}» در مسیر پیکربندی‌شدهٔ «{$configured}» یافت نشد یا اجرایی نیست ({$configKey})."
            );
        }

        // ۲) حل نام ساده از PATH (لینوکس/یونیکس: command -v — ویندوز: where)
        $tried = [];
        $finder = PHP_OS_FAMILY === 'Windows' ? 'where' : 'command -v';
        exec($finder . ' ' . escapeshellarg($configured) . ' 2>&1', $found, $findCode);
        if ($findCode === 0 && $found !== []) {
            $first = trim((string)reset($found));
            if ($first !== '') {
                if (is_file($first) && is_executable($first)) {
                    return $first;
                }
                $tried[] = $first;
            }
        }

        // ۳) کاندیداهای شناخته‌شده (اولین is_executable برنده است)
        foreach ($this->binaryCandidates($tool) as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        // ۴) هیچ‌کدام → fail-closed با پیام دوستانهٔ فارسی (نامِ چیزهای امتحان‌شده ذکر می‌شود)
        $triedList = $tried !== [] ? implode(', ', $tried) . ', ' : '';
        $candidatesHint = PHP_OS_FAMILY === 'Windows'
            ? 'C:\\xampp\\mysql\\bin\\' . $tool
            : '/usr/bin/' . $tool . ', /usr/local/bin/' . $tool;
        $keyHint = $configKey ?? 'database.mysqldump_path';
        throw new \Core\Exceptions\InfrastructureException(
            "ابزار «{$tool}» در سرور یافت نشد (مسیرهای بررسی‌شده: {$triedList}{$candidatesHint}). "
            . "لطفاً آن را نصب کنید یا کلید «{$keyHint}» را به مسیر مطلق تنظیم کنید."
        );
    }

    /** @return list<string> */
    private function binaryCandidates(string $tool): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return [
                'C:\\xampp\\mysql\\bin\\' . $tool . '.exe',
                'C:\\xampp\\mysql\\bin\\' . $tool,
            ];
        }
        return [
            '/usr/bin/' . $tool,
            '/usr/local/bin/' . $tool,
            '/home/z/opt/root/usr/bin/' . $tool,
        ];
    }

    /** نویسه‌های مجاز مسیر پیکربندی (یونیکس یا ویندوزی) — بدون نویسه‌های پوسته‌ای */
    private function isSafeConfiguredPath(string $value): bool
    {
        // مسیر یونیکس متعارف (مثل کد قبلی)
        if (preg_match('#^[A-Za-z0-9_./-]+$#', $value) === 1) {
            return true;
        }
        // مسیر ویندوزی: درایو + بک‌اسلش/اسلش (با فاصله و پرانتز)
        return preg_match('#^[A-Za-z]:[\\\\/][A-Za-z0-9_ .\\\\/()-]*$#', $value) === 1;
    }

    private function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        if ($path[0] === '/' || $path[0] === '\\') {
            return true; // یونیکس + UNC ویندوز
        }
        return preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1; // درایو ویندوز
    }

    /**
     * [X345] stderr «مانع‌ساز» است اگر خطی نشانهٔ خطای واقعی داشته باشد؛
     * هشدارهای بی‌خطر (مثل هشدار GTID دامپ جزئی) بکاپِ سالم را مردود نمی‌کنند.
     */
    private function stderrHasBlockingErrors(string $stderr): bool
    {
        $lines = preg_split('/\r?\n/', trim($stderr));
        foreach (($lines ?: []) as $line) {
            $line = trim((string)$line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/\b(?:error|failed|failure|fail|couldn.t|can.t|cannot|denied|unknown|no such|not found|refused|broken pipe|corrupt|aborted|insufficient|invalid)\b/i', $line) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * [X346] شناسهٔ درخواستِ امن در برابر CLI/کرون: خواندن هدر فقط در بستر HTTP؛
     * در کنسول «cli» برمی‌گردد تا createBackup خارج از وب روی app()->request نترکد.
     */
    private function safeRequestId(): ?string
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return 'cli';
        }
        try {
            $rid = app()->request->header('x-request-id');
            if (is_string($rid) && $rid !== '') {
                return mb_substr($rid, 0, 64);
            }
        } catch (\Throwable) {
            // فاقد زمینهٔ HTTP — بدون شناسه
        }
        return null;
    }

    /**
     * [FIX-R89-DR] پیکربندی اتصال دیتابیس برای دستورهای dump/restore.
     * $targetDb (پس از اعتبارسنجیِ validateTargetDatabaseName) فقط «name» را override
     * می‌کند تا بازیابیِ تمرینی DR در پایگاه دادهٔ مقصد برود؛ بقیهٔ مقادیر (user/pass/host)
     * همیشه از پیکربندی مرکزی می‌آیند. null = رفتار امروز (پایگاه دادهٔ زنده).
     *
     * @return array{name: string, user: string, pass: string, host: string}
     */
    private function databaseConnectionConfig(?string $targetDb = null): array
    {
        $raw = config('database');
        if (!is_array($raw)) {
            throw new \Core\Exceptions\InfrastructureException('پیکربندی دیتابیس نامعتبر است.');
        }

        $name = $raw['name'] ?? 'chortke';
        $user = $raw['user'] ?? 'root';
        $pass = $raw['pass'] ?? '';
        $host = $raw['host'] ?? 'localhost';
        // [FIX-S33R2-M33A-03] پورت و charset هم بخشی از پیکربندی اتصال‌اند —
        // مصرف‌کنندگان (mysqldump/mysql/PDO راستی‌آزمایی پس از بازیابی) به
        // آن‌ها نیاز دارند؛ پیش‌تر فقط PDO اصلی پروژه پورت را می‌شناخت.
        $port = $raw['port'] ?? 3306;
        $port = is_int($port) ? $port : (is_numeric($port) ? (int)$port : 3306);
        $charset = $raw['charset'] ?? 'utf8mb4';
        $charset = (is_string($charset) && $charset !== '') ? $charset : 'utf8mb4';

        if (!is_string($name) || !is_string($user) || !is_string($pass) || !is_string($host)) {
            throw new \Core\Exceptions\InfrastructureException('مقادیر اتصال دیتابیس باید رشته باشند.');
        }

        if ($targetDb !== null && $targetDb !== '') {
            $name = $targetDb; // اعتبارسنجی قبلاً انجام شده است
        }

        return ['name' => $name, 'user' => $user, 'pass' => $pass, 'host' => $host, 'port' => $port, 'charset' => $charset];
    }

    // ─────────────────────────────────────────────────────────────
    // [FIX-R89-KEYVER] نسخه‌بندی کلیدِ بکاپ در هدر فایل .enc
    //
    // قالب فایل جدید (CHBKEAP1):
    //   خط اول:  CHBKEAP1|keyv=<int>|kdf=sha256-pbkdf2-iter10000|ts=<ISO8601>|
    //   ادامه:   خروجی خام `openssl enc -aes-256-cbc -salt -pbkdf2 -iter 10000`
    // بکاپ‌های قدیمیِ «بدون هدر» از مسیر legacy خوانده می‌شوند (سازگاری کامل رو به عقب).
    //
    // ▌داستان چرخش کلید (APP_KEY rotation)▌
    //   ۱) ادمین APP_KEY جدید را در .env می‌گذارد و APP_ENCRYPTION_KEY_VERSION را به N+1 می‌برد.
    //   ۲) کلید «قبلی» را در متغیر محیطی BACKUP_LEGACY_KEYS به شکل JSON ثبت می‌کند:
    //        BACKUP_LEGACY_KEYS={"N":"base64:کلید-قدیمی..."}
    //      (عمداً فقط env است و کلید پیکربندی ندارد تا کلیدهای قدیمی وارد لایهٔ
    //       پیکربندی رسمی app نشوند؛ خواندن در «هر فراخوانی» تازه انجام می‌شود.)
    //   ۳) از آن پس: بکاپ‌های جدید با keyv=N+1 (کلید فعلی) ساخته می‌شوند؛ بکاپ‌های
    //      قدیمیِ دارای هدر (keyv=N) از نقشهٔ legacy رمزگشایی می‌شوند؛ و بکاپ‌های
    //      خیلی قدیمیِ بدون هدر با fallback ترتیبی (کلید فعلی ← کلیدهای نقشه) خوانده می‌شوند.
    //   نسخهٔ ناشناخته (keyv بیرون از نقشه) → استثنای صریح + لاگ critical —
    //   هرگز fallback خاموش انجام نمی‌شود. مقدار کلید هیچ‌گاه در لاگ/پیام نمی‌آید.
    // ─────────────────────────────────────────────────────────────

    /** نسخهٔ کلیدِ فعالِ فعلی (در هدر بکاپ جدید ثبت می‌شود) */
    private function currentKeyVersion(): int
    {
        return max(0, int_value(config('app.encryption_key_version', 1)));
    }

    /** خط هدر فایل .enc — بدون newline؛ فراخواننده \n اضافه می‌کند */
    private function buildHeaderLine(): string
    {
        return 'CHBKEAP1|keyv=' . $this->currentKeyVersion()
            . '|kdf=sha256-pbkdf2-iter10000'
            . '|ts=' . date('Y-m-d\TH:i:sP') . '|';
    }

    /**
     * 🛡️ FIX-R36-W3 (F-A11-05): هدر پاکت CHBKEAP2 (encrypt-then-MAC — الگوی
     * S27C-F12/SecretBox). پاکت CHBKEAP1 (CBC مال‌پذیر، بدون MAC) اجازهٔ
     * bit-flipping بدون تشخیص MAC می‌داد؛ فقط checksumِ ذخیره‌شده در DB سد بود
     * (مهاجم با دسترسی DB می‌تواند checksum را هم بازنویسی کند). CHBKEAP2 کل
     * هدرِ پیشوند + payload را با HMAC-SHA256 می‌پوشاند:
     *   file = CHBKEAP2|keyv=..|kdf=..|ts=..|mac=<hex>|\n + payload(openssl Salted__)
     *   mac  = HMAC-SHA256( headerPrefix || payload , macKey )
     *   macKey = PBKDF2-HMAC-SHA256(passphrase, 'CHBKEAP2-MAC' || salt, 10000, 32)
     * (دامینِ macKey از کلیدِ رمزنگاری openssl جدا است — saltِ داخل Salted__)
     */
    private function buildHeaderLineV2(string $macHex): string
    {
        return 'CHBKEAP2|keyv=' . $this->currentKeyVersion()
            . '|kdf=sha256-pbkdf2-iter10000'
            . '|ts=' . date('Y-m-d\TH:i:sP')
            . '|mac=' . $macHex . '|';
    }

    /**
     * [FIX-R89-KEYVER] منبع واحدِ استخراج passphrase بکاپ (create/restore هر دو از اینجا).
     *   null = کلید فعلی APP_KEY (مسیر create و اولین تلاشِ مسیر legacy)؛
     *   int  = نسخهٔ خوانده‌شده از هدر: اگر با نسخهٔ فعال برابر بود کلید فعلی،
     *          وگرنه از نقشهٔ legacy؛ بیرون از هر دو → شکست صریح (fail-closed).
     * خروجی = bin2hex(sha256(کلید)) — عین فرمول امروز؛ کلید خام هرگز return/لاگ نمی‌شود.
     */
    private function resolvePassphraseForKey(?int $keyVersion): string
    {
        $appKey = config('app.key');
        if (empty($appKey) || strlen(str_value($appKey)) < 32) {
            throw new \Core\Exceptions\ApplicationException('APP_KEY باید تنظیم شده و حداقل ۳۲ کاراکتر برای رمزنگاری/رمزگشایی پشتیبان باشد');
        }
        if ($keyVersion === null || $keyVersion === $this->currentKeyVersion()) {
            return bin2hex(hash('sha256', str_value($appKey), true));
        }
        $legacy = $this->parseLegacyKeyMap();
        if (array_key_exists($keyVersion, $legacy)) {
            return bin2hex(hash('sha256', $legacy[$keyVersion], true));
        }
        // نسخهٔ ناشناخته → لاگ critical + استثنای صریح (بدون هیچ fallback خاموش)
        $this->logger->critical('backup.key_version_unresolved', [
            'keyv' => $keyVersion,
            'current_keyv' => $this->currentKeyVersion(),
            'legacy_versions' => array_keys($legacy),
        ]);
        throw new \Core\Exceptions\ApplicationException(
            'نسخهٔ کلید رمزنگاری این پشتیبان (keyv=' . $keyVersion . ') شناخته نشد؛ کلید مربوط به این نسخه در نقشهٔ BACKUP_LEGACY_KEYS ثبت نشده است.'
        );
    }

    /**
     * نقشهٔ کلیدهای قدیمی از متغیر محیطی BACKUP_LEGACY_KEYS (JSON شیء: {"<نسخه>":"<کلید>"}).
     * در «هر فراخوانی» با getenv/$_ENV تازه خوانده می‌شود (بدون کش) تا عملیات چرخش کلید
     * بدون ری‌استارت پردازه ممکن باشد. JSON خراب → نقشهٔ خالی + هشدارِ یک‌بار در هر پردازه
     * (بدون نشت مقدار در لاگ). مقادیر خالی/کلیدهای غیر-عددی نادیده گرفته می‌شوند.
     *
     * @return array<int, string>
     */
    private function parseLegacyKeyMap(): array
    {
        $raw = getenv('BACKUP_LEGACY_KEYS');
        if (($raw === false || $raw === '') && isset($_ENV['BACKUP_LEGACY_KEYS']) && is_string($_ENV['BACKUP_LEGACY_KEYS'])) {
            $raw = $_ENV['BACKUP_LEGACY_KEYS'];
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            static $warned = false; // یک‌بار در هر پردازه — جلوگیری از طوفان لاگ
            if (!$warned) {
                $this->logger->warning('backup.legacy_keys_malformed', [
                    'hint' => 'BACKUP_LEGACY_KEYS باید JSON شیء {"نسخه":"کلید"} باشد — نادیده گرفته شد',
                ]);
                $warned = true;
            }
            return [];
        }
        $map = [];
        foreach ($decoded as $k => $v) {
            if (is_int($k)) {
                $ver = $k;
            } elseif (is_string($k) && preg_match('/^\d+$/', $k) === 1) {
                $ver = (int)$k;
            } else {
                continue;
            }
            if (!is_string($v) || $v === '') {
                continue;
            }
            $map[$ver] = $v;
        }
        return $map;
    }

    /**
     * پارس خط هدر .enc: «CHBKEAP1|keyv=…|kdf=…|ts=…|» یا
     * «CHBKEAP2|keyv=…|kdf=…|ts=…|mac=<hex>|» — فیلدهای ناشناخته تحمل می‌شوند؛
     * keyv مفقود/غیر-عددی یا جادوی قالبِ ناشناخته → ApplicationException + لاگ critical
     * (fail-closed؛ هرگز به کلید فعلی fallback خاموش نمی‌زنیم). پاکت CHBKEAP2
     * بدون mac → ApplicationException (FIX-R36-W3 — F-A11-05).
     *
     * @return array{magic: string, keyv: int, mac: ?string, prefix: string}
     *         prefix = بخشی از خط که MAC باید بپوشاند (تا قبل از فیلد mac)
     */
    private function parseEncHeader(string $headerLine, string $filename): array
    {
        $line = rtrim($headerLine, "\r\n");
        $parts = explode('|', $line);
        $magic = array_shift($parts);
        if ($magic !== 'CHBKEAP1' && $magic !== 'CHBKEAP2') {
            $this->logger->critical('backup.key_version_unresolved', [
                'file' => basename($filename),
                'reason' => 'unknown_header_magic',
            ]);
            throw new \Core\Exceptions\ApplicationException('قالب هدر فایل پشتیبان پشتیبانی نمی‌شود؛ نسخهٔ کلید رمزنگاری قابل تعیین نیست.');
        }
        $fields = [];
        foreach ($parts as $pair) {
            if ($pair === '' || strpos($pair, '=') === false) {
                continue; // جداکنندهٔ پایانی/فیلد ناقص — تحمل می‌شود
            }
            [$k, $v] = explode('=', $pair, 2);
            $fields[$k] = $v;
        }
        $keyv = $fields['keyv'] ?? null;
        if ($keyv === null || preg_match('/^\d+$/', (string)$keyv) !== 1) {
            $this->logger->critical('backup.key_version_unresolved', [
                'file' => basename($filename),
                'reason' => 'missing_or_invalid_keyv',
            ]);
            throw new \Core\Exceptions\ApplicationException('هدر فایل پشتیبان فاقد نسخهٔ کلید معتبر (keyv) است؛ کلید رمزگشایی قابل تعیین نیست.');
        }

        $mac = null;
        $prefix = $line . '|'; // پیش‌فرض legacy: کل خط (بدون \n) بخشی است که payload ادامه‌اش است
        if ($magic === 'CHBKEAP2') {
            $mac = $fields['mac'] ?? null;
            if ($mac === null || preg_match('/^[0-9a-f]{64}$/', (string)$mac) !== 1) {
                $this->logger->critical('backup.envelope_mac_missing', [
                    'file' => basename($filename),
                    'reason' => 'missing_or_invalid_mac',
                ]);
                throw new \Core\Exceptions\ApplicationException('پاکت CHBKEAP2 فاقد MAC معتبر است؛ یکپارچگی فایل قابل راستی‌آزمایی نیست (fail-closed).');
            }
            $macPos = strrpos($line, '|mac=');
            if ($macPos === false) {
                throw new \Core\Exceptions\ApplicationException('پاکت CHBKEAP2 فاقد MAC معتبر است؛ یکپارچگی فایل قابل راستی‌آزمایی نیست (fail-closed).');
            }
            // MAC روی هدرِ «بدون فیلد mac» + payload حساب می‌شود (مثل SecretBox)
            $prefix = substr($line, 0, $macPos + 1);
        }

        return [
            'magic' => $magic,
            'keyv' => (int)$keyv,
            'mac' => $mac,
            'prefix' => $prefix,
        ];
    }

    /**
     * [FIX-R89-KEYVER] نهایی‌سازی فایل .enc: هدرِ یک‌خطی + کپیِ استریمیِ (۸KB) خروجی openssl —
     * payload هیچ‌گاه کامل در حافظه لود نمی‌شود. در هر شکست، فایل نیمه‌نوشتهٔ نهایی و .part
     * از دیسک حذف می‌شوند (هیچ payload رمزنگاری‌شدهٔ بدون هدر باقی نمی‌ماند).
     */
    private function prependHeaderAndFinalize(string $partPath, string $finalPath, ?string $passphrase = null): void
    {
        // FIX-R36-W3 (F-A11-05): با passphrase → پاکت CHBKEAP2 (encrypt-then-MAC)؛
        // بدون passphrase → مسیر CHBKEAP1 (سازگاری با فراخوان‌های legacy/تست‌های ابزاری).
        if ($passphrase !== null) {
            $headerPrefix = 'CHBKEAP2|keyv=' . $this->currentKeyVersion()
                . '|kdf=sha256-pbkdf2-iter10000'
                . '|ts=' . date('Y-m-d\TH:i:sP') . '|';
            $macHex = $this->computePayloadMac($partPath, $headerPrefix, $passphrase);
            $header = $this->buildHeaderLineV2($macHex) . "\n";
        } else {
            $header = $this->buildHeaderLine() . "\n";
        }
        $in = fopen($partPath, 'rb');
        if ($in === false) {
            throw new \Core\Exceptions\ApplicationException('خطا در نهایی‌سازی فایل پشتیبان: خواندن payload رمزنگاری‌شده ناموفق بود.');
        }
        $out = fopen($finalPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new \Core\Exceptions\ApplicationException('خطا در نهایی‌سازی فایل پشتیبان: ایجاد فایل نهایی ناموفق بود.');
        }
        $ok = false;
        try {
            if (fwrite($out, $header) === false) {
                throw new \Core\Exceptions\ApplicationException('خطا در نوشتن هدر نسخهٔ کلید در فایل پشتیبان.');
            }
            while (!feof($in)) {
                $chunk = fread($in, 8192);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                if (fwrite($out, $chunk) === false) {
                    throw new \Core\Exceptions\ApplicationException('خطا در نوشتن فایل نهایی پشتیبان.');
                }
            }
            $ok = true;
        } finally {
            fclose($in);
            fclose($out);
            if ($ok) {
                @unlink($partPath); // payload بدون هدر نباید روی دیسک بماند
            } else {
                @unlink($finalPath); // فایل ناقص نیمه‌نوشته حذف می‌شود
                @unlink($partPath);
            }
        }
        @chmod($finalPath, 0600);
    }

    /**
     * 🛡️ FIX-R36-W3 (F-A11-05): محاسبهٔ استریمیِ HMAC-SHA256 روی (headerPrefix + payload).
     * salt از ۱۶ بایت اولِ payloadِ openssl («Salted__» + ۸ بایت salt) خوانده
     * و macKey با دامینِ جدا ('CHBKEAP2-MAC' پیشوند salt) مشتق می‌شود تا با
     * کلید رمزنگاریِ openssl یکی نشود. payload هرگز کامل در حافظه نمی‌آید.
     *
     * @throws \Core\Exceptions\ApplicationException وقتی payload بدشکل/کوتاه است
     */
    private function computePayloadMac(string $payloadPath, string $headerPrefix, string $passphrase): string
    {
        $fh = fopen($payloadPath, 'rb');
        if ($fh === false) {
            throw new \Core\Exceptions\ApplicationException('خطا در محاسبهٔ MAC پاکت بکاپ: خواندن payload ناموفق بود.');
        }
        try {
            $head = fread($fh, 16);
            if ($head === false || strlen($head) < 16 || !str_starts_with($head, 'Salted__')) {
                throw new \Core\Exceptions\ApplicationException('پاکت رمزنگاری فاقد Salted__ استاندارد openssl است؛ محاسبهٔ MAC ممکن نیست (fail-closed).');
            }
            $salt = substr($head, 8, 8);
            $macKey = hash_pbkdf2('sha256', $passphrase, 'CHBKEAP2-MAC' . $salt, 10000, 32, true);
            $ctx = hash_init('sha256', HASH_HMAC, $macKey);
            hash_update($ctx, $headerPrefix);
            hash_update($ctx, $head);
            while (!feof($fh)) {
                $chunk = fread($fh, 1048576); // ۱MB
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($ctx, $chunk);
            }
            return hash_final($ctx, false);
        } finally {
            fclose($fh);
        }
    }

    /**
     * 🛡️ FIX-R36-W3 (F-A11-05): راستی‌آزمایی MAC پاکت CHBKEAP2 (encrypt-then-MAC) —
     * هر ناهم‌خوانی = ApplicationException fail-closed + لاگ critical.
     *
     * @throws \Core\Exceptions\ApplicationException
     */
    private function verifyPayloadMac(string $payloadPath, string $headerPrefix, string $passphrase, string $expectedMacHex, string $filename): void
    {
        $actual = $this->computePayloadMac($payloadPath, $headerPrefix, $passphrase);
        if (!hash_equals(strtolower($expectedMacHex), $actual)) {
            $this->logger->critical('backup.envelope_mac_mismatch', [
                'file' => basename($filename),
                'reason' => 'mac_mismatch',
            ]);
            throw new \Core\Exceptions\ApplicationException('یکپارچگی فایل پشتیبان تأیید نشد (MAC mismatch) — فایل دستکاری‌شده یا خراب است (fail-closed).');
        }
    }

    /**
     * [FIX-R89-KEYVER] رمزگشایی فایل .enc با آگاهی از هدر نسخهٔ کلید.
     *   - هدر CHBKEAP → کپی استریمیِ payload (بایت‌های بعد از اولین \n) به فایل موقت 0600 و
     *     رمزگشایی با کلیدِ حل‌شده از keyv (نسخهٔ ناشناخته = شکست صریح).
     *   - بدون هدر (بکاپ قدیمی) → اول کلید فعلی؛ در شکست و غیرخالی‌بودن نقشهٔ legacy،
     *     کلیدهای نقشه به‌ترتیب امتحان می‌شوند؛ فقط بعد از همه → همان خطای امروز.
     *   منبعِ موفق (در مسیر legacy) با سطح info لاگ می‌شود — بدون هیچ مقدار کلید.
     */
    private function decryptEncryptedBackup(string $srcPath, string $outGzPath, string $filename): void
    {
        $fh = fopen($srcPath, 'rb');
        if ($fh === false) {
            throw new \Core\Exceptions\ApplicationException('رمزگشایی فایل پشتیبان با خطا مواجه شد.');
        }
        $headerPayloadFile = null;
        try {
            $firstLine = fgets($fh, 512); // خواندن محدودِ خط اول — payload باینری هرگز کامل نمی‌خوانیم
            $hasHeader = is_string($firstLine) && str_starts_with($firstLine, 'CHBKEAP');
            if ($hasHeader) {
                if (strpos($firstLine, "\n") === false) {
                    $this->logger->critical('backup.key_version_unresolved', [
                        'file' => basename($filename),
                        'reason' => 'header_line_too_long',
                    ]);
                    throw new \Core\Exceptions\ApplicationException('هدر فایل پشتیبان نامعتبر است؛ کلید رمزگشایی قابل تعیین نیست.');
                }
                $keyVersion = $this->parseEncHeader($firstLine, $filename);
                $passphrase = $this->resolvePassphraseForKey($keyVersion['keyv']);

                // کپی استریمیِ باقی‌ماندهٔ فایل (بعد از \n هدر) به فایل موقت 0600
                $headerPayloadFile = tempnam(sys_get_temp_dir(), 'bkhdr_');
                if ($headerPayloadFile === false) {
                    throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت رمزگشایی پشتیبان');
                }
                chmod($headerPayloadFile, 0600);
                $out = fopen($headerPayloadFile, 'wb');
                if ($out === false) {
                    throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت رمزگشایی پشتیبان');
                }
                try {
                    while (!feof($fh)) {
                        $chunk = fread($fh, 8192);
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        if (fwrite($out, $chunk) === false) {
                            throw new \Core\Exceptions\ApplicationException('خطا در آماده‌سازی فایل پشتیبان برای رمزگشایی.');
                        }
                    }
                } finally {
                    fclose($out);
                }
                // 🛡️ FIX-R36-W3 (F-A11-05): پاکت CHBKEAP2 — پیش از هر رمزگشایی،
                // MAC هدر+payload سنجیده می‌شود؛ دستکاری هر بایت (مهاجم با/بدون
                // دسترسی DB) → ApplicationException fail-closed.
                if ($keyVersion['magic'] === 'CHBKEAP2') {
                    $this->verifyPayloadMac(
                        (string) $headerPayloadFile,
                        $keyVersion['prefix'],
                        $passphrase,
                        (string) $keyVersion['mac'],
                        $filename
                    );
                }
                if (!$this->runOpensslDecrypt($headerPayloadFile, $outGzPath, $passphrase)) {
                    throw new \Core\Exceptions\ApplicationException('رمزگشایی فایل پشتیبان با خطا مواجه شد.');
                }
            } else {
                // مسیر legacy (فایل بدون هدر): APP_KEY فعلی ← کلیدهای نقشهٔ legacy به‌ترتیب
                $attempts = [[null, 'app_key_current']];
                foreach (array_keys($this->parseLegacyKeyMap()) as $v) {
                    $attempts[] = [$v, 'legacy_keyv_' . $v];
                }
                $succeededWith = null;
                foreach ($attempts as [$ver, $label]) {
                    try {
                        $passphrase = $this->resolvePassphraseForKey($ver);
                    } catch (\Core\Exceptions\ApplicationException) {
                        continue; // مثلاً APP_KEY کوتاه/مفقود — تلاش بعدی؛ پیام نهایی پایین داده می‌شود
                    }
                    if ($this->runOpensslDecrypt($srcPath, $outGzPath, $passphrase)) {
                        $succeededWith = $label;
                        break;
                    }
                }
                if ($succeededWith === null) {
                    throw new \Core\Exceptions\ApplicationException('رمزگشایی فایل پشتیبان با خطا مواجه شد.'); // معناشناسیِ امروز
                }
                if ($succeededWith !== 'app_key_current') {
                    $this->logger->info('backup.decrypt_used_legacy_key', [
                        'file' => basename($filename),
                        'source' => $succeededWith, // فقط برچسب نسخه — بدون هیچ مقدار کلید
                    ]);
                }
            }
        } finally {
            fclose($fh);
            if (is_string($headerPayloadFile) && is_file($headerPayloadFile)) {
                @unlink($headerPayloadFile);
            }
        }
    }

    /**
     * اجرای `openssl enc -d -aes-256-cbc -pbkdf2 -iter 10000` با passphrase از فایل موقت 0600
     * (سخت‌سازی M-40: کلید هرگز روی argv/لیست پروسه نمی‌رود). true فقط با کد خروج صفر.
     */
    private function runOpensslDecrypt(string $inPath, string $outPath, string $encKeyHex): bool
    {
        $passFile = tempnam(sys_get_temp_dir(), 'bkpass_');
        if ($passFile === false) {
            throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت رمزگشایی پشتیبان');
        }
        file_put_contents($passFile, $encKeyHex);
        chmod($passFile, 0600);
        try {
            $openssl = $this->resolveBinaryPath('openssl');
            $decCmd = sprintf(
                '%s enc -d -aes-256-cbc -pbkdf2 -iter 10000 -in %s -out %s -pass file:%s 2>&1',
                escapeshellarg($openssl),
                escapeshellarg($inPath),
                escapeshellarg($outPath),
                escapeshellarg($passFile)
            );
            exec($decCmd, $decOut, $decCode);
            return $decCode === 0;
        } finally {
            @unlink($passFile); // پاک‌سازی فوری passphrase
        }
    }

    /**
     * [FIX-R89-DR] اعتبارسنجی نام پایگاه دادهٔ مقصد برای بازیابیِ انتخابی (تمرین DR).
     * ۱) قالب سخت‌گیرانه (فقط حروف/رقم/زیرخط، حداکثر ۶۴) ۲) گارد وجود با INFORMATION_SCHEMA.SCHEMATA
     * (سرویس‌ها از گیت raw-SQL کنترلرها مستثنا هستند). نامِ واقعی روی دیسک برگردانده می‌شود
     * (تطبیق دقیق حالت حروف، نه لزوماً ورودی ادمین). نام مقصد اپراتور-محور است و پس از
     * اعتبارسنجی regex بودن echo آن در پیام خطا امن است.
     */
    private function validateTargetDatabaseName(string $targetDb): string
    {
        $targetDb = trim($targetDb);
        // [FIX-S33R2-T33-04a] فهرست سیاه اسکیماهای سیستمی — پیش‌تر هر schema
        // موجود (حتی mysql/sys/information_schema/performance_schema) پذیرفته
        // می‌شد؛ بازیابی روی «mysql» می‌توانست خود سیستم را نابود کند.
        $systemSchemas = ['mysql', 'sys', 'information_schema', 'performance_schema'];
        if (in_array(strtolower($targetDb), $systemSchemas, true)) {
            throw new \Core\Exceptions\ApplicationException(
                'بازیابی روی پایگاه دادهٔ سیستمی «' . $targetDb . '» مجاز نیست.'
            );
        }
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $targetDb) !== 1) {
            throw new \Core\Exceptions\ApplicationException('نام پایگاه دادهٔ مقصد نامعتبر است.');
        }
        $row = $this->db()->fetch(
            'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$targetDb]
        );
        $resolved = ($row !== null && isset($row->SCHEMA_NAME) && is_string($row->SCHEMA_NAME) && $row->SCHEMA_NAME !== '')
            ? $row->SCHEMA_NAME
            : null;
        if ($resolved === null) {
            throw new \Core\Exceptions\ApplicationException("پایگاه دادهٔ مقصد «{$targetDb}» وجود ندارد.");
        }
        return $resolved;
    }

    /** اتصال تازه‌پردازه (lazy) برای پرس‌وجوهای این سرویس — سازندهٔ ۳-آرگومانی فعلی حفظ می‌شود */
    private function db(): \Core\Database
    {
        if ($this->dbConn === null) {
            $this->dbConn = \Core\Database::getInstance();
        }
        return $this->dbConn;
    }

    /**
     * [FIX-X361] حذف استریمیِ بندهای DEFINER از دامپ SQL — بازگشت بدون کاربر SUPER.
     *
     * ریشه (ریسک DR واقعی از راند ۸۹): mysqldump برای VIEWها/تریگرها/روال‌ها
     * «DEFINER=`root`@`127.0.0.1`» می‌نویسد؛ بازیابی با کاربر اپ (chortke) روی
     * ERROR 1227 (Access denied; needs SUPER) می‌شکند. حذف DEFINER یعنی آبجکت‌ها
     * با امنیت INVOKER و کاربرِ فراخوانندهٔ بازیابی ساخته می‌شوند.
     *
     * اجرا کاملاً استریمی است (فایل ~۱۰۰MB هرگز در حافظه لود نمی‌شود):
     *   - چانک ۱MB + دمِ حمل (carry) ۲KB: طولانی‌ترین تطبیق ممکن
     *     «DEFINER=`user`@`host`» حدود ۳۰۰ بایت است، پس تطبیقِ دوتکه‌شده در مرز
     *     چانک‌ها هرگز از دست نمی‌رود (دم پیش از emit مجدداً اسکن می‌شود).
     *   - دو شکل نقل‌قول پوشش داده می‌شود: بک‌تیک (خروجی mysqldump مثل
     *     DEFINER=`root`@`127.0.0.1`) و ساده (DEFINER=user@host).
     *     عبارت «SQL SECURITY DEFINER» (بدون =) عمداً دست‌نخورده می‌ماند.
     *
     * @return int تعداد DEFINERهای حذف‌شده
     */
    private function stripDefinersStreaming(string $srcPath, string $dstPath): int
    {
        // دو الگوی جایگزین: بک‌تیک‌دار (کامن) و ساده — ترتیب مهم است تا بک‌تیک‌دار کامل خورده شود
        $pattern = '/DEFINER=`[^`]*`@`[^`]*`|DEFINER=[A-Za-z0-9_$.\-]+@[A-Za-z0-9_.\-%\[\]:]+/i';
        $in = fopen($srcPath, 'rb');
        if ($in === false) {
            throw new \Core\Exceptions\InfrastructureException('خواندن دامپ برای حذف DEFINER ناموفق بود.');
        }
        $out = fopen($dstPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new \Core\Exceptions\InfrastructureException('ایجاد فایل دامپ بدون DEFINER ناموفق بود.');
        }
        $count = 0;
        $carry = '';
        $ok = false;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 1048576); // ۱MB
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $buffer = $carry . $chunk;
                // جایگزینی با شمارش — هر تطبیق یک DEFINER حذف‌شده است
                $replaced = preg_replace_callback($pattern, static function (array $m) use (&$count): string {
                    $count++;
                    return '';
                }, $buffer);
                if ($replaced === null) {
                    throw new \Core\Exceptions\InfrastructureException('پردازش regex حذف DEFINER ناموفق بود.');
                }
                $buffer = $replaced;
                // دمِ حمل: ۲KB آخر emit نمی‌شود (تطبیق مرزی در چانک بعدی کامل می‌شود)
                if (!feof($in)) {
                    $carry = strlen($buffer) > 2048 ? substr($buffer, -2048) : $buffer;
                    $emit = strlen($buffer) > 2048 ? substr($buffer, 0, strlen($buffer) - 2048) : '';
                } else {
                    $carry = '';
                    $emit = $buffer;
                }
                if ($emit !== '' && fwrite($out, $emit) === false) {
                    throw new \Core\Exceptions\InfrastructureException('نوشتن دامپ بدون DEFINER ناموفق بود.');
                }
            }
            $ok = true;
        } finally {
            fclose($in);
            fclose($out);
            if (!$ok) {
                @unlink($dstPath); // فایل ناقص نباید بماند
            }
        }
        @chmod($dstPath, 0600);
        return $count;
    }

    /**
     * ایجاد پشتیبان دیتابیس
     */
    /** @return array<string, mixed> */
    public function createBackup(?string $description = null, ?string $type = null): array
    {
        $cnfFile = null;
        $requestId = $this->safeRequestId();
        // [FIX-T33-01] نوع بکاپ (manual/scheduled) — نرمال‌شده به مقادیر شناخته‌شدهٔ BackupLog::TYPE_*
        $logType = $this->resolveLogType($type);
        // نام/مسیرهای هدف از ابتدا مشخص می‌شوند تا ردیف شکست (X346) هم نام فایل موردنظر را داشته باشد
        $timestamp = date('YmdHis');
        $filename = "backup_{$timestamp}.sql";
        $filepath = $this->backupDir . '/' . $filename;
        $gzFilepath = $filepath . '.gz';
        $encFilepath = $gzFilepath . '.enc';

        // [X345] فایل‌هایی که در «همهٔ» مسیرها (موفق/ناموفق) باید از بین بروند —
        // هیچ دامپِ plaintext و هیچ فایل موقتی نباید روی دیسک باقی بماند.
        $scratchFiles = [$filepath, $gzFilepath];

        try {
            // [X344] حل مسیر باینری‌ها به‌جای اتکا به PATH پروسهٔ PHP
            $mysqldump = $this->resolveBinaryPath('mysqldump', 'database.mysqldump_path');
            $gzip = $this->resolveBinaryPath('gzip');
            $openssl = $this->resolveBinaryPath('openssl');

            // بررسی سلامت ابزارها (کد خروج صفر = ابزار واقعاً اجراست)
            exec(escapeshellarg($mysqldump) . ' --version 2>&1', $outDump, $retDump);
            if ($retDump !== 0) {
                throw new \Core\Exceptions\InfrastructureException('ابزار mysqldump در سرور یافت نشد یا اجرا نشد (کد ' . $retDump . '). لطفاً نصب/پیکربندی کنید.');
            }
            exec(escapeshellarg($gzip) . ' --version 2>&1', $outGzip, $retGzip);
            if ($retGzip !== 0) {
                throw new \Core\Exceptions\InfrastructureException('ابزار gzip در سرور یافت نشد. لطفاً نصب کنید.');
            }
            exec(escapeshellarg($openssl) . ' version 2>&1', $outSsl, $retSsl);
            if ($retSsl !== 0) {
                throw new \Core\Exceptions\InfrastructureException('ابزار openssl در سرور یافت نشد. لطفاً نصب کنید.');
            }

            // دریافت اطلاعات کامل دیتابیس از لایه پیکربندی مرکزی
            $dbConfig = $this->databaseConnectionConfig();
            $dbName = $dbConfig['name'];
            $dbUser = $dbConfig['user'];
            $dbPass = $dbConfig['pass'];
            $dbHost = $dbConfig['host'];

            // ساخت فایل موقت تنظیمات جهت مخفی‌سازی پسورد دیتابیس
            $cnfFile = tempnam(sys_get_temp_dir(), 'mycnf_');
            $cnfContent = sprintf("[client]\npassword=%s\n", $dbPass);
            file_put_contents($cnfFile, $cnfContent);
            chmod($cnfFile, 0600);

            // [X345] stderr به فایل موقتِ جدا می‌رود (هرگز داخل فایل دامپ نوشته نمی‌شود)
            // + فلگ‌های --routines/--events برای آیندهٔ روال‌ها/رویدادها (اکنون بی‌ضرر)
            $stderrFile = sys_get_temp_dir() . '/chortke-dump-stderr-' . uniqid('', true);
            $scratchFiles[] = $stderrFile;

            // دستور mysqldump با استفاده از --defaults-extra-file
            // [FIX-S33R2-M33A-03] --port و --default-character-set صریح — پیش‌تر
            // پورت فقط از defaults-extra-file فاقد مقدار و charset اصلاً ارسال
            // نمی‌شد؛ با پورت غیرپیش‌فرض به سرور اشتباه و بدون utf8mb4 صریح،
            // دادهٔ ۴-بایتی در چرخهٔ dump/restore در خطر بود.
            $command = sprintf(
                '%s --defaults-extra-file=%s --single-transaction --quick --skip-lock-tables --routines --events --host=%s --port=%d --default-character-set=%s --user=%s %s > %s 2>%s',
                escapeshellarg($mysqldump),
                escapeshellarg($cnfFile),
                escapeshellarg($dbHost),
                (int)($dbConfig['port'] ?? 3306),
                escapeshellarg($dbConfig['charset'] ?? 'utf8mb4'),
                escapeshellarg($dbUser),
                escapeshellarg($dbName),
                escapeshellarg($filepath),
                escapeshellarg($stderrFile)
            );

            exec($command, $output, $exitCode);

            $dumpStderr = is_file($stderrFile) ? (string)file_get_contents($stderrFile) : '';
            $dumpStderrTail = trim($dumpStderr);

            // [X345] اعتبارسنجی کامل دامپ: کد خروج + فایل موجود و غیرخالی + stderr بی‌خطا
            if ($exitCode !== 0 || !is_file($filepath) || (int)filesize($filepath) === 0) {
                $detail = $exitCode !== 0 ? 'کد خروج ' . $exitCode : 'فایل دامپ ناموجود یا خالی است';
                if ($dumpStderrTail !== '') {
                    $detail .= ' | ' . mb_substr($dumpStderrTail, -600);
                }
                throw new \Core\Exceptions\InfrastructureException('خطا در اجرای mysqldump: ' . $detail);
            }
            if ($this->stderrHasBlockingErrors($dumpStderr)) {
                throw new \Core\Exceptions\InfrastructureException('خطا در اجرای mysqldump: خروجی stderr حاوی خطای جدی است | ' . mb_substr($dumpStderrTail, -600));
            }

            // [FIX-X361] حذف استریمیِ DEFINERها پیش از فشرده‌سازی (ریسک DR راند ۸۹):
            // دامپ سالم بدون DEFINER جایگزین دامپ خام می‌شود تا بازیابی با کاربر اپ
            // (غیر-SUPER) روی ERROR 1227 نخورد. شکست حذف = مردودکردن بکاپ (fail-closed).
            $definerlessFilepath = $filepath . '.nodef';
            $scratchFiles[] = $definerlessFilepath;
            $definerCount = $this->stripDefinersStreaming($filepath, $definerlessFilepath);
            if (!is_file($definerlessFilepath) || (int)filesize($definerlessFilepath) === 0) {
                throw new \Core\Exceptions\InfrastructureException('دامپ پس از حذف DEFINER خالی شد — بکاپ مردود شد.');
            }
            if (!rename($definerlessFilepath, $filepath)) {
                throw new \Core\Exceptions\InfrastructureException('جایگزینی دامپ بدون DEFINER ناموفق بود.');
            }
            $this->logger->info('backup.definer_stripped', [
                'count' => $definerCount,
                'filename' => $filename,
            ]);
            // صفر بودن شمارش خطا نیست (بدون ویو/روال/تریگر) — فقط برای ردگیری ثبت می‌شود

            // فشرده‌سازی فایل
            exec(escapeshellarg($gzip) . ' ' . escapeshellarg($filepath), $compressOutput, $compressCode);
            // [X345] کد خروج gzip باید بررسی شود (قبلاً نادیده گرفته می‌شد)
            if ($compressCode !== 0 || !is_file($gzFilepath) || (int)filesize($gzFilepath) === 0) {
                throw new \Core\Exceptions\InfrastructureException('خطا در فشرده‌سازی پشتیبان (gzip کد ' . $compressCode . '): ' . implode("\n", array_slice($compressOutput, -5)));
            }

            // Encryption using OpenSSL CLI (پشتیبانی استاندارد از OpenSSL 3.0+ و الزام تعداد دفعات تکرار PBKDF2)
            // [FIX-R89-KEYVER] کلید از منبع واحد resolvePassphraseForKey(null) = APP_KEY فعلی
            // می‌آید و نسخهٔ فعلی در هدر ابتدای فایل ثبت می‌شود تا چرخش APP_KEY بکاپ‌های
            // قدیمی را بی‌مصرف نکند (نقشهٔ legacy: BACKUP_LEGACY_KEYS).
            $encKey = $this->resolvePassphraseForKey(null);
            // L-40/M-40 hardening: never pass backup encryption secrets on the
            // process command line (`ps` can expose argv). Provide the passphrase
            // through an owner-only temporary file and wipe it immediately after use.
            $passFile = tempnam(sys_get_temp_dir(), 'bkpass_');
            if ($passFile === false) {
                throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت رمزنگاری پشتیبان');
            }
            $scratchFiles[] = $passFile;
            file_put_contents($passFile, $encKey);
            chmod($passFile, 0600);

            // [FIX-R89-KEYVER] خروجی openssl اول به فایل .part می‌رود؛ فایل نهایی =
            // هدر نسخهٔ کلید + کپی استریمی payload (بدون لود کامل در حافظه)
            $encPartFilepath = $encFilepath . '.part';
            $scratchFiles[] = $encPartFilepath;

            $encCmd = sprintf(
                '%s enc -aes-256-cbc -salt -pbkdf2 -iter 10000 -in %s -out %s -pass file:%s 2>&1',
                escapeshellarg($openssl),
                escapeshellarg($gzFilepath),
                escapeshellarg($encPartFilepath),
                escapeshellarg($passFile)
            );
            exec($encCmd, $encOut, $encCode);
            @unlink($passFile);

            if ($encCode !== 0) {
                // [X345] فایل ناقص .enc/.part هم نباید روی دیسک بماند
                $scratchFiles[] = $encFilepath;
                throw new \Core\Exceptions\ApplicationException('رمزنگاری فایل پشتیبان با خطا مواجه شد: ' . implode("\n", $encOut));
            }
            @unlink($gzFilepath); // Remove unencrypted gz

            // [FIX-R89-KEYVER] هدر نسخهٔ کلید پیش از payload — پس از این، فایل نهایی کامل است
            // FIX-R36-W3 (F-A11-05): passphrase پاس می‌شود → پاکت CHBKEAP2 با MAC
            $this->prependHeaderAndFinalize($encPartFilepath, $encFilepath, $encKey);

            $finalFilepath = $encFilepath;
            @chmod($finalFilepath, 0600);

            // Integrity Check: SHA-256 روی «فایل نهایی» (هدر + payload) — مسیر restore
            // هم دقیقاً همین فایل کامل را هش می‌کند، پس دو طرف همیشه سازگارند.
            $checksum = hash_file('sha256', $finalFilepath);
            $fileSize = filesize($finalFilepath) ?: 0;

            $this->logger->info('backup.created', [
                'filename' => basename($finalFilepath),
                'size' => $fileSize,
                'checksum' => $checksum,
                'request_id' => $requestId,
                'description' => $description,
                'timestamp' => $timestamp
            ]);

            // ذخیره اطلاعات پشتیبان
            // [X346] file_path قراردادِ موجود را حفظ می‌کند (basename — restore/cleanup به آن تکیه دارند)
            // و ستون مردهٔ filename نیز از این پس پر می‌شود.
            // [FIX-R91-B] offsite_status='pending' روی ردیف‌های سالم — جاروب شبانه آپلود می‌کند
            // و شمارش DEFINER حذف‌شده [FIX-X361] در توضیح ردیف برای حسابرسی ثبت می‌شود.
            // [X377 راند ۹۸] suffix X361 **همیشه** نوشته می‌شود (حتی با توضیحِ خالی —
            // توضیح = فقط suffix) تا «آخرین DEFINER-strip» در UI بکاپ برای هر بکاپِ
            // تازه‌ای قابل نمایش باشد؛ قبلاً بکاپ بدون توضیح، شمارش را فقط در لاگ نگه می‌داشت.
            $logDescription = ($description === null ? '' : $description . ' | ')
                . 'X361: DEFINER-strip=' . $definerCount;
            $backupLogId = $this->backupLogModel->logBackup([
                'request_id' => $requestId,
                'status' => 'completed',
                'type' => $logType,
                'file_path' => basename($finalFilepath),
                'filename' => basename($finalFilepath),
                'size_bytes' => $fileSize,
                'checksum' => $checksum,
                'offsite_status' => 'pending',
                'description' => $logDescription,
                'created_at' => date('Y-m-d H:i:s'),
                'completed_at' => date('Y-m-d H:i:s'),
            ]);

            // [FIX-R91-B] آپلود آف‌سایت best-effort بلافاصله پس از ساخت بکاپ:
            // موفق → ردیف «uploaded» می‌شود؛ هر شکست/غیرفعال‌بودن → ردیف «pending» می‌ماند
            // و جاروب بعدی (کرون syncPending) دوباره تلاش می‌کند. هیچ استثنایی اینجا
            // بکاپِ سالم را ناموفق نمی‌کند.
            if ($this->offsite !== null && $backupLogId > 0) {
                try {
                    $pushResult = $this->offsite->pushBackup([
                        'id' => $backupLogId,
                        'file_path' => basename($finalFilepath),
                        'size_bytes' => $fileSize,
                    ]);
                    if (($pushResult['success'] ?? false) === true && is_string($pushResult['remote_key'] ?? null)) {
                        try {
                            $this->backupLogModel->markOffsite(
                                $backupLogId,
                                'uploaded',
                                str_value($pushResult['remote_key']),
                                null
                            );
                        } catch (\Throwable $markError) {
                            $this->logger->warning('offsite.status_write_failed', [
                                'backup_id' => $backupLogId,
                                'error' => str_value($markError->getMessage()),
                            ]);
                        }
                        $this->logger->info('offsite.best_effort_uploaded', [
                            'backup_id' => $backupLogId,
                            'remote_key' => $pushResult['remote_key'],
                        ]);
                    }
                    // ناموفق → عمداً «pending» می‌ماند (بدون تغییر وضعیت) — sweep بعدی دوباره تلاش می‌کند
                } catch (\Throwable $offsiteError) {
                    $this->logger->warning('offsite.best_effort_upload_failed', [
                        'backup_id' => $backupLogId,
                        'error' => str_value($offsiteError->getMessage()),
                    ]);
                }
            }

            return [
                'success' => true,
                'filename' => basename($finalFilepath),
                'size' => $this->formatBytes($fileSize),
                'path' => $finalFilepath,
                'timestamp' => $timestamp
            ];

        } catch (\Exception $e) {
            $this->logger->error('backup.creation_failed', ['error' => $e->getMessage()]);
            // [X346] ثبت شکست در backup_logs — قبلاً شکست‌ها فقط در لاگ/Sentry می‌رفتند
            try {
                $this->backupLogModel->logBackup([
                    'request_id' => $requestId,
                    'status' => 'failed',
                    'type' => $logType,
                    'file_path' => $filename,
                    'filename' => $filename,
                    'size_bytes' => 0,
                    'checksum' => null,
                    'description' => mb_substr(str_value($e->getMessage()), 0, 900),
                    'created_at' => date('Y-m-d H:i:s'),
                    'completed_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $logError) {
                // ثبت ردیف شکست نباید پیام خطای اصلی را بپوشاند
                $this->logger->error('backup.failure_log_write_failed', ['error' => str_value($logError->getMessage())]);
            }
            if (class_exists(\App\Services\Sentry\SentryExceptionHandler::class)) {
                \App\Services\Sentry\SentryExceptionHandler::captureMessage('Backup failed: ' . $e->getMessage(), 'critical', null, ['component' => 'BackupService']);
            }
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        } finally {
            // [X345] پاکسازی همهٔ فایل‌های موقت/plaintext در هر مسیر (موفق یا ناموفق)
            foreach ($scratchFiles as $scratch) {
                if (is_string($scratch) && $scratch !== '' && is_file($scratch)) {
                    @unlink($scratch);
                }
            }
            if ($cnfFile && file_exists($cnfFile)) {
                unlink($cnfFile);
            }
        }
    }

    /**
     * [FIX-T33-01] (دور ۱ — S33R1): نرمال‌سازی «نوع» بکاپ پیش از ثبت در backup_logs.
     * مقادیر مجاز فقط از منبع یگانهٔ BackupLog::TYPE_* می‌آیند؛ مقدار ناشناخته/null
     * برای سازگاری با تمام فراخوان‌های موجود (دستی/اسنپ‌شات restore) به 'manual'
     * برمی‌گردد — پیش از این نوع همیشه literal 'manual' بود.
     */
    private function resolveLogType(?string $type): string
    {
        return in_array($type, [BackupLog::TYPE_MANUAL, BackupLog::TYPE_SCHEDULED], true)
            ? (string)$type
            : BackupLog::TYPE_MANUAL;
    }

    /**
     * دریافت لیست پشتیبان‌ها.
     * [X382 راند ۱۰۲] $status اختیاری — فیلتر وضعیت (completed|failed|null=همه) برای صف شکست‌ها.
     * 🛡️ FIX-PS-C2: داک‌بلاک‌های جدا قبلی @return را ثبت نمی‌کردند — ادغام شد.
     *
     * @return array<string, mixed>
     */
    public function getBackups(int $limit = 50, int $offset = 0, ?string $status = null): array
    {
        try {
            $logs = $this->backupLogModel->getRecentBackups($limit, $offset, $status);

            return [
                'success' => true,
                'backups' => $logs,
                'count' => count($logs)
            ];

        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    public function verifyStoredBackup(string $filename, string $expectedChecksum): bool
    {
        $filename = basename($filename);
        if ($filename === '' || $expectedChecksum === '') {
            return false;
        }

        $candidate = $this->backupDir . DIRECTORY_SEPARATOR . $filename;
        $realFile = realpath($candidate);
        $realRoot = realpath($this->backupDir);
        if (
            $realFile === false
            || $realRoot === false
            || !is_file($realFile)
            || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)
        ) {
            return false;
        }

        $actualChecksum = hash_file('sha256', $realFile);
        return is_string($actualChecksum) && hash_equals($expectedChecksum, $actualChecksum);
    }

    /** @return array<string, mixed>|null */
    public function getBackupById(int $backupId): ?array
    {
        return $this->backupLogModel->findById($backupId);
    }

    /**
     * حذف پشتیبان قدیمی‌ها (قدیمی‌تر از X روز)
     */
    /** @return array<string, mixed> */
    public function cleanupOldBackups(int $daysToKeep = 30, int $minKeepCompleted = 7): array
    {
        try {
            $cutoffDate = date('Y-m-d H:i:s', time() - ($daysToKeep * 86400));

            // دریافت فایل‌های قدیمی
            // FIX-R36-W3 (F-A11-06): واکشی با id — فایل‌های واقعی فقط پس از
            // unlink موفق حذف‌شده تلقی می‌شوند؛ رکوردهای خراب/خالی نیز از جدول
            // پاک می‌شوند تا یک مسیر نامعتبر در هر اجرای cleanup تکرار نشود.
            // فایل‌هایی که unlinkشان شکست می‌خورد (permission/immutable) همچنان
            // در DB می‌مانند تا جاروب بعدی دوباره تلاش کند.
            $oldBackups = $this->backupLogModel->getOlderThanRecords($cutoffDate);

            // [FIX-T33-01] (دور ۱ — S33R1): حداقل‌نگه‌داری — N نسخهٔ سالمِ جدید
            // (status='completed') و تازه‌ترین نسخهٔ آپلودشدهٔ آف‌سایت، حتی قدیمی‌تر
            // از آستانهٔ روزها هم حذف نمی‌شوند. اگر محاسبهٔ فهرستِ حفاظت خودش شکست
            // بخورد، کل cleanup سقط می‌کند (fail-closed) — حذفِ صرفاً سن‌محور بدون
            // اطلاع از نسخه‌های حفاظت‌شده، همان ریسک T33-01 است.
            $minKeepCompleted = max(0, $minKeepCompleted);
            try {
                $protectedIds = $this->backupLogModel->getMinRetentionIds($minKeepCompleted);
            } catch (\Throwable $retentionError) {
                $this->logger->error('backup.cleanup_retention_lookup_failed', [
                    'error' => str_value($retentionError->getMessage()),
                ]);
                return [
                    'success' => false,
                    'error'   => 'retention_lookup_failed (cleanup aborted to protect minimum retention)',
                ];
            }
            $protectedMap = array_fill_keys(
                array_map('intval', is_array($protectedIds) ? $protectedIds : []),
                true
            );
            $keptByPolicy = 0;

            $deleted = 0;
            $recordIdsToDelete = [];
            $unlinkFailures = 0;
            // 🛡️ FIX-S26A-F2: گارد basename/containment — file_path از رکورد DB
            // (ورودی غیرِمطمئن) هرگز مستقیم به unlink نمی‌رسد: نامِ حاوی جداکنندهٔ
            // مسیر/خالی رد می‌شود و پس از realpath، فقط فایلِ «داخل ریشهٔ بکاپ»
            // حذف می‌شود (ضد path-traversal مثل ../../etc/passwd).
            $realRoot = realpath($this->backupDir);
            foreach ($oldBackups as $backup) {
                $backup = (array)$backup;
                $recordId = (int)($backup['id'] ?? 0);
                if ($recordId > 0 && isset($protectedMap[$recordId])) {
                    // [FIX-T33-01] ردیف حفاظت‌شدهٔ حداقل‌نگه‌داری — دست‌نخورده می‌ماند
                    $keptByPolicy++;
                    continue;
                }
                $filename = (string)($backup['file_path'] ?? '');
                if ($filename === '' || str_contains($filename, '/') || str_contains($filename, '\\')) {
                    // هیچ مسیر فایلی برای این رکورد معتبر نیست؛ حذف فقط رکورد
                    // malformed را انجام می‌دهد و هرگز unlink روی ورودی خام نمی‌زند.
                    if ($recordId > 0) $recordIdsToDelete[] = $recordId;
                    continue;
                }
                $filepath = $this->backupDir . '/' . $filename;
                if (!file_exists($filepath)) {
                    // فایل از قبل غایب → چیزی یتیم نمی‌ماند؛ رکورد حذف می‌شود (رفتار قدیمی)
                    if ($recordId > 0) $recordIdsToDelete[] = $recordId;
                    continue;
                }
                $realFile = realpath($filepath);
                if (
                    $realRoot === false || $realFile === false
                    || !is_file($realFile)
                    || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)
                ) {
                    // خارج از ریشهٔ بکاپ → هرگز unlink؛ رکورد هم fail-closed نگه داشته می‌شود
                    $this->logger->warning('backup.cleanup_record_outside_root_kept', ['file' => $filename]);
                    continue;
                }
                if (@unlink($realFile)) {
                    $deleted++;
                    if ($recordId > 0) $recordIdsToDelete[] = $recordId;
                } else {
                    // FIX-R36-W3 (F-A11-06): unlink شکست خورد → رکورد در DB می‌ماند
                    // تا جاروب بعدی دوباره تلاش کند (بدون رکورد، فایل برای همیشه یتیم است)
                    $unlinkFailures++;
                    $this->logger->warning('backup.cleanup_unlink_failed_record_kept', ['file' => $filename]);
                }
            }

            // حذف سوابق — فقط رکوردهای فایل‌های واقعاً حذف‌شده/غایب
            if ($recordIdsToDelete !== []) {
                $this->backupLogModel->deleteByIds($recordIdsToDelete);
            }

            $this->logger->info('backup.cleanup_completed', [
                'deleted' => $deleted,
                'records_deleted' => count($recordIdsToDelete),
                'unlink_failures_kept' => $unlinkFailures,
                'kept_by_policy' => $keptByPolicy,
                'min_keep_completed' => $minKeepCompleted,
            ]);

            return [
                'success' => true,
                'deleted' => $deleted,
                'kept_by_policy' => $keptByPolicy,
                'min_keep_completed' => $minKeepCompleted,
                'message' => "Deleted {$deleted} old backups (older than {$daysToKeep} days; kept by min-retention policy: {$keptByPolicy})"
            ];

        } catch (\Exception $e) {
            $this->logger->error('backup.cleanup_failed', ['error' => $e->getMessage()]);
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * بازیابی از پشتیبان
     *
     * [FIX-R89-DR] $targetDb (اختیاری): پایگاه دادهٔ مقصد برای بازیابیِ تمرینی DR.
     *   null یا نام پایگاه دادهٔ زندهٔ فعلی → عین رفتار امروز (snapshot اضطراری مگر skipSnapshot).
     *   نامِ دیگر (مثلاً chortk_dr_rehearsal) → پس از اعتبارسنجی regex + گارد وجود، بازیابی در
     *   مقصد انجام می‌شود و snapshot اضطراریِ زنده عمداً skip می‌شود (منبع زنده دست نمی‌خورد؛
     *   لاگ info با کلید restore.snapshot_skipped_off_target) و نام مقصد در خلاصهٔ خروجی می‌آید.
     */
    /** @return array<string, mixed> */
    public function restoreBackup(string $filename, bool $skipSnapshot = false, ?string $targetDb = null): array
    {
        $cnfFile = null;
        $tempSqlFile = null;
        $tempGzFile = null;
        // [FIX-S33R2-T33-04] حالت تعمیر در طول بازیابی زنده — وضعیت قبلی برای بازگردانی
        $maintenanceWasOn = false;
        $maintenanceActivated = false;
        // [FIX-S33R2-R2، بازبینی مستقل #۴] بازیابی «موفق» نبود؟ حالت تعمیری که
        // خودمان روشن کرده‌ایم خاموش نمی‌شود — سایت روی دیتابیسِ احتمالاً
        // نیمه‌بازیابی‌شده بازگشایی نمی‌شود (fail-closed؛ پیام به ادمین هم می‌گوید).
        $restoreOutcomeOk = false;
        try {
            // [FIX-S33R2-T33-04e] import سنگین است؛ تلاش برای رفع سقف زمان اجرای PHP
            // (در CLI همیشه مجاز؛ در وب ممکن است نادیده گرفته شود — تلاش بی‌ضرر است).
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            // [FIX-R89-DR] حل/اعتبارسنجی مقصد قبل از هر عملیات دیگری
            $liveDbName = $this->databaseConnectionConfig()['name'];
            $resolvedTargetDb = null;
            $offTarget = false;
            if ($targetDb !== null && trim($targetDb) !== '') {
                $resolvedTargetDb = $this->validateTargetDatabaseName($targetDb);
                $offTarget = ($resolvedTargetDb !== $liveDbName);
            }

            // ── [FIX-S33R2-M33A-04] اعتبارسنجی کامل «پیش از» snapshot اضطراری ──
            // ترتیب قدیمی: snapshot (دو dump کامل + آپلود best-effort) «قبل از»
            // اعتبارسنجی نام فایل/checksum/رمزگشایی اجرا می‌شد؛ فایل خراب/نامعتبر نیز
            // هزینهٔ کامل snapshot را تحمیل می‌کرد. اکنون همهٔ گاردهای ارزان پیش از
            // هزینهٔ سنگین میان‌بر می‌شوند (بلوک snapshot پس از اعتبارسنجی آمده است).
            $filename = basename($filename);
            // Validate filename format strictly
            if (!preg_match('/^[a-zA-Z0-9_\-\.]+\.(sql|gz|enc)$/i', $filename)) {
                throw new \InvalidArgumentException('نام فایل پشتیبان نامعتبر است');
            }

            $baseReal = realpath($this->backupDir);
            if ($baseReal === false) {
                throw new \Core\Exceptions\ApplicationException('مسیر پوشه پشتیبان نامعتبر است');
            }

            $filepath = $this->backupDir . '/' . $filename;
            if (!file_exists($filepath)) {
                throw new \Core\Exceptions\NotFoundException('فایل پشتیبان یافت نشد');
            }

            $fileReal = realpath($filepath);
            if ($fileReal === false || strpos($fileReal, $baseReal) !== 0) {
                throw new \Core\Exceptions\SecurityException('مسیر فایل نامعتبر است');
            }
            
            // 2. Checksum Verification
            $backupRecord = $this->backupLogModel->findByFilename($filename);
            if (!$backupRecord || empty($backupRecord['checksum'])) {
                throw new \Core\Exceptions\NotFoundException('اطلاعات فایل پشتیبان یافت نشد');
            }
            
            // [FIX-S33R2-M33A-05] مقایسهٔ checksum با hash_equals (نه !== خام) —
            // الگوی خود پروژه در verifyPayloadMac؛ مقایسهٔ زمان-ثابت، بدون تغییر رفتار.
            $currentChecksum = hash_file('sha256', $fileReal);
            if (!hash_equals((string)$backupRecord['checksum'], (string)$currentChecksum)) {
                $this->logger->critical('backup.checksum_mismatch', [
                    'file' => $filename,
                    'expected' => $backupRecord['checksum'],
                    'actual' => $currentChecksum
                ]);
                throw new \Core\Exceptions\SecurityException('بررسی صحت فایل پشتیبان ناموفق بود؛ ممکن است فایل دستکاری یا خراب شده باشد.');
            }

            $restoreSourcePath = $fileReal;
            
            // Decrypt if encrypted
            $isEncrypted = (strtolower(substr($filename, -4)) === '.enc');
            if ($isEncrypted) {
                // [FIX-S33R2-N02/M33A-02] خروجیِ رمزگشایی (دامپ plaintext کامل) از
                // «لحظهٔ تولد» 0600 است (مسیر قدیمی: tempnam().'.gz' که openssl با
                // umask پیش‌فرض 0644 می‌ساخت + فایل پایهٔ tempnam یتیم می‌ماند).
                $tempGzFile = $this->createSecureTempPath('dbdec_', '.gz');
                // [FIX-R89-KEYVER] رمزگشایی با آگاهی از هدر نسخهٔ کلید + مسیر legacy بدون هدر
                // (هدر و fallback داخل decryptEncryptedBackup — بهداشت فایل موقت همان امروز)
                $this->decryptEncryptedBackup($restoreSourcePath, $tempGzFile, $filename);
                $restoreSourcePath = $tempGzFile;
            }

            $isCompressed = (strtolower(substr($restoreSourcePath, -3)) === '.gz');

            // Safe non-destructive decompression using native PHP zlib streams to local temp with Zip Bomb Protection (Issue #26 Fix)
            if ($isCompressed) {
                if (!function_exists('gzopen')) {
                    throw new \Core\Exceptions\InfrastructureException('پشتیبانی از استخراج Zlib در این محیط PHP وجود ندارد');
                }

                $tempSqlFile = tempnam(sys_get_temp_dir(), 'dbrestore_');
                if ($tempSqlFile === false) {
                    throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت استخراج');
                }

                // [FIX-S33R2-M33A-01] استخراج سخت‌گیرانه: خطای gzread/fwrite دیگر
                // بی‌صدا نادیده گرفته نمی‌شود؛ آرشیو بریده/خراب بی‌خطا «موفق»
                // نمی‌شود (پروب بازبینی: آرشیو بریدهٔ ۲۰۰ بایتی با کد قدیمی
                // ۴۰KB از ۱۰۰KB را بی‌هیچ خطایی «موفق» استخراج می‌کرد).
                $this->extractGzipSafely($restoreSourcePath, $tempSqlFile, $this->maxExtractedBytes());

                // [FIX-S33R2-M33A-01] گیت پایانی یکپارچگی: دامپ کامل mysqldump همیشه
                // با پانوشت «-- Dump completed» پایان می‌یابد (سرویس خود پروژه با
                // --comments پیش‌فرض mysqldump دامپ می‌گیرد و هرگز --skip-comments
                // نمی‌دهد)؛ دامپ بریده این نشانگر را ندارد. fail-closed.
                if (!$this->sqlDumpLooksComplete($tempSqlFile)) {
                    throw new \Core\Exceptions\SecurityException(
                        'دامپ استخراج‌شده کامل نیست (پانوشت پایان mysqldump یافت نشد)؛ ' .
                        'بازیابی لغو شد — فایل پشتیبان احتمالاً بریده یا ناقص است.'
                    );
                }

                $restoreSourcePath = $tempSqlFile;
            }

            if ($offTarget) {
                // بازیابی در پایگاه دادهٔ «متفاوت» (scratch/تمرین DR) → پیش‌نمایش اضطراری لازم نیست؛
                // این بازیابی به پایگاه دادهٔ زنده آسیبی نمی‌زند.
                $this->logger->info('restore.snapshot_skipped_off_target', [
                    'target_db' => $resolvedTargetDb,
                    'live_db' => $liveDbName,
                ]);
            } elseif (!$skipSnapshot) {
                // 1. Create emergency snapshot — پس از اعتبارسنجی کامل (FIX-S33R2-M33A-04)
                $snapshotResult = $this->createBackup('pre-restore-snapshot-' . time());
                if (!$snapshotResult['success']) {
                    throw new \Core\Exceptions\ApplicationException('بازیابی لغو شد: ایجاد پشتیبان اضطراری با خطا مواجه شد.');
                }
            }

            // دریافت تنظیمات دیتابیس از لایه مرکزی
            // [FIX-R89-DR] نامِ دستور mysql = مقصدِ حل‌شده (null → پایگاه دادهٔ زندهٔ فعلی)
            $dbConfig = $this->databaseConnectionConfig($resolvedTargetDb);
            $dbName = $dbConfig['name'];
            $dbUser = $dbConfig['user'];
            $dbPass = $dbConfig['pass'];
            $dbHost = $dbConfig['host'];
            // [FIX-S33R2-M33A-03] پورت و charset صریح — پیش‌تر نادیده گرفته می‌شدند:
            // با پورت غیرپیش‌فرض به سرور اشتباه و بدون utf8mb4 صریح، دادهٔ ۴-بایتی
            // در چرخهٔ dump/restore در خطر بود.
            $dbPort = $dbConfig['port'];
            $dbCharset = $dbConfig['charset'];

            // ساخت فایل موقت تنظیمات جهت مخفی‌سازی پسورد دیتابیس
            $cnfFile = tempnam(sys_get_temp_dir(), 'mycnf_');
            $cnfContent = sprintf("[client]\npassword=%s\n", $dbPass);
            file_put_contents($cnfFile, $cnfContent);
            chmod($cnfFile, 0600);

            // [FIX-S33R2-T33-04b] فعال‌سازی خودکار حالت تعمیر برای بازیابیِ پایگاه دادهٔ
            // زنده — پیش‌تر import سنگین DROP/CREATE روی دیتابیس زنده در حالی اجرا می‌شد
            // که کاربران/صف‌ها هم‌زمان می‌نوشتند. فقط برای بازیابی زنده (نه مقصد DR جدا).
            if (!$offTarget) {
                $maintenanceWasOn = $this->activateRestoreMaintenance();
                $maintenanceActivated = !$maintenanceWasOn;
            }

            // دستور mysql import با استفاده از --defaults-extra-file
            // [X344] حل مسیر باینری mysql به‌جای اتکا به PATH پروسهٔ PHP
            $mysqlPath = $this->resolveBinaryPath('mysql', 'database.mysql_path');
            $command = sprintf(
                '%s --defaults-extra-file=%s --host=%s --port=%d --default-character-set=%s --user=%s %s < %s 2>&1',
                escapeshellarg($mysqlPath),
                escapeshellarg($cnfFile),
                escapeshellarg($dbHost),
                $dbPort,
                escapeshellarg($dbCharset),
                escapeshellarg($dbUser),
                escapeshellarg($dbName),
                escapeshellarg($restoreSourcePath)
            );

            exec($command, $output, $exitCode);

            if ($exitCode !== 0) {
                // Log the output privately, do NOT leak it back to user
                $this->logger->error('backup.restore_command_failed', [
                    'filename' => $filename,
                    'exit_code' => $exitCode,
                    'output' => implode("\n", $output)
                ]);
                throw new \Core\Exceptions\ApplicationException('خطای سیستمی در بازیابی پایگاه داده. لطفاً لاگ‌ها را بررسی کنید.');
            }

            // [FIX-S33R2-T33-04c] راستی‌آزمایی سلامت پس از بازیابی — پیش‌تر موفقیتِ
            // صرفِ exit-code کافی شمرده می‌شد؛ import نیمه‌بازیابی‌شده نیز «موفق»
            // گزارش می‌شد. اکنون اتصال تازه به مقصد زده می‌شود و وجود جدول‌های
            // هسته + شمار ردیف‌ها سنجیده می‌شود؛ شکست = گزارش صریح نیمه‌بازیابی.
            $verifiedUsers = $this->verifyRestoredDatabase($dbConfig);

            $this->logger->info('backup.restored', [
                'filename' => $filename,
                'target_db' => $dbName, // [FIX-R89-DR] مقصد واقعی بازیابی در لاگ
                'verified_users_rows' => $verifiedUsers,
                'timestamp' => date('Y-m-d H:i:s')
            ]);

            // [FIX-S33R2-R2] بازیابی کامل و راستی‌آزمایی‌شده — بازگشایی مجاز است
            $restoreOutcomeOk = true;

            return [
                'success' => true,
                'message' => $offTarget
                    ? 'Backup restored successfully into target database ' . $dbName
                    : 'Backup restored successfully',
                // [FIX-R89-DR] خلاصهٔ بازیابی همیشه مقصد را نام می‌برد (تمرین DR بدون ابهام)
                'target_db' => $dbName,
                'off_target' => $offTarget,
                'verified_users_rows' => $verifiedUsers,
            ];

        } catch (\Exception $e) {
            $this->logger->error('backup.restore_failed', [
                'filename' => $filename,
                'error' => $e->getMessage()
            ]);
            // [FIX-S33R2-R2] شکست بازیابی — اگر حالت تعمیر را خودمان روشن کرده‌ایم،
            // روشن می‌ماند تا ادمین وضعیت را بررسی کند (بازگشایی خودکارِ سایت روی
            // دیتابیس احتمالاً نیمه‌بازیابی = ریسک بالاتر از ماندن حالت تعمیر).
            $errorSuffix = ($maintenanceActivated && !$restoreOutcomeOk)
                ? ' — حالت تعمیر برای محافظت از دیتابیس نیمه‌بازیابی‌شده فعال ماند؛ پس از بررسی، از تنظیمات آن را خاموش کنید.'
                : '';
            return [
                'success' => false,
                'error' => $e->getMessage() . $errorSuffix
            ];
        } finally {
            if ($cnfFile && file_exists($cnfFile)) {
                @unlink($cnfFile);
            }
            if ($tempSqlFile && file_exists($tempSqlFile)) {
                @unlink($tempSqlFile);
            }
            if ($tempGzFile && file_exists($tempGzFile)) {
                @unlink($tempGzFile);
            }
            // [FIX-S33R2-T33-04b + R2#۴] بازگرداندن حالت تعمیر به وضعیت قبلی — فقط
            // اگر خودمان روشنش کرده‌ایم «و» بازیابی موفق بوده است؛ در شکست، روشن
            // می‌ماند (fail-closed) و پیام خطا ادمین را راهنمایی می‌کند.
            if ($maintenanceActivated && $restoreOutcomeOk) {
                $this->deactivateRestoreMaintenance();
            }
        }
    }

    /**
     * [FIX-S33R2-M33A-01] استخراج gzip سخت‌گیرانه — هر خطای gzread/fwrite استثنا
     * می‌شود؛ آرشیو بریده دیگر بی‌صدا «موفق» استخراج نمی‌شود.
     *
     * @return int تعداد بایت‌های استخراج‌شده
     */
    private function extractGzipSafely(string $srcPath, string $dstPath, int $maxExtractedBytes): int
    {
        $gz = @gzopen($srcPath, 'rb');
        $out = @fopen($dstPath, 'wb');

        if ($gz === false || $out === false) {
            if ($gz !== false) {
                gzclose($gz);
            }
            if ($out !== false) {
                fclose($out);
            }
            throw new \Core\Exceptions\ApplicationException('خطا در باز کردن فایل‌های پشتیبان برای استخراج');
        }

        $extractedBytes = 0;
        try {
            while (!gzeof($gz)) {
                $data = gzread($gz, 65536);
                if ($data === false) {
                    // M33A-01: خطای خواندن zlib (آرشیو بریده/خراب) — پیش‌تر نادیده گرفته می‌شد
                    throw new \Core\Exceptions\ApplicationException(
                        'خطا در خواندن آرشیو فشرده پشتیبان (فایل بریده یا خراب است).'
                    );
                }
                if ($data === '') {
                    continue;
                }
                $extractedBytes += strlen($data);
                if ($extractedBytes > $maxExtractedBytes) {
                    throw new \Core\Exceptions\SecurityException(
                        'حجم استخراج‌شده فایل پشتیبان از سقف مجاز ' . (int)($maxExtractedBytes / 1048576) . ' مگابایت فراتر رفت (Gzip Bomb Protection).'
                    );
                }
                // M33A-01: شکست نوشتن (دیسک پر/قطع) — پیش‌تر نادیده گرفته می‌شد
                if (fwrite($out, $data) === false) {
                    throw new \Core\Exceptions\ApplicationException(
                        'خطا در نوشتن فایل استخراج‌شدهٔ پشتیبان روی دیسک.'
                    );
                }
            }
        } finally {
            gzclose($gz);
            fclose($out);
        }

        return $extractedBytes;
    }

    /**
     * [FIX-S33R2-M33A-01] گیت پایانی یکپارچگی دامپ: دامپ کامل mysqldump همیشه با
     * پانوشت «-- Dump completed» پایان می‌یابد (خروجی استاندارد با --comments
     * پیش‌فرض). دامپ بریده این نشانگر را ندارد. فقط انتهای فایل خوانده می‌شود.
     */
    private function sqlDumpLooksComplete(string $sqlPath): bool
    {
        $size = (int)@filesize($sqlPath);
        if ($size <= 0) {
            return false;
        }
        $tailLen = min($size, 8192);
        $fh = @fopen($sqlPath, 'rb');
        if ($fh === false) {
            return false;
        }
        try {
            if ($size > $tailLen) {
                fseek($fh, -$tailLen, SEEK_END);
            }
            $tail = (string)@fread($fh, $tailLen);
        } finally {
            fclose($fh);
        }
        return str_contains($tail, '-- Dump completed');
    }

    /**
     * [FIX-S33R2-N02/M33A-02] فایل موقت امن با پسوند دلخواه: از «لحظهٔ تولد» 0600
     * (الگوی FIX-R31R2 در AuditTrail — umask(0177) حین ساخت) و بدون فایل پایهٔ
     * یتیم tempnam (پروب N-02: فایل بدون-پسوند هرگز پاک نمی‌شد).
     */
    private function createSecureTempPath(string $prefix, string $suffix): string
    {
        $base = tempnam(sys_get_temp_dir(), $prefix);
        if ($base === false) {
            throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت رمزگشایی پشتیبان');
        }
        $finalPath = $base . $suffix;

        $prevUmask = @umask(0177); // 0666 & ~0177 = 0600 از لحظهٔ تولد
        $birth = @fopen($finalPath, 'wb');
        @umask($prevUmask);
        if ($birth === false) {
            @unlink($base);
            throw new \Core\Exceptions\ApplicationException('خطا در ایجاد فایل موقت رمزگشایی پشتیبان');
        }
        fclose($birth);

        // N-02: فایل پایهٔ tempnam (بدون پسوند) دیگر یتیم نمی‌ماند
        @unlink($base);

        return $finalPath;
    }

    /**
     * [FIX-S33R2-T33-04d] سقف استخراج gzip قابل‌پیکربندی — پیش‌تر ۵۰۰MB هاردکد بود و
     * هر دامپ واقعی بزرگ‌تر در «لحظهٔ بحرانی» رد می‌شد. کلید env (الگوی خود سرویس در
     * parseLegacyKeyMap — خواندن تازه در هر فراخوانی): BACKUP_MAX_EXTRACT_MB
     * عدد صحیح > 0؛ مقدار نامعتبر → پیش‌فرض امن ۲۰۴۸MB.
     */
    private function maxExtractedBytes(): int
    {
        $raw = getenv('BACKUP_MAX_EXTRACT_MB');
        if ($raw === false || $raw === '') {
            $raw = ($_ENV['BACKUP_MAX_EXTRACT_MB'] ?? null);
        }
        $mb = is_string($raw) ? (int)trim($raw) : 0;
        if ($mb <= 0) {
            $mb = 2048;
        }
        return $mb * 1024 * 1024;
    }

    /**
     * [FIX-S33R2-T33-04b] فعال‌سازی حالت تعمیر پیش از بازیابی زنده.
     * مقدار قبلی خام برگردانده می‌شود تا فراخواننده فقط در صورت روشن‌کردنِ
     * خودش، خاموشش کند. نوشتن در system_settings (UPSERT اتمیک — الگوی
     * Setting::set) + بی‌اعتبار کردن کش تنظیمات (الگوی SystemSettingController)
     * تا MaintenanceMiddleware درخواست‌های دیگر را بلافاصله ببیند.
     *
     * @return bool true اگر حالت تعمیر از قبل روشن بوده بود
     */
    private function activateRestoreMaintenance(): bool
    {
        $wasOn = $this->readMaintenanceModeRaw();
        if (!$wasOn) {
            $this->writeMaintenanceModeRaw('1');
            $this->logger->info('backup.restore_maintenance_activated');
        }
        return $wasOn;
    }

    /**
     * [FIX-S33R2-T33-04b] خاموش‌کردن حالت تعمیری که خود restore روشن کرده است.
     * خطای این مسیر هرگز نباید نتیجهٔ restore را عوض کند (best-effort + لاگ).
     */
    private function deactivateRestoreMaintenance(): void
    {
        try {
            $this->writeMaintenanceModeRaw('0');
            $this->logger->info('backup.restore_maintenance_deactivated');
        } catch (\Throwable $e) {
            $this->logger->error('backup.restore_maintenance_deactivate_failed', ['error' => $e->getMessage()]);
        }
    }

    /** @return bool وضعیت خام maintenance_mode در system_settings */
    private function readMaintenanceModeRaw(): bool
    {
        try {
            $row = $this->db()->fetch(
                "SELECT `value` FROM system_settings WHERE `key` = 'maintenance_mode' LIMIT 1"
            );
            // [FIX-S33R2-R2، بازبینی مستقل #۲] هم‌تراز با AppSettings::castValue(boolean):
            // هر مقداری جز فهرست خاموش‌ها (false/0/no/off/خالی) روشن است — پیش‌تر
            // فهرست روشنِ باریک ('1','true','on') بود و مقدار اگزوتیک مثل 'yes' را
            // خاموش فرض می‌کرد و finally حالت تعمیرِ از-قبل-روشن را خاموش می‌کرد.
            if ($row === null) {
                return false;
            }
            return !in_array(strtolower((string)($row->value ?? '')), ['false', '0', 'no', 'off', ''], true);
        } catch (\Throwable $e) {
            // M33E-04 هم‌راستایی: اگر وضعیت فعلی خوانده نشود، «روشن» فرضش نمی‌کنیم
            // بلکه نوشتنِ خاموش‌کردن در finally همچنان صریح انجام می‌شود.
            $this->logger->warning('backup.restore_maintenance_read_failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /** نوشتن خام maintenance_mode در system_settings + بی‌اعتبارسازی کش تنظیمات */
    private function writeMaintenanceModeRaw(string $value): void
    {
        $this->db()->execute(
            "INSERT INTO system_settings (`key`, `value`, `group`, `type`, created_at, updated_at) "
            . "VALUES ('maintenance_mode', ?, 'general', 'boolean', NOW(), NOW()) "
            . "ON DUPLICATE KEY UPDATE `value` = ?, updated_at = NOW()",
            [$value, $value]
        );
        // بی‌اعتبارسازی کش ۶۰ دقیقه‌ای تنظیمات (قرارداد AppSettings::CACHE_KEY)
        try {
            \Core\Container::getInstance()
                ->make(\App\Services\Settings\AppSettings::class)
                ->clearCache();
        } catch (\Throwable $e) {
            $this->logger->warning('backup.restore_maintenance_cache_clear_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * [FIX-S33R2-T33-04c] راستی‌آزمایی سلامت پس از بازیابی: اتصال تازه به مقصد؛
     * نبود جدول هسته = بازیابی ناقص (استثنا) — شمار ردیف‌ها هم خوانده و لاگ می‌شود.
     *
     * @return int شمار ردیف‌های جدول users پس از بازیابی
     */
    private function verifyRestoredDatabase(array $dbConfig): int
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $dbConfig['host'],
            $dbConfig['port'],
            $dbConfig['name'],
            $dbConfig['charset']
        );
        try {
            $pdo = new \PDO(
                $dsn,
                $dbConfig['user'],
                $dbConfig['pass'],
                [
                    \PDO::ATTR_TIMEOUT => 5,
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                ]
            );
        } catch (\Throwable $e) {
            throw new \Core\Exceptions\ApplicationException(
                'بازیابی اجرا شد اما اتصال به پایگاه دادهٔ بازیابی‌شده برای راستی‌آزمایی برقرار نشد؛ ممکن است بازیابی ناقص باشد — لاگ‌ها را بررسی کنید.'
            );
        }
        try {
            $usersCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        } catch (\Throwable $e) {
            throw new \Core\Exceptions\ApplicationException(
                'بازیابی اجرا شد اما جدول هستهٔ «users» در مقصد یافت نشد — بازیابی احتمالاً ناقص است؛ پشتیبان اضطراری pre-restore موجود است.'
            );
        } finally {
            $pdo = null;
        }
        return $usersCount;
    }

    /**
     * دریافت آمار پشتیبان‌ها
     */
    /** @return array<string, mixed> */
    public function getBackupStats(): array
    {
        try {
            $stats = $this->backupLogModel->getStats();
            $totalBackups = is_numeric($stats['total_backups'] ?? null) ? (int)$stats['total_backups'] : 0;
            $totalSize = is_numeric($stats['total_size'] ?? null) ? (int)$stats['total_size'] : 0;

            // [X377 راند ۹۸] سنجه‌های شکست/آف‌سایت/DEFINER برای کارت‌های ادمین —
            // همگی از مدل (مالک جدول)؛ شکست getLastDefinerStrip نباید کل آمار را بشکند
            $lastDefinerStrip = null;
            try {
                $lastDefinerStrip = $this->backupLogModel->getLastDefinerStrip();
            } catch (\Throwable $e) {
                $this->logger->warning('admin.backups.definer_strip_stat_failed', ['error' => $e->getMessage()]);
            }

            return [
                'success' => true,
                'total_backups' => $totalBackups,
                'total_size' => $this->formatBytes($totalSize),
                'last_backup' => $stats['last_backup'] ?? null,
                'first_backup' => $stats['first_backup'] ?? null,
                'failed_backups' => int_value($stats['failed_backups'] ?? 0),
                'offsite_pending' => int_value($stats['offsite_pending'] ?? 0),
                'offsite_failed' => int_value($stats['offsite_failed'] ?? 0),
                'last_definer_strip' => $lastDefinerStrip,
            ];

        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * تبدیل بایت به فرمت خوانا
     */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));

        return round($bytes, 2) . ' ' . $units[$pow];
    }
}
