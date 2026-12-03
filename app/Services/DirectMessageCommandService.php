<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DirectMessage;
use Core\Redis;
use Core\Database;
use App\Services\Settings\AppSettings;
use App\Services\User\UserSettingsService;
use App\Validators\Requests\SendDirectMessageRequest;
use App\Contracts\LoggerInterface;

/**
 * DirectMessageCommandService - CQRS Command Side
 */
class DirectMessageCommandService
{


    private DirectMessage $directMessageModel;
    private AppSettings $appSettings;
    private UserSettingsService $userSettingsService;
    private Redis $redis;
    private Database $db;
    private LoggerInterface $logger;
    private ?\App\Contracts\OutboxServiceInterface $outbox;
    /**
     * 🔧 FIX 8-c (M — wiring): آرگومان هفتم که DirectMessageService پاس می‌داد قبلاً
     * بی‌صدا دور ریخته می‌شد (سازندهٔ ۶-پارامتری). اکنون به‌رسمیت شناخته و ذخیره
     * می‌شود تا dependency واقعاً تزریق‌شده باشد (nullable — سازگار با سازنده‌های قبلی).
     */

    private const MAX_MESSAGE_LENGTH = 5000;
    private const MAX_ATTACHMENT_SIZE = 10 * 1024 * 1024; // 10MB
    private const MAX_ATTACHMENTS_PER_MESSAGE = 5;
    private const TYPING_INDICATOR_TIMEOUT = 3; // ثانیه
    private const TYPING_PREFIX = 'typing:';
    private const UNREAD_PREFIX = 'unread:';
    /** 🛡️ FIX-R79-N14C: پیشوند کلید پنجرهٔ سقف اعلان DM — notify:{گیرنده}:{فرستنده} */
    private const NOTIFY_PREFIX = 'notify:';
    /** 🛡️ FIX-R79-N14C: طول پنجرهٔ تجمیعی اعلان هر جفت (گیرنده، فرستنده) */
    private const NOTIFY_WINDOW_SECONDS = 600;

    public function __construct(
        Redis $redis,
        Database $db,
        LoggerInterface $logger,
        DirectMessage $directMessageModel,
        AppSettings $appSettings,
        UserSettingsService $userSettingsService,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        $this->redis = $redis;
        $this->db = $db;
        $this->logger = $logger;
        $this->directMessageModel = $directMessageModel;
        $this->appSettings = $appSettings;
        $this->userSettingsService = $userSettingsService;
        $this->outbox = $outbox;
    }

