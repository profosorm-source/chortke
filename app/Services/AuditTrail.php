<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Models\AuditTrail as AuditTrailModel;

class AuditTrail
{
    use \App\Traits\ClientInfoTrait;

    private ?LoggerInterface $logger;
    private AuditTrailModel $auditTrailModel;
    private \Core\PathResolver $paths;

    public function __construct(
        AuditTrailModel $auditTrailModel,
        \Core\PathResolver $paths,
        ?LoggerInterface $logger = null
    ) {
        $this->auditTrailModel = $auditTrailModel;
        $this->paths = $paths;
        $this->logger = $logger;
    }

    private function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }

    /** @param array<string, mixed> $context */
    /**
     * Backward-compatible entry: ثبت یک رویداد audit از یک array واحد.
     * این pattern در چند Listener استفاده شده و به record() نگاشت می‌شود.
     * @param array<string, mixed> $payload
     */
    public function logEvent(array $payload): void
    {
        $rawEvent = $payload['action'] ?? $payload['event'] ?? 'audit.record';
        $event = is_scalar($rawEvent) ? (string)$rawEvent : 'audit.record';
        $userId = isset($payload['user_id']) && (is_int($payload['user_id']) || is_string($payload['user_id']))
            ? (int)$payload['user_id'] : null;
        $context = [];
        foreach (['resource_id', 'metadata', 'details', 'ip', 'extra'] as $k) {
            if (array_key_exists($k, $payload)) {
                $context[$k] = $payload[$k];
            }
        }
        $this->record($event, $userId, $context);
    }

    /** @param array<string, mixed> $context */
    private function log(string $level, string $message, array $context = []): void
    {
        $l = $this->getLogger();
        if ($l !== null) {
            match($level) {
                'info'    => $l->info($message, $context),
                'warning' => $l->warning($message, $context),
                'error'   => $l->error($message, $context),
                'critical'=> $l->critical($message, $context),
                default   => $l->info($message, $context),
            };
        } else {
            error_log("[AuditTrail] [{$level}] {$message} " . json_encode($context, JSON_UNESCAPED_UNICODE));
        }
    }

    /** @param array<string, mixed> $context
     *  @return bool */
    public function record(
        string $event,
        ?int $userId = null,
        array $context = [],
        ?int $actorId = null
    ): bool {
        try {
            // Publish an audit-record event instead of writing directly.
            // A dedicated listener will persist the record to DB. This keeps audit as an event-driven source of truth.
            $eventObj = new \App\Events\AuditRecordedEvent($event, $userId, $context, $actorId);
            \Core\EventDispatcher::getInstance()->dispatch(\App\Events\AuditRecordedEvent::class, $eventObj);
            // 🛡️ FIX-X217: بازگشت صادقانه — شنوندهٔ ماندگار نتیجهٔ واقعی INSERT را روی
            // پرچم persisted می‌نویسد. اگر شنونده غایب باشد (باگ تاریخی X209) یا INSERT
            // شکست بخورد، اینجا false برمی‌گردد نه «true دروغین».
            return $eventObj->persisted;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'audit_trail.record']);
            $this->log('error', 'audit_trail.record.publish_failed', [
                'channel' => 'audit_trail',
                'event' => $event,
                'user_id' => $userId,
                'actor_id' => $actorId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return false;
        }
    }

    /**
     * Persist an audit record directly to storage. Intended for use by the audit event listener.
     */
    

    /**
     * ثبت لاگ تغییرات ادمین — یکپارچه شده با Event-Driven AuditTrail
     *
     * 🛡️ Audit Fix: به جای INSERT مستقیم به admin_audit_log (جدول موازی)،
     * از AuditTrail::record() استفاده می‌کند که از طریق AuditRecordedEvent
     * در audit_trail ذخیره می‌شود.
     */
    /**
     * @param array<string, mixed>|null $oldValues
     * @param array<string, mixed>|null $newValues
     * @return bool
     */
    public function logAdminAction(
        int $adminId,
        string $action,
        string $entityType,
        int $entityId,
        ?array $oldValues,
        ?array $newValues,
        string $ipAddress,
        string $userAgent,
        string $sessionId
    ): bool {
        try {
            return $this->record('admin.' . $action, null, [
                'admin_id' => $adminId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'old_values' => $oldValues,
                'new_values' => $newValues,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'session_id' => $sessionId,
            ], $adminId);
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'audit_trail.logAdminAction']);
            $this->log('error', 'audit_trail.admin_action.failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $ignore
     * @return bool
     */
    public function diff(
        string $event,
        ?int $userId,
        array $before,
        array $after,
        array $ignore = ['updated_at', 'created_at', 'password', 'remember_token']
    ): bool {
        $changes = [];

        // Check for modified or new keys
        foreach ((array)$after as $key => $newVal) {
            if (in_array($key, $ignore, true)) {
                continue;
            }
            $oldVal = $before[$key] ?? null;
            if ($oldVal !== $newVal) {
                $changes[$key] = ['from' => $oldVal, 'to' => $newVal];
            }
        }

        // Check for deleted keys (present in $before but missing in $after)
        foreach ((array)$before as $key => $oldVal) {
            if (in_array($key, $ignore, true)) {
                continue;
            }
            if (!array_key_exists($key, $after)) {
                $changes[$key] = ['from' => $oldVal, 'to' => null];
            }
        }

        if (empty($changes)) {
            return true;
        }

        return $this->record($event, $userId, ['changes' => $changes]);
    }

    /** @return array<string, mixed> */
    public function archiveOlderThan(int $days = 30, int $chunkSize = 2000): array
    {
        try {
            $cutoff = date('Y-m-d H:i:s', (strtotime("-{$days} days") ?: time()));
            $archiveDir = $this->paths->storage('audit-archives');

            if (!is_dir($archiveDir)) {
                if (!mkdir($archiveDir, 0755, true) && !is_dir($archiveDir)) {
                    throw new \RuntimeException("Failed to create directory: {$archiveDir}");
                }
            }

            // MED-05: اعمال File Lock برای جلوگیری از تضادی cron‌های همزمان
            $lockFile = $archiveDir . '/.archive.lock';
            $lock = fopen($lockFile, 'w');
            if (!$lock) {
                throw new \RuntimeException('Cannot create lock file');
            }

            // بگیرید exclusive non-blocking lock
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                return [
                    'archived' => 0,
                    'deleted' => 0,
                    'file' => null,
                    'error' => 'Archive already running - lock acquired by another process'
                ];
            }

            try {
                $stamp = date('Ymd_His');
                $jsonlFile = $archiveDir . "/audit_{$stamp}.jsonl";
                $gzFile = $jsonlFile . '.gz';

                // 🛡️ FIX-R31R2 (NEW-8): فایل از «لحظهٔ تولد» 0600 ساخته می‌شود —
                // قبلاً fopen با umask پیش‌فرض می‌ساخت (معمولاً 0644) و chmod بعدش
                // می‌آمد: پنجرهٔ میکروثانیه‌ایِ خوانا-برای-همه روی میزبان‌های اشتراکی.
                // umask(0177) حین ساخت ⇒ 0666 & ~0177 = 0600؛ umask فرایند در
                // finally برمی‌گردد (اثر جانبی ندارد).
                $prevUmask = @umask(0177);
                try {
                    $fp = fopen($jsonlFile, 'ab');
                } finally {
                    @umask($prevUmask);
                }
                if (!$fp) {
                    throw new \RuntimeException('Cannot create archive file');
                }
                // 🛡️ FIX-S31-13 (تکمیل): فایل خام JSONL حاوی IP/ایمیل/context است —
                // مجوز 0600 هم‌زمان با ساخت (نه فقط پس از رمزنگاری) تا پنجرهٔ
                // «متن آشکارِ قابل‌خواندن برای همه» بین ساخت و encrypt بسته شود.
                @chmod($jsonlFile, 0600);

                $total = 0;
                $lastId = 0;

                while (true) {
                    $rows = $this->auditTrailModel->fetchBatchOlderThan($cutoff, $lastId, $chunkSize);

                    if (empty($rows)) {
                        break;
                    }

                    foreach ($rows as $row) {
                        $rowArr = (array)$row;
                        fwrite($fp, json_encode($rowArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
                        $total++;
                        $lastId = intval($rowArr['id'] ?? $lastId);
                    }
                }

                fclose($fp);

                if ($total === 0) {
                    if (file_exists($jsonlFile)) {
                        unlink($jsonlFile);
                    }
                    return [
                        'archived' => 0,
                        'deleted' => 0,
                        'file' => null,
                        'cutoff' => $cutoff,
                    ];
                }

                $in = fopen($jsonlFile, 'rb');
                if (!$in) {
                    throw new \RuntimeException('Cannot open archive temp file');
                }

                // 🛡️ FIX-R31R2 (NEW-8): gzFile هم از لحظهٔ تولد 0600 (umask حین
                // ساخت gzopen) — همان استدلال jsonlFile بالا.
                $prevUmask = @umask(0177);
                try {
                    $out = gzopen($gzFile, 'wb9');
                } finally {
                    @umask($prevUmask);
                }
                if (!$out) {
                    fclose($in);
                    throw new \RuntimeException('Cannot create gzip archive');
                }
                // 🛡️ FIX-S31-13 (تکمیل): همان‌طور — فشردهٔ خام هم تا پیش از رمزنگاری
                // فقط مالک قابل‌خواندن باشد.
                @chmod($gzFile, 0600);

                while (!feof($in)) {
                    $chunk = fread($in, 8192);
                    if ($chunk === false) {
                        gzclose($out);
                        fclose($in);
                        throw new \RuntimeException('Cannot read archive temp chunk');
                    }
                    gzwrite($out, $chunk);
                }

                gzclose($out);
                fclose($in);

                if (file_exists($jsonlFile)) {
                    unlink($jsonlFile);
                }

                if (!file_exists($gzFile) || filesize($gzFile) === 0) {
                    throw new \RuntimeException('Archive gzip file is invalid');
                }

                // 🛡️ FIX-S31-13: آرشیو رمزنگاری می‌شود (AES-256-CTR با کلید مشتق از
                // APP_KEY) و با مجوز 0600 می‌ماند — پیش‌تر فایل gzip خام روی دیسک
                // با مجوز پیش‌فرض بود (IP/ایمیل/context برای هر ریشهٔ دسترسی‌دار).
                // IV ۱۶ بایتی در سرآیند فایل است؛ فرمت: [16B IV][ciphertext].
                $encFile = $this->encryptArchiveFile($gzFile);
                if ($encFile === null) {
                    // رمزنگاری ممکن نبود (کلید نامعتبر/openssl غایب) — رها نکن؛
                    // حداقل مجوز را ببند و در لاگ هشدار بده.
                    @chmod($gzFile, 0600);
                    $this->log('warning', 'audit_trail.archive.encryption_unavailable', [
                        'channel' => 'audit_trail',
                        'file' => basename($gzFile),
                    ]);
                    $finalFile = $gzFile;
                } else {
                    $finalFile = $encFile;
                }

                $deleted = 0;
                do {
                    $batch = $this->auditTrailModel->deleteOlderThan($cutoff, 5000, true);
                    $deleted += $batch;
                } while ($batch === 5000);

                // 🛡️ FIX-S31-13: نگهداری آرشیف قابل پیکربندی با حداقل ۳۶۵ روز —
                // قبلاً ۹۰ روز بود و «حذف فیزیکی ممیزی ممنوع» عملاً ۱۲۰ روز می‌شد
                // (ناقص برای الزامات انطباق مالی/امنیتی).
                $retentionDays = max(365, int_value(config('audit.archive_retention_days', 365)));
                // L-SRV-02 Fix: پاکسازی خودکار آرشیوهای قدیمی‌تر از بازهٔ نگهداری
                $purgedArchivesCount = $this->purgeOldArchiveFiles($archiveDir, $retentionDays);

                $this->log('info', 'audit_trail.archive.completed', [
                    'channel' => 'audit_trail',
                    'cutoff' => $cutoff,
                    'archived' => $total,
                    'deleted' => $deleted,
                    'file' => basename($finalFile),
                    'size' => filesize($finalFile),
                    'sha256' => hash_file('sha256', $finalFile),
                    'retention_days' => $retentionDays,
                    'purged_archives' => $purgedArchivesCount,
                ]);

                return [
                    'archived' => $total,
                    'deleted' => $deleted,
                    'file' => $finalFile,
                    'cutoff' => $cutoff,
                    'size' => filesize($finalFile),
                    'purged_archives' => $purgedArchivesCount,
                ];
            } finally {
                // MED-05: همیشه lock را release کن
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (\Throwable $e) {
            $this->log('error', 'audit_trail.archive.failed', [
                'channel' => 'audit_trail',
                'days' => $days,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return [
                'archived' => 0,
                'deleted' => 0,
                'file' => null,
                'error' => $e->getMessage(),
            ];
        }
    }
    /** @return list<\stdClass> */
    public function getForUser(int $userId, int $limit = 50): array
    {
        try {
            return $this->auditTrailModel->getForUser($userId, $limit);
        } catch (\Throwable $e) {
            $this->log('error', 'audit_trail.get_for_user.failed', [
                'channel' => 'audit_trail',
                'user_id' => $userId,
                'limit' => $limit,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /** @return array<string, mixed> */
    public function getAll(
        int $page = 1,
        int $perPage = 50,
        ?string $event = null,
        ?int $userId = null,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        try {
            return $this->auditTrailModel->getAll($page, $perPage, $event, $userId, $search, $dateFrom, $dateTo);
        } catch (\Throwable $e) {
            $this->log('error', 'audit_trail.get_all.failed', [
                'channel' => 'audit_trail',
                'error' => $e->getMessage(),
            ]);
            return [
                'rows' => [],
                'total' => 0,
                'page' => $page,
                'totalPages' => 0,
            ];
        }
    }

    /**
     * لیست انواع eventهای موجود در audit_trail
     */
    /** @return list<\stdClass> */
    public function getEventTypes(): array
    {
        try {
            return $this->auditTrailModel->getEventTypes();
        } catch (\Throwable $e) {
            $this->log('error', 'audit_trail.get_event_types.failed', [
                'channel' => 'audit_trail',
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return [];
        }
    }

    /**
     * آمار کلی audit در بازه زمانی
     */
    /** @return array<string, mixed> */
    public function getStats(?string $dateFrom = null, ?string $dateTo = null): array
    {
        try {
            return $this->auditTrailModel->getStats($dateFrom, $dateTo);
        } catch (\Throwable $e) {
            $this->log('error', 'audit_trail.get_stats.failed', [
                'channel' => 'audit_trail',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return [
                'total' => 0,
                'unique_users' => 0,
                'unique_actors' => 0,
                'today' => 0,
            ];
        }
    }

    /**
     * L-SRV-02 Fix: حذف فیزیکی فایل‌های فشرده آرشیو خیلی قدیمی جهت آزادسازی خودکار فضای دیسک
     */
    /**
     * 🛡️ FIX-S31-13: رمزنگاری آرشیو — AES-256-CTR با کلید sha256(APP_KEY).
     * فرمت: [16 بایت IV][ciphertext]. خروجی: مسیر .enc یا null اگر ناموفق.
     * فایل خام بعد از موفقیت unlink می‌شود.
     */
    private function encryptArchiveFile(string $gzFile): ?string
    {
        try {
            $rawKey = str_value(env('APP_KEY', ''));
            if ($rawKey === '') {
                return null;
            }
            // پشتیبانی از پیشوندهای base64: (لاراول‌مانند) و hex خام ۶۴ نویسنده
            if (str_starts_with($rawKey, 'base64:')) {
                $decoded = base64_decode(substr($rawKey, 7), true);
                $keyMaterial = is_string($decoded) && $decoded !== '' ? $decoded : $rawKey;
            } else {
                $keyMaterial = $rawKey;
            }
            $key = hash('sha256', $keyMaterial, true); // ۳۲ بایت برای AES-256
            $iv = random_bytes(16);
            $plain = (string)file_get_contents($gzFile);
            if ($plain === '') {
                return null;
            }
            $cipher = openssl_encrypt($plain, 'aes-256-ctr', $key, OPENSSL_RAW_DATA, $iv);
            if ($cipher === false) {
                return null;
            }
            $encFile = $gzFile . '.enc';
            if (@file_put_contents($encFile, $iv . $cipher) === false) {
                return null;
            }
            if (!@chmod($encFile, 0600)) {
                // مجوز اعمال نشد (مثلاً fs خاص) — فایل معتبر است؛ هشدار در لاگ
                $this->log('warning', 'audit_trail.archive.chmod_failed', ['file' => basename($encFile)]);
            }
            @unlink($gzFile);
            return $encFile;
        } catch (\Throwable $e) {
            $this->log('warning', 'audit_trail.archive.encrypt_failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function purgeOldArchiveFiles(string $archiveDir, int $retentionDays = 365): int
    {
        $purged = 0;
        try {
            if (!is_dir($archiveDir)) {
                return 0;
            }
            $files = array_merge(
                (array)(glob($archiveDir . '/audit_*.jsonl.gz') ?: []),
                (array)(glob($archiveDir . '/audit_*.jsonl.gz.enc') ?: [])
            );
            if (!$files) {
                return 0;
            }
            $now = time();
            foreach ($files as $file) {
                $fileTime = filemtime($file);
                if (($now - $fileTime) > ($retentionDays * 86400)) {
                    if (@unlink($file)) {
                        $purged++;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'audit_trail.purge_archives.failed', ['error' => $e->getMessage()]);
        }
        return $purged;
    }
}
