<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Score\ScoreCommandService;
use App\Services\Score\ScoreDomainPolicy;
use App\Services\Score\ScoreQueryService;

/**
 * Unified Score Service (Facade)
 * 
 * This service acts as a backward-compatible Facade for the new CQRS-based Score System.
 * It delegates write operations to ScoreCommandService and read operations to ScoreQueryService.
 */
class ScoreService
{


    private ScoreCommandService $commandService;
    private ScoreQueryService $queryService;
    private \Core\Database $db;
    /** FIX-X68: برای ابطال فوری کش امتیاز پس از اصلاح ادمین */
    private \Core\Cache $cache;
    /** FIX-X360: مدلِ امتیاز برای خوانندهٔ unionِ رویدادها (لجر اصلی + legacy) */
    private ?\App\Models\Score $scoreModel;

    public function __construct(
        ScoreCommandService $commandService,
        ScoreQueryService $queryService,
        \Core\Database $db,
        \Core\Cache $cache,
        ?\App\Models\Score $scoreModel = null
    ) {
        $this->commandService = $commandService;
        $this->queryService = $queryService;
        $this->db = $db;
        $this->cache = $cache;
        $this->scoreModel = $scoreModel;
    }

    /**
     * Delegates delta application to the Command service (Write Model)
     * 
     * 🛡️ M-2 Fix: اضافه شدن idempotencyKey برای پشتیبانی از Idempotency داخل CommandService
     */
    /** @param array<string, mixed> $meta */
    public function applyDelta(string $entityType, int $entityId, string $domain, float $delta, string $source, array $meta = [], ?string $idempotencyKey = null, ?float $deltaCap = 100.0): bool
    {
        // 🛡️ FIX-R48-N4: عبور cap اختیاری به لایهٔ فرمان (پیش‌فرض ±۱۰۰ برای
        // همهٔ فراخوان‌های موجود حفظ می‌شود؛ فقط مسیرهای سیاست‌محور null می‌دهند).
        return $this->commandService->applyDelta($entityType, $entityId, $domain, $delta, $source, $meta, $idempotencyKey, $deltaCap);
    }

    /**
     * Delegates score reading to the Query service (Read Model)
     */
    public function getScore(string $entityType, int $entityId, string $domain): float
    {
        return $this->queryService->getScore($entityType, $entityId, $domain);
    }

    /**
     * 🛡️ X363 (راند ۹۲): الحاق اتمیک دسته‌دلتاها به لجر — دیلیگیت به
     * ScoreCommandService::applyDeltaBatch (یک تراکنش برای همهٔ appendها؛
     * redis-cache فقط پس از COMMIT و دقیقاً یک‌بار).
     *
     * @param list<array<string, mixed>> $deltas
     * @return array{success: bool, results: list<bool>, skipped: list<int>, batch_skipped: bool}
     */
    public function applyDeltaBatch(array $deltas, ?string $batchKey = null): array
    {
        return $this->commandService->applyDeltaBatch($deltas, $batchKey);
    }

    // =====================================================================
    // Score Management API — مورد نیاز توسط ScoreManagementController
    // مدل: effective = raw + Σ(active adjustments)
    // =====================================================================

    /**
     * بارگذاری کاربر به‌همراه امتیاز fraud خام برای صفحه مدیریت امتیاز.
     */
    public function getUserForScoreManagement(int $userId): ?object
    {
        return $this->db->fetch(
            "SELECT id, username, email, full_name, fraud_score, role
             FROM users WHERE id = ?",
            [$userId]
        );
    }

    /**
     * امتیاز risk خام دامنه‌ی task از projection.
     */
    public function getTaskRawRisk(int $userId): float
    {
        return (float) $this->db->fetchColumn(
            "SELECT score FROM user_scores WHERE user_id = ? AND domain = 'task'",
            [$userId]
        );
    }

