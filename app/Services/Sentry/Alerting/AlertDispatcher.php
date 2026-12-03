<?php

declare(strict_types=1);

namespace App\Services\Sentry\Alerting;

use App\Events\AlertRequestedEvent;
use App\Models\SentryModel;
use Core\EventDispatcher;
use App\Contracts\LoggerInterface;

/**
 * 🚨 AlertDispatcher - سیستم ارسال هوشمند Alert
 */
class AlertDispatcher
{


    /** @var array<string, int> */
    private array $throttleConfig = [
        'critical' => 60,
        'high' => 300,
        'medium' => 900,
        'low' => 3600,
    ];

    // FIX-R36-W3 (F-A10-08): سقف سراسری پوشِ اعلان در یک ساعت تقویمی — هر
    // fingerprint متمایز (مثلاً پیام استثنای حاوی ورودیِ کاربر) بودجهٔ throttle
    // خودش را دارد؛ این سقف، طوفانِ alertهای متمایز را از کانال‌های خارجی
    // (Telegram/Email/Slack/Webhook) محدود می‌کند. ذخیرهٔ alert در DB همچنان
    // انجام می‌شود (EM1 + circuit breaker سهمِ سقِ DB هستند؛ این گیت فقط پوش است).
    private const HOURLY_PUSH_CEILING = 200;
    private const HOURLY_PUSH_CEILING_TTL = 3600;

    private SentryModel $model;
    private LoggerInterface $logger;
    private EventDispatcher $eventDispatcher;
    private \App\Services\Settings\AppSettings $appSettings;
    private ?string $throttleClaimKey = null;

    // 🛡️ FIX-S31-30d: نتیجهٔ آخرین handleAlertRequest همگامِ همین فراخوان dispatch —
    // چون EventDispatcher::dispatch همگام است، شنونده‌ها داخل همان فراخوان اجرا می‌شوند
    // و dispatch می‌تواند حکم واقعی (ارسال‌شد/throttled) را به caller برگرداند.
    /** @var array{sent: bool, reason: string, alert_id: ?int}|null */
    private ?array $lastDispatchResult = null;

    // 🛡️ FIX-S31-30a: پرچم یک‌بارِ هشدار نبود APP_KEY — از لاگِ تکراری در هر ارسال جلوگیری می‌کند.
    private static bool $appKeyWarningLogged = false;

    // ── 🛡️ T32-2: رمزنگاری کانفیگ کانال‌ها — فرمت v2 (encrypt-then-MAC) ──
    /** پیشوند فرمت v2 — بدون آن، payload «legacy» (v1/plaintext) تلقی می‌شود */
    private const CHANNEL_V2_PREFIX = 'v2:';
    /** دامنهٔ MAC — جداسازی attack-surface از سایر مصرف‌کنندندگان HMAC */
    private const CHANNEL_V2_DOMAIN = 'chb-chn-v2';
    /** سرکاپ نویز: مُهر زمانی آخرین لاگ خرابی MAC (FIX-T32-2) */
    private static int $integrityFailureLoggedAt = 0;
    /** یک‌بارِ عمرِ فراخوان: گزارش بازگشایی موفق با کلید قبلی (پیشنهاد re-save) */
    private static bool $prevKeyNoticeLogged = false;
    /** یک‌بارِ عمرِ فراخوان: گزارش شکست رمزگشایی legacy v1 */
    private static bool $legacyFailureLogged = false;

    public function __construct(
        SentryModel $model,
        LoggerInterface $logger,
        EventDispatcher $eventDispatcher,
        \App\Services\Settings\AppSettings $appSettings
    ) {
        $this->eventDispatcher = $eventDispatcher;
        $this->model           = $model;
        $this->logger          = $logger;
        $this->appSettings     = $appSettings;
    }

    /**
     * BUGFIX-LISTENER-DI-2026-06: Resolve the *current* EventDispatcher.
     *
     * The constructor-injected $this->eventDispatcher can be stale when this
     * service is constructed during early bootstrap — before the singleton
     * binding for Core\EventDispatcher is registered, the container creates
     * a transient instance via reflection auto-wiring. That transient
     * dispatcher never receives the alert.requested listener (which is
     * registered later, on the *real* singleton instance), causing every
     * alert to be silently dropped with `alert.no_listeners`.
     *
     * To guarantee we always dispatch through the canonical, listener-aware
     * EventDispatcher, we re-resolve it from the singleton accessor at use
     * time. EventDispatcher::getInstance() is idempotent and cached, so
     * the cost is a single array lookup after the first call.
     */
    private function activeEventDispatcher(): EventDispatcher
    {
        $canonical = EventDispatcher::getInstance();
        if ($canonical !== $this->eventDispatcher) {
            // Heal the constructor-injected reference so subsequent calls
            // (and any debugging via reflection) see the canonical instance.
            $this->eventDispatcher = $canonical;
            $this->logger->info('alert.dispatcher.eventbus_rebound', [
                'note' => 'AlertDispatcher was constructed before EventDispatcher singleton; rebinding.'
            ]);
        }
        return $this->eventDispatcher;
    }

