<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;
use App\Contracts\Sentry\SentryEscalationRepositoryInterface;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Escalation و Auto-resolve — تمام
 * متدها عیناً و byte-identical از App\Models\SentryModel منتقل شده‌اند.
 *
 * Consumers: EscalationManager
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryEscalationRepository implements SentryEscalationRepositoryInterface
{
    private Database $db;
    private LoggerInterface $logger;
    private AppSettings $appSettings;

    /** 🛡️ T32-4: AppSettings برای autoResolveErrorAlerts (سوییچ/پنجرهٔ auto-resolve). */
    public function __construct(Database $db, LoggerInterface $logger, AppSettings $appSettings) {
        $this->db = $db;
        $this->logger = $logger;
        $this->appSettings = $appSettings;
    }

    private const ISSUE_ACKNOWLEDGE_FROM = ['unresolved', 'escalated', 'muted', 'acknowledged'];

    // 🛡️ FIX-S31RR2-K (سوراخ CFG071): escalate تنها گذار بدون گارد در خانوادهٔ
    // مخازن بود — resolve/mute/acknowledge همه fail-closed با allowlist هستند
    // ولی escalateIssue هر وضعیتی (حتی resolved/muted) را به escalated برمی‌گرداند
    // و ایسوی حل‌شده را دوباره در چرخهٔ escalation زنده می‌کند. مصرف‌کنندهٔ فعلی
    // (getPendingEscalations) از قبل فقط {unresolved, escalated} برمی‌دارد؛ گارد
    // همان پنجره را بدون تغییر رفتار مسیر زنده پین می‌کند و callerهای آینده
    // (مثل escalateAlert منسوخ) fail-closed می‌شوند.
    private const ISSUE_ESCALATE_FROM = ['unresolved', 'escalated'];

    // --- Escalation Manager helpers ---

    /** @return SentryRows */
    /** @return list<\stdClass> */
    public function getPendingEscalations(): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM sentry_issues WHERE status IN ('unresolved', 'escalated') ORDER BY last_seen DESC LIMIT 200"
        ) ?: [];
    }

    /**
     * Escalate — status رو به 'escalated' تغییر بده و level رو ارتقا بده
     */
    public function escalateIssue(int $id, string $newLevel, string $oldLevel): void
    {
        try {
            // 🛡️ FIX-S31RR2-K: گذار allowlist‌شده — فقط {unresolved, escalated}.
            // قبلاً UPDATE بدون شرطِ وضعیت بود (سوراخ CFG071).
            $current = $this->db->fetchColumn("SELECT status FROM sentry_issues WHERE id = ?", [$id]);
            $currentStatus = is_string($current) ? $current : '';
            if (!in_array($currentStatus, self::ISSUE_ESCALATE_FROM, true)) {
                $this->logger->warning('sentry.issue.transition_refused', [
                    'issue_id' => $id, 'from' => $currentStatus, 'to' => 'escalated',
                ]);
                return;
            }
            $this->db->query(
                "UPDATE sentry_issues SET status = 'escalated', level = ?, updated_at = NOW() WHERE id = ?",
                [$newLevel, $id]
            );
            $this->db->execute(
                "INSERT INTO sentry_issue_events (issue_id, event_type, details, created_at) VALUES (?, ?, ?, NOW())",
                [$id, 'escalation', json_encode(['from_level' => $oldLevel, 'to_level' => $newLevel])]
            );
        } catch (\Throwable $e) {
            $this->logger->error('sentry.escalation.failed', ['issue_id' => $id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * FIX-R15C (H-19): ثبت وضعیت آخرین escalation در metadata JSON ستون metadata
     * (بدون تغییر اسکیما) تا EscalationManager بتواند de-dup/cooldown/سقف-level را
     * اعمال کند و هر runٔ زمان‌بند بی‌نهایت alert نفرستد.
     */
    public function recordIssueEscalationMeta(int $id, string $newLevel): bool
    {
        try {
            $row = $this->db->fetch("SELECT metadata FROM sentry_issues WHERE id = ?", [$id]);
            if (!$row) {
                return false;
            }
            $meta = [];
            if (!empty($row->metadata)) {
                $decoded = json_decode((string)$row->metadata, true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }
            $meta['last_escalated_at'] = date('Y-m-d H:i:s');
            $meta['last_escalated_level'] = $newLevel;
            $meta['escalation_count'] = (int)($meta['escalation_count'] ?? 0) + 1;
            return (bool)$this->db->execute(
                "UPDATE sentry_issues SET metadata = ? WHERE id = ?",
                [json_encode($meta, JSON_UNESCAPED_UNICODE), $id]
            );
        } catch (\Throwable $e) {
            $this->logger->error('sentry.escalation.meta_failed', ['issue_id' => $id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @deprecated Use escalateIssue() — backward compat
     */
    public function escalateAlert(int $id, string $new, string $old): void
    {
        $this->escalateIssue($id, $new, $old);
    }

    /**
     * 🛡️ FIX-S31-21: acknowledge هشدار روی جدولِ درست. لیست هشدارها
     * (getActiveAlerts/EscalationManager) از «system_alerts» می‌آید، اما این
     * متد همان شناسه را روی «sentry_issues» به‌روز می‌کرد — یعنی ردیفِ
     * نامرتبطی تغییر می‌کرد (یا هیچ‌چیز) و هشدار اصلی هرگز تأیید نمی‌شد؛
     * is_active/acknowledged_at هیچ‌وقت پر نمی‌شد و هشدارها تا سقف ۱۰۰ در
     * صفحه انباشته می‌ماندند. منطق قدیمیِ issue-محور با نام دقیق خودش
     * (acknowledgeSentryIssue) حفظ شد تا جریان escalation ایسوها دست‌نخورده بماند.
     */
    public function acknowledgeAlert(int $id, ?int $userId, ?string $note): bool
    {
        if (!$id) {
            return false;
        }

        try {
            $alert = $this->db->fetch("SELECT metadata FROM system_alerts WHERE id = ?", [$id]);
            if (!$alert) {
                return false; // هشدار با این شناسه وجود ندارد — نه ایسو، نه موفقیت کاذب
            }

            $metadata = [];
            if (!empty($alert->metadata)) {
                $decoded = json_decode((string)$alert->metadata, true);
                if (is_array($decoded)) {
                    $metadata = $decoded;
                }
            }
            $metadata['acknowledged_by'] = $userId;
            if ($note !== null && $note !== '') {
                $metadata['acknowledgement_note'] = $note;
            }

            // acknowledged_at + is_active=0 ⇒ از getActiveAlerts (is_active=1)
            // حذف می‌شود و دیگر انباشته نمی‌شود.
            $affected = $this->db->execute(
                "UPDATE system_alerts
                 SET acknowledged_at = NOW(), is_active = 0, metadata = ?
                 WHERE id = ? AND (acknowledged_at IS NULL OR is_active = 1)",
                [json_encode($metadata, JSON_UNESCAPED_UNICODE), $id]
            );
            return $affected > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * FIX-S31-21: نام صادقانه برای جریان قدیمی — تأییدِ «ایسو» (نه هشدار) روی
     * sentry_issues با گارد گذار وضعیت CFG071. قرارداد رفتاری حفظ شد.
     */
    public function acknowledgeSentryIssue(int $id, ?int $userId, ?string $note): bool
    {
        if (!$id) {
            return false;
        }

        try {
            // read existing metadata (if any) and attach acknowledgement note
            // FIX-CFG071: گذار وضعیت allowlist‌شده — acknowledge از resolved مجاز نیست
            // (ایسوی حل‌شده نیازی به تایید ندارد)؛ re-ack روی acknowledged مجاز است (یادداشت).
            $issue = $this->db->fetch("SELECT status, metadata FROM sentry_issues WHERE id = ?", [$id]);
            if (!$issue) {
                return false;
            }

            $currentStatus = is_string($issue->status ?? null) ? $issue->status : '';
            if (!in_array($currentStatus, self::ISSUE_ACKNOWLEDGE_FROM, true)) {
                $this->logger->warning('sentry.issue.transition_refused', [
                    'issue_id' => $id, 'from' => $currentStatus, 'to' => 'acknowledged',
                ]);
                return false;
            }

            $metadata = [];
            if (!empty($issue->metadata)) {
                $decoded = json_decode((string)$issue->metadata, true);
                if (is_array($decoded)) {
                    $metadata = $decoded;
                }
            }

            if ($note !== null) {
                $metadata['acknowledgement_note'] = $note;
            }

            // Update the issue: set acknowledged_at and acknowledged_by (if provided) and mark acknowledged
            if ($userId !== null) {
                $affected = $this->db->execute(
                    "UPDATE sentry_issues SET metadata = ?, acknowledged_at = NOW(), acknowledged_by = ?, status = 'acknowledged', updated_at = NOW() WHERE id = ?",
                    [json_encode($metadata, JSON_UNESCAPED_UNICODE), $userId, $id]
                );
            } else {
                $affected = $this->db->execute(
                    "UPDATE sentry_issues SET metadata = ?, acknowledged_at = NOW(), status = 'acknowledged', updated_at = NOW() WHERE id = ?",
                    [json_encode($metadata, JSON_UNESCAPED_UNICODE), $id]
                );
            }

            return $affected > 0;
        } catch (\Throwable $e) {
            // do not throw here; caller handles logging and user feedback
            return false;
        }
    }

    public function autoResolveErrorAlerts(): int
    {
        // Disabled by default to avoid accidental mass-resolution.
        $enabled = (bool) $this->appSettings->get('sentry.auto_resolve_enabled', false);
        if (!$enabled) {
            $this->logger->info('sentry.auto_resolve.disabled');
            return 0;
        }

        $daysSetting = $this->appSettings->get('sentry.auto_resolve_days', 90);
        $maxCountSetting = $this->appSettings->get('sentry.auto_resolve_max_count', 5);
        $days = is_scalar($daysSetting) && is_numeric((string)$daysSetting) ? (int)$daysSetting : 90;
        $maxCount = is_scalar($maxCountSetting) && is_numeric((string)$maxCountSetting) ? (int)$maxCountSetting : 5;

        try {
            $sql = "UPDATE sentry_issues SET status = 'resolved', updated_at = NOW() WHERE status != 'resolved' AND last_seen < DATE_SUB(NOW(), INTERVAL ? DAY) AND count <= ?";
            return (int) $this->db->execute($sql, [$days, $maxCount]);
        } catch (\Throwable $e) {
            $this->logger->error('sentry.auto_resolve.failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * آمار escalation — خروجی object با کلیدهای مورد انتظار EscalationManager
     */
    public function getEscalationStatistics(): object
    {
        try {
            $row = $this->db->fetch(
                "SELECT
                    COUNT(*) AS total_alerts,
                    SUM(CASE WHEN status = 'acknowledged' THEN 1 ELSE 0 END) AS acknowledged,
                    SUM(CASE WHEN status = 'escalated' THEN 1 ELSE 0 END) AS escalated,
                    COALESCE(AVG(
                        CASE WHEN acknowledged_at IS NOT NULL
                             THEN TIMESTAMPDIFF(MINUTE, created_at, acknowledged_at)
                             ELSE NULL END
                    ), 0) AS avg_response_time
                 FROM sentry_issues"
            );

            return $row ?: (object)[
                'total_alerts' => 0,
                'acknowledged' => 0,
                'escalated' => 0,
                'avg_response_time' => 0,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('sentry.escalation_stats.failed', ['error' => $e->getMessage()]);

            return (object)[
                'total_alerts' => 0,
                'acknowledged' => 0,
                'escalated' => 0,
                'avg_response_time' => 0,
            ];
        }
    }
}
