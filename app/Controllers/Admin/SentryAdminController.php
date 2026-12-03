<?php

namespace App\Controllers\Admin;

use App\Models\SentryModel;
use App\Services\Sentry\Analytics\DashboardService;
use App\Services\Sentry\Analytics\TrendAnalyzer;
use App\Services\Sentry\Alerting\AlertRulesEngine;
use App\Services\Sentry\Alerting\EscalationManager;
use App\Services\Sentry\Audit\AdvancedAuditTrail;
use Core\Response;

/**
 * 🎛️ SentryAdminController - کنترلر پنل ادمین Sentry
 */
class SentryAdminController extends BaseAdminController
{
    private DashboardService $dashboard;
    private TrendAnalyzer $trendAnalyzer;
    private AlertRulesEngine $alertRules;
    private EscalationManager $escalation;
    private AdvancedAuditTrail $audit;
    private SentryModel $model;

    public function __construct(
        DashboardService $dashboard,
        TrendAnalyzer $trendAnalyzer,
        AlertRulesEngine $alertRules,
        EscalationManager $escalation,
        AdvancedAuditTrail $audit,
        SentryModel $model,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->dashboard = $dashboard;
        $this->trendAnalyzer = $trendAnalyzer;
        $this->alertRules = $alertRules;
        $this->escalation = $escalation;
        $this->audit = $audit;
        $this->model = $model;
    }

    /**
     * 🏠 Dashboard Overview
     */
    public function index(): void
    {
        // 🛡️ FIX-S31-22 (تکمیل، بازبینی نهایی): محاسبات مرده حذف شدند — trends
        // (۲× analyzeTrends) و escalation_stats در هیچ بخشی از ویوی dashboard
        // رندر نمی‌شدند و در هر بازدید داشبورد بیهوده اجرا می‌شدند. داده‌های
        // روند در صفحهٔ analytics و escalation در صفحهٔ alerts قابل مشاهده‌اند.
        $data = [
            'overview' => $this->dashboard->getOverview(),
        ];

        $this->view('admin/sentry/dashboard', $this->normalizeViewData($data));
    }

    /**
     * 🚨 Issues List
     */
    public function issues(): void
    {
        // 🛡️ FIX-S31-44 (پایین): page=0/منفی ⇒ offset منفی در SQL؛ به کران ≥۱ کلمپ می‌شود.
        $page = max(1, int_value($this->request->query('page', 1)));
        $status = $this->request->query('status', 'unresolved');
        $levelRaw = $this->request->query('level');
        $level = $levelRaw !== null ? str_value($levelRaw) : null;

        $issues = $this->dashboard->getIssuesList($page, str_value($status), $level);

        $this->view('admin/sentry/issues', [
            'issues' => $this->normalizeViewData($issues),
            'status' => $status,
            'level' => $level,
        ]);
    }

    /**
     * 📝 Issue Details
     */
    public function issueDetails(int $id): void
    {
        $issue = $this->dashboard->getIssueDetails($id);

        if (!$issue) {
            $this->response->html('Not found', 404);
            return;
        }

        $this->view('admin/sentry/issue-details', [
            'issue' => $this->normalizeViewData($issue),
            'events' => $this->normalizeViewData($issue->events),
        ]);
    }

    /**
     * 🧾 Failed Jobs / DLQ
     */
    public function failedJobs(): void
    {
        // 🛡️ FIX-S31-44: کلمپ page (offset منفی ممنوع)
        $page = max(1, int_value($this->request->query('page', 1)));
        $queueRaw = $this->request->query('queue');
        $queue = $queueRaw !== null ? str_value($queueRaw) : null;

        $failedJobs = $this->dashboard->getFailedJobsList($page, 20, $queue);
        $summary = $this->dashboard->getFailedJobsOverview();

        $this->view('admin/sentry/failed-jobs', [
            'failed_jobs' => $this->normalizeViewData($failedJobs),
            'summary' => $this->normalizeViewData($summary),
            'queue_counts' => $this->normalizeViewData($this->model->getFailedJobQueueCounts(20)),
        ]);
    }

