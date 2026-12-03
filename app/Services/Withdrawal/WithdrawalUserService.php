<?php

declare(strict_types=1);

namespace App\Services\Withdrawal;

use App\Services\SagaOrchestrator;
use App\Contracts\WalletServiceInterface;
use App\Models\Withdrawal;
use App\Exceptions\BusinessException;
use App\Contracts\LoggerInterface;
use App\Services\KYCService;
use App\Services\AntiFraud\FraudGuardService;
use App\Services\BankCardService;
use Core\Database;
use App\Services\Shared\IdempotencyService;


/**
 * WithdrawalUserService - مدیریت درخواست‌های برداشت با امنیت ساگا
 *
 * علاوه بر اجرای ساگا، یک لایه‌ی guard متمرکز (guardCanCreateWithdrawal) فراهم می‌کند که
 * پیش از هر برداشت، احراز هویت (KYC)، گیت ضدتقلب، نبودِ درخواست در انتظار و سقف روزانه را
 * بررسی می‌کند. این لایه قبلاً وجود داشت اما از سرویس حذف شده بود؛ نبودِ آن یعنی مسیر
 * store() می‌توانست بررسی‌های KYC/pending را دور بزند (خلأ امنیتی) — اکنون بازگردانده شده است.
 */
class WithdrawalUserService
{
    // Evaluates user balance before processing requests
    private Database $db;
    private KYCService $kycService;
    private WalletServiceInterface $wallet;
    private FraudGuardService $fraudGuard;
    private BankCardService $bankCardService;
    private WithdrawalQueryService $queryService;
    private Withdrawal $model;
    private IdempotencyService $idempotencyService;
    /*
    | FIX-YAFTE6 (یافته ۶): همان‌الگو برای outbox — پیش‌فرض صریح null
    | (دسترسی قبل از initialization در مسیر بدون-constructor ممنوع نباشد).
    */
    private ?\App\Services\OutboxService $outbox = null;
    private SagaOrchestrator $sagaOrchestrator;
    /** FIX-S34-B14-F02: منبع واحد سیاست حداقل برداشت (nullable — فالبک به پیش‌فرض‌ها) */
    /*
    | FIX-YAFTE6 (یافته ۶): پراپرتی nullable بدون «= null» — در PHP 8.x مقداردهی
    | اولیه ندارد و هر دسترسی (نمونه‌سازی بدون constructor/ unserialize)
    | «must not be accessed before initialization» می‌گیرد. پیش‌فرض صریح null.
    */
    private ?\App\Services\Settings\AppSettings $appSettings = null;

    public function __construct(
        Database $db,
        KYCService $kycService,
        WalletServiceInterface $wallet,
        FraudGuardService $fraudGuard,
        BankCardService $bankCardService,
        WithdrawalQueryService $queryService,
        Withdrawal $model,
        IdempotencyService $idempotencyService,
        SagaOrchestrator $sagaOrchestrator,
        ?\App\Services\OutboxService $outbox = null,
        ?\App\Services\Settings\AppSettings $appSettings = null
    ) {
        $this->db = $db;
        $this->kycService = $kycService;
        $this->wallet = $wallet;
        $this->fraudGuard = $fraudGuard;
        $this->bankCardService = $bankCardService;
        $this->queryService = $queryService;
        $this->model = $model;
        $this->idempotencyService = $idempotencyService;
        $this->outbox = $outbox;
        $this->sagaOrchestrator = $sagaOrchestrator;
        $this->appSettings = $appSettings;
    }

