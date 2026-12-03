<?php

namespace App\Controllers\Admin;

use App\Services\AdminDashboard\AdminDashboardService;
use App\Controllers\Admin\BaseAdminController;

class DashboardController extends BaseAdminController
{
    private AdminDashboardService $dashboardService;

    public function __construct(AdminDashboardService $dashboardService, ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->dashboardService = $dashboardService;
    }

    // ══════════════════════════════════════════════════════════
    // FIX-X112: ریدایرکت /admin → /admin/dashboard (مهاجرت از closure
    // در routes/admin.php؛ عین رفتار قبلی: بدون middleware، فقط redirect)
    //
    // 🛡️ FIX-S9-19 (گزارش بخش ۹): خروج با Response رسمی به‌جای header()+exit
    // — قبلاً از چرخهٔ Response (هدرهای امنیتی اپ) عبور نمی‌کرد و در Worker
    // بلندمدت exit می‌توانست پروسه را بکشد.
    // ══════════════════════════════════════════════════════════
    public function redirectToPanel(): void
    {
        $response = new \Core\Response();
        $response->redirect(url('/admin/dashboard'));
        $response->send();
    }

    // ══════════════════════════════════════════════════════════
    // صفحه اصلی داشبورد
    // ══════════════════════════════════════════════════════════

