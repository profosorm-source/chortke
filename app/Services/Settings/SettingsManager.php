<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Models\Setting;
use App\Contracts\LoggerInterface;
use Core\Database;
use App\Events\SettingsUpdated;
use App\Services\Settings\SecretBox;

class SettingsManager
{
    private Setting $model;

    private \Core\TransactionWrapper $transactionWrapper;
    private \Core\EventDispatcher $eventDispatcher;
    private \App\Contracts\LoggerInterface $logger;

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
        \Core\TransactionWrapper $transactionWrapper,
        \Core\EventDispatcher $eventDispatcher,
        \App\Contracts\LoggerInterface $logger,
        Setting $model
    ) {
        $this->eventDispatcher = $eventDispatcher;        $this->transactionWrapper = $transactionWrapper;
        $this->logger = $logger;

                $this->model = $model;
        }


    private function getTransactionWrapper(): \Core\TransactionWrapper
    {
        return $this->transactionWrapper;
    }
    public function set(string $key, string $value): bool
    {
        $key = trim((string)$key);
        if ($key === '' || strlen((string)$key) > 255) {
            throw new \InvalidArgumentException('Invalid setting key');
        }

        if (!is_string($value) || strlen((string)$value) > 10000) {
            throw new \InvalidArgumentException('Invalid setting value');
        }

        try {
            return $this->getTransactionWrapper()->runWithRetry(function($db) use ($key, $value) {
                $db->query("SELECT id FROM system_settings WHERE `key` = ? FOR UPDATE", [$key]);

                // FIX راند ۷۸ (X309): متادیتای کاتالوگ برای INSERT درست (group/type)
                $meta = \App\Services\Settings\SettingsCatalog::metaFor($key);
                // 🛡️ X371: کلیدهای نوع secret پیش از ماندگاری مهر و موم می‌شوند
                // (پاکت CHBSEC1 — SecretBox؛ plaintext هرگز به DB نمی‌رسد)
                $ok = $this->model->set($key, $this->sealForStorage($key, $value), $meta['group'] ?? null, $meta['type'] ?? null);

                if ($ok) {
                    $this->eventDispatcher->dispatch(SettingsUpdated::class, new SettingsUpdated([$key]));
                    return true;
                }

                return false;
            });

        } catch (\Throwable $e) {
            $this->logger->error('settings.set_failed', ['key' => $key, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /** @param array<string, string> $settings */
    public function setMany(array $settings): bool
    {
        if (empty($settings)) return true;

        foreach ((array)$settings as $key => $value) {
            if (!is_string($key) || trim((string)$key) === '' || strlen((string)$key) > 255) {
                throw new \InvalidArgumentException('Invalid setting key in batch');
            }

            if (!is_string($value) || strlen((string)$value) > 10000) {
                throw new \InvalidArgumentException('Invalid setting value in batch');
            }
        }

        try {
            return $this->getTransactionWrapper()->runWithRetry(function($db) use ($settings) {
                $keys = array_keys($settings);
                $placeholders = implode(',', array_fill(0, count($keys), '?'));
                $db->query("SELECT id FROM system_settings WHERE `key` IN ($placeholders) FOR UPDATE", $keys);

                // FIX راند ۷۸ (X309): متادیتای کاتالوگ برای هر کلیدِ INSERT-شونده
                // 🛡️ X371: مهر و مومِ secretها در مسیر دسته‌ای هم اعمال می‌شود
                $ok = true;
                foreach ($settings as $k => $v) {
                    $meta = \App\Services\Settings\SettingsCatalog::metaFor((string)$k);
                    $sealed = $this->sealForStorage((string)$k, (string)$v);
                    if (!$this->model->set((string)$k, $sealed, $meta['group'] ?? null, $meta['type'] ?? null)) {
                        $ok = false;
                    }
                }

                if ($ok) {
                    $this->eventDispatcher->dispatch(SettingsUpdated::class, new SettingsUpdated($keys));
                    return true;
                }

                return false;
            });

        } catch (\Throwable $e) {
            $this->logger->error('settings.set_many_failed', ['keys' => array_keys($settings), 'error' => $e->getMessage()]);
            return false;
        }
    }

    public function updateById(int $id, string $key, string $value): bool
    {
        $record = $this->toObject($this->model->find($id));
        
        if (!$record || !isset($record->id) || (string)($record->key ?? '') !== $key) {
            return false;
        }

        if (!is_string($value) || strlen((string)$value) > 10000) {
            throw new \InvalidArgumentException('Invalid setting value');
        }

        // 🛡️ X371: مهر و موم پیش از ماندگاری (idempotent — پاکتِ موجود دوباره
        // رمز نمی‌شود؛ SecretBox::isEncrypted آن را تشخیص می‌دهد)
        return $this->updateValueById($id, $this->sealForStorage($key, $value), $key);
    }

    public function updateValueById(int $id, string $value, ?string $key = null): bool
    {
        // 🛡️ X371: بدون کلید صریح، از رکورد کلید را می‌خوانیم تا نوع secret
        // از کاتالوگ تشخیص داده شود (مسیر آپلود تصویر از همین متد می‌گذرد —
        // نوع image است و مهر نمی‌شود؛ یک find اضافه فقط در همین شاخه رخ می‌دهد)
        $value = $this->sealForStorage($key ?? $this->resolveKeyById($id), $value);
        $ok = $this->model->updateValueById($id, $value);
        if ($ok) {
            $keys = $key ? [$key] : [];
            $this->eventDispatcher->dispatch(SettingsUpdated::class, new SettingsUpdated($keys));
        }
        return $ok;
    }

    // ─────────────────────────────────────────────────────────────
    // 🛡️ X371 — پاکت‌گذاری مقادیر secret پیش از ماندگاری
    // ─────────────────────────────────────────────────────────────

    /**
     * اگر کلید در کاتالوگ «نوع secret» باشد و مقدار خالی/پاکت‌شده نباشد،
     * با پاکت CHBSEC1 (SecretBox) مهر می‌شود؛ در غیر این صورت مقدار عیناً
     * برمی‌گردد. تصمیم‌های مستند:
     *  - '' (خالی) → پاک‌کردن: عیناً ذخیره می‌شود (پاکت‌گذاری بی‌معناست)
     *  - مقدارِ از قبل پاکت‌شده → بدون تغییر (idempotency)
     *  - APP_KEY غایب → SecretBox استثنای fail-closed می‌دهد — هرگز plaintext
     *    به‌جای ماندگاری نمی‌ماند.
     */
    private function sealForStorage(string $key, string $value): string
    {
        if ($value === '' || SecretBox::isEncrypted($value)) {
            return $value;
        }
        $meta = \App\Services\Settings\SettingsCatalog::metaFor($key);
        if (!is_array($meta) || strtolower(trim((string)($meta['type'] ?? ''))) !== 'secret') {
            return $value;
        }
        return SecretBox::encrypt($value);
    }

    /** کلید یک ردیف بر اساس id (فقط برای مسیر updateValueById بدون کلید) */
    private function resolveKeyById(int $id): string
    {
        try {
            $rec = $this->toObject($this->model->find($id));
            return is_object($rec) ? (string)($rec->key ?? '') : '';
        } catch (\Throwable $e) {
            $this->logger->warning('settings.resolve_key_failed', ['id' => $id, 'error' => $e->getMessage()]);
            return '';
        }
    }
}
