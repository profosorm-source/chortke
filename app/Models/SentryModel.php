<?php

declare(strict_types=1);

namespace App\Models;

use Core\Database;
use App\Contracts\LoggerInterface;
use Core\Model;
use App\Services\Settings\AppSettings;
use Core\Queue;
use App\Contracts\Sentry\SentryErrorRepositoryInterface;
use App\Contracts\Sentry\SentryPerformanceRepositoryInterface;
use App\Contracts\Sentry\SentryAlertRepositoryInterface;
use App\Contracts\Sentry\SentryEscalationRepositoryInterface;
use App\Contracts\Sentry\SentryQueueRepositoryInterface;
use App\Contracts\Sentry\SentryAuditRepositoryInterface;
use App\Contracts\Sentry\SentryLogRepositoryInterface;
use App\Repositories\Sentry\SentryErrorRepository;
use App\Repositories\Sentry\SentryPerformanceRepository;
use App\Repositories\Sentry\SentryAlertRepository;
use App\Repositories\Sentry\SentryQueueRepository;
use App\Repositories\Sentry\SentryAuditRepository;
use App\Repositories\Sentry\SentryEscalationRepository;
use App\Repositories\Sentry\SentryLogRepository;

/**
 * SentryModel — facade نگهداری‌شده برای سازگاری فراخوان‌ها؛ منطق در
 * app/Repositories/Sentry/* — new code should inject the specific repository interface.
 *
 * @deprecated کد جدید به‌جای این facade باید Repository interface مشخص را inject کند
 *             (App\Contracts\Sentry\*). این کلاس فقط برای پایداری ~۱۲ فراخوان فعلی
 *             (بدون تغییر آن‌ها) نگه داشته شده است.
 *
 * 🛡️ T32-4 (SPLIT-7REPOS): تاریخچه — این کلاس قبلاً «Repository یکپارچه» با ۷
 * مسئولیت و ~۱۰۶ متد (~۲۴۳۶ خط) بود: Error Monitoring (issues/events)، Performance
 * (transactions/P95)، Alerting (rules/channels/alerts)، Escalation، Queue/DLQ،
 * Audit Trail و Error Logs. منطق عیناً و byte-identical به ۷ Repository مجزا در
 * app/Repositories/Sentry/ منتقل شد (به‌علاوه trait های اشتراکی MasksPiiData /
 * QueryTools / ResolvesRequestId در Concerns/) و این کلاس فقط یک delegating facade
 * با همان public API و همان constructor است — امضای سازنده عیناً حفظ شده است.
 *
 * فراخوان‌های فعلی (بدون هیچ تغییری کار می‌کنند): SentryErrorMonitor،
 * AlertDispatcher، AlertRulesEngine، EscalationManager، DashboardService،
 * TrendAnalyzer، AdvancedAuditTrail، LogController، SentryAdminController،
 * AlertRulesBootstrapCommand، اسکریپت‌های cron و تست‌ها.
 *
 * @see docs/srp-sentry-model-roadmap.md
 */
/**
 * Sentry event/context maps are intentionally extensible observability payloads;
 * query methods below distinguish those maps from concrete DB row lists.
 *
 * @phpstan-type SentryPayload array<string, mixed>
 * @phpstan-type SentryFilters array<string, mixed>
 * @phpstan-type SentryRows list<\stdClass>
 */
