<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\LogService;
use App\Models\SentryModel;
use App\Controllers\Admin\BaseAdminController;
use Core\Database;
use Core\Queue;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;

/**
 * LogController — فقط نمایش و فیلتر گزارش‌ها
 * 
 * همه منطق در LogService است
 * این کنترلر فقط query param ها را می‌گیرد و نتیجه را نمایش می‌دهد
 */
class LogController extends BaseAdminController
{
    private LogService $logService;
    private SentryModel $sentryModel;

    public function __construct(
        LogService $logService,
        // 🧹 DI-CLEANUP (2026-08-24): SentryModel با تزریق سازنده (autowire توسط
        // Router) تأمین می‌شود — ساخت دستیِ `new SentryModel(app(...)...)` حذف شد.
        SentryModel $sentryModel,
        ?LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->logService  = $logService;
        $this->sentryModel = $sentryModel;
    }

    /**
     * داشبورد لاگ‌ها (نمای کلی)
     */
    public function index(): void
    {
        $type = $this->request->str('type', LogService::TYPE_ACTIVITY);
        $page = max(1, $this->request->int('page', 1));
        $perPage = 50;

        // 🛡️ FIX-S31-34: پارامتر type تا پیش از این خوانده می‌شد ولی به کوئری
        // نمی‌رسید (همیشه activity). حالا با سفیدلیستِ انواع شناخته‌شده فیلتر
        // واقعی به LogService::query پاس می‌شود (سرویس نوع را به جدول نگاشت می‌کند).
        $knownTypes = [LogService::TYPE_ACTIVITY, LogService::TYPE_SECURITY, LogService::TYPE_SYSTEM, LogService::TYPE_PERFORMANCE];
        $type = in_array($type, $knownTypes, true) ? $type : LogService::TYPE_ACTIVITY;

        // FIX-R15C (M#5): قبلاً هیچ ردیفی پاس داده نمی‌شد و view('admin/logs/index')
        // که از $logs می‌خواند همیشه «هیچ لاگی ثبت نشده است» نشان می‌داد.
        // ردیف‌های واقعی و صفحه‌بندی‌شده از LogService (activity_logs) پاس می‌شود —
        // همان الگوی activity().
        $result = $this->logService->query(['type' => $type], $page, $perPage);

        view('admin/logs/index', [
            'title' => 'مدیریت لاگ‌ها',
            'activeType' => $type,
            'types' => $this->getLogTypes(),
            'logs' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'perPage' => $result['perPage'],
            'totalPages' => $result['totalPages'],
        ]);
    }

    /**
     * لاگ‌های فعالیت کاربران
     */
    public function activity(): void
    {
        $filters = [
            'type' => null, // audit از AuditTrailController می‌آید
            'user_id'   => $this->request->int('user_id') ?: null,
            'action'    => $this->request->get('action'),
            'search'    => $this->request->get('search'),
            'date_from' => $this->request->get('date_from'),
            'date_to'   => $this->request->get('date_to'),
        ];

        $page = max(1, $this->request->int('page', 1));
        $perPage = 50;

        $result = $this->logService->query($filters, $page, $perPage);

        view('admin/logs/activity', [
            'title' => 'لاگ‌های فعالیت',
            'logs' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'perPage' => $result['perPage'],
            'totalPages' => $result['totalPages'],
            'filters' => $filters,
        ]);
    }

    /**
     * لاگ‌های Audit Trail
     */
    public function audit(): void
    {
        $filters = [
            'event'     => $this->request->get('event'),
            'user_id'   => $this->request->int('user_id') ?: null,
            'search'    => $this->request->get('search'),
            'date_from' => $this->request->get('date_from'),
            'date_to'   => $this->request->get('date_to'),
        ];

        $page = max(1, $this->request->int('page', 1));
        $perPage = 50;

        // FIX-X214: قبلاً type=null به LogService::query می‌رسید و بی‌سروصدا activity_logs را
        // می‌خواند (تب «بررسی» هرگز audit_trail را نشان نمی‌داد). حالا مستقیم از مدل ممیزی:
        $result = (new \App\Models\AuditTrail(db()))->getAll(
            $page,
            $perPage,
            str_value($filters['event'] ?? ''),      // 🛡️ FIX-PS-C2: buildAuditFilters '' را مثل null می‌گیرد
            $filters['user_id'],
            str_value($filters['search'] ?? ''),
            str_value($filters['date_from'] ?? ''),
            str_value($filters['date_to'] ?? '')
        );

        view('admin/logs/audit', [
            'title' => 'Audit Trail',
            'logs' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'perPage' => $perPage,
            'totalPages' => $result['totalPages'],
            'filters' => $filters,
        ]);
    }

    /**
     * لاگ‌های امنیتی
     */
    public function security(): void
    {
        $filters = [
            'type'      => LogService::TYPE_SECURITY,
            'level'     => $this->request->get('level'),
            'user_id'   => $this->request->int('user_id') ?: null,
            'search'    => $this->request->get('search'),
            'date_from' => $this->request->get('date_from'),
            'date_to'   => $this->request->get('date_to'),
        ];

        $page = max(1, $this->request->int('page', 1));
        $perPage = 50;

        $result = $this->logService->query($filters, $page, $perPage);

        view('admin/logs/security', [
            'title' => 'لاگ‌های امنیتی',
            'logs' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'perPage' => $result['perPage'],
            'totalPages' => $result['totalPages'],
            'filters' => $filters,
        ]);
    }

