<?php
declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use App\Models\UserSetting;
use Core\Database;
use Core\Cache;

use App\Contracts\LoggerInterface;

/**
 * UserSettingsService — مدیریت تنظیمات پیشرفته کاربر
 */
class UserSettingsService
{


    private User $userModel;
    private \Core\Cache $cache;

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

    // ─── Cache ───────────────────────────────────────────────────────────────
    private const CACHE_PREFIX = 'user_settings:';
    /**
     * FIX-8a: واحد TTL کش صریح شد. قبلاً CACHE_TTL = 3600 با $this->cache->set()
     * (Core\Cache::set دقیقه می‌گیرد!) به ۳۶۰۰ دقیقه = ۶۰ ساعت کش کهنه می‌رسید.
     * قصد: ۱ ساعت = ۳۶۰۰ ثانیه؛ نوشتن با putSeconds (ثانیهٔ دقیق — FIX-8a در Core\Cache).
     */
    private const CACHE_TTL_SECONDS = 3600; // 1 ساعت

    // لیست کلیدهای حساس که نباید در لاگ‌ها دیده شوند
    private const SENSITIVE_KEYS = [
        'phone', 'mobile', 'address', 'national_id', 'card_number',
        'password', 'secret', '2fa_secret', 'backup_codes',
        'email', 'full_name', 'birth_date', 'sheba', 'iban',
        'passport_number', 'ssn', 'tax_id'
    ];

    // ─── تنظیمات پیش‌فرض ─────────────────────────────────────────────────────
    private const DEFAULT_SETTINGS = [
        // عمومی
        'language' => 'fa',
        'timezone' => 'Asia/Tehran',
        'theme' => 'light',
        'date_format' => 'jalali',
        'currency' => 'IRT',

        // حریم خصوصی
        'profile_visibility' => 'public', // public, friends, private
        'show_online_status' => true,
        'show_activity' => true,
        'allow_messages' => true,
        'allow_friend_requests' => true,

        // FIX-X83b (دو-منبع-حقیقت): کلیدهای اعلان‌های مرده («email_notifications/
        // push_notifications/sms_notifications/marketing_emails») حذف شدند — هیچ
        // مسیر/فرم/ویویی آن‌ها را نمی‌نوشت و ترجیحات واقعی اعلان‌ها از
        // NotificationController با کلیدهای granular (*_enabled) در جدول
        // notification_preferences_v2 مدیریت می‌شود. (الگوی X83 — صفر ردیف DB)

        // امنیتی
        'session_timeout' => 30, // دقیقه
        'login_alerts' => true,
        'suspicious_activity_alerts' => true,

        // عملکرد
        'items_per_page' => 20,
        'auto_refresh' => true,
        'compact_view' => false,
    ];

