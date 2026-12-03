<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BackupLog;
use App\Contracts\LoggerInterface;
use App\Traits\ExternalCallTrait;
use Core\PathResolver;

/**
 * OffsiteBackupService — آپلود بکاپ‌های رمزشده به مقصد خارجی (حلقهٔ کامل DR — [FIX-R91-B])
 * ─────────────────────────────────────────────────────────────────────────────────────────
 * فلسفه: فایل .enc روی دیسک محلی «تک‌نسخه» است؛ اگر سرور از دست برود، بکاپ هم با آن
 * می‌رود. این سرویس همان فایل‌های «رمزنگاری‌شده» (CHBKEAP1 / .enc) را به یک Object Store
 * سازگار با S3 (SigV4 — پیاده‌سازی خالص با curl، بدون هیچ SDK) یا یک سرور FTP/FTPS
 * آپلود می‌کند. هرگز فایل plaintext (.sql / .gz) آپلود نمی‌شود — fail-closed.
 *
 * اصول:
 *  - هیچ استثنایی از pushBackup/syncPending به بیرون نمی‌رسد (shape قراردادی برمی‌گردد)؛
 *    شکست آپلود هرگز جریان بکاپ را نمی‌شکند.
 *  - وضعیت هر ردیف در ستون‌های offsite_* جدول backup_logs ثبت می‌شود
 *    (pending = در انتظار، uploaded = آپلودشده، failed = شکست با offsite_error).
 *  - retryTransient (۲ تلاش با backoff) فقط برای خطاهای گذرا؛ 4xx = دائمی و بی‌retry.
 *  - [X369 — راند ۹۳] راستی‌آزمایی یکپارچگی پس از آپلود S3: علاوه بر اندازه، ETag
 *    تک‌پارتهٔ مقصد باید با md5 فایل محلی یکی باشد (ETag چندپارته → پایداری PUT/HEAD).
 *  - [X370 — راند ۹۳] پین صریح TLS (VERIFYPEER=true / VERIFYHOST=2 / CAINFO در صورت
 *    یافتن باندل) + خطاهای curlِ «گواهی TLS» به‌صورت محلی دائمی دسته‌بندی می‌شوند —
 *    بدون retry، با پیام فارسی صریح.
 *  - هیچ رازی (کلید/رمز) در لاگ نمی‌آید؛ URLهای لاگ‌شده فاقد اعتبارنامه‌اند.
 *  - هر ۱۵ دقیقه/روزانه با کرون (syncPending) و بلافاصله پس از هر createBackup
 *    به‌صورت best-effort صدا زده می‌شود؛ شکست → ردیف «pending» برای جاروب بعدی.
 */
class OffsiteBackupService
{
    use ExternalCallTrait;

    private LoggerInterface $logger;
    private BackupLog $backupLogModel;
    private string $backupDir;

    // 🛡️ FIX-PS-C2: ثابت PROVIDER هرگز مصرف نمی‌شد (unused) — حذف شد

