<?php

declare(strict_types=1);

namespace App\Domain\Gamification\Strategies;

use App\Contracts\GamificationStrategyInterface;
use App\Enums\ModuleContext;
use App\Enums\MetricType;

/**
 * استراتژی محاسبه پنالتی‌ها و تغییرات Trust (میزان اعتبار/صحت کاربر)
 */
class TrustEvaluationStrategy implements GamificationStrategyInterface
{
    public function calculate(object $user, ModuleContext $context, array $payload = []): float|int
    {
        // 🛡️ FIX-M27R-R3 (باقی‌ماندهٔ R-3 بازبینی ماژول ۲۷): پیش‌تر مقدار پیش‌فرضِ
        // اکشن «minor_violation» بود؛ یعنی هر فراخوانی بدون اکشنِ صریح، بی‌صدا ۵− جریمه
        // می‌گرفت. اکنون پیش‌فرض رشتهٔ خالی است که در match به 0.0 می‌رسد (no-op).
        $action = str_value($payload['action'] ?? '');

        return match($action) {
            // پنالتی‌ها (کاهش Trust)
            'critical_violation' => -50.0, // مثل تقلب اثبات شده یا اسپم سنگین (سیم‌کشی‌شده در AdvancedFraudMiddleware شاخهٔ block)
            'task_rejected' => -10.0,      // رد شدن تسک توسط کارفرما (سیم‌کشی‌شده در SocialTaskEventListeners)

            // پاداش‌ها (افزایش Trust)
            'task_approved' => +2.0,       // تایید شدن صحیح تسک (سیم‌کشی‌شده در ApproveSocialTaskExecutionJob)
            'investment_success' => +5.0,  // اتمام موفق سرمایه‌گذاری (بستن کامل — سیم‌کشی‌شده در InvestmentCommandService)

            // 🛡️ FIX-M27R-R3: شاخه‌های «minor_violation» و «manual_adjustment» حذف شدند:
            // هیچ فراخوانی‌ای در کل کدبیس آن اکشن‌ها را پاس نمی‌داد (اکشن مرده).
            // تنظیم دستی مدیر از مسیر مستقیم SocialTaskService::adminAdjustTrust
            // (applyDelta با دلتای خود ادمین) انجام می‌شود و از این استراتژی رد نمی‌شود.
            default => 0.0,
        };
    }

    public function getMetricType(): MetricType
    {
        return MetricType::TRUST; // تغییرات فقط روی پارامتر Trust انجام می‌شود
    }
}