    private \Core\RateLimiter $rateLimiter;
    private ?\App\Services\Cache\CacheInvalidationService $cacheInvalidation;
    private AccountDeletionService $accountDeletionService;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        User $userModel,
        \Core\RateLimiter $rateLimiter,
        AccountDeletionService $accountDeletionService,
        ?\App\Services\Cache\CacheInvalidationService $cacheInvalidation = null
    ) {        $this->db = $db;
        $this->logger = $logger;
        $this->cache = \Core\Cache::getInstance();


        $this->userModel = $userModel;
        $this->rateLimiter = $rateLimiter;
        $this->accountDeletionService = $accountDeletionService;
        $this->cacheInvalidation = $cacheInvalidation;
    }

    /**
     * دریافت تمام تنظیمات کاربر
     */
    /** Backward-compatible API wrapper used by Api\UserController. */
    /** @return array<string, mixed> */
    public function getSettings(int $userId, string $group = 'general'): array
    {
        $settings = $this->getAll($userId);
        $groupSettings = $settings[$group] ?? null;
        return is_array($groupSettings) ? $groupSettings : $settings;
    }

    /** @return array<string, mixed> */
    public function getAll(int $userId): array
    {
        $cacheKey = self::CACHE_PREFIX . $userId;

        $settings = $this->cache->get($cacheKey);
        if ($settings !== null) {
            if (!is_array($settings)) throw new \UnexpectedValueException('User settings cache must contain an array.');
            return $settings;
        }

        $settings = self::DEFAULT_SETTINGS;
        $dbOk = true;

        try {
            $userSettingsStatement = $this->db->query(
                "SELECT setting_key, setting_value FROM user_settings WHERE user_id = ?",
                [$userId]
            );
            $userSettings = $userSettingsStatement->fetchAll(\PDO::FETCH_ASSOC);

            foreach ($userSettings as $setting) {
                $key = (string)($setting['setting_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $settings[$key] = $this->deserializeValue($setting['setting_value'] ?? null);
            }
        } catch (\Throwable $e) {
            // 🔒 FIX-M8-DBERR (راند ۱۶): شکست DB دیگر «تنظیمات پیش‌فرض» را با TTL
            // کامل مهر نمی‌کند — قبلاً catch فقط لاگ می‌کرد و مسیر مشترک پایین،
            // پیش‌فرض‌ها را یک ساعت کش می‌کرد؛ پس از بهبود DB همهٔ کاربرِ آسیب‌دیده
            // تا انقضای TTL با ترجیحاتِ غیرواقعی کار می‌کرد (زبان/تمام/آستانه‌های
            // امنیتی مثل session_timeout). اکنون فقط خواندنِ موفق کش می‌شود؛
            // مسیر شکست بدون کش برمی‌گردد (درخواست بعدی دوباره DB را می‌آزماید).
            $dbOk = false;
            $this->logger->error('settings.get_all.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
        }

        // FIX-8a: putSeconds(3600) = دقیقاً ۱ ساعت (قبلاً set(..., 3600) = ۳۶۰۰ دقیقه = ۶۰ ساعت)
        // FIX-M8-DBERR: فقط خواندنِ موفقِ DB کش می‌شود (بخش catch بالا).
        if ($dbOk) {
            $this->cache->putSeconds($cacheKey, $settings, self::CACHE_TTL_SECONDS);
        }
        return $settings;
    }

    /**
     * دریافت یک تنظیم خاص
     */
    public function get(int $userId, string $key, mixed $default = null): mixed
    {
        $settings = $this->getAll($userId);
        return $settings[$key] ?? $default ?? (self::DEFAULT_SETTINGS[$key] ?? null);
    }

    /**
     * 🔒 FIX-M8-07 (راند ۱۶): محدودیت نرخِ نوشتنِ تنظیمات — منبع مشترکِ هر دو
     * entry point. قبلاً فقط set() گارد داشت و setMultiple (مسیر فرم تنظیمات و
     * هر caller غیر-HTTP که از میدل‌ویر عبور نمی‌کند) مستقیم تراکنش می‌زد —
     * دور زدن سقفِ ۲۰/۵۰/۵۰۰ در دقیقه. گارد در خودِ سرویس است، نه لایهٔ HTTP.
     */
    private function enforceWriteRateLimit(int $userId): bool
    {
        $ip = \function_exists('get_client_ip') ? \get_client_ip() : '127.0.0.1';
        $limits = [
            "settings:user:{$userId}" => [20, 60],
            "settings:ip:{$ip}" => [50, 60],
            "settings:global" => [500, 60],
        ];

        foreach ($limits as $limKey => [$max, $window]) {
            if (!$this->rateLimiter->attempt($limKey, $max, $window)) {
                $this->logger->warning('settings.rate_limit_exceeded', ['key' => $limKey, 'user_id' => $userId]);
                return false;
            }
        }
        return true;
    }

    /**
     * تنظیم مقدار یک تنظیم
     */
    public function set(int $userId, string $key, mixed $value): bool
    {
        // ✅ Multi-layer rate limiting — FIX-M8-07: از helper مشترک
        if (!$this->enforceWriteRateLimit($userId)) {
            return false;
        }

        // اعتبارسنجی مقدار
        if (!$this->validateSetting($key, $value)) {
            return false;
        }

        try {
            $serializedValue = $this->serializeValue($value);

            $this->db->query(
                "INSERT INTO user_settings (user_id, setting_key, setting_value, updated_at)
                 VALUES (?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
                [$userId, $key, $serializedValue]
            );

            // پاک کردن cache
            $this->invalidateCache($userId);

            // رداکت کردن مقادیر حساس در لاگ (Issue #25)
            $logValue = in_array($key, self::SENSITIVE_KEYS) ? '***REDACTED***' : $value;

            $this->logger->info('settings.updated', [
                'user_id' => $userId,
                'key' => $key,
                'value' => $logValue
            ]);

            return true;
        } catch (\Throwable $e) {
            $logValue = in_array($key, self::SENSITIVE_KEYS) ? '***REDACTED***' : $value;
            $this->logger->error('settings.set.failed', [
                'user_id' => $userId,
                'key' => $key,
                'value' => $logValue,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * تنظیم چندین تنظیم به صورت دسته‌ای
     */
    /** @param array<string, mixed> $settings */
    public function setMultiple(int $userId, array $settings): bool
    {
        // 🔒 FIX-M8-07 (راند ۱۶): مسیر دسته‌ای دیگر محدودیت نرخِ set() را دور نمی‌زند —
        // هم‌قرارداد با set() (هر فراخوانی = یک واحد مصرف سقف).
        if (!$this->enforceWriteRateLimit($userId)) {
            return false;
        }

        $this->db->beginTransaction();

        try {
            foreach ((array)$settings as $key => $value) {
                if (!$this->validateSetting($key, $value)) {
                    $this->db->rollback();
                    return false;
                }

                $serializedValue = $this->serializeValue($value);

                $this->db->query(
                    "INSERT INTO user_settings (user_id, setting_key, setting_value, updated_at)
                     VALUES (?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
                    [$userId, $key, $serializedValue]
                );
            }

            $this->db->commit();
            $this->invalidateCache($userId);

            $this->logger->info('settings.batch_updated', [
                'user_id' => $userId,
                'count' => count($settings)
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->db->rollback();
            $this->logger->error('settings.batch_update.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * FIX-M11-SF-001 (گزارش دوم ماژول ۱۱): نگارش دسته‌ای با «قرارداد نتیجه» برای
     * مسیر API — تمایز صریح علت شکست (invalid/quota/db/empty) تا کنترلر بتواند
     * پاسخ HTTP درست (422/429/503) بدهد. برخلاف falseِ تختِ set()/setMultiple()،
     * کلاینت دیگر شکستِ زیرساخت را validation نمی‌پندارد. نوشتنِ اتمیک است
     * (یک تراکنش؛ هیچ تغییرِ جزئیِ گزارش‌نشده‌ای باقی نمی‌ماند) و سهمیهٔ نوشتن
     * دقیقاً یک‌بار مصرف می‌شود.
     *
     * @param array<string, mixed> $settings
     * @return array{success: bool, reason: string|null, invalid_keys: list<string>}
     */
    public function writeBatch(int $userId, array $settings): array
    {
        $settings = (array)$settings;

        if ($settings === []) {
            return ['success' => false, 'reason' => 'empty', 'invalid_keys' => []];
        }

        // لایهٔ ۱ — اعتبارسنجی کامل «پیش از» هر نوشتن (بدون مصرف سهمیه)
        $invalid = [];
        foreach ($settings as $key => $value) {
            if (!$this->validateSetting((string)$key, $value)) {
                $invalid[] = (string)$key;
            }
        }
        if ($invalid !== []) {
            return ['success' => false, 'reason' => 'invalid', 'invalid_keys' => $invalid];
        }

        // لایهٔ ۲ — سهمیهٔ نرخ نوشتن (همان قرارداد FIX-M8-07؛ یک واحد به‌ازای کل بچ)
        if (!$this->enforceWriteRateLimit($userId)) {
            return ['success' => false, 'reason' => 'quota', 'invalid_keys' => []];
        }

        // لایهٔ ۳ — نوشتن اتمیک
        $this->db->beginTransaction();
        try {
            foreach ($settings as $key => $value) {
                $this->db->query(
                    "INSERT INTO user_settings (user_id, setting_key, setting_value, updated_at)
                     VALUES (?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
                    [$userId, (string)$key, $this->serializeValue($value)]
                );
            }
            $this->db->commit();
            $this->invalidateCache($userId);

            $this->logger->info('settings.batch_updated', [
                'user_id' => $userId,
                'count' => count($settings),
            ]);

            return ['success' => true, 'reason' => null, 'invalid_keys' => []];
        } catch (\Throwable $e) {
            try {
                $this->db->rollback();
            } catch (\Throwable $ignore) {
                // rollback در نبودِ تراکنشِ فعال معنا ندارد
            }
            $this->logger->error('settings.batch_update.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return ['success' => false, 'reason' => 'db', 'invalid_keys' => []];
        }
    }

    /**
     * بازنشانی تنظیم به مقدار پیش‌فرض
     */
    public function reset(int $userId, string $key): bool
    {
        if (!isset(self::DEFAULT_SETTINGS[$key])) {
            return false;
        }

        try {
            $this->db->query(
                "DELETE FROM user_settings WHERE user_id = ? AND setting_key = ?",
                [$userId, $key]
            );

            $this->invalidateCache($userId);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('settings.reset.failed', [
                'user_id' => $userId,
                'key' => $key,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * بازنشانی تمام تنظیمات به پیش‌فرض
     */
    public function resetAll(int $userId): bool
    {
        try {
            $this->db->query(
                "DELETE FROM user_settings WHERE user_id = ?",
                [$userId]
            );

            $this->invalidateCache($userId);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('settings.reset_all.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * دریافت تنظیمات عمومی (برای نمایش در پروفایل)
     */
    /** @return array<string, mixed> */
    public function getPublicSettings(int $userId): array
    {
        $settings = $this->getAll($userId);

        return [
            'language' => $settings['language'],
            'timezone' => $settings['timezone'],
            'theme' => $settings['theme'],
            'profile_visibility' => $settings['profile_visibility'],
            'show_online_status' => $settings['show_online_status'],
            'show_activity' => $settings['show_activity'],
        ];
    }

    /**
     * پاک کردن cache
     */
    private function invalidateCache(int $userId): void
    {
        if ($this->cacheInvalidation) {
            $this->cacheInvalidation->invalidateUser($userId);
        } else {
            $this->cache->forget(self::CACHE_PREFIX . $userId);
        }
    }

    /**
     * درخواست حذف حساب کاربری
     */
    /** @return array<string, mixed> */
    public function requestAccountDeletion(int $userId, string $password): array
    {
        try {
            $user = $this->toObject($this->userModel->find($userId));
            if (!$user || !isset($user->id) || !verify_user_password($password, $user->password ?? '', (int)($user->id ?? 0))) {
                return ['ok' => false, 'message' => 'رمزعبور نادرست'];
            }

            // Finding #1 & #4 Fix: Delegate to AccountDeletionService to create log entry and sync users table
            $res = $this->accountDeletionService->requestDeletion($userId, 'درخواست از تنظیمات کاربر');
            if ($res['success']) {
                $this->logger->warning('settings.account_deletion_requested', ['user_id' => $userId]);
                return ['ok' => true, 'message' => 'درخواست شما ثبت شد. حساب شما در 7 روز حذف خواهد شد'];
            }

            return ['ok' => false, 'message' => $res['message'] ?? 'خطا در ثبت درخواست حذف حساب'];
        } catch (\Throwable $e) {
            $this->logger->error('settings.account_deletion_request.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return ['ok' => false, 'message' => 'خطا در درخواست حذف حساب'];
        }
    }

    /**
     * لغو درخواست حذف حساب کاربری
     */
    public function cancelAccountDeletion(int $userId): bool
    {
        return $this->accountDeletionService->cancelDeletion($userId);
    }

    /**
     * سریال‌سازی مقدار برای ذخیره در DB
     */
    private function serializeValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_string($value) || is_int($value) || is_float($value)) return (string)$value;
        throw new \InvalidArgumentException('Setting value must be scalar.');
    }

    /**
     * دی‌سریال‌سازی مقدار از DB
     */
    private function deserializeValue(string $value): mixed
    {
        // Boolean
        if ($value === '1' || $value === '0') {
            return $value === '1';
        }

        // Integer
        if (is_numeric($value) && strpos($value, '.') === false) {
            return (int) $value;
        }

        // Float
        if (is_numeric($value)) {
            return (float) $value;
        }

        return $value;
    }

    /**
     * اعتبارسنجی مقدار تنظیم
     */
    private function validateSetting(string $key, mixed $value): bool
    {
        // Whitelist allowed keys
        if (!array_key_exists($key, self::DEFAULT_SETTINGS)) {
            $this->logger->warning('settings.invalid_key', ['key' => $key]);
            return false;
        }

        // Type validation
        $expected = self::DEFAULT_SETTINGS[$key];
        if (is_bool($expected) && !is_bool($value)) {
            return false;
        }
        if (is_int($expected) && !is_int($value)) {
            return false;
        }
        if (is_string($expected) && !is_string($value)) {
            return false;
        }

        $validations = [
            'language' => fn($v) => in_array($v, ['fa', 'en']),
            'timezone' => fn($v) => in_array($v, timezone_identifiers_list()),
            'theme' => fn($v) => in_array($v, ['light', 'dark', 'auto']),
            'date_format' => fn($v) => in_array($v, ['jalali', 'gregorian']),
            // CURRENCY-UNIT-2026-06: واحد رسمی پلتفرم تومان (IRT) است؛ IRR
            // فقط در آداپتر درگاه استفاده می‌شود و نباید به‌عنوان انتخاب
            // کاربر در پروفایل قابل ذخیره باشد.
            'currency' => fn($v) => in_array($v, ['IRT', 'USDT', 'USD']),
            'profile_visibility' => fn($v) => in_array($v, ['public', 'friends', 'private']),
            'session_timeout' => fn($v) => is_int($v) && $v >= 5 && $v <= 1440,
            'items_per_page' => fn($v) => is_int($v) && $v >= 10 && $v <= 100,
        ];

        if (isset($validations[$key])) {
            return $validations[$key]($value);
        }

        return true;
    }
}