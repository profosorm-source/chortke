<?php

declare(strict_types=1);

namespace App\Services\Score;

use App\Models\Score as ScoreModel;
use Core\EventDispatcher;
use App\Enums\ScoreDomain;
use App\Events\ScoreDeltaAppendedEvent;
use App\Services\AntiFraud\FraudDetectionService;
use App\Services\Score\ScoreDomainPolicy;

/**
 * ScoreCommandService (Write Model / Command Side)
 * 
 * Handles ONLY the addition of score events to the Event Store (score_events ledger).
 * It does NOT update the read projection synchronously to prevent DB locks,
 * but it DOES update the Redis Cache atomic hash.
 * 
 * 🛡️ H-2 Fix: Expanded AntiFraud protection for all domains & entity types
 *
 * 🛡️ FIX-X357 (راند ۹۱): به‌روزرسانی Redis از داخل executor تراکنشی بیرون آمد.
 * قبلاً hIncrByFloat داخل closureِ بازخوانی‌شوندهٔ runWithRetry اجرا می‌شد؛ روی
 * deadlock، کل closure دوباره اجرا می‌شد و چون Redis تراکنشی نیست، افزایش کش
 * «دوبار» می‌افتاد → کش از لجر جلو می‌زد و ScoreQueryService که اول Redis را
 * می‌خواند مقدار غلط برمی‌گرداند. اکنون افزایش کش دقیقاً یک‌بار، پس از
 * COMMIT موفق (post-commit) انجام می‌شود؛ لاگر + outbox داخل تراکنش می‌مانند
 * (اتمیک با append لجر و خودشان rollback-safe اند).
 */
class ScoreCommandService
{
    private \Core\Cache $cache;
    private \App\Contracts\LoggerInterface $logger;
    private ScoreModel $scoreModel;
    private ?FraudDetectionService $fraudService;
    private ?\Core\TransactionWrapper $transactionWrapper;
    private ?\App\Services\OutboxService $outbox;
    private ?\App\Services\DistributedLockService $lockService;
    private \App\Policies\RateLimitPolicy $rateLimitPolicy;

    public function __construct(

        \Core\Cache $cache,
        \App\Contracts\LoggerInterface $logger,
        ScoreModel $scoreModel,
        \App\Policies\RateLimitPolicy $rateLimitPolicy,
        ?FraudDetectionService $fraudService = null,
        ?\Core\TransactionWrapper $transactionWrapper = null,
        ?\App\Services\OutboxService $outbox = null,
        ?\App\Services\DistributedLockService $lockService = null
    ) {
        $this->cache = $cache;
        $this->logger = $logger;
        $this->scoreModel = $scoreModel;
        $this->fraudService = $fraudService;
        $this->transactionWrapper = $transactionWrapper;
        $this->outbox = $outbox;
        $this->lockService = $lockService;
        $this->rateLimitPolicy = $rateLimitPolicy;
    }

    /**
     * 🛡️ FIX-R48-N2 (راند ۴۸ — نقص حیاتی بچ T27): ادعای ایدمپوتنتِ راستی‌آزمایی‌شده
     * با لجر. کلید Redis به‌تنهایی مرز حقیقت نیست: اگر فرایند بین claim و COMMIT
     * بمیرد، کلیدِ ۷روزه باقی می‌ماند و retryهای بعدی بی‌صدا «موفق» می‌شدند در
     * حالی که ردیف لجر هرگز نوشته نشده بود (گم‌شدگی خاموش XP/امتیاز — N2).
     * رفتار در برخورد با کلید موجود:
     *   • ردیف لجر با همین کلید هست → skip واقعی (اجرای پیشین)؛
     *   • ردیف نیست → ادعای یتیم: حذف + ادعای مجدد (اگر در رقابتِ reclaim با
     *     worker دیگری باختیم → skip؛ آن worker در حال نوشتن است)؛
     *   • وارسی لجر شکست خورد → skip محافظه‌کارانه (رفتار قبلی؛ TTL عاقبت می‌گذرد).
     * خروجی: true = این فراخوانی skip شود؛ false = ادعا در دستِ توست.
     * $ledgerPrefix همان پیشوندی است که addEventِ این مسیر می‌نویسد:
     * 'd:' برای applyDelta/applyDeltaBatch و 's:' برای مسیرهای سیستم.
     */
    private function claimIdempotencyVerified(\Redis $redis, string $idemKey, string $idempotencyKey, string $ledgerPrefix, string $logChannel): bool
    {
        $claimedNow = $redis->set($idemKey, 1, ['NX', 'EX' => 86400 * 7]);
        if ($claimedNow !== false) {
            return false;
        }
        try {
            $alreadyApplied = $this->scoreModel->idempotencyKeyExists($ledgerPrefix . $idempotencyKey);
        } catch (\Throwable $e) {
            $this->logger->warning($logChannel . '.ledger_check_failed', [
                'idempotency_key' => $idempotencyKey,
                'error'           => $e->getMessage(),
            ]);
            return true;
        }
        if ($alreadyApplied) {
            $this->logger->info($logChannel, ['idempotency_key' => $idempotencyKey]);
            return true;
        }
        $this->logger->warning($logChannel . '.orphan_claim_reclaimed', ['idempotency_key' => $idempotencyKey]);
        $redis->del($idemKey);
        $reclaimed = $redis->set($idemKey, 1, ['NX', 'EX' => 86400 * 7]);
        if ($reclaimed === false) {
            return true; // رقابتِ reclaim را worker دیگری برد
        }
        return false;
    }

