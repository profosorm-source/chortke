<?php

declare(strict_types=1);

namespace App\Contracts;

interface CurrencyServiceInterface
{
    public function getCurrentMode(): string;
    public function isIRT(): bool;
    public function isUSDT(): bool;
    public function getCurrencySymbol(?string $currency = null): string;

    /**
     * FIX-CFG040 (یافتهٔ CFG-040): این متد «فقط» قالب‌سازِ نمایشی (display-only) است.
     * پذیرش float در امضای آن مخصوص همین نمایش است (مثلاً نرخ محاسبه‌شدهٔ لحظه‌ای)
     * و هرگز مجوزِ float-math در مسیر پول نیست. هر عملیات مالی (مانده، واریز،
     * برداشت، انتقال، مقایسهٔ مبالغ) باید با numeric-string دهدهی و از طریق
     * WalletServiceInterface / Money (bccomp/bcadd — ممنوعیت float) انجام شود؛
     * خروجی این متد را به هیچ متد مالی پاس ندهید.
     *
     * FIX-P3-CFG-068 (docblock-only): راهنمای ورودی — امضا عمداً float|string
     * نگه داشته شد (پیاده‌سازی/تست‌های فعلی مقدار نمایشی float/int می‌فرستند و
     * باریک‌سازی به string-only فقط TypeError نمایشی می‌ساخت، نه حفاظت مالی):
     *   - هر مقدار از مسیر پول/DB numeric-string است: همان را مستقیم پاس بدهید
     *     (ترجیح اول؛ تبدیل float ⇄ string در display مقیاس را جابه‌جا می‌کند).
     *   - float فقط برای «نمایش مقدار محاسبه‌شدهٔ لحظه‌ای» (نرخ، سهم درآمد) است.
     *   - خروجی رشتهٔ نمایشی قالب‌بندی‌شده است (جداکنندهٔ هزارگان/نماد) و
     *     numeric-string معتبر برای parse/مقایسهٔ مالی «نیست» — بازخوانی ممنوع.
     *
     * @param float|string $amount مقدار نمایشی؛ برای مسیر مالی فقط numeric-string دهدهی معتبر است
     */
    public function formatAmount(float|string $amount, ?string $currency = null): string;

    /**
     * FIX-R7 (تصمیم محصول — currency mode سرتاسری): ارزِ فعالِ پلتفرم برای
     * رکوردهای جدید. منبع واحد = تنظیم currency_mode (پیش‌فرض 'irt' = تومان).
     * سوییچ به 'usdt' باید کل پروژه را بدون تغییر کد به تتر ببرد.
     */
    public function getActiveCurrency(): string;

    /** FIX-R7: برچسب فارسی ارز برای متن رابط (تومان/تتر)؛ null → ارز فعال */
    public function getCurrencyLabel(?string $currency = null): string;

    /** FIX-R7: کد نمایشی ارز برای بَج‌ها (IRT/USDT)؛ null → ارز فعال */
    public function getCurrencyCode(?string $currency = null): string;

    // FIX-S34-DEAD (S33-P3): getSectionCurrency حذف شد — صفر فراخواننده؛ پیاده‌سازی مرده هم حذف شد
    // FIX-R7: با تصمیم محصول «currency mode سرتاسری» بازنویسی شد — بخش سرمایه‌گذاری
    // دیگر به‌طور ثابت USDT نیست؛ ارز هر سرمایه‌گذاری از ستون currency همان رکورد
    // و ارز سرمایه‌گذاری‌های جدید از getActiveCurrency() می‌آید.
}
