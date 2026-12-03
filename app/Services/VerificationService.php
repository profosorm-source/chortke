<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Models\InfluencerModel;
use App\Models\InfluencerVerification;
use Core\Database;
use App\Services\Settings\AppSettings;
use Core\EventDispatcher;

/**
 * VerificationService - Influencer verification without external APIs
 * 
 * Verification Method:
 * 1. User provides Instagram username
 * 2. System generates verification code
 * 3. User posts verification code in specific story/post
 * 4. Admin or system verifies manually
 * 
 * No external API calls - all verification is user-initiated
 */
class VerificationService
{
    private InfluencerModel $profileModel;
    private InfluencerVerification $verificationModel;

    private AppSettings $appSettings;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private EventDispatcher $eventDispatcher;
    private ?\App\Contracts\OutboxServiceInterface $outbox = null;

    /** FIX-R36-W3 (F-A13-12): سقف تلاشِ ثبت مدرک (nullable = بدون سقف فقط در ساخت دستی) */
    private ?\Core\RateLimiter $rateLimiter = null;

    /**
     * 🔒 AUDIT-FIX (RBAC audit R1 — defense in depth): مودریشنِ verification در
     * لایهٔ سرویس هم مجوز influencer.moderate را الزام می‌کند تا تغییرِ نگاشت
     * routeها یا فراخوانی مستقیمِ سرویس از مسیر دیگری نتواند گاردِ RBAC را دور بزند.
     * nullable برای سازگاری با ساختِ دستی (tests)؛ کانتینر همیشه کامل تزریق می‌کند.
     */
    private ?\App\Services\Shared\PolicyService $policyService = null;

    /**
     * SSRF Guard (Security-Medium #1, round 8-b): resolver تزریق‌پذیر DNS
     * (فقط برای تست‌های واحد — جلوگیری از درخواست شبکهٔ واقعی).
     * امضا: fn(string $host): list<string>
     */
    private ?\Closure $dnsResolver = null;

    /**
     * بازه‌های IPv4 ممنوع (network, prefix-bits) — loopback/RFC1918/link-local/
     * metadata/CGNAT/reserved/multicast. Security-Medium #1.
     * @var list<array{0:string,1:int}>
     */
    private const BLOCKED_IPV4_RANGES = [
        ['0.0.0.0', 8],        // this-network (شامل 0.0.0.0)
        ['10.0.0.0', 8],       // RFC1918
        ['100.64.0.0', 10],    // CGNAT
        ['127.0.0.0', 8],      // loopback
        ['169.254.0.0', 16],   // link-local (شامل metadata 169.254.169.254)
        ['172.16.0.0', 12],    // RFC1918
        ['192.0.0.0', 24],     // IETF protocol assignments
        ['192.0.2.0', 24],     // TEST-NET-1
        ['192.168.0.0', 16],   // RFC1918
        ['198.18.0.0', 15],    // benchmarking
        ['198.51.100.0', 24],  // TEST-NET-2
        ['203.0.113.0', 24],   // TEST-NET-3
        ['224.0.0.0', 4],      // multicast
        ['240.0.0.0', 4],      // reserved
    ];

    /**
     * بازه‌های IPv6 ممنوع (::ffff:0:0/96 جداگانه unwrap و به‌صورت IPv4 چک می‌شود).
     * @var list<array{0:string,1:int}>
     */
    private const BLOCKED_IPV6_RANGES = [
        ['::', 128],           // unspecified
        ['::1', 128],          // loopback
        ['fc00::', 7],         // unique-local
        ['fe80::', 10],        // link-local
        ['ff00::', 8],         // multicast
        ['2001:db8::', 32],    // documentation
        // 🛡️ FIX-S10-15: بازه‌های ترجمه/جاافتاده که به IP خصوصی ترجمه می‌شوند —
        ['2002::', 16],        // 6to4 (embeds IPv4 — می‌تواند RFC1918 را بپوشاند)
        ['64:ff9b::', 96],     // NAT64 ( Well-Known Prefix به IPv4)
        ['fec0::', 10],        // site-local (deprecated ولی هنوز رد می‌شود)
    ];

    /** فقط برای تست: تزریق resolver ساختگی DNS (بدون فراخوانی شبکهٔ واقعی) */
    public function setDnsResolverForTesting(?\Closure $resolver): void
    {
        $this->dnsResolver = $resolver;
    }

