<?php

namespace App\Controllers\User;

use App\Controllers\User\BaseUserController;
use App\Services\Notification\NotificationService;
use App\Services\Notification\FcmService;

class NotificationController extends BaseUserController
{
    private NotificationService $notificationService;
    private FcmService $fcmService;
    private \App\Services\Ads\AdsBudgetSettlementService $adsBudgetSettlement;

    public function __construct(
        NotificationService $notificationService,
        \Core\Session $session,
        \Core\Request $request,
        \Core\Response $response,
        \App\Services\Shared\PolicyService $policyService,
        \App\Contracts\LoggerInterface $logger,
        \App\Services\Auth\AuthService $authService,
        \App\Services\User\UserService $userService,
        \App\Services\CaptchaService $captchaService,
        \App\Services\Ads\AdsBudgetSettlementService $adsBudgetSettlement,
        FcmService $fcmService
    ) {
        parent::__construct($session, $request, $response, $policyService, $logger, $authService, $userService, $captchaService);
        $this->adsBudgetSettlement = $adsBudgetSettlement;
        $this->notificationService = $notificationService;
        $this->fcmService = $fcmService;
    }

    // =========================================================================
    // صفحات
    // =========================================================================

    /**
     * لیست نوتیفیکیشن‌ها
     */
    public function index(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();
        $page   = max(1, $this->request->int('page', 1));
        $limit  = 20;
        $offset = ($page - 1) * $limit;

        $notifications = $this->notificationService->getUserNotifications($userId, false, $limit, $offset);
        $totalCount    = $this->notificationService->countUserNotifications($userId);
        $unreadCount   = $this->notificationService->getUnreadCount($userId);

        $this->view('user/notifications/index', [
            'notifications' => $notifications,
            'unread_count'  => $unreadCount,
            'total_count'   => $totalCount,
            'current_page'  => $page,
            'per_page'      => $limit,
            'total_pages'   => (int)ceil($totalCount / $limit),
        ]);
    }

    /**
     * صفحه تنظیمات نوتیفیکیشن
     */
    public function preferences(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();
        $prefs  = $this->notificationService->getPreferences($userId);

        $this->view('user/notifications/preferences', [
            'preferences' => $prefs,
        ]);
    }

    // =========================================================================
    // Ajax — Long Polling
    // =========================================================================

