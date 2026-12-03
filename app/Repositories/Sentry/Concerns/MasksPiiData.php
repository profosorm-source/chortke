<?php

declare(strict_types=1);

namespace App\Repositories\Sentry\Concerns;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): ماسک PII روی مسیرهای نوشتن — عیناً و byte-identical
 * از App\Models\SentryModel (FIX-CFG071) به این trait منتقل شد تا بین Repository های
 * Sentry قابل اشتراک باشد. هیچ تغییری در رفتار/بدنه‌ها اعمال نشده است.
 */
trait MasksPiiData
{
    /**
     * FIX-CFG071 (یافتهٔ ۰۷۱): الگوی کلیدهای حساس برای ماسک PII — هم‌خانواده با
     * الگوی ErrorContract (SENSITIVE_KEY_PATTERN) تا در سراسر سیستم یک قرارداد باشیم.
     *
     * 🛡️ FIX-S31-28: الگو پیش‌تر زیررشته‌ای بود — کلیدهایی مثل shipping و
     * mapping (شامل «pin»)، ssn دارهای تصادفی و … بی‌دلیل ماسک می‌شدند و
     * دادهٔ غیرحساس ممیزی گم می‌شد. اکنون هر جایگاه با مرز کلمه/جداکننده
     * مهار شده است؛ رفتار مثبت قبلی (refresh_token، api-key، camelCase
     * PASSWORD) حفظ شده است.
     */
    private const PII_SENSITIVE_KEY_PATTERN =
        '/(?<![a-z0-9])(?:password|passwd|passphrase|secret|token|api[_-]?key|apikey|authorization|credential|card[_-]?number|cvv2?|cvc|pin|otp|ssn|national[_-]?id)(?![a-z0-9])/i';

    // ─── FIX-CFG071: ماسک PII روی مسیرهای نوشتن مخزن ────────────────────────

