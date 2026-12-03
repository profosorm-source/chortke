<?php

declare(strict_types=1);

namespace App\Services\Sentry\PerformanceMonitoring;

use App\Models\SentryModel;
use Core\Logger;
use App\Services\Sentry\Alerting\AlertDispatcher;

/**
 * 🚀 SentryPerformanceMonitor - مانیتورینگ عملکرد سیستم
 */
class SentryPerformanceMonitor
{


    /** @var array<string, mixed>|null */
    private ?array $currentTransaction = null;
    /** @var array<string, array<string, mixed>> */
    private array $spans = [];
    /** @var list<array<string, mixed>> */
    private array $queries = [];
    private float $startTime;
    private int $startMemory;

    // 🛡️ FIX-S31-29a: سقف بافرِ کوئری‌های «ذخیره‌شده» — قبلاً تا ۱۰۰۰ کوئری در
    // JSON هر request ذخیره می‌شد و جدول performance_transactions با DB_TRACK_QUERIES=true
    // رشد سریع/بی‌قابل‌مهاری داشت. مقدار از config('sentry.performance.max_stored_queries')
    // (پیش‌فرض ۵۰) خوانده می‌شود؛ شمارش‌های واقعی (query_count/N+1/slow) مستقل از این سقف باقی می‌مانند.
    private const DEFAULT_MAX_STORED_QUERIES = 50;
    // 🛡️ FIX-S31-29a: هر کوئری به ۲۰۰ کاراکتر قطع می‌شود (قبلاً ۵۰۰) — حجم JSON هر سطر محدود می‌ماند.
    private const MAX_QUERY_CHARS = 200;
    // 🛡️ FIX-S31-29d: نشت حافظه فقط وقتی پرچم می‌شود که تراکنش بلند بوده (>۳۰ ثانیه)
    // و حافظهٔ انتهای ≥۳ تراکنشِ متوالی یکنواخت رشد کرده باشد؛ در غیر این صورت debug.
    private const MEMORY_LEAK_MIN_DURATION_MS = 30000.0;
    private const MEMORY_LEAK_MIN_SAMPLES = 3;
    private const MEMORY_SAMPLE_WINDOW = 5;

    // 🛡️ FIX-S31-29a: شمارنده‌های واقعیِ مستقل از سقف بافر — بافر کوئری‌ها کوچک شد
    // اما تعداد کل/کند/الگوی N+1 برای کل request درست شمرده می‌شوند.
    private int $totalQueryCount = 0;
    private int $slowQueryCount = 0;
    /** @var array<string, int> */
    private array $queryPatternCounts = [];
    /** @var array<string, float> */
    private array $queryPatternDurations = [];
    // 🛡️ FIX-S31-29d: نمونه‌های حافظهٔ انتهای تراکنش‌های اخیرِ همین instance (ورکرهای
    // طولانی monitor را بین تراکنش‌ها نگه می‌دارند) — شواهد رشد یکنواخت؛ در reset() پاک نمی‌شوند.
    /** @var list<int> */
    private array $memorySamples = [];
    
    /** @var array<string, mixed> */
    private array $config = [
        'enabled' => true,
        'sample_rate' => 1.0,
        'slow_threshold' => 1000, // ms
        'memory_threshold' => 50 * 1024 * 1024, // 50MB
    ];

    private SentryModel $model;
    private Logger $logger;
    private AlertDispatcher $alertDispatcher;
    /** @param array<string, mixed> $config */
    public function __construct(
        SentryModel $model,
        Logger $logger,
        AlertDispatcher $alertDispatcher,
        array $config = []
    ) {        $this->model = $model;
        $this->logger = $logger;
        $this->alertDispatcher = $alertDispatcher;

        $this->config = array_merge($this->config, $config);
        
        // PM1: Calibrate timing back to application bootstrap entry bounds to fully capture request boot cost
        $this->startTime = isset($_SERVER['REQUEST_TIME_FLOAT']) ? floatval($_SERVER['REQUEST_TIME_FLOAT']) : microtime(true);
        $this->startMemory = memory_get_usage(true);
    }

