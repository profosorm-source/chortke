<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;

class AuditTrail extends Model
{
    protected static string $table = 'audit_trail';

    public const SYSTEM_ACTOR_ID = 0; // 🚀 M-07: ID for system/cron actions

    /** @param array<string, mixed> $data */
    public function createEntry(array $data): mixed
    {
        // 🚀 M-07 Fix: Ensure attribution for system actions
        if (!isset($data['actor_id']) && !isset($data['user_id'])) {
            $data['actor_id'] = self::SYSTEM_ACTOR_ID;
        }

        // 🛡️ FIX-S31-04: قفل رکوردی FOR UPDATE روی آخرین ردیف حذف شد. این قفل
        // وقتی createEntry داخل تراکنش تجاری (واریز/برداشت/…) فراخوانی می‌شد تا
        // پایان همان تراکنش نگه داشته می‌شد و همهٔ تراکنش‌های مالیِ ممیزی‌دار را
        // پشت هم صف می‌کرد (serial isolation مصنوعی). شاخه‌شدن زنجیره تحت
        // هم‌زمانی از قبل هم ممکن بود (روی جدول خالی قفلی وجود ندارد) — حالا
        // verifyChainIntegrity شاخه را دقیق گزارش می‌کند (chain_fork) به‌جای
        // ادعای صحت. ترتیب زنجیره = ترتیب id است.
        //
        // 🛡️ FIX-S31-03: request_id حالا ذخیره می‌شود (ستون از مایگریشن
        // 2026_06_14_0017 موجود بود ولی نویسنده قدیمی آن را در INSERT نمی‌گذاشت)
        // تا هش رکورد از روی دادهٔ ذخیره‌شده قابل بازمحاسبه باشد. ساخت payload
        // در buildChainPayload() واحد است — هم تولید هش هم راستی‌آزمایی از همان
        // قالب می‌خوانند (هم‌تراز با درس REV1 boost_ttl: یک منبع، نه دو کپی).
        try {
            $prevEntry = $this->db->fetch("SELECT hash FROM `" . static::$table . "` ORDER BY id DESC LIMIT 1");
            $prevHash = ($prevEntry !== null && is_string($prevEntry->hash) && $prevEntry->hash !== '')
                ? $prevEntry->hash
                : str_repeat('0', 64);

            $cleanData = [
                'request_id' => (($data['request_id'] ?? null) !== null && ($data['request_id'] ?? '') !== '')
                    ? mb_substr(str_value($data['request_id']), 0, 64)
                    : null,
                'user_id' => ($data['user_id'] ?? null) !== null ? int_value($data['user_id']) : null,
                'actor_id' => ($data['actor_id'] ?? null) !== null ? int_value($data['actor_id']) : self::SYSTEM_ACTOR_ID,
                'event' => mb_substr(str_value($data['event'] ?? ''), 0, 255),
                'context' => is_string($data['context'] ?? null) ? $data['context'] : json_encode($data['context'] ?? '{}', JSON_UNESCAPED_UNICODE),
                'ip_address' => $data['ip_address'] ?? (function_exists('get_client_ip') ? get_client_ip() : '127.0.0.1'),
                'user_agent' => $data['user_agent'] ?? get_user_agent(),
                'created_at' => $data['created_at'] ?? date('Y-m-d H:i:s'),
            ];

            $payload = self::buildChainPayload($cleanData);

            $cleanData['prev_hash'] = $prevHash;
            $cleanData['hash'] = hash('sha256', $prevHash . '|' . $payload);

            // 🛡️ FIX-CH41-EVIDENCE (گزارش ۸-۴۰): createEntry «متد اختصاصیِ» نوشتار
            // ممیزی است، اما filterFillable با سیاست deny-by-default مدلِ بدون
            // $fillable را به آرایهٔ خالی تقلیل می‌داد ⇒ «Insert data is empty» و
            // کل دفتر حسابرسی (audit_trail) خاموش می‌شد (شاهد زنده: صفر ردیف در
            // نصب زنده). narrow-scope unguarded فقط حول همین INSERT؛ پنجرهٔ عمومی
            // مدل دست‌نخورده می‌ماند.
            // INSERT تکی اتمیک است؛ بدون beginTransaction صریح تا داخل تراکنش
            // بیرونی (اگر هست) شرکت کند و با آن commit/rollback شود.
            return static::unguarded(fn () => $this->create($cleanData));
        } catch (\Throwable $e) {
            // audit ثبت نشد — استثنا به فراخوان برمی‌گردد (شنونده آن را به Sentry
            // می‌برد)؛ سکوت اینجا یعنی گم‌شدن بی‌ردپای رویداد حسابرسی.
            throw $e;
        }
    }

