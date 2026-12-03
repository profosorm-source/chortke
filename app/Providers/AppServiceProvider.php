<?php

declare(strict_types=1);

namespace App\Providers;

use Core\Container;
use App\Contracts\LoggerInterface;
use App\Contracts\WalletServiceInterface;
use App\Contracts\NotificationServiceInterface;
use App\Contracts\CurrencyServiceInterface;
use App\Contracts\CircuitBreakerInterface;

/**
 * AppServiceProvider - ثبت تمام سرویس‌ها در یک مکان
 * 
 * مسئولیت‌ها:
 * ✅ تمام Container bindings (34+) در یک فایل
 * ✅ حذف duplicate code از bootstrap/app.php
 * ✅ استفاده از callable resolver برای PaymentGatewayFactory
 * 
 * مزایا:
 * - تست‌پذیری: می‌توان provider را mock کرد
 * - نگهداری: یک فایل به جای 343 خط در bootstrap
 * - سادگی: بدون over-engineering
 */
class AppServiceProvider
{
    /**
     * FIX-M1M8 (گزارش ماژول ۱، M8): گارد idempotent ثبت — فراخوانی دوبارهٔ
     * register() روی همان container (مثل تست‌ها پس از bootstrap یا wiring دوباره)
     * دیگر singleton slotها را به null reset نمی‌کند و نمونهٔ دوم Cache/Redis/
     * EventDispatcher/logger تولید نمی‌شود. برای ایزوله‌سازی تست‌ها reset
     * صریح از طریق resetRegistrationState() در دسترس است.
     */
    private static ?string $registeredContainerFingerprint = null;

