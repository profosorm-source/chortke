<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use Core\Cache;
use App\Validators\Requests\UpdateProfileRequest;

use App\Contracts\LoggerInterface;
/**
 * ProfileService
 *
 * مدیریت پروفایل و تنظیمات کاربر.
 */
class ProfileService
{
    // FIX-R36-W3 (F-A13-05): این سرویس و UserSettingsService هر دو کلید
    // «user_settings:{uid}» را با دو شِمای متفاوت می‌نوشتند (اینجا فقط ردیف‌های
    // صریح؛ آنجا DEFAULT_SETTINGS ادغام‌شده) — هر سرویسی که دیرتر بنویسد قرارداد
    // دیگری را می‌شکند (phantom keys / نقشهٔ تخت به‌جای گروه). پیشوند مستقل شد؛
    // باطل‌سازی هر دو کلید در CacheInvalidationService::invalidateUser.
    private const SETTINGS_CACHE_PREFIX = 'profile_settings:';

    private \Core\TransactionWrapper $transactionWrapper;
    private \App\Contracts\LoggerInterface $logger;
    private User $model;
    private ?\App\Services\Cache\CacheInvalidationService $cacheInvalidation;
    private ?\Core\Cache $cache = null;
    private ?\App\Contracts\OutboxServiceInterface $outbox;
    public function __construct(
        \Core\TransactionWrapper $transactionWrapper,
        \App\Contracts\LoggerInterface $logger,
        User $model,
        ?\App\Services\Cache\CacheInvalidationService $cacheInvalidation = null,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {        $this->transactionWrapper = $transactionWrapper;
        $this->logger = $logger;
        $this->model = $model;
        $this->cacheInvalidation = $cacheInvalidation;
        $this->outbox = $outbox;

        
    }
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?object
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) return $data;
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }


    private function getTransactionWrapper(): \Core\TransactionWrapper
    {
        return $this->transactionWrapper;
    }

    public function getProfile(int $userId): ?object
    {
        $u = $this->toObject($this->model->find($userId));
        if (!$u) { return null; }
        return $u;
    }

    private function maskPII(string $field, string|null $value): string
    {
        if (empty($value)) return '';
        $value = (string)$value;
        if ($field === 'national_id' && strlen((string)$value) === 10) {
            return substr($value, 0, 2) . '******' . substr($value, -2);
        }
        if ($field === 'mobile' && strlen((string)$value) === 11) {
            return substr($value, 0, 4) . '***' . substr($value, -2);
        }
        if ($field === 'address') {
            return '[REDACTED]';
        }
        if ($field === 'email') {
            if (strpos($value, '@') !== false) {
                [$u, $domain] = explode('@', $value);
                return substr($u, 0, min(2, strlen((string)$u))) . '***@' . $domain;
            }
            return '[REDACTED]';
        }
        if (in_array($field, ['national_id', 'mobile', 'address', 'email'])) {
            return '[REDACTED]';
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public function updateProfile(int $userId, array $data): bool
    {
        // 🔒 FIX-M8-01 (راند ۱۶ — گزارش ماژول ۸): bio منبع حقیقت واحدش ستونِ
        // users.bio است (مثل مدل User::$fillable و AccountDeletionService که
        // bio را NULL می‌کند) — کامنت قدیمیِ «bio در user_settings است» نادرست
        // بود و allowlist آن را می‌انداخت؛ نتیجه: POST موفقِ ظاهری، ذخیره‌نشده.
        $allowedFields = ['full_name', 'avatar', 'website', 'location', 'mobile', 'national_id', 'birth_date', 'gender', 'address', 'bio'];
        $updateData = array_intersect_key($data, array_flip($allowedFields));

        if (empty($updateData)) return false;

        // FIX-R36-W3 (F-A13-10): گارد سختِ نویسنده (choke point همهٔ مسیرهای آواتار):
        // فقط فایل/مسیرِ تولید UploadService (بدون scheme و مسیربرشی) یا URL با
        // scheme مجاز http/https نوشته می‌شود؛ مقدار نامعتبر = رد کامل بروزرسانی.
        if (isset($updateData['avatar']) && is_string($updateData['avatar']) && trim($updateData['avatar']) !== '') {
            $avatarCandidate = trim((string)$updateData['avatar']);
            $avatarScheme = strtolower(str_value(parse_url($avatarCandidate, PHP_URL_SCHEME)));
            $isSafeInternalPath = $avatarScheme === ''
                && preg_match('/^[A-Za-z0-9._\-]+$/', basename($avatarCandidate)) === 1
                && !str_contains($avatarCandidate, '..')
                && !str_starts_with($avatarCandidate, '/');
            if (!in_array($avatarScheme, ['http', 'https'], true) && !$isSafeInternalPath) {
                $this->logger->warning('user.profile.avatar_rejected', [
                    'user_id' => $userId,
                    'reason'  => 'scheme_or_path_validation_failed',
                ]);
                return false;
            }
        }

        // FIX (Round-18 P1): mobile / national_id are security-relevant contacts
        // (mobile = 2FA/SMS contact + login identifier). A CHANGED value must be
        // re-verified with the current password — the re-verification credential
        // travels in the payload as `current_password` and is verified with the
        // exact helper used by the password-change flow (verify_password).
        $rawPassword = $data['current_password'] ?? null;
        $currentPassword = is_string($rawPassword) ? $rawPassword : '';

        try {
            return $this->getTransactionWrapper()->runWithRetry(function() use ($userId, $updateData, $currentPassword) {
                // Lock user row (CRIT-01)
                $current = $this->model->getDb()->fetch(
                    "SELECT id, mobile, national_id, password FROM users WHERE id = ? FOR UPDATE",
                    [$userId]
                );
    
                if (!$current) {
                    return false;
                }
    
                // Check uniqueness under FOR UPDATE lock
                if (isset($updateData['mobile'])) {
                    $exists = $this->model->getDb()->fetch(
                        "SELECT id FROM users WHERE mobile = ? AND id != ? FOR UPDATE",
                        [$updateData['mobile'], $userId]
                    );
                    if ($exists) {
                        throw new \RuntimeException('شماره موبایل قبلاً ثبت شده است');
                    }
                }
                if (isset($updateData['national_id'])) {
                    $exists = $this->model->getDb()->fetch(
                        "SELECT id FROM users WHERE national_id = ? AND id != ? FOR UPDATE",
                        [$updateData['national_id'], $userId]
                    );
                    if ($exists) {
                        throw new \RuntimeException('کد ملی قبلاً ثبت شده است');
                    }
                }

                // FIX (Round-18 P1): password re-confirmation for a CHANGED security
                // contact — missing/mismatch throws this file's existing
                // validation exception idiom (RuntimeException).
                $mobileChanged = array_key_exists('mobile', $updateData)
                    && str_value($updateData['mobile']) !== str_value($current->mobile ?? '');
                $nationalIdChanged = array_key_exists('national_id', $updateData)
                    && str_value($updateData['national_id']) !== str_value($current->national_id ?? '');
                if ($mobileChanged || $nationalIdChanged) {
                    $passwordHash = $current->password ?? null;
                    if (
                        $currentPassword === ''
                        || !is_string($passwordHash)
                        || $passwordHash === ''
                        || !verify_password($currentPassword, $passwordHash)
                    ) {
                        throw new \RuntimeException('برای تغییر شماره موبایل یا کد ملی، تأیید رمز عبور فعلی الزامی است');
                    }
                }
    
                $updateData['updated_at'] = date('Y-m-d H:i:s');
                $success = $this->model->update($userId, $updateData);
                
                if ($success) {
                    if ($this->cacheInvalidation) {
                        $this->cacheInvalidation->invalidateUser($userId);
                    }
    
                    $maskedData = [];
                    foreach ((array)$updateData as $k => $v) {
                        $maskedData[$k] = $this->maskPII($k, $v === null ? null : str_value($v));
                    }
    
                    $this->logger->info('user.profile.updated', [
                        'user_id' => $userId,
                        'fields' => array_keys($updateData),
                        'values_masked' => $maskedData
                    ]);

                    // FIX (Round-18 P1): outbox notice to the account owner about the
                    // security-contact change (mirrors the OutboxService::record
                    // 'notification.requested' pattern used across services). Recorded
                    // inside the transaction so it commits — and rolls back on retry —
                    // atomically with the change.
                    if ($mobileChanged || $nationalIdChanged) {
                        try {
                            $maskedOld = [];
                            if ($mobileChanged) {
                                $maskedOld['mobile'] = $this->maskPII('mobile', $current->mobile ?? null);
                            }
                            if ($nationalIdChanged) {
                                $maskedOld['national_id'] = $this->maskPII('national_id', $current->national_id ?? null);
                            }
                            $this->outbox?->record('notification', $userId, 'notification.requested', [
                                'user_id' => $userId,
                                'type' => 'system',
                                'title' => 'تغییر اطلاعات امنیتی حساب',
                                'message' => 'اطلاعات تماس حساب شما تغییر کرد ('
                                    . implode('، ', array_map(fn(string $f): string => $f . ': ' . str_value($maskedOld[$f]), array_keys($maskedOld)))
                                    . '). اگر این تغییر توسط شما انجام نشده است، فوراً با پشتیبانی تماس بگیرید و رمز عبور خود را تغییر دهید.',
                            ]);
                        } catch (\Throwable $noticeError) {
                            $this->logger->warning('user.profile.security_notice_failed', [
                                'user_id' => $userId,
                                'error' => $noticeError->getMessage(),
                            ]);
                        }
                    }

                    return true;
                }
    
                return false;
            });
        } catch (\RuntimeException $e) {
            // FIX-R36-W2-F1 (F-A16-01): RuntimeException در این سرویس قرارداد «خطای
            // اعتبارسنجی» است (رمز فعلی برای تغییر موبایل/کدملی، تکراری بودنِ شماره…).
            // قبلاً مثل هر Throwable دیگری بلعیده و false برمی‌گشت؛ نتیجه: کاربر فقط
            // پیام عمومی «خطا در بروزرسانی…» می‌دید و علت واقعی نامعلوم می‌ماند.
            // اکنون عیناً پرتاب می‌شود تا لایهٔ وب بتواند پیام دقیق را نمایش دهد؛
            // مسیرهای آواتار (تنها caller مستقیم دیگر) هرگز mobile/national_id
            // را پاس نمی‌دهند و به این شاخه نمی‌رسند.
            $this->logger->warning('user.profile.update_rejected', ['user_id' => $userId, 'reason' => $e->getMessage()]);
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('user.profile.update_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /** @return array<string, mixed> */
    public function getSettings(int $userId): array
    {
        $cacheKey = self::SETTINGS_CACHE_PREFIX . $userId;
        if ($this->cache) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                if (!is_array($cached)) throw new \UnexpectedValueException('Profile settings cache must contain an array.');
                return $cached;
            }
        }

        $rawSettings = $this->model->getUserSettings($userId);
        $settings = [];
        foreach ($rawSettings as $row) {
            $key = is_string($row->setting_key ?? null) ? $row->setting_key : '';
            $val = $row->setting_value ?? null;
            if ($key === '') {
                continue;
            }
            $settings[$key] = is_string($val) ? $this->castValue($val) : $val;
        }

        if ($this->cache) {
            $this->cache->setSeconds($cacheKey, $settings, 3600);
        }

        return $settings;
    }



    /**
     * اعتبارسنجی بروزرسانی اطلاعات پروفایل
     */
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validateProfileUpdate(array $data, int $userId): array
    {
        $errors = [];

        // Full Name validation
        $fullName = $data['full_name'] ?? '';
        if ($fullName !== '') {
            $fullName = trim(str_value($fullName));
            if (mb_strlen((string)$fullName) < 3) {
                $errors['full_name'] = 'نام کامل باید حداقل 3 کاراکتر باشد';
            }
            if (mb_strlen((string)$fullName) > 255) {
                $errors['full_name'] = 'نام کامل بیش از حد طولانی است';
            }
        }

        // Mobile validation
        if (isset($data['mobile']) && $data['mobile'] !== '') {
            $mobile = trim(str_value($data['mobile']));

            $validPrefixes = [
                '0910', '0911', '0912', '0913', '0914', '0915', '0916', '0917', '0918', '0919',  // Hamrah-e-aval
                '0901', '0902', '0903',  // Irancell
                '0930', '0933', '0935', '0936', '0937', '0938', '0939',  // Irancell
                '0920', '0921',  // Rightel
                '0932',  // TeleKish
            ];

            $prefix = substr($mobile, 0, 4);
            if (!preg_match('/^09[0-9]{9}$/', $mobile)) {
                $errors['mobile'] = 'شماره موبایل نامعتبر است (باید با 09 شروع شود)';
            } elseif (!in_array($prefix, $validPrefixes)) {
                $errors['mobile'] = 'پیش‌شماره موبایل نامعتبر است';
            } elseif (preg_match('/^09(\d)\1{8}$/', $mobile)) {  // e.g., 09111111111
                $errors['mobile'] = 'شماره موبایل معتبر نیست';
            } else {
                // Check mobile uniqueness
                $existing = $this->toObject($this->toObject($this->model->where('mobile', '=', $mobile)->where('id', '!=', $userId)->first()));
                if ($existing && isset($existing->id)) {
                    $errors['mobile'] = 'این شماره موبایل قبلاً ثبت شده است';
                }
            }
        }

        // National ID validation
        if (isset($data['national_id']) && $data['national_id'] !== '') {
            $nationalId = trim(str_value($data['national_id']));

            $blacklist = ['0000000000', '1111111111', '2222222222', '3333333333',
                          '4444444444', '5555555555', '6666666666', '7777777777',
                          '8888888888', '9999999999'];

            if (!preg_match('/^[0-9]{10}$/', $nationalId)) {
                $errors['national_id'] = 'کد ملی باید 10 رقم باشد';
            } elseif (in_array($nationalId, $blacklist)) {
                $errors['national_id'] = 'کد ملی نامعتبر';
            } else {
                // Checksum validation
                $check = (int)$nationalId[9];
                $sum = 0;
                for ($i = 0; $i < 9; $i++) {
                    $sum += (int)$nationalId[$i] * (10 - $i);
                }
                $remainder = $sum % 11;
                if (!($remainder < 2 && $check == $remainder) && !($remainder >= 2 && $check == (11 - $remainder))) {
                    $errors['national_id'] = 'کد ملی وارد شده معتبر نیست';
                }
            }
        }

        // Birth date validation
        if (isset($data['birth_date']) && $data['birth_date'] !== '') {
            $date = \DateTime::createFromFormat('Y-m-d', str_value($data['birth_date']));
            if (!$date || $date->format('Y-m-d') !== $data['birth_date']) {
                $errors['birth_date'] = 'تاریخ تولد نامعتبر است (فرمت صحیح: YYYY-MM-DD)';
            } else {
                // Check if birth date is in the future
                if ($date->getTimestamp() > time()) {
                    $errors['birth_date'] = 'تاریخ تولد نمی‌تواند در آینده باشد';
                }
                // Check if user is at least 13 years old
                $today = new \DateTime();
                $age = $today->diff($date)->y;
                if ($age < 13) {
                    $errors['birth_date'] = 'شما باید حداقل 13 سال داشته باشید';
                }
            }
        }

        // Gender validation
        if (isset($data['gender']) && $data['gender'] !== '') {
            if (!in_array($data['gender'], ['male', 'female', 'other'])) {
                $errors['gender'] = 'جنسیت نامعتبر است';
            }
        }

        // Address validation
        if (isset($data['address']) && $data['address'] !== '') {
            $address = trim(str_value($data['address']));
            if (mb_strlen($address) > 500) {
                $errors['address'] = 'آدرس بیش از حد طولانی است';
            }
        }

        // Bio validation
        if (isset($data['bio']) && $data['bio'] !== '') {
            $bio = trim(str_value($data['bio']));
            if (mb_strlen($bio) > 500) {
                $errors['bio'] = 'بیوگرافی بیش از حد طولانی است';
            }
        }

        // Website validation
        // FIX (Round-18 P3): scheme allowlist http/https (mirrors sanitize_url in
        // helpers/security.php) — FILTER_VALIDATE_URL alone still accepts other schemes.
        if (isset($data['website']) && $data['website'] !== '') {
            $website = trim(str_value($data['website']));
            $websiteScheme = strtolower(str_value(parse_url($website, PHP_URL_SCHEME)));
            if (!filter_var($website, FILTER_VALIDATE_URL) || !in_array($websiteScheme, ['http', 'https'], true)) {
                $errors['website'] = 'آدرس وب‌سایت نامعتبر است (فقط http/https مجاز است)';
            }
        }

        // FIX-R36-W3 (F-A13-10): آواتار هم قرارداد هم‌تایِ website دارد — مقدار
        // باید یا URL با scheme مجاز (http/https) باشد یا مسیر/فایلِ تولیدِ
        // UploadService (بدون scheme، بدون مسیربرشی). قبلاً هر رشتهٔ خامی (مثل
        // javascript:… یا data:…) بدون هیچ اعتبارسنجی نوشته می‌شد.
        if (isset($data['avatar']) && is_string($data['avatar']) && trim($data['avatar']) !== '') {
            $avatar = trim($data['avatar']);
            $avatarScheme = strtolower(str_value(parse_url($avatar, PHP_URL_SCHEME)));
            $isSafeInternalPath = $avatarScheme === ''
                && preg_match('/^[A-Za-z0-9._\-]+$/', basename($avatar)) === 1
                && !str_contains($avatar, '..')
                && !str_starts_with($avatar, '/');
            if (!in_array($avatarScheme, ['http', 'https'], true) && !$isSafeInternalPath) {
                $errors['avatar'] = 'آدرس تصویر پروفایل نامعتبر است (فقط فایل آپلودی یا لینک http/https مجاز است)';
            }
        }

        return $errors;
    }

    /**
     * بروزرسانی پروفایل به همراه اعتبارسنجی و ذخیره‌سازی
     */
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateProfileWithValidation(int $userId, array $data): array
    {
        $request = new UpdateProfileRequest($data);
        if (!$request->validate()) {
            return ['success' => false, 'errors' => $request->errors()];
        }

        $data = $request->validated();

        // Validate business rules and unique cases
        $errors = $this->validateProfileUpdate($data, $userId);
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        // Sanitize
        $sanitized = [];
        // 🔒 FIX-M8-01 (راند ۱۶): bio به allowlist ذخیره‌سازی برگشت — ستونِ واقعی
        // users.bio (همان منبع حقیقت مسیر خواندن پروفایل و پاک‌سازی حذف حساب).
        $allowedFields = ['full_name', 'avatar', 'website', 'location', 'mobile', 'national_id', 'birth_date', 'gender', 'address', 'bio'];

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $value = $data[$field];
                if (is_string($value)) {
                    $value = trim((string)$value);
                    // Optional profile fields should not be written as empty strings
                    // into typed DB columns such as DATE; keep the current DB value instead.
                    if ($value === '' && in_array($field, ['mobile', 'national_id', 'birth_date', 'gender', 'address', 'website', 'location'], true)) {
                        continue;
                    }
                    // Sanitize HTML-prone fields
                    if (in_array($field, ['bio', 'address', 'website', 'full_name'])) {
                        $value = trim(strip_tags($value));
                    }
                    // X52 FIX: full_name is a required identity field — if sanitization
                    // stripped it down to nothing (e.g. tag-only payload like
                    // "<img src=x onerror=...>"), fail validation instead of silently
                    // wiping the user's name in the DB.
                    if ($field === 'full_name' && $value === '') {
                        return ['success' => false, 'errors' => ['full_name' => 'نام و نام خانوادگی وارد شده معتبر نیست.']];
                    }
                }
                $sanitized[$field] = $value;
            }
        }

        // FIX (Round-18 P1): forward the re-verification credential — the DB layer
        // requires the current password when mobile/national_id actually change.
        // It is not part of $allowedFields, so it never reaches the users table.
        if (isset($data['current_password']) && is_string($data['current_password'])) {
            $sanitized['current_password'] = $data['current_password'];
        }

        // Update
        // FIX-R36-W2-F1 (F-A16-01): خطای قراردادی RuntimeException (تأیید رمز برای
        // تغییر موبایل/کدملی، یکتایی شماره/کدملی) به‌جای پیام عمومی، عیناً به کاربر
        // برمی‌گردد؛ بقیهٔ Throwableها مثل قبل false → پیام عمومی.
        try {
            if ($this->updateProfile($userId, $sanitized)) {
                return ['success' => true, 'message' => 'پروفایل با موفقیت بروزرسانی شد'];
            }
        } catch (\RuntimeException $e) {
            return ['success' => false, 'errors' => ['general' => $e->getMessage()]];
        }

        return ['success' => false, 'errors' => ['general' => 'خطا در بروزرسانی اطلاعات پروفایل']];
    }

    private function castValue(string $value): mixed
    {
        $normalized = strtolower(trim((string)$value));
        if ($normalized === '1' || $normalized === 'true' || $normalized === 'yes' || $normalized === 'on') {
            return true;
        }
        if ($normalized === '0' || $normalized === 'false' || $normalized === 'no' || $normalized === 'off') {
            return false;
        }
        if (is_numeric($value)) return strpos($value, '.') !== false ? (float)$value : (int)$value;
        return $value;
    }


    /**
     * واکشی حساب‌های متصل شبکه‌های اجتماعی کاربر
     */
    /** @return list<array<string, mixed>> */
    public function getUserSocialAccounts(int $userId): array
    {
        $sql = "SELECT * FROM user_social_accounts WHERE user_id = ? AND deleted_at IS NULL ORDER BY created_at DESC";
        return $this->model->getDb()->query($sql, [$userId])->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * ثبت حساب شبکه اجتماعی جدید برای کاربر
     */
    /** @return array<string, mixed> */
    public function addSocialAccount(int $userId, string $platform, string $username, string $accessToken = ''): array
    {
        try {
            return $this->getTransactionWrapper()->runWithRetry(function() use ($userId, $platform, $username, $accessToken) {
                $existsSql = "SELECT COUNT(*) FROM user_social_accounts WHERE platform = ? AND username = ? AND deleted_at IS NULL";
                $count = (int)$this->model->getDb()->fetchColumn($existsSql, [$platform, $username]);
                if ($count > 0) {
                    return ['success' => false, 'message' => 'این حساب کاربری قبلاً ثبت شده است'];
                }
    
                $sql = "INSERT INTO user_social_accounts (user_id, platform, username, profile_url, follower_count, following_count, post_count, engagement_rate, account_age_months, status, created_at, updated_at) 
                        VALUES (?, ?, ?, ?, 0, 0, 0, 0.0, 0, 'pending', NOW(), NOW())";
                
                // FIX راند ۷۵: URL جعلی «https://{platform}.com/{username}» نسازیم؛
                // ستون profile_url nullable است و URL ساختگی دادهٔ دروغ در DB بود.
                $profileUrl = is_string($accessToken) && filter_var(trim($accessToken), FILTER_VALIDATE_URL)
                    ? trim($accessToken) : null;
                $this->model->getDb()->query($sql, [$userId, $platform, $username, $profileUrl]);
    
                $accountId = (int)$this->model->getDb()->lastInsertId();
    
                return ['success' => true, 'id' => $accountId, 'message' => 'حساب با موفقیت ثبت شد'];
            });
        } catch (\Throwable $e) {
            $this->logger->error('user.social_account.add_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در ثبت حساب شبکه‌های اجتماعی'];
        }
    }
}