    /**
     * امتیاز مؤثر = raw + مجموع اصلاح‌های فعال (active و منقضی‌نشده).
     */
    public function getEffectiveScore(int $userId, string $domain, float $raw): float
    {
        $sum = (float) $this->db->fetchColumn(
            "SELECT COALESCE(SUM(score_adjustment), 0)
             FROM user_score_adjustments
             WHERE user_id = ? AND domain = ? AND status = 'active'
               AND (expires_at IS NULL OR expires_at > NOW())",
            [$userId, $domain]
        );
        // 🛡️ FIX-R50-N17 (راند ۵۰ — یافتهٔ N17): مجموع اصلاح‌های فعال، خاموش روی raw
        // اعمال می‌شد — T27-14 فقط «تک‌اصلاح» را هنگام ثبت مهار می‌کند و چند اصلاحِ
        // فعالِ هم‌جهت می‌توانستند امتیاز مؤثر را از کرانهٔ دامنه بیرون ببرند
        // (مثلاً fraud=125). خروجی نهایی از تک‌منبعِ سیاست دامنه‌ها مهار می‌شود —
        // همان‌قراردادی که listener و rebuild رعایت می‌کنند.
        return \App\Services\Score\ScoreDomainPolicy::clamp($domain, $raw + $sum);
    }

    /**
     * لیست اصلاح‌های فعال یک کاربر برای یک دامنه.
     */
    /** @return list<\stdClass> */
    public function getActiveAdjustments(int $userId, string $domain): array
    {
        return $this->db->fetchAll(
            "SELECT id, domain, score_adjustment, operation, reason, created_by,
                    created_at, expires_at
             FROM user_score_adjustments
             WHERE user_id = ? AND domain = ? AND status = 'active'
               AND (expires_at IS NULL OR expires_at > NOW())
             ORDER BY created_at DESC",
            [$userId, $domain]
        );
    }

    /**
     * رویدادهای اخیر امتیاز کاربر.
     *
     * 🛡️ FIX-X360 (راند ۹۱): مسیرِ پنل ادمین (ScoreManagementController) قبلاً فقط
     * دفترِ موازیِ legacy (user_score_events — فقط اصلاحات ادمین) را می‌دید و به
     * لجرِ اصلی (score_events) کور بود. خواننده به unionِ Score::getRecentEvents
     * منتقل شد تا ادمین همهٔ رویدادها را ببیند؛ ستون‌ها با alias به قرارداد ویو
     * (source/meta_json) هم‌سان شده‌اند + ستون origin برای تفکیک منبع.
     * شاخهٔ fallback فقط برای ساختِ دستیِ بدون مدل (سازگاری) حفظ شده است.
     */
    /** @return list<\stdClass> */
    public function getRecentScoreEvents(int $userId, int $limit = 50): array
    {
        $limit = max(1, min(500, (int)$limit));
        if ($this->scoreModel !== null) {
            return $this->scoreModel->getRecentEvents($userId, $limit);
        }
        return $this->db->fetchAll(
            "SELECT id, domain, source, delta, meta_json, created_at
             FROM user_score_events
             WHERE user_id = ?
             ORDER BY created_at DESC
             LIMIT {$limit}",
            [$userId]
        );
    }

