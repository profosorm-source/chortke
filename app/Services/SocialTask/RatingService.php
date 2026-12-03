<?php

declare(strict_types=1);

namespace App\Services\SocialTask;

use Core\Database;

/**
 * RatingService — مدیریت نظرات و امتیازات تسک‌های شبکه اجتماعی (admin facing)
 *
 * 🛡️ FIX (S-M review round 8-e): صف نظرات ادمین قبلاً جدول `ratings` را
 * می‌خواند؛ جدول `ratings` در کل کدبیس هیچ نویسنده‌ای ندارد (همهٔ نوشتن‌های
 * واقعیِ امتیاز تسک اجتماعی توسط SocialTaskAnalyticsModel::createRating به
 * جدول `social_ratings` می‌رود) → صف همیشه خالی/گرفتار خطای ستون بود.
 * حالا منبع واقعی (`social_ratings`) با همان شکل داده‌ای که ویوهای
 * admin.social-tasks.rating-reviews* انتظار دارند خوانده و آپدیت می‌شود:
 *   stars (به‌جای rating)، reviewed_by/reviewed_at (به‌جای moderated_by/…)
 *   و execution_title از طریق پیوست social_task_executions → ads.
 */
class RatingService
{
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


    private Database $db;

    public function __construct(Database $db) {
        $this->db = $db;
    }

    /** @return list<\stdClass> */
    public function getPendingReviews(int $limit, int $offset): array
    {
        return $this->db->query(
            "SELECT sr.*, u.full_name as rater_name, u.email as rater_email,
                    rated.full_name as rated_name, sa.title as execution_title
             FROM social_ratings sr
             LEFT JOIN users u ON u.id = sr.rater_id
             LEFT JOIN users rated ON rated.id = sr.rated_id
             LEFT JOIN social_task_executions ste ON ste.id = sr.execution_id
             LEFT JOIN ads sa ON sa.id = ste.ad_id
             WHERE sr.status = 'pending'
             ORDER BY sr.created_at DESC LIMIT ? OFFSET ?",
            [$limit, $offset]
        )->fetchAll(\PDO::FETCH_OBJ) ?: [];
    }

    /** @return array<string, mixed> */
    public function getReviewStats(): array
    {
        $row = $this->toObject($this->db->fetch(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected
             FROM social_ratings"
        ));
        return [
            'total' => (int)($row->total ?? 0),
            'pending' => (int)($row->pending ?? 0),
            'approved' => (int)($row->approved ?? 0),
            'rejected' => (int)($row->rejected ?? 0),
            'pending_reviews' => (int)($row->pending ?? 0),
            'approved_reviews' => (int)($row->approved ?? 0),
            'rejected_reviews' => (int)($row->rejected ?? 0),
        ];
    }

    public function getReviewById(int $id): ?object
    {
        return $this->db->fetch(
            "SELECT sr.*, u.full_name as rater_name, u.email as rater_email,
                    rated.full_name as rated_name, sa.title as execution_title
             FROM social_ratings sr
             LEFT JOIN users u ON u.id = sr.rater_id
             LEFT JOIN users rated ON rated.id = sr.rated_id
             LEFT JOIN social_task_executions ste ON ste.id = sr.execution_id
             LEFT JOIN ads sa ON sa.id = ste.ad_id
             WHERE sr.id = ?",
            [$id]
        ) ?: null;
    }

    /** @return array<string, mixed> */
    public function moderateReview(int $reviewId, string $status, int $adminId): array
    {
        if (!in_array($status, ['approved', 'rejected'], true)) {
            return ['success' => false, 'message' => 'وضعیت نامعتبر'];
        }
        $this->db->query(
            // وضعیت/ستون‌های واقعی جدول social_ratings (enum: pending/approved/rejected)
            "UPDATE social_ratings SET status = ?, reviewed_by = ?, reviewed_at = NOW(), updated_at = NOW() WHERE id = ?",
            [$status, $adminId, $reviewId]
        );
        return ['success' => true, 'message' => 'نظر با موفقیت ' . ($status === 'approved' ? 'تأیید' : 'رد') . ' شد'];
    }
}
