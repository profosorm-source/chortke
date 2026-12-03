<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use App\Contracts\LoggerInterface;
use App\Services\AntiFraud\GeoIPService;
use Core\Database;

/**
 * UserService
 *
 * مدیریت موجودیت کاربر (ثبت‌نام، وضعیت، هویت).
 */
class UserService
{
    private User $model;
    private ?GeoIPService $geoService;

    private \Core\TransactionWrapper $transactionWrapper;
    private \App\Contracts\LoggerInterface $logger;
    /** 🛡️ X364: مسیر لجر امتیاز برای پروجکشن سوم users.fraud_score (تزریقی/تنبل) */
    private ?\App\Services\Score\ScoreCommandService $scoreCommandService;
    /** FIX-R14: سرویس رفرال (اختیاری) — قلاب تأیید ایمیل برای پاداش/اعلان/بونوس شروع */
    private ?\App\Services\Shared\ReferralService $referralService;
    /** FIX-R15D: سرویس ایمیل (اختیاری) — ارسال ایمیل خوش‌آمدگویی روی گذار تأیید ایمیل */
    private ?\App\Services\EmailService $emailService;

    /** FIX-M11-R22-3: ابطال توکن‌های API پس از تغییر رمز (null-safe؛ best-effort) */
    private ?\App\Models\ApiToken $apiTokenModel = null;
    public function __construct(
        \Core\TransactionWrapper $transactionWrapper,
        \App\Contracts\LoggerInterface $logger,
        User $model,
        ?GeoIPService $geoService = null,
        ?\App\Services\Score\ScoreCommandService $scoreCommandService = null,
        ?\App\Services\Shared\ReferralService $referralService = null,
        ?\App\Services\EmailService $emailService = null,
        ?\App\Models\ApiToken $apiTokenModel = null
    ) {        $this->transactionWrapper = $transactionWrapper;
        $this->logger = $logger;

                $this->model = $model;
        $this->geoService = $geoService;
        $this->scoreCommandService = $scoreCommandService;
        $this->referralService = $referralService;
        $this->emailService = $emailService;
        $this->apiTokenModel = $apiTokenModel;
    }

    private function getTransactionWrapper(): \Core\TransactionWrapper
    {
        return $this->transactionWrapper;
    }

    /**
     * فیلدهایی که کاربر مجاز است هنگام ثبت‌نام ارسال کند.
     * هر فیلد دیگری از POST body کاملاً نادیده گرفته می‌شود.
     *
     * SECURITY (Mass Assignment Fix): این لیست تنها gate برای ورود داده
     * به جدول users است. فیلدهای حساس مانند role، status، is_admin،
     * email_verified_at و ... هرگز از ورودی کاربر پذیرفته نمی‌شوند و
     * مستقیماً توسط سیستم با مقادیر امن مقداردهی می‌شوند.
     */
    private const REGISTER_ALLOWED_FIELDS = [
        'full_name',
        'email',
        'password',
        'username',
        'referral_code_used',  // کد معرف (اختیاری)
        'mobile',              // شماره موبایل (اختیاری)
    ];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|false
     */
    public function register(array $data): array|false
    {
        return $this->doRegister($data, []);
    }

    /**
     * 🔒 AUDIT-FIX (Admin-controllers audit R8-MEDIUM — admin user creation):
     * مسیر ثبتِ اختصاصیِ کاربر از پنل ادمین. قبلاً UserController::store همهٔ
     * role/status/email_verified_at را به register() عمومی می‌فرستاد؛ آن سرویس
     * (که برای ثبت‌نام عمومی طراحی شده) این فیلدها را حذف و role را روی user و
     * status را روی active می‌گذاشت و PasswordPolicy رسمی هم در این مسیر اعمال
     * نمی‌شد — نتیجهٔ موفقیت به ادمین اعلام می‌شد ولی نقش/وضعیت درخواستی هرگز
     * اعمال نمی‌شد و رمز ضعیف هم می‌پذیرفت.
     *
     * این مسیر: ① اعتبارسنجی صریح enum نقش/وضعیت، ② اعمال PasswordPolicy رسمی
     * روی رمز خام، ③ بررسی مجدد سلسله‌مراتب نقش در لایهٔ سرویس (دفاع در عمق
     * نسبت به چک کنترلر)، ④ نوشتن صریح role/status/email_verified_at از طریق
     * writer با ستون‌های ممتاز (createWithCredentials).
     *
     * @param array<string, mixed> $data full_name, email, password, role, status, email_verified_at?, mobile?
     * @param int $actorId شناسهٔ ادمینِ درخواست‌دهنده (برای سلسله‌مراتب)
     * @return array<string, mixed> ['success'=>bool, ...]
     */
    public function registerAdminUser(array $data, int $actorId): array
    {
        // ① whitelist صریح + enum نقش/وضعیت
        $role = null;
        if (isset($data['role'])) {
            if (!in_array($data['role'], ['user', 'support', 'admin', 'super_admin'], true)) {
                return ['success' => false, 'errors' => ['role' => ['نقش انتخاب شده نامعتبر است']]];
            }
            $role = (string)$data['role'];
        }
        $status = null;
        if (isset($data['status'])) {
            if (!in_array($data['status'], ['active', 'inactive', 'suspended', 'banned'], true)) {
                return ['success' => false, 'errors' => ['status' => ['وضعیت انتخاب شده نامعتبر است']]];
            }
            $status = (string)$data['status'];
        }
        $emailVerified = !empty($data['email_verified_at']);

        // ② PasswordPolicy رسمی روی رمز خام — همان قرارداد ثبت‌نام عمومی
        $password = str_value($data['password'] ?? '');
        $policyErrors = \App\Validators\PasswordPolicy::validate($password, [
            'email' => str_value($data['email'] ?? ''),
            'full_name' => str_value($data['full_name'] ?? ''),
        ]);
        if (!empty($policyErrors)) {
            return ['success' => false, 'errors' => ['password' => $policyErrors]];
        }

        // ③ بررسی مجدد سلسله‌مراتب در لایهٔ سرویس (دفاع در عمق)
        if ($role !== null && $role !== 'user' && $actorId > 0) {
            $actor = $this->model->findById($actorId);
            $actorLevel = \App\Policies\RolePolicy::roleLevel(str_value($actor->role ?? 'user')); // FIX-S9-18: مرجع واحد سلسله‌مراتب
            if (!$actor || \App\Policies\RolePolicy::roleLevel($role) > $actorLevel) {
                return ['success' => false, 'errors' => ['role' => ['شما نمی‌توانید کاربر با سطحی بالاتر از خود ایجاد کنید.']]];
            }
        }

        // ④ هستهٔ مشترک ثبت + ستون‌های ممتازِ صریح
        $overrides = [];
        if ($role !== null) {
            $overrides['role'] = $role;
        }
        if ($status !== null) {
            $overrides['status'] = $status;
        }
        if ($emailVerified) {
            $overrides['email_verified_at'] = date('Y-m-d H:i:s');
        }

        try {
            $result = $this->doRegister($data, $overrides);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'errors' => ['general' => [$e->getMessage()]]];
        }
        if (!is_array($result) || empty($result['id'])) {
            return ['success' => false, 'errors' => ['general' => ['ایجاد کاربر ناموفق بود']]];
        }