    /**
     * 📤 Outbox DLQ
     */
    public function outboxDLQ(): void
    {
        // 🛡️ FIX-S31-44: کلمپ page (offset منفی ممنوع)
        $page = max(1, int_value($this->request->query('page', 1)));

        $outbox = $this->dashboard->getOutboxDLQList($page, 20);
        $summary = $this->dashboard->getOutboxSummary();

        $this->view('admin/sentry/outbox-dlq', [
            'outbox' => $this->normalizeViewData($outbox),
            'summary' => $this->normalizeViewData($summary),
        ]);
    }

    /**
     * 🛡️ FIX-OUTBOX-DLQ-MANAGEMENT (ممیزی outbox ۲۰۲۶-۰۸-۲۸):
     * DLQ قبلاً وضعیت پایانیِ بدون بازگشت بود — هیچ دکمه/مسیری برای بازیابی
     * وجود نداشت (publisher فقط pending/failed برمی‌دارد). حالا ادمین می‌تواند
     * رویداد را به صف بازگرداند یا رکورد را حذف کند.
     */
    public function retryOutboxEvent(int $id): void
    {
        if ($this->dashboard->retryOutboxEvent($id)) {
            $this->response->json(['success' => true]);
            return;
        }
        $this->response->json(['success' => false, 'error' => 'رویداد یافت نشد یا قابل بازیابی نیست.']);
    }

    /** 🛡️ FIX-OUTBOX-DLQ-MANAGEMENT: حذف رکورد DLQ */
    public function deleteOutboxEvent(int $id): void
    {
        if ($this->dashboard->deleteOutboxEvent($id)) {
            $this->response->json(['success' => true]);
            return;
        }
        $this->response->json(['success' => false, 'error' => 'رویداد یافت نشد یا قابل حذف نیست.']);
    }

    /**
     * 🛡️ FIX-EVENT-FAILURES-VISIBILITY (ممیزی outbox ۲۰۲۶-۰۸-۲۸):
     * جدول event_failures توسط EventDispatcher روی هر خطای listener پر می‌شود
     * ولی هیچ صفحه‌ای آن را نشان نمی‌داد — خطاهای listener کاملاً نامرئی بودند.
     */
    public function eventFailures(): void
    {
        // 🛡️ FIX-S31-44: کلمپ page (offset منفی ممنوع)
        $page = max(1, int_value($this->request->query('page', 1)));
        $failures = $this->dashboard->getEventFailuresList($page, 20);

        $this->view('admin/sentry/event-failures', [
            'failures' => $this->normalizeViewData($failures),
        ]);
    }

    /** 🛡️ FIX-EVENT-FAILURES-VISIBILITY: حذف رکورد خطای listener */
    public function deleteEventFailure(int $id): void
    {
        if ($this->dashboard->deleteEventFailure($id)) {
            $this->response->json(['success' => true]);
            return;
        }
        $this->response->json(['success' => false, 'error' => 'رکورد یافت نشد.']);
    }

    /**
     * 📋 Failed Job Details
     */
    public function failedJobDetails(int $id): void
    {
        $job = $this->dashboard->getFailedJobDetails($id);
        if (!$job) {
            $this->response->html('Not found', 404);
            return;
        }

        $this->view('admin/sentry/failed-job-details', [
            'job' => $this->normalizeViewData($job),
        ]);
    }

    /**
     * 🔁 Retry Failed Job
     */
    public function retryFailedJob(int $id): void
    {
        if ($this->dashboard->retryFailedJob($id)) {
            $this->response->json(['success' => true]);
            return;
        }

        $this->response->json(['success' => false, 'error' => 'Unable to retry failed job']);
    }

    /**
     * 🗑️ Forget Failed Job
     */
    public function forgetFailedJob(int $id): void
    {
        if ($this->dashboard->forgetFailedJob($id)) {
            $this->response->json(['success' => true]);
            return;
        }

        $this->response->json(['success' => false, 'error' => 'Unable to delete failed job']);
    }