    /**
     * 🧹 FIX-S27B-F1 (حذف کد مرده): متد processRules این کلاس حذف شد — ستون‌های
     * شبح alert_rules (rule_type/threshold/time_window — در شمای واقعی وجود
     * خارجی ندارند) را می‌خواند و «0 >= 0» برای هر قاعده می‌ساخت؛ تنها فراخوانش
     * کرون Kernel بود که به موتور درست AlertRulesEngine::evaluateAllRules
     * (FIX-X296) سیم‌کشی شد. فقط سطح متد حذف شد؛ هیچ فایلی حذف نشد.
     *
     * 📤 Dispatch Alert - ارسال alert
     */
    /** @param array<string, mixed> $alert */
    public function dispatch(array $alert): bool
    {
        // 🛡️ High-Level Push-Alerting Logic
        // We check a global system setting to see if Push Alerts are enabled.
        //
        // 🔧 FIX 8-c: خواندن toggle از طریق isPushAlertsEnabled() (همان degrade امن
        // به true)؛ enforcement واقعی در sendToChannel برای «همهٔ» کانال‌ها انجام
        // می‌شود (قبلاً فقط Telegram چک می‌کرد).
        $pushEnabled = $this->isPushAlertsEnabled();

        if (!$pushEnabled) {
            $this->logger->info('alert.push_disabled', ['alert' => $alert['title'] ?? 'unknown']);
            // We still dispatch to internal event listeners (for DB recording, etc.),
            // but we can skip the external push channels if we want.
            // For now, we let the dispatch proceed but the channel handler will also check.
        }

        $bus       = $this->activeEventDispatcher();
        // 🛡️ FIX-S31-30d: نتیجهٔ واقعی فراخوان قبلی پاک می‌شود تا حکم این dispatch آلوده به
        // نتیجهٔ فراخوان قبلی نشود (EventDispatcher همگام است؛ listener داخل همین فراخوان اجرا می‌شود).
        // 🛡️ FIX-S31RR2-A: پاک‌سازی «قبل از» گاردِ no_listeners انجام می‌شود —
        // قبلاً این return false از مسیر پاک‌سازی عبور نمی‌کرد و در حلقهٔ
        // evaluateAllRules، حکمِ کهنهٔ قاعدهٔ قبلی (alert_id غیرتهی) باقی می‌ماند ⇒
        // قاعدهٔ بعدی با «هیچ ارسالی» به‌اشتباه مارکِ triggered می‌شد.
        $this->lastDispatchResult = null;
        $listeners = $bus->getListeners('alert.requested');
        if (empty($listeners)) {
            $this->logger->warning('alert.no_listeners', ['alert' => $alert['title'] ?? 'unknown']);
            return false;
        }

        $event = new AlertRequestedEvent($alert);
        $bus->dispatch('alert.requested', $event);

        // 🛡️ FIX-S31-30d: dispatch دیگر «همیشه true» برنمی‌گرداند — اگر handleAlertRequest
        // همگام اجرا شد و throttled/ارسال‌نشده بود، false برمی‌گردد تا callerها (مثل
        // AlertRulesEngine::triggerRule) قاعده را مارک‌شده تلقی نکنند و تیک بعدی دوباره تلاش کند.
        // اگر نتیجه‌ای ثبت نشد (شنونده‌ی دیگری پرداخته)، معنای قدیمی «رویداد تحویل شد» حفظ می‌شود.
        // 🛡️ FIX-S31-RVA (بازبینی T31): نتیجه «روی خودِ رویداد» خوانده می‌شود — در سیم‌کشی
        // واقعی، AlertRequestListener نمونهٔ AlertDispatcher دیگری (container-resolved)
        // دارد و lastDispatchResultِ instance-local هرگز از dispatch دیده نمی‌شد ⇒ dispatch
        // همیشه true برمی‌گشت. شیء رویداد بین dispatch و listener مشترک است؛ نتیجه از
        // همان‌جا خوانده می‌شود و instance-local فقط به‌عنوان fallback/compat باقی می‌ماند.
        $result = $event->getDispatchResult() ?? $this->lastDispatchResult;
        if ($result !== null) {
            // 🛡️ FIX-S31-REVIEW-N3 (a): حکمِ خوانده‌شده از رویداد، روی همین instance هم
            // ثبت می‌شود تا caller (AlertRulesEngine::triggerRule) بتواند پس از dispatch
            // با getLastDispatchResult() تشخیص دهد که «ردیف alert پایدار ذخیره شد ولی
            // ارسال ناموفق بود» (alert_id غیرتهی) یا اصلاً چیزی ذخیره نشد (throttled).
            $this->lastDispatchResult = $result;
            return $result['sent'];
        }

        return true;
    }

    /**
     * 🛡️ FIX-S31-REVIEW-N3 (b): حکم آخرین dispatch — برای callerهایی که باید بین
     * «ذخیرهٔ پایدار ولی ارسال‌نشده» (no_channels/send_failed با alert_id) و
     * «هیچ ذخیره‌ای نبود» (throttled/exception) تمایز بگذارند.
     * @return array{sent: bool, reason: string, alert_id: int|null}|null
     */
    public function getLastDispatchResult(): ?array
    {
        return $this->lastDispatchResult;
    }

