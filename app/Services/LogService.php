<?php

namespace App\Services;

use Psr\Log\LoggerInterface;

/**
 * Central Log Service with correlation_id support for Distributed Tracing.
 */
class LogService implements LoggerInterface
{


    public const TYPE_SYSTEM = 'system';
    public const TYPE_ACTIVITY = 'activity';
    public const TYPE_SECURITY = 'security';
    public const TYPE_PERFORMANCE = 'performance';
    private ?string $correlationId = null;

    /**
     * FIX-C72 (یافتهٔ ۷۲): ترتیب شدت سطوح برای فیلتر min_level — قبلاً هیچ
     * فیلتری در sink وجود نداشت و کلیدهای config/logging.php (min_level و …)
     * مرده بودند؛ همهٔ سطوح (حتی debug) همیشه emitting می‌شدند.
     */
    private const LEVEL_SEVERITY = [
        'debug' => 0,
        'info' => 1,
        'notice' => 2,
        'warning' => 3,
        'error' => 4,
        'critical' => 5,
        'alert' => 6,
        'emergency' => 7,
    ];

    /**
     * FIX-C72 (یافتهٔ ۷۲، هم‌خانوادهٔ FIX-S15-1): redaction در «sink» — قبلاً
     * ماسک رازها فقط در facade (Core\Logger) بود و LogService به‌صورت مستقل
     * قابل تزریق بود با صفر ماسک در سطح پایانی. اکنون sink خودش کلیدهای حساس
     * را در هر عمق ماسک می‌کند (لیست هم‌خانوادهٔ facade).
     */
    private const SENSITIVE_LOG_KEYS = [
        'password', 'password_confirmation', 'password_confirm', 'new_password',
        'current_password', 'old_password', 'password_old',
        'token', 'access_token', 'refresh_token', 'id_token', 'api_token',
        'auth_token', 'bearer_token', 'session_token', 'personal_access_token',
        'otp', 'otp_code', 'one_time_password', 'verification_code', 'verify_code',
        'card_number', 'card_cvv', 'cvv', 'cvc', 'card_pin', 'pin',
        'authorization', 'proxy_authorization', 'cookie', 'set_cookie',
        'api_key', 'apikey', 'client_secret', 'secret', 'private_key',
        'secret_key', 'signature_key', 'hmac_key',
    ];

    public function setCorrelationId(string $id): void
    {
        $this->correlationId = $id;
    }

    public function getCorrelationId(): ?string
    {
        // FIX-C72: logger هرگز نباید throw کند — قبلاً app()->request در محیطِ
        // غیربوت‌شده (مثل مدیریت خطای بوت) RuntimeException می‌پرتابد که از
        // خودِ logger خارج می‌شد.
        try {
            $header = app()->request->header('x-request-id');
            return $this->correlationId ?? (is_string($header) ? $header : null);
        } catch (\Throwable) {
            return $this->correlationId;
        }
    }

