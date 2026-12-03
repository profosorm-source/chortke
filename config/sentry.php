<?php

/**
 * Sentry Configuration (پایش داخلی)
 *
 * 🛡️ FIX-S31-29 (تکمیل، بازبینی نهایی): فایل کانفیگ عملیاتی — سازوکار سقف/نمونه‌برداری
 * SentryPerformanceMonitor پیش‌تر فقط با پیش‌فرض‌های hardcode کار می‌کرد و هیچ فایل
 * کانفیگی این کلیدها را برای اپراتور آشکار نمی‌کرد (چوب‌کلیدها قابل تنظیم نبودند).
 */

return [

    // 🛡️ FIX-S31RR2-S (محیط ایسوها): SentryErrorMonitor همیشه با environment
    // هاردکدِ 'production' ساخته می‌شد (AppServiceProvider بدون config) ⇒ در
    // استقرار staging/dev با دیتابیس مشترک، نویزِ dev با ایسوهای prod ادغام
    // می‌شد و تفکیکِ environment در findExistingIssue بی‌اثر بود. کلید صریح با
    // همان پیش‌فرض (production) — رفتارِ استقرارهای موجود دقیقاً حفظ می‌شود.
    'environment' => env('SENTRY_ENVIRONMENT', 'production'),

    'performance' => [

        // سقف کوئری‌های «ذخیره‌شده» در JSON هر تراکنش عملکرد (performance_transactions).
        // شمارش‌های واقعی (query_count/N+1/slow) مستقل از این سقف می‌مانند.
        // 0 = ذخیرهٔ متن کوئری کاملاً خاموش (فقط شمارش‌ها).
        'max_stored_queries' => (int)env('SENTRY_PERF_MAX_STORED_QUERIES', 50),

        // نرخ نمونه‌برداریِ persist تراکنش‌های عملکرد (۰.۰ تا ۱.۰).
        // 1.0 = همه ذخیره می‌شوند؛ 0.1 = ~۱ از هر ۱۰ (کاهش رشد جدول در بار بالا).
        'sample_rate' => (float)env('SENTRY_PERF_SAMPLE_RATE', 1.0),
    ],
];