    public function __construct(
        LoggerInterface $logger,
        BackupLog $backupLogModel,
        PathResolver $paths
    ) {
        $this->logger = $logger;
        $this->backupLogModel = $backupLogModel;
        $this->backupDir = $paths->storage('backups');

        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0700, true);
        }
        @chmod($this->backupDir, 0700);
    }

    // ─────────────────────────────────────────────────────────────
    // API عمومی
    // ─────────────────────────────────────────────────────────────

    /**
     * آپلود یک ردیف بکاپ به مقصد آف‌سایت.
     * ورودی: ردیف backup_logs (حداقل file_path — ترجیحاً id/size_bytes هم).
     * خروجی قراردادی: ['success'=>bool, 'remote_key'=>?string, 'error'=>?string]
     * هیچ‌گاه throw نمی‌کند؛ هیچ‌گاه وضعیت DB را تغییر نمی‌دهد (مسئولیت فراخواننده).
     *
     * @param array<string, mixed> $backupLogRow
     * @return array{success: bool, remote_key: ?string, error: ?string}
     */
    public function pushBackup(array $backupLogRow): array
    {
        $failure = static fn (string $msg): array => ['success' => false, 'remote_key' => null, 'error' => $msg];

        try {
            // ۱) فقط فایل رمزشدهٔ نهایی مجاز است — plaintext هرگز آپلود نمی‌شود (fail-closed)
            $rawPath = $backupLogRow['file_path'] ?? null;
            if (!is_string($rawPath) || trim($rawPath) === '') {
                return $failure('مسیر فایل پشتیبان در ردیف ثبت نشده است.');
            }
            $filename = basename($rawPath);
            if (preg_match('/\.enc$/i', $filename) !== 1) {
                $this->logger->warning('offsite.refused_plaintext', ['file' => $filename]);
                return $failure('فقط فایل‌های رمزنگاری‌شدهٔ (.enc) برای آپلود آف‌سایت مجازند.');
            }

            // ۲) سرویس غیرفعال → no-op (fail-open به «هیچ‌کاری نکردن»، نه خطا)
            if (!$this->isEnabled()) {
                return $failure('آپلود آف‌سایت غیرفعال است (offsite_backup_enabled=0).');
            }

            // ۳) فایل باید داخل پوشهٔ بکاپ‌ها وجود داشته باشد (گارد مسیر مطلق/تراورسال)
            $realRoot = realpath($this->backupDir);
            $candidate = $this->backupDir . '/' . $filename;
            $realFile = is_string($realRoot) ? realpath($candidate) : false;
            if (
                $realRoot === false || $realFile === false || !is_file($realFile)
                || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)
            ) {
                return $failure('فایل پشتیبان محلی یافت نشد یا خارج از پوشهٔ مجاز است.');
            }
            $size = (int)filesize($realFile);
            if ($size <= 0) {
                return $failure('فایل پشتیبان محلی خالی است.');
            }

            // ۴) کلید مقصد = prefix/filename (فقط نام فایل — بدون هیچ مؤلفهٔ مسیر محلی)
            $remoteKey = $this->remoteKeyFor($filename);

            $driver = $this->driver();
            // ۵) آپلود با retry فقط برای خطاهای گذرا (۲ تلاش) — PUT ایدمپوتنت است
            $this->retryTransient(function () use ($driver, $realFile, $remoteKey, $size): void {
                if ($driver === 's3') {
                    // [X369] ETag پاسخ PUT نگه داشته می‌شود — برای پایداری PUT/HEAD
                    // در حالت چندپارته (جایی که md5 کامل قابل مقایسه نیست)
                    $putEtag = $this->s3PutObject($realFile, $remoteKey, $size);
                    // کمربند-و-آچار: وجود شیء و هم‌اندازگی اندازه را از مقصد می‌پرسیم
                    $remote = $this->s3HeadObject($remoteKey);
                    if ($remote['size'] !== $size) {
                        throw new \Core\Exceptions\TransientException(
                            'Post-upload verify mismatch (remote=' . $remote['size'] . ', local=' . $size . ')',
                            500
                        );
                    }
                    // [X369] یکپارچگی محتوایی: ETag تک‌پارتهٔ HEAD == md5 فایل محلی؛
                    // ETag چندپارته → الزام پایداری PUT-vs-HEAD (چون md5 کل فایل بدون
                    // هشِ جزئیِ آپلودها بازسازی نمی‌شود — تصمیم مستند در verifyS3Integrity)
                    $this->verifyS3Integrity($putEtag, $remote['etag'], (string)md5_file($realFile), $remoteKey);
                    return;
                }
                if ($driver === 'ftp') {
                    // [X369 — تصمیم دامنه] دستورهای MD5/XMD5/MLSD-hash در سرورهای FTP
                    // پراکنده و غیرقابل‌اتکا هستند (بیشتر سرورها نمی‌دهند)؛ آینه‌سازیِ
                    // verify یکپارچگی FTP خارج از دامنهٔ این راند ماند — همان SIZE check.
                    $this->ftpUploadFile($realFile, $remoteKey, $size);
                    $ftpSize = $this->ftpFileSize($remoteKey);
                    if ($ftpSize !== $size) {
                        throw new \Core\Exceptions\TransientException(
                            'Post-upload FTP SIZE mismatch (remote=' . $ftpSize . ', local=' . $size . ')',
                            500
                        );
                    }
                    return;
                }
                throw new \Core\Exceptions\PermanentFailure('درایور آف‌سایت نامعتبر است («' . $driver . '» — باید s3 یا ftp باشد).', 400);
            }, 2);

            $this->logger->info('offsite.uploaded', [
                'driver' => $driver,
                'file' => $filename,
                'remote_key' => $remoteKey,
                'size' => $size,
            ]);
            return ['success' => true, 'remote_key' => $remoteKey, 'error' => null];
        } catch (\Throwable $e) {
            // پیام خطا فقط به DB/لاگ می‌رود — هیچ رازی در آن نیست (classifyHttpFailure و curl هرگز اعتبارنامه را در پیام نمی‌گذارند)
            $error = mb_substr(str_value($e->getMessage()), 0, 900);
            $this->logger->error('offsite.failed', [
                'file' => str_value(basename(str_value($backupLogRow['file_path'] ?? ''))),
                'error' => $error,
            ]);
            return ['success' => false, 'remote_key' => null, 'error' => $error];
        }
    }

    /**
     * جاروب ردیف‌های completed با offsite_status='pending'/'failed' و آپloudشان.
     * سرویس غیرفعال → no-op قراردادی (بدون هیچ خواندن/نوشتن). هرگز throw نمی‌کند.
     *
     * @return array{success: bool, skipped?: string, total: int, pushed: int, failed: int, error?: string}
     */
    public function syncPending(int $limit = 10): array
    {
        try {
            if (!$this->isEnabled()) {
                // fail-open به no-op — خاموش‌بودن قابلیت هرگز «خطا» نیست
                $this->logger->info('offsite.sync.skipped_disabled', []);
                return ['success' => true, 'skipped' => 'disabled', 'total' => 0, 'pushed' => 0, 'failed' => 0];
            }
            $limit = max(1, min(100, $limit));

            /** @var list<object> $rows */
            $rows = $this->backupLogModel->findOffsitePending($limit);
            $pushed = 0;
            $failed = 0;
            foreach ($rows as $row) {
                $id = (int)($row->id ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $result = $this->pushBackup([
                    'id' => $id,
                    'file_path' => is_string($row->file_path ?? null) ? $row->file_path : '',
                    'size_bytes' => (int)($row->size_bytes ?? 0),
                ]);
                if ($result['success'] === true && is_string($result['remote_key'])) {
                    $this->markRow($id, 'uploaded', $result['remote_key'], null);
                    $pushed++;
                } else {
                    $this->markRow($id, 'failed', null, str_value($result['error']));
                    $failed++;
                }
            }

            if ($pushed + $failed > 0) {
                $this->logger->info('offsite.sync.completed', ['pushed' => $pushed, 'failed' => $failed]);
            }
            return ['success' => true, 'total' => count($rows), 'pushed' => $pushed, 'failed' => $failed];
        } catch (\Throwable $e) {
            $this->logger->error('offsite.sync.failed', ['error' => str_value($e->getMessage())]);
            return ['success' => false, 'total' => 0, 'pushed' => 0, 'failed' => 0, 'error' => str_value($e->getMessage())];
        }
    }

    /**
     * 🛡️ [X384 راند ۱۰۳] راستی‌آزمایی برگشتی (دانلود-برگردان): شیء ریموت دانلود
     * و sha256 آن با sha256 فایل محلی مقایسه می‌شود.
     *
     * چرا؟ تنها اثبات یکپارچگیِ «محتوایی» برای دو حالتی که ETag کمکی نمی‌کند:
     *  ۱) آپلود چندپارتهٔ S3 — ETag چندپارته تابع md5 کل فایل نیست؛ X369 فقط
     *     «پایداری PUT-vs-HEAD» را الزام می‌کند (swap کل شیء را نمی‌گیرد).
     *  ۲) FTP — سرورها hash قابل‌اتکایی نمی‌دهند؛ X369 فقط SIZE check دارد.
     * برگشتِ دانلود هر دو را می‌بندد: بایت‌ها از مقصد برمی‌گردند و هش می‌شوند.
     *
     * قراردادها:
     *  - هرگز throw نمی‌کند (خروجی برای نمایش/لاگ است)؛ خطا = success=false.
     *  - فایل موقت دانلودی همیشه پاک می‌شود (finally) — plaintext روی دیسک نمی‌ماند.
     *  - مقایسه با hash_equals (timing-safe).
     *
     * @param string $remoteKey کلید مقصد (برای S3؛ برای FTP از basename استفاده می‌شود)
     * @param string $localPath مسیر فایل محلی مرجع (باید داخل پوشهٔ بکاپ‌ها باشد)
     * @return array{success: bool, bytes: int, error: string, transport: string}
     */
    public function downloadVerify(string $remoteKey, string $localPath): array
    {
        $failure = static fn (string $msg, string $transport = ''): array =>
            ['success' => false, 'bytes' => 0, 'error' => $msg, 'transport' => $transport];

        try {
            // گارد ورودی: فایل محلی باید موجود و داخل پوشهٔ مجاز باشد
            $realRoot = realpath($this->backupDir);
            $realFile = is_string($realRoot) ? realpath($localPath) : false;
            if ($realRoot === false || $realFile === false || !is_file($realFile)
                || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)) {
                return $failure('فایل مرجع محلی یافت نشد یا خارج از پوشهٔ مجاز است.');
            }
            if (!$this->isEnabled()) {
                return $failure('آپلود آف‌سایت غیرفعال است (offsite_backup_enabled=0).');
            }
            $localHash = (string)hash_file('sha256', $realFile);
            $size = (int)filesize($realFile);
            if ($localHash === '' || $size <= 0) {
                return $failure('فایل مرجع محلی خالی است یا hash نمی‌دهد.');
            }

            $tmp = tempnam(sys_get_temp_dir(), 'obv_');
            if ($tmp === false) {
                return $failure('ساخت فایل موقت دانلود ناموفق بود.');
            }

            try {
                $driver = $this->driver();
                if ($driver === 's3') {
                    $this->s3GetObject($remoteKey, $tmp);
                } else {
                    $this->ftpDownloadFile($remoteKey, $tmp);
                }
                if (!is_file($tmp) || (int)filesize($tmp) !== $size) {
                    return $failure("اندازهٔ دانلودشده با محلی نمی‌خواند (local={$size}).", $driver);
                }
                $remoteHash = (string)hash_file('sha256', $tmp);
                if (!hash_equals($localHash, $remoteHash)) {
                    return $failure('مقایسهٔ SHA-256 پس از دانلود ناسازگار است (corrupt/swap در مقصد).', $driver);
                }
                return ['success' => true, 'bytes' => $size, 'error' => '', 'transport' => $driver];
            } finally {
                @unlink($tmp);
            }
        } catch (\Throwable $e) {
            return $failure('خطای ترابورت در دانلود: ' . $e->getMessage());
        }
    }

    /**
     * تست اتصال به مقصد (دکمهٔ ادمین): اعتبارسنجی پیکربندی + پروب کوچک
     * (S3: PUT+HEAD+DELETE یک شیء ۱ بایتی زیر _probe/ — FTP: آپلود+حذف پروب).
     * خروجی برای نمایش مستقیم به ادمین است (پیام فارسی). هرگز throw نمی‌کند.
     *
     * @return array{success: bool, message: string}
     */
    public function testConnection(): array
    {
        try {
            if (!$this->isEnabled()) {
                return ['success' => false, 'message' => 'آپلود آف‌سایت غیرفعال است؛ ابتدا کلید «offsite_backup_enabled» را فعال کنید.'];
            }
            $driver = $this->driver();
            if ($driver === 's3') {
                $endpoint = trim(str_value(setting('offsite_s3_endpoint', ''))); // 🛡️ FIX-PS-C2
                $bucket = trim(str_value(setting('offsite_s3_bucket', ''))); // 🛡️ FIX-PS-C2
                $accessKey = trim(str_value(setting('offsite_s3_access_key', '')));
                $secretKey = trim(str_value(setting('offsite_s3_secret_key', '')));
                if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
                    return ['success' => false, 'message' => 'پیکربندی S3 ناقص است؛ اندپوینت (endpoint)، باکت و کلیدهای دسترسی را کامل کنید.'];
                }
                if (parse_url($endpoint, PHP_URL_SCHEME) === false || parse_url($endpoint, PHP_URL_HOST) === null) {
                    return ['success' => false, 'message' => 'آدرس اندپوینت (endpoint) معتبر نیست؛ نمونهٔ صحیح: https://s3.example.com'];
                }
                // 🛡️ FIX-CH35: تست اتصال هم فقط https می‌پذیرد (fail-closed)
                if (strtolower((string)parse_url($endpoint, PHP_URL_SCHEME)) !== 'https') {
                    return ['success' => false, 'message' => 'اندپوینت S3 باید https باشد؛ endpoint از نوع http برای آپلود بکاپ مجاز نیست.'];
                }
                $probeKey = $this->prefixPart() . '/_probe/probe-' . bin2hex(random_bytes(4)) . '.txt';
                $tmp = tempnam(sys_get_temp_dir(), 'offprobe_');
                if ($tmp === false) {
                    return ['success' => false, 'message' => 'ایجاد فایل پروب موقت ناموفق بود.'];
                }
                file_put_contents($tmp, 'x');
                chmod($tmp, 0600);
                try {
                    // [X369] پروب هم از مسیر verify یکپارچگی می‌گذرد (شیء ۱ بایتی؛ ETag تک‌پارته)
                    $putEtag = $this->retryTransient(fn (): ?string => $this->s3PutObject($tmp, $probeKey, 1), 2);
                    $probeHead = $this->s3HeadObject($probeKey);
                    $this->verifyS3Integrity($putEtag, $probeHead['etag'], (string)md5_file($tmp), $probeKey);
                    $this->s3DeleteObject($probeKey);
                } finally {
                    @unlink($tmp);
                }
                $this->logger->info('offsite.test.ok', ['driver' => 's3']);
                return ['success' => true, 'message' => 'اتصال به مقصد S3 سالم است (پروب PUT/HEAD/DELETE موفق).'];
            }
            if ($driver === 'ftp') {
                $host = trim(str_value(setting('offsite_ftp_host', ''))); // 🛡️ FIX-PS-C2
                if ($host === '') {
                    return ['success' => false, 'message' => 'میزبان FTP تنظیم نشده است (offsite_ftp_host خالی است).'];
                }
                $user = str_value(setting('offsite_ftp_user', ''));
                $pass = str_value(setting('offsite_ftp_pass', ''));
                if ($user === '') {
                    return ['success' => false, 'message' => 'نام کاربری FTP تنظیم نشده است (offsite_ftp_user).'];
                }
                $remotePath = rtrim($this->ftpBasePath(), '/') . '/probe-' . bin2hex(random_bytes(4)) . '.txt';
                $tmp = tempnam(sys_get_temp_dir(), 'offprobe_');
                if ($tmp === false) {
                    return ['success' => false, 'message' => 'ایجاد فایل پروب موقت ناموفق بود.'];
                }
                file_put_contents($tmp, 'x');
                chmod($tmp, 0600);
                try {
                    $this->retryTransient(fn (): int => $this->ftpExecuteUpload($host, $user, $pass, $remotePath, $tmp, 1), 2);
                    $this->ftpExecuteDelete($host, $user, $pass, $remotePath);
                } finally {
                    @unlink($tmp);
                }
                $this->logger->info('offsite.test.ok', ['driver' => 'ftp']);
                return ['success' => true, 'message' => 'اتصال به سرور FTP سالم است (آپلود و حذف فایل پروب موفق).'];
            }
            return ['success' => false, 'message' => 'درایور آف‌سایت نامعتبر است («' . $driver . '» — باید s3 یا ftp باشد).'];
        } catch (\Throwable $e) {
            $message = str_value($e->getMessage());
            if ($message === '') {
                $message = 'خطای ناشناخته در اتصال به مقصد آف‌سایت';
            }
            $this->logger->error('offsite.test.failed', ['error' => mb_substr($message, 0, 300)]);
            return ['success' => false, 'message' => 'اتصال ناموفق: ' . mb_substr($message, 0, 300)];
        }
    }

    // ─────────────────────────────────────────────────────────────
    // پیکربندی
    // ─────────────────────────────────────────────────────────────

    /** کلید master آف‌سایت (پیش‌فرض کاتالوگ: خاموش — fail-open به no-op) */
    private function isEnabled(): bool
    {
        $flag = setting('offsite_backup_enabled', '0');
        if (is_bool($flag)) {
            return $flag;
        }
        return in_array(strtolower(trim(str_value($flag))), ['1', 'true', 'on', 'yes'], true);
    }

    /** درایور فعال: s3 | ftp (هر چیز دیگر در نقطهٔ مصرف fail-closed می‌شود) */
    private function driver(): string
    {
        $driver = strtolower(trim(str_value(setting('offsite_driver', 's3'))));
        return $driver === '' ? 's3' : $driver;
    }

    /** بخش prefix کلید مقصد (بدون / ابتدا و انتها) */
    private function prefixPart(): string
    {
        $prefix = trim(str_value(setting('offsite_s3_prefix', 'chortke')), "/ \t\n\r\0\x0B");
        return $prefix === '' ? 'chortke' : $prefix;
    }

    /** کلید شیء مقصد برای یک فایل — فقط نام فایل (بدون مسیر محلی) */
    private function remoteKeyFor(string $filename): string
    {
        return $this->prefixPart() . '/' . $filename;
    }

    /** مسیر پایهٔ FTP (بدون / انتهایی) */
    private function ftpBasePath(): string
    {
        $path = trim(str_value(setting('offsite_ftp_path', '/backups')));
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        return rtrim($path, '/');
    }

    /** کلید/مسیر مقصد برای ردیف‌های ثبت‌شده (عمومی برای کنترلر/مدل) */
    private function markRow(int $id, string $status, ?string $remoteKey, ?string $error): void
    {
        try {
            $this->backupLogModel->markOffsite($id, $status, $remoteKey, $error);
        } catch (\Throwable $e) {
            // ثبت وضعیت آف‌سایت هرگز جریان اصلی را نمی‌شکند
            $this->logger->warning('offsite.status_write_failed', [
                'backup_id' => $id,
                'error' => str_value($e->getMessage()),
            ]);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // درایور S3 — SigV4 با curl خالص (بدون SDK)
    // ─────────────────────────────────────────────────────────────
    // تصمیم امضا: از «UNSIGNED-PAYLOAD» استفاده می‌کنیم تا آپلود با CURLOPT_UPLOAD
    // کاملاً استریمی باشد (فایل چندصدمگابایتی هرگز در حافظه لود نمی‌شود و نیاز به
    // هش-دوبارهٔ payload پیش از ارسال نیست) — این حالت رسمی SigV4 برای S3 است و همهٔ
    // پیاده‌سازی‌های سازگار (AWS/MinIO/Wasabi/…) آن را می‌پذیرند. درخواست PUT
    // ایدمپوتنت است و در خطای گذرا با retryTransient تکرار می‌شود.

    /**
     * PUT استریمیِ یک فایل به S3 سازگار (path-style).
     * کد 2xx لازم است؛ خطای 4xx/5xx/شبکه به استثنای استاندارد ترجمه و retry می‌شود.
     * [X369] ETag پاسخ (بدون نقل‌قول، lowercase) برمی‌گردد — null اگر مقصد ETag نداد.
     */
    private function s3PutObject(string $localPath, string $remoteKey, int $size): ?string
    {
        [$url, $hostHeader, $canonicalUri] = $this->s3RequestTarget($remoteKey);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $auth = $this->s3SignedAuth(
            'PUT',
            $canonicalUri,
            '',
            ['host' => $hostHeader, 'x-amz-content-sha256' => 'UNSIGNED-PAYLOAD', 'x-amz-date' => $amzDate],
            'UNSIGNED-PAYLOAD',
            $amzDate,
            $dateStamp
        );
        $in = fopen($localPath, 'rb');
        if ($in === false) {
            throw new \Core\Exceptions\PermanentFailure('خواندن فایل بکاپ برای آپلود ناموفق بود.', 500);
        }
        $result = $this->executeCurl([
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $in,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_HTTPHEADER => [
                'Host: ' . $hostHeader,
                'x-amz-content-sha256: UNSIGNED-PAYLOAD',
                'x-amz-date: ' . $amzDate,
                'Authorization: ' . $auth,
                'Expect: 100-continue',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        fclose($in);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 's3.put'); // [X370] گواهی نامعتبر → بی‌retry
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 's3.put', 'key' => $remoteKey]);
        }
        return $this->normalizeEtag($result['headers']['etag'] ?? null);
    }

    /**
     * HEAD شیء — راستی‌آزمایی پس از آپلود [X369]: اندازه + ETag (نرمال‌شده؛ null اگر نداد)
     *
     * @return array{size: int, etag: ?string}
     */
    private function s3HeadObject(string $remoteKey): array
    {
        [$url, $hostHeader, $canonicalUri] = $this->s3RequestTarget($remoteKey);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $auth = $this->s3SignedAuth(
            'HEAD',
            $canonicalUri,
            '',
            ['host' => $hostHeader, 'x-amz-content-sha256' => 'UNSIGNED-PAYLOAD', 'x-amz-date' => $amzDate],
            'UNSIGNED-PAYLOAD',
            $amzDate,
            $dateStamp
        );
        $result = $this->executeCurl([
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'HEAD',
            CURLOPT_NOBODY => true,
            CURLOPT_HTTPHEADER => [
                'Host: ' . $hostHeader,
                'x-amz-content-sha256: UNSIGNED-PAYLOAD',
                'x-amz-date: ' . $amzDate,
                'Authorization: ' . $auth,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 's3.head'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 's3.head', 'key' => $remoteKey]);
        }
        return [
            'size' => $result['content_length'],
            'etag' => $this->normalizeEtag($result['headers']['etag'] ?? null),
        ];
    }

    /**
     * 🛡️ [X384 راند ۱۰۳] GET شیء — استریم به فایل (برگشت‌دانلود verify).
     * امضای SigV4 مثل PUT/HEAD؛ بدنه با CURLOPT_FILE به دیسک می‌رود (حافظه‌امن
     * برای بکاپ‌های چندصد-MB). 2xx لازم؛ خطای ترابورت throw می‌کند (داخل
     * downloadVerify گرفته می‌شود).
     */
    private function s3GetObject(string $remoteKey, string $toFile): void
    {
        [$url, $hostHeader, $canonicalUri] = $this->s3RequestTarget($remoteKey);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $auth = $this->s3SignedAuth(
            'GET',
            $canonicalUri,
            '',
            ['host' => $hostHeader, 'x-amz-content-sha256' => 'UNSIGNED-PAYLOAD', 'x-amz-date' => $amzDate],
            'UNSIGNED-PAYLOAD',
            $amzDate,
            $dateStamp
        );
        $out = fopen($toFile, 'wb');
        if ($out === false) {
            throw new \Core\Exceptions\PermanentFailure('نوشتن فایل موقت دانلود ناموفق بود.', 500);
        }
        $result = $this->executeCurl([
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_FILE => $out,
            CURLOPT_HTTPHEADER => [
                'Host: ' . $hostHeader,
                'x-amz-content-sha256: UNSIGNED-PAYLOAD',
                'x-amz-date: ' . $amzDate,
                'Authorization: ' . $auth,
            ],
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        fclose($out);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 's3.get'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 's3.get', 'key' => $remoteKey]);
        }
    }

    /** DELETE شیء (پروب تست اتصال) — 2xx لازم */
    private function s3DeleteObject(string $remoteKey): int
    {
        [$url, $hostHeader, $canonicalUri] = $this->s3RequestTarget($remoteKey);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $auth = $this->s3SignedAuth(
            'DELETE',
            $canonicalUri,
            '',
            ['host' => $hostHeader, 'x-amz-content-sha256' => 'UNSIGNED-PAYLOAD', 'x-amz-date' => $amzDate],
            'UNSIGNED-PAYLOAD',
            $amzDate,
            $dateStamp
        );
        $result = $this->executeCurl([
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_HTTPHEADER => [
                'Host: ' . $hostHeader,
                'x-amz-content-sha256: UNSIGNED-PAYLOAD',
                'x-amz-date: ' . $amzDate,
                'Authorization: ' . $auth,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 's3.delete'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 's3.delete', 'key' => $remoteKey]);
        }
        return $code;
    }

    /**
     * هدف درخواست S3 path-style: [URL کامل، هدر host برای امضا، canonical URI].
     * endpoint فقط scheme://host[:port] است (مسیر اندپوینت نادیده گرفته می‌شود — سند در worklog).
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function s3RequestTarget(string $remoteKey): array
    {
        $endpoint = trim(str_value(setting('offsite_s3_endpoint', '')));
        $bucket = trim(str_value(setting('offsite_s3_bucket', '')));
        if ($endpoint === '' || $bucket === '') {
            throw new \Core\Exceptions\PermanentFailure('پیکربندی S3 ناقص است (اندپوینت یا باکت خالی است).', 400);
        }
        $parts = parse_url($endpoint);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new \Core\Exceptions\PermanentFailure('آدرس اندپوینت S3 معتبر نیست.', 400);
        }
        $scheme = strtolower($parts['scheme']);
        // 🛡️ FIX-CH35: fail-closed روی endpoint غیر-HTTPS — قبلاً http صراحتاً
        // پذیرفته می‌شد و درخواستِ امضاشدهٔ S3 در transport بدون محرمانگی می‌رفت.
        if ($scheme !== 'https') {
            throw new \Core\Exceptions\PermanentFailure('اندپوینت S3 باید https باشد (endpoint غیر-HTTPS برای بکاپ مجاز نیست).', 400);
        }
        $host = (string)$parts['host'];
        $port = isset($parts['port']) ? (int)$parts['port'] : 0;
        // هدر host طبق قانون SigV4: پورت غیر-پیش‌فرض باید در امضا بیاید
        // FIX-PSTAN: گارد بالا scheme را به 'https' تنگ کرده؛ شاخهٔ http مرده بود.
        $isDefaultPort = ($port === 0 || $port === 443);
        $hostHeader = $isDefaultPort ? $host : $host . ':' . $port;

        // canonical URI: هر سگمنت یک‌بار encode (قانون S3) — نام فایل بکاپ امن است ولی محافظت می‌کنیم
        $segments = array_map(
            static fn (string $seg): string => rawurlencode($seg),
            explode('/', $bucket . '/' . ltrim($remoteKey, '/'))
        );
        $canonicalUri = '/' . implode('/', $segments);
        $url = $scheme . '://' . $hostHeader . $canonicalUri;
        return [$url, $hostHeader, $canonicalUri];
    }

    /**
     * ساخت هدر Authorization با SigV4 — سِم عمومی برای تست قطعی (وکتور رسمی AWS در phpunit).
     * canonical headers باید «پایین‌حروف‌شدهٔ» نام‌ها باشند؛ ترتیب بر اساس نام.
     *
     * @param array<string, string> $canonicalHeaders
     */
    protected function s3SignedAuth(
        string $method,
        string $canonicalUri,
        string $canonicalQuery,
        array $canonicalHeaders,
        string $payloadHash,
        string $amzDate,
        string $dateStamp
    ): string {
        $region = trim(str_value(setting('offsite_s3_region', 'us-east-1'))) ?: 'us-east-1';
        $accessKey = trim(str_value(setting('offsite_s3_access_key', '')));
        $secretKey = trim(str_value(setting('offsite_s3_secret_key', '')));
        if ($accessKey === '' || $secretKey === '') {
            throw new \Core\Exceptions\PermanentFailure('کلیدهای دسترسی S3 تنظیم نشده‌اند.', 400);
        }
        return $this->buildSigV4Authorization(
            $method,
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $payloadHash,
            $amzDate,
            $dateStamp,
            $region,
            's3',
            $accessKey,
            $secretKey
        );
    }

    /**
     * هستهٔ خالص SigV4 (RFC-سازگار با سند AWS «Signature Version 4») — برای وکتور قطعی تست public-protected است.
     *
     * @param array<string, string> $canonicalHeaders نام‌ها باید از قبل lowercase باشند
     */
    protected function buildSigV4Authorization(
        string $method,
        string $canonicalUri,
        string $canonicalQuery,
        array $canonicalHeaders,
        string $payloadHash,
        string $amzDate,
        string $dateStamp,
        string $region,
        string $service,
        string $accessKey,
        string $secretKey
    ): string {
        ksort($canonicalHeaders);
        $canonicalHeadersStr = implode("\n", array_map(
            static fn (string $name, string $value): string => strtolower($name) . ':' . trim($value),
            array_keys($canonicalHeaders),
            array_values($canonicalHeaders)
        ));
        $signedHeaders = implode(';', array_map('strtolower', array_keys($canonicalHeaders)));

        // CanonicalRequest
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri === '' ? '/' : $canonicalUri,
            $canonicalQuery,
            $canonicalHeadersStr . "\n",
            $signedHeaders,
            $payloadHash,
        ]);

        // StringToSign
        $scope = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        // SigningKey (زنجیرهٔ HMAC رسمی)
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders
            . ', Signature=' . $signature;
    }

    // ─────────────────────────────────────────────────────────────
    // درایور FTP / FTPS
    // ─────────────────────────────────────────────────────────────

    /** آپلود FTP/FTPS با curl — secure=1 → TLS صریح اجباری (معادل --ssl-reqd) */
    private function ftpUploadFile(string $localPath, string $remoteKey, int $size): int
    {
        $host = trim(str_value(setting('offsite_ftp_host', '')));
        $user = str_value(setting('offsite_ftp_user', ''));
        $pass = str_value(setting('offsite_ftp_pass', ''));
        if ($host === '') {
            throw new \Core\Exceptions\PermanentFailure('میزبان FTP تنظیم نشده است (offsite_ftp_host خالی است).', 400);
        }
        if ($user === '') {
            throw new \Core\Exceptions\PermanentFailure('نام کاربری FTP تنظیم نشده است.', 400);
        }
        $remotePath = rtrim($this->ftpBasePath(), '/') . '/' . basename($remoteKey);
        return $this->ftpExecuteUpload($host, $user, $pass, $remotePath, $localPath, $size);
    }

    /**
     * 🛡️ [X384 راند ۱۰۳] دانلود FTP/FTPS — استریم به فایل (برگشت‌دانلود verify).
     * گواهی TLS همان پین سرویس (applyTlsPinning داخل executeCurl) اعمال می‌شود.
     */
    private function ftpDownloadFile(string $remoteKey, string $toFile): void
    {
        $host = trim(str_value(setting('offsite_ftp_host', '')));
        $user = str_value(setting('offsite_ftp_user', ''));
        $pass = str_value(setting('offsite_ftp_pass', ''));
        if ($host === '') {
            throw new \Core\Exceptions\PermanentFailure('میزبان FTP تنظیم نشده است.', 400);
        }
        $remotePath = rtrim($this->ftpBasePath(), '/') . '/' . basename($remoteKey);
        $out = fopen($toFile, 'wb');
        if ($out === false) {
            throw new \Core\Exceptions\PermanentFailure('نوشتن فایل موقت دانلود ناموفق بود.', 500);
        }
        $result = $this->executeCurl($this->ftpCommonOptions($host, $user, $pass, $remotePath) + [
            CURLOPT_FILE => $out,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        fclose($out);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 'ftp.get'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 'ftp.get']);
        }
    }

    /** اندازهٔ فایل ریموت با SIZE (برای راستی‌آزمایی پس از آپلود) */
    private function ftpFileSize(string $remoteKey): int
    {
        $host = trim(str_value(setting('offsite_ftp_host', '')));
        $user = str_value(setting('offsite_ftp_user', ''));
        $pass = str_value(setting('offsite_ftp_pass', ''));
        if ($host === '') {
            throw new \Core\Exceptions\PermanentFailure('میزبان FTP تنظیم نشده است.', 400);
        }
        $remotePath = rtrim($this->ftpBasePath(), '/') . '/' . basename($remoteKey);
        $result = $this->executeCurl($this->ftpCommonOptions($host, $user, $pass, $remotePath) + [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 'ftp.size'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 'ftp.size']);
        }
        $remoteSize = $result['content_length'];
        if ($remoteSize < 0) {
            // سرور SIZE نداد — خروجی متنِ پاسخ 213 را می‌خوانیم (بعضی سرورها فقط در body می‌دهند)
            $remoteSize = (int)trim($result['body']);
        }
        return $remoteSize;
    }

    /** حذف فایل پروب FTP */
    private function ftpExecuteDelete(string $host, string $user, string $pass, string $remotePath): int
    {
        $result = $this->executeCurl($this->ftpCommonOptions($host, $user, $pass, $remotePath) + [
            CURLOPT_CUSTOMREQUEST => 'DELE ' . basename($remotePath),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 'ftp.delete'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 'ftp.delete']);
        }
        return $code;
    }

    /** اجرای آپلود خام (برای پروب تست اتصال هم استفاده می‌شود) */
    private function ftpExecuteUpload(string $host, string $user, string $pass, string $remotePath, string $localPath, int $size): int
    {
        $in = fopen($localPath, 'rb');
        if ($in === false) {
            throw new \Core\Exceptions\PermanentFailure('خواندن فایل پروب/بکاپ برای آپلود FTP ناموفق بود.', 500);
        }
        $result = $this->executeCurl($this->ftpCommonOptions($host, $user, $pass, $remotePath) + [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $in,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        fclose($in);
        $code = $result['code'];
        $this->throwIfPermanentSsl($result['errno'], 'ftp.put'); // [X370]
        if ($result['errno'] !== 0 || $code < 200 || $code >= 300) {
            throw $this->classifyHttpFailure($code, $result['errno'], $result['body'], ['op' => 'ftp.put']);
        }
        return $code;
    }

    /**
     * گزینه‌های مشترک FTP — secure='1' → FTPS صریح اجباری
     * (CURLOPT_FTP_SSL=CURLFTPSSL_ALL معادل curl --ssl-reqd است).
     *
     * @return array<int, mixed>
     */
    private function ftpCommonOptions(string $host, string $user, string $pass, string $remotePath): array
    {
        $port = max(1, int_value(setting('offsite_ftp_port', 21), 21));
        $secure = in_array(strtolower(trim(str_value(setting('offsite_ftp_secure', '1')))), ['1', 'true', 'on', 'yes'], true);
        $url = 'ftp://' . $host . ':' . $port . $remotePath; // اعتبارنامه هرگز در URL نمی‌رود
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_USERPWD => $user . ':' . $pass,
            CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_SINGLECWD,
        ];
        if ($secure) {
            $options[CURLOPT_FTP_SSL] = CURLFTPSSL_ALL;   // معادل --ssl-reqd: بدون TLS مذاکره شکست می‌خورد
            $options[CURLOPT_FTPSSLAUTH] = CURLFTPAUTH_DEFAULT;
        }
        // [X370 — پین TLS] تا پیش از این راند، ردِ گواهی self-signed صرفاً «شانسی به لطف
        // پیش‌فرض‌های libcurl» بود و در کد هیچ تضمینی نداشت. حالا VERIFYPEER/VERIFYHOST
        // صریحاً پین می‌شوند (در executeCurl هم به‌صورت سراسری اعمال و در صورت تعارض
        // همین‌جا دیده می‌شوند) و باندل CA در صورت یافتن پیوست می‌گردد. برای ftp:// ساده
        // این گزینه‌ها بی‌اثرند (TLS مذاکره نمی‌شود) — اعمالِ بی‌قیدوشرط امن است.
        return $this->applyTlsPinning($options);
    }

    /**
     * [X370] پین صریح TLS روی مجموعهٔ گزینه‌های curl:
     * VERIFYPEER=true / VERIFYHOST=2 همیشه بر گزینه‌های تماس‌گیرنده غالب می‌شوند؛
     * CAINFO فقط وقتی ست می‌شود که باندل معتبری (php.ini یا مسیرهای شناخته‌شده)
     * واقعاً روی دیسک موجود باشد — مسیر ساختگی هرگز هاردکد نمی‌شود.
     * protected تا در تست‌ها (زیرکلاسِ سِمِ curl) هم قابل صدا زدن باشد.
     *
     * @param array<int, mixed> $options
     * @return array<int, mixed>
     */
    protected function applyTlsPinning(array $options): array
    {
        $options[CURLOPT_SSL_VERIFYPEER] = true;
        $options[CURLOPT_SSL_VERIFYHOST] = 2;
        $caBundle = $this->resolveCaBundle();
        if ($caBundle !== null) {
            $options[CURLOPT_CAINFO] = $caBundle;
        }
        return $options;
    }

    // ─────────────────────────────────────────────────────────────
    // سِم اجرای curl (برای تست‌های phpunit stub می‌شود)
    // ─────────────────────────────────────────────────────────────

    /**
     * نقطهٔ واحد اجرای curl — تمام درایورها از اینجا عبور می‌کنند.
     * در تست‌ها با زیرکلاس override و پاسخ کنسرو می‌شود (بدون شبکه).
     *
     * [X369] هدرهای پاسخ با CURLOPT_HEADERFUNCTION جمع و به‌صورت نقشهٔ
     * key-lowercase در کلید «headers» برگردانده می‌شوند (ETag برای
     * راستی‌آزمایی یکپارچگی). کلیدهای قبلیِ خروجی بدون تغییر حفظ شده‌اند
     * (سازگاری با زیرکلاس‌های تستِ موجود).
     *
     * [X370] پین صریح TLS: VERIFYPEER=true / VERIFYHOST=2 همیشه بر گزینه‌های
     * تماس‌گیرنده غالب می‌شوند؛ CAINFO فقط وقتی ست می‌شود که باندل معتبری
     * (php.ini یا مسیرهای شناخته‌شده) واقعاً روی دیسک موجود باشد — مسیر
     * ساختگی هرگز هاردکد نمی‌شود.
     *
     * @param array<int, mixed> $options
     * @return array{code: int, errno: int, error: string, body: string, content_length: int, headers: array<string, string>}
     */
    protected function executeCurl(array $options): array
    {
        $ch = curl_init();
        if ($ch === false) {
            return ['code' => 0, 'errno' => 7, 'error' => 'curl init failed', 'body' => '', 'content_length' => -1, 'headers' => []];
        }
        // [X370] پین TLS — پس از options تماس‌گیرنده تا همیشه برنده شود
        $options = $this->applyTlsPinning($options);
        // [X369] جمع‌آوری هدرهای پاسخ (بدون نگه‌داشتن body کامل)
        $headers = [];
        $options[CURLOPT_HEADERFUNCTION] = static function (object $ch, string $line) use (&$headers): int {
            self::ingestHeaderLine($headers, $line);
            return strlen($line);
        };
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $len = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        $contentLength = is_int($len) ? $len : (int)(is_float($len) ? $len : -1);
        curl_close($ch);
        if ($body === false || $body === true) {
            // 🛡️ FIX-PS-C2 (باگ واقعی): curl_exec روی پاسخ بدون بدنه (مثل HEAD) true برمی‌گرداند؛
            // قبلاً bool خام به مصرف‌کننده نشت می‌کرد در حالی که @return وعدهٔ string داده بود.
            $body = '';
        } elseif (is_string($body)) {
            $body = mb_substr($body, 0, 4096); // فقط برای پیام خطا؛ payload هرگز کامل نگه نمی‌شود
        }
        /** 🛡️ FIX-PS-C2: تایپ از دست‌رفتهٔ capture با-ref در closure بازگردانده می‌شود */
        $headers = is_array($headers) ? $headers : [];
        return ['code' => $code, 'errno' => $errno, 'error' => $error, 'body' => $body, 'content_length' => $contentLength, 'headers' => $headers];
    }

    // ─────────────────────────────────────────────────────────────
    // [X369/X370] کمک‌کارهای راستی‌آزمایی یکپارچگی و امنیت TLS
    // ─────────────────────────────────────────────────────────────

    /**
     * [X369] راستی‌آزمایی یکپارچگی پس از آپلود S3.
     *  - ETag تک‌پارته == md5 محلی فایل → گرفتن corruption/swap در مسیر آپلود یا مقصد
     *  - ETag چندپارته (قالب hex-N) → md5 کل فایل بدون هشِ جزئیِ هر پارت بازسازی
     *    نمی‌شود؛ به‌جایش «پایداری PUT-vs-HEAD» الزامی می‌شود (شیء همان چیزی است
     *    که همین PUT نوشته — مقایسه با md5 عمداً انجام نمی‌شود).
     * ناسازگاری → TransientException (پس از اتمام سهمیهٔ retry → offsite_status=failed).
     */
    private function verifyS3Integrity(?string $putEtag, ?string $headEtag, string $localMd5, string $remoteKey): void
    {
        if ($headEtag === null) {
            // مقصد در HEAD اصلاً ETag نمی‌دهد (خیلی نادر؛ AWS و سازگارهای اصلی الزامش دارند).
            // تصمیم مستند: سازگاری با انبارهای عجیب > سخت‌گیری کورکورانه — هشدار + عبور.
            $this->logger->warning('offsite.etag.missing', ['key' => $remoteKey]);
            return;
        }
        if ($this->isMultipartEtag($headEtag)) {
            if ($putEtag === null || !hash_equals($putEtag, $headEtag)) {
                throw new \Core\Exceptions\TransientException(
                    'راستی‌آزمایی پس از آپلود ناموفق بود (ETag چندپارتهٔ HEAD با PUT هم‌خوان نیست) — key=' . $remoteKey,
                    500
                );
            }
            return;
        }
        if (!hash_equals($localMd5, $headEtag)) {
            throw new \Core\Exceptions\TransientException(
                'راستی‌آزمایی یکپارچگی پس از آپلود ناموفق بود (ETag مقصد با md5 فایل محلی یکسان نیست) — key=' . $remoteKey,
                500
            );
        }
        // حالت تک‌پارته: اگر PUT هم ETag داده باشد باید با HEAD یکسان باشد (پایداری)
        if ($putEtag !== null && !hash_equals($putEtag, $headEtag)) {
            throw new \Core\Exceptions\TransientException(
                'راستی‌آزمایی پس از آپلود ناموفق بود (ETag PUT و HEAD هم‌خوان نیست) — key=' . $remoteKey,
                500
            );
        }
    }

    /** [X369] تشخیص ETag چندپارتهٔ S3: قالب «<32hex>-<N>» */
    private function isMultipartEtag(?string $etag): bool
    {
        return $etag !== null && preg_match('/^[0-9a-f]{32}-\d+$/', $etag) === 1;
    }

    /**
     * [X369] نرمال‌سازی ETag: حذف نقل‌قول/فاصلهٔ اطراف + lowercase برای مقایسهٔ امن.
     */
    private function normalizeEtag(?string $etag): ?string
    {
        if ($etag === null) {
            return null;
        }
        $trimmed = trim($etag);
        if (strlen($trimmed) >= 2 && $trimmed[0] === '"' && str_ends_with($trimmed, '"')) {
            $trimmed = substr($trimmed, 1, -1);
        }
        $trimmed = trim($trimmed);
        return $trimmed === '' ? null : strtolower($trimmed);
    }

    /**
     * [X370] یک خط هدر خام (با CRLF) را در نقشهٔ key-lowercase جمع می‌کند.
     * خط status («HTTP/1.1 …») و خط خالی نادیده گرفته می‌شوند؛ کلید تکراری
     * طبق RFC 7230 با «, » به مقدار قبلی ملحق می‌شود.
     *
     * @param array<string, string> $headers
     */
    private static function ingestHeaderLine(array &$headers, string $line): void
    {
        $trimmed = trim($line);
        if ($trimmed === '' || stripos($trimmed, 'http/') === 0) {
            return; // خط خالی یا خط وضعیت
        }
        $colon = strpos($trimmed, ':');
        if ($colon === false || $colon === 0) {
            return; // خط بدشکل — نادیده (سختی روی هدر بد = شکست آپلود سالم)
        }
        $name = strtolower(substr($trimmed, 0, $colon));
        $value = trim(substr($trimmed, $colon + 1));
        if ($name === '') {
            return;
        }
        if (isset($headers[$name])) {
            $headers[$name] = $headers[$name] . ', ' . $value;
        } else {
            $headers[$name] = $value;
        }
    }

    /**
     * [X370] دسته‌بندی محلیِ خطاهای curlِ «گواهی TLS» — دائمی، غیرگذرا.
     *
     * چرا محلی؟ ExternalCallTrait::classifyHttpFailure این errnoها را
     * TransientException می‌کند (قابل retry)؛ ولی گواهی بد با retry خوب
     * نمی‌شود — هر تلاش همان شکست را تکرار می‌کند و فقط نویز/تأخیر می‌سازد.
     * این trait خارج از مالکیت راند ۹۳ است، پس دسته‌بندی همین‌جا نگه داشته می‌شود.
     *
     *  51 CURLE_PEER_FAILED_VERIFICATION (فرم قدیمی: CURLE_SSL_PEER_CERTIFICATE)
     *  60 CURLE_PEER_FAILED_VERIFICATION (فرم قدیمی: CURLE_SSL_CACERT)
     *  64 CURLE_USE_SSL_FAILED
     *  66 CURLE_LOGIN_FAILED / مسیر SSL در برخی سرورهای FTP
     *  77 CURLE_SSL_CACERT_BADFILE
     *  80 CURLE_SSL_FAILED_TO_LOAD
     *  82 CURLE_SSL_CIPHER / 83 CURLE_SSL_ISSUER_ERROR
     *  90 CURLE_SSL_PINNEDPUBKEYNOTMATCH / 91 CURLE_SSL_INVALIDCERTSTATUS
     */
    private function isPermanentSslFailure(int $errno): bool
    {
        return in_array($errno, [51, 60, 64, 66, 77, 80, 82, 83, 90, 91], true);
    }

    /**
     * [X370] پس از هر executeCurl صدا زده می‌شود: errnoهای گواهی TLS →
     * PermanentFailure (retryTransient آن را بدون هیچ retry به بالا پرتاب می‌کند)
     * با پیام فارسی صریح برای نمایش در offsite_error.
     */
    private function throwIfPermanentSsl(int $errno, string $op): void
    {
        if ($errno === 0 || !$this->isPermanentSslFailure($errno)) {
            return;
        }
        $this->logger->warning('offsite.ssl.permanent_failure', ['op' => $op, 'errno' => $errno]);
        throw new \Core\Exceptions\PermanentFailure(
            'گواهی TLS مقصد نامعتبر است (self-signed یا ناسازگار) — errno=' . $errno . '؛ تلاش مجدد انجام نمی‌شود.',
            495
        );
    }

    /**
     * [X370] کشف باندل CA: اول iniهای php (openssl.cafile / curl.cainfo)،
     * بعد مسیرهای شناخته‌شدهٔ لینوکس/BSD. فقط مسیرِ واقعاً موجود و خوانا
     * برمی‌گردد؛ هیچ‌چیز یافت نشد → null (پیش‌فرض libcurl سرور باقی می‌ماند).
     */
    private function resolveCaBundle(): ?string
    {
        $candidates = [];
        foreach (['openssl.cafile', 'curl.cainfo'] as $ini) {
            $v = trim((string)ini_get($ini));
            if ($v !== '') {
                $candidates[] = $v;
            }
        }
        array_push(
            $candidates,
            '/etc/ssl/certs/ca-certificates.crt',      // Debian/Ubuntu
            '/etc/pki/tls/certs/ca-bundle.crt',        // RHEL/CentOS
            '/etc/pki/tls/cert.pem',                   // RHEL/CentOS (فرم قدیمی)
            '/etc/ssl/ca-bundle.pem',                  // OpenSUSE
            '/usr/local/share/certs/ca-root-nss.crt'   // FreeBSD
        );
        foreach ($candidates as $path) {
            if (is_string($path) && $path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }
}
