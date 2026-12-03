<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database;
use Core\Redis;
use App\Contracts\LoggerInterface;

/**
 * MigrationService
 * مدیر ارکستراسیون ورژن‌های دیتابیس (Schema Migrations)
 */
class MigrationService
{
    /**
     * FIX-OP2 (یافتهٔ نوبت تست مرورگری): کلید قفل migration قبلاً بدون namespace
     * («schema_migration_lock») در Redis نوشته می‌شد؛ در استقرار چنداپلیکیشنی روی
     * یک Redis، با کلیدهای هم‌نام اپ‌های دیگر تصادم می‌کرد. اکنون هم‌راستا با
     * پیشوند استاندارد Cache اپ («chortke:») نام‌گذاری می‌شود. نام advisory lock
     * سمت DB هم به‌همان دلیل یکدست می‌شود (اقتصاد نام، درون یک run ساخته/آزاد می‌شود).
     */
    private const REDIS_LOCK_KEY = 'chortke:migration:lock';
    private const DB_LOCK_NAME = 'chortke_schema_migration_lock';

    /**
     * 🛡️ FIX-MIG-SEQ (رفع خطای از-قبل؛ حوزهٔ migration):
     * هشت مایگریشن با شمارهٔ توالیِ تکراری (۷ پیشوندِ دوگانه: هر run با هشدار
     * database.migration.duplicate_sequence_prefixes آلوده می‌شد و بازبینی/
     * rollback دستی را مبهم می‌کرد) به شمارهٔ یکتا منتقل شدند — محتوای فایل‌ها
     * دست‌نخورده (checksum بدون تغییر) و ترتیب اجرا حفظ شد؛ تنها دو جابه‌جاییِ
     * مستند و بی‌خطر (فایل‌های مستقل و idempotent) پذیرفته شد:
     *   purge_legacy_api_tokens (پاک‌سازی دادهٔ api_tokens؛ بعد از wave1/wave2)
     *   camera_option_c_trust_chain (DDL مستقل؛ بعد از settings_seed)
     * این نگاشت به runner می‌گوید: اگر ردیفِ اجراشدهٔ DB زیر «نام قدیمی» ثبت
     * شده، ردیف bookkeeping به نام جدید منتقل شود (بدون اجرای مجدد). برای
     * نصب تازه، فایل از ابتدا با نام جدید اجرا و ثبت می‌شود.
     *
     * @var array<string, string>  old filename => new filename
     */
    protected const MIGRATION_FILE_RENAMES = [
        '2026_07_26_0001_fraud_reports_wire.sql'                     => '2026_07_26_0002_fraud_reports_wire.sql',
        '2026_07_26_0002_s2s_hook_events.sql'                         => '2026_07_26_0003_s2s_hook_events.sql',
        '2026_07_26_0002_user_typing_patterns.sql'                    => '2026_07_26_0004_user_typing_patterns.sql',
        '2026_08_15_0007_phase16_financial_uniqueness_invariants.sql' => '2026_08_15_0008_phase16_financial_uniqueness_invariants.sql',
        '2026_09_09_0001_mysql8_collation_compat.php'                 => '2026_09_09_0002_mysql8_collation_compat.php',
        '2026_09_17_0001_drop_dead_schema_items.php'                  => '2026_09_17_0002_drop_dead_schema_items.php',
        '2026_09_22_0001_purge_legacy_api_tokens.php'                 => '2026_09_22_0004_purge_legacy_api_tokens.php',
        '2026_10_22_0001_camera_option_c_trust_chain.sql'             => '2026_10_22_0003_camera_option_c_trust_chain.sql',
        // 📱 FIX-MOBILE-06 (۲۰۲۶-۱۱-۰۳): پیشوند 2026_11_01_0001 با
        // q4_content_url_hash_unique.php تکراری بود (تست
        // MigrationSequencePrefixUniquenessTest قرمزِ از-قبل). رفع با
        // renaming به 0003 — بدون تغییر semântics: seo_task_clicks فقط
        // ستون/جدول‌های سئو-کلیک را لمس می‌کند و به q4_seo_executions
        // (ایندکس یکتایی اسلات) وابستگی ندارد؛ ترتیب اجرای نسبی بی‌اثر است.
        '2026_11_01_0001_seo_task_clicks.sql'                         => '2026_11_01_0003_seo_task_clicks.sql',
    ];

    /**
     * 🔒 AUDIT-FIX (R2 checksum amendment registry): the four PHP migrations
     * below were modified by the reviewed security audit remediation (adding
     * assertDestructiveOperation() guard calls). The checksum verifier treats
     * any file change as tampering — which is correct for UNREVIEWED edits.
     * This registry records the exact reviewed old→new checksum transitions so
     * the verifier can auto-accept precisely those amendments (and update the
     * stored row) while still failing closed on any other change.
     *
     * @var array<string, array{from: string, to: string}>
     */
    protected const AMENDED_MIGRATIONS = [
        // T27-11: DROP TABLE score_events حذف و CREATE به IF NOT EXISTS تبدیل شد (جلوگیری از پاک‌شدن لجر در اجرای مجدد).
        '2026_06_10_0046_final_missing_tables.sql' => [
            'from' => 'f22eb72b42acc9a5e6e79b8b1bd9e62aefdf52635d2a665571ca86d6d1b952d3',
            'to'   => 'cf85c10c6234d353f1eef78400ea08d5ed601c06bc776ca492e66238cc25a61e',
        ],
        // T25-hotfix: فایل پس از اجرا ویرایش شده بود بدون ثبت amendment (ران‌کننده با
        // «checksum mismatch» متوقف می‌شد)؛ محتوای فعلی بازبینی و ثبت شد.
        '2026_06_08_0001_create_system_settings.php' => [
            'from' => '21a5795c208883b83351237684c684cc5989ccb3edbc787c34b8356907d99c7f',
            'to'   => 'f0299dd0c99787bd4d082db1000ea27811b923d811a7ac971f8b3094cc472745',
        ],
        '2026_06_16_0007_create_common_passwords_table.php' => [
            'from' => '218098d33df566ca9132c5eb70a96dcf2ec7895a9961edcc5a9f7c6a29ebc9bf',
            'to'   => 'e0d10b32fb09bb2ee7f0e22065fb499cfd1ffda59df7ee7d8107a6f0444a6917',
        ],
        '2026_09_17_0001_drop_dead_review_status_column.php' => [
            'from' => '9a53aa23f90a34834a63196f1c2ac49ad9612d6a781c2744cb002bc13fab8f1b',
            'to'   => '708cb89dfa6ce3b3c46c06abdee8d0e124b194ff47109eff51a3825562b0f986',
        ],
        '2026_09_17_0002_drop_dead_schema_items.php' => [
            'from' => '658c3b87f31f89aea49c091f19c9efc28980d579a4a25994c6dfaf1b451c1468',
            'to'   => '2732f636e9955ef8811621fc680657de29cc1928a964b73913f8a0af065d9940',
        ],
        '2026_09_22_0004_purge_legacy_api_tokens.php' => [
            'from' => '7f5c7a5cd40d2be806b6e5365c48eb0bc6b352a43ed9f752e7831ef305619980',
            'to'   => '7c5d9e0e512dd983543af216a8d6f3e79e838ee68bd9c33cb563878d65d398ac',
        ],
        // FIX-DB-13 (راند ۱۲): FK social_task_executions از social_ads (legacy) به
        // جدول canonical «ads» اصلاح شد تا توقفِ زنجیره بین این فایل و
        // 2026_08_15_0004 حالت ناسالم میانی نسازد.
        '2026_08_11_0002_optimize_indexes_and_foreign_keys.sql' => [
            'from' => '3809866ada75a01f50b906bbe0253d93d79062ec467ee299b0544fc8cc9646c9',
            'to'   => '144fd3c9103cb7d015973448ee11fbcff056ecc1a97319e6cc8d9c2f5d396807',
        ],
        // FIX-DB-14 (راند ۱۲): CREATE TABLE مردهٔ rate_limits (قرارداد دومِ
        // key/attempts/expires_at) که همیشه no-op بود، با بلوک مستندسازی جایگزین شد؛
        // کانونی = تعریف 2026_06_15_0006.
        '2026_06_16_0002_final_catch_all_tables.sql' => [
            'from' => 'e1d023ead5e29e47188584dfbcdb74f664c30a6cbe17efc63d38ee4c6d7cbd5b',
            'to'   => '08ab584cd146eb2c6166c4ffdb778145cb27e9df9a4842e8abc32c77ae9046bd',
        ],
        // FIX-CH04 (راند ۱۵ — گزارش بخش‌های ۸-۴۰): backfill نسخهٔ راند ۱۲ بدون
        // provenance بود — هر ردیف دقیقاً 1025.5000 (حتی موجودی مشروع حاصل سود)
        // به amount بازنویسی می‌شد. اکنون فقط ردیف‌های «پیش‌فرض بی‌منبع + سکوت
        // فعالیت» (بدون هیچ تراکنش investment سود/زیان/کارمزد/مالیات/برداشت)
        // اصلاح می‌شوند.
        '2026_10_03_0001_investments_current_balance_reconciliation.sql' => [
            'from' => '59c97e7efa7b9b537b5cc14216d331fe3927fcf3b329d055a8fdd80b0a8a5cbf',
            'to'   => 'a3e1a894bc311147524deae5e8f84b88b7348525d52449909afaa670194f38a3',
        ],
    ];

