<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Models\Setting;
use App\Services\Settings\SecretBox;
use Core\Cache;
use App\Contracts\LoggerInterface;
use Core\Database;

class AppSettings
{
    private Setting $model;
    /** @var array<string, mixed>|null */
    private ?array $runtimeCache = null;

    private const CACHE_KEY = 'system:settings:v2';
    private const CACHE_TTL = 60; // minutes

    /** 🛡️ SETTINGS-CATALOG: پرچم یک‌بارِ مهاجرت گروه‌های قدیمی به تب درست */
    private const CATALOG_GROUPS_FLAG = 'system:settings:catalog_groups_v1';

    private \Core\Cache $cache;
    private \App\Contracts\LoggerInterface $logger;

    /**
     * Centralized toObject (root-cause normalization).
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }

    public function __construct(
        \Core\Cache $cache,
        \App\Contracts\LoggerInterface $logger,
        Setting $model
    ) {        $this->cache = $cache;
        $this->logger = $logger;

                $this->model = $model;
        }

    /**
     * BUGFIX-STAMPEDE-2026-06: Single-flight settings load.
     *
     * The previous implementation suffered from a classic cache-stampede
     * (a.k.a. thundering-herd) problem: when the Redis key expired (every
     * 60 minutes) or after a cache flush, N concurrent FPM workers would
     * all observe a cache miss simultaneously and each issue the SAME
     * `SELECT * FROM system_settings` query against MariaDB. Under realistic
     * load this multiplies DB pressure by the number of concurrent in-flight
     * requests and is a known DoS vector against the settings table.
     *
     * The fix is the standard single-flight / mutex pattern:
     *   1. fast paths: runtime memo → cache → return
     *   2. on miss, acquire a short distributed lock (Redis SETNX)
     *   3. inside the critical section, double-check the cache (someone
     *      may have populated it while we waited)
     *   4. load from DB exactly once, populate cache, release lock
     *   5. if the lock cannot be acquired in $wait seconds, fall back to
     *      a direct DB read so callers never block indefinitely
     */
    /** @return array<string, mixed> */
    public function load(): array
    {
        // ── Fast path 1: per-request memoization (no I/O) ────────────────
        if ($this->runtimeCache !== null) {
            return $this->runtimeCache;
        }

        // ── Fast path 2: distributed cache hit ───────────────────────
        // 🛡️ X371: محتوای کش فرم رمزنگاری‌شدهٔ secretها را دارد — پیش از مهرورزی
        // به مموی پردازه بازگشایی می‌شوند (پاکت‌ها self-describing اند؛ plaintext
        // میراثی بدون پیشوند، بدون تغییر می‌گذرد).
        $cachedData = $this->cache->get(self::CACHE_KEY);
        if (is_array($cachedData)) {
            $this->runtimeCache = $this->revealSecrets($cachedData);
            return $this->runtimeCache;
        }

        // ── Slow path: single-flight under distributed lock ──────────────
        $lockKey  = self::CACHE_KEY . ':load_lock';
        $haveLock = false;
        try {
            // Lock TTL 5s is well above the typical SELECT * FROM system_settings
            // latency (~1-10 ms). Wait up to 2s for an in-flight loader.
            $haveLock = $this->cache->lock($lockKey, 5, 2);
        } catch (\Throwable $e) {
            // lock() may throw in production without Redis. Degrade safely.
            $this->logger->warning('settings.lock_unavailable', ['error' => $e->getMessage()]);
        }

        // Double-check cache after the wait — another worker may have populated it.
        if ($haveLock) {
            $cachedData = $this->cache->get(self::CACHE_KEY);
            if (is_array($cachedData)) {
                $this->safeUnlock($lockKey);
                $this->runtimeCache = $this->revealSecrets($cachedData);
                return $this->runtimeCache;
            }
        }

        try {
            $rawSettings = $this->model->getAll();
            $parsedSettings = [];
            /** @var array<string, mixed> $cacheable — چیزی که به کشِ توزیع‌شده می‌رود */
            $cacheable = [];

            foreach ($rawSettings as $row) {
                $key = (string)($row->key ?? '');
                if ($key === '') continue;
                $type = strtolower(trim((string)($row->type ?? 'string')));

                if ($type === 'secret') {
                    // 🛡️ X371 — کشِ ردیس فقط «فرم رمزنگاری‌شدهٔ» secret را نگه می‌دارد؛
                    // بازگشایی در لحظهٔ مصرف (revealSecrets) انجام می‌شود. مموی
                    // پردازه (runtimeCache) فرم باز را نگه می‌دارد چون فقط برای
                    // همین درخواست است و خوانش‌ها کم‌تعدادند (S2S/بکاپ).
                    $raw = (string)($row->value ?? '');
                    $cacheable[$key] = $raw;
                    $parsedSettings[$key] = $this->castValue($raw, $type);
                } else {
                    $parsedSettings[$key] = $this->castValue($row->value ?? '', (string)($row->type ?? 'string'));
                    $cacheable[$key] = $parsedSettings[$key];
                }
            }

            // Only the lock holder writes — prevents redundant cache writes
            // when many workers raced and all got past the initial miss check.
            if ($haveLock) {
                $this->cache->put(self::CACHE_KEY, $cacheable, self::CACHE_TTL);
            }
            $this->runtimeCache = $parsedSettings;

            return $parsedSettings;

        } catch (\Throwable $e) {
            $this->logger->error('settings.load_failed', ['error' => $e->getMessage()]);
            return [];
        } finally {
            // Release lock regardless of success / failure to avoid deadlocks
            // if the DB read throws.
            if ($haveLock) {
                $this->safeUnlock($lockKey);
            }
        }
    }