    /**
     * لایه‌ی guard متمرکز پیش از ثبت برداشت.
     *
     * @throws BusinessException در صورت عدم احراز شرایط (مبلغ نامعتبر، عدم KYC، تقلب، درخواست باز، سقف روزانه)
     */
    /** @param array<string, mixed> $payload */
    public function guardCanCreateWithdrawal(int $userId, array $payload): void
    {
        // ۱) اعتبارسنجی مبلغ
        $amount = str_value($payload['amount'] ?? '0');
        if (!is_numeric($amount) || bccomp($amount, '0', 4) <= 0) {
            throw new BusinessException('مبلغ برداشت نامعتبر است');
        }

        $currency = strtolower(str_value($payload['currency'] ?? 'irt'));
        // FIX-R19-A3-9: whitelist ارز — مقادیر خارج از ['irt','usdt'] (بعد از نرمال‌سازی حروف
        // کوچک) به‌جای رفتن به مسیر دوگانهٔ «حداقلِ IRT + مقصد رمزارز» به‌صورت یکپارچه IRT
        // در نظر گرفته می‌شوند (ثبت هشدار در Sentry). سازگار با منطق فعلی و بدون reject سخت.
        if (!in_array($currency, ['irt', 'usdt'], true)) {
            \App\Services\Sentry\SentryExceptionHandler::captureMessage('withdrawal.unknown_currency_fallback_irt', 'warning', $userId, [
                'currency' => str_value($payload['currency'] ?? ''),
            ]);
            $currency = 'irt';
        }
        // FIX-S34-B14-F02 (گزارش بخش ۱۴): حداقل برداشت باید از منبع واحد سیاست
        // (AppSettings) خوانده شود، نه عدد هاردکد — قبلاً ۵۰٬۰۰۰/۱۰ تثبیت شده بود و
        // تغییر تنظیم پنل ادمین در API و سرویس بی‌اثر می‌ماند (ناسازگاری با validator وب).
        // FIX-S34-B14-F06: قاعدهٔ «تومان اعشاری ممنوع» هم به این نقطهٔ سروریِ مشترک
        // وب/API منتقل شد — قبلاً فقط validator وب آن را می‌دید و مسیر API عبور می‌کرد.
        if ($currency === 'irt' && str_contains($amount, '.') && preg_match('/\.[0-9]*[1-9]/', $amount)) {
            throw new BusinessException('مبلغ تومان نمی‌تواند اعشاری باشد');
        }
        $minAmount = $this->appSettings !== null
            ? str_value($this->appSettings->get($currency === 'usdt' ? 'min_withdrawal_usdt' : 'min_withdrawal_irt', $currency === 'usdt' ? '10' : '50000'))
            : ($currency === 'usdt' ? '10' : '50000');
        if (bccomp($amount, $minAmount, 8) < 0) {
            throw new BusinessException("مبلغ وارد شده کمتر از حداقل مجاز است");
        }

        if ($currency === 'irt') {
            $cardId = int_value($payload['bank_card_id'] ?? 0);
            if ($cardId <= 0 || !$this->bankCardService->findVerifiedCardForUser($userId, $cardId)) {
                throw new BusinessException('کارت بانکی تأییدشده معتبر برای برداشت انتخاب نشده است');
            }
        } else {
            // 🛡️ FIX #2 (P1): مسیر API از CreateWithdrawalRequest رد نمی‌شود؛ این گارد
            // تنها نقطهٔ مشترک وب/API است، پس مقصد برداشت رمزارز اینجا هم (مانند فرم وب)
            // الزامی می‌شود — وگرنه پول بدون مقصد مشخص قفل و تسویه می‌شد.
            $walletAddress = trim(str_value($payload['crypto_wallet'] ?? ''));
            $network = strtoupper(trim(str_value($payload['crypto_network'] ?? '')));
            // 🛡️ FIX-CH19: validator کانونی شبکه‌ای به‌جای فقط طول — آدرس ناسازگار
            // با شبکه دیگر ثبت نمی‌شود و وجه برای مقصد غیرقابل‌ارسال قفل نمی‌ماند.
            \App\Support\CryptoAddressValidator::assertValid($network, $walletAddress);
        }

        // ۲) احراز هویت (KYC)
        if (!$this->kycService->isApproved($userId)) {
            throw new BusinessException('برای برداشت وجه ابتدا باید احراز هویت کنید');
        }

        // ۴) جلوگیری از درخواست‌های همزمان/در انتظار
        if ($this->queryService->hasPendingWithdrawal($userId, true)) {
            throw new BusinessException('شما یک درخواست برداشت در انتظار دارید');
        }

        // 🛡️ FIX #6 (P2): قاعدهٔ «روزی یک برداشت» قبلاً فقط روی GET فرم اعمال می‌شد؛
        // POST مستقیم یا API همان روزِ لغو/تسویه، درخواست دوم می‌زد. اکنون در لایهٔ
        // guard مشترک وب/API اعمال می‌شود تا با پیام فرم («امروز یکبار برداشت کرده‌اید»)
        // هم‌راستا باشد.
        if (!$this->wallet->canWithdrawToday($userId)) {
            throw new BusinessException('شما امروز یکبار برداشت کرده‌اید؛ فردا می‌توانید دوباره درخواست دهید');
        }

        // ۵) سقف برداشت روزانه/هفتگی (W-10) — مقادیر از تنظیمات پنل ادمین خوانده می‌شوند.
        $this->assertWithinWithdrawalLimits($userId, $currency, $amount);

        // ۶) گیت ضدتقلب بعد از validation/limit تا خطاهای business-rule دقیق‌تر گزارش شوند
        $risk = $this->fraudGuard->checkAction($userId, 'withdrawal.create', [
            'amount'   => $amount,
            'currency' => $payload['currency'] ?? 'irt',
            'ip'       => $payload['ip'] ?? null,
        ]);
        if (empty($risk['allowed'])) {
            throw new BusinessException('درخواست برداشت به دلیل محدودیت‌های امنیتی مجاز نیست');
        }
    }