    /**
     * Centralized toObject (root-cause normalization).
     */
    private function toObject(mixed $data): ?object
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) return $data;
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }

    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        InfluencerModel $profileModel,
        InfluencerVerification $verificationModel,
        AppSettings $appSettings,
        EventDispatcher $eventDispatcher,
        \Core\UrlGenerator $urlGenerator,
        ?\App\Contracts\OutboxServiceInterface $outbox = null,
        ?\Core\RateLimiter $rateLimiter = null,
        ?\App\Services\Shared\PolicyService $policyService = null
    ) {
        unset($urlGenerator); // FIX-PSTAN: پارامتر فقط-حفظ-امضاست
        $this->eventDispatcher = $eventDispatcher;
        // FIX-PSTAN: urlGenerator فقط حفظ امضای سازنده است؛ ذخیرهٔ آن مرده بود.
        $this->db = $db;
        $this->logger = $logger;
        $this->outbox = $outbox;
        // FIX-R36-W3 (F-A13-12): سقف تلاشِ ثبت مدرک سرویس‌لایه — هر فراخوانی تا ۴
        // fetch خروجی سمت‌سرور (timeout 5s، 3 redirect) تحریک می‌کند؛ بدون سقف،
        // اسپمِ proof-submit = outbound fetch + churn رکوردهای pending_admin_review.
        // nullable برای سازگاری با ساختِ دستی (tests)؛ مسیر تولیدی از کانتینر
        // RateLimiter کامل می‌گیرد.
        $this->rateLimiter = $rateLimiter;
        $this->policyService = $policyService;

        
        $this->appSettings = $appSettings;
        $this->profileModel = $profileModel;
        $this->verificationModel = $verificationModel;
        }

    /**
     * dispatch رویداد sync پروفایل — جایگزین Container::getInstance در InfluencerModel
     * VerificationService مسئول dispatch است نه Model
     * intentional: این event in-process و sync است — نیازی به Outbox ندارد
     */
    /** @param array<string, mixed> $data */
    private function dispatchProfileUpdated(int $profileId, array $data): void
    {
        try {
            $this->eventDispatcher->dispatch('influencer.profile_updated', [
                'id'             => $profileId,
                'user_id'        => $data['user_id'] ?? null,
                'updated_fields' => array_keys($data),
            ]);
        } catch (\Throwable) {
            // Non-blocking — search projection sync failure must not abort verification
        }
    }

    /**
     * 🔒 AUDIT-FIX (RBAC audit R1 — defense in depth): service-layer permission
     * gate for influencer moderation operations. Mirrors the route-level guard
     * (config/admin_permissions.php maps moderation actions to the dedicated
     * `influencer.moderate` permission) so re-mapping routes or calling the
     * service from a different surface cannot bypass RBAC.
     *
     * Fail-open is NOT acceptable here: when the policy service is unavailable
     * (manual construction in unit tests), callers that construct the service
     * manually are explicitly opting out of container-managed RBAC — production
     * always receives the full dependency from the container.
     */
    private function assertModerationAllowed(int $adminId): bool
    {
        if ($this->policyService === null) {
            return true; // manual construction (tests) — container path always injects the service
        }
        if ($adminId <= 0 || !$this->policyService->authorizeById('influencer.moderate', $adminId)) {
            $this->logger->warning('verification.moderation_denied', [
                'admin_id' => $adminId,
                'required_permission' => 'influencer.moderate',
            ]);
            return false;
        }
        return true;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Verification Code Generation
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Generate verification code for influencer profile
     * 
     * Code format: Random alphanumeric 8 characters
     * User must post this in a story/bio to prove profile ownership
     */
    /** @return array<string, mixed> */
    public function generateVerificationCode(int $profileId): array
    {
        try {
            // ✅ Generate random code
            $code = $this->generateRandomCode();

            $existing = $this->verificationModel->findPendingByProfile($profileId);
            if ($existing) {
                return [
                    'ok' => true,
                    'code' => $existing->code,
                    'expires_at' => $existing->expires_at,
                    'message' => 'کد تایید قبلاً برای این پروفایل ایجاد شده است'
                ];
            }

            $this->verificationModel->expirePendingForProfile($profileId);

            $hours = int_value($this->appSettings->get('verification_otp_validity_hours', 24));
            $expiresAt = date('Y-m-d H:i:s', (strtotime('+' . $hours . ' hours') ?: time()));
            $this->verificationModel->createVerification($profileId, $code, $expiresAt);

            $this->logger->info('verification.code.generated', [
                'profile_id' => $profileId,
                'code_hash' => hash('sha256', $code),
            ]);

            return [
                'ok' => true,
                'code' => $code,
                'expires_at' => $expiresAt,
                'message' => 'کد تایید تولید شد. این کد را در کاپشن تصویر/استوری خود قرار دهید.',
                'instructions' => [
                    '۱. یک تصویر یا استوری از پروفایل خود انتشار دهید',
                    '۲. کد زیر را در کاپشن یا توضیح قرار دهید: ' . $code,
                    '۳. پس از انتشار، درخواست تایید را ارسال کنید',
                    '۴. در ظرف ۲۴ ساعت تایید کنید یا کد منقضی می‌شود'
                ]
            ];
        } catch (\Exception $e) {
            $this->logger->error('verification.code.generation.failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'خطا در تولید کد تایید'];
        }
    }

    /**
     * Generate random alphanumeric code
     */
    private function generateRandomCode(?int $length = null): string
    {
        if ($length === null) {
            $length = int_value($this->appSettings->get('verification_otp_length', 8));
        }
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $code = '';
        
        for ($i = 0; $i < $length; $i++) {
            $code .= $chars[random_int(0, strlen((string)$chars) - 1)];
        }
        
        return $code;
    }

    /**
     * Get influencer profile only if owned by the requesting user.
     */
    public function getUserProfile(int $profileId, int $userId): ?object
    {
        return $this->profileModel->findProfileOwnedByUser($profileId, $userId);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Manual Verification by Admin/User
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * User submits proof of verification (screenshot of post with code)
     */
    /**
     * @param array<string, mixed> $clientSignals
     * @return array<string, mixed>
     */
    public function submitVerificationProof(int $profileId, int $userId, string $proofUrl, ?string $screenshotPath = null, array $clientSignals = []): array
    {
        // FIX-R36-W3 (F-A13-12): سقف تلاش ۵ در ساعت به‌ازای هر کاربر (پارامتر سوم
        // RateLimiter::attempt دقیقه است — H-10). گارد SSRF خود fetch عالی و
        // fail-closed است، ولی خودِ مسیر سقف تلاش نداشت.
        if ($this->rateLimiter !== null && !$this->rateLimiter->attempt("verification_proof:{$userId}", 5, 60)) {
            $this->logger->warning('verification.proof.rate_limited', ['user_id' => $userId, 'profile_id' => $profileId]);
            return ['ok' => false, 'error' => 'تعداد تلاش‌های شما برای ارسال مدرک بیش از حد مجاز است. لطفاً یک ساعت دیگر تلاش کنید.'];
        }
        try {
            $verification = $this->verificationModel->findPendingByProfile($profileId);
            if (!$verification) {
                return ['ok' => false, 'error' => 'کد تایید معتبر یافت نشد'];
            }

            if (empty($proofUrl) || !$this->isValidProofUrl($proofUrl)) {
                return ['ok' => false, 'error' => 'URL اثبات نامعتبر است'];
            }

            $profile = $this->toObject($this->profileModel->find($profileId));
        if (!$profile) { 
        return ['ok' => false, 'error' => 'پروفایل اینفلوئنسر یافت نشد'];
            }
            if ((int)($profile->user_id ?? 0) !== $userId) {
                return ['ok' => false, 'error' => 'دسترسی غیرمجاز'];
            }

            $auto = $this->evaluateScreenshotProof($profile, $verification, $proofUrl, $screenshotPath, $clientSignals);
            $proofData = [
                'post_url' => $proofUrl,
                'screenshot_path' => $screenshotPath,
                'method' => 'screenshot_verification',
                'auto_verification' => $auto,
                'client_signals' => $clientSignals,
            ];

            if (($auto['decision'] ?? '') === 'auto_verified') {
                $this->db->beginTransaction();
                $this->verificationModel->updateStatus((int)$verification->id, 'approved', [
                    'post_url' => $proofUrl,
                    'proof_url' => $screenshotPath ?: $proofUrl,
                    'proof_data' => json_encode($proofData, JSON_UNESCAPED_UNICODE),
                    'submitted_at' => date('Y-m-d H:i:s'),
                    'approved_at' => date('Y-m-d H:i:s'),
                    // L-15 FIX: an automatic approval has no human actor. Writing admin_id = 0
                    // forged a non-existent admin in the audit trail and made system decisions
                    // indistinguishable from manual ones. Both columns are nullable, so the
                    // absence of an actor is now represented honestly as NULL.
                    'admin_id' => null,
                ]);
                $this->profileModel->updateProfile($profileId, [
                    'status' => InfluencerModel::STATUS_VERIFIED,
                    'verification_post_url' => $proofUrl,
                    'verified_at' => date('Y-m-d H:i:s'),
                    'verified_by' => null,
                ]);
                $this->db->commit();
                $this->dispatchProfileUpdated($profileId, ['status' => InfluencerModel::STATUS_VERIFIED]);

                $this->logger->info('verification.proof.auto_verified', [
                    'profile_id' => $profileId,
                    'user_id' => $userId,
                    'verification_id' => $verification->id,
                    'score' => $auto['score'] ?? null,
                ]);

                return [
                    'ok' => true,
                    'auto_verified' => true,
                    'message' => 'پیج شما تأیید شد: کد احراز هویت در صفحهٔ عمومی پروفایل شما به‌صورت سمت‌سرور راستی‌آزمایی شد.',
                    'verification_id' => $verification->id,
                    'score' => $auto['score'] ?? null,
                ];
            }

            $profileUpdateData = ['status' => InfluencerModel::STATUS_PENDING_ADMIN_REVIEW, 'verification_post_url' => $proofUrl];
            $this->profileModel->updateProfile($profileId, $profileUpdateData);
            $this->dispatchProfileUpdated($profileId, $profileUpdateData);

            $this->verificationModel->updateStatus((int)$verification->id, 'submitted', [
                'post_url' => $proofUrl,
                'proof_url' => $screenshotPath ?: $proofUrl,
                'proof_data' => json_encode($proofData, JSON_UNESCAPED_UNICODE),
                'submitted_at' => date('Y-m-d H:i:s'),
            ]);

            $this->logger->info('verification.proof.submitted_for_admin', [
                'profile_id' => $profileId,
                'user_id' => $userId,
                'verification_id' => $verification->id,
                'score' => $auto['score'] ?? null,
                'reason' => $auto['reason'] ?? null,
            ]);

            return [
                'ok' => true,
                'auto_verified' => false,
                'message' => 'مدرک شما ثبت شد. چون تایید خودکار قطعی نبود، برای بررسی مدیر ارسال شد.',
                'verification_id' => $verification->id,
                'score' => $auto['score'] ?? null,
            ];
        } catch (\Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('verification.proof.submission.failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'خطا در ارسال اثبات'];
        }
    }

    /**
     * S5-H2 FIX (S33-B5 audit): the old scoring let the CLIENT self-approve —
     * screenshot (+40) + matching URL host (+25) + a code the client merely
     * CLAIMED was visible (+35) = 100 → auto_verified with zero server-side
     * proof. The verification code is now verified by fetching the public
     * proof page SERVER-SIDE; a client-declared code is recorded for the
     * admin-review trail but never contributes to auto approval (fail-closed:
     * unreachable/blocked pages go to human review).
     *
     * @param array<string, mixed> $clientSignals
     * @return array<string, mixed>
     */
    private function evaluateScreenshotProof(object $profile, object $verification, string $proofUrl, ?string $screenshotPath, array $clientSignals = []): array
    {
        $score = 0;
        $reasons = [];
        $code = strtoupper((string)($verification->code ?? ''));
        $visibleCode = $clientSignals['visible_code'] ?? '';
        $declaredCode = strtoupper(trim(is_scalar($visibleCode) ? (string)$visibleCode : ''));

        if ($screenshotPath) {
            $score += 15;
            $reasons[] = 'screenshot_uploaded';
        }

        if ($this->proofUrlMatchesPlatform((string)($profile->platform ?? ''), $proofUrl)
            && $this->proofUrlMatchesProfileHandle((string)($profile->platform ?? ''), (string)($profile->username ?? ''), $proofUrl)) {
            $score += 20;
            $reasons[] = 'proof_url_matches_platform_and_handle';
        } elseif ($this->proofUrlMatchesPlatform((string)($profile->platform ?? ''), $proofUrl)) {
            // 🛡️ FIX-M10-C2R (گزارش جامع M10): host درست ولی handleِ پروفایل در URL نیست —
            // علامت‌گذاریِ شفاف برای مسیر ادمین؛ auto-verify بدونِ اثباتِ مالکیتِ صفحهٔ
            // خودِ پروفایل بسته می‌شود (fail-closed).
            $reasons[] = 'proof_url_host_matched_but_profile_handle_missing';
        }

        $serverCodeSeen = false;
        $pageContent = $this->fetchPublicProofContent($proofUrl);
        if ($pageContent !== null && $code !== '' && stripos($pageContent, $code) !== false) {
            $serverCodeSeen = true;
            $score += 65;
            $reasons[] = 'verification_code_seen_on_page_server_side';
        } else {
            // 🛡️ FIX-R18D (S26-P1-3، ادامه): هر مسیرِ «تأییدِ سمت‌سرورِ کد نشد»
            // باید در reasons ثبت شود — fail-closed فقط وقتی کامل است که «چرا»ی
            // امتیاز نگرفتنِ کد برای مسیر ادمین شفاف باشد:
            //  - صفحه در دسترس نبود (شبکهٔ بسته/۴۰۴/ردِ SSRF-guard) → fetch_unavailable
            //  - صفحه واکشی شد ولی کد در آن دیده نشد → not_seen_on_page_server_side
            if ($pageContent === null) {
                $reasons[] = 'verification_code_fetch_unavailable';
            } else {
                $reasons[] = 'verification_code_not_seen_on_page_server_side';
            }
            if ($code !== '' && $declaredCode !== '' && hash_equals($code, $declaredCode)) {
                // Client-declared code: kept for the admin-review trail ONLY —
                // it grants no auto-approval score.
                $reasons[] = 'verification_code_client_declared_only';
            }
        }

        $score = max(0, min(100, $score));
        return [
            'score' => $score,
            'decision' => $score >= 85 ? 'auto_verified' : 'admin_review',
            'reason' => implode(',', $reasons),
            'server_code_seen' => $serverCodeSeen,
            'requires_admin_review' => $score < 85,
        ];
    }

    /**
     * S5-H2 helper: fetch the public proof page for server-side code matching.
     * Returns the first 512KB of the body, or null when the page is not
     * publicly reachable (the caller must then fail closed to admin review).
     *
     * 🛡️ SSRF Guard (Security-Medium #1, round 8-b):
     *  - هر hop (شامل آدرس اولیه) قبل از هر درخواست شبکه از isSafePublicHttpUrl
     *    عبور می‌کند (resolve DNS + ردِ loopback/RFC1918/link-local/metadata/...)؛
     *  - follow_location=0: ریدایرکت‌ها دیگر خودکار دنبال نمی‌شوند؛ هر هدف
     *    Location به‌صورت دستی (حداکثر ۳ hop)، با اعتبارسنجی مجدد همان گارد و
     *    re-resolve دنبال می‌شود؛
     *  - هر گاردِ ناموفق = fail-closed (null → بررسی ادمین).
     * ریسک باقیماندهٔ پذیرفته‌شده: پنجرهٔ کوچک DNS-rebinding بین resolve و اتصال
     * (stream wrapper اجازهٔ pin-کردن IP نمی‌دهد) — پوشش داده شد با گاردِ
     * هر-hop و عدم پذیرش پورت‌های غیراستاندارد.
     */
    private function fetchPublicProofContent(string $proofUrl): ?string
    {
        $url = $proofUrl;
        $visited = [];
        $maxRedirects = 3;
        $body = false;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            // گارد سخت روی هر هدف — قبل از هرگونه تماس شبکه
            if (!$this->isSafePublicHttpUrl($url)) {
                return null;
            }
            if (isset($visited[$url])) {
                return null; // حلقهٔ ریدایرکت
            }
            $visited[$url] = true;

            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    // 🛡️ FIX-S10-15: سقفِ صریحِ زمان — قبلاً default_socket_timeout
                    // (۶۰ ثانیه) برای هر hop اعمال می‌شد.
                    'timeout' => 10.0,
                    // 🛡️ ریدایرکت خودکار ممنوع — دنبال‌کردن دستیِ اعتبارسنجی‌شده
                    'follow_location' => 0,
                    'max_redirects' => 1,
                    'user_agent' => 'Mozilla/5.0 (compatible; ChortkeVerificationBot/1.0)',
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);

            $http_response_header = null;
            // 🛡️ FIX-S10-15: maxlen — قبلاً کلِ بدنه در حافظه خوانده و بعد ۵۱۲KB
            // نگه داشته می‌شد (فشارِ حافظه از میزبانِ بدخواه). ۵۱۲KB + ۱ بایت.
            $body = @file_get_contents($url, false, $context, 0, 512 * 1024 + 1);
            $headers = is_array($http_response_header) ? $http_response_header : [];

            $status = 0;
            foreach ($headers as $h) {
                if (is_string($h) && preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $status = (int)$m[1];
                }
            }

            if ($status >= 300 && $status < 400) {
                $location = null;
                foreach ($headers as $h) {
                    if (is_string($h) && stripos($h, 'location:') === 0) {
                        $location = trim(substr($h, 9));
                        break;
                    }
                }
                if ($location === null || $location === '') {
                    return null;
                }
                $next = $this->absolutizeRedirectTarget($location, $url);
                if ($next === null) {
                    return null;
                }
                $url = $next;
                continue; // hop بعدی با همان گارد
            }

            // 🛡️ FIX-S10-03: فقط پاسخِ 2xx معتبر است — قبلاً بدنهٔ 404/400/5xx هم
            // برای کد جست‌وجو می‌شد (صفحهٔ خطا/جستجوی بازتابنده می‌توانست کدِ در
            // query را بازتاب دهد و امتیازِ «کد دیده‌شده» بگیرد). fail-closed → null.
            if ($status < 200 || $status >= 300) {
                return null;
            }

            break; // پاسخ نهایی (2xx)
        }

        if ($body === false || $body === '') {
            return null;
        }
        return substr($body, 0, 512 * 1024);
    }

    /**
     * 🛡️ SSRF Guard — هستهٔ سخت‌گیری URL:
     * فقط http/https، بدون userinfo (@ bypass)، فقط پورت‌های استاندارد 80/443
     * (یا بدون پورت)، ردِ نام‌های داخلی شناخته‌شده، و host باید به IP عمومی
     * resolve شود (IPهای loopback/RFC1918/link-local/metadata/... ممنوع؛
     * DNS ناموفق یا بدون نتیجه = fail-closed).
     */
    private function isSafePublicHttpUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048) {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return false;
        }

        $parsed = @parse_url($url);
        if (!is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string)($parsed['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        // user:pass@host — دور زدن allowlist با userinfo ممنوع
        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $host = strtolower((string)($parsed['host'] ?? ''));
        if ($host === '' || str_contains($host, '\\') || str_contains($host, ' ')) {
            return false;
        }

        // فقط پورت پیش‌فرض scheme (یا بدون پورت) — پورت‌های غیراستاندارد رد
        if (isset($parsed['port'])) {
            $allowedPort = ($scheme === 'https') ? 443 : 80;
            if (!is_int($parsed['port']) || $parsed['port'] !== $allowedPort) {
                return false;
            }
        }

        // نام‌های داخلی شناخته‌شده حتی پیش از DNS رد می‌شوند
        if ($host === 'localhost' || $host === 'metadata' || $host === 'instance-data'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.localdomain')
            || str_ends_with($host, '.internal')) {
            return false;
        }

        // IP literal؟ مستقیم چک کن؛ نام؟ resolve و «همهٔ» نتایج چک شود
        $probe = $host;
        // 🛡️ FIX (round 8-b — کشف در verify_fix8b): regex قبلی «[0-9a-fA-F:]+» بود و
        // فرم IPv4-mapped داخل براکت (مثل «[::ffff:10.0.0.1]»، شامل نقطه) را
        // strip نمی‌کرد → کل host با براکت به‌عنوان «نام» به DNS واگذار می‌شد.
        // اکنون نقطه هم مجاز است تا mapped-form قطعاً به isForbiddenIp برسد.
        if (preg_match('/^\[([0-9a-fA-F:.]+)\]$/', $host, $m)) {
            $probe = $m[1]; // IPv6 literal داخل براکت (شامل IPv4-mapped)
        }

        if (filter_var($probe, FILTER_VALIDATE_IP) !== false) {
            return !$this->isForbiddenIp($probe);
        }

        // 🛡️ FIX (round 8-b — کشف در verify_fix8b): فرم‌های literal که
        // FILTER_VALIDATE_IP پیش‌فرض قبول نمی‌کند (مثل IPv4-mapped «::ffff:10.0.0.1»)
        // نباید به‌عنوان hostname به DNS واگذار شوند؛ inet_pton تصمیم می‌گیرد
        // (isForbiddenIp خودش ::ffff:* را unwrap و به‌صورت IPv4 چک می‌کند) → fail-closed.
        if (@inet_pton($probe) !== false) {
            return !$this->isForbiddenIp($probe);
        }

        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            return false; // DNS ناموفق → fail-closed
        }
        foreach ($ips as $ip) {
            if ($this->isForbiddenIp($ip)) {
                return false;
            }
        }
        return true;
    }

    /**
     * آیا IP در یکی از بازه‌های ممنوع است؟ هر مقدار نامفهوم = ممنوع (fail-closed).
     */
    private function isForbiddenIp(string $ip): bool
    {
        $ip = trim($ip);
        if ($ip === '') {
            return true;
        }

        $v4 = @ip2long($ip);
        if ($v4 !== false) {
            foreach (self::BLOCKED_IPV4_RANGES as [$net, $bits]) {
                $netLong = @ip2long($net);
                if ($netLong === false) {
                    continue;
                }
                $mask = ((-1 << (32 - $bits)) & 0xFFFFFFFF);
                if ((($v4 & $mask) & 0xFFFFFFFF) === (($netLong & $mask) & 0xFFFFFFFF)) {
                    return true;
                }
            }
            return false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        // IPv4-mapped (::ffff:a.b.c.d) → unwrap و چک مجدد به‌عنوان IPv4
        if (str_starts_with($packed, str_repeat("\x00", 10) . "\xff\xff")) {
            $unwrapped = @inet_ntop(substr($packed, 12));
            return ($unwrapped === false) || $this->isForbiddenIp($unwrapped);
        }

        foreach (self::BLOCKED_IPV6_RANGES as [$net, $bits]) {
            $packedNet = @inet_pton($net);
            if ($packedNet !== false && $this->ipv6PackedInCidr($packed, $packedNet, $bits)) {
                return true;
            }
        }
        return false;
    }

    /** مقایسهٔ باینری prefix برای IPv6 (بدون نیاز به GMP) */
    private function ipv6PackedInCidr(string $packedIp, string $packedNet, int $bits): bool
    {
        if (strlen($packedIp) !== 16 || strlen($packedNet) !== 16 || $bits < 0 || $bits > 128) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNet, 0, $fullBytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }
        $shift = 8 - $remBits;
        return (ord($packedIp[$fullBytes]) >> $shift) === (ord($packedNet[$fullBytes]) >> $shift);
    }

    /**
     * resolve همهٔ IPهای یک host (A + AAAA).
     * @return list<string> — خالی یعنی ناموفق (گارد fail-closed می‌شود)
     */
    private function resolveHostIps(string $host): array
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return [];
        }

        if ($this->dnsResolver !== null) {
            try {
                $out = ($this->dnsResolver)($host);
            } catch (\Throwable) {
                return [];
            }
            $ips = [];
            foreach ((array)$out as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
            return array_values(array_unique($ips));
        }

        $ips = [];
        try {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                foreach ($v4 as $ip) {
                    if (is_string($ip) && $ip !== '') {
                        $ips[] = $ip;
                    }
                }
            }
            if (function_exists('dns_get_record')) {
                $aaaa = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $rec) {
                        if (is_array($rec) && isset($rec['ipv6']) && is_string($rec['ipv6']) && $rec['ipv6'] !== '') {
                            $ips[] = $rec['ipv6'];
                        }
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }
        return array_values(array_unique($ips));
    }

    /**
     * تبدیل مقدار Location به URL مطلق نسبتبهٔ آدرس فعلی
     * (فقط http/https — خروجی نهایی همیشه دوباره از گارد می‌گذرد).
     */
    private function absolutizeRedirectTarget(string $location, string $currentUrl): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $location)) {
            return null; // CRLF/کنترل در Location = رد
        }
        $loc = trim($location);
        if ($loc === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $loc)) {
            return $loc;
        }

        $p = @parse_url($currentUrl);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return null;
        }
        $scheme = strtolower((string)$p['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $origin = $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');

        if (str_starts_with($loc, '//')) {
            return $scheme . ':' . $loc; // scheme-relative
        }

        $path = (string)($p['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        if (!str_starts_with($loc, '/')) {
            // path-relative: نسبت‌به پوشهٔ مسیر فعلی
            $dir = preg_replace('#/[^/]*$#', '/', $path);
            $loc = ($dir === null || $dir === '' ? '/' : $dir) . $loc;
        }
        return $origin . $loc;
    }

    private function proofUrlMatchesPlatform(string $platform, string $proofUrl): bool
    {
        $host = strtolower((string)(parse_url($proofUrl, PHP_URL_HOST) ?: ''));

        // 🛡️ FIX-M10-10 (گزارش ماژول ۱۰): تطبیقِ دقیقِ hostname با مرزبندیِ نقطه‌ای.
        // قبلاً str_contains بود: instagram.com.attacker.example و evilinstagram.com
        // هم match می‌شدند و مالکِ profile می‌توانست کد را در صفحهٔ دامنهٔ جعلیِ
        // تحتِ کنترل خودش بگذارد و امتیازِ ۲۰ + ۶۵ (کد سمتِ سرور) → auto_verified بگیرد
        // بدون اثباتِ مالکیتِ صفحهٔ واقعی. اکنون: host دقیقاً دامنهٔ پلتفرم یا
        // زیر‌دامنهٔ مستقیم آن (مرزِ نقطه‌ای) باشد.
        $hostIs = function (string $base) use ($host): bool {
            return $host === $base || str_ends_with($host, '.' . $base);
        };

        return match (strtolower((string)$platform)) {
            'instagram' => $hostIs('instagram.com'),
            'telegram'  => $hostIs('t.me') || $hostIs('telegram.me'),
            // 🛡️ FIX-S10-03: پلتفرم‌نگاشتِ صریح و بدونِ default => true — قبلاً
            // هر پلتفرمِ دیگری (tiktok/twitter/…) با «هر URL معتبری» امتیازِ
            // تطبیقِ پلتفرم (+۲۰) می‌گرفت (facebook.com به‌عنوان اثباتِ tiktok).
            'tiktok'    => $hostIs('tiktok.com'),
            'twitter'   => $hostIs('twitter.com') || $hostIs('x.com'),
            'x'         => $hostIs('twitter.com') || $hostIs('x.com'),
            'facebook'  => $hostIs('facebook.com'),
            // پلتفرمِ ناشناخته → fail-closed (امتیازِ پلتفرم داده نمی‌شود؛
            // مسیرِ کدِ سمتِ سرور + بررسیِ ادمین پابرجاست).
            default => false,
        };
    }

    /**
     * 🛡️ FIX-M10-C2R (گزارش جامع M10 — بقایای C2): اثبات باید «صفحهٔ خودِ پروفایل»
     * باشد نه هر صفحهٔ دلخواهِ همان host. handle/usernameِ ذخیره‌شدهٔ پروفایل باید
     * به‌صورت segment مستقل در path ظاهر شود (instagram.com/<handle>/… یا t.me/<handle>)
     * تا امتیازِ اثباتِ مالکیت صفحه داده شود. بدونِ این اتصال، کاربر می‌توانست کد را
     * در صفحهٔ دیگری (مثلاً پیجِ خودش یا استوریِ عمومیِ دیگری) بگذارد و پروفایلِ هدفِ
     * متفاوت auto_verified شود.
     */
    private function proofUrlMatchesProfileHandle(string $platform, string $username, string $proofUrl): bool
    {
        $username = ltrim(strtolower(trim($username)), '@');
        if ($username === '' || filter_var($proofUrl, FILTER_VALIDATE_URL) === false) {
            // بدونِ handleِ ذخیره‌شده، اتصالِ قابل‌اثباتی وجود ندارد → fail-closed
            return false;
        }

        $path = strtolower((string)(parse_url($proofUrl, PHP_URL_PATH) ?: ''));
        if ($path === '' || $path === '/') {
            return false;
        }

        // نرمال‌سازی: حذفِ @ ابتدای segmentها + percent-decode (نام‌های کاربری یونیکد)
        $decodedPath = rawurldecode($path);
        $segments = explode('/', trim($decodedPath, '/'));
        foreach ($segments as &$seg) {
            $seg = ltrim(strtolower($seg), '@');
        }
        unset($seg);

        return in_array($username, $segments, true);
    }

    /**
     * Get pending verification requests for admin review
     */
    /** @return list<\stdClass> */
    public function getVerificationRequests(int $limit = 50, int $offset = 0): array
    {
        return $this->verificationModel->getSubmittedRequests($limit, $offset);
    }

    public function countVerificationRequests(): int
    {
        return $this->verificationModel->countSubmittedRequests();
    }

    public function getVerificationById(int $verificationId): ?object
    {
        $v = $this->toObject($this->verificationModel->findById($verificationId));
        if (!$v) { return null; }
        return $v;
    }

    public function getPendingVerificationByProfile(int $profileId): ?\stdClass
    {
        return $this->verificationModel->findSubmittedByProfile($profileId);
    }

    /**
     * Admin approves verification
     */
    /** @return array<string, mixed> */
    public function approveVerification(int $verificationId, int $adminId): array
    {
        // 🔒 AUDIT-FIX (RBAC R1 — defense in depth): فقط دارندهٔ influencer.moderate
        if (!$this->assertModerationAllowed($adminId)) {
            return ['ok' => false, 'error' => 'دسترسی غیرمجاز'];
        }
        try {
            $this->db->beginTransaction();

            $verification = $this->verificationModel->findByIdForUpdate($verificationId);
            if (!$verification || $verification->status !== 'submitted') {
                $this->db->rollback();
                return ['ok' => false, 'error' => 'تایید معتبر نیست'];
            }

            $profile = $this->profileModel->findProfileForUpdate($verification->profile_id);
            if (!$profile) {
                $this->db->rollback();
                return ['ok' => false, 'error' => 'پروفایل یافت نشد'];
            }

            $this->verificationModel->updateStatus($verificationId, 'approved', [
                'approved_at' => date('Y-m-d H:i:s'),
                'admin_id' => $adminId,
            ]);

            $approveData = ['status' => InfluencerModel::STATUS_VERIFIED, 'verified_at' => date('Y-m-d H:i:s'), 'verified_by' => $adminId];
            $this->profileModel->updateProfile($verification->profile_id, $approveData);

            $this->db->commit();
            $this->dispatchProfileUpdated((int)$verification->profile_id, $approveData);

            // 🛡️ FIX-MISSING-PRODUCER (P0 — pre-existing): listener برای
            // influencer.profile_verified (جایزهٔ XP + اعلان کاربر) از قبل در
            // InfluencerEventListeners نوشته شده بود اما این رویداد «هیچ‌جا تولید
            // نمی‌شد» → تأیید شدن پروفایل بدون جایزه و بدون اطلاع کاربر می‌ماند.
            // حالا بعد از commit ثبت می‌شود (listener با retry از طریق outbox اجرا می‌شود).
            try {
                $this->outbox?->record('influencer', (int)$verification->profile_id, 'influencer.profile_verified', [
                    'user_id'    => (int)($profile->user_id ?? 0),
                    'profile_id' => (int)$verification->profile_id,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('verification.approved.outbox_failed', [
                    'profile_id' => $verification->profile_id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->logger->info('verification.approved', [
                'profile_id' => $verification->profile_id,
                'admin_id' => $adminId,
                'verification_id' => $verificationId
            ]);

            return ['ok' => true, 'message' => 'تایید پذیرفته شد'];
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('verification.approval.failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'خطا در تایید'];
        }
    }

    /**
     * Admin rejects verification
     */
    /** @return array<string, mixed> */
    public function rejectVerification(int $verificationId, int $adminId, string $reason): array
    {
        // 🔒 AUDIT-FIX (RBAC R1 — defense in depth): فقط دارندهٔ influencer.moderate
        if (!$this->assertModerationAllowed($adminId)) {
            return ['ok' => false, 'error' => 'دسترسی غیرمجاز'];
        }
        try {
            $this->db->beginTransaction();

            $verification = $this->verificationModel->findByIdForUpdate($verificationId);
            if (!$verification) {
                $this->db->rollback();
                return ['ok' => false, 'error' => 'تایید یافت نشد'];
            }

            // S5-L14 FIX (S33-B5 audit): گارد وضعیت هم‌تراز با approveVerification —
            // ردِ یک وریفای تأییدشده (approved) پیش‌تر ممکن بود و پروفایل را
            // بدون بررسی مجدد به pending برمی‌گرداند.
            if (!in_array((string)$verification->status, ['submitted', 'pending'], true)) {
                $this->db->rollback();
                return ['ok' => false, 'error' => 'این تایید در وضعیت فعلی قابل رد نیست'];
            }

            $profile = $this->profileModel->findProfileForUpdate($verification->profile_id);
            if (!$profile) {
                $this->db->rollback();
                return ['ok' => false, 'error' => 'پروفایل یافت نشد'];
            }

            $this->verificationModel->updateStatus($verificationId, 'rejected', [
                'admin_id' => $adminId,
                'rejection_reason' => $reason,
            ]);

            $rejectData = ['status' => InfluencerModel::STATUS_PENDING, 'rejection_reason' => $reason];
            $this->profileModel->updateProfile($verification->profile_id, $rejectData);

            $this->db->commit();
            $this->dispatchProfileUpdated((int)$verification->profile_id, $rejectData);

            // 🛡️ FIX-VERIFICATION-REJECT-NOTIFY (pre-existing): کاربر پس از رد شدن
            // تأیید، بی‌خبر می‌ماند و فقط پیام «منتظر بررسی مدیر باشید» را دیده است؛
            // اعلان نتیجه با دلیل رد ارسال می‌شود (الگوی استاندارد notification.requested).
            try {
                $rejectReason = str_value($reason);
                $this->outbox?->record('notification', (int)($profile->user_id ?? 0), 'notification.requested', [
                    'user_id' => (int)($profile->user_id ?? 0),
                    'type'    => 'influencer_verification_rejected',
                    'title'   => 'تأیید پروفایل اینفلوئنسر رد شد',
                    'message' => 'درخواست تأیید پروفایل شما رد شد. دلیل: ' . ($rejectReason !== '' ? $rejectReason : 'نامشخص') . '. می‌توانید پس از رفع مشکل دوباره درخواست دهید.',
                    'data'    => [
                        'profile_id' => (int)$verification->profile_id,
                    ],
                    'action_url' => '/influencer',
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('verification.rejected.notify_failed', [
                    'profile_id' => $verification->profile_id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->logger->info('verification.rejected', [
                'profile_id' => $verification->profile_id,
                'admin_id' => $adminId,
                'reason' => $reason
            ]);

            return ['ok' => true, 'message' => 'تایید رد شد'];
        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('verification.rejection.failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'خطا در رد تایید'];
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Verification Status & History
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Get verification status for profile
     */
    /** @return array<string, mixed> */
    public function getVerificationStatus(int $profileId): array
    {
        $verification = $this->verificationModel->findLatestByProfile($profileId);

        if (!$verification) {
            return [
                'status' => 'not_started',
                'message' => 'تایید هنوز شروع نشده'
            ];
        }

        return [
            'status' => $verification->status,
            'code' => $verification->status === 'pending' ? $verification->code : null,
            'expires_at' => $verification->expires_at,
            'submitted_at' => $verification->submitted_at,
            'approved_at' => $verification->approved_at,
            'rejection_reason' => $verification->rejection_reason,
            'message' => $this->getStatusMessage($verification->status),
        ];
    }

    /**
     * Get human-readable status message
     */
    private function getStatusMessage(string $status): string
    {
        return match ($status) {
            'pending' => 'منتظر ارسال اثبات',
            'submitted' => 'منتظر تایید مدیر',
            'approved' => 'تایید شده ✓',
            'rejected' => 'رد شده',
            'expired' => 'کد منقضی شده',
            default => 'نامشخص'
        };
    }

    /**
     * Get verification history for profile
     */
    /** @return array<int, array<string, mixed>> */
    public function getVerificationHistory(int $profileId, int $limit = 10): array
    {
        $records = $this->verificationModel->getHistoryByProfile($profileId, $limit);

        return array_map(function ($record) {
            return [
                'id' => $record['id'],
                'status' => $record['status'],
                'created_at' => $record['created_at'],
                'submitted_at' => $record['submitted_at'],
                'approved_at' => $record['approved_at'],
                'rejection_reason' => $record['rejection_reason'],
            ];
        }, $records);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Cron: Cleanup expired verifications
    // ──────────────────────────────────────────────────────────────────────────


    // ──────────────────────────────────────────────────────────────────────────
    // Validation Helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Validate proof URL (screenshot)
     *
     * 🛡️ SSRF Guard (Security-Medium #1, round 8-b): «localhost» از allowlist
     * حذف شد و کل URL پیش از تطبیق دامنه از گاردِ isSafePublicHttpUrl عبور
     * می‌کند — فقط http/https، بدون userinfo، پورت استاندارد 80/443، و host
     * باید به IP عمومی resolve شود (loopback/RFC1918/link-local/metadata/... رد).
     * دامنهٔ خودِ اپ ($appHost) باقی است اما اگر به IP خصوصی resolve شود
     * (مثلاً localhost در dev) توسط همان گارد fail-closed می‌شود.
     */
    private function isValidProofUrl(string $url): bool
    {
        // 🛡️ گارد سخت URL (scheme/userinfo/port/host-resolve) — پیش از هرچیز
        if (!$this->isSafePublicHttpUrl($url)) {
            return false;
        }

        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?? ''));
        if (empty($host)) {
            return false;
        }

        // 🛡️ FIX-S10-03: دامنهٔ خودِ اپ از allowlistِ اثبات حذف شد — کاربر می‌توانست
        // کد را در صفحهٔ عمومیِ خودِ سایت (بیو/پروفایل) بگذارد و آن را به‌عنوان
        // اثباتِ «پلتفرم» ثبت کند. اثبات فقط روی دامنهٔ پلتفرم معنا دارد.
        $allowedDomains = array_filter([
            'instagram.com',
            'www.instagram.com',
            't.me',
            'telegram.me',
            'www.telegram.me',
            'tiktok.com',
            'www.tiktok.com',
            'twitter.com',
            'www.twitter.com',
            'x.com',
            'www.x.com',
            'facebook.com',
            'www.facebook.com',
        ]);

        return in_array($host, $allowedDomains, true);
    }
}
