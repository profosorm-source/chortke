<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Settings\AppSettings;
use Core\RateLimiter;

/**
 * 🛡️ FIX-R56-T23-14 (تصمیم محصولی راند ۵۶) — معماری rate-limit کانال‌های ردیابی سئو.
 *
 * طرح ترکیبی تصویب‌شده (بستن بدهی T23-14):
 *   • شمارش per-token برای پیکسل: هر توکن فرود در «تمام IPها» حداکثر N بار در
 *     دقیقه شمرده می‌شود — کاربران واقعیِ پشت یک NAT (موبایل/شرکت) دیگر سقف
 *     مشترک نمی‌خورند (نقص حالت per-IP خالص).
 *   • سقف کلی per-IP با شمارندهٔ «مشترک» px+go: چرخاندن توکن از یک IP (دور
 *     زدن شمارش per-token) و حدس توکن در go (هر حدس = URI تازه = کلید تازه در
 *     middleware مسیر) را می‌بندد.
 *   • پیکسل هرگز 429 نمی‌گیرد: هنگام عبور از سقف، GIF سالم ۱×1 برمی‌گردد ولی
 *     فرود ثبت نمی‌شود (صفحهٔ ناشر تبلیغ‌دهنده خراب نمی‌شود) — تصمیم ۲-ب.
 *   • go همان قرارداد 429 را نگه می‌دارد (لایهٔ دوم پس از RateLimitMiddleware
 *     مسیر go که per-(IP,URI) می‌شمارد).
 *   • سقف‌ها از system_settings (AppSettings) خوانده می‌شوند — قابل تغییر توسط
 *     ادمین بدون انتشار نسخهٔ جدید (تصمیم ۲-ج؛ قانون طلایی کاتالوگ: پیش‌فرضِ
 *     کد = پیش‌فرضِ seed، پس نبودِ ردیف = رفتار فعلی).
 */
class SeoTrackingRateLimitService
{
    public const SETTING_PX_PER_TOKEN = 'seo_px_rate_limit_per_token';
    public const SETTING_IP_CAP = 'seo_tracking_rate_limit_per_ip';

    /** پیش‌فرض کد — هم‌سان با seed کاتالوگ (قانون طلایی) */
    public const DEFAULT_PX_PER_TOKEN = 30;
    public const DEFAULT_IP_CAP = 300;

    private const KEY_PX_TOKEN = 'seo_px_tok_';
    private const KEY_TRACK_IP = 'seo_track_ip_';

    private AppSettings $appSettings;
    private ?RateLimiter $limiter = null;

    public function __construct(?AppSettings $appSettings = null, ?RateLimiter $limiter = null)
    {
        $this->appSettings = $appSettings ?? app(AppSettings::class);
        $this->limiter = $limiter;
    }

    private function limiter(): RateLimiter
    {
        return $this->limiter ??= app(RateLimiter::class);
    }

    /**
     * سقف‌های مؤثر از تنظیمات (با همان پیش‌فرض‌های seed).
     *
     * @return array{px_per_token:int, ip_cap:int}
     */
    public function effectiveLimits(): array
    {
        return [
            'px_per_token' => max(1, int_value($this->appSettings->get(self::SETTING_PX_PER_TOKEN, self::DEFAULT_PX_PER_TOKEN))),
            'ip_cap'       => max(1, int_value($this->appSettings->get(self::SETTING_IP_CAP, self::DEFAULT_IP_CAP))),
        ];
    }

    /**
     * آیا این درخواست پیکسل اجازهٔ ثبت فرود دارد؟
     * (۱) سقف کلی per-IP مشترک px+go؛ (۲) شمارش per-token در تمام IPها.
     *
     * fail-closed: خطای زیرساخت شمارنده = عدم ثبت — هم‌ارزِ پیامد 429 قبلی؛
     * پیکسل همچنان GIF سالم برمی‌گرداند (در کنترلر)، فقط اثبات ثبت نمی‌شود.
     */
    public function pixelAllowed(string $token, string $ip): bool
    {
        $limits = $this->effectiveLimits();

        // ۱) گیت پهن و ارزان: سقف کلی per-IP (مشترک با go)
        if (!$this->limiter()->attempt(self::KEY_TRACK_IP . hash('sha256', $ip), $limits['ip_cap'], 1, true)) {
            return false;
        }

        // ۲) شمارش per-token — توکن خالی هرگز اثباتی نمی‌سازد؛ سقف IP مصرف شد
        if ($token === '') {
            return false;
        }
        return $this->limiter()->attempt(self::KEY_PX_TOKEN . hash('sha256', $token), $limits['px_per_token'], 1, true);
    }

    /**
     * گیت per-IP برای ریدایرکت go — لایهٔ دوم پس از RateLimitMiddleware مسیر
     * (که per-(IP,URI) می‌شمارد و با چرخش/حدس توکن، هر بار کلید تازه می‌گیرد).
     * همان شمارندهٔ مشترک پیکسل (KEY_TRACK_IP) را مصرف می‌کند تا «مجموع»
     * ترافیک ردیابی از یک IP سقف‌دار بماند.
     */
    public function goIpAllowed(string $ip): bool
    {
        $limits = $this->effectiveLimits();
        return $this->limiter()->attempt(self::KEY_TRACK_IP . hash('sha256', $ip), $limits['ip_cap'], 1, true);
    }
}