    /**
     * Appends a score delta to the event ledger and dispatches an event.
     *
     * 🛡️ H-2: AntiFraud for ALL domains, velocity check, alternating pattern, delta cap
     * 🛡️ FIX-X357: Redis update پس از COMMIT موفق (خارج از executor بازخوانی‌شونده)
     */
    /**
     * @param array<string, mixed> $meta
     */
    public function applyDelta(string $entityType, int $entityId, string $domain, float $delta, string $source, array $meta = [], ?string $idempotencyKey = null, ?float $deltaCap = 100.0): bool
    {
        // S3-H3 FIX (S33-B3 audit): the idempotency claim moved BELOW all guards
        // (rate limit / fraud / velocity / alternating / floor). Previously it was
        // taken first with a non-atomic SETNX+EXPIRE pair and never released — so
        // every refused attempt (rate-limit, fraud block, …) left an immortal key
        // that made all legitimate RETRIES of the same event silently no-op.
        // Claiming now happens with a single atomic SET NX EX, only when the
        // guards passed, and is released on every failure path (releaseClaim).

        // 🛡️ Rate Limit: prevent high-frequency score spam (از طریق RateLimitPolicy یکپارچه)
        try {
            $ratePolicy = $this->rateLimitPolicy;
            $scoreKey = "{$entityType}_{$entityId}_{$domain}";
            if (!$ratePolicy->check('score_apply', $scoreKey)) {
                $this->logger->warning('score.rate_limit_exceeded', ['entity_type' => $entityType, 'entity_id' => $entityId]);
                return false;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('score.rate_limit_policy_failed', ['error' => $e->getMessage()]);
            // Non-blocking: allow in case RateLimitPolicy is not available
        }

        $domain = ScoreDomain::normalize($domain);

        // ═══════════════════════════════════════════════════════════════
        // 🛡️ H-2 Fix: چهار لایه محافظتی AntiFraud
        // ═══════════════════════════════════════════════════════════════

        // 1️⃣ Baseline Fraud Check (همه entityType‌ها، هم delta مثبت و هم منفی)
        // FIX-M28-07 (یافتهٔ موازی M28 — میرایی معکوس): گارد قبلی برای موجودیت با
        // امتیاز ≥۸۵ «هیچ» دلتای جدیدی ثبت نمی‌کرد — از جمله شواهد تقلبِ مثبت در
        // دامنهٔ fraud (انباشت شواهد علیه پرریسک‌ترین‌ها دقیقاً همان‌جا متوقف می‌شد)
        // و دلتاهای منفی (اصلاح امتیاز ادمین/مسیرهای کاهشی — کاربر ≥۸۵ دیگر
        // هرگز قابل اصلاح نبود)؛ در ≥۵۰ هم همه‌چیز نصف می‌شد. منطق درست: مهار
        // فقط برای «پاداش‌دادن» است — دلتای مثبتِ دامنه‌های غیر-fraud به موجودیت
        // پرریسک بلاک/نصف می‌شود؛ شواهد fraud مثبت و دلتاهای منفی همیشه کامل
        // ثبت می‌شوند (مسیر دسته‌ای applyBatchGuards صرفاً پاداش XP است و عمداً
        // همین قرارداد سخت‌گیرانه را برای پاداش نگه می‌دارد).
        if ($this->fraudService !== null) {
            try {
                $fraudScore = $this->fraudService->calculateFraudScore($entityId);
                $isFraudEvidence = $delta > 0 && $domain === ScoreDomain::Fraud->value;
                $isReduction = $delta < 0;
                $exempt = $isFraudEvidence || $isReduction;

                if ($fraudScore >= 85 && !$exempt) {
                    $this->logger->warning('antifraud.score_blocked', [
                        'entity_id' => $entityId,
                        'entity_type' => $entityType,
                        'domain' => $domain,
                        'delta' => $delta,
                        'fraud_score' => $fraudScore
                    ]);
                    return false;
                } elseif ($fraudScore >= 50 && !$exempt) {
                    $penalty = ($entityType === 'user') ? 0.5 : 0.7;
                    $delta *= $penalty;
                    $meta['antifraud_penalty'] = true;
                    $meta['fraud_score'] = $fraudScore;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('antifraud.service_unavailable', ['error' => $e->getMessage()]);
            }
        }

        // 2️⃣ Score Velocity Check: حداکثر ۳۰ درخواست امتیاز در دقیقه
        try {
            $redis = $this->cache->redis();
            if ($redis) {
                $velocityKey = "score_velocity:{$entityType}:{$entityId}";
                $currentCount = int_value($redis->get($velocityKey));
                if ($currentCount >= 30) {
                    $this->logger->warning('antifraud.score_velocity_exceeded', [
                        'entity_id' => $entityId, 'velocity' => $currentCount,
                    ]);
                    return false;
                }
                $redis->multi();
                $redis->incr($velocityKey);
                $redis->expire($velocityKey, 60);
                $redis->exec();
            }
        } catch (\Throwable $e) {
            $this->logger->debug('score.velocity_cache_failed', ['error' => $e->getMessage()]);
            // intentional: Redis cache operation — non-blocking, failure safe
        }

        // 3️⃣ Alternating +/- Detection: شناسایی الگوی نوسانی
        if ($delta != 0) {
            try {
                $redis = $this->cache->redis();
                if ($redis) {
                    $altKey = "score_alt:{$entityType}:{$entityId}:{$domain}";
                    $lastSign = $redis->get($altKey);
                    $currentSign = $delta > 0 ? '+' : '-';
                    if ($lastSign !== false && $lastSign !== $currentSign) {
                        // ✅ Pipeline: incr + expire در یک round-trip
                        $altCountKey = "score_alt_count:{$entityType}:{$entityId}:{$domain}";
                        $redis->multi();
                        $redis->incr($altCountKey);
                        $redis->expire($altCountKey, 300);
                        $results   = $redis->exec();
                        $flipCount = $results[0] ?? 0;
                        if ($flipCount >= 5) {
                            $this->logger->warning('antifraud.score_alternating_pattern', [
                                'entity_id' => $entityId, 'domain' => $domain, 'flip_count' => $flipCount,
                            ]);
                            return false;
                        }
                    } else {
                        $redis->del("score_alt_count:{$entityType}:{$entityId}:{$domain}");
                    }
                    $redis->setex($altKey, 300, $currentSign);
                }
            } catch (\Throwable $e) {
                $this->logger->debug('score.alternating_cache_failed', ['error' => $e->getMessage()]);
                // intentional: Redis cache operation — non-blocking, failure safe
            }
        }

        // 4️⃣ Absolute Delta Cap: سقف ۱۰۰ امتیاز برای هر تراکنش
        // 🛡️ FIX-R48-N4 (راند ۴۸ — نقص حیاتی بچ T27): کپ مطلق ±۱۰۰ پیش‌فرضِ
        // ضدسوءاستفاده می‌ماند، اما فراخوانندهٔ سیستمیِ دارای مبلغِ سیاست‌محور
        // (مثل واپاشی XP که نرخ درصدی‌اش در migration 2026_11_15_0001 مستند
        // شده: xp_decay_vip_first_day=0.5) می‌تواند cap خودش را بدهد؛
        // null = بدون کپ مطلق — کف/سقف دامنه از ScoreDomainPolicy و کف
        // واپاشی در XpService همچنان اعمال می‌شوند. تا امروز کپِ مطلق،
        // ریزش ۵۰٪ VIP را برای XP>200 به -100 برش می‌زد و سیاستِ مستندِ
        // کارفرما را عملاً دست‌نیافتنی می‌کرد (N4).
        if ($deltaCap !== null) {
            if ($delta >  $deltaCap)  $delta =  $deltaCap;
            if ($delta < -$deltaCap)  $delta = -$deltaCap;
        }

        // 5️⃣ Negative Floor Guard + 6️⃣ Ceiling Guard — 🛡️ FIX-R49-N6 (راند ۴۹ —
        // یافتهٔ N6 گزارش ممیزی): تا امروز هر دو خوانش getTotal (کفِ دامنه و
        // سقفِ آن) «بیرون از قفل و بیرون از تراکنش» انجام می‌شد و executor فقط
        // addEvent می‌نوشت؛ دو دلتای هم‌زمان روی همان entity+domain هر دو
        // مجموعِ کهنه را می‌دیدند، هر دو از clamp رد می‌شدند و مجموع لجر از
        // کرن دامنه بیرون می‌رفت (TOCTOU). اکنون هر دو گارد داخل executorِ
        // قفل‌شده/تراکنشی، با خوانشِ تازهٔ getTotal اعمال می‌شوند (هم‌الگوی
        // applySystemSet که قفل را پیش از خوانش لجر می‌گیرد). نتیجهٔ no-op
        // (کف/سقف قبلاً رسیده) ادعای ایدمپوتنسی را آزاد می‌کند تا retry بتواند
        // دوباره ارزیابی کند — همان قراردادِ قبلیِ noopِ پیش از claim.

        // ═══════════════════════════════════════════════════════════════
        // 🛡️ Distributed Lock via Redis (DistributedLockService)
        // ═══════════════════════════════════════════════════════════════
        // ═══════════════════════════════════════════════════════════════
        // 🛡️ Idempotency Claim — POST-guards, atomic, releasable
        // ═══════════════════════════════════════════════════════════════
        $idemKey = $idempotencyKey !== null ? "score_idemp:{$idempotencyKey}" : '';
        $claimed = false;
        if ($idempotencyKey !== null) {
            try {
                $redis = $this->cache->redis();
                if ($redis) {
                    // S3-L1 FIX: single-command atomic claim with TTL — the old
                    // SETNX+EXPIRE pair could die between commands and leave an
                    // immortal key that permanently suppressed valid retries.
                    // 🛡️ FIX-R48-N2: برخورد با کلیدِ موجود فقط پس از تأییدِ وجودِ
                    // ردیف لجر skip می‌شود (ادعای یتیمِ کرش‌مانده بازپس‌گیری می‌گردد).
                    if ($this->claimIdempotencyVerified($redis, $idemKey, $idempotencyKey, 'd:', 'score.idempotent_skip')) {
                        return true;
                    }
                    $claimed = true;
                }
            } catch (\Throwable $e) {
                $this->logger->debug('score.idempotency_cache_failed', ['error' => $e->getMessage()]);
                // intentional: Redis cache operation — non-blocking, failure safe
            }
        }

        // S3-H3: release the claim on every failure path so a retry with the same
        // event key can succeed (pattern parity with applySystemSet).
        $releaseClaim = function () use (&$claimed, $idemKey): void {
            if (!$claimed) return;
            $claimed = false;
            try {
                $redis = $this->cache->redis();
                if ($redis && $idemKey !== '') {
                    $redis->del($idemKey);
                }
            } catch (\Throwable $e) {
                $this->logger->debug('score.claim_release_failed', ['error' => $e->getMessage()]);
            }
        };

        $lockResource = "score_delta:{$entityType}:{$entityId}:{$domain}";
        $lockToken = null;

        if ($this->lockService) {
            // FIX-F-04: config lock.fail_closed=true (پیش‌فرض سراسری) در این فراخوانی
            // شکست می‌خورد — هم رقابت قفل (acquired=false) و هم استثنای fail-closedِ
            // DistributedLockService قبلاً catch و لاگ می‌شد و append امتیاز بدون قفل
            // ادامه می‌یافت (شکست fail-closed در همین نقطه بی‌اثر می‌شد).
            // اکنون در حالت fail-closed، ناتوانی از کسب قفل = عدم append (throw)؛
            // در حالت fail_closed=false (تک‌سرور) رفتار قدیمیِ graceful حفظ می‌شود.
            $failClosed = (bool) config('lock.fail_closed', true);
            $acquired = false;
            $acquireError = null;
            try {
                $lock = $this->lockService->acquire($lockResource, 10, 5);
                $acquired = (bool)($lock['acquired'] ?? false);
                if ($acquired) {
                    $lockToken = $lock['token'];
                }
            } catch (\Throwable $e) {
                $acquireError = $e;
                $this->logger->warning('score.lock_exception', ['error' => $e->getMessage()]);
            }

            if (!$acquired) {
                if ($failClosed) {
                    $releaseClaim();
                    throw new \RuntimeException(
                        'score.applyDelta: distributed lock for ' . $lockResource . ' is unavailable '
                        . '(lock.fail_closed=true); refusing to append the score event without the lock.',
                        503,
                        $acquireError
                    );
                }
                $this->logger->warning('score.lock_failed', [
                    'entity_type' => $entityType, 'entity_id' => $entityId, 'domain' => $domain,
                ]);
            }
        }

        try {
            // 1. Immutable Event Sourcing (فقط DB داخل تراکنش — FIX-X357: Redis بیرون آمد)
            $duplicate = false;
            $noOp = false;
            $appliedDelta = $delta;
            $executor = function() use ($entityType, $entityId, $domain, $delta, $source, $meta, $idempotencyKey, &$duplicate, &$noOp, &$appliedDelta) {
                // 🛡️ FIX-R49-N6 (راند ۴۹): گاردهای کف/سقف دامنه اکنون «زیر قفل و
                // داخل تراکنش» و با خوانش تازهٔ getTotal اعمال می‌شوند — قبلاً هر
                // دو خوانش بیرون از قفل بودند و دو دلتای هم‌زمان با مجموعِ کهنه
                // از clamp رد می‌شدند و لجر را از کرن دامنه بیرون می‌بردند (TOCTOU).
                $delta = $this->applyNegativeFloorGuard($entityType, $entityId, $domain, $delta, $meta, $noOp);
                if ($noOp) {
                    return true; // امتیاز از قبل زیر کف است — هیچی کم نکن
                }
                // T27-07: سقفِ دامنه هم مثل کف در لجر اعمال می‌شود (قبلاً فقط پروجکشن
                // سقف ۱۰۰ را می‌چسباند و SUM لجر مثلاً fraud=135 می‌شد).
                if ($delta > 0) {
                    $capped = $this->clampDeltaToDomainBounds($entityType, $entityId, $domain, $delta, $meta);
                    if ($capped === null) {
                        $noOp = true;
                        return true; // دامنه از قبل در سقف است — چیزی برای افزودن نیست
                    }
                    $delta = $capped;
                }
                $appliedDelta = $delta;

                // 🛡️ X380: addEvent اکنون id ردیف لجر را برمی‌گرداند (X379/X380)؛
                // id فقط برای بار رویداد outbox مصرف می‌شود و مرز بازگشت bool می‌ماند.
                $rowId = $this->scoreModel->addEvent([
                    'entity_type' => $entityType,
                    'entity_id'   => $entityId,
                    'domain'      => $domain,
                    'delta'       => $delta,
                    'source'      => $source,
                    'meta'        => $meta,
                    'idempotency_key' => $idempotencyKey !== null ? 'd:' . $idempotencyKey : null,
                ]);

                if ($rowId === -1 && $idempotencyKey !== null) {
                    $duplicate = true; // قبلاً در لجر ثبت شده — بدون اثر دوباره
                    return true;
                }

                if ($rowId > 0) {
                    if ($this->outbox) {
                        // 🛡️ X380: رویداد، id ردیف لجر را حمل می‌کند (ناوردای پروجکشن-پشت-لجر)
                        $this->outbox->recordEvent(
                            new ScoreDeltaAppendedEvent($entityType, $entityId, $domain, $delta, $source, (int)$rowId)
                        );
                    }
                }

                return $rowId > 0;
            };

            $success = $this->transactionWrapper
                ? $this->transactionWrapper->runWithRetry($executor)
                : $executor();

            // 🛡️ FIX-X357: افزایش کش دقیقاً یک‌بار، فقط پس از COMMIT موفق —
            // روی retry تشنجی، executor دوباره اجرا می‌شود ولی این بلوک نه.
            if ($success && !$duplicate) {
                if ($noOp) {
                    // 🛡️ FIX-R49-N6: no-op یعنی چیزی نوشته نشد — ادعای ایدمپوتنسی
                    // آزاد شود تا retry بعدی بتواند دوباره ارزیابی کند (همان
                    // قراردادِ noopِ پیش‌از-claim در نسخهٔ قبل).
                    $releaseClaim();
                } else {
                    $this->incrementScoreCache($entityType, $entityId, $domain, $appliedDelta);
                }
            } else {
                // S3-H3: the write failed — release the idempotency claim so the
                // event can be retried instead of being swallowed forever.
                $releaseClaim();
            }

            if ($success && !$this->outbox) {
                $this->logger->warning('score.outbox_unavailable', [
                    'entity_type' => $entityType,
                    'entity_id'   => $entityId,
                    'domain'      => $domain,
                    'message'     => 'OutboxService is not injected — domain event was NOT dispatched',
                ]);
            }

            return $success;
        } catch (\Throwable $e) {
            $releaseClaim();
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'   => 'score.applyDelta',
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'domain'      => $domain,
                'source'      => $source,
            ]);
            throw $e;
        } finally {
            if ($lockToken && $this->lockService) {
                try {
                    $this->lockService->release($lockResource, $lockToken);
                } catch (\Throwable $e) {
                $this->logger->debug('score.lock_release_failed', ['error' => $e->getMessage()]);
                // intentional: Redis cache operation — non-blocking, failure safe
            }
            }
        }
    }

