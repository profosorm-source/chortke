<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\FeatureFlagService;
use App\Models\Setting;
use Core\Database;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;

/**
 * VitrineSettingsService
 * مدیریت تنظیمات سیستم و Feature Flags برای ویترین
 */
class VitrineSettingsService
{



    private FeatureFlagService $featureFlag;
    private AppSettings $appSettings;
    private Setting $settingModel;

    private \Core\Database $db;
    public function __construct(
        \Core\Database $db,
        FeatureFlagService $featureFlag,
        AppSettings $appSettings,
        Setting $settingModel
    ) {        $this->db = $db;

        
        $this->featureFlag = $featureFlag;
        $this->appSettings = $appSettings;
        $this->settingModel = $settingModel;
    }

    /**
     * ذخیره تنظیمات ویترین
     */
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(array $data): array
    {
        $fields = [
            'vitrine_commission_percent',
            'vitrine_escrow_days',
            'vitrine_payment_window_hours',
            'vitrine_kyc_required',
            'vitrine_min_price_usdt',
            'vitrine_max_price_usdt',
            'vitrine_max_active_per_user',
        ];

        try {
            $this->db->beginTransaction();

            $settingsToUpdate = [];
            foreach ($fields as $key) {
                if (array_key_exists($key, $data) && $data[$key] !== null) {
                    $settingsToUpdate[$key] = str_value($data[$key]);
                }
            }

            // FIX-R36-W3 (F-A12-16): اعتبارسنجی عدد/محدوده پیش از ذخیره — قبلاً هر
            // رشتهٔ خامی (مثل 'abc' یا ۱۰۰+ یا منفی) بدون کنترل در settings می‌نشست و
            // خرابی‌اش بعداً در محاسبهٔ کمیسیون/اسکروی ویترین ظاهر می‌شد. قید min≤max
            // هم برای بازهٔ قیمت اعمال شد.
            $numericRules = [
                'vitrine_commission_percent'  => [0, 100],
                'vitrine_escrow_days'         => [1, 90],
                'vitrine_payment_window_hours' => [1, 720],
                'vitrine_min_price_usdt'      => [0, 1000000000],
                'vitrine_max_price_usdt'      => [0, 1000000000],
                'vitrine_max_active_per_user' => [1, 1000],
            ];
            $integerKeys = ['vitrine_escrow_days', 'vitrine_payment_window_hours', 'vitrine_max_active_per_user'];
            foreach ($numericRules as $key => [$min, $max]) {
                if (!array_key_exists($key, $settingsToUpdate)) {
                    continue;
                }
                $raw = $settingsToUpdate[$key];
                if (!is_numeric($raw)) {
                    throw new \InvalidArgumentException("مقدار {$key} باید عددی باشد.");
                }
                $val = (float)$raw;
                if ($val < $min || $val > $max) {
                    throw new \InvalidArgumentException("مقدار {$key} باید بین {$min} و {$max} باشد.");
                }
                if (in_array($key, $integerKeys, true) && (string)(int)$raw !== (string)(float)$raw) {
                    throw new \InvalidArgumentException("مقدار {$key} باید عدد صحیح باشد.");
                }
            }
            if (isset($settingsToUpdate['vitrine_min_price_usdt'], $settingsToUpdate['vitrine_max_price_usdt'])
                && (float)$settingsToUpdate['vitrine_min_price_usdt'] > (float)$settingsToUpdate['vitrine_max_price_usdt']) {
                throw new \InvalidArgumentException('حداقل قیمت نمی‌تواند بیشتر از حداکثر قیمت باشد.');
            }

            if (!empty($settingsToUpdate)) {
                $this->settingModel->setMany($settingsToUpdate);
            }

            // Feature Flag ویترین
            if (array_key_exists('vitrine_enabled', $data)) {
                $enabled = $data['vitrine_enabled'] === '1' || $data['vitrine_enabled'] === 1 ? 1 : 0;
                $this->db->prepare(
                    "UPDATE feature_flags SET enabled = ? WHERE name = 'vitrine_enabled'"
                )->execute([$enabled]);
            }

            $this->db->commit();
            return ['success' => true, 'message' => 'تنظیمات ذخیره شد.'];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            // فقط پیام اعتبارسنجی به ادمین نشان داده می‌شود؛ خطاهای DB/سیستمی نشت نکنند (T26-13)
            $msg = $e instanceof \InvalidArgumentException ? $e->getMessage() : 'خطای سیستمی در ذخیره تنظیمات.';
            return ['success' => false, 'message' => 'خطا در ذخیره تنظیمات: ' . $msg];
        }
    }

    /**
     * دریافت تمام تنظیمات ویترین
     */
    /** @return array<string, mixed> */
    public function getSettings(): array
    {
        return [
            'commission'      => $this->appSettings->get('vitrine_commission_percent', '5'),
            'escrowDays'      => $this->appSettings->get('vitrine_escrow_days', '3'),
            'paymentWindowHours' => $this->appSettings->get('vitrine_payment_window_hours', '24'),
            'kycRequired'     => $this->appSettings->get('vitrine_kyc_required', '1'),
            'minPrice'        => $this->appSettings->get('vitrine_min_price_usdt', '1'),
            'maxPrice'        => $this->appSettings->get('vitrine_max_price_usdt', '100000'),
            'maxPerUser'      => $this->appSettings->get('vitrine_max_active_per_user', '5'),
            'vitrineEnabled'  => $this->featureFlag->isEnabled('vitrine_enabled'),
        ];
    }
}