    public function handleAlertRequest(AlertRequestedEvent $event): bool
    {
        try {
            $alert = $this->normalizeAlert($event->alert);

            if ($this->isThrottled($alert)) {
                $this->logger->info('alert.throttled', ['alert' => $alert['title']]);
                // 🛡️ FIX-S31-30d: حکم throttled ثبت می‌شود تا dispatch بتواند false برگرداند؛
                // alert مارک‌sent نمی‌شود تا caller بداند ارسال انجام نشده است.
                // 🛡️ FIX-S31-RVA: ثبت روی «رویداد» (نه فقط instance) تا dispatch اصلی ببیند.
                $this->lastDispatchResult = ['sent' => false, 'reason' => 'throttled', 'alert_id' => null];
                $event->setDispatchResult($this->lastDispatchResult);
                return false;
            }

            try {
                $alertId = $this->storeAlert($alert);
                // The claim now has a durable DB record behind it; leave the
                // TTL claim in place to suppress concurrent duplicates.
                $this->throttleClaimKey = null;
            } catch (\Throwable $e) {
                // A failed DB insert must not suppress the next legitimate alert.
                $this->releaseThrottleClaim();
                throw $e;
            }
            $channels = $this->model->getActiveChannels(str_value($alert['severity']));

            // FIX-R36-W3 (F-A10-08): سقف سراسری ساعتیِ پوش — رد شدن از سقف =
            // alert در DB ثبت می‌شود ولی پوشِ خارجی برای باقیِ آن ساعت قطع می‌شود
            // (شکستِ کش = fail-open: پوشِ مشروع قربانیِ خرابیِ کش نمی‌شود).
            // بدون کانال فعال، شمارنده مصرف نمی‌شود.
            $pushAllowed = $channels === [] ? true : $this->isUnderHourlyPushCeiling();

            $sentCount = 0;
            foreach ($channels as $channel) {
                if (!$pushAllowed) {
                    $this->logger->warning('alert.push_ceiling_exceeded_channel_skipped', [
                        'channel' => str_value($channel->channel_type ?? ''),
                        'alert'   => $alert['title'],
                    ]);
                    continue;
                }
                if ($this->sendToChannel($channel, $alert)) {
                    $sentCount++;
                    $this->model->recordNotificationHistory((int)$channel->id, $alertId, 'sent');
                } else {
                    $this->model->recordNotificationHistory((int)$channel->id, $alertId, 'failed');
                }
            }

            if ($sentCount > 0) {
                $this->model->markAlertAsSent($alertId);
            }

            // 🛡️ FIX-S31-30d: حکم نهایی همگام — sent فقط با ارسال موفق ≥ یک کانال
            // (پس از markAlertAsSent)؛ وگرنه reason مشخص می‌شود و dispatch false برمی‌گرداند.
            $this->lastDispatchResult = [
                'sent'     => $sentCount > 0,
                'reason'   => $sentCount > 0 ? 'sent' : ($channels === [] ? 'no_channels' : 'send_failed'),
                'alert_id' => $alertId,
            ];
            // 🛡️ FIX-S31-RVA: همان حکم روی رویداد (کانال مطمئنِ بین dispatch و listener).
            $event->setDispatchResult($this->lastDispatchResult);

            return $sentCount > 0;
        } catch (\Throwable $e) {
            $this->logger->error('alert.dispatch.failed', [
                'channel' => 'alerting',
                'error' => $e->getMessage(),
                'alert' => $event->alert['title'] ?? 'unknown',
            ]);
            // 🛡️ FIX-S31-30d: شکست استثنا هم حکم منفی ثبت می‌کند (dispatch false).
            $this->lastDispatchResult = ['sent' => false, 'reason' => 'exception', 'alert_id' => null];
            // 🛡️ FIX-S31-RVA: روی رویداد هم ثبت شود (همان کانال مطمئن).
            $event->setDispatchResult($this->lastDispatchResult);
            // Note: از error_log استفاده می‌کنیم نه captureException
            // تا از recursive loop جلوگیری کنیم (alerting → Sentry → alerting)
            @error_log('[Sentry][AlertDispatcher] dispatch failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @param array<string, mixed> $alert
     * @return array<string, mixed>
     */
    private function normalizeAlert(array $alert): array
    {
        $normalized = array_merge([
            'type' => 'custom',
            'severity' => 'medium',
            'title' => 'Alert',
            'message' => '',
            'metadata' => [],
            'event_id' => null,
            'environment' => 'production',
        ], $alert);
        foreach (['type', 'severity', 'title', 'message', 'environment'] as $field) {
            if (!is_string($normalized[$field]) || ($field !== 'message' && $normalized[$field] === '')) {
                throw new \InvalidArgumentException("Alert {$field} must be a valid string.");
            }
        }
        if (!is_array($normalized['metadata'])) {
            throw new \InvalidArgumentException('Alert metadata must be an array.');
        }
        if ($normalized['event_id'] !== null && !is_string($normalized['event_id'])) {
            throw new \InvalidArgumentException('Alert event_id must be a string or null.');
        }
        return $normalized;
    }

    /** @param array<string, mixed> $alert */
    private function isThrottled(array $alert): bool
    {
        $severity = str_value($alert['severity']);
        $throttleSeconds = $this->throttleConfig[$severity] ?? 600;
        $fingerprint = $this->createAlertFingerprint($alert);

        $lastAlert = $this->model->getLastAlert($fingerprint, $severity);

        if ($lastAlert) {
            $lastTime = strtotime((string)$lastAlert->created_at);
            $elapsed = time() - $lastTime;

            if ($elapsed < $throttleSeconds) {
                return true;
            }
        }

        // The DB lookup above is not a claim: two workers can both observe no
        // recent row before either inserts. Cache::add provides the atomic
        // short-lived claim that closes that race without a schema migration.
        try {
            $key = 'sentry:alert_throttle:' . $severity . ':' . $fingerprint;
            if (!\Core\Cache::getInstance()->add($key, '1', max(1, $throttleSeconds))) {
                return true;
            }
            $this->throttleClaimKey = $key;
        } catch (\Throwable $e) {
            // Preserve the existing fail-open behavior if the cache backend is
            // unavailable; the durable DB throttle still remains in place.
            $this->logger->warning('alert.throttle_claim_failed', ['error' => $e->getMessage()]);
        }

        return false;
    }

    private function releaseThrottleClaim(): void
    {
        if ($this->throttleClaimKey === null) {
            return;
        }

        $key = $this->throttleClaimKey;
        $this->throttleClaimKey = null;
        try {
            \Core\Cache::getInstance()->forget($key);
        } catch (\Throwable) {
            // The TTL remains as a bounded fallback if release itself fails.
        }
    }

    /** @param array<string, mixed> $alert */
    private function createAlertFingerprint(array $alert): string
    {
        $metadata = is_array($alert['metadata'] ?? null) ? $alert['metadata'] : [];
        $file = is_scalar($metadata['file'] ?? null) ? (string)$metadata['file'] : '';
        $line = is_scalar($metadata['line'] ?? null) ? (string)$metadata['line'] : '';
        $exceptionType = is_scalar($metadata['exception_type'] ?? null) ? (string)$metadata['exception_type'] : '';

        // FIX-R36-W3 (F-A10-08): عنوانِ alert ممکن است substring پیامِ خامِ استثنا
        // باشد (getIssueTitle) — پیام‌های حاوی ورودیِ کاربر برای هر رخداد عنوانی
        // متمایز می‌ساختند و fingerprint متکی به عنوان هرگز throttle نمی‌شد.
        // برای alertهای استثنایی (که file/line قطعی دارند) fingerprint پایدارِ
        // type+exceptionType+file+line+env بکار می‌رود؛ alertهای بدون metadata
        // (سایر تولیدکنندگان با عنوان ایستا) روی ترکیب قدیمی می‌مانند.
        if ($file !== '' && $line !== '') {
            $components = [
                $alert['type'],
                $exceptionType,
                $file,
                $line,
                $alert['environment'] ?? 'production',
            ];
        } else {
            $components = [
                $alert['type'],
                $alert['title'],
                $alert['environment'] ?? 'production',
            ];
            // 🛡️ FIX-S31-29c: fingerprint هشدارهای عملکرد، نامِ نرمال‌شدهٔ تراکنش را هم
            // شامل می‌شود — قبلاً همهٔ endpointها با issue یکسان (مثلاً slow_transaction)
            // در یک fingerprint ادغام می‌شدند و throttle یک endpoint، هشدار بقیه را می‌بست.
            $transactionName = is_scalar($metadata['transaction'] ?? null) ? (string)$metadata['transaction'] : '';
            if ($transactionName !== '') {
                $components[] = $transactionName;
            }
        }

        return hash('sha256', implode('|', $components));
    }

    /**
     * FIX-R36-W3 (F-A10-08): شمارندهٔ ساعتیِ پوش — یک increment به‌ازای هر alertِ
     * دارای کانالِ فعال (پیش از ارسال، مستقل از نتیجهٔ sendToChannel)؛ یعنی سقفِ
     * محافظه‌کار روی «تلاش‌های پوش» است نه موفق‌ها (store/throttle جدا هستند).
     * شکستِ کش fail-open است: پوشِ مشروع هرگز قربانیِ خرابیِ کش نمی‌شود.
     */
    private function isUnderHourlyPushCeiling(): bool
    {
        try {
            $key = 'sentry:alert_push_ceiling:' . date('YmdH');
            $count = \Core\Cache::getInstance()->increment($key, 1, self::HOURLY_PUSH_CEILING_TTL);
            if (!is_numeric($count)) {
                return true; // backend پاسخ قابل‌اعتماد نداد — fail-open
            }
            return (int)$count <= self::HOURLY_PUSH_CEILING;
        } catch (\Throwable $ceilingEx) {
            $this->logger->warning('alert.push_ceiling_check_failed', ['error' => $ceilingEx->getMessage()]);
            return true; // fail-open: خرابیِ کش هرگز پوشِ مشروع را قطع نمی‌کند
        }
    }

    /** @param array<string, mixed> $alert */
    private function storeAlert(array $alert): int
    {
        return $this->model->storeAlert(array_merge($alert, [
            'fingerprint' => $this->createAlertFingerprint($alert)
        ]));
    }

    /** @param array<string, mixed> $alert */
    private function sendToChannel(\stdClass $channel, array $alert): bool
    {
        try {
            // 🔧 FIX 8-c (M — toggle consistency): کلید `sentry.push_alerts_enabled` قبلاً فقط
            // در مسیر Telegram چک می‌شد و Email/Slack/Webhook آن را نادیده می‌گرفتند.
            // اکنون گارد در «نقطهٔ اتصال همهٔ کانال‌ها» اعمال می‌شود؛ حکم toggle روی
            // همهٔ کانال‌های dispatch یکسان است (ذخیرهٔ alert/تاریخچه در handleAlertRequest
            // دست‌نخورده می‌ماند — فقط ارسالِ خارجی قطع می‌شود).
            if (!$this->isPushAlertsEnabled()) {
                $this->logger->info('alert.push_disabled_channel_skipped', [
                    'channel' => str_value($channel->channel_type ?? ''),
                    'alert'   => $alert['title'] ?? 'unknown',
                ]);
                return false;
            }

            // 🛡️ FIX-S31-30a: config کانال ممکن است رمزگذاری‌شده باشد (فرمت base64 =
            // [IV 16 بایت][ciphertext AES-256-CTR]) — decrypt با تحمل plaintext قدیمی؛
            // اگر رمزگشایی ممکن نبود، رشتهٔ خام به‌عنوان JSON قدیمی مصرف می‌شود (backward compat).
            $rawConfig = self::decryptChannelConfig(str_value($channel->config));
            $decodedConfig = json_decode(str_value($rawConfig), true);
            $config = is_array($decodedConfig) ? $decodedConfig : [];

            return match($channel->channel_type) {
                'telegram' => $this->sendTelegram($config, $alert),
                'email' => $this->sendEmail($config, $alert),
                'slack' => $this->sendSlack($config, $alert),
                'webhook' => $this->sendWebhook($config, $alert),
                default => false,
            };
        } catch (\Throwable $e) {
            // A malformed channel is recorded as failed by the caller; do not
            // let it prevent later channels from being attempted.
            $this->logger->error('Alert channel send failed', [
                'channel' => str_value($channel->channel_type ?? ''),
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * خواندن toggle سراسری push_alerts با degrade امن به true.
     *
     * BUGFIX-RECURSION-2026-06 — Layer 3: AppSettings به DB می‌خورد؛ اگر خود DB
     * منبع خطا باشد این خواندن نباید loop برگرداند. هر شکست به مقدار مستند
     * پیش‌فرض (true) برمی‌گردد و فقط در in-memory logger ثبت می‌شود.
     */
    private function isPushAlertsEnabled(): bool
    {
        try {
            return (bool) $this->appSettings->get('sentry.push_alerts_enabled', true);
        } catch (\Throwable $settingsFailure) {
            @error_log('AlertDispatcher: settings unavailable during dispatch, '
                     . 'defaulting push_alerts_enabled=true ('
                     . $settingsFailure->getMessage() . ')');
            return true;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $alert
     */
    private function sendTelegram(array $config, array $alert): bool
    {
        // 🔧 FIX 8-c: چکِ toggleِ تکراریِ فقط-تلگرام حذف شد — گارد سراسری اکنون در
        // sendToChannel (نقطهٔ اتصال همهٔ کانال‌ها) یک‌بار و یکسان اعمال می‌شود.

        $botToken = $config['bot_token'] ?? null;
        $chatId = $config['chat_id'] ?? null;
        if (!is_string($botToken) || $botToken === '' || (!is_string($chatId) && !is_int($chatId))) {
            throw new \InvalidArgumentException('Telegram channel requires string bot_token and scalar chat_id.');
        }

        $text = $this->formatTelegramMessage($alert);
        $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
        
        $data = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        $ch = null;
        try {
            $ch = curl_init($url);
            if ($ch === false) { return false; }
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2); // ارتقای تقارن معماری با آداپتورهای بلاکچین جهت جلوگیری از مسدود شدن ورکرهای وب در زمان کندی وب‌هوک‌های الرتینگ
            
            $response = curl_exec($ch);
            if ($response === false) {
                throw new \RuntimeException(curl_error($ch));
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            return $httpCode === 200;
        } catch (\Throwable $e) {
            $this->logger->error('Telegram send failed', ['error' => $e->getMessage()]);
            return false;
        } finally {
            if ($ch !== null && $ch !== false) {
                curl_close($ch);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $alert
     */
    private function sendEmail(array $config, array $alert): bool
    {
        // 🛡️ FIX-S31-REVIEW-N2: ناهم‌خوانی کلید کانال ایمیل — ذخیره‌کنندهٔ ادمین
        // (LogController::saveChannel) پیکربندی را با کلید «to_address» می‌نویسد،
        // ولی این خواننده فقط «email» را می‌خواند؛ نتیجه: کانال‌های ایمیلِ ساخته‌شده
        // از پنل همیشه empty → false → هشدار ایمیلی هرگز ارسال نمی‌شد (و در
        // notification_history به‌عنوان failed ثبت می‌شد). قرارداد: to_address
        // اصلی؛ email فقط برای ردیف‌های legacy/دستی.
        $rawTo = str_value($config['to_address'] ?? '') !== ''
            ? str_value($config['to_address'])
            : str_value($config['email'] ?? '');
        if ($rawTo === '') {
            return false;
        }

        $email = filter_var($rawTo, FILTER_VALIDATE_EMAIL);
        if (!$email) {
            $this->logger->warning('Invalid alert destination email', ['email' => $rawTo]);
            return false;
        }

        // AL2: Strip any potential CRLF injections from the subject line
        $severity = str_value($alert['severity']);
        $title = str_value($alert['title']);
        $subject = str_replace(["\r", "\n"], ' ', "[{$severity}] {$title}");
        $body = $this->formatEmailMessage($alert);

        // 🛡️ FIX-S31-30c: انکود RFC2047 (B) برای موضوع حاوی نویسهٔ غیر ASCII —
        // mail() بدون انکود، موضوع فارسی را در MTA خراب/نامخوانش می‌کند.
        if (preg_match('/[^\x00-\x7F]/', $subject) === 1) {
            $subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        }

        // 🛡️ FIX-S31-30c: فرستنده از config('mail.from.address') (با fallback به env
        // و سپس مقدار قبلی) — قبلاً noreply@chortke.com هاردکد بود و با دامنهٔ
        // استقرار ناهم‌خوان → mail رد می‌شد (SPF/DMARC).
        $fromAddress = str_value(config('mail.from.address', ''));
        if ($fromAddress === '') {
            $fromAddress = str_value(env('MAIL_FROM_ADDRESS', 'noreply@chortke.com'));
        }
        $fromName = str_value(config('mail.from.name', ''));
        if ($fromName === '') {
            $fromName = str_value(env('MAIL_FROM_NAME', ''));
        }
        if ($fromName !== '' && preg_match('/[^\x00-\x7F]/', $fromName) === 1) {
            $fromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        }
        $fromHeader = $fromName !== '' ? "{$fromName} <{$fromAddress}>" : $fromAddress;

        // AL2: Using array representation for headers is native protection against injection
        $headers = [
            'From' => $fromHeader,
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Mailer' => 'PHP/' . phpversion()
        ];

        try {
            return mail($email, $subject, $body, $headers);
        } catch (\Throwable $e) {
            $this->logger->error('Email send failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $alert
     */
    private function sendSlack(array $config, array $alert): bool
    {
        if (!isset($config['webhook_url'])) {
            return false;
        }

        $webhookUrl = str_value($config['webhook_url']);

        // 🛡️ FIX-S31-30b: فقط https پذیرفته می‌شود — وب‌هوک http:// توکن/پیام را
        // روی مسیر رمزنگاری‌نشده می‌فرستد؛ رد + لاگ فارسی (تاریخچه به‌عنوان failed
        // توسط handleAlertRequest ثبت می‌شود چون false برمی‌گردانیم).
        if (!$this->isHttpsUrl($webhookUrl)) {
            $this->logger->warning('آدرس وب‌هوک Slack باید https باشد؛ ارسال غیرامن رد شد.', [
                'channel' => 'slack',
                'scheme'  => 'http',
            ]);
            return false;
        }

        $resolution = $this->isSafeUrl($webhookUrl);

        $payload = [
            'text' => $alert['title'],
            'attachments' => [
                [
                    'color' => $this->getSeverityColor(str_value($alert['severity'])),
                    'text' => $alert['message'],
                    'fields' => [
                        ['title' => 'Severity', 'value' => strtoupper(str_value($alert['severity'])), 'short' => true],
                        ['title' => 'Environment', 'value' => $alert['environment'], 'short' => true],
                    ],
                    'footer' => 'Chortke Sentry',
                    'ts' => time(),
                ],
            ],
        ];

        if ($resolution === null) {
            $this->logger->warning('Blocked SSRF vector or invalid URL in Slack dispatch', ['url' => $config['webhook_url']]);
            return false;
        }

        $ch = null;
        try {
            $ch = curl_init($webhookUrl);
            if ($ch === false) { return false; }
            curl_setopt($ch, CURLOPT_RESOLVE, [
                $resolution['host'] . ':' . $resolution['port'] . ':' . $resolution['ip'],
            ]);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2); // ارتقای تقارن معماری با آداپتورهای بلاکچین جهت جلوگیری از مسدود شدن ورکرهای وب در زمان کندی وب‌هوک‌های الرتینگ
            
            $response = curl_exec($ch);
            if ($response === false) {
                throw new \RuntimeException(curl_error($ch));
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $primaryIp = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            if (!is_string($primaryIp) || $primaryIp !== $resolution['ip']) {
                return false;
            }
            return $httpCode === 200;
        } catch (\Throwable $e) {
            $this->logger->error('Slack send failed', ['error' => $e->getMessage()]);
            return false;
        } finally {
            if ($ch !== null && $ch !== false) {
                curl_close($ch);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $alert
     */
    private function sendWebhook(array $config, array $alert): bool
    {
        if (!isset($config['url'])) {
            return false;
        }

        $webhookUrl = str_value($config['url']);

        // 🛡️ FIX-S31-30b: فقط https پذیرفته می‌شود — وب‌هوک http:// payload هشدار را
        // رمزنگاری‌نشده می‌فرستد؛ رد + لاگ فارسی (تاریخچه به‌عنوان failed توسط
        // handleAlertRequest ثبت می‌شود چون false برمی‌گردانیم).
        if (!$this->isHttpsUrl($webhookUrl)) {
            $this->logger->warning('آدرس وب‌هوک باید https باشد؛ ارسال غیرامن رد شد.', [
                'channel' => 'webhook',
                'scheme'  => 'http',
            ]);
            return false;
        }

        $resolution = $this->isSafeUrl($webhookUrl);

        if ($resolution === null) {
            $this->logger->warning('Blocked SSRF vector or invalid URL in webhook dispatch', ['url' => $config['url']]);
            return false;
        }

        $ch = null;
        try {
            $ch = curl_init($webhookUrl);
            if ($ch === false) { return false; }
            curl_setopt($ch, CURLOPT_RESOLVE, [
                $resolution['host'] . ':' . $resolution['port'] . ':' . $resolution['ip'],
            ]);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($alert));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2); // ارتقای تقارن معماری با آداپتورهای بلاکچین جهت جلوگیری از مسدود شدن ورکرهای وب در زمان کندی وب‌هوک‌های الرتینگ
            
            $response = curl_exec($ch);
            if ($response === false) {
                throw new \RuntimeException(curl_error($ch));
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $primaryIp = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
            if (!is_string($primaryIp) || $primaryIp !== $resolution['ip']) {
                return false;
            }
            return $httpCode >= 200 && $httpCode < 300;
        } catch (\Throwable $e) {
            $this->logger->error('Webhook send failed', ['error' => $e->getMessage()]);
            return false;
        } finally {
            if ($ch !== null && $ch !== false) {
                curl_close($ch);
            }
        }
    }

    /** @param array<string, mixed> $alert */
    private function formatTelegramMessage(array $alert): string
    {
        $emoji = match($alert['severity']) {
            'critical' => '🔴',
            'high' => '🟠',
            'medium' => '🟡',
            'low' => '🟢',
            default => '⚪',
        };

        $title = htmlspecialchars(str_value($alert['title']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $message = htmlspecialchars(str_value($alert['message']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $severity = htmlspecialchars(str_value($alert['severity']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $environment = htmlspecialchars(str_value($alert['environment']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $eventId = $alert['event_id'] ?? null;
        $text = "{$emoji} <b>{$title}</b>\n\n";
        $text .= "{$message}\n\n";
        $text .= "📊 Severity: <code>{$severity}</code>\n";
        $text .= "🌍 Environment: <code>{$environment}</code>\n";
        if (is_string($eventId) && $eventId !== '') {
            $safeEventId = htmlspecialchars($eventId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $text .= "🔗 Event ID: <code>{$safeEventId}</code>\n";
        }
        return $text;
    }

    /** @param array<string, mixed> $alert */
    private function formatEmailMessage(array $alert): string
    {
        $now = date('Y-m-d H:i:s');
        $severity = htmlspecialchars(str_value($alert['severity']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = htmlspecialchars(str_value($alert['title']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $message = nl2br(htmlspecialchars(str_value($alert['message']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $environment = htmlspecialchars(str_value($alert['environment']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $color = $this->getSeverityColor(str_value($alert['severity']));
        return <<<HTML
        <html>
        <body style="font-family: Arial, sans-serif;">
            <h2 style="color: {$color};">{$title}</h2>
            <p>{$message}</p>
            <table>
                <tr><td><strong>Severity:</strong></td><td>{$severity}</td></tr>
                <tr><td><strong>Environment:</strong></td><td>{$environment}</td></tr>
                <tr><td><strong>Time:</strong></td><td>{$now}</td></tr>
            </table>
        </body>
        </html>
        HTML;
    }

    private function getSeverityColor(string $severity): string
    {
        return match($severity) {
            'critical' => '#dc3545',
            'high' => '#fd7e14',
            'medium' => '#ffc107',
            'low' => '#28a745',
            default => '#6c757d',
        };
    }

    /**
     * 🛡️ FIX-S31-30b: آدرس فقط وقتی امن است که scheme آن https باشد.
     * (http:// در وب‌هوک یعنی انتقال رمزنگاری‌نشدهٔ payload/توکن.)
     */
    private function isHttpsUrl(string $url): bool
    {
        $scheme = strtolower(str_value(parse_url($url, PHP_URL_SCHEME) ?? ''));
        return $scheme === 'https';
    }

    /**
     * Resolve and validate a webhook target once; callers pin cURL to this IP.
     *
     * @return array{host: string, ip: string, port: int}|null
     */
    private function isSafeUrl(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $scheme = strtolower(str_value($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower(str_value($parts['host']));
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;
        if (!is_int($port) || $port !== $defaultPort) {
            return null;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? $host
            : gethostbyname($host);
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        return ['host' => $host, 'ip' => $ip, 'port' => $port];
    }

    /**
     * 🛡️ FIX-S31-30a: رمزگذاری JSON کانال اعلان (bot token / webhook URL) پیش از
     * ذخیره در notification_channels.config.
     *
     * 🛡️ T32-2 (باقیماندهٔ بخش ۳۲): فرمت v2 با MAC — AES-256-CTR به‌تنهایی
     * XOR-استریم است و «malleable»: هر کسی با دسترسی نوشتن به DB می‌تواند
     * بیت‌های ciphertext را جابجا کند و تغییرش بی‌کشف در JSON نهایی بنشیند
     * (چون بخش زیادی از plaintext قابل حدس است — نام کلیدها، chat_id عددی،
     * آدرس وب‌هوک). فرمت v2 = encrypt-then-MAC:
     *     'v2:' + base64( IV(16B) ‖ AES-256-CTR(json) ‖ HMAC-SHA256(IV‖CIPHER) )
     * کلیدها domain-separated: enc = sha256(APP_KEY|chb-chn-enc)،
     * mac = sha256(APP_KEY|chb-chn-mac) — از یک APP_KEY دو کلید مستقل.
     * MAC نامعتبر ⇒ خواننده ردیف را رد می‌کند (never trust) — نه بازگرداندنِ
     * ورودی خام.
     *
     * سازگاری: ردیف‌های v1 قدیمی (base64(IV‖CIPHER) بدون MAC) و plaintext
     * میراثی در decryptChannelConfig با «تحمل» خوانده می‌شوند؛ چرخش کلید
     * APP_KEY با متغیر محیطی APP_KEY_PREVIOUS (چند کلید با کاما) پشتیبانی
     * می‌شود — ردیف v2 زیر کلید قبلی معتبر است و پیشنهاد re-save لاگ می‌شود.
     *
     * اگر APP_KEY خالی باشد → null برمی‌گردد (رمزگذاری نکن؛ نویسنده باید
     * plaintext را ذخیره کند) و فقط یک‌بار warning لاگ می‌شود (static flag).
     */
    public static function encryptChannelConfig(string $json): ?string
    {
        $keys = self::channelConfigKeys();
        if ($keys === null) {
            return null;
        }

        try {
            $iv = random_bytes(16);
            $cipher = openssl_encrypt($json, 'aes-256-ctr', $keys['enc'], OPENSSL_RAW_DATA, $iv);
            if ($cipher === false) {
                return null;
            }
            $mac = hash_hmac('sha256', self::CHANNEL_V2_DOMAIN . $iv . $cipher, $keys['mac'], true);
            return self::CHANNEL_V2_PREFIX . base64_encode($iv . $cipher . $mac);
        } catch (\Throwable $e) {
            @error_log('[Sentry][AlertDispatcher] channel config encryption failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * 🛡️ FIX-S31-30a + 🛡️ T32-2: رمزگشایی config کانال — دو مسیر:
     *  - v2 (با پیشوند 'v2:'): سخت‌گیرانه — ابتدا HMAC راستی‌آزمایی می‌شود
     *    (کلید جاری + کلیدهای APP_KEY_PREVIOUS)؛ شکست MAC = دستکاری یا چرخشِ
     *    بی‌APP_KEY_PREVIOUS ⇒ رشتهٔ خالی + لاگ بلند (سرکوب‌شده به یک‌بار در
     *    دقیقه) — ورودی خام هرگز بازگردانده نمی‌شود (نباید ciphertext را JSON
     *    بپنداریم).
     *  - legacy (بدون پیشوند): تحمل‌پذیر — تلاش AES-256-CTR v1 با کلید
     *    sha256(APP_KEY)؛ شکست ⇒ همان ورودی برمی‌گردد (plaintext میراثی یا
     *    APP_KEY چرخیده) با info-log یک‌بار (قرارداد S31-30 حفظ شد).
     */
    public static function decryptChannelConfig(string $payload): string
    {
        if ($payload === '') {
            return $payload;
        }

        // ── مسیر v2: سخت‌گیرانه (encrypt-then-MAC) ──
        if (str_starts_with($payload, self::CHANNEL_V2_PREFIX)) {
            $body = base64_decode(substr($payload, strlen(self::CHANNEL_V2_PREFIX)), true);
            $macLen = 32;
            if ($body === false || strlen($body) <= 16 + $macLen) {
                self::logIntegrityFailure('malformed v2 payload');
                return '';
            }
            $iv = substr($body, 0, 16);
            $cipher = substr($body, 16, strlen($body) - 16 - $macLen);
            $mac = substr($body, -$macLen);

            $candidates = self::channelConfigKeyCandidates();
            $usedPrevious = false;
            foreach ($candidates as $idx => $keys) {
                $expected = hash_hmac('sha256', self::CHANNEL_V2_DOMAIN . $iv . $cipher, $keys['mac'], true);
                if (hash_equals($expected, $mac)) {
                    $plain = openssl_decrypt($cipher, 'aes-256-ctr', $keys['enc'], OPENSSL_RAW_DATA, $iv);
                    if ($plain !== false) {
                        $usedPrevious = ($idx > 0);
                        if ($usedPrevious && !self::$prevKeyNoticeLogged) {
                            self::$prevKeyNoticeLogged = true;
                            @error_log('[Sentry][AlertDispatcher] channel config decrypted with APP_KEY_PREVIOUS — re-save the channel to re-encrypt under the current APP_KEY.');
                        }
                        return $plain;
                    }
                    // MAC معتبر ولی CTR شکست خورد (ناسازگاری کلید enc — عملاً ناممکن
                    // با کلیدهای domain-separated؛ در صورت وقوع = دادهٔ خراب)
                    break;
                }
            }
            self::logIntegrityFailure($usedPrevious ? 'unreachable' : 'HMAC mismatch (tampered row or APP_KEY rotated without APP_KEY_PREVIOUS)');
            return '';
        }

        // ── مسیر legacy: تحمل‌پذیر (قرارداد FIX-S31-30a حفظ شد) ──
        $key = self::legacyChannelConfigKey();
        if ($key === null) {
            return $payload;
        }

        try {
            $raw = base64_decode($payload, true);
            if ($raw === false || strlen($raw) <= 16) {
                return $payload;
            }
            $iv = substr($raw, 0, 16);
            $cipher = substr($raw, 16);
            $plain = openssl_decrypt($cipher, 'aes-256-ctr', $key, OPENSSL_RAW_DATA, $iv);
            if ($plain === false) {
                if (!self::$legacyFailureLogged) {
                    self::$legacyFailureLogged = true;
                    @error_log('[Sentry][AlertDispatcher] legacy channel config decrypt failed (APP_KEY rotated or plaintext row) — returning payload as-is (tolerant contract).');
                }
                return $payload;
            }
            return $plain;
        } catch (\Throwable $e) {
            return $payload;
        }
    }

    /** سرکوب نویز لاگ خرابی MAC — حداکثر یک‌بار در ۶۰ ثانیه */
    private static function logIntegrityFailure(string $why): void
    {
        $now = time();
        if (self::$integrityFailureLoggedAt >= ($now - 60)) {
            return;
        }
        self::$integrityFailureLoggedAt = $now;
        @error_log('[Sentry][AlertDispatcher] channel config INTEGRITY FAILURE: ' . $why . ' — row rejected (empty config).');
    }

    /**
     * 🛡️ T32-2: کلیدهای جاری v2 (domain-separated) — بدون APP_KEY، کلید نداریم
     * (plaintext با یک هشدارِ یک‌بار) تا هم‌اتکاییِ کلیدِ خالی/ثابت جعل نشود.
     * @return array{enc: string, mac: string}|null
     */
    private static function channelConfigKeys(): ?array
    {
        $appKey = str_value(env('APP_KEY', ''));
        if ($appKey === '') {
            self::warnEmptyAppKeyOnce();
            return null;
        }
        return [
            'enc' => hash('sha256', $appKey . '|chb-chn-enc', true),
            'mac' => hash('sha256', $appKey . '|chb-chn-mac', true),
        ];
    }

    /**
     * 🛡️ T32-2: کلیدهای نامزد برای راستی‌آزمایی v2 — ابتدا کلید جاری، سپس
     * کلیدهای APP_KEY_PREVIOUS (جداشده با کاما؛ پنجرهٔ چرخش کلید). خروجی:
     * list<array{enc: string, mac: string}>؛ خالی = بدون APP_KEY.
     * @return list<array{enc: string, mac: string}>
     */
    private static function channelConfigKeyCandidates(): array
    {
        $appKey = str_value(env('APP_KEY', ''));
        if ($appKey === '') {
            self::warnEmptyAppKeyOnce();
            return [];
        }
        $candidates = [];
        $candidates[] = [
            'enc' => hash('sha256', $appKey . '|chb-chn-enc', true),
            'mac' => hash('sha256', $appKey . '|chb-chn-mac', true),
        ];
        $prevRaw = str_value(env('APP_KEY_PREVIOUS', ''));
        if ($prevRaw !== '') {
            foreach (explode(',', $prevRaw) as $prevKey) {
                $prevKey = trim($prevKey);
                if ($prevKey === '' || $prevKey === $appKey) {
                    continue;
                }
                $candidates[] = [
                    'enc' => hash('sha256', $prevKey . '|chb-chn-enc', true),
                    'mac' => hash('sha256', $prevKey . '|chb-chn-mac', true),
                ];
            }
        }
        return $candidates;
    }

    /**
     * 🛡️ T32-2: کلید legacy v1 — دقیقاً همان sha256(APP_KEY) راند S31-30
     * (ردیف‌های v1 موجود با همین کلید رمز شده‌اند؛ نباید عوض شود).
     */
    private static function legacyChannelConfigKey(): ?string
    {
        $appKey = str_value(env('APP_KEY', ''));
        if ($appKey === '') {
            self::warnEmptyAppKeyOnce();
            return null;
        }
        return hash('sha256', $appKey, true);
    }

    private static function warnEmptyAppKeyOnce(): void
    {
        if (!self::$appKeyWarningLogged) {
            self::$appKeyWarningLogged = true;
            @error_log('[Sentry][AlertDispatcher] APP_KEY is empty — notification channel configs stay plaintext (no encryption).');
        }
    }

}
