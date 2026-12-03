<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ads;
use App\Contracts\LoggerInterface;

/**
 * SeoPayoutService — محاسبه پرداخت پویا
 * 
 * فرمول: Payout = MinPayout + ((FinalScore / 100) × (MaxPayout - MinPayout))
 */
class SeoPayoutService
{
    private Ads $seoAdModel;

    /**
     * Centralized toObject (root-cause normalization).
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        // 🧹 DEAD-CODE REMOVED (SEO-23-14, 2026-11-02): شاخهٔ اسکالر
        // «return (object)[$data];» حذف شد — تنها منبع ورودی این متد
        // Ads::find() است که ?object برمی‌گرداند و هرگز اسکالر نمی‌دهد؛
        // مسیر «پوشش scalar با stdClass ساختگی» غیرقابل‌دسترس بود و فقط
        // type illusion می‌ساخت. ترمینال null برای کامل‌بودن تابع.
        return null;
    }

    public function __construct(
        Ads $seoAdModel
    ) {
                $this->seoAdModel = $seoAdModel;
    }

    /**
     * محاسبه پرداخت بر اساس امتیاز
     * 
     * @param int $adId شناسه آگهی
     * @param float $finalScore امتیاز نهایی (0-100)
     * @return array<string, mixed> ['payout' => float, 'can_pay' => bool, 'message' => string]
     */
    public function calculatePayout(int $adId, float $finalScore): array
    {
        $ad = $this->toObject($this->seoAdModel->find($adId));
        if (!$ad) { 
        return [
                'payout' => 0,
                'can_pay' => false,
                'message' => 'آگهی یافت نشد'
            ];
        }

        // بررسی وضعیت آگهی
        if ($ad->status !== 'active') {
            return [
                'payout' => 0,
                'can_pay' => false,
                'message' => 'آگهی فعال نیست'
            ];
        }

        // محاسبه پرداخت پویا
        $minPayout = $ad->min_payout ?? 1000;
        $maxPayout = $ad->max_payout ?? 5000;

        // فرمول: Min + (Score/100 × (Max - Min))
        // FIX-R19-A3-11: scoreRatio با number_format به رشتهٔ 8dp تبدیل می‌شود —
        // (string) روی float کوچک می‌توانست نماد علمی (مثل 1.0E-6) بدهد که bcmath
        // بی‌صدا صفرش می‌کرد و payout به min_payout فرومی‌ریخت.
        $scoreRatio = number_format($finalScore / 100, 8, '.', '');
        // PRECISION FIX: پرداخت با bcmath
        // 🧹 FIX-R52-T23-15: خط محاسبهٔ float قبلی ($payout = $minPayout + ...) حذف
        // شد — بلافاصله توسط نسخهٔ bcmath زیر بازنویسی می‌شد (کد مرده).
        $minStr   = (string)$minPayout;
        $maxStr   = (string)$maxPayout;
        $diff     = bcsub($maxStr, $minStr, 8);
        $payout   = bcadd($minStr, bcmul((string)$scoreRatio, $diff, 8), 4);

        // بررسی بودجه
        // P2-3 FIX (P2 queue — subbatch-2 audit): مقایسهٔ float/string بودجه با
        // bccomp جایگزین شد — مقایسهٔ < روی رشته‌های اعشاری بزرگ دقت float را
        // نشت می‌دهد (گیت بودجه = مسیر پول).
        if (bccomp((string)$ad->remaining_budget, (string)$payout, 4) < 0) {
            return [
                'payout' => 0,
                'can_pay' => false,
                'message' => 'بودجه آگهی کافی نیست'
            ];
        }

        // بررسی حداقل امتیاز قابل قبول (اختیاری)
        $minAcceptableScore = $ad->min_score ?? 40;
        if ($finalScore < $minAcceptableScore) {
            return [
                'payout' => 0,
                'can_pay' => false,
                'message' => "حداقل امتیاز قابل قبول {$minAcceptableScore} است"
            ];
        }

        return [
            'payout' => $payout,
            'can_pay' => true,
            'message' => 'پرداخت محاسبه شد',
            'details' => [
                'min_payout' => $minPayout,
                'max_payout' => $maxPayout,
                'score_ratio' => round($scoreRatio * 100, 2) . '%',
                'remaining_budget' => $ad->remaining_budget,
            ]
        ];
    }