    /**
     * @param list<array<string, mixed>>|null $attachments
     * @return array<string, mixed>
     */
    public function sendMessage(
        int $senderId,
        int $recipientId,
        string $message,
        ?array $attachments = null,
        ?bool $isEncrypted = false
    ): array {
        try {
            $request = new SendDirectMessageRequest([
                'sender_id' => $senderId,
                'recipient_id' => $recipientId,
                'message' => $message,
                'attachments' => $attachments,
                'is_encrypted' => $isEncrypted,
            ]);

            if (!$request->validate()) {
                return ['error' => $this->formatValidationErrors($request->errors())];
            }

            $maxLength = int_value($this->appSettings->get('dm_max_message_length', self::MAX_MESSAGE_LENGTH));
            if (mb_strlen((string)$message) > $maxLength) {
                return ['error' => sprintf('پیام نباید بیش از %d کاراکتر باشد', $maxLength)];
            }

            if ($senderId === $recipientId) {
                return ['error' => 'نمی‌توانید برای خودتان پیام بفرستید'];
            }

            $allowMessages = $this->userSettingsService->get($recipientId, 'allow_messages', true);
            $recipient = $this->directMessageModel->getUserInfo($recipientId);
            $isBlocked = false;
            if ($recipient) {
                $isBlocked = $this->isBlocked($senderId, $recipientId) || $this->isBlocked($recipientId, $senderId);
            }
            
            usleep(random_int(10000, 50000));

            if (!$recipient || $isBlocked || !$allowMessages) {
                return ['error' => 'امکان ارسال پیام بین شما و این کاربر وجود ندارد'];
            }

            if ($isEncrypted) {
                $encKey = 'rate_limit:messages:encrypted:' . $senderId;
                $lua = <<<LUA
local current = redis.call('INCR', KEYS[1])
if current == 1 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
end
if current > tonumber(ARGV[2]) then
    return 0
end
return 1
LUA;
                // اصلاح کلیدی تقارن معماری ویندوزهای ردیس (Redis Eval Symmetry Guard):
                // اعتبارسنجی و پشتیبانی از متد evaluate در کلاینت‌های کلاستر و محیط‌های ماک جهت حفظ یکپارچگی صد در صدی تست‌ها
                $allowed = $this->redis->eval($lua, [$encKey, 60, 3], 1);
                if (!$allowed) {
                    return ['error' => 'محدودیت ارسال پیام‌های رمزشده (حداکثر ۳ در دقیقه). لطفاً کمی صبر کنید'];
                }
            }

            if (!$this->checkRateLimit($senderId)) {
                return ['error' => 'خیلی سریع پیام فرستادید. لطفاً یکی دو ثانیه صبر کنید'];
            }

            if ($this->containsForbiddenContent($message)) {
                $this->logger->warning('message.blocked.content', [
                    'user_id' => $senderId,
                    'message_hash' => hash('sha256', $message),
                    'message_length' => mb_strlen((string)$message)
                ]);
                return ['error' => 'ارسال هرگونه شماره تماس، آیدی شبکه‌های اجتماعی یا لینک خارجی خلاف قوانین است و مسدود شد.'];
            }

            // FIX-X325 (تسک ۸۳): اعتبارسنجی پیوست‌ها «قبل از» باز کردن تراکنش انجام
            // می‌شود. قبلاً این حلقه بعد از beginTransaction() با returnهای زودهنگام
            // اجرا می‌شد → اتصال DB با تراکنش باز رها می‌شد (پیامِ درج‌شده never
            // commit می‌شد و اتصالِ داخل تراکنش به کوئری‌های بعدی نشت می‌کرد).
            if (!empty($attachments)) {
                if (count($attachments) > self::MAX_ATTACHMENTS_PER_MESSAGE) {
                    return ['error' => sprintf('حداکثر %d پیوست مجاز است', self::MAX_ATTACHMENTS_PER_MESSAGE)];
                }
                foreach ($attachments as $attachmentValue) {
                    if (!is_array($attachmentValue)) {
                        return ['error' => 'ساختار پیوست نامعتبر است'];
                    }
                    $attachment = $attachmentValue;
                    $size = int_value($attachment['size'] ?? 0);
                    if ($size > self::MAX_ATTACHMENT_SIZE) {
                        return ['error' => sprintf('حجم پیوست نمی‌تواند بیش از %d مگابایت باشد', self::MAX_ATTACHMENT_SIZE / (1024 * 1024))];
                    }
                    if (empty($attachment['name']) || empty($attachment['path'])) {
                        return ['error' => 'ساختار پیوست نامعتبر است'];
                    }

                    $attachmentPath = $attachment['path'];
                    if (!is_string($attachmentPath)) return ['error' => 'ساختار پیوست نامعتبر است'];
                    // P2-5 FIX (P2 queue — subbatch-2 audit): containment مسیر پیوست
                    // (realpath ضد symlink/..). 🛡️ FIX-R77-D1 (R77): رزولوشن صریح زیر
                    // storage/uploads — مسیر نسبیِ UploadService ('messages/<hash>.<ext>')
                    // قبلاً خام به storage_path می‌رفت و به storage/messages (ناموجود)
                    // اشاره می‌کرد ⇒ هر پیوست وبِ DM با «مسیر نامعتبر» رد می‌شد و فایلِ
                    // تازه‌آپلودشده بلافاصله یتیم پاک می‌شد. فرم کامل 'uploads/...'
                    // هم (سازگاری) پذیرفته می‌شود؛ پوشه‌های غیر-uploadsِ storage دیگر
                    // اساساً قابل ارجاع نیستند.
                    $normalizedAttachmentPath = ltrim(str_replace('\\', '/', $attachmentPath), '/');
                    $uploadsRelative = str_starts_with($normalizedAttachmentPath, 'uploads/')
                        ? $normalizedAttachmentPath
                        : 'uploads/' . $normalizedAttachmentPath;
                    $storageBase = realpath(storage_path(''));
                    $filePath = storage_path($uploadsRelative);
                    $realFilePath = realpath($filePath);
                    if ($storageBase === false
                        || $realFilePath === false
                        || !str_starts_with($realFilePath, rtrim($storageBase, '/\\') . DIRECTORY_SEPARATOR)) {
                        $this->logger->warning('attachment_path_containment_violation', [
                            'sender_id' => $senderId,
                        ]);
                        return ['error' => 'مسیر فایل پیوست نامعتبر است'];
                    }
                    if (!file_exists($filePath)) {
                        $this->logger->error('attachment_file_missing', ['path' => $attachment['path']]);
                        return ['error' => 'فایل پیوست در سرور یافت نشد'];
                    }

                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    if ($finfo === false) {
                        return ['error' => 'نوع فایل پیوست نامعتبر است'];
                    }
                    $mimeType = finfo_file($finfo, $filePath);
                    finfo_close($finfo);

                    // اصلاح کلیدی معماری کلاینت موبایل (Mobile DM Attachment Media Shield):
                    // اعتبارسنجی و تایید فرمت‌های بومی دوربین‌های موبایل (HEIC/HEIF) و WebP جهت جلوگیری از شکست ارسال تصاویر زنده در محیط گفتگوها
                    // 🛡️ FIX-S30-33 (R78): فهرست MIME با whitelist واقعی آپلود (jpg/png/pdf)
                    // هم‌تراز شد — قبلاً webp/gif/heic هم پذیرفته می‌شد ولی آپلودکنندهٔ
                    // وب فقط jpg/png/pdf می‌سازد (تنها تولیدکنندهٔ پیوست DM).
                    if (!in_array($mimeType, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                        return ['error' => 'نوع فایل پیوست نامعتبر است'];
                    }

                    // 🛡️ FIX-N3 (R77): مالکیت پیوست — فایل باید توسط خودِ فرستنده
                    // آپلود شده باشد (file_logs از UploadService با folder+filename).
                    // قبلاً هر مسیر containment-دار مجاز بود؛ ارجاع به پیوستِ
                    // تیکت/باگ/DMِ کاربر دیگر ممکن بود. ردیفِ بدون user_id
                    // (CLI/legacy) رد نمی‌شود — مالک نامعلوم ≠ مالک متفاوت.
                    // folder واقعی UploadService (مثل 'messages') — با یا بدون سگمنت uploads/
                    $attachFolder = explode('/', $normalizedAttachmentPath, 2)[0] ?? '';
                    if ($attachFolder === 'uploads') {
                        $attachFolder = explode('/', $normalizedAttachmentPath, 3)[1] ?? '';
                    }
                    $attachFilename = basename($realFilePath);
                    try {
                        $ownerRow = $this->db->fetch(
                            "SELECT user_id FROM file_logs WHERE folder = ? AND filename = ? ORDER BY id DESC LIMIT 1",
                            [$attachFolder, $attachFilename]
                        );
                    } catch (\Throwable $ownershipError) {
                        $ownerRow = null;
                    }
                    if ($ownerRow !== null
                        && $ownerRow->user_id !== null
                        && (int)$ownerRow->user_id !== $senderId) {
                        $this->logger->warning('dm_attachment_owner_mismatch', [
                            'sender_id' => $senderId,
                            'owner_id'  => (int)$ownerRow->user_id,
                            'folder'   => $attachFolder,
                        ]);
                        return ['error' => 'پیوست انتخابی متعلق به حساب شما نیست.'];
                    }
                }
            }

            $this->db->beginTransaction();

            // FIX-T30R2 (یکسان‌سازی FIX-CH33): قرارداد واحد «خام در ذخیره + e() در
            // خروجی» — هم‌الگوی تیکت/گزارش باگ/تماس (R1). متن خام ذخیره و رمز
            // می‌شود؛ ویوی وب e() می‌زند، JS با textContent می‌نویسد و JSON API
            // خام برمی‌گرداند (کلاینت خودش escape می‌کند). قرارداد قبلی
            // FIX-R36-W3 (F-A12-10) «escape در ذخیره» بود که تنها زیرسیستمِ
            // ناهمگونِ مانده بود.
            $messageId = $this->directMessageModel->createMessage(
                $senderId,
                $recipientId,
                $isEncrypted ? $this->encryptMessage($message) : $message,
                (bool)$isEncrypted
            );

            if (!$messageId) {
                throw new \Core\Exceptions\ApplicationException('خطا در ایجاد پیام مستقیم');
            }

            if (!empty($attachments)) {
                $this->directMessageModel->addAttachments($messageId, $attachments);
            }

            $user1 = min($senderId, $recipientId);
            $user2 = max($senderId, $recipientId);
            $this->db->query(
                "SELECT user1_id, user2_id FROM user_conversations WHERE user1_id = ? AND user2_id = ? FOR UPDATE",
                [$user1, $user2]
            );

            $this->directMessageModel->updateConversation($senderId, $recipientId, $messageId);

            $this->db->commit();

            try {
                $this->redis->incr(self::UNREAD_PREFIX . $recipientId . ':' . $senderId);
            } catch (\Exception $redisEx) {
                $this->logger->warning('message.sent.redis_failed', [
                    'message_id' => $messageId,
                    'error_type' => get_class($redisEx)
                ]);
                // 🔧 FIX 8-c (M — unread drift): اگر incr شکست بخورد، شمارنده از پیام
                // عقب می‌ماند درحالی‌که پیام نخوانده در DB ثبت شده (drift همیشگی).
                // شمارندهٔ آن گفتگو از منبع حقیقت (DB) بازمحاسبه و دقیق ست می‌شود.
                $this->recountUnreadFromSource($recipientId, $senderId, 'send_incr_failed');
            }

            $this->logger->info('message.sent', [
                'message_id' => $messageId,
                'sender_id' => $senderId,
                'recipient_id' => $recipientId
            ]);

            // 🛡️ FIX-N14 (R78): اعلان in-app برای گیرنده — هم‌قرارداد با پاسخ تیکت/
            // کامنت باگ (notification.requested)؛ غیرمسدودکننده (شکست فقط warning).
            // متن اعلان محتوای پیام را افشا نمی‌کند (قوانین حریم خصوصی DM).
            // 🛡️ FIX-R79-N14C (سقف تجمیعی): الگوی طبیعی گفتگو چند-پیامی است و
            // «هر پیام = یک اعلان» یعنی بمباران مرکز اعلان‌ها. حداکثر یک اعلان
            // به‌ازای جفت (فرستنده، گیرنده) در پنجرهٔ ۱۰دقیقه‌ای ثبت می‌شود؛
            // badge گفتگو خودش خبر باقی پیام‌ها را می‌دهد. خواندن گفتگو
            // (markAsRead) پنجره را ریست می‌کند تا پیامِ پس از خواندن، اعلان بگیرد.
            if ($this->claimNotifyWindow($recipientId, $senderId)) {
                try {
                    $this->outbox?->record('notification', $recipientId, 'notification.requested', [
                        'user_id'    => $recipientId,
                        'type'       => 'dm_received',
                        'title'      => 'پیام جدید دارید 📩',
                        'message'    => 'یک پیام جدید دریافت کردید.',
                        'data'       => ['message_id' => $messageId, 'sender_id' => $senderId],
                        'action_url' => '/messages/' . $senderId,
                    ]);
                } catch (\Throwable $notifyError) {
                    $this->logger->warning('dm.receive_notify_failed', [
                        'message_id' => $messageId,
                        'error'      => $notifyError->getMessage(),
                    ]);
                    // شکست ثبتِ اعلان نباید پنجره را بسوزاند — آزادسازی best-effort
                    // تا پیام بعدیِ همان گفتگو فرصت اعلان داشته باشد.
                    $this->clearNotifyWindow($recipientId, $senderId);
                }
            } else {
                $this->logger->info('dm.notify_throttled', [
                    'message_id'  => $messageId,
                    'recipient_id' => $recipientId,
                    'sender_id'   => $senderId,
                ]);
            }

            return [
                'success' => true,
                'message_id' => $messageId,
                'created_at' => date('Y-m-d H:i:s')
            ];

        } catch (\Exception $e) {
            $this->db->rollback();
            $this->logger->error('message.send.failed', ['error_type' => get_class($e)]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $senderId, ['operation' => 'dm.sendMessage']);
            return ['error' => 'خطا در ارسال پیام'];
        }
    }

    public function deleteMessage(int $messageId, int $userId): bool
    {
        try {
            $message = $this->directMessageModel->findMessageById($messageId);
            if (!$message || (int)$message->sender_id !== $userId) {
                return false;
            }

            // 🛡️ FIX-T30-N7: حذف مکررِ همان پیام → softDelete دوباره true می‌داد و هر
            // بار یک DECR دیگر → شمارندهٔ unread منفی/کاذب. حذفِ قبلاً-شده = idempotent
            // بدون کاهش دوباره.
            if (!empty($message->deleted_at)) {
                return true;
            }

            $deleted = $this->directMessageModel->softDeleteMessage($messageId, $userId);
            if ($deleted) {
                // 🛡️ FIX-S30-38 (R78) + FIX-T30-N7: اگر پیام هنوز خوانده‌نشده بود،
                // شمارندهٔ unread گیرنده از «منبع حقیقت» (DB) بازمحاسبه می‌شود —
                // DECR خام در حذف/رقابت همزمان منفی می‌شد (هم‌الگوی recount FIX-8c).
                if (empty($message->read_at) && (int)$message->recipient_id !== $userId) {
                    $this->recountUnreadFromSource((int)$message->recipient_id, (int)$message->sender_id, 'message_deleted');
                }
                try {
                    $this->outbox?->record('direct_message', $messageId, 'direct_message.deleted', [
                        'message_id' => $messageId,
                        'deleted_by' => $userId,
                    ]);
                } catch (\Throwable $outboxError) {
                    $this->logger->warning('message.delete.projection_event_failed', [
                        'message_id' => $messageId,
                        'error' => $outboxError->getMessage(),
                    ]);
                }
                $this->logger->info('message.deleted', ['message_id' => $messageId, 'user_id' => $userId]);
            }
            return $deleted;
        } catch (\Exception $e) {
            $this->logger->error('message.delete.failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, ['operation' => 'dm.deleteMessage', 'message_id' => $messageId]);
            return false;
        }
    }

    public function addReaction(int $messageId, int $userId, string $emoji): bool
    {
        try {
            $message = $this->directMessageModel->findMessageById($messageId);
            if (!$message || ((int)$message->sender_id !== $userId && (int)$message->recipient_id !== $userId)) {
                return false;
            }

            $emoji = trim((string)$emoji);
            if ($emoji === '' || mb_strlen($emoji, 'UTF-8') > 8) {
                return false;
            }

            if (!preg_match('/^(?:[\x{1F300}-\x{1F6FF}\x{1F900}-\x{1F9FF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}\x{1F1E6}-\x{1F1FF}\x{FE0F}\x{200D}])+$/u', $emoji)) {
                return false;
            }

            return $this->directMessageModel->addReaction($messageId, $userId, $emoji);
        } catch (\Exception $e) {
            $this->logger->error('reaction.add.failed', ['error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, ['operation' => 'dm.addReaction', 'message_id' => $messageId]);
            return false;
        }
    }

    public function setTyping(int $userId, int $recipientId, bool $isTyping = true): void
    {
        $hasConversation = $this->directMessageModel->hasConversation($userId, $recipientId);
        if (!$hasConversation) {
            return;
        }

        // 🛡️ FIX-S30-24 (R77): نشانگر تایپ best-effort — قطعی Redis نباید
        // به‌روزرسانی تایپ (و مسیرهای فراخوان‌دهنده) را با خطا بکشد.
        $key = self::TYPING_PREFIX . $recipientId . ':' . $userId;
        try {
            if ($isTyping) {
                $this->redis->setex($key, self::TYPING_INDICATOR_TIMEOUT, '1');
            } else {
                $this->redis->del($key);
            }
        } catch (\Throwable $typingError) {
            $this->logger->warning('dm.typing_write_failed', ['error' => $typingError->getMessage()]);
        }
    }

    /**
     * علامت‌گذاری پیام‌های دریافتی یک گفتگو به عنوان خوانده‌شده (CQRS Command - Issue #3 Fix: Set both is_read=1 AND read_at=NOW())
     */
    public function markAsRead(int $userId, int $otherUserId): void
    {
        try {
            $this->db->beginTransaction();
            $this->db->prepare(
                "UPDATE direct_messages SET is_read = 1, read_at = NOW() WHERE recipient_id = ? AND sender_id = ? AND (is_read = 0 OR read_at IS NULL)"
            )->execute([$userId, $otherUserId]);

            $this->db->commit();

            // 🔧 FIX 8-c (M — destructive op after commit): حذف کلید Redis قبلاً «داخل
            // تراکنش و قبل از commit» بود؛ شکست commit یعنی کلید پاک شده ولی پیام‌ها
            // نخوانده می‌ماندند → drift همیشگی. اکنون عمل مخرب Redis فقط بعد از
            // commitِ موفق اجرا می‌شود و به‌جای del کورکورانه، مقدار از منبع حقیقت
            // بازمحاسبه و SET می‌شود (شمارنده و پیام‌ها هرگز واگرا نمی‌مانند؛
            // در ادامهٔ markAsRead مقدار آن گفتگو دقیقاً 0 است مگر پیام تازه‌ای بین
            // UPDATE و این نقطه رسیده باشد که خودش در شمارش دیده می‌شود).
            $this->recountUnreadFromSource($userId, $otherUserId, 'mark_as_read');

            // 🛡️ FIX-R79-N14C: خواندن گفتگو پنجرهٔ سقف اعلان همان گفتگو را ریست
            // می‌کند — گیرنده‌ای که گفتگو را خوانده، اعلانِ پیام بعدی را می‌گیرد
            // (سقف فقط برای انباشته‌شدن پیام‌های نخوانده است، نه سرکوب اعلان).
            $this->clearNotifyWindow($userId, $otherUserId);

            $this->logger->info('dm.marked_as_read', ['recipient_id' => $userId, 'sender_id' => $otherUserId]);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('dm.mark_as_read.failed', ['recipient_id' => $userId, 'sender_id' => $otherUserId, 'error' => $e->getMessage()]);
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, ['operation' => 'dm.markAsRead']);
        }
    }

    /**
     * 🔧 FIX 8-c (M — recount safety net): بازمحاسبهٔ idempotent شمارندهٔ unread یک
     * گفتگو از منبع حقیقت (direct_messages) و SET دقیق کلید Redis. هرگاه شکست
     * redis (incr در ارسال) یا commit سبب واگرایی شود، اولین markAsRead موفق
     * شمارنده را با DB سازگار می‌کند.
     */
    private function recountUnreadFromSource(int $userId, int $otherUserId, string $trigger): void
    {
        try {
            $unreadKey = self::UNREAD_PREFIX . $userId . ':' . $otherUserId;
            $unreadOnly = $this->directMessageModel->countUnread($userId, $otherUserId);
            if ($unreadOnly <= 0) {
                $this->redis->del($unreadKey);
                return;
            }
            $this->redis->set($unreadKey, (string)max(0, $unreadOnly));
        } catch (\Throwable $recountEx) {
            $this->logger->warning('dm.unread_recount_failed', [
                'user_id' => $userId,
                'other_user_id' => $otherUserId,
                'trigger' => $trigger,
                'error' => $recountEx->getMessage(),
            ]);
        }
    }

    /**
     * 🛡️ FIX-R79-N14C (سقف تجمیعی اعلان DM): ادعای اتمیک پنجرهٔ اعلانِ جفت
     * (گیرنده، فرستنده) با EVAL «SETNX+EXPIRE» در یک رفت‌وبرگشت. اولین پیامِ
     * پنجره 1 می‌گیرد و اعلان ثبت می‌کند؛ پیام‌های بعدی در همان پنجره 0 می‌گیرند
     * (بدون اعلان جدید — badge گفتگو خودش خبر می‌دهد). TTL = NOTIFY_WINDOW_SECONDS.
     * نکتهٔ پیاده‌سازی: فرم آرایه‌ای set() با گزینهٔ nx در phpredis 6.3 NX را
     * نادیده می‌گیرد و همیشه true برمی‌گرداند (اثبات‌شده با پروب) — به همین دلیل
     * ادعای اتمیک با EVAL انجام می‌شود (هم‌الگوی ریت‌لیمیت رمزشدهٔ همین سرویس).
     * fail-open: بدون Redis (یا خطای آن) اعلان عادی ثبت می‌شود — سقف اعلان
     * هرگز نباید اعلانِ اول را هم ببلعد؛ نویزِ موقت بهتر از سکوت همیشگی است.
     */
    private function claimNotifyWindow(int $recipientId, int $senderId): bool
    {
        try {
            if (!$this->redis->isAvailable()) {
                return true;
            }
            $lua = <<<'LUA'
if redis.call('SETNX', KEYS[1], '1') == 1 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
    return 1
end
return 0
LUA;
            $result = $this->redis->eval(
                $lua,
                [self::NOTIFY_PREFIX . $recipientId . ':' . $senderId, self::NOTIFY_WINDOW_SECONDS],
                1
            );
            if ($result === false) {
                // قرارداد Core\Redis::__call: false یعنی یا «پنجرهٔ فعال» است یا
                // ردیس همین میان قطع شده (eval ⇒ false در حالت unavailable).
                // یک تماس زنده تفکیک می‌کند: ردیس قطع ⇒ fail-open (اعلان عادی).
                return $this->redis->ping() === false;
            }
            return $result === 1;
        } catch (\Throwable $throttleEx) {
            $this->logger->warning('dm.notify_throttle_redis_failed', [
                'recipient_id' => $recipientId,
                'sender_id' => $senderId,
                'error' => $throttleEx->getMessage(),
            ]);
            return true;
        }
    }

    /**
     * 🛡️ FIX-R79-N14C: آزادسازی پنجرهٔ اعلان — هنگام خواندن گفتگو (ریست عمدی
     * سقف) یا شکست ثبت outbox (بازپرداخت پنجره). best-effort؛ خطای Redis فقط
     * warning است و مسیر فراخواننده را نمی‌شکند (پنجره با TTL خودش می‌میرد).
     */
    private function clearNotifyWindow(int $recipientId, int $senderId): void
    {
        try {
            $this->redis->del(self::NOTIFY_PREFIX . $recipientId . ':' . $senderId);
        } catch (\Throwable $clearEx) {
            $this->logger->warning('dm.notify_throttle_clear_failed', [
                'recipient_id' => $recipientId,
                'sender_id' => $senderId,
                'error' => $clearEx->getMessage(),
            ]);
        }
    }

    private function encryptMessage(string $message): string
    {
        // 🛡️ FIX-R78-SODIUM (R78): پیش‌چک اکستنشن — بدون sodium، فراخوانی
        // ثابت‌ها/توابع SODIUM_* خطای Fatal (نه Exception) می‌داد و از catch
        // سرویس عبور می‌کرد. حالا خطای دامنهٔ قابل‌گرفت با پیام روشن.
        if (!extension_loaded('sodium')) {
            $this->logger->critical('dm.encryption.sodium_missing', []);
            throw new \RuntimeException('اکستنشن رمزنگاری sodium روی سرور فعال نیست؛ پیام رمزشده ارسال نشد.');
        }

        $encryptionKey = $this->appSettings->get('dm_encryption_key');
        if (!$encryptionKey) {
            $this->logger->critical('dm.encryption.key.missing', ['error' => 'Settings key dm_encryption_key is missing']);
            throw new \RuntimeException('تنظیمات کلید رمزنگاری پیام‌ها یافت نشد.');
        }
        
        if (!is_string($encryptionKey)) {
            throw new \RuntimeException('کلید رمزنگاری پیام‌ها باید رشته باشد.');
        }
        $decodedKey = base64_decode($encryptionKey, true);
        if ($decodedKey === false || strlen($decodedKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('کلید رمزنگاری پیام‌ها نامعتبر است.');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $encrypted = sodium_crypto_secretbox($message, $nonce, $decodedKey);
        return base64_encode($nonce . $encrypted);
    }

    private function isBlocked(int $userId, int $blockedUserId): bool
    {
        return $this->directMessageModel->isBlocked($userId, $blockedUserId);
    }

    private function checkRateLimit(int $userId): bool
    {
        $key = 'rate_limit:messages:send:' . $userId;
        $count = $this->incrementRedisCounterWithExpire($key, 60);
        if ($count > 30) {
            $this->redis->decr($key);
            return false;
        }
        return true;
    }

    private function incrementRedisCounterWithExpire(string $key, int $ttl): int
    {
        try {
            $script = <<<'LUA'
local count = redis.call('INCR', KEYS[1])
if count == 1 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
end
return count
LUA;
            $result = $this->redis->eval($script, [$key, $ttl], 1);
            return is_int($result) ? $result : int_value($result);
        } catch (\Throwable $e) {
            $this->logger->warning('direct_message.redis.counter.failed', [
                'key' => $key,
                'ttl' => $ttl,
                'error' => $e->getMessage()
            ]);
            return 1;
        }
    }

    private function containsForbiddenContent(string $message): bool
    {
        $normalized = $this->normalizeUnicode($message);
        $normalizedEng = $this->convertToEnglishDigits($normalized);
        
        $cleanedRaw = preg_replace('/[\s\-\._]+/', '', $normalized);
        $cleaned = is_string($cleanedRaw) ? $cleanedRaw : '';
        $cleanedEng = $this->convertToEnglishDigits($cleaned);
        
        $patternsWithBoundaries = [
            // 🛡️ FIX-T30-08 (پیشگیرانه): (?:0)?9[0-9]{9} مستقل از رفتار JIT/نسخهٔ PCRE
            '/\b(?:0)?9[0-9]{9}\b/u',
            '/@[a-zA-Z0-9_]{3,}/u',
            // 🛡️ FIX-T30-07: «gap» حذف شد — پیام‌رسان ایرانیِ Gap با واژهٔ عادی انگلیسی
            // هم‌نام است و «the gap between prices» بلاک می‌شد (گزارش T30-07).
            '/\b(telegram|whatsapp|instagram|viber|rubika|eitaa|soroush|bale)\b/iu',
            '/(https?|hxxp|h\[tt\]p):\/\//iu',
            // 🛡️ FIX-T30-07 (تکمیل، بازبینی نهایی): دامنهٔ تک-برچسبی فقط با TLDهای
            // اصلی و برچسبِ ≥۳ نویسه‌ایِ آغازشده با حرف — نمونه‌های مثبت‌کاذب گزارش
            // (item.io / mr.net / «نسخه 2.me») دیگر گرفته نمی‌شوند: io/me/co تنها در
            // دامنهٔ چندبرچسبی (زیردامنه‌دار) چک می‌شوند و برچسب ۱-۲ نویسه‌ای (mr) یا
            // آغازشده با رقم (2) رد می‌شود. دامنه‌های واقعی تک-برچسبی (mysite.ir /
            // chortke.com) همچنان بلاک‌اند.
            '/\b[a-z\-][a-z0-9\-]{2,}\.(com|ir|org|net)\b/iu',
            '/\b[a-z0-9\-]+\.[a-z0-9\-]+\.(com|ir|org|net|co|me|io)\b/iu',
            '/\b[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}\b/iu',
        ];
        
        foreach ($patternsWithBoundaries as $pattern) {
            if (preg_match($pattern, $normalizedEng)) return true;
        }
        
        // 🛡️ FIX-S30-22 (R78): پایان سه منبع مثبت‌کاذب —
        // ① شمارهٔ موبایل: مرز رقمی (?<!\d)...(?!\d) — قبلاً «0?9\d{9}» داخل هر
        //    رشتهٔ عددی بلند (شناسهٔ سفارش/تراکنش) هم match می‌شد.
        // ② «gap» از فهرست بدون‌مرز حذف شد (کلمهٔ عادی انگلیسی؛ فرم پیام‌رسان
        //    آن است که با مرز واژه در patternsWithBoundaries چک می‌شود).
        $patternsWithoutBoundaries = [
            // 🛡️ FIX-T30-08 (پیشگیرانه): الگوی مستقل از PCRE
            '/(?<!\d)(?:0)?9[0-9]{9}(?!\d)/u',
            '/@[a-zA-Z0-9_]{3,}/u',
            '/(telegram|whatsapp|instagram|viber|rubika|eitaa|soroush|bale)/iu',
            // 🛡️ FIX-T30-07: «http» تنها همراه «://» بلاک شود — قبلاً جملهٔ عادی
            // «صفحه با خطای http 500 باز نشد» هم بلاک می‌شد.
            '/(https?|hxxp|h\[tt\]p):\/\//iu',
            // 🛡️ FIX-T30-07 (تکمیل): الگوهای دامنه/ایمیلِ قبلی این فهرست کد مرده
            // بودند — $cleaned نقطه‌ها را حذف می‌کند و هیچ الگوی نقطه‌محور رویش
            // هرگز match نمی‌شد؛ حذف شدند (کوئری دامنه فقط در فهرست مرزدار بالا).
        ];
        
        foreach ($patternsWithoutBoundaries as $pattern) {
            if (preg_match($pattern, $cleanedEng)) return true;
        }
        
        // 🛡️ FIX-S30-22 (R78) ③: واژه‌های ممنوع انگلیسی با مرز واژه — قبلاً
        // stripos زیررشته می‌گرفت: «better/alphabet/diabetes» به‌خاطر «bet»
        // بلاک می‌شد. واژه‌های فارسی بدون \b (PCRE مرز ASCII دارد) همان substring.
        // 🛡️ FIX-T30-07: «bet» حذف شد — واژهٔ عادی انگلیسی («I bet you are right»)
        if (preg_match('/\b(viagra|casino|porn)\b/iu', $normalizedEng)) {
            return true;
        }
        foreach (['قمار', 'شرط‌بندی', 'کازینو'] as $persianWord) {
            if (stripos($normalized, $persianWord) !== false) return true;
            // فرم بدون نیم‌فاصله — normalizeUnicode ممکن است ZWNJ (U+200C) را حذف
            // کند؛ الگو هم بدون آن بررسی می‌شود («شرط‌بندی» = «شرطبندی»).
            if (stripos(str_replace("\u{200C}", '', $normalized), str_replace("\u{200C}", '', $persianWord)) !== false) return true;
        }
        return false;
    }

    private function normalizeUnicode(string $text): string
    {
        if (class_exists('\Normalizer')) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KD) ?: $text;
        }
        $text = (string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text);
        $text = (string) str_replace(['＠', '．'], ['@', '.'], $text);
        return $text;
    }

    private function convertToEnglishDigits(string $text): string
    {
        $persian = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $arabic = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $english = ['0','1','2','3','4','5','6','7','8','9'];
        return str_replace($arabic, $english, str_replace($persian, $english, $text));
    }

    /**
     * @param array<string, mixed> $errors
     */
    private function formatValidationErrors(array $errors): string
    {
        $messages = [];
        foreach ((array)$errors as $field => $fieldErrors) {
            foreach ((array)$fieldErrors as $err) {
                $messages[] = $err;
            }
        }
        return implode(' | ', $messages);
    }

    // ─── 🛡️ FIX-S30-09 (R75): مسدودسازی کاربر — تاکنون هیچ مسیر نوشتنی روی
    // user_blocks نبود ⇒ isBlocked همیشه false و صفحهٔ «کاربران مسدود» ادمین
    // همیشه خالی بود. اجبارِ مسدودسازی از قبل در sendMessage (هر دو جهت) موجود است.

    /** @return array<string, mixed> */
    public function blockUser(int $blockerId, int $blockedId): array
    {
        if ($blockerId === $blockedId) {
            return ['success' => false, 'message' => 'نمی‌توانید خودتان را مسدود کنید.'];
        }
        try {
            // شمای زندهٔ user_blocks فقط blocker_id/blocked_id دارد (PK مشترک —
            // بدون created_at/id؛ مایگریشن 0040 بر 0002 غالب افتاده است).
            $this->db->query(
                'INSERT IGNORE INTO user_blocks (blocker_id, blocked_id) VALUES (?, ?)',
                [$blockerId, $blockedId]
            );
            $this->logger->info('user.blocked', ['blocker_id' => $blockerId, 'blocked_id' => $blockedId]);
            return ['success' => true, 'message' => 'کاربر برای شما مسدود شد.'];
        } catch (\Throwable $e) {
            $this->logger->error('user.block_failed', ['blocker_id' => $blockerId, 'blocked_id' => $blockedId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در مسدودسازی کاربر.'];
        }
    }

    /** @return array<string, mixed> */
    public function unblockUser(int $blockerId, int $blockedId): array
    {
        try {
            $this->db->query(
                'DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?',
                [$blockerId, $blockedId]
            );
            $this->logger->info('user.unblocked', ['blocker_id' => $blockerId, 'blocked_id' => $blockedId]);
            return ['success' => true, 'message' => 'مسدودسازی کاربر برداشته شد.'];
        } catch (\Throwable $e) {
            $this->logger->error('user.unblock_failed', ['blocker_id' => $blockerId, 'blocked_id' => $blockedId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در رفع مسدودی.'];
        }
    }

    /** آیا $blockerId کاربرِ $blockedId را مسدود کرده است؟ (معنای مدل: blocker=اولی) */
    public function isBlockedBy(int $blockerId, int $blockedId): bool
    {
        // قرارداد مدل: isBlocked(blockedPerson, blocker)
        return $this->directMessageModel->isBlocked($blockedId, $blockerId);
    }
}