    public function emergency(string|\Stringable $message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /**
     * 🛡️ FIX-S31-34 (فقط توضیح، بدون تغییر رفتار): مقصدِ log() جریانِ
     * stderr/error_log است؛ جدول‌ها از مسیر Sentry (sentry_events و
     * performance_transactions) پر می‌شوند — این متد عمداً دست‌نخورده
     * می‌ماند تا قرارداد PSR-3/جریان استریم نشکند.
     */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        // FIX-C72: قرارداد PSR-3 — سطح نامعتبر استثنای مشخص می‌دهد (خطای
        // برنامه‌نویس، نه زیرساخت)؛ بقیهٔ مسیر هرگز throw نمی‌کند.
        $levelString = is_string($level) ? strtolower($level) : strtolower(str_value($level));
        if (!isset(self::LEVEL_SEVERITY[$levelString])) {
            throw new \Psr\Log\InvalidArgumentException("Unknown log level: " . str_value($level));
        }

        // FIX-C72: فیلتر min_level از config/logging.php — سطوح زیر آستانه drop
        try {
            $minLevel = config('logging.min_level', 'debug');
            $minSeverity = self::LEVEL_SEVERITY[is_string($minLevel) ? strtolower($minLevel) : 'debug'] ?? 0;
            if (self::LEVEL_SEVERITY[$levelString] < $minSeverity) {
                return;
            }
        } catch (\Throwable) {
            // config در دسترس نیست — لاگ را drop نمی‌کنیم (fail-open)
        }

        // FIX-M4-12: گیت sink — کلید logging.log_to_file قبلاً در config تعریف
        // می‌شد ولی LogService هیچ‌جا آن را نمی‌خواند (dead knob). اکنون
        // LOG_TO_FILE=false به‌معنای واقعی خاموش‌شدن sink استریم/error_log اپ است.
        // fail-open: اگر config در دسترس نباشد، لاگ drop نمی‌شود.
        try {
            if (function_exists('config')
                && !filter_var(str_value(config('logging.log_to_file', true)), FILTER_VALIDATE_BOOLEAN)) {
                return;
            }
        } catch (\Throwable) {
            // config در دسترس نیست — لاگ را drop نمی‌کنیم (fail-open)
        }

        // FIX-C72: کل مسیرِ خروجی در برابر خرابی زیرساخت محافظت می‌شود —
        // خرابی logger هرگز به فراخواننده (یا مسیر مدیریت خطا) نشت نمی‌کند.
        try {
            // FIX-C72: ماسک رازها در sink (هم‌خانوادهٔ FIX-S15-1 در facade)
            $context = $this->redactSensitiveValues($context);
            $context['correlation_id'] = $this->getCorrelationId();

            // FIX-C71: interpolation استاندارد PSR-3 — {placeholder} از context
            $rendered = self::interpolate((string)$message, $context);

            $logMessage = sprintf(
                "[%s] %s %s %s\n",
                strtoupper($levelString),
                date('Y-m-d H:i:s'),
                // FIX-S4-4: پیام خارج از JSON و خام در استریم لاگ می‌نشیند؛ CRLFِ درون
                // پیام (که می‌تواند از دادهٔ کنترل‌شدهٔ کاربر در exception messages بیاید)
                // خطوط جعلی در استریم لاگ تجمیعی (Docker/K8s/error_log) می‌سازد — تک‌خطی اجباری.
                str_replace(["\r\n", "\r", "\n"], ' ', $rendered),
                // FIX-S4-4: یک مقدار غیر-UTF-8 در context نباید کل json_encode را به
                // false و کل زمینهٔ تشخیصی را به '{}' تبدیل کند.
                json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}'
            );

            // For now just echo in CLI/tests, in production use proper logger
            if (PHP_SAPI === 'cli') {
                // اصلاح راهبردی لاگینگ در ورکرهای خط فرمان (Twelve-Factor App Non-TTY Log Stripping Shield):
                // پالایش خودکار خروجی در استریم‌های غیرتعاملی داکر و کوبرنتیز جهت جلوگیری از درج کاراکترهای فاسد در سیستم‌های لاگ ابری
                if (defined('STDOUT') && !stream_isatty(STDOUT)) {
                    $logMessage = (string)preg_replace('/\033\[[0-9;]*m/', '', $logMessage);
                }
                echo $logMessage;
                if (defined('STDOUT')) { @fflush(STDOUT); }
            } else {
                @error_log($logMessage);
            }
        } catch (\Throwable) {
            // آخرین خط دفاعی — خاموش به sink سیستمی (logger هرگز throw نمی‌کند)
            @error_log('[LogService] log emission failed');
        }
    }

    /**
     * FIX-C71: interpolation استاندارد PSR-3 §1.3 — فقط مقادیر اسکالر/stringable.
     * @param array<string, mixed> $context
     */
    private static function interpolate(string $message, array $context): string
    {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }
        $replace = static function (array $matches) use ($context): string {
            $key = $matches[1];
            if (!array_key_exists($key, $context)) {
                return $matches[0];
            }
            $value = $context[$key];
            if (is_string($value)) return $value;
            if (is_bool($value)) return $value ? '1' : '';
            if (is_int($value) || is_float($value)) return (string)$value;
            if ($value instanceof \Stringable) return (string)$value;
            if ($value === null) return ''; // FIX-PSTAN: is_scalar بعد از گاردهای string/bool/int/float مرده بود؛ null → '' همان (string)null
            return $matches[0]; // آرایه/شیء جایگزین نمی‌شوند (json در زمینه می‌مانند)
        };
        $out = preg_replace_callback('/\{([A-Za-z0-9_.]+)\}/', $replace, $message);
        return is_string($out) ? $out : $message;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function redactSensitiveValues(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && self::isSensitiveLogKey($key)) {
                // FIX-C72: مقدارِ قبلاً-ماسک‌شده ( facade با برچسب نوع، مثل
                // [redacted:array]) دست‌نخورده می‌ماند — دوباره‌ماسک، برچسبِ
                // نوعِ اصلی را می‌کُشت و [redacted] ساده برمی‌گرداند.
                if (is_string($value) && str_starts_with($value, '[redacted')) {
                    $redacted[$key] = $value;
                    continue;
                }
                $redacted[$key] = '[redacted' . (is_scalar($value) || $value === null ? '' : ':' . strtolower(gettype($value))) . ']';
                continue;
            }
            $redacted[$key] = is_array($value) ? $this->redactSensitiveValues($value) : $value;
        }
        return $redacted;
    }

    /** تطبیق دقیق کلید حساس پس از نرمال‌سازی (case/جداکننده) — نه زیررشته. */
    private static function isSensitiveLogKey(string $key): bool
    {
        $normalized = strtolower(str_replace([' ', '-', '.'], '_', trim($key)));
        return in_array($normalized, self::SENSITIVE_LOG_KEYS, true);
    }


    /**
     * Query persisted logs for legacy admin log pages.
     * Keeps DB access out of views while tolerating older schemas.
     */
    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function query(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        $type = str_value($filters['type'] ?? self::TYPE_ACTIVITY);
        $page = max(1, $page);
        $perPage = max(1, min(500, $perPage));
        $offset = ($page - 1) * $perPage;
        $db = db();
        $table = match ($type) {
            self::TYPE_SECURITY => 'security_logs',
            // FIX-X210: قبل از این، TYPE_SYSTEM به default می‌افتاد و تب «سیستم» بی‌سروصدا
            // activity_logs را نشان می‌داد!
            self::TYPE_SYSTEM => 'system_logs',
            self::TYPE_PERFORMANCE => 'performance_logs',
            default => 'activity_logs',
        };

        if (!$this->tableExists($table)) {
            return ['rows' => [], 'total' => 0, 'page' => $page, 'perPage' => $perPage, 'totalPages' => 0];
        }

        $where = [];
        $params = [];
        if ($this->columnExists($table, 'deleted_at')) {
            $where[] = 'deleted_at IS NULL';
        }
        foreach (['user_id','action','channel','level'] as $field) {
            if (($filters[$field] ?? null) !== null && $this->columnExists($table, $field)) {
                $where[] = "`{$field}` = ?";
                $params[] = $filters[$field];
            }
        }
        if (!empty($filters['date_from']) && $this->columnExists($table, 'created_at')) {
            $where[] = 'created_at >= ?';
            $params[] = $filters['date_from'] . ' 00:00:00';
        }
        if (!empty($filters['date_to']) && $this->columnExists($table, 'created_at')) {
            $where[] = 'created_at <= ?';
            $params[] = $filters['date_to'] . ' 23:59:59';
        }
        if (!empty($filters['search'])) {
            $searchParts = [];
            foreach (['description','message','event','action'] as $field) {
                if ($this->columnExists($table, $field)) {
                    $searchParts[] = "`{$field}` LIKE ?";
                    $params[] = '%' . addcslashes(str_value($filters['search']), '%_') . '%';
                }
            }
            if ($searchParts) $where[] = '(' . implode(' OR ', $searchParts) . ')';
        }
        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
        $totalRow = $db->fetch("SELECT COUNT(*) AS c FROM `{$table}` {$whereSql}", $params);
        $total = (int)($totalRow->c ?? 0);
        // 🛡️ FIX-S31-REVIEW-E2: ORDER BY created_at بدون tie-breaker روی id،
        // صفحه‌بندی را ناپایدار می‌کرد (ردیف‌های هم‌تاریخِ بحرانی بین دو fetch
        // جابه‌جا/تکراری می‌شدند — همان کلاسِ S31-41 که در Models/AuditTrail
        // رفع شد ولی این مسیر از قلم افتاد). id DESC مرجعِ قطعیِ ترتیب است.
        $hasIdColumn = $this->columnExists($table, 'id');
        $orderSql = $hasIdColumn ? 'ORDER BY created_at DESC, id DESC' : 'ORDER BY created_at DESC';
        $rows = $db->fetchAll("SELECT * FROM `{$table}` {$whereSql} {$orderSql} LIMIT {$perPage} OFFSET {$offset}", $params) ?: [];
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'perPage' => $perPage, 'totalPages' => (int)ceil($total / $perPage)];
    }

    public function findById(int $id, string $type = self::TYPE_ACTIVITY): ?object
    {
        $table = match ($type) {
            self::TYPE_SECURITY => 'security_logs',
            self::TYPE_SYSTEM => 'system_logs', // FIX-X210
            self::TYPE_PERFORMANCE => 'performance_logs',
            default => 'activity_logs',
        };
        if (!$this->tableExists($table)) return null;
        return db()->fetch("SELECT * FROM `{$table}` WHERE id = ? LIMIT 1", [$id]) ?: null;
    }

    /**
     * 🛡️ FIX-S31-34: شمارش ردیف‌های در آستانهٔ پاک‌سازی — «قبل از» حذف، تا
     * رکورد ممیزیِ قبل از تخریب، تعداد واقعی ردیف‌های قربانی را داشته باشد.
     * @return array<string, int>
     */
    public function countRowsBeforeCleanup(int $days): array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-' . max(30, $days) . ' days') ?: time());
        $out = ['activity_logs' => 0, 'security_logs' => 0, 'system_logs' => 0, 'performance_logs' => 0];
        foreach (array_keys($out) as $table) {
            if (!$this->tableExists($table) || !$this->columnExists($table, 'created_at')) continue;
            try {
                $soft = $this->columnExists($table, 'deleted_at');
                $out[$table] = (int)db()->fetchColumn(
                    "SELECT COUNT(*) FROM `{$table}` WHERE created_at < ?" . ($soft ? ' AND deleted_at IS NULL' : ''),
                    [$cutoff]
                );
            } catch (\Throwable) {
                $out[$table] = 0;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function cleanup(int $days = 90): array
    {
        $cutoff = date('Y-m-d H:i:s', strtotime('-' . max(30, $days) . ' days') ?: time());
        // FIX-X211: system_logs به مجموعه اضافه شد + خروجی حالا «تعداد ردیف واقعی حذف‌شده» است
        // نه فلگ 0/1 که در پیام «۱ فعالیت» نمایش داده می‌شد (دروغ گزارشی).
        $out = ['activity_logs' => 0, 'security_logs' => 0, 'system_logs' => 0, 'performance_logs' => 0];
        foreach (array_keys($out) as $table) {
            if (!$this->tableExists($table) || !$this->columnExists($table, 'created_at')) continue;
            try {
                if ($this->columnExists($table, 'deleted_at')) {
                    $out[$table] = db()->query("UPDATE `{$table}` SET deleted_at = NOW() WHERE created_at < ? AND deleted_at IS NULL", [$cutoff])->rowCount();
                } else {
                    // 🛡️ FIX-S31-34: حذف سختِ security_logs فقط پس از آرشیو فشرده —
                    // لاگ‌های امنیتی پیش از نابودی به storage/logs آرشیو می‌شوند؛
                    // خرابی آرشیو = لغو حذف (fail-safe: دادهٔ امنیتی گم نمی‌شود).
                    if ($table === 'security_logs'
                        && $this->archiveSecurityRows($cutoff) === null) {
                        $out[$table] = 0;
                        continue;
                    }
                    $out[$table] = db()->query("DELETE FROM `{$table}` WHERE created_at < ?", [$cutoff])->rowCount();
                }
            } catch (\Throwable $e) {
                @error_log('[LogService] cleanup failed for table: ' . $e->getMessage());
            }
        }
        return $out;
    }

    /**
     * 🛡️ FIX-S31-34: آرشیو فشردهٔ ردیف‌های امنیتیِ در آستانهٔ حذف به
     * storage/logs/security_archive_<date>.jsonl.gz (هر ردیف یک خط JSON).
     * نوشتن استریمی (ردیف‌به‌ردیف با gzwrite) — حذفِ امنیتیِ پیش از این بدون
     * هیچ آرشیوی بود. خروجی تعداد ردیف آرشیو‌شده؛ null = خرابی آرشیو.
     */
    private function archiveSecurityRows(string $cutoff): ?int
    {
        $dir = storage_path('logs');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }
        $file = $dir . '/security_archive_' . date('Y-m-d') . '.jsonl.gz';
        // 'ab' = append — چند پاک‌سازی در همان روز به همان فایل اضافه می‌شوند
        // (gzip چند-عضوی است و فایل‌ابزارها آن را می‌خوانند)
        $gz = @gzopen($file, 'ab');
        if ($gz === false) {
            return null;
        }
        $count = 0;
        try {
            $stmt = db()->query('SELECT * FROM security_logs WHERE created_at < ?', [$cutoff]);
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                if (!is_array($row)) {
                    continue;
                }
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if ($line === false) {
                    continue;
                }
                gzwrite($gz, $line . "\n");
                $count++;
            }
        } catch (\Throwable $e) {
            @error_log('[LogService] security archive failed: ' . $e->getMessage());
            return null;
        } finally {
            gzclose($gz);
        }
        return $count;
    }

    private function tableExists(string $table): bool
    {
        try { return (bool)db()->fetch('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]); } catch (\Throwable) { return false; }
    }

    private function columnExists(string $table, string $column): bool
    {
        try { return (bool)db()->fetch('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]); } catch (\Throwable) { return false; }
    }


    // ─────────────────────────────────────────────────────────────────────────
    // 🛡️ FIX-S31-34: کوئری‌های جداول واقعی سنتری (sentry_events / sentry_issues)
    // جدول error_logs از روز اول خالی مانده (هیچ مسیرِ نوشتنی ندارد)؛ دادهٔ
    // زندهٔ خطا در جداول سنتری است — این متدها همان منبع را می‌خوانند.
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * 🛡️ FIX-S31-34: شمارش issue های دیده‌شده در بازهٔ زمانی واقعی (bound params).
     * «issue در بازه» = last_seen داخل بازه (آخرین وقوع، نه کل تاریخ).
     * @param list<string> $levels
     */
    public function countSentryIssuesSeen(string $from, ?string $to = null, array $levels = []): int
    {
        try {
            $sql = 'SELECT COUNT(*) FROM sentry_issues WHERE last_seen >= ?';
            $params = [$from];
            if ($to !== null) {
                $sql .= ' AND last_seen <= ?';
                $params[] = $to;
            }
            if ($levels !== []) {
                $sql .= ' AND level IN (' . implode(',', array_fill(0, count($levels), '?')) . ')';
                foreach ($levels as $lvl) {
                    $params[] = $lvl;
                }
            }
            return (int)db()->fetchColumn($sql, $params);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * 🛡️ FIX-S31-34: درخواست‌های کند در بازه — اسکیمای دوگانهٔ performance_logs:
     * مدت‌زمان در value با metric='request_duration_ms' است (الگوی FIX-X207).
     */
    public function countSlowRequests(string $from, ?string $to = null): int
    {
        try {
            $sql = "SELECT COUNT(*) FROM performance_logs WHERE metric = 'request_duration_ms' AND CAST(value AS DECIMAL(14,3)) > 1000 AND created_at >= ?";
            $params = [$from];
            if ($to !== null) {
                $sql .= ' AND created_at <= ?';
                $params[] = $to;
            }
            return (int)db()->fetchColumn($sql, $params);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** 🛡️ FIX-S31-34: میانگین مدت‌زمان پاسخ (ms) در بازه — value با metric='request_duration_ms' */
    public function avgRequestDurationMs(string $from, ?string $to = null): float
    {
        try {
            $sql = "SELECT COALESCE(ROUND(AVG(CAST(value AS DECIMAL(14,3))), 2), 0) FROM performance_logs WHERE metric = 'request_duration_ms' AND created_at >= ?";
            $params = [$from];
            if ($to !== null) {
                $sql .= ' AND created_at <= ?';
                $params[] = $to;
            }
            return (float)db()->fetchColumn($sql, $params);
        } catch (\Throwable) {
            return 0.0;
        }
    }

    /**
     * 🛡️ FIX-S31-34: رویداد واقعی سنتری (sentry_events) با قرارداد ستون‌های
     * ویوی error-details — جایگزین شیء ساختگیِ کنترلر. سطرهای issue (رکوردِ
     * تجمیعی) از SentryModel::findErrorById می‌آیند؛ این متد مسیر event است.
     */
    public function getErrorEvent(int $id): ?\stdClass
    {
        if ($id <= 0) {
            return null;
        }
        try {
            return db()->fetch(
                "SELECT e.id,
                        e.issue_id AS source_issue_id,
                        COALESCE(NULLIF(e.message, ''), i.title, 'رویداد بدون پیام') AS message,
                        UPPER(COALESCE(NULLIF(e.level, ''), i.level, 'ERROR')) AS level,
                        e.stack_trace AS trace,
                        e.user_context AS context,
                        e.exception_type,
                        e.user_id, e.ip_address, e.user_agent,
                        JSON_UNQUOTE(JSON_EXTRACT(e.request_context, '$.url')) AS url,
                        JSON_UNQUOTE(JSON_EXTRACT(e.request_context, '$.method')) AS method,
                        COALESCE(i.status = 'resolved', 0) AS is_resolved,
                        COALESCE(i.`count`, 1) AS occurrence_count,
                        i.first_seen AS first_occurred_at,
                        i.last_seen AS last_occurred_at,
                        e.created_at,
                        i.culprit AS file_path,
                        NULL AS line_number,
                        NULL AS resolved_by, NULL AS resolved_at, NULL AS resolution_note
                 FROM sentry_events e
                 LEFT JOIN sentry_issues i ON i.id = e.issue_id
                 WHERE e.id = ?
                 LIMIT 1",
                [$id]
            ) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 🛡️ FIX-S31-34: اثر انگشت issue برای یافتن رویدادهای مشابه (sentry_issues.fingerprint) */
    public function getIssueFingerprint(int $issueId): string
    {
        if ($issueId <= 0) {
            return '';
        }
        try {
            $row = db()->fetch('SELECT fingerprint FROM sentry_issues WHERE id = ? LIMIT 1', [$issueId]);
            return str_value($row->fingerprint ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 🛡️ FIX-S31-34: خطاهای مشابه = رویدادهای همان اثر انگشت در ۲۴ ساعت اخیر
     * از sentry_events (JOIN روی sentry_issues.fingerprint — ستونِ جدول issues).
     * @return list<\stdClass>
     */
    public function getSimilarErrors(string $fingerprint, int $excludeEventId = 0): array
    {
        if ($fingerprint === '') {
            return [];
        }
        try {
            return db()->fetchAll(
                "SELECT e.id, e.created_at, e.user_id, e.ip_address,
                        JSON_UNQUOTE(JSON_EXTRACT(e.request_context, '$.url')) AS url
                 FROM sentry_events e
                 JOIN sentry_issues i ON i.id = e.issue_id AND i.fingerprint = ?
                 WHERE e.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                   AND e.id <> ?
                 ORDER BY e.created_at DESC
                 LIMIT 10",
                [$fingerprint, $excludeEventId]
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 🛡️ FIX-S31-34: سری روزانهٔ خطاها از sentry_events (سطوح خطامحور
     * error/fatal/critical) — هم‌قرارداد {date,count} نمودار logsdashboard.js؛
     * جایگزین سریِ همیشه-صفرِ error_logs.
     * @return list<array{date: string, count: int}>
     */
    public function getSentryErrorDailySeries(int $days): array
    {
        $days = max(1, min(90, $days));
        try {
            $since = date('Y-m-d 00:00:00', (int)strtotime('-' . ($days - 1) . ' days'));
            $rows = db()->fetchAll(
                "SELECT DATE(created_at) AS d, COUNT(*) AS c
                 FROM sentry_events
                 WHERE created_at >= ? AND level IN ('error','fatal','critical')
                 GROUP BY DATE(created_at) ORDER BY d",
                [$since]
            ) ?: [];
            $map = [];
            foreach ($rows as $r) {
                $map[substr(str_value($r->d), 0, 10)] = (int)$r->c;
            }
            $out = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $d = date('Y-m-d', (int)strtotime('-' . $i . ' days'));
                $out[] = ['date' => $d, 'count' => $map[$d] ?? 0];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 🛡️ FIX-S31-34: خواندن یک کانال اعلان برای اعتبارسنجیِ ارزانِ testChannel.
     */
    public function getNotificationChannel(int $channelId): ?\stdClass
    {
        if ($channelId <= 0 || !$this->tableExists('notification_channels')) {
            return null;
        }
        try {
            return db()->fetch('SELECT id, channel_type, config, is_active, alert_levels FROM notification_channels WHERE id = ? LIMIT 1', [$channelId]) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 🛡️ FIX-S31-34: ذخیرهٔ صادقانهٔ کانال اعلان در notification_channels.
     * اعتبارسنجی ورودی در کنترلر انجام شده؛ اینجا فقط INSERT/UPDATE با
     * پارامترهای bound. گاردِ schema چون دو migration ناسازگار برای این
     * جدول وجود دارد (channel_type/type، با/بدون alert_levels و name).
     *
     * @param array<string, string> $config
     * @param list<string> $alertLevels
     * @return int|null شناسهٔ رکورد ذخیره‌شده یا null در شکست
     */
    public function saveNotificationChannel(int $channelId, string $channelType, array $config, array $alertLevels, string $name = '', bool $isActive = true): ?int
    {
        if (!$this->tableExists('notification_channels')) {
            return null;
        }
        $typeColumn = $this->columnExists('notification_channels', 'channel_type') ? 'channel_type'
            : ($this->columnExists('notification_channels', 'type') ? 'type' : null);
        if ($typeColumn === null) {
            return null;
        }
        $hasLevels = $this->columnExists('notification_channels', 'alert_levels');
        $hasName = $this->columnExists('notification_channels', 'name');
        try {
            $configJson = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
            // 🛡️ FIX-S31-30: کانفیگ کانال (bot_token ربات/URL وب‌هوک/ایمیل) پیش‌تر
            // «متن ساده» در JSON دیتابیس ذخیره می‌شد — نشت DB/بکاپ کنترل کانال
            // اعلان را به مهاجم می‌داد. اکنون با AES-256-CTR و کلید مشتق از APP_KEY
            // (AlertDispatcher::encryptChannelConfig — منبع واحد) رمزنگاری و در
            // خواندن با decrypt مداراگر (پاس‌دادهٔ قدیمی plaintext هم کار می‌کند)
            // باز می‌شود. اگر APP_KEY خالی باشد helper خودش plaintext برمی‌گرداند
            // (با هشدار یک‌باره) — رفتار سازگار.
            $encryptedConfig = \App\Services\Sentry\Alerting\AlertDispatcher::encryptChannelConfig($configJson);
            if (is_string($encryptedConfig) && $encryptedConfig !== '') {
                $configJson = $encryptedConfig;
            }
            $levelsJson = json_encode(array_values($alertLevels), JSON_UNESCAPED_UNICODE) ?: '[]';
            // نام نمایشی — ستون name فقط در اسکیمای قدیمی هست؛ بدون ستون نادیده
            $nameValue = mb_substr(trim($name), 0, 100);
            if ($nameValue === '') {
                $nameValue = $channelType;
            }
            if ($channelId > 0
                && db()->fetch('SELECT id FROM notification_channels WHERE id = ? LIMIT 1', [$channelId]) !== null) {
                $set = "SET `{$typeColumn}` = ?, config = ?, is_active = ?";
                $params = [$channelType, $configJson, $isActive ? 1 : 0];
                if ($hasLevels) {
                    $set .= ', alert_levels = ?';
                    $params[] = $levelsJson;
                }
                if ($hasName) {
                    $set .= ', name = ?';
                    $params[] = $nameValue;
                }
                $params[] = $channelId;
                db()->query("UPDATE notification_channels {$set} WHERE id = ?", $params);
                return $channelId;
            }
            $cols = "`{$typeColumn}`, config, is_active";
            $marks = '?, ?, ?';
            $params = [$channelType, $configJson, $isActive ? 1 : 0];
            if ($hasLevels) {
                $cols .= ', alert_levels';
                $marks .= ', ?';
                $params[] = $levelsJson;
            }
            if ($hasName) {
                $cols .= ', name';
                $marks .= ', ?';
                $params[] = $nameValue;
            }
            return db()->insert("INSERT INTO notification_channels ({$cols}) VALUES ({$marks})", $params);
        } catch (\Throwable $e) {
            @error_log('[LogService] saveNotificationChannel failed: ' . $e->getMessage());
            return null;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // EXTENDED METHODS (مورد نیاز Logger facade)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $context
     * @param string|\Stringable $message (FIX-PSTAN: هم‌عرض با log() — Logger PSR-3 گاهی Stringable می‌فرستد)
     */
    public function logSystem(string $level, string|\Stringable $message, array $context = []): void
    {
        $context['type'] = 'system';
        $this->log($level, $message, $context);
    }

    /** @param array<string, mixed> $metadata */
    public function logActivity(string $action, string $description, ?int $userId = null, array $metadata = []): void
    {
        $context = array_merge($metadata, [
            'type' => 'activity',
            'action' => $action,
            'description' => $description,
            'user_id' => $userId,
        ]);
        $this->log('info', "Activity: {$action} - {$description}", $context);
    }

    /** @param array<string, mixed> $context */
    public function logSecurity(string $type, string $message, string $level = 'warning', array $context = []): void
    {
        $context['type'] = 'security';
        $context['security_type'] = $type;
        $this->log($level, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function logPerformance(string $metric, float $value, array $context = []): void
    {
        $context['type'] = 'performance';
        $context['metric'] = $metric;
        $context['value'] = $value;
        $this->log('info', "Performance: {$metric} = {$value}", $context);
    }

    /** @param array<string, mixed> $metadata */
    public function activity(string $action, string $description, ?int $userId = null, array $metadata = []): void
    {
        $this->info("[activity] {$action}: {$description}", array_merge(['user_id' => $userId], $metadata));
    }
}