    /**
     * کسر پرداخت از بودجه آگهی
     * 
     * @param int $adId
     * @param string $amount
     * @return bool
     */
    public function deductFromBudget(int $adId, string $amount): bool
    {
        // INTERNAL_API: atomic SEO payout deduction.
        // If the remaining budget drops below min_payout, mark it exhausted immediately;
        // AdsBudgetSettlementService::reconcileLifecycle() then refunds the unusable escrow remainder.
        // 🛡️ FIX-R63-2 (تصمیم محصولی #R62-3 — نمایش صادقانهٔ ظرفیت): remaining_count
        // برای کمپین سئو تا این رفع هرگز کم نمی‌شد (یافتهٔ ساگای #R62-3) — هر UI
        // که این شمارنده را نشان دهد عددِ کهنه می‌داد. اکنون با هر پرداخت موفق
        // یکی کم می‌شود (کف صفر). توجه: گیت exhaustion سئو عمداً بودجه‌ای است
        // (AdsBudgetSettlementService:1291 سئو را از انقضای شمارشی مستثنا می‌کند)
        // — این تغییر صرفاً نمایشی/آماری است و هیچ رفتار بستنی تغییر نمی‌کند.
        $stmt = $this->seoAdModel->getDb()->prepare(
            "UPDATE ads
             SET remaining_budget = remaining_budget - ?,
                 executions_count = executions_count + 1,
                 remaining_count = GREATEST(COALESCE(remaining_count, 0) - 1, 0),
                 status = CASE
                    WHEN (remaining_budget - ?) <= 0
                      OR (COALESCE(min_payout,0) > 0 AND (remaining_budget - ?) < COALESCE(min_payout,0))
                    THEN 'exhausted' ELSE status END,
                 is_active = CASE
                    WHEN (remaining_budget - ?) <= 0
                      OR (COALESCE(min_payout,0) > 0 AND (remaining_budget - ?) < COALESCE(min_payout,0))
                    THEN 0 ELSE is_active END,
                 updated_at = NOW()
             WHERE id = ? AND remaining_budget >= ?"
        );
        
        $ok = $stmt->execute([$amount, $amount, $amount, $amount, $amount, $adId, $amount]);
        return $ok && $stmt->rowCount() > 0;
    }

    // P2-3 FIX: refundToBudget حذف شد — متد مرده بود (بدون هیچ فراخواننده؛
    // داک‌بلاکش «M-29 lost-update race» را توضیح می‌داد ولی هیچ مسیر بازپرداخت
    // بودجه‌ای در کد حاضر به آن نمی‌رسد). اگر روزی بازپرداخت بودجه SEO لازم شد،
    // باید به ساگای رسمی بازپرداخت (FinancialEscrowService/WalletMutationService)
    // وصل شود تا لجر مالی ثبت کند — نه به‌روزرسانی مستقیم ردیف ads.

    // 🧹 FIX-R52-T23-15: estimateBudget حذف شد — صفر فراخواننده در تولید (فقط
    // دو تست قدیمی خودش صدا می‌زدند که همراه متد حذف شدند). سناریوهای بودجهٔ
    // پیشنهادیِ نمایشی بود؛ منطق مالی زنده (کسر/سقف) در deductFromBudget و
    // capUnverifiedPayout است.

    /**
     * 🛡️ FIX-SEO-23-01: سقف پاداش برای تعامل «غیرقابل‌اثبات» (client-claimed).
     *
     * تا زمان آماده‌شدن کانال سنجش سمت سرور (توکن یک‌بارمصرف در URL مقصد /
     * پیکسل امضاشدهٔ تبلیغ‌دهنده — نیازمند همکاری سمت تبلیغ‌دهنده)، همهٔ سیگنال‌های
     * تعامل (اسکرول/تعامل/بازکردن سایت) ادعای کلاینت‌اند و کلاینتِ جعلی می‌تواند
     * هر مقداری را بفرستد. این متد پاداش چنین اجراهایی را به سهمی مشخص از
     * بازهٔ min_payout→max_payout محدود می‌کند تا سقف سود تقلب پایین بماند
     * (مثلاً با cap=60 و بازهٔ ۱۰۰۰→۵۰۰۰، حداکثر پرداخت ۳۴۰۰ می‌شود).
     *
     * این متد خالص است (bcmath، بدون وابستگی) و برای تست واحد مستقیم طراحی شده.
     *
     * @param string $payout پاداش محاسبه‌شده (decimal string)
     * @param string $minPayout حداقل پاداش کمپین
     * @param string $maxPayout حداکثر پاداش کمپین
     * @param int|float|string $capPercent سقف به درصد از بازهٔ پاداش (0..100؛ مقادیر خارج از بازه توسط فراخواننده clamp می‌شود)
     * @return array{payout: string, capped: bool, cap_amount: string}
     */
    public function capUnverifiedPayout(string $payout, string $minPayout, string $maxPayout, int|float|string $capPercent): array
    {
        $cap = (float)$capPercent;
        if ($cap >= 100.0 || bccomp($payout, '0', 8) <= 0) {
            return ['payout' => $payout, 'capped' => false, 'cap_amount' => $payout];
        }

        // capAmount = minPayout + (cap/100) × (maxPayout − minPayout)
        $range = bcsub((string)$maxPayout, (string)$minPayout, 8);
        if (bccomp($range, '0', 8) <= 0) {
            // بازهٔ صفر/معکوس ⇒ پاداش = حداقل (با فرمت یکنواخت ۴رقمی)
            $min = bcadd((string)$minPayout, '0', 4);
            return ['payout' => $min, 'capped' => bccomp($payout, $min, 4) > 0, 'cap_amount' => $min];
        }
        $capAmount = bcadd(
            (string)$minPayout,
            bcmul(bcdiv((string)$cap, '100', 8), $range, 8),
            4
        );

        if (bccomp($payout, $capAmount, 4) > 0) {
            return ['payout' => $capAmount, 'capped' => true, 'cap_amount' => $capAmount];
        }
        return ['payout' => $payout, 'capped' => false, 'cap_amount' => $capAmount];
    }

    // 🧹 FIX-R52-T23-15: estimateReach حذف شد — صفر فراخواننده در تولید (فقط
    // تست خودش صدا می‌زد که همراه متد حذف شد). خروجی صرفاً نمایشی بود و به
    // هیچ مسیر مالی/ویویی وصل نبود.
}