    /**
     * 5️⃣ Negative Floor Guard — 🛡️ FIX-R49-N6 (راند ۴۹): از بدنهٔ بیرونِ قفلِ
     * applyDelta به داخل executorِ قفل‌شده/تراکنشی منتقل شد تا خوانش getTotal
     * دیگر با دلتای هم‌زمانِ فرایند دیگر مسابقه ندهد (TOCTOU — N6).
     * کفِ «آگاه از دامنه» از ScoreDomainPolicy (تک‌منبع حقیقت) خوانده می‌شود
     * تا لجر با پروجکشن واگرا نشود: fraud/task/…: [0, 100] | trust_*: [-100, 100]
     * | xp_* و دامنه‌های انباشتی: [0, ∞). وقتی امتیاز از قبل زیر کف است،
     * $noOp=true می‌شود (بدون نوشتن) و وقتی فقط بخشی از دلتا جا هست، تا کف
     * مهار می‌شود و اثر clamp در meta ثبت می‌گردد (S3-M10: مقدار اصلی حفظ می‌شود).
     * خطای خواندن = fail-open (دلتای اصلی بدون تغییر).
     *
     * @param array<string, mixed> $meta
     */
    private function applyNegativeFloorGuard(string $entityType, int $entityId, string $domain, float $delta, array &$meta, bool &$noOp): float
    {
        if ($delta >= 0) {
            return $delta;
        }
        $preFloorDelta = $delta;
        try {
            $domainFloor = ScoreDomainPolicy::bounds($domain)[0];
            $currentTotal = $this->scoreModel->getTotal($entityId, $entityType, $domain);
            $projected = $currentTotal + $delta;
            if ($projected < $domainFloor) {
                // Clamp: فقط تا کفِ دامنه کم کن
                $delta = $domainFloor - $currentTotal;
                if ($delta >= 0) {
                    // امتیاز از قبل زیر کف است — هیچی کم نکن
                    $this->logger->info('score.negative_floor_hit', [
                        'entity_type' => $entityType,
                        'entity_id' => $entityId,
                        'domain' => $domain,
                        'current' => $currentTotal,
                        'floor' => $domainFloor,
                        'requested_delta' => $preFloorDelta,
                    ]);
                    $noOp = true;
                    return 0.0;
                }
                $meta['negative_floor_clamped'] = true;
                $meta['original_delta'] = $preFloorDelta;
            }
        } catch (\Throwable $e) {
            // اگه خوندن امتیاز فعلی فیل شد، ادامه بده (fail-open)
            $this->logger->warning('score.floor_check_failed', ['error' => $e->getMessage()]);
        }
        return $delta;
    }

