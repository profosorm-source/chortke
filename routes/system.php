<?php

/**
 * مسیرهای سیستمی ادمین — Cron، Email Queue، Cache، API Tokens، Debug
 */

use App\Middleware\AuthMiddleware;
use App\Middleware\AdminMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\AdminPermissionGuard;
use App\Controllers\Admin\CronController;
use App\Controllers\Admin\EmailQueueController;
use App\Controllers\Admin\ApiTokenAdminController;
use App\Controllers\Admin\CacheAdminController;
use App\Controllers\DebugController;

use App\Middleware\CSRFMiddleware;

// FIX-S16-1: زنجیرهٔ $admin هم‌تراز routes/admin.php شد — قبلاً فقط Auth+Admin+CSRF بود و
// AdminPermissionGuard اجرا نمی‌شد؛ درحالی‌که تصمیم ثبت‌شدهٔ ممیزی S12 (config/admin_permissions.php)
// صراحتاً بر deny-by-default همین گارد برای ۴ کنترلر سیستمی (Cron/Cache/ApiToken/EmailQueue)
// تکیه داشت ⇒ هر ادمینِ غیرسوپر می‌توانست توکن API باطل کند، صف ایمیل را دوباره بفرستد و
// کلید دلخواه کش را حذف کند. RateLimit:30,1 هم مثل admin.php.
// FIX-S19-2 (پین بازبینی): تعریف تک‌خطی می‌ماند — تعریف چندخطی، resolve متغیرهای
// گروهی گارد پین S19 (resolveMiddlewareVariables) را می‌شکند و CSRF-route-scan فالس‌پازیو می‌شود.
// DebugController (فقط وقتی app.debug) هم نگاشت‌نشده است ⇒ با گارد، برای غیرسوپر deny می‌شود
// (هم‌راستا با موضع M-10؛ dump جدول مسیرها اطلاعاتی حساس است).
$admin      = [AuthMiddleware::class, AdminMiddleware::class, CSRFMiddleware::class, RateLimitMiddleware::class . ':30,1', AdminPermissionGuard::class];
$adminRead  = [AuthMiddleware::class, AdminMiddleware::class, AdminPermissionGuard::class];   // برای GET های debug بدون CSRF
$r          = app()->router;

// ── Debug (فقط ادمین — در production باید APP_DEBUG=false باشد) ──────────
if ((bool) config('app.debug', false)) {
    $r->get('/admin/debug/router', [DebugController::class, 'router'], $adminRead);
}

// ── Cron ──────────────────────────────────────────────────────────────────
$r->get('/admin/cron',      [CronController::class, 'index'], $admin);
$r->post('/admin/cron/run', [CronController::class, 'run'],   $admin);

// ── صف ایمیل ─────────────────────────────────────────────────────────────
$r->get('/admin/email-queue',               [EmailQueueController::class, 'index'],       $admin);
$r->post('/admin/email-queue/process',      [EmailQueueController::class, 'process'],     $admin);
$r->post('/admin/email-queue/retry-failed', [EmailQueueController::class, 'retryFailed'], $admin);
$r->post('/admin/email-queue/{id}/retry',   [EmailQueueController::class, 'retry'],       $admin);

// ── توکن‌های API (ادمین) ──────────────────────────────────────────────────
$r->get('/admin/api-tokens',                 [ApiTokenAdminController::class, 'index'],         $admin);
$r->post('/admin/api-tokens/{id}/revoke',    [ApiTokenAdminController::class, 'revoke'],        $admin);
$r->post('/admin/api-tokens/{id}/renew',     [ApiTokenAdminController::class, 'renew'],         $admin);
$r->post('/admin/api-tokens/revoke-expired', [ApiTokenAdminController::class, 'revokeExpired'], $admin);

// ── Cache ─────────────────────────────────────────────────────────────────
$r->get('/admin/cache',         [CacheAdminController::class, 'index'],  $admin);
$r->post('/admin/cache/clear',  [CacheAdminController::class, 'clear'],  $admin);
$r->post('/admin/cache/forget', [CacheAdminController::class, 'forget'], $admin);
$r->post('/admin/cache/reset-circuit-breaker', [CacheAdminController::class, 'resetCircuitBreaker'], $admin);

// ── Health metrics (authenticated) ─────────────────────────────────
// FIX-R19-A8-8: /admin/health فقط Auth+Admin بود و از RBAC deny-by-default عبور می‌کرد —
// زنجیرهٔ کامل $admin (شامل AdminPermissionGuard + RateLimit:30,1) مثل سایر مسیرهای همین فایل.
// نگاشت مجوز در config/admin_permissions.php → 'MetricsController' (default: database.view،
// هم‌تراز DatabaseHealthController مجاور).
$r->get('/admin/health', [\App\Controllers\MetricsController::class, 'health'], $admin);
