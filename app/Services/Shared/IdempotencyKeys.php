<?php

declare(strict_types=1);

namespace App\Services\Shared;

/**
 * 📜 الفبای رسمی کلیدهای Idempotency — تک‌منبع حقیقت (Single Source of Truth)
 *
 * قانون: «یک عملیات تجاری = یک موتور پرداخت = یک کلید idempotency».
 * هر عملیات مالی دقیقاً یک قالب کلید دارد و همهٔ موتورها/مسیرهایی که آن عملیات
 * را انجام می‌دهند باید از همین متدها استفاده کنند. دو مسیر با دو کلید متفاوت
 * برای یک عملیات = حصار UNIQUE بی‌اثر = پرداخت دوبل (ریشهٔ P0-7/P0-19/P0-20).
 *
 * ⚠️ قالب خروجی این متدها «قرارداد قفل‌شده» است و تستِ
 * tests/Unit/Services/IdempotencyKeysTest.php آن را بایت‌به‌بایت تثبیت می‌کند.
 * تغییر قالب یعنی کلیدهای جدید ≠ کلیدهای تاریخی در DB و باز شدن پنجرهٔ پرداخت
 * دوبل — هرگز بدون مهاجرت داده تغییر ندهید.
 *
 * (توجیه ساخت فایل جدید طبق RULES §۳: تمرکز قرارداد کلیدها ضروری است؛ قبل از
 * این کلاس ۶۰+ شکل کلید پراکنده در app وجود داشت — گزارش قراردادهای کاری §۹.)
 */
final class IdempotencyKeys
{
    private function __construct()
    {
    }

    // ─── پاداش تسک‌ها (آزادسازی از اسکروی مرکزی کمپین) ─────────────────────

    /** پاداش تسک سفارشی — موتور زندهٔ Moderation همین کلید را مصرف می‌کند (موتور دوم، جابِ پاداش، در T22-19 حذف شد). */
    public static function customTaskReward(int $submissionId): string
    {
        return 'custom_task_reward_' . $submissionId;
    }

    /**
     * سهم کارمزد سایت برای تسک سفارشی — از اسکروی کمپین suppress/burn می‌شود
     * (C06-باگ۱: کارمزد نباید در اسکرو بماند و هنگام لغو برگردد).
     */
    public static function customTaskFee(int $submissionId): string
    {
        return 'custom_task_fee_' . $submissionId;
    }

    /** پاداش تسک اجتماعی — Job تأیید و listener ادمین-override همین کلید. */
    public static function socialTaskReward(int $executionId): string
    {
        return 'social_task_reward_' . $executionId;
    }

    /** کارمزد سایت تسک اجتماعی — burn از اسکرو هنگام تأیید پاداش. */
    public static function socialTaskFee(int $executionId): string
    {
        return 'social_task_fee_' . $executionId;
    }

    /** پاداش تسک SEO. */
    public static function seoTaskReward(int $executionId): string
    {
        return 'seo_task_reward_' . $executionId;
    }

    /** کارمزد سایت تسک SEO — burn از اسکرو هنگام پرداخت پاداش. */
    public static function seoTaskFee(int $executionId): string
    {
        return 'seo_task_fee_' . $executionId;
    }

    // ─── سفارش اینفلوئنسر ───────────────────────────────────────────────────

    /** کلید عملیات بیرونی release اسکروی سفارش (executeWithIdempotency). */
    public static function storyRelease(int $orderId): string
    {
        return 'story_release_' . $orderId;
    }

    /** کلید واریز درآمد اینفلوئنسر داخل release اسکرو — تنها موتور payout. */
    public static function influencerPayout(int $orderId): string
    {
        return 'influencer_payout_' . $orderId;
    }

    /** بازپرداخت کامل مشتری — مسیر مستقیم، outbox و اسکرو همگی همین کلید. */
    public static function storyRefund(int $orderId): string
    {
        return 'story_refund_' . $orderId;
    }

    /** سهم جزئی اینفلوئنسر در بازپرداخت درصدی. */
    public static function storyPartial(int $orderId): string
    {
        return 'story_partial_' . $orderId;
    }

    // ─── سایر عملیات مالی ────────────────────────────────────────────────────

    /** تأیید واریز کریپتو — قطعی و مستقل از caller (ادمین یا کرون auto-verify). */
    public static function cryptoDepositApprove(int $depositId): string
    {
        return 'crypto_deposit_approve_' . $depositId;
    }

    /**
     * انتقال P2P با کلید سمت کلاینت — کلید خام hash و به فرستنده قید می‌شود تا
     * با کلیدهای سیستمی یا کلید کاربر دیگری برخورد نکند (P0-23).
     */
    public static function p2pTransfer(int $fromUserId, string $clientKey): string
    {
        return 'p2p_transfer_' . $fromUserId . '_' . hash('sha256', trim($clientKey));
    }
}