    /**
     * T27-07: دلتا را در کرانهٔ [کف، سقف] دامنه نسبت به مجموع فعلیِ لجر مهار می‌کند.
     * null = پس از مهار اثری باقی نمی‌ماند (بدون نوشتن). خطای خواندن = fail-open (دلتای اصلی).
     *
     * @param array<string, mixed> $meta
     */
    private function clampDeltaToDomainBounds(string $entityType, int $entityId, string $domain, float $delta, array &$meta): ?float
    {
        if ($delta == 0.0) {
            return $delta;
        }
        try {
            [$floor, $cap] = ScoreDomainPolicy::bounds($domain);
            $current = $this->scoreModel->getTotal($entityId, $entityType, $domain);
            $projected = $current + $delta;
            if ($projected >= $floor && $projected <= $cap) {
                return $delta;
            }
            $adjusted = ($projected < $floor ? $floor : $cap) - $current;
            if ($adjusted == 0.0 || ($adjusted > 0) !== ($delta > 0)) {
                $this->logger->info('score.bounds_noop', [
                    'entity_type' => $entityType, 'entity_id' => $entityId, 'domain' => $domain,
                    'current' => $current, 'requested_delta' => $delta,
                ]);
                return null;
            }
            $meta['bounds_clamped'] = true;
            $meta['original_delta'] = $delta;
            return $adjusted;
        } catch (\Throwable $e) {
            $this->logger->warning('score.bounds_check_failed', ['error' => $e->getMessage()]);
            return $delta;
        }
    }

    /**
     * 🛡️ FIX-X357: افزایش کش هش امتیاز (score:{type}:{id} فیلد domain) —
     * همیشه post-commit فراخوانی می‌شود تا روی retry/شکستِ commit دوبار اجرا نشود.
     * ✅ Pipeline: hIncrByFloat + expire در یک round-trip
     */
    private function incrementScoreCache(string $entityType, int $entityId, string $domain, float $delta): void
    {
        try {
            $redis = $this->cache->redis();
            if ($redis) {
                $cacheKey = "score:{$entityType}:{$entityId}";
                // T27-07: فقط فیلدِ موجود افزایش می‌یابد؛ hIncrByFloat روی فیلد غایب «مقدار ناقص»
                // (فقط دلتا) می‌ساخت که بعد به‌جای امتیاز کامل خوانده می‌شد. فیلد غایب = read-through از DB.
                // 🛡️ FIX-R50-N12 (راند ۵۰ — یافتهٔ N12): چکِ hExists و افزایش، پیش از این
                // دو فرمان جدا بودند؛ در پنجرهٔ بین آن دو، listener پروجکشن (بازسازی از
                // outbox) همان فیلد را hDel می‌کرد و hIncrByFloat بعدی، هش را «فقط با همین
                // دلتا» از نو می‌ساخت — کشِ مقدارِ ناقص. اکنون HEXISTS + HINCRBYFLOAT +
                // EXPIRE در یک اسکریپت Lua اتمیک اجرا می‌شوند؛ false یعنی فیلد غایب است و
                // خوانندهٔ بعدی read-through از DB مقدار کامل را می‌سازد.
                // نکته: فرمان خام EVAL با rawCommand ارسال می‌شود (معماری یکسان در
                // تولید) — متد \Redis::eval در محیط تستِ Mockery قابل-جایگزینی نیست
                // و پیاده‌سازی واقعیِ بدون-اتصال اجرا می‌شد؛ rawCommand همان فرمان
                // پروتکلی را می‌فرستد و تست‌پذیر است. rawCommand برخلاف متدهای
                // معمولی phpredis «پیشوند» (OPT_PREFIX) را خودکار اعمال نمی‌کند →
                // پیشوند از خود اتصال خوانده و دستی جلوی کلید می‌نشیند تا با
                // hGet/hDel همان کلید هم‌فضا بمانیم (کشف runtime probe راند ۵۰).
                $keyPrefix = '';
                try {
                    $keyPrefix = str_value($redis->getOption(\Redis::OPT_PREFIX));
                } catch (\Throwable $pe) {
                    $keyPrefix = '';
                }
                $redis->rawCommand(
                    'EVAL',
                    "if redis.call('HEXISTS', KEYS[1], ARGV[1]) == 1 then "
                    . "local v = redis.call('HINCRBYFLOAT', KEYS[1], ARGV[1], ARGV[2]) "
                    . "redis.call('EXPIRE', KEYS[1], tonumber(ARGV[3])) "
                    . "return v "
                    . "end "
                    . "return false",
                    1,
                    $keyPrefix . $cacheKey,
                    $domain,
                    (string)$delta,
                    '3600'
                );
            }
        } catch (\Throwable $e) {
            $this->logger->warning('score.redis_update_failed', [
                'entity_type' => $entityType, 'entity_id' => $entityId, 'domain' => $domain,
                'error' => $e->getMessage(), // FIX-R50-N12: علت شکست کش هم لاگ شود (قبلاً کور بود)
            ]);
        }
    }