    /**
     * 🚀 Performance Monitor
     */
    public function performance(): void
    {
        // 🛡️ FIX-S31-44: whitelist پریود — مقدار ناشناخته قبلاً بی‌صدا به ۲۴ ساعت
        // برمی‌گشت (خروجی ظاهراً درست ولی با بازهٔ اشتباه)؛ اکنون همان fallback
        // صریح و مستند است.
        $periodRaw = str_value($this->request->query('period', '24h'));
        $period = in_array($periodRaw, ['1h', '6h', '12h', '24h', '7d', '30d'], true) ? $periodRaw : '24h';

        $data = [
            'stats' => $this->dashboard->getPerformanceStatistics(),
            'slowest_endpoints' => $this->dashboard->getTopSlowestEndpoints(20),
            'time_series' => $this->dashboard->getTimeSeriesData('performance', $period),
            'degradation' => $this->trendAnalyzer->getPerformanceDegradation(),
        ];

        $this->view('admin/sentry/performance', $this->normalizeViewData($data));
    }

    /**
     * 📊 Analytics
     */
    public function analytics(): void
    {
        $metric = $this->request->query('metric', 'errors');
        // 🛡️ FIX-S31-44 (پایین): days بدون اعتبارسنجی بود (۰/منفی/غول‌پیکر مستقیم
        // به تحلیل/SQL می‌رفت) — به ۱..۹۰ کلمپ می‌شود؛ metric هم whitelist:
        // TrendAnalyzer::getHistoricalData و getTimeSeriesData فقط
        // errors/performance را پشتیبانی می‌کنند؛ هر چیز دیگر ⇒ fallback به errors.
        $days = min(max(1, int_value($this->request->query('days', 7))), 90);

        $metricRaw = str_value($metric);
        $metric = in_array($metricRaw, ['errors', 'performance'], true) ? $metricRaw : 'errors';
        $data = [
            'trends' => $this->trendAnalyzer->analyzeTrends($metric, $days),
            'hotspots' => $this->trendAnalyzer->getErrorHotspots(),
            'error_sources' => $this->dashboard->getTopErrorSources(15),
            'time_series' => $this->dashboard->getTimeSeriesData($metric, "{$days}d", '1h'),
        ];

        $this->view('admin/sentry/analytics', $this->normalizeViewData($data));
    }

    /**
     * 🔔 Alerts Management
     */
    public function alerts(): void
    {
        $activeAlerts = $this->alertRules->getActiveAlerts();
        $rules = $this->alertRules->getAlertRules();

        $this->view('admin/sentry/alerts', [
            'active_alerts' => $this->normalizeViewData($activeAlerts),
            'rules' => $this->normalizeViewData($rules),
        ]);
    }

    /**
     * 🛡️ Security Tab (راند ۷۶): سطح‌بندی رویدادهای امنیتی — ورود ناموفق،
     * محدودسازی نرخ و … مستقیم از security_logs. بدون فرض ستون اضافه؛
     * شِمای واقعی جدول: id, user_id, level, message, ip_address, created_at.
     *
     * 🛡️ R89-d: SQL خام به SentryModel منتقل شد (گیت no-raw-SQL در کنترلرها) —
     * getRecentSecurityLogs() + getSecurityLogStats() با همان قرارداد داده.
     */
    public function security(): void
    {
        $rows = $this->model->getRecentSecurityLogs(100);
        $stats = $this->model->getSecurityLogStats();

        $this->view('admin/sentry/security', $this->normalizeViewData([
            'rows' => $rows,
            'stats' => $stats,
        ]));
    }

    /**
     * ✅ Acknowledge Alert
     */
    public function acknowledgeAlert(): void
    {
        // 🛡️ FIX-S31-20 (متوسط): مسیر POST /admin/sentry/alerts/{id}/acknowledge
        // است — id از route param؛ input('alert_id') فقط fallback (قبلاً همیشه 0).
        $alertId = int_value($this->request->param('id') ?? $this->request->input('alert_id', 0));
        $noteRaw = $this->request->input('note');
        $note = $noteRaw !== null ? str_value($noteRaw) : null;
        $userId = $this->requireAdminId();

        if ($this->escalation->acknowledgeAlert($alertId, $userId, $note)) {
            $this->response->json(['success' => true]);
        } else {
            $this->response->json(['success' => false, 'error' => 'Failed to acknowledge']);
        }
    }

