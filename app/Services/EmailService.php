<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Settings\AppSettings;

use App\Contracts\LoggerInterface;
use App\Contracts\EmailServiceInterface;
use App\Models\EmailQueue;
use App\Models\NotificationPreference;
use App\Models\Setting;
use App\Models\User;
use Core\Queue;

/**
 * EmailService — سرویس مرکزی ارسال ایمیل
 *
 * ─── استاندارد ارسال ───────────────────────────────────────────────────────
 *  • ایمیل‌های حیاتی  (تأیید حساب، بازیابی رمز):  sendDirect()  → فوری SMTP
 *  • ایمیل‌های عادی   (خوش‌آمد، برداشت، قرعه):    enqueue()     → صف + cron
 *
 * ─── اولویت تنظیمات SMTP (DB → ENV → Default) ─────────────────────────────
 *  1. جدول system_settings (پنل ادمین) — بالاترین اولویت
 *  2. فایل .env  — پشتیبان
 *  3. مقدار پیش‌فرض — آخرین راه‌حل
 */
class EmailService implements EmailServiceInterface
{
    private User                   $userModel;
    private AppSettings         $settingService;
    private EmailQueue             $emailQueue;
    private NotificationPreference $prefModel;
    private Queue                  $queue;

    private EmailDeliveryStore $emailStore;
    private \Core\UrlGenerator $urlGenerator;
    /** 🛡️ FIX-T29-21 — منبع کد فعال تأیید (nullable: بک‌ورد-کامپات با سازنده‌های قدیمی) */
    private ?\App\Models\UserVerification $userVerificationModel = null;

    private string $smtpHost;
    private int    $smtpPort;
    private string $smtpUsername;
    private string $smtpPassword;
    private string $smtpEncryption;
    private string $fromEmail;
    private string $fromName;

    private \App\Contracts\LoggerInterface $logger;
    private ?\App\Contracts\OutboxServiceInterface $outbox;

