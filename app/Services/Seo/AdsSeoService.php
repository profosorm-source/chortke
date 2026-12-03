<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\Ads;
use App\Models\SeoExecution;
use App\Models\User;
use Core\Database;

class AdsSeoService
{
    private Ads $adModel;
    private SeoExecution $executionModel;
    private User $userModel;
    private Database $db;

    /**
     * Centralized toObject (root-cause normalization).
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) {
            /** @var \stdClass $data */
            return $data;
        }
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }

    public function __construct(
        Ads $adModel,
        SeoExecution $executionModel,
        User $userModel,
        Database $db
    ) {
        // 🧹 DI-CLEANUP (2026-08-24): وابستگی‌های TransactionWrapper,
        // WalletServiceInterface, LoggerInterface و OutboxServiceInterface حذف
        // شدند — همه متعلق به متد createAd و مسیر legacy پرداخت بودند که با
        // انتقال ساخت کمپین به AdSystemManager و جایگزینی پرداخت با
        // EscrowService::partialRelease (FAIL-CLOSED) منسوخ شدند.
        // متدهای زنده‌ی این سرویس فقط به model ها و Database وابسته‌اند.
        $this->adModel = $adModel;
        $this->executionModel = $executionModel;
        $this->userModel = $userModel;
        $this->db = $db;
    }

    // 🧹 DEAD-CODE REMOVED: createAd — ساخت کمپین SEO با wallet->pay «قطعی و بدون
    // escrow» (پول برای همیشه از کیف کم می‌شد و فقط ستون کاغذی ads.remaining_budget
    // آن را دنبال می‌کرد). صفر caller داشت؛ مسیر زنده: AdsController →
    // AdSystemManager::create(seo) که بودجه را با hold+escrow (seo_ad_budget)
    // قفل می‌کند و پاداش‌ها با partialRelease از همان escrow پرداخت می‌شوند.


    // Data access helpers (replacing the old SeoRepository)
    public function getAd(int $adId): ?object
    {
        $ad = $this->toObject($this->adModel->find($adId));
        if (!$ad) { 
        return null;
        }
        return $ad;
    }

    /**
     * 🛡️ FIX-SEO-23-USERLOCK: قفل ردیف کاربر برای سریال‌سازی سقف‌های روزانه/ساعتی/IP
     * او روی آگهی‌های مختلف (قفل ردیف آگهی فقط شروع‌های هم‌آگهی را سریال می‌کرد).
     * باید داخل تراکنش و قبل از قفل آگهی صدا زده شود (ترتیب ثابت = بدون deadlock).
     */
    public function lockUserForStart(int $userId): void
    {
        $stmt = $this->db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $stmt->fetchColumn();
    }

    /**
     * توقف خودکار کمپین سئوی پرگزارش (فقط active/approved → paused؛ ازسرگیری با ادمین).
     * بودجه/escrow دست نمی‌خورد؛ true = همین فراخوانی کمپین را متوقف کرد.
     */
    public function pauseForReports(int $adId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE ads SET status = 'paused', is_active = 0, updated_at = NOW() WHERE id = ? AND type = 'seo' AND status IN ('active', 'approved')"
        );
        $stmt->execute([$adId]);
        return $stmt->rowCount() > 0;
    }

    public function getAdForUpdate(int $adId): ?\stdClass
    {
        $ad = $this->toObject($this->adModel->findByIdForUpdate($adId));
        if (!$ad) { 
        return null;
        }
        return $ad;
    }

    /** @param array<string, mixed> $data */
    public function createExecution(array $data): int|false
    {
        $execution = $this->executionModel->createExecution($data);
        return $execution ? (int)$execution->id : false;
    }

    public function executionExistsToday(int $adId, int $userId): bool
    {
        return $this->executionModel->existsByAdAndUserToday($adId, $userId);
    }

    // 🛡️ FIX-Q4-SEO23-04 (بازگردانی آشتی بچ‌ها — ۲۰۲۶-۱۱-۰۳): سقف روزانهٔ
    // همین کمپین (معنای واقعی ستون max_per_day) — عین بچ Q4؛ StartSeoTaskJob
    // نسخهٔ Q4 این متد را صدا می‌زند و نبودش یعنی خطای ۵۰۰ روی شروع تسک سئو.
    public function countAdExecutionsTodayForUser(int $adId, int $userId): int
    {
        return $this->executionModel->countByAdAndUserToday($adId, $userId);
    }

    // 🛡️ FIX-M23R-02 (T23-02 — سقف روزانهٔ «کل کمپین»): شمارش همهٔ اجراهای
    // started/completed امروزِ این آگهی (بدون فیلتر کاربر). شمارش per-user
    // (بالا) در کنار گیتِ یک‌بار-در-روز هرگز به سقف max_per_day نمی‌رسید و
    // سقفِ واقعی کمپین وجود نداشت؛ StartSeoTaskJob حالا این متد را می‌خواند.
    public function countAdExecutionsToday(int $adId): int
    {
        return $this->executionModel->countByAdToday($adId);
    }

    public function countUserExecutionsToday(int $userId): int
    {
        return $this->executionModel->countByUserToday($userId);
    }

    public function countUserExecutionsLastHour(int $userId): int
    {
        return $this->executionModel->countByUserLastHour($userId);
    }

    public function countIpExecutionsLastHour(string $ip): int
    {
        return $this->executionModel->countByIPLastHour($ip);
    }

    // 🧹 DEAD-CODE REMOVED (SEO-23-14, 2026-11-02): updateExecutionStatus —
    // صفر caller؛ UPDATE خامِ بدون تراکنش و بدون گارد وضعیت که در کنار
    // completeExecution/rejectExecution (کانال‌های رسمی با CAS روی status)
    // یک مسیر دورزدن از ماشین وضعیت باز می‌کرد. چرخهٔ وضعیت اجراها فقط از
    // همین کلاس با متدهای معنادار (rejectExecution/cancelExecution/
    // completeExecution/markExecutionAsFraud) مدیریت می‌شود.
    // توجه: SocialTaskExecutionModel::updateExecutionStatus (امضا/جدول دیگر)
    // کد زنده است و دست نخورده.

    public function rejectExecution(int $executionId, string $reason, ?int $fraudScore = null, ?string $code = null): bool
    {
        // 🛡️ FIX-M23R-06 (T23-06 — گارد وضعیت + slot_date + rowCount): قبلاً
        // این UPDATE بدون گاردِ وضعیت بود (می‌توانست completed/paid را بازنویسی
        // کند)، slot_date را آزاد نمی‌کرد (ناسازگار با cancel/markAsFraud/مدل
        // reject — بازگشت همان روز را می‌بست) و cast همیشه-true موفقیت دروغ
        // می‌داد. اکنون: فقط از 'started'، با آزادسازی جایگاه روز و معناشناسی
        // واقعی rowCount (بدون تغییر = false).
        $stmt = $this->db->prepare(
            'UPDATE seo_executions SET status = ?, rejection_reason = ?, rejection_code = ?, fraud_flags = COALESCE(fraud_flags, ?), fraud_score = COALESCE(?, fraud_score), slot_date = NULL, updated_at = ? WHERE id = ? AND status = ?'
        );
        // فقط وقتی fraud_flags خالی است مقدار پیش‌فرض می‌نشیند؛ شواهد قبلی دیتکتور حفظ می‌شود
        $stmt->execute([
            'rejected',
            $reason,
            $code,
            json_encode(['reason' => $reason], JSON_UNESCAPED_UNICODE),
            $fraudScore,
            date('Y-m-d H:i:s'),
            $executionId,
            'started',
        ]);
        return $stmt->rowCount() > 0;
    }

    public function cancelExecution(int $executionId, string $reason): bool
    {
        // 🛡️ FIX-M23R-06 (T23-06): معناشناسی rowCount — قبلاً cast PDOStatement
        // به bool همیشه true بود؛ لغویِ ردیفِ غیر-started «موفق» گزارش می‌شد و
        // پیام «تسک لغو شد» دروغ بود.
        $stmt = $this->db->prepare(
            'UPDATE seo_executions SET status = ?, cancel_reason = ?, slot_date = NULL, updated_at = ? WHERE id = ? AND status = ?'
        );
        // slot_date=NULL: FIX-Q4-SEO23-09 (آشتی) — لغو، جایگاه روز را آزاد می‌کند
        $stmt->execute(['cancelled', $reason, date('Y-m-d H:i:s'), $executionId, 'started']);
        return $stmt->rowCount() > 0;
    }

    /** @param array<string, mixed> $scores */
    public function completeExecution(int $executionId, array $scores, string $payout): bool
    {
        return $this->executionModel->complete($executionId, $scores, $payout);
    }

    /** @param array<string, mixed> $flags */
    public function markExecutionAsFraud(int $executionId, array $flags): bool
    {
        return $this->executionModel->markAsFraud($executionId, $flags);
    }

    public function getUser(int $userId): ?object
    {
        return $this->userModel->findById($userId);
    }

    // 🧹 DEAD-CODE REMOVED: چرخهٔ حیات کمپین SEO از این کلاس حذف شد
    // (approveAd / rejectAd / pauseAd / closeAndRefundBudget /
    //  closeExhaustedCampaigns / recordSeoRefundTransaction — صفر caller).
    // چرا طراحی شده بودند: نسخهٔ اولیهٔ مدیریت کمپین SEO درون همین سرویس.
    // چه چیزی جایگزین شد:
    //  • اکشن‌های ادمین (approve/reject/pause) → AdsBudgetSettlementService::applyAdminAction
    //    (SeoAdController) با حصار idempotency در ad_delivery_events.
    //  • بستن/انقضای خودکار و بازگشت باقی‌ماندهٔ escrow → reconcileLifecycle
    //    (زمان‌بندی‌شده در Console\Kernel).
    // خطر نگه‌داشتن: closeAndRefundBudget با SQL خام escrow را refunded می‌کرد و
    // releaseLockedFunds را «بدون کلید idempotency» صدا می‌زد — اگر روزی در کنار
    // applyAdminAction وصل می‌شد، بازگشت بودجه دوبار انجام می‌شد (refund دوبل).
    // این کلاس اکنون فقط مسئول اجراها (executions) و دسترسی داده است.
}
