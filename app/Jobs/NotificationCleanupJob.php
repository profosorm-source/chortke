<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\LoggerInterface;
use Core\Database;

/**
 * NotificationCleanupJob
 *
 * حذف اعلان‌های قدیمی از جدول notifications طبق سیاست نگهداری.
 */
class NotificationCleanupJob
{
    private const DEFAULT_RETENTION_DAYS = 365;

    /**
     * 🛡️ FIX-T29-12e (دور ۱۰ — حفاظت سابقه): انواع دارای ارزش اثباتی/
     * مالی/امنیتی از DELETE سخت معاف‌اند — سند T29-12: «DELETE … سابقهٔ
     * اعلان‌های امنیتی/مالی را پاک می‌کند». برای این انواع، به‌جای حذفِ
     * ردیف، حذف نرم (is_deleted=1) اعمال می‌شود: از دید کاربر پاک است،
     * ولی سابقهٔ حسابرسی/امنیتی در DB باقی می‌ماند.
     */
    private const PROTECTED_TYPES = ['security', 'deposit', 'withdrawal'];


    private Database $db;
    private LoggerInterface $logger;
    public function __construct(
        Database $db,
        LoggerInterface $logger
    ) {        $this->db = $db;
        $this->logger = $logger;
}

    /** @param array<string, mixed> $data */
    /** @param array<string, mixed> $data */
public function handle(array $data = []): void
    {
        $retentionDays = int_value($data['retention_days'] ?? self::DEFAULT_RETENTION_DAYS);
        $retentionDays = max(30, min(3650, $retentionDays));

        try {
            // 🛡️ FIX-R64-A2 (بازرسی چرخهٔ حیات — بخش A): DELETE قبلاً یک‌جا و
            // بدون LIMIT بود؛ اولین اجرا روی جدولِ انباشتهٔ legacy (یا بعد از
            // تغییر retention) ردیف‌های میلیون‌هاگانه‌ای را با یک قفل طولانی
            // حذف می‌کرد و کل جدول را برای کاربران قفل می‌ساخت. اکنون تکه‌ای:
            // حداکثر ۵۰۰۰ ردیف در هر گام. ایندکس idx_notifications_created_at
            // (مایگریشن 2026_11_19_0001) پیمایش را index-range می‌کند.
            $placeholders = implode(',', array_fill(0, count(self::PROTECTED_TYPES), '?'));
            $deleted = 0;
            do {
                // 🛡️ FIX-T29-12e: انواع محافظت‌شده از DELETE سخت مستثنی‌اند
                // (سابقهٔ امنیتی/مالی — بالا) و در ادامه حذف نرم می‌شوند.
                $step = (int) $this->db->execute(
                    "DELETE FROM notifications
                      WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                        AND type NOT IN ($placeholders)
                      LIMIT 5000",
                    array_merge([$retentionDays], self::PROTECTED_TYPES)
                );
                $deleted += $step;
            } while ($step >= 5000);

            // حذف نرمِ انواع محافظت‌شده — ردیف می‌ماند (audit)، از دید کاربر پاک است.
            $softDeleted = 0;
            do {
                $step = (int) $this->db->execute(
                    "UPDATE notifications
                        SET is_deleted = 1, deleted_at = NOW(), updated_at = NOW()
                      WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
                        AND type IN ($placeholders)
                        AND is_deleted = 0
                      LIMIT 5000",
                    array_merge([$retentionDays], self::PROTECTED_TYPES)
                );
                $softDeleted += $step;
            } while ($step >= 5000);

            $this->logger->info('notification.cleanup_completed', [
                'deleted'        => $deleted,
                'soft_deleted'   => $softDeleted,
                'retention_days' => $retentionDays,
                'protected_types' => self::PROTECTED_TYPES,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('notification.cleanup_failed', [
                'error'          => $e->getMessage(),
                'retention_days' => $retentionDays,
            ]);
        }
    }
}
