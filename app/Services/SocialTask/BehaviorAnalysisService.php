<?php

declare(strict_types=1);

namespace App\Services\SocialTask;


use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;

/**
 * BehaviorAnalysisService
 *
 * تحلیل عمیق سیگنال‌های رفتاری موبایل و وب.
 */
class BehaviorAnalysisService
{
    private SocialTaskScoringService $scoring;
    private AppSettings $appSettings;
    public function __construct(
        SocialTaskScoringService $scoring,
        AppSettings $appSettings
    ) {        $this->scoring = $scoring;
        $this->appSettings = $appSettings;

            }

    /**
     * تحلیل کامل رفتار و برگرداندن گزارش + امتیاز
     */
    /**
     * @param array<string, mixed> $signals
     * @return array<string, mixed>
     */
    public function analyze(array $signals): array
    {
        $score = $this->scoring->calculateBehaviorScore($signals);
        $patterns = $this->detectPatterns($signals);
        $isBot = $this->isBotLike($signals, $patterns);
        $isFarm = $this->isFarmLike($signals);

        if ($isBot)  $score = max(0, $score - 30);
        if ($isFarm) $score = max(0, $score - 20);

        return [
            'behavior_score' => $score,
            'is_bot' => $isBot,
            'is_farm' => $isFarm,
            'patterns' => $patterns,
            'signals_summary' => $this->summarize($signals),
        ];
    }

    /**
     * @param array<string, mixed> $signals
     * @param list<string> $patterns
     */
    public function isBotLike(array $signals, array $patterns = []): bool
    {
        if (!empty($patterns)) {
            return in_array('bot_fixed_timing', $patterns, true)
                || in_array('bot_no_interaction', $patterns, true)
                || in_array('bot_straight_movement', $patterns, true);
        }

        $variance = float_value($signals['touch_timing_variance'] ?? 999);
        $tapCount = int_value($signals['tap_count'] ?? 0);
        $scrollCount = int_value($signals['scroll_count'] ?? 0);
        $swipeCount = int_value($signals['swipe_count'] ?? 0);
        $avgDelay = float_value($signals['avg_action_delay_ms'] ?? 9999);

        if ($variance < 5 && $tapCount > 5) return true;
        // FIX-R60-T28-15: «صفر تعامل» برای تسک‌های منفعلِ تماشا (watch/view/…)
        // طبیعی است — ربات‌شدنِ آن فقط برای تسک‌های تعاملی معتبر است. نوع تسک
        // از سرور تزریق می‌شود (SocialTaskService::getExecutionTaskType) و
        // فهرست انواع منفعل از تنظیمات اداره می‌شود.
        if ($tapCount === 0 && $scrollCount === 0 && !$this->isPassiveTask($signals)) return true;
        if ($avgDelay < 50 && $tapCount > 3) return true;

        return false;
    }

    /**
     * آیا تسکِ این سیگنال‌ها «منفعل» است (تماشا/مشاهده که تعاملِ صفر در آن
     * طبیعی است)؟ FIX-R60-T28-15 — فهرست انواع از تنظیمات
     * (behavior_passive_task_types) قابل گسترش است.
     *
     * @param array<string, mixed> $signals
     */
    private function isPassiveTask(array $signals): bool
    {
        $taskType = strtolower(trim(str_value($signals['task_type'] ?? '')));
        if ($taskType === '') {
            return false;
        }
        $passiveList = strtolower(trim(str_value($this->appSettings->get('behavior_passive_task_types', 'watch,view,impression,listen'))));
        $passive = array_map('trim', explode(',', $passiveList));
        return in_array($taskType, $passive, true);
    }

    /** @param array<string, mixed> $signals */
    public function isFarmLike(array $signals): bool
    {
        $sessionDuration = int_value($signals['session_duration'] ?? 0);
        $expectedTime = int_value($signals['expected_time'] ?? 0);
        $variance = float_value($signals['scroll_speed_variance'] ?? 999);
        $scrollCount = int_value($signals['scroll_count'] ?? 0);
        $blurCount = int_value($signals['app_blur_count'] ?? 0);

        // FIX-R60-T28-15: قاعدهٔ «تکمیلِ دقیقاً روی زمان موردانتظار = farm» حذف
        // شد — کاربرِ صادقی که دکمه را بلافاصله پس از فعال‌شدن تایمر می‌زند
        // همین الگو را تولید می‌کند؛ جریمهٔ رفتارِ درست بود (−۲۰). سیگنال‌های
        // واقعی farm (اسکرول خطی + جلسهٔ بلند بدون blur) باقی‌اند.
        if ($scrollCount > 3 && $variance < 2) return true;
        if ($sessionDuration > 60 && $blurCount === 0 && $scrollCount === 0) return true;

        return false;
    }

