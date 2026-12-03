<?php

declare(strict_types=1);

namespace App\Policies;

/**
 * RolePolicy - سیاست متمرکز نقش‌ها و دسترسی‌ها
 *
 * 🛡️ FIX-S9-18 (گزارش بخش ۹): مرجعِ واحدِ «سلسله‌مراتبِ نقش» — قبل از این
 * سه تعریفِ ناسازگار وجود داشت: (۱) ثابتِ مردهٔ ROLES با رتبهٔ غلط
 * (support=4 بالاتر از super_admin=3!)، (۲) نقشهٔ محلیِ UserService،
 * (۳) hardcodeهای FeatureFlagPolicy. اکنون roleLevel() مرجعِ واحد است:
 * user=0، support=0، admin=1، super_admin=2 (هم‌قرارداد با گارد AuthService).
 * ثابتِ مردهٔ ROLES (صفر مصرف‌کننده — grep-proof) حذف شد.
 * این فایل اکنون declare(strict_types=1) دارد و LF است (هم‌سبک بقیهٔ پروژه).
 */
class RolePolicy
{
    public const ADMIN_ROLES = ['admin', 'super_admin', 'support'];

    public const FULL_ADMIN_ROLES = ['admin', 'super_admin'];

    /**
     * رتبهٔ نقش در سلسله‌مراتب (منبع واحد — FIX-S9-18).
     * نقشِ ناشناخته/حذف‌شده رتبهٔ ۰ می‌گیرد (fail-closed).
     */
    public static function roleLevel(string $role): int
    {
        return match ($role) {
            'admin' => 1,
            'super_admin' => 2,
            // support هم‌ترازِ user در سلسله‌مراتبِ اعطای نقش است
            // (همان قرارداد نقشهٔ قبلی UserService و گارد AuthService).
            default => 0,
        };
    }

    /**
     * آیا نقش admin است (شامل support)
     */
    public static function isAdmin(string $role): bool
    {
        return in_array($role, self::ADMIN_ROLES, true);
    }

    /**
     * آیا نقش admin کامل است (بدون support)
     */
    public static function isFullAdmin(string $role): bool
    {
        return in_array($role, self::FULL_ADMIN_ROLES, true);
    }
}
