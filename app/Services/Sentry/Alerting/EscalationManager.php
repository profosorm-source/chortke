<?php

declare(strict_types=1);

namespace App\Services\Sentry\Alerting;

use App\Models\SentryModel;
use Core\Logger;

/**
 * 📈 EscalationManager - مدیریت Escalation
 */
class EscalationManager
{

    /**
     * FIX-R15C (H-19): cooldown after each escalation, per level (seconds).
     * بدون این، هر runٔ زمان‌بند (پنجرهٔ ۵ دقیقه‌ای) دوباره escalate می‌کرد چون
     * getPendingEscalations() وضعیت 'escalated' را هم برمی‌گرداند و shouldEscalate
     * فقط acknowledged را رد می‌کرد → alert بی‌نهایت.
     */
    private const ESCALATION_COOLDOWN_SECONDS = [
        'critical' => 3600,
        'fatal'    => 3600,
        'error'    => 7200,
        'warning'  => 14400,
        'info'     => 28800,
    ];

    private SentryModel $model;
    private Logger $logger;
    private AlertDispatcher $dispatcher;

    public function __construct(
        SentryModel $model,
        Logger $logger,
        AlertDispatcher $dispatcher
    ) {
        $this->model = $model;
        $this->logger = $logger;
        $this->dispatcher = $dispatcher;
    }

    /**
     * 🔄 Process Escalations
     */
    /**
     * @return list<\stdClass>
     */
    public function processEscalations(): array
    {
        $escalated = [];
        $pendingIssues = $this->model->getPendingEscalations();

        foreach ($pendingIssues as $issue) {
            if ($this->shouldEscalate($issue)) {
                $this->escalateIssue($issue);
                $escalated[] = $issue;
            }
        }

        return $escalated;
    }