    /**
     * ثبت اصلاح امتیاز دستی توسط ادمین + ثبت رویداد ledger.
     * operation: add|subtract|set
     * @return array<string, mixed>
     */
    public function createAdjustment(
        int $userId,
        string $domain,
        string $operation,
        float $value,
        string $reason,
        ?string $expiresAt = null,
        ?int $adminId = null
    ): array {
        if (!in_array($domain, ['fraud', 'task'], true)) {
            return ['success' => false, 'message' => 'دامنه امتیاز نامعتبر است.'];
        }

        // محاسبه‌ی دلتای امضا‌دار
        switch ($operation) {
            case 'add':
            case 'subtract':
                // T27-14: سقف مقدار تک‌اصلاح = پهنای بازهٔ مجاز دامنه (ورودی بی‌کران رد می‌شود)
                [$bFloor, $bCap] = ScoreDomainPolicy::bounds($domain);
                if (!is_finite($value) || abs($value) > ($bCap - $bFloor)) {
                    return ['success' => false, 'message' => 'مقدار اصلاح از سقف مجاز دامنه بیشتر است.'];
                }
                $delta = $operation === 'add' ? abs($value) : -abs($value);
                break;
            case 'set':
                // 🛡️ X362 (راند ۹۲): تغییر معناشناسی — لنگرِ «set» از Redis/پروجکشن
                // به «حقیقت لجر» منتقل شد. تا دیروز raw = getScore (کش/پروجکشن که
                // ممکن است عقب باشد) بود و فقط یک overlay «active» ثبت می‌شد؛
                // یعنی پس از rebuild لجر، اثر set از بین می‌رفت و اگر overlay
                // هم فعال می‌ماند، دوبار-اعمالی (لجر + overlay) ممکن بود.
                // اکنون: پایهٔ raw = SUM(delta) لجر؛ هدف با ScoreDomainPolicy::clamp
                // مهار می‌شود و applySystemSet یک ردیف لجر reason='admin_set'
                // با metadata.target می‌نویسد که هم پروجکشن زندهٔ listener و
                // هم replay دوباره‌سازی آن را لنگر مطلق می‌خوانند.
                // ردیف user_score_adjustments با status='applied' ثبت می‌شود
                // (نه active) تا هرگز در Σ(adjustments فعال) ننشیند — چون دلتای
                // آن همین‌جا در لجر ماده‌ای شده است. ناوردای نتیجه:
                //   effective = replay/پروجکشن (=target) + Σ(active) = target
                //   (Σ(active) برای set = 0 — overlay دیگری اضافه نشده)
                $raw = $this->scoreModel !== null
                    ? $this->scoreModel->getDomainScore($userId, $domain)
                    : $this->getScore('user', $userId, $domain);
                $clampedTarget = ScoreDomainPolicy::clamp($domain, $value);
                $delta = $clampedTarget - $raw;
                break;
            default:
                return ['success' => false, 'message' => 'عملیات نامعتبر است.'];
        }

        // 🛡️ X362: وضعیت ردیف — add/subtract مثل قبل 'active' (overlay واقعی)،
        // اما set باید 'applied' باشد: دلتای آن به‌صورت reason='admin_set' در
        // لجر score_events لنگر شده و اگر 'active' می‌ماند، خوانندهٔ overlay
        // (RiskDecisionService::effectiveFraudScore / getEffectiveScore) آن را
        // دوباره روی raw جمع می‌زد (دوبار-اعمالی). کوئری‌های ابطال
        // (revokeScoreAdjustment) با گارد status='active' کار می‌کنند، پس
        // ردیف‌های 'applied' به‌طور طبیعی از ابطال-by-status مستثنا می‌مانند.
        $status = $operation === 'set' ? 'applied' : 'active';

        // P2-7 FIX (P2 queue — subbatch-2 audit): سه نوشتار (adjustments → لنگر
        // لجرِ set → events) بدون تراکنش بود — شکستِ لنگر یا events، ردیف
        // adjustment یتیم و دو دفترِ ناهم‌راستا به‌جا می‌گذاشت (کامنت X362
        // می‌گفت ردیف‌های بعدی «نباید نوشته شوند» ولی کد فقط return می‌کرد).
        // اکنون همه‌یا‌هیچ: اگر applySystemSet داخلی‌تر rollback کند (الگوی
        // no-op تو در تو)، ما هم rollback/خروجِ امن داریم.
        $this->db->beginTransaction();
        try {
            $ok = $this->db->execute(
                "INSERT INTO user_score_adjustments
                    (user_id, score_adjustment, operation, reason, domain, created_by, status, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$userId, $delta, $operation, $reason, $domain, $adminId, $status, ($expiresAt !== '' ? $expiresAt : null)]
            );

            if (!$ok) {
                throw new \RuntimeException('خطا در ثبت اصلاح امتیاز.');
            }

            $adjustmentId = (int) $this->db->lastInsertId();

            // 🛡️ X362: فقط برای set — لنگر لجری هدف. اگر لنگر شکست بخورد،
            // ردیف legacy و کش نباید نوشته شوند (دو دفتر با هم ناهم‌راستا می‌شدند).
            if ($operation === 'set') {
                $anchored = $this->commandService->applySystemSet(
                    $userId,
                    $domain,
                    $clampedTarget ?? $value,
                    'admin_set',
                    ['admin_id' => $adminId, 'reason' => $reason, 'adjustment_id' => $adjustmentId]
                );
                if (!$anchored || !$this->db->inTransaction()) {
                    // applySystemSet در مسیر شکستِ داخلی ممکن است کل تراکنش
                    // بیرونی را rollback کرده باشد (nested no-op) — در هر دو حالت
                    // نتیجه باید «هیچ» باشد، نه دو دفترِ ناهم‌راستا.
                    if ($this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'خطا در لنگرگذاری لجر امتیاز (set).'];
                }
            }

            // ثبت رویداد برای ledger
            $eventOk = $this->db->execute(
                "INSERT INTO user_score_events (user_id, domain, source, delta, meta_json)
                 VALUES (?, ?, 'admin_adjustment', ?, ?)",
                [
                    $userId,
                    $domain,
                    $delta,
                    json_encode(
                        ['operation' => $operation, 'reason' => $reason, 'admin_id' => $adminId, 'adjustment_id' => $adjustmentId],
                        JSON_UNESCAPED_UNICODE
                    ),
                ]
            );

            if (!$eventOk) {
                throw new \RuntimeException('خطا در ثبت رویداد اصلاح امتیاز.');
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            logger()->error('score.adjustment.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'ثبت اصلاح امتیاز ناموفق بود.'];
        }

        // FIX-X68: ابطال فوری کش redis (هش score:user:{id} فیلد دامنه)
        // تا خوانش بعدی موتور تصمیم، raw تازه (شامل اثر adjustment) را ببیند.
        try {
            $redis = $this->cache->redis();
            if ($redis) {
                $redis->hDel("score:user:{$userId}", $domain);
            }
        } catch (\Throwable $e) {
            // غیرمسدودکننده: کش در چرخهٔ بعدی TTL خودکار منقضی می‌شود
        }

        return ['success' => true, 'message' => 'اصلاح امتیاز ثبت شد.'];
    }

    /**
     * ابطال (غیرفعال‌کردن) یک اصلاح امتیاز.
     */
    public function revokeScoreAdjustment(int $adjustmentId, ?int $adminId = null, string $reason = ''): bool
    {
        $count = (int) $this->db->execute(
            "UPDATE user_score_adjustments
             SET status = 'revoked', revoked_by = ?, revoked_at = NOW(), revoked_reason = ?
             WHERE id = ? AND status = 'active'",
            [$adminId, ($reason !== '' ? $reason : null), $adjustmentId]
        );
        return $count > 0;
    }

    /**
     * FIX-S16-7: یابندهٔ رکورد اصلاح امتیاز برای لایهٔ UI (ریدایرکت درست به صفحهٔ کاربرِ صاحب
     * رکورد، نه استفاده از شناسهٔ رکورد به‌جای شناسهٔ کاربر).
     */
    public function findAdjustmentById(int $adjustmentId): ?object
    {
        if ($adjustmentId <= 0) {
            return null;
        }
        return $this->db->fetch(
            "SELECT id, user_id, domain, status FROM user_score_adjustments WHERE id = ?",
            [$adjustmentId]
        ) ?: null;
    }
}