    /**
     * منبع واحد ساخت payload زنجیره — هم createEntry (تولید هش) هم
     * verifyChainIntegrity (بازمحاسبه) از همین قالب استفاده می‌کنند.
     * ترتیب کلیدها و فلگ‌ها نباید تغییر کند (فورمت امضای زنجیره است).
     *
     * @param array<string, mixed> $f
     */
    private static function buildChainPayload(array $f): string
    {
        return (string)json_encode([
            'request_id' => $f['request_id'] !== null ? str_value($f['request_id']) : null,
            'event' => str_value($f['event'] ?? ''),
            'user_id' => $f['user_id'] !== null ? int_value($f['user_id']) : null,
            'actor_id' => $f['actor_id'] !== null ? int_value($f['actor_id']) : null,
            'context' => str_value($f['context'] ?? '{}'),
            'ip_address' => $f['ip_address'] !== null ? str_value($f['ip_address']) : null,
            'user_agent' => $f['user_agent'] !== null ? str_value($f['user_agent']) : null,
            'created_at' => str_value($f['created_at'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Verification Tool for Audit Chain Integrity (Finding #13 Fix)
     *
     * 🛡️ FIX-S31-03 (سه اشکال هم‌زمان برطرف شد):
     *   ۱) هش هر ردیف از روی محتوای ذخیره‌شده (شامل request_id) بازمحاسبه و
     *      مقایسه می‌شود — دست‌کاری event/context/user_id بدون دست‌زدن به hash
     *      دیگر نامرئی نیست (content_mismatch).
     *   ۲) بررسی پیش‌فرض از «جدیدترین» ردیف‌ها شروع می‌شود (ردیف‌های تازه —
     *      همان‌هایی که محتمل‌ترین هدف دست‌کاری‌اند — قبلاً هرگز چک نمی‌شدند).
     *      با limit=0 کل زنجیره بررسی می‌شود.
     *   ۳) شاخه‌شدن گزارش مشخص دارد (chain_fork: دو ردیف با prev_hash یکسان) و
     *      پنجره‌ای که از میانهٔ زنجیره شروع می‌شود (مثلاً پس از آرشیو، وقتی
     *      ردیف‌های قدیمی‌تر حذف شده‌اند) «ادامهٔ زنجیره» تلقی می‌شود نه خطای
     *      دائمی prev_hash_mismatch — پیش‌تر پس از اولین آرشیو، تأیید همیشه
     *      شکست می‌خورد و بی‌ارزش شده بود.
     *
     * @param int $limit تعداد ردیف (۰ = همه)
     * @param bool $newestFirst پیش‌فرض: جدیدترین‌ها بررسی شوند
     * @return array<string, mixed>
     */
    public function verifyChainIntegrity(int $limit = 1000, bool $newestFirst = true): array
    {
        $order = $newestFirst ? 'DESC' : 'ASC';
        $limitSql = $limit > 0 ? ' LIMIT ' . (int)$limit : '';
        $rows = $this->db->fetchAll(
            "SELECT id, request_id, user_id, actor_id, event, context, ip_address, user_agent, created_at, prev_hash, hash
             FROM `" . static::$table . "`
             ORDER BY id " . $order . $limitSql
        ) ?: [];

        if ($newestFirst) {
            $rows = array_reverse($rows); // پیمایش صعودی برای منطق زنجیره
        }

        // آیا پنجره از خودِ زنجیره شروع می‌شود؟ (min id جدول = اولین ردیف پنجره)
        $minId = (int)($this->db->fetchColumn("SELECT MIN(id) FROM `" . static::$table . "`" ) ?: 0);
        $firstRowId = count($rows) > 0 ? (int)($rows[0]->id ?? 0) : 0;
        $startedMidway = ($minId > 0 && $firstRowId > $minId);

        $errors = [];
        $warnings = [];
        $unverifiable = 0;
        $prevHash = str_repeat('0', 64);
        $seenHashes = [];

        // 🛡️ FIX-S31-REVIEW-N3: اسکنِ کاملِ زنجیره (firstRowId == minId) پس از آرشیو:
        // ردیفِ اولِ جدول به‌درستی به «آخرین ردیف آرشیوشده» اشاره می‌کند (prev_hash
        // غیرصفرِ ۶۴hex)، نه به جنسیسِ صفر — تشخیصِ قبلی فقط حالت پنجره‌ای
        // (startedMidway) را می‌شناخت و کرونِ روزانهٔ verifyChainIntegrity(0) بعد
        // از اولین آرشیو برای همیشه prev_hash_mismatch کاذب گزارش می‌کرد و
        // ارزشِ راستی‌آزمایی را صفر می‌کرد. حالا این حالت «ادامهٔ زنجیره پس از
        // آرشیو» + هشدارِ اطلاعاتی است (تمایزِ آرشیو/حذفِ مستقیم را فایل‌های
        // آرشیو رمزشدهٔ سرویس Archive تأمین می‌کنند — بازمحاسبهٔ محتوا و
        // chain_fork همچنان برای کل جدول فعال‌اند).
        $startedAfterArchive = false;
        if (!$startedMidway && count($rows) > 0) {
            $firstPrev = str_value($rows[0]->prev_hash ?? '');
            if ($firstPrev !== ''
                && $firstPrev !== str_repeat('0', 64)
                && preg_match('/^[0-9a-f]{64}$/i', $firstPrev) === 1) {
                $startedAfterArchive = true;
                $warnings[] = [
                    'type' => 'chain_started_after_archive',
                    'id' => $rows[0]->id,
                    'prev_hash' => $firstPrev,
                ];
            }
        }

        foreach ($rows as $i => $row) {
            if (empty($row->hash)) {
                $errors[] = [
                    'id' => $row->id,
                    'type' => 'missing_hash',
                    'event' => $row->event ?? '',
                ];
                continue;
            }

            // نقطهٔ شروع میانهٔ زنجیره: prev_hash ردیف اولِ پنجره مرجع است نه صفر
            if ($i === 0 && ($startedMidway || $startedAfterArchive)) {
                $prevHash = str_value($row->prev_hash ?? '') ?: $row->hash; // ادامهٔ زنجیره پس از آرشیو
            }

            if (!empty($row->prev_hash) && $row->prev_hash !== $prevHash) {
                $errors[] = [
                    'id' => $row->id,
                    'type' => 'prev_hash_mismatch',
                    'expected' => $prevHash,
                    'actual' => $row->prev_hash,
                ];
            }

            // شاخه: دو ردیف به یک hash قبلی زده‌اند (هم‌زمانی بدون قفل — S31-04)
            if (!empty($row->prev_hash)) {
                $seenHashes[$row->prev_hash][] = (int)$row->id;
            }

            // بازمحاسبهٔ هش محتوا — FIX-S31-03
            $recomputed = hash('sha256', str_value($row->prev_hash ?? '') . '|' . self::buildChainPayload([
                'request_id' => $row->request_id ?? null,
                'event' => $row->event ?? '',
                'user_id' => $row->user_id ?? null,
                'actor_id' => $row->actor_id ?? null,
                'context' => $row->context ?? '{}',
                'ip_address' => $row->ip_address ?? null,
                'user_agent' => $row->user_agent ?? null,
                'created_at' => $row->created_at ?? '',
            ]));
            if ($recomputed !== $row->hash) {
                if (($row->request_id ?? null) === null) {
                    // ردیف‌های نوشته‌شده پیش از FIX-S31-03: request_id در payload
                    // هز وقت هست ولی در ستون ذخیره نمی‌شد ⇒ بازمحاسبه ممکن نیست.
                    $unverifiable++;
                    $warnings[] = ['id' => $row->id, 'type' => 'content_unverifiable_legacy'];
                } else {
                    $errors[] = [
                        'id' => $row->id,
                        'type' => 'content_mismatch',
                        'stored_hash' => $row->hash,
                        'recomputed' => $recomputed,
                    ];
                }
            }

            $prevHash = $row->hash;
        }

        // گزارش شاخه‌ها (بیش از یک ردیف با prev_hash یکسان)
        foreach ($seenHashes as $phash => $ids) {
            if (is_array($ids) && count($ids) > 1) {
                $errors[] = [
                    'type' => 'chain_fork',
                    'prev_hash' => $phash,
                    'ids' => $ids,
                ];
            }
        }

        return [
            'success' => empty($errors),
            'checked_count' => count($rows),
            // 🛡️ FIX-R31R2 (پایین): ردیف‌های خطای missing_hash از «تأییدشده»
            // کم شدند — قبلاً checked - unverifiable_legacy شامل ردیف‌های بدون هش
            // (خطای missing_hash) هم می‌شد ⇒ شاخص شماره‌ایِ بزرگ‌تر از واقعیت.
            // 🛡️ FIX-S31RR2-C: content_mismatch (دستکاریِ آشکارشده) هم از
            // «تأییدشده» کم شد — قبلاً ردیفِ دستکاری‌شده هنوز «محتوای تأییدشده»
            // شمرده می‌شد و شاخص در نقضِ دستکاری خوش‌بین باقی می‌ماند.
            'verified_content_count' => count($rows) - $unverifiable - count(array_filter(
                $errors,
                static fn (array $e): bool => in_array(($e['type'] ?? ''), ['missing_hash', 'content_mismatch'], true)
            )),
            'unverifiable_legacy_count' => $unverifiable,
            'started_midway' => $startedMidway,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /** @return list<\stdClass> */
    public function getForUser(int $userId, int $limit = 50): array
    {
        // 🚀 L-04 Fix: Max cap for limit
        $limit = min($limit, 500);
        // 🛡️ FIX-R31R2 (NEW-9): tie-breaker با id — الگوی S31-41 در
        // searchAuditRecords/getAllPaginated اعمال شده بود ولی اینجا جا مانده
        // بود: ردیف‌های هم‌ثانیه ترتیب ناپایدار می‌گرفتند (صفحه‌بندی پرش/تکرار).
        return $this->db->fetchAll(
            "SELECT * FROM `" . static::$table . "`
             WHERE user_id = ?
             ORDER BY created_at DESC, id DESC
             LIMIT ?",
            [$userId, $limit]
        ) ?: [];
    }

    /** @return array{rows: list<\stdClass>, total: int, page: int, totalPages: int} */
    public function getAll(
        int $page = 1,
        int $perPage = 50,
        ?string $event = null,
        ?int $userId = null,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        // 🚀 L-04 Fix: Max cap for perPage
        $perPage = min(max(1, $perPage), 100);
        $params = [];
        $where = $this->buildAuditFilters($event, $userId, $search, $dateFrom, $dateTo, $params);

        $offset = \max(0, ($page - 1) * $perPage);

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*)
             FROM `" . static::$table . "` at
             LEFT JOIN users u ON u.id = at.user_id
             {$where}",
            $params
        );

        $sql = "SELECT at.*,
                       u.full_name AS user_name, u.email AS user_email,
                       a.full_name AS actor_name, a.email AS actor_email
                FROM `" . static::$table . "` at
                LEFT JOIN users u ON u.id = at.user_id
                LEFT JOIN users a ON a.id = at.actor_id
                {$where}
                ORDER BY at.created_at DESC, at.id DESC
                LIMIT :limit OFFSET :offset";

        // M17: Use named parameters consistently to avoid mixing with positional
        $namedParams = $params;
        $namedParams['limit'] = $perPage;
        $namedParams['offset'] = $offset;

        $stmt = $this->db->prepare($sql);
        $stmt->execute($namedParams);
        $rows = $stmt->fetchAll(\PDO::FETCH_OBJ) ?: [];

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'totalPages' => (int)ceil($total / max($perPage, 1)),
        ];
    }

    /** @return list<\stdClass> */
    public function getEventTypes(): array
    {
        return $this->db->fetchAll(
            "SELECT event, COUNT(*) AS total
             FROM `" . static::$table . "`
             GROUP BY event
             ORDER BY total DESC, event ASC"
        ) ?: [];
    }

    /** @return array<string, mixed> */
    public function getStats(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $params = [];
        $where = 'WHERE 1=1';

        if (!empty($dateFrom)) {
            $where .= ' AND at.created_at >= ?';
            $params[] = $dateFrom . ' 00:00:00';
        }

        if (!empty($dateTo)) {
            $where .= ' AND at.created_at <= ?';
            $params[] = $dateTo . ' 23:59:59';
        }

        $total = $this->fetchCount("SELECT COUNT(*) FROM `" . static::$table . "` at {$where}", $params);

        $uniqueUsers = $this->fetchCount(
            "SELECT COUNT(DISTINCT at.user_id)
             FROM `" . static::$table . "` at
             {$where} AND at.user_id IS NOT NULL",
            $params
        );

        $uniqueActors = $this->fetchCount(
            "SELECT COUNT(DISTINCT at.actor_id)
             FROM `" . static::$table . "` at
             {$where} AND at.actor_id IS NOT NULL",
            $params
        );

        $today = $this->fetchCount(
            "SELECT COUNT(*)
             FROM `" . static::$table . "` at
             {$where} AND at.created_at >= CURDATE() AND at.created_at < CURDATE() + INTERVAL 1 DAY",
            $params
        );

        return [
            'total' => $total,
            'unique_users' => $uniqueUsers,
            'unique_actors' => $uniqueActors,
            'today' => $today,
        ];
    }

    /** @return list<\stdClass> */
    public function fetchBatchOlderThan(string $cutoff, int $lastId, int $chunkSize): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `" . static::$table . "`
             WHERE created_at < ? AND id > ?
             ORDER BY id ASC
             LIMIT ?",
            [$cutoff, $lastId, $chunkSize]
        ) ?: [];
    }

