<?php

declare(strict_types=1);

namespace App\Services\SocialTask;

use App\Models\SocialTaskExecutionModel;

use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;

/**
 * CameraVerificationService
 *
 * مدیریت فرآیند Camera Verification — زنجیرهٔ اعتماد گزینهٔ C (F21-01):
 *   ۱) getChallenge()  → nonce یک‌بارمصرف (فقط هش در DB) + قرارداد فریم + تصمیم spot
 *   ۲) processResult() → مصرف اتمیک nonce + تحلیل آماری سمت‌سرور (CaptureAnalysisService)
 *                        + spot-check درون‌حافظه‌ای (D1) + attestation تقویتی (D3)
 *   ۳) hasTrustedVerdict()/effectiveCameraContribution() → گیت خروجی؛ فقط حکم
 *      'pass' سروری اثبات است.
 * سند قرارداد: CAMERA-VERIFY-CONTRACT.md
 */
class CameraVerificationService
{
    // وضعیت‌های یک camera request
    public const STATUS_PENDING   = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SKIPPED   = 'skipped';
    public const STATUS_EXPIRED   = 'expired';

    /**
     * وزن اسمی دوربین در نمرهٔ نهایی — قرینهٔ ضریب 0.30 در
     * SubmitSocialTaskExecutionJob::calculateFinalScore
     * (0.35 behavior + 0.20 time + 0.15 interaction + 0.30 camera).
     * سهم مؤثر از این وزن با effectiveCameraContribution سقف‌گذاری می‌شود.
     */
    public const CAMERA_WEIGHT = 0.30;

    /**
     * حداکثر بایت تصویر spot — مقدار پیش‌فرض/fallback قرارداد D1 (۶۰ کیلوبایت).
     * 🎯 D2-wiring (تصمیم مالک ۲۰۲۶-۱۰-۲۶): مقدار مؤثر از تنظیمات پنل ادمین
     * (camera_spot_image_max_bytes، گروه task) خوانده می‌شود — پیش از این
     * کلید در کاتالوگ/DB بود اما کد آن را نمی‌خواند (تنظیم مرده).
     * نقطهٔ مصرف: spotMaxBytes()؛ این ثابت فقط fallback است.
     */
    public const SPOT_MAX_BYTES = 61440;
    /** حداکثر ابعاد توصیه‌شده برای تصویر spot (اطلاع‌رسانی به کلاینت) */
    public const SPOT_MAX_PX    = 320;
    /** حداکثر نمونهٔ spot در هر ارسال */
    public const SPOT_MAX_IMAGES = 2;
    /** سقف امتیاز وقتی حکم به‌خاطر spot/رضایت از pass به weak تنزل می‌یابد */
    public const WEAK_SCORE_CEILING = 69;