    /**
     * 🎬 Start Transaction - شروع transaction جدید
     */
    /** @param array<string, mixed> $data */
    public function startTransaction(string $name, string $op = 'http.request', array $data = []): ?string
    {
        if (!$this->config['enabled'] || !$this->shouldSample()) {
            return null;
        }

        $transactionId = $this->generateId();

        $this->currentTransaction = [
            'transaction_id' => $transactionId,
            // 🛡️ FIX-S31-29b: نام تراکنش پیش از ذخیره نرمال می‌شود (عدد/hex/slug → توکن)
            // تا مسیرهای اسکنِ بات ردیف‌های بی‌نهایت متمایز نسازند.
            'name' => $this->normalizeTransactionName($name),
            'op' => $op,
            'start_timestamp' => microtime(true),
            'data' => $data,
            'tags' => [],
            // 🛡️ FIX-S31-29e: نرخ نمونه‌برداریِ persist (config('sentry.performance.sample_rate'))
            // یک‌بار به‌ازای تراکنش قرعه‌کشی می‌شود؛ خارج از نمونه → ردیابی در حافظه ادامه
            // می‌یابد ولی JSON سنگین و INSERT انجام نمی‌شود.
            'persist_sample' => $this->rollPersistSample(),
        ];

        return $transactionId;
    }

    /**
     * 🏁 Finish Transaction
     */
    /** @param array<string, mixed> $context */
    public function finishTransaction(array $context = []): void
    {
        if (!$this->currentTransaction) {
            return;
        }

        // 🛡️ FIX-S31-29b: درخواست‌های ۴۰۴ (اغلب اسکن بات / مسیرهای ناموجود) اصلاً
        // persist نمی‌شوند — رشد جدول و cardinality بی‌معنا مهار می‌شود؛ ردیابی در حافظه همین‌جا تمام می‌شود.
        $statusCode = int_value($context['status_code'] ?? 200);
        if ($statusCode === 404) {
            $this->logger->debug('sentry.performance.transaction_404_skipped', [
                'name' => str_value($this->currentTransaction['name'] ?? ''),
            ]);
            $this->reset();
            return;
        }

        // 🛡️ FIX-S31-29e: خارج از نمونه‌ی persist → ذخیره/JSON/هشدار انجام نمی‌شود (ردیابی در حافظه ادامه دارد).
        if (!($this->currentTransaction['persist_sample'] ?? true)) {
            $this->logger->debug('sentry.performance.persist_sampled_out', [
                'name' => str_value($this->currentTransaction['name'] ?? ''),
            ]);
            $this->reset();
            return;
        }

        $duration = (microtime(true) - $this->currentTransaction['start_timestamp']) * 1000;
        $requestDuration = (microtime(true) - $this->startTime) * 1000;
        $memoryUsed = memory_get_usage(true) - $this->startMemory;
        $peakMemory = memory_get_peak_usage(true);

        $transaction = array_merge($this->currentTransaction, [
            'duration' => $duration,
            'request_duration' => $requestDuration,
            'memory_used' => $memoryUsed,
            'peak_memory' => $peakMemory,
            'spans' => $this->spans,
            'queries' => $this->queries,
            // 🛡️ FIX-S31-29a: شمارش واقعی کل کوئری‌های request (نه فقط سقفِ بافر ذخیره‌سازی).
            'query_count' => $this->totalQueryCount,
            'slow_queries_count' => $this->countSlowQueries(),
            'status' => $this->determineStatus($context),
            'context' => $context,
        ]);

        $issues = $this->detectPerformanceIssues($transaction);
        if (!empty($issues)) {
            $transaction['issues'] = $issues;
        }

        $this->storeTransaction($transaction);
        $this->reset();
    }

    /**
     * ⏱️ Start Span
     */
    /** @param array<string, mixed> $data */
    public function startSpan(string $op, string $description, array $data = []): string
    {
        $spanId = $this->generateId();

        // PM2: Enforce in-memory heap container limits to suppress potential memory allocation leaks
        if (count($this->spans) >= 1000) {
            return $spanId;
        }

        $this->spans[$spanId] = [
            'span_id' => $spanId,
            'op' => $op,
            'description' => $description,
            'start_timestamp' => microtime(true),
            'data' => $data,
        ];

        return $spanId;
    }