    /**
     * آیا این issue باید escalate بشه؟
     * از $issue->level استفاده میشه (ستون level در sentry_issues)
     */
    private function shouldEscalate(\stdClass $issue): bool
    {
        // اگه قبلاً acknowledge شده، escalate نکن
        if (!empty($issue->acknowledged_at) ||
            (isset($issue->status) && $issue->status === 'acknowledged') ||
            !empty($issue->is_acknowledged)) {
            return false;
        }

        // sentry_issues ستون first_seen/last_seen/created_at داره
        $createdAt = $issue->first_seen ?? $issue->created_at ?? null;
        if (!$createdAt) {
            return false;
        }

        $age = time() - strtotime((string)$createdAt);

        // بر اساس level (نه severity) تایم escalation مشخص میشه
        $escalationTime = match($issue->level ?? 'warning') {
            'critical', 'fatal' => 5 * 60,      // 5 دقیقه
            'error'             => 15 * 60,      // 15 دقیقه
            'warning'           => 60 * 60,      // 1 ساعت
            'info'              => 4 * 60 * 60,  // 4 ساعت
            default             => 60 * 60
        };

        if ($age <= $escalationTime) {
            return false;
        }

        // FIX-R15C (H-19): real de-dup — وضعیت escalation آخر در metadata JSONissue
        // ذخیره می‌شود (ستون metadata، بدون تغییر اسکیما). دو گارد:
        //  ۱) سقف level: اگر level از قبل critical/fatal است و escalation قبلی هم همان
        //     level بوده، فقط با «تغییر وضعیت» (occurrence جدید یعنی last_seen جدیدتر از
        //     escalation آخر) دوباره alert می‌دهیم؛ وگرنه همان state کهنه است.
        //  ۲) cooldown: در غیر این صورت بین دو escalation پنجرهٔ حداقلی per-level رعایت می‌شود.
        $meta = [];
        if (!empty($issue->metadata)) {
            $decoded = json_decode((string)$issue->metadata, true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        $lastEscalatedAt = $meta['last_escalated_at'] ?? null;
        if ($lastEscalatedAt !== null) {
            $lastTs = strtotime((string)$lastEscalatedAt);
            if ($lastTs !== false && $lastTs > 0) {
                $level = (string)($issue->level ?? 'warning');
                $cooldown = self::ESCALATION_COOLDOWN_SECONDS[$level] ?? 3600;
                $atCap = in_array($level, ['critical', 'fatal'], true);

                if ($atCap && (string)($meta['last_escalated_level'] ?? '') === $level) {
                    $lastSeen = $issue->last_seen ?? $issue->created_at ?? null;
                    $hasNewState = $lastSeen !== null
                        && ($seenTs = strtotime((string)$lastSeen)) !== false
                        && $seenTs > $lastTs;
                    if (!$hasNewState || (time() - $lastTs) < $cooldown) {
                        return false;
                    }
                } elseif ((time() - $lastTs) < $cooldown) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Escalate — status رو به 'escalated' تغییر بده و level رو بالا ببر
     */
    private function escalateIssue(\stdClass $issue): void
    {
        try {
            $currentLevel = (string)($issue->level ?? 'warning');
            $newLevel = $this->getNextLevel($currentLevel);

            $this->model->escalateIssue((int)$issue->id, $newLevel, $currentLevel);

            $this->dispatcher->dispatch([
                'type' => 'escalation',
                'severity' => $this->mapLevelToSeverity($newLevel),
                'title' => "🚨 Escalated: {$issue->title}",
                'message' => $this->formatEscalationMessage($issue, $currentLevel, $newLevel),
                'metadata' => [
                    'original_level' => $currentLevel,
                    'new_level' => $newLevel,
                    'issue_id' => $issue->id,
                    'age_minutes' => round((time() - strtotime((string)($issue->first_seen ?? $issue->created_at))) / 60),
                ],
            ]);

            // FIX-R15C (H-19): ثبت زمان/levelِ escalation در metadata — بدون این،
            // runٔ بعدیِ زمان‌بند دوباره برای همین issue بی‌نهایت alert می‌فرستاد.
            $this->model->recordIssueEscalationMeta((int)$issue->id, $newLevel);

            $this->logger->warning('Issue escalated', [
                'issue_id' => $issue->id,
                'from' => $currentLevel,
                'to' => $newLevel,
            ]);

        } catch (\Throwable $e) {
            $this->logger->error('Escalation failed', ['issue_id' => $issue->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * ارتقای level: warning → error → critical
     */
    private function getNextLevel(string $current): string
    {
        return match($current) {
            'info'     => 'warning',
            'warning'  => 'error',
            'error'    => 'critical',
            'critical' => 'critical',
            'fatal'    => 'fatal',
            default    => 'error'
        };
    }

    /**
     * map level to alert severity
     */
    private function mapLevelToSeverity(string $level): string
    {
        return match($level) {
            'critical', 'fatal' => 'critical',
            'error' => 'high',
            'warning' => 'medium',
            default => 'low'
        };
    }

    private function formatEscalationMessage(\stdClass $issue, string $oldLevel, string $newLevel): string
    {
        $createdAt = $issue->first_seen ?? $issue->created_at ?? 'unknown';
        $age = is_string($createdAt) ? round((time() - strtotime($createdAt)) / 60) : 0;

        return sprintf(
            "⚠️ Issue escalated from %s to %s\n\nIssue: %s\nAge: %d minutes\nOccurrences: %s\nStatus: Unacknowledged\n\nPlease investigate immediately!",
            strtoupper((string)$oldLevel),
            strtoupper((string)$newLevel),
            $issue->title ?? 'Unknown',
            $age,
            $issue->count ?? 'N/A'
        );
    }

    public function acknowledgeAlert(int $alertId, int $userId, ?string $note = null): bool
    {
        try {
            // 🛡️ FIX-S31-21: نتیجهٔ واقعی منتقل می‌شود — قبلاً خروجی مدل نادیده
            // گرفته می‌شد و همیشه true برمی‌گشت؛ UI «موفق» نشان می‌داد حتی وقتی
            // هشدار وجود نداشت یا به‌روز نشد (مدل اکنون روی system_alerts با
            // affected-rows واقعی کار می‌کند).
            $result = $this->model->acknowledgeAlert($alertId, $userId, $note);
            if ($result) {
                $this->logger->info('Alert acknowledged', ['alert_id' => $alertId, 'user_id' => $userId]);
            } else {
                $this->logger->warning('sentry.alert.acknowledge_noop', ['alert_id' => $alertId, 'user_id' => $userId]);
            }
            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Acknowledge failed', ['alert_id' => $alertId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function autoResolveAlerts(): int
    {
        try {
            $resolved = $this->model->autoResolveErrorAlerts();
            if ($resolved > 0) {
                $this->logger->info("Auto-resolved {$resolved} alerts");
            }
            return $resolved;
        } catch (\Throwable $e) {
            $this->logger->error('Auto-resolve failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getStatistics(): array
    {
        $stats = $this->model->getEscalationStatistics();

        return [
            'total_alerts' => (int)($stats->total_alerts ?? 0),
            'acknowledged' => (int)($stats->acknowledged ?? 0),
            'escalated' => (int)($stats->escalated ?? 0),
            'avg_response_time_minutes' => round(floatval($stats->avg_response_time ?? 0), 2),
        ];
    }
}
