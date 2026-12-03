<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Models\ContactMessage;
use App\Validators\Requests\ContactMessageRequest;

class ContactService
{


    private ContactMessage $contactMessageModel;
    private \Core\RateLimiter $rateLimiter;
    private \App\Services\CaptchaService $captchaService;

    private \App\Contracts\LoggerInterface $logger;
    /** FIX-R36-W3 (F-A12-07): درِ واحد outbox برای اعلان ادمین (اختیاری — سازگاری با ساخت‌های دستی/تست) */
    private ?\App\Contracts\OutboxServiceInterface $outboxService;
    /** 🛡️ FIX-T30-32 (T30R2): ارسال ایمیل پاسخ (اختیاری — سازگاری با ساخت‌های دستی/تست) */
    private ?\App\Services\EmailService $emailService;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        ContactMessage $contactMessageModel,
        \Core\RateLimiter $rateLimiter,
        \App\Services\CaptchaService $captchaService,
        ?\App\Contracts\OutboxServiceInterface $outboxService = null,
        ?\App\Services\EmailService $emailService = null
    ) {        $this->logger = $logger;

                $this->contactMessageModel = $contactMessageModel;
        $this->rateLimiter = $rateLimiter;
        $this->captchaService = $captchaService;
        $this->outboxService = $outboxService;
        $this->emailService = $emailService;
    }

    /**
     * ثبت پیام تماس
     */
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function sendMessage(array $data): array
    {
        // Honeypot check moved to ContactController

        // 2. CAPTCHA Verification
        $captchaToken = $data['captcha_token'] ?? '';
        $captchaResponse = $data['captcha_response'] ?? '';
        $ip = get_client_ip();

        // 🛡️ HIGH-17: چک توکن کپچا فقط وقتی کپچا فعال است باید الزامی باشد؛
        // X43: چکِ بدون‌توجه به isEnabled بن‌بست می‌ساخت (کپچا خاموش = فرم بدون فیلد کپچا = ارسال همیشه 422)
        if ($this->captchaService->isEnabled() && (empty($captchaToken) || empty($captchaResponse))) {
            // 🛡️ FIX-T30-L4b: پیام پیش‌فرضِ «Validation failed» جایگزین پیام فارسی می‌شد —
            // پیام صریح به سازنده پاس داده می‌شود تا به کاربر برسد.
            throw new \Core\Exceptions\ValidationException(
                ['captcha' => ['ارائه توکن و پاسخ کپچا الزامی است.']],
                'ارائه توکن و پاسخ کپچا الزامی است.'
            );
        }

        // 🛡️ FIX-R79-C1 (تصمیم کارفرما ۲۰۲۶-۱۱-۲۱): پارامتر پاسخ-چالشِ سشن و کل
        // مسیر فالبکِ «کپچای ریاضی سشن» حذف شد — تولیدکننده‌ای در کدبیس نداشت
        // (S30-31-fallback باز) و فرم تماس با کپچای خاموش همیشه رد می‌شد.
        // کپچای آماده (CaptchaService) مرجع واحد است؛ خاموش‌بودن آن در محیط
        // غیر-تولید یعنی ارسال بدون چالش (محافظت با ریت‌لیمیت سختگیرانهٔ
        // contact_form:captcha_disabled). گارد HIGH-11 (رد قطعی + لاگ critical
        // در production با کپچای خاموش) پابرجاست.
        if (!$this->verifyCaptcha(str_value($captchaToken), str_value($captchaResponse), $ip)) {
            throw new \Core\Exceptions\SecurityException('تأییدیه امنیتی نامعتبر است.');
        }

        // 🛡️ FIX-N13 (R78): اعتبارسنجی فیلدها «قبل از» مصرف سهمیه‌ها — قبلاً فرم
        // نامعتبر، سهمیهٔ fingerprint/IP/ایمیل قربانی را می‌سوزاند (DoS انتخابی).
        $precheck = new ContactMessageRequest($data);
        if (!$precheck->validate()) {
            throw new \Core\Exceptions\ValidationException($precheck->errors(), 'لطفاً تمام فیلدها را به درستی پر کنید.');
        }

        // 3. Fingerprint & IP Rate Limiting
        $ua = get_user_agent();
        $lang = app()->request->header('accept-language') ?? '';
        $fingerprint = hash('sha256', $ip . $ua . $lang);
        
        // 🛡️ MED-02: اضافه کردن Global Rate Limit برای مقاومت در برابر حملات توزیع شده
        // FIX-8a: واحد decay «دقیقه» است — 3600 قبلاً ۶۰ ساعت می‌شد؛ پیام «ساعتی دیگر» ⇒ ۶۰ دقیقه.
        // 🛡️ FIX-T30-23: سقف ۱۰۰/ساعتِ سراسری توسط یک مهاجمِ منفرد (سهمیهٔ IP خود:
        // ۱۰/ساعت + ۱۰ IP) قابل انحصار بود و کل سایت قفل می‌شد — به ۶۰۰/ساعت (۱۰/دقیقه)
        // افزایش یافت؛ محدودکنندهٔ واقعیِ هر فرستنده همچنان fp/ip/email است.
        $globalKey = "contact_form:global";
        if (!$this->rateLimiter->attempt($globalKey, 600, 60)) {
            $this->logger->critical('contact_form.global_rate_limit_exceeded', ['ip' => $ip]);
            throw new \Core\Exceptions\RateLimitExceededException('سیستم موقتاً در دسترس نیست. لطفاً ساعتی دیگر تلاش کنید.');
        }

        // FIX-8a: ۳ پیام در ساعت (قبلاً ۳۶۰۰ دقیقه = ۶۰ ساعت)
        $fpRateKey = "contact_form:fp:{$fingerprint}";
        if (!$this->rateLimiter->attempt($fpRateKey, 3, 60)) {
            throw new \Core\Exceptions\RateLimitExceededException('تعداد پیام‌های ارسالی شما بیش از حد مجاز است. لطفاً ساعتی دیگر تلاش کنید.');
        }
        
        // FIX-8a: ۱۰ پیام در ساعت (قبلاً ۳۶۰۰ دقیقه = ۶۰ ساعت)
        $strictIpKey = "contact_form:ip:{$ip}";
        if (!$this->rateLimiter->attempt($strictIpKey, 10, 60)) {
            throw new \Core\Exceptions\RateLimitExceededException('ارسال پیام از این آدرس IP محدود شده است.');
        }

        // 4. Email Rate Limiting: 5 messages per day
        // FIX-8a: واحد decay «دقیقه» است — 86400 قبلاً ۶۰ روز بلاک می‌کرد!
        // قصد: ۵ پیام در روز ⇒ 1440 دقیقه = ۲۴ ساعت.
        if (!empty($data['email'])) {
            $normalizedEmail = $this->normalizeContactEmail(str_value($data['email']));
            $emailKey = "contact_form:email:" . hash('sha256', $normalizedEmail);
            if (!$this->rateLimiter->attempt($emailKey, 5, 1440)) {
                throw new \Core\Exceptions\RateLimitExceededException('این ایمیل امروز پیام‌های زیادی ارسال کرده است. لطفاً فردا تلاش کنید.');
            }
        }

        // 🛡️ FIX-N13 (R78): اعتبارسنجی همان نمونهٔ بالا انجام شد (قبل از مصرف
        // سهمیه‌ها) — اینجا فقط همان request برای validated() بازاستفاده می‌شود.
        $request = $precheck;

        // 🛡️ FIX-S30-10 (R75): IP/UA را از ورودی اصلی برداریم — validated() فقط
        // فیلدهای قاعده‌دار را برمی‌گرداند و این دو کلید را می‌اندازد (یافتهٔ سگای ۱۰).
        $ipAddress = str_value($data['ip_address'] ?? '');
        $userAgent = mb_substr(str_value($data['user_agent'] ?? ''), 0, 500);

        $data = $request->validated();

        try {
            // 🛡️ FIX-T30-N13: قرارداد واحد «ذخیرهٔ خام + e() در خروجی» (FIX-CH33) —
            // escape در ذخیره رشتهٔ پر از نقل‌قول را تا ۶ برابر باد می‌کرد و از
            // varchar(255) عبور می‌داد (شکست INSERT در strict-mode با پیام گمراه‌کننده).
            // طول خام قبلاً توسط ContactMessageRequest (max:100/200/5000) قید شده.
            $name = trim(str_value($data['name']));
            $email = filter_var(trim(str_value($data['email'])), FILTER_SANITIZE_EMAIL);
            $subject = trim(str_value($data['subject']));
            $message = trim(str_value($data['message']));

            $messageId = $this->contactMessageModel->createMessage([
                // X43b: ستون‌های واقعی جدول contact_messages: full_name / email / subject / message / is_read / created_at
                // قبلاً name و ip_address درج می‌شد که وجود ندارند → SQLSTATE 42S22 → «خطا در ارسال پیام» همیشگی
                'full_name' => $name,
                'email' => $email,
                'subject' => $subject,
                'message' => $message,
                // 🛡️ FIX-S30-10 (R75): IP/UA فقط از کنترلر (سمت سرور) — ستون‌های مایگریشن جدید
                'ip_address' => $ipAddress ?: null,
                'user_agent' => $userAgent ?: null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $this->logger->info('contact.message.stored', [
                'email' => $email,
                'subject' => $subject,
            ]);

            // FIX-R36-W3 (F-A12-07): اعلان ادمین پس از ثبت موفق — الگوی رسمی
            // notification.requested با target=admins (درِ واحد، بدون مستقیم‌کاری
            // NotificationService). غیرمسدودکننده: شکست outbox فقط warning است.
            try {
                $this->outboxService?->record('contact_message', (int)$messageId, 'notification.requested', [
                    'target'  => 'admins',
                    'type'    => 'contact_message_received',
                    'title'   => 'پیام جدید فرم تماس',
                    'message' => 'پیام جدیدی ثبت شد — موضوع: ' . $subject,
                    'data'    => [
                        'contact_message_id' => (int)$messageId,
                        'sender_email'       => $email,
                    ],
                    'priority' => 'normal',
                ]);
            } catch (\Throwable $notifyErr) {
                $this->logger->warning('contact.message.notify_failed', ['error' => $notifyErr->getMessage()]);
            }

            return ['success' => true, 'message' => 'پیام شما با موفقیت ارسال شد. به زودی پاسخ خواهیم داد.', 'data' => []];
        } catch (\Exception $e) {
            $this->logger->error('contact.message.storage.failed', [
                'error' => $e->getMessage(),
            ]);

            throw new \Core\Exceptions\BusinessException('خطا در ارسال پیام. لطفاً دوباره تلاش کنید.');
        }
    }

    private function verifyCaptcha(?string $token, ?string $response, string $ip): bool
    {
        if ($this->captchaService->isEnabled()) {
            if (empty($token) || empty($response)) {
                return false;
            }
            return $this->captchaService->verify($token, $response);
        }

        // 🛡️ HIGH-11: Ensure CAPTCHA is enforced in production
        if (function_exists('env') && env('APP_ENV') === 'production') {
            $this->logger->critical('security.captcha_disabled_in_production', [
                'ip' => $ip,
                'action' => 'contact_form_submission',
            ]);
            return false;
        }

        $this->logger->warning('security.captcha_disabled_contact_form', [
            'ip' => $ip,
            'action' => 'contact_form_submission',
        ]);

        // 🛡️ FIX-R79-C1: چالش ریاضی سشنِ قدیمی حذف شد — کلید چالشِ
        // سشن هیچ تولیدکننده‌ای نداشت، پس این شاخه همیشه رد می‌شد و فرم تماس
        // با کپچای خاموش عملاً از کار افتاده بود. حالت خاموشِ غیر-تولید
        // اکنون صادقانه «بدون چالش» است؛ تنها محافظت این مسیر ریت‌لیمیت زیر است.
        // FIX-8a: ۲ تلاش در ساعت وقتی کپچا خاموش است (واحد decay «دقیقه» است)
        $fallbackKey = "contact_form:captcha_disabled:{$ip}";
        return $this->rateLimiter->attempt($fallbackKey, 2, 60);
    }

    /**
     * اعتبارسنجی داده‌ها
     */

    private function normalizeContactEmail(string $email): string
    {
        $email = trim((string)$email);
        $email = strtolower((string)$email);
        $email = trim($email, ". \t\n\r\f");

        if (str_contains($email, '@')) {
            [$local, $domain] = explode('@', $email, 2) + ['', ''];
            $local = (string) preg_replace('/\+.*$/', '', $local);
            if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
                $local = (string) str_replace('.', '', $local);
                $domain = 'gmail.com';
            }
            $email = sprintf('%s@%s', $local, $domain);
        }

        return $email;
    }

    // ─── 🛡️ FIX-S30-10 (R75): صندوق ادمین پیام‌های تماس ──────────────────────

    /** @return array{messages: list<object>, total: int} */
    public function getInbox(int $page = 1, int $perPage = 20, ?bool $isRead = null): array
    {
        return $this->contactMessageModel->getInbox($page, $perPage, $isRead);
    }

    public function getMessage(int $id): ?object
    {
        return $this->contactMessageModel->findMessage($id);
    }

    public function markProcessed(int $id): bool
    {
        return $this->contactMessageModel->markAsProcessed($id);
    }

    // ─── 🛡️ FIX-T30-32 (T30R2): اکشن‌های ادمین — نخوانده/حذف/پاسخ ────────────

    /** علامت‌گذاری به‌عنوان خوانده‌نشده (idempotent — بازبینی R2-REVIEW-B: پیامِ
     *  از-قبل-نخوانده نباید «یافت نشد» برگرداند؛ سنجش وجود جدا از نوشتن) */
    public function markUnread(int $id): bool
    {
        if (!$this->contactMessageModel->findMessage($id)) {
            return false; // حذف‌شده/موجود نیست
        }
        $this->contactMessageModel->markUnread($id); // 0-rows = از قبل نخوانده (idempotent)
        return true;
    }

    /** حذف نرم (idempotent — رکورد در DB می‌ماند، از صندوق و show حذف می‌شود) */
    public function softDelete(int $id): bool
    {
        $deleted = $this->contactMessageModel->softDelete($id);
        if ($deleted) {
            $this->logger->info('contact_message.soft_deleted', ['id' => $id]);
        }
        return $deleted;
    }

    /**
     * پاسخ ادمین به پیام تماس: ثبت در DB + ایمیل به فرستنده (best-effort).
     * متن خام ذخیره می‌شود (قرارداد FIX-CH33)؛ escape در مرز خروجی:
     * قالب ایمیل و ویوی ادمین e() می‌زنند.
     * replay همان متن idempotent است (بدون نوشتن/ایمیل تکراری).
     * @return array{success: bool, message: string, email_sent: bool}
     */
    public function replyToMessage(int $id, int $adminId, string $replyText): array
    {
        $replyText = trim($replyText);
        if ($replyText === '') {
            return ['success' => false, 'message' => 'متن پاسخ الزامی است', 'email_sent' => false];
        }
        if (mb_strlen($replyText) > 5000) {
            return ['success' => false, 'message' => 'پاسخ نباید بیشتر از ۵۰۰۰ کاراکتر باشد', 'email_sent' => false];
        }

        $message = $this->getMessage($id);
        if (!$message) {
            return ['success' => false, 'message' => 'پیام یافت نشد', 'email_sent' => false];
        }

        $saved = $this->contactMessageModel->saveReply($id, $adminId, $replyText);
        if (!$saved) {
            // حذف‌شده یا replay همان متن
            return ['success' => false, 'message' => 'این پیام حذف شده یا پاسخ تکراری است', 'email_sent' => false];
        }

        // ایمیل best-effort — شکست ایمیل، ثبتِ موفقِ پاسخ را خراب نمی‌کند
        $emailSent = false;
        $toEmail = str_value($message->email ?? '');
        $toName  = str_value($message->full_name ?? 'کاربر گرامی');
        if ($toEmail !== '' && $this->emailService !== null) {
            try {
                $emailSent = $this->emailService->sendContactReplyEmail(
                    $toEmail,
                    $toName,
                    $id,
                    str_value($message->subject ?? ''),
                    $replyText
                );
            } catch (\Throwable $e) {
                $this->logger->error('contact_reply.email_failed', ['id' => $id, 'error' => $e->getMessage()]);
            }
        }

        $this->logger->info('contact_message.replied', [
            'id' => $id,
            'admin_id' => $adminId,
            'email_sent' => $emailSent,
        ]);

        return [
            'success' => true,
            'message' => $emailSent
                ? 'پاسخ ثبت شد و ایمیل برای فرستنده ارسال شد.'
                : 'پاسخ ثبت شد (ارسال ایمیل ممکن نشد — در لاگ ثبت شد).',
            'email_sent' => $emailSent,
        ];
    }
}