class SentryModel extends Model implements
    SentryErrorRepositoryInterface,
    SentryPerformanceRepositoryInterface,
    SentryAlertRepositoryInterface,
    SentryEscalationRepositoryInterface,
    SentryQueueRepositoryInterface,
    SentryAuditRepositoryInterface,
    SentryLogRepositoryInterface
{
    protected static string $table = 'sentry_issues';

    private LoggerInterface $logger;
    private AppSettings $appSettings;
    private Queue $queue;
    /** 🧹 DI-CLEANUP (2026-08-24): request-id از طریق تزریق (اختیاری) تأمین می‌شود
     *  تا مدل به context درخواست جاری وابسته نباشد (جایگزین app()->request در بدنه‌ی متدها). */
    private ?string $requestId = null;

    // 🛡️ T32-4 (SPLIT-7REPOS): Repository های زیرین — منطق این کلاس اینجا نیست
    private SentryErrorRepository $errorRepo;
    private SentryPerformanceRepository $performanceRepo;
    private SentryAlertRepository $alertRepo;
    private SentryQueueRepository $queueRepo;
    private SentryAuditRepository $auditRepo;
    private SentryEscalationRepository $escalationRepo;
    private SentryLogRepository $logRepo;

    public function __construct(Database $db, LoggerInterface $logger, AppSettings $appSettings, Queue $queue, ?string $requestId = null) {
        parent::__construct($db);
        $this->logger = $logger;
        $this->appSettings = $appSettings;
        $this->queue = $queue;
        $this->requestId = $requestId;

        // 🛡️ T32-4 (SPLIT-7REPOS): ساخت مستقیم Repository ها با همان وابستگی‌های
        // تزریق‌شده (بدون container) — هر مسئولیت در فایل مستقل خودش lives.
        $this->errorRepo = new SentryErrorRepository($db, $logger, $requestId);
        $this->performanceRepo = new SentryPerformanceRepository($db, $logger, $requestId);
        $this->alertRepo = new SentryAlertRepository($db, $logger, $this->performanceRepo);
        $this->queueRepo = new SentryQueueRepository($db, $logger, $queue);
        $this->auditRepo = new SentryAuditRepository($db, $logger);
        $this->escalationRepo = new SentryEscalationRepository($db, $logger, $appSettings);
        $this->logRepo = new SentryLogRepository($db, $logger);
    }
    public function findExistingIssue(string $fingerprint, string $environment) : ?\stdClass
    {
        return $this->errorRepo->findExistingIssue($fingerprint, $environment);
    }

    public function findReopenableIssue(string $fingerprint, string $environment) : ?\stdClass
    {
        return $this->errorRepo->findReopenableIssue($fingerprint, $environment);
    }

    public function reopenIssue(int $issueId, array $metaPatch = []) : bool
    {
        return $this->errorRepo->reopenIssue($issueId, $metaPatch);
    }

    public function createIssue(array $data) : int
    {
        return $this->errorRepo->createIssue($data);
    }

    public function updateIssueStats(int $issueId, string $level) : void
    {
        $this->errorRepo->updateIssueStats($issueId, $level);
    }

    public function storeEventRecord(array $data) : void
    {
        $this->errorRepo->storeEventRecord($data);
    }

    public function getErrorStats(string $period, string $environment) : ?\stdClass
    {
        return $this->errorRepo->getErrorStats($period, $environment);
    }

    public function getUserData(int $userId) : ?\stdClass
    {
        return $this->errorRepo->getUserData($userId);
    }

    public function storePerformanceTransaction(array $data) : bool
    {
        return $this->performanceRepo->storePerformanceTransaction($data);
    }

    public function getPerformanceAggregates(string $period) : ?\stdClass
    {
        return $this->performanceRepo->getPerformanceAggregates($period);
    }

    public function getSlowestTransactions(int $limit = 10) : array
    {
        return $this->performanceRepo->getSlowestTransactions($limit);
    }

    public function getLastAlert(string $fingerprint, string $severity) : ?\stdClass
    {
        return $this->alertRepo->getLastAlert($fingerprint, $severity);
    }

    public function storeAlert(array $data) : int
    {
        return $this->alertRepo->storeAlert($data);
    }

    public function getActiveChannels(string $severity) : array
    {
        return $this->alertRepo->getActiveChannels($severity);
    }

    public function recordNotificationHistory(int $channelId, int $alertId, string $status) : void
    {
        $this->alertRepo->recordNotificationHistory($channelId, $alertId, $status);
    }

    public function markAlertAsSent(int $alertId) : void
    {
        $this->alertRepo->markAlertAsSent($alertId);
    }

    public function getActiveAlerts() : array
    {
        return $this->alertRepo->getActiveAlerts();
    }

    public function getActiveRules() : array
    {
        return $this->alertRepo->getActiveRules();
    }

    public function getRuleStatus(int $ruleId) : ?\stdClass
    {
        return $this->alertRepo->getRuleStatus($ruleId);
    }

    public function updateRuleLastTriggered(int $ruleId) : void
    {
        $this->alertRepo->updateRuleLastTriggered($ruleId);
    }

    public function getMetricValue(string $type, int $minutes) : float
    {
        return $this->alertRepo->getMetricValue($type, $minutes);
    }

    public function getRecentSecurityLogs(int $limit = 100) : array
    {
        return $this->alertRepo->getRecentSecurityLogs($limit);
    }

    public function getSecurityLogStats() : array
    {
        return $this->alertRepo->getSecurityLogStats();
    }

    public function getFailedJobsSummary() : ?\stdClass
    {
        return $this->queueRepo->getFailedJobsSummary();
    }

    public function getFailedJobQueueCounts(int $limit = 10) : array
    {
        return $this->queueRepo->getFailedJobQueueCounts($limit);
    }

    public function getFailedJobsCount(?string $queue = null) : int
    {
        return $this->queueRepo->getFailedJobsCount($queue);
    }

    public function getOutboxDLQSummary() : ?\stdClass
    {
        return $this->queueRepo->getOutboxDLQSummary();
    }

    public function getOutboxDLQList(int $limit, int $offset) : array
    {
        return $this->queueRepo->getOutboxDLQList($limit, $offset);
    }

    public function retryOutboxEvent(int $id) : bool
    {
        return $this->queueRepo->retryOutboxEvent($id);
    }

    public function deleteOutboxEvent(int $id) : bool
    {
        return $this->queueRepo->deleteOutboxEvent($id);
    }

    public function getEventFailuresPaged(int $limit, int $offset) : array
    {
        return $this->queueRepo->getEventFailuresPaged($limit, $offset);
    }

    public function countEventFailures() : int
    {
        return $this->queueRepo->countEventFailures();
    }

    public function deleteEventFailure(int $id) : bool
    {
        return $this->queueRepo->deleteEventFailure($id);
    }

    public function getFailedJobsPaged(int $limit, int $offset, ?string $queue = null) : array
    {
        return $this->queueRepo->getFailedJobsPaged($limit, $offset, $queue);
    }

    public function getFailedJobById(int $id) : ?\stdClass
    {
        return $this->queueRepo->getFailedJobById($id);
    }

    public function retryFailedJob(int $id) : bool
    {
        return $this->queueRepo->retryFailedJob($id);
    }

    public function forgetFailedJob(int $id) : bool
    {
        return $this->queueRepo->forgetFailedJob($id);
    }

    public function getTrendingIssues(int $limit = 10) : array
    {
        return $this->errorRepo->getTrendingIssues($limit);
    }

    public function getRecentSentryEvents(int $limit = 20) : array
    {
        return $this->errorRepo->getRecentSentryEvents($limit);
    }

    public function getDailySummary() : ?\stdClass
    {
        return $this->errorRepo->getDailySummary();
    }

    public function getPreviousDaySummary() : ?\stdClass
    {
        return $this->errorRepo->getPreviousDaySummary();
    }

    public function getUptimeStatus(int $minutes = 5) : bool
    {
        return $this->errorRepo->getUptimeStatus($minutes);
    }

    public function getP95ResponseTime(int $minutes = 60) : float
    {
        return $this->performanceRepo->getP95ResponseTime($minutes);
    }

    public function getHealthMetricsBundle(int $minutes = 60) : object
    {
        return $this->performanceRepo->getHealthMetricsBundle($minutes);
    }

    public function getErrorDistributionByLevel(int $hours = 24) : array
    {
        return $this->errorRepo->getErrorDistributionByLevel($hours);
    }

    public function getPerformanceStatsSummary(int $hours = 24) : ?\stdClass
    {
        return $this->performanceRepo->getPerformanceStatsSummary($hours);
    }

    public function getErrorTimeSeries(int $periodHours, int $intervalMinutes) : array
    {
        return $this->errorRepo->getErrorTimeSeries($periodHours, $intervalMinutes);
    }

    public function getPerformanceTimeSeries(int $periodHours, int $intervalMinutes) : array
    {
        return $this->performanceRepo->getPerformanceTimeSeries($periodHours, $intervalMinutes);
    }

    public function getTopSlowestEndpoints(int $limit = 10, int $hours = 24) : array
    {
        return $this->performanceRepo->getTopSlowestEndpoints($limit, $hours);
    }

    public function getIssuesCount(array $filters) : int
    {
        return $this->errorRepo->getIssuesCount($filters);
    }

    public function getIssuesPaged(array $filters, int $limit, int $offset) : array
    {
        return $this->errorRepo->getIssuesPaged($filters, $limit, $offset);
    }

    public function getIssueWithEvents(int $id, int $limit = 50) : ?\stdClass
    {
        return $this->errorRepo->getIssueWithEvents($id, $limit);
    }

    public function resolveSentryIssue(int $issueId, ?int $userId, string $note = '') : bool
    {
        return $this->errorRepo->resolveSentryIssue($issueId, $userId, $note);
    }

    public function muteSentryIssue(int $issueId, int $days = 7) : bool
    {
        return $this->errorRepo->muteSentryIssue($issueId, $days);
    }

    public function muteIssueFor(int $issueId, int $seconds) : bool
    {
        return $this->errorRepo->muteIssueFor($issueId, $seconds);
    }

    public function getAuditCount(array $filters) : int
    {
        return $this->auditRepo->getAuditCount($filters);
    }

    public function searchAuditRecords(array $filters, int $limit, int $offset) : array
    {
        return $this->auditRepo->searchAuditRecords($filters, $limit, $offset);
    }

    public function getAuditEventsByCategory(string $start, string $end) : array
    {
        return $this->auditRepo->getAuditEventsByCategory($start, $end);
    }

    public function getAuditUserActivity(string $start, string $end) : array
    {
        return $this->auditRepo->getAuditUserActivity($start, $end);
    }

    public function getAuditAccessPatterns(string $start, string $end) : array
    {
        return $this->auditRepo->getAuditAccessPatterns($start, $end);
    }

    public function getAuditFailedOperations(string $start, string $end) : array
    {
        return $this->auditRepo->getAuditFailedOperations($start, $end);
    }

    public function deleteOldAuditRecords(string $cutoff) : int
    {
        return $this->auditRepo->deleteOldAuditRecords($cutoff);
    }

    public function deleteAuditRecordsByIds(array $ids) : int
    {
        return $this->auditRepo->deleteAuditRecordsByIds($ids);
    }

    public function getOldAuditRecords(string $cutoff) : array
    {
        return $this->auditRepo->getOldAuditRecords($cutoff);
    }

    public function getAuditRecordById(int $id) : ?\stdClass
    {
        return $this->auditRepo->getAuditRecordById($id);
    }

    public function getActivityTimeline(?int $userId, int $days) : array
    {
        return $this->auditRepo->getActivityTimeline($userId, $days);
    }

    public function getAuditReportSummary(string $start, string $end) : ?\stdClass
    {
        return $this->auditRepo->getAuditReportSummary($start, $end);
    }

    public function getAuditCriticalEvents(array $critical, string $start, string $end) : array
    {
        return $this->auditRepo->getAuditCriticalEvents($critical, $start, $end);
    }

    public function getErrorHistoricalData(int $days) : array
    {
        return $this->errorRepo->getErrorHistoricalData($days);
    }

    public function getPerformanceHistoricalData(int $days) : array
    {
        return $this->performanceRepo->getPerformanceHistoricalData($days);
    }

    public function getLastCronRun() : ?\stdClass
    {
        return $this->logRepo->getLastCronRun();
    }

    public function getTopErrorSources(int $limit = 15) : array
    {
        return $this->errorRepo->getTopErrorSources($limit);
    }

    public function getErrorHotspots(int $days) : array
    {
        return $this->errorRepo->getErrorHotspots($days);
    }

    public function getWeeklyPerformanceAvg(int $offset) : float
    {
        return $this->performanceRepo->getWeeklyPerformanceAvg($offset);
    }

    public function getPendingEscalations() : array
    {
        return $this->escalationRepo->getPendingEscalations();
    }

    public function escalateIssue(int $id, string $newLevel, string $oldLevel) : void
    {
        $this->escalationRepo->escalateIssue($id, $newLevel, $oldLevel);
    }

    public function recordIssueEscalationMeta(int $id, string $newLevel) : bool
    {
        return $this->escalationRepo->recordIssueEscalationMeta($id, $newLevel);
    }

    public function escalateAlert(int $id, string $new, string $old) : void
    {
        $this->escalationRepo->escalateAlert($id, $new, $old);
    }

    public function acknowledgeAlert(int $id, ?int $userId, ?string $note) : bool
    {
        return $this->escalationRepo->acknowledgeAlert($id, $userId, $note);
    }

    public function acknowledgeSentryIssue(int $id, ?int $userId, ?string $note) : bool
    {
        return $this->escalationRepo->acknowledgeSentryIssue($id, $userId, $note);
    }

    public function autoResolveErrorAlerts() : int
    {
        return $this->escalationRepo->autoResolveErrorAlerts();
    }

    public function getEscalationStatistics() : object
    {
        return $this->escalationRepo->getEscalationStatistics();
    }

    public function checkTableExists(string $table) : bool
    {
        return $this->logRepo->checkTableExists($table);
    }

    public function countTableRows(string $table, string $where = '1=1') : int
    {
        return $this->logRepo->countTableRows($table, $where);
    }

    public function avgTableColumn(string $table, string $column) : float
    {
        return $this->logRepo->avgTableColumn($table, $column);
    }

    public function avgMetricValue(string $metric, int $hours = 24) : float
    {
        return $this->logRepo->avgMetricValue($metric, $hours);
    }

    public function getDailyCountSeries(string $table, int $days) : array
    {
        return $this->logRepo->getDailyCountSeries($table, $days);
    }

    public function getDailyAvgSeries(string $table, string $column, int $days, ?string $metric = null) : array
    {
        return $this->logRepo->getDailyAvgSeries($table, $column, $days, $metric);
    }

    public function getErrorLogs(int $perPage, int $offset) : array
    {
        return $this->logRepo->getErrorLogs($perPage, $offset);
    }

    public function findErrorById(int $id) : ?\stdClass
    {
        return $this->logRepo->findErrorById($id);
    }

    public function getSimilarErrors(string $message) : array
    {
        return $this->logRepo->getSimilarErrors($message);
    }

    public function getNotificationChannelsForSettings() : array
    {
        return $this->alertRepo->getNotificationChannelsForSettings();
    }

    public function getAlertRulesForSettings() : array
    {
        return $this->alertRepo->getAlertRulesForSettings();
    }

    public function toggleAlertRule(int $ruleId, bool $isActive) : bool
    {
        return $this->alertRepo->toggleAlertRule($ruleId, $isActive);
    }

    public function getTopErrorLogs() : array
    {
        return $this->logRepo->getTopErrorLogs();
    }

    public function getActiveAlertsForDashboard() : array
    {
        return $this->alertRepo->getActiveAlertsForDashboard();
    }
}