    /**
     * @param array<string, mixed> $signals
     * @return list<string>
     */
    public function detectPatterns(array $signals): array
    {
        $patterns = [];

        $tapCount = int_value($signals['tap_count'] ?? 0);
        $scrollCount = int_value($signals['scroll_count'] ?? 0);
        $swipeCount = int_value($signals['swipe_count'] ?? 0);
        $variance = float_value($signals['touch_timing_variance'] ?? 999);
        $avgDelay = float_value($signals['avg_action_delay_ms'] ?? 0);
        $hesitation = int_value($signals['hesitation_count'] ?? 0);
        $blurCount = int_value($signals['app_blur_count'] ?? 0);
        $sessionDuration = int_value($signals['session_duration'] ?? 0);
        $activeTime = int_value($signals['active_time'] ?? 0);
        $scrollVariance = float_value($signals['scroll_speed_variance'] ?? 999);
        $cameraScore = int_value($signals['camera_score'] ?? -1);

        if ($variance < 5 && $tapCount > 5) $patterns[] = 'bot_fixed_timing';
        // FIX-R60-T28-15: تسک‌های منفعلِ تماشا از این الگو مستثنا شدند
        if ($tapCount === 0 && $scrollCount === 0 && $swipeCount === 0 && !$this->isPassiveTask($signals)) $patterns[] = 'bot_no_interaction';
        if ($avgDelay > 0 && $avgDelay < 80 && $tapCount > 3) $patterns[] = 'bot_straight_movement';
        // FIX-R60-T28-15: الگوی farm_exact_timing حذف شد — تکمیلِ به‌موقعِ
        // تسکِ تایمردار، رفتارِ موردانتظارِ کاربر صادق است نه شواهد فارمینگ.
        if ($scrollCount > 2 && $scrollVariance < 3) $patterns[] = 'farm_linear_scroll';
        if ($hesitation > 1 && $avgDelay > 300) $patterns[] = 'human_hesitation';

        $interactionTypes = ($tapCount > 0 ? 1 : 0) + ($scrollCount > 0 ? 1 : 0) + ($swipeCount > 0 ? 1 : 0);
        if ($interactionTypes >= 2) $patterns[] = 'human_mixed_interaction';
        if ($blurCount > 0 && $blurCount <= 3) $patterns[] = 'natural_app_switch';
        if ($sessionDuration > 0 && $activeTime > 0 && ($activeTime / $sessionDuration) < 0.3) $patterns[] = 'low_active_time';
        
        // MED-11: Exclude default -1 explicitly from failure classifications (indicates camera not active/used)
        if ($cameraScore === -1) {
            // Separate neutral state - camera verification was not active for this execution
        } elseif ($cameraScore >= 70) {
            $patterns[] = 'camera_verified';
        } elseif ($cameraScore >= 0 && $cameraScore < 50) {
            $patterns[] = 'camera_failed';
        }

        return $patterns;
    }

    /** @param list<string> $patterns */
    public function needsCameraVerification(float $currentTaskScore, array $patterns): bool
    {
        if ($currentTaskScore < 50 && $currentTaskScore >= 25) {
            if (in_array('human_hesitation', $patterns, true) || in_array('human_mixed_interaction', $patterns, true)) {
                return false;
            }
            return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $signals
     * @return array<string, mixed>
     */
    public function summarize(array $signals): array
    {
        return [
            'tap_count' => int_value($signals['tap_count'] ?? 0),
            'scroll_count' => int_value($signals['scroll_count'] ?? 0),
            'swipe_count' => int_value($signals['swipe_count'] ?? 0),
            'session_duration' => int_value($signals['session_duration'] ?? 0),
            'active_time' => int_value($signals['active_time'] ?? 0),
            'app_blur_count' => int_value($signals['app_blur_count'] ?? 0),
            'hesitation_count' => int_value($signals['hesitation_count'] ?? 0),
            'avg_action_delay' => round(float_value($signals['avg_action_delay_ms'] ?? 0)),
            'touch_variance' => round(float_value($signals['touch_timing_variance'] ?? 0), 2),
            'scroll_variance' => round(float_value($signals['scroll_speed_variance'] ?? 0), 2),
            'camera_score' => int_value($signals['camera_score'] ?? -1),
        ];
    }
}

