<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiToken;
use App\Models\User;
use App\Contracts\LoggerInterface;
use Core\RateLimiter;

/**
 * ApiTokenService - API Token Management
 *
 * SECURITY NOTES:
 * - Scope isolation: Only admins can create tokens with 'admin' or '*' scopes
 * - All tokens are HMAC-SHA256 hashed before database storage
 * - Rate limiting on token operations prevents abuse
 */
class ApiTokenService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }


    private ApiToken $apiTokenModel;
    private User $userModel;
    private RateLimiter $rateLimiter;
    private \App\Services\Auth\TwoFactorService $twoFactorService;

    // HIGH-05 Fix: Define critical scopes that require admin privileges
    private const ADMIN_SCOPES = ['admin', '*'];

    /**
     * W4-E (تصمیم تأییدشدهٔ مشتری #1): طول عمر پیش‌فرض توکن‌های API = ۹۰ روز،
     * قابل تمدید از پنل ادمین (renewToken). این ثابت «پیش‌فرض canonical» است:
     * هر مسیر صدور که فراخوانِ آن مقدار عمدی مشخص نمی‌کند، از همین مقدار
     * استفاده می‌کند تا همهٔ توکن‌ها همیشه-منقضی‌شونده و با قرارداد واحد باشند.
     * سقف مطلق (حتی در تمدید) همان کلمپ ۳۶۵ روزهٔ F-A7-06 است.
     */
    public const DEFAULT_TTL_DAYS = 90;

    /**
     * FIX-M11-R22-5: جداسازی چرخهٔ عمر access/refresh —
     *  - ACCESS_TTL_DAYS: عمر access token در جفت‌های login (کوتاه‌عمر؛ ۱ روز)
     *  - REFRESH_TTL_DAYS: عمر refresh token (لغزان؛ هر چرخش ۹۰ روز از الان)
     *  - FAMILY_ABSOLUTE_TTL_DAYS: سقف مطلق خانواده از family_started_at —
     *    هرگز تمدید نمی‌شود؛ پس از آن refresh فقط با احراز هویت مجدد ممکن است.
     *    قرارداد «همیشه-منقضی‌شونده» حالا واقعی است: چرخشِ بی‌پایان عمر بی‌نهایت نمی‌سازد.
     */
    public const ACCESS_TTL_DAYS = 1;
    public const REFRESH_TTL_DAYS = 90;
    public const FAMILY_ABSOLUTE_TTL_DAYS = 365;

    /** FIX-M11-R22-2: دلایل مجاز ابطال (ستون revoke_reason) */
    public const REVOKE_REASONS = ['rotated', 'user_revoked', 'admin_revoked', 'expired_cleanup', 'role_change', 'password_reset', 'password_changed', 'two_factor_disabled', 'reuse_detected', 'scopes_removed'];

    /** FIX-M11-R22-6: سقف واحد نام توکن (کاراکتر — با validator/فرم/مدل هم‌تراز) */
    public const MAX_NAME_LENGTH = 80;

    /**
     * FIX-M11-SF-008 (گزارش دوم ماژول ۱۱): پیش‌فرضِ کانونیِ scope برای «نبودِ ورودی».
     * قبلاً omission در هر دو مسیر به read سراسری (satisfies همهٔ *.read در middleware)
     * fallback می‌شد که خلاف least-privilege و متن UI بود. اکنون omission → user.read
     * منبع‌محور؛ scope سراسری فقط با انتخاب صریح و اعتبارسنجی این متد.
     */
    public const DEFAULT_SCOPE = 'user.read';

    /** سقف مطلق عمر توکن (روز) — همان کلمپ W3 F-A7-06؛ در تمدید هم رعایت می‌شود */
    public const MAX_TTL_DAYS = 365;
    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        ApiToken $apiTokenModel,
        User $userModel,
        RateLimiter $rateLimiter,
        \App\Services\Auth\TwoFactorService $twoFactorService
    ) {        $this->logger = $logger;

                $this->apiTokenModel = $apiTokenModel;
        $this->userModel = $userModel;
        $this->rateLimiter = $rateLimiter;
        $this->twoFactorService = $twoFactorService;
    }

    /** @return array<string, mixed> */
    public function getTokensForAdmin(
        int $page = 1,
        int $perPage = 30,
        ?string $search = null,
        ?string $statusFilter = null
    ): array {
        $page = max(1, $page);
        $perPage = min(max(1, $perPage), 100);
        $offset = ($page - 1) * $perPage;

        $tokens = $this->apiTokenModel->findAllPaginated($perPage, $offset, $search, $statusFilter);
        $total = $this->apiTokenModel->countAll($search, $statusFilter);
        $stats = $this->apiTokenModel->getStats();

        return [
            'tokens' => $tokens,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'stats' => $stats,
            'totalPages' => (int) ceil($total / $perPage),
        ];
    }

    /** @return array<string, mixed>|bool */
    public function revokeToken(int $tokenId): bool|array
    {
        $changed = $this->apiTokenModel->revokeById($tokenId);
        if ($changed) {
            $this->logger->info('api_token.revoked_by_id', ['token_id' => $tokenId]);
            return ['success' => true, 'state' => 'revoked'];
        }

        // FIX-M11-H5: تمایزِ already-revoked / not-found — وضعیتِ واقعیِ ابطال به
        // کنترلر می‌رسد تا audit فقط پس از تغییرِ واقعی ثبت شود و پاسخ دروغین
        // «باطل شد» برای شناسهٔ ناموجود تولید نشود.
        $row = $this->toObject($this->apiTokenModel->findById($tokenId));
        if (!$row || empty($row->id)) {
            return ['success' => false, 'state' => 'not_found', 'message' => 'توکن یافت نشد'];
        }

        return ['success' => false, 'state' => 'already_revoked', 'message' => 'این توکن قبلاً باطل شده است'];
    }

    /**
     * W4-E (تصمیم مشتری #1): تمدید توکن از پنل ادمین.
     *
     * قرارداد تمدید (documented choice):
     * - expires_at توکن به «الان + ۹۰ روز» (DEFAULT_TTL_DAYS) تمدید می‌شود؛
     *   تمدید نسبی نسبت به الان است (نه نسبت به expires_at قبلی) تا توکن‌های
     *   نزدیک/منقضی هم بازهٔ کاملی بگیرند و سقف ۳۶۵ روزهٔ F-A7-06 حفظ بماند.
     * - $days اختیاری و کلمپ‌شده به [1,365] است؛ پیش‌فرض ۹۰ روز.
     * - توکن ناموجود یا باطل‌شده قابل تمدید نیست (خطای ۴۰۴/۴۰۹).
     * - بررسی مجوز ادمین توسط کنترلر فراخوان (ApiTokenAdminController::renew
     *   پشت گارد $admin در routes/system.php) انجام می‌شود؛ این متد خودش فقط
     *   state توکن را اعتبارسنجی می‌کند.
     * - هر تمدید موفق با logger()->info حسابرسی می‌شود.
     *
     * @return array<string, mixed>
     */
    public function renewToken(int $tokenId, int $days = self::DEFAULT_TTL_DAYS): array
    {
        // کلمپ سقف ۳۶۵ روزه (F-A7-06) — همان سیاست صدور، برای تمدید.
        $days = max(1, min(self::MAX_TTL_DAYS, $days));

        $token = $this->toObject($this->apiTokenModel->findById($tokenId));
        if (!$token || empty($token->id)) {
            return ['success' => false, 'message' => 'توکن یافت نشد', 'status' => 404, 'code' => 'TOKEN_NOT_FOUND'];
        }

        if ((int)($token->revoked ?? 0) === 1) {
            return ['success' => false, 'message' => 'توکن باطل‌شده قابل تمدید نیست', 'status' => 409, 'code' => 'TOKEN_REVOKED'];
        }

        $expiresAt = date('Y-m-d H:i:s', $this->parseTimestamp("+{$days} days"));

        // شرط revoked=0 در کوئری مدل، رقابت هم‌زمان (revoke هم‌زمان با تمدید) را می‌بندد.
        if (!$this->apiTokenModel->renewById($tokenId, $expiresAt)) {
            return ['success' => false, 'message' => 'توکن یافت نشد یا قبلاً باطل شده است', 'status' => 404, 'code' => 'TOKEN_NOT_FOUND'];
        }

        $this->logger->info('api_token.renewed', [
            'token_id' => $tokenId,
            'user_id' => (int)($token->user_id ?? 0),
            'days' => $days,
            'new_expires_at' => $expiresAt,
        ]);

        return ['success' => true, 'payload' => ['expires_at' => $expiresAt, 'days' => $days]];
    }

    /** @return array<string, mixed> */
    public function revokeTokenByHashForUser(string $token, int $userId): array
    {
        $ok = $this->apiTokenModel->revokeByHashForUser($token, $userId);

        if (!$ok) {
            return ['success' => false, 'message' => 'توکن یافت نشد یا قبلاً باطل شده', 'status' => 404, 'code' => 'TOKEN_NOT_FOUND'];
        }

        $this->logger->info('api_token.revoked_by_hash', [
            'user_id' => $userId
        ]);

        return ['success' => true];
    }

    /** @return array<int, object> */
    public function listTokensForUser(int $userId): array
    {
        return $this->apiTokenModel->findByUserId($userId) ?: [];
    }

    public function getActiveTokenCountForUser(int $userId): int
    {
        return $this->apiTokenModel->countActiveByUserId($userId);
    }

    /**
     * Create a new API token for a user
     *
     * HIGH-05 Fix: Strict scope isolation - only admins can create tokens with
     * privileged scopes ('admin', '*'). Regular users can only get basic scopes.
     *
     * W4-E: $expiresIn پیش‌فرض ۹۰ روز (DEFAULT_TTL_DAYS) — اگر فراخوان مقدار
     * عمدی ندهد، قرارداد ۹۰ روزه اعمال می‌شود؛ کلمپ [1,365] از F-A7-06 حفظ شده است.
     */
    /** @return array<string, mixed> */
    public function createTokenForUser(int $userId, string $name, int $expiresIn = self::DEFAULT_TTL_DAYS, string $scope = self::DEFAULT_SCOPE): array
    {
        if ($name === '') {
            return ['success' => false, 'message' => 'نام توکن الزامی است'];
        }

        // FIX-R36-W3 (F-A7-06): توکنِ هرگز-منقضی ممنوع — قبلاً expires_in<=0 به
        // expires_at=NULL (بدون انقضا) و مقدار نجومی به strtotime=false →
        // RuntimeException/500 می‌رسید. بازه به [1,365] روز کلمپ می‌شود؛ مسیر
        // واحد و همیشه-منقضی‌شونده برای همهٔ فراخوان‌ها.
        $expiresIn = max(1, min(365, $expiresIn));

        $token = bin2hex(random_bytes(32));
        // FIX-M11-R22-23: توکن پنل = «Personal Access Token» — refresh token ندارد.
        // قبلاً refresh ساخته و هش می‌شد ولی هرگز به کاربر نمایش داده نمی‌شد (ستون
        // یتیمِ بی‌مصرف)؛ حالا قرارداد صریح است: personal بدون قابلیت refresh.
        $expiresAt = date('Y-m-d H:i:s', $this->parseTimestamp("+{$expiresIn} days"));

        $name = trim((string)$name);
        if ($name === '') {
            $name = 'api-token-' . date('Ymd');
        }
        // FIX-M11-R22-6: ردِ صریح 422 به‌جای کوتاه‌سازیِ پنهان (کوتاه‌سازیِ قبلی
        // نامِ فارسیِ ۵۱+ کاراکتر را به ۸۰ می‌بُرید ولی مدل بایتی می‌سنجید → 500).
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return [
                'success' => false,
                'message' => 'نام توکن حداکثر ' . self::MAX_NAME_LENGTH . ' کاراکتر است.',
                'code' => 'TOKEN_NAME_TOO_LONG',
            ];
        }

        // MEDIUM-M7 Fix + FIX-M11-R22-22: قرارداد «ردِ صریح» — هر اسکوپِ نامعتبر
        // 422 با فهرستِ ردشده‌ها؛ هیچ sanitize/حذفِ بی‌صدای کاراکتر یا اسکوپ نیست.
        $requestedScopes = array_values(array_filter(array_map('trim', explode(',', (string)$scope)), static fn($s) => $s !== ''));
        $userForScope = $this->toObject($this->userModel->findById($userId));
        if (!$userForScope) {
            return ['success' => false, 'message' => 'کاربر یافت نشد.', 'status' => 404, 'code' => 'USER_NOT_FOUND'];
        }
        if ($this->containsPrivilegedScope($requestedScopes) && (!isset($userForScope->id) || !in_array($userForScope->role ?? '', ['admin', 'super_admin'], true))) {
            return [
                'success' => false,
                'message' => 'کاربر عادی مجاز به ایجاد توکن با دسترسی مدیریتی نیست',
                'code' => 'ADMIN_SCOPE_FORBIDDEN',
            ];
        }
        $rejection = $this->validateScopesStrict($requestedScopes, $userId);
        if ($rejection !== null) {
            return [
                'success' => false,
                'message' => 'اسکوپ نامعتبر: ' . implode(', ', $rejection['rejected']) . ' — اسکوپهای معتبر: ' . implode(', ', ApiToken::ALLOWED_SCOPES),
                'code' => 'INVALID_SCOPES',
            ];
        }
        $finalScopes = $requestedScopes === [] ? [self::DEFAULT_SCOPE] : array_map('strtolower', $requestedScopes);

        $scope = implode(',', array_unique($finalScopes));

        // FIX-M11-M1 + FIX-M11-TOK-01: سقف ۱۰ اتمیک از مسیرِ primitive واحد.
        // FIX-M11-R22-23: personal → بدون refresh/family (NULL)؛ قرارداد مسیرِ پنل.
        $capResult = $this->insertWithinActiveCap($userId, $token, $name, $scope, $expiresAt, null, null, null, null, 'personal');
        if (!$capResult['ok']) {
            return $capResult['error'];
        }

        $this->logger->info('api_token.created_for_user', [
            'user_id' => $userId,
            'name' => $name,
            'scope' => $scope
        ]);

        return [
            'success' => true,
            'payload' => [
                'token' => $token,
                'name' => $name,
                'scopes' => $scope,
                'expires_at' => $expiresAt,
            ],
        ];
    }

    /**
     * FIX-M11-TOK-01 (گزارش دوم ماژول ۱۱): primitive واحد «صدور با سقف» —
     * countActiveByUserIdForUpdate + createToken داخل یک تراکنش (قفل رنج ایندکس
     * user_id، isolation REPEATABLE-READ؛ درجِ همزمان تا commit مسدود می‌ماند و
     * درخواست دوم با count=10 رد می‌شود). شکست ⇒ rollback کامل و صفر insert.
     *
     * @return array{ok: true}|array{ok: false, error: array<string, mixed>} (FIX-PSTAN: هر مسیر !ok همیشه error دارد)
     */
    private function insertWithinActiveCap(
        int $userId,
        string $token,
        string $name,
        string $scopes,
        string $expiresAt,
        ?string $refreshToken = null,
        ?string $refreshExpiresAt = null,
        ?string $familyId = null,
        ?string $familyStartedAt = null,
        string $tokenType = 'personal'
    ): array {
        $db = $this->apiTokenModel->getDb();
        try {
            $db->beginTransaction();

            $activeCount = $this->apiTokenModel->countActiveByUserIdForUpdate($userId);
            if ($activeCount >= 10) {
                $db->rollback();
                return ['ok' => false, 'error' => [
                    'success' => false,
                    'message' => 'حداکثر تعداد توکن‌های فعال (10) به حد خود رسیده است',
                    'code' => 'TOKEN_LIMIT_REACHED',
                    'status' => 422,
                ]];
            }

            // FIX-M11-R22-5/23: همهٔ ستون‌های جدید از فراخوان عبور می‌کنند (login/personal).
            $this->apiTokenModel->createToken(
                $userId, $token, $name, $scopes, $expiresAt, $refreshToken,
                $refreshExpiresAt, $familyId, $familyStartedAt, $tokenType
            );

            $db->commit();
            return ['ok' => true];
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignore) {
                // rollback در نبودِ تراکنشِ فعال معنا ندارد — خطای اصلی پایین گزارش می‌شود
            }
            $this->logger->error('api_token.create_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => [
                'success' => false,
                'message' => 'ایجاد توکن با خطا مواجه شد؛ لطفاً دوباره تلاش کنید',
                'code' => 'TOKEN_CREATE_FAILED',
                'status' => 500,
            ]];
        }
    }

    /** @param list<string> $requestedScopes */
    private function containsPrivilegedScope(array $requestedScopes): bool
    {
        foreach ($requestedScopes as $scope) {
            if (in_array(mb_strtolower(trim((string)$scope)), self::ADMIN_SCOPES, true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    public function revokeTokenById(int $userId, int $tokenId): array
    {
        $ok = $this->apiTokenModel->revokeForUser($tokenId, $userId);

        if (!$ok) {
            return ['success' => false, 'message' => 'توکن یافت نشد یا قبلاً باطل شده است', 'status' => 404, 'code' => 'TOKEN_NOT_FOUND'];
        }

        $this->logger->info('api_token.revoked_by_user', [
            'user_id' => $userId,
            'token_id' => $tokenId
        ]);

        return ['success' => true];
    }

    /**
     * دریافت IP کلاینت
     */
    private function clientIp(): string
    {
        return function_exists('client_ip') ? client_ip() : 'unknown';
    }

    /**
     * 🛡️ FIX-CH15: اثر انگشت کلاینت برای grace — هم‌بستهٔ IP و User-Agent.
     * پنجرهٔ grace فقط برای درخواست دومِ همان کلاینت (موبایل هم‌دستگاه)
     * معتبر است؛ هر context دیگری = replay و مسیر reuse-detection.
     */
    private function graceFingerprint(): string
    {
        $ua = is_string($_SERVER['HTTP_USER_AGENT'] ?? null) ? (string)$_SERVER['HTTP_USER_AGENT'] : '';
        return hash('sha256', $this->clientIp() . '|' . $ua);
    }

    /**
     * Issue token via credentials (email/password)
     *
     * HIGH-H-05 Fix: Requires 2FA if user has it enabled
     * HIGH-05 Fix: Strict scope isolation enforced here as well
     * FIX-M11-R22-21: limiterِ شناسه فقط «تلاش ناموفق» را می‌شمارد (قبلاً attempt()
     * پیش از بررسی رمز شمرده می‌شد ⇒ هر کسی با دانستن ایمیل، صدور توکن قربانی را
     * قفل می‌کرد). قفلِ سختِ ترکیبی IP+email در TokenController::issue باقی است.
     * FIX-M11-R22-5: خروجی جفتِ login با عمر جداشده — access ۱ روز، refresh ۹۰ روز،
     * سقف مطلق خانواده از همین لحظه (۳۶۵ روز).
     * FIX-M11-R22-22: حذفِ پاکسازیِ بی‌صدای کاراکترها — ورودی فقط validate می‌شود؛
     * هر اسکوپ نامعتبر → 422 با فهرست ردشده‌ها (قرارداد «ردِ صریح»).
     */
    /** @return array<string, mixed> */
    public function issueToken(string $email, string $password, string $name, string $scopes, string $otp = ''): array
    {
        // MED-11: Rate limiting check (10 attempts per 60 seconds per IP)
        $ip = $this->clientIp();
        $ipKey = 'token_issue:' . $ip;
        if (!$this->rateLimiter->attempt($ipKey, 10, 1)) {
            return [
                'success' => false,
                'message' => 'تعداد تلاش‌های زیادی برای صدور توکن. لطفاً بعداً تلاش کنید',
                'status' => 429,
                'code' => 'RATE_LIMITED',
            ];
        }

        // FIX-M11-R22-21: قفلِ نرمِ شناسه فقط بر پایهٔ «شکست‌های» ثبت‌شده —
        // شمارش پیش از بررسی اعتبارنامه انجام نمی‌شود؛ مسیرِ موفق counter را پاک می‌کند.
        $identifierKey = 'token_issue_fail:' . hash('sha256', mb_strtolower((string)$email));
        if ($this->rateLimiter->getAttempts($identifierKey) >= 5) {
            $this->logger->warning('api_token.issue.throttled_by_id', ['email' => $email, 'ip' => $ip]);
            return [
                'success' => false,
                'message' => 'تعداد تلاش‌های ناموفق بیش از حد مجاز است. لطفاً ۵ دقیقه دیگر تلاش کنید.',
                'status' => 429,
                'code' => 'RATE_LIMITED_IDENTIFIER',
            ];
        }

        if ($email === '' || $password === '') {
            return [
                'success' => false,
                'validation' => [
                    'email' => $email === '' ? 'ایمیل الزامی است' : null,
                    'password' => $password === '' ? 'رمز الزامی است' : null,
                ],
            ];
        }

        $user = $this->toObject($this->userModel->findByEmail($email));
        if (!$user) {
            // S5-L2 FIX (S33-B5 audit): افشای وجود ایمیل با زمان‌پاسخ — برای
            // ایمیل ناموجود هم یک bcrypt-verify پرهزینه اجرا می‌شود تا تفاوت
            // زمانی قابل‌اندازه‌گیری نباشد (هم‌راستا با الگوی AuthService).
            verify_user_password($password, password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT));
            $this->rateLimiter->incrementAttempts($identifierKey, 5);
            return ['success' => false, 'message' => 'ایمیل یا رمز عبور اشتباه است', 'status' => 401, 'code' => 'INVALID_CREDENTIALS'];
        }
        $passwordValid = verify_user_password($password, $user->password, (int)$user->id);

        if (!$passwordValid) {
            $this->rateLimiter->incrementAttempts($identifierKey, 5);
            return [
                'success' => false,
                'message' => 'ایمیل یا رمز عبور اشتباه است',
                'status' => 401,
                'code' => 'INVALID_CREDENTIALS',
            ];
        }

        // HIGH-H-05 Fix: Enforce 2FA check for API token issuance
        if (!empty($user->two_factor_enabled)) {
            if (empty($otp)) {
                return [
                    'success' => false,
                    'message' => 'کد 2FA الزامی است',
                    'code' => 'REQUIRES_2FA',
                    'status' => 403
                ];
            }
            if (!$this->twoFactorService->verifyTOTPCode($user->two_factor_secret, $otp, (int)$user->id)) {
                $this->rateLimiter->incrementAttempts($identifierKey, 5);
                return [
                    'success' => false,
                    'message' => 'کد 2FA نامعتبر است',
                    'code' => 'INVALID_2FA',
                    'status' => 403
                ];
            }
        }

        // HIGH-H-07 Fix: Enforce account status check (locked, banned, suspended)
        if (in_array($user->status, ['locked', 'banned', 'suspended'], true)) {
            return [
                'success' => false,
                'message' => 'حساب کاربری شما غیرفعال یا مسدود شده است',
                'status' => 403,
                'code' => 'ACCOUNT_DISABLED',
            ];
        }

        if ((string)$user->status !== 'active') {
            return [
                'success' => false,
                'message' => 'حساب کاربری فعال نیست',
                'status' => 403,
                'code' => 'ACCOUNT_INACTIVE',
            ];
        }

        // MED-07 Fix: Ensure email is verified before issuing tokens
        if (empty($user->email_verified_at)) {
            return [
                'success' => false,
                'message' => 'ایمیل شما تایید نشده است. لطفاً ابتدا ایمیل خود را تایید کنید.',
                'status' => 403,
                'code' => 'EMAIL_UNVERIFIED',
            ];
        }

        $token = bin2hex(random_bytes(32));
        $refreshToken = bin2hex(random_bytes(32));

        // FIX-M11-R22-5: عمر جداشده — access کوتاه‌عمر (۱ روز)، refresh لغزان (۹۰ روز)،
        // لنگرِ مطلق خانواده (۳۶۵ روز) از الان. کلاینت موبایل باید با refresh تمدید کند.
        $accessExpiresAt = date('Y-m-d H:i:s', $this->parseTimestamp('+' . self::ACCESS_TTL_DAYS . ' days'));
        $refreshExpiresAt = date('Y-m-d H:i:s', $this->parseTimestamp('+' . self::REFRESH_TTL_DAYS . ' days'));
        $familyId = $this->generateFamilyId();
        $familyStartedAt = date('Y-m-d H:i:s');

        $name = trim((string)$name);
        if ($name === '') {
            $name = 'api-token-' . date('Ymd');
        }
        // FIX-M11-R22-6: ورودیِ بلندتر از سقف دیگر «کوتاهِ بی‌صدا» نمی‌شود —
        // ردِ صریح 422 (کوتاه‌سازیِ پنهان + خطای 500 نام فارسیِ بلند، هر دو رفع شد).
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return [
                'success' => false,
                'message' => 'نام توکن حداکثر ' . self::MAX_NAME_LENGTH . ' کاراکتر است.',
                'status' => 422,
                'code' => 'TOKEN_NAME_TOO_LONG',
            ];
        }

        // FIX-M11-R22-22: بدون preg_replace — کاراکترِ نامجاز «حذف بی‌صدا» نمی‌شود؛
        // «wal!let.read» دیگر به «wallet.read» تبدیل نمی‌شود، بلکه 422 می‌گیرد.
        $rawScopes = trim((string)$scopes);
        $requestedScopes = $rawScopes === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $rawScopes)), static fn($s) => $s !== ''));
        if ($this->containsPrivilegedScope($requestedScopes) && !in_array($user->role ?? '', ['admin', 'super_admin'], true)) {
            return [
                'success' => false,
                'message' => 'کاربر عادی مجاز به ایجاد توکن با دسترسی مدیریتی نیست',
                'status' => 403,
                'code' => 'ADMIN_SCOPE_FORBIDDEN',
            ];
        }

        // FIX-M11-R22-22: قرارداد «ردِ صریح» — هر اسکوپِ خارج از allowlist
        // (یا اسکوپِ مدیریتیِ غیرمجاز) 422 با فهرستِ ردشده‌ها می‌گیرد.
        $scopeRejection = $this->validateScopesStrict($requestedScopes, (int)$user->id);
        if ($scopeRejection !== null) {
            return [
                'success' => false,
                'message' => 'اسکوپ نامعتبر: ' . implode(', ', $scopeRejection['rejected']) . ' — اسکوپهای معتبر: ' . implode(', ', ApiToken::ALLOWED_SCOPES),
                'status' => 422,
                'code' => 'INVALID_SCOPES',
            ];
        }
        $finalScopes = $scopeRejection === null && $requestedScopes === []
            ? [self::DEFAULT_SCOPE]
            : array_map('strtolower', $requestedScopes);
        $scopes = implode(',', $finalScopes);

        // FIX-M11-TOK-01 (گزارش دوم): endpoint عمومی هم از سقف اتمیک ۱۰ عبور می‌کند.
        $capResult = $this->insertWithinActiveCap(
            (int)$user->id, $token, $name, $scopes,
            $accessExpiresAt, $refreshToken, $refreshExpiresAt,
            $familyId, $familyStartedAt, 'login'
        );
        if (!$capResult['ok']) {
            return $capResult['error'];
        }

        // Clear rate limit on success
        $this->rateLimiter->clear($identifierKey);

        return [
            'success' => true,
            'payload' => [
                'token' => $token,
                'refresh_token' => $refreshToken,
                'type' => 'Bearer',
                'expires_at' => $accessExpiresAt,
                'refresh_expires_at' => $refreshExpiresAt,
                'name' => $name,
                'scopes' => $scopes,
            ],
        ];
    }

    /**
     * FIX-M11-R22-5: شناسهٔ خانواده (نسل RTR) — UUID v4 تک‌مصرف.
     */
    private function generateFamilyId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * FIX-M11-R22-22: اعتبارسنجیِ سختِ اسکوپ — فهرستِ ردشده‌ها را برمی‌گرداند،
     * هیچ چیز را بی‌صدا نمی‌اندازد. null = همهٔ اسکوپ‌ها معتبر.
     *
     * @param list<string> $requestedScopes
     * @return array{rejected: list<string>}|null
     */
    private function validateScopesStrict(array $requestedScopes, int $userId): ?array
    {
        if ($requestedScopes === []) {
            return null; // omission → فراخوان با DEFAULT_SCOPE تصمیم می‌گیرد
        }
        $user = $this->toObject($this->userModel->findById($userId));
        $isAdmin = $user && in_array($user->role ?? '', ['admin', 'super_admin'], true);

        $rejected = [];
        foreach ($requestedScopes as $scope) {
            $scope = mb_strtolower(trim((string)$scope));
            if (!preg_match('/^[a-z0-9_.*:-]{1,40}$/', $scope) || !in_array($scope, ApiToken::ALLOWED_SCOPES, true)) {
                $rejected[] = $scope;
                continue;
            }
            if (in_array($scope, self::ADMIN_SCOPES, true) && !$isAdmin) {
                $rejected[] = $scope;
            }
        }
        return $rejected === [] ? null : ['rejected' => array_values(array_unique($rejected))];
    }

    /**
     * Refresh an API token using Refresh Token Rotation (RTR)
     * One-time use: Revokes the old token pair and issues a new pair.
     */
    /** @return array<string, mixed> */
    /**
     * Refresh an API token using Refresh Token Rotation (RTR)
     * One-time use: Revokes the old token pair and issues a new pair.
     *
     * FIX-M11-R22-2: «تشخیص reuse» فقط برای ردیف‌هایی است که با دلیلِ «rotated»
     * باطل شده‌اند (امضای چرخش طبیعی). ردیف‌هایی که با logout کاربر، ابطال ادمین،
     * cleanup منقضی‌ها، تغییر نقش یا ریست رمز باطل شده‌اند دیگر «سرقت» فرض نمی‌شوند —
     * پاسخ عادی INVALID_REFRESH_TOKEN می‌گیرند و خانواده/توکن‌های کاربر قربانی نمی‌شوند.
     * در replayِ واقعی، فقط «خانوادهٔ» همان توکن باطل می‌شود، نه همهٔ توکن‌های کاربر.
     *
     * FIX-M11-R22-5: عمرِ جداشده — new access = +۱ روز؛ new refresh = min(+۹۰ روز،
     * پایانِ مطلق خانواده). سقف مطلق خانواده (family_started_at + ۳۶۵ روز) هرگز
     * تمدید نمی‌شود؛ عبور از آن = FAMILY_EXPIRED (احراز هویت مجدد).
     *
     * FIX-M11-R22-7: اسکوپ‌های ردیفِ قدیم عیناً کپی نمی‌شوند — با allowlistِ جاری
     * و نقشِ فعلیِ کاربر intersect می‌شوند؛ خالی ⇒ ابطالِ صریح 403
     * SCOPES_NO_LONGER_ALLOWED (نه 500 دائمی با پیام «دوباره تلاش کنید»).
     *
     * FIX-M11-R22-15: پنجرهٔ grace دیگر توکن خام در Redis نمی‌گذارد — payload با
     * Core\Encryption (AES-GCM، کلید سرور) رمز می‌شود و فقط هنگام مصرف رمزگشایی.
     */
    /** @return array<string, mixed> */
    public function refreshToken(string $plainRefreshToken): array
    {
        if (empty($plainRefreshToken)) {
            return [
                'success' => false,
                'message' => 'توکن نوسازی ارائه نشده است',
                'status' => 400,
                'code' => 'MISSING_REFRESH_TOKEN',
            ];
        }

        // 🛡️ SECURITY & MOBILE FIX (RTR Grace Period): پنجره ارفاقی ۶۰ ثانیه‌ای
        // جلوگیری از خروج ناخواسته کاربران موبایل (Flutter/React Native) در اثر درخواست‌های هم‌زمان
        // 🛡️ FIX-CH15: grace به «همان کلاینت» محدود شد — کلید شامل اثر انگشت
        // IP+UA است؛ replay همان توکن از context دیگر در grace یافت نمی‌شود و
        // مسیر reuse-detection (revoke خانواده) فعال می‌گردد.
        // 🛡️ FIX-M11-R22-15: payloadِ grace رمزشده ذخیره می‌شود (بدون توکن خام در Redis).
        $graceKey = 'rtr_grace:' . hash('sha256', $plainRefreshToken) . ':' . $this->graceFingerprint();
        $graceRaw = null;
        try {
            $graceRaw = cache()->get($graceKey);
        } catch (\Throwable $cacheDown) {
            $graceRaw = null; // degrade: بدون grace به مسیر DB می‌رویم
        }
        if (is_string($graceRaw) && $graceRaw !== '') {
            $cachedPayload = $this->decryptGracePayload($graceRaw);
            if ($cachedPayload !== null) {
                $this->logger->info('api_token.refresh.grace_period_used', ['ip' => $this->clientIp()]);
                return [
                    'success' => true,
                    'payload' => $cachedPayload,
                ];
            }
            // payload نامعتبر (دست‌کاری/کلید عوض‌شده) → مثل غیبتِ grace به مسیر عادی
        }

        $details = $this->toObject($this->apiTokenModel->findByRefreshToken($plainRefreshToken));
        if (!$details || empty($details->row)) {
            // M-25 + FIX-M11-R22-2: replay-detection هدفمند — فقط ردیفِ
            // revoke_reason='rotated' (چرخشِ طبیعی) امضای سرقت است. بقیهٔ دلایل
            // (logout، ادمین، cleanup، نقش، رمز) پاسخِ عادی می‌گیرند.
            $replay = $this->toObject($this->apiTokenModel->findAnyByRefreshToken($plainRefreshToken));
            if ($replay && !empty($replay->row)) {
                $row = $replay->row;
                $reason = (string)($row->revoke_reason ?? '');

                if ((int)($row->revoked ?? 0) === 1 && $reason === 'rotated') {
                    // سرقت کلاسیک: جفتِ چرخش‌شده دوباره ارائه شده — خانوادهٔ همان نسل باطل می‌شود.
                    $compromisedUserId = (int)($row->user_id ?? 0);
                    $familyId = (string)($row->family_id ?? '');
                    $revokedCount = 0;
                    if ($compromisedUserId > 0 && $familyId !== '') {
                        $revokedCount = $this->apiTokenModel->revokeAllForFamily($familyId, 'reuse_detected');
                    } elseif ($compromisedUserId > 0) {
                        // ردیفِ pre-migration بدون خانوادهٔ مشترک — fallback سراسریِ قدیمی
                        $revokedCount = $this->apiTokenModel->revokeAllForUser($compromisedUserId, 'reuse_detected');
                    }
                    $this->logger->warning('api_token.refresh.reuse_detected', [
                        'ip' => $this->clientIp(),
                        'user_id' => $compromisedUserId,
                        'family_id' => $familyId,
                        'revoked_tokens' => $revokedCount,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'به دلیل تشخیص استفاده مجدد از توکن نوسازی، این نشست باطل شد. لطفاً دوباره وارد شوید.',
                        'status' => 401,
                        'code' => 'REFRESH_TOKEN_REUSE_DETECTED',
                    ];
                }

                // ردیفِ باطل با دلیلِ غیر-rotated (یا منقضی): پاسخِ عادی — بدون ابطالِ
                // خانواده/کاربر (FIX-M11-R22-2: رفعِ تشخیص کاذبِ DoS-ساز).
                $this->logger->info('api_token.refresh.presented_revoked_token', [
                    'ip' => $this->clientIp(),
                    'reason' => $reason !== '' ? $reason : 'expired_or_legacy',
                ]);
                return [
                    'success' => false,
                    'message' => 'توکن نوسازی نامعتبر یا منقضی شده است',
                    'status' => 401,
                    'code' => 'INVALID_REFRESH_TOKEN',
                ];
            }

            $this->logger->warning('api_token.refresh.invalid_or_reused', [
                'ip' => $this->clientIp()
            ]);
            return [
                'success' => false,
                'message' => 'توکن نوسازی نامعتبر یا منقضی شده است',
                'status' => 401,
                'code' => 'INVALID_REFRESH_TOKEN',
            ];
        }

        $row = $details->row;
        $userId = (int)$row->user_id;

        // Verify user status
        $userStatus = (string)($row->user_status ?? '');
        if (in_array($userStatus, ['locked', 'banned', 'suspended'], true)) {
            return [
                'success' => false,
                'message' => 'حساب کاربری شما غیرفعال یا مسدود شده است',
                'status' => 403,
                'code' => 'ACCOUNT_DISABLED',
            ];
        }

        if ($userStatus !== 'active') {
            return [
                'success' => false,
                'message' => 'حساب کاربری فعال نیست',
                'status' => 403,
                'code' => 'ACCOUNT_INACTIVE',
            ];
        }

        // FIX-M11-TOK-02 (گزارش دوم): گیت ایمیل تأییدشده در refresh
        if (empty($row->email_verified_at)) {
            return [
                'success' => false,
                'message' => 'ایمیل شما تایید نشده است. لطفاً ابتدا ایمیل خود را تایید کنید.',
                'status' => 403,
                'code' => 'EMAIL_UNVERIFIED',
            ];
        }

        // Revoke old token pair (Refresh Token Rotation enforcement)
        $oldTokenId = (int)($row->id ?? 0);
        if ($oldTokenId <= 0) {
            return [
                'success' => false,
                'message' => 'توکن نوسازی نامعتبر است',
                'status' => 401,
                'code' => 'INVALID_REFRESH_TOKEN',
            ];
        }

        // FIX-M11-R22-5: سقف مطلق خانواده — از family_started_at (هرگز تمدید نمی‌شود).
        $familyId = (string)($row->family_id ?? '');
        $familyStartedAt = (string)($row->family_started_at ?? '');
        $familyEndsAt = null;
        if ($familyStartedAt !== '') {
            $familyEndTs = strtotime($familyStartedAt . ' +' . self::FAMILY_ABSOLUTE_TTL_DAYS . ' days');
            if ($familyEndTs !== false) {
                $familyEndsAt = date('Y-m-d H:i:s', $familyEndTs);
                if (time() >= $familyEndTs) {
                    $this->logger->info('api_token.refresh.family_absolute_expired', [
                        'user_id' => $userId,
                        'old_token_id' => $oldTokenId,
                    ]);
                    return [
                        'success' => false,
                        'message' => 'عمر مطلق این نشست به پایان رسیده است؛ لطفاً دوباره وارد شوید.',
                        'status' => 401,
                        'code' => 'FAMILY_EXPIRED',
                    ];
                }
            }
        }

        // FIX-M11-R22-7: intersect اسکوپ‌های قدیم با allowlistِ جاری + نقشِ فعلی.
        // نقشِ تنزل‌یافته یا اسکوپِ حذف‌شده دیگر 500 دائمی نمی‌سازد.
        $oldScopes = array_values(array_filter(array_map('trim', explode(',', (string)($row->scopes ?? '')))));
        $carriedScopes = $this->carryOverScopes($oldScopes, $userId);
        if ($carriedScopes === [] && $oldScopes !== []) {
            // هیچ اسکوپی برای این کاربر دیگر مجاز نیست — ابطالِ صریح و روشن.
            // FIX-M11-R22-7 (ترتیب مهم): اول خانواده (ردیف‌های فعال با scopes_removed)،
            // بعد خودِ ردیف — تا دلیلِ ردیف «scopes_removed» بماند، نه «rotated»
            // (revokeByIdIfActive امضای چرخش ثبت می‌کرد و replay آن سرقت جلوه می‌کرد).
            if ($familyId !== '') {
                $this->apiTokenModel->revokeAllForFamily($familyId, 'scopes_removed');
            }
            $this->apiTokenModel->revokeByIdWithReason($oldTokenId, 'scopes_removed');
            $this->logger->warning('api_token.refresh.scopes_no_longer_allowed', [
                'user_id' => $userId,
                'old_token_id' => $oldTokenId,
                'old_scopes' => $oldScopes,
            ]);
            return [
                'success' => false,
                'message' => 'دسترسی‌های این توکن دیگر برای حساب شما مجاز نیستند؛ لطفاً دوباره وارد شوید.',
                'status' => 403,
                'code' => 'SCOPES_NO_LONGER_ALLOWED',
            ];
        }
        $scopes = $oldScopes === [] ? 'read' : implode(',', $carriedScopes);

        // FIX-M11-H3 + FIX-M11-TOK-05 (گزارش‌های قبلی): اتمیک بودن CAS + create حفظ شد.
        $db = $this->apiTokenModel->getDb();
        $wasRevokedByUs = false;
        $payload = null;
        try {
            $db->beginTransaction();

            $wasRevokedByUs = $this->apiTokenModel->revokeByIdIfActive($oldTokenId);
            if (!$wasRevokedByUs) {
                $db->rollback();
            } else {
                // FIX-M11-R22-5: عمر جداشدهٔ جفت جدید — access +۱ روز؛ refresh لغزان
                // ۹۰ روز اما هرگز از پایانِ مطلق خانواده عبور نمی‌کند.
                $newToken = bin2hex(random_bytes(32));
                $newRefreshToken = bin2hex(random_bytes(32));
                $newAccessExpiresAt = date('Y-m-d H:i:s', $this->parseTimestamp('+' . self::ACCESS_TTL_DAYS . ' days'));
                $newRefreshTs = $this->parseTimestamp('+' . self::REFRESH_TTL_DAYS . ' days');
                if ($familyEndsAt !== null) {
                    // FIX-PSTAN: strtotime(false) قبلاً با min مقدار 0 (انقضای ۱۹۷۰!)
                    // می‌ساخت؛ تاریخ غیرقابل‌پارس حالا صرفاً نادیده گرفته می‌شود.
                    $familyEndsAtTs = strtotime($familyEndsAt);
                    if ($familyEndsAtTs !== false) {
                        $newRefreshTs = min($newRefreshTs, $familyEndsAtTs);
                    }
                }
                $newRefreshExpiresAt = date('Y-m-d H:i:s', $newRefreshTs);
                $name = mb_substr(strval($row->name ?? 'api-token-refreshed'), 0, self::MAX_NAME_LENGTH);
                $newFamilyId = $familyId !== '' ? $familyId : $this->generateFamilyId();
                $newFamilyStartedAt = $familyStartedAt !== '' ? $familyStartedAt : date('Y-m-d H:i:s');

                $this->apiTokenModel->createToken(
                    $userId, $newToken, $name, $scopes, $newAccessExpiresAt, $newRefreshToken,
                    $newRefreshExpiresAt, $newFamilyId, $newFamilyStartedAt, 'login'
                );

                $db->commit();

                // FIX-M11-TOK-05: ثبت audit فقط پس از commit موفق
                $this->logger->info('api_token.rotated', ['old_token_id' => $oldTokenId, 'user_id' => $userId]);

                $payload = [
                    'token' => $newToken,
                    'refresh_token' => $newRefreshToken,
                    'type' => 'Bearer',
                    'expires_at' => $newAccessExpiresAt,
                    'refresh_expires_at' => $newRefreshExpiresAt,
                    'name' => $name,
                    'scopes' => $scopes,
                ];
            }
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignore) {
                // rollback در نبودِ تراکنشِ فعال معنا ندارد — خطای اصلی پایین گزارش می‌شود
            }
            $this->logger->error('api_token.rotation_failed_atomic', [
                'old_token_id' => $oldTokenId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return [
                'success' => false,
                'message' => 'چرخش توکن با خطا مواجه شد؛ جفت قبلی معتبر مانده و می‌توانید دوباره تلاش کنید',
                'status' => 500,
                'code' => 'ROTATION_FAILED',
            ];
        }

        if (!$wasRevokedByUs) {
            // Concurrent request raced and rotated this token first! Check grace cache.
            usleep(50000); // 50ms brief pause for winner to populate cache
            $graceRaw2 = null;
            try {
                $graceRaw2 = cache()->get($graceKey);
            } catch (\Throwable $cacheDown) {
                $graceRaw2 = null;
            }
            if (is_string($graceRaw2) && $graceRaw2 !== '') {
                $cachedPayload = $this->decryptGracePayload($graceRaw2);
                if ($cachedPayload !== null) {
                    return [
                        'success' => true,
                        'payload' => $cachedPayload,
                    ];
                }
            }
            return [
                'success' => false,
                'message' => 'توکن نوسازی قبلاً استفاده شده است',
                'status' => 401,
                'code' => 'REFRESH_TOKEN_ALREADY_USED',
            ];
        }

        // FIX-M11-FU-02 + FIX-M11-R22-15: ذخیرهٔ grace پس از commit و رمزشده —
        // best-effort؛ شکستِ کش جفتِ جدیدِ commit‌شده را «ناموفق» جلوه نمی‌دهد.
        try {
            $putOk = cache()->put($graceKey, $this->encryptGracePayload($payload), 1);
            if ($putOk !== true) {
                $this->logger->warning('api_token.rotation.grace_cache_unavailable', [
                    'old_token_id' => $oldTokenId,
                    'user_id' => $userId,
                ]);
            }
        } catch (\Throwable $cacheEx) {
            $this->logger->warning('api_token.rotation.grace_cache_failed', [
                'old_token_id' => $oldTokenId,
                'user_id' => $userId,
                'error' => $cacheEx->getMessage(),
            ]);
        }

        return [
            'success' => true,
            'payload' => $payload,
        ];
    }

    /**
     * FIX-M11-R22-15: رمز/رمزگشایی payload grace با کلید سرور (AES-GCM).
     * هر خرابی رمزگشایی = null (grace مصرف‌نشده) — هرگز payload خام برنمی‌گردد.
     *
     * @param array<string, mixed> $payload
     */
    private function encryptGracePayload(array $payload): string
    {
        try {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return '';
            }
            return (new \Core\Encryption())->encrypt($json, 'auth.api_token_grace');
        } catch (\Throwable $e) {
            $this->logger->warning('api_token.grace_encrypt_failed', ['error' => $e->getMessage()]);
            return '';
        }
    }

    /** @return array<string, mixed>|null */
    private function decryptGracePayload(string $cipher): ?array
    {
        if ($cipher === '') {
            return null;
        }
        try {
            $json = (new \Core\Encryption())->decrypt($cipher);
            $payload = json_decode($json, true);
            return is_array($payload) && isset($payload['token'], $payload['refresh_token']) ? $payload : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * FIX-M11-R22-7: اسکوپ‌های قابل حمل در refresh — فقط اسکوپ‌هایی که
     * (۱) هنوز در allowlistاند و (۲) با نقشِ فعلی کاربر سازگارند.
     *
     * @param list<string> $oldScopes
     * @return list<string>
     */
    private function carryOverScopes(array $oldScopes, int $userId): array
    {
        if ($oldScopes === []) {
            return [];
        }
        $user = $this->toObject($this->userModel->findById($userId));
        $isAdmin = $user && in_array($user->role ?? '', ['admin', 'super_admin'], true);

        $carried = [];
        foreach ($oldScopes as $scope) {
            $scope = mb_strtolower(trim((string)$scope));
            if (!in_array($scope, ApiToken::ALLOWED_SCOPES, true)) {
                continue; // اسکوپ از allowlist حذف شده
            }
            if (in_array($scope, self::ADMIN_SCOPES, true) && !$isAdmin) {
                continue; // نقش تنزل یافته
            }
            $carried[] = $scope;
        }
        return array_values(array_unique($carried));
    }

    public function revokeAllExpiredTokens(): int
    {
        return $this->apiTokenModel->revokeAllExpired();
    }

    /**
     * FIX-M11-H2/M2 (گزارش ماژول ۱۱): جستجوی کانونی — قبلاً شرطِ api_tokens.status
     * روی ستونِ ناموجود می‌خورد (خطای SQL). اکنون به همان predicateهای مشتقِ مدل
     * (revoked + expires_at) واگذار می‌شود تا قراردادِ مسیرِ عادی و مسیرِ جستجو
     * یکسان باشد. خودِ کوئری در ApiToken::findAllPaginated/countAll است.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<object>, total: int} FIX-PHPSTAN (آشتی ۲۰۲۶-۱۱-۰۳): هم‌نوع با ApiToken::findAllPaginated
     */
    public function searchTokens(string $q, array $filters, int $limit, int $offset): array
    {
        $statusFilter = isset($filters['status']) && is_string($filters['status']) ? $filters['status'] : null;
        $allowedStatuses = ['active', 'revoked', 'expired'];
        if ($statusFilter !== null && !in_array($statusFilter, $allowedStatuses, true)) {
            $statusFilter = null;
        }

        $items = $this->apiTokenModel->findAllPaginated($limit, $offset, $q, $statusFilter);
        $total = $this->apiTokenModel->countAll($q, $statusFilter);

        return [
            'total' => $total,
            'items' => $items,
        ];
    }


    private function parseTimestamp(string $expression): int
    {
        $timestamp = strtotime($expression);
        if ($timestamp === false) {
            throw new \RuntimeException('Unable to calculate API token expiry.');
        }
        return $timestamp;
    }
}