<?php

declare(strict_types=1);

namespace App\Models;

use Core\Model;

/**
 * FIX-R61 (پین NoRawSqlInBusinessMethods): کوئری‌های گزارش‌های تخلف ویترین
 * از Admin/VitrineController::reports به مدل مالکِ جدول منتقل شدند —
 * کنترلرها نباید SQL خام در متدهای بیزینسی داشته باشند (قرارداد لایه‌بندی).
 */
class VitrineReport extends Model
{
    protected static string $table = 'vitrine_reports';

    /** شمارش گزارش‌ها با فیلتر اختیاری وضعیت */
    public function adminCount(?string $status = null): int
    {
        $where  = ($status !== null && $status !== '') ? 'WHERE r.status = ?' : '';
        $params = ($status !== null && $status !== '') ? [$status] : [];

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM vitrine_reports r {$where}");
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * فهرست گزارش‌ها برای پنل ادمین به‌همراه نام گزارشگر/فروشنده/آگهی.
     *
     * @return list<\stdClass>
     */
    public function adminList(?string $status = null, int $perPage = 30, int $offset = 0): array
    {
        $perPage = max(1, $perPage);
        $offset  = max(0, $offset);
        $where   = ($status !== null && $status !== '') ? 'WHERE r.status = ?' : '';
        $params  = ($status !== null && $status !== '') ? [$status] : [];

        $stmt = $this->db->prepare(
            "SELECT r.id, r.listing_id, r.seller_id, r.reason, r.description, r.status, r.created_at,
                    u.full_name AS reporter_name, u.email AS reporter_email,
                    l.title AS listing_title, s.full_name AS seller_name
             FROM vitrine_reports r
             LEFT JOIN users u ON u.id = r.reporter_id
             LEFT JOIN vitrine_listings l ON l.id = r.listing_id
             LEFT JOIN users s ON s.id = r.seller_id
             {$where}
             ORDER BY r.created_at DESC, r.id DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);
        /** @var list<\stdClass> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_OBJ) ?: [];
        return $rows;
    }
}
