<?php

declare(strict_types=1);

namespace App\Services\Sentry\Alerting;

use App\Models\SentryModel;
use Core\Logger;

/**
 * 🎯 AlertRulesEngine - موتور پردازش قوانین هشدار
 */
class AlertRulesEngine
{


    /** @var array<string, array{value: float, timestamp: int}> */
    private array $cache = [];

    /**
     * 🛡️ FIX-S31-31a: فهرست سفید متریک‌های شناخته‌شده — عینِ بازوهای match در
     * SentryModel::getMetricValue (مدل متعلق به تسک دیگری است؛ این فهرست آینهٔ
     * همان بازوهاست). مدل برای متریک ناشناخته 0.0 برمی‌گرداند و چون 0.0 از هر
     * آستانه‌ای «کمتر» است، قواعد عملگر '<' همیشه فایر می‌شدند. اکنون قاعدهٔ با
     * متریک ناشناخته هرگز ارزیابی نمی‌شود و با لاگِ warning رد می‌شود.
     *
     * نکتهٔ پیگیری (FIX-S31-31c — 🛡️ T32-3 بسته شد): شمارشِ failed_login و
     * suspicious_ips قبلاً به پیشوندِ پیام فارسی (message LIKE 'ورود ناموفق%')
     * وابسته بود؛ حالا بر کد رویداد ثابت (security_logs.event_code از
     * مایگریشن 2026_11_30_0003) شمرده می‌شود — fallback پیامی فقط ردیف‌های
     * گذار را پوشش می‌دهد.
     */
    private const KNOWN_METRICS = [
        // ─── Error metrics ───
        'error_count', 'critical_errors',
        // ─── Performance metrics ───
        'slow_requests', 'avg_response_time', 'p95_response_time',
        'memory_usage', 'query_count', 'similar_queries',
        // ─── Security metrics (شمارش وابسته به پیام — ببینید کامنت پیگیری بالا) ───
        'failed_login', 'suspicious_ips',
        // ─── User metrics ───
        'active_users',
        // ─── Queue/DLQ metrics (🛡️ FIX-S31-31 تکمیل: اکنون پنجره‌دار — پارامتر
        // دقیقهٔ قانون روی failed_at/updated_at اعمال می‌شود؛ قبلاً کل-تاریخخی) ───
        'failed_jobs', 'queue_dlq', 'dlq_size',
        // ─── Database health metrics ───
        'database_health', 'db_slow_queries',
        // ─── Financial anomaly metrics ───
        'wallet_anomalies', 'payment_failures',
        // ─── Fraud metrics ───
        'fraud_score_high',
        // ─── Saga metrics ───
        'stuck_sagas',
    ];

    private SentryModel $model;
    private Logger $logger;
    private AlertDispatcher $dispatcher;
    public function __construct(
        SentryModel $model,
        Logger $logger,
        AlertDispatcher $dispatcher
    ) {        $this->model = $model;
        $this->logger = $logger;
        $this->dispatcher = $dispatcher;
}

    /**
     * ✅ Evaluate All Rules
     *
     * FIX-S27B-F1 (معناشناسی خروجی): قاعده فقط وقتی در خروجی می‌نشیند که واقعاً
     * dispatch و مارکِ last_triggered_at شده باشد — پیش‌تر قاعده قبل از
     * triggerRule به لیست اضافه می‌شد و cooldown فقط ارسال را می‌بست؛ نتیجه
     * count خروجی کرون «فایرشده‌های واقعی» را نمی‌گفت. (این موتور با این بچ
     * اولین سیم‌کشی زندهٔ خود را می‌گیرد.)
     */
    /** @return list<\stdClass> */
    public function evaluateAllRules(): array
    {
        $activeRules = $this->model->getActiveRules();
        $triggered = [];

        foreach ($activeRules as $rule) {
            if ($this->evaluateRule($rule) && $this->triggerRule($rule)) {
                $triggered[] = $rule;
            }
        }

        return $triggered;
    }

