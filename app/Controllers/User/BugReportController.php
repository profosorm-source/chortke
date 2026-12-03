<?php

namespace App\Controllers\User;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Services\TicketService;
use App\Services\UploadService;
use App\Controllers\User\BaseUserController;
use App\Validators\Requests\CreateBugReportRequest;

class BugReportController extends BaseUserController
{
    private TicketService $ticketService;
    private UploadService $uploadService;

    public function __construct(
        TicketService $ticketService,
        UploadService $uploadService
    , ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->ticketService = $ticketService;
        $this->uploadService = $uploadService;
    }

    public function store(): void
    {
        // 🛡️ CRITICAL-10: بررسی هویت کاربر باید پیش از بررسی توکن CSRF رخ دهد
        $this->requireAuth();
        
        $userId = (int)$this->userId();

        $screenRes = str_value($this->request->post('screen_resolution') ?? '');
        if ($screenRes && !preg_match('/^\d{1,5}x\d{1,5}$/', $screenRes)) {
            $screenRes = '';
        }

        // 🛡️ HIGH-10: ترکیب متغیرهای کلاینت با فاکتورهای سروری جهت جلوگیری از جعل هویت مرورگر
        $clientFingerprint = $this->request->post('device_fingerprint') ?? '';
        $ip = $this->request->ip();
        $ua = str_value($this->request->header('User-Agent') ?? '');
        $fingerprint = hash('sha256', $clientFingerprint . '_' . $ip . '_' . $ua);

        // 🛡️ Item 23: Category Whitelisting — now handled by CreateBugReportRequest

        // 🛡️ Validation via CreateBugReportRequest (standardized)
        $formRequest = new CreateBugReportRequest([
            'page_url'           => $this->request->str('page_url'),
            'category'           => $this->request->str('category'),
            'description'        => $this->request->str('description'),
            'screen_resolution'  => $this->request->str('screen_resolution'),
            'device_fingerprint' => $this->request->str('device_fingerprint'),
        ]);
        if (!$formRequest->validate()) {
            $errors = $formRequest->errors();
            $firstError = is_array($errors) && $errors !== [] ? reset($errors) : '';
            if (is_array($firstError)) {
                $firstError = reset($firstError);
            }
            $this->response->json(['success' => false, 'message' => str_value($firstError) ?: 'اطلاعات ورودی نامعتبر است', 'errors' => $errors], 422);
            return;
        }
        $validated = $formRequest->safeValidated();
        $pageUrl = str_value($validated['page_url'] ?? '');
        $category = str_value($validated['category'] ?? 'other');
        $description = str_value($validated['description'] ?? '');

        // H-08: Spam Flood Protection — 🛡️ FIX-T30-35: «بعد از» اعتبارسنجی؛ درخواست
        // نامعتبر سهمیهٔ کاربر را نمی‌سوزاند (هم‌الگوی ContactService FIX-N13).
        try {
            rate_limit('social', 'message', "bug_report_user_{$userId}");
        } catch (\Core\Exceptions\RateLimitExceededException $e) {
            $this->response->json(['success' => false, 'message' => $e->getMessage()], 429);
            return;
        }

        // 🛡️ Validate URL is on same domain
        if ($pageUrl !== '') {
            $parsedUrl = parse_url($pageUrl);
            // FIX-T30-L4: parse_url(host) پورت ندارد ولی هدر Host می‌تواند «host:port»
            // باشد (محیط dev با پورت غیرپیش‌فرض) → مقایسهٔ نابرابرِ دامنهٔ یکسان و ردِ
            // گزارش‌های کاملاً معتبر. پورت از هر دو سمت جدا می‌شود.
            $host = preg_replace('/^www\./', '', strtolower(strval($parsedUrl['host'] ?? '')));
            $serverHost = preg_replace('/^www\./', '', strtolower(str_value($this->request->header('host'))));
            $host = preg_replace('/:\d+$/', '', $host);
            $serverHost = preg_replace('/:\d+$/', '', $serverHost);
            if ($host && $serverHost && $host !== $serverHost) {
                $this->response->json(['success' => false, 'message' => 'آدرس صفحه باید در دامنه سایت باشد'], 422);
                return;
            }
        }

        // C-05: Input Sanitization (XSS Protection)
        // 🛡️ FIX-T30-03/T30-09: قرارداد واحد «ذخیرهٔ خام + e() در خروجی» (هم‌الگوی
        // FIX-CH33 مسیر reply تیکت) — escape در مرز ذخیره در ترکیب با ویوهای e()دار
        // دوبار-escape می‌ساخت و از سوی دیگر مسیر API خام ذخیره می‌کرد (ناهمگون).
        // clamp طول‌ها مطابق ستون‌ها توسط submitBugReport انجام می‌شود.
        $data = [
            'page_url'           => $pageUrl,
            'page_title'         => str_value($this->request->post('page_title') ?? ''),
            'category'           => str_value($category),
            'description'        => str_value($this->request->post('description') ?? ''),
            'screen_resolution'  => str_value($screenRes),
            'device_fingerprint' => str_value($fingerprint),
            'user_agent'         => substr(str_value($ua), 0, 500), // 🛡️ LOW-03 + T30-N13: clamp خام ۵۰۰ = ستون varchar(500) (escape ۶x از ستون بیرون می‌زد)
            'ip_address'         => $ip,
        ];

        // 🛡️ Item 13: Screenshot path traversal check and Request wrapper usage
        $screenshotFile = $this->request->file('screenshot');
        if ($screenshotFile && $screenshotFile['error'] !== UPLOAD_ERR_NO_FILE) {
            $filename = basename(str_value($screenshotFile['name']));
            if (str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
                $this->response->json(['success' => false, 'message' => 'نام فایل نامعتبر است.'], 400);
                return;
            }

            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'png', 'jpeg'], true)) {
                $this->response->json(['success' => false, 'message' => 'نوع فایل مجاز نیست.'], 400);
                return;
            }

            // 🛡️ HIGH-10: بررسی بایت‌های جادویی (Magic Bytes) فایل جهت ممانعت از آپلود فایل‌های مخرب
            $tmpPath = str_value($screenshotFile['tmp_name'] ?? '');
            if ($tmpPath && file_exists($tmpPath)) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo === false) {
                    $this->response->json(['success' => false, 'message' => 'محتوای فایل اسکرین‌شات نامعتبر است.'], 400);
                    return;
                }
                $mime = finfo_file($finfo, str_value($tmpPath));
                finfo_close($finfo);
                if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
                    $this->response->json(['success' => false, 'message' => 'محتوای فایل اسکرین‌شات نامعتبر است.'], 400);
                    return;
                }
            }

            // 🛡️ FIX-N5 (قرارداد UploadService): upload() در شکست BusinessException پرتاب
            // می‌کند — شاخهٔ ['success'=>false] کد مرده بود و استثنا به 500 عمومی می‌رسید.
            try {
                $uploadResult = $this->uploadService->upload(
                    $screenshotFile,
                    'bug-reports',
                    ['image/jpeg', 'image/png'],
                    5 * 1024 * 1024
                );
            } catch (\Core\Exceptions\BusinessException $uploadEx) {
                $this->logger->warning('bug_report.screenshot.failed', [
                    'user_id' => $userId,
                    'error' => $uploadEx->getMessage()
                ]);
                $this->response->json([
                    'success' => false,
                    'message' => 'آپلود اسکرین‌شات ناموفق بود: ' . $uploadEx->getMessage()
                ], 422);
                return;
            }

            // 🛡️ MED-11: بازگرداندن خطای مناسب به جای عبور بی‌صدا در زمان شکست عملیات آپلود اسکرین‌شات
            $data['screenshot'] = $uploadResult['path']; // 🛡️ FIX-T30-03: خام — مسیر hex امن است و در سرویس/ویو اعتبارسنجی می‌شود
        }

        $result = $this->ticketService->submitBugReport($userId, $data, $this->uploadService);

        // 🛡️ FIX-T30-36 (نقص R74 — کاملاً جاافتاده): این کنترلر هیچ پاک‌سازی یتیمی نداشت؛
        // رد سرویس بعد از آپلود ⇒ اسکرین‌شات برای همیشه روی دیسک می‌ماند.
        if (!($result['success'] ?? false) && isset($data['screenshot'])) {
            $this->cleanupOrphanUploads([$data['screenshot']], 'bug_report.create');
        }

        if ($result['success']) {
            $result['message'] = 'گزارش شما با موفقیت در سیستم ثبت شد.';
        }

        $this->response->json($result);
    }

    /**
     * 🛡️ FIX-T30-36: پاک‌سازی فایل یتیم آپلود (هم‌الگوی User/TicketController::cleanupOrphanUploads)
     * @param list<string> $paths
     */
    private function cleanupOrphanUploads(array $paths, string $context): void
    {
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            $real = $this->uploadService->getPath($path);
            if ($real !== null && is_file($real)) {
                @unlink($real);
                $this->logger->info('upload.orphan_cleaned', ['context' => $context, 'path' => $path]);
            }
        }
    }

    /**
     * لیست گزارش‌های کاربر
     */
    public function index(): string
    {
        $this->requireAuth();
        $userId = (int)$this->userId();

        $page = max(1, $this->request->int('page', 1));
        $perPage = 15;
        $offset = ($page - 1) * $perPage;

        $reports = $this->ticketService->getBugReports($userId, $perPage, $offset);
        $total      = $this->ticketService->countBugReports($userId);
        $totalPages = max(1, (int)ceil($total / $perPage));

        // 🛡️ FIX-T30-20: آمار کل برای کارت‌های KPI — نه فقط صفحهٔ جاری
        $totalAll     = $this->ticketService->countBugReports($userId);
        $totalOpen    = $this->ticketService->countBugReportsByStatus($userId, false);
        $totalClosed  = $totalAll - $totalOpen;

        return view('user.bug-reports.index', [
            // 🛡️ FIX-N8 (R78): شمارندهٔ تیکت‌های باز برای _support-nav (قبلاً همیشه ۰)
            'openTicketCount' => $this->ticketService->getOpenTicketCountForUser($userId),
            'reports'    => $reports,
            'page'       => $page,
            'totalPages' => $totalPages,
            'total_reports' => $totalAll,      // 🛡️ FIX-T30-20
            'total_open_reports' => $totalOpen,   // 🛡️ FIX-T30-20
            'total_closed_reports' => $totalClosed, // 🛡️ FIX-T30-20
        ]);
    }

    /**
     * جزئیات گزارش
     */
    public function show(): string
    {
        $this->requireAuth();
        $userId = (int)$this->userId();
        $id = $this->request->int('id');

        $service = $this->ticketService;
        $report  = $service->findBugReport($id);
        if (!$report || (int)$report->user_id !== $userId) {
            $this->session->setFlash('error', 'گزارش یافت نشد');
            return redirect(url('/bug-reports'));
        }

        $comments = $service->getBugReportComments($id);

        // 🛡️ FIX-N7 (R78): لایهٔ دفاعی FIX-H18 برای ویوی کاربر — مسیر اسکرین‌شات
        // پیش از رندر با validateScreenshotPath اعتبارسنجی می‌شود (هم‌سان ادمین).
        $report->screenshot_path = \App\Services\TicketService::validateScreenshotPath(
            is_string($report->screenshot_path ?? null) ? $report->screenshot_path : null
        );

        return view('user.bug-reports.show', [
            'report' => $report,
            'comments' => $comments,
            // 🛡️ FIX-N8 (R78)
            'openTicketCount' => $service->getOpenTicketCountForUser($userId),
        ]);
    }

    public function addComment(): void
    {
        // 🛡️ CRITICAL-10: بررسی هویت کاربر باید پیش از بررسی توکن CSRF رخ دهد
        $this->requireAuth();
        $this->validateCsrf();
        
        $userId = (int)$this->userId();
        $id = $this->request->int('id');

        // C-03: Ownership Verification (IDOR Protection)
        $report = $this->ticketService->findBugReport($id);
        if (!$report || (int)$report->user_id !== $userId) {
            $this->response->json(['success' => false, 'message' => 'گزارش یافت نشد یا دسترسی غیرمجاز است'], 403);
            return;
        }

        $data = $this->request->json() ?? [];
        $comment = trim(str_value($data['comment'] ?? ''));

        if (empty($comment)) {
            $this->response->json(['success' => false, 'message' => 'متن نظر نمی‌تواند خالی باشد'], 422);
            return;
        }

        if (mb_strlen((string)$comment) > 2000) {
            $this->response->json(['success' => false, 'message' => 'کامنت بیش از حد طولانی است'], 422);
            return;
        }

        // 🛡️ CRIT-05 → 🛡️ FIX-T30-09: ذخیرهٔ خام — escape در خروجی ویو (هر دو ویو e() دارند)؛
        // escape در ذخیره + e() در ویو = دوبار-escape (&amp;quot;)

        // 🛡️ FIX-S30-01 (R74): مقصد درست bug_report_comments است — reply() تیکت،
        // پیام را در ticket_messagesِ تیکتِ هم‌شناسه می‌نوشت.
        $result = $this->ticketService->addBugReportComment($id, $userId, $comment, false);

        $this->response->json($result);
    }
}