    /**
     * سقف برداشت روزانه/هفتگی/ماهانه (W-10) — از guardCanCreateWithdrawal و از
     * بازبینیِ پس از قفل (reassertWithdrawalRulesAfterWalletLock) استفاده می‌شود تا
     * پیام‌ها و سِمانتیک قواعد دقیقاً یکسان بماند.
     */
    private function assertWithinWithdrawalLimits(int $userId, string $currency, string $amount): void
    {
        $limits = $this->queryService->getLimitsForUser($userId, $currency);

        $usedToday = str_value($limits['used_today'] ?? '0');
        $dailyLimit = str_value($limits['daily_limit'] ?? '0');

        // مجموع برداشت‌های فعلی + درخواست جدید نباید از سقف روزانه بیشتر شود
        $totalProposed = bcadd($usedToday, $amount, 8);

        if (bccomp($totalProposed, $dailyLimit, 8) > 0) {
            $remaining = bcsub($dailyLimit, $usedToday, 8);
            if (bccomp($remaining, '0', 8) < 0) {
                $remaining = '0';
            }
            throw new BusinessException("مبلغ برداشت از سقف روزانه شما فراتر رفته است. حداکثر مبلغ قابل برداشت امروز: {$remaining} {$currency}");
        }

        $usedWeek = str_value($limits['used_week'] ?? '0');
        $weeklyLimit = str_value($limits['weekly_limit'] ?? '0');
        if ($weeklyLimit !== '0') {
            $weeklyTotalProposed = bcadd($usedWeek, $amount, 8);
            if (bccomp($weeklyTotalProposed, $weeklyLimit, 8) > 0) {
                $remainingWeekly = bcsub($weeklyLimit, $usedWeek, 8);
                if (bccomp($remainingWeekly, '0', 8) < 0) {
                    $remainingWeekly = '0';
                }
                throw new BusinessException("مبلغ برداشت از سقف هفتگی شما فراتر رفته است. حداکثر مبلغ قابل برداشت این هفته: {$remainingWeekly} {$currency}");
            }
        }

        $usedMonth = str_value($limits['used_month'] ?? '0');
        $monthlyLimit = str_value($limits['monthly_limit'] ?? '0');
        if ($monthlyLimit !== '0') {
            $monthlyTotalProposed = bcadd($usedMonth, $amount, 8);
            if (bccomp($monthlyTotalProposed, $monthlyLimit, 8) > 0) {
                $remainingMonthly = bcsub($monthlyLimit, $usedMonth, 8);
                if (bccomp($remainingMonthly, '0', 8) < 0) {
                    $remainingMonthly = '0';
                }
                throw new BusinessException("مبلغ برداشت از سقف ماهانه شما فراتر رفته است. حداکثر مبلغ قابل برداشت این ماه: {$remainingMonthly} {$currency}");
            }
        }
    }

