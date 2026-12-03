<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Contracts\Sentry\SentryErrorRepositoryInterface;
use App\Repositories\Sentry\Concerns\MasksPiiData;
use App\Repositories\Sentry\Concerns\ResolvesRequestId;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Error Monitoring — تمام متدها
 * عیناً و byte-identical از App\Models\SentryModel منتقل شده‌اند؛ قرارداد رفتاری
 * (SQL، پارامترها، گاردها، ماسک PII) بدون هیچ تغییری حفظ شده است.
 *
 * Consumers: SentryErrorMonitor، DashboardService، TrendAnalyzer، SentryAdminController
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryErrorRepository implements SentryErrorRepositoryInterface
{
    use MasksPiiData;
    use ResolvesRequestId;

    private Database $db;
    private LoggerInterface $logger;

    /** 🛡️ T32-4: همان وابستگی‌های SentryModel — requestId برای storeEventRecord. */
    public function __construct(Database $db, LoggerInterface $logger, ?string $requestId = null) {
        $this->db = $db;
        $this->logger = $logger;
        $this->requestId = $requestId;
    }

    /**
     * FIX-CFG071: گذارهای وضعیت مجاز ایسوها — هر UPDATE وضعیت خارج از این نقشه
     * fail-closed رد می‌شود (قبلاً هر متد جهشی به هر وضعیتی می‌توانست بزند).
     */
    private const ISSUE_RESOLVE_FROM = ['unresolved', 'acknowledged', 'escalated', 'muted'];

    private const ISSUE_MUTE_FROM = ['unresolved', 'acknowledged', 'escalated', 'muted'];

    // --- Error Monitoring ---

    public function findExistingIssue(string $fingerprint, string $environment): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT * FROM sentry_issues
             WHERE fingerprint = ?
             AND status != 'resolved'
             AND environment = ?
             ORDER BY id DESC LIMIT 1",
            [$fingerprint, $environment]
        );
    }

    /**
     * 🛡️ FIX-X229 (راند 60): یافتن ایسوی «حل‌شده» با همان fingerprint برای بازگشایی.
     * رصد زندهٔ این راند: findExistingIssue ردیف resolved را نمی‌بیند (فیلتر
     * status != 'resolved') → createIssue → Duplicate entry 1062 روی idx_fingerprint
     * → catch ساکت storeEvent → رخدادِ بازگشتِ باگ کامل دور ریخته می‌شد
     * (نه بازگشایی، نه ردیف جدید، نه رخداد، نه هشدار — کورِ کامل اپراتور).
     */
    public function findReopenableIssue(string $fingerprint, string $environment): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT * FROM sentry_issues
             WHERE fingerprint = ?
             AND status = 'resolved'
             AND environment = ?
             ORDER BY id DESC LIMIT 1",
            [$fingerprint, $environment]
        );
    }

    /**
     * 🛡️ FIX-X229 (راند 60): بازگشایی ایسوی حل‌شده (رفتار regression مثل Sentry واقعی).
     * فقط وضعیت را فلیپ می‌کند و metadata بازگشت را ثبت می‌کند؛ شمارش رخداد تازه
     * بر عهدهٔ updateIssueStatsِ فراخوان است (بدون دوبارشماری). first_seen حفظ می‌شود
     * → پیوستگی تاریخچه و یک ردیف به‌ازای هر ریشهٔ باگ.
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, mixed> $metaPatch
     */
    public function reopenIssue(int $issueId, array $metaPatch = []): bool
    {
        // FIX-CFG071 (یافتهٔ ۰۷۱): بازگشایی فقط از وضعیت resolved مجاز است —
        // قبلاً UPDATE بدون هیچ گارد وضعیتی انجام می‌شد (مصرف‌کنندهٔ درست
        // findReopenableIssue را می‌دید، ولی خودِ مخزن بی‌گارد بود).
        $meta = [];
        try {
            $row = $this->db->fetch("SELECT status, metadata FROM sentry_issues WHERE id = ?", [$issueId]);
            if (!$row) {
                return false;
            }
            $currentStatus = is_string($row->status ?? null) ? $row->status : '';
            if ($currentStatus !== 'resolved') {
                $this->logger->warning('sentry.issue.transition_refused', [
                    'issue_id' => $issueId, 'from' => $currentStatus, 'to' => 'unresolved',
                ]);
                return false;
            }
            if (!empty($row->metadata)) {
                $decoded = json_decode((string)$row->metadata, true);
                if (is_array($decoded)) { $meta = $decoded; }
            }
        } catch (\Throwable) {}
        $meta['regressions'] = (int)($meta['regressions'] ?? 0) + 1;
        $meta['last_regressed_at'] = date('Y-m-d H:i:s');
        unset($meta['muted_until'], $meta['muted_days']); // resolve بر mute مقدم بود و هست
        foreach ($metaPatch as $k => $v) { if (is_string($k) && $v !== null) { $meta[$k] = $v; } }
        // 🛡️ FIX-S31-21: موفقیت از affected rows — (bool)$db->query() روی
        // PDOStatement همیشه true است؛ ردیف ناموجود/بدون تغییر «موفق» گزارش می‌شد.
        $stmt = $this->db->query(
            "UPDATE sentry_issues SET status = 'unresolved', metadata = ? WHERE id = ?",
            [json_encode($meta, JSON_UNESCAPED_UNICODE), $issueId]
        );
        return $stmt->rowCount() > 0;
    }

    /** @param SentryPayload $data */
    public function createIssue(array $data): int
    {
        /**
         * 🛡️ FIX-S31-25: رقابتِ «اولین رخداد هم‌زمان». جست‌وجوی
         * findExistingIssue/findReopenableIssue و INSERT دو فراخوان هم‌زمان
         * هیچ‌کدام ردیفی نمی‌بینند → هر دو INSERT → یکی duplicate-key می‌گرفت و
         * رخدادش گم می‌شد (به‌ویژه در هجوم خطا). با مهاجرت
         * 2026_11_30_0001 (یکتایی روی fingerprint+environment)، INSERT اکنون
         * اتمیک UPSERT است: برندهٔ رقابت ردیف را می‌سازد؛ بازنده count را
         * بالا می‌برد و «همان شناسهٔ» ردیف موجود را دریافت می‌کند (lastInsertId
         * در ON DUPLICATE مقدار ردیف موجود را برمی‌گرداند) — هیچ رخدادی گم
         * نمی‌شود و شمارنده دوبار-شماری نمی‌کند (هر INSERT فقط یک شمارش دارد).
         * پیشین: یکتایی روی fingerprint تنها — همان خطا در staging و production
         * (fingerprint یکسان) به duplicate دائمی تبدیل می‌شد و رخداد production
         * بی‌صدا حذف می‌شد.
         */
        $this->db->query(
            "INSERT INTO sentry_issues (
                fingerprint, level, title, culprit, first_seen, last_seen,
                count, environment, release_version, status, metadata
            ) VALUES (?, ?, ?, ?, NOW(), NOW(), 1, ?, ?, 'unresolved', ?)
            ON DUPLICATE KEY UPDATE
                count = count + 1,
                last_seen = NOW(),
                level = CASE
                    WHEN VALUES(level) = 'critical' THEN 'critical'
                    WHEN VALUES(level) = 'error' AND level != 'critical' THEN 'error'
                    ELSE level
                END",
            [
                // FIX-CFG071: fingerprint هرگز ماسک نمی‌شود (هویت گروه‌بندی/یکتایی)؛
                // عنوان و metadata (مشتقِ پیام استثنا/ورودی کاربر) در مسیر نوشتن ماسک می‌شوند.
                $data['fingerprint'],
                $data['level'],
                $this->maskPii(str_value($data['title'])),
                $data['culprit'],
                $data['environment'],
                $data['release'],
                $this->maskPii((string)json_encode($data['metadata']))
            ]
        );

        $issueId = (int)$this->db->lastInsertId();

        // 🛡️ FIX-S31-RVA (بازبینی T31): روی MariaDB 11.4 رفتار lastInsertId بعد از
        // ON DUPLICATE KEY UPDATEِ «تغییردهنده» ردیفِ موجود بررسی شد (شناسهٔ همان
        // ردیف برمی‌گردد) — اما مسیر updateِ بی‌تغییر (affected=0) و MySQL 8 تضمینی
        // ندارد. اگر ۰ برگشت، شناسهٔ ردیف موجود با کلید یکتای (fingerprint, environment)
        // بازیابی می‌شود تا event به issue_id=0 (یتیم) گره نخورد.
        if ($issueId <= 0) {
            try {
                $row = $this->db->fetch(
                    'SELECT id FROM sentry_issues WHERE fingerprint = ? AND environment = ? LIMIT 1',
                    [$data['fingerprint'], $data['environment']]
                );
                if ($row !== null) {
                    $issueId = (int)$row->id;
                }
            } catch (\Throwable) {
                // خواندن شکست خورد — همان 0 برگردد؛ فراخوان storeEvent خطای خودش را لاگ می‌کند
            }
        }

        return $issueId;
    }

    public function updateIssueStats(int $issueId, string $level): void
    {
        // 🛡️ FIX-X230 (راند 60): «بی‌صدایی N روزه» باید تمام‌شدنی باشد. اگر رخداد تازه‌ای
        // به ایسوی muted برسد و muted_until گذشته باشد، ایسو به unresolved برمی‌گردد
        // (بازگشتِ سکوت‌گرفته). رفتار پیشین: muted ابدی بود — هیچ مسیری به unresolved نمی‌رفت.
        $row = null;
        try {
            $row = $this->db->fetch("SELECT status, metadata FROM sentry_issues WHERE id = ?", [$issueId]);
        } catch (\Throwable) {}
        $meta = [];
        $isMuted = $row !== null && (($row->status ?? '') === 'muted');
        if ($isMuted && !empty($row->metadata)) {
            $decoded = json_decode((string)$row->metadata, true);
            if (is_array($decoded)) { $meta = $decoded; }
        }
        $muteUntil = isset($meta['muted_until']) ? strtotime((string)$meta['muted_until']) : false;
        $muteExpired = $isMuted && $muteUntil !== false && $muteUntil <= time();

        if ($muteExpired) {
            $meta['unmuted_at'] = date('Y-m-d H:i:s');
            unset($meta['muted_until'], $meta['muted_days']);
            $this->db->query(
                "UPDATE sentry_issues
                 SET count = count + 1,
                     last_seen = NOW(),
                     status = 'unresolved',
                     metadata = ?,
                     level = CASE
                         WHEN ? = 'critical' THEN 'critical'
                         WHEN ? = 'error' AND level != 'critical' THEN 'error'
                         ELSE level
                     END
                 WHERE id = ?",
                [json_encode($meta, JSON_UNESCAPED_UNICODE), $level, $level, $issueId]
            );
            return;
        }

        $this->db->query(
            "UPDATE sentry_issues
             SET count = count + 1,
                 last_seen = NOW(),
                 level = CASE
                     WHEN ? = 'critical' THEN 'critical'
                     WHEN ? = 'error' AND level != 'critical' THEN 'error'
                     ELSE level
                 END
             WHERE id = ?",
            [$level, $level, $issueId]
        );
    }

    /** @param SentryPayload $data */
    public function storeEventRecord(array $data): void
    {
        $this->db->query(
            "INSERT INTO sentry_events (
                event_id, request_id, issue_id, level, message, exception_type,
                stack_trace, breadcrumbs, user_context, request_context,
                device_context, tags, extra, environment, release_version,
                user_id, ip_address, user_agent, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $data['event_id'],
                $this->currentRequestId(),
                $data['issue_id'],
                $data['level'],
                // FIX-CFG071 (یافتهٔ ۰۷۱): مسیرهای نوشتن مخزن آخرین خط دفاعی ماسک PII
                // هستند — برخی فراخوان‌ها (مثلاً syncEmergencyLogs) payload را بدون
                // sanitizeData می‌فرستند. message و contextهای JSON ماسک می‌شوند؛
                // event_id/issue_id/fingerprint/ساختارها دست‌نخورده می‌مانند.
                $this->maskPii(str_value($data['message'])),
                $data['exception_type'],
                $this->maskPii(str_value($data['stack_trace'])),
                $this->maskPii(str_value($data['breadcrumbs'])),
                $this->maskPii(str_value($data['user_context'])),
                $this->maskPii(str_value($data['request_context'])),
                $this->maskPii(str_value($data['device_context'])),
                $this->maskPii(str_value($data['tags'])),
                $this->maskPii(str_value($data['extra'])),
                $data['environment'],
                $data['release_version'],
                $data['user_id'],
                $data['ip_address'],
                $this->maskPii(str_value($data['user_agent'])),
            ]
        );
    }

    public function getErrorStats(string $period, string $environment): ?\stdClass
    {
        $dateCondition = match($period) {
            'today' => "DATE(created_at) = CURDATE()",
            'week' => "created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)",
            'month' => "created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)",
            default => "DATE(created_at) = CURDATE()"
        };

        return $this->db->fetch(
            "SELECT
                COUNT(DISTINCT issue_id) as total_issues,
                COUNT(*) as total_events,
                SUM(CASE WHEN level = 'critical' THEN 1 ELSE 0 END) as critical_count,
                SUM(CASE WHEN level = 'error' THEN 1 ELSE 0 END) as error_count,
                SUM(CASE WHEN level = 'warning' THEN 1 ELSE 0 END) as warning_count
             FROM sentry_events
             WHERE {$dateCondition}
             AND environment = ?",
            [$environment]
        );
    }

    public function getUserData(int $userId): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT id, email, full_name FROM users WHERE id = ?",
            [$userId]
        );
    }

    // --- Missing Sentry Dashboard & Issues Methods ---

    /** @return SentryRows */
    public function getTrendingIssues(int $limit = 10): array
    {
        // 🛡️ FIX-S31-43: events_24h قبلاً مقدار ثابت ۱ بود (SELECT *, 1 as events_24h)
        // — «ایسوهای داغ» با هر تعداد رخداد، یکسان دیده می‌شدند و مرتب‌سازی/
        // نمایش ویجت بر دادهٔ ساختگی بود. اکنون شمارش واقعی رخدادهای ۲۴ ساعت
        // اخیرِ هر ایسو (زیرکوئری مرتبط؛ محدود به LIMIT در بیرونی).
        return $this->db->fetchAll(
            "SELECT si.*,
                (SELECT COUNT(*) FROM sentry_events se
                 WHERE se.issue_id = si.id
                   AND se.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) as events_24h
             FROM sentry_issues si
             WHERE si.status != 'resolved'
             ORDER BY si.`count` DESC, si.last_seen DESC LIMIT ?",
            [$limit]
        );
    }

    /** @return SentryRows */
    public function getRecentSentryEvents(int $limit = 20): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM sentry_events ORDER BY created_at DESC LIMIT ?",
            [$limit]
        );
    }

    public function getDailySummary(): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT
                (SELECT COUNT(DISTINCT issue_id) FROM sentry_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) as error_issues,
                (SELECT COUNT(*) FROM sentry_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) as error_events,
                (SELECT COUNT(*) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) as transactions,
                (SELECT COALESCE(AVG(duration), 0) FROM performance_transactions WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)) as avg_response_time"
        );
    }

    public function getPreviousDaySummary(): ?\stdClass
    {
        return $this->db->fetch(
            "SELECT
                (SELECT COUNT(DISTINCT issue_id) FROM sentry_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR) AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)) as error_issues,
                (SELECT COUNT(*) FROM sentry_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR) AND created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)) as error_events"
        );
    }

    /**
     * 🛡️ FIX-S31-19: uptime ثابت true بود — ۲۰٪ از نمره‌ی سلامت (وزن 0.20 در
     * DashboardService) همیشه فرضی؛ حتی در قطعی کامل نمره بالا می‌ماند.
     * اکنون «آپ‌تایم» از داده‌ی واقعی تله‌متری در پنجره‌ی N دقیقه اخیر استخراج
     * می‌شود: نسبت دقایقی که حداقل یک تراکنش موفق (status=ok) ثبت شده به کل
     * دقایقِ دارای هر تراکنشی. اگر هیچ داده‌ای در پنجره نبود (سیستم بی‌ترافیک
     * یا نصب تازه) true برمی‌گردد تا نمره‌ی سلامت «بدون داده» را مجازات نکند —
     * این حالت در DashboardService از طریق total_transactions قابل تشخیص است.
     */
    public function getUptimeStatus(int $minutes = 5): bool
    {
        try {
            $row = $this->db->fetch(
                "SELECT
                    COUNT(DISTINCT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i')) AS minutes_with_traffic,
                    COUNT(DISTINCT CASE WHEN status = 'ok'
                        THEN DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') END) AS minutes_ok
                 FROM performance_transactions
                 WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)",
                [$minutes]
            );
            if ($row === null) {
                return true; // بدون داده — از حیث سلامت خنثی
            }
            $withTraffic = (int)($row->minutes_with_traffic ?? 0);
            if ($withTraffic === 0) {
                return true; // پنجره بدون ترافیک: داده‌ای برای قضاوت نیست
            }
            $minutesOk = (int)($row->minutes_ok ?? 0);
            // حداقل ۹۰٪ دقایقِ دارای ترافیک باید ok بوده باشند
            return ($minutesOk / $withTraffic) >= 0.90;
        } catch (\Throwable $e) {
            return true; // خطای پروب نباید خودش سلامت را صفر کند
        }
    }

    /** @return SentryRows */
    public function getErrorDistributionByLevel(int $hours = 24): array
    {
        return $this->db->fetchAll(
            "SELECT level, COUNT(DISTINCT issue_id) as issues, COUNT(*) as events
             FROM sentry_events
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
             GROUP BY level",
            [$hours]
        );
    }

    /** @return SentryRows */
    public function getErrorTimeSeries(int $periodHours, int $intervalMinutes): array
    {
        // 🛡️ FIX-S31-43: intervalMinutes قبلاً نادیده گرفته می‌شد و سطل همیشه
        // ساعتی (%H:00:00) بود — درخواست‌های ۵/۱۵/۳۰ دقیقه‌ای به نمودار ساعتی
        // فشرده می‌شدند. اکنون سطل‌بندی عمومی با FLOOR(UNIX/interval)*interval
        // برای هر بازه‌ای درست کار می‌کند.
        $interval = max(1, min(1440, (int)$intervalMinutes)) * 60;
        return $this->db->fetchAll(
            "SELECT
                FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(created_at) / ?) * ?) as time_bucket,
                COUNT(*) as count,
                level
             FROM sentry_events
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
             GROUP BY time_bucket, level
             ORDER BY time_bucket ASC",
            [$interval, $interval, $periodHours]
        );
    }

    /** @param SentryFilters $filters */
    public function getIssuesCount(array $filters): int
    {
        $query = "SELECT COUNT(*) FROM sentry_issues i WHERE 1=1";
        $params = [];

        if (!empty($filters['status'])) {
            $query .= " AND i.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['level'])) {
            $query .= " AND i.level = ?";
            $params[] = $filters['level'];
        }

        return (int)$this->db->fetchColumn($query, $params);
    }

    /**
     * @param SentryFilters $filters
     * @return SentryRows
     */
    public function getIssuesPaged(array $filters, int $limit, int $offset): array
    {
        $query = "SELECT i.*, i.count as real_event_count, i.last_seen as last_seen_event
                  FROM sentry_issues i
                  WHERE 1=1";
        $params = [];

        if (!empty($filters['status'])) {
            $query .= " AND i.status = ?";
            $params[] = $filters['status'];
        }

        if (!empty($filters['level'])) {
            $query .= " AND i.level = ?";
            $params[] = $filters['level'];
        }

        // 🛡️ FIX-S31RR2-E1: tie-breaker روی id — مهر‌های ثانیه‌ایِ last_seen در
        // طوفان خطا هم‌کلاس می‌شوند و بدون آن، OFFSET-pagination ردیف را بین
        // صفحات تکرار/حذف می‌کند (هم‌کلاس FIX-S31-41/REVIEW-E2 در audit/log).
        $query .= " ORDER BY i.last_seen DESC, i.id DESC LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll($query, $params);
    }

    public function getIssueWithEvents(int $id, int $limit = 50): ?\stdClass
    {
        $issue = $this->db->fetch(
            "SELECT * FROM sentry_issues WHERE id = ?",
            [$id]
        );
        if (!$issue) return null;

        $events = $this->db->fetchAll(
            "SELECT * FROM sentry_events WHERE issue_id = ? ORDER BY created_at DESC LIMIT ?",
            [$id, $limit]
        );

        $issue->events = $events;
        return $issue;
    }

    public function resolveSentryIssue(int $issueId, ?int $userId, string $note = ''): bool
    {
        // FIX-R36-W3 (F-A19a-02): $userId/$note قبلاً پذیرفته و دور ریخته می‌شدند
        // (resolution بی‌انتساب). اکنون نسبت‌دهی در metadata ثبت می‌شود —
        // همان الگوی acknowledgeAlert/muteSentryIssue (ستون resolved_by در جدول نیست).
        // FIX-CFG071 (یافتهٔ ۰۷۱): گذار وضعیت allowlist‌شده — resolve فقط از
        // {unresolved, acknowledged, escalated, muted}؛ ایسوی resolved دوباره
        // «حل» نمی‌شود و هیچ وضعیت ناشناخته‌ای به resolved نمی‌رود.
        try {
            $row = $this->db->fetch("SELECT status, metadata FROM sentry_issues WHERE id = ?", [$issueId]);
            if (!$row) {
                return false;
            }
            $currentStatus = is_string($row->status ?? null) ? $row->status : '';
            if (!in_array($currentStatus, self::ISSUE_RESOLVE_FROM, true)) {
                $this->logger->warning('sentry.issue.transition_refused', [
                    'issue_id' => $issueId, 'from' => $currentStatus, 'to' => 'resolved',
                ]);
                return false;
            }
            $metadata = [];
            if (!empty($row->metadata)) {
                $decoded = json_decode((string)$row->metadata, true);
                if (is_array($decoded)) {
                    $metadata = $decoded;
                }
            }
            $metadata['resolved_by'] = $userId;
            $metadata['resolved_at'] = date('Y-m-d H:i:s');
            if ($note !== '') {
                $metadata['resolution_note'] = $note;
            }
            return (bool)$this->db->execute(
                "UPDATE sentry_issues SET status = 'resolved', metadata = ?, updated_at = NOW() WHERE id = ?",
                [json_encode($metadata, JSON_UNESCAPED_UNICODE), $issueId]
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function muteSentryIssue(int $issueId, int $days = 7): bool
    {
        // FIX-X228/CFG071 حفظ شد؛ پیاده‌سازی به muteIssueFor منتقل شد تا واحد
        // زمان قابل‌استفاده برای «ساعت/روز/هفته» باشد (FIX-S31-20).
        return $this->muteIssueFor($issueId, max(1, $days) * 86400);
    }

    /**
     * 🛡️ FIX-S31-20: بی‌صدایی با «ثانیه» — واحد اصلی مذاکره با UI. پیش‌تر
     * FILTER_SANITIZE_NUMBER_INT روی «12h» فقط رقم‌ها را نگه می‌داشت (واحد
     * حذف می‌شد) و عدد به‌عنوان «روز» تفسیر می‌شد: mute دوازده‌ساعته ⇒ ۱۲ روز!
     * سقف هم نبود — ورودی دستی می‌توانست ایسو را برای همیشه بی‌صدا کند.
     * سقف اینجا ۳۰ روز است؛ فراخوان‌های قدیمیِ روز-محور از muteSentryIssue می‌آیند.
     */
    public function muteIssueFor(int $issueId, int $seconds): bool
    {
        // 🛡️ FIX-X228 (راند 59): «بی‌صدایی N روزه» قبلاً ادعا بود — فقط status='muted'
        // نوشته می‌شد و هیچ تاریخی ثبت نمی‌شد (پارامتر days دور ریخته می‌شد).
        // اکنون muted_until واقعی در metadata ذخیره می‌شود.
        // FIX-CFG071: گذار وضعیت allowlist‌شده — mute فقط از وضعیت‌های فعال؛
        // ایسوی resolved بی‌صدایی نمی‌شود (بی‌معنی) و re-mute همان muted مجاز است
        // (تمدید پنجره).
        $seconds = max(60, min($seconds, 30 * 86400)); // حداقل ۱ دقیقه، سقف ۳۰ روز
        $row = $this->db->fetch("SELECT status, metadata FROM sentry_issues WHERE id = ?", [$issueId]);
        if (!$row) {
            return false;
        }
        $currentStatus = is_string($row->status ?? null) ? $row->status : '';
        if (!in_array($currentStatus, self::ISSUE_MUTE_FROM, true)) {
            $this->logger->warning('sentry.issue.transition_refused', [
                'issue_id' => $issueId, 'from' => $currentStatus, 'to' => 'muted',
            ]);
            return false;
        }
        $until = date('Y-m-d H:i:s', time() + $seconds);
        $meta = [];
        if (!empty($row->metadata)) {
            $decoded = json_decode((string)$row->metadata, true);
            if (is_array($decoded)) { $meta = $decoded; }
        }
        $meta['muted_until'] = $until;
        $meta['muted_seconds'] = $seconds;
        $stmt = $this->db->query(
            "UPDATE sentry_issues SET status = 'muted', metadata = ? WHERE id = ?",
            [json_encode($meta, JSON_UNESCAPED_UNICODE), $issueId]
        );
        // 🛡️ FIX-S31-21: موفقیت از affected rows — (bool)$db->query() روی
        // PDOStatement همیشه true است حتی وقتی هیچ ردیفی تغییر نکرده.
        return $stmt->rowCount() > 0;
    }

    // --- Trend Analyzer Missing Placeholders ---

    /** @return SentryRows */
    public function getErrorHistoricalData(int $days): array
    {
        $days = max(1, min(365, $days));
        return $this->db->fetchAll(
            "SELECT DATE(created_at) as day, COUNT(DISTINCT issue_id) as issues, COUNT(*) as events
             FROM sentry_events
             WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
             GROUP BY day
             ORDER BY day ASC",
            [$days]
        ) ?: [];
    }

    /** @return SentryRows */
    public function getTopErrorSources(int $limit = 15): array
    {
        return $this->db->fetchAll(
            "SELECT
                exception_type AS source,
                COUNT(*) AS event_count,
                COUNT(DISTINCT issue_id) AS issue_count,
                MAX(created_at) AS last_seen
             FROM sentry_events
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
             AND exception_type IS NOT NULL
             GROUP BY exception_type
             ORDER BY event_count DESC
             LIMIT ?",
            [$limit]
        ) ?: [];
    }

    /** @return SentryRows */
    public function getErrorHotspots(int $days): array
    {
        $days = max(1, min(365, $days));
        // 🛡️ FIX-S31-43: ستون culprit روی sentry_events وجود ندارد (هرگز نوشته
        // هم نمی‌شود) — کوئری قبلی به ستون ناموجود اشاره می‌کرد و نتیجه همیشه
        // خالی/خطا بود. culprit واقعی روی sentry_issues ذخیره می‌شود؛ hotspot
        // با JOIN از همان (و fallback به exception_type رخداد) ساخته می‌شود.
        return $this->db->fetchAll(
            "SELECT COALESCE(NULLIF(si.culprit, ''), se.exception_type, 'unknown') AS hotspot,
                    COUNT(DISTINCT se.issue_id) as issues, COUNT(*) as events
             FROM sentry_events se
             LEFT JOIN sentry_issues si ON si.id = se.issue_id
             WHERE se.created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
             GROUP BY hotspot
             ORDER BY events DESC
             LIMIT 50",
            [$days]
        ) ?: [];
    }
}
