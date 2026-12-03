<?php

namespace App\Models;

use Core\Database;
use Core\Model;

/**
 * DataExport Model
 */
class DataExport extends Model
{
    protected static string $table = 'data_exports';
    protected array $fillable = [
        'user_id',
        'format',
        'file_path',
        'status',
        'error_message',
        'requested_at',
        'completed_at',
        'expires_at'
    ];
    protected bool $timestamps = false;

    /**
     * دریافت درخواست‌های صادرکردن کاربر
     */
    /** @return list<array<string, mixed>> */
    public function getUserExports(int $userId, int $limit = 20): array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `" . static::$table . "` WHERE user_id = ? ORDER BY requested_at DESC LIMIT ?",
            [$userId, $limit]
        );
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * دریافت یک رکورد خروجی با گارد مالکیت — 🔓 FIX-M08-2 (Section 32):
     * شرط user_id در خود WHERE است (نه پس از fetch) تا رکورد کاربر دیگری
     * هرگز به دست فراخوانندهٔ endpoint دانلود نرسد.
     *
     * @return array<string, mixed>|null
     */
    public function findUserExport(int $id, int $userId): ?array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `" . static::$table . "` WHERE id = ? AND user_id = ? LIMIT 1",
            [$id, $userId]
        );
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * دریافت درخواست‌های درحال‌انتظار
     */
    /** @return list<array<string, mixed>> */
    public function getPendingExports(): array
    {
        // اصلاح کلیدی معماری همزمانی در خروجی‌گیری داده‌ها (Data Export Concurrency Guard):
        // استفاده از قفل‌گذاری اتمیک FOR UPDATE جهت جلوگیری از واکشی موازی توسط ورکرهای کرون و جلوگیری از فروپاشی پردازنده و رم سرور
        $stmt = $this->db->query(
            "SELECT * FROM `" . static::$table . "` WHERE status IN ('pending', 'processing') ORDER BY requested_at ASC FOR UPDATE"
        );
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * دریافت درخواست‌های منقضی برای حذف
     */
    /** @return list<array<string, mixed>> */
    /** @return list<array<string, mixed>> */
    public function getExpiredExports(): array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `" . static::$table . "` WHERE status = 'completed' AND expires_at < NOW()"
        );
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * ایجاد درخواست صادرکردن جدید
     */
    public function createExport(int $userId, string $format): int
    {
        $this->db->query(
            "INSERT INTO `" . static::$table . "` (user_id, format, status) VALUES (?, ?, 'pending')",
            [$userId, $format]
        );
        return (int)$this->db->lastInsertId();
    }

    /**
     * بروزرسانی وضعیت درخواست
     */
    public function updateStatus(int $id, string $status, ?string $filePath = null, ?string $error = null): bool
    {
        $query = "UPDATE `" . static::$table . "` SET status = ?, updated_at = NOW()";
        $params = [$status];

        if ($filePath) {
            $query .= ", file_path = ?";
            $params[] = $filePath;
        }

        if ($error) {
            $query .= ", error_message = ?";
            $params[] = $error;
        }

        if ($status === 'completed') {
            $query .= ", completed_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY)";
        }

        $query .= " WHERE id = ?";
        $params[] = $id;

        return $this->db->query($query, $params) !== false;
    }

    /**
     * حذف مسیر فایل صادرشده پس از انقضا
     */
    public function clearFilePath(int $id): bool
    {
        return $this->db->query(
            "UPDATE `" . static::$table . "` SET file_path = NULL, updated_at = NOW() WHERE id = ?",
            [$id]
        ) !== false;
    }

    /**
     * Task 4-c (یافتهٔ ۳): آخرین خروجی «تکمیل‌شده»ٔ کاربر در بازهٔ اخیر
     * (برای dedup ده‌دقیقه‌ای جلوگیری از regenerate درخواست‌های پشت‌سرهم)
     *
     * @return array<string, mixed>|null
     */
    public function findRecentCompleted(int $userId, int $withinSeconds): ?array
    {
        // مقایسهٔ آستانه با NOW() خودِ دیتابیس (نه ساعت PHP) — اگر ساعت PHP و DB
        // اختلاف داشته باشند cutoff دو طرف فرقی نمی‌کند و ردیف تازه هرگز زودتر
        // از موعد «اخیر» دیده نمی‌شود (هم‌الگوی getExpiredExports: expires_at < NOW()).
        $withinSeconds = max(0, (int)$withinSeconds);
        $stmt = $this->db->query(
            "SELECT * FROM `" . static::$table . "`
              WHERE user_id = ? AND status = 'completed' AND completed_at >= DATE_SUB(NOW(), INTERVAL {$withinSeconds} SECOND)
              ORDER BY completed_at DESC LIMIT 1",
            [$userId]
        );
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Task 4-c (یافتهٔ ۳): حذف فیزیکی رکورد خروجی (برای سقف ۱۰ رکورد/کاربر)
     */
    public function deleteById(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        return $this->db->query(
            "DELETE FROM `" . static::$table . "` WHERE id = ?",
            [$id]
        ) !== false;
    }

    /**
     * Task 4-c (یافتهٔ ۴): علامت‌گذاری ردیف‌های pending/processing قدیمی
     * به‌عنوان failed — ردیف‌های یتیمِ درخواست‌های ناتمام
     */
    public function failStalePending(int $staleSeconds, string $error): int
    {
        // آستانه با NOW() دیتابیس — ردیفِ همین‌حالا ساخته‌شده (requested_at =
        // CURRENT_TIMESTAMP) هرگز «قدیمی» دیده نمی‌شود حتی اگر ساعت PHP جلو باشد.
        $staleSeconds = max(60, (int)$staleSeconds);
        $stmt = $this->db->query(
            "UPDATE `" . static::$table . "`
              SET status = 'failed', error_message = ?, updated_at = NOW()
              WHERE status IN ('pending', 'processing') AND requested_at < DATE_SUB(NOW(), INTERVAL {$staleSeconds} SECOND)",
            [$error]
        );
        return $stmt->rowCount();
    }
}
