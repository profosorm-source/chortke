<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Core\Database;
use Core\EventDispatcher;
use Core\RateLimiter;
use Core\TransactionWrapper;
use App\Contracts\ValidatorFactoryInterface;
use App\Contracts\LoggerInterface;
use App\Services\Shared\IdempotencyService;

class TicketCommandService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }


    private Ticket $ticketModel;
    private TicketMessage $messageModel;
    private EventDispatcher $events;
    private RateLimiter $rateLimiter;
    private IdempotencyService $idempotencyService;
    private ValidatorFactoryInterface $validatorFactory;
    private Database $db;
    private LoggerInterface $logger;

    private ?\App\Contracts\OutboxServiceInterface $outbox = null;
    public function __construct(
        ValidatorFactoryInterface $validatorFactory,
        EventDispatcher $eventDispatcher,
        Database $db,
        LoggerInterface $logger,
        Ticket $ticketModel,
        TicketMessage $messageModel,
        RateLimiter $rateLimiter,
        IdempotencyService $idempotencyService,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        $this->validatorFactory = $validatorFactory;
        $this->events = $eventDispatcher;
        $this->db = $db;
        $this->logger = $logger;
        $this->ticketModel = $ticketModel;
        $this->messageModel = $messageModel;
        $this->rateLimiter = $rateLimiter;
        $this->idempotencyService = $idempotencyService;
        $this->outbox = $outbox;
    }

    /** @param array<string, mixed> $data */
    public function guardCanCreateTicket(int $userId, array $data): void
    {
        if ($userId <= 0) {
            throw new \App\Exceptions\BusinessException('شناسه کاربر نامعتبر است');
        }

        $mergedData = array_merge([
            'category' => 'technical',
            'priority' => 'normal',
            // 🛡️ FIX-S30-20 (R78): پیش‌فرض تصادم‌ناپذیر — time() در ثانیهٔ یکسان
            // کلید تکراری و «Idempotency Collision» می‌ساخت. فرم وب اکنون کلید
            // یونیک می‌فرستد؛ این مسیر فقط fallback فراخوان‌های بدون کلید است.
            'idempotency_key' => 'ticket_init_' . $userId . '_' . bin2hex(random_bytes(8)),
        ], $data);

        $rules = [
            'subject'        => 'required|string|min:5|max:200',
            'message'        => 'required|string|min:20|max:5000',
            'category'       => 'required|in:technical,billing,account,other',
            'priority'       => 'required|in:low,normal,high,urgent',
            'idempotency_key' => 'required|string|min:10|max:128',
        ];

        try {
            $this->validate($mergedData, $rules, [], true);
        } catch (\Core\Exceptions\ValidationException $e) {
            throw new \App\Exceptions\BusinessException($this->formatValidationErrors($e->getErrors()));
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(int $userId, array $data): array
    {
        try {
            $this->guardCanCreateTicket($userId, $data);
        } catch (\App\Exceptions\BusinessException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
        
        // 🛡️ FIX-S30-18 (R77): دسته باید «موجود و فعال» باشد — قبلاً هر id مثبتی
        // می‌گذشت و id نامعتبر بی‌صدا به تیکتِ دستهٔ ۱ (فنی) می‌رفت؛ حالا خطای صریح.
        // (🛡️ FIX-T30-35: ریت‌لیمیت به «بعد از» اعتبارسنجی‌های ارزان منتقل شد —
        //  درخواست نامعتبر سهمیهٔ ۳/ساعت کاربر را نمی‌سوزاند.)
        $categoryId = isset($data['category_id']) ? int_value($data['category_id']) : 0;
        $categoryRow = $categoryId > 0
            ? $this->db->fetch("SELECT id FROM ticket_categories WHERE id = ? AND is_active = 1", [$categoryId])
            : null;
        if ($categoryRow === null) {
            return [
                'success' => false,
                'message' => 'دسته‌بندی انتخابی معتبر نیست.'
            ];
        }

        // 🛡️ FIX-T30-09: subject خام ذخیره می‌شود — مرز کانونی escape خروجی ویو است
        // (هر دو view با e() می‌نویسند؛ هم‌الگوی FIX-CH33 مسیر reply). strip_tags/escape
        // در ذخیره + e() در ویو = دوبار-escape. گارد طول روی متن خام می‌ماند.
        $subject = trim(str_value($data['subject']));
        if (mb_strlen($subject) > 255) {
            return [
                'success' => false,
                'message' => 'موضوع تیکت بیش از حد طولانی است (کاراکترهای خاص فضای بیشتری می‌گیرند).'
            ];
        }

        // FIX-8a: واحد پارامتر سوم RateLimiter::attempt «دقیقه» است — 3600 قبلاً ۶۰ ساعت بلاک می‌کرد؛
        // قصد: ۳ تیکت در ساعت (پنجرهٔ واقعی = ۶۰ دقیقه). الگوی H-10.
        // (🛡️ FIX-T30-35: بعد از اعتبارسنجی‌ها — سهمیه فقط برای درخواست‌های معتبر مصرف شود.)
        // (🛡️ FIX-T30R2-V1/N4: بازپخش idempotent پیش از سهمیه — دبل‌سابمیت/ریتریِ همان کلید،
        //  نتیجهٔ کش‌شده را بدون سوزاندن سهمیهٔ ۳/ساعت می‌گیرد؛ الگوی peek WalletService.
        //  ترتیب نهایی: اعتبارسنجی ← peek ← سهمیه.)
        $explicitIdemKey = str_value($data['idempotency_key'] ?? '');
        if ($explicitIdemKey !== '') {
            $replay = $this->idempotencyService->replayIfCompletedTransaction('ticket.create', $userId, $explicitIdemKey, $data);
            if (is_array($replay) && empty($replay['__idempotency_payload_mismatch'])) {
                return $replay;
            }
        }
        if (!$this->rateLimiter->attempt("ticket_creation:{$userId}", 3, 60)) {
            $this->logger->warning('ticket.rate_limit_exceeded', ['user_id' => $userId]);
            return [
                'success' => false,
                'message' => 'شما اخیراً تیکت‌های زیادی ایجاد کرده‌اید. لطفاً کمی صبر کرده و مجدداً امتحان کنید.'
            ];
        }

        // 🛡️ FIX-S30-19 (R77): اولویت تیکت سرور-محور — ورودی کاربر فقط low/normal
        // پذیرفته می‌شود؛ high/urgent از سمت کاربر بی‌اثر است (تورم اولویت و
        // دستکاری triage/SLA بسته شد). high فقط از تشخیص خودکار/بوست می‌آید و
        // urgent فقط ادمین (updatePriority) تعیین می‌کند.
        $priority = $data['priority'] ?? 'normal';
        if (!in_array($priority, ['low', 'normal'], true)) {
            $priority = 'normal';
        }
        if ($priority === 'normal') {
            $priority = $this->detectPriority($subject . ' ' . $data['message'], $categoryId);
        }

        // FIX-X117: مصرف بوست پشتیبانی — تیکت کاربرِ بوست‌دار در پنجرهٔ فعال، خودکار high می‌شود
        // (وعدهٔ پاپ‌آپ: «بررسی سریع‌تر» اکنون حقیقت دارد). urgent (بالاتر) دست‌نخورده می‌ماند.
        // FIX-X125: هنگام مصرف بوست، «وعدهٔ SLA» (ticket_vip_sla_minutes) در metadata ثبت
        // می‌شود تا بعداً در برابر «اولین پاسخ ادمین» سنجیده شود (شفافیت: قول ↔ عملکرد).
        $boostApplied = false;
        $ticketMetadata = null;
        if ($priority !== 'urgent' && boost_active('ticket', $userId)) {
            $priority = 'high';
            $boostApplied = true;
            $this->logger->info('ticket.boost_priority_applied', ['user_id' => $userId]);
        }
        if ($boostApplied) {
            $slaPromised    = max(1, int_value(setting('ticket_vip_sla_minutes', 30)));
            $ticketMetadata = json_encode([
                'boost' => [
                    'promised_minutes' => $slaPromised,
                    'accepted_at'      => date('Y-m-d H:i:s'),
                ],
            ], JSON_UNESCAPED_UNICODE);
        }

        // 🛡️ FIX-S30-20 (R78): تصادم‌ناپذیر — هم‌راستا با گارد بالا (time() در
        // ثانیهٔ یکسان کلید تکراری می‌ساخت).
        $idempotencyKey = $data['idempotency_key'] ?? 'ticket_init_' . $userId . '_' . bin2hex(random_bytes(8));

        return $this->idempotencyService->executeWithTransaction(
            'ticket.create',
            $userId,
            $data,
            function() use ($userId, $categoryId, $subject, $priority, $data, $ticketMetadata) {
                $ticketId = $this->ticketModel->create([
                    'user_id'     => $userId,
                    'category_id' => $categoryId,
                    'subject'     => $subject,
                    'priority'    => $priority,
                    'status'      => 'open',
                    'metadata'    => $ticketMetadata, // FIX-X125: وعدهٔ SLA بوست
                    'created_at'  => date('Y-m-d H:i:s'),
                ]);

                if (!$ticketId) {
                    throw new \RuntimeException('خطا در ثبت تیکت جدید.');
                }

                $msgData = [
                    'ticket_id' => $ticketId,
                    'user_id'   => $userId,
                    // 🛡️ FIX-T30-09 (T30-03 خانواده): متن خام — دقیقاً هم‌قرارداد مسیر reply
                    // (FIX-CH33): ویوهای user/admin هر دو با nl2br(e()) چاپ می‌کنند.
                    'message'   => str_value($data['message']),
                    'is_admin'  => 0,
                    'created_at'=> date('Y-m-d H:i:s'),
                ];

                // 🛡️ FIX-S15-10 (باگ کارکردی + سخت‌سازی از ممیزی S15): TicketController::store
                // پیوست‌ها را آپلود و در $data['attachments'] (name+path پاک‌سازی‌شده)
                // می‌گذارد، اما اینجا کلید attachments در msgData نمی‌آمد ⇒ پیوستِ
                // «پیام اول» روی دیسک یتیم می‌ماند و هرگز سرو نمی‌شد. عبور از
                // sanitizeAttachments مرکزی — چون فراخوان دیگری (Api\UserController::
                // ticketsStore/ticketsReply) بدنهٔ خام را عبور می‌دهد، ساختار و
                // مالکیتِ مسیر باید در سرویس (تک‌منبع-حقیقت) قید شود.
                $cleanAttachments = $this->sanitizeAttachments($data['attachments'] ?? [], $userId);
                if ($cleanAttachments !== []) {
                    $msgData['attachments'] = $cleanAttachments;
                }

                if (!$this->messageModel->create($msgData)) {
                    throw new \RuntimeException('خطا در ثبت پیام تیکت.');
                }

                $this->logger->info('ticket.created', [
                    'ticket_id' => $ticketId,
                    'user_id'   => $userId,
                    'priority'  => $priority
                ]);

                $this->events->dispatch('ticket.created', ['ticket_id' => $ticketId, 'user_id' => $userId]);

                return [
                    'success' => true,
                    'message' => 'تیکت شما با موفقیت ثبت شد.',
                    'ticket_id' => $ticketId
                ];
            },
            $idempotencyKey === null ? null : str_value($idempotencyKey)
        );
    }

    /**
     * @param list<array<string, mixed>> $attachments
     * @return array<string, mixed>
     */
    /**
     * @param list<array<string, mixed>> $attachments
     * @param string|null $idempotencyKey 🛡️ FIX-T30-04: کلید صریح فرم (هم‌الگوی create) —
     *        قبلاً کلید از payload {ticket_id,message} ساخته می‌شد و متنِ تکراریِ
     *        («سلام»/«ممنون») در هر پنجرهٔ ۹۰روزه replay می‌شد: پیام دوم گم می‌شد ولی
     *        «موفق» اعلام می‌شد. بدون کلید → کلید تصادفی (رفتار پیش‌فرض امن).
     */
    public function reply(int $ticketId, int $userId, string $message, bool $isAdmin = false, array $attachments = [], ?string $idempotencyKey = null): array
    {
        // 🛡️ FIX-T30R2-V1 (N4): بازپخش idempotent پیش از هر سهمیه (هم‌الگوی create) —
        // دبل‌سابمیت با همان کلید، پاسخ کش‌شده را بدون سوزاندن سهمیهٔ ۵/ساعت می‌گیرد.
        // payload mismatch ⇒ ادامهٔ جریان عادی تا collision-check مرکزی همان 409 را بدهد.
        if ($idempotencyKey !== null && str_value($idempotencyKey) !== '') {
            $replay = $this->idempotencyService->replayIfCompletedTransaction(
                'ticket.reply',
                $userId,
                str_value($idempotencyKey),
                ['ticket_id' => $ticketId, 'message' => $message]
            );
            if (is_array($replay) && empty($replay['__idempotency_payload_mismatch'])) {
                return $replay;
            }
        }

        if (!$isAdmin) {
            // 🛡️ FIX-T30-35: چک طول (ارزان) قبل از مصرف سهمیه — پیام نامعتبر سهمیهٔ ۵/ساعت را نمی‌سوزاند
            if (trim($message) === '' || mb_strlen($message) > 5000) {
                return [
                    'success' => false,
                    'message' => 'متن پاسخ نباید بیشتر از ۵۰۰۰ کاراکتر باشد.'
                ];
            }
            // FIX-8a: واحد decay «دقیقه» است — 3600 قبلاً ۶۰ ساعت بلاک می‌کرد؛
            // پیام خطا «حد مجاز ساعتی» است ⇒ پنجرهٔ واقعی = ۶۰ دقیقه.
            if (!$this->rateLimiter->attempt("ticket_reply:{$userId}", 5, 60)) {
                $this->logger->warning('ticket.reply.rate_limit_exceeded', ['user_id' => $userId, 'ticket_id' => $ticketId]);
                return [
                    'success' => false,
                    'message' => 'تعداد پیام‌های ارسالی شما بیش از حد مجاز ساعتی است. لطفا کمی صبر کنید.'
                ];
            }
        }

        try {
            // 🛡️ FIX-T30-04: کلید صریح (فرم/کلاینت) با fallback تصادفی — هم‌قرارداد create.
            $explicitKey = ($idempotencyKey !== null && $idempotencyKey !== '')
                ? str_value($idempotencyKey)
                : 'ticket_reply_' . $userId . '_' . bin2hex(random_bytes(8));
            return $this->idempotencyService->executeWithTransaction(
                'ticket.reply',
                $userId,
                ['ticket_id' => $ticketId, 'message' => $message],
                function() use ($ticketId, $userId, $message, $isAdmin, $attachments) {
                $ticket = $this->toObject($this->db->fetch("SELECT * FROM tickets WHERE id = ? FOR UPDATE", [$ticketId]));
                
                if (!$ticket) {
                    return ['success' => false, 'message' => 'تیکت یافت نشد.'];
                }
                
                if (!$isAdmin && (int)$ticket->user_id !== $userId) {
                    return ['success' => false, 'message' => 'دسترسی غیرمجاز.'];
                }
                
                if ($ticket->status === 'closed' && !$isAdmin) {
                    return ['success' => false, 'message' => 'تیکت بسته شده است.'];
                }

                $errors = $this->validate(['message' => $message], ['message' => 'required|string|max:5000'], [], false);
                if ($errors) {
                    return ['success' => false, 'message' => 'متن پاسخ نباید بیشتر از ۵۰۰۰ کاراکتر باشد.'];
                }

                $this->messageModel->create([
                    'ticket_id' => $ticketId,
                    'user_id' => $userId,
                    // 🛡️ FIX-CH33: متن خام ذخیره می‌شود — مرز کانونی escape، خروجی
                    // view است (هر دو view با e() می‌نویسند). قبلاً service هم
                    // htmlspecialchars می‌کرد و در ترکیب با e() دوبار-escape
                    // «&amp;lt;» می‌ساخت (مسیر admin قبلاً یک escape اضافه‌تر داشت).
                    'message' => $message,
                    'attachments' => $this->sanitizeAttachments($attachments, $userId),
                    'is_admin' => $isAdmin
                ]);
                
                $this->ticketModel->updateLastReply($ticketId, $isAdmin ? 'admin' : 'user');

                // FIX-X125: مهر «اولین پاسخ ادمین» — پایهٔ سنجش SLA وعده‌شدهٔ بوست
                if ($isAdmin) {
                    $this->stampFirstAdminResponse($ticketId, $ticket);
                }

                // 🛡️ FIX-DEAD-EVENT-TICKET-NOTIFY (P1 — pre-existing): رویداد
                // ticket.replied هیچ listener ای ندارد → کاربر از پاسخ تیم پشتیبانی
                // به تیکتش بی‌خبر می‌ماند. اصلاح با الگوی استاندارد
                // notification.requested (فقط برای پاسخ ادمین به مالک تیکت؛
                // رویداد بی‌اثر حذف شد).
                if ($isAdmin) {
                    try {
                        $this->outbox?->record('notification', (int)$ticket->user_id, 'notification.requested', [
                            'user_id'    => (int)$ticket->user_id,
                            'type'       => 'ticket_replied',
                            'title'      => 'پاسخ جدید به تیکت شما 💬',
                            'message'    => 'به تیکت «' . str_value($ticket->subject ?? '') . '» پاسخ جدیدی داده شد.',
                            'data'       => [
                                'ticket_id' => (int)$ticketId,
                            ],
                            'action_url' => '/tickets/show/' . (int)$ticketId,
                        ]);
                    } catch (\Throwable $e) {
                        $this->logger->warning('ticket.reply_notify_failed', [
                            'ticket_id' => $ticketId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return [
                    'success' => true,
                    'message' => 'پاسخ با موفقیت ثبت شد.'
                ];
            }, $explicitKey); // 🛡️ FIX-T30-04: null (کلید payload) → کلید صریح
            
        } catch (\Exception $e) {
            $this->logger->error('ticket.reply.failed', [
                'ticket_id' => $ticketId,
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            
            return [
                'success' => false,
                'message' => 'خطایی در ارسال پاسخ رخ داد. لطفاً دوباره تلاش کنید.'
            ];
        }
    }

    /**
     * FIX-X125: مهر «اولین پاسخ ادمین» در metadata تیکت — فقط بار اول.
     * بعداً برای سنجش SLA (وعدهٔ بوست ↔ عملکرد واقعی) استفاده می‌شود.
     * شکستِ مهر هرگز نباید ثبت پاسخ را بشکند (try/catch + لاگ).
     */
    private function stampFirstAdminResponse(int $ticketId, \stdClass $ticket): void
    {
        try {
            $meta = [];
            if (!empty($ticket->metadata)) {
                $decoded = json_decode((string) $ticket->metadata, true);
                if (is_array($decoded)) { $meta = $decoded; }
            }
            if (isset($meta['first_admin_response_at'])) {
                return; // فقط اولین پاسخ ادمین مهر می‌شود
            }
            $createdAt = str_value($ticket->created_at ?? '');
            $ts        = $createdAt !== '' ? strtotime($createdAt) : false;
            $minutes   = $ts !== false ? max(0, (int) round((time() - $ts) / 60)) : null;

            $meta['first_admin_response_at'] = date('Y-m-d H:i:s');
            if ($minutes !== null) {
                $meta['first_admin_response_minutes'] = $minutes;
            }
            $this->ticketModel->update($ticketId, ['metadata' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
            $this->logger->info('ticket.sla_first_response', ['ticket_id' => $ticketId, 'minutes' => $minutes]);
        } catch (\Throwable $e) {
            $this->logger->warning('ticket.sla_stamp_failed', [
                'ticket_id' => $ticketId,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /** @return array<string, mixed> */
    public function close(int $ticketId, int $userId, bool $isAdmin = false): array
    {
        $ticket = $this->ticketModel->findById($ticketId);
        if (!$ticket) {
            return ['success' => false, 'message' => 'تیکت یافت نشد.'];
        }
        if (!$isAdmin && (int)$ticket->user_id !== $userId) {
            return ['success' => false, 'message' => 'دسترسی غیرمجاز.'];
        }
        // 🛡️ FIX-T30-38 (تکمیل): بستنِ دوبارهٔ تیکتِ بسته دیگر «موفق + لاگ» نیست —
        // پاسخ idempotent صادقانه بدون UPDATE دوم و بدون ردیف activity تکراری.
        if (($ticket->status ?? '') === 'closed') {
            return ['success' => true, 'message' => 'تیکت از قبل بسته شده است.'];
        }
        if ($this->ticketModel->updateStatus($ticketId, 'closed')) {
            $this->logger->activity('ticket_closed', "تیکت #{$ticketId} بسته شد", $userId, []);
            return ['success' => true, 'message' => 'تیکت بسته شد.'];
        }
        return ['success' => false, 'message' => 'خطا در بستن تیکت.'];
    }

    public function detectPriority(string $text, int $categoryId = 0): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $urgentKeywords = ['فوری', 'اورژانس', 'بحرانی', 'خراب شد', 'کار نمیکند', 'هک', 'امنیتی', 'سرقت', 'پول', 'پرداخت نشد', 'کلاهبرداری', 'فیشینگ', 'واریز نشد'];
        $highKeywords = ['مهم', 'سریع', 'مشکل دارد', 'خطا', 'ارور', 'کار نمیکنه', 'خراب', 'باگ', 'bug', 'error', 'قطعی'];
        
        // 🛡️ FIX-S30-19 (R77): سقف تشخیص خودکار = high — کلیدواژه‌ها (حتی «پول»/«هک»)
        // دیگر urgent نمی‌سازند؛ urgent فقط با triage ادمین. id دسته‌های پرمخاطب
        // از config (tickets.auto_high_category_ids) — قبلاً [1,2,3,4] هاردکد بود.
        foreach ($urgentKeywords as $kw) {
            if (mb_strpos($text, $kw) !== false) return 'high';
        }
        foreach ($highKeywords as $kw) {
            if (mb_strpos($text, $kw) !== false) return 'high';
        }
        $autoHighIds = config('tickets.auto_high_category_ids', [1, 2, 3, 4]);
        if (is_array($autoHighIds) && in_array($categoryId, array_map('int_value', $autoHighIds), true)) return 'high';
        return 'normal';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $rules
     * @param array<string, mixed> $messages
     * @return array<string, mixed>
     */
    private function validate(array $data, array $rules, array $messages = [], bool $throw = false): array
    {
        $validator = $this->validatorFactory->make($data, $rules, $messages, $this->db);
        if ($throw) {
            return $validator->validateOrFail();
        }
        $result = $validator->result();
        return $result['valid'] ? [] : $result['errors'];
    }

    /** @param array<string, mixed> $errors */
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

    /** @return array<string, mixed> */
    public function parseBrowser(?string $ua): array
    {
        if (!$ua) {
            return ['browser' => null, 'os' => null];
        }

        $browser = 'Unknown';
        $os = 'Unknown';

        if (\preg_match('/Edg[e]?\/(\S+)/i', $ua)) {
            $browser = 'Edge';
        } elseif (\preg_match('/OPR\/(\S+)/i', $ua)) {
            $browser = 'Opera';
        } elseif (\preg_match('/Chrome\/(\S+)/i', $ua)) {
            $browser = 'Chrome';
        } elseif (\preg_match('/Firefox\/(\S+)/i', $ua)) {
            $browser = 'Firefox';
        } elseif (\preg_match('/Safari\/(\S+)/i', $ua) && !\preg_match('/Chrome/i', $ua)) {
            $browser = 'Safari';
        }

        if (\preg_match('/Windows NT/i', $ua)) {
            $os = 'Windows';
        } elseif (\preg_match('/Macintosh/i', $ua)) {
            $os = 'macOS';
        } elseif (\preg_match('/Android/i', $ua)) {
            $os = 'Android'; // 🛡️ FIX-S30-34 (R76): Android قبل از Linux — UA اندروید حاوی Linux هم هست
        } elseif (\preg_match('/Linux/i', $ua)) {
            $os = 'Linux';
        } elseif (\preg_match('/iPhone|iPad/i', $ua)) {
            $os = 'iOS';
        }

        return ['browser' => $browser, 'os' => $os];
    }

    /**
     * 🛡️ FIX-S15-10 — sanitize مرکزی پیوست تیکت (تک‌منبع-حقیقت برای هر دو مسیر
     * create و reply؛ فراخوان‌های API بدنهٔ خام را عبور می‌دهند).
     *
     * تهدید (زنجیرهٔ زنده، الگوی FIX-S14-1): مهاجم نام ۲۴هگز پیوست قربانی (F)
     * را می‌داند؛ Api\UserController::ticketsReply پیش از این بچ، آرایهٔ
     * attachments بدنهٔ خام را «بدون هیچ صافی» به messageModel->create می‌داد ⇒
     * مهاجم با path=«ticket_attachments/F» در تیکت خودش، ردیفِ تازه‌تری با
     * basename(path)===F ثبت می‌کرد؛ resolveAttachment دقیقاً F را در ردیفِ
     * تازه‌تر match می‌کرد، گیت مالکیت از تیکتِ خودِ مهاجم عبور می‌کرد و فایل
     * قربانی سرو می‌شد (IDOR با پرایمیتیو نوشتن). اکنون:
     *  ۱) ساختار: فقط name+path رشته‌ای؛ name با regex نامِ MEDIUM-02.
     *  ۲) محصورسازی مسیر: فقط ticket_attachments/{24hex}.{ext} — الگوی واقعی
     *     UploadService (bin2hex(random_bytes(12)))؛ «..» و مسیرهای خارجی مردود.
     *  ۳) قاعدهٔ «نخستین ثبت‌کننده»: path که قبلاً روی پیامِ کاربرِ دیگری ثبت
     *     شده باشد مردود است ⇒ ثبتِ دوبارهٔ فایلِ دیگری غیرممکن؛ جریان مشروع
     *     (آپلود تازه با نام تصادفی سمت سرور در همان درخواست) دست‌نخورده.
     *
     * @return list<array{name:string,path:string}>
     */
    private function sanitizeAttachments(mixed $attachments, int $userId): array
    {
        if (!is_array($attachments)) {
            return [];
        }

        $clean = [];
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $attName = (string)preg_replace('/[^a-zA-Z0-9._-]/', '', basename(str_value($att['name'] ?? '')));
            $attPath = str_value($att['path'] ?? '');
            if ($attName === '' || $attPath === '') {
                continue;
            }
            if (preg_match('#^ticket_attachments/[0-9a-f]{24}\.[A-Za-z0-9]{1,8}$#', $attPath) !== 1) {
                $this->logger->warning('ticket.attachment.path_rejected', [
                    'user_id' => $userId,
                    'path_prefix' => mb_substr($attPath, 0, 64),
                ]);
                continue;
            }
            // قاعدهٔ نخستین ثبت‌کننده — LIKE روی JSON ذخیره‌شده (json_encode بدون
            // JSON_UNESCAPED_SLASHES، اسلش‌ها \/ هستند)؛ wildcardهای LIKE escape می‌شوند.
            $needle = str_replace('/', '\\/', $attPath);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle) . '%';
            $claimed = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM ticket_messages
                 WHERE attachments LIKE ? AND JSON_VALID(attachments) AND JSON_SEARCH(attachments, 'one', ?) IS NOT NULL",
                [$like, $attPath]
            );
            if ($claimed > 0) {
                // اگر صاحبِ ثبت‌شدهٔ قبلی خودِ همین کاربر است (ویرایش/ارسال مجدد
                // در همان تیکت)، مشکلی نیست؛ فقط تصاحبهٔ مسیرِ «دیگری» مسدود است.
                $ownerId = $this->db->fetchColumn(
                    "SELECT user_id FROM ticket_messages
                     WHERE attachments LIKE ? AND JSON_VALID(attachments) AND JSON_SEARCH(attachments, 'one', ?) IS NOT NULL
                     ORDER BY id ASC LIMIT 1",
                    [$like, $attPath]
                );
                if ((int)$ownerId !== $userId) {
                    $this->logger->warning('ticket.attachment.path_claimed_by_other', [
                        'user_id' => $userId,
                        'owner_id' => (int)$ownerId,
                    ]);
                    continue;
                }
            }
            $clean[] = ['name' => $attName, 'path' => $attPath];
        }

        return $clean;
    }
}
