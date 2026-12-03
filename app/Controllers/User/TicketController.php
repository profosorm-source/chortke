<?php

namespace App\Controllers\User;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketCategory;
use App\Services\TicketService;
use App\Services\UploadService;
use App\Controllers\User\BaseUserController;

class TicketController extends BaseUserController
{
    private TicketService $ticketService;
    private UploadService $uploadService;
    
    public function __construct(
        \App\Services\TicketService $ticketService,
        \App\Services\UploadService $uploadService, ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->ticketService = $ticketService;
        $this->uploadService = $uploadService;
    }
    
    /**
     * لودر مشترک داده‌های هاب تک‌صفحه‌ای پشتیبانی.
     * 🛡️ تکمیل معماری هاب (الگوی هاب‌های تبلیغات/رفرال): لیست تیکت‌ها و فرم
     * ایجاد تیکت پنل‌های همان صفحه /tickets هستند؛ روت قدیمی /tickets/create
     * فقط alias است. صفحه جزئیات تیکت (/tickets/show/{id}) مستقل می‌ماند.
     *
     * @return array<string, mixed>
     */
    private function hubData(int $userId): array
    {
        $status = is_string($this->request->get('status', '')) ? $this->request->str('status') : null;
        $page = max(1, $this->request->int('page', 1));
        $perPage = 20;

        $result = $this->ticketService->listUserTickets($userId, $status, $page, $perPage);
        $tickets = $result['tickets'] ?? [];
        $total = $result['total'] ?? 0;
        $totalPages = ceil($total / $perPage);

        // 🛡️ FIX-T30-20: آمار کل (بدون فیلتر) برای کارت‌های KPI هاب — اعداد کارت‌ها
        // نباید تابع فیلتر/صفحهٔ جاری باشند.
        $totalAll = $this->ticketService->countUserTickets($userId);
        $totalClosed = $this->ticketService->countUserTickets($userId, 'closed');

        // شمارش خوانده نشده
        $unreadCount = $this->ticketService->countUnread($userId, false);

        // دسته‌بندی‌ها برای پنل فرم ایجاد
        $categories = $this->ticketService->getCategories();

        // SEC-2 fix (BUGFIX-FALLBACK-USER-2026-06)
        $userObj = $this->loadCurrentUserOrRedirect();

        return [
            'tickets' => $tickets,
            'status' => $status,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'total_closed' => $totalClosed, // 🛡️ FIX-T30-20
            'total_all' => $totalAll, // 🛡️ FIX-T30-20
            'unreadCount' => $unreadCount,
            'categories' => $categories,
            'user' => $userObj,
        ];
    }

    /**
     * لیست تیکت‌ها (هاب تک‌صفحه‌ای: tickets / create)
     */
    public function index(): void
    {
        // 🛡️ MEDIUM-01: Rate limit on read endpoint to prevent metadata scraping and DOS
        rate_limit('social', 'ticket_list', "user_" . user_id());
        // 🛡️ FIX-X324 (تسک ۸۳): fallback هاردکد «?: 1» حذف شد — بدون نشست معتبر
        // هیچ‌گاه به‌عنوان کاربر ۱ عمل نمی‌کنیم (Fail-Closed).
        $userId = (int) user_id();
        if ($userId <= 0) {
            redirect('/login');
        }

        $this->view('user/tickets/index', array_merge($this->hubData($userId), [
            'title' => 'مرکز پشتیبانی',
        ]));
    }

    /**
     * فرم ایجاد تیکت — پنل create همان هاب؛ ریدایرکت‌های محافظ فقط برای
     * دسترسی مستقیم به این URL معتبرند (اعتبارسنجی واقعی در store() است).
     */
    public function create(): void
    {
        // 🛡️ FIX-X324 (تسک ۸۳): Fail-Closed — fallback هاردکد «?: 1» حذف شد.
        $userId = (int) user_id();
        if ($userId <= 0) {
            redirect('/login');
        }

        // 🛡️ هاب تک‌صفحه‌ای: alias همان هاب — پنل فرم ایجاد باز می‌شود
        $this->view('user/tickets/create', array_merge($this->hubData($userId), [
            'title' => 'ایجاد تیکت جدید',
        ]));
    }
    