    /**
     * لاگ‌های سیستمی
     */
    public function system(): void
    {
        $filters = [
            'type'      => LogService::TYPE_SYSTEM,
            'level'     => $this->request->get('level'),
            'search'    => $this->request->get('search'),
            'date_from' => $this->request->get('date_from'),
            'date_to'   => $this->request->get('date_to'),
        ];

        $page = max(1, $this->request->int('page', 1));
        $perPage = 50;

        $result = $this->logService->query($filters, $page, $perPage);

        view('admin/logs/system', [
            'title' => 'لاگ‌های سیستمی',
            'logs' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'perPage' => $result['perPage'],
            'totalPages' => $result['totalPages'],
            'filters' => $filters,
        ]);
    }

    /**
     * FIX-R36-W3 (F-A15-04): متد مردهٔ show() حذف شد — هیچ مسیری به آن اشاره
     * نمی‌کند (routes/admin.php + missing.php فهرست کامل؛ صفر match) و ویویی به
     * آن لینک ندارد؛ کدِ مرده با نوشتنْ-بودن مسیر، سطح حملهٔ پنهان می‌سازد.
     */

    /**
     * پاک‌سازی لاگ‌های قدیمی
     */
    public function cleanup(): void
    {
        if ($this->request->getMethod() !== 'POST') {
            redirect('/admin/logs');
        }

        // 🛡️ FIX-S31-34: CSRF صریح (هم‌الگوی resolveError/MEDIUM-04) — حذفِ
        // تخریبی فقط با توکن معتبر؛ POST به‌تنهایی کافی نیست.
        $this->validateCsrf();

        $days = $this->request->int('days', 90);

        if ($days < 30) {
            $this->session->setFlash('error', 'حداقل 30 روز باید باقی بماند.');
            redirect('/admin/logs');
        }

        // 🛡️ FIX-S31-34: ممیویِ «قبل از» حذف — تعداد واقعی ردیف‌های قربانی +
        // پارامتر نگهداشت ثبت می‌شود تا ردِ تخریب همیشه قابل راستی‌آزمایی باشد
        // (حتی اگر حذف نیمه‌کاره بماند یا ردیف‌ها از بین بروند).
        $planned = $this->logService->countRowsBeforeCleanup($days);
        $this->auditTrail->record(
            'admin.logs.cleanup',
            null,
            ['retention_days' => $days, 'planned_deletions' => $planned],
            (int)($this->userId() ?? 0)
        );

        $results = $this->logService->cleanup($days);

        // FIX-X211: گزارش صادقانهٔ همهٔ جدول‌ها با تعداد واقعی (قبلاً فقط «۱ فعالیت» فلگ دروغین بود)
        $message = sprintf(
            'پاک‌سازی انجام شد: %d فعالیت، %d امنیتی، %d سیستمی، %d کارایی',
            int_value($results['activity_logs'] ?? 0),
            int_value($results['security_logs'] ?? 0),
            int_value($results['system_logs'] ?? 0),
            int_value($results['performance_logs'] ?? 0)
        );

        // 🛡️ FIX-S31-34: لاگ‌های امنیتی حذف‌شده پیش از حذف به
        // storage/logs/security_archive_<date>.jsonl.gz آرشیو شده‌اند (LogService).
        if (int_value($results['security_logs'] ?? 0) > 0) {
            $message .= ' — ردیف‌های امنیتی پیش از حذف آرشیو شدند.';
        }

        $this->session->setFlash('success', $message);
        redirect('/admin/logs');
    }

    /**
     * FIX-R36-W3 (F-A15-04): متد مردهٔ export() حذف شد — unrouted و بدون لینک
     * در ویوها؛ اگر روزی مسیر می‌گرف، خروجی CSV بدون خنثی‌سازیِ فرمول‌سازیِ
     * سلول (خانوادهٔ F-A11-24: پیشوند «'»/تب برای =+-@ ابتدای سلول) و snapshot
     * ۱۰هزار سطلیِ بی‌جریان می‌بود. اگر خروجی لاگ لازم شد، باید پشت writerِ
     * فرمول-امن و streaming (الگوی AdminExportController) سیم‌کشی شود.
     */