    /**
     * ✅ Finish Span
     */
    /** @param array<string, mixed> $data */
    public function finishSpan(string $spanId, array $data = []): void
    {
        if (!isset($this->spans[$spanId])) {
            return;
        }

        $duration = (microtime(true) - $this->spans[$spanId]['start_timestamp']) * 1000;
        
        $spanData = is_array($this->spans[$spanId]['data'] ?? null) ? $this->spans[$spanId]['data'] : [];
        $this->spans[$spanId] = array_merge($this->spans[$spanId], [
            'duration' => $duration,
            'data' => array_merge($spanData, $data),
        ]);

        unset($this->spans[$spanId]['start_timestamp']);
    }

    /**
     * 🗄️ Track Query
     */
    /** @param array<int|string, mixed>|null $params */
    public function trackQuery(string $query, float $duration, ?array $params = null): void
    {
        // 🛡️ FIX-S31-29a: آمار واقعی (تعداد کل / کند / الگوی N+1) «قبل» از گاردِ بافر
        // محاسبه می‌شود تا کوچک‌شدن بافر ذخیره‌سازی، تشخیص مسائل را خراب نکند.
        $this->totalQueryCount++;
        if ($duration > 100) {
            $this->slowQueryCount++;
        }
        $sanitized = $this->sanitizeQuery($query);
        $pattern = $this->getQueryPattern($sanitized);
        $this->queryPatternCounts[$pattern] = ($this->queryPatternCounts[$pattern] ?? 0) + 1;
        $this->queryPatternDurations[$pattern] = ($this->queryPatternDurations[$pattern] ?? 0.0) + $duration;

        // PM2 + 🛡️ FIX-S31-29a: سقف بافر از config('sentry.performance.max_stored_queries')
        // خوانده می‌شود (پیش‌فرض ۵۰ — قبلاً ۱۰۰۰ سخت‌کد بود)؛ فقط «ذخیره» قطع می‌شود، نه ردیابی.
        // 🛡️ FIX-R31R2 (F7): مقدار 0 حالا «خاموشِ صریح» است — هیچ کوئری‌ای ذخیره نمی‌شود؛
        // قبلاً 0 با گاردِ maxStored < 1 بی‌سروصدا به پیش‌فرض 50 coerc می‌شد و اپراتور
        // راهی برای خاموش‌کردن ذخیره نداشت. مقادیر منفی/نامعتبر (رشتهٔ غیرعددی/null)
        // با sentinel -1 از int_value همچنان به پیش‌فرض 50 برمی‌گردند؛ شمارش‌های
        // واقعی (query_count/N+1/slow) مستقل از این سقف ادامه دارند.
        $maxStored = int_value(
            config('sentry.performance.max_stored_queries', self::DEFAULT_MAX_STORED_QUERIES),
            -1
        );
        if ($maxStored < 0) {
            $maxStored = self::DEFAULT_MAX_STORED_QUERIES;
        }
        if ($maxStored === 0) {
            return; // 0 = ذخیرهٔ کوئری خاموش؛ ردیابی/شمارش همین‌ بالا انجام شد
        }
        if (count($this->queries) >= $maxStored) {
            return;
        }

        $this->queries[] = [
            'query' => $sanitized,
            'duration' => $duration,
            'params_count' => $params ? count($params) : 0,
            'is_slow' => $duration > 100,
        ];
    }

