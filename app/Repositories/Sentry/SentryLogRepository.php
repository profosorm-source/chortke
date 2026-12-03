<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Contracts\Sentry\SentryLogRepositoryInterface;
use App\Repositories\Sentry\Concerns\QueryTools;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Error Logs (LogController) — تمام
 * متدها عیناً و byte-identical از App\Models\SentryModel منتقل شده‌اند؛ ابزارهای
 * کوئری اشتراکی (checkTableExists/countTableRows/avgTableColumn/…) از Concerns\QueryTools
 * می‌آیند (همان بدنه‌های FIX-CFG073 / FIX-X206 / FIX-X207).
 *
 * Consumers: LogController، SentryAdminController
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryLogRepository implements SentryLogRepositoryInterface
{
    use QueryTools;

    private Database $db;
    private LoggerInterface $logger;

    public function __construct(Database $db, LoggerInterface $logger) {
        $this->db = $db;
        $this->logger = $logger;
    }

    /** @return SentryRows */
    public function getErrorLogs(int $perPage, int $offset): array
    {
        // FIX-X207: جدول error_logs از روز اول خالی ماند (صفر ردیف)؛ خطاهای واقعی محصول
        // در sentry_issues زنده‌اند. خروجی با همان قرارداد ستون‌های ویوهای لاگ alias شد.
        // FIX-CFG073: LIMIT/OFFSET پارامترسازی شد (قبلاً مستقیم در SQL جاسوئی می‌شد).
        $perPage = max(1, min(500, (int)$perPage));
        $offset = max(0, (int)$offset);
        // 🛡️ FIX-S31RR2-E5: tie-breaker روی id برای پایداری صفحه‌بندی — ردیف‌های
        // last_seen هم‌ثانیه در طوفان خطا بین صفحات می‌پریدند (REVIEW-E2 class).
        return $this->db->fetchAll("SELECT id, title AS message, JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.exception_type')) AS exception_type, culprit AS file_path, NULL AS line_number, NULL AS trace, status, UPPER(level) AS level, `count` AS occurrence_count, first_seen AS first_occurred_at, last_seen AS last_occurred_at, (status = 'resolved') AS is_resolved FROM sentry_issues ORDER BY last_seen DESC, id DESC LIMIT ? OFFSET ?", [$perPage, $offset]) ?: [];
    }

    public function findErrorById(int $id): ?\stdClass
    {
        // FIX-X207: جزئیات خطا از sentry_issues (زنده) با همان قرارداد ستون‌های show.php
        if ($id <= 0) return null;
        return $this->db->fetch("SELECT id, title AS message, JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.exception_type')) AS exception_type, culprit AS file_path, NULL AS line_number, NULL AS trace, NULL AS context, status, (status = 'resolved') AS is_resolved, `count` AS occurrence_count, first_seen AS first_occurred_at, last_seen AS last_occurred_at, NULL AS url, NULL AS method, NULL AS user_id, NULL AS ip_address, NULL AS user_agent, NULL AS resolved_by, NULL AS resolved_at, NULL AS resolution_note, UPPER(level) AS level FROM sentry_issues WHERE id = ? LIMIT 1", [$id]) ?: null;
    }

    /** @return SentryRows */
    public function getSimilarErrors(string $message): array
    {
        if (!$this->checkTableExists('error_logs')) return [];
        return $this->db->fetchAll('SELECT id, created_at, user_id, NULL AS ip_address, NULL AS url FROM error_logs WHERE message = ? ORDER BY created_at DESC LIMIT 10', [$message]) ?: [];
    }

    /** @return SentryRows */
    public function getTopErrorLogs(): array
    {
        // FIX-X207: پرتکرارترین خطاها از sentry_issues (زنده) — قرارداد ستون‌های ویو حفظ شد
        if (!$this->checkTableExists('sentry_issues')) return [];
        return $this->db->fetchAll("SELECT id, title AS message, culprit AS file_path, NULL AS line_number, CASE WHEN level IN ('critical','fatal') THEN 'CRITICAL' ELSE UPPER(level) END AS level, `count` AS occurrence_count, last_seen AS last_occurred_at FROM sentry_issues WHERE status != 'resolved' ORDER BY `count` DESC, last_seen DESC LIMIT 10") ?: [];
    }
}
