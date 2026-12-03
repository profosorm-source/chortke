<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Contracts\Sentry\SentryAlertRepositoryInterface;
use App\Contracts\Sentry\SentryPerformanceRepositoryInterface;
use App\Repositories\Sentry\Concerns\QueryTools;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Alerting & Rules (و تب «امنیت» پنل
 * Sentry) — تمام متدها عیناً و byte-identical از App\Models\SentryModel منتقل شده‌اند.
 *
 * Consumers: AlertDispatcher، AlertRulesEngine، SentryAdminController، LogController (تنظیمات)
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryAlertRepository implements SentryAlertRepositoryInterface
{
    use QueryTools;

    private Database $db;
    private LoggerInterface $logger;
    private SentryPerformanceRepositoryInterface $performance;

    /** 🛡️ T32-4: p95 (متریک قواعد هشدار) از Repository عملکرد خوانده می‌شود. */
    public function __construct(Database $db, LoggerInterface $logger, SentryPerformanceRepositoryInterface $performance) {
        $this->db = $db;
        $this->logger = $logger;
        $this->performance = $performance;
    }

    // --- Alerting & Rules ---

    public function getLastAlert(string $fingerprint, string $severity): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT created_at
             FROM system_alerts
             WHERE fingerprint = ?
             AND severity = ?
             ORDER BY created_at DESC
             LIMIT 1",
            [$fingerprint, $severity]
        );
    }

    /** @param SentryPayload $data */
    public function storeAlert(array $data): int
    {
        $this->db->query(
            "INSERT INTO system_alerts (
                alert_type, severity, title, message, metadata,
                fingerprint, event_id, environment, is_active
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)",
            [
                $data['type'],
                $data['severity'],
                $data['title'],
                $data['message'],
                json_encode($data['metadata'], JSON_UNESCAPED_UNICODE),
                $data['fingerprint'],
                $data['event_id'],
                $data['environment'],
            ]
        );

        return (int)$this->db->lastInsertId();
    }

    /** @return SentryRows */
    /** @return list<\stdClass> */
    public function getActiveChannels(string $severity): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM notification_channels
             WHERE is_active = 1
             AND (
                 alert_levels IS NULL
                 OR JSON_CONTAINS(alert_levels, ?)
             )",
            [json_encode($severity)]
        );
    }

    public function recordNotificationHistory(int $channelId, int $alertId, string $status): void
    {
        $this->db->query(
            "INSERT INTO notification_history (
                channel_id, alert_id, status, sent_at
            ) VALUES (?, ?, ?, NOW())",
            [$channelId, $alertId, $status]
        );
    }

    public function markAlertAsSent(int $alertId): void
    {
        $this->db->query(
            "UPDATE system_alerts SET is_sent = 1, sent_at = NOW() WHERE id = ?",
            [$alertId]
        );
    }

    /** @return SentryRows */
    public function getActiveAlerts(): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM system_alerts
             WHERE is_active = 1
             AND (is_sent = 0 OR acknowledged_at IS NULL)
             ORDER BY created_at DESC
             LIMIT 100"
        ) ?: [];
    }

    /** @return SentryRows */
    /** @return list<\stdClass> */
    public function getActiveRules(): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM alert_rules WHERE is_active = 1 ORDER BY severity DESC"
        );
    }

    public function getRuleStatus(int $ruleId): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT last_triggered_at FROM alert_rules WHERE id = ?",
            [$ruleId]
        );
    }

    public function updateRuleLastTriggered(int $ruleId): void
    {
        $this->db->query(
            "UPDATE alert_rules SET last_triggered_at = NOW() WHERE id = ?",
            [$ruleId]
        );
    }

    public function getMetricValue(string $type, int $minutes): float
    {
        return match($type) {
            // ─── Error metrics ───
            'error_count' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM sentry_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'critical_errors' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM sentry_events WHERE level IN ('critical', 'fatal') AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Performance metrics ───
            'slow_requests' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM performance_transactions WHERE duration > 1000 AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'avg_response_time' => (float)($this->db->fetchColumn(
                "SELECT COALESCE(AVG(duration), 0) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'p95_response_time' => $this->getP95ResponseTime($minutes),
            'memory_usage' => (float)($this->db->fetchColumn(
                "SELECT COALESCE(AVG(memory_used), 0) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'query_count' => (float)($this->db->fetchColumn(
                "SELECT COALESCE(AVG(query_count), 0) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'similar_queries' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM performance_transactions WHERE JSON_LENGTH(issues) > 0 AND JSON_SEARCH(issues, 'one', 'n_plus_one_query', null, '\$[*].type') IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Security metrics ───
            // 🛡️ FIX-X354 (89-d): ستون‌های event_type/severity در security_logs هرگز
            // وجود نداشتند (شِمای واقعی: id, user_id, level, message, ip_address,
            // created_at) → هر دو متریک روی هر فراخوانی Exception می‌دادند و موتور
            // هشدار (AlertRulesEngine/AlertDispatcher) مقادیر این قواعد را هرگز
            // نمی‌دید. معادل واقعی با ستون‌های موجود:
            //   failed_login   → پیام «ورود ناموفق» (AuthService با level=WARNING می‌نویسد؛
            //                    فیلتر سطح حذف شد چون این رویدادها WARNING هستند نه danger)
            //   suspicious_ips → پیام «محدودسازی نرخ» (RateLimitMiddleware) — نزدیک‌ترین
            //                    معنای «IP مسدودشده»: شمارش DISTINCT ip_address
            // (همان دو پیشوند پیامی که تب «امنیت» پنل ادمین هم استفاده می‌کند)
            //
            // 🛡️ T32-3 (بدهی FIX-S31-31c بسته شد): شمارش حالا بر کد رویداد ثابت
            // (security_logs.event_code از مایگریشن 2026_11_30_0003) است —
            // ایندکس‌دار (idx_seclogs_event_code_time) و مستقل از جمله‌بندی پیام.
            // fallback پیامی فقط ردیف‌های گذار (نوشته‌شده پیش از کد، هنوز NULL)
            // را پوشش می‌دهد؛ پس از چرخش retention (۹۰ روز) قابل حذف است.
            'failed_login' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM security_logs
                 WHERE (event_code = 'failed_login'
                        OR (event_code IS NULL AND message LIKE 'ورود ناموفق%'))
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'suspicious_ips' => (float)($this->db->fetchColumn(
                "SELECT COUNT(DISTINCT ip_address) FROM security_logs
                 WHERE (event_code = 'rate_limit'
                        OR (event_code IS NULL AND message LIKE 'محدودسازی نرخ%'))
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── User metrics ───
            'active_users' => (float)($this->db->fetchColumn(
                "SELECT COUNT(DISTINCT user_id) FROM user_sessions WHERE last_activity >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Queue/DLQ metrics ───
            // 🛡️ FIX-S31-31 (تکمیل، بازبینی نهایی): سه سنجهٔ صف هم‌اکنون پنجرهٔ
            // زمانی قانونِ هشدار را می‌گیرند (پارامتر $minutes) — قبلاً شمارشِ
            // کل-تاریخخی، قانون «> N مورد» را با انباشت قدیمی همیشه فعال می‌کرد.
            // failed_at برای failed_jobs و updated_at برای outbox (هم‌ستونِ
            // HealthCheckService::probeDLQ/probeOutbox).
            'failed_jobs' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM failed_jobs WHERE failed_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'queue_dlq' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM failed_jobs WHERE failed_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'dlq_size' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM outbox_events WHERE status = 'failed' AND updated_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Database health metrics ───
            'database_health' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM sentry_events WHERE level IN ('error','critical','fatal')
                 AND message LIKE '%database%'
                 AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'db_slow_queries' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM performance_transactions WHERE slow_queries_count > 0
                 AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Financial anomaly metrics ───
            'wallet_anomalies' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM sentry_events WHERE message LIKE '%[ANOMALY]%wallet%'
                 AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),
            'payment_failures' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM payment_logs WHERE status = 'failed'
                 AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Fraud metrics ───
            'fraud_score_high' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM fraud_analytics WHERE risk_score >= 75
                 AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            ) ?: 0),

            // ─── Saga metrics ───
            // 🛡️ FIX-R31R2 (پایین): پنجرهٔ stuck_sagas حالا از آرگومان $minutesِ قانون
            // می‌آید (قبلاً ثابت ۳۰ دقیقه بود و قاعده‌ای با پنجرهٔ متفاوت را نادیده
            // می‌گرفت) + شاخص مادام‌العمر 'started' از شمارش خارج شد — فقط ردیف
            // «غیرپایانی و قدیمی‌تر از پنجره» گیرکرده تلقی می‌شود (هم‌الگوی
            // probeSaga در HealthCheckService).
            'stuck_sagas' => (float)($this->db->fetchColumn(
                "SELECT COUNT(*) FROM saga_executions WHERE status IN ('started','running','failed','compensation_failed')
                 AND updated_at <= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [max(1, $minutes)]
            ) ?: 0),

            default => 0.0,
        };
    }

    // ─── Security Tab (تب «امنیت» پنل Sentry) ───

    /**
     * 🛡️ R89-d: آخرین رویدادهای امنیتی برای تب «امنیت» پنل Sentry.
     * SQL خامِ پیشین در SentryAdminController::security() (راند ۷۶) به اینجا
     * منتقل شد — کنترلرها نباید SQL خام داشته باشند (گیت no-raw-SQL).
     * ستون‌ها عیناً همان قرارداد ویو security.php است؛ ترتیب: id نزولی.
     *
     * @return SentryRows
     */
    public function getRecentSecurityLogs(int $limit = 100): array
    {
        // FIX-X355 (ریشهٔ واقعی): خروجی این متد در کنترلر از normalizeViewData()
        // عبور می‌کند که هر آبجکتی را بازگشتی به آرایه می‌کاهد؛ پس قراردادِ
        // واقعی ویو «آرایه» است (ویو با دسترسی null-safe آرایه‌ای می‌خواند).
        // cast اضافه به آبجکت فقط علامت را جابه‌جا می‌کرد، ریشه را نمی‌بست.
        return $this->db->table('security_logs')
            ->select('id', 'user_id', 'level', 'message', 'ip_address', 'created_at')
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get() ?: [];
    }

    /**
     * 🛡️ R89-d: آمار تب «امنیت» — کلیدها: day/week/failed_logins/rate_limit/total.
     * معناشناسی عیناً همان SQL پیشین کنترلر است: DATE_SUB(NOW(), INTERVAL n DAY)
     * و دو پیشوند پیام فارسی «ورود ناموفق» / «محدودسازی نرخ» (بایت‌به‌بایت همان
     * رشته‌ها) تا خروجی ویو security.php بدون هیچ تغییری معتبر بماند.
     *
     * @return array{day: int, week: int, failed_logins: int, rate_limit: int, total: int}
     */
    public function getSecurityLogStats(): array
    {
        // QueryBuilder mutable است؛ برای هر شمارش نمونهٔ تازه ساخته می‌شود.
        // پیشوند LIKE با binding عبور می‌کند (تلویزاً از ورودی کاربر نمی‌آید —
        // ثابت سورس‌کد است) و INTERVAL ? DAY در SafeExpression پشتیبانی می‌شود.
        $logs = fn (): \Core\QueryBuilder => $this->db->table('security_logs');

        return [
            'day'           => $logs()
                ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', [1])
                ->count(),
            'week'          => $logs()
                ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', [7])
                ->count(),
            // 🛡️ T32-3: شمارش بر کد رویداد ثابت + fallback پیامی برای ردیف‌های گذار
            'failed_logins' => $logs()
                ->whereRaw(
                    "(event_code = 'failed_login' OR (event_code IS NULL AND message LIKE 'ورود ناموفق%'))",
                    []
                )
                ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', [1])
                ->count(),
            'rate_limit'    => $logs()
                ->whereRaw(
                    "(event_code = 'rate_limit' OR (event_code IS NULL AND message LIKE 'محدودسازی نرخ%'))",
                    []
                )
                ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', [1])
                ->count(),
            'total'         => $logs()->count(),
        ];
    }

    /** @return SentryRows */
    public function getNotificationChannelsForSettings(): array
    {
        if (!$this->checkTableExists('notification_channels')) return [];
        // 🛡️ FIX-R31R2 (N7 — تحمل دو اسکیمای ناسازگار): دو مایگریشن ناسازگار
        // notification_channels وجود دارد (2026_06_10_0029 با channel_type/
        // alert_levels؛ 2026_06_16_0002 فقط type/name). مسیر نوشتن
        // saveNotificationConfig برای هر دو شِما گارد دارد ولی این SELECT خواندن
        // مستقیم بود ⇒ روی استقرارِ فقط-با-اسکیمای دوم، صفحهٔ تنظیمات ۵۰۰ می‌شد.
        // هم‌الگوی getAlertRulesForSettings: try/catch + بازگشت خالی (صادقانه
        // «کانالی برای نمایش نیست» نه خطای صفحه).
        try {
            // 🛡️ FIX-E2E-F3 (کمپین E2E 30/31/32 — یافتهٔ F3): مایگریشن
            // 2026_12_03_0002 ستون name را اضافه کرد و LogService از قبل
            // نام فرم را ذخیره می‌کند (گارد $hasName) — اما این SELECT همچنان
            // channel_type را به‌عنوان نام نشان می‌داد. اگر ستون name موجود است
            // نام واقعی (با fallback صادقانه به channel_type برای ردیف‌های
            // پیش از مایگریشن) خوانده می‌شود؛ اگر نیست رفتار قبلی حفظ می‌شود.
            $hasName = false;
            try {
                $hasName = (bool)$this->db->fetch(
                    "SELECT 1 FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_channels' AND COLUMN_NAME = 'name' LIMIT 1"
                );
            } catch (\Throwable $columnProbeEx) {
                $hasName = false;
            }
            $nameExpr = $hasName
                ? "COALESCE(NULLIF(TRIM(name), ''), channel_type) AS channel_name"
                : "channel_type AS channel_name";
            return $this->db->fetchAll("SELECT id, channel_type, {$nameExpr}, config, is_active, alert_levels, created_at FROM notification_channels ORDER BY id DESC") ?: [];
        } catch (\Throwable $schemaEx) {
            // اسکیمای جایگزین: ستون‌های type/name بدون alert_levels — قاعده‌ای نمی‌توان
            // ساخت ولی فهرستِ کانال‌ها صادقانه نمایش داده می‌شود (فعال/غیرفعال).
            try {
                return $this->db->fetchAll("SELECT id, type AS channel_type, name AS channel_name, config, is_active, NULL AS alert_levels, created_at FROM notification_channels ORDER BY id DESC") ?: [];
            } catch (\Throwable $fallbackEx) {
                $this->logger->warning('sentrymodel.channels_for_settings_failed', [
                    'error' => $fallbackEx->getMessage(),
                ]);
                return [];
            }
        }
    }

    /** @return SentryRows */
    public function getAlertRulesForSettings(): array
    {
        if (!$this->checkTableExists('alert_rules')) return [];
        return $this->db->fetchAll("SELECT id, rule_name, `condition`, threshold_value AS threshold, time_window_minutes AS time_window, severity, is_active, NULL AS last_triggered_at, created_at FROM alert_rules ORDER BY id DESC") ?: [];
    }

    /**
     * FIX-X89: toggle واقعی وضعیت قاعدهٔ هشدار در DB.
     * پیش از این کنترلر فقط لاگ می‌نوشت و success برمی‌گرداند (no-op گمراه‌کننده)
     * و از آن بدتر، endpoint اصلاً روت نداشت → دکمهٔ UI همیشه می‌شکست.
     */
    public function toggleAlertRule(int $ruleId, bool $isActive): bool
    {
        if (!$this->checkTableExists('alert_rules')) return false;
        if ($ruleId <= 0) return false;
        // 🛡️ FIX-S31-21: قبلاً $affected >= 0 همیشه true بود (execute فقط روی
        // خطا -1/منفی برمی‌گرداند) — ردیف ناموجود «موفق» گزارش می‌شد. اکنون:
        // ردیف ناموجود ⇒ false؛ تغییر هم‌ارزش (idempotent) ⇒ true؛ وگرنه
        // حاصل واقعی affected rows.
        $current = $this->db->fetch("SELECT is_active FROM alert_rules WHERE id = ?", [$ruleId]);
        if ($current === null) {
            return false;
        }
        $currentActive = (int)($current->is_active ?? 0) === 1;
        if ($currentActive === $isActive) {
            return true; // هم‌ارزش — عملیات idempotent موفق است
        }
        $affected = $this->db->execute(
            "UPDATE alert_rules SET is_active = ? WHERE id = ? AND is_active <> ?",
            [$isActive ? 1 : 0, $ruleId, $isActive ? 1 : 0]
        );
        return $affected > 0;
    }

    /** @return SentryRows */
    public function getActiveAlertsForDashboard(): array
    {
        if (!$this->checkTableExists('system_alerts')) return [];
        return $this->db->fetchAll("SELECT id, severity, title, message, created_at FROM system_alerts WHERE is_active = 1 ORDER BY created_at DESC LIMIT 10") ?: [];
    }
    /**
     * 🛡️ T32-4 (SPLIT-7REPOS): p95 مالکِ SentryPerformanceRepository است. این پل
     * خصوصی فقط برای حفظ بدنهٔ byte-identical متد getMetricValue اضافه شد (فراخوانی
     * $this->getP95ResponseTime(...) در آن بدون هیچ تغییری باقی مانده است).
     */
    private function getP95ResponseTime(int $minutes = 60): float
    {
        return $this->performance->getP95ResponseTime($minutes);
    }
}
