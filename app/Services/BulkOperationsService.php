<?php

declare(strict_types=1);

namespace App\Services;

use Core\Database;
use App\Contracts\CacheInterface;
use App\Models\BulkOperation;
use App\Contracts\NotificationServiceInterface;
use App\Contracts\LoggerInterface;

/**
 * سرویس عملیات گروهی
 * 
 * قابل استفاده برای هر Module برای انجام عملیات دسته‌جمعی
 * - تغییرات گروهی
 * - حذف گروهی
 * - صادرات
 * - وارد‌سازی
 * 
 * @package App\Services
 */
class BulkOperationsService
{
    private BulkOperation $bulkOperationModel;
    private CacheInterface $cache;
    private \Core\PathResolver $paths;

    private const MAX_BULK_ITEMS = 1000;
    private const BATCH_SIZE = 100;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    /** @phpstan-ignore-next-line property.onlyWritten (required by the architecture contract) */
    private ?\App\Contracts\OutboxServiceInterface $outbox = null;
    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        BulkOperation $bulkOperationModel,
        CacheInterface $cache,
        \Core\PathResolver $paths,
        ?NotificationServiceInterface $notificationService = null,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        unset($notificationService);
        $this->db = $db;
        $this->logger = $logger;
        $this->outbox = $outbox;
        $this->bulkOperationModel = $bulkOperationModel;
        $this->cache = $cache;
        $this->paths = $paths;
    }

    

    

    

    /**
     * صادرات به CSV
     * 
     * @param string $sql کوئری SELECT
     * @param array<string, mixed> $params پارامترهای کوئری
     * @param list<string> $headers هدرهای CSV (فارسی)
     * @param string $filename نام فایل
     * @return array<string, mixed>
     */
    /**
     * صادرات CSV.
     *
     * FIX-R36-W3 (F-A11-24):
     *  ۱) مهار CSV-formula injection — سلول‌هایی که با = + - @ TAB CR شروع شوند
     *     در Excel/LibreOffice به‌عنوان فرمول اجرا می‌شوند؛ سلول‌های خطرناک با
     *     پیشوند ' خنثی می‌شوند (الگوی OWASP). مقادیر عددی خالص دست‌نخورده
     *     می‌مانند (in Excel عددند، نه فرمول).
     *  ۲) قید قراردادی: پارامتر $sqlOrRows در حالت رشته‌ای «فقط SQL ثابتِ
     *     سرویس‌محور» است — هیچ callerی نباید ورودی کاربر را به‌عنوان SQL رشته
     *     پاس دهد (params جدا بایند می‌شوند؛ امروز فقط کنترلرهای ادمین).
     *
     * @param string|array<mixed> $sqlOrRows
     * @param array<int|string, mixed> $params
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    public function exportToCSV(
        string|array $sqlOrRows,
        array $params = [],
        array $headers = [],
        string $filename = 'export'
    ): array {
        try {
            // ایجاد نام فایل
            $filename = $this->sanitizeFilename($filename);
            $filename .= '_' . date('Y-m-d_His') . '.csv';
            
            $filepath = $this->getStoragePath('exports/' . $filename);

            // اطمینان از وجود دایرکتوری
            $dir = dirname($filepath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $rows = null;
            if (is_array($sqlOrRows)) {
                $rows = $sqlOrRows;
            } else {
                $stmt = $this->db->query($sqlOrRows, $params);
            }

            // ایجاد فایل CSV
            $file = fopen($filepath, 'w');
            if ($file === false) {
                throw new \Core\Exceptions\BusinessException('امکان ایجاد فایل خروجی وجود ندارد.');
            }
            
            // UTF-8 BOM برای Excel
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            $count = 0;
            $firstRow = true;

            if ($rows !== null) {
                foreach ($rows as $row) {
                    $row = is_object($row) ? (array)$row : (array)$row;
                    if ($firstRow) {
                        if (empty($headers)) {
                            $headers = array_keys((array)$row);
                        }
                        fputcsv($file, (array)$headers);
                        $firstRow = false;
                    }
                    $csvRow = array_map(
                        static fn($v): bool|float|int|string|null => self::sanitizeCsvCell(
                            is_scalar($v) || $v === null ? $v : str_value($v)
                        ),
                        array_values((array)$row)
                    );
                    fputcsv($file, $csvRow);
                    $count++;
                }
            } else {
                while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                    if ($firstRow) {
                        if (empty($headers)) {
                            $headers = array_keys((array)$row);
                        }
                        fputcsv($file, (array)$headers);
                        $firstRow = false;
                    }
                    $csvRow = array_map(
                        static fn($v): bool|float|int|string|null => self::sanitizeCsvCell(
                            is_scalar($v) || $v === null ? $v : str_value($v)
                        ),
                        array_values((array)$row)
                    );
                    fputcsv($file, $csvRow);
                    $count++;
                }
            }

            fclose($file);

            if ($count === 0) {
                @unlink($filepath);
                throw new \Core\Exceptions\BusinessException('هیچ داده‌ای برای صادرات وجود ندارد.');
            }

            $this->logOperation('export_csv', $filename, [
                'count' => $count,
            ]);

            return [
                'success' => true,
                'message' => $count . ' رکورد صادر شد.',
                'data' => [
                    'file_path' => $filepath,
                    'filename' => $filename,
                    'count' => $count,
                ]
            ];

        } catch (\Exception $e) {
            $this->logger->error('export_csv', ['error' => $e->getMessage(), 'exception' => get_class($e)]);
            throw new \Core\Exceptions\BusinessException('خطا در صادرات فایل: ' . $e->getMessage());
        }
    }

    /**
     * FIX-R36-W3 (F-A11-24): خنثی‌سازی formula injection در سلول CSV —
     * سلول‌های متنی که با کاراکترهای فرمول‌ساز (= + - @ TAB CR) شروع شوند با
     * پیشوند ' خنثی می‌شوند؛ مقادیر عددی خالص و بقیهٔ مقادیر عین قبل.
     */
    private static function sanitizeCsvCell(bool|float|int|string|null $value): bool|float|int|string|null
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (is_numeric($value)) {
            return $value; // عددِ واقعی (مثل "-5") — Excel عدد می‌بیند، نه فرمول
        }
        if (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    

    

    

    

    // ==================== Private Helper Methods ====================

    /**
     * به‌روزرسانی یک batch
     */
    /**
     * @param list<mixed> $ids
     * @param array<string, mixed> $data
     */
    /**
     * پاک‌سازی نام فایل
     */
    private function sanitizeFilename(string $filename): string
    {
        return (string)preg_replace('/[^a-zA-Z0-9_\-]/', '', $filename);
    }

    /**
     * دریافت مسیر ذخیره‌سازی
     */
    private function getStoragePath(string $path): string
    {
        return $this->paths->storage($path);
    }

    /**
     * لاگ عملیات
     */
    /** @param array<string, mixed> $details */
    private function logOperation(
    string $operation,
    string $target,
    array $details = [],
    string $level = 'info'
): void {
    $method = in_array($level, ['debug','info','notice','warning','error','critical','alert','emergency'], true)
        ? $level
        : 'info';

    $this->logger->{$method}(sprintf(
        'Operation: %s | Target: %s | Details: %s',
        $operation,
        $target,
        json_encode($details, JSON_UNESCAPED_UNICODE)
    ), [
        'channel' => 'bulk_operations',
        'operation' => $operation,
        'target' => $target,
        'details' => $details,
    ]);
}

    /**
     * FIX-R36-W3 (F-A11-21): پیشوندهای امنیتی که حذفِ گروهی‌شان مجاز نیست
     * (قرینهٔ CacheAdminService — lock = قفل توزیع‌شده، rl:* = پیشوند واقعی
     * استراتژی‌های rate-limit، circuit_breaker = وضعیت breaker).
     */
    private const PROTECTED_KEY_PREFIXES = ['lock:', 'rate_limit:', 'rl:tb:', 'rl:sw:', 'circuit_breaker:'];

    /** شناسایی پترن/کلید محافظت‌شده — با یا بدون پیشوند اپ (مثل chortke:) */
    private function isProtectedCachePattern(string $pattern): bool
    {
        $candidate = trim($pattern);
        if ($candidate === '') {
            return false;
        }
        $appPrefix = str_value(config('redis.prefix', 'chortke'));
        $prefixed = $appPrefix . ':';
        if ($prefixed !== ':' && str_starts_with($candidate, $prefixed)) {
            $candidate = substr($candidate, strlen($prefixed));
        }
        foreach (self::PROTECTED_KEY_PREFIXES as $protected) {
            if (str_contains($candidate, $protected)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<string>
     */
    private function scanRedisKeys(\Redis $redis, string $pattern, int $count = 100): array
    {
        // Prefer the application's non-blocking scanKeys adapter contract when
        // available; otherwise fall back to native phpredis SCAN.
        if (method_exists($redis, 'scanKeys') || is_callable([$redis, 'scanKeys'])) {
            $keys = call_user_func([$redis, 'scanKeys'], $pattern);
            return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
        }

        $keys = [];
        $iterator = null;
        do {
            $batch = $redis->scan($iterator, $pattern, $count);
            if (is_array($batch)) {
                foreach ($batch as $key) {
                    if (is_string($key)) {
                        $keys[] = $key;
                    }
                }
            }
        } while ($iterator !== 0 && $iterator !== '0' && $iterator !== null && $batch !== false);

        return $keys;
    }

    /**
     * به‌روزرسانی گروهی
     * 
     * @param string $table نام جدول
     * @param list<int|string> $ids آرایه IDها
     * @param array<string, mixed> $data داده‌های جدید ['column' => 'value']
     * @param string $idColumn نام ستون ID (پیش‌فرض: 'id')
     * @return array{success:true,message:string,data:array{updated:int}} نتیجه عملیات
     */
    public function bulkUpdate(
        string $table,
        array $ids,
        array $data,
        string $idColumn = 'id'
    ): array {
        if (empty($ids)) {
            throw new \Core\Exceptions\BusinessException('هیچ آیتمی انتخاب نشده است.');
        }

        if (count($ids) > self::MAX_BULK_ITEMS) {
            throw new \Core\Exceptions\BusinessException('حداکثر ' . self::MAX_BULK_ITEMS . ' آیتم قابل پردازش است.');
        }

        if (empty($data)) {
            throw new \Core\Exceptions\BusinessException('داده‌ای برای به‌روزرسانی وجود ندارد.');
        }

        try {
            $this->db->beginTransaction();

            $updated = 0;
            $batches = array_chunk($ids, self::BATCH_SIZE);

            foreach ($batches as $batch) {
                $updated += $this->bulkOperationModel->applyBatchUpdate($table, $batch, $data, $idColumn);
            }

            $this->db->commit();

            $this->logOperation('bulk_update', $table, [
                'count' => $updated,
                'data' => $data,
            ]);

            return [
                'success' => true,
                'message' => "{$updated} رکورد به‌روز شد.",
                'data' => ['updated' => $updated]
            ];

        } catch (\Exception $e) {
            // FIX-R15C: rollback خودش می‌تواند throw کند (مثلاً درگیری اتصال) و
            // exception اصلی را ببلعد؛ + گارد inTransaction تا rollback بی‌تراکنش
            // هرگز اصل خطا را ماسک نکند.
            try {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
            } catch (\Throwable $rb) {
                $this->logger->error('bulk_update.rollback_failed', ['error' => $rb->getMessage()]);
            }
            $this->logger->error('bulk_update', ['error' => $e->getMessage(), 'exception' => get_class($e)]);
            
            throw new \Core\Exceptions\BusinessException('خطا در به‌روزرسانی گروهی.');
        }
    }

    /**
     * حذف نرم گروهی
     * 
     * @param string $table
     * @param list<int|string> $ids
     * @param string $idColumn
     * @param string $deletedColumn نام ستون soft delete
     * @return array{success:true,message:string,data:array{updated:int}}
     */
    public function bulkSoftDelete(
        string $table,
        array $ids,
        string $idColumn = 'id',
        string $deletedColumn = 'is_deleted'
    ): array {
        return $this->bulkUpdate($table, $ids, [
            $deletedColumn => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ], $idColumn);
    }

    /**
     * حذف سخت گروهی (استفاده با احتیاط!)
     * 
     * @param string $table
     * @param list<mixed> $ids
     * @param string $idColumn
     * @param bool $confirm تأیید حذف
     * @return array<string, mixed>
     */
    public function bulkHardDelete(
        string $table,
        array $ids,
        string $idColumn = 'id',
        bool $confirm = false
    ): array {
        if (!$confirm) {
            throw new \Core\Exceptions\BusinessException('حذف سخت نیاز به تأیید دارد.');
        }

        $normalizedIds = [];
        foreach ($ids as $id) {
            if (is_int($id) || is_string($id)) {
                $normalizedIds[] = $id;
            }
        }
        $ids = $normalizedIds;

        if (empty($ids)) {
            throw new \Core\Exceptions\BusinessException('هیچ آیتمی انتخاب نشده است.');
        }

        if (count($ids) > self::MAX_BULK_ITEMS) {
            throw new \Core\Exceptions\BusinessException('حداکثر ' . self::MAX_BULK_ITEMS . ' آیتم قابل پردازش است.');
        }

        try {
            $this->db->beginTransaction();

            $deleted = 0;
            $batches = array_chunk($ids, self::BATCH_SIZE);

            foreach ($batches as $batch) {
                $deleted += $this->bulkOperationModel->applyBatchDelete($table, $batch, $idColumn);
            }

            $this->db->commit();

            $this->logOperation('bulk_hard_delete', $table, [
                'count' => $deleted,
            ], 'warning');

            return [
                'success' => true,
                'message' => "{$deleted} رکورد حذف شد.",
                'data' => ['deleted' => $deleted]
            ];

        } catch (\Exception $e) {
            // FIX-R15C: rollback گاردشده — همان الگوی bulkUpdate.
            try {
                if ($this->db->inTransaction()) {
                    $this->db->rollback();
                }
            } catch (\Throwable $rb) {
                $this->logger->error('bulk_hard_delete.rollback_failed', ['error' => $rb->getMessage()]);
            }
            $this->logger->error('bulk_hard_delete', ['error' => $e->getMessage(), 'exception' => get_class($e)]);
            
            throw new \Core\Exceptions\BusinessException('خطا در حذف گروهی.');
        }
    }

    /**
     * پاک‌سازی Cache
     */
    public function clearCache(string $pattern = '*'): void
    {
        // FIX-R15C: wildcard flush در production می‌تواند session/lock/rate-limit و
        // کل کش اپ را پاک کند. '*' فقط بیرون production مجاز است؛ در production
        // الگوی هدفمند (پیشوند مشخص) الزامی است.
        $isProduction = (config('app.env') === 'production' || env('APP_ENV') === 'production');
        if ($isProduction && ($pattern === '*' || trim($pattern) === '')) {
            $this->logger->error('bulk.clear_cache.wildcard_blocked', ['env' => 'production']);
            throw new \Core\Exceptions\BusinessException('پاک‌سازی wildcard کلیدها در production مجاز نیست؛ الگوی هدفمند مشخص کنید.');
        }

        // FIX-R36-W3 (F-A11-21): گارد الگوهای امنیتی — پترن هدفمند مثل
        // «chortke:lock:*» یا کلید تکی «chortke:lock:payment:user:123» قبلاً
        // از گاردِ wildcard عبور می‌کرد و قفل زندهٔ عملیات مالی / شمارندهٔ
        // rate-limit را حذف می‌کرد. پیشوندهای محافظت‌شده در همهٔ محیط‌ها بسته‌اند.
        if ($this->isProtectedCachePattern($pattern)) {
            $this->logger->warning('bulk.clear_cache.protected_pattern_blocked', ['pattern' => $pattern]);
            throw new \Core\Exceptions\BusinessException('این الگو شامل کلیدهای امنیتی (قفل/rate-limit/breaker) است و حذفِ عمومی مجاز نیست.');
        }

        if ($this->cache->driver() === 'redis') {
            $redis = $this->cache->redis();
            if ($redis) {
                // ✅ Using scanKeys() instead of keys() for performance
                $keys = $this->scanRedisKeys($redis, $pattern);
                if (!empty($keys)) {
                    $redis->del($keys);
                }
            }
        }
    }
}
