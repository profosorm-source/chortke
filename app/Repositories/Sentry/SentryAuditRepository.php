<?php

declare(strict_types=1);

namespace App\Repositories\Sentry;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Contracts\Sentry\SentryAuditRepositoryInterface;
use App\Repositories\Sentry\Concerns\QueryTools;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): Repository مسئولیت Audit Trail — تمام متدها عیناً و
 * byte-identical از App\Models\SentryModel منتقل شده‌اند (قراردادهای FIX-CFG070:
 * فیلتر ساخت‌یافته، SQL ثابت، گارد سنی حذف).
 *
 * Consumers: AdvancedAuditTrail
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryAuditRepository implements SentryAuditRepositoryInterface
{
    use QueryTools;

    private Database $db;
    private LoggerInterface $logger;

    public function __construct(Database $db, LoggerInterface $logger) {
        $this->db = $db;
        $this->logger = $logger;
    }

    // ─── FIX-CFG070/071/073: قراردادهای امنیتی مخزن Sentry ───────────────

    /**
     * FIX-CFG070 (یافتهٔ ۰۷۰): کلیدهای مجاز فیلتر audit — هر کلید خارج از این
     * allowlist نادیده گرفته می‌شود و WHERE فقط از قطعات ثابت زیرین ساخته می‌شود.
     */
    private const AUDIT_FILTER_KEYS = ['user_id', 'event', 'category', 'date_from', 'date_to', 'ip_address', 'context_search'];

    /**
     * FIX-CFG070: کف سنی حذف audit_trail — ردیف‌های جوان‌تر از این (روز) با هیچ
     * id صریحی حذف نمی‌شوند؛ حذفِ نادرست/زودهنگامِ ردیهٔ audit بی‌گارد ممنوع است.
     */
    private const AUDIT_DELETE_MIN_AGE_DAYS = 30;

    // --- Audit Trail helpers (DB-backed implementations) ---

    /**
     * FIX-CFG070 (یافتهٔ ۰۷۰): آیا ستون مجازی ایندکس‌شدهٔ context_category موجود است؟
     * (از AdvancedAuditTrail به مخزن منتقل شد — مخزن مالک SQL خودش است.)
     * نتیجه per-process کش می‌شود؛ خطا/غیبت = fallback به عبارت JSON (FIX-R15C).
     */
    private function auditContextCategoryColumnExists(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $row = $this->db->fetch(
                'SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                ['audit_trail', 'context_category']
            );
            $cached = !empty($row);
        } catch (\Throwable) {
            $cached = false; // fallback مسیر JSON قدیمی (FIX-R15C)
        }
        return $cached;
    }

    /**
     * FIX-CFG070 (یافتهٔ ۰۷۰): ساخت WHERE از فیلترهای ساخت‌یافته با قطعات SQL ثابت.
     * قبلاً امضای getAuditCount/searchAuditRecords «string $where» بود — هر رشته‌ای
     * که فراخوان می‌ساخت مستقیم در SQL جاسوئی می‌شد. اکنون: (۱) کلیدها با
     * allowlist (AUDIT_FILTER_KEYS) صافی می‌شوند؛ (۲) قطعات WHERE فقط از این
     * متد و به‌صورت ثابت می‌آیند؛ (۳) همهٔ مقادیر پارامترسازی می‌شوند.
     *
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildAuditWhere(array $filters): array
    {
        $filters = array_intersect_key($filters, array_flip(self::AUDIT_FILTER_KEYS));
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['user_id'])) {
            $where[] = '(at.user_id = ? OR at.actor_id = ?)';
            $params[] = int_value($filters['user_id']);
            $params[] = int_value($filters['user_id']);
        }

        if (!empty($filters['event']) && is_scalar($filters['event'])) {
            // 🛡️ FIX-S31-43: LIKE باید escape شود — % و _ و \\ کاربر، الگو را
            // خراب/گسترده می‌کنند (جست‌وجوی «100%» همهٔ ردیف‌ها را می‌گرفت).
            // 🛡️ FIX-S31-RVA (بازبینی T31): رشتهٔ قبلی PHP «ESCAPE \\\\» متن SQLِ
            // «ESCAPE \\» (دو بک‌اسلش بدون کوتیشن) می‌ساخت — سینتکس‌خطای 1064 در
            // MariaDB/MySQL (ESCAPE فقط رشتهٔ تک‌کاراکتری می‌پذیرد). فرم صحیح در SQL
            // «ESCAPE \'\\\'» است (کوتیشن + یک بک‌اسلش) — با تست PDO تأیید شد.
            $where[] = 'at.event LIKE ? ESCAPE \'\\\\\'';
            $params[] = '%' . $this->escapeLike(str_value($filters['event'])) . '%';
        }

        if (!empty($filters['category']) && is_scalar($filters['category'])) {
            // FIX-R15C (H-20) + FIX-R16B (ITEM 5): category درون context JSON ذخیره
            // می‌شود؛ روی مایگریشن 2026_09_20_0005 از ستون مجازی ایندکس‌شده می‌خوانیم.
            if ($this->auditContextCategoryColumnExists()) {
                $where[] = 'at.context_category = ?';
            } else {
                $where[] = "JSON_UNQUOTE(JSON_EXTRACT(at.context, '$.category')) = ?";
            }
            $params[] = str_value($filters['category']);
        }

        if (!empty($filters['date_from']) && is_scalar($filters['date_from'])) {
            $where[] = 'at.created_at >= ?';
            $params[] = str_value($filters['date_from']);
        }
        if (!empty($filters['date_to']) && is_scalar($filters['date_to'])) {
            // 🛡️ FIX-S31-41 (تکمیل، بازبینی نهایی): بازهٔ نیمه‌باز برای date_to —
            // مقدار «فقط-تاریخ» (YYYY-MM-DD) قبلاً با <= مقایسه می‌شد و کل روزِ
            // آخر را حذف می‌کرد (همان باگ گزارش S31-41 روی مسیر AdvancedAuditTrail).
            // اکنون تاریخِ خالص → < ابتدای روزِ بعد (کل روز آخر شامل می‌شود)؛
            // مقدار تاریخ-زمان (YYYY-MM-DD HH:MM:SS) عیناً با <= اعمال می‌شود.
            $dateTo = trim(str_value($filters['date_to']));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1) {
                $nextDay = date('Y-m-d 00:00:00', (int)strtotime($dateTo . ' +1 day'));
                if ($nextDay !== false) {
                    $where[] = 'at.created_at < ?';
                    $params[] = $nextDay;
                } else {
                    $where[] = 'at.created_at <= ?';
                    $params[] = $dateTo;
                }
            } else {
                $where[] = 'at.created_at <= ?';
                $params[] = $dateTo;
            }
        }

        if (!empty($filters['ip_address']) && is_scalar($filters['ip_address'])) {
            $where[] = 'at.ip_address = ?';
            $params[] = str_value($filters['ip_address']);
        }

        if (!empty($filters['context_search']) && is_scalar($filters['context_search'])) {
            // 🛡️ FIX-S31-43: escape مشابه فیلتر event (context_search روی متن JSON).
            // 🛡️ FIX-S31-RVA (بازبینی T31): همان اصلاح فرم ESCAPE (کوتیشن + بک‌اسلش).
            $where[] = 'at.context LIKE ? ESCAPE \'\\\\\'';
            $params[] = '%' . $this->escapeLike(str_value($filters['context_search'])) . '%';
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * FIX-CFG070 (یافتهٔ ۰۷۰): امضای قدیمی «string $where» حذف شد — SQL فقط با
     * قطعات ثابت همین مخزن ساخته می‌شود؛ ORDER BY هم دیگر قابل‌تزریق نیست
     * (ثابت: created_at DESC).
     *
     * @param array<string, mixed> $filters
     */
    public function getAuditCount(array $filters): int
    {
        [$where, $params] = $this->buildAuditWhere($filters);
        $sql = "SELECT COUNT(*) FROM audit_trail at WHERE {$where}";
        return (int)$this->db->fetchColumn($sql, $params);
    }

    /**
     * FIX-CFG070 (یافتهٔ ۰۷۰): هم‌قرارداد با getAuditCount — فیلتر ساخت‌یافته،
     * SQL ثابت، پارامترسازی کامل، ORDER BY ثابت.
     *
     * @param array<string, mixed> $filters
     * @return SentryRows
     */
    public function searchAuditRecords(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->buildAuditWhere($filters);
        $limit = max(1, min(1000, (int)$limit));
        $offset = max(0, (int)$offset);

        // 🛡️ FIX-S31-14: actor هم join می‌شود — exportToCSV ستون Actor را از
        // actor_email می‌خواند که پیش‌اکنون انتخاب نمی‌شد (همیشه «-»).
        $sql = "SELECT at.*, u.full_name AS user_name, u.email AS user_email,
                       a.full_name AS actor_name, a.email AS actor_email
                FROM audit_trail at
                LEFT JOIN users u ON u.id = at.user_id
                LEFT JOIN users a ON a.id = at.actor_id
                WHERE {$where}
                ORDER BY at.created_at DESC, at.id DESC
                LIMIT ? OFFSET ?";

        $finalParams = $params;
        $finalParams[] = $limit;
        $finalParams[] = $offset;

        return $this->db->fetchAll($sql, $finalParams) ?: [];
    }

    /** @return SentryRows */
    public function getAuditEventsByCategory(string $start, string $end): array
    {
        $sql = "SELECT event, COUNT(*) as total FROM audit_trail WHERE created_at >= ? AND created_at <= ? GROUP BY event ORDER BY total DESC";
        return $this->db->fetchAll($sql, [$start . ' 00:00:00', $end . ' 23:59:59']) ?: [];
    }

    /** @return SentryRows */
    public function getAuditUserActivity(string $start, string $end): array
    {
        $sql = "SELECT user_id, COUNT(*) as total FROM audit_trail WHERE created_at >= ? AND created_at <= ? AND user_id IS NOT NULL GROUP BY user_id ORDER BY total DESC LIMIT 100";
        return $this->db->fetchAll($sql, [$start . ' 00:00:00', $end . ' 23:59:59']) ?: [];
    }

    /** @return SentryRows */
    public function getAuditAccessPatterns(string $start, string $end): array
    {
        $sql = "SELECT ip_address, COUNT(*) as total FROM audit_trail WHERE created_at >= ? AND created_at <= ? GROUP BY ip_address ORDER BY total DESC LIMIT 100";
        return $this->db->fetchAll($sql, [$start . ' 00:00:00', $end . ' 23:59:59']) ?: [];
    }

    /** @return SentryRows */
    public function getAuditFailedOperations(string $start, string $end): array
    {
        // FULLTEXT BOOLEAN MODE بجای LIKE '%...%' — جلوگیری از Full Table Scan
        // بدون + prefix → OR logic (هر کدوم از این واژه‌ها بخوره کافیه)
        $sql = "SELECT * FROM audit_trail
                WHERE created_at >= ? AND created_at <= ?
                AND MATCH(event) AGAINST('failed error reject' IN BOOLEAN MODE)
                ORDER BY created_at DESC LIMIT 200";
        return $this->db->fetchAll($sql, [$start . ' 00:00:00', $end . ' 23:59:59']) ?: [];
    }

    public function deleteOldAuditRecords(string $cutoff): int
    {
        // Physical deletion is restricted; return 0 and log a warning.
        $this->logger->warning('sentry.audit.delete_attempt', ['cutoff' => $cutoff]);
        return 0;
    }

    /** FIX-S27B-F12 (bring-up 2026-09): حذف فقط id-محور — پیاده‌سازی گمشدهٔ قرارداد اینترفیس
     * FIX-CFG070 (یافتهٔ ۰۷۰): گارد سنی حذف — DELETE فقط ردیف‌های قدیمی‌تر از
     * AUDIT_DELETE_MIN_AGE_DAYS را حذف می‌کند (کف سنی سخت، مستقل از cutoff فراخوان)؛
     * ردیف‌های ردشده لاگ می‌شوند و خروجی همان تعداد واقعی حذف است.
     * @param list<int> $ids
     */
    public function deleteAuditRecordsByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn($id): int => (int)$id, $ids),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = $ids;
        $params[] = self::AUDIT_DELETE_MIN_AGE_DAYS;
        $deleted = (int)$this->db->execute(
            "DELETE FROM audit_trail WHERE id IN ({$placeholders}) AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)",
            $params
        );
        if ($deleted < count($ids)) {
            $this->logger->warning('sentry.audit.delete_guard_refused', [
                'requested' => count($ids),
                'deleted' => $deleted,
                'min_age_days' => self::AUDIT_DELETE_MIN_AGE_DAYS,
            ]);
        } else {
            $this->logger->info('sentry.audit.deleted_by_ids', ['count' => $deleted]);
        }
        return $deleted;
    }

    /** @return SentryRows */
    public function getOldAuditRecords(string $cutoff): array
    {
        $sql = "SELECT * FROM audit_trail WHERE created_at < ? ORDER BY created_at ASC LIMIT 1000";
        return $this->db->fetchAll($sql, [$cutoff]) ?: [];
    }

    /** @return ?\stdClass */
    public function getAuditRecordById(int $id): ?\stdClass
    {
        return $this->db->fetch("SELECT * FROM audit_trail WHERE id = ?", [$id]);
    }

    /** @return SentryRows */
    public function getActivityTimeline(?int $userId, int $days): array
    {
        $days = max(1, min(365, $days));
        $params = [];
        $where = '';
        if ($userId !== null) {
            $where = 'AND user_id = ?';
            $params[] = $userId;
        }

        $sql = "SELECT DATE(created_at) as day, COUNT(*) as total FROM audit_trail WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY) {$where} GROUP BY day ORDER BY day ASC";
        array_unshift($params, $days);
        return $this->db->fetchAll($sql, $params) ?: [];
    }

    public function getAuditReportSummary(string $start, string $end): ?\stdClass
    {
        // 🛡️ FIX-S31-14: unique_categories واقعاً محاسبه می‌شود — گزارش انطباق
        // قبلاً 0 می‌خواند (SQL این فیلد را برنمی‌گرداند؛ سرویس (int)0 می‌گرفت).
        // «category» در این دفتر همان event است (نگاشت فیلتر search همین است).
        $sql = "SELECT COUNT(*) as total_events, COUNT(DISTINCT user_id) as unique_users,
                       COUNT(DISTINCT event) as unique_categories
                FROM audit_trail WHERE created_at >= ? AND created_at <= ?";
        return $this->db->fetch($sql, [$start . ' 00:00:00', $end . ' 23:59:59']) ?: null;
    }

    /**
     * @param list<string> $critical
     * @return SentryRows
     */
    public function getAuditCriticalEvents(array $critical, string $start, string $end): array
    {
        if (empty($critical)) return [];
        $placeholders = implode(',', array_fill(0, count($critical), '?'));
        $params = array_merge([$start . ' 00:00:00', $end . ' 23:59:59'], $critical);
        $sql = "SELECT * FROM audit_trail WHERE created_at >= ? AND created_at <= ? AND event IN ({$placeholders}) ORDER BY created_at DESC LIMIT 500";
        return $this->db->fetchAll($sql, $params) ?: [];
    }
}
