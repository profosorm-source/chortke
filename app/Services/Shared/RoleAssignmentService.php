<?php

declare(strict_types=1);

namespace App\Services\Shared;

use Core\Database;
use App\Contracts\LoggerInterface;
use App\Middleware\PermissionMiddleware;

/**
 * RoleAssignmentService — 🛡️ FIX-S9-01 (گزارش بخش ۹): تک‌منبعِ نوشتنِ نقشِ اصلی
 * ---------------------------------------------------------------------------------
 * مشکل ریشه‌ای: نقش کاربر در سه‌جا نگهداری می‌شد (users.role، users.role_id،
 * pivot user_roles) و فقط مایگریشن 2026_08_08_0001 یک‌بار pivot را backfill
 * کرده بود (کامنت CRITICAL خودِ مایگریشن). هیچ کدی بعد از آن همگام نمی‌کرد:
 *   · registerAdminUser و ویرایش کاربر ادمین فقط users.role را می‌نوشتند؛
 *   · نتیجه: ادمینِ تازه‌ساخت hasPermission=false می‌گرفت (403 همه‌جا) و
 *     تنزلِ نقش، ردیف pivot قدیمی را نگه می‌داشت (پرخطر از منظر امنیت).
 *
 * قرارداد این سرویس:
 *   · «pivot user_roles» منبعِ مجوزِ ریزدانه است؛ users.role برچسبِ مشتق‌شدهٔ
 *     نقشِ اصلی؛ users.role_id هم اکنون همیشه با role واقعی همگام می‌ماند
 *     (خواننده‌های آن: Role::allRoles/getUserCount/User::findIdsByRoleId).
 *   · همهٔ نوشتن‌ها در «یک تراکنش» روی همان اتصال singleton Database انجام
 *     می‌شوند (همان اتصالی که Modelها مصرف می‌کنند).
 *   · پس از commit، کشِ مجوزِ Redis کاربر (user_permissions:{id}) باطل می‌شود.
 *   · نقش‌های غیرادمین (user) ردیف pivot ندارند — هم‌راستا با backfill مایگریشن
 *     (فقط admin/super_admin/support backfill شدند) و اینکه role 'user' صفر
 *     مجوزِ ریزدانه دارد.
 *   · ردیف‌های pivot نقش‌های «ثانویه» (نقش‌های دیگر غیر از نقشِ اصلی) دست‌نخورده
 *     می‌مانند؛ فقط نقشِ اصلیِ قبلی برداشته می‌شود.
 */
class RoleAssignmentService
{
    /** نقش‌هایی که مجوزِ ریزدانهٔ pivot دارند و باید در user_roles باشند */
    public const PIVOT_ROLES = ['admin', 'super_admin', 'support'];

    /** قرارداد enum نقش — منبع واحد با UserService::registerAdminUser */
    public const VALID_ROLES = ['user', 'support', 'admin', 'super_admin'];

    private Database $db;
    private LoggerInterface $logger;

