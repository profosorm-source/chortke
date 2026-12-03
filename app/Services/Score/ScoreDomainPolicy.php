<?php

declare(strict_types=1);

namespace App\Services\Score;

use App\Enums\ScoreDomain;

/**
 * ScoreDomainPolicy — تک‌منبعِ حقیقتِ کرانه‌های [کف، سقف] هر دامنهٔ امتیاز.
 *
 * 🛡️ FIX-X356 (راند ۹۱): پروجکشن user_scores قبلاً فقط سقف ۱۰۰ داشت
 * (LEAST(100, ...) در ScoreProjectionListener) و هیچ کفی نداشت → برای
 * دامنه‌هایی که منفی‌شان نامعتبر است (fraud/task/xp) پروجکشن منفی ممکن شد.
 * برعکس، دامنه‌های اعتماد (social_trust / trust_*) ذاتاً می‌توانند منفی باشند
 * (مشاهدهٔ واقعی: ‎-72.5 در راند ۹۰) → کف باید «آگاه از دامنه» باشد.
 *
 * این نقشه به‌صورت مشترک در دو نقطه مصرف می‌شود تا هرگز واگرا نشوند:
 *   ۱) ScoreProjectionListener::handle  — کف/سقفِ لحظه‌ایِ پروجکشن زنده
 *   ۲) ScoresRebuildCommand             — بازسازی پروجکشن از لجر score_events
 *
 * کرانه‌ها بر اساس رفتار واقعی نویسندگان هر دامنه انتخاب شده‌اند:
 *   - fraud: قرارداد 0..100 (FraudDetectionService سقف ۱۰۰ دارد؛ FIX-X17)
 *   - task:  قرارداد 0..100 (ریسک خام = AVG(anti_fraud_score) در 0..100)
 *   - xp_*:  کف ۰ بدون سقف — موتور لول از لجر می‌خواند (getDomainScore) و
 *            هیچ خوانندهٔ پروجکشن‌محوری به سقف ۱۰۰ِ قبلی وابسته نیست
 *   - social_trust / trust_*: ‎[-100, 100]‎ — منفی مجاز است (TrustService
 *             هشدار critical_drop را زیر ‎-50 می‌فرستد)؛ سقف ۱۰۰ با
 *             weekly_recovery «capped at 100» هم‌راستاست و کف ‎-100‎
 *             قرارداد محصولی برای مهار انباشت جریمه است
 *   - بقیهٔ دامنه‌ها (ناشناخته/ثابت دیگر): محافظه‌کارانه [0, 100] — همان
 *             رفتار میراثیِ «هر چیز بین ۰ تا ۱۰۰»، مستند و پیش‌بینی‌پذیر
 */
final class ScoreDomainPolicy
{
    /**
     * سقفِ «بی‌کران» برای دامنه‌هایی مثل xp_* که نباید سقف ۱۰۰ بگیرند.
     * مقدارِ متناهیِ بزرگ نگه داشته می‌شود تا داخل GREATEST/LEASTِ SQL هم
     * به‌صورت پارامتر bind شود (decimal(24,4) ستون score با فاصله از آن دور است).
     */
    public const UNBOUNDED = 1.0e15;

    /**
     * کرانهٔ [floor, cap] یک دامنه را برمی‌گرداند.
     *
     * @return array{float, float} [کف، سقف]
     */
    public static function bounds(string $domain): array
    {
        $domain = ScoreDomain::normalize($domain);

        return match (true) {
            $domain === ScoreDomain::Fraud->value => [0.0, 100.0],
            $domain === ScoreDomain::Task->value => [0.0, 100.0],
            str_starts_with($domain, ScoreDomain::PREFIX_XP) => [0.0, self::UNBOUNDED],
            // 🛡️ FIX-R49-N11: دامنه‌های انباشتی — کف ۰، بدون سقف (تاریخچهٔ برد/اعتبار)
            $domain === ScoreDomain::PredictionAccuracy->value => [0.0, self::UNBOUNDED],
            $domain === ScoreDomain::Reputation->value
                || str_starts_with($domain, ScoreDomain::PREFIX_REPUTATION) => [0.0, self::UNBOUNDED],
            $domain === ScoreDomain::SocialTrust->value
                || str_starts_with($domain, ScoreDomain::PREFIX_TRUST) => [-100.0, 100.0],
            default => [0.0, 100.0],
        };
    }

    /**
     * یک مقدار را در کرانهٔ دامنهٔ خود مهار می‌کند (برای replay مسیر rebuild
     * و مقدار INSERTِ ردیف تازه در listener).
     */
    public static function clamp(string $domain, float $value): float
    {
        [$floor, $cap] = self::bounds($domain);

        return min($cap, max($floor, $value));
    }
}
