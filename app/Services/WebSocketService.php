<?php

declare(strict_types=1);

namespace App\Services;

use Core\Redis;
use Core\Database;

use App\Contracts\LoggerInterface;
/**
 * WebSocketService - WebSocket + Long Polling infrastructure
 *
 * Dual implementation:
 * 1. WebSocket: Real native connection (if available)
 * 2. Long Polling: Fallback for all clients
 *
 * Features:
 * - Room-based messaging (subscriptions)
 * - Presence tracking (online/offline)
 * - Message queue persistence
 * - Event-driven notifications
 * - Connection fallback
 */
class WebSocketService
{

    private const MESSAGE_RETENTION = 3600;       // 1 hour
    private const POLL_TIMEOUT = 20;              // ⬇ کاهش از 60 به 20 ثانیه — worker کمتر block می‌ماند
    private const MAX_MESSAGES_PER_POLL = 50;     // Max messages to return

    /**
     * FIX-R36-W3 (F-A11-18): سقف اسکنِ صف برای یافتن lastMessageId — دقیقاً
     * همان سقف نگهداریِ LTRIM در claimDelayed (BATCH_SIZE*100+1) تا «هر چیزی
     * که در صف هست» قابل اسکن باشد؛ قبلاً اسکن به پنجرهٔ ثابتِ ۵۰تاییِ اول
     * ختم می‌شد و پیام‌های قدیمی‌ترِ پشتِ پنجره هرگز سرو نمی‌شدند.
     */
    private const MAX_QUEUE_SCAN = self::BATCH_SIZE * 100 + 1;

    /**
     * FIX-R36-W3 (F-A11-17): پسوند لیستِ «در انتقال» برای بستنِ پنجرهٔ
     * گم‌شدگیِ پیام شخصی بین BLPOP و push-back — انتقال‌ها با LMOVE/BLMOVE
     * اتمیک می‌شوند و لیست processing در شروع هر poll بازیابی می‌شود.
     */
    private const PROCESSING_SUFFIX = 'processing:';
    private const ROOM_PREFIX = 'room:';
    private const PRESENCE_PREFIX = 'presence:';
    private const QUEUE_PREFIX = 'queue:';
    private const DELAYED_QUEUE_PREFIX = 'delayed:';
    /**
     * FIX-T29-04 (دور ۴ — مکان‌نمای مستقل هر اتاق): قبلاً lastMessageId تکیِ
     * کلاینت بین همهٔ اتاق‌ها مشترک بود؛ چون id پیام‌ها per-publish تصادفی است،
     * مکان‌نمای اتاق A هرگز در صف اتاق B پیدا نمی‌شد و اسکن اتاق B تا انتهای
     * صف می‌رفت ⇒ همهٔ پیام‌های قدیمی اتاق B در هر poll دوباره تحویل می‌شد
     * (تکرار پیام — یافتهٔ T29-04). اکنون سرورِ poller برای هر (کاربر، اتاق)
     * آخرین id تحویل‌شده را در این hash نگه می‌دارد (TTL = نگهداری پیام) و
     * اسکن هر اتاق در «اولین» مارکرِ یافت‌شده از دو مارکر (کلاینت/سرور)
     * متوقف می‌شود؛ ترتیب جدید→قدیم صف یعنی اولین مارکرِ یافت‌شده «جدیدترینِ»
     * دو مارکر است ⇒ حذف تکرار در سطح کاربر (at-most-once برای هر اتاق).
     * رفتار عمدی: دستگاه دومِ عقب‌مانده بازهٔ بین مکان‌نمای خودش و مکان‌نمای
     * سرور را از کانال realtime نمی‌گیرد (لیست REST اعلان‌ها جبران می‌کند)؛
     * پیام‌های فراتر از برش ۵۰تایی هنوز در poll بعدی برمی‌گردند (مکان‌نما فقط
     * با برشِ واقعی پیش می‌رود).
     */
    private const CURSOR_PREFIX = 'wscursor:';
    private const BATCH_SIZE = 10;                // Batch size for message delivery
    private const DELIVERY_DELAY = 30;            // 30 seconds delay before delivery
    private const POLL_INTERVAL = 500000;         // ⬇ کاهش از 2s به 0.5s — چون timeout کمتر است و BLPOP اصلی sleep را جایگزین می‌کند

    private \Core\Redis $redis;

