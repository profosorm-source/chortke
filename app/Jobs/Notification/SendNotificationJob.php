<?php

namespace App\Jobs\Notification;

use App\Contracts\JobInterface;
use App\Services\Notification\NotificationPreferenceService;
use App\Contracts\LoggerInterface;
use Core\RateLimiter;
use Core\Database;
use App\Models\Notification;

class SendNotificationJob implements JobInterface
{
    public function __construct(
        private NotificationPreferenceService $preferenceService,
        private LoggerInterface $logger,
        private RateLimiter $rateLimiter,
        private Database $db,
        private \App\Services\Notification\NotificationTracker $tracker
    ) {}

    /** @param array<string, mixed> $data */
    /** @param array<string, mixed> $data */
public function handle(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?array $data = null,
        ?string $actionUrl = null,
        ?string $actionText = null,
        string $priority = 'normal',
        ?string $expiresAt = null,
        ?string $imageUrl = null,
        ?string $groupKey = null,
        ?string $scheduledAt = null
    ): ?int
    {
        try {
            // 🛡️ FIX-R66-D2 (راند ۶۶ — مشاهدهٔ O-R65-3): چک موجودبودن کاربر در
            // مصرف‌کنندهٔ اعلان. این جاب «نویسندهٔ مرکزی» اعلان in-app است اما هیچ
            // چکی روی موجودبودن/وضعیت کاربر نداشت:
            //   ① کاربرِ حذف‌شدهٔ نرم (ساگای رسمی حساب: status='deleted' + ناشناس‌سازی
            //      — ردیف می‌ماند) ⇒ اعلان برای حساب حذف‌شده نوشته می‌شد (دادهٔ زائد
            //      و نقض هدف حذف حساب)؛ bulk-senderها «deleted_at IS NULL» دارند
            //      (SendToAll:154) اما این مسیرِ تک‌گیرنده استثنا بود.
            //   ② کاربرِ کاملاً حذف‌شده (ردیف غایب) ⇒ INSERT با خطای FK 1452 ⇒
            //      re-throw ⇒ retry ×۵ ⇒ DLQ (پیام سمی — الگوی O-R62).
            // بازگشت null = skip تجاری (نه شکست زیرساختی) — هم‌قرارداد با گیت‌های
            // preference/rate-limiter پایین‌تر. چک پیش از همهٔ گیت‌ها تا «حساب حذف‌شده»
            // حتی با ترجیحات فعال هم skip شود. شاخه‌های ایمیلی/FCM جدا هستند و
            // گیت‌های خودشان را دارند (این جاب فقط نویسندهٔ in-app است).
            $userRow = $this->db->selectOne("SELECT id, status, deleted_at FROM users WHERE id = ?", [$userId]);
            if (!$userRow || (string)($userRow->status ?? '') === 'deleted' || !empty($userRow->deleted_at)) {
                $this->logger->info('notification.skipped_user_unavailable', [
                    'user_id' => $userId,
                    'type'    => $type,
                    'reason'  => $userRow ? 'user_deleted' : 'user_not_found',
                ]);
                return null;
            }

            if (!$this->preferenceService->isNotificationEnabled($userId, $type)) {
                return null;
            }

            // 🛡️ FIX-S45-D2 (راند ۴۵ — P2): گیت کانال in-app. این جاب «نویسندهٔ
            // مرکزی» اعلان درون‌برنامه‌ای است (channel='in_app') اما قبلاً فقط
            // isNotificationEnabled (یعنی «حداقل یک کانال — مثلاً email — روشن»)
            // بررسی می‌شد ⇒ کاربری که in-app را کاملاً خاموش کرده بود (master
            // in_app_enabled=0 یا granular in_app_{type}=0) همچنان اعلان in-app
            // می‌گرفت. هر سه خواهر (SendToAll/SendToSegment/SendToAdmins با
            // policyService::canSendInApp) همین گیت را دارند — این مسیر تنها
            // استثنا بود. isInAppEnabled همان قرارداد است (delegation) و
            // نرمال‌سازی نوع (payment→deposit و…) را هم اعمال می‌کند.
            if (!$this->preferenceService->isInAppEnabled($userId, $type)) {
                return null;
            }

            // 🛡️ FIX-T29-35 (راند ۲ اصلاح بخش ۲۹): سهمیهٔ نرخ فقط برای اعلان «تازه»
            // مصرف می‌شود. قبلاً rate-limiter (سطر پایین‌تر) قبل از INSERT اجرا می‌شد؛
            // درجِ واقعی تکراری‌بودن را با UPSERT (uniq_notif_idem_user_channel) حل
            // می‌کرد ⇒ بازپخش outbox یک رویدادِ قبلی، سهمیهٔ ۵/۶۰دقیقهٔ کاربر را
            // می‌سوزاند و اعلان‌های واقعیِ بعدی بی‌صدا حذف می‌شدند
            // (NotificationRequestListener نتیجهٔ null را هم موفق لاگ می‌کند).
            // حالا اگر کلید idempotency همین (کلید، گیرنده، کانال) قبلاً درج شده،
            // پیش از سهمیه شناسایی می‌شویم و همان id موجود برمی‌گردد — دقیقاً همان
            // قرارداد UPSERT (LAST_INSERT_ID(id)) بدون مصرف سهمیه. رقابت دو فراخوان
            // هم‌زمان هم بی‌خطر است: ایندکس یکتا در INSERT همچنان dedupe نهایی را
            // تضمین می‌کند.
            $idemKey = $this->resolveIdempotencyKey($data);
            if ($idemKey !== null) {
                $existing = $this->db->selectOne(
                    "SELECT id FROM notifications WHERE idempotency_key = ? AND user_id = ? AND channel = 'in_app'",
                    [$idemKey, $userId]
                );
                if ($existing !== null && isset($existing->id)) {
                    $this->logger->info('notification.replay_quota_preserved', [
                        'user_id'         => $userId,
                        'type'            => $type,
                        'idempotency_key' => $idemKey,
                        'existing_id'     => (int)$existing->id,
                    ]);
                    return (int)$existing->id;
                }
            }

            // 🛡️ FIX-T29-03 (راند ۲ اصلاح بخش ۲۹): انواع حیاتی (security/withdrawal/
            // kyc — همان CRITICAL_TYPES دور ۱ با نرمال‌سازی نام‌های مستعار) از سهمیهٔ
            // «معمولی» معاف‌اند. پنجرهٔ واقعی سهمیهٔ معمولی «۵ اعلان در ۶۰ دقیقه» است
            // نه ۶۰ ثانیه (قرارداد FIX-8a: آرگومان سوم attempt بر حسب دقیقه) — یعنی
            // ششمین هشدار ورود/برداشت/KYC در یک ساعت، بی‌صدا و بدون ردیف failed حذف
            // می‌شد. معافیت = سیاستِ دور ۱ (غیرقابل‌خاموش‌شدن) در لایهٔ نرخ هم اعمال
            // می‌شود.
            //
            // 🛡️ کلاه اضطراری (یافتهٔ بازبینی مستقل دور ۲ — Minor): چون گیت‌های
            // ترجیح برای انواع حیاتی همیشه بازند (FIX-T29-02) و کلید idempotency هم
            // ممکن است موجود نباشد، معافیتِ مطلق یعنی حلقهٔ بالادستیِ منبع‌دار می‌تواند
            // درجِ نامحدود بسازد. کلاهِ اضطراری «۱۰۰ در ساعت» (۵ برابر سقف سیاست
            // ۲۰/ساعت) فقط حلقه‌های بیمار را می‌بندد؛ ترافیک واقعی هشدارهای حیاتی به
            // آن نمی‌رسد. کلید مستقل است تا با سهمیهٔ معمولی هم‌شمارش نشود.
            // 🛡️ FIX-T29-15b: ارزیابی یک‌بارهٔ «حیاتی بودن» برای هر دو گیت (سهمیهٔ
            // اضطراری + تعویق DND پایین‌تر) — یک فراخوانی per-send؛ مسیر حیاتی
            // همان‌جا برمی‌گردد و هرگز به isInDndMode نمی‌رسد (پین ترتیب تست‌های دور ۲).
            $isCritical = $this->preferenceService->isCriticalType($type);
            if ($isCritical) {
                if (!$this->rateLimiter->attempt("notif_limit_critical:{$userId}:{$type}", 100, 60)) {
                    $this->logger->warning('notification.critical_emergency_throttled', ['user_id' => $userId, 'type' => $type]);
                    return null;
                }
            } elseif (!$this->rateLimiter->attempt("notif_limit:{$userId}:{$type}", 5, 60)) {
                $this->logger->warning('notification.rate_limited', ['user_id' => $userId, 'type' => $type]);
                return null;
            }

            // We need a way to persist the notification.
            $model = new Notification($this->db);
            
            // 🛡️ FIX-S18-8 (Low — S18-AUDIT): پارتی sanitizeUrl — این جاب «نویسندهٔ
            // مرکزی» اعلان in-app است و برخلاف سه خواهرش (SendToSegment/SendToAll/
            // SendToAdmins با FIX-S17-7) action_url را بدون گارد می‌نوشت ⇒
            // javascript:/data: در اعلان in-app ممکن بود. همان قرارداد: URL نامعتبر
            // یا غیر-http(s) → null.
            $actionUrl = $this->sanitizeUrl($actionUrl);

            // 🛡️ FIX-T29-15b (دور ۱۵ — یافتهٔ ساگای زندهٔ بستن بخش ۲۹): تعویق DND
            // در «مسیر اصلی». این جاب نویسندهٔ مرکزی اعلان in-app است
            // (helper notify() → NotificationService::send → همین‌جا) اما
            // scheduled_at را خام می‌نوشت؛ resolveScheduledTime فقط در مسیرِ فرعیِ
            // persistSingleNotification و SendToAdmins اعمال می‌شد ⇒ کاربرِ در-DND
            // در پنجرهٔ سکوت خودش اعلان فوری می‌گرفت (سند T29-03ج: «بازه DND»).
            // همان قرارداد واحد PolicyService (FIX-T29-13d): غیر-urgent و
            // غیر-حیاتی → تعویق تا پایان پنجرهٔ DND (به TZ سرور برای scheduled_at).
            if ($scheduledAt === null
                && $priority !== \App\Models\Notification::PRIORITY_URGENT
                && !$isCritical
                && $this->preferenceService->isInDndMode($userId)) {
                $deferred = $this->preferenceService->getNextDndEndTime($userId);
                if (is_string($deferred) && $deferred !== '') {
                    $this->logger->info('notif.dnd_deferred', [
                        'user_id'      => $userId,
                        'type'         => $type,
                        'scheduled_at' => $deferred,
                        'path'         => 'send_notification_job',
                    ]);
                    $scheduledAt = $deferred;
                }
            }

            $notifId = $model->create([
                'user_id'      => $userId,
                'type'         => $type,
                'title'        => $title,
                'message'      => $message,
                'data'         => $data,
                'action_url'   => $actionUrl,
                'action_text'  => $actionText,
                'priority'     => $priority,
                'expires_at'   => $expiresAt,
                'image_url'    => $imageUrl,
                'idempotency_key' => $idemKey, // FIX-T29-35: یک‌بار پیش از سهمیه حل شد
                // 🛡️ FIX-T29-12a (دور ۱۰): group_key از پایپ‌لاین (مثل templateKey
                // در SendFromTemplateNotificationJob) اکنون واقعاً ذخیره می‌شود.
                'group_key'    => $groupKey,
                'scheduled_at' => $scheduledAt,
                'channel'      => 'in_app',
            ]);

            if (!$notifId) {
                throw new \RuntimeException('Notification persistence failed.');
            }

            if ($scheduledAt === null) {
                try {
                    $this->tracker->invalidateUnreadCache($userId);
                } catch (\Throwable $cacheError) {
                    // Cache invalidation must not duplicate an already-persisted notification.
                    $this->logger->warning('notification.unread_cache_invalidation_failed', [
                        'user_id' => $userId,
                        'notification_id' => $notifId,
                        'error' => $cacheError->getMessage(),
                    ]);
                }
            }

            return $notifId;
        } catch (\Throwable $e) {
            $this->logger->error('notification.send_failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage()
            ]);
            // A persistence/infrastructure failure is not a business skip. Re-throw
            // so an outbox delivery can retry and eventually enter the DLQ.
            throw $e;
        }
    }

    /**
     * 🛡️ FIX-S18-8 — گارد action_url برای نویسندهٔ مرکزی in-app:
     *   - مطلق http(s) فقط (فیلتر VALIDATE_URL)
     *   - مسیر نسبی same-site با پیشوند «/» تکی («//host» پروتکل-نسبی رد می‌شود)
     *     — پنل ادمین و لیسنرها مسیرهای داخلی مثل /tickets/show/5 می‌فرستند؛
     *     حفظ رفتارِ pre-S18 برای این جاب (جاب‌های bulk قرارداد سخت‌گیرِ
     *     FIX-S17-7 را دارند و در v22 قفل شده‌اند — تفاوت عمدی و مستند)
     *   - جاوااسکریپت/data:/هر scheme دیگر، بک‌اسلش، whitespace/کنترل‌کاراکتر
     *     (bypass نوع java\tscript:) → null
     */
    private function sanitizeUrl(?string $url): ?string
    {
        // FIX-T29-11d (دور ۹): قرارداد واحد NotificationUrlSanitizer — چهار
        // پیاده‌سازی ناهماهنگ (مسیر نسبی در SendNotificationJob مجاز، در broadcastها null)
        // به یک سرویس مهاجرت کردند؛ allowlist دامنه هم اینجا اعمال می‌شود.
        return \App\Services\Notification\NotificationUrlSanitizer::sanitize($url);
    }

    /** @param array<string, mixed>|null $data */
    private function resolveIdempotencyKey(?array $data): ?string
    {
        $raw = is_array($data)
            ? ($data['idempotency_key'] ?? ($data['event_id'] ?? ($data['notif_id'] ?? ($data['message_id'] ?? null))))
            : null;

        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }

        $key = trim((string)$raw);
        return $key === '' ? null : mb_substr($key, 0, 128);
    }
}