    /**
     * FIX-CFG071 (یافتهٔ ۰۷۱): ماسک PII در رشته‌های ذخیره‌شونده:
     *  - ایمیل → u***@domain (دامنه حفظ می‌شود تا دیباگ ممکن بماند)
     *  - دنباله‌های طولانی رقم (۷+ رقم؛ شماره کارت/موبایل/شناسه ملی) → **** + ۴ رقم آخر
     *  - مقدار کلیدهای راز در جفت‌های «key=value/key: value» → [MASKED]
     * اگر ورودی JSON معتبر باشد، ابتدا decode و بازگشتی ماسک می‌شود (کلیدهای حساس
     * کامل [MASKED]) و دوباره encode می‌شود؛ در خرابی JSON، ماسک رشته‌ای خام اعمال می‌گردد.
     */
    private function maskPii(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        $trimmed = ltrim($value);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                try {
                    return json_encode(
                        $this->maskPiiTree($decoded),
                        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
                    );
                } catch (\JsonException) {
                    // خرابی encode → ماسک رشته‌ای خام (پایین)
                }
            }
        }
        return $this->maskPiiString($value);
    }

    /**
     * ماسک بازگشتی ساختار JSON: مقدارِ هر کلید حساس کامل ماسک می‌شود (نام کلید
     * حفظ می‌شود)، برگ‌های رشته‌ای از maskPiiString می‌گذرند، سایر انواع دست‌نخورده.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function maskPiiTree(array $data, int $depth = 0): array
    {
        if ($depth > 8) {
            return ['_pii_depth_limit' => true];
        }
        $out = [];
        foreach ($data as $k => $v) {
            $key = is_string($k) ? $k : (string)$k;
            if (is_scalar($v) && preg_match(self::PII_SENSITIVE_KEY_PATTERN, $key) === 1) {
                $out[$k] = '[MASKED]';
                continue;
            }
            if (is_array($v)) {
                $out[$k] = $this->maskPiiTree($v, $depth + 1);
                continue;
            }
            $out[$k] = is_string($v) ? $this->maskPiiString($v) : $v;
        }
        return $out;
    }

    private function maskPiiString(string $value): string
    {
        // ۱) ایمیل‌ها: شناسه → u*** ، دامنه حفظ می‌شود
        $masked = preg_replace(
            '/[a-zA-Z0-9._%+-]+@([a-zA-Z0-9.-]+\\.[a-zA-Z]{2,})/',
            'u***@$1',
            $value
        );
        $masked = is_string($masked) ? $masked : $value;

        // ۲) جفت‌های «کلیدِ حساس = مقدار» در رشته‌های متنی (استک/پیام لاگ)
        // 🛡️ FIX-S31-28: الگوی کلید هم‌مرز با PII_SENSITIVE_KEY_PATTERN شد (با
        // (?<![a-z0-9]) … (?![a-z0-9]) و علائم نقل‌قول به‌عنوان مرز) تا کلیدهای
        // حساسِ واقعی گرفته شوند و نام‌های بی‌گناه رها شوند.
        $masked = preg_replace(
            '/(?<![a-z0-9])(password|passwd|secret|token|api[_-]?key|apikey|authorization|credential|card[_-]?number|cvv2?|cvc|pin|otp)(?![a-z0-9])(\"|\'|\s*)\s*[:=]\s*(?:[\"\'\/\ ]?)([^\"\'\s,;\\)]+)/i',
            '$1=[MASKED]',
            $masked
        );
        // 🛡️ FIX-R31R2 (پایین): خطای PCRE (مثلاً backtrack limit روی stack trace
        // بسیار بزرگ) نباید «کل محتوا» را بکُشد — fallback این مرحله قبلاً '' بود
        // یعنی یک شکستِ regex کل context را خالی می‌کرد (برادرهای بالا/پایین
        // $value برمی‌گردانند). اکنون مقدارِ تا-اینجا-ماسک‌شده حفظ می‌شود.
        $masked = is_string($masked) ? $masked : $value;

        // ۲ب) 🛡️ FIX-S31-28: فرم JSON داخل پیام — رشته‌ای مثل
        // Error: {"password":"x"} مسیر JSON-Decode کامل را نمی‌رفت و
        // الگوی بالا هم «"» بعد از کلید را نمی‌گرفت؛ این الگو مقادیر
        // کوتیش‌شدهٔ کلیدهای حساس را می‌پوشاند.
        // 🛡️ FIX-S31RR2-L: کلیدهای pin|otp|cvv2?|cvc|card[_-]?number به این
        // الگو اضافه شدند — الگوی ۲ (بی‌کوتیش) آن‌ها را می‌گرفت ولی مقدارِ
        // کوتیش‌شدهٔ حاوی جداکننده ("12,34") نصفه ماسک می‌شد و دنبالهٔ راز
        // در پیام باقی می‌ماند (مثال: {"pin":"12,34"} → pin=[MASKED],34"}).
        // اکنون هم‌‌مجموعهٔ الگوی ۲ — مقدار کوتیش‌شدهٔ کامل پوشانده می‌شود.
        $masked = preg_replace(
            '/(?<![a-z0-9])("?(?:password|passwd|secret|token|api[_-]?key|apikey|authorization|credential|card[_-]?number|cvv2?|cvc|pin|otp)"?)\s*:\s*"[^"\\/]*"/i',
            '$1:"[MASKED]"',
            $masked
        );
        $masked = is_string($masked) ? $masked : $value;

        // ۳) دنباله‌های رقم — 🛡️ FIX-S31-28: قبلاً هر \d{7,} ماسک می‌شد؛ یعنی
        // زمان‌های یونیکس (۱۰ رقم)، مهرهای میلی‌ثانیه (۱۳ رقم) و مبالغ/شناسه‌های
        // ارزی (۷-۹ رقم) همگی از لاگ حذف می‌شدند و ارزش ممیزی/دیباگ صفر می‌شد.
        // اکنون فقط الگوهای PII واقعی: شماره کارت (۱۶+ رقم) و موبایل ایران
        // (۰۹/۹۸۹…، ۱۰-۱۳ رقم با پیش‌شماره). زمان‌های ۱۰رقمی هرگز با ۹ شروع
        // نمی‌شوند (تا سال ۲۲۸۶) و مبالغ کوتاه دست‌نخورده می‌مانند.
        $masked = preg_replace_callback(
            '/(?<!\d)\d{16,}(?!\d)|(?<![\d+])((?:\+98|0098|98|0)9\d{9})(?!\d)/',
            static function (array $m): string {
                $digits = $m[0];
                // موبایل: ۲ رقم آخر برای تشخیص کاربر کافی است؛ کارت: ۴ رقم آخر
                $keep = strlen($digits) >= 16 ? 4 : 2;
                return '****' . substr($digits, -$keep);
            },
            $masked
        );
        return is_string($masked) ? $masked : $value;
    }
}