   public function index(): void
{
    $userId = (int)$this->userId();
    if ($userId <= 0) {
        $this->session->setFlash('error', 'لطفاً وارد شوید.');
        redirect('/admin/login');
    }

    // FIX-T3 / M-12 (بخش ۳۲): دکمه «بروزرسانی» داشبورد — GET دیگر کش مشترک
    // (fresh+stale) را flush نمی‌کند (تغییر state بدون CSRF بود و با P/R
    // لینک برشدار می‌شد). اکنون فقط خواندن کش fresh برای همین درخواست رد
    // می‌شود و بازسازی مستقیم از دیتابیس انجام می‌شود — بدون هیچ write/flushی
    // (flush مخرب → refreshStats() فقط از مسیر POST/CSRF آینده).
    // X161: خواندن ورودی از لایهٔ Request (نه superglobal خام).
    $bypassCache = str_value($this->request->get('refresh') ?? '') === '1';
    if ($bypassCache) {
        $this->session->setFlash('success', 'آمار داشبورد همین حالا از دیتابیس بازسازی شد.');
    }

    try {
        $data = $this->dashboardService->getDashboardData($userId, $bypassCache);
    } catch (\Throwable $e) {
        $this->logger->error('admin.dashboard.index.failed', [
            'channel' => 'admin',
            'error' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);
        // M-12 (بخش ۳۲): ریدایرکت به /admin/login حلقهٔ بی‌نهایت می‌ساخت —
        // showLogin ادمینِ واردشده را به /admin/dashboard برمی‌گرداند. اکنون
        // صفحهٔ داشبورد با دادهٔ جزئی/خالی رندر می‌شود و فلش error از طریق
        // flash.js (هم‌الگوی سایر کنترلرهای ادمین) به‌عنوان بنر خطا نمایش
        // داده می‌شود؛ ویو همهٔ کلیدها را با ?? تحمل می‌کند.
        $this->session->setFlash('error', 'خطا در دریافت اطلاعات داشبورد — داده‌ها ممکن است ناقص باشند.');
        $data = [];
    }

    $data = is_array($data) ? $data : [];

    $currentUser = $data['currentUser'] ?? [];
    $fullName = is_array($currentUser) && trim((string)($currentUser['full_name'] ?? '')) !== ''
        ? (string)$currentUser['full_name']
        : 'مدیر';

    // 🛡️ Task 4-c (یافتهٔ ۵): هیچ سرویسی currentUser را برنمی‌گرداند → خوش‌آمد
    // همیشه «مدیر» بود. نام واقعی از همان helper auth() که view composer برای
    // currentUser عمومی می‌گذارد (user_id سشن ادمین) خوانده می‌شود؛ «مدیر» فقط
    // fallback می‌ماند.
    try {
        $adminUser = \auth();
        if (is_object($adminUser) && trim(str_value($adminUser->full_name ?? '')) !== '') {
            $fullName = (string)$adminUser->full_name;
        }
    } catch (\Throwable $adminNameError) {
        // نام نمایشی فقط fallback است — داشبورد به‌خاطر نام نمی‌شکند
    }

    $this->view('admin/dashboard', [
        'title' => 'داشبورد مدیریت',
        'stats' => $data['stats'] ?? [],
        'chartData' => $data['chartData'] ?? [],
        'recentUsers' => $data['recentUsers'] ?? [],
        'pendingWithdrawalsList' => $data['pendingWithdrawalsList'] ?? [],
        'recentActivities' => $data['recentActivities'] ?? [],
        'adminAccessLog' => $data['adminAccessLog'] ?? [],
        'user' => is_array($currentUser) ? $currentUser : [],
        'fullName' => $fullName,
    ]);
}

    // ══════════════════════════════════════════════════════════
    // GET /admin/dashboard/recent-activity
    // پارامترها: ?type=all&limit=20&page=1
    // ══════════════════════════════════════════════════════════

    public function recentActivity(): void
    {
        $type = trim(str_value($this->request->str('type', 'all')));
        $page  = max($this->request->int('page', 1), 1);

        // 🛡️ Task 4-c (یافتهٔ ۶): clamp پایینِ limit — قبلاً ?limit=-5 به
        // min(-5,100)=-5 می‌رسید → LIMIT -5 → خطای SQL که به JSON خالی فرومی‌ریخت.
        $limit = max(1, min($this->request->int('limit', 20), 100));

        // 🛡️ Task 4-c (یافتهٔ ۶): type فقط 'all' یا یکی از نوع‌های واقعیِ موجود
        // در آمار by_type است؛ مقدار نامعتبر → 'all' (به‌جای فیلتر بی‌نتیجه).
        if ($type !== 'all') {
            try {
                $probe = $this->dashboardService->getRecentActivity('all', 1, 1);
                $knownTypes = array_keys(
                    is_array($probe['stats']['by_type'] ?? null) ? $probe['stats']['by_type'] : []
                );
                if (!\in_array($type, $knownTypes, true)) {
                    $type = 'all';
                }
            } catch (\Throwable $typeProbeError) {
                $type = 'all';
            }
        }

        try {
    $result = $this->dashboardService->getRecentActivity($type, $limit, $page);

    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'data' => $result['items'],
        'stats' => $result['stats'],
        'page' => $page,
        'limit' => $limit,
    ], JSON_UNESCAPED_UNICODE);

} catch (\Throwable $e) {
    $this->logger->error('admin.dashboard.recent_activity.failed', [
        'channel' => 'admin',
        'type' => $type,
        'limit' => $limit ?? null,
        'page' => $page ?? null,
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);

    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'خطا در دریافت فعالیت‌ها'], JSON_UNESCAPED_UNICODE);
}
    }

    // ══════════════════════════════════════════════════════════
    // GET /admin/dashboard/system-status
    // ══════════════════════════════════════════════════════════

    public function systemStatus(): void
    {
        try {
    $raw = $this->dashboardService->getSystemStatus();

    // Restructure for dashboard.js compatibility
    $data = [
        'resources'  => [
            'cpu'  => $raw['cpu']  ?? [],
            'ram'  => $raw['ram']  ?? [],
            'disk' => $raw['disk'] ?? [],
            'gpu'  => $raw['gpu']  ?? ['available' => false],
        ],
        'database'   => $raw['database']   ?? [],
        'uptime'     => $raw['uptime']     ?? 'نامشخص',
        'queues'     => $raw['queues']     ?? [],
        'services'   => $raw['services']   ?? [],
        'cron_jobs'  => $raw['cron_jobs']  ?? [],
        'payment_gates' => $raw['payment_gates'] ?? [],
        'email_queue'=> $raw['email_queue'] ?? [],
    ];

    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);

} catch (\Throwable $e) {
    $this->logger->error('admin.dashboard.system_status.failed', [
        'channel' => 'admin',
        'error' => $e->getMessage(),
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);

    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'خطا در دریافت وضعیت سیستم'], JSON_UNESCAPED_UNICODE);
}
    }
}
