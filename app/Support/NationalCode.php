<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 🛡️ FIX-M10-11 (گزارش ماژول ۱۰): اعتبارسنجی کد ملی ایران — مرحلهٔ واحدِ دامنه.
 *
 * قواعد قبلی (digits:10 + regex ^\d{10}$) فقط «شکل» را کنترل می‌کردند؛ checksum
 * رسمی و مقادیرِ بی‌معنی (ده رقمِ یکسان) بررسی نمی‌شدند و چنین کدی می‌توانست
 * رمزنگاری و بعداً توسط ادمین تأیید شود. این کلاس منبعِ واحدِ اعتبارسنجی برای
 * مسیر وب و API است (هر دو از KYCCommandService::submit می‌گذرند — FIX-M10-02).
 *
 * الگوریتم checksum رسمی کد ملی ۱۰ رقمی:
 *   sum = Σ digit[i] × weight[i]  (weights: 10,9,8,...,2 برای ارقام 1..9)
 *   r   = sum mod 11
 *   اگر r < 2  → رقمِ کنترل باید برابر r باشد
 *   وگرنه     → رقمِ کنترل باید برابر 11 − r باشد
 */
final class NationalCode
{
    /**
     * نرمال‌سازی ارقام فارسی/عربی به ASCII و حذف جداکننده‌های رایج.
     */
    public static function normalize(string $input): string
    {
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $ascii   = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $input = str_replace($persian, $ascii, $input);
        $input = str_replace($arabic, $ascii, $input);
        // جداکننده‌های صرفاً نمایشی که کاربران وارد می‌کنند
        $input = str_replace([' ', '-', '‐', '‑', '–', '.', '‌'], '', $input);

        return trim($input);
    }

    /**
     * 🛡️ FIX-M10-M9 (گزارش جامع M10): فقط تبدیلِ ارقامِ فارسی/عربی به ASCII،
     * «بدون» حذف جداکننده‌ها — برای عبارت‌های جستجوی عمومی که ممکن است متن هم
     * داشته باشند (نام، توضیح، …). جداکننده‌ها در متن معنی‌دارند.
     */
    public static function normalizeDigits(string $input): string
    {
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $ascii   = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $input = str_replace($persian, $ascii, $input);
        return str_replace($arabic, $ascii, $input);
    }

    /**
     * کد ملی معتبر از نظر ساختار + checksum؟
     * - دقیقاً ۱۰ رقم ASCII پس از نرمال‌سازی
     * - ردِ ده رقمِ یکسان (0000000000 تا 9999999999 هرگز valid نیستند)
     * - ردِ الگوهای شناخته‌شدهٔ نامعتبر (مثل شروع با 0 برای کد ملی رسمی —
     *   در عمل مقادیر ده‌رقمِ یکسان/ checksum غلط را رد می‌کنیم؛ شروع با صفر
     *   در داده‌های تاریخی دیده شده و حذفش خطرِ ردِ رکورد واقعی دارد)
     */
    public static function isValid(string $input): bool
    {
        $code = self::normalize($input);

        if (!preg_match('/^\d{10}$/', $code)) {
            return false;
        }

        // ده رقمِ یکسان: 1111111111، 1234567890-نظیرها از checksum می‌گذرند ولی
        // از نظر داده‌ای بی‌معنی‌اند و گزارش صریحاً ردِ آنها را خواسته است.
        if (preg_match('/^(\d)\1{9}$/', $code)) {
            return false;
        }

        $digits = array_map('intval', str_split($code));
        $check  = $digits[9];

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += $digits[$i] * (10 - $i);
        }

        $remainder = $sum % 11;

        return $check === ($remainder < 2 ? $remainder : 11 - $remainder);
    }
}
