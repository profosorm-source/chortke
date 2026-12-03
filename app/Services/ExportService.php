<?php

namespace App\Services;

use App\Models\ExportData;

use App\Contracts\LoggerInterface;
use Core\Session;
use App\Services\Shared\PolicyService;
use Core\RateLimiter;
use App\Repositories\Sentry\Concerns\MasksPiiData;

class ExportService
{
    // 🛡️ FIX-M09-4 (Section 32): ماسک PII ستون context خروجی Audit — همان trait
    // یکپارچهٔ Sentry (ایمیل/موبایل/رازها + درخت JSON) برای خروجی CSV ممیزی.
    use MasksPiiData;

    private ExportData $exportData;
    private Session $session;
    private PolicyService $policyService;
    private RateLimiter $rateLimiter;
    public function __construct(
        ExportData $exportData,
        Session $session,
        PolicyService $policyService,
        RateLimiter $rateLimiter
    ) {        $this->exportData = $exportData;
        $this->session = $session;
        $this->policyService = $policyService;
        $this->rateLimiter = $rateLimiter;

            }
    /**
     * خروجی CSV (Streaming version)
     *
     * 🔓 FIX-H07-4 (Section 32): پارامتر maxRows — کوئری‌های ExportData روی سقف
     * MAX_EXPORT_LIMIT=5000 قفل‌اند و سقف قبلاً بی‌سروصدا اعمال می‌شد؛ حالا هنگام
     * رسیدن به سقف، ردیف نشانهٔ «خروجی ناقص» + هدر X-Export-Truncated افزوده
     * می‌شود تا خروجی صادقانه باشد (صفحه ادعای stream دارد).
     */
    /** @param list<string> $headers */
    public function exportCsvStream(array $headers, \PDOStatement $stmt, string $filename, bool $maskPii = false, int $maxRows = 0): void
    {
        $filename = \preg_replace('/[^a-zA-Z0-9_\-]/', '', $filename) . '_' . \date('Y-m-d_His') . '.csv';

        \header('Content-Type: text/csv; charset=UTF-8');
        \header('Content-Disposition: attachment; filename="' . $filename . '"');
        \header('Cache-Control: no-cache, no-store, must-revalidate');
        \header('Pragma: no-cache');
        \header('Expires: 0');

        // BOM for UTF-8 Excel compatibility
        echo "\xEF\xBB\xBF";

        $output = \fopen('php://output', 'w');
        if ($output === false) {
            return;
        }

        // Header
        \fputcsv($output, $headers, separator: ',', enclosure: '"', escape: '\\');

        // Rows (Streamed)
        $rowCount = 0;
        $truncated = false;
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                continue;
            }
            if ($maskPii) {
                $row = $this->maskSensitiveData($row);
            }
            $row = $this->sanitizeRowForCsv($row);
            \fputcsv($output, \array_values($row), separator: ',', enclosure: '"', escape: '\\');
            $rowCount++;
            if ($maxRows > 0 && $rowCount >= $maxRows) {
                // LIMIT از قبل در کوئری است؛ رسیدن به سقف یعنی دادهٔ احتمالاً بیشتر
                // از این بوده — نشانهٔ صادقانه در انتهای فایل.
                $truncated = true;
                break;
            }
            if (\connection_aborted()) break;
        }

        if ($truncated) {
            if (!\headers_sent()) {
                \header('X-Export-Truncated: ' . (string)$maxRows);
            }
            \fputcsv(
                $output,
                // متن فارسی (مخاطب ادمین فارسی‌زبان است) — الگوی گزارش S32:
                // «خروجی در سقف N ردیف بریده شد — فیلترها را محدودتر کنید»
                ['#NOTE: خروجی در سقف ' . (string)$maxRows . ' ردیف بریده شد — فیلترها را محدودتر کنید'],
                separator: ',',
                enclosure: '"',
                escape: '\\'
            );
        }

        \fclose($output);
    }

    /**
     * خروجی CSV از آرایه‌ی آماده (نسخه‌ی غیر-streaming)
     * مکمل exportCsvStream برای مواردی که داده از قبل در آرایه پردازش شده است.
     */
    /** @param list<string> $headers
     *  @param list<array<int|string, mixed>> $rows */
    public function exportCsv(array $headers, array $rows, string $filename): void
    {
        $filename = \preg_replace('/[^a-zA-Z0-9_\-]/', '', $filename) . '_' . \date('Y-m-d_His') . '.csv';

        \header('Content-Type: text/csv; charset=UTF-8');
        \header('Content-Disposition: attachment; filename="' . $filename . '"');
        \header('Cache-Control: no-cache, no-store, must-revalidate');
        \header('Pragma: no-cache');
        \header('Expires: 0');

        echo "\xEF\xBB\xBF";

        $output = \fopen('php://output', 'w');
        if ($output === false) {
            return;
        }
        \fputcsv($output, $headers, separator: ',', enclosure: '"', escape: '\\');

        foreach ($rows as $row) {
            $csvRow = $this->sanitizeRowForCsv((array)$row);
            \fputcsv($output, \array_values($csvRow), separator: ',', enclosure: '"', escape: '\\');
        }

        \fclose($output);
    }

    /**
     * ماسک کردن داده‌های حساس
     */
    /** @param array<string, mixed> $row
     *  @return array<string, mixed> */
    private function maskSensitiveData(array $row): array
    {
        // 🛡️ FIX-M09-4 (Section 32): ستون context ممیزی (JSON با ایمیل/IP/راز)
        // پیش از این خام چاپ می‌شد — حالا از همان قرارداد ماسک Sentry می‌گذرد
        // (ایمیل u***@domain، موبایل/کارت، رازهای key=value و درخت JSON) و
        // IPهای درون‌متن هم مثل ستون ip_address ماسک می‌شوند.
        if (isset($row['context']) && is_scalar($row['context'])) {
            $row['context'] = $this->maskContextColumn((string)$row['context']);
        }
        if (isset($row['email'])) {
            $parts = explode('@', (string)(is_scalar($row['email']) ? $row['email'] : ''));
            if (count($parts) === 2) {
                $row['email'] = substr($parts[0], 0, 3) . '***@' . $parts[1];
            }
        }
        if (isset($row['mobile'])) {
            $row['mobile'] = substr((string)(is_scalar($row['mobile']) ? $row['mobile'] : ''), 0, 4) . '***' . substr((string)(is_scalar($row['mobile']) ? $row['mobile'] : ''), -2);
        }
        // 🛡️ FIX-S31-35: IP هم PII است — خروجی CSV ممیزی پیش از این با maskPii=true
        // هم IP خام چاپ می‌کرد چون فقط email/mobile ماسک می‌شد. IPv4: آخرین اکتت
        // ماسک (هم‌بستگی شبکه/محدوده حفظ می‌شود)؛ IPv6: نیمهٔ دوم ماسک.
        if (isset($row['ip_address']) && is_scalar($row['ip_address'])) {
            $ip = (string)$row['ip_address'];
            if (str_contains($ip, ':')) {
                $parts = explode(':', $ip);
                $half = max(1, intdiv(count($parts), 2));
                $row['ip_address'] = implode(':', array_slice($parts, 0, $half)) . str_repeat(':x', max(1, count($parts) - $half));
            } elseif (preg_match('/^(\d+\.\d+\.\d+)\.(\d+)$/', $ip, $m)) {
                $row['ip_address'] = $m[1] . '.x';
            }
        }
        return $row;
    }

    /**
     * 🛡️ FIX-M09-4 (Section 32): ماسک ستون context — ترکیب trait یکپارچهٔ Sentry
     * (ایمیل/موبایل/کارت/راز + درخت JSON) با ماسک IP هم‌قرارداد ستون ip_address
     * (IPv4: آخرین اکتت؛ IPv6: نیمهٔ دوم).
     */
    private function maskContextColumn(string $context): string
    {
        $masked = $this->maskPii($context);

        // IPv4 درون‌متن: آخرین اکتت ماسک (هم‌قرارداد maskSensitiveData/ip_address)
        $masked = preg_replace(
            '/(?<![\d.])(\d{1,3}\.\d{1,3}\.\d{1,3})\.(\d{1,3})(?![\d.])/',
            '$1.x',
            (string)$masked
        );

        // IPv6 درون‌متن: نیمهٔ دوم ماسک (هم‌قرارداد ستون ip_address) — فقط
        // رشته‌هایی که واقعاً IPv6 معتبرند (زمان «21:43:59» هم از نظر کاراکتری
        // شبیهاس ولی IPv6 نیست و نباید ماسک شود).
        $masked = preg_replace_callback(
            '/(?<![0-9A-Za-z:.])([0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7})(?![0-9A-Za-z:.])/',
            static function (array $m): string {
                $candidate = $m[1];
                if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                    return $candidate;
                }
                $parts = explode(':', $candidate);
                $half = max(1, intdiv(count($parts), 2));
                return implode(':', array_slice($parts, 0, $half))
                    . str_repeat(':x', max(1, count($parts) - $half));
            },
            (string)$masked
        );

        return is_string($masked) ? $masked : $context;
    }

    /**
     * ردیف را برای خروجی CSV امن و scalar می‌کند.
     * این متد قرارداد واحدِ تبدیل است: خروجی همیشه scalar|string|null است
     * تا fputcsv بتواند مستقیماً روی آن کار کند (بدون وصله در محل مصرف).
     *
     * @param array<int|string, mixed> $row
     * @return array<string, bool|float|int|string|null>
     */
    private function sanitizeRowForCsv(array $row): array
    {
        foreach ((array)$row as $key => $value) {
            // ۱. مقادیر غیر scalar را به string تبدیل کن (CSV فقط scalar قبول می‌کند)
            if (!is_scalar($value) && $value !== null) {
                $value = json_encode($value) ?: '';
            }
            // ۲. حفاظت ضد formula injection
            // 🔓 FIX-H07-6 + FIX-M09-3 (Section 32): نگهبان قبلی «-» را هم کوت می‌کرد
            // و اعداد منفی را متن می‌ساخت؛ به‌علاوه Tab/CR خام را نمی‌گرفت. اکنون
            // فقط رشته‌های فرمول‌پذیر (= + @ ، پیشوند Tab/CR، «-»/فاصلهٔ غیرعددی)
            // کوت می‌شوند — عدد منفیٔ خالص دست‌نخورده می‌ماند.
            if (is_string($value) && $this->needsFormulaQuote($value)) {
                $value = "'" . $value;
            }
            $row[$key] = $value;
        }
        /** @var array<string, bool|float|int|string|null> $row */
        return $row;
    }

    /**
     * 🔓 FIX-H07-6 + FIX-M09-3 (Section 32): تشخیص رشتهٔ فرمول‌پذیر CSV/Excel —
     * شروع با = + @ ، پیشوند خام Tab/CR (OWASP)، یا «-»/فاصله که ادامهٔ آن عدد
     * خالص نیست. اعداد منفی (شامل اعشار/نمایی) هرگز کوت نمی‌شوند.
     */
    private function needsFormulaQuote(string $value): bool
    {
        if ($value !== '' && ($value[0] === "\t" || $value[0] === "\r")) {
            return true;
        }
        $trimmed = ltrim($value, " \t\r\n");
        if ($trimmed === '') {
            return false; // فقط فاصله — فرمول نیست
        }
        $first = $trimmed[0];
        if ($first === '=' || $first === '+' || $first === '@') {
            return true;
        }
        if ($first === '-') {
            // عدد منفیٔ خالص فرمول نیست؛ بقیهٔ «-...» (مثل -2+3 یا -cmd) کوت می‌شود
            return preg_match('/^-(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) !== 1;
        }
        return false;
    }

    private function authorizeExport(string $permission): void
    {
        $userIdValue = $this->session->get('user_id');
        $userId = is_int($userIdValue) ? $userIdValue : (is_numeric($userIdValue) ? (int)$userIdValue : 0);

        if (!$userId || !$this->policyService->authorizeById($permission, $userId)) {
            $response = (new \Core\Response())->setStatusCode(403);
            $response->json(['success' => false, 'error' => 'Unauthorized export attempt']);
            throw new \Core\Exceptions\HttpResponseException($response);
        }

        $key = 'export:' . $userId . ':' . $permission;
        // FIX-8a: واحد decay «دقیقه» است — 3600 قبلاً ۶۰ ساعت بلاک می‌کرد؛
        // کامنت/خطای زیر گویای قصد «۵ خروجی در ساعت» است ⇒ 60 دقیقه (الگوی H-10).
        if (!$this->rateLimiter->attempt($key, 5, 60)) { // 5 exports per hour (decay unit = MINUTES)
            $response = (new \Core\Response())->setStatusCode(429);
            $response->json(['success' => false, 'error' => 'Rate limit exceeded: Maximum 5 exports per hour']);
            throw new \Core\Exceptions\HttpResponseException($response);
        }
    }

    /**
     * خروجی JSON
     */
    /** @param array<string, mixed> $data */
    /** @param array<mixed> $data */
    public function exportJson(array $data, string $filename): void
    {
        $filename = \preg_replace('/[^a-zA-Z0-9_\-]/', '', $filename) . '_' . \date('Y-m-d_His') . '.json';

        \header('Content-Type: application/json; charset=UTF-8');
        \header('Content-Disposition: attachment; filename="' . $filename . '"');
        \header('Cache-Control: no-cache');

        echo \json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    /**
     * آماده‌سازی داده‌ها برای خروجی کاربران
     */
    /** @param array<string, mixed> $filters
     *  @return array{headers: list<string>, rows: list<array<int, mixed>>} */
    public function prepareUsersExport(array $filters = []): array
    {
        $dateFrom = isset($filters['date_from']) && is_scalar($filters['date_from']) ? (string)$filters['date_from'] : null;
        $dateTo = isset($filters['date_to']) && is_scalar($filters['date_to']) ? (string)$filters['date_to'] : null;

        $rows = $this->exportData->getUsers($dateFrom, $dateTo);

        $headers = ['شناسه', 'نام', 'ایمیل', 'موبایل', 'سطح', 'وضعیت', 'تاریخ ثبت‌نام', 'آخرین ورود', 'موجودی تومان', 'موجودی تتر'];

        // FIX (S-M review round 8-e): users.status رشتهٔ ENUM است
        // ('active','inactive','suspended','locked','locked_2fa','banned','deleted')
        // — نگاشت عددیِ قبلی (0..3) هر ردیفی را «غیرفعال» می‌کرد.
        $statusMap = [
            'active' => 'فعال',
            'inactive' => 'غیرفعال',
            'suspended' => 'تعلیق',
            'locked' => 'مسدود',
            'locked_2fa' => 'قفل دومرحله‌ای',
            'banned' => 'بن‌شده',
            'deleted' => 'حذف‌شده',
        ];

        $formatted = [];
        foreach ($rows as $row) {
            $r = (object)$row;
            $statusValue = is_scalar($r->status ?? null) ? (string)($r->status ?? '') : '';
            $formatted[] = [
                $r->id,
                $r->full_name,
                $r->email,
                $r->mobile ?? '',
                $r->level_slug ?? 'silver',
                $statusMap[$statusValue] ?? 'نامشخص',
                $r->created_at,
                $r->last_login ?? '',
                $r->balance_irt,
                $r->balance_usdt,
            ];
        }

        return ['headers' => $headers, 'rows' => $formatted];
    }

    /**
     * آماده‌سازی داده‌ها برای خروجی تراکنش‌ها
     */
    /** @param array<string, mixed> $filters
     *  @return array{headers: list<string>, rows: list<array<int, mixed>>} */
    public function prepareTransactionsExport(array $filters = []): array
    {
        $dateFrom = isset($filters['date_from']) && is_scalar($filters['date_from']) ? (string)$filters['date_from'] : null;
        $dateTo = isset($filters['date_to']) && is_scalar($filters['date_to']) ? (string)$filters['date_to'] : null;
        $type = isset($filters['type']) && is_scalar($filters['type']) ? (string)$filters['type'] : null;
        $status = isset($filters['status']) && is_scalar($filters['status']) ? (string)$filters['status'] : null;

        $rows = $this->exportData->getTransactions($dateFrom, $dateTo, $type, $status);

        $headers = ['شناسه', 'شماره تراکنش', 'کاربر', 'نوع', 'ارز', 'مبلغ', 'قبل', 'بعد', 'وضعیت', 'تاریخ'];

        $formatted = [];
        foreach ($rows as $row) {
            $r = (object)$row;
            $formatted[] = [
                $r->id,
                $r->transaction_id,
                $r->full_name ?? '',
                $r->type,
                $r->currency,
                $r->amount,
                $r->balance_before,
                $r->balance_after,
                $r->status,
                $r->created_at,
            ];
        }

        return ['headers' => $headers, 'rows' => $formatted];
    }

    /**
     * خروجی کاربران
     */
    /** @param array<string, mixed> $filters */
    public function exportUsers(array $filters = []): void
    {
        $this->authorizeExport('admin.export.users');

        $dateFrom = isset($filters['from']) && is_scalar($filters['from']) ? (string)$filters['from'] : null;
        $dateTo = isset($filters['to']) && is_scalar($filters['to']) ? (string)$filters['to'] : null;
        $kycStatus = isset($filters['kyc_status']) && is_scalar($filters['kyc_status']) ? (string)$filters['kyc_status'] : null;
        $tierLevel = isset($filters['level_slug']) && is_scalar($filters['level_slug']) ? (string)$filters['level_slug'] : null;

        $stmt = $this->exportData->getUsersStatement($dateFrom, $dateTo, $kycStatus, $tierLevel);

        // 🔓 FIX-H07-5 (Section 32): هدرها با SELECT (۱۱ ستون) هم‌تراز شدند — دو
        // ستون موجودی (balance_irt/balance_usdt) در ردیف‌ها بودند ولی هدر نداشتند.
        $headers = ['#', 'نام', 'ایمیل', 'موبایل', 'KYC', 'سطح', 'وضعیت', 'تاریخ', 'آخرین ورود', 'موجودی تومان', 'موجودی تتر'];

        $this->exportCsvStream($headers, $stmt, 'users_export', true, ExportData::MAX_EXPORT_LIMIT);
    }

    /**
     * خروجی تراکنش‌ها
     */
    /** @param array<string, mixed> $filters */
    public function exportTransactionsStream(array $filters = []): void
    {
        $this->authorizeExport('admin.export.transactions');

        $dateFrom = isset($filters['from']) && is_scalar($filters['from']) ? (string)$filters['from'] : null;
        $dateTo = isset($filters['to']) && is_scalar($filters['to']) ? (string)$filters['to'] : null;
        $type = isset($filters['type']) && is_scalar($filters['type']) ? (string)$filters['type'] : null;
        $status = isset($filters['status']) && is_scalar($filters['status']) ? (string)$filters['status'] : null;
        // 🔓 FIX-H07-1 (Section 32): فیلتر ارز تراکنش‌ها — filters() کنترلر مقدار را
        // دور می‌ریخت و این متد هم currency را به کوئری پاس نمی‌داد (فیلتر بی‌اثر).
        $currency = isset($filters['currency']) && is_scalar($filters['currency']) ? (string)$filters['currency'] : null;

        $stmt = $this->exportData->getTransactionsStatement($dateFrom, $dateTo, $type, $status, $currency);

        $headers = ['#', 'شماره تراکنش', 'نام کاربر', 'نوع', 'ارز', 'مبلغ', 'قبل', 'بعد', 'وضعیت', 'تاریخ'];

        $this->exportCsvStream($headers, $stmt, 'transactions_export', false, ExportData::MAX_EXPORT_LIMIT);
    }

    /**
     * خروجی برداشت‌ها
     */
    /** @param array<string, mixed> $filters */
    public function exportWithdrawalsStream(array $filters = []): void
    {
        $this->authorizeExport('admin.export.withdrawals');

        $dateFrom = isset($filters['from']) && is_scalar($filters['from']) ? (string)$filters['from'] : null;
        $dateTo = isset($filters['to']) && is_scalar($filters['to']) ? (string)$filters['to'] : null;
        $status = isset($filters['status']) && is_scalar($filters['status']) ? (string)$filters['status'] : null;
        $currency = isset($filters['currency']) && is_scalar($filters['currency']) ? (string)$filters['currency'] : null;

        $stmt = $this->exportData->getWithdrawalsStatement($dateFrom, $dateTo, $status, $currency);

        $headers = ['#', 'کد پیگیری', 'نام', 'ایمیل', 'مبلغ', 'کارمزد', 'مبلغ نهایی', 'ارز', 'وضعیت', 'روش', 'تاریخ'];

        $this->exportCsvStream($headers, $stmt, 'withdrawals_export', true, ExportData::MAX_EXPORT_LIMIT);
    }

    /**
     * خروجی AuditTrail
     *
     * 🛡️ FIX-S31-35: maskPii پیش‌فرض true شد — خروجی CSV ممیزی پیش از این همیشه
     * با maskPii=false اجرا می‌شد (IP/ایمیل خام در فایل می‌نشست). حالا فقط با
     * تصمیم صریحِ کنترلر (مجوز raw) مقدار خام پاس داده می‌شود.
     */
    /** @param array<string, mixed> $filters */
    public function exportAuditTrail(array $filters = [], bool $maskPii = true): void
    {
        $this->authorizeExport('admin.export.audit');

        $dateFrom = isset($filters['from']) && is_scalar($filters['from']) ? (string)$filters['from'] : null;
        $dateTo = isset($filters['to']) && is_scalar($filters['to']) ? (string)$filters['to'] : null;
        $event = isset($filters['event']) && is_scalar($filters['event']) ? (string)$filters['event'] : null;
        $userId = isset($filters['user_id']) ? (int)(is_numeric($filters['user_id']) ? $filters['user_id'] : 0) : null;

        $stmt = $this->exportData->getAuditTrailStatement($dateFrom, $dateTo, $event, $userId);

        $headers = ['#', 'رویداد', 'کاربر', 'انجام‌دهنده', 'جزئیات', 'IP', 'زمان'];

        $this->exportCsvStream($headers, $stmt, 'audit_trail_export', $maskPii, ExportData::MAX_EXPORT_LIMIT);
    }
}