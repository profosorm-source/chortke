<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;
use App\Contracts\CurrencyServiceInterface;
use Core\Request;

class CurrencyService implements CurrencyServiceInterface
{

    private AppSettings $appSettings;

    public function __construct(
        AppSettings $appSettings,
        Request $request
    ) {
                unset($request); // FIX-PSTAN: پارامتر فقط-حفظ-امضاست — ارز از تنظیمات خوانده می‌شود
        $this->appSettings = $appSettings;
        // FIX-PSTAN: Request تزریق می‌ماند (سازگاری DI) اما ذخیره‌اش مرده بود — ارز از تنظیمات خوانده می‌شود.
    }

    /**
     * دریافت حالت ارز فعال سیستم
     */
    public function getCurrentMode(): string
    {
        $mode = str_value($this->appSettings->get('currency_mode', 'irt'));
        $mode = \strtolower(\trim((string)$mode));
        return \in_array($mode, ['irt','usdt'], true) ? $mode : 'irt';
    }

    /**
     * آیا حالت فعال تومان است؟
     */
    public function isIRT(): bool
    {
        return $this->getCurrentMode() === 'irt';
    }

    /**
     * آیا حالت فعال تتر است؟
     */
    public function isUSDT(): bool
    {
        return $this->getCurrentMode() === 'usdt';
    }
    
    /**
     * دریافت نماد ارز
     */
    public function getCurrencySymbol(?string $currency = null): string
    {
        // Audit fix: honor an explicit per-record currency; fall back to the
        // active display mode only when no currency is provided.
        $cur = $currency !== null ? \strtolower(\trim($currency)) : $this->getCurrentMode();
        if ($cur === 'irt') return 'تومان';
        if ($cur === 'usdt') return 'USDT';
        // FIX-R36-W3 (F-A14-17): ورودی نامعلوم ('eur'، 'usd'، زباله) دیگر
        // «USDT» برچسب نمی‌خورد — به نمادِ حالت نمایش فعلی برمی‌گردد.
        return $this->getCurrentMode() === 'usdt' ? 'USDT' : 'تومان';
    }
    
    /**
     * فرمت کردن مبلغ
     *
     * FIX-M12-08 (گزارش ماژول ۱۲): formatter کاملاً decimal-string شد —
     * قبلاً هر ورودی بلافاصله (float) می‌شد؛ اعداد بزرگ/اعشاری (مثل
     * 999999999999999999.99) پس از cast رقم دیگری نمایش داده می‌شدند و خروجی
     * دیگر numeric-string قابل parse مالی نبود. اکنون برای ورودی رشته‌ای، مسیر
     * رشته‌ای بدون float اجرا می‌شود (grouping دستی + گرد کردن رشته‌ای نیم‌بالا)؛
     * ورودی float (legacy callers) در مرز ورودی به رشتهٔ %.8F کانونی می‌شود.
     */
    public function formatAmount(float|string $amount, ?string $currency = null): string
    {
        $cur = $currency ? \strtolower(\trim((string)$currency)) : $this->getCurrentMode();

        // کانونی‌سازی ورودی: رشتهٔ دهدهی مستقیم؛ float فقط از مرز legacy با %.8F
        $s = is_float($amount)
            ? rtrim(rtrim(sprintf('%.8F', $amount), '0'), '.')
            : trim((string)$amount);
        // رشته‌های علمی/نامعتبر → صفر نمایشی (بدون exception در مسیر display)
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            $s = '0';
        }
        $negative = $s !== '' && $s[0] === '-';
        $s = ltrim($s, '-');

        if ($cur === 'irt') {
            // گرد کردن رشته‌ای نیم‌بالا به عدد صحیح (هم‌رفتار number_format قبلی)
            $intPart = $s;
            $frac = '';
            if (strpos($s, '.') !== false) {
                [$intPart, $frac] = explode('.', $s, 2);
            }
            if ($frac !== '' && (int)$frac[0] >= 5) {
                $intPart = $this->incrementDecimalString($intPart);
            }
            $intPart = $this->groupThousands($intPart === '' ? '0' : $intPart);
            return ($negative && $intPart !== '0' ? '-' : '') . $intPart . ' تومان';
        }