    public function deleteOlderThan(string $cutoff, int $limit = 5000, bool $bypassCompliance = false): int
    {
        // 🚀 BUG FIX [C-03]: Audit logs must be immutable. Physical deletion is prohibited.
        // جایگزینی با سیستم آرشیو به Cold Storage در آینده
        if (!$bypassCompliance) {
            throw new \RuntimeException("Physical deletion of audit logs is prohibited for security compliance. Use archival instead.");
        }

        $limit = (int)$limit;
        $stmt = $this->db->prepare("DELETE FROM `" . static::$table . "` WHERE created_at < ? LIMIT {$limit}");
        $stmt->execute([$cutoff]);
        return $stmt->rowCount();
    }

    public function cleanupOlderThan(int $days = 365, bool $bypassCompliance = false): int
    {
        // 🚀 BUG FIX [C-03]: Prevent automated cleanup via physical delete
        if (!$bypassCompliance) {
            throw new \RuntimeException("Automated physical cleanup is disabled. Use archival processes.");
        }

        $cutoff = date('Y-m-d H:i:s', (strtotime("-{$days} days") ?: time()));
        return $this->deleteOlderThan($cutoff, 500000, true);
    }

    /** @param array<string, mixed> $params */
    private function buildAuditFilters(
        ?string $event,
        ?int $userId,
        ?string $search,
        ?string $dateFrom,
        ?string $dateTo,
        array &$params
    ): string {
        $where = 'WHERE 1=1';

        if ($event !== null && $event !== '') {
            $where .= ' AND at.event = :event';
            $params['event'] = $event;
        }

        if ($userId !== null) {
            $where .= ' AND (at.user_id = :user_id OR at.actor_id = :actor_id)';
            $params['user_id'] = $userId;
            $params['actor_id'] = $userId;
        }

        if ($dateFrom !== null && $dateFrom !== '') {
            $where .= ' AND at.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== null && $dateTo !== '') {
            $where .= ' AND at.created_at <= :date_to';
            $params['date_to'] = $dateTo . ' 23:59:59';
        }

        if ($search !== null && $search !== '') {
            $searchTerm = \trim((string)$search);
            $escaped = \addcslashes($searchTerm, '%_\\');
            $like = "%{$escaped}%";
            $where .= ' AND (at.event LIKE :search_event OR at.context LIKE :search_context OR u.email LIKE :search_email)';
            $params['search_event'] = $like;
            $params['search_context'] = $like;
            $params['search_email'] = $like;
        }

        return $where;
    }

