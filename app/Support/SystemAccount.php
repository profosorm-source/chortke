<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Settings\AppSettings;
use Core\Database;

/**
 * 🛡️ FIX-CH03 (گزارش بخش‌های ۸-۴۰): حل‌کنندهٔ واحد «کاربر سیستمی» برای
 * رکوردهای حسابداریِ بدون کنشگر انسانی.
 *
 * پیشینه: سه مسیر job مقدار sentinel صفر را در transactions.user_id می‌نوشتند،
 * درحالی‌که transactions.user_id قید FK به users(id) دارد و هیچ کاربر id=0
 * وجود ندارد ⇒ هر اجرای زمان‌بندی‌شدهٔ تسویه (سود سرمایه‌گذاری / prediction)
 * هنگام ثبت leg حسابداری با خطای FK شکست می‌خورد و کل تراکنش rollback می‌شد.
 *
 * قرارداد fail-closed:
 *  - شناسه از تنظیم «system_admin_user_id» خوانده می‌شود (پیش‌فرض کاتالوگ: 1).
 *  - وجود ردیف کاربر و active بودن آن الزامی است؛ در غیر این صورت exception
 *    صریح پرتاب می‌شود — بدون هیچ side-effect مالی.
 *  - نتیجه در هر پردازه یک‌بار memo می‌شود (jobs طولانی هزینهٔ کمی دارند).
 */
final class SystemAccount
{
    /** @var array<string, int>|null */
    private static ?array $memo = null;

    public static function resolveAdminId(Database $db, AppSettings $settings): int
    {
        $cacheKey = 'admin:' . spl_object_id($db) . ':' . spl_object_id($settings);
        if (self::$memo !== null && isset(self::$memo[$cacheKey])) {
            return self::$memo[$cacheKey];
        }

        $raw = $settings->get('system_admin_user_id', '1');
        $id = is_scalar($raw) ? (int)(string)$raw : 0;
        if ($id <= 0) {
            throw new \Core\Exceptions\ApplicationException(
                'تنظیم system_admin_user_id معتبر نیست (باید شناسهٔ مثبت کاربر سیستمی باشد) — ثبت تراکنش حسابداری رد شد.'
            );
        }

        $row = $db->fetch("SELECT id, status FROM users WHERE id = ? LIMIT 1", [$id]);
        if ($row === null || (string)($row->status ?? '') !== 'active') {
            throw new \Core\Exceptions\ApplicationException(
                "کاربر سیستمی (system_admin_user_id={$id}) یافت نشد یا active نیست — ثبت تراکنش حسابداری fail-closed رد شد."
            );
        }

        self::$memo[$cacheKey] = $id;
        return $id;
    }

    /**
     * کنشگر حسابداری: اگر caller شناسهٔ انسانی معتبر داد همان استفاده می‌شود؛
     * در غیر این صورت (۰/منفی) به کاربر سیستمی fail-closed برمی‌گردیم.
     */
    public static function effectiveAdminId(int $adminId, Database $db, AppSettings $settings): int
    {
        return $adminId > 0 ? $adminId : self::resolveAdminId($db, $settings);
    }
}