    /**
     * 🔍 Evaluate Rule
     */
    public function evaluateRule(\stdClass $rule): bool
    {
        try {
            $conditionRaw = json_decode((string)$rule->condition, true);
            $condition = is_array($conditionRaw) ? $conditionRaw : [];
            $metric = is_scalar($condition['metric'] ?? null) ? (string)$condition['metric'] : '';
            $operator = is_scalar($condition['operator'] ?? null) ? (string)$condition['operator'] : '>';

            if ($metric === '') {
                return false;
            }

            // 🛡️ FIX-S31-31a: متریک ناشناخته → قاعده هرگز ارزیابی نمی‌شود؛ فقط لاگ
            // warning (metric در SentryModel مقدار 0.0 پیش‌فرض دارد و ارزیابی
            // می‌تواند نتیجهٔ گمراه‌کننده — مخصوصاً برای '<' — بدهد).
            if (!$this->isKnownMetric($metric)) {
                $this->logger->warning('alert.rule.unknown_metric', [
                    'rule_id'   => $rule->id,
                    'rule_name' => $rule->rule_name ?? null,
                    'metric'    => $metric,
                ]);
                return false;
            }

            $currentValue = $this->getMetricValue($metric, (int)$rule->time_window_minutes);

            // 🛡️ FIX-S31-31b: برای عملگر '<' مقدارِ صفر به‌معنی «بدون داده/lookup
            // شکسته» است نه «زیر آستانه» — دامنهٔ همهٔ متریک‌های شناخته‌شده نامنفی
            // است، پس 0 + آستانهٔ مثبت فقط از نبود داده می‌آید و قاعده skip می‌شود.
            if ($operator === '<' && $currentValue <= 0.0) {
                $this->logger->debug('alert.rule.no_data_for_lower_bound', [
                    'rule_id' => $rule->id,
                    'metric'  => $metric,
                ]);
                return false;
            }

            return $this->compareValues($currentValue, $operator, (float)$rule->threshold_value);

        } catch (\Throwable $e) {
            $this->logger->error('Rule evaluation failed', ['rule_id' => $rule->id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function getMetricValue(string $metric, int $timeWindow): float
    {
        $cacheKey = "{$metric}_{$timeWindow}";
        $now = \time();

        // AL5: Introduce explicit 60s TTL on in-memory cache to suppress stale reads in persistent setups
        if (isset($this->cache[$cacheKey])) {
            $entry = $this->cache[$cacheKey];
            if (($now - $entry['timestamp']) < 60) {
                return floatval($entry['value']);
            }
            unset($this->cache[$cacheKey]);
        }

        $value = (float)$this->model->getMetricValue($metric, $timeWindow);
        $this->cache[$cacheKey] = [
            'value' => $value,
            'timestamp' => $now
        ];
        
        return $value;
    }

    private function compareValues(float $current, string $operator, float $threshold): bool
    {
        return match($operator) {
            '>' => $current > $threshold,
            '>=' => $current >= $threshold,
            '<' => $current < $threshold,
            '<=' => $current <= $threshold,
            '==' => abs($current - $threshold) < 0.01,
            '!=' => abs($current - $threshold) >= 0.01,
            default => false
        };
    }

    private function triggerRule(\stdClass $rule): bool
    {
        try {
            // FIX-X296 (راند ۷۱): ستون‌های واقعی alert_rules — time_window_minutes /
            // threshold_value (نه time_window/threshold) و type از metric داخل
            // condition (ستون rule_type وجود ندارد) — خواننده‌های شبح ایسوهای #90/#91
            // را می‌ساختند.
            $conditionRaw = json_decode((string)$rule->condition, true);
            $conditionArr = is_array($conditionRaw) ? $conditionRaw : [];
            $ruleMetric = is_scalar($conditionArr['metric'] ?? null) ? (string)$conditionArr['metric'] : 'rule';

            if ($this->wasRecentlyTriggered((int)$rule->id, (int)$rule->time_window_minutes)) {
                $this->logger->info('Rule recently triggered, skipping', ['rule_id' => $rule->id]);
                return false;
            }

            $dispatched = $this->dispatcher->dispatch([
                'type' => $ruleMetric,
                'severity' => $rule->severity,
                'title' => "Alert: {$rule->rule_name}",
                'message' => $this->formatRuleMessage($rule),
                'metadata' => [
                    'rule_id' => $rule->id,
                    'rule_name' => $rule->rule_name,
                    'threshold' => $rule->threshold_value,
                    'time_window' => $rule->time_window_minutes,
                ],
            ]);

            if (!$dispatched) {
                // ارسال ناموفق → قاعده فایر نشده؛ last_triggered_at مارک نمی‌شود
                // تا تیک بعدی کرون دوباره تلاش کند (بدون کم‌شماری خروجی).
                // 🛡️ FIX-S31-REVIEW-N3 (c): استثنا — وقتی ردیف alert «پایدار در DB
                // ذخیره شده» ولی ارسال ناموفق بوده (reason=no_channels/send_failed
                // با alert_id غیرتهی)، قاعده مارک می‌شود؛ وگرنه هر تیکِ کرونِ
                // یک‌دقیقه‌ای ردیف جدید system_alerts درج می‌کرد (churn نامحدود —
                // throttle ارسالِ critical فقط 60s است، کمتر از بازهٔ کرون).
                // تحویلِ ردیفِ ذخیره‌شدهٔ is_sent=0 رسماً مسئولیت dispatcher و
                // صف ارسال است، نه دلیلِ درجِ ردیف تکراری.
                $verdict = method_exists($this->dispatcher, 'getLastDispatchResult')
                    ? $this->dispatcher->getLastDispatchResult()
                    : null;
                if (is_array($verdict) && !empty($verdict['alert_id'])) {
                    $this->model->updateRuleLastTriggered((int)$rule->id);
                    $this->logger->info(
                        'alert.stored_but_undelivered_rule_marked',
                        ['rule_id' => $rule->id, 'reason' => str_value($verdict['reason'] ?? '')]
                    );
                }
                return false;
            }

            $this->model->updateRuleLastTriggered((int)$rule->id);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to trigger rule', ['rule_id' => $rule->id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private function wasRecentlyTriggered(int $ruleId, int $timeWindow): bool
    {
        $rule = $this->model->getRuleStatus($ruleId);
        if (!$rule || !$rule->last_triggered_at) {
            return false;
        }

        $lastTriggered = strtotime((string)$rule->last_triggered_at);
        $cooldown = $timeWindow * 60 * 2; // 2x time window
        return (time() - $lastTriggered) < $cooldown;
    }

    private function formatRuleMessage(\stdClass $rule): string
    {
        $conditionValue = json_decode((string)$rule->condition, true);
        $condition = is_array($conditionValue) ? $conditionValue : [];
        $metric = str_value($condition['metric'] ?? 'Unknown');
        return "Metric '{$metric}' exceeded threshold of {$rule->threshold_value} over the last {$rule->time_window_minutes} minutes.";
    }

    /**
     * 🔔 Get Active Alerts — هشدارهای فعال (ارسال‌نشده/تأییدنشده)
     */
    /** @return list<\stdClass> */
    public function getActiveAlerts(): array
    {
        return $this->model->getActiveAlerts();
    }

    /**
     * 📋 Get Alert Rules — لیست تمام قوانین هشدار
     */
    /** @return list<\stdClass> */
    public function getAlertRules(): array
    {
        return $this->model->getActiveRules();
    }

    public function clearCache(): void
    {
        $this->cache = [];
    }

    /**
     * 🛡️ FIX-S31-31a: آیا متریک در فهرست سفیدِ شناخته‌شده است؟
     */
    private function isKnownMetric(string $metric): bool
    {
        return in_array($metric, self::KNOWN_METRICS, true);
    }
}