    /**
     * @param array<string, mixed> $transaction
     * @return list<array<string, mixed>>
     */
    private function detectPerformanceIssues(array $transaction): array
    {
        $issues = [];

        // تشخیص context: CLI/Cron یا HTTP?
        $isCli = (PHP_SAPI === 'cli');

        if ($transaction['duration'] > $this->config['slow_threshold']) {
            $issues[] = [
                'type'      => 'slow_transaction',
                'severity'  => $transaction['duration'] > 3000 ? 'high' : 'medium',
                'message'   => 'Transaction took ' . round(float_value($transaction['duration'])) . 'ms',
                'threshold' => $this->config['slow_threshold'],
                'actual'    => $transaction['duration'],
            ];
        }

        // threshold context-aware:
        // HTTP request: ۱۰ query مشابه = N+1
        // CLI/Cron: ۵۰ query مشابه = N+1 (batch jobs تعداد بیشتری دارند)
        $nPlusOneThreshold = $isCli ? 50 : 10;
        $nPlusOnes = $this->detectNPlusOneQueries($nPlusOneThreshold);
        if (!empty($nPlusOnes)) {
            foreach ($nPlusOnes as $nPlusOne) {
                $issues[] = [
                    'type'           => 'n_plus_one_query',
                    'severity'       => 'high',
                    'message'        => 'Detected ' . int_value($nPlusOne['count'] ?? 0) . " similar queries (threshold: {$nPlusOneThreshold})",
                    'pattern'        => $nPlusOne['pattern'],
                    'count'          => $nPlusOne['count'],
                    'total_duration' => $nPlusOne['total_duration'],
                    'context'        => $isCli ? 'cli' : 'http',
                ];
            }
        }

        $slowQueries = $this->getSlowQueries(100);
        if (!empty($slowQueries)) {
            $issues[] = [
                'type'    => 'slow_queries',
                'severity'=> 'medium',
                // 🛡️ FIX-S31-29a: شمارش واقعی (slowQueryCount) — بافر نمونه‌ها فقط برای ۵ نمونهٔ اول است.
                'message' => $this->slowQueryCount . ' slow queries detected',
                'count'   => $this->slowQueryCount,
                'queries' => array_slice($slowQueries, 0, 5),
            ];
        }

        // 🛡️ FIX-S31-29d: مدت‌زمان تراکنش به تشخیص نشت حافظه پاس می‌شود (گیت ≥۳۰s).
        $memoryLeak = $this->detectMemoryLeak(float_value($transaction['duration']));
        if ($memoryLeak) {
            $issues[] = $memoryLeak;
        }

        // threshold too_many_queries هم context-aware
        // 🛡️ FIX-S31-29a: از totalQueryCount واقعی استفاده می‌شود (بافر ذخیره‌سازی ممکن است کوتاه‌تر از تعداد واقعی باشد).
        $tooManyThreshold = $isCli ? 500 : 50;
        if ($this->totalQueryCount > $tooManyThreshold) {
            $issues[] = [
                'type'    => 'too_many_queries',
                'severity'=> $isCli ? 'low' : 'medium',
                'message' => $this->totalQueryCount . ' queries in single ' . ($isCli ? 'CLI run' : 'request'),
                'count'   => $this->totalQueryCount,
                'context' => $isCli ? 'cli' : 'http',
            ];
        }

        return $issues;
    }