    /**
     * FIX F-A6a-02: اجرای مجددِ قواعد حساس-به-همزمانی بعد از به‌دست‌گرفتن قفل
     * ردیف کیف پول (درون wallet_hold ساگا، همان تراکنش).
     *
     * چرا دوباره؟ گاردهای یک-pending/روزی-یک/سقف روی ردیفی که هنوز وجود ندارد
     * فقط gap-lock می‌گیرند (gap locks بین‌خودشان سازگارند)؛ پس دو درخواست هم‌زمان
     * هر دو از گارد رد می‌شدند و هر دو pending+hold می‌ساختند. قفل ردیف کیف پول
     * در wallet_hold نقطهٔ سریال‌سازی است: بازنده تا کامیتِ برنده منتظر می‌ماند و
     * سپس با خوانِ قفلی (که همیشه آخرین دادهٔ کامیت‌شده را می‌بیند، برخلاف خوان
     * snapshot تحت REPEATABLE READ) قواعد را دوباره می‌بیند و رد می‌شود.
     *
     * عمداً KYC/fraud/card دوباره اجرا نمی‌شود (فقط قواعد رِیس‌پذیر)؛ سِمانتیک همهٔ
     * قواعد عیناً همان guardCanCreateWithdrawal است (همین پیام‌ها).
     */
    private function reassertWithdrawalRulesAfterWalletLock(int $userId, string $currency, string $amount, ?string $preHoldLastWithdrawalAt = null): void
    {
        // ۱) یک درخواست در انتظار — خوان قفلی؛ ردیف pending رقیبِ تازه‌کامیت‌شده دیده می‌شود
        if ($this->queryService->hasPendingWithdrawal($userId, true)) {
            throw new BusinessException('شما یک درخواست برداشت در انتظار دارید');
        }

        // ۲) قاعدهٔ «روزی یک برداشت» — خوان قفلیِ ردیف کیف پول (الان نزد ماست)
        // 🛡️ FIX-P3-E2E-02 (Phase-3 RuntimeHttpBehaviorTest): گام wallet_hold مهرِ
        // last_withdrawal_at=NOW() را در همین تراکنش می‌زند؛ پس خوانِ canWithdrawTodayForUpdate
        // در این نقطه مهرِ خودِ همین درخواست را می‌بیند و «هر» درخواست برداشت وب با 422
        // («امروز یکبار برداشت کرده‌اید») رد می‌شد — باگِ فقط-واقعی که سوئیت پیش‌فرض
        // (با ماک WalletService) آن را نمی‌دید. اکنون قاعده روی مقدارِ پیش از hold
        // (که در wallet_hold در ctx ثبت شده) اعمال می‌شود؛ حفاظت همزمانی F-A6a-02
        // سالم می‌ماند: درخواستِ همزمانِ رقیب که بعد از کامیتِ برنده به قفل می‌رسد،
        // مقدارِ پیش از hold خودش را برابرِ مهرِ امروزِ برنده می‌خواند و رد می‌شود.
        $preHold = $preHoldLastWithdrawalAt;
        if ($preHold !== null && $preHold !== '' && \strtotime($preHold) >= \strtotime('today')) {
            throw new BusinessException('شما امروز یکبار برداشت کرده‌اید؛ فردا می‌توانید دوباره درخواست دهید');
        }

        // ۳) سقف روزانه/هفتگی/ماهانه — همان منطق و پیام‌های گارد اصلی
        $this->assertWithinWithdrawalLimits($userId, $currency, $amount);
    }