    /**
     * رفع وضعیت خطای سیستمی
     * 🛡️ Fix: Explicitly call validateCsrf and handle exception to prevent bypass (MEDIUM-04)
     */
    public function resolveError(): void
    {
        $this->validateCsrf();
        
        $id = $this->request->int('id', 0);
        if ($id <= 0) {
            $this->response->json(['success' => false, 'message' => 'شناسه لاگ نامعتبر است.'], 400);
            return;
        }

        // FIX-X208: قبلاً no-op بود ولی پیام موفقیت می‌داد (درغ). حالا واقعاً issue را در sentry_issues
        // با همان موتور سنتری حل‌شده علامت می‌زند (resolveSentryIssue).
        $adminId = (int)$this->userId();
        if ($this->sentryModel->resolveSentryIssue($id, $adminId)) {
            $this->logger->activity('system_log_resolved', "خطای #{$id} توسط ادمین حل‌شده علامت خورد", $adminId, ['issue_id' => $id]);
            $this->response->json(['success' => true, 'message' => 'خطا حل‌شده علامت خورد.']);
        } else {
            $this->response->json(['success' => false, 'message' => 'به‌روزرسانی وضعیت خطا ناموفق بود.'], 422);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE HELPERS
    // ─────────────────────────────────────────────────────────────────────────



    public function dashboard(): void
    {
        $period = $this->request->str('period', 'today');
        if (!in_array($period, ['today','yesterday','week','month'], true)) $period = 'today';

        // 🛡️ FIX-S31-34: period تا پیش از این فقط دکوراتیو بود — آمار کل‌تاریخ
        // (total_errors بی‌بازه، کندی سخت‌کد ۲۴ ساعت، مقایسهٔ 0٪ ثابت). حالا
        // پنجرهٔ واقعی + پنجرهٔ قبلیِ هم‌طول برای مقایسهٔ واقعی.
        [$from, $to, $prevFrom, $prevTo] = match ($period) {
            'yesterday' => [
                date('Y-m-d 00:00:00', strtotime('-1 day')),
                date('Y-m-d 23:59:59', strtotime('-1 day')),
                date('Y-m-d 00:00:00', strtotime('-2 days')),
                date('Y-m-d 23:59:59', strtotime('-2 days')),
            ],
            'week' => [
                date('Y-m-d H:i:s', strtotime('-7 days')), null,
                date('Y-m-d H:i:s', strtotime('-14 days')), date('Y-m-d H:i:s', strtotime('-7 days')),
            ],
            'month' => [
                date('Y-m-d H:i:s', strtotime('-30 days')), null,
                date('Y-m-d H:i:s', strtotime('-60 days')), date('Y-m-d H:i:s', strtotime('-30 days')),
            ],
            default => [ // today
                date('Y-m-d 00:00:00'), null,
                date('Y-m-d 00:00:00', strtotime('-1 day')),
                date('Y-m-d 23:59:59', strtotime('-1 day')),
            ],
        };

        $todayStats = [
            // FIX-X207: KPI از جدول مردهٔ error_logs به دادهٔ زندهٔ سنتری وصل شد
            // 🛡️ FIX-S31-34: + بازهٔ زمانی واقعی (last_seen داخل پنجره)
            'total_errors' => $this->logService->countSentryIssuesSeen($from, $to),
            'critical_errors' => $this->logService->countSentryIssuesSeen($from, $to, ['critical', 'fatal']),
            // FIX-X207: اسکیمای دوگانهٔ performance_logs — دادهٔ کندی در value (metric=request_duration_ms)
            // است نه duration_ms که همیشه NULL/صفر است. 🛡️ FIX-S31-34: کندی در پنجرهٔ انتخابی.
            'slow_requests' => $this->logService->countSlowRequests($from, $to),
            'active_alerts' => $this->sentryModel->countTableRows('system_alerts', 'is_active = 1'),
        ];
        $performanceStats = ['avg_time' => $this->logService->avgRequestDurationMs($from, $to)];
        $errorStats = ['top_errors' => $this->topErrors()];
        $activeAlerts = $this->activeAlerts();

        // 🛡️ FIX-S31-34: مقایسهٔ واقعی با پنجرهٔ قبلیِ هم‌طول (قبلاً direction ثابت down و 0٪)
        $currentErrors = (int)$todayStats['total_errors'];
        $previousErrors = $this->logService->countSentryIssuesSeen($prevFrom, $prevTo);
        $comparison = ['errors_change' => $this->compareCounts($currentErrors, $previousErrors)];

        // 🛡️ FIX-S31-34: predictions=[] (هیچ موتور پیش‌بینی‌ای وجود ندارد) حذف شد —
        // بخش مربوطه در ویو هم حذف شد؛ به‌جای پیش‌بینیِ جعلی «—» صادقانه است.
        view('admin/logs/dashboard', compact('period','todayStats','performanceStats','errorStats','activeAlerts','comparison'));
    }

    /** 🛡️ FIX-S31-34: دلتای درصدی صادقانه بین دو پنجرهٔ هم‌طول */
    private function compareCounts(int $current, int $previous): array
    {
        if ($previous <= 0) {
            // دورهٔ قبل صفر بود: رشد از صفر = ۱۰۰٪؛ هر دو صفر = بی‌تغییر
            return ['direction' => $current > 0 ? 'up' : 'down', 'percent' => $current > 0 ? 100 : 0];
        }
        $percent = (int)round(abs($current - $previous) / $previous * 100);
        return ['direction' => $current > $previous ? 'up' : 'down', 'percent' => $percent];
    }

    public function errors(): void
    {
        // FIX-X208: فهرست خطاها از جدول مردهٔ error_logs (همیشه صفر) می‌آمد. قرارداد دوگانهٔ مستندِ status():
        // مرورگر → صفحهٔ زندهٔ سنتری (Issues) | AJAX/API → JSON فهرست issues
        if (!is_ajax()) {
            redirect(url('/admin/sentry/issues'));
        }
        $page = max(1, $this->request->int('page', 1));
        $perPage = 50;
        $offset = ($page - 1) * $perPage;
        $errors = $this->sentryModel->getErrorLogs($perPage, $offset);
        $total = $this->sentryModel->countTableRows('sentry_issues');
        $this->response->json([
            'success' => true,
            'data' => $errors,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => (int)ceil($total / $perPage),
        ]);
    }

    public function errorDetails(): void
    {
        $id = $this->request->int('id', 0);
        // 🛡️ FIX-S31-34: دادهٔ واقعی به‌جای شیء ساختگی — مسیر issue
        // (sentry_issues؛ لینک‌های داشبورد) و سپس مسیر event (sentry_events).
        // پیش‌تر نبودِ رکورد، «شیء جعلی با تاریخِ همین لحظه» می‌ساخت؛
        // حالا نبودِ داده = 404 صادقانه.
        $error = $this->errorById($id);
        if ($error === null) {
            $error = $this->logService->getErrorEvent($id);
        }
        if ($error === null) {
            http_response_code(404);
            view('errors.404');
            return;
        }

        // 🛡️ FIX-S31-34: خطاهای مشابه = رویدادهای همان اثر انگشت در ۲۴ ساعت اخیر
        // از sentry_events (پیش از این از error_logs خالی با message مساوی).
        $isEventRow = isset($error->source_issue_id);
        $issueId = $isEventRow ? (int)$error->source_issue_id : $id;
        $fingerprint = $issueId > 0 ? $this->logService->getIssueFingerprint($issueId) : '';
        $similarErrors = $fingerprint !== ''
            ? $this->logService->getSimilarErrors($fingerprint, $isEventRow ? $id : 0)
            : [];

        $suggestions = [];
        view('admin/logs/error-details', compact('error','suggestions','similarErrors'));
    }

    public function notificationSettings(): void
    {
        $channels = $this->sentryModel->getNotificationChannelsForSettings();
        $rules = $this->sentryModel->getAlertRulesForSettings();
        // 🛡️ FIX-S31-30: config کانال ممکن است رمزنگاری‌شده باشد (ذخیره از
        // saveChannel با AES-256-CTR). برای نمایش، decrypt مداراگر اعمال می‌شود
        // (پاس‌دادهٔ plaintext قدیمی هم درست کار می‌کند)؛ راز‌ها (bot_token) هرگز
        // در خروجی ویو قرار نمی‌گیرند — فقط فیلدهای غیرراز (chat_id/to/url) که
        // خود ویو نمایش می‌دهد باقی می‌مانند.
        foreach ($channels as $channel) {
            if (is_object($channel) && isset($channel->config) && is_string($channel->config) && $channel->config !== '') {
                $raw = \App\Services\Sentry\Alerting\AlertDispatcher::decryptChannelConfig($channel->config);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded)) {
                    unset($decoded['bot_token'], $decoded['api_key'], $decoded['token'], $decoded['password']);
                    $channel->config = (string)json_encode($decoded, JSON_UNESCAPED_UNICODE);
                }
            }
        }
        view('admin/logs/notification-settings', compact('channels','rules'));
    }

