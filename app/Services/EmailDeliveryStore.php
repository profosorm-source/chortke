<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\MetricsCollectorInterface;
use App\Contracts\LoggerInterface;
use Core\Cache;
use Core\Database;

/**
 * EmailDeliveryStore — ذخیره‌سازی و مدیریت وضعیت ایمیل‌ها
 *
 * این کلاس Queue Engine **نیست** — فقط Email Storage + Status Tracking هست.
 * تمام dispatch/retry/backpressure از core/Queue رد میشه.
 *
 * Refactored from RedisEmailQueueService:
 * - push() → save() (فقط ذخیره، بدون queue logic)
 * - pop() → getPending() (فقط خواندن pending)
 * - claim() → findAndLock() (فقط lock status)
 * - Queue Engine logic (Lua, ZADD, ZRANGEBYSCORE) حذف شد
 */
class EmailDeliveryStore
{
    private function toRow(mixed $row): ?\stdClass
    {
        if ($row instanceof \stdClass) {
            return $row;
        }
        if (is_array($row)) {
            return (object)$row;
        }
        return null;
    }

    /** @return list<\stdClass> */
    private function toRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $normalized = $this->toRow($row);
            if ($normalized !== null) {
                $result[] = $normalized;
            }
        }
        return $result;
    }

    private ?\Redis $redisClient = null;
    private string $metaPrefix = 'email:meta:';
    private string $claimPrefix = 'email:claim:';
    /** FIX-C1 (2026-09): نگاشت id یونیک → ردیف DB تا مسیر job مسیر DB را هم ببندد */
    private string $dbmapPrefix = 'email:dbmap:';

    private Cache $cache;
    private Database $db;
    private LoggerInterface $logger;
    private \Core\PathResolver $paths;

    public function __construct(
        Cache $cache,
        Database $db,
        LoggerInterface $logger,
        \Core\PathResolver $paths
    ) {
        $this->cache = $cache;
        $this->db = $db;
        $this->logger = $logger;
        $this->paths = $paths;
        $this->redisClient = $this->cache->redis();

        $prefix = config('redis.prefix', 'chortke');
        if (!is_string($prefix) || trim($prefix) === '') {
            throw new \InvalidArgumentException('Redis prefix must be a non-empty string.');
        }
        $this->metaPrefix = rtrim($prefix, ':') . ':email:meta:';
        $this->claimPrefix = rtrim($prefix, ':') . ':email:claim:';
        $this->dbmapPrefix = rtrim($prefix, ':') . ':email:dbmap:';
    }

    private function redis(): \Redis
    {
        if ($this->redisClient === null) {
            throw new \LogicException('Redis email metadata operation attempted without Redis.');
        }
        return $this->redisClient;
    }

    /**
     * ذخیره ایمیل جدید — فقط storage (بدون queue dispatch)
     *
     * @return string|false email ID
     */
    /** @param array<string, mixed> $emailData */
    public function save(array $emailData): string|false
    {
        $emailId = $this->generateEmailId();
        $payload = [
            'id'           => $emailId,
            'to'           => $emailData['to'],
            'subject'      => $emailData['subject'],
            'body'         => $emailData['body'],
            'priority'     => $emailData['priority'] ?? 'normal',
            'user_id'      => $emailData['user_id'] ?? null,
            'template'     => $emailData['template'] ?? null,
            'variables'    => $emailData['variables'] ?? [],
            'attempts'     => 0,
            'status'       => 'pending',
            'created_at'   => time(),
            'scheduled_at' => $emailData['scheduled_at'] ?? time(),
        ];

        // FIX-C1 (2026-09): ابتدا DB ذخیره می‌شود تا id عددی ردیف در دسترس باشد،
        // سپس در payload Redis (db_id) و در کلید dbmap نگاشت می‌شود. بدون این پیوند،
        // markAsSent/markAsFailed مسیر job (با id یونیک) هرگز ردیف DB را نمی‌بست و
        // کرون getPending همان ایمیل را بار دوم می‌فرستاد (ارسال مضاعف).
        $dbNumericId = $this->saveToDatabase($payload);
        if ($dbNumericId !== false) {
            $payload['db_id'] = (int)$dbNumericId;

            // 🛡️ FIX-T29-06: متای Redis نیز با body ماسک‌شده — هم‌راستا با DB و فایل؛
            // توکن در هیچ لایهٔ ذخیره‌سازی plaintext نمی‌ماند. (متا فقط برای
            // وضعیت/بازیابی خوانده می‌شود؛ ارسال واقعی از payload اصلی caller است.)
            if (isset($payload['body']) && is_string($payload['body'])) {
                $payload['body'] = $this->maskTokenizedLinks($payload['body']);
            }

            // ذخیره metadata در Redis (برای خواندن سریع) — اکنون با db_id
            if ($this->redisClient !== null) {
                try {
                    $this->redis()->setEx(
                        $this->metaPrefix . $emailId,
                        86400 * 7,
                        json_encode($payload, JSON_THROW_ON_ERROR)
                    );
                    $this->redis()->setEx(
                        $this->dbmapPrefix . $emailId,
                        86400 * 7,
                        (string)$dbNumericId
                    );
                } catch (\Throwable $e) {
                    $this->logger->warning('email.store.redis_meta_failed', ['error' => $e->getMessage()]);
                }
            }

            $this->logger->info('email.store.saved', ['email_id' => $emailId, 'db_id' => (int)$dbNumericId]);
            return $emailId;
        }

        // Fallback to file
        $fileResult = $this->saveToFile($payload);
        return $fileResult ?: false;
    }

    /**
     * یافتن ایمیل و قفل آن برای ارسال
     * 🛡️ FIX-S17-8 (Low — ارسال مضاعف): claim اتمیک — SELECT FOR UPDATE بدون
     * تراکنش پیرامونی در autocommit قفلش فوری آزاد می‌شد و UPDATE بدون گارد
     * status بود ⇒ پنجرهٔ ارسال مضاعف بین دو ورکر/کرون. اکنون شاخهٔ DB با یک
     * UPDATE شرطی اتمیک claim می‌کند و شاخهٔ Redis-meta با کلید claim (NX/TTL).
     */
    /** @return array<string, mixed>|null */
    public function findAndLock(string $emailId): ?array
    {
        try {
            $numericId = is_numeric($emailId) ? (int)$emailId : null;

            if ($numericId) {
                // claim اتمیک: فقط نخستین ورکری که pending را به sending می‌برد برنده است
                $claimed = $this->db->execute(
                    "UPDATE email_queue SET status = 'sending', updated_at = NOW() WHERE id = ? AND status = 'pending'",
                    [$numericId]
                );
                if ($claimed === 0) {
                    return null;
                }
                $row = $this->toRow($this->db->selectOne(
                    "SELECT * FROM email_queue WHERE id = ?",
                    [$numericId]
                ));
                return $row ? (array)$row : null;
            }

            // Redis-generated ID — check meta
            if ($this->redisClient !== null) {
                $meta = $this->redis()->get($this->metaPrefix . $emailId);
                if (is_string($meta) && $meta !== '') {
                    $data = json_decode($meta, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($data) || ($data['status'] ?? '') !== 'pending') {
                        return null;
                    }

                    // 🛡️ FIX-T29-22 (دور ۷ — قفل واحد دو-مسیره): مسیر id یونیک
                    // هم باید همان claim اتمیک pending→sending را روی DB بگیرد؛
                    // پیش‌تر فقط claim کلید Redis را می‌زد و ردیف DB را sending
                    // نمی‌کرد ⇒ اگر کرون (مسیر عددی) برندهٔ DB می‌شد، job هنوز meta
                    // را «pending» می‌دید و دوباره می‌فرستاد؛ اگر job برنده می‌شد،
                    // کرون ردیفِ still-pending را برمی‌داشت. اکنون هر دو مسیر از
                    // همان CAS واحد عبور می‌کنند — برنده فقط یکی است.
                    $dbId = $this->resolveDbId($emailId);
                    if ($dbId !== null && $dbId > 0) {
                        $claimedDb = (int)$this->db->execute(
                            "UPDATE email_queue SET status = 'sending', updated_at = NOW() WHERE id = ? AND status = 'pending'",
                            [$dbId]
                        );
                        if ($claimedDb === 0) {
                            // ردیف DB توسط کرون/ورکر دیگر گرفته شده — ما هم عقب می‌نشینیم
                            // حتی اگر کلید Redis claim آزاد بود (هم‌تراز با مسیر عددی).
                            return null;
                        }
                    }

                    // claim اتمیک با NX — ورکر دوم false می‌گیرد (TTL ضد نشت کلید)
                    if (!$this->redis()->set($this->claimPrefix . $emailId, '1', ['nx', 'ex' => 3600])) {
                        return null;
                    }
                    return $data;
                }
            }
            return null;
        } catch (\Throwable $e) {
            $this->logger->error('email.store.lock_failed', ['email_id' => $emailId, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'email_delivery.lockRecord', 'email_id' => $emailId]);
            return null;
        }
    }

    /**
     * علامت‌گذاری به عنوان ارسال شده
     */
    public function markAsSent(string $emailId): bool
    {
        $this->updateStatus($emailId, 'sent');

        // 🛡️ FIX-T29-22 (دور ۷ — متقارن‌سازی پاکسازی): مسیر عددی هم کلیدهای
        // id یونیک را می‌شناسد (عکس resolveDbId): id یونیک را از dbmap برمی‌گرداند
        // و meta/claim/dbmap آن را هم پاک می‌کند. پیش‌تر کرون (id عددی) بعد از
        // ارسال فقط status را می‌بست و meta یونیکِ هفت‌روزه باقی می‌ماند — اگر
        // job همان ایمی را بعداً می‌گرفت، meta را pending می‌دید.
        $uniqueId = null;
        if ($this->redisClient !== null && ctype_digit($emailId) && $emailId !== '') {
            try {
                // نگاشت معکوس: ردیف عددی → همهٔ کلیدهای یونیکِ指向کننده به آن
                // کلیدهای dbmap که مقدارشان = همین id است را اسکن نمی‌کنیم (O(n) روی
                // keyspace ممنوع)؛ در عوض id یونیک از راه meta نمی‌آید — چون مسیر
                // عددی اصلاً meta یونیک را نمی‌شناسد، حذف معکوس با SCAN الگوده
                // و مقدار-مساوی انجام می‌شود (نادر و مقیوس‌ناکد؛ فقط هنگام markAsSent).
                $cursor = '0';
                do {
                    $scan = $this->redis()->scan($cursor, $this->dbmapPrefix . '*', 200);
                    /** @var array{0: string, 1: list<string>}|false $scan */
                    $cursor = (is_array($scan) && isset($scan[0])) ? (string)$scan[0] : '0';
                    $entries = (is_array($scan) && isset($scan[1]) && is_array($scan[1])) ? $scan[1] : [];
                    foreach ($entries as $mapKey) {
                        if (is_string($mapKey) && $this->redis()->get($mapKey) === $emailId) {
                            $uniqueId = substr($mapKey, strlen($this->dbmapPrefix));
                            break 2;
                        }
                    }
                } while ($cursor !== '0');
            } catch (\Throwable $e) {
                $this->logger->warning('emaildeliverystore.reverse_map_scan_failed', ['error' => $e->getMessage()]);
            }
        }
        if ($uniqueId !== null) {
            $emailId = $uniqueId; // پاکسازی زیر همان کلیدهای یونیک انجام شود
        }

        if ($this->redisClient !== null) {
            try {
                $this->redis()->del($this->metaPrefix . $emailId);
                // FIX-S17-8: آزادسازی کلید claim مسیر Redis-meta
                $this->redis()->del($this->claimPrefix . $emailId);
                // FIX-C1: پاکسازی نگاشت پس از بسته‌شدن ردیف DB
                $this->redis()->del($this->dbmapPrefix . $emailId);
            } catch (\Throwable $e) {
            $this->logger->warning('emaildeliverystore.operation_failed', ['error' => $e->getMessage()]);
        }
        }

        $this->logger->info('email.store.sent', ['email_id' => $emailId]);
        return true;
    }

    /**
     * علامت‌گذاری به عنوان ناموفق
     */
    public function markAsFailed(string $emailId, string $error): bool
    {
        // FIX-C1 (2026-09): مسیر id یونیک نیز ردیف DB را با منطق attempts/maxAttempts
        // می‌بندد؛ پیش‌تر فقط مسیر عددی، attempts را می‌شمرد و مسیر job بی‌نهایت retry
        // پنهان روی ردیف pending باقی می‌گذاشت.
        $numericId = $this->resolveDbId($emailId);
        if ($numericId !== null && $numericId > 0) {
            $maxAttempts = 3;
            // FIX-R36-W3 (F-A12-13): attempts خواندن-سپس-نوشتن → افزایش اتمیک CAS.
            // یک UPDATE شرطی، هم attempts را اتمیک +1 می‌کند و هم بر اساس همان مقدار
            // جدید، وضعیت نهایی failed/pending را برمی‌گزیند؛ گارد status هم اجازه
            // نمی‌دهد ردیف sent/failed بازتولید شود (lost-update میان دو مسیر
            // Redis-meta و DB بسته شد).
            $updated = (int)$this->db->execute(
                "UPDATE email_queue
                 SET status = IF(attempts + 1 >= ?, 'failed', 'pending'),
                     attempts = attempts + 1,
                     last_error = ?,
                     updated_at = NOW()
                 WHERE id = ? AND status IN ('sending', 'pending')",
                [$maxAttempts, mb_substr($error, 0, 500), $numericId]
            );
            if ($updated === 0) {
                $this->logger->warning('email.store.attempts_cas_missed', ['email_id' => $emailId, 'db_id' => $numericId]);
            }
        }

        if ($this->redisClient !== null) {
            try {
                $meta = $this->redis()->get($this->metaPrefix . $emailId);
                if (is_string($meta) && $meta !== '') {
                    $data = json_decode($meta, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($data)) {
                        throw new \UnexpectedValueException('Redis email metadata must be a JSON object.');
                    }
                    $data['status'] = 'failed';
                    $data['error'] = $error;
                    $data['attempts'] = int_value($data['attempts'] ?? 0) + 1;
                    $this->redis()->setEx(
                        $this->metaPrefix . $emailId,
                        86400,
                        json_encode($data, JSON_THROW_ON_ERROR)
                    );
                }
                // FIX-S17-8: آزادسازی claim تا تلاش مجدد (ریتری pending) بتواند claim کند
                $this->redis()->del($this->claimPrefix . $emailId);
            } catch (\Throwable $e) {
            $this->logger->warning('emaildeliverystore.operation_failed', ['error' => $e->getMessage()]);
        }
        }

        $this->logger->warning('email.store.failed', ['email_id' => $emailId, 'error' => $error]);
        return true;
    }

    /**
     * لیست ایمیل‌های pending (برای cron backup)
     */
    /** @return list<\stdClass> */
    public function getPending(int $limit = 10): array
    {
        // 🛡️ FIX (round 8-b — کشف در verify_fix8b): این متد فقط «فهرستِ» ردیف‌های
        // آمادهٔ ارسال را برمی‌گرداند؛ claim اتمیک (pending→sending) یک‌جا و در
        // findAndLock انجام می‌شود — همان CAS که processQueue و SendEmailJob هر دو
        // استفاده می‌کنند (برنده فقط یک ورکر). قبلاً اینجا هم claim می‌شد (S5-M2)
        // و findAndLockِ بعدیِ processQueue هرگز CAS را نمی‌برد → کل batch
        // «skipped» می‌شد و ردیف‌ها برای همیشه در sending گیر می‌کردند
        // (ایمیل بی‌صدا گم می‌شد). برای معادل S5-M2: ضد-دوباره‌ارسال اکنون
        // دقیقاً یک‌بار در findAndLock تضمین می‌شود.
        return $this->db->fetchAll(
            "SELECT * FROM email_queue WHERE status = 'pending' AND scheduled_at <= NOW() ORDER BY priority DESC, created_at ASC LIMIT ?",
            [$limit]
        ) ?: [];
    }

    /**
     * آمار صف
     */
    /** @return array<string, mixed> */
    public function getStats(): array
    {
        $rows = $this->db->fetchAll("SELECT status, COUNT(*) as cnt FROM email_queue GROUP BY status") ?: [];
        $stats = [];
        foreach ($rows as $row) {
            $stats[$row->status] = (int)$row->cnt;
        }
        return $stats;
    }

    /**
     * پاکسازی ایمیل‌های قدیمی
     */
    public function cleanup(int $days = 7): int
    {
        // 1. Purge sent and failed queue records older than $days
        $deleted = (int)$this->db->execute(
            "DELETE FROM email_queue WHERE status IN ('sent', 'failed') AND updated_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$days]
        );

        // 🛡️ FIX-T29-06 (دور ۷ — reaper): پیش از حذف، ردیف‌های sending گیرکرده
        // (>staleAfter دقیقه بدون updated_at) به pending برمی‌گردند تا retry شوند؛
        // پیش‌تر همین پاکسازی ۲۴ساعتهٔ پایین، ایمیلِ حیاتیِ «در حال ارسال»ِ
        // متوفی‌شده (کرش ورکر/قطعی SMTP) را حذف می‌کرد ⇒ ایمیل بازیابی رمز
        // بی‌صدا گم می‌شد. window پیش‌فرض ۱۵ دقیقه = چند برابر usleep صف.
        $reaped = $this->reapStaleSending(15);

        // FIX-R36-W3 (F-A12-02): پاکسازی ردیف‌های گیرکرده نباید ایمیل‌های زمان‌بندی‌شدهٔ
        // آینده را بی‌صدا حذف کند — گارد scheduled_at اضافه شد (rows whose due date
        // has not arrived yet must survive this purge even if stuck >24h).
        $this->db->execute(
            "DELETE FROM email_queue WHERE status IN ('pending', 'sending') AND updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR) AND (scheduled_at IS NULL OR scheduled_at <= NOW())"
        );

        // 3. Cleanup unrecovered fallback files older than $days
        $this->cleanupFileFallbacks($days);

        return $deleted;
    }

    /**
     * 🛡️ FIX-T29-06 (دور ۷ — reaper ردیف‌های sending متوفی):
     * ردیفی که claim شده (sending) اما ده دقیقه+ هیچ updated_at نخورده، یا
     * ورکرش کرش کرده یا فرآیند SMTP وسط راه مُرده. به pending برمی‌گردد تا
     * findAndLock دوباره قابل claim باشد؛ attempts حفظ می‌شود (شمارش CAS
     * markAsFailed در چرخهٔ بعدی از همان عدد ادامه می‌دهد).
     * @param int $staleAfterMinutes آستانهٔ کهنگی بر پایهٔ updated_at
     * @return int تعداد ردیف‌های بازیابی‌شده
     */
    public function reapStaleSending(int $staleAfterMinutes = 15): int
    {
        try {
            $reaped = (int)$this->db->execute(
                "UPDATE email_queue
                 SET status = 'pending', updated_at = NOW()
                 WHERE status = 'sending'
                   AND updated_at < DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$staleAfterMinutes]
            );
            if ($reaped > 0) {
                $this->logger->warning('email.store.stale_sending_reaped', [
                    'reaped'    => $reaped,
                    'window_min' => $staleAfterMinutes,
                ]);
            }
            return $reaped;
        } catch (\Throwable $e) {
            $this->logger->error('email.store.reap_failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * پاکسازی فایل‌های قدیمی fallback
     */
    public function cleanupFileFallbacks(int $retentionDays = 7): int
    {
        $dir = $this->paths->storage('email_fallback');
        if (!is_dir($dir)) return 0;

        $cutoff = time() - ($retentionDays * 86400);
        $deleted = 0;
        foreach ((glob("{$dir}/*.json") ?: []) as $file) {
            if (filemtime($file) < $cutoff) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }
        return $deleted;
    }

    /**
     * لیست ایمیل‌ها برای پنل ادمین
     * @return array{items: list<\stdClass>, total: int, page: int, per_page: int}
     */
    public function getEmailsForAdmin(
        int $page = 1,
        int $perPage = 20,
        ?string $status = null,
        ?string $search = null,
        ?string $sortBy = null,
        string $sortDir = 'DESC'
    ): array {
        $offset = ($page - 1) * $perPage;
        $where = [];
        $params = [];

        if ($status) {
            $where[] = "status = ?";
            $params[] = $status;
        }
        if ($search) {
            // FIX (Round-18 P2): escape LIKE wildcards in the user-supplied term
            // (value only, surrounding %…% untouched) — admin-scope DoS lens.
            $sanitizedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string)$search);
            $where[] = "(to_email LIKE ? OR subject LIKE ?)";
            $params[] = "%{$sanitizedSearch}%";
            $params[] = "%{$sanitizedSearch}%";
        }

        $whereStr = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $sortBy = in_array($sortBy, ['created_at', 'updated_at', 'priority', 'status'], true) ? $sortBy : 'created_at';
        $sortDir = strtoupper((string)$sortDir) === 'ASC' ? 'ASC' : 'DESC';

        $items = $this->toRows($this->db->fetchAll(
            "SELECT * FROM email_queue {$whereStr} ORDER BY {$sortBy} {$sortDir} LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $offset])));

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM email_queue {$whereStr}",
            $params
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * retry ایمیل failed (re-queue via core/Queue)
     */
    public function retryEmail(int $id): bool
    {
        return (bool)$this->db->execute(
            "UPDATE email_queue SET status = 'pending', last_error = NULL, updated_at = NOW() WHERE id = ? AND status = 'failed'",
            [$id]
        );
    }

    /**
     * retry همه failed ها
     * 🛡️ FIX-T29-06 (دور ۷ — فیلتر سن): پیش‌تر همهٔ failedها بدون قید بازمی‌گشتند؛
     * لینک‌های reset/verification منقضی‌شده و ایمیل‌های چندروزه دوباره ارسال می‌شدند
     * (توکن که مصرف/منقضی شده، ایمیل بی‌فایده + سردرگمی کاربر). اکنون فقط
     * ردیف‌های جوان‌تر از $maxAgeHours دوباره صف می‌شوند؛ بقیه برای بازبینی در
     * پنل باقی می‌مانند (cleanup دوره‌ای حذفشان می‌کند).
     */
    public function retryAllFailed(int $maxAgeHours = 48): int
    {
        return (int)$this->db->execute(
            "UPDATE email_queue
             SET status = 'pending', last_error = NULL, updated_at = NOW()
             WHERE status = 'failed'
               AND updated_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)",
            [$maxAgeHours]
        );
    }

    /**
     * بازیابی file fallback ها (Findings #10 & #11 Fix)
     */
    public function recoverFileFallbacks(): int
    {
        $dir = $this->paths->storage('email_fallback');
        if (!is_dir($dir)) return 0;

        $quarantineDir = $dir . '/quarantine';
        if (!is_dir($quarantineDir)) {
            @mkdir($quarantineDir, 0700, true);
        }
        @chmod($quarantineDir, 0700);

        $count = 0;
        $maxAge = 86400 * 3; // 3 days max age for recovery attempts

        foreach ((glob("{$dir}/*.json") ?: []) as $file) {
            try {
                $raw = file_get_contents($file);
                $data = is_string($raw) ? json_decode($raw, true) : null;

                if (!is_array($data) || filemtime($file) < (time() - $maxAge)) {
                    // Corrupted or expired fallback file -> move to Quarantine
                    @rename($file, $quarantineDir . '/' . basename($file));
                    continue;
                }

                if ($this->saveToDatabase($data)) {
                    @unlink($file);
                    $count++;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('email.store.file_recovery_failed', ['file' => $file, 'error' => $e->getMessage()]);
                @rename($file, $quarantineDir . '/' . basename($file));
            }
        }
        return $count;
    }

    // ─── Private helpers ────────────────────────────────────────

    private function generateEmailId(): string
    {
        return uniqid('email_', true);
    }

    /**
     * FIX-C1 (2026-09): resolve ردیف DB برای هر دو نوع id (عددیِ cron و یونیکِ job).
     * ترتیب: عدد مستقیم → db_id داخل meta یونیک → کلید dbmap.
     */
    private function resolveDbId(string $emailId): ?int
    {
        if (ctype_digit($emailId) && $emailId !== '') {
            return (int)$emailId;
        }
        if ($this->redisClient === null) {
            return null;
        }
        try {
            $meta = $this->redis()->get($this->metaPrefix . $emailId);
            if (is_string($meta) && $meta !== '') {
                $data = json_decode($meta, true);
                if (is_array($data) && isset($data['db_id']) && (is_int($data['db_id']) || ctype_digit((string)$data['db_id']))) {
                    return (int)$data['db_id'];
                }
            }
            $mapped = $this->redis()->get($this->dbmapPrefix . $emailId);
            if (is_string($mapped) && ctype_digit($mapped)) {
                return (int)$mapped;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('email.store.dbmap_resolve_failed', ['error' => $e->getMessage()]);
        }
        return null;
    }

    private function updateStatus(string $emailId, string $status): void
    {
        // FIX-C1 (2026-09): id یونیک نیز به ردیف DB خودش resolve و بسته می‌شود —
        // پیش‌تر فقط id عددی UPDATE می‌شد و ردیف pending می‌ماند (ارسال مضاعف کرون).
        $numericId = $this->resolveDbId($emailId);
        if ($numericId !== null && $numericId > 0) {
            $this->db->execute(
                "UPDATE email_queue SET status = ?, updated_at = NOW() WHERE id = ?",
                [$status, $numericId]
            );
        }
    }

    /**
     * 🛡️ FIX-T29-06 (دور ۷ — ماسک توکن در body ذخیره‌شده):
     * بدنهٔ HTML ایمیل‌های reset/verification لینک توکن‌دار دارد؛ تا ۷ روز در
     * email_queue (متادیتای Redis + DB + فایل fallback) plaintext می‌ماند —
     * خواندن دیتابیس/فایل = خواندن توکن زنده. مقدار پارامتر توکن‌دار در URLهای
     * ذخیره‌شده به [REDACTED] ماسک می‌شود (فقط در *ذخیره*؛ نسخهٔ ارسالی به
     * کاربر دست‌نخورده از EmailService می‌آید چون mask پیش از saveToDatabase/
     * saveToFile روی payload اعمال می‌شود).
     *
     * پیاده‌سازی ایمن HTML: فقط داخل href/src اکشن قالب (action="…token=…")
     * و متن لینک <a>، مقدار پارامترهای حساس ماسک می‌شود؛ URLهای معمولی
     * (مثل ?source=register) دست‌نخورده می‌مانند.
     * @param string $body HTML خام ایمیل
     */
    private function maskTokenizedLinks(string $body): string
    {
        if ($body === '' || mb_strpos($body, 'token') === false && mb_strpos($body, 'code') === false) {
            return $body;
        }
        // پارامترهای حساس که مقدارشان ماسک می‌شود (کوچک/بزرگ مهم نیست)
        $sensitiveParams = 'token|reset_token|verification_token|verify_token|otp|code';
        $pattern = '/([?&](?:' . $sensitiveParams . ')=)[^&\'"\\s<>]+/i';
        return (string)preg_replace($pattern, '$1[REDACTED]', $body);
    }

    /** @param array<string, mixed> $payload */
    private function saveToDatabase(array $payload): bool|string
    {
        try {
            // 🛡️ FIX-V-01 (دور ۵ سند — یکدست‌سازی نوع اولویت): ستون email_queue.priority
            // از نوع INT است؛ نگاشت قبلی رشته‌ها فقط 'high'→10 و بقیه→0 بود — یعنی
            // 'normal' و 'low' هر دو 0 می‌شدند و تمایز گم می‌شد. اکنون نگاشت کاملِ
            // لایهٔ ذخیره‌سازی (enqueue خودش رشته را اعتبارسنجی کرده):
            // low→1، normal→5، high→10؛ مقدار عددیِ عبوری دست‌نخورده می‌ماند و
            // مقدار ناشناخته به 5 (normal) فرو می‌ریزد نه 0 (بدون اولویت).
            $rawPriority = $payload['priority'] ?? 'normal';
            $priorityVal = match (true) {
                is_int($rawPriority)   => $rawPriority,
                is_numeric($rawPriority) => (int)$rawPriority,
                $rawPriority === 'high'   => 10,
                $rawPriority === 'normal' => 5,
                $rawPriority === 'low'    => 1,
                default => 5,
            };

            // 🛡️ FIX-T29-06 (دور ۷ — ستون‌های شبح): user_id/template/variables اکنون
            // واقعاً درج می‌شوند (ماگریشن 2026_11_25_0001 ستون‌ها را افزود). پیش‌تر
            // فقط در Redis meta می‌ماندند: JOIN جست‌وجوی ادمین روی user_id همیشه تهی
            // بود و template/variables بعد از TTL هفت‌روزهٔ Redis گم می‌شدند.
            // variables JSON انکود می‌شود؛ template رشته است.
            // FIX-R36-W3 (F-A12-02): scheduled_at در DB هم ذخیره می‌شود — پیش‌تر ستون از
            // INSERT جا افتاد و مقدار پیش‌فرض NOW() می‌گرفت؛ نتیجه: ایمیل زمان‌بندی‌شده
            // بلافاصله واجد ارسال می‌شد (getPending) و گارد cleanup بی‌اثر بود.
            $stmt = $this->db->prepare(
                "INSERT INTO email_queue
                    (to_email, user_id, template, variables, subject, body, priority, status, attempts, created_at, updated_at, scheduled_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 0, NOW(), NOW(), FROM_UNIXTIME(?))"
            );
            $rawScheduledAt = $payload['scheduled_at'] ?? time();
            $rawUserId = $payload['user_id'] ?? null;
            $rawVariables = $payload['variables'] ?? null;
            $stmt->execute([
                $payload['to'] ?? '',
                (is_int($rawUserId) || (is_string($rawUserId) && ctype_digit((string)$rawUserId))) ? (int)$rawUserId : null,
                is_string($payload['template'] ?? null) ? mb_substr($payload['template'], 0, 191) : null,
                is_array($rawVariables) ? json_encode($rawVariables) : null,
                $payload['subject'] ?? '',
                // 🛡️ FIX-T29-06: نسخهٔ ذخیره‌شدهٔ body با توکن ماسک‌شده
                $this->maskTokenizedLinks(is_string($payload['body'] ?? null) ? $payload['body'] : ''),
                $priorityVal,
                is_numeric($rawScheduledAt) ? (int)$rawScheduledAt : time(),
            ]);
            return (string)$this->db->lastInsertId();
        } catch (\Throwable $e) {
            $this->logger->error('email.store.db_save_failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'email_delivery.saveToDatabase']);
            return false;
        }
    }

    /** @param array<string, mixed> $payload */
    private function saveToFile(array $payload): string|false
    {
        try {
            $dir = $this->paths->storage('email_fallback');
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            @chmod($dir, 0700);

            // Redact raw sensitive tokens from variables
            $sensitiveKeys = ['token', 'verification_token', 'reset_token', 'password', 'code', 'otp', 'secret', 'api_key'];
            if (isset($payload['variables']) && is_array($payload['variables'])) {
                foreach ($payload['variables'] as $k => $v) {
                    if (is_string($k) && in_array(strtolower($k), $sensitiveKeys, true)) {
                        $payload['variables'][$k] = '[REDACTED]';
                    }
                }
            }

            // 🛡️ FIX-T29-06: در مسیر فایل fallback هم مقدار پارامتر توکن در body ماسک شود
            if (isset($payload['body']) && is_string($payload['body'])) {
                $payload['body'] = $this->maskTokenizedLinks($payload['body']);
            }

            $emailId = $payload['id'] ?? null;
            if (!is_string($emailId) || $emailId === '') {
                throw new \UnexpectedValueException('Email fallback payload is missing its string ID.');
            }
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $file = $dir . DIRECTORY_SEPARATOR . $emailId . '.json';
            $tempFile = tempnam($dir, 'tmp_ef_');
            if ($tempFile !== false) {
                file_put_contents($tempFile, $encodedPayload);
                chmod($tempFile, 0600);
                rename($tempFile, $file);
                chmod($file, 0600);
            } else {
                file_put_contents($file, $encodedPayload);
                chmod($file, 0600);
            }
            return $emailId;
        } catch (\Throwable $e) {
            $this->logger->error('email.store.file_save_failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'email_delivery.saveToFile']);
            return false;
        }
    }
}