    /**
     * Long Polling — request باز می‌ماند تا نوتیف جدید بیاید یا timeout
     *
     * Client باید:
     *  1. GET /notifications/poll?last_id=<آخرین ID دیده‌شده>
     *  2. بعد از response → ۱–۲ ثانیه صبر → دوباره connect
     */
    public function poll(): void
    {
        $this->requireAuth();

        // 🧭 FIX-X204 (راند ۵۴ — کلاسِ باگ X202): مرورگر به‌جای JSON خام (و گیر ۳۰ثانیه‌ای long-poll) → صفحهٔ واقعی نوتیفیکیشن‌ها؛ کلاینت AJAX/API → قرارداد JSON دست‌نخورده
        if (!is_ajax()) {
            redirect(url('/notifications')); // 🛡️ FIX-PS-C3: redirect() never است؛ در void بدون return
        }

        $userId = (int)$this->userId();

        // FIX-T29-27 (دور ۴ — آزادسازی نشست در poll): این مسیر تا ۳۰ ثانیه در
        // حلقهٔ انتظار می‌ماند اما قفل فایل نشست PHP را نگه می‌داشت؛
        // session_write_close فقط در مسیرهای redirect (core/Response.php)
        // صدا زده می‌شد و نتیجه آن بود که هر درخواست موازیِ همین کاربر (تب
        // دوم، AJAX، poll هم‌زمان اپ) پشت قفل نشست (۱۵ ثانیه) صف می‌شد.
        // پس از این نقطه هیچ نوشتنِ نشستی در جریان نیست (پاسخ صرفاً JSON از
        // سرویس/کش است)، پس بستن نشست اینجا بی‌خطر است و ورکر را برای
        // درخواست‌های موازی همان کاربر آزاد می‌کند.
        session_write_close();

        // ── FIX-R18N (Task 18-N — P2 REVIEW_ROUND18 #20): bulkhead per-user ────────
        // هر tab/کلاینت یک long-poll ۳۰ثانیه‌ای باز می‌کند؛ بدون گارد، چند تبِ یک
        // کاربر (یا حلقهٔ پرشتاب کلاینت) ورکرهای FPM را اشباع می‌کنند. الگوی همان
        // bulkhead میراثی /api/v1/real-time/poll (WebSocketService::longPoll) ولی
        // per-user با claim اتمیک Core\Cache::add: اگر اسلاتِ این کاربر هنوز زنده
        // است (TTL 35s > طول poll 30s)، پاسخ خالیِ فوری برمی‌گردد تا کلاینت بدون
        // مصرف ورکرِ درگیر reconnect کند. خطای کش → fail-open (بدون گارد).
        $pollGuardKey = 'poll_' . $userId;
        $guardAcquired = false;
        try {
            $guardAcquired = (bool)cache()->add($pollGuardKey, 1, 35);
        } catch (\Throwable $guardError) {
            $guardAcquired = true; // کش در دسترس نیست — بدون bulkhead ادامه (fail-open)
        }
        if (!$guardAcquired) {
            $this->response->json([
                'success'          => true,
                'notifications'    => [],
                'unread_count'     => $this->notificationService->getUnreadCount($userId),
                'timeout'          => true,
                'bulkhead_limited' => true,
            ]);
            return;
        }

        try {
            $lastId   = $this->request->int('last_id');
            $timeout  = 30;
            $interval = 2;
            $waited   = 0;

            set_time_limit($timeout + 10);
            ignore_user_abort(false);

            $new = $this->notificationService->getNewNotifications($userId, $lastId);
            if (!empty($new['notifications'])) {
                $this->response->json($new);
            }

            while ($waited < $timeout) {
                sleep($interval);
                $waited += $interval;

                if (connection_aborted()) {
                    exit;
                }

                $new = $this->notificationService->getNewNotifications($userId, $lastId);
                if (!empty($new['notifications'])) {
                    $this->response->json($new);
                }
            }

            $this->response->json([
                'success'       => true,
                'notifications' => [],
                'unread_count'  => $this->notificationService->getUnreadCount($userId),
                'timeout'       => true,
            ]);
        } finally {
            // آزادسازی زودهنگام اسلات (حتی وقتی پاسخ با HttpResponseException ارسال شده)
            try { cache()->forget($pollGuardKey); } catch (\Throwable $ignore) {}
        }
    }

    /**
     * دریافت نوتیفیکیشن‌ها (Ajax — بدون long poll)
     */
    public function get(): void
    {
        $this->requireAuth();

        // 🧭 FIX-X204: مرورگر → صفحهٔ واقعی؛ AJAX → JSON (قرارداد status())
        if (!is_ajax()) {
            redirect(url('/notifications')); // 🛡️ FIX-PS-C3: redirect() never است؛ در void بدون return
        }

        $userId = (int)$this->userId();
        $onlyUnread = $this->request->input('unread') === 'true';
        $limit      = max(1, min(50, $this->request->int('limit', 20)));

        $notifications = $this->notificationService->getUserNotifications($userId, $onlyUnread, $limit);
        $unreadCount   = $this->notificationService->getUnreadCount($userId);

        $this->response->json([
            'success'       => true,
            'notifications' => $notifications,
            'unread_count'  => $unreadCount,
        ]);
    }

    /**
     * تعداد خوانده‌نشده (برای badge)
     */
    public function unreadCount(): void
    {
        $this->requireAuth();

        // 🧭 FIX-X204: مرورگر → صفحهٔ واقعی (badge برای AJAX)
        if (!is_ajax()) {
            redirect(url('/notifications')); // 🛡️ FIX-PS-C3: redirect() never است؛ در void بدون return
        }

        $userId = (int)$this->userId();
        $count  = $this->notificationService->getUnreadCount($userId);

        $this->response->json([
            'success' => true,
            'count'   => $count,
        ]);
    }

