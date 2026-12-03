<?php

namespace App\Controllers\User;

use App\Services\User\UserSettingsService;
use App\Services\Auth\AuthService;
use App\Validators\Requests\UpdateGeneralSettingsRequest;
use App\Services\User\UserService;
use App\Services\CaptchaService;

/**
 * SettingsController — مدیریت تنظیمات حساب کاربری
 */
class SettingsController extends BaseUserController
{
    private UserSettingsService $settingsService;
    /** 🧹 DI-CLEANUP (2026-08-24): به‌جای app(DataExportService::class) در بدنه‌ی متد. */
    private \App\Services\DataExportService $exportService;

    public function __construct(
        UserSettingsService $settingsService,
        \Core\Session $session,
        \Core\Request $request,
        \Core\Response $response,
        \App\Services\Shared\PolicyService $policyService,
        \App\Contracts\LoggerInterface $logger,
        AuthService $authService,
        UserService $userService,
        CaptchaService $captchaService,
        \App\Services\DataExportService $exportService
    ) {
        parent::__construct($session, $request, $response, $policyService, $logger, $authService, $userService, $captchaService);
        $this->settingsService = $settingsService;
        $this->exportService = $exportService;
    }

    /**
     * مرکز تنظیمات (فاز M — /settings): نمای کلی همهٔ بخش‌ها با وضعیت زنده
     */
    public function index(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();
            $settings = $this->settingsService->getAll($userId);

            $this->view('user/settings/hub', [
                'title' => 'مرکز تنظیمات',
                'settings' => $settings,
                'user' => auth(),
            ]);
        } catch (\Exception $e) {
            $this->logger->error('settings.hub.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطا در بارگذاری تنظیمات');
            $this->response->redirect(url('/dashboard'));
        }
    }

    /**
     * صفحه تنظیمات عمومی
     */
    public function general(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();
            $settings = $this->settingsService->getAll($userId);

            $this->view('user/settings/general', [
                'title' => 'تنظیمات عمومی',
                'settings' => $settings,
                'timezones' => timezone_identifiers_list(),
                'themes' => [
                    'light' => 'روشن',
                    'dark' => 'تاریک',
                    'auto' => 'خودکار',
                ],
                'languages' => [
                    'fa' => 'فارسی',
                    'en' => 'English',
                ],
                'date_formats' => [
                    'jalali' => 'تقویم شمسی',
                    'gregorian' => 'تقویم میلادی',
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->error('settings.general.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطا در بارگذاری تنظیمات');
            $this->response->redirect(url('/dashboard'));
        }
    }

    /**
     * بروزرسانی تنظیمات عمومی
     */
    public function updateGeneral(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();

            $formRequest = new UpdateGeneralSettingsRequest($this->request->all());
            if (!$formRequest->validate()) {
                $errors = $formRequest->errors();
                $first = reset($errors);
            $firstError = is_array($first) ? reset($first) : $first;
                $this->session->setFlash('error', $firstError ?: 'تنظیمات نامعتبر است');
                $this->response->redirect(url('/settings/general'));
                return;
            }
            $validated = $formRequest->safeValidated();

            $settings = [
                'language' => $validated['language'] ?? 'fa',
                'timezone' => $validated['timezone'] ?? 'Asia/Tehran',
                'theme' => $validated['theme'] ?? 'light',
                'date_format' => $validated['date_format'] ?? 'jalali',
                // 🔒 FIX-M8-08 (راند ۱۶): از safeValidated می‌آید نه request خام —
                // بازهٔ ۱۰..۱۰۰ در لایهٔ validation اعمال شد؛ cast عددی هم قرارداد
                // validateSetting سرویس (is_int) را برآورده می‌کند.
                'items_per_page' => int_value($validated['items_per_page'] ?? 20),
            ];

            if ($this->settingsService->setMultiple($userId, $settings)) {
                $this->session->setFlash('success', 'تنظیمات ذخیره شد');
                $this->logger->info('settings.general.updated', ['user_id' => $userId]);
            } else {
                $this->session->setFlash('error', 'خطا در ذخیره تنظیمات');
            }

            $this->response->redirect(url('/settings/general'));
        } catch (\Exception $e) {
            $this->logger->error('settings.general.update.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطای داخلی سرور');
            $this->response->redirect(url('/settings/general'));
        }
    }

    /**
     * صفحه تنظیمات حریم خصوصی
     */
    public function privacy(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();
            $settings = $this->settingsService->getAll($userId);

            $this->view('user/settings/privacy', [
                'title' => 'تنظیمات حریم خصوصی',
                'settings' => $settings,
                'visibility_options' => [
                    'public' => 'عمومی',
                    'friends' => 'فقط دوستان',
                    'private' => 'خصوصی',
                ],
            ]);
        } catch (\Exception $e) {
            $this->logger->error('settings.privacy.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطا در بارگذاری تنظیمات');
            $this->response->redirect(url('/dashboard'));
        }
    }

    /**
     * بروزرسانی تنظیمات حریم خصوصی
     */
    public function updatePrivacy(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();

            $settings = [
                'profile_visibility' => $this->request->post('profile_visibility') ?? 'public',
                'show_online_status' => (bool)$this->request->post('show_online_status'),
                'show_activity' => (bool)$this->request->post('show_activity'),
                'allow_messages' => (bool)$this->request->post('allow_messages'),
                'allow_friend_requests' => (bool)$this->request->post('allow_friend_requests'),
            ];

            if ($this->settingsService->setMultiple($userId, $settings)) {
                $this->session->setFlash('success', 'تنظیمات ذخیره شد');
                $this->logger->info('settings.privacy.updated', ['user_id' => $userId]);
            } else {
                $this->session->setFlash('error', 'خطا در ذخیره تنظیمات');
            }

            $this->response->redirect(url('/settings/privacy'));
        } catch (\Exception $e) {
            $this->logger->error('settings.privacy.update.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطای داخلی سرور');
            $this->response->redirect(url('/settings/privacy'));
        }
    }

    /**
     * صفحه تنظیمات امنیتی
     */
    public function security(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();
        $settings = [
            'login_alerts' => true,
            'suspicious_activity_alerts' => true,
            'session_timeout' => 30,
        ];
        $user = auth();

        try {
            $loaded = $this->settingsService->getAll((int)$userId);
            if (is_array($loaded)) {
                $settings = array_merge($settings, $loaded);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('settings.security.preferences_fallback', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $loadedUser = $this->userService->findById((int)$userId);
            if ($loadedUser) {
                $user = $loadedUser;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('settings.security.user_fallback', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        $this->view('user/settings/security', [
            'title' => 'تنظیمات امنیتی',
            'settings' => $settings,
            'user' => $user,
        ]);
    }

    /**
     * بروزرسانی تنظیمات امنیتی
     */
    public function updateSecurity(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();
        $settings = [
            'login_alerts' => (bool)$this->request->post('login_alerts'),
            'suspicious_activity_alerts' => (bool)$this->request->post('suspicious_activity_alerts'),
            'session_timeout' => max(5, min(480, $this->request->int('session_timeout', 30))),
        ];

        $success = false;
        $message = 'تنظیمات امنیتی ذخیره نشد. لطفاً دوباره تلاش کنید.';

        try {
            $success = $this->settingsService->setMultiple($userId, $settings);
            if ($success) {
                $message = 'تنظیمات امنیتی با موفقیت ذخیره شد.';
                $this->session->setFlash('success', $message);
                $this->session->set('security_session_timeout_minutes', (string)$settings['session_timeout']);
                $this->logger->info('settings.security.updated', ['user_id' => $userId]);
            } else {
                $this->session->setFlash('error', $message);
            }
        } catch (\Throwable $e) {
            $message = 'خطا در ذخیره تنظیمات امنیتی. لطفاً چند لحظه بعد دوباره تلاش کنید.';
            $this->logger->error('settings.security.update.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            $this->session->setFlash('error', $message);
        }

        if ($this->request->isAjax() || str_contains(str_value($this->request->header('Accept', '')), 'application/json')) {
            $this->response->json([
                'success' => $success,
                'message' => $message,
                'settings' => $settings,
            ], $success ? 200 : 422);
            return;
        }

        $this->response->redirect(url('/settings/security'));
    }

    /**
     * صفحه درخواست فایل خروجی
     */
    public function dataExport(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();

            $this->view('user/settings/data-export', [
                'title' => 'صادر کردن داده‌ها',
                'export_formats' => [
                    'json' => 'JSON',
                    'csv' => 'CSV',
                ],
                // 🔓 FIX-M08-2 (Section 32): فهرست خروجی‌های اخیر کاربر برای جدول
                // «دریافت مجدد» — قبلاً فایل ۳۰ روز روی سرور می‌ماند بدون هیچ مسیر دانلود.
                'recent_exports' => $this->exportService->listUserExports($userId, 10),
            ]);
        } catch (\Exception $e) {
            $this->logger->error('settings.data_export.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطا در بارگذاری صفحه');
            $this->response->redirect(url('/dashboard'));
        }
    }

    /**
     * درخواست دریافت خروجی داده‌های کاربر
     *
     * 🔓 FIX-M08-1/3/6 (Section 32): ۱) رفتار واقعی (تولید همگام + دانلود فوری)
     * در پیام‌ها بازتاب می‌یابد؛ ۳) مسیر شکست رکورد را failed می‌کند و پیام خطا
     * می‌دهد (قبلاً pending + پیام موفقیت)؛ ۶) لاگ ردپا قبل از ارسال خروجی است.
     *
     * Task 4-c (یافتهٔ ۳): سهمیه/dedup — قبلاً هر POST یک رکورد جدید + تولید
     * کامل خروجی (کوئری‌های سنگین داده) می‌ساخت؛ اکنون ۱) اگر خروجیِ completed
     * جدیدتر از ۱۰ دقیقه باشد فقط پیام راهنما + لینک دریافت مجدد فلش می‌شود و
     * ۲) قبل از ساخت رکورد جدید، سقف ۱۰ رکورد با حذف قدیمی‌ترین‌ها (ردیف +
     * فایل) اعمال می‌شود.
     */
    public function requestDataExport(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();

        try {
            $format = strtolower(str_value($this->request->post('format') ?? $this->request->get('format') ?? 'json'));
            if (!in_array($format, ['json', 'csv'], true)) {
                $format = 'json';
            }

            $exportService = $this->exportService;

            // 🛡️ Task 4-c (یافتهٔ ۳ — dedup): خروجی completed جدیدتر از ۱۰ دقیقه
            // داریم؟ دیگر regenerate نکن — جدول «خروجی‌های اخیر» همین صفحه لینک
            // دریافت همان فایل را دارد (۳۰ روز معتبر است).
            $recentCompleted = $exportService->findRecentCompletedExport($userId, 600);
            if ($recentCompleted !== null) {
                $this->session->setFlash('warning', 'خروجی داده‌های شما همین چند دقیقه پیش ساخته شده است؛ برای صرفه‌جویی، از جدول «خروجی‌های اخیر» در همین صفحه گزینهٔ دریافت آن را انتخاب کنید.');
                $this->response->redirect(url('/settings/data-export'));
                return;
            }

            // 🛡️ Task 4-c (یافتهٔ ۳ — سقف): حداکثر ۱۰ رکورد خروجی برای هر کاربر؛
            // مازاد قدیمی (ردیف + فایل) قبل از ساخت رکورد جدید حذف می‌شود.
            $exportService->enforceUserExportQuota($userId, 10);

            $exportId = $exportService->requestExport($userId, $format);

            if (!$exportId) {
                $this->session->setFlash('error', 'خطا در ثبت درخواست خروجی داده‌ها.');
                $this->response->redirect(url('/settings/data-export'));
                return;
            }

            // تولید همگام محتوا — شکست ⇒ رکورد failed + پیام خطا (نه pending+موفقیت)
            $content = $format === 'csv' ? $exportService->exportCSV($userId) : $exportService->exportJSON($userId);
            if ($content === null) {
                $exportService->markExportFailed($exportId, 'محتوای خروجی تولید نشد (جزئیات در لاگ سرور)');
                $this->session->setFlash('error', 'خطا در تولید فایل خروجی. لطفاً چند لحظه بعد دوباره تلاش کنید.');
                $this->response->redirect(url('/settings/data-export'));
                return;
            }

            // ذخیره روی سرور — شکست خودش رکورد را failed می‌کند (saveExportFile)
            $savedPath = $exportService->saveExportFile($exportId, $format, $content);
            if ($savedPath === null) {
                $this->session->setFlash('error', 'فایل خروجی تولید شد اما ذخیره آن روی سرور ناموفق بود؛ لطفاً دوباره تلاش کنید.');
                $this->response->redirect(url('/settings/data-export'));
                return;
            }

            // دانلود فوری (همین پاسخ) — ردپا/لاگ‌ها همه پیش از ارسال خروجی ثبت شده‌اند
            $filename = "chortke_data_export_{$userId}." . $format;
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            header('Content-Type: ' . ($format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8'));
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . (string)strlen($content));
            header('X-Content-Type-Options: nosniff');
            echo $content;
            exit;
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('settings.data_export_request.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطا در پردازش درخواست خروجی داده‌ها');
            $this->response->redirect(url('/settings/data-export'));
        }
    }

    /**
     * 🔓 FIX-M08-2 (Section 32): endpoint امن دانلود خروجی‌های ذخیره‌شده — فایل
     * ۳۰ روز روی سرور می‌ماند ولی هیچ مسیر دریافت نداشت. مسیر فقط برای مالکِ
     * همان رکورد باز است (AuthMiddleware + گارد مالکیت در سرویس)، وضعیت باید
     * completed و مهلت ۳۰روزه معتبر باشد و مسیر فایل با containment + الگوی
     * basename مقید به همین رکورد اعتبارسنجی می‌شود.
     *
     * نکتهٔ مستندسازی (documented-not-implemented): اعاده هویت (تأیید رمز/sudo
     * mode) برای این دانلود پیاده نشده — پروژه الگوی password-confirm فقط برای
     * setup 2FA دارد (TwoFactorController::authorizeSetup + SessionKeys::TWO_FACTOR_SETUP_AUTHORIZED)
     * و زیرساخت sudo-mode عمومی وجود ندارد؛ ساخت جریان auth جدید خارج از حد این
     * اصلاح است. دانلود پشت نشست فعال محافظت می‌شود.
     */
    public function downloadExport(string $id): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();
        $exportId = (int)$id;

        try {
            $res = $this->exportService->resolveUserExportFile($exportId, $userId);
        } catch (\Throwable $e) {
            $this->logger->error('settings.data_export_download.failed', ['user_id' => $userId, 'export_id' => $exportId, 'error' => $e->getMessage()]);
            $res = ['ok' => false, 'code' => 500, 'message' => 'خطا در دریافت فایل خروجی.'];
        }

        if (!$res['ok']) {
            $this->session->setFlash('error', $res['message']);
            $this->response->redirect(url('/settings/data-export'));
            return;
        }

        // 🔓 FIX-M08-6: ردپای دانلود قبل از استریم فایل (الگوی H-08) — پس از echo
        // هیچ لاگی اجرا نمی‌شود چون send فایل با exit تمام می‌شود.
        $this->logger->info('data_export.downloaded', [
            'user_id' => $userId,
            'export_id' => $exportId,
            'format' => $res['format'] ?? '',
        ]);

        // استریم امن — الگوی TicketService::sendAttachmentFile (پاک‌سازی بافرها +
        // Content-Length + nosniff + readfile + exit)
        $path = (string)$res['path'];
        $downloadName = 'chortke_data_export_' . $userId . '.' . ($res['format'] ?? 'json');
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: ' . (($res['format'] ?? '') === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8'));
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . (string)filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    /**
     * حذف حساب کاربری
     */
    public function accountDeletion(): void
    {
        $this->requireAuth();

        try {
            // X56b FIX: وضعیت «در انتظار حذف» به ویو پاس داده می‌شود؛ قبلاً ویو بی‌حالت
            // بود و همیشه فرم درخواست نشان می‌داد — مسیر لغو در UI عملاً نامرئی بود.
            $pendingDeletion = null;
            $user = $this->userService->findById((int)$this->userId());
            if ($user && !empty($user->account_deletion_requested_at) && !empty($user->account_deletion_expires_at)
                && strtotime((string)$user->account_deletion_expires_at) > time()) {
                $pendingDeletion = [
                    'requested_at' => $user->account_deletion_requested_at,
                    'expires_at'   => $user->account_deletion_expires_at,
                ];
            }

            $this->view('user/settings/account-deletion', [
                'title' => 'حذف حساب کاربری',
                'pendingDeletion' => $pendingDeletion,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('settings.account_deletion.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطا در بارگذاری صفحه');
            $this->response->redirect(url('/dashboard'));
        }
    }

    /**
     * درخواست حذف حساب کاربری
     */
    public function requestAccountDeletion(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();
            $password = str_value($this->request->post('password') ?? '');

            if (empty($password)) {
                $this->session->setFlash('error', 'درخواست ناموفق بود');
                $this->response->redirect(url('/settings/account-deletion'));
                return;
            }

            $result = $this->settingsService->requestAccountDeletion($userId, $password);
            if ($result['ok']) {
                $this->session->setFlash('success', 'درخواست حذف حساب شما ثبت شد. مهلت لغو تا 7 روز آینده است');
                $this->logger->warning('settings.account_deletion_requested', ['user_id' => $userId]);
                $this->response->redirect(url('/dashboard'));
            } else {
                $this->session->setFlash('error', $result['message'] ?? 'خطا در پردازش درخواست شما');
                $this->response->redirect(url('/settings/account-deletion'));
            }
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('settings.account_deletion_request.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطای داخلی سرور');
            $this->response->redirect(url('/settings/account-deletion'));
        }
    }

    /**
     * لغو درخواست حذف حساب کاربری
     */
    public function cancelAccountDeletion(): void
    {
        $this->requireAuth();

        try {
            $userId = (int)$this->userId();

            if ($this->settingsService->cancelAccountDeletion($userId)) {
                $this->session->setFlash('success', 'درخواست حذف حساب لغو شد');
                $this->logger->info('settings.account_deletion_cancelled', ['user_id' => $userId]);
            } else {
                $this->session->setFlash('error', 'خطا در لغو عملیات');
            }

            $this->response->redirect(url('/settings/account-deletion'));
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('settings.account_deletion_cancel.failed', ['error' => $e->getMessage()]);
            $this->session->setFlash('error', 'خطای داخلی سرور');
            $this->response->redirect(url('/settings/account-deletion'));
        }
    }
}