    /** @param array<string, mixed> $transaction */
    private function storeTransaction(array $transaction): void
    {
        try {
            $this->model->storePerformanceTransaction([
                'transaction_id' => $transaction['transaction_id'],
                'name' => $transaction['name'],
                'op' => $transaction['op'],
                'duration' => $transaction['duration'],
                'memory_used' => $transaction['memory_used'],
                'peak_memory' => $transaction['peak_memory'],
                'query_count' => $transaction['query_count'],
                'slow_queries_count' => $transaction['slow_queries_count'],
                'status' => $transaction['status'],
                // 🛡️ FIX-R31R2 (F2): ستون‌های JSON با JSON_INVALID_UTF8_SUBSTITUTE —
                // بایت invalid UTF-8 (کوئری/context باینری) قبلاً json_encode را به
                // false می‌انداخت → ستون خالی در حالی که ردیف تراکنش درج می‌شد
                // (کلاس خرابی S31-18 برای payloads). بایت نامعتبر با U+FFFD جایگزین
                // می‌شود تا داده حفظ شود.
                'spans' => json_encode($transaction['spans'], JSON_INVALID_UTF8_SUBSTITUTE),
                'queries' => json_encode($transaction['queries'], JSON_INVALID_UTF8_SUBSTITUTE),
                'issues' => json_encode($transaction['issues'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE),
                'context' => json_encode($transaction['context'], JSON_INVALID_UTF8_SUBSTITUTE),
            ]);

            if (!empty($transaction['issues'])) {
                $this->handlePerformanceAlert($transaction);
            }

        } catch (\Throwable $e) {
            $this->logger->error('Failed to store transaction', ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $transaction */
    private function handlePerformanceAlert(array $transaction): void
    {
        $issues = is_array($transaction['issues'] ?? null) ? $transaction['issues'] : [];
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'high') {
                $this->alertDispatcher->dispatch([
                    'type' => 'performance',
                    'severity' => $issue['severity'],
                    'title' => 'Performance Issue: ' . $issue['type'],
                    'message' => $issue['message'],
                    'metadata' => [
                        'transaction' => $transaction['name'],
                        'duration' => $transaction['duration'],
                        'issue_type' => $issue['type'],
                    ],
                ]);
            }
        }
    }

    private function sanitizeQuery(string $query): string
    {
        $sanitized = (string) preg_replace('/\bVALUES\s*\([^)]+\)/i', 'VALUES (?)', $query);
        $sanitized = (string) preg_replace('/= ?\?/', '= ?', $sanitized);
        // 🛡️ FIX-S31-29a: قطع به ۲۰۰ کاراکتر (قبلاً ۵۰۰) — حجم JSON هر تراکنش کوچک می‌ماند.
        // 🛡️ FIX-S31-18 (بازبینی T31): قطع باید مرز نویسهٔ UTF-8 را حفظ کند — SQL می‌تواند
        // literal فارسی داشته باشد؛ substr خام UTF-8 نامعتبر می‌ساخت و json_encode ستون
        // queries به false سقوط می‌کرد (کل بافر کوئری‌ها در persist گم می‌شد).
        return $this->truncateUtf8($sanitized, self::MAX_QUERY_CHARS);
    }

    /**
     * 🛡️ FIX-S31-18 (بازبینی T31): قطع بایت-محور با احترام به مرز نویسهٔ UTF-8.
     * mb_strcut روی ورودی UTF-8 معتبر مرز را حفظ می‌کند؛ ورودیِ غیر-UTF-8
     * (باینری/لاگ قدیمی) به substr خام برمی‌گردد تا رفتار پیشین حفظ شود.
     */
    private function truncateUtf8(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        if (preg_match('//u', $text) === 1) {
            $cut = mb_strcut($text, 0, $maxBytes, 'UTF-8');
            return is_string($cut) && $cut !== '' ? $cut : substr($text, 0, $maxBytes);
        }
        return substr($text, 0, $maxBytes);
    }

    /**
     * 🛡️ FIX-S31-29b: نرمال‌سازی نام تراکنش — مهار cardinality جدول
     * performance_transactions. الگوها (به‌ترتیب):
     *   UUID کامل → :uuid | hex ≥8 کاراکتری → :hash | id عددی → :id |
     *   segmentهای بلند slug-مانند (≥۲۴ کاراکتر از [a-z0-9-]) → :slug
     * مسیرهای اسکن بات (.env، wp-login-<slug>، و غیره) دیگر ردیف متمایز نمی‌سازند.
     * (TracingMiddleware هم نرمال‌سازی مشابهی دارد؛ این لایه دفاع دوم برای هر caller دیگر است.)
     */
    private function normalizeTransactionName(string $name): string
    {
        $normalized = preg_replace(
            [
                '#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?=/|$)#i',
                '#/[0-9a-f]{8,}(?=/|$)#i',
                '#/\d+(?=/|$)#',
                '#/[a-z0-9][a-z0-9-]{23,}(?=/|$)#i',
            ],
            ['/:uuid', '/:hash', '/:id', '/:slug'],
            $name
        );

        return trim(str_value($normalized !== null ? $normalized : $name));
    }

    /**
     * 🛡️ FIX-S31-29e: قرعه‌کشی نمونه‌برداریِ persist — از
     * config('sentry.performance.sample_rate', 1.0) خوانده می‌شود.
     * 🛡️ FIX-R31R2: random_int به‌جای mt_rand — پین S24 (صفر prng ضعیف در
     * Services) T31R1 آن را نادیده گرفته بود؛ random_int هم به همان سبکی است
     * و اختلاف احتمالی‌اش برای تصمیم نمونه‌برداری بی‌اهمیت است.
     * خارج از نمونه: ردیابی در حافظه ادامه دارد ولی persist/JSON/هشدار skip می‌شود.
     */
    private function rollPersistSample(): bool
    {
        $rate = float_value(config('sentry.performance.sample_rate', 1.0));
        if ($rate >= 1.0) {
            return true;
        }
        if ($rate <= 0.0) {
            return false;
        }
        return (random_int(1, 10000) / 10000) <= $rate;
    }

    private function generateId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * Deterministic sampling — هماهنگ با SentryErrorMonitor.shouldCapture
     * یک request مشخص یا هر دو trace رو میگیره یا هیچکدوم
     */
    private function shouldSample(): bool
    {
        $sampleRate = float_value($this->config['sample_rate'] ?? 1.0);
        if ($sampleRate >= 1.0) return true;
        if ($sampleRate <= 0.0) return false;

        // Request headers are untrusted/mixed input. Accept only a non-empty
        // string and fall back deterministically when headers are unavailable.
        $traceCandidates = [
            app()->request->header('x-request-id'),
            app()->request->header('unique-id'),
        ];
        $traceId = '';
        foreach ($traceCandidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $traceId = trim($candidate);
                break;
            }
        }
        if ($traceId === '') {
            $traceId = get_client_ip() . '|' . get_user_agent();
        }

        $hashValue = hexdec(substr(md5($traceId), 0, 8));
        $maxLimit = 0xFFFFFFFF;

        return ($hashValue / $maxLimit) <= $sampleRate;
    }

    private function countSlowQueries(): int
    {
        // 🛡️ FIX-S31-29a: شمارش واقعی کل کوئری‌های کند request — مستقل از سقف بافر ذخیره‌سازی.
        return $this->slowQueryCount;
    }

    /** @param array<string, mixed> $context */
    private function determineStatus(array $context): string
    {
        $statusCode = $context['status_code'] ?? 200;
        if ($statusCode >= 500) return 'internal_error';
        if ($statusCode >= 400) return 'invalid_argument';
        if ($statusCode >= 300) return 'redirect';
        return 'ok';
    }

    private function reset(): void
    {
        $this->currentTransaction = null;
        $this->spans = [];
        $this->queries = [];
        // 🛡️ FIX-S31-29a: شمارنده‌های مستقلِ بافر هم ریست می‌شوند (به‌ازای هر تراکنش).
        $this->totalQueryCount = 0;
        $this->slowQueryCount = 0;
        $this->queryPatternCounts = [];
        $this->queryPatternDurations = [];
        // 🛡️ FIX-S31-29d: نمونه‌های حافظه عمداً پاک نمی‌شوند — شواهد بین‌تراکنشیِ رشد یکنواخت‌اند.
        // اصلاح کلیدی مدیریت حافظه در ورکرهای طولانی‌مدت (APM Heap Memory GC Shield):
        // فراخوانی صریح زباله‌روب سیستم جهت آزادسازی حافظه اشغال‌شده توسط استریم‌های پایش عملکرد در دیمن‌های پس‌زمینه
        if (function_exists('gc_enabled') && gc_enabled() && function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }

    /** @return array<string, mixed> */
    public function getStatistics(string $period = 'today'): array
    {
        $stats = $this->model->getPerformanceAggregates($period);

        return [
            'total_transactions' => $stats->total_transactions ?? 0,
            'avg_duration' => round(floatval($stats->avg_duration ?? 0), 2),
            'max_duration' => round(floatval($stats->max_duration ?? 0), 2),
            'avg_queries' => round(floatval($stats->avg_queries ?? 0), 2),
            'transactions_with_slow_queries' => $stats->transactions_with_slow_queries ?? 0,
            'avg_memory_mb' => round((floatval($stats->avg_memory ?? 0)) / 1024 / 1024, 2),
        ];
    }

    /** @return list<\stdClass> */
    public function getSlowestTransactions(int $limit = 10): array
    {
        return $this->model->getSlowestTransactions($limit);
    }

    /** @return list<array<string, mixed>> */
    private function detectNPlusOneQueries(int $threshold = 10): array
    {
        // 🛡️ FIX-S31-29a: شمارش الگوها به‌صورت incremental در trackQuery نگه داشته
        // می‌شود (فقط pattern => count/duration، بدون متن کوئری) — با کوچک‌شدن بافر
        // ذخیره‌سازی، N+1 همچنان روی «کل» کوئری‌های request تشخیص داده می‌شود.
        $nPlusOnes = [];
        foreach ($this->queryPatternCounts as $pattern => $count) {
            if ($count > $threshold) {
                $nPlusOnes[] = [
                    'pattern'        => str_value($pattern),
                    'count'          => $count,
                    'total_duration' => float_value($this->queryPatternDurations[$pattern] ?? 0.0),
                ];
            }
        }
        return $nPlusOnes;
    }

    private function getQueryPattern(string $query): string
    {
        // PM3: Strengthen query pattern normalizer using strict multi-scanner regex heuristics
        
        // 1. Standardize string literal values (both double and single quoted literals)
        $pattern = preg_replace('/([\'"])(.*?)(?<!\\\\)\1/', '?', $query);

        // 2. Consolidate multiple numeric entries inside IN () structures into a singular symbol
        $pattern = preg_replace('/\bIN\s*\([^)]*\)/i', 'IN (?)', $pattern ?: '');

        // 3. Convert all remaining floating points and integer values to parameter tokens
        $pattern = preg_replace('/\b\d+(\.\d+)?\b/', '?', $pattern ?: '');

        // 4. Compress whitespace layouts down to standardized spaces
        $pattern = preg_replace('/\s+/', ' ', $pattern ?: '');

        return trim((string)$pattern);
    }

    /** @return list<array<string, mixed>> */
    private function getSlowQueries(float $threshold = 100): array
    {
        return array_filter($this->queries, fn($q) => $q['duration'] > $threshold);
    }

    /**
     * 🛡️ FIX-S31-29d: تشخیص نشت حافظه سخت‌گیر شد — قبلاً هر request سنگینِ مشروع یا
     * ورکر طولانی با رشد > آستانه بلافاصله issue با severity=high می‌ساخت.
     * اکنون دو شرط لازم است:
     *   ۱) مدت تراکنش > ۳۰ ثانیه (MEMORY_LEAK_MIN_DURATION_MS)
     *   ۲) رشد یکنواخت حافظهٔ انتهای ≥۳ تراکنشِ متوالیِ همین instance
     * وگرنه فقط لاگ debug ثبت می‌شود (بدون issue/هشدار).
     */
    private function detectMemoryLeak(float $durationMs): ?array
    {
        $currentMemory = memory_get_usage(true);
        $peakMemory = memory_get_peak_usage(true);
        $memoryGrowth = $currentMemory - $this->startMemory;

        // نمونهٔ فعلی همیشه ثبت می‌شود (پنجرهٔ محدود) تا شواهد بین‌تراکنشی به‌روز بماند.
        $this->recordMemorySample($currentMemory);

        if ($memoryGrowth > $this->config['memory_threshold']) {
            $monotonic = $this->hasMonotonicMemoryGrowth();

            if ($durationMs <= self::MEMORY_LEAK_MIN_DURATION_MS || !$monotonic) {
                // رشد غیرقابل‌اتکا (request سنگینِ کوتاه یا رشد غیر یکنواخت) — فقط debug.
                $this->logger->debug('sentry.performance.memory_growth_below_leak_criteria', [
                    'growth_mb'    => round($memoryGrowth / 1024 / 1024, 2),
                    'duration_ms'  => round($durationMs),
                    'monotonic'    => $monotonic,
                    'sample_count' => count($this->memorySamples),
                ]);
                return null;
            }

            return [
                'type' => 'memory_leak',
                'severity' => 'high',
                'message' => 'Memory growth of ' . round($memoryGrowth / 1024 / 1024, 2) . 'MB over ' . round($durationMs / 1000) . 's with monotonic growth across samples',
                'start_memory' => $this->startMemory,
                'current_memory' => $currentMemory,
                'peak_memory' => $peakMemory,
                'growth' => $memoryGrowth,
                'growth_mb' => round($memoryGrowth / 1024 / 1024, 2),
            ];
        }
        return null;
    }

    /**
     * 🛡️ FIX-S31-29d: ثبت نمونهٔ حافظهٔ انتهای تراکنش (پنجرهٔ MEMORY_SAMPLE_WINDOW).
     */
    private function recordMemorySample(int $memory): void
    {
        $this->memorySamples[] = $memory;
        if (count($this->memorySamples) > self::MEMORY_SAMPLE_WINDOW) {
            $this->memorySamples = array_slice($this->memorySamples, -self::MEMORY_SAMPLE_WINDOW);
        }
    }

    /**
     * 🛡️ FIX-S31-29d: آیا MEMORY_LEAK_MIN_SAMPLES نمونهٔ آخر، هر یک اکیداً بزرگ‌تر از قبلی است؟
     */
    private function hasMonotonicMemoryGrowth(): bool
    {
        if (count($this->memorySamples) < self::MEMORY_LEAK_MIN_SAMPLES) {
            return false;
        }
        $last = array_slice($this->memorySamples, -self::MEMORY_LEAK_MIN_SAMPLES);
        return $last[0] < $last[1] && $last[1] < $last[2];
    }
}