    // =========================================================================
    // Ajax — Actions
    // =========================================================================

    /**
     * علامت‌گذاری به عنوان خوانده‌شده + پاک‌کردن cache
     */
    public function markAsRead(): void
    {
        $this->requireAuth();

        $notificationId = $this->request->int('notification_id') ?: $this->request->int('id') ?: (int)($this->request->param('id') ?? 0);
        $userId = (int)$this->userId();

        $result = $this->notificationService->markAsRead($notificationId, $userId);

        $this->response->json([
            'success'      => $result,
            'unread_count' => $this->notificationService->getUnreadCount($userId),
            'message'      => $result ? 'علامت‌گذاری شد' : 'خطا در علامت‌گذاری',
        ]);
    }

    /**
     * علامت خواندن همه
     */
    public function markAllAsRead(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();

        $count = $this->notificationService->markAllAsReadCount($userId);

        $this->response->json([
            'success'      => true,
            'count'        => $count,
            'unread_count' => 0,
            'message'      => $count > 0 ? "{$count} نوتیفیکیشن خوانده شد" : 'هیچ نوتیفیکیشنی برای خواندن وجود نداشت',
        ]);
    }

    /**
     * ثبت کلیک (analytics) + redirect
     */
    public function click(): void
    {
        $this->requireAuth();

        $notifId = $this->request->int('notification_id');
        $userId = (int)$this->userId();

        $notif = $this->notificationService->findForUser($notifId, $userId);

        if ($notif) {
            $this->notificationService->recordClick($notifId, $userId);
            $this->trackAdNotificationClick($notif, $notifId, $userId);

            if (!$notif->is_read) {
                $this->notificationService->markAsRead($notifId, $userId);
            }

            $isMobile = ($this->session->get('notif_source') === 'mobile') || (str_value($this->request->input('source') ?? $this->request->param('source') ?? '') === 'mobile');
            if ($isMobile) {
                $mobileScheme = str_value(config('app.mobile.scheme', 'chortke'));
                $actionUrl = !empty($notif->action_url) ? $notif->action_url : "{$mobileScheme}://notifications/index";
                $deepLink = str_starts_with($actionUrl, "{$mobileScheme}://") ? $actionUrl : "{$mobileScheme}://notifications/redirect?url=" . urlencode($actionUrl);
                $this->response->redirect($deepLink);
                return;
            }

            if (!empty($notif->action_url)) {
                $actionUrl = (string) $notif->action_url;
                try {
                    // FIX-R19-A4-2: لینک مطلق خارجی http(s) از کانال امن redirectExternal می‌گذرد
                    // (Response::redirect برای هاست خارجی Exception پرتاب می‌کرد — بعد از کسر بودجه/پاداش).
                    // مسیرهای داخلی همان منطق قبلی؛ URL نامعتبر → fallback امن به هاب نوتیفیکیشن.
                    if (preg_match('#^https?://#i', $actionUrl)) {
                        // 🛡️ FIX-T29-11e (دور ۹ — ریدایرکت خارجی با هشدار):
                        // لینک خارجیِ allowlist-نشده دیگر مستقیم باز نمی‌شود —
                        // کاربر از صفحهٔ هشدار ریدایرکت داخلی می‌گذرد (پیام
                        // «در حال خروج از چورتکه» + مقصد نمایش‌داده‌شده). سند
                        // T29-11: click به action_url خارجی «بدون allowlist یا
                        // صفحهٔ هشدار» می‌رفت — فیشینگ با امضای پلتفرم.
                        if (\App\Services\Notification\NotificationUrlSanitizer::isExternalUntrusted($actionUrl)) {
                            $this->logger->info('notification.click.external_warned', [
                                'notification_id' => $notifId,
                                'user_id' => $userId,
                                'host' => (string)(parse_url($actionUrl, PHP_URL_HOST) ?: ''),
                            ]);
                            $this->response->redirect(url('/redirect/notice') . '?to=' . urlencode($actionUrl));
                            return;
                        }
                        $this->response->redirectExternal($actionUrl);
                    }
                    $this->response->redirect($actionUrl);
                } catch (\InvalidArgumentException $e) {
                    $this->logger->warning('notification.click.bad_action_url', [
                        'notification_id' => $notifId,
                        'user_id' => $userId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->response->redirect(url('/notifications'));
    }

    /**
     * 🛡️ FIX-T29-11e (دور ۹ — صفحهٔ هشدار خروج): GET /redirect/notice?to=…
     * مقصد فقط پس از نمایشِ شفاف به کاربر و کلیک صریح دکمه باز می‌شود؛
     * to فقط http(s) معتبر می‌پذیرد و دوباره از isExternalUntrusted می‌گذرد
     * (نقطهٔ اتصال امن — مقصد در صفحه نمایش داده می‌شود تا فیشینگِ «امضای
     * پلتفرم + لینک گمراه» دیده شود).CSRF لازم نیست (GET بدون اثر جانبی).
     */
    public function redirectNotice(): void
    {
        $this->requireAuth();
        $to = trim(str_value($this->request->query('to') ?? ''));
        if ($to === '' || preg_match('#^https?://#i', $to) !== 1) {
            $this->response->redirect(url('/notifications'));
            return;
        }
        // مقصد باید همان کلاس «خارجی allowlist-نشده» باشد که click اینجا فرستاد؛
        // چرخش/بارگذاری داخل خودش ممنوع (open-redirect از طریق صفحهٔ هشدار).
        $host = (string)(parse_url($to, PHP_URL_HOST) ?: '');
        if (\App\Services\Notification\NotificationUrlSanitizer::sanitize($to) !== null) {
            // allowlist است — مستقیم مجاز بود (click همان‌جا می‌رفت)؛ اینجا هم مستقیم:
            $this->response->redirectExternal($to);
            return;
        }
        view('user/notifications/redirect-notice', [
            'title' => 'خروج از چورتکه',
            'to'    => $to,
            'host'  => $host !== '' ? $host : 'مقصد ناشناس',
        ]);
    }

    /**
     * ثبت رویداد نمایش نوتیف روی گوشی (ارسال‌شده توسط اپ موبایل)
     * POST /notifications/events/shown
     */
    public function eventShown(): void
    {
        $this->requireAuth();
        $notifId = $this->request->int('notification_id');
        $userId  = (int)$this->userId();
        $source  = $this->request->input('source') !== null && is_scalar($this->request->input('source'))
            ? (string)$this->request->input('source') : null;

        $ok = $this->notificationService->recordShown($notifId, $userId, $source);
        // FIX-INT-001: تسویهٔ مالی فقط وقتی analytics واقعاً ثبت شد (recordShown true) —
        // قبلاً حتی روی false تسویه صدا زده می‌شد و فقط تکرار را می‌بست نه eligibility را.
        // 🛡️ FIX-T29-10a (دور ۹): پاداش shown/opened دیگر به ادعای صرف کلاینت
        // وابسته نیست — سه گیت سروری (تحویلِ ثبت‌شدهٔ FCM در ad_delivery_events،
        // زمان‌بندی معقول پس از تحویل، سقف نرخ روزانهٔ per-user) قبل از تسویه.
        $settlement = $ok && $this->isServerVerifiedAdEngagement($notifId, $userId) ? $this->settleAdNotificationReward($notifId, $userId, 'delivery') : null;
        // FIX-N-06: وضعیت تسویهٔ مالی در پاسخ شفاف است (success پاسخ همچنان
        // معناشناسی analytics را دارد؛ مالی با reward_settled جدا گزارش می‌شود).
        // 🛡️ FIX-T29-10b: دلیلِ پاداش‌نگرفتن برای کلاینت شفاف است —
        // server_verified=false یعنی «آمار ثبت شد ولی گیت سروری پاداش را رد کرد»
        // (تحویل ثبت‌نشده/پنجرهٔ ۷۲h/سقف نرخ) — قابل‌مشاهده برای دیباگ مشتری.
        $this->response->json([
            'success' => $ok,
            'notification_id' => $notifId,
            'reward_settled' => $settlement['success'] ?? false,
            'server_verified' => $settlement !== null,
        ]);
    }

    /**
     * ثبت رویداد باز شدن / شروع خواندن
     * POST /notifications/events/opened
     */
    public function eventOpened(): void
    {
        $this->requireAuth();
        $notifId = $this->request->int('notification_id');
        $userId  = (int)$this->userId();
        $source  = $this->request->input('source') !== null && is_scalar($this->request->input('source'))
            ? (string)$this->request->input('source') : null;

        $ok = $this->notificationService->recordOpened($notifId, $userId, $source);
        // FIX-INT-001: همان گیت recordOpened برای تسویهٔ opened.
        // 🛡️ FIX-T29-10a: همان سه گیت سروری shown — رویداد opened هم ادعای
        // کلاینت است؛ بدون تحویلِ ثبت‌شده/زمان‌بندی/نرخ، پاداش نمی‌گیرد.
        $settlement = $ok && $this->isServerVerifiedAdEngagement($notifId, $userId) ? $this->settleAdNotificationReward($notifId, $userId, 'delivery') : null;
        // 🛡️ FIX-T29-10b: دلیلِ پاداش‌نگرفتن برای کلاینت شفاف است —
        // server_verified=false یعنی «آمار ثبت شد ولی گیت سروری پاداش را رد کرد»
        // (تحویل ثبت‌نشده/پنجرهٔ ۷۲h/سقف نرخ) — قابل‌مشاهده برای دیباگ مشتری.
        $this->response->json([
            'success' => $ok,
            'notification_id' => $notifId,
            'reward_settled' => $settlement['success'] ?? false,
            'server_verified' => $settlement !== null,
        ]);
    }

    /**
     * ثبت رویداد بسته شدن + مدت خواندن (ثانیه)
     * POST /notifications/events/closed
     */
    public function eventClosed(): void
    {
        $this->requireAuth();
        $notifId   = $this->request->int('notification_id');
        $userId    = (int)$this->userId();
        $duration  = $this->request->input('duration_sec');
        $durationSec = is_numeric($duration) ? (int)$duration : null;

        $ok = $this->notificationService->recordClosed($notifId, $userId, $durationSec);
        $this->response->json(['success' => $ok, 'notification_id' => $notifId]);
    }

    /**
     * ثبت رویداد بسته شدن بدون تعامل (swipe away)
     * POST /notifications/events/dismissed
     */
    public function eventDismissed(): void
    {
        $this->requireAuth();
        $notifId = $this->request->int('notification_id');
        $userId  = (int)$this->userId();

        $ok = $this->notificationService->recordDismissed($notifId, $userId);
        $this->response->json(['success' => $ok, 'notification_id' => $notifId]);
    }

    /**
     * تسویه‌ی پاداشِ دیده‌شدن نوتیفیکیشن تبلیغاتی برای کاربرِ بیننده (اگر نوتیف به تبلیغ تعلق داشته باشد).
     *
     * @return array<string, mixed>|null
     */
    /**
     * 🛡️ FIX-T29-10a (دور ۹ — پاداش فقط بر رویدادهای تأییدشدهٔ سرور):
     * سند T29-10: مسیرهای event/shown و event/opened با ادعای صرف کلاینت و
     * source دلخواه، تسویهٔ eventType=delivery را فراخوانی می‌کردند — ربات می‌توانست
     * برای هر اعلان آگهی رویداد بسازد. سه گیت سروری (مطابق پیشنهاد سند
     * «اعتبارسنجی سروری: تحویل ثبت‌شده، زمان‌بندی، نرخ»):
     *
     *  G1) تحویلِ ثبت‌شده: باید ردیف event_type='deliver' در ad_delivery_events برای
     *      همان (ad_id, user_id) موجود باشد — یعنی FCM/push واقعی رسیده و جاب
     *      تحویلِ پرداخت‌شده ثبت کرده است (FIX-CH10 durable ledger).
     *  G2) زمان‌بندی: shown/opened فقط تا ۷۲ ساعت پس از تحویلِ ثبت‌شده پاداش
     *      می‌گیرد — رویدادهای دیرهنگام/قدیمی (بازپخش لاگ قدیمی توسط ربات) رد.
     *  G3) نرخ: سقف رویداد پاداش‌دارِ روزانه per-user (پیش‌فرض ۵۰) در کش —
     *      حلقهٔ درخواست‌های رباتی پاداش بیش از سقف نمی‌سازد.
     *
     * false یعنی analytics ثبت می‌شود (آمار صادق) ولی پاداشِ مالی تعلق نمی‌گیرد —
     * پاسخ reward_settled=false با دلیل server_verified=false برای مشاهدهٔ مشتری.
     */
    private function isServerVerifiedAdEngagement(int $notificationId, int $userId): bool
    {
        try {
            $notif = $this->notificationService->findForUser($notificationId, $userId);
            if (!$notif) {
                return false; // اعلانِ کاربر نیست — ادعا رد (جلوگیری از cross-user)
            }
            $data = [];
            if (!empty($notif->data)) {
                $decoded = is_array($notif->data) ? $notif->data : json_decode((string)$notif->data, true);
                $data = is_array($decoded) ? $decoded : [];
            }
            $adId = (int)($data['ad_id'] ?? 0);
            if ($adId <= 0) {
                return true; // اعلان آگهی نیست — گیت مالی موضوعیت ندارد
            }

            // G1) تحویلِ ثبت‌شده (durable) — از مدل (قرارداد NoRawSql؛ متد
            // lastNotificationAdDeliveredAt) — fail-closed در مدل.
            $deliveredAt = $this->notificationService->lastNotificationAdDeliveredAt($adId, $userId);
            if ($deliveredAt === null) {
                $this->logger->info('notification_ad.engagement_unverified_no_delivery', [
                    'notification_id' => $notificationId,
                    'user_id'         => $userId,
                    'ad_id'           => $adId,
                ]);
                return false;
            }

            // G2) زمان‌بندی — پنجرهٔ ۷۲ ساعت پس از تحویل
            $deliveryTs = strtotime((string)$deliveredAt);
            if ($deliveryTs === false || (time() - $deliveryTs) > 72 * 3600) {
                $this->logger->info('notification_ad.engagement_stale_window', [
                    'notification_id' => $notificationId,
                    'ad_id'           => $adId,
                    'delivered_at'    => (string)$deliveredAt,
                ]);
                return false;
            }

            // G3) نرخ — سقف روزانهٔ per-user (قابل تنظیم؛ پیش‌فرض ۵۰)
            $dailyCap = max(1, int_value(config('ads.engagement_daily_cap', 50)));
            $rateKey = 'ad_engagement_rate:' . $userId . ':' . date('Ymd');
            $count = (int)\Core\Cache::getInstance()->increment($rateKey, 1, 86400);
            if ($count > $dailyCap) {
                $this->logger->warning('notification_ad.engagement_rate_capped', [
                    'user_id'    => $userId,
                    'daily_cap'  => $dailyCap,
                    'count'     => $count,
                ]);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            // fail-closed برای مالی: در خطای زیرساخت پاداش نمی‌دهیم (آمار ثبت شده است)
            $this->logger->warning('notification_ad.engagement_verify_failed', [
                'notification_id' => $notificationId,
                'user_id'         => $userId,
                'error'           => $e->getMessage(),
            ]);
            return false;
        }
    }

    /** @return array<string, mixed>|null */
    private function settleAdNotificationReward(int $notificationId, int $userId, string $eventType): ?array
    {
        try {
            if ($notificationId <= 0) {
                return null;
            }
            $notif = $this->notificationService->findForUser($notificationId, $userId);
            if (!$notif) {
                return null;
            }
            // FIX-INT-001: گارد وضعیت نوتیفیکیشن — findForUser فقط وجود ردیف و
            // user_id را چک می‌کرد؛ نوتیفِ آرشیوشده/منقضی هم تسویهٔ پاداش می‌گرفت.
            $archivedAt = $notif->archived_at ?? null;
            if (!empty($archivedAt) && $archivedAt !== '0000-00-00 00:00:00') {
                return null;
            }
            $expiresAt = $notif->expires_at ?? null;
            if (is_string($expiresAt) && $expiresAt !== '' && $expiresAt !== '0000-00-00 00:00:00') {
                $expiryTs = strtotime($expiresAt);
                if ($expiryTs !== false && $expiryTs < time()) {
                    return null;
                }
            }
            $data = [];
            if (!empty($notif->data)) {
                $decoded = is_array($notif->data) ? $notif->data : json_decode((string)$notif->data, true);
                $data = is_array($decoded) ? $decoded : [];
            }
            $adId = (int)($data['ad_id'] ?? 0);
            if ($adId <= 0) {
                return null;
            }
            return $this->adsBudgetSettlement->settleNotificationView($adId, $userId, $eventType, $notificationId);
        } catch (\Throwable $e) {
            $this->logger->warning('notification_ad.view_reward_failed', [
                'notification_id' => $notificationId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function trackAdNotificationClick(object $notification, int $notificationId, int $userId): void
    {
        try {
            $data = [];
            if (!empty($notification->data)) {
                $decoded = is_array($notification->data) ? $notification->data : json_decode((string)$notification->data, true);
                $data = is_array($decoded) ? $decoded : [];
            }
            $adId = (int)($data['ad_id'] ?? 0);
            if ($adId <= 0) {
                return;
            }
            $finance = $this->adsBudgetSettlement;
            // تسویه‌ی کلیک: هم بودجه‌ی تبلیغ‌دهنده مصرف و هم پاداش به بیننده واریز می‌شود
            $finance->settleNotificationView($adId, $userId, 'click', $notificationId);
        } catch (\Throwable $e) {
            $this->logger->warning('notification_ad.click_budget_failed', [
                'notification_id' => $notificationId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * آرشیو کردن
     */
    public function archive(): void
    {
        $this->requireAuth();

        $notificationId = $this->request->int('notification_id');
        $userId = (int)$this->userId();

        $result = $this->notificationService->archive($notificationId, $userId);

        $this->response->json([
            'success' => $result,
            'message' => $result ? 'آرشیو شد' : 'خطا در آرشیو',
        ]);
    }

    /**
     * حذف منطقی (soft delete)
     */
    public function delete(): void
    {
        $this->requireAuth();

        $notificationId = $this->request->int('notification_id');
        $userId = (int)$this->userId();

        $result = $this->notificationService->softDelete($notificationId, $userId);

        $this->response->json([
            'success' => $result,
            'message' => $result ? 'حذف شد' : 'خطا در حذف',
        ]);
    }

    /**
     * ذخیره FCM token (از service worker مرورگر)
     */
    public function saveFcmToken(): void
    {
        $this->requireAuth();

        $token    = $this->request->str('token');
        $platform = $this->request->str('platform', 'web');
        $userId = (int)$this->userId();

        if (empty($token)) {
            $this->response->json(['success' => false, 'message' => 'token الزامی است'], 400);
        }

        $saved = $this->fcmService->saveUserToken($userId, $token, $platform);
        $this->response->json(
            ['success'=>$saved,'message'=>$saved ? 'token ذخیره شد' : 'token یا platform نامعتبر است'],
            $saved ? 200 : 422
        );
    }

    /**
     * ذخیره تنظیمات
     */
    public function updatePreferences(): void
    {
        $this->requireAuth();

        $userId = (int)$this->userId();
        $data   = $this->request->all();

        // 🛡️ FIX-T29-13d (دور ۱۰): مقدار DND نامعتبر دیگر «بی‌صدا» به پیش‌فرض
        // سقوط نمی‌کند — رد صریح با پیام به کاربر برمی‌گردد (422‌گونه)، نه
        // استثنای خام 500.
        try {
            $result = $this->notificationService->updatePreferences($userId, $data);
        } catch (\InvalidArgumentException $e) {
            $this->response->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
            return;
        }

        $this->response->json([
            'success' => $result,
            'message' => $result ? 'تنظیمات ذخیره شد' : 'خطا در ذخیره تنظیمات',
        ]);
    }

}
