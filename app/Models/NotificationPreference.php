<?php

namespace App\Models;

use Core\Model;

class NotificationPreference extends Model
{
    protected static string $table = 'notification_preferences_v2';

    private const CHANNELS = ['in_app', 'email', 'push', 'sms'];
    private const TYPES = ['deposit', 'withdrawal', 'task', 'investment', 'lottery', 'referral', 'security', 'kyc', 'system', 'marketing'];

    /**
     * 🛡️ FIX-T29-02 (راند ۱ اصلاح بخش ۲۹): انواع حیاتی — غیرقابل‌خاموش‌شدن.
     *
     * پیش از این فیکس، کاربر (یا مهاجمی که نشست او را در دست دارد) می‌توانست
     * هشدارهای امنیتی/برداشت/احراز هویت را در هر چهار کانال خاموش کند و
     * تصاحب حساب بی‌هشدار انجام می‌شد. از این پس این انواع در نقطهٔ فشار
     * تصمیم‌گیری (isChannelEnabledForPreference) همیشه «فعال» برمی‌گردند —
     * مستقل از کلید master و سوییچ ریز هر کانال. سمت نوشتن نیز در
     * NotificationPreferenceService::updatePreferences نرمال می‌شود و رابط
     * کاربری همین رفتار را صادقانه نمایش می‌دهد.
     */
    public const CRITICAL_TYPES = ['security', 'withdrawal', 'kyc'];

    public function __construct(\Core\Database $db) {
        parent::__construct($db);
    }

    public function getOrCreate(int $userId): object
    {
        $find = function () use ($userId): ?\stdClass {
            $stmt = $this->db->query(
                "SELECT * FROM `" . static::$table . "` WHERE user_id = ? LIMIT 1",
                [$userId]
            );
            return $this->fetchObject($stmt);
        };

        $prefs = $find();
        if ($prefs === null) {
            $now = date('Y-m-d H:i:s');
            $this->db->query(
                "INSERT INTO `" . static::$table . "` (user_id, created_at, updated_at)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)",
                [$userId, $now, $now]
            );
            $prefs = $find();
        }

        if ($prefs === null) {
            throw new \RuntimeException('Notification preferences could not be persisted or loaded.');
        }

        foreach ($this->getGranularFieldsWithDefaults() as $field => $default) {
            if (!property_exists($prefs, $field)) {
                $prefs->{$field} = $default;
            }
        }

        return $prefs;
    }