        // USDT: تعداد اعشار معنادار رشته (۲ تا ۸) — بدون float round-trip
        $parts = explode('.', $s, 2);
        $intPart = $parts[0] === '' ? '0' : $parts[0];
        $frac = $parts[1] ?? '';
        $significant = strlen(rtrim($frac, '0'));
        $decimals = max(2, min(8, $significant));
        $frac = substr(str_pad($frac, $decimals, '0'), 0, $decimals);
        // گرد کردن نیم‌بالا در رقم مرزی
        if (isset($frac[$decimals]) === false && strlen($parts[1] ?? '') > $decimals) {
            $next = (string)($parts[1])[$decimals];
            if ((int)$next >= 5) {
                $frac = $this->incrementDecimalString($frac);
                if (strlen($frac) > $decimals) {
                    $intPart = $this->incrementDecimalString($intPart);
                    $frac = substr($frac, 1);
                }
            }
        }
        $frac = substr($frac . str_repeat('0', $decimals), 0, $decimals);
        return ($negative ? '-' : '') . $this->groupThousands($intPart) . '.' . $frac . ' USDT';
    }

    /** FIX-M12-08: یک واحد به رشتهٔ دهدهی صحیح اضافه می‌کند (بدون float) */
    private function incrementDecimalString(string $digits): string
    {
        if ($digits === '') return '1';
        $chars = str_split($digits);
        $i = count($chars) - 1;
        while ($i >= 0) {
            if ($chars[$i] < '9') { $chars[$i] = (string)((int)$chars[$i] + 1); return implode('', $chars); }
            $chars[$i] = '0';
            $i--;
        }
        return '1' . implode('', $chars);
    }

    /** FIX-M12-08: grouping سه‌رقمی رشته‌ای (جایگزین number_format بدون float) */
    private function groupThousands(string $digits): string
    {
        return (string)preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $digits);
    }

    /**
     * FIX-R7 (تصمیم محصول): ارزِ فعالِ پلتفرم — همان currency_mode.
     *
     * این متد «ارز رکوردهای جدید» را تعیین می‌کند: هر بخش مالی که ارز خودش را
     * از تنظیمات می‌گیرد (سرمایه‌گذاری، قرعه‌کشی، پورسانت معرفی و...) باید از
     * همین یک منبع بگیرد تا تغییر currency_mode به usdt کل پروژه را بدون هیچ
     * تغییر کدی به تتر ببرد. نکتهٔ مهم: این یک «سوییچ حالت» است نه نرخ تبدیل —
     * پلتفرم نرخ IRT↔USDT ندارد (مستند در migration 2026_08_09_0001)؛ رکوردهای
     * قدیمی با ارز خودشان (ستون currency) تسویه می‌شوند و رکوردهای جدید با
     * ارز فعال ساخته می‌شوند.
     */
    public function getActiveCurrency(): string
    {
        return $this->getCurrentMode();
    }

    /**
     * FIX-R7: برچسب فارسی ارز برای متن‌های رابط (قالب تومانی/تتری).
     * ورودی null → ارز فعال؛ 'irt' → تومان؛ 'usdt' → تتر؛ نامعتبر → برچسب ارز فعال.
     */
    public function getCurrencyLabel(?string $currency = null): string
    {
        $cur = $currency !== null ? \strtolower(\trim((string)$currency)) : $this->getCurrentMode();
        if ($cur === 'irt') return 'تومان';
        if ($cur === 'usdt') return 'تتر';
        return $this->getCurrentMode() === 'usdt' ? 'تتر' : 'تومان';
    }

    /**
     * FIX-R7: کد نمایشی ارز برای بَج‌ها (IRT/USDT) — هم‌الگوی getCurrencyLabel.
     */
    public function getCurrencyCode(?string $currency = null): string
    {
        return $this->getCurrencyLabel($currency) === 'تتر' ? 'USDT' : 'IRT';
    }
}
