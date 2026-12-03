<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * انواع متریک‌ها و امتیازات کاربران
 *
 * 🛡️ FIX-S31-48: جای‌گذاری این enum — «انواع متریک کاربر» (xp/trust/score) مخصوص
 * زیرسیستم امتیازدهی/گیمیفیکیشن کاربران است و هیچ ارتباطی با «متریک‌های
 * مانیتورینگ» ندارد؛ متریک‌های مانیتورینگ (Sentry/سلامت سیستم) کلیدهای
 * رشته‌ای مستقلی هستند که در SentryModel::getMetricValue() تعریف می‌شوند
 * ('error_count'، 'critical_errors' و …) و این enum را مصرف نمی‌کنند.
 * مصرف‌کنندگان فعلی: GamificationStrategyInterface و استراتژی‌های
 * app/Domain/Gamification/Strategies (۳ فایل). چون این مصرف‌ها در دو پوشهٔ
 * Contracts و Domain پخش شده‌اند، انتقال فایل به ماژول امتیازدهی به‌عنوان
 * پیگیریِ ثبت‌شدهٔ جداگانه انجام می‌شود — در این راند فقط مستندسازی شد تا
 * importهای موجود نشکند.
 */
enum MetricType: string
{
    case XP = 'xp';       // برای ارتقای لول
    case TRUST = 'trust'; // برای اعتبار کاربر در تسک/سرمایه‌گذاری
    case SCORE = 'score'; // امتیاز عمومی برای رتبه‌بندی/پاداش
}