        $newUserId = int_value($result['id']);

        // 🛡️ FIX-S9-01 (گزارش بخش ۹): ادمینِ تازه‌ساخت دیگر بدون pivot نمی‌ماند —
        // role_id و ردیف user_roles بلافاصله با نقشِ اصلی همگام می‌شود؛ در غیر
        // این صورت hasPermission برایش false بود (همهٔ اکشن‌ها 403).
        try {
            app(\App\Services\Shared\RoleAssignmentService::class)->ensurePivotForPrimary($newUserId, $actorId);
        } catch (\Throwable $e) {
            $this->logger->error('rbac.register_admin_pivot_failed', [
                'user_id' => $newUserId,
                'role'    => $role,
                'error'   => $e->getMessage(),
            ]);
            return ['success' => false, 'errors' => ['general' => ['ایجاد کاربر ناموفق بود (همگام‌سازی نقش)']]];
        }

        return ['success' => true, 'user_id' => $newUserId];
    }

    /**
     * هستهٔ مشترک ثبت‌نام: مسیر عمومی (بدون override) و مسیر ادمین (با
     * overrideهای enum-validated) از همین یک کد عبور می‌کنند تا drift نباشد.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $privilegedOverrides role/status/email_verified_at برای مسیر ادمین
     * @return array<string, mixed>|false
     */
    private function doRegister(array $data, array $privilegedOverrides): array|false
    {
        $this->logger->info('user.registration.attempt', ['email' => $data['email'] ?? 'unknown']);

        // ── SECURITY FIX: Mass Assignment Protection ──────────────────────────
        // فقط فیلدهای مجاز از ورودی کاربر پذیرفته می‌شوند.
        // هر فیلد دیگری (role، status، is_admin، email_verified_at و...) دور ریخته می‌شود.
        $data = array_intersect_key($data, array_flip(self::REGISTER_ALLOWED_FIELDS));
        // ─────────────────────────────────────────────────────────────────────
        // 🔒 AUDIT-FIX (R8): overrideهای مسیر ادمین (role/status/email_verified_at)
        // پس از whitelist عمومی بازتزریق می‌شوند — فقط از مسیر registerAdminUser
        // و فقط با مقادیر enum-validated بالا. مسیر عمومی همیشه [] می‌فرستد.
        foreach (['role', 'status', 'email_verified_at'] as $overrideKey) {
            if (array_key_exists($overrideKey, $privilegedOverrides)) {
                $data[$overrideKey] = $privilegedOverrides[$overrideKey];
            }
        }

        // FIX-X61: هم‌ترازی نام با مسیر پروفایل — نام هرگز نباید تگ HTML را
        // خام ذخیره کند (آواتار «<» می‌گرفت و رکورد آلوده به‌همه‌جا نشت می‌کرد).
        // strip_tags مثل مسیر پروفایل؛ اگر پس از پاک‌سازی خالی شد، همان پیام X52.
        $rawFullName = trim(str_value($data['full_name'] ?? ''));
        $cleanFullName = trim(strip_tags($rawFullName));
        if ($cleanFullName === '' || !mb_check_encoding($cleanFullName, 'UTF-8')) {
            throw new \InvalidArgumentException('نام و نام خانوادگی وارد شده معتبر نیست.');
        }
        $data['full_name'] = $cleanFullName;

        // MED-07: Transition to cryptographically secure random_int instead of basic rand
        $data['username'] = $data['username'] ?? explode('@', str_value($data['email'] ?? 'user'))[0] . '_' . \random_int(1000, 9999);
        $data['password'] = hash_password(str_value($data['password'] ?? bin2hex(random_bytes(8))));

        $referralCodeUsed = trim(str_value($data['referral_code_used'] ?? ''));
        unset($data['referral_code_used']);

        $data['referral_code'] = $this->generateUniqueReferralCode();

        if ($referralCodeUsed !== '') {
            $referrer = $this->model->findByReferralCode($referralCodeUsed);
            if (!$referrer) {
                throw new \InvalidArgumentException('کد معرف وارد شده معتبر نیست.');
            }
            $incomingEmail = mb_strtolower(trim(str_value($data['email'] ?? '')), 'UTF-8');
            $referrerEmail = mb_strtolower(trim(str_value($referrer->email ?? '')), 'UTF-8');
            $incomingMobile = preg_replace('/\D+/', '', str_value($data['mobile'] ?? ''));
            $referrerMobile = preg_replace('/\D+/', '', str_value($referrer->mobile ?? ''));
            if (($incomingEmail !== '' && $incomingEmail === $referrerEmail)
                || ($incomingMobile !== '' && $referrerMobile !== '' && $incomingMobile === $referrerMobile)) {
                throw new \InvalidArgumentException('استفاده از کد معرف خودتان مجاز نیست.');
            }
            $data['referred_by'] = (int)$referrer->id;
        }

        // CRITICAL-02 Fix: Store hashed token in DB
        $plainToken = bin2hex(random_bytes(32));
        $data['email_verification_token'] = hash_hmac('sha256', $plainToken, secure_key());

        // ── مقادیر امن سیستمی — هرگز از ورودی کاربر نمی‌آیند ────────────────
        // 🔒 AUDIT-FIX (R8): در مسیر ادمین، role/status/email_verified_at صریحاً از
        // overrideهای enum-validated می‌آیند؛ در مسیر عمومی همان مقادیر امن پیش‌فرض.
        $data['role']               = str_value($data['role'] ?? '') !== '' ? str_value($data['role']) : 'user';
        $data['status']             = str_value($data['status'] ?? '') !== '' ? str_value($data['status']) : 'active';
        $data['email_verified_at']  = array_key_exists('email_verified_at', $data) ? $data['email_verified_at'] : null;      // تا تأیید ایمیل، null می‌ماند
        $data['is_admin']           = 0;         // فیلد دفاعی اضافی
        $data['created_at']         = date('Y-m-d H:i:s');
        // ─────────────────────────────────────────────────────────────────────

        // HIGH-06: DI Architecture Fix — eliminate static Container::make and leverage injected GeoIPService
        try {
            $ipAddress = function_exists('get_client_ip') ? get_client_ip() : get_client_ip();
            if ($ipAddress && filter_var($ipAddress, FILTER_VALIDATE_IP) && $this->geoService) {
                $location = $this->geoService->lookup($ipAddress);
                if ($location && ($location['source'] ?? '') !== 'default') {
                    $data['country_code'] = strtoupper(str_value($location['country_code'] ?? 'IR'));
                    $data['country_name'] = str_value($location['country_name'] ?? 'Iran');

                    if (strlen($data['country_code']) === 2) {
                        $c1 = ord($data['country_code'][0]) + 127397;
                        $c2 = ord($data['country_code'][1]) + 127397;
                        $data['country_flag'] = html_entity_decode("&#$c1;&#$c2;", ENT_HTML5, 'UTF-8');
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('user.registration.geo_detection_failed', ['error' => $e->getMessage()]);
        }

        // Fallbacks
        $data['country_code'] = $data['country_code'] ?? 'IR';
        $data['country_name'] = $data['country_name'] ?? 'Iran';

        // FIX-R16A (Task 16-A): ذخیرهٔ واقعی country_flag — پیش از این مقدار
        // ساخته می‌شد ولی نه ستونی در users وجود داشت و نه در $fillable مدل بود
        // ⇒ همیشه silently drop می‌شد («country_flag ذخیره‌نشدن»). اکنون ستون
        // users.country_flag (migration 2026_09_20_0004) + fillable موجود؛
        // fallback = پرچم از کد نهایی (IR پیش‌فرض) تا هر کاربرِ تازه flag داشته باشد.
        $flagCode = is_string($data['country_code']) ? $data['country_code'] : '';
        if (is_string($flagCode) && preg_match('/^[A-Za-z]{2}$/', $flagCode) === 1 && strlen($flagCode) === 2) {
            $c1 = ord(strtoupper($flagCode[0])) + 127397;
            $c2 = ord(strtoupper($flagCode[1])) + 127397;
            $data['country_flag'] = $data['country_flag']
                ?? html_entity_decode("&#$c1;&#$c2;", ENT_HTML5, 'UTF-8');
        }

        // FIX-18O (P0 mass-assignment) + FIX-R20-C1: role/status/is_admin/
        // email_verified_at/email_verification_token AND password are no longer
        // in User::$fillable — the registration INSERT goes through the explicit
        // credential+system-column writer so the server-generated defaults and
        // the policy-validated password hash above still reach the DB.
        $userId = $this->model->createWithCredentials($data);

        if ($userId) {
            // ✅ Store verification code in user_verifications table for OTP verification
            // FIX (Round-18 P3): the OTP is derived from independent random_int entropy
            // (6 digits) instead of the first 6 hex chars of the verification token —
            // the old derivation correlated the OTP with the email-verification link
            // token. The token itself is kept (hashed) for link verification;
            // findValidCode compares the `code` column RAW, so the numeric code is
            // stored the same way the old hex code was (AuthController uppercases
            // the input, which is a no-op for digits).
            $otpCode = (string) random_int(100000, 999999);
            $expiresAt = date('Y-m-d H:i:s', $this->parseTimestamp('+1 hour'));

            // 🛡️ FIX-S18-5 (Medium — S18-AUDIT): ستون token باید «هشِ HMAC» باشد،
            // نه مقدار خام — قراردادِ upsertOtp (مسیر resend) و findByToken همینه؛
            // verifyEmail هم مقدار submit-شده را دوباره hash می‌کند. ذخیرهٔ خام
            // توکن در DB = نشت ثابت‌حالت (plaintext at rest) + لینک تأییدِ ثبت‌نام
            // هرگز مچ نمی‌شد. ستون code (۶ کاراکتر OTP) با مقایسهٔ خامِ
            // findValidCode هم‌راستا می‌ماند و تغییری نمی‌کند.
            $this->model->getDb()->query(
                "INSERT INTO user_verifications (user_id, type, token, code, expires_at, created_at)
                 VALUES (?, 'email', ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE token = VALUES(token), code = VALUES(code), expires_at = VALUES(expires_at)",
                [$userId, hash_hmac('sha256', $plainToken, secure_key()), $otpCode, $expiresAt]
            );

            $this->logger->info('user.registration.success', ['user_id' => $userId]);
            return ['id' => (int)$userId, 'plain_token' => $plainToken];
        }

        return false;
    }

    public function generateUniqueReferralCode(int $maxAttempts = 10): string
    {
        $attempts = 0;
        do {
            $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
            $attempts++;
            if ($attempts >= $maxAttempts) {
                $this->logger->error('user.referral_code_generation_failed', ['attempts' => $attempts]);
                throw new \RuntimeException('Failed to generate a unique referral code after ' . $maxAttempts . ' attempts.');
            }
        } while ($this->model->findByReferralCode($code, true));
        // FIX-R36-W2-F1 (W2-B cross-domain): پروب یکتایی باید کدِ حساب‌های حذف‌شده
        // را هم ببیند ($includeDeleted=true) — users.referral_code UNIQUE زنده است و
        // کدِ حساب حذف‌شده همچنان کلید را اشغال دارد؛ خواندنِ فیلترشده باعث
        // برخورد نادر اما واقعی 1062 روی ثبت‌نام می‌شد (پیشنهاد یک‌خطی W2-B).

        return $code;
    }

    public function verifyEmail(int $userId): bool
    {
        // FIX-R14 (آیتم ۲ دور ۱۴): وضعیت پیش از آپدیت — جریان پاداش/اعلان رفرال
        // فقط روی «گذار واقعی» unverified → verified اجرا می‌شود (idempotent؛
        // فراخوانی دوباره روی کاربرِ تأییدشده هیچ جریانی را دوباره اجرا نمی‌کند).
        $wasUnverified = null;
        try {
            $before = $this->model->findById($userId);
            $wasUnverified = $before ? empty($before->email_verified_at) : null;
        } catch (\Throwable $e) {
            $this->logger->warning('user.verify_email_prestate_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }

        $ok = $this->model->verifyEmail($userId);

        // FIX-R14: قلاب مسیر تأیید ایمیل — پاداش معرف (اگر قبلاً پرداخت نشده)،
        // اعلان تبدیل به معرف و بونوس شروع معرفی‌شده. غیرمسدودکننده: هر خطایی
        // فقط لاگ می‌شود و نتیجهٔ تأیید ایمیل را عوض نمی‌کند.
        if ($ok && $wasUnverified === true && $this->referralService !== null) {
            try {
                $this->referralService->onReferredUserVerified($userId);
            } catch (\Throwable $e) {
                $this->logger->error('referral.verification_hook_dispatch_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            }
        }

        // FIX-R15D: ایمیل خوش‌آمدگویی — تاکنون EmailService::sendWelcomeEmail
        // یتیم بود و هرگز صدا زده نمی‌شد. همان قرارداد قلاب رفرال بالا: فقط روی
        // گذارِ واقعی unverified → verified (⇒ دقیقاً یک‌بار/idempotent)،
        // غیرمسدودکننده (try/catch → فقط لاگ) و «بعد از» قلاب رفرال.
        if ($ok && $wasUnverified === true && $this->emailService !== null) {
            try {
                $this->emailService->sendWelcomeEmail($userId);
            } catch (\Throwable $e) {
                $this->logger->error('user.welcome_email_dispatch_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            }
        }

        return $ok;
    }

    public function changePassword(int $userId, string $newPassword): bool
    {
        // H-09 Fix: remember_token/remember_expires_at ستون‌های امنیتیِ سیستم‌اند و
        // عمداً در User::$fillable نیستند — Model::update() آن‌ها را فیلتر می‌کرد و
        // کوکی remember مسروقه بعد از تغییر رمز معتبر می‌ماند (H-03 شکسته).
        // ابطال اکنون در همان UPDATE تعویض هش، اتمیک انجام می‌شود (متد اختصاصی مدل،
        // همان الگوی مستقیم storeRememberToken/revokeRememberToken).
        // ⚠️ FIX-M11-R22-3 (اصلاحِ تعامل): این متد «primitive» است و عمداً توکن‌های
        // API را باطل نمی‌کند — چون verify_user_password برای هش‌های legacy همین متد را
        // به‌عنوان auto-rehash صدا می‌زند؛ ابطالِ توکن در اینجا، ورودِ بعدیِ کاربرِ
        // legacy-hash را می‌شکست. ابطالِ توکن فقط در «تغییرِ آگاهانهٔ» رمز انجام می‌شود:
        // ProfileController::changePassword → revokeApiTokensForPasswordChange()
        // (ریستِ ایمیلی هم مسیر مستقل خودش را دارد: PasswordRecoveryService → password_reset).
        $success = $this->model->changePassword($userId, hash_password($newPassword));

        if ($success) {
            $this->logger->info('user.password_changed', ['user_id' => $userId]);
        }

        return $success;
    }

    /**
     * FIX-M11-R22-3: ابطالِ توکن‌های API پس از «تغییرِ آگاهانهٔ» رمز توسط کاربر —
     * توکنِ دزدیده‌شده نباید با تعویض رمز زنده بماند. دلیلِ صریحِ password_changed
     * ثبت می‌شود تا در replay بعدی به‌عنوان «سرقت» تشخیص داده نشود (FIX-M11-R22-2).
     * فراخوانی فقط از نقاطِ user-initiated (پروفایل وب)؛ نه از auto-rehash.
     *
     * @return int تعداد توکن‌های باطل‌شده
     */
    public function revokeApiTokensForPasswordChange(int $userId): int
    {
        if ($this->apiTokenModel === null) {
            return 0;
        }
        try {
            $revokedTokens = $this->apiTokenModel->revokeAllForUserWithReason($userId, 'password_changed');
            if ($revokedTokens > 0) {
                $this->logger->info('user.password_changed.api_tokens_revoked', [
                    'user_id' => $userId,
                    'revoked_tokens' => $revokedTokens,
                ]);
            }
            return $revokedTokens;
        } catch (\Throwable $tokenEx) {
            // best-effort: شکستِ ابطال، تغییرِ موفقِ رمز را ناموفق جلوه نمی‌دهد
            $this->logger->error('user.password_changed.token_revoke_failed', [
                'user_id' => $userId,
                'error' => $tokenEx->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * S5-M6 FIX (S33-B5 audit): updateUser() whitelists full_name/email/role/
     * status — a `referred_by` key was silently DROPPED, while the referral
     * controller reported success ("ثبت شد"). The dedicated write below really
     * persists the referrer exactly once (a user can never re-attach or swap
     * referrers after their first one is stored).
     */
    public function updateReferredBy(int $userId, int $referrerId): bool
    {
        $affected = $this->model->getDb()->execute(
            "UPDATE users SET referred_by = ?, updated_at = ? WHERE id = ? AND referred_by IS NULL",
            [$referrerId, date('Y-m-d H:i:s'), $userId]
        );
        if ($affected === 1) {
            $this->logger->info('user.referred_by_stored', ['user_id' => $userId, 'referrer_id' => $referrerId]);
            return true;
        }
        // 0 affected: either the user already has a referrer, or the row is gone.
        $this->logger->warning('user.referred_by_store_rejected', [
            'user_id' => $userId, 'referrer_id' => $referrerId,
            'existing' => (int)($this->model->getDb()->fetchColumn('SELECT referred_by FROM users WHERE id = ?', [$userId]) ?? 0) !== 0,
        ]);
        return false;
    }

    /**
     * FIX (S-M review round 8-e): ban_reason/banned_at در اسکیمای زندهٔ users
     * وجود نداشتند → Model::update آن‌ها را در UPDATE بی‌صدا می‌نوشت و خطای
     * 42S22 بلعیده می‌شد (ذخیره از بین می‌رفت). ستون‌ها با مایگریشن
     * 2026_09_20_0001_users_ban_columns.sql اضافه شدند و نوشتن با UPDATE
     * صریحِ ستون‌محور انجام می‌شود (هم‌الگوی updateReferredBy پایین) تا
     * فیلتر $fillable مدل هم مسیر بن‌کردن را خنثی نکند.
     */
    public function banUser(int $userId, ?string $reason = null): bool
    {
        $affected = $this->model->getDb()->execute(
            "UPDATE users SET status = 'banned', ban_reason = ?, banned_at = ?, updated_at = ? WHERE id = ?",
            [$reason, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $userId]
        );
        if ($affected === 1) {
            $this->logger->info('user.banned', ['user_id' => $userId, 'reason' => $reason]);
            return true;
        }
        $this->logger->warning('user.ban_rejected', ['user_id' => $userId]);
        return false;
    }

    public function unbanUser(int $userId): bool
    {
        $affected = $this->model->getDb()->execute(
            "UPDATE users SET status = 'active', ban_reason = NULL, banned_at = NULL, updated_at = ? WHERE id = ?",
            [date('Y-m-d H:i:s'), $userId]
        );
        if ($affected === 1) {
            $this->logger->info('user.unbanned', ['user_id' => $userId]);
            return true;
        }
        $this->logger->warning('user.unban_rejected', ['user_id' => $userId]);
        return false;
    }

    public function recordLogin(int $userId, ?string $ip = null, ?string $userAgent = null): bool
    {
        $ipAddress = $ip ?? (get_client_ip());
        $ua = $userAgent ?? get_user_agent();

        return $this->model->updateLastLogin(
            $userId,
            $ipAddress,
            $ua
        );
    }

    /**
     * ROOT-CAUSE NORMALIZATION (Service Layer)
     * Centralized helper: guarantee object from any DB layer result.
     * This is the principled fix — all find* and query results go through here.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) {
            return null;
        }
        if ($data instanceof \stdClass) {
            return $data;
        }
        if (is_array($data)) {
            return (object)$data;
        }
        return (object)(array)$data;
    }

    public function find(int $id): ?\stdClass
    {
        $row = $this->toObject($this->model->find($id));
        if (!$row) { return null; }
        return $row;
    }

    public function findById(int $id): ?\stdClass
    {
        return $this->find($id);
    }

    public function findByEmail(string $email): ?\stdClass
    {
        $row = $this->model->findByEmail($email);
        return $this->toObject($row);
    }

    public function findByMobile(string $mobile): ?\stdClass
    {
        $row = $this->model->findByMobile($mobile);
        return $this->toObject($row);
    }

    public function emailExists(string $email): bool
    {
        return $this->model->findByEmail($email) !== null;
    }

    public function mobileExists(string $mobile): bool
    {
        return $this->model->findByMobile($mobile) !== null;
    }

    public function findByCredentials(string $identifier): ?\stdClass
    {
        $row = $this->model->findByCredentials($identifier);
        return $this->toObject($row);
    }

    public function findByReferralCode(string $code): ?\stdClass
    {
        $row = $this->model->findByReferralCode($code);
        return $this->toObject($row);
    }

    public function isBlacklisted(int $userId): bool
    {
        return $this->model->isBlacklisted($userId);
    }

    public function isKycVerified(int $userId): bool
    {
        // 🛡️ FIX-M10-13 (گزارش ماژول ۱۰): مهاجرت به سرویسِ واحدِ صلاحیت —
        // قراردادِ قبلی (آخرین ردیف verified یا kyc_status) با بقیهٔ مصرف‌کننده‌ها
        // واگرا بود و expires_at را نمی‌سنجید.
        return app(\App\Services\KYC\KycEligibilityService::class)->isEligible($userId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateUser(int $id, array $data): array
    {
        // FIX-R36-W3 (F-A13-11): enum whitelist پیش از نوشتن — قبلاً هر رشتهٔ دلخواهی
        // برای role/status از فیلتر می‌گذشت (سلسله‌مراتبِ ناشناخته را سطح ۰ می‌گرفت و
        // مقدار عیناً در DB نوشته می‌شد → نقشِ خراب/بی‌پرمیژن). فقط مقادیر معتبرِ
        // همان whitelist فیلد ادمین (UserUpdateRequest) عبور می‌کنند.
        if (isset($data['role']) && !in_array($data['role'], ['user', 'support', 'admin', 'super_admin'], true)) {
            return ['success' => false, 'errors' => ['role' => ['نقش انتخاب شده نامعتبر است']]];
        }
        // 🔒 FIX-M8-04 (راند ۱۶): وضعیت‌های قابل تعیین ادمین از منبع واحد enum
        // (locked/locked_2fa/deleted از فرم تعیین نمی‌شوند — سیستمی/جریان حذف).
        if (isset($data['status']) && !in_array($data['status'], \App\Enums\AccountStatus::adminSettable(), true)) {
            return ['success' => false, 'errors' => ['status' => ['وضعیت انتخاب شده نامعتبر است']]];
        }
        try {
            return $this->getTransactionWrapper()->runWithRetry(function() use ($id, $data) {
                $emailChanged = false;
                if (isset($data['email'])) {
                    $existing = $this->findByEmail(str_value($data['email']));
                    if ($existing && (int)$existing->id !== $id) {
                        return [
                            'success' => false,
                            'errors' => ['email' => ['این ایمیل قبلاً توسط کاربر دیگری ثبت شده است']]
                        ];
                    }
                    // 🔒 FIX-M8-EMAIL-RESET (راند ۱۶): تشخیص تغییر واقعی ایمیل —
                    // ایمیلِ تازه باید از نو تأیید شود؛ نشانِ verifiedِ ایمیلِ قبلی
                    // به ایمیلِ جدید منتقل نمی‌ماند (قبلاً تغییر ایمیلِ ادمینی
                    // email_verified_at را دست‌نخورده نگه می‌داشت).
                    $currentRow = $this->model->findById($id);
                    if ($currentRow && strcasecmp((string)($currentRow->email ?? ''), str_value($data['email'])) !== 0) {
                        $emailChanged = true;
                    }
                }

                // ✅ Enforce Role Hierarchy inside service layer (Defense-in-Depth against privilege escalation)
                if (isset($data['role']) || isset($data['status'])) {
                    $actorId = function_exists('user_id') ? user_id() : null;
                    if ($actorId) {
                        $actor = $this->model->findById($actorId);
                        $target = $this->model->findById($id);
                        if ($actor && $target) {
                            // S5-L9 FIX (S33-B5 audit): role 'support' به سلسله‌مراتب
                            // اضافه شد — هم‌تراز با گارد AuthService:138 (fail-closed:
                            // support مثل user، ولی دیگر ناشناخته نیست).
                            $actorLevel = \App\Policies\RolePolicy::roleLevel(str_value($actor->role ?? 'user')); // FIX-S9-18: مرجع واحد سلسله‌مراتب
                            $targetLevel = \App\Policies\RolePolicy::roleLevel(str_value($target->role ?? 'user'));

                            // Non-super_admins cannot edit other admins
                            if ($actorLevel < 2 && $targetLevel >= 1 && $id !== $actorId) {
                                return [
                                    'success' => false,
                                    'message' => 'شما مجاز به ویرایش سایر مدیران نیستید.'
                                ];
                            }

                            // Cannot assign a role higher than the actor's current role
                            if (isset($data['role'])) {
                                $newRoleLevel = \App\Policies\RolePolicy::roleLevel(str_value($data['role']));
                                if ($newRoleLevel > $actorLevel) {
                                    return [
                                        'success' => false,
                                        'message' => 'شما نمی‌توانید سطحی بالاتر از سطح خود تخصیص دهید.'
                                    ];
                                }
                            }
                        }
                    }
                }

                $updateData = [];
                $adminManaged = [];
                $updatableFields = ['full_name', 'email', 'role', 'status'];

                // 🛡️ FIX-S9-01: نقشِ فعلی برای تشخیصِ «تغییرِ واقعیِ نقش» —
                // فقط در صورت تغییر، همگام‌سازی pivot لازم است.
                $oldRoleForSync = null;
                if (isset($data['role'])) {
                    $currentRowForRole = $this->model->findById($id);
                    $oldRoleForSync = $currentRowForRole ? (string)($currentRowForRole->role ?? 'user') : 'user';
                }

                foreach ($updatableFields as $field) {
                    if (isset($data[$field])) {
                        if ($field === 'role' || $field === 'status') {
                            // FIX-18O (P0): privileged columns are no longer
                            // mass-assignable via User::$fillable — they go
                            // through the explicit whitelist writer.
                            $adminManaged[$field] = $data[$field];
                        } else {
                            $updateData[$field] = $data[$field];
                        }
                    }
                }

                $passwordHash = null;
                if (!empty($data['password'])) {
                    // FIX-R36-W2-F1 (F-A19c-01): گیت تکراریِ ضعیف {8,} (۸ کاراکتر +
                    // کلاس نماد محدود) حذف و به‌جای آن همان PasswordPolicy رسمی
                    // ثبت‌نام/ریست اعمال شد (طول ۱۲ + رایج + HIBP/سابقهٔ لوخت + شباهت
                    // با اطلاعات کاربر) — تنها گارد سمت سرویس برای callerهای غیر-HTTP؛
                    // پیام‌ها همان پیام‌های فارسی سیاست‌اند. شباهت با اطلاعاتِ خودِ
                    // کاربر هدف سنجیده می‌شود.
                    $target = $this->model->findById($id);
                    $policyErrors = \App\Validators\PasswordPolicy::validate(str_value($data['password']), array_filter([
                        'username'  => isset($target->username) ? (string)$target->username : null,
                        'email'     => isset($target->email) ? (string)$target->email : null,
                        'full_name' => isset($target->full_name) ? (string)$target->full_name : null,
                    ], static fn($v): bool => is_string($v) && $v !== ''));
                    if ($policyErrors !== []) {
                        return [
                            'success' => false,
                            'errors' => ['password' => $policyErrors]
                        ];
                    }
                    // FIX-R20-C1: the hash no longer rides $updateData — it is
                    // stored below via the dedicated changePassword() writer.
                    $passwordHash = hash_password(str_value($data['password']));
                }

                // FIX-18O (P0): split write — admin-managed columns via
                // updateAdminManagedFields(), the rest via the classic update.
                $ok = true;
                if ($adminManaged !== []) {
                    $ok = $this->model->updateAdminManagedFields($id, $adminManaged);
                    if ($updateData !== []) {
                        // Row-count of the profile write is not decisive here:
                        // the legacy single-statement update counted any change
                        // (incl. role/status) as success.
                        $updateData['updated_at'] = date('Y-m-d H:i:s');
                        $this->model->update($id, $updateData);
                    }
                } elseif ($updateData !== []) {
                    $updateData['updated_at'] = date('Y-m-d H:i:s');
                    $ok = $this->model->update($id, $updateData);
                }

                // FIX-R20-C1 (fillable narrowing): explicit-column password
                // writer — also revokes the remember cookie (H-09 contract).
                if ($passwordHash !== null) {
                    $ok = $this->model->changePassword($id, $passwordHash) && $ok;
                }

                // 🔒 FIX-M8-EMAIL-RESET (راند ۱۶): داخل همان مرز تراکنش —
                // تغییر واقعی ایمیل ⇒ verified-at صفر و توکنِ قدیمی باطل؛
                // ادمین با «ارسال مجدد تأیید» (resendVerification) توکن تازه
                // برای ایمیل جدید صادر می‌کند. idempotent در retry.
                if ($emailChanged) {
                    $this->model->markEmailUnverified($id);
                }

                // 🛡️ FIX-S9-01 (گزارش بخش ۹): همگام‌سازیِ role_id + pivot user_roles
                // داخلِ همان تراکنشِ والد — تنزلِ نقش (مثلاً admin→support) ردیفِ
                // pivot قبلی را برمی‌دارد و نقشِ جدید را درج می‌کند؛ ارتقای نقشِ
                // جدید (مثلاً user→admin) pivot می‌سازد تا hasPermission کار کند.
                // شکستِ همگام‌سازی ⇒ استثنا ⇒ rollback کلِ به‌روزرسانی (بدونِ نوشتنِ ناقص).
                if ($ok && isset($adminManaged['role']) && $oldRoleForSync !== null
                    && str_value($adminManaged['role']) !== $oldRoleForSync) {
                    $synced = app(\App\Services\Shared\RoleAssignmentService::class)
                        ->syncPrimaryRoleInTx($id, str_value($adminManaged['role']), int_value(user_id() ?? 0));
                    if (!$synced) {
                        throw new \Core\Exceptions\ApplicationException('خطا در همگام‌سازی نقش کاربر');
                    }
                }

                if ($ok) {
                    return ['success' => true, 'message' => 'کاربر با موفقیت بروزرسانی شد'];
                }

                throw new \Core\Exceptions\ApplicationException('خطا در ذخیره مشخصات کاربر');
            });
        } catch (\Throwable $e) {
            $this->logger->error('user.update_failed', ['user_id' => $id, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'بروز خطا در عملیات بروزرسانی کاربر'];
        }
    }

    /** @return list<\stdClass> */
    public function quickSearch(string $term, int $limit = 5): array
    {
        // M39 Fix: محدود کردن طول عبارت جستجو جهت کاهش فشار پردازشی و فیلتر کاراکترهای کنترلی دیتابیس
        $cleanTerm = \mb_strimwidth(\trim((string)$term), 0, 80, '');
        // حذف کاراکترهای کلیدی وایلدکارد دیتابیس (% و _) جهت پیشگیری از کوئری‌های غیربهینه
        $cleanTerm = \str_replace(['%', '_'], '', $cleanTerm);

        if ($cleanTerm === '') {
            return [];
        }

        // MED-08: Bound search results to safe memory ceilings and verify query components
        $safeLimit = \max(1, \min(50, $limit));

        $query = $this->model->query();

        $query->select('id', 'full_name', 'email', 'mobile', 'kyc_status', 'created_at')
              ->whereNull('deleted_at');

        $this->model->applySearch($query, $cleanTerm);

        return $query->orderBy('created_at', 'DESC')
                     ->limit($safeLimit)
                     ->get();
    }

    /**
     * FIX-18O (P0): privileged users columns are no longer mass-assignable via
     * User::$fillable, so a plain model->update() would silently DROP them
     * (and callers would report success falsely). This proxy now routes each
     * privileged key to its dedicated explicit-column model writer:
     *   role/status/level_slug      → updateAdminManagedFields()
     *   two_factor_*                → updateTwoFactorSettings()
     *   email_verification_token    → storeEmailVerificationToken()
     *   password                    → changePassword() (FIX-R20-C1)
     * Keys that are neither fillable nor privileged (is_admin, fraud_score,
     * email_verified_at, …) are dropped exactly like the fillable filter
     * would — they have no legitimate writer on this path.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $adminManaged = array_intersect_key($data, array_flip(['role', 'status', 'level_slug']));
        $twoFactor = array_intersect_key($data, array_flip(['two_factor_secret', 'two_factor_enabled', 'two_factor_method']));
        $emailToken = array_key_exists('email_verification_token', $data) && is_scalar($data['email_verification_token']) && (string)$data['email_verification_token'] !== ''
            ? (string)$data['email_verification_token']
            : null;

        // FIX-R20-C1: password left User::$fillable — a mass-assign update()
        // would silently DROP it. Route it to the dedicated explicit writer
        // (value is expected pre-hashed, same contract as the legacy path).
        $password = array_key_exists('password', $data) && is_scalar($data['password'])
            ? (string)$data['password']
            : null;

        $data = array_diff_key(
            $data,
            $adminManaged,
            $twoFactor,
            array_flip(['email_verification_token', 'email_verified_at', 'is_admin', 'fraud_score', 'password'])
        );

        $ok = true;
        if ($adminManaged !== []) {
            // 🛡️ FIX-S9-01: نقشِ فعلی قبل از write (برای تشخیصِ تغییر واقعی)
            $oldRoleProxy = null;
            if (isset($adminManaged['role'])) {
                $curRow = $this->model->findById($id);
                $oldRoleProxy = $curRow ? (string)($curRow->role ?? 'user') : 'user';
            }

            $ok = $this->model->updateAdminManagedFields($id, $adminManaged);

            // 🛡️ FIX-S9-01: همگام‌سازی role_id + pivot روی مسیرِ پروکسی هم لازم است —
            // این متد مستقل از updateUser() توسط مسیرهای قدیمی صدا زده می‌شود و
            // قبلاً تغییرِ role را بدونِ pivot رها می‌کرد (تنزل/ارتقا ناقص می‌ماند).
            if ($ok && isset($adminManaged['role']) && $oldRoleProxy !== null
                && str_value($adminManaged['role']) !== $oldRoleProxy) {
                if (!app(\App\Services\Shared\RoleAssignmentService::class)
                    ->syncPrimaryRole($id, str_value($adminManaged['role']), int_value(user_id() ?? 0))) {
                    return false;
                }
            }
        }
        if ($ok && $twoFactor !== []) {
            $ok = $this->model->updateTwoFactorSettings($id, $twoFactor);
        }
        if ($ok && $emailToken !== null) {
            $ok = $this->model->storeEmailVerificationToken($id, $emailToken);
        }
        if ($ok && $password !== null) {
            $ok = $this->model->changePassword($id, $password);
        }
        if (!$ok) {
            return false;
        }

        // When a dedicated writer already ran, a leftover payload that only
        // carries `updated_at` must not run a second (possibly rowCount-0)
        // UPDATE that would turn a successful write into a reported failure.
        $hasRemainingFields = $data !== []
            && !(count($data) === 1 && array_key_exists('updated_at', $data));
        if (!$hasRemainingFields && ($adminManaged !== [] || $twoFactor !== [] || $emailToken !== null || $password !== null)) {
            return true;
        }

        return (bool)$this->model->update($id, $data);
    }

    /**
     * @param array<string, mixed> $filters
     * @param array{column: string, direction: string}|null $orderBy FIX-R16B (ITEM 7): مرتب‌سازی سمت سرور با whitelist مدل
     * @return list<\stdClass>
     */
    public function searchWithFilters(array $filters = [], int $limit = 20, int $offset = 0, ?array $orderBy = null): array
    {
        return $this->model->searchWithFilters($filters, $limit, $offset, $orderBy);
    }

    /** @param array<string, mixed> $filters */
    public function countWithFilters(array $filters = []): int
    {
        return $this->model->countWithFilters($filters);
    }

    public function getAdminStats(): object
    {
        // FIX-S32R2-3 (Section 32): cache() در اپِ بوت‌شده CacheManager است که
        // remember() را «ثانیه» می‌گیرد، اما fallback آن (Core\Cache) TTL سوم را
        // «دقیقه» تفسیر می‌کرد ⇒ آمار ادمین تا ۵ ساعت کهنه می‌شد. الگوی get +
        // setSeconds روی هر دو نوع بازگشتیِ cache() ثانیه‌محور است (Core\Cache و
        // CacheManager هر دو setSeconds با قرارداد exact-seconds دارند — FIX-8a).
        $cached = cache()->get('user_admin_stats');
        if (is_object($cached)) {
            return $cached;
        }
        if (is_array($cached)) {
            // مسیر فایل-کش json_decode(true) ⇒ stdClass به آرایه associ برمی‌گردد
            return (object) $cached;
        }
        $stats = (object) $this->model->getAdminStats();
        try {
            cache()->setSeconds('user_admin_stats', $stats, 300);
        } catch (\Throwable) {
            // best-effort — شکست کش نباید آمار را خراب کند
        }
        return $stats;
    }

    public function getWarningCount(int $userId): int
    {
        $user = $this->findById($userId);
        return $user ? (int)($user->warning_count ?? 0) : 0;
    }

    /**
     * FIX-CY3-A8 (یافتهٔ ۸ بچ CY3): موجودی واقعی کیف پول کاربر از جدول wallets —
     * ویوی ویرایش کاربرِ ادمین قبلاً users.wallet_balance را می‌خواند که چنین
     * ستونی در users ندارد (نمایش ۰ جعلی)؛ منبع حقیقت موجودی، سرویس کیف است.
     * @return array{irt: string, usdt: string}
     */
    public function getWalletBalances(int $userId): array
    {
        try {
            $row = $this->model->getDb()->fetch(
                'SELECT balance_irt, balance_usdt FROM wallets WHERE user_id = ? LIMIT 1',
                [$userId]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('user.wallet_balances_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            $row = null;
        }
        return [
            'irt'  => str_value($row->balance_irt ?? '0'),
            'usdt' => str_value($row->balance_usdt ?? '0'),
        ];
    }

    // FIX-R36-W3 (F-A13-04): خروجی query() همیشه PDOStatement است و (bool)stmt
    // حتی برای کاربر ناموجود true برمی‌گرداند — موفقیت دروغ گزارش می‌شد. حالا با
    // execute() (هم‌الگوی updateReferredBy/banUser در همین فایل) تعداد ردیف‌های
    // واقعاً تغییرکرده ملاک است؛ 0 ردیف = false + لاگ هشدار.
    public function incrementWarningCount(int $userId): bool
    {
        $affected = $this->model->getDb()->execute(
            "UPDATE users SET warning_count = warning_count + 1 WHERE id = ?",
            [$userId]
        );
        if ($affected >= 1) {
            return true;
        }
        $this->logger->warning('user.warning_increment_rejected', ['user_id' => $userId]);
        return false;
    }

    public function decrementWarningCount(int $userId): bool
    {
        // FIX-R36-W3 (F-A13-04): warning_count ستون UNSIGNED است؛ «GREATEST(0,
        // warning_count - 1)» روی صفر در strict mode خطای 1690 می‌پراند (ارزیابی
        // پیش از GREATEST). IF() فقط شاخهٔ انتخابی را ارزیابی می‌کند → امن روی صفر.
        $affected = $this->model->getDb()->execute(
            "UPDATE users SET warning_count = IF(warning_count > 0, warning_count - 1, warning_count) WHERE id = ?",
            [$userId]
        );
        if ($affected >= 1) {
            return true;
        }
        // 0 = کاربر ناموجود یا warning_count از قبل صفر (هیچ کاهشی رخ نداده) — صادقانه false
        $this->logger->warning('user.warning_decrement_rejected', ['user_id' => $userId]);
        return false;
    }

    public function getFraudScore(int $userId): int
    {
        $user = $this->findById($userId);
        return $user ? (int)($user->fraud_score ?? 0) : 0;
    }

    /**
     * 🛡️ X364 (راند ۹۲): تنها نویسندهٔ زندهٔ users.fraud_score (شکست‌های 2FA)
     * از UPDATE مستقیم users به «مسیر سیستمی لجر» منتقل شد: هر تلاشِ ناموفقِ
     * 2FA یک رویداد append-only (reason=two_factor_failure، cause=2fa) می‌سازد؛
     * پروجکشن user_scores و ستون users.fraud_score به‌صورت async از outbox
     * (ScoreProjectionListener / scores:rebuild) همگام می‌شوند.
     * بدون کلید ایدمپوتنسی → معناشناسی قبلیِ «هر تلاش، افزایش» حفظ شده است.
     * فراخوان‌ها (TwoFactorController :234/:284) دست‌نخورده‌اند؛ امضا هم‌قبل است.
     */
    public function incrementFraudScore(int $userId, int $amount = 5): bool
    {
        $svc = $this->scoreCommandService ?? app(\App\Services\Score\ScoreCommandService::class);
        return $svc->applySystemDelta(
            'user',
            $userId,
            'fraud',
            (float)$amount,
            'two_factor_failure',
            ['cause' => '2fa'],
            null // بدون ایدمپوتنسی — هر تلاش یک رویداد مستقل
        );
    }

    /**
     * 🛡️ X376 (راند ۹۸): منبع سیگنال انسانی برای موتور ضد-فارمینگ — «حکم ادمین».
     *
     * حلقهٔ گم‌شدهٔ fraud_reports: جریان کاربر→ادمین کامل بود (X372) ولی موتور
     * مصرف‌کننده نداشت؛ تأیید گزارش فقط مُهر وضعیت بود. اکنون تأییدِ گزارشِ تخلف
     * (گذار pending→reviewed) یک رویداد لجر (append-only) با reason=
     * fraud_report_confirmed برای کاربرِ گزارش‌شده می‌سازد — آینهٔ الگوی راند ۹۲
     * (incrementFraudScore): مسیر سیستمی applySystemDelta، بدون UPDATE مستقیم
     * users؛ پروجکشن user_scores + users.fraud_score از outbox/-rebuild همگام می‌شوند.
     *
     * ─── تصمیم‌های مستند ───
     *  - دلتا = وزن دلیل‌محور (X381، راند ۱۰۱ — FraudReport::weightFor):
     *    farming=۲۵، impersonation=۲۰، fake_promises=۱۵، spam_link/other=۱۰.
     *    وزن موروثیِ ثابتِ ۱۰ (راند ۹۸) صرفاً برای spam_link حفظ شده تا
     *    رفتار قدیمی پراب/تست عوض نشود. حکم ادمین برخلاف سیگنال‌های
     *    خودکار در پنجرهٔ ۲۴ساعتهٔ RiskDecisionService مستثناست
     *    (reason فقط برای session_anomaly/account_takeover/ip_quality پنجره‌ای
     *    است) → ماندگار می‌ماند تا واپاشی ساعتی idle یا ریست ادمین — عمدی است
     *    (آداپتاسیون انسانی باید ماندگارتر از نویز خودکار باشد).
     *  - گزارش‌دهنده هیچ دلتایی نمی‌گیرد (جلوگیری از بازی‌دادن گزارش؛ مسیر
     *    جبران پس از dismiss وجود ندارد — تصمیم مستند).
     *  - idempotency کلید fraud_report_confirmed:{reportId} + گارد SQL
     *    (transition فقط از pending) = دوبل‌محافظ.
     *
     * @param string $reasonKey کلید کنترل‌شدهٔ دلیل (FraudReport::REASONS) — وزن دلتا + فرانزنی
     */
    public function confirmFraudReportScore(int $reportedUserId, int $reportId, int $adminId, string $reasonKey): bool
    {
        $svc = $this->scoreCommandService ?? app(\App\Services\Score\ScoreCommandService::class);
        return $svc->applySystemDelta(
            'user',
            $reportedUserId,
            'fraud',
            \App\Models\FraudReport::weightFor($reasonKey), // X381: وزن دلیل‌محور
            'fraud_report_confirmed',
            [
                'report_id'  => $reportId,
                'admin_id'   => $adminId,
                'reason_key' => $reasonKey,
            ],
            'fraud_report_confirmed:' . $reportId
        );
    }

    public function getKycStatus(int $userId): string
    {
        $user = $this->findById($userId);
        return $user ? (string)($user->kyc_status ?? 'unverified') : 'unverified';
    }


    private function parseTimestamp(string $expression): int
    {
        $timestamp = strtotime($expression);
        if ($timestamp === false) {
            throw new \RuntimeException('Unable to calculate user verification expiry.');
        }
        return $timestamp;
    }
}