    private \App\Contracts\LoggerInterface $logger;
    private SocialTaskExecutionModel $model;
    private BehaviorAnalysisService $behavior;
    private SocialTaskScoringService $scoring;
    private AppSettings $appSettings;
    private ?PlayIntegrityService $playIntegrity;
    private CaptureAnalysisService $analysis;

    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        SocialTaskExecutionModel $model,
        BehaviorAnalysisService $behavior,
        SocialTaskScoringService $scoring,
        AppSettings $appSettings,
        ?PlayIntegrityService $playIntegrity = null,
        ?CaptureAnalysisService $analysis = null
    ) {
        $this->logger = $logger;
        $this->model = $model;
        $this->behavior = $behavior;
        $this->scoring = $scoring;
        $this->appSettings = $appSettings;
        $this->playIntegrity = $playIntegrity;
        $this->analysis = $analysis ?? new CaptureAnalysisService();
    }

    /**
     * بررسی اینکه آیا این execution نیاز به camera verification دارد.
     */
    /** @param array<string, mixed> $behaviorSignals */
    public function isRequired(int $executionId, float $currentScore, array $behaviorSignals): bool
    {
        $existing = $this->model->getCameraRequest($executionId, ['completed', 'pending']);
        if ($existing) return false;

        $patterns = $this->behavior->detectPatterns($behaviorSignals);
        return $this->behavior->needsCameraVerification($currentScore, $patterns);
    }

    /**
     * ثبت یک camera request جدید در DB (بدون nonce — nonce در getChallenge صادر می‌شود)
     */
    /** @param array<string, mixed> $clientContext */
    public function createRequest(int $executionId, int $userId, string $method = 'mobile_camera', array $clientContext = []): int
    {
        $expiry = $this->expirySeconds();

        return $this->model->createCameraRequest([
            'execution_id' => $executionId,
            'user_id'      => $userId,
            'expiry'       => $expiry,
            'method'       => $method,
            'client_context' => $clientContext,
        ]);
    }

    public function getPendingRequest(int $executionId): ?object
    {
        return $this->model->getPendingCameraRequest($executionId);
    }

    public function expireRequest(int $executionId): void
    {
        $this->model->expireCameraRequests($executionId);
    }

    private function expirySeconds(): int
    {
        // LOW-10: مرزهای مدت‌زمان از تنظیمات پویا خوانده می‌شود
        $expiry = int_value($this->appSettings->get('camera_verification_expiry', 120));
        return max(30, min(900, $expiry));
    }

    /**
     * 🎯 D2-wiring (تصمیم مالک ۲۰۲۶-۱۰-۲۶): سقف بایت تصویر spot از تنظیمات
     * پنل ادمین (camera_spot_image_max_bytes). هر دو نقطهٔ مصرف — قرارداد
     * چالش به کلاینت (getChallenge → spot_check.max_bytes) و اعتبارسنجی
     * سروری آپلود (oversize → حکم weak) — از همین متد تغذیه می‌شوند تا
     * مقدار پنل واقعاً «قرارداد» باشد. کلمپ ایمن ۲KB..۱MB؛ fallback =
     * ثابت قرارداد (۶۰KB). هم‌الگوی expirySeconds.
     */
    private function spotMaxBytes(): int
    {
        $max = int_value($this->appSettings->get('camera_spot_image_max_bytes', self::SPOT_MAX_BYTES));
        return max(2048, min(1048576, $max));
    }

    // =====================================================================
    // 🛡️ F21-01 — Camera Verifier Trust Chain (Option C)
    // =====================================================================

    /**
     * صدور چالش nonce یک‌بارمصرف (D2) — گام ۱ جریان.
     *
     * هر فراخوانی = رکورد جدید + nonce تازه؛ رکوردهای pending قبلیِ همان
     * user/execution منقضی می‌شوند (فقط آخرین چالش معتبر است). تنها استثنا:
     * رکورد pending ساخته‌شده توسط مسیر camera_required که هنوز هش ندارد —
     * همان رکورد برای صدور استفاده می‌شود تا رکورد اضافه نسازد.
     * nonce خام فقط در همین پاسخ برمی‌گردد؛ در DB فقط sha256 آن است.
     *
     * @param  array<string, mixed> $clientContext
     * @return array<string, mixed>|null null = execution متعلق به کاربر نیست/وجود ندارد
     */
    public function getChallenge(int $executionId, int $userId, array $clientContext = [], bool $spotConsent = false): ?array
    {
        $exec = $this->model->getExecutionById($executionId);
        if (!$exec || (int)($exec->executor_id ?? 0) !== $userId) {
            return null;
        }

        // 🛡️ FIX-TERMINAL-GUARD (چرخهٔ اصلاحی 2026-10-28 — رفع یافتهٔ 17-RV):
        // صدور چالش برای اجرای «پایانی» ممنوع — وضعیت‌های ترمینال همان چهار
        // حالتِ خالیِ STATE_TRANSITIONS در SocialTaskExecutionModel هستند
        // (approved/rejected/cancelled/expired). چالش بعد از نهایی‌شدن هیچ
        // اثری بر امتیاز ندارد (contribution فقط زمان submit محاسبه می‌شود)؛
        // صدورِ آن فقط nonce/رکورد بی‌معنا می‌سازد و drain سهمیهٔ چالش است.
        if (in_array(str_value($exec->status ?? ''), ['approved', 'rejected', 'cancelled', 'expired'], true)) {
            $this->logger->warning('camera.option_c.challenge_refused_terminal', [
                'execution_id' => $executionId,
                'user_id'      => $userId,
                'status'       => str_value($exec->status ?? ''),
            ]);
            return null;
        }

        $nonce = $this->generateNonce();
        $nonceHash = hash('sha256', $nonce);

        $spotSampled  = $this->spotDecision($nonceHash);
        $spotRequired = $spotConsent && $spotSampled;
        $spotIndex    = $spotRequired ? $this->spotIndex($nonceHash) : null;
        $spotIndices  = $spotIndex !== null ? (string)$spotIndex : null;

        $expiry = $this->expirySeconds();
        $pending = $this->model->getCameraRequestForUser($executionId, $userId);

        if ($pending && empty($pending->nonce_hash)) {
            $requestId = (int)$pending->id;
            $issued = $this->model->issueCameraNonce($requestId, $nonceHash, $spotRequired, $spotConsent, $spotIndices);
        } else {
            $requestId = $this->model->createCameraRequest([
                'execution_id'   => $executionId,
                'user_id'        => $userId,
                'expiry'         => $expiry,
                'method'         => 'mobile_camera',
                'client_context' => $clientContext !== [] ? $clientContext : ['option_c' => true],
                'nonce_hash'     => $nonceHash,
                'spot_required'  => $spotRequired,
                'spot_consent'   => $spotConsent,
                'spot_indices'   => $spotIndices,
            ]);
            $issued = $requestId > 0;
        }

        if (!$issued) {
            $this->logger->warning('camera.option_c.issue_nonce_failed', [
                'execution_id' => $executionId,
                'user_id'      => $userId,
                'request_id'   => $requestId,
            ]);
            throw new \RuntimeException('camera_challenge_issue_failed');
        }

        // D2: چالش جدید = رکوردهای pending قدیمی بی‌اعتبار
        $this->model->expirePendingCameraRequestsForUser($executionId, $userId, $requestId);

        $spotCheck = ['required' => $spotRequired];
        if ($spotRequired) {
            $spotCheck += [
                'indices' => [$spotIndex],
                'max_px'  => self::SPOT_MAX_PX,
                'max_bytes' => $this->spotMaxBytes(), // 🎯 D2-wiring: از تنظیمات پنل
                'format'  => 'jpeg',
                'policy'  => 'reviewed_in_memory_never_stored',
            ];
        } else {
            $spotCheck['reason'] = $spotConsent ? 'not_sampled' : 'no_consent';
        }

        return [
            'camera_request_id'     => $requestId,
            'execution_id'          => $executionId,
            'nonce'                 => $nonce, // متن آشکار — فقط همین یک بار
            'expires_at'            => time() + $expiry,
            'seconds_left'          => $expiry,
            'min_frames'            => CaptureAnalysisService::MIN_FRAMES,
            'max_frames'            => CaptureAnalysisService::MAX_FRAMES,
            'frame_contract'        => [
                't'   => 'int ms از شروع ضبط — اکیداً صعودی',
                'lum' => 'float 0..255 میانگین روشنایی (Rec.601)',
                'std' => 'float ≥0 انحراف معیار روشنایی (توصیه‌شده)',
                'w'   => 'int اختیاری',
                'h'   => 'int اختیاری',
            ],
            'spot_check'            => $spotCheck,
            // 🎯 D5: در حالت mock (local|testing + سوییچ play_integrity_mock)
            // کلاینت باید بداند attestation «قابل ارسال» است — همان‌طور که با
            // کلید واقعی می‌دانست. در production این حالت هرگز فعال نیست.
            'attestation_available' => $this->playIntegrity !== null
                && ($this->playIntegrity->isEnabled() || $this->playIntegrity->isMockEnabled()),
            'raw_image_policy'      => 'spot_frame_reviewed_in_memory_never_stored',
        ];
    }

    /**
     * nonce یک‌بارمصرف: ۳۲ بایت تصادفی CSPRNG به‌صورت ۶۴-hex (مطابق قرارداد).
     * متنِ آشکار فقط در پاسخِ HTTPِ صدور دیده می‌شود؛ فقط hash آن ذخیره می‌شود (D2).
     */
    private function generateNonce(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * تصمیم قطعی و بازتولیدپذیر نمونه‌گیری spot (D1): با نسبت
     * camera_spot_check_ratio (پیش‌فرض 0.5 — دورهٔ اول پس از استقرار؛ از پنل قابل‌برگشت به 0.2) و بر پایهٔ هش nonce.
     */
    public function spotDecision(string $nonceHash): bool
    {
        $ratio = float_value($this->appSettings->get('camera_spot_check_ratio', 0.5));
        $ratio = max(0.0, min(1.0, $ratio));
        if ($ratio <= 0.0) {
            return false;
        }
        $bucket = hexdec(substr(hash('sha256', $nonceHash . ':spot'), 0, 8)) % 10000;
        return $bucket < (int) round($ratio * 10000);
    }

    /** ایندکس ۱-مبنای فریمِ spot؛ همیشه ≤ حداقل تعداد فریم مجاز تا همیشه موجود باشد */
    private function spotIndex(string $nonceHash): int
    {
        return 1 + (int)(hexdec(substr(hash('sha256', $nonceHash . ':idx'), 0, 8)) % CaptureAnalysisService::MIN_FRAMES);
    }

    /**
     * ثبت نتیجهٔ capture — گام ۲ جریان. امتیاز و حکم را «سرور» محاسبه می‌کند؛
     * اعداد ادعایی کلاینت فقط برای ممیزی ذخیره می‌شوند.
     *
     * خطای ساختاری payload (malformed_frames/too_few_frames): nonce مصرف نمی‌شود.
     * سایر حکم‌های fail (پنجرهٔ نامعقول، زمان غیرصعودی، لنز پوشانده...): nonce مصرف
     * و حکم ثبت می‌شود (هر probe یک چالش خرج می‌کند).
     *
     * @param  list<mixed>|array<int, mixed> $frames [{t,lum,std?,w?,h?}]
     * @param  array<int|string, string> $spotImages ایندکس ۱-مبنا => base64 JPEG (فقط درون‌حافظه)
     * @param  array<string, mixed> $attestation {provider, token}
     * @param  array<string, mixed> $clientContext
     * @param  array<string, mixed> $clientClaimed ادعاهای قدیمی کلاینت (فقط ممیزی)
     * @return array<string, mixed>
     */
    public function processResult(
        int    $executionId,
        int    $userId,
        string $nonce,
        array  $frames,
        array  $spotImages = [],
        array  $attestation = [],
        array  $clientContext = [],
        array  $clientClaimed = []
    ): array {
        $stale = [
            'success'    => false,
            'error_code' => 'CAMERA_STALE_OR_REPLAYED',
            'message'    => 'چالش دوربین نامعتبر، منقضی یا قبلاً مصرف شده است؛ چالش جدید بگیرید.',
        ];

        $nonce = trim($nonce);
        if ($nonce === '') {
            return $stale;
        }
        $nonceHash = hash('sha256', $nonce);

        // رکورد از روی هش nonce پیدا می‌شود و به user/execution/وضعیت مقید است.
        $request = $this->model->getCameraRequestByNonceHash($nonceHash);
        if (
            !$request
            || !hash_equals(str_value($request->nonce_hash ?? ''), $nonceHash)
            || (int)($request->user_id ?? 0) !== $userId
            || (int)($request->execution_id ?? 0) !== $executionId
            || str_value($request->status ?? '') !== self::STATUS_PENDING
            || !empty($request->nonce_consumed_at)
        ) {
            $this->logger->warning('camera.option_c.nonce_rejected', [
                'execution_id' => $executionId,
                'user_id'      => $userId,
            ]);
            return $stale;
        }

        // ── تحلیل آماری سمت‌سرور ──
        $frames = array_values($frames);
        $analysis = $this->analysis->analyze($frames);
        $errorCode = $analysis['error_code'] ?? null;
        if ($errorCode === 'malformed_frames' || $errorCode === 'too_few_frames') {
            return [
                'success'    => false,
                'error_code' => $errorCode,
                'message'    => 'قالب فریم‌ها نامعتبر است؛ قرارداد فریم را در پاسخ چالش ببینید.',
                'findings'   => $analysis['findings'] ?? [],
            ];
        }

        $score    = int_value($analysis['score'] ?? 0);
        $verdict  = str_value($analysis['verdict'] ?? 'fail');
        $findings = array_values(array_map(static fn ($v): string => str_value($v), (array)($analysis['findings'] ?? [])));
        $features = (array)($analysis['features'] ?? []);
        $frameCount = int_value($features['frame_count'] ?? 0);

        // ── D1: spot-check (تصویر فقط در حافظه؛ هرگز ذخیره نمی‌شود) ──
        $spotConsent  = !empty($request->spot_consent);
        $spotRequired = !empty($request->spot_required);
        $spotResults  = [];
        $spotStatus   = null;
        $capWeak      = false;

        if (!$spotConsent) {
            // بدون رضایت به نمونه‌گیری: فلو کار می‌کند ولی pass صادر نمی‌شود
            $capWeak = true;
            $findings[] = 'spot_no_consent';
        } elseif ($spotRequired) {
            $allMatch = true;
            $indices = array_values(array_filter(array_map(
                static fn ($v): int => (int)trim($v),
                explode(',', str_value($request->spot_indices ?? ''))
            ), static fn (int $i): bool => $i > 0));
            if ($indices === []) {
                $allMatch = false;
                $findings[] = 'spot_missing_0';
            }
            $verifiedCount = 0;
            foreach ($indices as $idx) {
                if ($verifiedCount >= self::SPOT_MAX_IMAGES) {
                    break;
                }
                $verifiedCount++;
                $payload = $spotImages[$idx] ?? null;
                if (!is_string($payload) || trim($payload) === '') {
                    $spotResults[$idx] = ['result' => 'missing'];
                    $findings[] = "spot_missing_{$idx}";
                    $allMatch = false;
                    continue;
                }
                $bin = $this->decodeSpotPayload($payload);
                if ($bin === null) {
                    $spotResults[$idx] = ['result' => 'unreadable'];
                    $findings[] = "spot_unreadable_{$idx}";
                    $allMatch = false;
                    continue;
                }
                if (strlen($bin) > $this->spotMaxBytes()) { // 🎯 D2-wiring: از تنظیمات پنل
                    $spotResults[$idx] = ['result' => 'oversize'];
                    $findings[] = "spot_oversize_{$idx}";
                    $allMatch = false;
                    continue;
                }
                $claimed = isset($frames[$idx - 1]) && is_array($frames[$idx - 1]) ? $frames[$idx - 1] : null;
                $r = $this->analysis->analyzeSpotImage($bin, $claimed);
                unset($bin); // بایت‌های تصویر دور ریخته می‌شوند؛ فقط آمار عددی می‌ماند
                $result = str_value($r['result'] ?? 'unreadable');
                $spotResults[$idx] = [
                    'result'     => $result,
                    'server_lum' => $r['server_lum'] ?? null,
                    'server_std' => $r['server_std'] ?? null,
                ];
                if ($result === 'match') {
                    $findings[] = "spot_match_{$idx}";
                } else {
                    $findings[] = "spot_{$result}_{$idx}";
                    $allMatch = false;
                }
            }
            $spotStatus = $allMatch ? 'match' : 'fail';
            if ($allMatch) {
                if ($verdict !== 'fail') {
                    $score = min(100, $score + 10);
                }
            } else {
                $capWeak = true;
            }
        }

        if ($capWeak && $verdict === 'pass') {
            $verdict = 'weak';
        }
        if ($capWeak && $verdict === 'weak') {
            $score = min($score, self::WEAK_SCORE_CEILING);
        }
        $findings = array_values(array_unique($findings));

        // ── D3: attestation — صرفاً تقویت‌گر؛ هرگز تصمیم نمی‌سازد ──
        $attestationStatus = null;
        $attToken = str_value($attestation['token'] ?? '');
        if ($attToken !== '') {
            $attestationStatus = $this->playIntegrity !== null
                ? str_value($this->playIntegrity->verify($attToken, $nonce)['status'] ?? 'unavailable')
                : 'disabled';
        }

        // ── آماده‌سازی داده‌های ثبت‌شدنی (فقط اعداد/ویژگی؛ بدون تصویر) ──
        $storedFrames = [];
        foreach (array_slice($frames, 0, CaptureAnalysisService::MAX_FRAMES) as $f) {
            if (!is_array($f)) {
                continue;
            }
            $row = [];
            foreach (['t', 'lum', 'std', 'w', 'h'] as $k) {
                if (isset($f[$k]) && is_numeric($f[$k])) {
                    $row[$k] = $f[$k] + 0;
                }
            }
            $storedFrames[] = $row;
        }

        $claimedJson = json_encode($clientClaimed, JSON_UNESCAPED_UNICODE);
        if ($claimedJson === false || strlen($claimedJson) > 2000) {
            $clientClaimed = ['truncated' => true];
        }

        $findingsJson = json_encode($findings, JSON_UNESCAPED_UNICODE) ?: '[]';
        $framesJson   = json_encode($storedFrames, JSON_UNESCAPED_UNICODE) ?: '[]';
        $analysisJson = json_encode([
            'path'           => 'option_c',
            'features'       => $features,
            'findings'       => $findings,
            'spot_required'  => $spotRequired,
            'spot_consent'   => $spotConsent,
            'spot_status'    => $spotStatus,
            'spot_results'   => $spotResults,
            'client_claimed' => $clientClaimed,
        ], JSON_UNESCAPED_UNICODE) ?: '{}';
        $clientContextJson = $clientContext !== [] ? json_encode($clientContext, JSON_UNESCAPED_UNICODE) : null;
        if ($clientContextJson === false) {
            $clientContextJson = null;
        }

        // ── مصرف اتمیک nonce (user + execution + pending + منقضی‌نشده + مصرف‌نشده) ──
        $consumed = $this->model->consumeCameraNonce(
            $nonceHash,
            $userId,
            $executionId,
            $score,
            $findingsJson,
            $frameCount,
            $framesJson,
            $clientContextJson,
            $verdict,
            $analysisJson,
            $attestationStatus,
            $spotStatus
        );

        if (!$consumed) {
            $this->logger->warning('camera.option_c.consume_failed', [
                'execution_id' => $executionId,
                'user_id'      => $userId,
                'request_id'   => (int)$request->id,
            ]);
            return $stale;
        }

        // امتیاز رفتارِ اجرا هم از مقدارِ سمت‌سرور پر می‌شود (نه ادعای کلاینت).

        // 🛡️ FIX-CAM-VERIFIED-GATE (چرخهٔ اصلاحی 2026-10-28 — رفع یافتهٔ 17-RV):
        // حکم واقعی به behavior_data می‌رود؛ camera_verified=1 فقط برای حکم
        // 'pass' سرور نوشته می‌شود (قبلاً هر حکمی — حتی fail — پرچم را ۱ می‌کرد
        // و evaluator تا +۸ بونوس از weak می‌گرفت). camera_verdict برای ممیزی
        // ثبت می‌شود؛ گیت خروجی (trustedRecord) از قبل fail-closed بود.
        $this->model->updateExecutionBehaviorJson($executionId, $score, $findingsJson, $verdict);

        return [
            'success'            => true,
            'verdict'            => $verdict,
            'camera_score'       => $score,
            'server_score'       => $score,
            'server_verdict'     => $verdict,
            'score_contribution' => $verdict === 'pass' ? $this->cappedContribution($score) : 0.0,
            'findings'           => $findings,
            'spot_results'       => $spotResults,
            'frame_count'        => $frameCount,
            'attestation_status' => $attestationStatus,
            'raw_image_stored'   => false,
            'message'            => match ($verdict) {
                'pass'  => 'تأیید دوربین انجام شد.',
                'weak'  => 'تأیید دوربین ثبت شد اما برای بررسی دستی ارجاع می‌شود.',
                default => 'تأیید دوربین پذیرفته نشد.',
            },
        ];
    }

    /** base64 خام یا data-URI → بایت JPEG؛ غیر JPEG یا خراب = null */
    private function decodeSpotPayload(string $payload): ?string
    {
        $payload = trim($payload);
        if (preg_match('#^data:image/jpe?g;base64,#i', $payload) === 1) {
            $payload = (string)substr($payload, (int)strpos($payload, ',') + 1);
        }
        $raw = base64_decode($payload, true);
        if ($raw === false || $raw === '') {
            return null;
        }
        if (strncmp($raw, "\xFF\xD8\xFF", 3) !== 0) {
            return null;
        }
        return $raw;
    }

    /**
     * تبدیل camera score به contribution برای task score
     */
    /** @param array<string, mixed> $verifiedSignals */
    public function scoreContribution(int $cameraScore, array $verifiedSignals = []): int
    {
        // MED-14: DRY Principle resolved by delegating scoring logic to SocialTaskScoringService
        return $this->scoring->calculateCameraContribution($cameraScore, $verifiedSignals);
    }

    public function getStats(): object
    {
        return $this->model->getCameraStats() ?: (object)[];
    }

    /**
     * رکوردِ دوربینِ «قابل‌اعتماد» برای این execution، یا null.
     * قاعدهٔ fail-closed: completed + nonce مصرف‌شده + server_verdict='pass'
     * + frame_count>0. رکوردهای legacy/weak/fail هرگز معتبر نیستند.
     */
    private function trustedRecord(int $executionId): ?object
    {
        $request = $this->model->getCameraRequest($executionId, ['completed']);
        if (!$request) {
            return null;
        }
        if (empty($request->nonce_consumed_at)) {
            return null;
        }
        if (str_value($request->server_verdict ?? '') !== 'pass') {
            return null;
        }
        if (int_value($request->frame_count ?? 0) <= 0) {
            return null;
        }
        if (str_value($request->spot_check_status ?? '') === 'fail') {
            return null;
        }
        return $request;
    }

    /**
     * آیا برای این اجرا حکم trusted (pass سروری) وجود دارد؟
     * تنها ورودیِ مجازِ $hasVerifiableProof در SubmitSocialTaskExecutionJob.
     */
    public function hasTrustedVerdict(int $executionId): bool
    {
        return $this->trustedRecord($executionId) !== null;
    }

    /**
     * 🛡️ FIX-F21-01-R4: لایه‌های ارزان کنترل ریسک باقیماندهٔ حکم pass.
     * اگر دلیلی برگردد، job به‌جای آزادسازی خودکار اجرا را به بازبینی ادمین
     * می‌فرستد (pay_reward=false):
     *  ۱) بازبینی تصادفی: نسبت camera_pass_audit_ratio (پیش‌فرض 0.05 = ۵٪؛ صفر = خاموش)
     *     — قطعی بر پایهٔ شناسهٔ اجرا، پس retry همان تصمیم را می‌گیرد.
     *  ۲) سقف pass روزانهٔ هر کاربر: camera_pass_daily_limit (پیش‌فرض ۱۰؛ صفر = خاموش).
     * هر دو از پنل تنظیمات (گروه task) قابل تغییرند.
     */
    public function passAuditReason(int $executionId, int $userId): ?string
    {
        $ratio = max(0.0, min(1.0, float_value($this->appSettings->get('camera_pass_audit_ratio', 0.05))));
        if ($ratio > 0.0) {
            $bucket = hexdec(substr(hash('sha256', $executionId . ':pass_audit'), 0, 8)) % 10000;
            if ($bucket < (int) round($ratio * 10000)) {
                return 'manual_review_random_pass_audit';
            }
        }

        $limit = int_value($this->appSettings->get('camera_pass_daily_limit', 10));
        if ($limit > 0 && $this->model->countTrustedPassesSince($userId, 24) > $limit) {
            return 'manual_review_pass_rate_limit';
        }

        return null;
    }

    private function cappedContribution(int $score): float
    {
        $score = max(0, min(100, $score));
        $cap = int_value(config('anti_fraud.camera_contribution_cap', 15));
        $cap = max(0, min(100, $cap));
        $cap = min($cap, (int) round(self::CAMERA_WEIGHT * 100));

        return min($score * self::CAMERA_WEIGHT, (float)$cap);
    }

    /**
     * سهمِ «مؤثر و قابل‌اعتماد» دوربین در نمرهٔ نهایی (fail-closed).
     *
     * فقط با حکم trusted سروری مثبت می‌شود و امتیازِ مبنا «امتیاز ثبت‌شدهٔ
     * سرور» است؛ آرگومان $cameraScore (ادعای کلاینت) هیچ اثری ندارد و فقط
     * برای سازگاری امضا نگه داشته شده است.
     *
     * @return float سهم مجاز 0..30 (هم‌مقیاس وزن ۰.۳۰ در SubmitSocialTaskExecutionJob)
     */
    public function effectiveCameraContribution(int $executionId, ?int $cameraScore = null): float
    {
        $request = $this->trustedRecord($executionId);
        if ($request === null) {
            return 0.0;
        }

        $serverScore = $request->server_score ?? $request->camera_score ?? 0;
        return $this->cappedContribution((int) round(float_value($serverScore)));
    }
}
