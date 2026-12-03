<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Contracts\LoggerInterface;
use App\Enums\ModuleContext;
use Core\Container;
use App\Services\Shared\IdempotencyService;

/**
 * InfluencerEventListeners - Centralized event handling for influencer domain
 * 
 * Decouples InfluencerService from WalletServiceInterface, NotificationService, XpService, 
 * ScoreService, and ReferralService by replacing direct method calls with event-driven handlers.
 * 
 * Dependencies are lazy-loaded via Container to avoid constructor bloat.
 */
/**
 * ⚠️ الگوی رسمی (A4): وابستگی‌های سنگین عمداً به‌صورت lazy از Container گرفته
 * می‌شوند (سازنده فقط Container/Logger) تا از چرخه‌ی رویدادی
 * (Event → Service → dispatch → Listener) جلوگیری شود.
 * مرجع: docs/architecture_and_standards.md §۶
 */

class InfluencerEventListeners
{
    private Container $container;
    private LoggerInterface $logger;
    private IdempotencyService $idempotencyService;

    public function __construct(Container $container, LoggerInterface $logger, IdempotencyService $idempotencyService) {
        $this->container = $container;
        $this->logger = $logger;
        $this->idempotencyService = $idempotencyService;
    }

    /**
     * Handle influencer.order_created event
     * 
     * Triggers:
     * - Wallet escrow handling (already done in service)
     * - Audit trail and notifications (via other handlers)
     */
    public function handleInfluencerOrderCreated(mixed $event): void
    {
        try {
            $data = $this->extractPayload($event);
            $influencerId = int_value($data['influencer_id'] ?? $data['influencer_user_id'] ?? 0);
            $customerId = int_value($data['customer_id'] ?? 0);

            if (!$influencerId || !$customerId) {
                $this->logger->warning('influencer.order_created event missing required fields', $data);
                return;
            }

            // Wallet invalidation
            $this->invalidateWalletCache($customerId);
            $this->invalidateWalletCache(int_value($data['influencer_user_id'] ?? 0) ?: null);

            // Notify influencer about the new advertising proposal
            if (!empty($data['influencer_user_id'])) {
                $this->notifyUser(
                    int_value($data['influencer_user_id']),
                    'پیشنهاد تبلیغاتی جدید',
                    "یک پیشنهاد تبلیغاتی جدید برای شما ثبت شده است. لطفاً جهت پذیرش یا رد آن به پنل خود مراجعه کنید."
                );
            }

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.handleInfluencerOrderCreated']);
            $this->logger->error('influencer.order_created handler failed', [
                'error' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }

    /**
     * Handle influencer.order_completed event
     * 
     * Triggers:
     * - XP award to customer
     * - Score reputation increase for influencer
     * - Wallet deposit for influencer payout
     * - User notifications
     */
    public function handleInfluencerOrderCompleted(mixed $event): void
    {
        try {
            $data = $this->extractPayload($event);
            $orderId = int_value($data['order_id'] ?? 0);
            $customerId = int_value($data['customer_id'] ?? 0);
            $influencerId = int_value($data['influencer_id'] ?? 0);
            $influencerUserId = int_value($data['influencer_user_id'] ?? 0);
            $influencerEarning = float_value($data['influencer_earning'] ?? 0);
            $currency = str_value($data['currency'] ?? 'irt');

            if (!$orderId || !$customerId || !$influencerId || !$influencerUserId) {
                $this->logger->warning('influencer.order_completed event missing required fields', $data);
                return;
            }

            // Award XP to customer — FIX-XP-SETTINGS: مقدار از تنظیمات پنل مدیریت
            // (→ تنظیمات → امتیازها) خوانده می‌شود؛ ۲ فقط fallback است.
            // 🛡️ FIX-R52-T25-17d (T25-17): (۱) elvis «?: 2» حذف شد — مقدار ۰
            // معتبر است و یعنی «XP خاموش»؛ قبلاً 0 falsy بود و به ۲ برمی‌گشت
            // (XpService خودش مقدار <= 0 را no-op می‌کند). (۲) ماژول ثبت از
            // YOUTUBE_TASKS به CONTENT تغییر کرد — همان ماژولی که RatingService
            // برای همین سفارش‌ها (story_order) به کار می‌برد؛ سنجش XP نباید زیر
            // ماژول بی‌ربط یوتیوب ثبت شود.
            $this->awardXp(
                $customerId,
                ModuleContext::CONTENT,
                float_value(setting('xp_influencer_order_complete', 2)),
                "influencer_order_{$orderId}"
            );

            // Increase influencer reputation score
            // 🛡️ FIX-R68-D1 (O-R67-1 — P3): producer واقعی (InfluencerCommandService::completeOrder)
            // مقدار تنظیم influencer_rep_complete_points را در کلید «points» می‌فرستد
            // (اثبات زندهٔ R67/R68: تنظیم=20 → payload="points":20)؛ کلید «reputation_points»
            // توسط هیچ تولیدکنندهٔ production ای فرستاده نمی‌شود (فقط تست قدیمی phase4)
            // ⇒ تنظیمات پنل ادمین بی‌اثر بود و همیشه پیش‌فرض ۵ اعمال می‌شد.
            // ترتیب: points (قرارداد فعلی) → reputation_points (سازگاری قدیمی) → 5
            $reputationPts = int_value($data['points'] ?? ($data['reputation_points'] ?? 5));
            $this->applyReputationDelta($influencerId, $reputationPts, 'order_completed', [
                'order_id' => $orderId,
            ]);

            // ── P0 FIX (موتور دوم payout حذف شد) ─────────────────────────────
            // پیش از این، این handler خودش درآمد اینفلوئنسر را با کلید
            // '{orderId}:influencer_deposit' واریز می‌کرد؛ در حالی که مسیر زنده‌ی
            // completeOrder پیش از انتشار همین رویداد، payout را از طریق
            // releaseInfluencerOrderFunds (اسکرو، با کلید influencer_payout_{id})
            // انجام داده است. دو موتور با دو کلید متفاوت = واریز دوبل به محض
            // اصلاح نام رویداد. این listener اکنون فقط اثرات جانبی غیرمالی
            // (XP، اعتبار، اعلان، کش) را انجام می‌دهد — پول فقط یک موتور دارد.

            // Invalidate caches
            $this->invalidateWalletCache($customerId);
            $this->invalidateWalletCache($influencerUserId);

            // Notify customer
            $this->notifyUser(
                $customerId,
                'سفارش تبلیغاتی مکمل شد',
                "سفارش شما توسط اینفلوئنسر مکمل شد."
            );

            // Notify influencer
            $this->notifyUser(
                $influencerUserId,
                'پرداخت سفارش',
                "درآمد سفارش #{$orderId} به کیف‌پول شما منتقل شد."
            );

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.handleInfluencerOrderCompleted']);
            $this->logger->error('influencer.order_completed handler failed', [
                'error' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }

    /**
     * Handle influencer.order_rejected event
     *
     * 🛡️ FIX-LISTENER-SINGLE-REFUND-PATH (P0 — pre-existing): این متد قبلاً
     * «خودش» به کیف پول مشتری واریز می‌کرد (depositToWallet با refund_amount از
     * payload)؛ اما مسیر canonical بازپرداخت همان InfluencerCommandService::
     * refundCustomer است که با حصار idempotency (IdempotencyKeys::storyRefund)
     * و اعلانِ خودِ مشتری اجرا می‌شود. با ثبت شدن این listener، واریز داخل
     * listener یعنی «بازپرداخت دوباره» در مسیر timeout که payload دارای
     * refund_amount است — حذف شد. اعلان مشتری هم تکراری بود (refundCustomer
     * ارسال می‌کند) — حذف شد. اعتبار باقی‌مانده:
     * جریمهٔ reputation اینفلوئنسر + اعلان اینفلوئنسر + invalidate کش کیف پول.
     */
    public function handleInfluencerOrderRejected(mixed $event): void
    {
        try {
            $data = $this->extractPayload($event);
            $orderId = int_value($data['order_id'] ?? 0);
            $customerId = int_value($data['customer_id'] ?? 0);
            $influencerId = int_value($data['influencer_id'] ?? 0);
            $influencerUserId = int_value($data['influencer_user_id'] ?? 0);
            $reason = str_value($data['reason'] ?? 'نامشخص');

            if (!$orderId || !$customerId) {
                $this->logger->warning('influencer.order_rejected event missing required fields', $data);
                return;
            }

            // Decrease influencer reputation
            // 🛡️ FIX-R68-D1 (O-R67-1 — P3): دو تولیدکننده برای این رویداد — ردِ دستی
            // (InfluencerCommandService rejectOrder) کلید «points» را امضادار می‌فرستد
            // (پیش‌فرض ‎−۳ از تنظیم influencer_rep_reject_points) و ردِ کرون (همان سرویس،
            // مسیر عدم‌پاسخ) کلید «reputation_penalty» را به‌صورت abs می‌فرستد. abs() هر دو
            // قرارداد را یکسان می‌کند؛ منفی‌سازی خط بعدی قرارداد «جریمهٔ همیشگی» را حفظ می‌کند.
            $reputationPenalty = abs(int_value($data['points'] ?? ($data['reputation_penalty'] ?? 3)));
            $this->applyReputationDelta($influencerId, -$reputationPenalty, 'order_rejected', [
                'order_id' => $orderId,
                'reason' => $reason,
            ]);

            // Invalidate caches
            $this->invalidateWalletCache($customerId);
            if ($influencerUserId) {
                $this->invalidateWalletCache($influencerUserId);
            }

            // اعلان مشتری: حذف شد — refundCustomer در InfluencerCommandService
            // هم‌زمان با بازگشت وجه، اعلان کامل با مبلغ و لینک کیف پول ارسال می‌کند
            // (FIX-INFLUENCER-REFUND-NOTIFY)؛ ارسال دوباره این‌جا فقط نوتیف تکراری می‌ساخت.

            // Notify influencer
            if ($influencerUserId) {
                // 🛡️ FIX-S18-10 (Low — S18-AUDIT): reason از payload رویداد وارد
                // متن اعلان می‌شود — مهارِ طول + حذفِ تگ در مرز (پیام اعلان نباید
                // حامل HTML/ورودیِ بی‌کران باشد؛ دفاعِ در-عمق مستقل از escapingِ ویو)
                $reason = mb_substr(strip_tags((string)$reason), 0, 500);
                $this->notifyUser(
                    $influencerUserId,
                    'سفارش رد شد',
                    "سفارش #{$orderId} رد شد. دلیل: {$reason}"
                );
            }

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.handleInfluencerOrderRejected']);
            $this->logger->error('influencer.order_rejected handler failed', [
                'error' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }

    /**
     * Handle influencer.order_accepted event — اعلان پذیرش سفارش به سفارش‌دهنده.
     * 🛡️ FIX-INFLUENCER-ACCEPT-NOTIFY (pre-existing): این رویداد در
     * InfluencerCommandService::respondToOrder ثبت می‌شد اما نه listener داشت و
     * نه اعلانی — سفارش‌دهنده‌ای که هزینه را پرداخت کرده بود از شروع کار
     * اینفلوئنسر بی‌خبر می‌ماند.
     */
    public function handleInfluencerOrderAccepted(mixed $event): void
    {
        try {
            $data = $this->extractPayload($event);
            $orderId = int_value($data['order_id'] ?? 0);
            $customerId = int_value($data['customer_id'] ?? 0);
            $influencerUserId = int_value($data['influencer_user_id'] ?? 0);

            if (!$orderId || !$customerId) {
                $this->logger->warning('influencer.order_accepted event missing required fields', $data);
                return;
            }

            $this->notifyUser(
                $customerId,
                'سفارش شما پذیرفته شد ✅',
                "اینفلوئنسر سفارش #{$orderId} شما را پذیرفت. کار روی سفارش آغاز شده است."
            );
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.handleInfluencerOrderAccepted']);
            $this->logger->error('influencer.order_accepted handler failed', [
                'error' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }

    /**
     * Handle influencer.order_refunded event
     * 
     * Triggers:
     * - Partial or full refund to customer
     * - User notifications
     */
    public function handleInfluencerOrderRefunded(mixed $event): void
    {
        try {
            $data = $this->extractPayload($event);
            $orderId = int_value($data['order_id'] ?? 0);
            $customerId = int_value($data['customer_id'] ?? 0);
            // FIX-C64 (یافتهٔ ۶۴): مبلغ بازپرداخت دیگر float نیست — قبلاً float_value
            // و مقایسهٔ شناور ‎>0 و سپس (string)$amount به deposit منتقل می‌شد؛
            // float→string می‌تواند نماد علمی/از‌دست‌رفتنِ دقتِ زیر-مقیاس بسازد.
            // اکنون decimal-string سخت‌گیرانه (هم‌سو با Money::fromString).
            $refundRaw = $data['refund_amount'] ?? '0';
            $refundAmount = is_scalar($refundRaw) && is_numeric((string)$refundRaw)
                ? (string)$refundRaw
                : '0';
            $currency = str_value($data['currency'] ?? 'irt');

            if (!$orderId || !$customerId) {
                $this->logger->warning('influencer.order_refunded event missing required fields', $data);
                return;
            }

            // P0-22: اگر بازپرداخت از مسیر اسکرو انجام شده (settled_via_escrow)،
            // پول قبلاً منتقل شده و این‌جا فقط اثرات جانبی (کش/اعلان) اجرا می‌شود.
            if (!empty($data['settled_via_escrow'])) {
                $refundAmount = '0';
            }

            // Refund to customer — مقایسهٔ دقیق BCMath به‌جای مقایسهٔ شناور
            if (bccomp($refundAmount, '0', 8) === 1) {
                $this->depositToWallet(
                    $customerId,
                    $refundAmount,
                    $currency,
                    [
                        'type' => 'influencer_order_refund',
                        'description' => "بازپرداخت سفارش #$orderId",
                        'order_id' => $orderId,
                        // P0-22 هم‌راستاسازی: همان کلیدی که شاخه‌ی deposit مستقیمِ
                        // refundOrder استفاده می‌کند — یک عملیات، یک کلید، یک حصار.
                        'idempotency_key' => \App\Services\Shared\IdempotencyKeys::storyRefund($orderId),
                    ]
                );
            }

            // Invalidate cache
            $this->invalidateWalletCache($customerId);

            // Notify customer
            $this->notifyUser(
                $customerId,
                'بازپرداخت سفارش',
                "مبلغ بازپرداختی به کیف‌پول شما منتقل شد."
            );

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.handleInfluencerOrderRefunded']);
            $this->logger->error('influencer.order_refunded handler failed', [
                'error' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }

    /**
     * Handle influencer.profile_verified event
     * 
     * Triggers:
     * - Bonus XP award
     * - User notification
     */
    public function handleInfluencerProfileVerified(mixed $event): void
    {
        try {
            $data = $this->extractPayload($event);
            $userId = int_value($data['user_id'] ?? 0);

            if (!$userId) {
                $this->logger->warning('influencer.profile_verified event missing user_id', $data);
                return;
            }

            // Award verification bonus XP — FIX-XP-SETTINGS: مقدار از تنظیمات
            // پنل مدیریت خوانده می‌شود؛ ۵ فقط fallback است.
            // R30 FIX: کلید ایدمپوتنسی باید per-user باشد (الگوی influencer_order_{orderId});
            // کلید سراسری «influencer_verified» به score_idemp:influencer_verified نگاشت
            // می‌شد و فقط اولین کاربرِ هر پنجرهٔ ۷روزهٔ Redis صاحب XP می‌شد.
            // 🛡️ FIX-R52-T25-17d: هم‌الگوی order_complete — بدون elvis (0 = خاموش)
            // و ماژول CONTENT به‌جای YOUTUBE_TASKS.
            $this->awardXp(
                $userId,
                ModuleContext::CONTENT,
                float_value(setting('xp_influencer_verified', 5)),
                "influencer_verified_{$userId}"
            );

            // Notify user
            $this->notifyUser(
                $userId,
                'تایید پروفایل اینفلوئنسر',
                "پروفایل اینفلوئنسری شما تایید شد. اکنون می‌توانید سفارشات دریافت کنید."
            );

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.handleInfluencerProfileVerified']);
            $this->logger->error('influencer.profile_verified handler failed', [
                'error' => $e->getMessage(),
                'event' => $event,
            ]);
        }
    }

    // ========== HELPER METHODS ==========

    /**
     * Award XP to a user
     */
    private function awardXp(int $userId, ModuleContext $context, float $amount, string $idempotencyKey): void
    {
        try {
            $userService = $this->container->make('App\Services\User\UserService');
            $user = $userService->findById($userId);

            if (!$user) {
                return;
            }

            $userIdVal = (int)($user->id ?? $userId);
            $xpService = $this->container->make('App\Services\Gamification\XpService');
            $xpService->award($userIdVal, $context, $amount, $idempotencyKey);

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.awardXp']);
            $this->logger->warning('XP award failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Apply reputation delta to influencer profile
     *
     * @param array<string, mixed> $metadata
     */
    private function applyReputationDelta(int $profileId, int $delta, string $reason, array $metadata = []): void
    {
        try {
            $scoreService = $this->container->make('App\Services\ScoreService');
            // FIX-R36-W3 (F-A19e-04): idemKey per-action (الگوی WithdrawalListener:129 /
            // TaskCompletedListener:89) — پیش‌تر applyDelta بدون کلید ایدمپوتنسی صدا
            // می‌شد؛ در تحویل at-least-once/بازپخش outbox، دلتای اعتبار (+N/−N) چندبار
            // اعمال می‌شد. کلید قطعی از (action, order_id)؛ بدون order_id از
            // (profile, action, |delta|) تا همچنان deterministc بماند.
            $orderId = int_value($metadata['order_id'] ?? 0);
            $idemKey = $orderId > 0
                ? 'influencer_order_' . $reason . '_' . $orderId
                : 'influencer_order_' . $reason . '_' . $profileId . '_' . abs($delta);
            $scoreService->applyDelta('profile', $profileId, 'reputation', $delta, $reason, $metadata, $idemKey);

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.applyReputationDelta']);
            $this->logger->warning('reputation score update failed', [
                'profile_id' => $profileId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deposit to wallet
     *
     * FIX-C64 (یافتهٔ ۶۴): مبلغ، decimal-string سخت‌گیرانه است (نه float) —
     * مقدار غیر-عددی هرگز به لجر نمی‌رسد (با Money::fromString هم‌راستا).
     *
     * @param array<string, mixed> $metadata
     */
    private function depositToWallet(int $userId, string $amount, string $currency, array $metadata = []): void
    {
        if (!is_numeric($amount) || bccomp($amount, '0', 8) !== 1) {
            $this->logger->warning('influencer.deposit invalid_amount', ['user_id' => $userId, 'amount' => $amount]);
            return;
        }
        try {
            $walletService = $this->container->make('App\Contracts\WalletServiceInterface');

            $outbox = null;
            try {
                $outbox = $this->container->make(\App\Services\OutboxService::class);
            } catch (\Throwable $e) {
                \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.depositToWallet']);
                // no outbox available
            }

            $aggregateValue = $metadata['order_id'] ?? $userId;
            $aggId = is_int($aggregateValue) || is_string($aggregateValue) ? $aggregateValue : $userId;
            // P0 FIX: اگر caller کلید idempotency صریح داده باشد، همان مبنا است؛
            // بازنویسی بی‌قیدوشرط کلید باعث می‌شد دو مسیر مالیِ یک عملیات واحد
            // (مثلاً refundOrder مستقیم و مسیر رویدادیِ همان refund) کلیدهای
            // متفاوت بسازند و حصار UNIQUE بی‌اثر شود. ضمناً کلید پیش‌فرض قدیمی
            // '{orderId}:influencer_deposit' بین payout و refund همان سفارش هم
            // مشترک بود (برخورد کلید بین دو کاربر متفاوت).
            $providedKey = $metadata['idempotency_key'] ?? null;
            $idemKey = is_string($providedKey) && $providedKey !== ''
                ? $providedKey
                : (($metadata['order_id'] ?? $userId) . ':influencer_deposit');
            $payload = [
                'user_id' => $userId,
                'amount' => (string)$amount,
                'currency' => $currency,
                'metadata' => array_merge($metadata, ['idempotency_key' => $idemKey]),
            ];

            if ($outbox) {
                $ok = $outbox->record('influencer', $aggId, 'wallet.deposit.requested', $payload);
                if (empty($ok)) {
                    $this->logger->error('influencer.deposit outbox record failed', ['user_id' => $userId, 'amount' => $amount]);
                }
                return;
            }

            $result = $this->idempotencyService->executeWithTransaction(
                'wallet.deposit',
                $userId,
                $payload,
                function () use ($walletService, $userId, $amount, $currency, $payload) {
                    return $walletService->deposit($userId, (string)$amount, $currency, $payload['metadata']);
                },
                (is_string($payload['metadata']['idempotency_key'] ?? null) ? $payload['metadata']['idempotency_key'] : null)
            );

            if (empty($result['success'])) {
                $this->logger->error('wallet deposit failed', [
                    'user_id' => $userId,
                    'amount' => $amount,
                    'error' => $result['message'] ?? 'Unknown error',
                ]);
            }

        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.depositToWallet']);
            $this->logger->error('wallet deposit exception', [
                'user_id' => $userId,
                'amount' => $amount,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Invalidate wallet cache for a user
     */
    /** @return array<string, mixed> */
    private function extractPayload(mixed $event): array
    {
        if ($event instanceof \Core\Event) return $event->getData();
        if (is_object($event) && method_exists($event, 'getData')) {
            $data = $event->getData();
            return is_array($data) ? $data : [];
        }
        if (!is_array($event)) return [];
        $data = $event['data'] ?? $event;
        return is_array($data) ? $data : [];
    }

    private function invalidateWalletCache(?int $userId): void
    {
        if (!$userId) {
            return;
        }

        try {
            $cacheService = $this->container->make('App\Services\Cache\CacheInvalidationService');
            $cacheService->invalidateWallet($userId);
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.invalidateWalletCache']);
            $this->logger->warning('wallet cache invalidation failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send notification to user
     */
    private function notifyUser(int $userId, string $title, string $message, string $type = 'influencer_update'): void
    {
        try {
            $notificationService = $this->container->make('App\Contracts\NotificationServiceInterface');
            $notificationService->send($userId, $type, $title, $message);
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'app.Listeners.InfluencerEventListeners.notifyUser']);
            $this->logger->warning('notification sending failed', [
                'user_id' => $userId,
                'title' => $title,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