    /** @param array<string, mixed> $data */
    public function updateForUser(int $userId, array $data): bool
    {
        if (empty($data)) {
            return true;
        }

        // 🛡️ FIX-S16-12 (بچ S16): کلیدها به getAllowedFields محدود شدند.
        // سرویس (NotificationPreferenceService::updatePreferences) از قبل فیلتر
        // می‌کند؛ این گارد دوم مدل است تا کلیدِ ناشناخته هرگز به SQL نرسد.
        $allowed = array_flip($this->getAllowedFields());
        foreach (array_keys($data) as $k) {
            if (!isset($allowed[$k])) {
                throw new \InvalidArgumentException("Invalid notification preference field: " . (string)$k);
            }
        }

        // 🛡️ FIX-T29-13b (دور ۱۰): ردیف تضمین می‌شود سپس UPDATE — سند T29-13:
        // «updateForUser بدون اطمینان از وجود ردیف UPDATE می‌زند و حتی با ۰ ردیف
        // true برمی‌گرداند». اگر ردیف ترجیح هنوز ساخته نشده باشد (کاربر هرگز
        // صفحهٔ ترجیحات را باز نکرده)، UPDATE صفر ردیف می‌گرفت و «ذخیره شد»
        // جا می‌زد. اکنون getOrCreate ردیف را می‌سازد و خروجی صادقانه است.
        $this->getOrCreate($userId);

        $sets   = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($data)));
        $values = array_values($data);
        $values[] = $userId;

        $stmt = $this->db->query(
            "UPDATE `" . static::$table . "` SET {$sets}, updated_at = NOW() WHERE user_id = ?",
            $values
        );

        return true;
    }

    /**
     * @param list<int> $userIds
     * @return list<\stdClass>
     */
    public function getByUsers(array $userIds): array
    {
        if (empty($userIds)) return [];
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        return $this->db->fetchAll(
            "SELECT * FROM `" . static::$table . "` WHERE user_id IN ($placeholders)",
            $userIds
        ) ?: [];
    }

    /** @return list<string> */
    public function getAllowedFields(): array
    {
        return array_merge(
            ['in_app_enabled', 'email_enabled', 'push_enabled', 'sms_enabled', 'dnd_enabled', 'dnd_start', 'dnd_end'],
            array_keys($this->getGranularFieldsWithDefaults())
        );
    }

    /** @return list<string> */
    public function getNotificationTypes(): array
    {
        return self::TYPES;
    }

    /** @return list<string> */
    public function getChannels(): array
    {
        return self::CHANNELS;
    }

    /** @return list<string> */
    public function getEnabledChannelsForType(int $userId, string $type): array
    {
        $pref = $this->getOrCreate($userId);
        $enabled = [];
        foreach (self::CHANNELS as $channel) {
            if ($this->isChannelEnabledForPreference($pref, $channel, $type)) {
                $enabled[] = $channel;
            }
        }
        return $enabled;
    }

    public function isChannelEnabledForType(int $userId, string $channel, string $type): bool
    {
        return $this->isChannelEnabledForPreference($this->getOrCreate($userId), $channel, $type);
    }

    private function isChannelEnabledForPreference(object $pref, string $channel, string $type): bool
    {
        $channel = strtolower((string)$channel);
        $type = $this->normalizeType($type);

        // 🛡️ FIX-T29-02: انواع حیاتی پس از نرمال‌سازی (مثل login/alert → security)
        // همیشه مجازند — گیت master و سوییچ ریز برای آن‌ها اثری ندارند.
        if ($this->isCriticalType($type)) {
            return true;
        }

        $masterField = $channel . '_enabled';
        if (!(bool)($pref->{$masterField} ?? false)) {
            return false;
        }

        $typeField = $channel . '_' . $type;
        if (property_exists($pref, $typeField)) {
            return (bool)$pref->{$typeField};
        }

        return $this->defaultFor($channel, $type);
    }

    /**
     * 🛡️ FIX-T29-02: آیا این نوع اعلان حیاتی است؟ (پس از نرمال‌سازی نام مستعار)
     */
    public function isCriticalType(string $type): bool
    {
        return in_array($this->normalizeType($type), self::CRITICAL_TYPES, true);
    }

    /** @return list<string> */
    public function getCriticalTypes(): array
    {
        return self::CRITICAL_TYPES;
    }

    private function normalizeType(string $type): string
    {
        $type = strtolower(trim((string)$type));
        // 🛡️ FIX-T29-13a (دور ۱۰): نام‌های بازاریشی/کمپینی دیگر به 'system'
        // (پیش‌فرض روشن) سقوط نمی‌کنند — سند T29-13: «normalizeType هر نوعی
        // غیر از فهرست (مثل promo/campaign) و قالب‌های تبلیغی مثل
        // vitrine_new_listing را به system می‌برد و از opt-out بازاریابی
        // عبور می‌کند». نگاشت صریح + استخراج «نخستین بخش» کلیدهای مرکب قالب
        // (vitrine_new_listing → vitrine → marketing).
        $aliases = [
            'payment' => 'deposit', 'wallet' => 'deposit',
            'manual_deposit' => 'deposit', 'crypto_deposit' => 'deposit',
            'withdraw' => 'withdrawal', 'withdrawals' => 'withdrawal',
            'tasks' => 'task', 'custom_task' => 'task', 'social_task' => 'task',
            'task_reward' => 'task', 'dispute' => 'task', 'submission' => 'task', 'rating' => 'task',
            'invest' => 'investment', 'investment_profit' => 'investment', 'investment_loss' => 'investment',
            'identity' => 'kyc', 'verification' => 'kyc',
            'alert' => 'security', 'login' => 'security', 'fraud' => 'security',
            'info' => 'system', 'notice' => 'system', 'general' => 'system',
            // FIX-T29-13a: خانوادهٔ بازاریابی — aliasهای صریح
            'promo' => 'marketing', 'promotional' => 'marketing', 'campaign' => 'marketing',
            'campaigns' => 'marketing', 'ad' => 'marketing', 'ads' => 'marketing',
            'advert' => 'marketing', 'vitrine' => 'marketing', 'newsletter' => 'marketing',
            'offer' => 'marketing', 'offers' => 'marketing',
        ];
        if (isset($aliases[$type])) {
            return $aliases[$type];
        }
        if (in_array($type, self::TYPES, true)) {
            return $type;
        }
        // کلید مرکب قالب (مثل vitrine_new_listing): نخستین بخش پیش از «_»
        $firstSegment = explode('_', $type)[0];
        if ($firstSegment !== $type && isset($aliases[$firstSegment])) {
            return $aliases[$firstSegment];
        }
        return 'system';
    }

    /** @return array<string, mixed> */
    private function getGranularFieldsWithDefaults(): array
    {
        $fields = [];
        foreach (self::CHANNELS as $channel) {
            foreach (self::TYPES as $type) {
                $fields[$channel . '_' . $type] = $this->defaultFor($channel, $type) ? 1 : 0;
            }
        }
        return $fields;
    }

    private function defaultFor(string $channel, string $type): bool
    {
        if ($type === 'marketing') {
            return false;
        }

        if ($channel === 'sms') {
            return in_array($type, ['security', 'withdrawal', 'kyc'], true);
        }

        return true;
    }
}