    /**
     * 🛡️ FIX-X359 (راند ۹۱): مسیر دلتای سیستمی — لجر + outbox در یک تراکنش،
     * بدون گاردهای کاربر-محور.
     *
     * تفاوت با applyDelta (عمدی و مستند):
     *  - بدون Rate-Limit، Velocity، Alternating-Sign، کپ ±100 و ضریب AntiFraud
     *    (واپاشی/بازسازی سیستمی نباید قربانی سقف‌های رفتار کاربر شود)
     *  - بدون Negative-Floor روی جمع لجر — مهارِ کف/سقف وظیفهٔ پروجکشن است
     *    (ScoreDomainPolicy در listener) و خودِ دلتای سیستمی از قبل حساب‌شده است
     *  - بدون نوشتن Redis در همین متد — پروجکشن به‌صورت async از outbox
     *    به‌روز می‌شود و listener بعد از upsert، کش را hDel می‌کند؛ hIncr اینجا
     *    روی پروجکشنِ هنوز کهنه، مقدار غلط در کش می‌نوشت
     *  - ایدمپوتنسی مثل applyDelta با SETNX — کلید سیستمی مثلاً
     *    "fraud_decay:{uid}:{Y-m-d-H}" تا اجرای دوبارهٔ دستور در همان ساعت
     *    واپاشی مضاعف نزند (TTL هفت‌روزه مثل applyDelta)
     *
     * @param array<string, mixed> $meta
     */
    public function applySystemDelta(string $entityType, int $entityId, string $domain, float $delta, string $source, array $meta = [], ?string $idempotencyKey = null): bool
    {
        $domain = ScoreDomain::normalize($domain);

        // S3-H3 FIX (S33-B3 audit): atomic single-command claim (SET NX EX) with a
        // releaseClaim on every failure path — mirror of applySystemSet. The old
        // SETNX+EXPIRE pair was non-atomic (a crash between commands left an
        // immortal key) and failures after the claim permanently suppressed
        // legitimate retries of the same system event.
        $idemKey = $idempotencyKey !== null ? "score_sys_idemp:{$idempotencyKey}" : '';
        $claimed = false;
        if ($idempotencyKey !== null) {
            try {
                $redis = $this->cache->redis();
                if ($redis) {
                    // 🛡️ FIX-R48-N2: برخورد با کلیدِ موجود فقط با تأییدِ ردیف لجر
                    // skip می‌شود (پیشوند نوشتنِ این مسیر در لجر = 's:').
                    if ($this->claimIdempotencyVerified($redis, $idemKey, $idempotencyKey, 's:', 'score.system_idempotent_skip')) {
                        return true;
                    }
                    $claimed = true;
                }
            } catch (\Throwable $e) {
                $this->logger->debug('score.system_idempotency_cache_failed', ['error' => $e->getMessage()]);                // intentional: Redis cache operation — non-blocking, failure safe
            }
        }

        $releaseClaim = function () use (&$claimed, $idemKey): void {
            if (!$claimed) return;
            $claimed = false;
            try {
                $redis = $this->cache->redis();
                if ($redis && $idemKey !== '') {
                    $redis->del($idemKey);
                }
            } catch (\Throwable $e) {
                $this->logger->debug('score.system_claim_release_failed', ['error' => $e->getMessage()]);
            }
        };

        try {
            $executor = function () use ($entityType, $entityId, $domain, $delta, $source, $meta, $idempotencyKey) {
                // 🛡️ X380: id ردیف لجر — مرز بازگشت bool می‌ماند
                $rowId = $this->scoreModel->addEvent([
                    'entity_type' => $entityType,
                    'entity_id'   => $entityId,
                    'domain'      => $domain,
                    'delta'       => $delta,
                    'source'      => $source,
                    'meta'        => $meta,
                    'idempotency_key' => $idempotencyKey !== null ? 's:' . $idempotencyKey : null,
                ]);

                if ($rowId === -1 && $idempotencyKey !== null) {
                    return true; // T27-03: تکراری در لجر — بدون اثر دوباره
                }

                if ($rowId > 0 && $this->outbox) {
                    // 🛡️ X380: id ردیف لجر (applySystemDelta)
                    $this->outbox->recordEvent(
                        new ScoreDeltaAppendedEvent($entityType, $entityId, $domain, $delta, $source, (int)$rowId)
                    );
                }

                return $rowId > 0;
            };

            $success = $this->transactionWrapper
                ? $this->transactionWrapper->runWithRetry($executor)
                : $executor();

            if (!$success) {
                // S3-H3: release the claim so the event can be retried.
                $releaseClaim();
            }

            if ($success && !$this->outbox) {
                $this->logger->warning('score.system_outbox_unavailable', [
                    'entity_type' => $entityType,
                    'entity_id'   => $entityId,
                    'domain'      => $domain,
                ]);
            }

            return $success;
        } catch (\Throwable $e) {
            $releaseClaim();
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'   => 'score.applySystemDelta',
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'domain'      => $domain,
                'source'      => $source,
            ]);
            throw $e;
        }
    }

    /**
     * 🛡️ X362 (راند ۹۲): لنگرِ مطلقِ عملیات «set» روی لجر — آینهٔ applySystemDelta
     * با یک تفاوت محاسباتی: به‌جای «دلتا»، «مقدار مطلق هدف» گرفته می‌شود و دلتای
     * واقعی به‌صورت (clampedTarget − SUM لجر) در لحظهٔ نوشتن محاسبه می‌گردد.
     *
     * چرا لنگر لجری؟ تا دیروز «set» ادمین (ScoreService::createAdjustment) فقط
     * روی Redis/پروجکشن لنگر می‌انداخت (X68)؛ یعنی rebuild لجر هیچ اثری از
     * «set» نداشت و پس از هر بازسازی، مقدار setشده از بین می‌رفت. اکنون:
     *  - هدف ابتدا با ScoreDomainPolicy::clamp در کرانهٔ دامنه مهار می‌شود؛
     *  - raw از «حقیقت لجر» (Score::getTotal = SUM(delta)) خوانده می‌شود، نه
     *    Redis/پروجکشن که ممکن است کهنه باشند — اگر خواندن لجر شکست بخورد
     *    fail-closed هستیم (حدس زدن دلتا = خطر دوبرابرشدن لجر)؛
     *  - ردیف لجر با reason='admin_set' و metadata {op:set, target, pre_raw}
     *    نوشته می‌شود؛ هم listener (پروجکشن زنده) و هم replay دوباره‌سازی
     *    (ScoresRebuildCommand) این ردیف را «لنگر مطلق» می‌خوانند؛
     *  - ایدمپوتنسی SETNX با کلید پیش‌فرض admin_set:{entityId}:{domain}:md5(meta)
     *    (فراخوان می‌تواند کلید صریح بدهد)؛ در شکستِ نوشتن، کلید ادعاشده
     *    آزاد می‌شود تا retry ممکن بماند (الگوی release در X363)؛
     *  - بدون هیچ نوشتنِ Redis — پروجکشن async از outbox می‌آید (قرارداد X359).
     *
     * ⚠️ TOCTOU محدود: SUM لجر بیرون از تراکنش خوانده می‌شود؛ مسیر ادمین با
     * تناوب پایین است و رقابتِ میان‌خوانش‌ونوشتن، فقط دلتای set را جزئی جابه‌جا
     * می‌کند که خودِ لنگر مطلق در replay اصلاحش می‌کند.
     *
     * @param array<string, mixed> $meta
     */
    public function applySystemSet(int|string $entityId, string $domain, float $target, string $reason, array $meta = [], ?string $idempotencyKey = null): bool
    {
        // T27-07: خوانشِ raw لجر + محاسبهٔ دلتا + نوشتن باید نسبت به applyDelta همزمان اتمیک باشد
        // (وگرنه دلتای هم‌زمان باعث می‌شود مقدار نهایی با target نخواند). همان قفلِ applyDelta.
        $lockResource = 'score_delta:user:' . (int)$entityId . ':' . ScoreDomain::normalize($domain);
        $lockToken = null;
        if ($this->lockService) {
            $failClosed = (bool) config('lock.fail_closed', true);
            try {
                $lock = $this->lockService->acquire($lockResource, 10, 5);
                if (!empty($lock['acquired'])) {
                    $lockToken = $lock['token'];
                }
            } catch (\Throwable $e) {
                $this->logger->warning('score.set_lock_exception', ['error' => $e->getMessage()]);
            }
            if ($lockToken === null && $failClosed) {
                throw new \RuntimeException('score.applySystemSet: distributed lock for ' . $lockResource . ' is unavailable (lock.fail_closed=true).', 503);
            }
        }
        try {
            return $this->applySystemSetLocked($entityId, $domain, $target, $reason, $meta, $idempotencyKey);
        } finally {
            if ($lockToken && $this->lockService) {
                try {
                    $this->lockService->release($lockResource, $lockToken);
                } catch (\Throwable $e) {
                    $this->logger->debug('score.set_lock_release_failed', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /** @param array<string, mixed> $meta */
    private function applySystemSetLocked(int|string $entityId, string $domain, float $target, string $reason, array $meta = [], ?string $idempotencyKey = null): bool
    {
        $entityId = (int)$entityId;
        $domain = ScoreDomain::normalize($domain);
        $clampedTarget = ScoreDomainPolicy::clamp($domain, $target);

        // کلید پیش‌فرض: متمایز به‌ازای هر فراخوان (adjustment_id داخل meta باعث
        // یکتایی می‌شود) — setهای دوبارهٔ عمدی با meta متفاوت آزادانه عبور می‌کنند.
        if ($idempotencyKey === null || $idempotencyKey === '') {
            $metaJson = json_encode($meta); // 🛡️ FIX-PS-C2: گارد false
            $idempotencyKey = "admin_set:{$entityId}:{$domain}:" . md5($metaJson !== false ? $metaJson : '');
        }
        $idemKey = "score_sys_idemp:{$idempotencyKey}";

        $claimed = false;
        try {
            $redis = $this->cache->redis();
            if ($redis) {
                // S3-L1 FIX: atomic single-command claim (SET NX EX).
                // 🛡️ FIX-R48-N2: برخورد با کلیدِ موجود فقط با تأییدِ ردیف لجر
                // skip می‌شود (پیشوند نوشتنِ این مسیر در لجر = 's:').
                if ($this->claimIdempotencyVerified($redis, $idemKey, $idempotencyKey, 's:', 'score.system_set_idempotent_skip')) {
                    return true;
                }
                $claimed = true;
            }
        } catch (\Throwable $e) {
            $claimed = false;
            $this->logger->debug('score.system_set_idempotency_cache_failed', ['error' => $e->getMessage()]);
            // intentional: Redis cache operation — non-blocking, failure safe
        }

        $releaseClaim = function () use ($claimed, $idemKey): void {
            if (!$claimed) {
                return;
            }
            try {
                $redis = $this->cache->redis();
                $redis?->del($idemKey);
            } catch (\Throwable $e) {
                // غیرمسدودکننده — TTL هفت‌روزه کلید خودش منقضی می‌شود
            }
        };

        // raw از حقیقتِ لجر — fail-closed: بدون خوانشِ معتبرِ لجر، حدسِ دلتا ممنوع
        try {
            $ledgerRaw = $this->scoreModel->getTotal($entityId, 'user', $domain);
        } catch (\Throwable $e) {
            $releaseClaim();
            $this->logger->error('score.system_set_ledger_read_failed', [
                'entity_id' => $entityId, 'domain' => $domain, 'error' => $e->getMessage(),
            ]);
            return false;
        }

        $delta = $clampedTarget - $ledgerRaw;
        $fullMeta = array_merge(['op' => 'set', 'target' => $clampedTarget, 'pre_raw' => $ledgerRaw], $meta);

        try {
            $executor = function () use ($entityId, $domain, $delta, $reason, $fullMeta, $idempotencyKey) {
                // 🛡️ X380: id ردیف لجر — مرز بازگشت bool می‌ماند
                $rowId = $this->scoreModel->addEvent([
                    'entity_type' => 'user',
                    'entity_id'   => $entityId,
                    'domain'      => $domain,
                    'delta'       => $delta,
                    'source'      => $reason,
                    'meta'        => $fullMeta,
                    'idempotency_key' => 's:' . $idempotencyKey,
                ]);

                if ($rowId === -1) {
                    return true; // T27-03: تکراری در لجر — بدون اثر دوباره
                }

                if ($rowId > 0 && $this->outbox) {
                    // 🛡️ X380: id ردیف لجر (applySystemSet)
                    $this->outbox->recordEvent(
                        new ScoreDeltaAppendedEvent('user', $entityId, $domain, $delta, $reason, (int)$rowId)
                    );
                }

                return $rowId > 0;
            };

            $success = $this->transactionWrapper
                ? $this->transactionWrapper->runWithRetry($executor)
                : $executor();

            if (!$success) {
                // نوشتن لجر نشد — کلید ادعاشده آزاد شود تا تلاش بعدی مسدود نماند
                $releaseClaim();
                return false;
            }

            if (!$this->outbox) {
                $this->logger->warning('score.system_set_outbox_unavailable', [
                    'entity_id' => $entityId,
                    'domain'    => $domain,
                ]);
            }

            return true;
        } catch (\Throwable $e) {
            $releaseClaim();
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'   => 'score.applySystemSet',
                'entity_id'   => $entityId,
                'domain'      => $domain,
                'target'      => $clampedTarget,
            ]);
            throw $e;
        }
    }

    /**
     * 🛡️ X363 (راند ۹۲): الحاق اتمیکِ دسته‌دلتاها — یک تراکنش برای «همهٔ»
     * appendهای لجر + «همهٔ» رویدادهای outbox. انگیزه: XpService::award قبلاً
     * دو applyDelta جداگانه (xp_{context} و xp_global) در دو تراکنش می‌نوشت →
     * ناتمامیِ جزئی ممکن بود (ماژول commit شود، global نه یا برعکس).
     *
     * قرارداد هر دلتا:
     *   ['entityId' => int, 'entityType' => string (پیش‌فرض user), 'domain' => string,
     *    'delta' => float, 'source' => string, 'metadata' => array,
     *    'idempotencyKey' => ?string, 'system' => bool (پیش‌فرض false)]
     *
     * معناشناسی:
     *  - همهٔ کلیدهای غیرتهیِ idempotency پیش از تراکنش با SETNX ادعا می‌شوند؛
     *    پیشوند بر اساس پرچم system انتخاب می‌شود: score_sys_idemp:* برای
     *    مسیر سیستمی و score_idemp:* برای مسیر کاربر (XpService مسیر کاربر است).
     *  - کلیدی که از قبل ادعا شده = اجرای پیشین همان کار → آن آیتم «رد می‌شود»
     *    (بدون نوشتن دوباره، مثل applyDelta که true برمی‌گرداند) و بقیهٔ
     *    دسته عادی ادامه می‌یابد.
     *  - یک executor واحد داخل runWithRetry همهٔ addEvent + recordEvent را
     *    می‌نویسد؛ هر شکستِ addEvent → RuntimeException → rollback کامل
     *    (all-or-nothing؛ RuntimeException ترنزینت نیست پس retry بی‌مورد نمی‌شود).
     *  - بعد از COMMIT موفق: برای هر آیتمِ غیرسیستمیِ نوشته‌شده، hIncrByFloat
     *    کش «دقیقاً یک‌بار» (الگوی post-commitِ X357). آیتم‌های سیستمی هرگز
     *    hIncr نمی‌شوند (پروجکشن async از outbox می‌آید — قرارداد X359).
     *  - در catch: همهٔ کلیدهای ادعاشده (و کلید batch) آزاد و استثنا rethrow
     *    می‌شود تا retry فراخوان مسدود نماند.
     *  - این مسیر عمداً گاردهای رفتاری applyDelta (Rate-Limit/AntiFraud/
     *    Velocity/Alternating/کپ ±100/Negative-Floor) را ندارد؛ دلتاها را
     *    فراخوانِ قابل‌اعتماد (موتور XP) از پیش محاسبه کرده است.
     *
     * @param list<array<string, mixed>> $deltas
     * @return array{success: bool, results: list<bool>, skipped: list<int>, batch_skipped: bool}
     */
    public function applyDeltaBatch(array $deltas, ?string $batchKey = null): array
    {
        $count = count($deltas);
        if ($count === 0) {
            return ['success' => true, 'results' => [], 'skipped' => [], 'batch_skipped' => false];
        }

        $results = array_fill(0, $count, false);
        /** @var list<int> $skipped */
        $skipped = [];

        $redis = null;
        try {
            $redis = $this->cache->redis();
        } catch (\Throwable $e) {
            $redis = null;
        }

        // ۰) ایدمپوتنسی سطح دسته — کلید batch ادعا شود؛ اگر از قبل باشد، کل دسته skip
        $batchClaimed = false;
        if ($batchKey !== null && $batchKey !== '' && $redis) {
            $batchIdemKey = "score_batch_idemp:{$batchKey}";
            try {
                // S3-L1 FIX: atomic single-command claim (SET NX EX).
                if (!$redis->set($batchIdemKey, 1, ['NX', 'EX' => 86400 * 7])) {
                    $this->logger->info('score.batch_idempotent_skip', ['batch_key' => $batchKey]);
                    return [
                        'success'       => true,
                        'results'       => array_fill(0, $count, true),
                        'skipped'       => range(0, $count - 1),
                        'batch_skipped' => true,
                    ];
                }
                $redis->expire($batchIdemKey, 86400 * 7);
                $batchClaimed = true;
            } catch (\Throwable $e) {
                $batchClaimed = false;
                $this->logger->debug('score.batch_idempotency_cache_failed', ['error' => $e->getMessage()]);
                // intentional: Redis cache operation — non-blocking, failure safe
            }
        }

        // ۰.۵) T27-04: گاردهای ضدتقلب برای آیتم‌های `guarded` (قبل از هر claim آیتم‌ها)
        if ($this->applyBatchGuards($deltas)) {
            if ($batchClaimed && $redis) {
                try { $redis->del("score_batch_idemp:{$batchKey}"); } catch (\Throwable $e) {}
            }
            return [
                'success'       => true,
                'results'       => array_fill(0, $count, false),
                'skipped'       => [],
                'batch_skipped' => false,
                'guard_blocked' => true,
            ];
        }
        // ۱) ادعای همهٔ کلیدهای per-delta — آیتمِ از-قبل-ادعاشده skip می‌شود
        /** @var list<int> $active */
        $active = [];
        /** @var list<string> $claimedKeys */
        $claimedKeys = [];
        foreach ($deltas as $i => $d) {
            $key = $d['idempotencyKey'] ?? null;
            if (!is_string($key) || $key === '') {
                $active[] = $i;
                continue;
            }
            $idemKey = (!empty($d['system']) ? 'score_sys_idemp:' : 'score_idemp:') . $key;
            try {
                if ($redis) {
                    // S3-L1 FIX: atomic single-command claim (SET NX EX).
                    // 🛡️ FIX-R48-N2: skip فقط با تأییدِ ردیف لجر.
                    // 🛡️ FIX-R49-N7: پیشوند وارسیِ لجر هم اکنون هم‌راستا با نوشتنِ
                    // پایین‌دست است — 's:' برای آیتم سیستمی و 'd:' برای آیتم کاربری.
                    $ledgerPrefix = !empty($d['system']) ? 's:' : 'd:';
                    if ($this->claimIdempotencyVerified($redis, $idemKey, str_value($key), $ledgerPrefix, 'score.batch_item_idempotent_skip')) {
                        $skipped[] = $i;
                        $results[$i] = true; // اجرای پیشین همین دلتا — skip ایدمپوتنت
                        continue;
                    }
                    $claimedKeys[] = $idemKey;
                }
                $active[] = $i;
            } catch (\Throwable $e) {
                // ردیس در دسترس نیست → بدون ادعا/بدون آزادسازی، fail-open مثل applyDelta
                $active[] = $i;
            }
        }

        if ($active === []) {
            return ['success' => true, 'results' => $results, 'skipped' => $skipped, 'batch_skipped' => false];
        }

        $releaseAllClaims = function () use ($redis, $claimedKeys, $batchClaimed, $batchKey): void {
            if (!$redis) {
                return;
            }
            foreach ($claimedKeys as $k) {
                try { $redis->del($k); } catch (\Throwable $e) {}
            }
            if ($batchClaimed) {
                try { $redis->del("score_batch_idemp:{$batchKey}"); } catch (\Throwable $e) {}
            }
        };

        try {
            // FIX-S2QA-V3 (بند ۲): اندیس آیتم‌های تکراری زیر حصار UNIQUE — پس از
            // commit نباید کشِ امتیاز برایشان افزایش یابد (بار اول قبلاً افزایش داده).
            $dupIdx = [];
            $executor = function () use ($deltas, $active, &$dupIdx) {
                foreach ($active as $i) {
                    $d = $deltas[$i];
                    $entityType = is_string($d['entityType'] ?? null) && $d['entityType'] !== '' ? $d['entityType'] : 'user';
                    $entityId = int_value($d['entityId'] ?? 0);
                    $domain = ScoreDomain::normalize(str_value($d['domain'] ?? ''));
                    $delta = float_value($d['delta'] ?? 0);
                    $source = str_value($d['source'] ?? '');
                    $meta = is_array($d['metadata'] ?? null) ? $d['metadata'] : [];

                    $itemKey = $d['idempotencyKey'] ?? null;
                    $ok = $this->scoreModel->addEvent([
                        'entity_type' => $entityType,
                        'entity_id'   => $entityId,
                        'domain'      => $domain,
                        'delta'       => $delta,
                        'source'      => $source,
                        'meta'        => $meta,
                        // FIX-S2QA-V3: حصار دائمی UNIQUE (مایگریشن 2026_11_13_0005) —
                        // بدون این کلید، retry/بازپخش همان دلتا ردیف دوم درج می‌کرد؛
                        // claim ردیس موقتی و fail-open است و کافی نیست. هم‌قرارداد applyDelta.
                        // 🛡️ FIX-R49-N7: آیتم سیستمی همان پیشوند مسیرهای سیستم را
                        // می‌نویسد ('s:') تا حصار UNIQUE با applySystemDelta/Set مشترک
                        // شود — قبلاً همیشه 'd:' بود و دو اعمالِ مستقل از دو مسیر ممکن
                        // می‌شد (پس از انقضای TTL کلید ردیس).
                        'idempotency_key' => (is_string($itemKey) && $itemKey !== '')
                            ? (!empty($d['system']) ? 's:' : 'd:') . $itemKey
                            : null,
                    ]);

                    if ($ok === -1 && is_string($itemKey) && $itemKey !== '') {
                        // FIX-S2QA-V3 (بند ۲): ردیف تکراری زیر حصار UNIQUE دائمی —
                        // هم‌قرارداد applyDelta: «قبلاً اعمال‌شده» تلقی می‌شود، نه شکست
                        // دسته؛ rollback/outbox/افزایش کش نباید بگیرد.
                        $results[$i] = true;
                        $dupIdx[] = $i;
                        continue;
                    }
                    if ($ok <= 0) {
                        // all-or-nothing: هر شکستی کل دسته را rollback می‌کند
                        // (🛡️ X380: addEvent اکنون id برمی‌گرداند؛ ‎<=0 یعنی شکست)
                        throw new \RuntimeException("score.batch_add_event_failed idx={$i} domain={$domain}");
                    }

                    if ($this->outbox) {
                        // 🛡️ X380: id ردیف لجر (applyDeltaBatch) — addEvent خودش id می‌دهد
                        $this->outbox->recordEvent(
                            new ScoreDeltaAppendedEvent($entityType, $entityId, $domain, $delta, $source, (int)$ok)
                        );
                    }
                }
                return true;
            };

            $success = $this->transactionWrapper
                ? $this->transactionWrapper->runWithRetry($executor)
                : $executor();

            // ۲) 🛡️ FIX-X357 (الگوی مشترک): افزایش کش فقط پس از COMMIT موفق و
            // دقیقاً یک‌بار برای هر آیتمِ غیرسیستمی — روی retry تشنجی، executor
            // دوباره اجرا می‌شود ولی این حلقه نه.
            if ($success) {
                foreach ($active as $i) {
                    if (in_array($i, $dupIdx, true)) {
                        continue; // FIX-S2QA-V3: آیتم تکراری — کش قبلاً در اجرای نخست افزایش یافته
                    }
                    $results[$i] = true; // 🛡️ X363: آیتمِ اجراشده در دستهٔ موفق → result=true
                    if (!empty($deltas[$i]['system'])) {
                        continue; // مسیر سیستمی: بدون نوشتن Redis (قرارداد X359)
                    }
                    $d = $deltas[$i];
                    $this->incrementScoreCache(
                        is_string($d['entityType'] ?? null) && $d['entityType'] !== '' ? $d['entityType'] : 'user',
                        int_value($d['entityId'] ?? 0),
                        ScoreDomain::normalize(str_value($d['domain'] ?? '')),
                        float_value($d['delta'] ?? 0)
                    );
                }

                if (!$this->outbox) {
                    $this->logger->warning('score.batch_outbox_unavailable', ['items' => count($active)]);
                }
            }

            return [
                'success'       => (bool)$success,
                'results'       => $results,
                'skipped'       => $skipped,
                'batch_skipped' => false,
            ];
        } catch (\Throwable $e) {
            $releaseAllClaims();
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, [
                'operation'  => 'score.applyDeltaBatch',
                'items'      => count($active),
                'batch_key'  => $batchKey,
            ]);
            throw $e;
        }
    }

    /**
     * T27-04: گاردهای ضدتقلبِ مسیر دسته‌ای — فقط آیتم‌های غیرسیستمی با `guarded => true`.
     * هر موجودیت یک‌بار در هر دسته ارزیابی می‌شود: fraud (≥85 رد، ≥50 ضریب)، velocity
     * (۳۰ درخواست/دقیقه، مشترک با applyDelta) و سقف مطلق ±100 هر آیتم. دلتای ضریب‌خورده
     * در $deltas بازنویسی می‌شود. true = کل دسته مسدود شد.
     *
     * @param list<array<string, mixed>> $deltas
     */
    private function applyBatchGuards(array &$deltas): bool
    {
        $entities = [];
        foreach ($deltas as $d) {
            if (!empty($d['guarded']) && empty($d['system'])) {
                $type = is_string($d['entityType'] ?? null) && $d['entityType'] !== '' ? $d['entityType'] : 'user';
                $entities[$type . ':' . int_value($d['entityId'] ?? 0)] = [$type, int_value($d['entityId'] ?? 0)];
            }
        }
        if ($entities === []) {
            return false;
        }

        $factors = [];
        foreach ($entities as $k => [$type, $id]) {
            $factors[$k] = 1.0;
            if ($this->fraudService !== null) {
                try {
                    $fraudScore = $this->fraudService->calculateFraudScore($id);
                    if ($fraudScore >= 85) {
                        $this->logger->warning('antifraud.batch_blocked', ['entity_id' => $id, 'fraud_score' => $fraudScore]);
                        return true;
                    }
                    if ($fraudScore >= 50) {
                        $factors[$k] = ($type === 'user') ? 0.5 : 0.7;
                    }
                } catch (\Throwable $e) {
                    $this->logger->warning('antifraud.service_unavailable', ['error' => $e->getMessage()]);
                }
            }
            try {
                $redis = $this->cache->redis();
                if ($redis) {
                    $velocityKey = "score_velocity:{$type}:{$id}";
                    if (int_value($redis->get($velocityKey)) >= 30) {
                        $this->logger->warning('antifraud.batch_velocity_exceeded', ['entity_id' => $id]);
                        return true;
                    }
                    $redis->multi();
                    $redis->incr($velocityKey);
                    $redis->expire($velocityKey, 60);
                    $redis->exec();
                }
            } catch (\Throwable $e) {
                $this->logger->debug('score.velocity_cache_failed', ['error' => $e->getMessage()]);
            }
        }

        foreach ($deltas as $i => $d) {
            if (empty($d['guarded']) || !empty($d['system'])) {
                continue;
            }
            $type = is_string($d['entityType'] ?? null) && $d['entityType'] !== '' ? $d['entityType'] : 'user';
            $factor = $factors[$type . ':' . int_value($d['entityId'] ?? 0)] ?? 1.0;
            $rawDelta = float_value($d['delta'] ?? 0);
            // 🛡️ FIX-R50-N14 (راند ۵۰ — یافتهٔ N14): هم‌الگوی applyDelta (لایهٔ H-2):
            // وقتی ضریب ضدتقلب فعال است، دلتای منفی سبک‌تر می‌شود (×۰٫۷) — تا امروز
            // فقط مسیر تک‌دلتا این تخفیف را داشت و batch جریمه‌های منفیِ ضریب‌خورده را
            // کامل اعمال می‌کرد (ناسازگاری مستندنشده میان دو مسیر).
            if ($rawDelta < 0 && $factor < 1.0) {
                $factor *= 0.7;
            }
            $deltas[$i]['delta'] = max(-100.0, min(100.0, $rawDelta * $factor));
            if ($factor < 1.0) {
                $meta = is_array($d['metadata'] ?? null) ? $d['metadata'] : [];
                $meta['antifraud_penalty'] = true;
                $deltas[$i]['metadata'] = $meta;
            }
        }
        return false;
    }
    /**
     * Batch invalidation: Deletes the entire user score hash.
     */
    public function clearScoresCache(string $entityType, int $entityId): void
    {
        try {
            $redis = $this->cache->redis();
            if ($redis) {
                $cacheKey = "score:{$entityType}:{$entityId}";
                $redis->del($cacheKey);
            }
        } catch (\Throwable $e) {
            $this->logger->debug('score.cache_clear_failed', ['error' => $e->getMessage()]);
            // intentional: Redis cache operation — non-blocking, failure safe
        }
    }
}
