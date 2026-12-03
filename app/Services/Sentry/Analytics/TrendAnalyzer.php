<?php

declare(strict_types=1);

namespace App\Services\Sentry\Analytics;

use App\Models\SentryModel;

/**
 * 📈 TrendAnalyzer - تحلیل روندها و پیش‌بینی
 */
class TrendAnalyzer
{


    private SentryModel $model;

    public function __construct(SentryModel $model) {
        $this->model = $model;
    }

    /**
     * 📊 Analyze Trends
     */
    /** @return array<string, mixed> */
    public function analyzeTrends(string $metric, int $days = 7): array
    {
        $data = $this->getHistoricalData($metric, $days);
        
        return [
            'trend' => $this->calculateTrend($data),
            'anomalies' => $this->detectAnomalies($data),
            'forecast' => $this->forecast($data, 3),
            'patterns' => $this->detectPatterns($data),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $data
     * @return array<string, mixed>
     */
    private function calculateTrend(array $data): array
    {
        if (count($data) < 2) return ['direction' => 'stable', 'strength' => 0, 'slope' => 0.0];

        $n = count($data);
        $sumX = $sumY = $sumXY = $sumX2 = 0;

        foreach ((array)$data as $i => $point) {
            $x = $i;
            $y = $point['value'];
            $sumX += $x; $sumY += $y; $sumXY += $x * $y; $sumX2 += $x * $x;
        }

        // AN4: Defensively verify denominator bounds to defeat Division by Zero runtime panics
        $denominator = ($n * $sumX2 - $sumX * $sumX);
        $slope = abs($denominator) > 0.000001 ? ($n * $sumXY - $sumX * $sumY) / $denominator : 0.0;

        // 🛡️ FIX-S31-27: آستانهٔ جهت، نسبی شد. قبلاً slope مطلق با 0.1 مقایسه
        // می‌شد؛ برای متریک پربسامد (هزار خطا/روز) شیب 0.2 روزانه بی‌اهمیت است و
        // «افزایشی» گزارش می‌شد؛ برای متریک کم‌بسامد (۰.۰۵ روزانه) همان شیب
        // معنادار ولی «پایدار» گزارش می‌شد. اکنون جهت با شیبِ نسبی به میانگین
        // (تغییر ≥۱۰٪ در روز) قضاوت می‌شود؛ strength همان شیب مطلق می‌ماند.
        $mean = $sumY / $n;
        $relativeSlope = $mean > 0 ? $slope / $mean : 0.0;

        return [
            'direction' => $relativeSlope > 0.1 ? 'increasing' : ($relativeSlope < -0.1 ? 'decreasing' : 'stable'),
            'strength' => abs($slope),
            'slope' => $slope,
            'relative_slope' => round($relativeSlope, 4),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $data
     * @return list<array<string, mixed>>
     */
    private function detectAnomalies(array $data): array
    {
        if (count($data) < 3) return [];

        $values = array_column($data, 'value');
        $mean = array_sum($values) / count($values);
        $variance = 0;
        foreach ($values as $value) $variance += pow($value - $mean, 2);
        
        $stdDev = sqrt($variance / count($values)) ?: 1;
        $threshold = 2;

        $anomalies = [];
        foreach ($data as $point) {
            $zScore = abs(($point['value'] - $mean) / $stdDev);
            if ($zScore > $threshold) {
                $anomalies[] = [
                    'timestamp' => $point['timestamp'],
                    'value' => $point['value'],
                    'z_score' => round($zScore, 2),
                    'severity' => $zScore > 3 ? 'high' : 'medium',
                ];
            }
        }
        return $anomalies;
    }

    /**
     * @param array<int, array<string, mixed>> $data
     * @return list<array<string, mixed>>
     */
    private function forecast(array $data, int $periods): array
    {
        if (count($data) < 3) return [];

        $windowSize = min(7, count($data));
        $recentValues = array_slice(array_column($data, 'value'), -$windowSize);
        $average = array_sum($recentValues) / count($recentValues);

        $trend = $this->calculateTrend($data);
        $forecasts = [];
        $lastTimestamp = strtotime(str_value($data[count($data) - 1]['timestamp'])) ?: time();

        for ($i = 1; $i <= $periods; $i++) {
            $forecastValue = $average + ($trend['slope'] * $i);
            $forecasts[] = [
                'timestamp' => date('Y-m-d H:i:s', (strtotime("+{$i} day", $lastTimestamp) ?: time())),
                'value' => max(0, round($forecastValue, 2)),
                'confidence' => $this->calculateConfidence($data),
            ];
        }
        return $forecasts;
    }

    /**
     * @param array<int, array<string, mixed>> $data
     * @return list<array<string, mixed>>
     */
    private function detectPatterns(array $data): array
    {
        $patterns = [];
        $spikes = $this->detectSpikes($data);
        if (!empty($spikes)) {
            $patterns[] = ['type' => 'spike', 'description' => count($spikes) . ' spike(s) detected', 'occurrences' => $spikes];
        }

        $cyclical = $this->detectCyclicalPattern($data);
        if ($cyclical) {
            $patterns[] = ['type' => 'cyclical', 'description' => 'Cyclical pattern detected', 'period' => $cyclical['period']];
        }

        $trend = $this->calculateTrend($data);
        $direction = str_value($trend['direction'] ?? 'stable');
        if ($direction !== 'stable') {
            $patterns[] = ['type' => 'gradual_' . $direction, 'description' => "Gradual {$direction}", 'strength' => $trend['strength']];
        }

        return $patterns;
    }

    /**
     * @param array<int, array<string, mixed>> $data
     * @return list<array<string, mixed>>
     */
    private function detectSpikes(array $data): array
    {
        if (count($data) < 3) return [];
        $spikes = [];
        for ($i = 1; $i < count($data) - 1; $i++) {
            $prev = $data[$i - 1]['value'];
            $current = $data[$i]['value'];
            $next = $data[$i + 1]['value'];
            // 🛡️ FIX-S31-27: الگوی منفرد 0→1→0 قبلاً اسپایک شمرده می‌شد (۱ > 0*2).
            // اکنون: همسایه‌ها باید مقدار پایه > 0 داشته باشند، مقدار فعلی حداقل ۳
            // باشد (نویز شمارشی) و از «هر دو» همسایه با ضریب ۲ بزرگ‌تر — نه فقط از
            // حاصل‌ضرب مقادیر صفر.
            if ($prev > 0 && $next > 0 && $current >= 3 && $current > ($prev * 2) && $current > ($next * 2)) {
                $spikes[] = ['timestamp' => $data[$i]['timestamp'], 'value' => $current];
            }
        }
        return $spikes;
    }

    /**
     * @param array<int, array<string, mixed>> $data
     * @return array<string, mixed>|null
     */
    private function detectCyclicalPattern(array $data): ?array
    {
        if (count($data) < 14) return null;
        $values = array_column($data, 'value');
        $period = 7; $correlation = 0; $count = 0;

        for ($i = 0; $i < count($values) - $period; $i++) {
            if (abs($values[$i] - $values[$i + $period]) < $values[$i] * 0.3) $correlation++;
            $count++;
        }
        $score = $count > 0 ? $correlation / $count : 0;
        return $score > 0.6 ? ['period' => $period, 'confidence' => $score] : null;
    }

    /** @return list<array<string, mixed>> */
    private function getHistoricalData(string $metric, int $days): array
    {
        if ($metric === 'errors') {
            $data = $this->model->getErrorHistoricalData($days);
            $series = array_map(fn($item) => ['timestamp' => $item->day, 'value' => (int)$item->events], $data);
            // 🛡️ FIX-S31-27: zero-fill — روزهای بدون خطا قبلاً کلاً حذف می‌شدند؛
            // «روز بدون خطا» یعنی صفر خطا، نه «روز وجود ندارد». حذف این روزها
            // میانگین/شیب/ناهنجاری/الگوی هفتگی را روی فقط-روزهای-خطادار می‌ساخت
            // (به‌عنوان مثال الگوی ۵روزهٔ خطا + ۲روز سکوت، هفتگی به نظر می‌رسید).
            return $this->zeroFillDaily($series, $days);
        } elseif ($metric === 'performance') {
            $data = $this->model->getPerformanceHistoricalData($days);
            // برای عملکرد، «روز بدون داده» صفرِ معنا ندارد (میانگین مدت صفر
            // ⇒ افت ساختگی) — روزهای بدون تراکنش حذف می‌مانند؛ شیب نسبی
            // (FIX-S31-27) مقیاس‌ناوابستگی را جبران می‌کند.
            return array_map(fn($item) => ['timestamp' => $item->day, 'value' => round(floatval($item->avg_duration ?? 0), 2)], $data);
        }
        return [];
    }

    /**
     * 🔧 FIX-S31-27: پرکردن روزهای جاافتاده با صفر — سری روزانهٔ پیوسته.
     * @param list<array<string, mixed>> $series
     * @return list<array<string, mixed>>
     */
    private function zeroFillDaily(array $series, int $days): array
    {
        $byDay = [];
        foreach ($series as $point) {
            $byDay[str_value($point['timestamp'])] = (int)$point['value'];
        }
        $filled = [];
        $today = strtotime(date('Y-m-d')) ?: time();
        for ($d = $days - 1; $d >= 0; $d--) {
            $day = date('Y-m-d', $today - $d * 86400);
            $filled[] = ['timestamp' => $day, 'value' => $byDay[$day] ?? 0];
        }
        return $filled;
    }

    /** @param array<int, array<string, mixed>> $data */
    private function calculateConfidence(array $data): float
    {
        $dataPoints = count($data);
        $values = array_column($data, 'value');
        if (count($values) < 2) return 0.5;

        $mean = array_sum($values) / count($values);
        $variance = 0;
        foreach ($values as $value) $variance += pow($value - $mean, 2);
        
        $cv = $mean > 0 ? sqrt($variance / count($values)) / $mean : 1;
        $confidence = min(1, ($dataPoints / 30) * (1 - min(1, (float)$cv)));
        
        return round($confidence, 2);
    }

    /** @return list<\stdClass> */
    public function getErrorHotspots(): array
    {
        return $this->model->getErrorHotspots(7);
    }

    /** @return array<string, mixed> */
    public function getPerformanceDegradation(): array
    {
        /**
         * 🛡️ FIX-S31-27: «هفتهٔ گذشته» قبلاً با offset=7 خوانده می‌شد؛ مدل
         * getWeeklyPerformanceAvg آرگومان را «آفست هفته» می‌گیرد (۷ یعنی
         * هفتهٔ هفتمِ قبل، بازهٔ ۴۹ تا ۵۶ روز پیش!) — مقایسهٔ «این هفته با
         * هفتهٔ قبل» عملاً با دادهٔ هفت هفته قبل انجام می‌شد و هشدار روند/
         * تخریب عملکرد نادرست یا از دست رفته بود. اکنون offset=1 (هفتهٔ
         * بلافاصله قبل) است.
         */
        $thisWeekAvg = $this->model->getWeeklyPerformanceAvg(0);
        $lastWeekAvg = $this->model->getWeeklyPerformanceAvg(1);

        $change = $lastWeekAvg > 0 ? (($thisWeekAvg - $lastWeekAvg) / $lastWeekAvg) * 100 : 0;

        return [
            'this_week_avg' => round($thisWeekAvg, 2),
            'last_week_avg' => round($lastWeekAvg, 2),
            'change_percent' => round($change, 2),
            'status' => $change > 10 ? 'degraded' : ($change < -10 ? 'improved' : 'stable'),
        ];
    }
}