    /**
     * 📋 Audit Trail
     */
    public function auditTrail(): void
    {
        $filters = [
            'user_id' => $this->request->query('user_id'),
            'event' => $this->request->query('event'),
            'category' => $this->request->query('category'),
            // 🛡️ FIX-S31RR2-Q: تاریخ‌ها فقط Y-m-d معتبر — ورودی خام ممنوع.
            'date_from' => $this->normalizeDateInput($this->request->query('date_from')),
            'date_to' => $this->normalizeDateInput($this->request->query('date_to')),
            // 🛡️ FIX-S31-44: کلمپ page (offset منفی ممنوع)
            'page' => max(1, int_value($this->request->query('page', 1))),
            'per_page' => 50,
        ];

        $results = $this->audit->search($filters);

        $this->view('admin/sentry/audit-trail', [
            'results' => $this->normalizeViewData($results),
            'filters' => $filters,
        ]);
    }

    /**
     * 📄 Generate Compliance Report
     */
    public function generateReport(): void
    {
        // 🛡️ FIX-S31RR2-Q: اعتبارسنجی فرم — ورودی datetime/غلط به default سقوط
        // می‌کند (قبلاً literal تاریخِ ناقص = خطای DB روی endpoint گزارش).
        $startDate = $this->normalizeDateInput($this->request->input('start_date'))
            ?? date('Y-m-d', (strtotime('-30 days') ?: time()));
        $endDate = $this->normalizeDateInput($this->request->input('end_date'))
            ?? date('Y-m-d');
        $type = $this->request->input('type', 'full');

        $report = $this->audit->generateComplianceReport(str_value($startDate), str_value($endDate), str_value($type));

        $this->response->json($report);
    }

    /**
     * 💾 Export Audit
     */
    public function exportAudit(): void
    {
        // 🛡️ FIX-S31-20 (متوسط): روت POST است (/admin/sentry/audit/export) — فیلترها
        // باید از body خوانده شوند نه query string؛ قبلاً $_GET خوانده می‌شد که در
        // درخواست POST خالی است ⇒ خروجی CSV همیشه بدون فیلتر (everything-export).
        $filters = [
            'user_id' => $this->request->input('user_id'),
            // 🛡️ FIX-S31RR2-Q: تاریخ‌ها فقط Y-m-d معتبر — ورودی خام ممنوع.
            'date_from' => $this->normalizeDateInput($this->request->input('date_from')),
            'date_to' => $this->normalizeDateInput($this->request->input('date_to')),
        ];

        $filename = 'audit_export_' . date('Y-m-d_H-i-s') . '.csv';

        // 🛡️ FIX-S31-RVB-6: ردپای حسابرسیِ خودِ خروجی — هم‌الگوی
        // AuditTrailController::export() و الگوی S31-37a (ثبت «قبل» از
        // ارسال فایل؛ readfile+exit جریان را قطع می‌کند و ثبتِ بعدی هرگز
        // اجرا نمی‌شد). فقط فرادادهٔ فیلتر؛ محتوای رکوردها هرگز audit نمی‌شود.
        // (بازبینی والد: record از سرویس تزریق‌شدهٔ موجود $this->audit
        // (AdvancedAuditTrail) — ویژگی auditTrail در این کنترلر تعریف نشده بود.)
        $this->audit->record(
            'admin.sentry.audit_export',
            null,
            ['filters' => $filters, 'filename' => $filename],
            (int)(user_id() ?? 0),
            'security'
        );

        // دانلود فایل — 🛡️ FIX-R31R2 (RV-10 تکمیل): استریم + حذف فایل‌های
        // موقت (CSV و .sha256) حالا در لایهٔ سرویس کپسوله است
        // (AdvancedAuditTrail::streamExportToClient با finally) — قبلاً unlink
        // فقط همین‌جا بود و exportToCSVِ بدون این بلوک، فایل PII را ابدی
        // می‌گذاشت.
        $this->audit->streamExportToClient($filters, $filename);
    }