    /**
     * Best-effort lock release. Never propagates exceptions so it can be
     * called from a `finally` block on any error path.
     */
    private function safeUnlock(string $lockKey): void
    {
        try {
            $this->cache->unlock($lockKey);
        } catch (\Throwable $e) {
            // Lock will expire on its own (TTL=5s). Log and move on.
            $this->logger->warning('settings.unlock_failed', ['error' => $e->getMessage()]);
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->load();

        if (array_key_exists($key, $all)) {
            return $all[$key];
        }

        // Fallback: if not found in database/cache, read from file config
        return \config($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        if ($this->runtimeCache === null) {
            $this->load();
        }
        $this->runtimeCache[$key] = $value;
    }

    public function getFloat(string $key, float $default = 0.0): float
    {
        $value = $this->get($key, $default);
        return is_numeric($value) ? (float)$value : $default;
    }

    /** @return array<int, \stdClass> */
    public function getByCategory(string $category): array
    {
        $settings = $this->model->getByCategory($category);

        // 🛡️ SETTINGS-CATALOG (X306) — seed عمومی مبتنی بر SettingsCatalog
        // ─────────────────────────────────────────────────────────────────
        // پیش‌تر پنج بلوک if جداگانه (video_ads/xp/captcha/security/images)
        // هرکدام seed دستی خودشان را داشتند و خیلی از کلیدهای واقعاً-
        // خوانده‌شدهٔ کد هیچ رکوردی نداشتند (تب‌های خالی پنل). اکنون یک
        // منطق واحد و کاتالوگ‌محور:
        //   ۱) مهاجرت یک‌بارهٔ گروهِ رکوردهای قدیمی (payment/app/currency/
        //      session و کلیدهای اشتباه-گروه‌شدهٔ video_ads) به تب درست؛
        //   ۲) تکمیل کلیدهای کم‌شدهٔ هر تب در اولین بازدید (INSERT IGNORE
        //      فقط برای کلیدهای غایب — مقدار پیش‌فرض هم‌سان با هاردکد کد،
        //      پس seed شدن رفتار سیستم را عوض نمی‌کند).
        $seeds = SettingsCatalog::seedsFor($category);
        if ($seeds !== null) {
            $this->ensureCatalogGroups();

            if (count($settings) < count($seeds)) {
                $existingKeys = [];
                foreach ($settings as $row) {
                    $existingKeys[(string)($row->key ?? '')] = true;
                }
                $db = \Core\Database::getInstance();
                foreach ($seeds as $item) {
                    if (isset($existingKeys[$item['key']])) {
                        continue;
                    }
                    try {
                        $db->prepare("INSERT IGNORE INTO system_settings (`key`, `value`, `group`, `type`, `description`) VALUES (?, ?, ?, ?, ?)")
                           ->execute([$item['key'], $item['value'], $category, $item['type'], $item['desc']]);
                    } catch (\Throwable $ignore) {}
                }
                $settings = $this->model->getByCategory($category);
            }
        }

        return $settings;
    }

    /**
     * 🛡️ SETTINGS-CATALOG (X306) — FIX-POP: seed سراسری پیش‌فرض‌های کاتالوگ.
     *
     * ریشه‌ای: پیش‌تر کلیدهای غایب کاتالوگ فقط وقتی seed می‌شدند که ادمین «همان تب»
     * را در پنل باز می‌کرد (getByCategory)؛ یعنی تا اولین بازدید، خوانش‌های زمان‌اجرای
     * setting('popup_xp_ticket') و مشابه آن به inline-default برمی‌گشتند (۰ = غیرفعال)
     * و پاداش‌های وعده‌داده‌شدهٔ پاپ‌آپ بی‌اثر می‌ماندند (نقض قانون ۶ — تایید دروغ).
     *
     * این متد همان INSERT IGNORE منبع-یکتا (SettingsCatalog) را برای «همهٔ» تب‌ها
     * اجرا می‌کند — مسیر deploy (migrate.php) و مسیر بازدید ادمین هر دو روی همین
     * منطق همگرا هستند؛ اجرای تکراری بی‌ضرر است (فقط کلیدهای غایب درج می‌شوند و
     * مقدار/نوع/توضیح رکوردهای موجود دست‌نخورده می‌ماند).
     *
     * @return int تعداد کلیدهای «جدیداً» درج‌شده
     */
    public function seedCatalogDefaults(): int
    {
        $inserted = 0;
        try {
            $db = \Core\Database::getInstance();
            foreach (array_keys(SettingsCatalog::categories()) as $category) {
                $seeds = SettingsCatalog::seedsFor((string)$category);
                if ($seeds === null) {
                    continue;
                }
                foreach ($seeds as $item) {
                    try {
                        $stmt = $db->prepare(
                            "INSERT IGNORE INTO system_settings (`key`, `value`, `group`, `type`, `description`) VALUES (?, ?, ?, ?, ?)"
                        );
                        $stmt->execute([
                            (string)$item['key'],
                            (string)$item['value'],
                            (string)$category,
                            (string)$item['type'],
                            (string)$item['desc'],
                        ]);
                        if ($stmt->rowCount() > 0) {
                            $inserted++;
                        }
                    } catch (\Throwable $ignore) {
                        // رکورد موجود/درج ناموفق → مقدار فعلی دست‌نخورده می‌ماند (idempotent)
                    }
                }
            }
            if ($inserted > 0) {
                // کش ۶۰ دقیقه‌ای را باطل کن تا همان درخواستِ بعدی مقادیر تازه را ببیند
                $this->clearCache();
            }
        } catch (\Throwable $e) {
            $this->logger->warning('settings.catalog_seed_failed', ['error' => $e->getMessage()]);
        }
        return $inserted;
    }

    /**
     * 🛡️ SETTINGS-CATALOG — مهاجرت یک‌بارهٔ ستون group رکوردهای موجود
     * به تبِ درستِ کاتالوگ (پاک‌سازی گروه‌های قدیمی payment/app/currency/
     * session و پراکنده‌های video_ads). با گاردِ کشِ یک‌ساله فقط یک‌بار
     * اجرا می‌شود؛ مقدار/نوع/توضیح رکوردها دست‌نخورده می‌ماند و صرفاً
     * جای نمایش در پنل اصلاح می‌شود.
     */
    private function ensureCatalogGroups(): void
    {
        try {
            if ($this->cache->get(self::CATALOG_GROUPS_FLAG) === 1) {
                return;
            }

            $db = \Core\Database::getInstance();
            foreach (SettingsCatalog::groupMigrations() as $key => $group) {
                try {
                    $db->prepare("UPDATE system_settings SET `group` = ? WHERE `key` = ? AND `group` <> ?")
                       ->execute([$group, $key, $group]);
                } catch (\Throwable $ignore) {}
            }

            // نگه‌داری پرچم حتی اگر بخشی از UPDATEها شکست بخورد؛ تلاشِ
            // مجدد در بازدید بعدی از دستهٔ flag-safe نیست (برابر بودن
            // group <> ? باعث بی‌ضررشدن اجرای مجدد می‌شود در هر حال).
            $this->cache->put(self::CATALOG_GROUPS_FLAG, 1, 60 * 24 * 365);
        } catch (\Throwable $e) {
            $this->logger->warning('settings.catalog_group_migration_failed', ['error' => $e->getMessage()]);
        }
    }

    public function find(int $id): ?\stdClass
    {
        $rec = $this->toObject($this->model->find($id));
        if (!$rec) { return null; }
        return $rec;
    }

    public function findByKey(string $key): ?object
    {
        return $this->model->findByKey($key);
    }

    /** @return array<string, mixed> */
    public function loadAll(): array
    {
        return $this->load();
    }

    public function clearInstanceCache(): void
    {
        $this->runtimeCache = null;
    }

    public function clearCache(): void
    {
        $this->runtimeCache = null;
        try {
            $this->cache->forget(self::CACHE_KEY);
        } catch (\Throwable $e) {
            try {
                $this->cache->forget(self::CACHE_KEY);
            } catch (\Throwable $ignored) {
                $this->logger->warning('settings.cache_clear_failed', ['error' => $e->getMessage()]);
            }
        }
    }

    private function castValue(?string $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = strtolower(trim((string)$type));

        switch ($type) {
            case 'boolean':
            case 'bool':
                if (in_array(strtolower((string)$value), ['false', '0', 'no', 'off', ''], true)) {
                    return false;
                }
                return true;

            case 'integer':
            case 'int':
                return (int) $value;

            case 'float':
            case 'double':
            case 'numeric':
                return (float) $value;

            case 'json':
            case 'array':
                $decoded = (array)(json_decode($value, true) ?? []);
                return $decoded;

            case 'secret':
                // 🛡️ X371: بازگشایی پاکت CHBSEC1 (هرگز throw نمی‌کند؛ plaintext میراثی
                // بدون پیشوند پاس می‌شود — SecretBox خودش تصمیم مهاجرت نرم را دارد)
                return SecretBox::decrypt($value);

            case 'string':
            default:
                return (string) $value;
        }
    }

    /**
     * 🛡️ X371 — بازگشایی پاکت‌های secret درِ مسیر «کش → مموی پردازه».
     * پاکت‌ها self-describing اند (پیشوند CHBSEC1|)؛ پس نیازی به دانستن type
     * نیست: هر مقدار رشته‌ای با پیشوند، پاکت است و باز می‌شود؛ plaintext
     * میراثی (بدون پیشوند) دست‌نخورده می‌ماند. کلیدهای غیر-secret هرگز
     * پاکت ندارند (مسیر نوشتن فقط کلیدهای نوع secret را مهر می‌کند).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function revealSecrets(array $values): array
    {
        foreach ($values as $k => $v) {
            if (is_string($v) && SecretBox::isEncrypted($v)) {
                $values[$k] = SecretBox::decrypt($v);
            }
        }
        return $values;
    }
}