    public static function register(Container $container): void
    {
        $fingerprint = spl_object_hash($container);
        if (self::$registeredContainerFingerprint === $fingerprint) {
            return; // قبلاً روی همین container ثبت شده — دوباره‌ثبت نه
        }
        self::$registeredContainerFingerprint = $fingerprint;

        // ── Core Infrastructure ─────────────────────────────
        $container->singleton(\Core\Container::class, fn() => $container);
        $container->singleton(\Core\Session::class, fn() => \Core\Session::getInstance());
        $container->singleton(
            \Core\Database::class,
            static fn(): \Core\Database => \Core\Database::getInstance()
        );
        $container->singleton(\Core\Redis::class);
        $container->singleton(
            \Core\PathResolver::class,
            static fn(): \Core\PathResolver => new \Core\PathResolver(BASE_PATH)
        );
        $container->singleton(\Core\UrlGenerator::class, static function (): \Core\UrlGenerator {
            $applicationUrl = config('app.url');
            $assetUrl = config('app.asset_url');
            $basePath = config('app.base_path');
            $environment = config('app.env', 'production');

            if (!is_string($applicationUrl)) {
                throw new \RuntimeException('Application URL configuration must be a string.');
            }
            if ($assetUrl !== null && !is_string($assetUrl)) {
                throw new \RuntimeException('Asset URL configuration must be a string or null.');
            }
            if ($basePath !== null && !is_string($basePath)) {
                throw new \RuntimeException('Application base path configuration must be a string or null.');
            }
            if (!is_string($environment)) {
                throw new \RuntimeException('Application environment configuration must be a string.');
            }

            return new \Core\UrlGenerator($applicationUrl, $assetUrl, $basePath, $environment);
        });

        // Canonical path/origin configuration is immutable runtime state. Resolve
        // eagerly so malformed config fails during composition and later mutable
        // config overlays cannot change generated links mid-process.
        $container->make(\Core\PathResolver::class);
        $container->make(\Core\UrlGenerator::class);
        $container->singleton(\Core\Cache::class, static function (\Core\Container $container): \Core\Cache {
            return new \Core\Cache(null, null, $container->make(\Core\PathResolver::class));
        });

        $container->singleton(\Core\EventDispatcher::class);
        $container->singleton(\Core\CircuitBreaker::class);

        // 🛡️ FIX-F21-01 (ممیزی 2026-10-23): AppSettings باید singleton باشد —
        // clearCache() قرارداد ابطال کش است؛ با نمونه‌های متعدد، ابطال روی
        // runtimeCache نمونه‌های دیگر اثری ندارد و فرایندهای طولانی‌عمر (CLI/
        // worker) تغییرات تنظیمات را نمی‌بینند. در FPM per-request بی‌اثر است؛
        // در CLI رفتار درست را تضمین می‌کند.
        $container->singleton(\App\Services\Settings\AppSettings::class);


        // ── Logger ──────────────────────────────────────────
        $container->singleton(\App\Services\LogService::class);

        // FIX-MODULE1-M9: \Core\Logger نمونهٔ canonic لاگر است و به‌عنوان singleton
        // ثبت می‌شود؛ LoggerInterface (PSR-3 پروژه) و Psr\Log\LoggerInterface (PSR-3
        // عمومی) هر دو به همین نمونه resolve می‌شوند. قبلاً اینترفیس یک Logger تازه
        // می‌ساخت و هر make(\Core\Logger::class) (مثل SentryPerformanceMonitor)
        // نمونهٔ دیگری می‌گرفت — context همبستگی روی یک نمونه در دیگری دیده نمی‌شد.
        $container->singleton(\Core\Logger::class, function($c) {
            $logger = new \Core\Logger($c->make(\App\Services\LogService::class));
            if (app()->request->header('x-request-id')) {
                // FIX-MODULE1-M9: متد setExtraContext هرگز وجود نداشت و guard
                // method_exists ساکت رد می‌شد — trace_id هدر هرگز روی logger
                // نمی‌نشست. API واقعی context در همین کلاس withContext() است.
                $logger->withContext(['trace_id' => app()->request->header('x-request-id')]);
            }
            return $logger;
        });
        $container->singleton(LoggerInterface::class, function($c) {
            return $c->make(\Core\Logger::class);
        });
        // FIX-C71 (یافتهٔ ۷۱): اتصال PSR-3 به همان نمونهٔ لاگر پروژه — قبلاً
        // Psr\Log\LoggerInterface هیچ bindingی نداشت و هر کدِ PSR-3-محور
        // (کتابخانه‌ها) نمی‌توانست لاگر تزریق بگیرد. از آنجا که قرارداد پروژه
        // اکنون مستقیماً از PSR-3 ارث‌بری می‌کند، Core\Logger خودش یک
        // PSR-3 logger معتبر است.
        $container->singleton(\Psr\Log\LoggerInterface::class, function($c) {
            return $c->make(LoggerInterface::class);
        });

        // ── Cache ───────────────────────────────────────────
        // FIX-8a (audit واحد زمان — رجیستر):
        //   * CacheInterface → CacheManager wrapping همان Core\Cache singleton (زیرِ این): 
        //     set/getOrSet/remember «ثانیه»، put «دقیقه»، increment/decrement «ثانیه» با
        //     خروجی int|false (شکست مخزن = false برای گاردهای fail-closed مالی).
        //   * Core\RateLimiter رجیستر صریح ندارد و auto-wire می‌شود (Cache + EventDispatcher
        //     + Logger)؛ واحد decay آن «دقیقه» است (کامنت قرارداد در core/RateLimiter.php)
        //     — هیچ سرویسی نباید ثانیه به attempt() پاس دهد (FIX-8a: Contact/Ticket/2FA اصلاح شدند).
        $container->singleton(\App\Contracts\CacheInterface::class, function() {
            return new \App\Services\Cache\CacheManager(
                \Core\Cache::getInstance()
            );
        });

        // ── Contracts ───────────────────────────────────────
        $container->singleton(CircuitBreakerInterface::class, \Core\CircuitBreaker::class);
        $container->singleton(\App\Contracts\ValidatorFactoryInterface::class, \App\Services\ValidatorFactory::class);
        $container->singleton(\App\Contracts\AntiFraud\FraudGuardInterface::class, \App\Services\AntiFraud\FraudGuardService::class);

        // 🔒 Anti-Fraud Analytics Engines (graph analysis + ML scoring)
        $container->singleton(\App\Services\AntiFraud\GraphAnalysisService::class);
        $container->singleton(\App\Services\AntiFraud\MLFraudDetectionService::class);
        $container->singleton(\App\Models\VelocityAndScoreModel::class);

        // 🔧 Database analysis tooling
        $container->singleton(\App\Services\DatabaseAnalyzerService::class);
        $container->singleton(WalletServiceInterface::class, \App\Services\Wallet\WalletService::class);
        $container->singleton(CurrencyServiceInterface::class, \App\Services\CurrencyService::class);
        $container->singleton(NotificationServiceInterface::class, \App\Services\Notification\NotificationService::class);
        $container->singleton(\App\Contracts\EmailServiceInterface::class, \App\Services\EmailService::class);
        $container->singleton(\App\Contracts\UploadServiceInterface::class, \App\Services\UploadService::class);
        $container->singleton(\App\Contracts\OutboxServiceInterface::class, \App\Services\OutboxService::class);
        $container->singleton(\App\Contracts\MetricsCollectorInterface::class, \App\Services\Metrics\MetricsCollector::class);

        // ── Adapters ────────────────────────────────────────
        $container->singleton(\App\Adapters\VandarInquiryAdapter::class);
        $container->singleton(\App\Adapters\JibitInquiryAdapter::class);
        
        // تگ کردن آداپتورها برای مدیریت بهتر
        $container->tag([
            \App\Adapters\VandarInquiryAdapter::class,
            \App\Adapters\JibitInquiryAdapter::class
        ], 'bank_inquiry_adapters');

        $container->singleton(\App\Adapters\BankInquiryManager::class, function($c) {
            return new \App\Adapters\BankInquiryManager(
                $c->make(LoggerInterface::class),
                $c->tagged('bank_inquiry_adapters')
            );
        });
        $container->singleton(\App\Adapters\BankInquiryAdapter::class, \App\Adapters\BankInquiryManager::class);
        $container->singleton(\App\Adapters\CryptoVerificationAdapter::class, \App\Adapters\CryptoApiAdapter::class);
        $container->singleton(\App\Adapters\KycFaceVerificationAdapter::class, \App\Adapters\DeepFaceKycAdapter::class);

        // ── Idempotency ─────────────────────────────────────
        $container->singleton(\App\Services\Shared\IdempotencyService::class, function ($c) {
            return new \App\Services\Shared\IdempotencyService(
                $c->make(\Core\IdempotencyKey::class),
                $c->make(\Core\TransactionWrapper::class),
                $c->make(LoggerInterface::class),
                $c->make(\App\Services\DistributedLockService::class)
            );
        });

        // ── Payment Gateway Factory (با Resolver Callback) ──
        $container->singleton(\App\Services\Payment\PaymentGatewayFactory::class, function ($c) {
            return new \App\Services\Payment\PaymentGatewayFactory(
                logger: $c->make(LoggerInterface::class),
                gatewayResolver: fn(string $gateway): \App\Contracts\PaymentGatewayInterface => match ($gateway) {
                    'zarinpal' => $c->make(\App\Services\Payment\ZarinPalGateway::class),
                    'nextpay'  => $c->make(\App\Services\Payment\NextPayGateway::class),
                    'idpay'    => $c->make(\App\Services\Payment\IDPayGateway::class),
                    'dgpay'    => $c->make(\App\Services\Payment\DgPayGateway::class),
                    // ── S4-H3 FIX (S33-B4 audit): درگاه Mock همیشه-موفق بود و در
                    // پروداکشن هم قابل انتخاب (free money). fail-closed: در production
                    // resolve آن استثنا می‌دهد؛ فقط local/testing در دسترس است.
                    'mock'     => env('APP_ENV') === 'production'
                        ? throw new \App\Exceptions\PaymentGatewayException('درگاه Mock در محیط پروداکشن غیرفعال است')
                        : new \App\Services\Payment\MockPaymentGateway(),
                    // ── R70 / سگای ۸: درگاه آزمونِ stateful — verify واقعی
                    // مبلغ/authority + تأیید تکراری + بازپرداخت idempotent با state
                    // در Cache (TTL). همان گارد fail-closed پروداکشنِ 'mock'.
                    'mock_stateful' => env('APP_ENV') === 'production'
                        ? throw new \App\Exceptions\PaymentGatewayException('درگاه Mock در محیط پروداکشن غیرفعال است')
                        : new \App\Services\Payment\MockStatefulPaymentGateway(
                            $c->make(\App\Contracts\LoggerInterface::class),
                            $c->make(\Core\CircuitBreaker::class),
                            $c->make(\Core\Cache::class)
                        ),
                    default    => throw new \App\Exceptions\PaymentGatewayException("درگاه پرداخت پشتیبانی نمی‌شود: {$gateway}"),
                }
            );
        });

        // ── Payment Services ────────────────────────────────
        $container->singleton(\App\Services\Payment\PaymentCommandService::class, function ($c) {
            return new \App\Services\Payment\PaymentCommandService(
                $c->make(LoggerInterface::class),
                $c->make(\App\Models\PaymentLog::class),
                $c->make(\App\Services\Payment\PaymentGatewayFactory::class),
                $c->make(\App\Services\Shared\IdempotencyService::class),
                $c->make(\Core\Database::class),
                $c->make(WalletServiceInterface::class),
                $c->make(\App\Services\SagaOrchestrator::class),
                $c->make(CircuitBreakerInterface::class),
                $c->make(\Core\RateLimiter::class),
                $c->make(\App\Services\OutboxService::class)
            );
        });

        $container->singleton(\App\Services\Payment\PaymentDepositService::class, function ($c) {
            return new \App\Services\Payment\PaymentDepositService(
                $c->make(LoggerInterface::class),
                $c->make(\Core\Database::class),
                $c->make(WalletServiceInterface::class),
                $c->make(\App\Services\SagaOrchestrator::class),
                // FIX-S33-R15 (گزارش بخش ۱۳): آرگومان پنجم تزریق نمی‌شد ⇒ outbox=null
                // می‌ماند و record_outbox_events در approve دستی skip می‌شد؛ یعنی واریز
                // دستی کیف پول را شارژ می‌کرد ولی رویداد payment.completed هرگز ثبت
                // نمی‌شد (HandlePaymentCompleted: اعلان/XP/کمیسیون هرگز اجرا نمی‌شد).
                $c->make(\App\Contracts\OutboxServiceInterface::class)
            );
        });

        $container->singleton(\App\Services\Payment\PaymentAdminService::class);
        $container->singleton(\App\Services\Payment\PaymentService::class);

        // ── Ad System ───────────────────────────────────────
        $container->singleton(\App\Contracts\AdsRepositoryInterface::class, \App\Models\Ads::class);

        // ── Sentry Repositories ─────────────────────────────
        // 🛡️ T32-4 (SPLIT-7REPOS): هر Interface مخزن Sentry به Repository مجزایش bind
        // می‌شود (منطق قبلاً در SentryModel یکپارچه بود؛ SentryModel همچنان facade سازگار
        // با فراخوان‌های فعلی است). کد جدید باید interface مشخص را inject کند.
        $container->singleton(\App\Contracts\Sentry\SentryErrorRepositoryInterface::class, \App\Repositories\Sentry\SentryErrorRepository::class);
        $container->singleton(\App\Contracts\Sentry\SentryPerformanceRepositoryInterface::class, \App\Repositories\Sentry\SentryPerformanceRepository::class);
        $container->singleton(\App\Contracts\Sentry\SentryAlertRepositoryInterface::class, \App\Repositories\Sentry\SentryAlertRepository::class);
        $container->singleton(\App\Contracts\Sentry\SentryEscalationRepositoryInterface::class, \App\Repositories\Sentry\SentryEscalationRepository::class);
        $container->singleton(\App\Contracts\Sentry\SentryQueueRepositoryInterface::class, \App\Repositories\Sentry\SentryQueueRepository::class);
        $container->singleton(\App\Contracts\Sentry\SentryAuditRepositoryInterface::class, \App\Repositories\Sentry\SentryAuditRepository::class);
        $container->singleton(\App\Contracts\Sentry\SentryLogRepositoryInterface::class, \App\Repositories\Sentry\SentryLogRepository::class);
        $container->singleton(\App\Services\AdSystemManager::class, function($c) {
            $adapters = [];
            foreach ([
                \App\Adapters\AdTubeAdapter::class,
                \App\Adapters\AdSocialAdapter::class,
                \App\Adapters\CustomTaskAdapter::class,
                \App\Adapters\SeoAdAdapter::class,
                \App\Adapters\BannerAdapter::class,
                \App\Adapters\NotificationAdAdapter::class,
            ] as $adapterClass) {
                try {
                    $adapter = $c->make($adapterClass);
                    if ($adapter instanceof \App\Contracts\AdSystemContract) {
                        $adapters[$adapter->getType()] = $adapter;
                    }
                } catch (\Throwable $e) {
                    // Optional ad adapter unavailable; keep boot resilient.
                }
            }

            return new \App\Services\AdSystemManager(
                $c->make(\Core\Database::class),
                $c->make(LoggerInterface::class),
                $adapters,
                $c->make(\App\Contracts\AdsRepositoryInterface::class),
                $c->make(\App\Services\EscrowService::class),
                $c->make(\App\Services\SagaOrchestrator::class),
                $c->make(WalletServiceInterface::class),
                $c->make(\App\Services\Ads\AdsBudgetSettlementService::class),
                // 🛡️ FIX-COUPON-ADS-CAMPAIGN: سرویس کوپن برای تخفیف هنگام ساخت کمپین
                $c->make(\App\Services\Shared\CouponService::class),
                // 🛡️ FIX-X200: idempotency بیرونی ساگا با کلید کلاینت (replay = نتیجهٔ اصلی)
                $c->make(\App\Services\Shared\IdempotencyService::class)
            );
        });

        // ── Search Service ──────────────────────────────────
        $container->singleton(\App\Contracts\SearchServiceInterface::class, \App\Services\Search\SearchOrchestrator::class);
        $registerSearchProvider = function ($orchestrator, $c) {
            if ($orchestrator instanceof \App\Services\Search\SearchOrchestrator) {
                // 🛡️ H-23 FIX (S6-H2): تنها AdminSearchProvider ثبت می‌شد →
                // SearchOrchestrator::searchUser با findProvider(UserSearchProvider::class)
                // همیشه null می‌گرفت و بی‌صدا ['items'=>[], 'total'=>0] برمی‌گرداند؛
                // یعنی جستجوی سمت کاربر (AJAX سایدبار + صفحهٔ نتایج /search) همیشه خالی بود.
                // اکنون UserSearchProvider هم با همان الگوی fail-safe ثبت می‌شود و
                // hasProvider() از ثبت تکراری جلوگیری می‌کند (extend دوگانهٔ
                // interface + concrete ممکن است resolver را بیش از یک بار اجرا کند).
                try {
                    if (!$orchestrator->hasProvider(\App\Services\Search\AdminSearchProvider::class)) {
                        $orchestrator->registerProvider($c->make(\App\Services\Search\AdminSearchProvider::class));
                    }
                    if (!$orchestrator->hasProvider(\App\Services\Search\UserSearchProvider::class)) {
                        $orchestrator->registerProvider($c->make(\App\Services\Search\UserSearchProvider::class));
                    }
                } catch (\Throwable $e) {
                    // Optional provider; boot must remain resilient — but never silent:
                    // جستجوی ادمین/کاربر بی‌صدا خالی می‌ماند و کسی متوجه نمی‌شود.
                    // هم‌الگوی بقیهٔ best-effortهای همین فایل (@error_log گاردشده).
                    @error_log('[Chortke] Search provider registration failed: ' . $e->getMessage());
                }
            }
            return $orchestrator;
        };
        $container->extend(\App\Contracts\SearchServiceInterface::class, $registerSearchProvider);
        $container->extend(\App\Services\Search\SearchOrchestrator::class, $registerSearchProvider);

        // ── Event Listeners ─────────────────────────────────
        $container->singleton(\App\Listeners\ContentEventListeners::class);
        // FIX-R18C (S18-13 بازگردانی): رجیستریِ تک‌نمونهٔ CreateUserWalletListener حذف شد —
        // این لیسنر هرگز به هیچ رویدادی listen نمی‌شد (zombie registration؛ صفر-caller
        // راستی‌آزمایی شد) و کلاس آن طبق گارد dead_listener_and_event_classes_are_gone حذف می‌شود.
        $container->singleton(\App\Listeners\ReferralCommissionListener::class);
        $container->singleton(\App\Listeners\InfluencerEventListeners::class);
        $container->singleton(\App\Listeners\InvestmentEventListeners::class);
        // 🧹 VitrineEventListeners حذف شد (FIX-VITRINE-LISTENER): تمام عملیات مالی
        // ویترین (hold/refund/release) اکنون داخل Job/Saga با idempotency انجام
        // می‌شود (FinancialEscrowService) و رویدادهای vitrine.* صرفاً رکورد
        // انتگراسیونی هستند؛ اتصال مجدد این listener باعث پرداخت دوباره می‌شد.
        $container->singleton(\App\Listeners\WithdrawalListener::class);
        $container->singleton(\App\Listeners\ScoreUpdateListener::class);
        $container->singleton(\App\Listeners\ScoreProjectionListener::class);
        $container->singleton(\App\Listeners\EscrowListener::class);
        $container->singleton(\App\Listeners\HandlePaymentCompleted::class);
        $container->singleton(\App\Listeners\HandleLevelUpgraded::class);
        $container->singleton(\App\Listeners\HandleLevelDowngraded::class);
        $container->singleton(\App\Listeners\ClearSettingsCache::class);
        // 🛡️ FIX-ALERT-LISTENER: ثبت AlertRequestListener به‌عنوان singleton
        // (EventDispatcher فقط اگر Container->has() true باشد، با وابستگی‌ها می‌سازد؛
        //  در غیر این صورت new مستقیم می‌کند و وابستگی‌ها از دست می‌روند.)
        $container->singleton(\App\Listeners\AlertRequestListener::class);
        // 🛡️ FIX-X209: PersistAuditRecordListener هم باید در کانتینر باشد؛ وگرنه EventDispatcher
        // (که اول Container->has() را می‌سنجد) با newِ بدون آرگومان می‌سازد و سازندهٔ
        // دو-آرگومانی‌اش می‌شکند (event.listener_failed در پراب زندهٔ راند ۵۷ اثبات شد).
        $container->singleton(\App\Listeners\PersistAuditRecordListener::class);

        // ── 🛡️ FIX-R22-B1/B2/B4/B5 (سیم‌کشی رویدادهای بی‌شنوندهٔ راند ۲۱-C) ─────
        // singletonها پیش از ثبت listen() ساخته می‌شوند تا EventDispatcher (که
        // Container->has() را می‌سنجد) با وابستگی‌های کامل بسازد نه newِ بدون آرگومان.
        // FIX-R22-B1: ۱۰+ نقطهٔ تولید cache.invalidate (MessageModerationService ×۵،
        // UpdateLotteryChanceScoresJob، EscrowTimeoutJob، VitrineListingExpiryJob)
        // بی‌شنونده بودند (D1) — payload قرارداد: ['key' => string].
        $container->singleton(\App\Listeners\CacheInvalidateListener::class);
        // FIX-R22-B2: core/CircuitBreaker.php رویدادهای opened (:205) و closed (:144)
        // را dispatch می‌کرد اما شنونده‌ای ثبت نبود (D2؛ FIX-EV-8 ناتمام) — لاگ + audit_trail.
        $container->singleton(\App\Listeners\AuditCircuitBreakerState::class);
        // FIX-R22-B4: FeatureFlagChanged از دیسپچر واقعی عبور می‌کند (قبلاً در
        // FeatureFlagService::dispatchEvent با new مستقیم بی‌دیسپچر اجرا می‌شد — D5).
        $container->singleton(\App\Listeners\LogFeatureFlagChange::class);
        // FIX-R22-B5: شنوندهٔ audit سبک برای نام‌های رجیستری بی‌شنونده (فقط logger).
        $container->singleton(\App\Listeners\AuditRegistryEvent::class);

        $contentEvents = $container->make(\Core\EventDispatcher::class);
            $contentEvents->listen('content.revenue.payment_recorded', [\App\Listeners\ContentEventListeners::class, 'handleContentRevenuePaymentRecorded']);
            // 🧹 FIX-R22-B3: ثبت 'content.revenue_paid' حذف شد — تولیدکننده نداشت (D3)
            // و متد handleContentRevenuePaid از ContentEventListeners نیز حذف شد.
            // لحظهٔ واقعی پرداخت درآمد، ContentService::payRevenue است که رویداد
            // جایگزینِ سیم‌شدهٔ 'content.revenue.payment_recorded' را صادر می‌کند؛
            // دیسپچِ موازی نام قدیمی فقط اعلان تکراری می‌ساخت (handler قدیمی به همان
            // مسیر اعلان delegate می‌شد).
                        $contentEvents->listen('content.approved', [\App\Listeners\ContentEventListeners::class, 'handleContentApproved']);
                        // 🛡️ FIX-CONTENT-LISTENER-WIRING (P1 — pre-existing): متدهای
                        // handleContentRejected و handleContentPublished در ContentEventListeners
                        // نوشته شده بودند اما register نشده بودند → کاربر از رد شدن محتوایش و
                        // از انتشار آن بی‌خبر می‌ماند و کش جستجو بعد از انتشار باطل نمی‌شد.
                        $contentEvents->listen('content.rejected', [\App\Listeners\ContentEventListeners::class, 'handleContentRejected']);
                        $contentEvents->listen('content.published', [\App\Listeners\ContentEventListeners::class, 'handleContentPublished']);
                        $contentEvents->listen('influencer_order.completed', [\App\Listeners\InfluencerEventListeners::class, 'handleInfluencerOrderCompleted']);
                        $contentEvents->listen('influencer_order.refunded', [\App\Listeners\InfluencerEventListeners::class, 'handleInfluencerOrderRefunded']);
                        // 🛡️ FIX-INFLUENCER-LISTENER-WIRING (P0 — pre-existing): سه متد
                        // listener در InfluencerEventListeners نوشته شده بودند اما هرگز
                        // register نشده بودند → رویدادها dead می‌شدند:
                        //  • influencer.order_created → اینفلوئنسر از پیشنهاد تبلیغاتی جدید بی‌خبر می‌ماند
                        //  • influencer.order_rejected → جریمهٔ reputation اینفلوئنسر هرگز اعمال نمی‌شد
                        //  • influencer.profile_verified → جایزهٔ XP تأیید پروفایل + اعلان هرگز ارسال نمی‌شد
                        $contentEvents->listen('influencer.order_created', [\App\Listeners\InfluencerEventListeners::class, 'handleInfluencerOrderCreated']);
                        $contentEvents->listen('influencer.order_rejected', [\App\Listeners\InfluencerEventListeners::class, 'handleInfluencerOrderRejected']);
                        $contentEvents->listen('influencer.profile_verified', [\App\Listeners\InfluencerEventListeners::class, 'handleInfluencerProfileVerified']);
                        // 🛡️ FIX-INFLUENCER-ACCEPT-NOTIFY: رویداد influencer.order_accepted ثبت
                        // می‌شد اما نه listener داشت و نه اعلانی — سفارش‌دهنده از پذیرش سفارش بی‌خبر می‌ماند.
                        $contentEvents->listen('influencer.order_accepted', [\App\Listeners\InfluencerEventListeners::class, 'handleInfluencerOrderAccepted']);
                        $contentEvents->listen('investment.profit_applied', [\App\Listeners\InvestmentEventListeners::class, 'handleInvestmentProfitApplied']);
                        // 🧹 DEAD-CODE AUDIT FIX: InvestmentCreatedEvent با FQCN در outbox ثبت
                        // می‌شود (InvestmentCommandService:190) ولی هیچ listener ای به آن bind
                        // نبود — کمیسیون رفرال و اعلانِ ثبت سرمایه‌گذاری بی‌صدا از بین می‌رفت.
                        // processCommission خودش حصار idempotency درونی دارد (replay-safe).
                        $contentEvents->listen(\App\Events\InvestmentCreatedEvent::class, [\App\Listeners\InvestmentEventListeners::class, 'handleInvestmentCreated']);
                        $contentEvents->listen(\App\Events\WithdrawalCreatedEvent::class, [\App\Listeners\WithdrawalListener::class, 'handleWithdrawalCreated']);
                        $contentEvents->listen(\App\Events\WithdrawalApprovedEvent::class, [\App\Listeners\WithdrawalListener::class, 'handleWithdrawalApproved']);
                        // FIX-EVENT-WIRING-2: ثبت‌های قبلی 'score.updated'، 'score.delta_appended'
                        // و 'escrow.released' حذف شدند — هیچ producer ای با این نام‌های رشته‌ای
                        // dispatch نمی‌کند؛ رویدادها با FQCN در outbox ثبت می‌شوند و listenerها
                        // اکنون پایین‌تر با نام FQCN ثبت شده‌اند.
                        $contentEvents->listen('payment.completed', [\App\Listeners\HandlePaymentCompleted::class, 'handle']);
                        // L-29 Fix: اتصال listener ارتقای سطح تا اعلان/بج/audit پس از dispatch اجرا شود.
                        $contentEvents->listen(\App\Events\LevelUpgradedEvent::class, [\App\Listeners\HandleLevelUpgraded::class, 'handle']);
                        $contentEvents->listen(\App\Events\LevelDowngradedEvent::class, [\App\Listeners\HandleLevelDowngraded::class, 'handle']);
                        $contentEvents->listen(\App\Events\SettingsUpdated::class, [\App\Listeners\ClearSettingsCache::class, 'handle']);

        // ── P0-20 FIX: اتصال مصرف‌کننده‌های رویدادهای مالی outbox ─────────────
        // پیش از این، رویدادهای زیر توسط چند producer (جابِ پاداش تسک سفارشی حذف‌شده،
        // adminOverrideExecution سوشال‌تسک، refundOrder اینفلوئنسر، ...) در outbox
        // ثبت می‌شدند اما هیچ listener ای برایشان ثبت نشده بود؛ OutboxPublisher
        // آن‌ها را dispatch می‌کرد، هیچ‌کس نمی‌شنید و ردیف «published» می‌خورد —
        // یعنی واریزها و کمیسیون‌های وابسته به این رویدادها بی‌صدا گم می‌شدند.
        // همه‌ی producerها کلید idempotency صریح در metadata حمل می‌کنند و
        // WalletDepositRequestListener همان کلید را به IdempotencyService و
        // UNIQUE(transactions.idempotency_key) می‌سپارد؛ بنابراین retry رویداد
        // یا هم‌زمانی با مسیر مستقیم (پس از یکسان‌سازی کلیدها — P0-19) ضرب پول
        // ایجاد نمی‌کند.
        $container->singleton(\App\Listeners\WalletDepositRequestListener::class);
        $container->singleton(\App\Listeners\SocialTaskEventListeners::class);
        $contentEvents->listen('wallet.deposit.requested', [\App\Listeners\WalletDepositRequestListener::class, 'handle']);
        $contentEvents->listen('referral.commission.process', [\App\Listeners\ReferralCommissionListener::class, 'handle']);
        // FIX-R36-W3 (F-A19e-02): ثبت 'social_task.reward_approved' →
        // SocialTaskEventListeners::handleRewardApproved برداشته شد — رویداد تولیدکننده
        // ندارد (emit قدیمی مسیر override در S27D-F1 حذف شد) و اگر دوباره emit می‌شد،
        // آن شنونده پاداش را از جیب پلتفرم بدون burn اسکرو می‌پرداخت. خودِ متد هم
        // fail-closed شد (لاگ dead_event_blocked). پرداختِ پاداش فقط از
        // ApproveSocialTaskExecutionJob با escrow-burn.

        // ── 🛡️ FIX-R22-B1/B2/B4/B5 — ثبت شنونده‌های بی‌شنوندهٔ راند ۲۱-C ─────────
        // D1: کش‌های escrow/vitrine/lottery/moderation دیگر کهنه نمی‌مانند.
        $contentEvents->listen('cache.invalidate', [\App\Listeners\CacheInvalidateListener::class, 'handle']);
        // D2: تغییر وضعیت circuit breaker → لاگ ساختاریافته + audit_trail.
        $contentEvents->listen('circuit_breaker.opened', [\App\Listeners\AuditCircuitBreakerState::class, 'handleOpened']);
        $contentEvents->listen('circuit_breaker.closed', [\App\Listeners\AuditCircuitBreakerState::class, 'handleClosed']);
        // D4/observability: نام‌های رجیستری بدون شنونده (تولیدکنندهٔ درون‌کد در
        // FIX-DEAD-EVENT حذف شد؛ بازپخش outbox هنوز ممکن است دیسپچشان کند).
        $contentEvents->listen(\App\Events\Registry\EventRegistry::CRYPTO_DEPOSIT_CONFIRMED, [\App\Listeners\AuditRegistryEvent::class, 'handle']);
        $contentEvents->listen(\App\Events\Registry\EventRegistry::REFERRAL_COMMISSION_EARNED, [\App\Listeners\AuditRegistryEvent::class, 'handle']);
        $contentEvents->listen(\App\Events\Registry\EventRegistry::INFLUENCER_ORDER_PARTIAL_REFUNDED, [\App\Listeners\AuditRegistryEvent::class, 'handle']);
        // D5: FeatureFlagChanged — مسیر استاندارد (زنجیرهٔ CriticalFeatureChangedEvent
        // از داخل LogFeatureFlagChange برقرار می‌ماند).
        $contentEvents->listen(\App\Events\FeatureFlagChanged::class, [\App\Listeners\LogFeatureFlagChange::class, 'handle']);

        // ── 🛡️ FIX-R22-B7 — InvalidateSearchCacheListener (تکمیل FIX-S20-ISCL/DEADFILE) ──
        // پنج نامِ search-bust که تولیدکنندهٔ زنده دارند ولی شنوندهٔ هرگز ثبت نشده بود.
        // dispatcher پیلود غیر-Event را در GenericEvent بی‌نام می‌پیچد؛ نام رویداد را
        // مثل الگوی bootstrap ($projectionSyncEvents) با closure تزریق می‌کنیم.
        // M-07 (بخش ۳۲): شنوندهٔ باطل‌سازی کش جستجو هدفمند per-user شد — این ثبت
        // همان می‌ماند؛ منطق هدفمندی داخل خود listener اعمال می‌شود.
        $container->singleton(\App\Listeners\InvalidateSearchCacheListener::class);
        foreach ([
            'prediction.created',
            'prediction.updated',
            'lottery.created',
            'ticket.created',
            \App\Events\TaskCompletedEvent::class,
            // FIX (Task 4-a-1 / F-4b): رویدادهای مالی/برداشت که دادهٔ تازهٔ قابل‌جستجو
            // می‌سازند ولی شنوندهٔ باطل‌سازی نداشتند — payload هر دو user_id دارد →
            // باطل‌سازی هدفمند per-user (تگ search:user:{id}) و نه فلش کلی.
            //   • 'wallet.mutation.completed' — تنها رویداد واقعی موتاسیون کیف‌پول
            //     (WalletService outbox، event_name در payload؛ همان رویدادی که
            //     SearchProjectionListener از bootstrap می‌شنود).
            //   • WithdrawalApprovedEvent (FQCN) — تولیدکنندهٔ زنده:
            //     WithdrawalAdminService:184؛ payload: user_id/withdrawal_id/amount.
            // توجه: direct_message.sent/created تولیدکنندهٔ زنده ندارند (پین
            // SearchEventRegistrationRuntimeTest آن‌ها را orphan قفل کرده) → وصل
            // نشدند؛ تنها direct_message.deleted موجود است و خارج از دامنهٔ این راند.
            'wallet.mutation.completed',
            \App\Events\WithdrawalApprovedEvent::class,
        ] as $searchBustEvent) {
            $contentEvents->listen($searchBustEvent, static function (\Core\Event $event) use ($container, $searchBustEvent): void {
                $container->make(\App\Listeners\InvalidateSearchCacheListener::class)
                    ->handle($searchBustEvent, (array) $event->getData());
            });
        }

        // ── 🛡️ M-04 (بخش ۳۲) — سیم‌کشی رویدادهای واقعی به SearchProjectionListener ──
        // دو رویداد کلاس‌محورِ دارای producer زنده که بازوی آمادهٔ listener دارند ولی
        // هرگز در $projectionSyncEvents/bootstrap ثبت نشده بودند:
        //   • WithdrawalApprovedEvent (WithdrawalAdminService:184) → 'withdrawal.approved'
        //   • EscrowReleasedEvent (EscrowService:359) → 'escrow.released'
        // ticket.updated و bank_card.* تولیدکنندهٔ رویدادی ندارند (audit_trail فقط
        // رکورد می‌سازد، dispatch نمی‌کند) — طبق قرارداد «فقط رویداد واقعی سیم شود»
        // عمداً وصل نشدند. الگوی ثبت، همان closure تزریق نامِ کانونیک است.
        try {
            $container->singleton(\App\Services\Search\SearchProjectionListener::class);
            foreach ([
                \App\Events\WithdrawalApprovedEvent::class => 'withdrawal.approved',
                \App\Events\EscrowReleasedEvent::class     => 'escrow.released',
            ] as $projectionEventClass => $projectionCanonicalName) {
                $contentEvents->listen(
                    $projectionEventClass,
                    static function (\Core\Event $event) use ($container, $projectionCanonicalName): void {
                        $container->make(\App\Services\Search\SearchProjectionListener::class)
                            ->handle($projectionCanonicalName, (array) $event->getData());
                    }
                );
            }
        } catch (\Throwable $projectionWiringEx) {
            // best-effort: همگام‌سازی جستجو غیربحرانی است و نباید boot را متوقف کند.
        }

        // ── S3-M7 FIX (S33-B3 audit): جریمهٔ trust برای رد شدن تسک هیچ‌وقت شلیک
        // نمی‌شد — handleTaskRejected به هیچ رویدادی وصل نبود و dispatch هم قبلاً
        // حذف شده بود («رویداد بی‌اثر» زنجیره را از دو سر بریده بود). اتصال دو سر
        // زنجیره: ثبت listener + تولید رویداد در RejectSocialTaskExecutionJob +
        // dedup_id per-execution (تکمیل FIX-S18-6) در خود listener.
        $contentEvents->listen('social_task.rejected', [\App\Listeners\SocialTaskEventListeners::class, 'handleTaskRejected']);

        // ── 🛡️ FIX-VITRINE-DEAD-EVENTS (ممیزی outbox ۲۰۲۶-۰۸-۲۸) ────────────────
        // ۱۴ رویداد vitrine.* به outbox ثبت می‌شدند ولی هیچ listener ای نداشتند:
        // کاربران ویترین برای تایید/رد/استرداد/آزادسازی وجه/انقضا/امتیاز/پذیرش
        // درخواست/حل اختلاف هیچ اعلانی دریافت نمی‌کردند (رویدادها بی‌صدا published
        // می‌شدند). VitrineNotificationListener فقط اعلان می‌فرستد — هیچ mutation
        // مالی ندارد (پرداخت‌ها داخل Jobها با saga/idempotency انجام می‌شوند).
        $container->singleton(\App\Listeners\VitrineNotificationListener::class);
        $contentEvents->listen('vitrine.listing_created',    [\App\Listeners\VitrineNotificationListener::class, 'handleListingCreated']);
        $contentEvents->listen('vitrine.listing_approved',   [\App\Listeners\VitrineNotificationListener::class, 'handleListingApproved']);
        $contentEvents->listen('vitrine.listing_rejected',   [\App\Listeners\VitrineNotificationListener::class, 'handleListingRejected']);
        $contentEvents->listen('vitrine.admin_refunded',     [\App\Listeners\VitrineNotificationListener::class, 'handleAdminRefunded']);
        $contentEvents->listen('vitrine.refund_requested',   [\App\Listeners\VitrineNotificationListener::class, 'handleRefundRequested']);
        $contentEvents->listen('vitrine.dispute_resolved',   [\App\Listeners\VitrineNotificationListener::class, 'handleDisputeResolved']);
        $contentEvents->listen('vitrine.escrow.released',    [\App\Listeners\VitrineNotificationListener::class, 'handleEscrowReleased']);
        $contentEvents->listen('vitrine.escrow_expired',     [\App\Listeners\VitrineNotificationListener::class, 'handleEscrowExpired']);
        $contentEvents->listen('vitrine.listing_expired',    [\App\Listeners\VitrineNotificationListener::class, 'handleListingExpired']);
        $contentEvents->listen('vitrine.listing_rated',      [\App\Listeners\VitrineNotificationListener::class, 'handleListingRated']);
        $contentEvents->listen('vitrine.request_accepted',   [\App\Listeners\VitrineNotificationListener::class, 'handleRequestAccepted']);
        // FIX-R36-W3 (F-A19e-06): vitrine.request_rejected در VitrineService::rejectRequest
        // تولید می‌شد ولی شنونده نداشت (از ۱۴ رویدادِ FIX-VITRINE-DEAD-EVENTS جا مانده بود)
        // → درخواست‌کنندهٔ خرید از رد شدن درخواستش هیچ اعلانی نمی‌گرفت در حالی که
        // request_accepted اعلان دارد (نامتقارن).
        $contentEvents->listen('vitrine.request_rejected',   [\App\Listeners\VitrineNotificationListener::class, 'handleRequestRejected']);

        // ── 🛡️ FIX-OUTBOX-DEAD-WALLET (ممیزی outbox ۲۰۲۶-۰۸-۲۸) ─────────────────
        // استردادهای dead-event اصلاح شدند تا از مسیر زنده‌ی wallet.deposit.requested
        // پردازش شوند (CUSTOM_TASK_REFUNDED x3 و DISPUTE_RESOLVED_REFUND و
        // BANNER_REVENUE_GENERATED هیچ listener ای نداشتند → پول در outbox گم
        // می‌شد). جزئیات در خود فایل‌های:
        // AdminCustomTaskService / DisputeCommandService / BannerService.

        // ── FIX-EVENT-WIRING-2 (بازبینی شنونده‌ها پس از ریفکتور جاب‌محور) ────────
        // ریشه‌ی مشکل: در ریفکتورهای قبلی، منطق مالی داخل Job/Saga منتقل شد و
        // اثرات جانبی (XP، اعلان، audit، بازکردن قابلیت‌ها) به رویداد و listener
        // سپرده شد؛ اما بخش زیادی از listenerها هرگز به EventDispatcher وصل
        // نشدند یا روی نامِ رویدادی ثبت شدند که با نامِ ثبت‌شده در outbox
        // (FQCN کلاس رویداد) یکی نبود. نتیجه: رویدادها dispatch می‌شدند و
        // بی‌شنونده می‌ماندند. این بلوک اتصال‌های جاافتاده را تکمیل می‌کند:
        //
        // ۱) TaskCompletedEvent — تکمیل تسک سفارشی (منبع درآمدی مهم):
        //    هم dispatch مستقیم (AdminCustomTaskService) و هم از outbox
        //    (CustomTaskModerationService) می‌آید. بدون این اتصال، کاربر پس از
        //    تایید تسک نه XP می‌گرفت، نه اعلان، نه امتیاز اعتماد.
        // ۲) DisputeOpenedEvent — از outbox سرویس EscrowService ثبت می‌شود؛
        //    بدون listener، ادمین‌ها از باز شدن اختلاف باخبر نمی‌شدند.
        // ۳) KYCApprovedEvent — از outbox سرویس KYCCommandService؛ بدون
        //    listener، قابلیت‌ها و سقف برداشت کاربر پس از تایید هویت به‌روز
        //    نمی‌شد.
        // ۴) notification.requested (شکل استاندارد user_id/title/message) —
        //    ۱۶+ نقطه‌ی producer در outbox این شکل را ثبت می‌کنند؛
        //    OutboxPublisher فقط شکل ['notification'=>['method'=>..]] را مستقیم
        //    پردازش می‌کند و بقیه به dispatchOrFail می‌رسد که بی‌شنونده بود.
        // ۵) rate_limit.exceeded — RateLimiter مستقیم dispatch می‌کند؛ هشدار
        //    امنیتی ادمین و flag شدن IP بی‌صدا رها می‌شد.
        // ۶) fraud.score_updated — از outbox سرویس FraudDetectionService؛
        //    پردازش هشدار امتیاز تقلب بالا انجام نمی‌شد.
        // ۷) EscrowReleasedEvent / ScoreDeltaAppendedEvent / ScoreUpdatedEvent —
        //    در outbox با FQCN ثبت می‌شوند؛ listenerها قبلاً روی نام‌های رشته‌ای
        //    ('escrow.released', 'score.updated', 'score.delta_appended') ثبت
        //    شده بودند که هیچ producer ای با آن نام‌ها dispatch نمی‌کرد. نام
        //    ثبت به FQCN اصلاح شد (ثبت‌های قبلی حذف شدند چون تولیدکننده‌ای
        //    ندارند). امضای listenerها نیز برای پذیرش GenericEvent ناهمگام
        //    سازگار شد.
        // ۸) UserRegisteredEvent / auth.login / CriticalFeatureChangedEvent —
        //    ثبت audit ثبت‌نام/ورود و هشدار ادمین برای تغییر فیچر فلگ بحرانی.
        //
        // نکته‌ی سازگاری: listenerهایی که ممکن است هم رویداد تایپ‌دار (dispatch
        // مستقیم) و هم GenericEvent (انتشار outbox) دریافت کنند، امضای
        // \Core\Event گرفته‌اند و داده را از getData() می‌خوانند.
        $container->singleton(\App\Listeners\TaskCompletedListener::class);
        $container->singleton(\App\Listeners\DisputeListener::class);
        $container->singleton(\App\Listeners\KYCListener::class);
        $container->singleton(\App\Listeners\NotificationRequestListener::class);
        $container->singleton(\App\Listeners\HandleRateLimitExceeded::class);
        $container->singleton(\App\Listeners\ProcessFraudAlert::class);
        $container->singleton(\App\Listeners\LogUserRegisteredActivity::class);
        $container->singleton(\App\Listeners\LogUserLoggedInActivity::class);
        $container->singleton(\App\Listeners\AlertAdminOnCriticalFeatureChange::class);
        // 🛡️ WIRE-DEAD-EVENT (۹۰-c): شنوندهٔ trust.critical_drop — اعلان ادمین در
        // افت شدید امتیاز اعتماد (TrustService در outbox ثبت می‌کند؛ OutboxPublisher
        // با FIX-X347 آن را به همین نام دیسپچ می‌کند). فقط هشدار — بدون auto-ban.
        $container->singleton(\App\Listeners\AlertAdminOnCriticalTrustDrop::class);

        // ۱) تسک سفارشی — مسیر درآمدی
        $contentEvents->listen(\App\Events\TaskCompletedEvent::class, [\App\Listeners\TaskCompletedListener::class, 'handle']);
        // ۲) اختلاف باز شد → اعلان ادمین + audit
        $contentEvents->listen(\App\Events\DisputeOpenedEvent::class, [\App\Listeners\DisputeListener::class, 'handle']);
        // ۳) تایید هویت → بازکردن قابلیت‌ها + سقف برداشت + اعلان
        $contentEvents->listen(\App\Events\KYCApprovedEvent::class, [\App\Listeners\KYCListener::class, 'handle']);
        // ۴) اعلان‌های استاندارد از outbox
        $contentEvents->listen('notification.requested', [\App\Listeners\NotificationRequestListener::class, 'handle']);
        // ۵) عبور از محدودیت نرخ → هشدار امنیتی ادمین + فلگ کردن IP مشکوک
        $contentEvents->listen('rate_limit.exceeded', [\App\Listeners\HandleRateLimitExceeded::class, 'handle']);
        // ۶) امتیاز تقلب بالا → هشدار داشبورد امنیت
        $contentEvents->listen('fraud.score_updated', [\App\Listeners\ProcessFraudAlert::class, 'handle']);
        // ۷) رویدادهای escrow/score که با FQCN در outbox ثبت می‌شوند
        $contentEvents->listen(\App\Events\EscrowReleasedEvent::class, [\App\Listeners\EscrowListener::class, 'handle']);
        $contentEvents->listen(\App\Events\ScoreDeltaAppendedEvent::class, [\App\Listeners\ScoreProjectionListener::class, 'handle']);
        $contentEvents->listen(\App\Events\ScoreUpdatedEvent::class, [\App\Listeners\ScoreUpdateListener::class, 'handle']);
        // ۸) ثبت‌نام/ورود → audit و هشدار فیچر فلگ بحرانی
        $contentEvents->listen(\App\Events\UserRegisteredEvent::class, [\App\Listeners\LogUserRegisteredActivity::class, 'handle']);
        $contentEvents->listen('auth.login', [\App\Listeners\LogUserLoggedInActivity::class, 'handle']);
        $contentEvents->listen(\App\Events\CriticalFeatureChangedEvent::class, [\App\Listeners\AlertAdminOnCriticalFeatureChange::class, 'handle']);
        // ۹) افت شدید اعتماد (از outbox با payload event_name) → اعلان ادمین (۹۰-c)
        $contentEvents->listen('trust.critical_drop', [\App\Listeners\AlertAdminOnCriticalTrustDrop::class, 'handle']);


        // ── Auth & Others ───────────────────────────────────
        $container->singleton(\App\Services\Auth\AuthService::class);

        // 🛡️ FIX-SENTRY-INIT: راه‌اندازی SentryExceptionHandler شخصی
        // ─────────────────────────────────────────────────────────────────────
        // کشف‌شده: کلاس SentryExceptionHandler هرگز ساخته یا setInstance نمی‌شد،
        // در نتیجه تمام گزارش‌های خطا/کوئری (در Database، BackupService،
        // QueueWorker، SystemMonitoringService و غیره) ساکتاً رها می‌شدند.
        //
        // این بلوک:
        //   ۱) زنجیره‌ی وابستگی را دستی می‌سازد تا از circular dependency
        //      (SentryModel ↔ AlertDispatcher) جلوگیری شود.
        //   ۲) تحت try/catch fail-safe قرار دارد: هرگز boot را خراب نمی‌کند.
        //      اگر Sentry به دیتابیس دسترسی نداشت، فقط warning لاگ می‌شود
        //      و برنامه معمولی راه‌اندازی می‌شود.
        //   ۳) فقط در محیط غیر-test فعال می‌شود (PHPUnit خودش handler می‌سازد).
        try {
            if (!defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
                // مرتبه‌ی ثبت: ابتدا SentryModel (نیازمند AppSettings، Core\Queue، Logger، Database)
                $sentryModel = new \App\Models\SentryModel(
                    $container->make(\Core\Database::class),
                    $container->make(LoggerInterface::class),
                    $container->make(\App\Services\Settings\AppSettings::class),
                    $container->make(\Core\Queue::class),
                );

                // سپس AlertDispatcher (همان model را پاس می‌دهیم تا circular حل شود)
                $alertDispatcher = new \App\Services\Sentry\Alerting\AlertDispatcher(
                    $sentryModel,
                    $container->make(LoggerInterface::class),
                    $container->make(\Core\EventDispatcher::class),
                    $container->make(\App\Services\Settings\AppSettings::class),
                );

                // دو مانیتور اصلی
                // 🛡️ FIX-S31RR2-S: environment از config (config/sentry.php ←
                // SENTRY_ENVIRONMENT) — پیش‌تر هاردکد 'production' بود و تفکیک
                // محیط ایسوها در استقرار staging بی‌اثر. پیش‌فرض همان production.
                $errorMonitor = new \App\Services\Sentry\ErrorMonitoring\SentryErrorMonitor(
                    $sentryModel,
                    $alertDispatcher,
                    $container->make(\App\Contracts\CacheInterface::class),
                    ['environment' => str_value(config('sentry.environment', 'production'))],
                );
                $performanceMonitor = new \App\Services\Sentry\PerformanceMonitoring\SentryPerformanceMonitor(
                    $sentryModel,
                    $container->make(\Core\Logger::class),
                    $alertDispatcher,
                );

                // Handler نهایی — CacheInterface برای Circuit Breaker چندپردازشی (Redis/APCu)
                $sentryHandler = new \App\Services\Sentry\SentryExceptionHandler(
                    $errorMonitor,
                    $performanceMonitor,
                    $container->make(\Core\Logger::class),
                    $container->make(\Core\Session::class),
                    $container->make(\App\Contracts\CacheInterface::class),
                );

                // ثبت static instance (تا صدا‌زننده‌های static کار کنند)
                \App\Services\Sentry\SentryExceptionHandler::setInstance($sentryHandler);

                // ثبت در Container برای واکشی بعدی
                $container->instance(\App\Services\Sentry\SentryExceptionHandler::class, $sentryHandler);

                // فعال‌سازی error/exception/shutdown handlers
                $sentryHandler->register();

                // 🛡️ FIX-ALERT-LISTENER + FIX-X209 — ⚠️ F-A19e-01 (موج رفع ۲):
                // ثبت AlertRequestListener و PersistAuditRecordListener از درون این
                // بلوک حذف شد و به «بیرونِ» try/catch والدِ Sentry منتقل گردید
                // (پایین‌تر، هم‌الگوی HandleAccountDeleted — درس موج ۱). هر Throwable
                // در زنجیرهٔ سنگین SentryModel→AlertDispatcher→مانیتورها→Handler
                // نباید سیم‌کشی alert.requested / AuditRecordedEvent را بپراند؛
                // وگرنه AuditTrail::record() رویداد را منتشر و true برمی‌گرداند ولی
                // هیچ ردیفی در audit_trail نمی‌نشیند و هشدارهای بحرانی به
                // event.no_listeners می‌خورند (شکست ممیزی به‌صورت بی‌صدا).
                //
                // FIX-ALERT-LISTENER (تاریخچه): AlertRequestListener وجود داشت ولی
                // هیچ‌جا subscribe نشده بود و AlertDispatcher::dispatch() همیشه به
                // alert.no_listeners می‌رسید. FIX-X209: PersistAuditRecordListener —
                // دقیقاً همان کلاس باگ برای audit_trail.
            }
        } catch (\Throwable $e) {
            // Fail-safe: اگر Sentry به‌هر دلیل initialize نشد، boot ادامه می‌یابد.
            // تمام صدا‌زننده‌های static (`captureException`, `trackQuery` و غیره)
            // با try/catch داخلی خود محافظت شده‌اند و فقط ساکت رها می‌شوند.
            try {
                if (function_exists('error_log')) {
                    error_log('[Chortke] SentryExceptionHandler initialization failed: ' . $e->getMessage());
                }
            } catch (\Throwable) { /* intentional: listener registration is best-effort */ }
        }

        // 🛡️ FIX-R36-W2-E (F-A19e-01): ثبت AlertRequestListener + PersistAuditRecordListener
        // «بیرون» از بلوک fail-safe Sentry — هم‌الگوی HandleAccountDeleted (درس موج ۱).
        // این دو شنونده فقط به EventDispatcher وابسته‌اند (AlertDispatcher با autowire
        // مستقل از موفقیتِ Sentry ساخته می‌شود)؛ حذف هر وابستگی‌شان به سلامتِ زنجیرهٔ
        // Sentry، تضمین می‌کند audit_trail و هشدارهای بحرانی هرگز قربانیِ شکست
        // init سنتری نشوند. نگه‌داشتن گارد PHPUnit: رفتار محیط تست عین baseline می‌ماند
        // (شنونده‌ها زیر PHPUnit ثبت نمی‌شدند و همچنان نمی‌شوند).
        if (!defined('PHPUNIT_COMPOSER_INSTALL') && !defined('__PHPUNIT_PHAR__')) {
            // 🛡️ FIX-ALERT-LISTENER: ثبت AlertRequestListener روی 'alert.requested'
            try {
                $dispatcher = $container->make(\Core\EventDispatcher::class);
                $dispatcher->listen(
                    'alert.requested',
                    [\App\Listeners\AlertRequestListener::class, 'handle']
                );
                // همچنین برای AlertRequestedEvent کلاس‌محور (اگر کسی با کلاس dispatch کند)
                $dispatcher->listen(
                    \App\Events\AlertRequestedEvent::class,
                    [\App\Listeners\AlertRequestListener::class, 'handle']
                );
            } catch (\Throwable $listenerEx) {
                // best-effort: alerting غیربحرانی است
                @error_log('[Chortke] AlertRequestListener registration failed: ' . $listenerEx->getMessage());
            }

            // 🛡️ FIX-X209: ثبت PersistAuditRecordListener روی AuditRecordedEvent
            try {
                $auditDispatcher = $container->make(\Core\EventDispatcher::class);
                $auditDispatcher->listen(
                    \App\Events\AuditRecordedEvent::class,
                    [\App\Listeners\PersistAuditRecordListener::class, 'handle']
                );
            } catch (\Throwable $auditListenerEx) {
                // best-effort: audit غیربحرانی است
                @error_log('[Chortke] PersistAuditRecordListener registration failed: ' . $auditListenerEx->getMessage());
            }
        }

        // 🛡️ FIX-R36-W1 (بازگردانی سیم‌کشی S28 گم‌شده در بازسازی sandbox) — هم‌راستا با
        // درس F-A19e-01: ثبت «بیرون» از بلوک fail-safe Sentry انجام می‌شود تا هیچ
        // Throwable در زنجیرهٔ Sentry، سیم‌کشی رویداد حیاتیِ حذف حساب را نپراند.
        // HandleAccountDeleted بازِ تبلیغ فعال/سرمایه‌گذاری pending را می‌بندد و
        // آدیت نهایی account.deleted را در audit_trail (دفتر حسابرسی اصلی —
        // FIX-S31-14 تکمیل) + audit_logs (نمای legacy) ثبت می‌کند.
        try {
            $container->singleton(\App\Listeners\HandleAccountDeleted::class);
            $accountEvents = $container->make(\Core\EventDispatcher::class);
            $accountEvents->listen(
                \App\Events\AccountDeletedEvent::class,
                [\App\Listeners\HandleAccountDeleted::class, 'handle']
            );
        } catch (\Throwable $accountWiringEx) {
            @error_log('[Chortke] HandleAccountDeleted registration failed: ' . $accountWiringEx->getMessage());
        }

        // ── Validator Factory (Constructor Injection for Database) ──
        \App\Validators\BaseFormRequest::setValidatorFactory(
            $container->make(\App\Contracts\ValidatorFactoryInterface::class)
        );
    }

    /**
     * FIX-M1M8: reset صریح گارد idempotent — فقط برای ایزوله‌سازی تست‌ها.
     * در production هرگز نباید فراخوانی شود.
     */
    public static function resetRegistrationState(): void
    {
        self::$registeredContainerFingerprint = null;
    }
}