    /**
     * 🔧 Resolve Issue
     */
    public function resolveIssue(): void
    {
        // 🛡️ FIX-S31-20 (متوسط): مسیر POST /admin/sentry/issues/{id}/resolve است —
        // id از route param خوانده می‌شود؛ body قدیمی (issue_id) فقط fallback است.
        // قبلاً فقط input('issue_id') خوانده می‌شد ⇒ درخواستِ منطبق با روت همیشه
        // روی id=0 عمل می‌کرد و resolve هرگز موفق نمی‌شد.
        $issueId = int_value($this->request->param('id') ?? $this->request->input('issue_id', 0));
        $note = $this->request->input('note', '');
        $userIdValue = $this->session->get('user_id');
        $userId = is_int($userIdValue) ? $userIdValue : (is_numeric($userIdValue) ? (int)$userIdValue : 0);

        if ($this->dashboard->resolveIssue($issueId, $userId, str_value($note))) {
            $this->response->json(['success' => true]);
        } else {
            $this->response->json(['success' => false, 'error' => 'Failed to resolve issue']);
        }
    }

    /**
     * 🔕 Mute Issue
     */
    public function muteIssue(): void
    {
        // 🛡️ FIX-S31-20 (متوسط): مثل resolveIssue — id از route param {id}، body فقط fallback.
        $issueId = int_value($this->request->param('id') ?? $this->request->input('issue_id', 0));
        $duration = $this->request->input('duration', '7d');

        if ($this->dashboard->muteIssue($issueId, str_value($duration))) {
            $this->response->json(['success' => true]);
        } else {
            $this->response->json(['success' => false, 'error' => 'Failed to mute issue']);
        }
    }

    /**
     * 📊 Get Chart Data (API)
     */
    public function getChartData(): void
    {
        // 🧭 FIX-X205 (راند ۵۵ — تعمیم کلاسِ باگ X202 به پنل ادمین): مرورگر → سِنتری؛ AJAX → JSON
        if (!is_ajax()) {
            redirect(url('/admin/sentry'));
        }

        $metric = $this->request->query('metric', 'errors');
        $period = $this->request->query('period', '24h');
        $interval = $this->request->query('interval', '1h');

        $data = $this->dashboard->getTimeSeriesData(str_value($metric), str_value($period), str_value($interval));

        $this->response->json($data);
    }

    /**
     * 💚 Health Check (API)
     */
    public function healthCheck(): void
    {
        // 🧭 FIX-X205: مرورگر → سِنتری؛ AJAX → JSON (قرارداد status())
        if (!is_ajax()) {
            redirect(url('/admin/sentry'));
        }

        $health = $this->dashboard->calculateHealthScore();
        $this->response->json($health);
    }

    // ==========================================
    // Helper Methods
    // ==========================================
    /**
     * 🛡️ FIX-S31RR2-Q: نرمال‌سازی ورودی تاریخ ادمین — قرارداد مخازنِ audit
     * «Y-m-d خالص» است؛ ورودیِ datetime/غلط قبلاً خام به literal تاریخ‌زمانِ
     * ناقص (مثلاً «2026-01-01 10:00 00:00:00») می‌رسید ⇒ در sql_mode سخت‌گیر
     * خطای 1525/500 روی گزارش/ممیزی. مقدار نامعتبر به null (بدون فیلتر) سقوط
     * می‌کند — گارد دفاع-در-عمق روی مرز کنترلر.
     */
    private function normalizeDateInput(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($value), $m) === 1) {
            $date = $m[1];
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
            if ($dt !== false && $dt->format('Y-m-d') === $date) {
                return $date;
            }
        }
        return null;
    }

    /** @return array<array-key, mixed> */
    private function normalizeViewData(mixed $value): array
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = (is_array($item) || is_object($item))
                ? $this->normalizeViewData($item)
                : $item;
        }
        return $result;
    }

}
