<?php

declare(strict_types=1);

namespace App\Services\Score;

use App\Models\Score as ScoreModel;
use App\Enums\ScoreDomain;

/**
 * ScoreQueryService (Read Model / Query Side)
 * 
 * Handles ONLY the reading of scores from the projection table (user_scores) or cache.
 * Now uses Redis Hash for O(1) performance and atomic updates.
 */
class ScoreQueryService
{
    private \Core\Cache $cache;
    private \Core\Database $db;
    private ScoreModel $scoreModel;
    public function __construct(
        \Core\Cache $cache,
        \Core\Database $db,
        ScoreModel $scoreModel
    ) {        $this->cache = $cache;
        $this->db = $db;
        $this->scoreModel = $scoreModel;

            }

    /**
     * Reads score utilizing Redis Hash cache and projection DB.
     */
    public function getScore(string $entityType, int $entityId, string $domain): float
    {
        $domain = ScoreDomain::normalize($domain);
        $cacheKey = "score:{$entityType}:{$entityId}";

        $projectionScore = null;
        $redis = null;
        try {
            $redis = $this->cache->redis();
            if ($redis) {
                // Try to get from Redis Hash
                $cached = $redis->hGet($cacheKey, $domain);
                if ($cached !== false) {
                    return (float)$cached;
                }
            }
        } catch (\Throwable $e) {
            // S3-M4 FIX: رشتهٔ لاگ خراب ('[ScoreQueryService\]') اصلاح شد.
            @error_log('[ScoreQueryService] redis read failed: ' . $e->getMessage());
        }

        if ($projectionScore === null) {
            try {
                if ($entityType === 'user') {
                    $stmt = $this->db->prepare("SELECT score FROM user_scores WHERE user_id = ? AND domain = ? LIMIT 1");
                    $stmt->execute([$entityId, $domain]);
                    $value = $stmt->fetchColumn();
                    $projectionScore = $value !== false ? (float)$value : $this->scoreModel->getDomainScore($entityId, $domain);
                } else {
                    $projectionScore = $this->scoreModel->getTotal($entityId, $entityType, $domain);
                }

                // Hydrate the Redis Hash
                if ($redis !== null) {
                    $redis->hSet($cacheKey, $domain, $projectionScore);
                    $redis->expire($cacheKey, 3600);
                }
            } catch (\Throwable $e) {
                // S3-M4 FIX (S33-B3 audit): قبلاً شکست DB بی‌صدا به 0.0 تبدیل
                // می‌شد — مصرف‌کنندهٔ حساس (RiskDecisionService::effectiveFraudScore)
                // در outage امتیاز fraud=0 می‌دید و مسیر allow باز می‌شد؛ لاگش هم
                // رشتهٔ خراب داشت و هیچ‌وقت دیده نمی‌شد. اکنون fail-closed: خطا
                // پرتاب می‌شود؛ FraudGuardService::handleSystemFailure (H-11) برای
                // اقدامات مالی deny می‌دهد و مصرف‌کنندگان دیگر try/catch دارند.
                @error_log('[ScoreQueryService] projection read failed: ' . $e->getMessage());
                throw new \RuntimeException(
                    'Score projection unavailable for ' . $entityType . ':' . $entityId . ':' . $domain,
                    0,
                    $e
                );
            }
        }

        return $projectionScore;
    }
}