    /** @var array<int, int|null> کشِ درون‌درخواستی سازندهٔ تسک برای filterTaskRoomMessagesForUser (FIX-T29-15b) */
    private array $taskCreatorCache = [];
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \Core\Redis $redis,
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger
    ) {        $this->redis = $redis;
        $this->db = $db;
        $this->logger = $logger;

        }

    // ──────────────────────────────────────────────────────────────────────────
    // Room Management
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * H-09 Fix: Authorize whether a user may join / observe a given room.
     *
     * A valid room *name format* is NOT authorization. Room names are predictable
     * (user:{id}, order:{id}, task:{id}, dispute:{id}), so without an ownership check
     * any authenticated user could subscribe to another user's room and receive their
     * real-time messages, or enumerate membership. This method resolves the resource
     * behind the room and verifies the caller actually participates in it.
     *
     * Fail-closed: unknown namespaces and any lookup error deny access.
     */
    public function authorizeRoomAccess(int $userId, string $room, bool $isAdmin = false): bool
    {
        if ($userId <= 0) {
            return false;
        }

        // 🛡️ FIX-T29-15a (دور ۱۱ — سند T29-15): «$isAdmin برای نقش admin/super_admin
        // همهٔ اتاق‌ها (user:*، dispute:*، order:*، task:*) را بی‌قید مجاز می‌کند».
        // اتاق شخصی user:{id} کانال خصوصیِ یک کاربر است؛ شنود آن توسط ادمین
        // نشت دادهٔ خصوصی است. فقط اتاق‌های تجاریِ اشتراکی (order/task/dispute)
        // برای پشتیبانی/مدیریت باز می‌مانند؛ اتاق شخصی فقط برای خودِ مالک.
        if ($isAdmin) {
            if (str_starts_with($room, 'user:')) {
                return (int)substr($room, 5) === $userId;
            }
            return true;
        }

        $sep = strpos($room, ':');
        if ($sep === false) {
            // Non-namespaced rooms (e.g. "admin") are staff-only.
            return false;
        }

        $type = substr($room, 0, $sep);
        $id   = (int)substr($room, $sep + 1);
        if ($id <= 0) {
            return false;
        }

        switch ($type) {
            case 'user':
                // A personal room belongs to exactly one user.
                return $id === $userId;

            case 'order':
                return $this->roomOwnershipExists(
                    "SELECT 1 FROM influencer_orders WHERE id = ? AND (buyer_id = ? OR influencer_id = ?) LIMIT 1",
                    [$id, $userId, $userId]
                ) || $this->roomOwnershipExists(
                    "SELECT 1 FROM story_orders WHERE id = ? AND (customer_id = ? OR influencer_user_id = ?) LIMIT 1",
                    [$id, $userId, $userId]
                );

            case 'task':
                return $this->roomOwnershipExists(
                    "SELECT 1 FROM social_tasks WHERE id = ? AND creator_id = ? LIMIT 1",
                    [$id, $userId]
                ) || $this->roomOwnershipExists(
                    "SELECT 1 FROM social_task_executions WHERE ad_id = ? AND executor_id = ? LIMIT 1",
                    [$id, $userId]
                );

            case 'dispute':
                return $this->roomOwnershipExists(
                    "SELECT 1 FROM disputes WHERE id = ? AND (user_id = ? OR target_user_id = ?) LIMIT 1",
                    [$id, $userId, $userId]
                );

            default:
                // Fail closed: never grant access to an unrecognized room namespace.
                return false;
        }
    }

    /**
     * Ownership probe used by authorizeRoomAccess(). Returns false on any error so
     * that access is never granted on uncertainty.
     *
     * @param array<int, int|string> $params
     */
    private function roomOwnershipExists(string $sql, array $params): bool
    {
        try {
            $row = $this->db->query($sql, $params)->fetch();
            return !empty($row);
        } catch (\Throwable $e) {
            $this->logger->error('websocket.authz.lookup_failed', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Create or join a room
     *
     * Room naming conventions:
     * - "user:{userId}" - Personal notifications
     * - "order:{orderId}" - Order updates
     * - "task:{taskId}" - Task notifications
     * - "admin" - Admin notifications
     */
    public function joinRoom(int $userId, string $room): bool
    {
        try {
            $key = self::ROOM_PREFIX . $room . ':members';
            $userRoomsKey = "user:{$userId}:rooms"; // 🚀 BUG-07 Fix: Reverse Index

            // ✅ Add user to room members
            $this->redis->sAdd($key, (string)$userId);

            // ✅ Add room to user's subscribed rooms (Reverse Index)
            $this->redis->sAdd($userRoomsKey, $room);

            // ✅ Set room expiration to 24 hours
            $this->redis->expire($key, 86400);
            $this->redis->expire($userRoomsKey, 86400);

            $this->logger->debug('websocket.join_room', ['user' => $userId, 'room' => $room]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('websocket.join_room.failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Leave a room
     */
    public function leaveRoom(int $userId, string $room): bool
    {
        try {
            $key = self::ROOM_PREFIX . $room . ':members';
            $userRoomsKey = "user:{$userId}:rooms";

            $this->redis->sRem($key, (string)$userId);
            $this->redis->sRem($userRoomsKey, $room);

            $this->logger->debug('websocket.leave_room', ['user' => $userId, 'room' => $room]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('websocket.leave_room.failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Get all users in a room
     */
    /** @return list<int> */
    public function getRoomMembers(string $room): array
    {
        try {
            $key = self::ROOM_PREFIX . $room . ':members';
            $members = $this->redis->sMembers($key);
            return array_map('intval', $members);
        } catch (\Throwable $e) {
            $this->logger->error('websocket.get_members.failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Get user's rooms with active authorization re-verification (Issue #2 Fix)
     *  @return list<string> */
    public function getUserRooms(int $userId): array
    {
        try {
            // 🚀 Use Reverse Index with active authorization re-verification
            $userRoomsKey = "user:{$userId}:rooms";
            $rooms = $this->redis->sMembers($userRoomsKey);
            $validRooms = [];

            foreach ($rooms as $room) {
                $roomStr = str_value($room);
                if ($roomStr === '' || $roomStr === "user:{$userId}") {
                    $validRooms[] = "user:{$userId}";
                    continue;
                }

                if ($this->authorizeRoomAccess($userId, $roomStr)) {
                    $validRooms[] = $roomStr;
                } else {
                    // Revoke stale membership from Redis if access is no longer valid
                    $this->leaveRoom($userId, $roomStr);
                }
            }

            return array_values(array_unique($validRooms));
        } catch (\Throwable $e) {
            $this->logger->error('websocket.get_user_rooms.failed', ['error' => $e->getMessage()]);
            return [];
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Message Publishing
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Publish message to room (with batching and delay)
     */
    /** @param array<string, mixed> $message */
    public function publishToRoom(string $room, array $message, ?string $sender = null): bool
    {
        try {
            // ✅ Add message metadata
            $msg = array_merge($message, [
                'id' => 'msg_' . bin2hex(random_bytes(16)), // 🚀 BUG-12 Fix: Guaranteed unique ID
                'room' => $room,
                'sender' => $sender,
                'timestamp' => date('Y-m-d H:i:s'),
                'expires_at' => date('Y-m-d H:i:s', time() + self::MESSAGE_RETENTION)
            ]);

            // ✅ Save to database (persistent queue)
            try {
                $this->db->query(
                    "INSERT INTO realtime_messages (room, type, payload, expires_at, created_at)
                     VALUES (?, ?, ?, ?, NOW())",
                    [$room, $msg['type'] ?? 'general', json_encode($msg), $msg['expires_at']]
                );
            } catch (\Throwable $dbEx) {
                $this->logger->error('websocket.publish.db_failed', ['error' => $dbEx->getMessage()]);
            }

            try {
                // ✅ Add to delayed queue with timestamp for batching.
                // 🚀 PERF FIX: personal ("user:{id}") notifications are delivered immediately
                // (delay 0) so the waiting BLPOP in longPoll() wakes at once. Only broadcast/
                // room messages keep the batching delay. Previously ALL messages waited
                // DELIVERY_DELAY seconds, which made BLPOP time out and pushed effective
                // delivery latency to 30–50s even for direct notifications.
                // 🛡️ FIX-T29-15b (دور ۱۱ — سند T29-15): «اتاق‌های غیر user با تأخیر ۳۰
                // ثانیه‌ای delivered می‌شوند که با "چت لحظه‌ای" همخوان نیست» — اتاق‌های
                // چتِ مشارکتی (task/order/dispute) هم delay صفر می‌گیرند؛ فقط namespaceهای
                // پخشی (room:/global:) batching دارند.
                $delayedKey = self::DELAYED_QUEUE_PREFIX . $room;
                $chatRoom = preg_match('/^(user|task|order|dispute):/i', $room) === 1;
                $deliveryDelay = $chatRoom ? 0 : self::DELIVERY_DELAY;
                $deliverAt = time() + $deliveryDelay;
                $this->redis->zAdd($delayedKey, $deliverAt, json_encode($msg));
                $this->redis->expire($delayedKey, self::MESSAGE_RETENTION);

                // ✅ Process any ready messages for immediate delivery (batching)
                $this->processDelayedMessages($room);
            } catch (\Throwable $redisEx) {
                $this->logger->error('websocket.redis_failed_fallback_to_db', ['error' => $redisEx->getMessage()]);
            }

            $this->logger->debug('websocket.publish_delayed', ['room' => $room, 'type' => $msg['type'] ?? 'general', 'delay' => self::DELIVERY_DELAY]);

            return true;
        } catch (\Exception $e) {
            $this->logger->error('websocket.publish.failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Process delayed messages that are ready for delivery (batching)
     *
     * 🔧 FIX 8-c (M — atomic claim): قبلاً claim دو مرحله‌ای و غیراتمیک بود —
     * zRangeByScore (خواندن) و بعد zRem (حذف) در دو فراخوان جدا؛ دو پروسهٔ هم‌زمان
     * می‌توانستند همان پیام‌های ready را بخوانند و هر دو lPush کنند → پیام مضاعف.
     * اکنون کل claim در «یک اسکریپت Lua اتمیک» انجام می‌شود (Redis اسکریپت‌ها را
     * بدون preemption اجرا می‌کند): خواندن readyها + ZREM + LPUSH + LTRIM + EXPIRE
     * هم‌زمان قفل می‌شوند و هر member فقط یک‌بار claim می‌شود.
     */
    private function processDelayedMessages(string $room): void
    {
        $delayedKey = self::DELAYED_QUEUE_PREFIX . $room;
        $queueKey = self::QUEUE_PREFIX . $room;
        $now = time();

        // Static Lua body (قرارداد کدبیس: بدنهٔ اسکریپت استاتیک، بدون درون‌ریزی)
        $claimScript = <<<'LUA'
local ready = redis.call('ZRANGEBYSCORE', KEYS[1], '0', ARGV[1], 'LIMIT', 0, tonumber(ARGV[2]))
if #ready == 0 then
    return 0
end
for i = 1, #ready do
    redis.call('ZREM', KEYS[1], ready[i])
    redis.call('LPUSH', KEYS[2], ready[i])
end
redis.call('LTRIM', KEYS[2], 0, tonumber(ARGV[3]) - 1)
redis.call('EXPIRE', KEYS[2], tonumber(ARGV[4]))
return #ready
LUA;

        try {
            $claimed = $this->redis->eval(
                $claimScript,
                [$delayedKey, $queueKey, (string)$now, (string)self::BATCH_SIZE, (string)(self::BATCH_SIZE * 100 + 1), (string)self::MESSAGE_RETENTION],
                2
            );

            $claimedCount = int_value($claimed);
            if ($claimed === false || $claimedCount === 0) {
                // Redis در دسترس نیست (graceful skip) یا پیام ready وجود ندارد
                return;
            }
        } catch (\Throwable $claimEx) {
            $this->logger->error('websocket.claim_failed', ['room' => $room, 'error' => $claimEx->getMessage()]);
            return;
        }

        // ✅ Publish batch via Redis (optional - for WebSocket clients)
        try {
            $this->redis->publish($room, (string)json_encode([
                'type' => 'batch_delivery',
                'count' => $claimedCount,
                'timestamp' => date('Y-m-d H:i:s')
            ]));
        } catch (\Throwable $publishEx) {
            // publish فقط notify است؛ پیام‌ها در صف long-poll امن‌اند
            $this->logger->warning('websocket.batch_publish_failed', ['room' => $room, 'error' => $publishEx->getMessage()]);
        }

        $this->logger->debug('websocket.batch_delivered', ['room' => $room, 'count' => $claimedCount]);
    }

    /**
     * Send message directly to a specific user's personal room
     */
    /** @param array<string, mixed> $message */
    public function sendToUser(int $userId, array $message): bool
    {
        return $this->publishToRoom("user:{$userId}", $message);
    }

    /**
     * Broadcast to multiple users
     */
    

    // ──────────────────────────────────────────────────────────────────────────
    // Long Polling (Fallback)
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Long polling endpoint for clients
     *
     * ── ARCHITECTURE NOTE ────────────────────────────────────────────────────
     * مشکل اصلی: busy-wait loop با usleep(2s) تا 60 ثانیه → یک PHP-FPM worker
     * را block می‌کند. با 100 کاربر همزمان → server اشباع می‌شود.
     *
     * راه‌حل اعمال‌شده (میان‌مدت):
     *   1. POLL_TIMEOUT از 60s به 20s کاهش یافت
     *   2. برای personal room از Redis BLPOP استفاده می‌شود —
     *      BLPOP یک blocking call است که توسط Redis خودش مدیریت می‌شود
     *      و PHP busy-wait نمی‌کند (CPU = 0 در حین انتظار)
     *   3. برای room‌های اضافه، fallback به polling با interval کوتاه‌تر
     *
     * راه‌حل بلندمدت پیشنهادی:
     *   → Mercure (SSE) یا Soketi (WebSocket native)
     *   → PHP-FPM pool جداگانه برای `/api/real-time/poll`
     *      با pm.max_children محدود (مثلاً 20 worker فقط برای polling)
     * ─────────────────────────────────────────────────────────────────────────
     *
     * @param int     $userId        شناسه کاربر
     * @param ?string $lastMessageId آخرین message ID دریافت‌شده
     * @param int     $timeout       حداکثر زمان انتظار (max=20s، پیش‌فرض=20s)
     */
    /** @return array<string, mixed> */
    public function longPoll(int $userId, ?string $lastMessageId = null, int $timeout = self::POLL_TIMEOUT): array
    {
        // cap سخت: هیچ‌وقت بیش از POLL_TIMEOUT بلاک نمی‌شود
        $timeout = min($timeout, self::POLL_TIMEOUT);

        // ── الگوی تاب‌آوری دیواره محافظ (Bulkhead Resilience Pattern) ──────────
        // برای جلوگیری از مصرف تمامی ورکرهای وب توسط سشن‌های انتظار طولانی چت
        $bulkheadKey = 'bulkhead:active_polls';
        $bulkheadLimit = (int)(is_numeric(config('app.websocket.bulkhead_limit', 500)) ? config('app.websocket.bulkhead_limit', 500) : 500); // ارتقای ظرفیت سازمانی جهت پشتیبانی از هزاران کاربر فعال موبایل

        // FIX-T29-04 (دور ۴ — سقف bulkhead): قبلاً INCR/DECR دو فرمان جدا بودند؛
        // انقضای TTL ۶۰ثانیه‌ای وسط پرواز، DECRِ بعدی را روی کلیدِ ناموجود اجرا
        // می‌کرد (شمارندهٔ منفی) و مسابقهٔ دو DECR هم‌زمان drift می‌ساخت. اکنون
        // اتصال + مقایسه با سقف + مسلح‌کردن TTL در «یک اسکریپت Lua اتمیک» است؛
        // رهاسازی هم با کف‌گیر صفر — شمارنده هرگز منفی نمی‌شود. مقدار سقف همچنان
        // از app.websocket.bulkhead_limit خوانده می‌شود؛ ⚠️ هشدار قانون ۱۱: این
        // سقف باید ≈ pm.max_children استخر FPM تنظیم شود، نه ظرفیت کل کاربران —
        // عدد بزرگ‌تر از استخر ورکر، ورکرها را محافظت نمی‌کند.
        $redisAvailable = false;
        try {
            if ($this->redis->isAvailable()) {
                $this->redis->ping();
                $redisAvailable = true;
            }
        } catch (\Throwable $e) {}

        $bulkheadTracked = false;
        if ($redisAvailable) {
            $bulkheadTracked = $this->acquireBulkheadSlot($bulkheadKey, $bulkheadLimit);
            if (!$bulkheadTracked) {
                $this->logger->warning('websocket.bulkhead_limit_reached', [
                    'limit' => $bulkheadLimit
                ]);
                return [
                    'ok' => true,
                    'messages' => [],
                    'count' => 0,
                    'bulkhead_limited' => true,
                    'message' => 'ظرفیت اتصال به چت در حال حاضر پر است. لطفا چند لحظه بعد تلاش کنید.'
                ];
            }
        }

        try {
            // Health Check: اگر Redis down باشد → DB fallback
            $redisDown = !$redisAvailable;
            if (!$redisAvailable) {
                $this->logger->warning('websocket.redis_down_polling_db_fallback', ['error' => 'Redis connection failed before polling']);
            }

            if ($redisDown) {
                return $this->pollFromDatabase($userId, $lastMessageId, $timeout);
            }

            // ── آماده‌سازی ────────────────────────────────────────────────────────
            $rooms = $this->getUserRooms($userId);
            $rooms[] = "user:{$userId}";   // personal room — همیشه گوش می‌دهد
            $rooms = array_unique($rooms);

            // پردازش پیام‌های delayed قبل از شروع poll
            foreach ($rooms as $room) {
                $this->processDelayedMessages($room);
            }

            // ── بررسی اول (بدون انتظار) — اگر پیام از قبل موجود است ──────────────
            $messages = $this->collectMessages($rooms, $userId, $lastMessageId);
            if (!empty($messages)) {
                return $this->respondWithMessages($messages, $userId);
            }

            // ── BLPOP روی personal queue — بدون busy-wait ─────────────────────────
            // BLPOP فقط یک کلید را block می‌کند و CPU را آزاد می‌گذارد.
            // وقتی پیامی می‌رسد Redis بلافاصله PHP را بیدار می‌کند.
            $personalQueueKey = self::QUEUE_PREFIX . "user:{$userId}";
            // FIX-R36-W3 (F-A11-17): لیست «در انتقال» — قبلاً BLPOP (حذف) و
            // lPush (بازگردانی) دو فرمانِ جدا بودند؛ مرگِ ورکر بین این دو → پیام
            // از صف حذف‌شده و دیگر سرو نمی‌شد. اکنون: (۱) در شروع هر poll هر
            // پیامِ معلق در processing با LMOVE اتمیک به صف شخصی برمی‌گردد؛
            // (۲) بیدارشدن با BLMOVE اتمیک به processing است؛ (۳) بازگردانی
            // فوری با LMOVE اتمیک — هر سانحهٔ بین این دو فقط «معلقیت در
            // processing» است، نه گم‌شدگی.
            $processingKey = self::QUEUE_PREFIX . self::PROCESSING_SUFFIX . "user:{$userId}";
            try {
                $recoveredCount = 0;
                while ($recoveredCount < self::MAX_MESSAGES_PER_POLL) {
                    $recovered = $this->redis->lMove($processingKey, $personalQueueKey, 'LEFT', 'LEFT');
                    if ($recovered === false || $recovered === null) break;
                    $recoveredCount++;
                }
                if ($recoveredCount > 0) {
                    $this->logger->info('websocket.processing_recovered', [
                        'user_id' => $userId,
                        'recovered' => $recoveredCount,
                    ]);
                }

                // BLMOVE: منتظر ماندن تا $timeout ثانیه — اگر پیامی آمد اتمیک به
                // processing منتقل می‌شود (دیگر «حذف‌شده» نیست)
                $blResult = $this->redis->blMove($personalQueueKey, $processingKey, 'LEFT', 'LEFT', (int) $timeout);

                if (!empty($blResult) && is_string($blResult)) {
                    // بازگردانیِ فوری به صف شخصی (اتمیک) تا getQueueMessages بخواند
                    // (از چپ برمی‌گردیم تا ترتیب حفظ شود)
                    $this->redis->lMove($processingKey, $personalQueueKey, 'LEFT', 'LEFT');

                    $messages = $this->collectMessages($rooms, $userId, $lastMessageId);
                    if (!empty($messages)) {
                        return $this->respondWithMessages($messages, $userId);
                    }

                    // FIX-T29-04 (دور ۴ — مصرف واقعی صف و شکستن حلقهٔ poll سریع):
                    // بیدارشدن بدون هیچ پیام قابل‌تحویل یعنی سرِ صف شخصی «قبلاً
                    // تحویل‌شده» (مطابق مکان‌نما) یا «منقضی» است. قبلاً همین پاسخ
                    // timeout:true بلافاصله برمی‌گشت در حالی که پیام در صف می‌ماند
                    // ⇒ کلاینت بی‌درنگ reconnect می‌کرد و تا انقضای یک‌ساعته در
                    // حلقهٔ polling پرسرعت می‌افتاد. اکنون چنین ورودی‌هایی «واقعاً
                    // مصرف» می‌شوند (نمونهٔ پایدارشان در realtime_messages و
                    // صف اتاق باقی است) تا BLMOVE poll بعدی واقعاً بلاک شود.
                    $this->drainUndeliverablePersonal(
                        $personalQueueKey,
                        $lastMessageId,
                        $this->getRoomCursor($userId, "user:{$userId}")
                    );
                }
            } catch (\Throwable $e) {
                // BLMOVE/LMOVE پشتیبانی نشد (Redis < 6.2) → fallback به polling
                $this->logger->warning('websocket.blpop_failed_fallback', ['error' => $e->getMessage()]);
                return $this->fallbackPolling($rooms, $lastMessageId, $timeout, $userId);
            }

            // ── Timeout — هیچ پیامی نیامد ─────────────────────────────────────────
            return [
                'ok'       => true,
                'messages' => [],
                'count'    => 0,
                'timeout'  => true,
            ];
        } finally {
            if ($bulkheadTracked) {
                $this->releaseBulkheadSlot($bulkheadKey);
            }
        }
    }

    /**
     * جمع‌آوری پیام‌های موجود در تمام roomها (بدون انتظار)
     *
     * FIX-T29-04 (دور ۴): مکان‌نمای مستقل هر اتاق از hash سرور خوانده می‌شود و
     * پس از تحویلِ موفق، با respondWithMessages جلو برده می‌شود.
     */
    /** @param list<string> $rooms
     *  @return list<mixed> */
    private function collectMessages(array $rooms, int $userId, ?string $lastMessageId): array
    {
        $messages = [];
        foreach ($rooms as $room) {
            $roomMessages = $this->getQueueMessages($room, $lastMessageId, $this->getRoomCursor($userId, $room));
            // 🛡️ FIX-T29-15b (دور ۱۱ — سند T29-15): «اتاق task:{id} برای سازنده
            // یا هر مجری باز است و پیام‌های آن بین مجریان مشترک می‌ماند» —
            // مجری A نباید پیام مجری B را ببیند. پیام مجری فقط برای خودش و
            // سازندهٔ تسک دیده می‌شود؛ پیام سازنده و پیام سیستمی برای همه.
            if ($roomMessages !== [] && str_starts_with($room, 'task:')) {
                $roomMessages = $this->filterTaskRoomMessagesForUser($room, $roomMessages, $userId);
            }
            if (!empty($roomMessages)) {
                $messages = array_merge($messages, $roomMessages);
            }
        }
        return $messages;
    }

    /**
     * 🛡️ FIX-T29-15b: جداسازی پیام‌های اتاق task بین مجریان.
     *
     * @param array<int, mixed> $messages
     * @return array<int, mixed>
     */
    private function filterTaskRoomMessagesForUser(string $room, array $messages, int $userId): array
    {
        $taskId = (int)substr($room, strlen('task:'));
        $creatorId = $this->getTaskRoomCreatorId($taskId);

        // خودِ سازنده همهٔ پیام‌ها را می‌بیند (مدیر تسک).
        if ($creatorId !== null && $userId === $creatorId) {
            return $messages;
        }

        $kept = [];
        foreach ($messages as $msg) {
            if (!is_array($msg)) {
                continue; // ورودی مخرب/نامعتبر — نه پیام، نه نشت
            }
            $sender = str_value($msg['sender'] ?? '');
            if ($sender === '') {
                // پیام سیستمی/بدون فرستنده — برای همه.
                $kept[] = $msg;
                continue;
            }
            $senderId = (int)$sender;
            if ($senderId === $userId) {
                // پیام خودِ کاربر.
                $kept[] = $msg;
                continue;
            }
            if ($creatorId !== null && $senderId === $creatorId) {
                // پیام سازندهٔ تسک — برای همهٔ مجریان.
                $kept[] = $msg;
                continue;
            }
            // پیام مجریِ دیگر — drop (نشت بین مجریان حذف شد).
        }
        return $kept;
    }

    /** @return int|null شناسهٔ سازندهٔ تسک، یا null در خطا/نامعلوم */
    private function getTaskRoomCreatorId(int $taskId): ?int
    {
        // کشِ درون-درخواستی — longPoll در حلقهٔ خود بارها collect می‌کند.
        if (array_key_exists($taskId, $this->taskCreatorCache)) {
            return $this->taskCreatorCache[$taskId];
        }
        $creatorId = null;
        try {
            $row = $this->db->query(
                "SELECT creator_id FROM social_tasks WHERE id = ? LIMIT 1",
                [$taskId]
            )->fetch();
            if ($row instanceof \stdClass && isset($row->creator_id)) {
                $creatorId = (int)$row->creator_id;
            }
        } catch (\Throwable $e) {
            $this->logger->error('websocket.task_creator_lookup_failed', ['task_id' => $taskId]);
        }
        $this->taskCreatorCache[$taskId] = $creatorId;
        return $creatorId;
    }

    /**
     * Fallback polling برای زمانی که BLPOP در دسترس نیست
     * timeout کوتاه (max 20s) و interval 0.5s
     */
    /** @param list<string> $rooms
     *  @return array<string, mixed> */
    private function fallbackPolling(array $rooms, ?string $lastMessageId, int $timeout, int $userId = 0): array
    {
        $endTime = time() + $timeout;
        while (time() < $endTime) {
            $messages = $this->collectMessages($rooms, $userId, $lastMessageId);
            if (!empty($messages)) {
                if ($userId > 0) {
                    return $this->respondWithMessages($messages, $userId);
                }
                return [
                    'ok'       => true,
                    'messages' => array_slice($messages, 0, self::MAX_MESSAGES_PER_POLL),
                    'count'    => count($messages),
                ];
            }
            usleep(self::POLL_INTERVAL); // 0.5s
        }
        return ['ok' => true, 'messages' => [], 'count' => 0, 'timeout' => true];
    }

    /**
     * DB-based Polling Fallback (when Redis is down)
     */
    /** @return array<string, mixed> */
    private function pollFromDatabase(int $userId, ?string $lastMessageId = null, int $timeout = self::POLL_TIMEOUT): array
    {
        $startTime = time();
        $endTime = $startTime + $timeout;

        while (time() < $endTime) {
            // 🔐 SECURITY + PERF FIX: without Redis we cannot know which order/task/dispute
            // rooms this user joined, so the old query (room LIKE 'order:%' ...) returned
            // EVERY user's order/task/admin messages — a data leak and an unbounded scan.
            // Fail-closed: in DB fallback we serve only the user's own personal room. Room
            // messages resume normally once Redis recovers (they are persisted in the table).
            $query = "SELECT id, payload FROM realtime_messages WHERE room = ? AND expires_at > NOW() ORDER BY id DESC LIMIT " . self::MAX_MESSAGES_PER_POLL;
            $params = ["user:{$userId}"];

            try {
                $rows = $this->db->query($query, $params)->fetchAll() ?: [];
                $messages = [];
                if (is_array($rows)) {
                    // Rows are newest-first; collect until we reach the last seen id.
                    foreach ($rows as $row) {
                        $msg = (array)(json_decode($row->payload, true) ?? []);
                        if (!$msg || !isset($msg['id'])) {
                            continue;
                        }
                        if ($lastMessageId && $msg['id'] === $lastMessageId) {
                            break;
                        }
                        $messages[] = $msg;
                    }
                    $messages = array_reverse($messages); // oldest first
                }

                if (!empty($messages)) {
                    return [
                        'ok' => true,
                        'messages' => array_slice($messages, 0, self::MAX_MESSAGES_PER_POLL),
                        'count' => count($messages),
                        'fallback' => true
                    ];
                }
            } catch (\Throwable $e) {
                $this->logger->error('websocket.poll_db_failed', ['error' => $e->getMessage()]);
                break;
            }

            usleep(self::POLL_INTERVAL);
        }

        return [
            'ok' => true,
            'messages' => [],
            'count' => 0,
            'timeout' => true,
            'fallback' => true
        ];
    }

    /**
     * Get messages from queue since lastMessageId (client cursor) or the
     * server-side per-room cursor — whichever appears first in the
     * newest-first scan.
     *
     * FIX-T29-04 (دور ۴): $roomCursor مکان‌نمای مستقل سرور برای همین اتاق است؛
     * با توقف در «اولین» مارکرِ یافت‌شده، تکرارِ تحویلِ پیام‌های اتاق‌هایی که
     * مکان‌نمای کلاینت در آن‌ها وجود ندارد حذف می‌شود.
     */
    /** @return list<mixed> */
    private function getQueueMessages(string $room, ?string $lastMessageId = null, ?string $roomCursor = null): array
    {
        $queueKey = self::QUEUE_PREFIX . $room;
        $messages = [];

        // FIX-R36-W3 (F-A11-18): اسکن position-based صفحه‌بندی‌شده تا رسیدن به
        // lastMessageId — قبلاً پنجرهٔ ثابت LRANGE 0..49 بود و backlog بزرگ‌تر
        // از ۵۰ یعنی lastMessageId هرگز داخل پنجره نمی‌آمد و پیام‌های پشتِ
        // پنجره تا انقضا سرو نمی‌شدند. سقف اسکن = سقف نگهداری LTRIM صف؛
        // فراخوان‌ها خودشان خروجی را به MAX_MESSAGES_PER_POLL می‌بُرند.
        $queueLength = (int) $this->redis->lLen($queueKey);
        $scanLimit = min($queueLength, self::MAX_QUEUE_SCAN);
        $chunk = 200;

        for ($offset = 0; $offset < $scanLimit; $offset += $chunk) {
            $entries = $this->redis->lRange($queueKey, $offset, min($offset + $chunk, $scanLimit) - 1);
            if (!is_array($entries) || $entries === []) {
                break;
            }

            $foundCursor = false;
            foreach ($entries as $msgJson) {
                $msg = (array)(json_decode($msgJson, true) ?? []);
                $msgId = str_value($msg['id'] ?? ''); // 🛡️ R76/PHPStan: cast ایمن mixed→string

                // ✅ Stop at the first cursor marker (client's or this room's own)
                if ($lastMessageId !== null && $lastMessageId !== '' && $msgId === $lastMessageId) {
                    $foundCursor = true;
                    break;
                }
                if ($roomCursor !== null && $roomCursor !== '' && $msgId === $roomCursor) {
                    $foundCursor = true;
                    break;
                }

                if (isset($msg['expires_at']) && strtotime((string)(is_scalar($msg['expires_at']) ? $msg['expires_at'] : '')) > time()) {
                    $messages[] = $msg;
                }
            }

            if ($foundCursor) {
                break;
            }
            if (count($entries) < $chunk) {
                break; // انتهای لیست رسید
            }
        }

        return array_reverse($messages); // Oldest first
    }

    // ──────────────────────────────────────────────────────────────────────────
    // FIX-T29-04 (دور ۴) — مکان‌نمای مستقل هر اتاق + مصرف واقعی صف شخصی
    // ──────────────────────────────────────────────────────────────────────────

    /** آخرین id تحویل‌شدهٔ این کاربر برای این اتاق (null = بدون مکان‌نمای سرور) */
    private function getRoomCursor(int $userId, string $room): ?string
    {
        try {
            $cursor = $this->redis->hGet(self::CURSOR_PREFIX . $userId, $room);
            return is_string($cursor) && $cursor !== '' ? $cursor : null;
        } catch (\Throwable $e) {
            return null; // مکان‌نما حیاتی نیست — فقدانش فقط یعنی اسکن قدیمی‌تر
        }
    }

    /**
     * پیش‌بردن مکان‌نمای هر اتاق تا «جدیدترین» id تحویل‌شده در همین پاسخ.
     * $deliveredOldestFirst خروجی برش‌خوردهٔ واقعی (array_slice) است تا
     * پیام‌های فراتر از سقف پاسخ در poll بعدی دوباره تحویل شوند.
     */
    /** @param list<mixed> $deliveredOldestFirst */
    private function advanceRoomCursors(int $userId, array $deliveredOldestFirst): void
    {
        $latestPerRoom = [];
        foreach ($deliveredOldestFirst as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $room = $msg['room'] ?? null;
            $id = $msg['id'] ?? null;
            if (is_string($room) && $room !== '' && is_string($id) && $id !== '') {
                $latestPerRoom[$room] = $id; // قدیمی‌تر→جدیدتر: آخرینِ هر اتاق می‌ماند
            }
        }

        foreach ($latestPerRoom as $room => $id) {
            try {
                $this->redis->hSet(self::CURSOR_PREFIX . $userId, $room, $id);
                $this->redis->expire(self::CURSOR_PREFIX . $userId, self::MESSAGE_RETENTION);
            } catch (\Throwable $e) {
                // مکان‌نما بهینه‌سازی است، نه صحت — شکستش فقط تکرار قدیمی می‌سازد نه گم‌شدگی
            }
        }
    }

    /**
     * ساخت پاسخ موفق + پیش‌بردن مکان‌نماها با همان برشی که واقعاً برمی‌گردد.
     *
     * @param list<mixed> $messages
     * @return array<string, mixed>
     */
    private function respondWithMessages(array $messages, int $userId): array
    {
        $delivered = array_slice($messages, 0, self::MAX_MESSAGES_PER_POLL);
        if ($userId > 0) {
            $this->advanceRoomCursors($userId, $delivered);
        }
        return [
            'ok'       => true,
            'messages' => $delivered,
            'count'    => count($delivered),
        ];
    }

    /**
     * مصرف واقعی ورودی‌های غیرقابل‌تحویل سرِ صف شخصی (wake channel).
     *
     * ورودی «غیرقابل‌تحویل»: id آن مطابق مکان‌نمای کلاینت یا مکان‌نمای سرور
     * (قبلاً تحویل شده) یا منقضی یا ناخوانا است. چنین ورودی‌ای فقط بیدارکنندهٔ
     * BLMOVE است و اگر در صف بماند، هر poll بعدی بی‌درنگ بیدار می‌شود ⇒ حلقهٔ
     * polling پرسرعت تا انقضای یک‌ساعته (یافتهٔ T29-04). نمونهٔ پایدار پیام در
     * جدول realtime_messages و صف اتاق باقی می‌ماند؛ مصرفِ این نسخه گم‌شدگی
     * نمی‌سازد. اولین ورودیِ «قابل‌تحویل» برگردانده می‌شود و حلقه می‌ایستد.
     *
     * @return int تعداد ورودی مصرف‌شده
     */
    private function drainUndeliverablePersonal(string $personalQueueKey, ?string $lastMessageId, ?string $personalRoomCursor): int
    {
        $drained = 0;
        while ($drained < self::MAX_MESSAGES_PER_POLL) {
            try {
                $raw = $this->redis->lPop($personalQueueKey);
            } catch (\Throwable $e) {
                break;
            }
            if (!is_string($raw) || $raw === '') {
                break; // صف خالی
            }

            $msg = json_decode($raw, true);
            $msgId = is_array($msg) ? (string)($msg['id'] ?? '') : '';

            $expired = is_array($msg)
                && isset($msg['expires_at'])
                && strtotime((string)(is_scalar($msg['expires_at']) ? $msg['expires_at'] : '')) <= time();

            $alreadyDelivered = $msgId !== ''
                && (($lastMessageId !== null && $lastMessageId !== '' && $msgId === $lastMessageId)
                    || ($personalRoomCursor !== null && $personalRoomCursor !== '' && $msgId === $personalRoomCursor));

            if ($alreadyDelivered || $expired || $msgId === '') {
                $drained++;
                continue;
            }

            // قابل‌تحویل — برنگردان هم‌تراز با قبل نمی‌شود؛ همان‌جا برگردان تا
            // poll بعدی از طریق collectMessages آن را بدهد
            try {
                $this->redis->lPush($personalQueueKey, $raw);
            } catch (\Throwable $e) {
                // صف شخصی فقط wake channel است — نمونهٔ پایدار در DB هست
            }
            break;
        }

        if ($drained > 0) {
            $this->logger->info('websocket.personal_undeliverable_drained', ['drained' => $drained]);
        }
        return $drained;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // FIX-T29-04 (دور ۴) — دیوارهٔ محافظ اتمیک
    // ──────────────────────────────────────────────────────────────────────────

    private const BULKHEAD_ACQUIRE_LUA = <<<'LUA'
local v = redis.call('INCR', KEYS[1])
if v == 1 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
end
if v > tonumber(ARGV[2]) then
    redis.call('DECR', KEYS[1])
    return -1
end
return v
LUA;

    private const BULKHEAD_RELEASE_LUA = <<<'LUA'
local v = redis.call('DECR', KEYS[1])
if v < 0 then
    redis.call('SET', KEYS[1], '0')
    redis.call('EXPIRE', KEYS[1], ARGV[1])
end
return v
LUA;

    /**
     * اتصال اتمیک شمارندهٔ bulkhead: INCR + مسلح‌کردن TTL در اولین ساخت +
     * مقایسه با سقف + برگرداندن در صورت عبور — همه در یک اسکریپت Lua تا
     * مسابقهٔ INCR/DECR موازی و drift منفی شمارنده (TTL وسط پرواز) حذف شود.
     * true = اسلات گرفته شد؛ false = ظرفیت پر است (شمارنده دست‌نخورده بازگشته).
     */
    private function acquireBulkheadSlot(string $key, int $limit): bool
    {
        try {
            $result = $this->redis->eval(
                self::BULKHEAD_ACQUIRE_LUA,
                [$key, (string)60, (string)$limit],
                1
            );
            return int_value($result) >= 0;
        } catch (\Throwable $e) {
            // شکست شمارش = fail-open (همان رفتار قدیمی در خطای redis)
            return true;
        }
    }

    /** رهاسازی اتمیک اسلات bulkhead با کف‌گیر صفر (بدون drift منفی پس از TTL). */
    private function releaseBulkheadSlot(string $key): void
    {
        try {
            $this->redis->eval(self::BULKHEAD_RELEASE_LUA, [$key, (string)60], 1);
        } catch (\Throwable $e) {
            // TTL اضطراری ۶۰ثانیه‌ای خودش نشتی را شست‌وشو می‌دهد
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Presence Tracking
    // ──────────────────────────────────────────────────────────────────────────

    

    /**
     * Check if user is online
     */
    public function isOnline(int $userId): bool
    {
        try {
            // phpredis `exists` returns an int (count of existing keys), not bool.
            // Under strict_types, returning it directly from a bool-typed method
            // throws a TypeError that the catch block silently swallowed —
            // making every user appear offline. Cast explicitly.
            return (bool)$this->redis->exists(self::PRESENCE_PREFIX . $userId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Get online users in room
     */
    /** @return list<int> */
    public function getOnlineInRoom(string $room): array
    {
        $members = $this->getRoomMembers($room);
        $online = [];

        foreach ($members as $userId) {
            if ($this->isOnline($userId)) {
                $online[] = $userId;
            }
        }

        return $online;
    }

    /**
     * Get online count
     */
    public function getOnlineCount(): int
    {
        try {
            $pattern = self::PRESENCE_PREFIX . '*';
            // ✅ Using scanKeys() instead of keys() for performance
            $keys = $this->redis->scanKeys($pattern);
            return count($keys);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    

    // ──────────────────────────────────────────────────────────────────────────
    // Notification Helpers
    // ──────────────────────────────────────────────────────────────────────────

    

    

    /**
     * Notify order status changed
     */
    

    

    /**
     * Notify dispute opened
     */
    

    

    

    

    // ──────────────────────────────────────────────────────────────────────────
    // Maintenance
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Clean up expired messages from database (Called via cron)
     */
    public function cleanupExpiredMessages(): int
    {
        return (int)$this->db->execute(
            "DELETE FROM realtime_messages WHERE expires_at < NOW()"
        );
    }

    /**
     * Batch process delayed messages for all rooms (call this periodically)
     */
    public function processAllDelayedMessages(): int
    {
        $totalProcessed = 0;
        $pattern = self::DELAYED_QUEUE_PREFIX . '*';
        // 🚀 PROD SAFETY FIX: KEYS is O(N) and blocks the entire Redis server. Use a
        // non-blocking SCAN cursor instead (same approach as getStats()).
        // X129-fix: فراخوانی قبلی با امضای redis-cli (MATCH/COUNT به‌صورت آرگومان
        // رشته‌ای) از طریق __call به phpredis می‌رسید و ArgumentCountError می‌داد
        // (کرش واقعی websocket_cleanup در failed_jobs). اکنون از scanKeys() خود wrapper
        // استفاده می‌شود که مرجع cursor و حلقهٔ امن دارد.
        $delayedKeys = $this->redis->scanKeys($pattern);

        foreach ($delayedKeys as $delayedKey) {
            $room = str_replace(self::DELAYED_QUEUE_PREFIX, '', $delayedKey);
            $this->processDelayedMessages($room);
            $totalProcessed++;
        }

        if ($totalProcessed > 0) {
            $this->logger->info('websocket.batch_processing', ['rooms_processed' => $totalProcessed]);
        }

        return $totalProcessed;
    }

    /** @return int */
    private function getPendingMessageCount(): int
    {
        /** @var object{count: int} $row */
        $row = $this->db->query("SELECT COUNT(*) as count FROM realtime_messages")->fetch();
        return (int)($row->count ?? 0);
    }

    /** @return array<string, mixed> */
    public function getStats(): array
    {
        $delayedPattern = self::DELAYED_QUEUE_PREFIX . '*';
        $delayedKeys = $this->redis->scanKeys($delayedPattern);

        $delayedCount = 0;
        foreach ($delayedKeys as $key) {
            $delayedCount += $this->redis->zCard($key);
        }

        $roomPattern = self::ROOM_PREFIX . '*:members';
        // X129-fix: همان اصلاح scan — به‌جای حلقهٔ شکسته، scanKeys()
        $roomKeys = $this->redis->scanKeys($roomPattern);

        return [
            'online_users' => $this->getOnlineCount(),
            'pending_messages' => $this->getPendingMessageCount(),
            'delayed_messages' => $delayedCount,
            'rooms' => count($roomKeys),
            'batch_size' => self::BATCH_SIZE,
            'delivery_delay' => self::DELIVERY_DELAY,
            'poll_timeout' => self::POLL_TIMEOUT
        ];
    }
}
