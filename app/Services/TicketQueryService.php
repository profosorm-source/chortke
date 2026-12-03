<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ticket;
use Core\Database;

class TicketQueryService
{


    private Ticket $ticketModel;
    private Database $db;

    public function __construct(
        Database $db,
        Ticket $ticketModel
    ) {
        $this->db = $db;
        $this->ticketModel = $ticketModel;
    }

    /** @return list<\stdClass> */
    public function getUserTickets(int $userId, ?string $status = null, int $page = 1, int $perPage = 20): array
    {
        return $this->ticketModel->getUserTickets($userId, $status, $page, $perPage);
    }

    /** @return list<\stdClass> */
    public function getCategories(bool $activeOnly = true): array
    {
        // 🛡️ FIX-S30-18 (R77): پیش‌فرض فقط دسته‌های فعال — دسته‌های غیرفعال دیگر
        // به فرم کاربر/API سرریز نمی‌شوند ($activeOnly=false فقط برای ادمین).
        // 🛡️ FIX-T30-27 (تکمیل، بازبینی نهایی): fallback ساختگی حذف شد — قبلاً جدولِ
        // خالی، دو دستهٔ غیرواقعی «پشتیبانی فنی/امور مالی» به فرم می‌داد و ثبت
        // همان فرم با «دسته‌بندی معتبر نیست» رد می‌شد (کاربر گیر می‌کرد). جدول
        // خالی = فهرست خالی؛ فرم‌ها خودشان حالت «دسته‌ای تعریف نشده» را نشان
        // می‌دهند و seed نصب، حالت عادی است.
        $sql = $activeOnly
            ? "SELECT * FROM ticket_categories WHERE is_active = 1 ORDER BY id ASC"
            : "SELECT * FROM ticket_categories ORDER BY id ASC";
        return $this->db->fetchAll($sql) ?: [];
    }

    /** @return list<\stdClass> */
    public function quickSearchTickets(string $term, ?int $userId = null, int $limit = 5): array
    {
        // P2-4 FIX (P2 queue — subbatch-2 audit): پارامترهای اسکوپ و limit
        // نادیده گرفته می‌شدند — جستجوی سریع، تیکت‌های «همهٔ» کاربران را با
        // full_name/email برمی‌گرداند (نشتی PII). اسکوپ اجباری: admin
        // (userId=null) سراسری؛ کاربر عادی فقط تیکت‌های خودش.
        $limit = max(1, min(20, $limit));
        // FIX-R15C: کاراکترهای wildcard LIKE (% و _ و \) escape می‌شوند — قبلاً ترم
        // خام داخل pattern می‌رفت؛ «%» در ورودی = match همه (نتایج غیرواقعی/دورزدن فیلتر).
        $escapedTerm = addcslashes($term, "\\%_");
        $sql = "SELECT t.*, u.full_name, u.email
                FROM tickets t
                LEFT JOIN users u ON u.id = t.user_id
                WHERE t.subject LIKE ?";
        $params = ['%' . $escapedTerm . '%'];
        if ($userId !== null) {
            $sql .= " AND t.user_id = ?";
            $params[] = $userId;
        }
        $sql .= " ORDER BY t.created_at DESC LIMIT " . $limit;

        return $this->db->fetchAll($sql, $params) ?: [];
    }
}