    public function __construct(Database $db, LoggerInterface $logger)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * همگام‌سازی کاملِ نقشِ اصلی کاربر با هدف $newRole (تراکنشی).
     *
     * users.role + users.role_id + ردیف pivot نقشِ اصلی را در یک تراکنش
     * همگام می‌کند و کش مجوز را باطل می‌کند. Idempotent است.
     *
     * @param int    $userId  شناسهٔ کاربر
     * @param string $newRole نقشِ هدف (user/support/admin/super_admin)
     * @param int    $actorId ادمینِ عامل (برای granted_by و ممیزی)
     */
    public function syncPrimaryRole(int $userId, string $newRole, int $actorId = 0): bool
    {
        try {
            $this->db->beginTransaction();
            $ok = $this->syncPrimaryRoleInTx($userId, $newRole, $actorId);
            $this->db->commit();
            return $ok;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('rbac.sync_primary_role.failed', [
                'user_id'   => $userId,
                'new_role'  => $newRole,
                'error'     => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            return false;
        }
    }

    /**
     * هستهٔ همگام‌سازی «بدونِ مدیریتِ تراکنش» — برای استفاده در تراکنشِ والدِ
     * فراخواننده (مثل UserService::updateUser داخل runWithRetry). شکست =
     * استثنا تا کلِ تراکنشِ والد rollback شود (بدونِ نوشتنِ ناقص).
     *
     * @throws \Throwable روی خطای DB
     */
    public function syncPrimaryRoleInTx(int $userId, string $newRole, int $actorId = 0): bool
    {
        if (!in_array($newRole, self::VALID_ROLES, true)) {
            throw new \InvalidArgumentException("نقش نامعتبر: {$newRole}");
        }
        if ($userId <= 0) {
            throw new \InvalidArgumentException('شناسهٔ کاربر نامعتبر است.');
        }

        $current = $this->db->fetch(
            "SELECT id, role, role_id FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
            [$userId]
        );
        if ($current === null) {
            $this->logger->warning('rbac.sync_primary_role.user_missing', ['user_id' => $userId]);
            return false;
        }

        $oldRole = (string)($current->role ?? 'user');
        $oldRoleId = $current->role_id !== null ? (int)$current->role_id : null;
        $newRoleId = $this->resolveRoleId($newRole);
        if ($newRoleId === null) {
            // نقشِ هدف در roles وجود ندارد — fail-closed (بدون نوشتن ناقص)
            $this->logger->error('rbac.sync_primary_role.target_role_missing', [
                'user_id' => $userId,
                'role'    => $newRole,
            ]);
            return false;
        }

        // Idempotency: اگر همه‌چیز همگام است، فقط کش را تازه کن
        if ($oldRole === $newRole && $oldRoleId === $newRoleId && $this->hasPivotRow($userId, $newRoleId) === ($newRole !== 'user')) {
            $this->refreshUserCache($userId);
            return true;
        }

        $this->applyRoleWrites($userId, $oldRole, $oldRoleId, $newRole, $newRoleId, $actorId);

        $this->refreshUserCache($userId);

        $this->logger->activity('rbac.primary_role_synced', 'همگام‌سازی نقش اصلی کاربر (FIX-S9-01)', $actorId, [
            'user_id'   => $userId,
            'old_role'  => $oldRole,
            'new_role'  => $newRole,
            'role_id'   => $newRoleId,
        ]);

        return true;
    }

    /**
     * بدنهٔ نوشتن‌های همگام‌سازی (بدون begin/commit) — توسط هر دو مسیر
     * tx-دار و InTx استفاده می‌شود.
     */
    private function applyRoleWrites(int $userId, string $oldRole, ?int $oldRoleId, string $newRole, int $newRoleId, int $actorId): void
    {
            // ① ستون‌های users (برچسب + شناسهٔ نقشِ اصلی)
            $this->db->query(
                "UPDATE users SET role = ?, role_id = ?, updated_at = NOW() WHERE id = ?",
                [$newRole, $newRoleId, $userId]
            );

            // ② برداشتنِ pivot نقشِ اصلیِ قبلی (تنزل/تغییر نقش؛ نه نقش‌های ثانویه)
            if ($oldRoleId !== null && $oldRoleId !== $newRoleId) {
                $this->db->query(
                    "DELETE FROM user_roles WHERE user_id = ? AND role_id = ?",
                    [$userId, $oldRoleId]
                );
            }
            // نگاشتِ قدیمیِ role-id غلط (role_id ست شده اما به نقشِ فعلی نمی‌خورد)
            // هم باید برداشته شود — وگرنه مجوزِ نقشِ قدیمی باقی می‌ماند.
            if ($oldRole !== $newRole) {
                $this->db->query(
                    "DELETE ur FROM user_roles ur
                     INNER JOIN roles r ON r.id = ur.role_id
                     WHERE ur.user_id = ? AND r.slug = ?",
                    [$userId, $oldRole]
                );
            }

            // ③ افزودن pivot نقشِ جدید (فقط نقش‌های دارایِ مجوزِ ریزدانه)
            if (in_array($newRole, self::PIVOT_ROLES, true)) {
                $this->db->query(
                    "INSERT IGNORE INTO user_roles (user_id, role_id, granted_by, granted_at) VALUES (?, ?, ?, NOW())",
                    [$userId, $newRoleId, $actorId > 0 ? $actorId : null]
                );
            }
    }

    /**
     * اطمینان از همگام‌بودن role_id و pivot با users.roleِ فعلی (بدون تغییر role).
     * برای registerAdminUser (کاربر تازه‌ساخته‌شده) و دستور reconcile.
     */
    public function ensurePivotForPrimary(int $userId, int $actorId = 0): bool
    {
        $user = $this->db->fetch(
            "SELECT id, role, role_id FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1",
            [$userId]
        );
        if ($user === null) {
            return false;
        }

        $role = (string)($user->role ?? 'user');
        if (!in_array($role, self::VALID_ROLES, true)) {
            return false;
        }

        $roleId = $this->resolveRoleId($role);
        if ($roleId === null) {
            $this->logger->warning('rbac.ensure_pivot.role_missing', ['user_id' => $userId, 'role' => $role]);
            return false;
        }

        $needsRoleId = ((int)($user->role_id ?? 0)) !== $roleId;
        $shouldPivot = in_array($role, self::PIVOT_ROLES, true);
        $hasPivot = $this->hasPivotRow($userId, $roleId);

        if (!$needsRoleId && $hasPivot === $shouldPivot) {
            return true; // همگام — کاری لازم نیست
        }

        try {
            $this->db->beginTransaction();

            if ($needsRoleId) {
                $this->db->query(
                    "UPDATE users SET role_id = ?, updated_at = NOW() WHERE id = ?",
                    [$roleId, $userId]
                );
            }

            if ($shouldPivot && !$hasPivot) {
                $this->db->query(
                    "INSERT IGNORE INTO user_roles (user_id, role_id, granted_by, granted_at) VALUES (?, ?, ?, NOW())",
                    [$userId, $roleId, $actorId > 0 ? $actorId : null]
                );
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('rbac.ensure_pivot.failed', [
                'user_id' => $userId,
                'role'    => $role,
                'error'   => $e->getMessage(),
            ]);
            return false;
        }

        $this->refreshUserCache($userId);
        return true;
    }

    /**
     * آمارِ drift فعلی (بدون نوشتن) — برای دستور rbac:reconcile-roles.
     *
     * @return array{checked: int, role_id_missing: int, pivot_missing: int, pivot_stale: int, orphan_role: int}
     */
    public function driftReport(): array
    {
        $stats = ['checked' => 0, 'role_id_missing' => 0, 'pivot_missing' => 0, 'pivot_stale' => 0, 'orphan_role' => 0];

        $rows = $this->db->fetchAll(
            "SELECT u.id, u.role, u.role_id,
                    (SELECT COUNT(*) FROM user_roles ur WHERE ur.user_id = u.id) AS pivot_count,
                    (SELECT COUNT(*) FROM user_roles ur2
                       INNER JOIN roles r2 ON r2.id = ur2.role_id
                       WHERE ur2.user_id = u.id AND r2.slug = u.role) AS pivot_for_primary
             FROM users u WHERE u.deleted_at IS NULL"
        );

        foreach ($rows as $row) {
            $stats['checked']++;
            $role = (string)($row->role ?? 'user');
            $shouldPivot = in_array($role, self::PIVOT_ROLES, true);

            $resolved = $this->resolveRoleId($role);
            if ($resolved === null) {
                $stats['orphan_role']++;
                continue;
            }
            if ((int)($row->role_id ?? 0) !== $resolved) {
                $stats['role_id_missing']++;
            }
            if ($shouldPivot && (int)$row->pivot_for_primary === 0) {
                $stats['pivot_missing']++;
            }
            if (!$shouldPivot && (int)$row->pivot_count > 0) {
                // کاربرِ user با ردیف pivotِ «نقشِ user» — از backfill اشتباهی
                // (اگر روزی رخ داده باشد) — جز drift؛ نقش‌های ثانویه واقعی
                // نامشخص‌اند و به‌عمد پاک نمی‌شوند، فقط شمرده می‌شوند.
                $stats['pivot_stale']++;
            }
        }

        return $stats;
    }

    private function resolveRoleId(string $role): ?int
    {
        $id = $this->db->fetchColumn(
            "SELECT id FROM roles WHERE slug = ? AND deleted_at IS NULL AND is_active = 1 LIMIT 1",
            [$role]
        );
        $id = (int)$id;
        return $id > 0 ? $id : null;
    }

    private function hasPivotRow(int $userId, int $roleId): bool
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?",
            [$userId, $roleId]
        ) > 0;
    }

    private function refreshUserCache(int $userId): void
    {
        try {
            PermissionMiddleware::clearCache($userId);
        } catch (\Throwable $e) {
            // کش اجباری نیست — fail-open (تا ۶۰ ثانیه TTL خودش)
            $this->logger->debug('rbac.cache_refresh_failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}