    /** @param list<string> $params */
    private function fetchCount(string $sql, array $params = []): int
    {
        return (int)$this->db->fetchColumn($sql, $params);
    }

    /**
     * 🛡️ Audit Fix: ادغام شده از AuditEvent (که حذف شد)
     */
    /** @return array<string, mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->query(
            "SELECT at.*, u.full_name as user_name, u.email as user_email,
                    a.full_name as actor_name, a.email as actor_email
             FROM audit_trail at
             LEFT JOIN users u ON at.user_id = u.id
             LEFT JOIN users a ON at.actor_id = a.id
             WHERE at.id = ?",
            [$id]
        );

        return $this->fetchAssoc($stmt) ?: null;
    }

    /**
     * 🛡️ Audit Fix: ادغام شده از AuditEvent
     */
    /** @return list<\stdClass> */
    public function findAllPaginated(
        int $limit,
        int $offset,
        ?string $event = null,
        ?int $userId = null,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): array {
        // 🛡️ FIX-S31-41: سقف limit/offset (مثل getAll) + فیلتر event (هم‌ترازی
        // رفتار با getAll — پیش‌تر فقط getAll فیلتر event را می‌گرفت)
        $limit = min(max(1, $limit), 100);
        $offset = max(0, $offset);
        $where = 'WHERE 1=1';
        $params = [];

        if ($event) {
            $where .= ' AND at.event = :event';
            $params['event'] = $event;
        }

        if ($userId) {
            $where .= ' AND (at.user_id = :user_id OR at.actor_id = :actor_id)';
            $params['user_id'] = $userId;
            $params['actor_id'] = $userId;
        }

        if ($search) {
            $escaped = \addcslashes($search, '%_\\');
            $like = "%{$escaped}%";
            $where .= ' AND (at.event LIKE :search_event OR at.context LIKE :search_context OR u.email LIKE :search_email)';
            $params['search_event'] = $like;
            $params['search_context'] = $like;
            $params['search_email'] = $like;
        }

        // 🛡️ FIX-S31-41: بازهٔ نیمه‌باز sargable (نه DATE(created_at)) +
        // tie-breaker id برای صفحه‌بندی پایدار (ORDER BY فقط روی created_at
        // در ردیف‌های هم‌زمان، تکرار/جاافتادن بین صفحات می‌سازد)
        if ($dateFrom) {
            $where .= ' AND at.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo) {
            $nextDay = date('Y-m-d', (strtotime("{$dateTo} +1 day") ?: time()));
            $where .= ' AND at.created_at < :date_to';
            $params['date_to'] = $nextDay . ' 00:00:00';
        }

        $sql = "SELECT at.*, u.full_name as user_name, u.email as user_email
                FROM audit_trail at
                LEFT JOIN users u ON at.user_id = u.id
                {$where}
                ORDER BY at.created_at DESC, at.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ((array)$params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    /**
     * 🛡️ Audit Fix: ادغام شده از AuditEvent
     */
    public function countAll(
        ?string $event = null,
        ?int $userId = null,
        ?string $search = null,
        ?string $dateFrom = null,
        ?string $dateTo = null
    ): int {
        $where = 'WHERE 1=1';
        $params = [];

        if ($event) {
            $where .= ' AND at.event = :event';
            $params['event'] = $event;
        }

        if ($userId) {
            $where .= ' AND (at.user_id = :user_id OR at.actor_id = :actor_id)';
            $params['user_id'] = $userId;
            $params['actor_id'] = $userId;
        }

        if ($search) {
            $escaped = \addcslashes($search, '%_\\');
            $like = "%{$escaped}%";
            $where .= ' AND (at.context LIKE :search_context OR u.email LIKE :search_email)';
            $params['search_context'] = $like;
            $params['search_email'] = $like;
        }

        // 🛡️ FIX-S31-41: بازهٔ نیمه‌باز sargable — هم‌قالب findAllPaginated
        if ($dateFrom) {
            $where .= ' AND at.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo) {
            $nextDay = date('Y-m-d', (strtotime("{$dateTo} +1 day") ?: time()));
            $where .= ' AND at.created_at < :date_to';
            $params['date_to'] = $nextDay . ' 00:00:00';
        }

        $sql = "SELECT COUNT(*) as count 
                FROM audit_trail at
                LEFT JOIN users u ON at.user_id = u.id
                {$where}";

        $stmt = $this->db->prepare($sql);
        foreach ((array)$params as $key => $value) {
            $stmt->bindValue(':' . $key, $value);
        }
        $stmt->execute();
        $row = $this->fetchAssoc($stmt);

        return int_value($row['count'] ?? 0);
    }

    public function update(int $id, array $data): bool
    {
        throw new \RuntimeException("Audit logs are strictly immutable and cannot be updated.");
    }

    public function delete(int $id): bool
    {
        throw new \RuntimeException("Physical deletion of audit logs is prohibited for compliance.");
    }
}