    /**
     * ذخیره تیکت جدید
     */
    public function store(): void
    {
        $userId = (int) user_id();

        $data = $this->request->all();
        $data['message'] = trim(str_value($data['message'] ?? ''));
        if (!isset($data['category_id']) && isset($data['department'])) {
            $data['category_id'] = is_numeric($data['department']) ? (int)$data['department'] : 1;
        }
        if (!isset($data['category_id']) || int_value($data['category_id']) <= 0) {
            $data['category_id'] = 1;
        }
        if (isset($data['priority']) && $data['priority'] === 'medium') {
            $data['priority'] = 'normal';
        }
        
        // Validation
        $validationData = is_array($data) ? $data : [];
        $validator = $this->validatorFactory()->make($validationData, [
            'category_id' => 'required|integer',
            // 🛡️ FIX-S30-21 (R77): هم‌ترازی با قرارداد سرویس (subject 5..200،
            // message 20..5000) — قبلاً پیام ۱۰..۱۹ کاراکتری از کنترلر می‌گذشت
            // و سرویس با خطای عمومی ردش می‌کرد.
            'subject' => 'required|min:5|max:200',
            'message' => 'required|min:20|max:5000',
            'priority' => 'required|in:low,normal,high,urgent'
        ]);
        
        if ($validator->fails()) {
            session()->setFlash('error', 'لطفاً تمام فیلدها را به درستی پر کنید.');
            session()->setFlash('errors', $validator->errors());
            session()->setFlash('old', $data);
            redirect('/tickets/create');
        }
        
        // آپلود فایل
        $attachments = [];
        
        if ($this->request->hasFile('attachments')) {
            $files = $this->request->uploadedFiles('attachments');

            if (count($files) > 5) {
                session()->setFlash('error', 'حداکثر ۵ فایل مجاز است.');
                redirect('/tickets/create');
            }
            
            foreach ($files as $file) {
                // 🛡️ CRITICAL-02: Validate Magic Bytes using finfo to strictly enforce allowed formats
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo === false) {
                    session()->setFlash('error', 'فایل ' . htmlspecialchars(str_value($file['name'] ?? 'نامعتبر'), ENT_QUOTES, 'UTF-8') . ' نوع یا محتوای نامعتبری دارد.');
                    redirect('/tickets/create');
                }
                $mimeType = finfo_file($finfo, str_value($file['tmp_name']));
                finfo_close($finfo);
                
                if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
                    $this->logger->warning('ticket.attachment.invalid_magic_bytes', ['user_id' => $userId, 'mime' => $mimeType]);
                    // 🛡️ FIX-T30-36: فایل‌های معتبرِ قبلیِ همین درخواست یتیم نمانند
                    $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.create');
                    session()->setFlash('error', 'فایل ' . htmlspecialchars(str_value($file['name'] ?? 'نامعتبر'), ENT_QUOTES, 'UTF-8') . ' نوع یا محتوای نامعتبری دارد.');
                    redirect('/tickets/create');
                }

                // 🛡️ FIX-N5/T30-36: UploadService::upload در شکست BusinessException پرتاب
                // می‌کند (قرارداد سرویس) — شاخهٔ ['success'=>false] مرده بود و استثنا
                // به 500 عمومی می‌رسید + فایل‌های قبلی یتیم می‌ماندند.
                try {
                    $uploadResult = $this->uploadService->upload(
                        $file,
                        'ticket_attachments',
                        ['image/jpeg', 'image/png'],
                        3 * 1024 * 1024 // 3MB
                    );
                } catch (\Core\Exceptions\BusinessException $uploadEx) {
                    $this->logger->warning('ticket.attachment.failed', [
                        'user_id' => $userId,
                        'error' => $uploadEx->getMessage()
                    ]);
                    $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.create');
                    session()->setFlash('error', 'آپلود فایل پیوست ناموفق بود: ' . $uploadEx->getMessage());
                    redirect('/tickets/create');
                }

                if (!$this->uploadService->getPath($uploadResult['path'])) {
                    $this->logger->warning('ticket.attachment.invalid_path', ['user_id' => $userId, 'path' => $uploadResult['path']]);
                    session()->setFlash('error', 'مسیر فایل پیوست نامعتبر است.');
                    redirect('/tickets/create');
                }
                
                // 🛡️ MEDIUM-02: فیلتر کاراکترهای نام پیوست با Regex و basename جهت ارتقای امنیت نام فایل
                $cleanName = preg_replace('/[^a-zA-Z0-9._-]/', '', basename(str_value($file['name'])));
                $attachments[] = [
                    'name' => str_value($cleanName), // 🛡️ FIX-T30-09: خام — ویو با e() چاپ می‌کند
                    'path' => $uploadResult['path']
                ];
            }
        }
        
        $data['attachments'] = $attachments;
        
        // ایجاد تیکت
        $result = $this->ticketService->create($userId, $data);

        // 🛡️ FIX-S30-03 (R74): سرویس ممکن است بعد از آپلود رد کند (ریت‌لیمیت ۳/ساعت،
        // اعتبارسنجی، دستهٔ نامعتبر…) — بدون پاکسازی، فایل‌های یتیم روی دیسک
        // می‌ماندند (DoS دیسک با ارسال مکرر درخواست‌های عمداً ردشونده).
        if (!($result['success'] ?? false) || !empty($result['idempotent_replay'])) {
            // 🛡️ FIX-T30-N4: replay موفق هم پیام/تیکت جدید نمی‌سازد ⇒ پیوست‌های تازه یتیم می‌مانند
            $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.create');
        }
        
        if ($result['success']) {
            session()->setFlash('success', $result['message']);
            redirect('/tickets/show/' . $result['ticket_id']);
        }
        
        session()->setFlash('error', $result['message']);
        session()->setFlash('old', $data);
        redirect('/tickets/create');
    }
    
    /**
     * نمایش تیکت
     */
    public function show(int $id): string
    {
        $userId = (int) user_id();
        
        $ticket = $this->ticketService->getById($id);
        
        if (!$ticket) {
            $this->session->setFlash('error', 'تیکت یافت نشد.');
            redirect('/tickets');
        }

        if ((int)$ticket->user_id !== $userId) {
            $this->session->setFlash('error', 'شما به این تیکت دسترسی ندارید.');
            redirect('/tickets');
        }
        
        $messages = $this->ticketService->getMessages($id);
        
        // علامت‌گذاری به عنوان خوانده شده
        $this->ticketService->markAsRead($id, false);
        
        return view('user/tickets/show', [
            // 🛡️ FIX-N8 (R78): شمارندهٔ تیکت‌های باز برای _support-nav (قبلاً همیشه ۰)
            'openTicketCount' => $this->ticketService->getOpenTicketCountForUser((int)user_id()),
            'ticket' => $ticket,
            'messages' => $messages,
            'user' => user()
        ]);
    }
    
    /**
     * ارسال پاسخ
     */
    public function reply(): void
    {
        $this->validateCsrf();
        $userId = (int) user_id();

        // پشتیبانی از هر دو حالت: JSON ساده و FormData (با فایل پیوست)
        $contentType = str_value($this->request->header('content-type'));
        if (str_contains($contentType, 'application/json')) {
            $data = $this->request->json();
        } elseif (str_contains($contentType, 'multipart/form-data') || str_contains($contentType, 'application/x-www-form-urlencoded')) {
            $data = $this->request->all();
        } else {
            $this->response->json([
                'success' => false,
                'message' => 'نوع محتوا پشتیبانی نمی‌شود.'
            ], 415);
            return;
        }

        $validationData = is_array($data) ? $data : [];
        $validator = $this->validatorFactory()->make($validationData, [
            'ticket_id' => 'required|integer',
            'message'   => 'required|min:5|max:5000'
        ]);

        if ($validator->fails()) {
            $this->response->json([
                'success' => false,
                'message' => 'پیام نامعتبر است.',
                'errors'  => $validator->errors()
            ], 422); // 🛡️ FIX-T30-24: خطای اعتبارسنجی با 422 نه 200
            return;
        }

        // 🛡️ CRITICAL-01: Sanitization is cleanly handled in TicketService to prevent double encoding
        $messageRaw = trim(str_value($data['message'] ?? ''));
        $message = $messageRaw;

        // 🛡️ IDOR Check: بررسی مالکیت تیکت قبل از پاسخ
        $ticketId = int_value($data['ticket_id'] ?? 0);
        $ticket = $this->ticketService->getById($ticketId);
        if (!$ticket || (int)$ticket->user_id !== $userId) {
            $this->response->json([
                'success' => false, 
                'message' => 'دسترسی غیرمجاز.'
            ], 403);
            return;
        }

        // 🛡️ MEDIUM-02: Prevent users from replying to already closed tickets directly at the controller edge
        if ($ticket->status === 'closed') {
            $this->response->json([
                'success' => false,
                'message' => 'امکان ارسال پاسخ برای تیکت بسته شده وجود ندارد.'
            ], 403);
            return;
        }

        // پردازش فایل‌های پیوست با استفاده از Request Wrapper
        $attachments = [];
        $attachmentsValue = $this->request->file('attachments');
        $attachmentsFile = is_array($attachmentsValue) ? $attachmentsValue : [];
        $names = $attachmentsFile['name'] ?? null;
        if ($names !== null && $names !== '' && $names !== []) {
            $filesCount = is_array($names) ? count($names) : 1;
            if ($filesCount > 5) {
                $this->response->json([
                    'success' => false,
                    'message' => 'حداکثر ۵ فایل مجاز است.'
                ], 400);
                return;
            }

            // نرمال سازی فایل ها جهت پردازش صحیح تک فایل یا چند فایل
            $normalizedFiles = [];
            if (!is_array($names)) {
                $normalizedFiles[] = [
                    'name' => str_value($names),
                    'type' => str_value($attachmentsFile['type'] ?? ''),
                    'tmp_name' => str_value($attachmentsFile['tmp_name'] ?? ''),
                    'error' => int_value($attachmentsFile['error'] ?? UPLOAD_ERR_NO_FILE),
                    'size' => int_value($attachmentsFile['size'] ?? 0),
                ];
            } else {
                $types = is_array($attachmentsFile['type'] ?? null) ? $attachmentsFile['type'] : [];
                $temporaryNames = is_array($attachmentsFile['tmp_name'] ?? null) ? $attachmentsFile['tmp_name'] : [];
                $errors = is_array($attachmentsFile['error'] ?? null) ? $attachmentsFile['error'] : [];
                $sizes = is_array($attachmentsFile['size'] ?? null) ? $attachmentsFile['size'] : [];
                foreach ($names as $key => $name) {
                    $normalizedFiles[] = [
                        'name' => str_value($name),
                        'type' => str_value($types[$key] ?? ''),
                        'tmp_name' => str_value($temporaryNames[$key] ?? ''),
                        'error' => int_value($errors[$key] ?? UPLOAD_ERR_NO_FILE),
                        'size' => int_value($sizes[$key] ?? 0),
                    ];
                }
            }

            foreach ($normalizedFiles as $file) {
                // 🛡️ FIX-T30-24 (تکمیل، بازبینی نهایی): خطای سطح PHP (فایل بزرگ‌تر از
                // upload_max_filesize، دریافت ناقص، ...) قبلاً بی‌صدا skip می‌شد و کاربر
                // «موفق» می‌دید در حالی که فایل ذخیره نشده بود — اکنون پیام روشن + 422.
                if ($file['error'] !== UPLOAD_ERR_OK && $file['error'] !== UPLOAD_ERR_NO_FILE && $file['name'] !== '') {
                    $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.reply');
                    $this->response->json([
                        'success' => false,
                        'message' => upload_error_message(int_value($file['error']))
                    ], 422);
                    return;
                }
                if ($file['error'] === UPLOAD_ERR_OK) {
                    // 🛡️ HIGH-02: Validate Magic Bytes using finfo in reply attachments as well
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    if ($finfo === false) {
                        continue;
                    }
                    $mimeType = finfo_file($finfo, str_value($file['tmp_name']));
                    finfo_close($finfo);

                    if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
                        // 🛡️ FIX-T30-24 (N5): فایل نامعتبر دیگر بی‌صدا حذف نمی‌شود —
                        // کاربر پیام روشن می‌گیرد و فایل‌های معتبرِ قبلی همین درخواست یتیم نمی‌مانند.
                        $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.reply');
                        $this->response->json([
                            'success' => false,
                            'message' => 'یکی از فایل‌های پیوست تصویر معتبر (JPEG/PNG) نیست.'
                        ], 422);
                        return;
                    }

                    // 🛡️ FIX-N5/T30-24: UploadService::upload در شکست BusinessException پرتاب
                    // می‌کند (قرارداد سرویس) — شاخهٔ ['success'=>false] مرده بود؛ استثنا تا
                    // 500 عمومی می‌رفت. اکنون گیرنده و 422 با پیام دلیل + پاک‌سازی یتیم‌ها.
                    try {
                        $uploadResult = $this->uploadService->upload(
                            $file,
                            'ticket_attachments',
                            ['image/jpeg', 'image/png'],
                            3 * 1024 * 1024
                        );
                    } catch (\Core\Exceptions\BusinessException $uploadEx) {
                        $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.reply');
                        $this->logger->warning('ticket.reply.attachment.failed', [
                            'user_id' => $userId,
                            'error' => $uploadEx->getMessage()
                        ]);
                        $this->response->json([
                            'success' => false,
                            'message' => 'آپلود پیوست ناموفق بود: ' . $uploadEx->getMessage()
                        ], 422);
                        return;
                    }

                    // 🛡️ MEDIUM-02: فیلتر کاراکترهای نام پیوست با Regex و basename جهت ارتقای امنیت نام فایل
                    $cleanName = preg_replace('/[^a-zA-Z0-9._-]/', '', basename(str_value($file['name'])));
                    $attachments[] = [
                        'name' => str_value($cleanName), // 🛡️ FIX-T30-09: خام — ویو با e() چاپ می‌کند
                        'path' => $uploadResult['path'],
                    ];
                }
            }
        }

        // 🛡️ FIX-T30-04: کلید idempotency صریح از فرم (هم‌قرارداد create) —
        // متنِ تکراری دیگر replay نمی‌شود؛ دبل‌سابمیت واقعی با همان کلید replay می‌شود.
        $idemKey = str_value($data['idempotency_key'] ?? '');
        if ($idemKey !== '' && (mb_strlen($idemKey) < 10 || mb_strlen($idemKey) > 128)) {
            $idemKey = ''; // مقدار نامعتبر → fallback تصادفی سرویس
        }

        $result = $this->ticketService->reply(
            $ticketId,
            $userId,
            $message,
            false,
            $attachments,
            $idemKey !== '' ? $idemKey : null
        );

        // 🛡️ FIX-S30-03 (R74): رد سرویس بعد از آپلود (ریت‌لیمیت پاسخ ۵/ساعت، تیکت
        // بسته، idempotent replay، مالکیت) ⇒ پیوست‌های تازه آپلودشده یتیم می‌شدند.
        // 🛡️ FIX-T30-N4: replay موفق هم پیام جدید ذخیره نمی‌کند (پاسخ کش‌شده برمی‌گردد)
        // ⇒ پیوست‌های تازهٔ همان درخواست یتیم می‌ماندند — اینجا هم پاک‌سازی می‌شوند.
        if (!($result['success'] ?? false) || !empty($result['idempotent_replay'])) {
            $this->cleanupOrphanUploads(array_column($attachments, 'path'), 'ticket.reply');
        }

        $this->response->json($result);
    }

    /**
     * بستن تیکت
     */
    public function close(): void
    {
        $data     = $this->request->json();
        $ticketId = int_value($data['id'] ?? 0);

        if (!$ticketId) {
            $this->response->json(['success' => false, 'message' => 'شناسه نامعتبر است.']);
            return;
        }

        $result = $this->ticketService->close($ticketId, (int) user_id(), false);

        $this->response->json($result);
    }

    /**
     * دانلود پیوست تیکت با بررسی دسترسی و احراز هویت (مبارزه با IDOR)
     * FIX-X85: این متد تا راند ۲۴ بدون route بود (کد مردهٔ X83-کلاس) و ویوها
     * مستقیم به url($file['path']) لینک می‌دادند که همیشه 404 می‌شد — یعنی
     * پیوست تیکت برای هیچ‌کس قابل دریافت نبود. مسیر با احراز هویت دولنقشی
     * (سشن کاربر یا ادمین) سیم‌کشی شد؛ کنترل دسترسی درون متد است.
     */
    public function downloadAttachment(string $filename): void
    {
        // FIX-X85: تا راند ۲۴ این متد بدون route بود (کد مردهٔ X83-کلاس) و ویوها
        // مستقیم به url($file['path']) لینک می‌دادند که همیشه 404 می‌شد — پیوست
        // تیکت برای هیچ‌کس قابل دریافت نبود. اکنون: مسیر + منطق مشترک سرویس
        // (منبع واحد حقیقت برای هر دو نقش) + کنترل مالکیت.
        $userId = (int)$this->userId();
        $isAdmin = function_exists('is_admin') ? is_admin() : false;
        if ($userId <= 0 && !$isAdmin) {
            if (function_exists('is_ajax') && is_ajax()) {
                $this->response->error('احراز هویت لازم است', [], 401);
                exit;
            }
            $this->session->setFlash('error', 'ابتدا وارد حساب کاربری خود شوید.');
            $this->response->redirect(url('login'));
            exit;
        }

        $res = $this->ticketService->resolveAttachment($filename);
        if (!$res['ok']) {
            $this->response->json(['success' => false, 'message' => $res['message']], $res['code']);
            return;
        }

        // دسترسی کاربر: فقط مالک تیکت (ادمین از مسیر /admin/tickets/attachments)
        // 🛡️ FIX-S30-02 (R74): شاخهٔ ادمینِ مسیر کاربر، سیاست ادمین را دور می‌زد —
        // هر کاربر ناحیهٔ ادمین با دانستن نام فایل می‌توانست پیوست هر تیکت را
        // بگیرد. همان قاعدهٔ HIGH-01/FIX-X85 مسیر ادمین (adminCanAccessTicket) اینجا
        // هم اعمال می‌شود: انتساب تیکت یا مجوز tickets.view_all؛ در غیر این صورت ۴۰۳.
        if ($isAdmin) {
            $ticket = $res['ticket'];
            $assigned = $ticket->assigned_to !== null && (int)$ticket->assigned_to === $userId;
            try {
                $canViewAll = (bool) $this->policyService->authorizeById('tickets.view_all', $userId);
            } catch (\Throwable) {
                $canViewAll = false; // Fail-Closed
            }
            if (!$assigned && !$canViewAll) {
                $this->logger->warning('unauthorized_ticket_attachment_access', [
                    'admin_id' => $userId,
                    'ticket_id' => (int)$ticket->id,
                    'ip' => $this->request->ip(),
                ]);
                $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
                return;
            }
        } elseif ((int)$res['ticket']->user_id !== $userId) {
            $this->response->json(['success' => false, 'message' => 'دسترسی غیرمجاز.'], 403);
            return;
        }

        TicketService::sendAttachmentFile($res['path'], basename($filename));
    }

    /** 🛡️ FIX-S30-03 (R74): پاکسازی فایل‌های یتیمِ آپلودشده وقتی سرویس
     *  بعد از آپلود، درخواست را رد می‌کند (الگوی قرارداد پیوست: مسیر نسبی
     *  از UploadService، تبدیل با getPath و حذف با @unlink).
     *  @param array<int, mixed> $paths (R76: docblock phpstan — قبلاً فقط در درخت بود و در ری‌ستور sandbox گم شد) */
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
}