    /** @return array<string, mixed> */
    public function cancelPendingWithdrawal(int $userId, int $withdrawalId): array
    {
        // FIX-R18C (بازگردانی FIX-S18-14 → FIX-S18-6D): مبلغِ ردیفِ برداشت برای
        // پیام اعلانِ لغو — قبل از خروج از تراکنش، صید می‌شود.
        $cancelledAmount = null;
        $result = $this->db->transactional(function () use ($userId, $withdrawalId, &$cancelledAmount) {
            $withdrawal = $this->model->lockForUpdate($withdrawalId);

            if (!$withdrawal || (int)$withdrawal->user_id !== $userId) {
                return ['success' => false, 'message' => 'درخواست برداشت یافت نشد'];
            }

            if ((string)$withdrawal->status !== 'pending') {
                return ['success' => false, 'message' => 'فقط برداشت‌های در انتظار قابل لغو هستند'];
            }

            $ok = $this->wallet->cancelWithdrawal(
                $userId,
                (string)$withdrawal->amount,
                (string)$withdrawal->currency,
                (string)$withdrawal->transaction_id
            );

            if (!$ok) {
                throw new BusinessException('خطا در بازگشت وجه برداشت');
            }

            $updated = $this->model->updateStatus($withdrawalId, 'cancelled', null, null);
            if (!$updated) {
                throw new BusinessException('خطا در لغو درخواست برداشت');
            }

            $cancelledAmount = (string)$withdrawal->amount;

            return [
                'success' => true,
                'message' => 'درخواست برداشت لغو و موجودی بازگردانده شد',
                'withdrawal_id' => $withdrawalId,
            ];
        });
        if (!is_array($result)) {
            throw new \UnexpectedValueException('Withdrawal cancellation returned an invalid result.');
        }

        // FIX-R18C (FIX-S18-14 → FIX-S18-6D بازگردانی‌شده): اعلان in-app لغو برداشت از
        // درِ واحد notification.requested (outbox) — غیرمسدودکننده: شکستِ اعلان هرگز
        // نتیجهٔ لغو را fail نمی‌کند (پس از commit تراکنشِ لغو).
        if (!empty($result['success']) && $cancelledAmount !== null && $this->outbox) {
            $recorded = false;
            $recordError = null;
            try {
                // FIX-S34-B14-F13 (گزارش بخش ۱۴): نتیجهٔ record بررسی می‌شود — قبلاً
                // false بی‌صدا نادیده گرفته می‌شد و شکست ثبتِ intent اعلان (پس از
                // commit مالی) هیچ ردی قابل‌هشدار باقی نمی‌گذاشت. لغو همچنان non-blocking
                // است (FIX-R18C: شکست اعلان هرگز نتیجهٔ لغو را fail نمی‌کند) اما اکنون
                // شکست از طریق Sentry مشاهده‌پذیر می‌شود تا جهتِ پیگیری/بازیابی دستی حفظ شود.
                $recorded = $this->outbox->record(
                    'withdrawal',
                    (string)$withdrawalId,
                    'notification.requested',
                    [
                        'user_id' => $userId,
                        'withdrawal_id' => $withdrawalId,
                        'type' => 'withdrawal.cancelled',
                        'title' => 'درخواست برداشت لغو شد',
                        'message' => 'درخواست برداشت #' . $withdrawalId
                            . ' به مبلغ ' . $cancelledAmount
                            . ' لغو شد و موجودی به کیف پول شما بازگشت.',
                    ]
                );
            } catch (\Throwable $notificationError) {
                $recordError = $notificationError;
            }
            if ($recorded !== true) {
                \App\Services\Sentry\SentryExceptionHandler::captureMessage(
                    'withdrawal.cancel.notification_intent_failed',
                    'warning',
                    $userId,
                    [
                        'withdrawal_id' => $withdrawalId,
                        'recorded' => $recorded,
                        'error' => $recordError?->getMessage(),
                    ]
                );
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function requestFromUser(int $userId, array $payload): array
    {
        $explicitKey = $payload['idempotency_key'] ?? null;
        if (empty($explicitKey)) {
            // X156 (ادامهٔ X155): برداشت «دستور تکرارپذیر» است — دو برداشت هم‌مبلغ به همان
            // کارت در دو روز مختلف کاملاً مشروع‌اند. کلید fallback نباید از payload قطعی
            // ساخته شود (پنجرهٔ بازپخش = CLEANUP_DAYS روز؛ پاسخ قدیمی با withdrawal_id قدیمی
            // به‌عنوان موفقیت بازپخش می‌شد و برداشت جدید هرگز ثبت نمی‌شد). اکنون کلید
            // بی‌کلیدِ کلاینت در هر تلاش یکتاست؛ گارد hasPendingWithdrawal (داخل تراکنش)
            // همچنان از درخواست هم‌زمانِ تکراری جلوگیری می‌کند و کلاینت‌هایی که همان کلید
            // را در retry می‌فرستند همان رفتار idempotent قبلی را دارند.
            $explicitKey = 'user_withdrawal_' . $userId . '_' . uniqid('', true);
        }
        // همگام‌سازی ctx ساگا با کلید نهایی: گام wallet_hold کلید خودش را از
        // ctx['idempotency_key'] می‌سازد؛ اگر payload خالی بود، باید کلید یکتای
        // همین تلاش را ببرد وگرنه hash(json_encode(ctx)) به‌عنوان fallback استفاده می‌شد.
        $payload['idempotency_key'] = str_value($explicitKey);

        // FIX-R19-A3-9: نرمال‌سازی ارز قبل از ساخت ctx ساگا — مقادیر خارج از whitelist
        // ['irt','usdt'] به irt فال‌بک می‌شوند تا wallet_hold/create_db_record هم همان
        // ارزی را ببینند که گارد اعتبارسنجی کرده؛ مقادیر مجاز (هر حالتی از حروف) دست‌نخورده می‌مانند.
        $guardCurrency = strtolower(str_value($payload['currency'] ?? 'irt'));
        if (!in_array($guardCurrency, ['irt', 'usdt'], true)) {
            \App\Services\Sentry\SentryExceptionHandler::captureMessage('withdrawal.unknown_currency_fallback_irt', 'warning', $userId, [
                'currency' => str_value($payload['currency'] ?? ''),
            ]);
            $payload['currency'] = 'irt';
        }

        // Idempotency compares the immutable business command only. Request IDs,
        // IP, user-agent and device fingerprints are audit context and may vary
        // across legitimate retries; including them caused false collisions for
        // an otherwise identical withdrawal command.
        $idempotencyPayload = array_intersect_key($payload, array_flip([
            'amount', 'currency', 'bank_card_id', 'crypto_wallet',
            'crypto_network', 'user_description', 'idempotency_key',
        ]));

        return $this->idempotencyService->execute('user_withdrawal', $userId, $idempotencyPayload, function() use ($userId, $payload) {
            $orchestrator = $this->sagaOrchestrator;

            // Golden Law: کل درخواست برداشت باید در یک transaction boundary باشد
            // guard هم داخل transactional منتقل شد تا FOR UPDATE در hasPendingWithdrawal معتبر باشد
            $result = $this->db->transactional(function() use ($orchestrator, $userId, $payload) {
                // اجرای لایه‌ی guard داخل تراکنش (KYC/fraud/pending/limit)
                $this->guardCanCreateWithdrawal($userId, $payload);
                return $orchestrator
                    ->setSaga('user_withdrawal_request', array_merge($payload, ['user_id' => $userId]))
                ->addStep(
                    'wallet_hold',
                    function($ctx) {
                        // FIX-P3-E2E-02: مقدار last_withdrawal_at «پیش از» hold ثبت می‌شود
                        // تا گام guard_after_wallet_lock قاعدهٔ «روزی یک» را روی همان
                        // مقدار ببیند، نه روی مهرِ خودِ همین درخواست.
                        $walletModel = new \App\Models\Wallet($this->db);
                        $preHold = $walletModel->findByUserIdForUpdate(int_value($ctx['user_id']))?->last_withdrawal_at;
                        $ctx['pre_hold_last_withdrawal_at'] = $preHold !== null ? (string)$preHold : null;
                        $res = $this->wallet->withdraw(int_value($ctx['user_id']), str_value($ctx['amount']), str_value($ctx['currency']), [
                            'type' => 'withdrawal_request',
                            'idempotency_key' => 'withdrawal_hold_' . str_value($ctx['idempotency_key'] ?? hash('sha256', str_value(json_encode($ctx)))),
                            // FIX-M12-16 (گزارش ماژول ۱۲): گارد اتمیک «روزی یک برداشت» اکنون
                            // داخل primitive و زیر قفل کیف پول هم (opt-in) اجرا می‌شود —
                            // دفاع-در-عمق در کنار گارد pre-hold موجود همین command؛ دو
                            // درخواست هم‌زمان دیگر نمی‌توانند هر دو pending شوند.
                            'enforce_daily_withdraw_guard' => true,
                        ]);
                        if (empty($res['success'])) throw new BusinessException(is_string($res['message'] ?? null) ? $res['message'] : 'برداشت وجه ناموفق بود');
                        return array_merge($ctx, ['tx_id' => $res['transaction_id']]);
                    },
                    function($err, $res) {
                        if (isset($res['tx_id'])) {
                            $this->wallet->cancelWithdrawal(int_value($res['user_id']), str_value($res['amount']), str_value($res['currency']), str_value($res['tx_id']));
                        }
                    }
                )
                ->addStep(
                    // FIX F-A6a-02: بازبینی قواعد یک-pending/روزی-یک/سقف بعد از قفل ردیف
                    // کیف پول (نقطهٔ سریال‌سازی). بدون این، دو درخواست هم‌زمان که هر دو
                    // از گاردِ قبل-از-قفل رد شده‌اند، هر دو pending+hold می‌سازند.
                    // شکست این گام کل تراکنش را rollback می‌کند (hold آزاد می‌شود).
                    'guard_after_wallet_lock',
                    function($ctx) {
                        $this->reassertWithdrawalRulesAfterWalletLock(
                            int_value($ctx['user_id']),
                            strtolower(str_value($ctx['currency'] ?? 'irt')) === 'usdt' ? 'usdt' : 'irt',
                            str_value($ctx['amount']),
                            $ctx['pre_hold_last_withdrawal_at'] ?? null
                        );
                        return $ctx;
                    }
                )
                ->addStep(
                    'create_db_record',
                    function($ctx) {
                        // 🛡️ FIX #2 (P1): مقصد برداشت (آدرس والت/کارت + شبکه + روش)
                        // همراه رکورد ذخیره می‌شود تا ادمین بداند پول باید به کجا برود.
                        $isCrypto = strtolower(str_value($ctx['currency'] ?? 'irt')) === 'usdt';
                        // FIX-X182 (راند ۴۷): مُهر وعدهٔ SLA در همین لحظه — مقدار تنظیم
                        // پنل ادمین فقط برای «این» درخواست منجمد می‌شود (صداقت تنظیمی:
                        // تغییر بعدیِ تنظیم، وعدهٔ درخواست‌های قبلی را عوض نمی‌کند).
                        $slaMinutes = max(1, int_value(setting('withdrawal_sla_minutes', 120)));
                        $w = $this->model->createWithdrawal([
                            'user_id' => $ctx['user_id'],
                            'amount' => $ctx['amount'],
                            'currency' => $ctx['currency'],
                            'wallet_address' => $isCrypto ? str_value($ctx['crypto_wallet'] ?? '') : null,
                            'crypto_network' => $isCrypto ? strtoupper(str_value($ctx['crypto_network'] ?? '')) : null,
                            'method' => $isCrypto ? 'crypto' : 'bank_card',
                            'card_id' => $ctx['bank_card_id'] ?? null,
                            'transaction_id' => $ctx['tx_id'],
                            'status' => 'pending',
                            // FIX-S34-B14-F12 (گزارش بخش ۱۴): توضیح اختیاری کاربر اکنون
                            // در رکورد عملیاتی برداشت ذخیره می‌شود (ستون جدیدِ
                            // withdrawals.user_description) و در review ادمین نمایش می‌یابد.
                            'user_description' => (function () use ($ctx): ?string {
                                $d = trim(str_value($ctx['user_description'] ?? ''));
                                return $d === '' ? null : mb_substr($d, 0, 500);
                            })(),
                            'sla_promised_minutes' => $slaMinutes,
                            'sla_promised_at' => \date('Y-m-d H:i:s'),
                        ]);
                        
                        if (!$w || !isset($w->id)) {
                            // FIX-S34-B14-F14: خطای فنیِ مدل — با کلاس TechnicalException
                            // تا پیام آن هرگز مستقیم به کاربر وب نرسد.
                            throw new \App\Exceptions\TechnicalException('Withdrawal creation did not return a valid model.');
                        }

                        if ($this->outbox) {
                            // 🛡️ FIX-CH17: قرارداد OutboxServiceInterface — false =
                            // ثبت outbox ناموفق و caller موظف به rollback تراکنش business.
                            // قبلاً false بی‌صدا عبور می‌کرد: hold + withdrawal ثبت و
                            // commit می‌شد ولی event withdraw برای ممیزی/اعلان/صف نبود.
                            $recorded = $this->outbox->record(
                                'withdrawal',
                                (string)$w->id,
                                \App\Events\WithdrawalCreatedEvent::class,
                                [
                                    'user_id' => $ctx['user_id'],
                                    'withdrawal_id' => $w->id,
                                    'amount' => $ctx['amount'],
                                    'currency' => $ctx['currency'],
                                    'status' => 'pending'
                                ]
                            );
                            if ($recorded !== true) {
                                // FIX-S34-B14-F14: شکست ثبت outbox خط فنی است (FIX-CH17:
                                // rollback کامل) — با TechnicalException طبقه‌بندی می‌شود تا
                                // پیامش فقط در لاگ برود، نه در پاسخ کاربر.
                                throw new \App\Exceptions\TechnicalException('ثبت withdrawal.created در outbox ناموفق بود (FIX-CH17) — کل تراکنش برداشت rollback می‌شود.');
                            }
                        }
                        return ['withdrawal_id' => $w->id];
                    }
                )
                ->execute();
            });
            if (!is_array($result)) {
                throw new \UnexpectedValueException('Withdrawal saga returned an invalid result.');
            }
            return [
                'success' => true,
                'message' => 'درخواست برداشت ثبت شد',
                'data' => [
                    'withdrawal_id' => $result['withdrawal_id'] ?? null,
                    'transaction_id' => $result['tx_id'] ?? null,
                    'status' => 'pending',
                ],
                'withdrawal_id' => $result['withdrawal_id'] ?? null,
                'transaction_id' => $result['tx_id'] ?? null,
            ];
        }, str_value($explicitKey));
    }
}