    /**
     * 🔒 AUDIT-FIX (rollout reliability): migrations that are FULLY undone by a
     * later migration in the same chain. When both files are pending in one run,
     * the earlier one is skipped (recorded with an explicit drift marker) so a
     * partially completed deployment can never get stuck with the transient
     * contradictory constraint. Entries must be complete inversions:
     * the superseding migration must undo everything the superseded one did
     * (and nothing in the superseded file may be load-bearing afterwards).
     *
     * @var array<string, array{superseded_by: string, reason: string}>
     */
    protected const SUPERSEDED_MIGRATIONS = [
        '2026_09_20_0007_add_unique_key_to_escrow_transactions.php' => [
            'superseded_by' => '2026_09_22_0002_audit_wave1_schema_convergence.php',
            'reason' => 'unconditional UNIQUE(order_id, order_type) contradicts the escrow lifecycle contract (terminal escrow must allow a new lifecycle) and is dropped again by the superseding migration',
        ],
    ];

    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?object
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) return $data;
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }



    private string $migrationsDir;


    private \Core\Redis $redis;
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \Core\Redis $redis,
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger
    ) {        $this->redis = $redis;
        $this->db = $db;
        $this->logger = $logger;

        
        $this->migrationsDir = realpath(__DIR__ . '/../../database/migrations') ?: (__DIR__ . '/../../database/migrations');
    }

    /**
     * @return array<string, mixed>
     */
    public function runMigrations(): array
    {
        // FIX-DB-10 (راند ۱۲): initializeSchemaTable پیش‌تر «قبل از» گرفتن قفل
        // اجرا می‌شد؛ probe→ALTER آن (schemaMigrationsHasColumn → ADD COLUMN) یک
        // TOCTOU واقعی بود: دو runner هم‌زمان هر دو «ستون نیست» را می‌دیدند و هر دو
        // ALTER می‌زدند؛ بازنده پیش از رسیدن به قفل migration با duplicate column
        // می‌مرد. bootstrap جدول اکنون بعد از تحصیل قفل (Redis یا DB advisory)
        // انجام می‌شود و ALTERهای آن هم duplicate-tolerant هستند تا هر رقابت
        // باقی‌مانده در پنجرهٔ probe→ALTER به‌عنوان «ستون هست» تفسیر شود.
        
        // 🛡️ Owner-verified Distributed Lock + Fail-Closed DB Advisory Lock Fallback (Findings #2 & #3)
        $lockToken = bin2hex(random_bytes(16));
        $lockAcquired = false;
        $usingDbLock = false;
        $lockRedis = null;
        $redis = $this->redis;

        if ($redis !== null && $redis->isAvailable()) {
            try {
                $client = $redis->getClient();
                $lock = $client instanceof \Redis
                    ? $client->set(self::REDIS_LOCK_KEY, $lockToken, ['nx', 'ex' => 300])
                    : false;
                if ($lock) {
                    $lockAcquired = true;
                    $lockRedis = $client;
                }
            } catch (\Throwable $e) {
                $redis = null;
            }
        }

        if (!$lockAcquired) {
            // F-A11-03 (companion guard): the DB advisory lock is a *fallback*,
            // not a second layer — a runner holding only the Redis lock never
            // takes GET_LOCK. Without this existence check a second runner that
            // lost the Redis SET NX race could walk straight into the free
            // advisory lock while the first runner is still executing.
            if ($redis !== null && $redis->isAvailable()) {
                try {
                    $probe = $redis->getClient();
                    if ($probe instanceof \Redis && $probe->exists(self::REDIS_LOCK_KEY)) {
                        // FIX-OP2 (تکمیل): علاوه بر message، reasons در errors هم می‌آید تا
                        // CLI runner (migrate.php) دلیل fail-closed را خالی چاپ نکند.
                        return ['success' => false,
                                'message' => 'Migration is already running (Redis migration lock is held by another runner).',
                                'errors'  => ['Migration is already running (Redis migration lock is held by another runner).']];
                    }
                } catch (\Throwable $e) {}
            }
            // Fail-closed DB Advisory Lock fallback using MariaDB GET_LOCK()
            try {
                $stmt = $this->db->query("SELECT GET_LOCK('" . self::DB_LOCK_NAME . "', 10) as lock_status");
                $res = $stmt->fetch(\PDO::FETCH_OBJ);
                if (is_object($res) && (int)($res->lock_status ?? 0) === 1) {
                    $lockAcquired = true;
                    $usingDbLock = true;
                }
            } catch (\Throwable $e) {}
        }

        if (!$lockAcquired) {
            return ['success' => false,
                    'message' => 'Migration is already running or could not acquire migration lock.',
                    'errors'  => ['Migration is already running or could not acquire migration lock.']];
        }

        // FIX-DB-10 (راند ۱۲): bootstrap جدول schema_migrations فقط پس از تحصیل قفل.
        $this->initializeSchemaTable();

        // 🛡️ F-A11-02/F-A24c-02: destructive-statement guard policy. Evaluated
        // once per run (same contract as before, just hoisted out of the loop):
        // active unless the operator opted in via ALLOW_DESTRUCTIVE_MIGRATIONS
        // or the run was explicitly started with --fresh/--force-fresh on a
        // non-production env.
        $appEnv = strtolower(str_value(config('app.env', 'local')));
        $allowDestructive = filter_var(getenv('ALLOW_DESTRUCTIVE_MIGRATIONS'), FILTER_VALIDATE_BOOLEAN);
        $isFreshFlag = in_array('--fresh', $_SERVER['argv'] ?? [], true) || in_array('--force-fresh', $_SERVER['argv'] ?? [], true);
        $destructiveGuardActive = ($appEnv === 'production' || !$isFreshFlag) && !$allowDestructive;

        try {
            $executedRows = $this->getExecutedMigrations();
            $executedMap = [];
            foreach ($executedRows as $row) {
                $executedMap[$row->migration] = [
                    'batch' => $row->batch,
                    'checksum' => $row->checksum ?? null,
                ];
            }
            $executedList = array_keys($executedMap);

            // Both SQL and PHP migrations are first-class migrations. PHP files
            // are used for seeders and schema helpers and must participate in the
            // same ordering, tracking and failure semantics as SQL migrations.
            $allFiles = array_merge(
                glob($this->migrationsDir . '/*.sql') ?: [],
                glob($this->migrationsDir . '/*.php') ?: []
            );
            natsort($allFiles);
            $allFiles = array_values($allFiles);

            // FIX-DB-18 (راند ۱۲): runner با نام کامل فایل track می‌کند، پس
            // prefix تکراری collision عملکردی ندارد؛ اما شش prefix نسخهٔ تکراری
            // در زنجیره، ترتیب دستی/بازبینی/rollback را مبهم می‌کند. هشدار صریح
            // در هر run تا نویسندهٔ migration بعدی فرمت را رعایت کند و ابهام
            // برای اپراتور مرئی بماند.
            $prefixGroups = [];
            foreach ($allFiles as $migFile) {
                if (preg_match('/^(2026_\d{2}_\d{2}_\d{4})_/', basename((string) $migFile), $pm) === 1) {
                    $prefixGroups[$pm[1]][] = basename((string) $migFile);
                }
            }
            $duplicatePrefixes = array_filter($prefixGroups, static fn (array $files): bool => count($files) > 1);
            if ($duplicatePrefixes !== []) {
                $this->logger->warning('database.migration.duplicate_sequence_prefixes', [
                    'prefixes' => array_keys($duplicatePrefixes),
                    'files' => $duplicatePrefixes,
                    'note' => 'tracking is unaffected (full-filename key) but duplicate version prefixes make manual review/rollback ambiguous — use unique sequence numbers for new migrations',
                ]);
            }

            $pending = [];
            foreach ($allFiles as $filePath) {
                $filename = basename($filePath);
                $checksum = hash_file('sha256', $filePath);

                if (in_array($filename, $executedList, true)) {
                    $storedChecksum = $executedMap[$filename]['checksum'];
                    if ($storedChecksum !== null && $storedChecksum !== '' && $storedChecksum !== $checksum) {
                        // 🔒 AUDIT-FIX (R2): allow ONLY the registered reviewed
                        // amendments (see AMENDED_MIGRATIONS). Anything else is
                        // still tampering and must abort the run.
                        $amendment = self::AMENDED_MIGRATIONS[$filename] ?? null;
                        if ($amendment !== null && $storedChecksum === $amendment['from'] && $checksum === $amendment['to']) {
                            $this->db->query(
                                "UPDATE schema_migrations SET checksum = ? WHERE migration = ?",
                                [$checksum, $filename]
                            );
                            $executedMap[$filename]['checksum'] = $checksum;
                            $this->logger->info('database.migration.checksum_amendment_accepted', [
                                'migration' => $filename,
                                'from' => $amendment['from'],
                                'to' => $amendment['to'],
                            ]);
                        } else {
                            throw new \RuntimeException("Migration checksum mismatch for '{$filename}'. Stored: {$storedChecksum}, Actual: {$checksum}. Migration file was tampered with after execution.");
                        }
                    }
                } else {
                    // 🛡️ FIX-MIG-SEQ: فایل rename شده و DB آن را زیر نام قدیمی اجرا
                    // کرده — ردیف bookkeeping به نام جدید منتقل می‌شود؛ هرگز اجرای
                    // مجدد نیست (checksum همین‌طور fail-closed روی همان قراردادِ
                    // AMENDED_MIGRATIONS باقی می‌ماند).
                    $oldName = array_search($filename, self::MIGRATION_FILE_RENAMES, true);
                    if ($oldName !== false && in_array($oldName, $executedList, true)) {
                        $storedChecksum = $executedMap[$oldName]['checksum'];
                        $amendment = self::AMENDED_MIGRATIONS[$filename] ?? null;
                        if ($storedChecksum !== null && $storedChecksum !== '' && $storedChecksum !== $checksum) {
                            if ($amendment !== null && $storedChecksum === $amendment['from'] && $checksum === $amendment['to']) {
                                $this->db->query(
                                    "UPDATE schema_migrations SET migration = ?, checksum = ? WHERE migration = ?",
                                    [$filename, $checksum, $oldName]
                                );
                            } else {
                                throw new \RuntimeException("Migration checksum mismatch for renamed '{$filename}' (recorded as '{$oldName}'). Stored: {$storedChecksum}, Actual: {$checksum}. Migration file was tampered with after execution.");
                            }
                        } else {
                            $this->db->query(
                                "UPDATE schema_migrations SET migration = ? WHERE migration = ?",
                                [$filename, $oldName]
                            );
                        }
                        $this->logger->info('database.migration.filename_transitioned', [
                            'from' => $oldName,
                            'to'   => $filename,
                        ]);
                        $executedMap[$filename] = $executedMap[$oldName];
                        $executedMap[$filename]['checksum'] = $checksum;
                        $executedList[] = $filename;
                    } else {
                        $pending[] = $filePath;
                    }
                }
            }

            if (empty($pending)) {
                return ['success' => true, 'executed' => 0, 'message' => 'Database schema is already up to date.'];
            }

            $batch = $this->getNextMigrationBatch();
            $executedCount = 0;
            $errors = [];
            $skippedStatementsTotal = 0;
            $drifted = [];

            // 🛡️ F-A11-03: due-checked heartbeat renewal used INSIDE the SQL
            // statement loop. The per-file renewal below cannot protect a single
            // migration file that legitimately runs longer than the lock TTL
            // (e.g. a big backfill ALTER); this closure renews the lock at most
            // once per 60s while statements execute. A lost lock aborts the run
            // fail-closed through the file-level catch.
            $lockLastHeartbeatAt = microtime(true);
            $lockHeartbeat = $lockRedis === null ? null : function (string $migration) use (&$lockLastHeartbeatAt, $lockRedis, $lockToken): void {
                $now = microtime(true);
                if (($now - $lockLastHeartbeatAt) < 60.0) {
                    return; // still inside the fresh-TTL window — nothing to do
                }
                $lockLastHeartbeatAt = $now;
                try {
                    $renewed = $lockRedis->eval(
                        'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("expire", KEYS[1], ARGV[2]) else return 0 end',
                        [self::REDIS_LOCK_KEY, $lockToken, '300'],
                        1
                    );
                } catch (\Throwable $renewEx) {
                    $renewed = false;
                }
                if (!$renewed) {
                    $this->logger->critical('database.migration.lock_heartbeat_failed', ['migration' => $migration]);
                    throw new \RuntimeException("Migration lock lost or renewal failed during '{$migration}' — aborted to prevent a parallel runner.");
                }
            };

            // 🔒 AUDIT-FIX (escrow-uniqueness rollout): a pending migration that is
            // FULLY superseded by another pending migration in the same run must not
            // execute. R2 of the static audit: 2026_09_20_0007 adds an unconditional
            // UNIQUE(order_id, order_type) that 2026_09_22_0002 drops again — if a
            // run halts between the two, the deployment is stuck with a constraint
            // that blocks new escrow lifecycles (one escrow per order, ever).
            // Skipping the superseded file (and recording it with an explicit drift
            // marker) keeps the checksum contract intact for already-applied DBs and
            // removes the transient contradictory state for fresh/upgrade runs.
            $pendingNames = array_map('basename', $pending);
            $supersededPending = [];
            foreach ($pending as $p) {
                $name = basename($p);
                $info = self::SUPERSEDED_MIGRATIONS[$name] ?? null;
                if ($info !== null && in_array($info['superseded_by'], $pendingNames, true)) {
                    $supersededPending[$name] = $info;
                }
            }

            foreach ($pending as $file) {
                $filename = basename($file);
                $checksum = hash_file('sha256', $file);
                $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                $useTx = false;
                $sql = '';

                if (isset($supersededPending[$filename])) {
                    $info = $supersededPending[$filename];
                    $driftNote = mb_substr('SUPERSEDED by ' . $info['superseded_by'] . ' — ' . $info['reason'], 0, 2000);
                    $this->db->query(
                        "INSERT INTO schema_migrations (migration, batch, checksum, skipped_statements, drift_note) VALUES (?, ?, ?, 1, ?)",
                        [$filename, $batch, $checksum, $driftNote]
                    );
                    $this->logger->warning('database.migration.superseded_skipped', [
                        'migration' => $filename,
                        'superseded_by' => $info['superseded_by'],
                        'reason' => $info['reason'],
                    ]);
                    $drifted[] = ['migration' => $filename, 'skipped_statements' => 1, 'drift_note' => $driftNote];
                    $skippedStatementsTotal++;
                    $executedCount++;
                    continue;
                }

                // 🛡️ F-A11-03: the Redis migration lock carries a fixed TTL. A
                // long batch used to outlive it and let a second runner acquire
                // the dead key. Renew the TTL on every iteration with a
                // token-checked Lua EXPIRE (never extends a foreign lock) and
                // fail closed if the lock was lost mid-run — running unguarded
                // is the worse outcome.
                if ($lockRedis !== null) {
                    try {
                        $renewed = $lockRedis->eval(
                            'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("expire", KEYS[1], ARGV[2]) else return 0 end',
                            [self::REDIS_LOCK_KEY, $lockToken, '300'],
                            1
                        );
                    } catch (\Throwable $renewEx) {
                        $renewed = false;
                    }
                    if (!$renewed) {
                        $this->logger->critical('database.migration.lock_heartbeat_failed', ['migration' => $filename]);
                        $errors[] = "Migration lock lost or renewal failed at '{$filename}' — aborted to prevent a parallel runner.";
                        break;
                    }
                    $lockLastHeartbeatAt = microtime(true);
                }

                // F-A11-02: per-file drift tracking for skipped destructive
                // statements; recorded explicitly on the schema_migrations row.
                $fileSkippedStatements = 0;
                $fileDriftNotes = [];

                if ($extension === 'sql') {
                    $sql = file_get_contents($file);
                    if ($sql === false) {
                        throw new \RuntimeException("Unable to read migration file: {$filename}");
                    }
                    $isDdl = (bool)preg_match('/\b(ALTER|CREATE|DROP|RENAME|TRUNCATE)\b/i', $sql);
                    $useTx = !$isDdl;
                }

                if ($useTx) {
                    $this->db->beginTransaction();
                }

                try {
                    if ($extension === 'php') {
                        // PHP migrations are intentionally executed in-process so
                        // they share the same configured database connection and
                        // migration lifecycle. Output is suppressed because a
                        // migration must not corrupt CLI/HTTP response streams.
                        ob_start();
                        try {
                            $migration = require $file;
                        } finally {
                            ob_end_clean();
                        }

                        // FIX-DB-11 (راند ۱۲): PHP migrations می‌توانند با اعلان صریح
                        // «public bool $useTransaction = true;» (هر سطح دسترسی) از
                        // تراکنش runner برخوردار شوند — برای migrationهای خالص-DML که
                        // نیمه‌اعمال‌شدن در آن‌ها یعنی خرابی داده. پیش‌فرض همان رفتار
                        // قبلی (بدون تراکنش) است تا هیچ migration موجودی عوض نشود؛
                        // commit/rollback مسیر عمومی همین فایل، این flag را مصرف
                        // می‌کند.
                        $declaredUseTx = false;
                        if (is_object($migration) && !($migration instanceof \Closure)) {
                            try {
                                $rp = new \ReflectionProperty($migration, 'useTransaction');
                                $rp->setAccessible(true);
                                $declaredUseTx = $rp->getValue($migration) === true;
                            } catch (\ReflectionException) {
                                // اعلانی نیست — رفتار پیش‌فرض (بدون تراکنش)
                            }
                        }
                        if ($declaredUseTx) {
                            $useTx = true;
                            $this->db->beginTransaction();
                        }

                        ob_start();
                        try {
                            if (is_object($migration) && method_exists($migration, 'up')) {
                                $migration->up($this->db);
                            }
                        } finally {
                            ob_end_clean();
                        }
                    } else {
                    $statements = self::splitSqlStatements($sql);
                    $stmtErrors = [];
                    $lastWasDdl = false;
                    foreach ($statements as $stmt) {
                        $trimmed = trim((string)$stmt);
                        if ($trimmed === '') {
                            continue;
                        }
                        $codeOnly = preg_replace('!--[^\n]*|/\*.*?\*/|^\s*#[^\n]*!ms', '', $trimmed);
                        if (trim((string)$codeOnly) === '') {
                            continue;
                        }
                        if ($lastWasDdl) {
                            // FIX-R36-W5 (DDL ping-guard): پس از یک گزارهٔ DDL، اتصال
                            // قبلاً بدون قیدوشرط force-reconnect می‌شد. آن reconnect کور،
                            // وضعیت سشنِ یک اتصال سالم را بی‌صدا نابود می‌کرد: جدول‌های
                            // TEMPORARY (سشن‌محور) و هر تراکنشِ صریحِ داخل فایل (الگوی
                            // F-A24c-03: START TRANSACTION ... COMMIT دورِ ALTER). اکنون
                            // اول PING می‌کنیم (SELECT 1) و فقط وقتی اتصال واقعاً مرده
                            // است («server has gone away» کلاسیک بعد از DDL طولانی)
                            // reconnect می‌کنیم — همان بازیابی، صفر آسیب جانبی روی
                            // اتصال سالم.
                            $this->pingOrReconnectAfterDdl();
                        }

                        // 🛡️ Production Safety Guard (F-A11-02/F-A24c-02): destructive
                        // statements (DROP TABLE / TRUNCATE / DELETE or UPDATE without
                        // WHERE / ALTER ... DROP COLUMN / DROP DATABASE) against
                        // populated tables are skipped on non-fresh, non-allowed runs.
                        // Every skipped statement is tracked and recorded as an explicit
                        // drift marker on the schema_migrations row, so an executed-but-
                        // partially-applied migration can never masquerade as applied.
                        $destructive = self::matchDestructiveStatement($trimmed);
                        if ($destructive !== null && $destructiveGuardActive) {
                            $targetTable = $destructive['table'];
                            $skipReason = null;
                            if ($destructive['op'] === 'drop_database') {
                                $skipReason = 'Destructive DROP DATABASE/SCHEMA skipped on non-fresh migration';
                            } else {
                                $isTempTable = (bool)preg_match('/(temp|bak|tmp)$/i', $targetTable);
                                if (!$isTempTable) {
                                    try {
                                        // Do not probe an absent table directly. Core\Database logs every
                                        // failed query before it can be caught here, which produced hundreds
                                        // of false ERROR events during a healthy fresh installation.
                                        $tableExists = (int) ($this->db->fetchColumn(
                                            'SELECT COUNT(*) FROM information_schema.tables'
                                            . ' WHERE table_schema = DATABASE() AND table_name = ?',
                                            [$targetTable]
                                        ) ?? 0) > 0;

                                        if ($tableExists) {
                                            $rowCount = (int) ($this->db->fetchColumn(
                                                "SELECT COUNT(*) FROM `{$targetTable}`"
                                            ) ?? 0);
                                            if ($rowCount > 0) {
                                                $skipReason = $destructive['op'] === 'drop_table'
                                                    ? 'Destructive DROP TABLE skipped on populated table to protect data'
                                                    : "Destructive {$destructive['op']} skipped on populated table to protect data";
                                            }
                                        }
                                    } catch (\Throwable $ignore) {
                                        // Safety inspection must not prevent an idempotent DROP IF EXISTS.
                                    }
                                }
                            }
                            if ($skipReason !== null) {
                                $fileSkippedStatements++;
                                $fileDriftNotes[] = strtoupper($destructive['op']) . ' ' . $targetTable;
                                $this->logger->warning('database.migration.destructive_statement_skipped', [
                                    'migration' => $filename,
                                    'op' => $destructive['op'],
                                    'table' => $targetTable,
                                    'reason' => $skipReason,
                                ]);
                                continue;
                            }
                        }

                        // COMPAT-MYSQL-2026-08: on MySQL, translate MariaDB-only
                        // "IF [NOT] EXISTS" DDL into portable statements. On
                        // MariaDB $toRun is always [$trimmed] (no rewriting).
                        // 🛡️ F-A11-03: due-checked lock heartbeat before each
                        // statement group so a long file cannot outlive TTL 300s.
                        if ($lockHeartbeat !== null) {
                            $lockHeartbeat($filename);
                        }
                        $toRun = $this->isMysqlServer()
                            ? self::rewriteForMysql($trimmed)
                            : [$trimmed];

                        foreach ($toRun as $sqlToRun) {
                            try {
                                $this->db->getPdo()->exec($sqlToRun);
                                $lastWasDdl = (bool) preg_match(
                                    '/^\s*(ALTER|CREATE|DROP|RENAME|TRUNCATE)\b/i', $sqlToRun);
                            } catch (\PDOException $stmtEx) {
                                // F-A11-02: classification is driver-code based
                                // (errorInfo[1]) with the message heuristic only
                                // as fallback — a bare substring of an error code
                                // inside a message could misclassify an unrelated
                                // failure as "idempotent".
                                if (self::isIdempotentPdoError($stmtEx)) {
                                    $this->logger->info('database.migration.statement.skipped_idempotent', [
                                        'migration' => $filename,
                                        'reason'    => $stmtEx->getMessage(),
                                    ]);
                                    continue;
                                }
                                $stmtErrors[] = $stmtEx->getMessage();
                                throw $stmtEx;
                            }
                        }
                    }
                    }

                    // F-A11-02: when destructive statements were skipped by the
                    // guard, the migration is still recorded as executed (it did
                    // run) but with an explicit drift marker so the skipped
                    // statements are visible in the DB, in logs and in the run
                    // result — instead of the previous silent skip-and-record.
                    if ($fileSkippedStatements > 0) {
                        $driftNote = mb_substr(implode('; ', $fileDriftNotes), 0, 2000);
                        $this->db->query(
                            "INSERT INTO schema_migrations (migration, batch, checksum, skipped_statements, drift_note) VALUES (?, ?, ?, ?, ?)",
                            [$filename, $batch, $checksum, $fileSkippedStatements, $driftNote]
                        );
                        $this->logger->warning('database.migration.drift_recorded', [
                            'migration' => $filename,
                            'skipped_statements' => $fileSkippedStatements,
                            'drift_note' => $driftNote,
                        ]);
                        $drifted[] = [
                            'migration' => $filename,
                            'skipped_statements' => $fileSkippedStatements,
                            'drift_note' => $driftNote,
                        ];
                        $skippedStatementsTotal += $fileSkippedStatements;
                    } else {
                        $this->db->query(
                            "INSERT INTO schema_migrations (migration, batch, checksum) VALUES (?, ?, ?)",
                            [$filename, $batch, $checksum]
                        );
                    }

                    if ($useTx && $this->db->inTransaction()) {
                        $this->db->commit();
                    }
                    $executedCount++;
                    $this->logger->info('database.migration.executed', ['migration' => $filename]);
                } catch (\Throwable $e) {
                    if ($useTx && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    $errors[] = "Failed executing {$filename}: " . $e->getMessage();
                    $this->logger->critical('database.migration.failed', ['migration' => $filename, 'error' => $e->getMessage()]);
                    break;
                } finally {
                    // 🔒 AUDIT-FIX (connection-state hygiene): several SQL migrations
                    // toggle session state (FOREIGN_KEY_CHECKS=0 …) and restore it only
                    // on the happy path. Web/FPM connections are persistent, so a file
                    // that fails mid-way would otherwise leak the toggle into every
                    // later request sharing that PDO session (referential integrity
                    // silently disabled). The runner owns the session contract: it
                    // always needs referential integrity ON, so reset it unconditionally
                    // after every file — success OR failure. Best-effort: a failed reset
                    // must never mask the original migration error.
                    $this->resetSessionSqlToggles();
                }
            }

            $message = "Executed {$executedCount} migrations.";
            if ($skippedStatementsTotal > 0) {
                $message .= " WARNING: {$skippedStatementsTotal} destructive statement(s) were skipped by the safety guard and recorded as schema drift (schema_migrations.skipped_statements/drift_note) — inspect before trusting the rebuilt schema.";
            }

            return [
                'success' => empty($errors),
                'executed' => $executedCount,
                'batch' => $batch,
                'errors' => $errors,
                'skipped_statements' => $skippedStatementsTotal,
                'drifted' => $drifted,
                'message' => $message
            ];
        } finally {
            if ($usingDbLock) {
                try {
                    $this->db->query("SELECT RELEASE_LOCK('" . self::DB_LOCK_NAME . "')");
                } catch (\Throwable $e) {}
            } elseif ($redis !== null && $redis->isAvailable()) {
                try {
                    $script = 'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("del", KEYS[1]) else return 0 end';
                    $client = $redis->getClient();
                    if ($client instanceof \Redis) {
                        $client->eval($script, [self::REDIS_LOCK_KEY, $lockToken], 1);
                    }
                } catch (\Throwable $e) {}
            }
        }
    }

    /**
     * FIX-R36-W5 (DDL ping-guard): پروب سلامت بین گزاره‌های یک فایل مایگریشن
     * پس از اجرای DDL. SELECT 1 روی اتصال سالم هیچ اثری ندارد و وضعیت سشن
     * (جدول‌های TEMPORARY، تراکنش صریحِ داخل فایل) دست‌نخورده می‌ماند؛
     * forceReconnect() فقط برای اتصال واقعاً مرده رزرو شده است. همهٔ خطاها
     * بلعیده می‌شوند — try/catch سطح گزاره همان مرز fail-closed باقی می‌ماند.
     */
    private function pingOrReconnectAfterDdl(): void
    {
        try {
            $this->db->getPdo()->query('SELECT 1');
            return;
        } catch (\Throwable) {
            try {
                $this->db->forceReconnect();
            } catch (\Throwable) {
                // اتصال مرده در اجرای گزارهٔ بعدی با خطای صریح fail-closed ظاهر می‌شود.
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rollbackMigrations(int $steps = 1): array
    {
        return [
            'success' => false,
            'message' => 'Rollback is partially supported for SQL files. Full PHP-class support required.'
        ];
    }

    private function initializeSchemaTable(): void
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS schema_migrations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                migration VARCHAR(255) UNIQUE NOT NULL,
                batch INT NOT NULL,
                checksum VARCHAR(64) NULL,
                executed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )"
        );

        // F-A11-02: drift-visibility columns. The runner owns this table (no
        // migration creates it), so additive idempotent ALTERs here are
        // checksum-safe and keep existing databases forward-compatible.
        //
        // FIX-DB-10 (راند ۱۲): هر ALTER داخل try/catch طبقه‌بند idempotency است؛
        // خطای duplicate column (1060) یعنی runner هم‌زمان برنده شده و ستون وجود
        // دارد — همان نتیجهٔ مطلوب probe، بدون مرگِ بازنده.
        $this->guardedDriftColumnAdd('skipped_statements', "ALTER TABLE schema_migrations ADD COLUMN skipped_statements INT NOT NULL DEFAULT 0");
        $this->guardedDriftColumnAdd('drift_note', "ALTER TABLE schema_migrations ADD COLUMN drift_note TEXT NULL");
    }

    /**
     * FIX-DB-10 (راند ۱۲): ستون drift را با حالت هم‌زمان-safe اضافه می‌کند.
     * خطای 1060 (duplicate column) در پنجرهٔ probe→ALTER یعنی رقیب برنده همان
     * ستون را ساخته — خطا نه‌تنها بی‌ضرر بلکه دقیقاً نتیجهٔ مطلوب است.
     */
    private function guardedDriftColumnAdd(string $column, string $alterSql): void
    {
        if ($this->schemaMigrationsHasColumn($column)) {
            return;
        }
        try {
            $this->db->query($alterSql);
        } catch (\PDOException $e) {
            if (!self::isIdempotentPdoError($e)) {
                throw $e;
            }
        }
    }

    /**
     * F-A11-02 helper: guarded column probe for schema_migrations so the
     * drift columns can be added to databases created by older runners.
     * On probe failure we assume the column exists (fail-safe: a missing
     * column will make the drift INSERT fail loudly instead of silently).
     */
    private function schemaMigrationsHasColumn(string $column): bool
    {
        try {
            return (int) ($this->db->fetchColumn(
                'SELECT COUNT(*) FROM information_schema.COLUMNS'
                . " WHERE table_schema = DATABASE() AND table_name = 'schema_migrations' AND column_name = ?",
                [$column]
            ) ?? 0) > 0;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @return list<\stdClass>
     */
    private function getExecutedMigrations(): array
    {
        return (array)$this->db->fetchAll("SELECT migration, batch, checksum, executed_at FROM schema_migrations ORDER BY batch, id");
    }

    /**
     * BUGFIX-MIGRATION-MULTI-STMT-2026-06 — idempotency classifier.
     *
     * Returns true for MySQL/MariaDB error messages that we know are safe
     * to ignore when re-applying an idempotent migration. The migrations
     * shipped with this project rely heavily on `ADD COLUMN IF NOT EXISTS`,
     * `CREATE INDEX IF NOT EXISTS`, `CREATE TABLE IF NOT EXISTS`, and
     * `INSERT ... ON DUPLICATE KEY UPDATE`. Older MariaDB versions still
     * emit specific error numbers when the target object already exists
     * (1050, 1060, 1061, ...), so we filter on those.
     *
     * We deliberately do NOT include syntax errors (1064), permission
     * errors, or constraint violations on real data — those must always
     * abort the migration.
     */
    /**
     * Cached server flavour: true when the connected server is MySQL (not MariaDB).
     */
    private ?bool $isMysqlServer = null;

    /**
     * COMPAT-MYSQL-2026-08:
     * Detect whether the live connection is MySQL rather than MariaDB.
     *
     * MariaDB always reports "-MariaDB" inside its version string (e.g.
     * "11.4.4-MariaDB-log"), so its absence identifies an Oracle MySQL server.
     * The result is memoised because it is consulted once per DDL statement.
     */
    private function isMysqlServer(): bool
    {
        if ($this->isMysqlServer !== null) {
            return $this->isMysqlServer;
        }
        try {
            // PDO::getAttribute() is declared as mixed; narrow before casting.
            $rawVersion = $this->db->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
            $version = is_scalar($rawVersion) ? (string) $rawVersion : '';
        } catch (\Throwable) {
            // Unknown flavour: assume MariaDB and keep the native syntax.
            return $this->isMysqlServer = false;
        }
        return $this->isMysqlServer = (stripos($version, 'mariadb') === false);
    }

    /**
     * COMPAT-MYSQL-2026-08:
     * Rewrite a MariaDB-flavoured DDL statement into portable MySQL DDL.
     *
     * `ALTER TABLE ... ADD COLUMN IF NOT EXISTS` (and the DROP/INDEX/FOREIGN KEY
     * variants) are MariaDB extensions; MySQL rejects them outright with error
     * 1064. Because the migration runner already treats the "object already
     * exists" / "object missing" error codes (1050, 1060, 1061, 1091, 1826) as
     * idempotent and skips them, the clause is redundant once the statement
     * reaches MySQL — stripping it preserves the exact same semantics.
     *
     * A single ALTER may carry several clauses, and MySQL applies them
     * atomically: one duplicate clause would abort the sibling clauses that
     * still need to run. Multi-clause ALTERs are therefore split into one
     * statement per clause so each is skipped or applied independently, which
     * reproduces MariaDB's per-clause `IF NOT EXISTS` behaviour.
     *
     * Statements without the MariaDB-only clause are returned untouched, and on
     * MariaDB this method is never invoked at all.
     *
     * @param  string   $sql a single DDL statement (no trailing semicolon)
     * @return string[] one or more statements to execute in order
     */
    public static function rewriteForMysql(string $sql): array
    {
        // FIX راند ۷۶: پیش از هر match، کامنت‌های SQL حذف می‌شوند. وقتی یک
        // ALTER TABLE با خطوط کامنت شروع می‌شود (الگوی رایج فایل‌های مایگریشن)،
        // گارد قدیمی ^\s*ALTER می‌شکست و دستورِ خام با IF NOT EXISTS به MySQL
        // می‌رفت و 1064 می‌داد (اولین شکست تست واقعی 8.0.43).
        $codeOnly = preg_replace('!--[^\n]*|/\*.*?\*/|^\s*#[^\n]*!ms', '', $sql) ?? $sql;

        // ⓪ پیش‌فرضِ عبارتیِ بدون پرانتز — MariaDB می‌پذیرد، MySQL 8 فقط پرانتزدار
        // (مثل `DEFAULT DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 2 DAY)`).
        $codeOnly = preg_replace(
            '/\bDEFAULT\s+(DATE_(?:ADD|SUB)\s*\([^()]*(?:\([^()]*\)[^()]*)*\))/i',
            'DEFAULT ($1)',
            $codeOnly
        ) ?? $codeOnly;

        // ① CREATE [UNIQUE|FULLTEXT|SPATIAL] INDEX IF NOT EXISTS — MariaDB-only؛
        // MySQL ندارد. با حذف IF NOT EXISTS به CREATE INDEX استاندارد تبدیل می‌شود؛
        // ایندکسِ موجود 1061 می‌دهد و runner به‌عنوان idempotent رد می‌کند.
        if (preg_match('/^\s*CREATE\s+(?:(?:UNIQUE|FULLTEXT|SPATIAL)\s+)*INDEX\s+IF\s+(?:NOT\s+)?EXISTS\b/i', $codeOnly)) {
            return [preg_replace(
                '/(CREATE\s+(?:(?:UNIQUE|FULLTEXT|SPATIAL)\s+)*INDEX)\s+IF\s+(?:NOT\s+)?EXISTS\s+/i',
                '$1 ',
                $codeOnly
            ) ?? $codeOnly]; // 🛡️ FIX-PS-C2: null-گارد preg_replace
        }

        // ①ب DROP INDEX IF EXISTS name ON tbl — گزارهٔ مستقل MariaDB؛ MySQL
        // IF EXISTS ندارد. با حذف آن، ایندکسِ غایب 1091 می‌دهد و idempotent رد می‌شود.
        if (preg_match('/^\s*DROP\s+INDEX\s+IF\s+EXISTS\b/i', $codeOnly)) {
            return [preg_replace(
                '/(DROP\s+INDEX)\s+IF\s+EXISTS\s+/i',
                '$1 ',
                $codeOnly
            ) ?? $codeOnly]; // 🛡️ FIX-PS-C2: null-گارد preg_replace
        }

        // ④ STORED generated column — InnoDB اجازهٔ افزودن ستون STORED به جدولی که
        // FK با اکشن CASCADE/SET NULL دارد را نمی‌دهد (errno 1215 گمراه‌کننده؛
        // با 8.0.43 بازتولید شد). ستون صرفاً میزبان ایندکس یونیک است و VIRTUAL
        // همان سمانتیک قید را می‌دهد (ایندکس ثانویه روی ستون VIRTUAL معتبر است).
        if (str_contains(strtolower($codeOnly), 'generated always as')) {
            $codeOnly = preg_replace(
                '/(GENERATED\s+ALWAYS\s+AS\s*\([^()]*(?:\([^()]*\)[^()]*)*\))\s+STORED/i',
                '$1 VIRTUAL',
                $codeOnly
            ) ?? $codeOnly;
        }

        // ② ALTER TABLE با بندهای شرطی MariaDB.
        if (!preg_match('/^\s*ALTER\s+TABLE\b/i', $codeOnly)) {
            return [$sql];
        }
        if (!preg_match('/\bIF\s+(?:NOT\s+)?EXISTS\b/i', $codeOnly)) {
            return [$sql];
        }

        // Separate "ALTER TABLE `t`" from the comma-separated clause list.
        if (!preg_match('/^(\s*ALTER\s+TABLE\s+(?:`[^`]+`|[A-Za-z0-9_$.]+)\s*)(.*)$/is', $codeOnly, $m)) {
            return [$sql];
        }
        $head    = rtrim($m[1]);
        $clauses = self::splitAlterClauses($m[2]);
        if ($clauses === []) {
            return [$sql];
        }

        $out = [];
        foreach ($clauses as $clause) {
            // Drop the MariaDB-only conditional; the runner's idempotent-error
            // handling provides the equivalent protection on MySQL.
            $clause = preg_replace(
                '/\b(ADD|DROP|CHANGE|MODIFY)\s+((?:COLUMN|INDEX|KEY|UNIQUE(?:\s+(?:INDEX|KEY))?|FULLTEXT(?:\s+(?:INDEX|KEY))?|SPATIAL(?:\s+(?:INDEX|KEY))?|CONSTRAINT|FOREIGN\s+KEY|PRIMARY\s+KEY)\s+)?IF\s+(?:NOT\s+)?EXISTS\s+/i',
                '$1 $2',
                (string) $clause
            );
            $clause = trim(preg_replace('/\s+/', ' ', (string) $clause) ?? '');
            if ($clause !== '') {
                $out[] = $head . ' ' . $clause;
            }
        }
        return $out === [] ? [$sql] : $out;
    }

    /**
     * Split the clause list of an ALTER TABLE on top-level commas only,
     * ignoring commas nested in parentheses (index column lists, ENUM/SET
     * member lists, DECIMAL precision) or inside string literals.
     *
     * @return string[]
     */
    private static function splitAlterClauses(string $body): array
    {
        $clauses = [];
        $buf     = '';
        $depth   = 0;
        $quote   = null;
        $len     = strlen($body);

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];

            if ($quote !== null) {
                $buf .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $buf .= $body[++$i];      // escaped char inside a literal
                } elseif ($ch === $quote) {
                    // Doubled quote ('' or "") is an escaped quote, not a close.
                    if ($i + 1 < $len && $body[$i + 1] === $quote) {
                        $buf .= $body[++$i];
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $buf  .= $ch;
                continue;
            }
            if ($ch === '(') { $depth++; $buf .= $ch; continue; }
            if ($ch === ')') { $depth--; $buf .= $ch; continue; }

            if ($ch === ',' && $depth === 0) {
                $clauses[] = trim($buf);
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $clauses[] = trim($buf);
        }
        return array_values(array_filter($clauses, static fn(string $c): bool => $c !== ''));
    }

    public static function isIdempotentSqlError(string $message): bool
    {
        $idempotentErrorCodes = [
            '1050', // Table 'x' already exists
            '1060', // Duplicate column name
            '1061', // Duplicate key name
            '1091', // Can't DROP — check that column/key exists
            '1826', // Duplicate foreign key constraint name
        ];
        foreach ($idempotentErrorCodes as $code) {
            if (str_contains($message, $code . ' ')) {
                return true;
            }
        }
        return false;
    }

    /**
     * 🔒 AUDIT-FIX (PHP-migration guard parity): programmatic guard for PHP
     * migrations. The SQL-statement guard (matchDestructiveStatement + the
     * populated-table skip inside runMigrations) can never see what a `require`d
     * PHP migration does — the static audit correctly flagged that destructive
     * operations in PHP files (DROP TABLE / DROP COLUMN / unscoped DELETE)
     * bypassed ALLOW_DESTRUCTIVE_MIGRATIONS and the populated-table policy.
     *
     * Contract for PHP migration authors: call this helper IMMEDIATELY BEFORE
     * every destructive statement (and only in the branch that actually executes
     * it, so idempotent no-op paths stay no-ops). It enforces the SAME policy as
     * the SQL guard, but fails CLOSED with an exception instead of skipping,
     * because a silently skipped imperative statement would let the migration
     * row be recorded as applied without its destructive step ever running.
     *
     * Allowed when: the run is a non-production --fresh run, the operator opted
     * in via ALLOW_DESTRUCTIVE_MIGRATIONS=1, the target is a temp/backup table,
     * the table does not exist, or the table is empty (the SQL guard's exact
     * populated-table semantics).
     *
     * @param string $op    one of: drop_table | drop_column | truncate | delete_all | update_all | drop_database
     * @param string $table target table name (information_schema identifier)
     * @throws \RuntimeException when the destructive operation is not permitted
     */
    public static function assertDestructiveOperation(string $op, string $table): void
    {
        $appEnv = strtolower(str_value(config('app.env', 'local')));
        $allowDestructive = filter_var(getenv('ALLOW_DESTRUCTIVE_MIGRATIONS'), FILTER_VALIDATE_BOOLEAN);
        $isFreshFlag = in_array('--fresh', $_SERVER['argv'] ?? [], true) || in_array('--force-fresh', $_SERVER['argv'] ?? [], true);
        $guardActive = ($appEnv === 'production' || !$isFreshFlag) && !$allowDestructive;

        if (!$guardActive) {
            return;
        }

        $deny = static function (string $op, string $table): \RuntimeException {
            return new \RuntimeException(
                "Destructive PHP-migration operation '{$op}' on `{$table}` blocked by the migration safety guard"
                . ' — opt in with ALLOW_DESTRUCTIVE_MIGRATIONS=1 (or run a non-production --fresh install).'
                . ' This check exists so data-destructive PHP migrations can never run unannounced (static audit R2).'
            );
        };

        if ($op === 'drop_database') {
            throw $deny($op, $table);
        }

        // temp/backup tables follow the SQL guard's exemption
        if ((bool) preg_match('/(temp|bak|tmp)$/i', $table)) {
            return;
        }

        try {
            $db = db();
            $pdo = $db->getPdo();
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            );
            $stmt->execute([$table]);
            $tableExists = (int) $stmt->fetchColumn() > 0;
            if (!$tableExists) {
                return; // nothing to destroy — idempotent no-op path
            }
            $countStmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
            if ($countStmt === false) {
                throw $deny($op, $table);
            }
            $rowCount = (int) $countStmt->fetchColumn();
            if ($rowCount > 0) {
                throw $deny($op, $table);
            }
        } catch (\RuntimeException $re) {
            throw $re;
        } catch (\Throwable $e) {
            // 🔒 Fail-closed: if the populated-table inspection itself fails we
            // CANNOT prove the target is empty, so the destructive operation must
            // not proceed unannounced (same audit finding this guard closes).
            if (function_exists('logger')) {
                try {
                    logger()->warning('database.migration.php_guard_inspect_failed', [
                        'op' => $op,
                        'table' => $table,
                        'error' => $e->getMessage(),
                    ]);
                } catch (\Throwable $ignored) {
                }
            }
            throw $deny($op, $table);
        }
    }

    /**
     * 🔒 AUDIT-FIX (connection-state hygiene): reset session-level SQL toggles
     * that migration files may set and only conditionally restore. Runs after
     * EVERY migration file (SQL and PHP), on success and failure paths.
     * Best-effort by design — a failed reset must never mask the original
     * migration error, but it is logged for diagnosability.
     */
    private function resetSessionSqlToggles(): void
    {
        try {
            $this->db->getPdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
            $this->db->getPdo()->exec('SET UNIQUE_CHECKS = 1');
            // 🛡️ FIX-MIGCOLL-01 (۲۰۲۶-۱۱-۰۳): مهاجرت‌های ژوئن (۲۰۲۶_06_15_*)
            // «SET NAMES utf8mb4» بدون COLLATE اجرا می‌کنند. در MariaDB این
            // collation_connection را به پیش‌فرضِ charset یعنی utf8mb4_general_ci
            // می‌برد و این آلودگی تا پایانِ فرایندِ مهاجرت می‌ماند. نتیجه روی
            // هر نصب تازه: خطای 1267 (Illegal mix of collations) در
            // 2026_10_03_0001_investments_current_balance_reconciliation.sql —
            // مقایسهٔ t.ref_id = CAST(i.id AS CHAR) با ستون‌های utf8mb4_unicode_ci
            // (literal/CAST با collation_connection ساخته می‌شوند).
            // چرخهٔ عمر: این متد در finally بعد از «هر» فایل اجرا می‌شود ⇒
            // پنجرهٔ آلودگی فقط تا پایان همان فایل است. فایل‌های مهاجرتِ
            // اجراشده را ویرایش نمی‌کنیم (نگهبان checksum آن را نقض فایلممیزی
            // می‌شمارد) — ریست در سطح runner اصلاح ریشه‌ای و سازگار با
            // checksumهای ثبت‌شده است.
            // مطابقت با مقدار اولیهٔ اتصال در core/Database.php (خط SET NAMES):
            $this->db->getPdo()->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (\Throwable $e) {
            try {
                $this->logger->warning('database.migration.session_state_reset_failed', [
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable $ignored) {
            }
        }
    }

    /**
     * F-A11-02: driver-code based idempotency classifier.
     *
     * The previous classification was purely message-based (`str_contains`),
     * so a literal like "1091 " anywhere in a message — e.g. inside a data
     * value — could misclassify an unrelated failure as idempotent. Prefer
     * the driver error code from PDO::errorInfo()[1]; fall back to the legacy
     * message heuristic only when the driver code is unavailable (exotic
     * drivers that leave errorInfo[1] empty).
     */
    public static function isIdempotentPdoError(\PDOException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;
        if (is_int($driverCode) || (is_string($driverCode) && preg_match('/^\d+$/', $driverCode) === 1)) {
            return in_array((int)$driverCode, [1050, 1060, 1061, 1091, 1826], true);
        }
        return self::isIdempotentSqlError($e->getMessage());
    }

    /**
     * F-A11-02 / F-A24c-02: detect the destructive statements the production
     * guard must supervise. Pure static + string based so it is unit-pinnable
     * without a database connection.
     *
     * Covered families (matching the guard in runMigrations):
     *   - drop_table    : DROP [TEMPORARY] TABLE [IF EXISTS] t
     *   - drop_database : DROP DATABASE/SCHEMA [IF EXISTS]
     *   - truncate      : TRUNCATE [TABLE] t
     *   - delete_all    : DELETE FROM t بدون WHERE + خانوادهٔ multi-table
     *                     (`DELETE a FROM ...` / `DELETE a, b FROM ...` /
     *                     `DELETE FROM a, b USING ...`) — FIX-DB-17: قبلاً
     *                     خارج از scope بود؛ اکنون با همان سیاست WHERE پوشش
     *                     داده می‌شود (جدول probe = جدول اول پس از FROM)
     *   - update_all    : UPDATE t SET ... without WHERE
     *   - drop_column   : ALTER TABLE t ... DROP [COLUMN] c (INDEX/KEY/PRIMARY/
     *                     FOREIGN/CONSTRAINT/PARTITION/CHECK drops excluded —
     *                     they never lose row data; index-replacement evolutions
     *                     on populated tables must stay legal, e.g. W1's
     *                     escrow_transactions_order_unique fix)
     *
     * Contract for migration authors: a full-table rewrite/clear in a NEW
     * migration must carry an explicit WHERE (e.g. `WHERE 1=1` for a deliberate
     * backfill) or the run must opt in via ALLOW_DESTRUCTIVE_MIGRATIONS=1 /
     * --fresh; otherwise the statement is skipped on populated tables and the
     * migration row is recorded with a drift marker.
     *
     * @return array{op: string, table: string}|null
     */
    public static function matchDestructiveStatement(string $statement): ?array
    {
        // Literals/comments must not hide or fake keywords (e.g. a WHERE inside
        // a SET literal must not make an unscoped UPDATE look scoped).
        $codeOnly = trim(self::stripSqlLiteralsAndComments($statement));
        if ($codeOnly === '') {
            return null;
        }

        if (preg_match('/^\s*DROP\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+EXISTS\s+)?[`"]?([a-zA-Z0-9_]+)[`"]?/i', $codeOnly, $m) === 1) {
            return ['op' => 'drop_table', 'table' => $m[1]];
        }
        if (preg_match('/^\s*DROP\s+(?:DATABASE|SCHEMA)\b/i', $codeOnly) === 1) {
            return ['op' => 'drop_database', 'table' => ''];
        }
        if (preg_match('/^\s*TRUNCATE\s+(?:TABLE\s+)?[`"]?([a-zA-Z0-9_]+)[`"]?/i', $codeOnly, $m) === 1) {
            return ['op' => 'truncate', 'table' => $m[1]];
        }
        // FIX-DB-17 (راند ۱۲): multi-table DELETE — `DELETE a FROM ...`,
        // `DELETE a, b FROM ...` و `DELETE FROM a, b USING ...` — قبلاً خارج از
        // scope گارد بود (فقط DELETE FROM ساده). همان سیاستِ تک‌جدولی اعمال
        // می‌شود: بدون WHERE = full-table destructive (گارد)، با WHERE = عمدی و
        // مجاز (الگوی dedupe زنجیره، مثلاً 2026_09_25_0002). برای شکل alias،
        // جدول probe = اولین جدول پس از FROM (نام‌های قبل از FROM alias هستند).
        if (preg_match('/^\s*DELETE\s+(?!FROM\b)(?:[`"]?[a-zA-Z0-9_]+[`"]?(?:\s*,\s*[`"]?[a-zA-Z0-9_]+[`"]?)*)\s+FROM\s+[`"]?([a-zA-Z0-9_]+)[`"]?/i', $codeOnly, $mMulti) === 1) {
            return preg_match('/\bWHERE\b/i', $codeOnly) === 1
                ? null
                : ['op' => 'delete_all', 'table' => $mMulti[1]];
        }
        if (preg_match('/^\s*DELETE\s+FROM\s+[`"]?[a-zA-Z0-9_]+[`"]?(?:\s*,\s*[`"]?[a-zA-Z0-9_]+[`"]?)+\s+USING\b/i', $codeOnly, $mUsing) === 1) {
            return preg_match('/\bWHERE\b/i', $codeOnly) === 1
                ? null
                : ['op' => 'delete_all', 'table' => 'multi_table_delete'];
        }
        if (preg_match('/^\s*DELETE\s+FROM\s+[`"]?([a-zA-Z0-9_]+)[`"]?/i', $codeOnly, $m) === 1) {
            return preg_match('/\bWHERE\b/i', $codeOnly) === 1
                ? null
                : ['op' => 'delete_all', 'table' => $m[1]];
        }
        if (preg_match('/^\s*UPDATE\s+[`"]?([a-zA-Z0-9_]+)[`"]?/i', $codeOnly, $m) === 1
            && preg_match('/\bSET\b/i', $codeOnly) === 1) {
            return preg_match('/\bWHERE\b/i', $codeOnly) === 1
                ? null
                : ['op' => 'update_all', 'table' => $m[1]];
        }
        if (preg_match('/^\s*ALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?[`"]?([a-zA-Z0-9_]+)[`"]?/i', $codeOnly, $m) === 1
            && preg_match('/\bDROP\s+(?!INDEX\b|KEY\b|PRIMARY\b|FOREIGN\b|CONSTRAINT\b|PARTITION\b|CHECK\b|UNIQUE\b|SPATIAL\b|FULLTEXT\b)(?:COLUMN\s+)?[`"]?[a-zA-Z0-9_]+[`"]?/i', $codeOnly) === 1) {
            return ['op' => 'drop_column', 'table' => $m[1]];
        }
        return null;
    }

    /**
     * Remove SQL string literals and comments (and the backtick quote
     * characters around identifiers) so keyword detection cannot be fooled by
     * literal content. Identifier content inside backticks is preserved so
     * table names stay extractable; removed regions are replaced with a space
     * to keep tokens separated.
     */
    public static function stripSqlLiteralsAndComments(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $i = 0;
        $inString = null;   // null | "'" | '"'
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        while ($i < $len) {
            $c  = $sql[$i];
            $c2 = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($c === "\n") { $inLineComment = false; $out .= ' '; }
                $i++; continue;
            }
            if ($inBlockComment) {
                if ($c === '*' && $c2 === '/') { $inBlockComment = false; $out .= ' '; $i += 2; continue; }
                $i++; continue;
            }
            if ($inString !== null) {
                if ($c === '\\' && $c2 !== '') { $i += 2; continue; }
                if ($c === $inString) { $inString = null; $out .= ' '; }
                $i++; continue;
            }
            if ($inBacktick) {
                // Backtick-quoted IDENTIFIERS: preserve the content (table/column
                // names must stay extractable) but emit spaces for the quote
                // characters. A column literally named `where` could still spoof
                // the WHERE probe — reserved-word identifiers are vanishingly
                // rare and the guard's populated-table check limits the impact.
                if ($c === '`') { $inBacktick = false; $out .= ' '; }
                else { $out .= $c; }
                $i++; continue;
            }

            if ($c === '-' && $c2 === '-') { $inLineComment = true; $out .= ' '; $i += 2; continue; }
            if ($c === '#') { $inLineComment = true; $out .= ' '; $i++; continue; }
            if ($c === '/' && $c2 === '*') { $inBlockComment = true; $out .= ' '; $i += 2; continue; }
            if ($c === "'" || $c === '"') { $inString = $c; $out .= ' '; $i++; continue; }
            if ($c === '`') { $inBacktick = true; $out .= ' '; $i++; continue; }

            $out .= $c;
            $i++;
        }
        return $out;
    }

    /**
     * BUGFIX-MIGRATION-MULTI-STMT-2026-06:
     * Split a SQL script into individual statements on ';' boundaries while
     * respecting:
     *   - string literals ('...' and "...")
     *   - single-line comments (-- ... \n  and  # ... \n)
     *   - block comments (/* ... *\/)
     *   - escape sequences inside string literals (\' \" \\)
     *
     * This is intentionally lightweight: it does NOT attempt to parse
     * stored-procedure DELIMITER blocks. Our migration policy disallows
     * them (see 2026_06_14_0020_currency_normalize_to_irt.sql for an
     * example of how to avoid DELIMITER in favour of guarded UPDATEs).
     *
     * @param  string $sql full migration file contents
     * @return string[] individual SQL statements (semicolons stripped)
     */
    public static function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $buf = '';
        $len = strlen((string)$sql);
        $i = 0;
        $inString = null; // null | '\'' | '"'
        $inLineComment = false;
        $inBlockComment = false;

        while ($i < $len) {
            $c  = $sql[$i];
            $c2 = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inLineComment) {
                $buf .= $c;
                if ($c === "\n") $inLineComment = false;
                $i++; continue;
            }
            if ($inBlockComment) {
                $buf .= $c;
                if ($c === '*' && $c2 === '/') { $buf .= $c2; $i += 2; $inBlockComment = false; continue; }
                $i++; continue;
            }
            if ($inString !== null) {
                $buf .= $c;
                if ($c === '\\' && $c2 !== '') { $buf .= $c2; $i += 2; continue; }
                if ($c === $inString) $inString = null;
                $i++; continue;
            }
            // Not inside string/comment
            if ($c === '-' && $c2 === '-') { $buf .= $c . $c2; $i += 2; $inLineComment = true; continue; }
            if ($c === '#')                 { $buf .= $c;       $i++;    $inLineComment = true; continue; }
            if ($c === '/' && $c2 === '*') { $buf .= $c . $c2; $i += 2; $inBlockComment = true; continue; }
            if ($c === "'" || $c === '"')  { $buf .= $c; $inString = $c; $i++; continue; }
            if ($c === ';') {
                $statements[] = $buf;
                $buf = '';
                $i++;
                continue;
            }
            $buf .= $c;
            $i++;
        }
        if (trim((string)$buf) !== '') {
            $statements[] = $buf;
        }
        return $statements;
    }

    private function getNextMigrationBatch(): int
    {
        $result = $this->toObject($this->db->fetch("SELECT COALESCE(MAX(batch), 0) as max_batch FROM schema_migrations"));
        return ((int)($result?->max_batch ?? 0)) + 1;
    }
}