    public function saveChannel(): void
    {
        // 🛡️ FIX-S31-34: پیاده‌سازی صادقانه — قبلاً 501/stub بود در حالی که فرمِ
        // تنظیمات به همین مسیر POST می‌کرد. CSRF اول (الگوی MEDIUM-04)، سپس
        // اعتبارسنجی با سفیدلیست‌های بسته، سپس INSERT/UPDATE واقعی.
        $this->validateCsrf();

        $channelType = strtolower(trim($this->request->str('channel_type')));
        if (!in_array($channelType, ['telegram', 'email', 'webhook', 'sms'], true)) {
            $this->failChannel('نوع کانال نامعتبر است.');
            return;
        }

        // 🛡️ FIX-S31-34: config فقط با کلیدهای allow-list هر نوع — هیچ کلید/مقدار
        // دلخواهی از فرم وارد JSON نمی‌شود.
        $config = [];
        $error = null;
        if ($channelType === 'telegram') {
            $botToken = trim($this->request->str('bot_token'));
            $chatId = trim($this->request->str('chat_id'));
            if (strlen($botToken) < 10) {
                $error = 'Bot Token نامعتبر است.';
            } elseif ($chatId === '' || !preg_match('/^-?\d+$/', $chatId)) {
                $error = 'Chat ID باید عددی باشد.';
            } else {
                $config = ['bot_token' => $botToken, 'chat_id' => $chatId];
            }
        } elseif ($channelType === 'webhook') {
            $url = trim($this->request->str('webhook_url'));
            $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?: ''));
            // https فقط — جلوگیری از SSRF/دروغ‌سازی scheme داخلی (http/file/gopher)
            if ($scheme !== 'https') {
                $error = 'آدرس Webhook فقط با https پذیرفته می‌شود.';
            } elseif (strlen($url) > 512) {
                $error = 'آدرس Webhook خیلی طولانی است.';
            } else {
                $config = ['url' => $url];
            }
        } elseif ($channelType === 'email') {
            // فرم فعلی نام email را می‌فرستد؛ to_address قرارداد ذخیره است
            $raw = trim($this->request->str('to_address'));
            $to = $raw !== '' ? $raw : trim($this->request->str('email'));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $error = 'آدرس ایمیل نامعتبر است.';
            } else {
                $config = ['to_address' => $to];
            }
        } else { // sms
            $phone = trim($this->request->str('phone'));
            if (!preg_match('/^\d{7,15}$/', $phone)) {
                $error = 'شماره پیامک نامعتبر است.';
            } else {
                $config = ['phone' => $phone];
            }
        }
        if ($error !== null) {
            $this->failChannel($error);
            return;
        }

        // alert_levels — سفیدلیست سطوح مجاز
        $levelsInput = $this->request->input('alert_levels');
        $levels = [];
        if (is_array($levelsInput)) {
            foreach ($levelsInput as $lvl) {
                if (is_string($lvl) && in_array($lvl, ['low', 'medium', 'high', 'critical', 'warning'], true)) {
                    $levels[] = $lvl;
                }
            }
        }
        if ($levels === []) {
            // بدون انتخابِ هیچ سطحی، کانال هرگز ارسال نمی‌کرد — پیش‌فرض سطوح حساس
            $levels = ['high', 'critical'];
        }

        $channelId = $this->request->int('channel_id', 0);
        $channelName = $this->request->str('channel_name');
        $savedId = $this->logService->saveNotificationChannel($channelId, $channelType, $config, $levels, $channelName, true);
        if ($savedId === null) {
            $this->failChannel('ذخیره کانال در پایگاه‌داده ناموفق بود.');
            return;
        }

        // 🛡️ FIX-S31-34: ممیوی ذخیره — فقط فراداده؛ محتوای config (bot_token راز است)
        // هرگز وارد audit نمی‌شود.
        $this->auditTrail->record(
            'admin.logs.channel_saved',
            null,
            ['channel_id' => $savedId, 'channel_type' => $channelType, 'alert_levels' => $levels],
            (int)($this->userId() ?? 0)
        );

        if (is_ajax()) {
            $this->response->json(['success' => true, 'message' => 'کانال اعلان ذخیره شد.', 'channel_id' => $savedId]);
            return;
        }
        $this->session->setFlash('success', 'کانال اعلان ذخیره شد.');
        redirect(url('/admin/logs/notification-settings'));
    }

    /** 🛡️ FIX-S31-34: پاسخ خطای فرم کانال — JSON برای AJAX، فلش+ریدایرکت برای فرم عادی */
    private function failChannel(string $message): void
    {
        if (is_ajax()) {
            $this->response->json(['success' => false, 'message' => $message], 422);
            return;
        }
        $this->session->setFlash('error', $message);
        redirect(url('/admin/logs/notification-settings'));
    }

    public function testChannel(): void
    {
        // 🛡️ FIX-S31-34: تستِ صادقانه — اعتبارسنجیِ ارزانِ محلی روی کانال ذخیره‌شده.
        // هیچ فراخوانی شبکه انجام نمی‌شود (جلوگیری از SSRF/هزینه)؛ نتیجهٔ
        // «checked_locally» گویای ماهیت تست است، نه «موفق» جعلی.
        $this->validateCsrf();

        $channelId = $this->request->int('channel_id', 0);
        $channel = $this->logService->getNotificationChannel($channelId);
        if ($channel === null) {
            $this->response->json(['success' => false, 'message' => 'کانال یافت نشد.'], 404);
            return;
        }

        // 🛡️ FIX-S31R3 (N1 — تصمیم کارفرما به رفع): کانفیگ کانال از saveChannel
        // (FIX-S31-30 + T32-2) به‌صورت رمزنگاری‌شده (v2/legacy AES-256-CTR) ذخیره
        // می‌شود — json_decode خامِ ciphertext هرگز آرایهٔ معتبر نمی‌داد ⇒ تستِ
        // هر کانالِ ذخیره‌شده همیشه با «Bot Token خیلی کوتاه است» شکست می‌خورد
        // (رگرسیون S31-30 روی مسیر تست). حالا ابتدا decrypt مداراگر (v2
        // سخت‌گیر + legacy تحمل‌پذیر — همان قرارداد notificationSettings:424) و
        // سپس اعتبارسنجی؛ شکست رمزگشایی با پیام صادقانه گزارش می‌شود.
        $rawConfig = str_value($channel->config);
        $type = strtolower(str_value($channel->channel_type));
        $problems = [];
        if ($rawConfig === '') {
            $problems[] = 'کانفیگ کانال خالی است — کانال را ویرایش و دوباره ذخیره کنید.';
            $config = [];
        } else {
            $decrypted = \App\Services\Sentry\Alerting\AlertDispatcher::decryptChannelConfig($rawConfig);
            $config = json_decode($decrypted, true);
            if (!is_array($config)) {
                // تحمل plaintext میراثی (ردیف‌های قبل از S31-30): decrypt همان
                // ورودی را بازمی‌گرداند و decode اول موفق می‌شود؛ این شاخه فقط
                // ردیفِ خراب/تامپر/کلید-چرخیده است.
                $fallback = json_decode($rawConfig, true);
                if (is_array($fallback)) {
                    $config = $fallback;
                } else {
                    $config = [];
                    $problems[] = 'کانفیگ کانال قابل رمزگشایی نیست (MAC نامعتبر یا چرخش APP_KEY بدون APP_KEY_PREVIOUS) — کانال را ویرایش و دوباره ذخیره کنید.';
                }
            }
        }
        if ($type === 'telegram') {
            if (strlen(str_value($config['bot_token'] ?? '')) < 10) {
                $problems[] = 'Bot Token خیلی کوتاه است';
            }
            if (!preg_match('/^-?\d+$/', str_value($config['chat_id'] ?? ''))) {
                $problems[] = 'Chat ID عددی نیست';
            }
        } elseif ($type === 'webhook') {
            $scheme = strtolower((string)(parse_url(str_value($config['url'] ?? ''), PHP_URL_SCHEME) ?: ''));
            if ($scheme !== 'https') {
                $problems[] = 'آدرس Webhook باید https باشد';
            }
        } elseif ($type === 'email') {
            $to = str_value($config['to_address'] ?? $config['email'] ?? '');
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $problems[] = 'آدرس ایمیل نامعتبر است';
            }
        } elseif ($type === 'sms') {
            if (!preg_match('/^\d{7,15}$/', str_value($config['phone'] ?? ''))) {
                $problems[] = 'شماره پیامک نامعتبر است';
            }
        }

        $ok = $problems === [];
        $this->response->json([
            'success' => $ok,
            'checked_locally' => true, // ارسال واقعی انجام نشد — فقط اعتبارسنجی محلی
            'message' => $ok
                ? 'اعتبارسنجی محلی با موفقیت انجام شد (بدون ارسال واقعی پیام).'
                : 'اعتبارسنجی محلی ناموفق بود: ' . implode('؛ ', $problems),
        ], $ok ? 200 : 422);
    }

    public function toggleRule(): void
    {
        // 🛡️ FIX-S31-RVB-3: CSRF صریح — هم‌الگوی cleanup/saveChannel/testChannel/
        // resolveError (الگوی MEDIUM-04؛ CSRFMiddleware روت پوشش می‌دهد ولی لایهٔ
        // دومِ صریح برای تغییر وضعیتِ قواعد هشدار). اول از همه، قبل از هر خواندن ورودی.
        $this->validateCsrf();

        $body = $this->request->body();
        $ruleId = int_value($body['id'] ?? $body['rule_id'] ?? 0);
        $enabled = (bool)int_value($body['is_active'] ?? $body['enabled'] ?? 1);

        // FIX-X89: از no-op صرفاً لاگی به toggle واقعی در DB (alert_rules.is_active)
        $ok = $this->sentryModel->toggleAlertRule($ruleId, $enabled);
        if (!$ok) {
            $this->logger->warning('admin.log_rule_toggle.failed', ['rule_id' => $ruleId, 'admin_id' => (int)$this->userId()]);
            $this->response->json(['success' => false, 'message' => 'تغییر وضعیت قاعدهٔ هشدار ناموفق بود.'], 422);
            return;
        }
        $this->logger->info('admin.log_rule_toggled', ['rule_id' => $ruleId, 'enabled' => $enabled, 'admin_id' => (int)$this->userId()]);
        $this->response->json(['success' => true, 'message' => 'قاعده هشدارهای لاگ به‌روزرسانی شد.']);
    }

    public function apiStats(): void
    {
        // 🧭 FIX-X205 (راند ۵۵ — تعمیم کلاسِ باگ X202 به پنل ادمین): مرورگر به‌جای JSON خام → داشبورد لاگ‌ها؛ کلاینت AJAX/API → قرارداد JSON دست‌نخورده
        if (!is_ajax()) {
            redirect(url('/admin/logs/dashboard'));
        }

        // 🧭 FIX-X206 (راند ۵۵): قرارداد واقعی logsdashboard.js — بدنه باید «آرایهٔ خام» نمودار باشد
        // (Array.isArray(data) در JS) و پارامترهای type/period که دو فراخوان زنده می‌فرستند باید محترم باشند.
        // قبلاً: آبجکت ثابتِ شمارنده با type/period نادیده‌گرفته‌شده → هر دو نمودار داشبورد هیچ‌وقت رندر نمی‌شدند.
        $type = $this->request->str('type', 'errors');
        $days = max(1, min(90, $this->request->int('period', 7)));

        $rows = match ($type) {
            // 🛡️ FIX-S31-34: سری خطاها از sentry_events واقعی — error_logs از روز
            // اول خالی است (هیچ مسیر نوشتنی ندارد)؛ سریِ قبلی همیشه صفر بود.
            'errors' => $this->logService->getSentryErrorDailySeries($days),
            // FIX-X206: دادهٔ واقعی مدت‌زمان در value با metric='request_duration_ms' است (duration_ms همیشه NULL)
            'performance' => $this->sentryModel->getDailyAvgSeries('performance_logs', 'value', $days, 'request_duration_ms'),
            default => [],
        };

        $this->response->json($rows);
    }

    public function activityLogs(): void
    {
        $this->activity();
    }

    private function errorById(int $id): ?\stdClass
    {
        return $this->sentryModel->findErrorById($id);
    }

    /** @return list<\stdClass> */
    private function topErrors(): array
    {
        return $this->sentryModel->getTopErrorLogs();
    }

    /** @return list<\stdClass> */
    private function activeAlerts(): array
    {
        return $this->sentryModel->getActiveAlertsForDashboard();
    }

    /**
     * 🛡️ FIX-S31-34: متد مردهٔ countRows() حذف شد — هر دو فراخوانِ آن در
     * dashboard() به متدهای bound-paramِ LogService (countSentryIssuesSeen/
     * countSlowRequests) مهاجرت کردند و این پوششِ literal-where دیگر
     * صدا زده نمی‌شد (کد مرده = سطح حمله، الگوی FIX-R36-W3).
     */

    /**
     * دریافت لیست انواع لاگ
     */
    /** @return array<string, mixed> */
    private function getLogTypes(): array
    {
        return [
            LogService::TYPE_SYSTEM => 'لاگ‌های سیستم',
            LogService::TYPE_ACTIVITY => 'لاگ‌های فعالیت',
            LogService::TYPE_SECURITY => 'لاگ‌های امنیتی',
            LogService::TYPE_PERFORMANCE => 'لاگ‌های عملکرد',
        ];
    }

    // =========================================================================
    // FEAT-R11 — صندوق ایمیل محیطی (Dev Mailbox)
    // -------------------------------------------------------------------------
    // در سندباکس/محیط‌های بدون SMTP (MAIL_DRIVER=log) ایمیل‌های «ارسال‌شده» به‌صورت
    // خطوط JSON در storage/logs/mail.log نوشته می‌شوند (EmailService::sendViaLog).
    // این صفحه همان لاگ را به‌صورت صندوق ورودی قابل‌مرور به ادمین می‌دهد تا جریان
    // ایمیل (تأیید حساب، بازیابی رمز، ...) بدون SMTP قابل QA باشد.
    // فقط-خواندنی، مسیر قفل‌شده به mail.log، بدون هیچ عملیات نوشتن/حذف.
    // =========================================================================

    private const MAILBOX_LIMIT = 100;

    /**
     * 🛡️ FIX-S31-02: راز‌کاری OTP/توکن در موضوع نامه‌ها — دنبالهٔ ۴+ رقم فقط
     * دو رقم آخر را نگه می‌دارد. بدنهٔ ایمیل (پیش‌نمایش سندباکس‌شده) دست‌نخورده
     * می‌ماند چون QA جریان‌ها بدون آن ممکن نیست؛ موضوع چیزی نیست که ادمین برای
     * QA به آن نیاز داشته باشد.
     */
    private function maskMailboxSubject(string $subject): string
    {
        $masked = preg_replace_callback(
            '/\d{4,}/',
            static fn(array $m): string => '***' . substr($m[0], -2),
            $subject
        );
        return is_string($masked) ? $masked : $subject;
    }

    /**
     * خواندن و پارس ایمن mail.log — جدیدترین اول.
     * خط خراب/ناقص نادیده گرفته می‌شود (لاگ همیشه append-only است).
     *
     * 🛡️ FIX-S31-02: خواندن استریمی (fgets خط‌به‌خط) با بافر حلقوی فقط
     * «limit» رکورد — پیش‌تر کل فایل با file_get_contents + preg_split در
     * حافظه بار می‌شد؛ در لاگ بزرگ، مصرف حافظه/زمان با هر درخواست ادمین
     * بالا می‌رفت. ایندکس خط واقعی (قرارداد mailboxShow) حفظ می‌شود.
     *
     * @return list<array<string, mixed>>
     */
    private function readMailLog(int $limit = self::MAILBOX_LIMIT): array
    {
        $file = storage_path('logs/mail.log');
        if ($limit < 1 || !is_file($file) || !is_readable($file)) {
            return [];
        }

        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            return [];
        }

        $ring = [];
        $idx = 0;
        try {
            while (($line = fgets($fh)) !== false) {
                $trimmed = trim($line);
                if ($trimmed !== '') {
                    $rec = json_decode($trimmed, true);
                    if (is_array($rec) && isset($rec['to'], $rec['subject'])) {
                        $entry = [
                            'idx'     => $idx, // شمارهٔ خط واقعی در فایل — همان قرارداد در mailboxShow
                            'ts'      => str_value($rec['ts'] ?? ''),
                            'to'      => str_value($rec['to']),
                            'to_name' => str_value($rec['to_name'] ?? ''),
                            'subject' => $this->maskMailboxSubject(str_value($rec['subject'])),
                            'from'    => str_value($rec['from'] ?? ''),
                        ];
                        $ring[] = $entry;
                        if (count($ring) > $limit) {
                            array_shift($ring);
                        }
                    }
                }
                $idx++;
            }
        } finally {
            fclose($fh);
        }

        return array_reverse($ring); // جدیدترین اول
    }

    /**
     * لیست صندوق ایمیل — GET /admin/logs/mailbox
     * 🛡️ FIX-S31-02: در تولید (MAIL_DRIVER≠log) صندوق غیرفعال است — پیام جایگزین
     * به‌جای اسکن مسیر دادهٔ حساس. درایور log مختص سندباکس/QA است.
     */
    public function mailbox(): void
    {
        // هم‌قرارداد با EmailService::isLogDriver (منبع واحد انتخاب درایور)
        $driver = strtolower(trim(str_value(env('MAIL_DRIVER', config('mail.driver', 'smtp')))));
        if ($driver !== 'log') {
            view('admin/logs/mailbox', [
                'title'  => 'صندوق ایمیل محیطی',
                'emails' => [],
                'limit'  => self::MAILBOX_LIMIT,
                'mailbox_disabled' => true,
            ]);
            return;
        }

        view('admin/logs/mailbox', [
            'title'  => 'صندوق ایمیل محیطی',
            'emails' => $this->readMailLog(),
            'limit'  => self::MAILBOX_LIMIT,
        ]);
    }

    /**
     * بدنهٔ یک ایمیل برای iframe — GET /admin/logs/mailbox/{idx}
     * فقط-خواندنی؛ ایندکس عددی از ابتدای فایل، با گارد بازه.
     */
    public function mailboxShow(int $idx): void
    {
        // 🛡️ FIX-S31-RVB-2: درِ پشتیِ صندوق بسته شد — فهرست (mailbox) در تولید
        // غیرفعال بود ولی این اندپوینت همچنان بدنهٔ mail.log را سرو می‌کرد.
        // همان گیتِ واحدِ driver (هم‌قرارداد EmailService::isLogDriver + mailbox()).
        $driver = strtolower(trim(str_value(env('MAIL_DRIVER', config('mail.driver', 'smtp')))));
        if ($driver !== 'log') {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'email not found';
            exit;
        }

        $file = storage_path('logs/mail.log');
        if ($idx < 0 || !is_file($file) || !is_readable($file)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'email not found';
            exit;
        }

        // 🛡️ FIX-S31-02: خواندن فقط خط موردنظر با fgets — پیش‌تر کل فایل با
        // file_get_contents + preg_split در حافظه می‌رفت.
        $rec = null;
        $fh = @fopen($file, 'rb');
        if ($fh !== false) {
            try {
                $i = 0;
                while ($i <= $idx && ($line = fgets($fh)) !== false) {
                    if ($i === $idx) {
                        $rec = json_decode(trim($line), true);
                        break;
                    }
                    $i++;
                }
            } finally {
                fclose($fh);
            }
        }
        if (!is_array($rec) || !isset($rec['body_html'])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'email not found';
            exit;
        }

        header('Content-Type: text/html; charset=utf-8');
        // 🛡️ دفاع در عمق: بدنهٔ ایمیل در iframe سندباکس‌شده (sandbox="") رندر می‌شود —
        // بدون script/فرم/ناوبری؛ اینجا هم لایه‌های زیر پاکسازی می‌شوند.
        $body = str_value($rec['body_html']);
        $body = $this->sanitizeMailHtml($body);
        echo $body;
        exit;
    }

    /**
     * 🛡️ FIX-S31-02: پاکسازی دفاع-در-عمق بدنهٔ ایمیل (در ادامه FIX-R36-W3).
     * لایه اصلی sandbox="" iframe است؛ این پاکسازی برای حالت‌هایی است که مرورگر
     * قدیمی/غیرمعمول srcdoc را بدون sandbox رندر کند. الگوهای گزارش‌شده که
     * پیش‌تر پاس می‌شدند: <svg/onload=...> (مرز '/' در کلاس مرز نبود)،
     * href=javascript: ، iframe/srcdoc، object/embed.
     */
    private function sanitizeMailHtml(string $body): string
    {
        // ۱) حذف کامل تگ‌های خطرناک سازنده‌ی context تو در تو
        // 🛡️ FIX-R31R2 (N2): meta (http-equiv=refresh ⇒ ناوبریِ فریم)، link
        // (stylesheet/import بیرونی) و frame/frameset (نام‌های قدیمی iframe)
        // به فهرست اضافه شدند. <style> عمداً حذف نمی‌شود — CSS در sandbox بدون
        // اسکریپت اجرای کد ندارد و حذفش رندر ایمیل‌های سالم را خراب می‌کند.
        foreach (['iframe', 'object', 'embed', 'base', 'form', 'script', 'meta', 'link', 'frame', 'frameset'] as $tag) {
            $body = preg_replace('/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '\s*>/ius', '', $body) ?? $body;
            $body = preg_replace('/<' . $tag . '\b[^>]*\/?>/ius', '', $body) ?? $body;
        }

        // ۲) حذف صفات srcdoc (HTML تو در تو قابل‌حمل)
        $body = preg_replace('/\ssrcdoc\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/ius', '', $body) ?? $body;

        // ۳) خنثی‌سازی URLهای خطرناک در href/src/action/formaction
        $body = preg_replace_callback(
            '/\s(href|src|action|formaction)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/ius',
            static function (array $m): string {
                $url = trim($m[2], "\"' \t\n\r");
                // 🛡️ FIX-R31R2 (N2): اسکیمِ انتیتی-انکود هم گرفته می‌شود —
                // «javascript&colon;alert(1)» قبلاً از چک می‌گذشت چون الگوی
                // اسکیم به «:» حرفی نیاز داشت؛ html_entity_decode مرج‌های
                // HTML (&colon; &Tab; &NewLine; &#58; …) را قبل از تشخیص باز می‌کند.
                $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                // مرورگرها کاراکترهای کنترلی (tab/newline/CR/…) را در URL حذف
                // می‌کنند ⇒ «jav&#x09;ascript:» عملاً javascript: است — قبل از
                // استخراج اسکیم پاک می‌شوند تا دور زده نشود.
                $decoded = str_replace(["\t", "\n", "\r", "\x0b", "\x0c", "\x00"], '', $decoded);
                $scheme = strtolower((string)preg_replace('/^\s*([a-z][a-z0-9+.-]*):.*$/is', '$1', $decoded));
                if (in_array($scheme, ['javascript', 'vbscript', 'data'], true)) {
                    return ' ' . $m[1] . '="#"';
                }
                return $m[0]; // $m[0] خودش فاصلهٔ پیشوند را دارد — بدون فاصلهٔ اضافه
            },
            $body
        ) ?? $body;

        // ۴) هندلرهای on* — FIX-S31-02: '/' هم مرز است (<svg/onload=...> پیش‌تر پاس می‌شد)
        $body = preg_replace('/([\s"\'\/<>=])on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/ius', '$1', $body) ?? $body;

        return $body;
    }
}