    /**
     * ROOT-CAUSE HELPER (principled)
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) {
            return null;
        }
        if (is_object($data)) {
            /** @var \stdClass $data */
            return $data;
        }
        if (is_array($data)) {
            return (object)$data;
        }
        return (object)(array)$data;
    }

    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        EmailQueue             $emailQueue,
        NotificationPreference $prefModel,
        AppSettings         $settingService,
        User                   $userModel,
        Queue                  $queue,
        EmailDeliveryStore $emailStore,
        \Core\UrlGenerator $urlGenerator,
        ?\App\Contracts\OutboxServiceInterface $outbox = null,
        ?\App\Models\UserVerification $userVerificationModel = null
    ) {        $this->logger = $logger;
        $this->outbox = $outbox;

                $this->emailQueue   = $emailQueue;
        $this->prefModel    = $prefModel;
        $this->settingService = $settingService;
        $this->userModel    = $userModel;
        $this->queue = $queue;
        $this->emailStore = $emailStore;
        $this->urlGenerator = $urlGenerator;
        // 🛡️ FIX-T29-21: منبع خواندنِ کد فعال — nullable تا سازنده‌های قدینی/تست‌ها
        // بدون تغییر بمانند؛ نبود مدل فقط یعنی fallback کد خالی در ایمیل.
        $this->userVerificationModel = $userVerificationModel;

        $this->loadSmtpSettings();
    }

    // =========================================================================
    // بارگذاری تنظیمات: DB → ENV → Default
    // =========================================================================

    private function loadSmtpSettings(): void
    {
        $s = $this->settingService;

        // ✅ fallback به '' نه '127.0.0.1' — اگر SMTP تنظیم نشده باشد، email ارسال نمی‌شود
        $this->smtpHost       = (string) $this->resolve($s->get('smtp_host'),       config('mail.host',         ''));
        $this->smtpPort       = (int) $this->resolve($s->get('smtp_port'), config('mail.port',         1025));
        $this->smtpUsername   = (string) $this->resolve($s->get('smtp_username'),   config('mail.username',     ''));
        $this->smtpPassword   = (string) $this->resolve($s->get('smtp_password'),   config('mail.password',     ''));
        $this->smtpEncryption = (string) $this->resolve($s->get('smtp_encryption'), config('mail.encryption',   ''));
        $this->fromEmail      = (string) $this->resolve($s->get('smtp_from_email'), config('mail.from.address', 'noreply@example.com'));
        $this->fromName       = (string) $this->resolve($s->get('smtp_from_name'),  config('mail.from.name',    'سایت'));

        if (!filter_var($this->fromEmail, FILTER_VALIDATE_EMAIL)) {
            $this->fromEmail = 'noreply@example.com';
        }
    }

    /** اگه DB مقدار داشت همون، وگرنه ENV */
    private function resolve(mixed $dbValue, mixed $envValue): string
    {
        $val = ($dbValue !== null && $dbValue !== '') ? $dbValue : ($envValue ?? '');
        return is_scalar($val) ? (string)$val : '';
    }

    // =========================================================================
    // API عمومی — ارسال مستقیم (حیاتی)
    // =========================================================================

    /**
     * ارسال فوری SMTP — برای ایمیل‌های حیاتی
     * (تأیید ایمیل، بازیابی رمز عبور)
     */
    public function sendDirect(string $toEmail, string $toName, string $subject, string $bodyHtml): bool
    {
        // FIX-X49: MAIL_DRIVER=log باید ایمیل را روی فایل بنویسد، نه اینکه SMTP را امتحان کند.
        // قبلاً در محیط‌های dev/test (بدون SMTP) ارسالِ مستقیم بی‌صدا fail می‌شد و
        // ایمیل‌های حیاتی (بازیابی رمز، تأیید ایمیل) هیچ‌جا قابل مشاهده نبودند.
        // 🛡️ round 8-b: انتخاب درایور متمرکز شد (sendByConfiguredDriver) تا
        // processQueue هم همین قرارداد را بر اساس MAIL_DRIVER رعایت کند.
        // 🛡️ FIX-T29-14b (دور ۱۱): همهٔ مسیرها از sendByConfiguredDriver می‌گذرند
        // تا گیتِ «درایور log در production ممنوع» (پایین) یک‌جا اعمال شود.
        try {
            // Input validation — 🛡️ FIX-T29-14b: سنجش «کاراکتری» نه بایتی.
            // strlen بایتی موضوع ۲۵۵ بایت را می‌شمرد ≈ فقط ۱۲۷ حرف فارسی
            // (سند T29-14: «محدودیت‌ها با strlen بایتی سنجیده می‌شود»)؛ و
            // اعتبارسنجی قبلاً بیرون از try بود و toName خالی استثنای خام
            // می‌داد — اکنون داخل try: لاگ + false، هم‌قرارداد با بقیه.
            if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
                $this->logger->error('email.send_direct.invalid_email', ['email' => $toEmail]);
                return false;
            }
            if (trim((string)$toName) === '' || mb_strlen((string)$toName) > 255) {
                $this->logger->error('email.send_direct.invalid_name', []);
                return false;
            }
            if (trim((string)$subject) === '' || mb_strlen((string)$subject) > 255) {
                $this->logger->error('email.send_direct.invalid_subject', []);
                return false;
            }
            if (trim((string)$bodyHtml) === '' || mb_strlen((string)$bodyHtml) > 50000) {
                $this->logger->error('email.send_direct.invalid_body', []);
                return false;
            }

            $bodyHtml = $this->sanitizeEmailBody($bodyHtml);

            return $this->sendByConfiguredDriver($toEmail, $toName, $subject, $bodyHtml);
        } catch (\Throwable $e) {
            $this->logger->error('email.send_direct.failed', ['to' => $toEmail, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'email.sendDirect', 'to' => $toEmail]);
            return false;
        }
    }

    /** alias backward-compat */
    public function sendNow(string $toEmail, string $toName, string $subject, string $bodyHtml): bool
    {
        return $this->sendDirect($toEmail, $toName, $subject, $bodyHtml);
    }

    // =========================================================================
    // API عمومی — صف ایمیل (غیرحیاتی)
    // =========================================================================

    /**
     * افزودن به صف — برای ایمیل‌های غیرحیاتی
     * (خوش‌آمدگویی، تأیید برداشت، قرعه‌کشی)
     *
     * 🛡️ FIX-T29-01 (راند ۱ اصلاح بخش ۲۹): پارامتر $critical برای ایمیل‌های
     * تراکنشیِ حیاتی (بازیابی رمز عبور، هشدار قفل حساب). پیش از این فیکس همهٔ
     * ایمیل‌ها — حتی بازیابی رمز — از گیت ترجیحات «email/system» می‌گذشتند و
     * کاربری که آن را خاموش کرده بود، هرگز لینک بازیابی رمز دریافت نمی‌کرد
     * (انصراف از گیت = انصراف از دسترسی به حساب). با critical=true این گیت
     * دور زده می‌شود و عبور در لاگ حسابرسی ثبت می‌گردد.
     */
    public function enqueue(
        int     $userId,
        string  $subject,
        string  $bodyHtml,
        ?string $bodyText    = null,
        string  $priority    = 'normal',
        ?string $scheduledAt = null,
        bool    $critical    = false,
        ?string $template    = null,
        ?array  $variables   = null
    ): string|int|null {
        // Input validation
        if ($userId <= 0) {
            throw new \InvalidArgumentException('Invalid user ID: must be positive');
        }

        // 🛡️ FIX-T29-14b (دور ۱۱): سنجش کاراکتری (mb_strlen) نه بایتی —
        // موضوع فارسیِ ۲۵۵ بایتی ≈ ۱۲۷ حرف بود که رد می‌شد.
        if (trim((string)$subject) === '' || mb_strlen((string)$subject) > 255) {
            throw new \InvalidArgumentException('Invalid subject: must be non-empty and max 255 chars');
        }

        if (trim((string)$bodyHtml) === '' || mb_strlen((string)$bodyHtml) > 50000) {
            throw new \InvalidArgumentException('Invalid body: must be non-empty and max 50000 chars');
        }

        if (!in_array($priority, ['low', 'normal', 'high'], true)) {
            throw new \InvalidArgumentException('Invalid priority: must be low, normal, or high');
        }

        if ($scheduledAt !== null && !strtotime($scheduledAt)) {
            throw new \InvalidArgumentException('Invalid scheduled_at date format');
        }

        try {
            $user = $this->toObject($this->userModel->find($userId));
            if (!$user || !isset($user->id) || !$user->email) {
                $this->logger->warning('email.enqueue.no_email', ['user_id' => $userId]);
                return null;
            }

            if ($critical) {
                // 🛡️ FIX-T29-01: ایمیل حیاتی از گیت ترجیحات عبور می‌کند — با رد پای حسابرسی.
                $this->logger->info('email.enqueue.critical_bypass', [
                    'user_id' => $userId,
                    'subject' => mb_substr((string)$subject, 0, 120),
                ]);
            } elseif (!$this->prefModel->isChannelEnabledForType($userId, 'email', 'system')) {
                $this->logger->info('email.enqueue.pref_skip', ['user_id' => $userId]);
                return null;
            }

            // ذخیره ایمیل در EmailDeliveryStore + dispatch از طریق Outbox
            $bodyHtml = $this->sanitizeEmailBody($bodyHtml);

            // 🛡️ FIX-T29-15a (دور ۱۵ — تست مروگری زنده): ستون‌های template/variables
            // (FIX-T29-06 دور ۷) فقط وقتی فراخواننده‌شان می‌گذاشت ذخیره می‌شدند؛ مسیرِ
            // اصلی enqueue اصلاً پارامتری نداشت → ردیف‌های بازیابی رمز/قفل حساب بدون
            // قالب می‌ماندند و جست‌وجوی ادمینِ «بر اساس قالب» آن‌ها را نمی‌دید.
            // اکنون enqueue قالب و متغیرهای (غیرحساس) را می‌پذیرد و ذخیره می‌کند.
            $emailId = $this->emailStore->save([
                'user_id'      => $userId,
                'to'           => $user->email,
                'subject'      => $subject,
                'body'         => $bodyHtml,
                'priority'     => $priority,
                'scheduled_at' => $scheduledAt ? strtotime($scheduledAt) : time(),
                'template'     => $template,
                'variables'    => $variables ?? [],
            ]);

            if (!$emailId) {
                return null;
            }

            $this->logger->info('email.enqueue.added', ['email_id' => $emailId, 'user_id' => $userId]);

            // Outbox-First: ثبت job در outbox → publisher بعداً queue push میکنه
            if (!$scheduledAt) {
                $emailPayload = [
                    'email_id'  => $emailId,
                    'to_email'  => $user->email,
                    'to_name'   => $user->full_name ?? $user->email,
                    'subject'   => $subject,
                    'body_html' => $bodyHtml,
                ];

                try {
                    if ($this->outbox) {
                        // 🛡️ FIX-OUTBOX-JOB-CONTRACT (P0 — pre-existing):
                        // قرارداد شاخهٔ job در OutboxPublisher این است که دادهٔ جاب زیر کلید
                        // «data» قرار می‌گیرد: ['job' => Class, 'data' => [...]].
                        // قبلاً داده زیر کلید «notification» بود؛ شاخهٔ notification در publisher
                        // اولویت دارد و NotificationService::send() را بدون هیچ آرگومانی صدا
                        // می‌زد → TypeError → رویداد بعد از ۳ تلاش به DLQ می‌رفت و SendEmailJob
                        // هرگز در صف قرار نمی‌گرفت (ایمیل‌های ثبت‌شده از این مسیر هرگز ارسال نمی‌شدند).
                        //
                        // FIX-A6-F5 (Audit Task 6-a): false از record() = قطعیِ ثبت outbox
                        // است، نه موفقیت — throw می‌شود تا fallback صف فعال شود؛ قبلاً false
                        // بی‌صدا نادیده گرفته می‌شد و enqueue «موفق» گزارش می‌شد بدون هیچ
                        // رکورد outbox (ایمیل هرگز ارسال نمی‌شد).
                        $recorded = $this->outbox->record('email', $userId, 'email.send', [
                            'job' => \App\Jobs\SendEmailJob::class,
                            'data' => $emailPayload,
                        ]);
                        if (!$recorded) {
                            throw new \RuntimeException('OutboxService::record returned false for email.send.');
                        }
                    } else {
                        $this->queue->push(\App\Jobs\SendEmailJob::class, $emailPayload);
                    }
                } catch (\Throwable $e) {
                    // Fallback: اگه outbox نبود، queue مستقیم
                    $this->logger->warning('email.enqueue.outbox_failed_fallback_queue', [
                        'email_id' => $emailId,
                        'user_id'  => $userId,
                        'error'    => $e->getMessage(),
                    ]);
                    $this->queue->push(\App\Jobs\SendEmailJob::class, $emailPayload);
                }
            }

            return $emailId;

        } catch (\Exception $e) {
            $this->logger->error('email.enqueue.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, ['operation' => 'email.enqueue']);
            return null;
        }
    }

    /** alias backward-compat */
    public function queue(
        int $userId, string $subject, string $bodyHtml,
        ?string $bodyText = null, string $priority = 'normal', ?string $scheduledAt = null
    ): string|int|null {
        return $this->enqueue($userId, $subject, $bodyHtml, $bodyText, $priority, $scheduledAt);
    }

    // =========================================================================
    // پردازش صف — فراخوانی از cron
    // =========================================================================

    /** @return array<string, mixed> */
    public function processQueue(int $batchSize = 10): array
    {
        $pendingEmails = $this->emailStore->getPending($batchSize);
        $stats = ['total' => count($pendingEmails), 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($pendingEmails as $email) {
            // تبدیل دیتای ایمیل (چه از Redis و چه از DB Fallback آرایه هستند)
            $email = (array)$email;
            $id = strval($email['id'] ?? $email['email_id'] ?? 'db_' . ($email['id'] ?? ''));

            // 🛡️ FIX (claim اتمیک — الگوی S26 P2): قبل از ارسال، همان ورکر باید
            // ایمیل را claim کند (findAndLock)؛ اگر ورکر دیگر برنده شده بود → skip.
            $claimed = $this->emailStore->findAndLock($id);
            if ($claimed === null) {
                $stats['skipped']++;
                continue;
            }
            $claimed = (array)$claimed;

            $toEmail = $claimed['to'] ?? $claimed['to_email'] ?? '';
            $toName = $claimed['to_name'] ?? $toEmail;
            $subject = $claimed['subject'] ?? '';
            $body = $claimed['body'] ?? $claimed['body_html'] ?? '';

            if (empty($toEmail) || empty($subject) || empty($body)) {
                $this->emailStore->markAsFailed($id, 'Incomplete payload');
                $stats['failed']++;
                continue;
            }

            // 🛡️ FIX (Security-Medium #4 / EmailService:297-331, round 8-b):
            // قبلاً اینجا همیشه sendViaSMTP صدا زده می‌شد؛ در dev با MAIL_DRIVER=log
            // هر job صف بی‌صدا «SMTP send failed» می‌شد. حالا صف با درایور
            // پیکربندی‌شده پردازش می‌شود (log → mail.log، smtp → SMTP).
            $sent = $this->sendByConfiguredDriver(
                str_value($toEmail),
                str_value($toName),
                str_value($subject),
                str_value($body)
            );

            if ($sent) {
                $this->emailStore->markAsSent($id);
                $stats['sent']++;
            } else {
                $this->emailStore->markAsFailed($id, 'SMTP send failed');
                $stats['failed']++;
            }

            usleep(300_000); // 0.3s فاصله ضد-spam
        }

        $this->logger->info('email.queue.processed', $stats);
        return $stats;
    }

    // =========================================================================
    // قالب‌های آماده
    // =========================================================================

    /**
     * ایمیل تأیید حساب — حیاتی → sendDirect
     *
     * 🛡️ FIX-T29-21 (دور ۵ سند): قبلاً کد ۶ کاراکتریِ ایمیل از «۶ کاراکتر
     * اول توکنِ لینک» مشتق می‌شد (strtoupper(substr($token,0,6))) در حالی که
     * AuthService→UserVerification::findValidCode ستون code را خام با مقدارِ
     * user_verifications مقایسه می‌کند و UserService::register کد مستقلِ
     * ۶رقمیِ random_int را ذخیره می‌کند ⇒ کدِ ایمیلِ ثبت‌نام همیشه «نامعتبر».
     * اکنون کد از منبع حقیقت خوانده می‌شود:
     *   ۱) $code صریح (مسیرهای upsertOtp که خودشان کد ساخته‌اند)، یا
     *   ۲) ردیفِ فعالِ user_verifications همین کاربر (مسیر ثبت‌نام و بقیه).
     * اگر هیچ منبعی نبود (ردیف منقضی/حذف‌شده)، از مشتقِ توکن (رفتار قدیم)
     * نمی‌نگاریم — ایمیل بدون کدِ درست بی‌معناست؛ کد خالی می‌رود و قالب
     * خودش جای خالی را نمایش می‌دهد.
     */
    public function sendVerificationEmail(int $userId, string $token, ?string $code = null): bool
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return false; }

        $verifyCode = $code;
        if ($verifyCode === null && $this->userVerificationModel !== null) {
            $verifyCode = $this->userVerificationModel->findActiveCode((int)$userId, 'email');
        }

        $body = $this->getEmailTemplate('verification', [
            'name'        => $user->full_name ?? $user->email,
            'verify_url'  => url('/email/verify?token=' . $token),
            'verify_code' => $verifyCode ?? '',
        ]);

        return $this->sendDirect(
            $user->email,
            $user->full_name ?? $user->email,
            'تأیید ایمیل حساب کاربری',
            $body
        );
    }

    /**
     * ایمیل تأیید KYC — غیرحیاتی → enqueue
     */
    public function sendKYCApprovedEmail(int $userId): string|int|null
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return null; }

        $body = $this->getEmailTemplate('kyc-approved', [
            'name'    => $user->full_name ?? $user->email,
            'kyc_url' => url('/kyc'),
        ]);

        return $this->enqueue($userId, '✅ مدارک شما تأیید شد', $body, null, 'high');
    }

    /**
     * ایمیل رد KYC — غیرحیاتی → enqueue
     */
    public function sendKYCRejectedEmail(int $userId, string $reason = ''): string|int|null
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return null; }

        $body = $this->getEmailTemplate('kyc-rejected', [
            'name'    => $user->full_name ?? $user->email,
            'reason'  => $reason,
            'kyc_url' => url('/kyc'),
        ]);

        return $this->enqueue($userId, '❌ مدارک شما رد شد', $body, null, 'high');
    }

    /**
     * ایمیل پاسخ تیکت — غیرحیاتی → enqueue
     */
    public function sendTicketReplyEmail(int $userId, int $ticketId, string $subject, string $replyText): string|int|null
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return null; }

        $body = $this->getEmailTemplate('ticket-reply', [
            'name'           => $user->full_name ?? $user->email,
            'ticket_id'      => $ticketId,
            'ticket_subject' => $subject,
            'reply_text'     => $replyText,
            'ticket_url'     => url('/tickets/' . $ticketId),
        ]);

        return $this->enqueue($userId, 'پاسخ به تیکت #' . $ticketId, $body, null, 'high');
    }

    /**
     * 🛡️ FIX-T30-32 (T30R2): پاسخ ادمین به پیام «تماس با ما» — فرستندهٔ تماس
     * کاربرِ ثبت‌نام‌شده نیست (فرم مهمان)؛ پس برخلاف تیکت enqueue (که userId
     * می‌خواهد) نمی‌شود و sendDirect به ایمیلِ خودِ پیام می‌رود.
     * خروجی: true اگر ارسال (یا درایور log) موفق بود — best-effort، پاسخ در DB
     * ثبت می‌شود و شکست ایمیل جریان ادمین را نمی‌شکند.
     */
    public function sendContactReplyEmail(string $toEmail, string $toName, int $messageId, string $subject, string $replyText): bool
    {
        $body = $this->getEmailTemplate('contact-reply', [
            'name'           => $toName,
            'contact_id'     => $messageId,
            'contact_subject' => $subject,
            'reply_text'     => $replyText,
            'contact_url'    => url('/contact'),
        ]);

        return $this->sendDirect($toEmail, $toName, 'پاسخ به پیام شما — تماس با چرتکه', $body);
    }

    /**
     * ایمیل تأیید واریز — غیرحیاتی → enqueue
     *
     * FIX-C83 (یافتهٔ ۸۳): مبلغ مالی دیگر float نیست — float→string می‌تواند
     * نماد علمی/دقتِ زیر-مقیاس بسازد (قرارداد Money::fromString ورودیِ
     * decimal-string است). مقدار نامعتبر به '0' سقوط می‌کند (فقط قالب ایمیل).
     */
    public function sendDepositConfirmedEmail(int $userId, string $amount, string $currency, string $method = '', string $reference = ''): string|int|null
    {
        $amountString = is_numeric($amount) ? $amount : '0';
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return null; }

        $body = $this->getEmailTemplate('deposit-confirmed', [
            'name'       => $user->full_name ?? $user->email,
            // 🛡️ FIX-T29-14a (دور ۱۱ — سند T29-14): مبلغ با «ارزِ خودش» قالب می‌شود.
            // قبلاً Money::fromString($amountString) بدون ارز صدا زده می‌شد ⇒ همیشه
            // IRT با scale پیش‌فرض؛ مبلغ USDT در ایمیل تأیید واریز غلط/گرد می‌شد.
            // ارز خالی/نامعتبر = پیش‌فرض Money (IRT) — فقط قالب ایمیل است.
            'amount'     => $this->formatMoneyForEmail($amountString, $currency),
            'currency'   => $currency,
            'method'     => $method,
            'reference'  => $reference,
            'date'       => to_jalali(date('Y-m-d H:i:s')),
            'wallet_url' => url('/wallet'),
        ]);

        return $this->enqueue($userId, '✅ واریز تأیید شد', $body, null, 'high');
    }

    /**
     * ایمیل بازیابی رمز — به صف/outbox سپرده می‌شود تا SMTP داخل درخواست اجرا نشود.
     * @return bool
     */
    public function sendPasswordResetEmail(int $userId, string $token): bool
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return false; }

        $body = $this->getEmailTemplate('password-reset', [
            'name'       => $user->full_name ?? $user->email,
            'reset_url'  => url('/reset-password?token=' . $token),
            'expires_in' => '1 ساعت',
        ]);

        // 🛡️ FIX-T29-01: بازیابی رمز حیاتی است — حتی اگر کاربر ایمیل سیستم را خاموش کرده باشد.
        // 🛡️ FIX-T29-15a: قالب + متغیرهای «غیرحساس» ثبت می‌شوند (نام/انقضا) —
        // خودِ توکن هرگز در variables نمی‌نشیند (ماسک‌سازی body از FIX-T29-06 دور ۷).
        return (bool)$this->enqueue(
            $userId,
            'بازیابی رمز عبور',
            $body,
            null,
            'high',
            null,
            true,
            'password-reset',
            [
                'name'       => $user->full_name ?? $user->email,
                'expires_in' => '1 ساعت',
            ]
        );
    }

    /**
     * هشدار قفل شدن حساب — امنیتی و حیاتی (FIX-T29-01: مستقل از ترجیحات کاربر)؛
     * از outbox/queue ایمیل استفاده می‌کند.
     * @return string|int|null شناسه ایمیل صف‌شده یا null در صورت عدم امکان ارسال
     */
    public function sendAccountLockedAlert(int $userId, string $ipAddress): string|int|null
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user || empty($user->email)) {
            return null;
        }

        $body = $this->getEmailTemplate('account-locked', [
            'name' => $user->full_name ?? $user->email,
            'ip' => $ipAddress,
            'time' => to_jalali(date('Y-m-d H:i:s')),
            'security_url' => url('/settings/security'),
        ]);

        // 🛡️ FIX-T29-01: هشدار قفل حساب حیاتی است — مستقل از ترجیحات ارسال می‌شود.
        // 🛡️ FIX-T29-15a: قالب + متغیرهای دیداری ادمین (بدون مقادیر حساس).
        return $this->enqueue(
            $userId,
            'هشدار امنیتی: حساب شما موقتاً قفل شد',
            $body,
            null,
            'high',
            null,
            true,
            'account-locked',
            [
                'name' => $user->full_name ?? $user->email,
                'ip'   => $ipAddress,
                'time' => to_jalali(date('Y-m-d H:i:s')),
            ]
        );
    }

    /**
     * FIX-R13B (Low): اتصال قالب بلااستفادهٔ views/emails/lottery-winner.php —
     * تاکنون هیچ مسیری آن را رندر نمی‌کرد (اعلان in-app در LotteryCommandService::notifyWinner
     * وصل بود ولی ایمیل برنده هرگز ارسال نمی‌شد). الگو: همان sendAccountLockedAlert
     * (غیرحیاتی → enqueue؛ شکست هرگز جریان پرداخت جایزه را برنمی‌گرداند).
     * @return string|int|null شناسه ایمیل صف‌شده یا null در صورت عدم امکان ارسال
     */
    public function sendLotteryWinnerEmail(int $userId, string $prize, ?string $currency = null): string|int|null
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user || empty($user->email)) {
            return null;
        }

        // FIX-CYB (بچ تومان): ارز به قالب پاس می‌شود — برچسب جایزه و کیف پول مقصد
        // با ارز خودِ دوره فرمت می‌شوند (دیفالت = ارز فعال، fail-open تومان).
        $body = $this->getEmailTemplate('lottery-winner', [
            // 🛡️ FIX-T29-14a (دور ۱۱): number_format((float)$prize) اعشار USDT را
            // حذف می‌کرد (۱۲.۵ USDT → «۱۳»)؛ اکنون با ارزِ خودِ دوره قالب می‌شود.
            'prize'      => $this->formatMoneyForEmail(is_numeric($prize) ? (string)$prize : '0', $currency ?? ''),
            'currency'   => $currency,
            'date'       => to_jalali(date('Y-m-d H:i:s')),
            'wallet_url' => url('/wallet'),
        ]);

        return $this->enqueue($userId, '🎉 تبریک! شما برنده قرعه‌کشی شدید', $body, null, 'high');
    }

    /**
     * ایمیل خوش‌آمدگویی — غیرحیاتی → enqueue
     * @return string|int|null
     */
    public function sendWelcomeEmail(int $userId): string|int|null
    {
        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) { return null; }

        $body = $this->getEmailTemplate('welcome', [
            'name'          => $user->full_name ?? $user->email,
            'email'         => $user->email,
            'dashboard_url' => url('/dashboard'),
            // FIX-R15D: قالب welcome.php به $referral_code رندر می‌کند
            // («کد معرف شما») — تاکنون پاس داده نمی‌شد و خالی نمایش داده می‌شد.
            'referral_code' => (string)($user->referral_code ?? ''),
        ]);

        return $this->enqueue($userId, 'خوش آمدید به چرتکه', $body, null, 'high');
    }

    // 🧹 FIX-T29-17g (دور ۱۲): sendWithdrawalConfirmation حذف شد — صفر فراخوان
    // در کل مخزن (کد مردهٔ یافتهٔ T29-17). اعلان تأیید برداشت از مسیر واحد
    // WithdrawalApprovedEvent → notification.requested (outbox) ارسال می‌شود؛
    // ایمیل مستقیم همان مسیر را دوبرابر می‌کرد. قالب withdrawal-approved در
    // سرویس قالب دست‌نخورده ماند.


    // =========================================================================
    // ارسال واقعی SMTP — internal
    // =========================================================================

    /**
     * 🛡️ round 8-b: منبع واحد انتخاب درایور ارسال بر اساس MAIL_DRIVER —
     * «log» → sendViaLog (نوشتن در storage/logs/mail.log بدون SMTP)،
     * بقیه → sendViaSMTP. sendDirect و processQueue هر دو از این قرارداد
     * استفاده می‌کنند تا صف در dev (درایور log) بی‌صدا رد نشود.
     */
    private function isLogDriver(): bool
    {
        return strtolower(trim(str_value(env('MAIL_DRIVER', config('mail.driver', 'smtp'))))) === 'log';
    }

    /**
     * 🛡️ FIX-T29-14a (دور ۱۱ — سند T29-14): قالب‌بندی مبلغِ ایمیل بر اساس ارز.
     * USDT و IRT دقت متفاوت دارند؛ Money بدون ارز = IRT همیشگی. ارز نامعتبر
     * (ناشناخته برای scaleForCurrency که InvalidArgumentException پرتاب می‌کند)
     * نباید ایمیل مالی را بسوزاند ⇒ fallback به پیش‌فرض (IRT) + لاگ هشدار.
     */
    private function formatMoneyForEmail(string $amount, string $currency): string
    {
        $currency = strtoupper(trim($currency));
        $normalized = is_numeric($amount) ? $amount : '0';
        if ($currency !== '') {
            try {
                return \Core\ValueObjects\Money::fromString($normalized, $currency)->format();
            } catch (\Throwable $e) {
                $this->logger->warning('email.money_format_invalid_currency_fallback', [
                    'currency' => $currency,
                ]);
            }
        }
        return \Core\ValueObjects\Money::fromString($normalized)->format();
    }

    private function sendByConfiguredDriver(string $toEmail, string $toName, string $subject, string $bodyHtml): bool
    {
        // 🛡️ FIX-T29-14b (دور ۱۱ — سند T29-14): درایور log در production ممنوع.
        // قبلاً اگر MAIL_DRIVER=log در production می‌مانید، ایمیل (شامل لینک
        // reset/verification) فقط در mail.log نوشته می‌شد و true برمی‌گشت —
        // «ارسال‌شده» ولی تحویل‌نشده. اکنون fail-loud: خطای پیکربندی پرتاب
        // می‌شود تا در صف/متریک/هشدار دیده شود، نه تحویلِ خاموش به فایل.
        if ($this->isLogDriver()) {
            if (strtolower(trim(str_value(config('app.env', 'local')))) === 'production') {
                $this->logger->error('email.log_driver_forbidden_in_production', [
                    'to' => $toEmail,
                ]);
                throw new \RuntimeException(
                    'MAIL_DRIVER=log در محیط production مجاز نیست — پیکربندی SMTP را کامل کنید.'
                );
            }
            return $this->sendViaLog($toEmail, $toName, $subject, $bodyHtml);
        }
        return $this->sendViaSMTP($toEmail, $toName, $subject, $bodyHtml);
    }

    /**
     * FIX-X49: درایور «log» — ایمیل را روی storage/logs/mail.log می‌نویسد.
     * برای محیط‌های dev/test و QA بدون SMTP (رفتار سازگار با MAIL_DRIVER=log).
     *
     * 🛡️ Security-Medium #4 (round 8-b) — ضد log-injection:
     * قبلاً مقادیر کنترل‌شده توسط کاربر (to/to_name/subject و بدنه) «قبل از
     * اعتبارسنجی» و بدون حذف CRLF در فایل لاگ نوشته می‌شدند؛ یک آدرس/موضوعِ
     * حاوی \r\n می‌توانست هدر جعلی («Bcc: victim@…») و رکورد جعلی در لاگ بسازد.
     * حالا:
     *  - همهٔ مقادیر interpolate شده با sanitizeLogField پاک می‌شوند
     *    (حذف \r\n و همهٔ کنترل‌کاراکترها + سقف طول)؛
     *  - کل رکورد به‌صورت «یک خط JSON ساختاریافته» نوشته می‌شود — json_encode
     *    کنترل‌کاراکترهای باقیمانده را escape می‌کند ⇒ تزریق چندخطی ناممکن؛
     *  - ایمیلِ نامعتبر در لاگ ماسک می‌شود (هم‌الگوی مسیر SMTP با maskEmail).
     */
    private function sendViaLog(string $toEmail, string $toName, string $subject, string $bodyHtml): bool
    {
        $dir = storage_path('logs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        // 🛡️ پاکسازی همهٔ فیلدهای هدرمانند پیش از نوشتن در لاگ
        $toEmailS   = $this->sanitizeLogField($toEmail);
        $toNameS    = $this->sanitizeLogField($toName, 255);
        $subjectS   = $this->sanitizeLogField($subject, 255);
        $fromEmailS = $this->sanitizeLogField($this->fromEmail);
        $fromNameS  = $this->sanitizeLogField($this->fromName, 255);

        $record = [
            'ts'         => date('c'),
            'driver'     => 'log',
            'to'         => filter_var($toEmailS, FILTER_VALIDATE_EMAIL) ? $toEmailS : '[INVALID_EMAIL]',
            'to_name'    => $toNameS,
            'from'       => $fromEmailS,
            'from_name'  => $fromNameS,
            'subject'    => $subjectS,
            // بدنه داخل رکورد JSON: CRLF/کنترل‌کاراکتر escape می‌شوند → خط تضمینی‌تک
            'body_html'  => $bodyHtml,
        ];

        $line = json_encode(
            $record,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if ($line === false) {
            // بدنه encode نشد → metadata سالم بدون بدنه بنویس (هرگز خط خام ننویس)
            $record['body_html'] = '[ENCODE_FAILED]';
            $line = json_encode($record, JSON_UNESCAPED_UNICODE);
            $line = $line === false ? '{"error":"email.log_driver.encode_failed"}' : $line;
        }

        // FIX-R14 (آیتم ۶ دور ۱۴): چرخش سادهٔ اندازه‌محور mail.log — پیش از
        // الحاق، اگر فایل از ۵ مگابایت بزرگ‌تر شد به mail.log.1 تغییر نام
        // می‌یابد (نسخهٔ .1 قبلی بازنویسی می‌شود). عمداً مینیمال: تک‌نسلی،
        // بدون قفل اضافه — شکستِ rename هرگز ارسال ایمیل را ناموفق نمی‌کند.
        $logFile = $dir . '/mail.log';
        clearstatcache(true, $logFile);
        $logSize = @filesize($logFile);
        if (is_int($logSize) && $logSize > 5 * 1024 * 1024) {
            if (!@rename($logFile, $logFile . '.1')) {
                $this->logger->warning('email.log_driver.rotate_failed', ['size' => $logSize]);
            }
        }

        $ok = (@file_put_contents($dir . '/mail.log', $line . "\n", FILE_APPEND | LOCK_EX) !== false);
        if ($ok) {
            $this->logger->info('email.log_driver.written', [
                'to'      => $this->maskEmail($toEmail),
                'subject' => $this->maskSubject($subjectS),
            ]);
        } else {
            $this->logger->error('email.log_driver.write_failed', ['to' => $this->maskEmail($toEmail)]);
        }
        return $ok;
    }

    /**
     * 🛡️ ضد log-injection (Security-Medium #4): حذف \r و \n و همهٔ
     * کنترل‌کاراکترها (\x00-\x1F و \x7F) از هر مقداری که قرار است داخل خط
     * لاگ/هدر بنشیند (جایگزینی با فاصله) + سقف طول پیش‌فرض RFC 998.
     */
    private function sanitizeLogField(string $value, int $maxLen = 998): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);
        $clean = is_string($clean) ? trim($clean) : '';
        if ($maxLen > 0 && mb_strlen($clean) > $maxLen) {
            $clean = mb_substr($clean, 0, $maxLen);
        }
        return $clean;
    }

    /**
     * 🛡️ round 8-b: private → protected. دلیل: تست‌های پین‌شدهٔ S26
     * (S26InfraContentFixesTest::makeEmailService) sendViaSMTP را در زیرکلاس
     * ناشناس override می‌کنند؛ متد private از scope والد به override پلی‌مورف
     * نمی‌رسد و تست‌ها به‌جای mock، SMTP واقعی را می‌زدند (شکستِ از پیش موجود).
     * گسترش visibility سازگارِ رو به عقب است و فراخوانِ داخلی دیگری ندارد.
     */
    protected function sendViaSMTP(string $toEmail, string $toName, string $subject, string $bodyHtml): bool
    {
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

            $mail->isSMTP();
            $mail->Host     = $this->smtpHost;
            $mail->Port     = $this->smtpPort;
            $mail->CharSet  = 'UTF-8';
            $mail->SMTPDebug = 0;
            $mail->Timeout  = 10; // 🛡️ FIX-T29-14b (دور ۱۱): ۳ ثانیه برای handshake
            // کامل SMTP (TCP + STARTTLS + AUTH — سند T29-14) کوتاه بود؛ خطای
            // قطعیِ «زمان‌بندی» به‌جای retry منصفانه. ۱۰ ثانیه = کران‌دارِ امن.
            $mail->SMTPKeepAlive = false;

            $isProd = (config('app.env', 'production') === 'production');
            if (!empty($this->smtpEncryption)) {
                $mail->SMTPSecure = $this->smtpEncryption;
                $mail->SMTPAuth   = true;
                $mail->Username   = $this->smtpUsername;
                $mail->Password   = $this->smtpPassword;
            } elseif ($isProd) {
                $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                $mail->SMTPAuth   = !empty($this->smtpUsername);
                if ($mail->SMTPAuth) {
                    $mail->Username = $this->smtpUsername;
                    $mail->Password = $this->smtpPassword;
                }
            } else {
                // بدون TLS/SSL — MailHog / Mailtrap لوکال
                $mail->SMTPAuth = !empty($this->smtpUsername);
                if ($mail->SMTPAuth) {
                    $mail->Username = $this->smtpUsername;
                    $mail->Password = $this->smtpPassword;
                }
            }

            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => $isProd,
                    'verify_peer_name'  => $isProd,
                    'allow_self_signed' => !$isProd,
                ],
            ];

            $mail->setFrom($this->fromEmail, $this->fromName);
            $mail->addAddress($toEmail, $toName);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $bodyHtml;
            $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $bodyHtml));

            $mail->send();

            $this->logger->info('email.smtp.sent', [
                'to'   => $this->maskEmail($toEmail),
                'subj' => $this->maskSubject($subject),
                'host' => $this->smtpHost . ':' . $this->smtpPort,
            ]);

            return true;

        } catch (\Exception $e) {
            $this->logger->error('email.smtp.failed', [
                'channel' => 'email',
                'to' => $this->maskEmail($toEmail),
                'error' => $e->getMessage(),
                'host' => $this->smtpHost . ':' . $this->smtpPort,
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'email.sendViaSMTP']);
            return false;
        }
    }

    /**
     * پاکسازی محتوای ایمیل از اسکریپت‌ها و event handler های مخرب
     */
    private function maskEmail(string $email): string
    {
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '[INVALID_EMAIL]';
        }
        $parts = explode('@', $email, 2);
        $name = $parts[0];
        $domain = $parts[1] ?? '';
        $maskedName = mb_strlen($name) > 2 ? mb_substr($name, 0, 1) . '***' . mb_substr($name, -1) : '***';
        return $maskedName . '@' . $domain;
    }

    private function maskSubject(string $subject): string
    {
        $subject = trim($subject);
        return mb_strlen($subject) > 12 ? mb_substr($subject, 0, 12) . '...' : $subject;
    }

    private function sanitizeEmailBody(string $bodyHtml): string
    {
        $bodyHtml = (string) preg_replace('#<script.*?</script>#is', '', $bodyHtml);
        $bodyHtml = (string) preg_replace('#href\s*=\s*["\']\s*javascript:[^"\']*["\']#i', 'href="#"', $bodyHtml);

        // 🛡️ FIX-T29-20 (دور ۵ سند — مرز کلمه برای رویدادها): الگوی قبلی
        // on[a-z]+\s*= بدون مرز کلمه بود و داخل پارامترهای URL هم می‌خورد؛
        // content=، phone=، zone=، conversation=، month=، confirm= … با حذفِ
        // «on…=» شکسته می‌شدند (مثال گزارش: viewport content="width=device-width,
        // initial-scale=1.0" ← c…؛ لینک ?phone=0912 ← ph…). اکنون دستِ چپ
        // با lookbehind به مرز کاراکتری (فاصله/کوت/اسلش) قید می‌شود تا فقط
        // «رویدادِ واقعی» پیش از = حذف شود، نه هر پسوندی. شاهدِ مرزی: بعد از
        // lookbehind باید حداقل یک حرف بیاید؛ پارامترهایی مثل conversation=
        // (شروع با on اما پیش از آن حرف) دیگر مچ نمی‌شوند چون «c» خودش
        // بخشی از مرز چپ نیست — مرز چپ باید فاصله/کوت/اسلش باشد نه حرف.
        $bodyHtml = (string) preg_replace('#(?<=[\s"\'/])on[a-z]+\s*=\s*["\"][^"\"]*["\"]#i', '', $bodyHtml);
        $bodyHtml = (string) preg_replace('#(?<=[\s"\'/])on[a-z]+\s*=\s*[^ >]+#i', '', $bodyHtml);

        return $bodyHtml;
    }

    // =========================================================================
    // قالب‌بندی ایمیل
    // =========================================================================

    /** @param array<string, mixed> $vars */
    private function getEmailTemplate(string $template, array $vars = []): string
    {
        $templatePath = __DIR__ . '/../../views/emails/' . $template . '.php';

        // 🛡️ FIX-T29-26 (دور ۵ سند — تک‌لایه شدن escape): این‌جا قبلاً همهٔ
        // رشته‌ها htmlspecialchars می‌شدند در حالی که قالب‌ها دوباره e() می‌زنند
        // ⇒ double-escape: «O'Brien & Co» می‌شد «O&amp;#039;Brien &amp;amp; Co»
        // و لینک ?token=abc&email=… می‌شد ?token=abc&amp;amp;email=… (شکستهٔ
        // و غیرقابل-کلیک در کلاینت‌های سخت‌گیر). اکنون escape در «یک» لایهٔ
        // قالب انجام می‌شود (e() در views/emails/*.php) — قرارداد همان قالب‌های
        // وب است: مقادیر خام پاس می‌شوند و قالب مسئول خروجی‌اند. getDefaultTemplate
        // و متغیرهای غیررشته‌ای دست‌نخورده‌اند.
        $safeVars = $vars;

        if (!file_exists($templatePath)) {
            return $this->getDefaultTemplate($safeVars);
        }

        // کپسوله‌سازی فرآیند اجرای قالب در یک تابع استاتیک منزوی جهت پیشگیری کامل از Variable Injection
        $render = static function (string $__templatePath, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                include $__templatePath;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            $output = ob_get_clean();
            return is_string($output) ? $output : '';
        };

        try {
            return $render($templatePath, $safeVars);
        } catch (\Throwable $e) {
            $this->logger->error('email.template_render.failed', [
                'template' => $template,
                'error' => $e->getMessage()
            ]);
            return $this->getDefaultTemplate($safeVars);
        }
    }

    /** @param array<string, mixed> $vars */
    private function getDefaultTemplate(array $vars): string
    {
        $rawSiteName = config('app.name', 'چرتکه');
        $siteName    = is_scalar($rawSiteName) ? (string)$rawSiteName : 'چرتکه';
        $siteUrl = $this->urlGenerator->base();
        $rawBodyContent = $vars['content'] ?? 'محتوای ایمیل';
        // 🛡️ FIX-T29-26 (ادامه): با حذف escape از getEmailTemplate، قالب
        // پیش‌فرض باید «خودش» مقادیر متغیر را escape کند — این مسیر e() قالب
        // ندارد و درج خام {$bodyContent} یعنی XSS در بدنهٔ ایمیل. یک لایه
        // (همین‌جا) برای مسیر fallback؛ قالب‌های اصلی هم e() خودشان را دارند.
        $bodyContent = is_scalar($rawBodyContent)
            ? htmlspecialchars((string)$rawBodyContent, ENT_QUOTES, 'UTF-8')
            : 'محتوای ایمیل';

        return <<<HTML
<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body{font-family:Tahoma,'Segoe UI',sans-serif;background:#f5f7fa;margin:0;padding:20px}
        .c{max-width:600px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.1)}
        .h{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;padding:30px;text-align:center}
        .b{padding:30px;line-height:1.8}
        .f{background:#f8f9fa;padding:20px;text-align:center;font-size:12px;color:#666}
        .btn{display:inline-block;padding:12px 30px;background:#4fc3f7;color:#fff;text-decoration:none;border-radius:5px;margin:20px 0}
    </style>
</head>
<body>
    <div class="c">
        <div class="h"><h1>{$siteName}</h1></div>
        <div class="b">{$bodyContent}</div>
        <div class="f">
            <p>© 2025 {$siteName}. تمامی حقوق محفوظ است.</p>
            <p><a href="{$siteUrl}">وب‌سایت</a> | <a href="{$siteUrl}/help">راهنما</a> | <a href="{$siteUrl}/contact">تماس</a></p>
        </div>
    </div>
</body>
</html>
HTML;
    }

    // =========================================================================
    // اطلاعات debug
    // =========================================================================

    /** @return array<string, mixed> */
    public function getSmtpInfo(): array
    {
        if (!config('app.debug')) {
            throw new \LogicException('SMTP debug parameters are strictly withheld outside of explicit staging/debug environments.');
        }

        return [
            'host'       => $this->smtpHost,
            'port'       => $this->smtpPort,
            'encryption' => $this->smtpEncryption ?: 'none',
            'username'   => $this->smtpUsername ? '****' : '(empty)',
            'from_email' => $this->fromEmail,
            'from_name'  => $this->fromName,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<\stdClass>, total: int}
     */
    public function searchEmails(string $q, array $filters, int $limit, int $offset): array
    {
        $query = $this->emailQueue->query()
            ->select('email_queue.*', 'u.full_name', 'u.email')
            ->leftJoin('users as u', 'u.id', '=', 'email_queue.user_id');

        if (!empty($q)) {
            // S5-L6 FIX (S33-B5 audit): escape ٪ و _ و \ مطابق الگوی ApiTokenService
            // — وگرنه کاربر ادمین می‌تواند wildcard زنده تزریق کند (اسکن سنگین جداول).
            $escapedQ = addcslashes(trim((string)$q), '%_\\');
            $like = "%{$escapedQ}%";
            $query->where(function($sub) use ($like) {
                $sub->where('email_queue.subject', 'LIKE', $like)
                    ->orWhere('email_queue.to_email', 'LIKE', $like);
            });
        }

        if (!empty($filters['status'])) {
            $query->where('email_queue.status', '=', str_value($filters['status']));
        }

        return [
            'total' => $query->count(),
            'items' => (clone $query)->orderBy('email_queue.created_at', 'DESC')
                                     ->limit($limit)->offset($offset)->get()
        ];
    }
}
