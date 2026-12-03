<?php

declare(strict_types=1);

namespace App\Services\Shared;

use Core\Database;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\AuditTrail;
use App\Services\Settings\AppSettings;
use App\Services\Settings\SettingsCatalog;
use Core\TransactionWrapper;

use App\Contracts\LoggerInterface;
use App\Contracts\WalletServiceInterface;
use App\Contracts\NotificationServiceInterface;
use Core\EventDispatcher;

/**
 * ReferralService — سرویس اشتراکی سیستم رفرال
 *
 * جایگزین App\Services\ReferralService و App\Services\ReferralCommissionService می‌شود.
 */
class ReferralService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?object
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) return $data;
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }

    /** @return list<\stdClass> */
    private function toObjectArray(mixed $rows): array
    {
        if (!is_array($rows)) throw new \UnexpectedValueException('Referral database result must be an array.');
        $result = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass) $result[] = $row;
            elseif (is_array($row)) $result[] = (object)$row;
            else throw new \UnexpectedValueException('Referral database row is invalid.');
        }
        return $result;
    }



    private ?\App\Contracts\OutboxServiceInterface $outboxService = null;

    /** FIX-R14: سرویس اعلان (اختیاری) — برای اعلان تبدیل به معرف (آیتم ۴ دور ۱۴) */
    private ?\App\Contracts\NotificationServiceInterface $notificationService = null;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private WalletServiceInterface $walletService;
    private ReferralCommission $commissionModel;
    private User $userModel;
    private AppSettings $appSettings;
    private TransactionWrapper $transactionWrapper;

    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        WalletServiceInterface $walletService,
        ReferralCommission $commissionModel,
        User $userModel,
        AppSettings $appSettings,
        TransactionWrapper $transactionWrapper,
        ?\App\Contracts\OutboxServiceInterface $outboxService = null,
        ?\App\Contracts\NotificationServiceInterface $notificationService = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->walletService = $walletService;
        $this->commissionModel = $commissionModel;
        $this->userModel = $userModel;
        $this->appSettings = $appSettings;
        $this->transactionWrapper = $transactionWrapper;
        $this->outboxService = $outboxService;
        $this->notificationService = $notificationService;
    }


    // ═══════════════════════════════════════════════════════════════════════
    // Analytics
    // ═══════════════════════════════════════════════════════════════════════

    /** @return array<string, mixed> */
    public function getReferralTrend(int $userId, int $days = 30): array
    {
        $sql = "SELECT DATE(created_at) as date, COUNT(*) as count, SUM(commission_amount) as total_commission
                FROM referral_commissions
                WHERE referrer_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                GROUP BY DATE(created_at) ORDER by date ASC";
        $results = $this->toObjectArray($this->db->fetchAll($sql, [$userId, $days]));
        return ['data' => $results, 'period_days' => $days];
    }

    /** @return array<string, mixed> */
    public function getCommissionTrend(int $userId, int $days = 30): array
    {
        $sql = "SELECT DATE(created_at) as date, SUM(commission_amount) as commission_amount,
                       COUNT(*) as commission_count
                FROM referral_commissions
                WHERE referrer_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                GROUP BY DATE(created_at) ORDER BY date ASC";
        $results = $this->toObjectArray($this->db->fetchAll($sql, [$userId, $days]));
        return ['data' => $results, 'period_days' => $days];
    }

    /** @return array<string, mixed> */
    public function getConversionRate(int $userId, int $days = 30): array
    {
        $sql = "SELECT COUNT(DISTINCT r.referred_user_id) as converted,
                       COUNT(DISTINCT rc.click_user_id) as clicked,
                       ROUND(100.0 * COUNT(DISTINCT r.referred_user_id) / NULLIF(COUNT(DISTINCT rc.click_user_id), 0), 2) as conversion_rate
                FROM referral_clicks rc
                LEFT JOIN referral_commissions r ON r.referrer_id = rc.referrer_id AND r.referred_user_id = rc.click_user_id
                WHERE rc.referrer_id = ? AND rc.referred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)";
        $result = $this->toObject($this->db->fetch($sql, [$userId, $days]));
        return [
            'converted' => $result->converted ?? 0,
            'clicked' => $result->clicked ?? 0,
            'rate' => $result->conversion_rate ?? 0,
        ];
    }

    public function getIndirectEarnings(int $userId, string $currency = 'irt'): float
    {
        $sql = "SELECT SUM(commission_amount) as total FROM referral_commissions rc
                WHERE rc.referrer_id IN (
                   SELECT referred_user_id FROM referral_commissions WHERE referrer_id = ?
                ) AND rc.currency = ?";
        $res = $this->toObject($this->db->fetch($sql, [$userId, $currency]));
        return floatval($res->total ?? 0);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Commission Processing
    // ═══════════════════════════════════════════════════════════════════════

    /** @param array<string, mixed> $context
     *  @return array<string, mixed> */
    /**
     * اعطای بونوسِ ثابت ثبت‌نام به معرف (referrer).
     * از کلید پنل ادمین `referral_signup_bonus` (و `referral_signup_bonus_usdt`) می‌خواند.
     * بونوس ثابتِ کامل است (نه درصدی) و idempotent.
     * @return array<string, mixed>
     */
    public function awardSignupBonus(int $referredUserId, string $currency = 'irt'): array
    {
        // R8 راند ۸۸ — kill-switch: no-op خالص (بدون ردیف، بدون شمارنده، بدون میلستون)
        if ($this->referralCommissionsDisabled()) {
            $this->logger->info('referral.commission.switch_off', ['flow' => 'signup_bonus', 'user_id' => $referredUserId]);
            return ['success' => false, 'message' => 'سیستم کمیسیون معرفی غیرفعال است.', 'awarded' => false];
        }
        $referredUser = $this->userModel->findById($referredUserId);
        if (!$referredUser || empty($referredUser->referred_by)) {
            return ['success' => false, 'message' => 'کاربر معرفی‌شده‌ای ندارد.', 'awarded' => false];
        }
        $referrerId = (int)$referredUser->referred_by;

        // FIX-R14 (گارد رگرسیون آیتم ۳ دور ۱۴): معرف هرگز نباید خودش معرفی‌شدهٔ
        // خودش باشد — اگر referred_by به id خود کاربر اشاره کند، هیچ کمیسیونی
        // پرداخت نمی‌شود (دفاع در عمق؛ مسیرهای ثبت معرف هم قبلاً چک دارند).
        if ($referrerId === (int)$referredUser->id || $referrerId <= 0) {
            $this->logger->warning('referral.self_referral_bonus_blocked', ['user_id' => $referredUserId]);
            return ['success' => false, 'message' => 'معرف نامعتبر است.', 'awarded' => false];
        }

        $amountRaw = $this->appSettings->get(
            $currency === 'usdt' ? 'referral_signup_bonus_usdt' : 'referral_signup_bonus',
            '1000'
        );
        $amount = (string)(is_scalar($amountRaw) ? $amountRaw : '1000');
        if (bccomp($amount, '0', 2) <= 0) {
            return ['success' => false, 'message' => 'بونوس ثبت‌نام پیکربندی نشده است.', 'awarded' => false];
        }

        $idempotencyKey = "referral_signup_{$referrerId}_{$referredUserId}";
        // FIX-X334 راند ۸۴: جست‌وجوی کلید idempotency اکنون scope-دار به معرف است (fail-closed)
        $existing = $this->commissionModel->findByIdempotencyKey($idempotencyKey, $referrerId);
        if ($existing) {
            return ['success' => true, 'awarded' => true, 'duplicate' => true, 'commission' => (string)$existing->commission_amount];
        }

        try {
            $result = $this->transactionWrapper->runWithRetry(function () use ($referrerId, $referredUserId, $amount, $currency, $idempotencyKey) {
                // FIX F-A13-02: گارد وضعیت معرف زیر قفل ردیف (mirror FIX-R18N در
                // creditPendingReferralRewardOnFirstTask): معرفِ بن/تعلیق/حذف‌شده
                // پاداش ثبت‌نام نمی‌گیرد — کد معرفِ حساب حذف‌شده زنده می‌ماند و
                // بدون این گارد پاداش به کیف یتیم (بی‌صاحب) واریز می‌شد. خوان
                // قفلی هم‌زمان با banِ هم‌زمانِ ادمین race نمی‌کند.
                $referrerRow = $this->db->fetch(
                    "SELECT id, status, deleted_at FROM users WHERE id = ? FOR UPDATE",
                    [$referrerId]
                );
                $referrerStatus = is_object($referrerRow) ? strtolower(trim((string)($referrerRow->status ?? ''))) : '';
                if (!$referrerRow
                    || in_array($referrerStatus, ['banned', 'suspended', 'deleted'], true)
                    || !empty($referrerRow->deleted_at)) {
                    $this->logger->warning('referral.signup_bonus.referrer_blocked', [
                        'user_id'        => $referredUserId,
                        'referrer_id'    => $referrerId,
                        'referrer_status' => $referrerStatus !== '' ? $referrerStatus : 'missing',
                    ]);
                    return ['success' => false, 'message' => 'معرف نامعتبر است.'];
                }
                $this->commissionModel->createCommission([
                    'referrer_id' => $referrerId,
                    'referred_user_id' => $referredUserId,
                    'amount' => $amount,
                    'commission_amount' => $amount,
                    'currency' => $currency,
                    'status' => 'paid',
                    'source_type' => 'signup',
                    'idempotency_key' => $idempotencyKey,
                    'context' => json_encode(['bonus_type' => 'fixed', 'reason' => 'signup_referral'], JSON_UNESCAPED_UNICODE),
                ]);
                $this->walletService->depositInTransaction($referrerId, $amount, $currency, [
                    'type' => 'referral_signup_bonus',
                    'description' => 'بونوس معرفی ثبت‌نام',
                    'idempotency_key' => $idempotencyKey,
                ]);
                return ['success' => true, 'commission' => $amount];
            });
            if ($result['success']) {
                $this->maybeAwardMilestones($referrerId);
            }
            return array_merge($result, ['awarded' => $result['success']]);
        } catch (\Exception $e) {
            $this->logger->error('referral_signup_bonus_error', ['error' => $e->getMessage(), 'user_id' => $referredUserId]);
            return ['success' => false, 'message' => $e->getMessage(), 'awarded' => false];
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // FIX-R14 — مسیر تأیید ایمیل معرفی‌شده (آیتم‌های ۲/۴/۵ دور ۱۴)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * FIX-R14 — قلابِ تأیید ایمیل معرفی‌شده (از UserService::verifyEmail فراخوانی
     * می‌شود، فقط روی گذارِ unverified → verified؛ آیتم ۲ دور ۱۴).
     *
     * تا پیش از این، پاداش معرف در ProcessRegistrationJob «لحظهٔ ثبت‌نام» پرداخت
     * می‌شد؛ یعنی پیش از آن‌که معرفی‌شده ایمیلش را تأیید کند (تنها سد، گیت R90
     * بود). حالا:
     *  ① پاداش ثبت‌نام معرف فقط پس از تأیید ایمیل پرداخت می‌شود (idempotent با
     *     کلید موجود referral_signup_{referrer}_{user} — اگر قبلاً پرداخت شده،
     *     duplicate=true و هیچ ردیف تازه‌ای ساخته نمی‌شود)؛
     *  ② اعلان تبدیل به معرف ارسال می‌شود (غیرمسدودکننده — try/catch)؛
     *  ③ بونوس شروع به معرفی‌شده پرداخت می‌شود (gated با referral_start_bonus،
     *     idempotent با کلید تراکنش کیف پول).
     *
     * هر خطای این متد هرگز نباید مسیر تأیید ایمیل را بشکند (fail-open به لاگ).
     */
    public function onReferredUserVerified(int $referredUserId): void
    {
        try {
            $referredUser = $this->userModel->findById($referredUserId);
            if (!$referredUser) {
                return;
            }

            $referrerId = (int)($referredUser->referred_by ?? 0);
            // FIX-R14: بدون معرف، یا self-referral → هیچ جریان پاداشی اجرا نمی‌شود
            if ($referrerId <= 0 || $referrerId === (int)$referredUser->id) {
                return;
            }

            // گیت صریح آیتم ۲: پاداش/اعلان فقط وقتی email_verified_at ثبت شده است
            if (empty($referredUser->email_verified_at)) {
                $this->logger->info('referral.reward_blocked_email_unverified', ['user_id' => $referredUserId]);
                return;
            }

            // ① پاداش ثبت‌نام معرف — idempotent؛ duplicate = قبلاً پرداخت شده
            // FIX-R7: ارز پاداش = ارز فعال پروژه (currency_mode) — سوییچ به تتر
            // پاداش‌ها را هم بدون تغییر کد به کیف تتر می‌برد. کلید idempotency
            // currency-blind است ⇒ تغییر حالت هرگز پاداش دوباره نمی‌پردازد.
            $bonus = $this->awardSignupBonus($referredUserId, $this->resolveActiveCurrency());
            $alreadyCredited = (bool)($bonus['duplicate'] ?? false);

            // ② اعلان تبدیل به معرف (غیرمسدودکننده) — فقط روی اولین پردازش تبدیل
            if (!$alreadyCredited) {
                $this->notifyReferrerOfConversion($referrerId, $referredUser, $bonus);
            }

            // ③ بونوس شروع معرفی‌شده (پیش‌فرض خاموش؛ gated با تنظیمات)
            $this->awardStartBonus($referredUserId);
        } catch (\Throwable $e) {
            $this->logger->error('referral.verification_hook_failed', [
                'user_id' => $referredUserId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * FIX-R14 (آیتم ۴ دور ۱۴) — اعلان تبدیل به معرف.
     * وقتی معرفی‌شده ایمیلش را تأیید می‌کند، معرف از طریق سرویس اعلان (in-app)
     * مطلع می‌شود. خطای اعلان هرگز جریان اصلی را نمی‌شکند (try/catch + لاگ).
     * @param array<string, mixed> $bonusResult
     */
    private function notifyReferrerOfConversion(int $referrerId, object $referredUser, array $bonusResult): void
    {
        if ($this->notificationService === null) {
            return;
        }
        $referredUserData = get_object_vars($referredUser);
        $referredUserId = int_value($referredUserData['id'] ?? 0);
        try {
            $name = trim(str_value($referredUserData['full_name'] ?? ''));
            if ($name === '') {
                $name = str_value($referredUserData['username'] ?? 'کاربر جدید', 'کاربر جدید');
            }
            $bonusNote = (!empty($bonusResult['awarded']) && !empty($bonusResult['success']))
                ? ' بونوس معرفی ثبت‌نام به کیف پول شما واریز شد.'
                : '';
            $this->notificationService->send(
                $referrerId,
                \App\Models\Notification::TYPE_REFERRAL,
                '🎉 زیرمجموعهٔ جدید تأیید شد',
                "«{$name}» ایمیل خود را تأیید کرد و رسماً به زیرمجموعه‌های شما پیوست.{$bonusNote}",
                [
                    'referred_user_id' => $referredUserId,
                    'referrer_id'      => $referrerId,
                ],
                url('/referral'),
                'مشاهدهٔ هاب زیرمجموعه‌گیری'
            );
        } catch (\Throwable $e) {
            $this->logger->warning('referral.conversion_notification_failed', [
                'referrer_id' => $referrerId,
                'referred_user_id' => $referredUserId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * FIX-R14 (آیتم ۵ دور ۱۴) — بونوس شروع برای معرفی‌شده.
     * مبلغ از تنظیمات «referral_start_bonus» (کاتالوگ referral) خوانده می‌شود؛
     * پیش‌فرض «0» = عملاً خاموش (هیچ تراکنشی ساخته نمی‌شود) مگر ادمین مبلغ > 0
     * تنظیم کند. idempotent: کلید یکتای «referral_start_bonus_{user_id}» به لایهٔ
     * کیف پول پاس می‌شود که خودش pre-check بر اساس هم‌ن کلید تراکنش دارد
     * (WalletMutationService::processDeposit — findByIdempotencyKey + ایندکس
     * UNIQUE روی transactions.idempotency_key) ⇒ هرگز دوبار شارژ نمی‌شود.
     * @return array<string, mixed>
     */
    public function awardStartBonus(int $referredUserId): array
    {
        // kill-switch هم‌سمان بونوس ثبت‌نام
        if ($this->referralCommissionsDisabled()) {
            return ['success' => false, 'awarded' => false, 'message' => 'سیستم کمیسیون معرفی غیرفعال است.'];
        }
        $amountRaw = $this->appSettings->get('referral_start_bonus', '0');
        // FIX-R7: در حالت تتر، کلید USDT-مقیاس (referral_start_bonus_usdt) مقدم
        // است؛ غایب بودن آن یعنی بونوس خاموش برای تتر (fail-safe).
        $activeCurrency = $this->resolveActiveCurrency();
        if ($activeCurrency === 'usdt') {
            $usdtRaw = $this->appSettings->get('referral_start_bonus_usdt', null);
            $amountRaw = $usdtRaw !== null ? $usdtRaw : '0';
        }
        $amount = (string)(is_scalar($amountRaw) ? $amountRaw : '0');
        if (bccomp($amount, '0', 2) <= 0) {
            return ['success' => false, 'awarded' => false, 'message' => 'بونوس شروع پیکربندی نشده است.'];
        }

        // ── FIX-R16A (Task 16-A) — سقف روزانهٔ بونوس شروع ─────────────────────
        // ── F-19-01 (گزارش بخش ۱۹) — probe اتمیک + fail-closed ────────────────
        //
        // پیش از اعتبار: مجموع تراکنش‌های کیف پول با type='referral_start_bonus'
        // (همان مارکر idempotency شروع‌بونوس؛ کلید یکتای wallet هم پیشوند
        // referral_start_bonus_{user_id} دارد) برای «امروز» شمرده می‌شود.
        // «امروز» با تایم‌زون سایت محاسبه می‌شود — bootstrap/app.php:95
        // date_default_timezone_set(config('app.timezone')) می‌کند (پیش‌فرض
        // Asia/Tehran)، پس date('Y-m-d 00:00:00') همان مرز روزِ پنل/آمار است.
        // عبور از سقف ⇒ skip با لاگ؛ غیرمسدودکننده (هیچ استثنایی به مسیر
        // تأیید ایمیل نشت نمی‌کند) و هیچ ردیفی ساخته نمی‌شود.
        // referral_start_bonus_daily_cap = 0 یعنی بی‌سقف.
        //
        // ─── چرا probe داخل runWithRetry است؟ (رفع F-19-01) ───────────────────
        // نسخهٔ قبلی مجموعِ روز را با یک SELECT معمولی «بیرون از تراکنش واریز»
        // می‌خواند و در خطای probe هم fail-open بود: دو درخواست هم‌زمان هر دو
        // مقدار کهنه را می‌دیدند، هر دو از سقف می‌گذشتند و جمعِ واریز از سقف
        // عبور می‌کرد. اکنون:
        //   ۱) probe با «SELECT … FOR UPDATE» (locking read) در همان تراکنشی
        //      اجرا می‌شود که واریز را ثبت می‌کند — under InnoDB REPEATABLE
        //      READ (پیش‌فرض MariaDB)، رنجِ ایندکس idx_tx_type روی
        //      type='referral_start_bonus' با next-key lock قفل می‌شود؛ probe
        //      دوم تا commit اولی block است و پس از آن «آخرین نسخهٔ committed»
        //      (شامل ردیفِ درج‌شدهٔ اولی) را می‌بیند ⇒ پنجرهٔ probe-then-insert
        //      بسته است و سقف بین چند user هم‌زمان تضمین اتمیک دارد.
        //   ۲) اجرا در همان تراکنش واریز یعنی همان اتصالِ write — مشکل
        //      read/write-split (قفل روی اتصال دیگر) ساختاً منتفی است.
        //   ۳) خطای probe دیگر fail-open نیست: هر استثنا درون تراکنش، واریز را
        //      هم rollback می‌کند (کنترل مالی fail-closed). caller
        //      (onReferredUserVerified) از قبل try/catch دارد و success=false
        //      فقط یعنی «بونوس تعلق نگرفت» — ثبت‌نام/تأیید ایمیل نمی‌شکند.
        //   ۴) $dayStart داخل closure محاسبه می‌شود تا در retry ناشی از
        //      deadlock، مرز روز تازه سنجیده شود.
        // خروجی مارکر '__daily_cap_reached' از closure یعنی «هیچ نوشته‌ای
        // انجام نشد» (runWithRetry یک تراکنش خالی commit می‌کند) و مسیر
        // capped قبلی عیناً حفظ می‌شود.
        $capRaw = $this->appSettings->get('referral_start_bonus_daily_cap', '100000');
        $cap = (string)(is_scalar($capRaw) ? $capRaw : '100000');

        $idempotencyKey = "referral_start_bonus_{$referredUserId}";
        try {
            $result = $this->transactionWrapper->runWithRetry(function () use ($referredUserId, $amount, $idempotencyKey, $cap) {
                if (bccomp($cap, '0', 2) > 0) {
                    $dayStart = date('Y-m-d 00:00:00');
                    $usage = $this->toObject($this->db->fetch(
                        "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
                         FROM transactions
                         WHERE type = 'referral_start_bonus' AND created_at >= ?
                         FOR UPDATE",
                        [$dayStart]
                    ));
                    $todayTotal = (string)($usage->total ?? '0');
                    if (bccomp(bcadd($todayTotal, $amount, 8), $cap, 2) > 0) {
                        $this->logger->info('referral.start_bonus.daily_cap_reached', [
                            'user_id'           => $referredUserId,
                            'amount'            => $amount,
                            'cap'               => $cap,
                            'today_total'       => $todayTotal,
                            'today_count'       => (int)($usage->cnt ?? 0),
                            'day_start'         => $dayStart,
                        ]);
                        return [
                            '__daily_cap_reached' => true,
                            'today_total'         => $todayTotal,
                            'today_count'         => (int)($usage->cnt ?? 0),
                            'day_start'           => $dayStart,
                        ];
                    }
                }
                return $this->walletService->depositInTransaction($referredUserId, $amount, $this->resolveActiveCurrency(), [
                    'type'            => 'referral_start_bonus',
                    'description'     => 'بونوس شروع معرفی‌شده',
                    'idempotency_key' => $idempotencyKey,
                ]);
            });
            if (is_array($result) && !empty($result['__daily_cap_reached'])) {
                return [
                    'success' => false,
                    'awarded' => false,
                    'capped'  => true,
                    'message' => 'سقف روزانهٔ بونوس شروع پر است؛ پرداخت انجام نشد.',
                ];
            }
            $success = (bool)($result['success'] ?? false);
            if ($success) {
                $this->logger->info('referral.start_bonus_awarded', [
                    'user_id' => $referredUserId,
                    'amount'  => $amount,
                    'idempotent_replay' => (bool)($result['idempotent_replay'] ?? false),
                ]);
            }
            return ['success' => $success, 'awarded' => $success, 'amount' => $amount, 'result' => $result];
        } catch (\Throwable $e) {
            $this->logger->error('referral.start_bonus_failed', [
                'user_id' => $referredUserId,
                'error'   => $e->getMessage(),
            ]);
            return ['success' => false, 'awarded' => false, 'message' => $e->getMessage()];
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // FIX-R16A (Task 16-A) — پاداش معرف برای کاربرِ تأییدشده-در-ثبت‌نام (OAuth)
    //
    // ─── سیاست (Decision: project owner 2026-09-20) ────────────────────────
    // "OAuth-referred users: referrer reward deferred until referred user's
    //  first completed task (anti-fraud holding). Email-verified users:
    //  reward on verification."
    // یعنی:
    //  • کاربر عادی (ثبت‌نام → تأیید ایمیل): پاداش معرف همان‌جا روی گذارِ
    //    تأیید ایمیل پرداخت می‌شود (onReferredUserVerified → awardSignupBonus)
    //    — دست‌نخورده.
    //  • کاربرِ تأییدشده-در-لحظهٔ ثبت‌نام (مسیر OAuth/ادمین که از قلاب
    //    verifyEmail عبور می‌کند): پرداخت فوری حذف شد؛ به‌جایش یک ردیف
    //    کمیسیون «pending» (source_type='signup'، همان کلید idempotency
    //    referral_signup_{ref}_{user}) در referral_commissions ثبت می‌شود —
    //    کمتهاجم‌ترین ساختار موجود: ستون status ENUM('pending','paid',…)
    //    از مایگریشن 2026_06_10_0006 و از قبل در آمار معرف
    //    (getReferrerStats.pending_*) دیده می‌شود؛ بدون مایگریشن جدید.
    //  • اعتبارِ واقعی (paid + واریز کیف پول) وقتی رخ می‌دهد که کاربر اولین
    //    تسک واقعی‌اش را کامل کند — قلابِ creditPendingReferralRewardOnFirstTask
    //    در نقطهٔ increment شدن completed_count (ApproveSocialTaskExecutionJob)
    //    صدا زده می‌شود. idempotent: ردیف pending با همان کلید، درون تراکنش
    //    FOR UPDATE دوباره خوانده می‌شود؛ اگر 'paid' شده بود no-op؛ واریز کیف
    //    پول هم با کلید یکتای transactions.idempotency_key دوباره‌پذیر نیست.
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * FIX-R16A — ثبت پاداش معرفِ «معلق» برای کاربری که در لحظهٔ ثبت‌نام از قبل
     * تأییدشده است (مسیر OAuth/ادمین). هیچ واریزی انجام نمی‌شود؛ فقط ردیف
     * pending ساخته می‌شود (اعتبار تا اولین تسک کامل‌شدهٔ معرفی‌شده نگه داشته
     * می‌شود — سیاست anti-fraud بالا).
     *
     * گاردها: kill-switch، خودکاربر/بدون معرف، و کلید idempotency یکتا
     * ( referral_signup_{referrer}_{referred} ) — اگر ردیفی با همین کلید
     * موجود باشد (paid از مسیر عادی، یا pending تکراری) هیچ ردیف جدیدی
     * ساخته نمی‌شود. شکست این متد هرگز ثبت‌نام را نمی‌شکند (caller با
     * try/catch احاطه کرده است).
     *
     * @return array<string, mixed>
     */
    public function recordPendingReferralRewardForVerifiedUser(int $referredUserId): array
    {
        if ($this->referralCommissionsDisabled()) {
            $this->logger->info('referral.commission.switch_off', ['flow' => 'oauth_pending', 'user_id' => $referredUserId]);
            return ['success' => false, 'awarded' => false, 'message' => 'سیستم کمیسیون معرفی غیرفعال است.'];
        }

        $referredUser = $this->userModel->findById($referredUserId);
        if (!$referredUser || empty($referredUser->referred_by)) {
            return ['success' => false, 'awarded' => false, 'message' => 'کاربر معرفی‌شده‌ای ندارد.'];
        }
        $referrerId = (int)$referredUser->referred_by;
        if ($referrerId === (int)$referredUser->id || $referrerId <= 0) {
            $this->logger->warning('referral.self_referral_bonus_blocked', ['user_id' => $referredUserId, 'flow' => 'oauth_pending']);
            return ['success' => false, 'awarded' => false, 'message' => 'معرف نامعتبر است.'];
        }

        // FIX-R7: انتخاب کلید مبلغ هم‌ارزش awardSignupBonus — در حالت تتر کلید
        // referral_signup_bonus_usdt مقدم است (پیش‌فرض 0 = خاموش، fail-safe).
        $activeCur = $this->resolveActiveCurrency();
        $amountRaw = $activeCur === 'usdt'
            ? $this->appSettings->get('referral_signup_bonus_usdt', '0')
            : $this->appSettings->get('referral_signup_bonus', '1000');
        $amount = (string)(is_scalar($amountRaw) ? $amountRaw : ($activeCur === 'usdt' ? '0' : '1000'));
        if (bccomp($amount, '0', 2) <= 0) {
            return ['success' => false, 'awarded' => false, 'message' => 'بونوس ثبت‌نام پیکربندی نشده است.'];
        }

        // همان کلید عادی ثبت‌نام — UNIQUE(idempotency_key) خودش گارد دوگانگی است؛
        // awardSignupBonus هم اگر روزی با همین کلید برخورد کند duplicate=true می‌گیرد
        // (پرداخت دوباره ناممکن).
        $idempotencyKey = "referral_signup_{$referrerId}_{$referredUserId}";
        $existing = $this->commissionModel->findByIdempotencyKey($idempotencyKey, $referrerId);
        if ($existing) {
            return [
                'success' => true,
                'awarded' => false,
                'duplicate' => true,
                'pending' => ((string)($existing->status ?? '')) === 'pending',
                'commission' => (string)($existing->commission_amount ?? '0'),
            ];
        }

        try {
            $pending = $this->transactionWrapper->runWithRetry(function () use ($referrerId, $referredUserId, $amount, $idempotencyKey) {
                return $this->commissionModel->createCommission([
                    'referrer_id'       => $referrerId,
                    'referred_user_id'  => $referredUserId,
                    'amount'            => $amount,
                    'commission_amount' => $amount,
                    // FIX-R7: ارز رکورد پورسانت = ارز فعال پروژه (هم‌ارزش مسیر
                    // عادی awardSignupBonus)؛ کلید idempotency یکسان ⇒ ضد دوگانگی.
                    'currency'          => $this->resolveActiveCurrency(),
                    'status'            => 'pending',
                    'source_type'       => 'signup',
                    'idempotency_key'   => $idempotencyKey,
                    'context'           => json_encode([
                        'bonus_type' => 'fixed',
                        'reason'     => 'signup_referral',
                        'holding'    => 'oauth_first_task', // FIX-R16A: پاداش تا اولین تسک کامل‌شده معرفی‌شده معلق است
                    ], JSON_UNESCAPED_UNICODE),
                ]);
            });

            $this->logger->info('referral.oauth_pending_reward_recorded', [
                'user_id'         => $referredUserId,
                'referrer_id'     => $referrerId,
                'amount'          => $amount,
                'commission_id'   => (int)($pending->id ?? 0),
                'idempotency_key' => $idempotencyKey,
            ]);
            return ['success' => true, 'awarded' => false, 'pending' => true, 'commission' => $amount];
        } catch (\Throwable $e) {
            $this->logger->error('referral.oauth_pending_reward_failed', [
                'user_id' => $referredUserId,
                'error'   => $e->getMessage(),
            ]);
            return ['success' => false, 'awarded' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * FIX-R16A — قلابِ «اولین تسک کامل‌شده»: اگر برای معرفی‌شده ردیف پاداش
     * pending (source_type='signup') وجود داشته باشد و هنوز پرداخت نشده باشد،
     * همان‌جا paid می‌شود و به کیف پول «معرف» واریز می‌گردد (درون یک تراکنش،
     * با همان کلید idempotency عادی). فراخوان از نقطهٔ increment شدن
     * completed_count (ApproveSocialTaskExecutionJob::handle پس از commit)
     * — و هر نقطهٔ «اولین فعالیت واقعی» آینده — با قرارداد غیرمسدودکننده:
     * هر خطا فقط لاگ می‌شود و جریان اصلی تسک را نمی‌شکند.
     *
     * Idempotency (سه‌لایه):
     *  ۱) پیش‌خوانی: بدون ردیف pending ⇒ خروج زودهنگام (no-op ارزان)؛
     *  ۲) درون تراکنش: ردیف دوباره با FOR UPDATE خوانده می‌شود؛ status<>'pending'
     *     ⇒ no-op (اجرای دوم هیچ اثری ندارد)؛
     *  ۳) واریز کیف پول با UNIQUE(transactions.idempotency_key) — هرگز دوبار شارژ نمی‌شود.
     *
     * @return array<string, mixed>
     */
    public function creditPendingReferralRewardOnFirstTask(int $referredUserId): array
    {
        try {
            // FIX-R18N (Task 18-N — R90 pay-time hardening, defense in depth):
            // kill-switch هم‌سمان سایر مسیرهای پول‌ساز (awardSignupBonus /
            // processCommission) — کلید خاموش ⇒ هیچ پاداش معلقی اعتبار نمی‌شود.
            if ($this->referralCommissionsDisabled()) {
                $this->logger->info('referral.commission.switch_off', ['flow' => 'first_task_credit', 'user_id' => $referredUserId]);
                return ['success' => true, 'credited' => false, 'reason' => 'referral_disabled'];
            }

            $pending = $this->toObject($this->db->fetch(
                "SELECT * FROM referral_commissions
                 WHERE referred_user_id = ? AND status = 'pending' AND source_type = 'signup'
                 ORDER BY id ASC LIMIT 1",
                [$referredUserId]
            ));
            if (!$pending) {
                return ['success' => true, 'credited' => false, 'reason' => 'no_pending_reward'];
            }

            $commissionId = (int)($pending->id ?? 0);
            $referrerId   = (int)($pending->referrer_id ?? 0);
            $amount       = (string)($pending->commission_amount ?? $pending->amount ?? '0');
            $currency     = strtolower((string)($pending->currency ?? 'irt'));
            $idempotencyKey = (string)($pending->idempotency_key ?? '');

            if ($commissionId <= 0 || $referrerId <= 0 || bccomp($amount, '0', 2) <= 0 || $idempotencyKey === '') {
                $this->logger->warning('referral.first_task_credit.invalid_pending_row', [
                    'user_id' => $referredUserId, 'commission_id' => $commissionId,
                ]);
                return ['success' => false, 'credited' => false, 'reason' => 'invalid_pending_row'];
            }

            // FIX F-19-04 (گزارش بخش ۱۹ — باقی‌مانده) — گارد وضعیت معرف از
            // «بیرون تراکنش» به «درون تراکنش و زیر قفل ردیف کاربر» منتقل شد
            // (هم‌الگو با FIX F-A13-02 در awardSignupBonus). پیش از این، چک banned
            // با findByIdِ بدون‌قفل و پیش از runWithRetry انجام می‌شد؛ بنِ هم‌زمانِ
            // ادمین با آن race می‌کرد (چکِ سبز → بن → واریز به معرفِ بن‌شده).
            // اکنون همان ابتدای تراکنش، ردیف معرف با SELECT … FOR UPDATE قفل و
            // status/deleted_at خوانده می‌شود؛ بنِ هم‌زمان روی همان ردیف سریالایز
            // می‌شود و واریزِ پس از بن ممکن نیست. ترتیب قفل هم‌ساز با بقیهٔ مسیرهای
            // پولی این سرویس: ابتدا users، سپس referral_commissions.
            // ردیف عمداً pending می‌ماند (نه cancelled) تا برای بازبینی ادمین در
            // batchPay (که ردیف‌های anti-fraud hold را پرداخت نمی‌کند) و پنل
            // مدیریت قابل‌مشاهده بماند. گیتِ کامل‌تر (فارمینگ) در لایهٔ بالاتر
            // یعنی ReferralAntiFarmingGate::guardRewardCredit از خودِ Job اجرا می‌شود.
            $result = $this->transactionWrapper->runWithRetry(function () use ($commissionId, $referrerId, $amount, $currency, $idempotencyKey) {
                // FIX F-19-04: گارد وضعیت معرف — زیر قفل ردیف، درون همین تراکنش.
                // خوانِ قفلیِ users پیش از قفلِ referral_commissions (ترتیب ثابت).
                $referrerRow = $this->db->fetch(
                    "SELECT id, status, deleted_at FROM users WHERE id = ? FOR UPDATE",
                    [$referrerId]
                );
                $referrerStatus = is_object($referrerRow) ? strtolower(trim((string)($referrerRow->status ?? ''))) : '';
                if (!$referrerRow
                    || in_array($referrerStatus, ['banned', 'suspended', 'deleted'], true)
                    || !empty($referrerRow->deleted_at)) {
                    return ['blocked' => true, 'referrer_status' => $referrerStatus !== '' ? $referrerStatus : 'missing'];
                }

                // گارد اتمیک: ردیف را قفل کن و فقط از وضعیت pending بگذر
                $row = $this->toObject($this->db->fetch(
                    "SELECT id, status FROM referral_commissions WHERE id = ? FOR UPDATE",
                    [$commissionId]
                ));
                if (!$row || (string)($row->status ?? '') !== 'pending') {
                    return ['already' => true];
                }

                $this->db->query(
                    "UPDATE referral_commissions SET status = 'paid', paid_at = NOW(), updated_at = NOW() WHERE id = ?",
                    [$commissionId]
                );
                $deposit = $this->walletService->depositInTransaction($referrerId, $amount, $currency, [
                    'type'            => 'referral_signup_bonus',
                    'description'     => 'پاداش ثبت‌نام زیرمجموعه (اولین تسک کامل‌شده)',
                    'idempotency_key' => $idempotencyKey,
                ]);
                return ['already' => false, 'deposit' => $deposit];
            });

            if (!empty($result['blocked'])) {
                // FIX F-19-04: معرف بن/تعلیق/حذف‌شده (زیر قفل، درون تراکنش تشخیص داده
                // شد) — ردیف pending می‌ماند و واریزی انجام نمی‌شود.
                $this->logger->warning('referral.first_task_credit.referrer_blocked_left_pending', [
                    'user_id'        => $referredUserId,
                    'referrer_id'    => $referrerId,
                    'commission_id'  => $commissionId,
                    'referrer_status' => (string)($result['referrer_status'] ?? 'unknown'),
                ]);
                return ['success' => true, 'credited' => false, 'reason' => 'referrer_blocked'];
            }

            if (!empty($result['already'])) {
                return ['success' => true, 'credited' => false, 'reason' => 'already_credited'];
            }

            $this->logger->info('referral.first_task_credit_awarded', [
                'user_id'         => $referredUserId,
                'referrer_id'     => $referrerId,
                'commission_id'   => $commissionId,
                'amount'          => $amount,
                'currency'        => $currency,
                'idempotent_replay' => (bool)($result['deposit']['idempotent_replay'] ?? false),
            ]);

            // اعلان تبدیل + میلستون‌ها — همان قرارداد مسیر عادی؛ غیرمسدودکننده
            try {
                $referredUser = $this->userModel->findById($referredUserId);
                $bonus = ['awarded' => true, 'success' => true, 'commission' => $amount];
                if ($referredUser && $this->notificationService !== null) {
                    $this->notifyReferrerOfConversion($referrerId, $referredUser, $bonus);
                }
                $this->maybeAwardMilestones($referrerId);
            } catch (\Throwable $notifyError) {
                $this->logger->warning('referral.first_task_credit_post_actions_failed', [
                    'user_id' => $referredUserId,
                    'error'   => $notifyError->getMessage(),
                ]);
            }

            return ['success' => true, 'credited' => true, 'commission' => $amount, 'referrer_id' => $referrerId];
        } catch (\Throwable $e) {
            $this->logger->error('referral.first_task_credit_failed', [
                'user_id' => $referredUserId,
                'error'   => $e->getMessage(),
            ]);
            return ['success' => false, 'credited' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * M-08 FIX: the fallback idempotency key used to be hash(json_encode($context)) over the whole
     * context, but callers (e.g. ReferralCommissionListener) inject per-attempt values such as
     * correlation_id/timestamp into that context. Every retry therefore produced a *different*
     * key, so the duplicate check never matched and the same commission could be paid repeatedly.
     * The key is now derived only from the fields that identify the business event, and volatile
     * per-attempt fields are explicitly excluded.
     *
     * @param array<string, mixed> $context
     */
    private function commissionIdempotencyKey(int $referrerId, string $scope, array $context): string
    {
        $explicit = $context['idempotency_key'] ?? null;
        if (is_scalar($explicit) && (string)$explicit !== '') {
            return (string)$explicit;
        }

        $volatile = [
            'idempotency_key', 'correlation_id', 'request_id', 'trace_id', 'timestamp',
            'created_at', 'attempt', 'retry_count', 'ip', 'ip_address', 'user_agent',
            'device_fingerprint', 'percentage',
        ];
        $identity = [];
        foreach ($context as $contextKey => $contextValue) {
            if (in_array((string)$contextKey, $volatile, true)) {
                continue;
            }
            if (!is_scalar($contextValue) && $contextValue !== null) {
                continue;
            }
            $identity[(string)$contextKey] = is_bool($contextValue) ? ($contextValue ? '1' : '0') : (string)$contextValue;
        }
        ksort($identity);
        $identity['referrer_id'] = (string)$referrerId;
        $identity['scope'] = $scope;

        return "referral_{$referrerId}_{$scope}_" . hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE) ?: $scope);
    }

    /**
     * تبدیل مقدار خام یک تنظیم بله/خیر به گویهٔ فعال — هم‌سمانت با AppSettings::castValue
     * برای type=boolean ('0'/'false'/'off'/'no'/'' = خاموش).
     * خواندن پرچم هرگز نباید جریان کمیسیون را بشکند؛ در خطا پیش‌فرض به‌کار می‌رود (fail-open به رفتار فعلی).
     */
    private function settingFlag(string $key, string $default): bool
    {
        try {
            $raw = $this->appSettings->get($key, $default);
        } catch (\Throwable $e) {
            return !in_array(strtolower(trim($default)), ['0', 'false', 'off', 'no', ''], true);
        }
        if (is_bool($raw)) {
            return $raw;
        }
        $value = strtolower(trim((string)(is_scalar($raw) ? $raw : $default)));
        return !in_array($value, ['0', 'false', 'off', 'no', ''], true);
    }

    /** R8 راند ۸۸ — kill-switch: کلید خاموش/روشن کل سیستم کمیسیون معرفی */
    private function referralCommissionsDisabled(): bool
    {
        return !$this->settingFlag('referral_commission_enabled', '1');
    }

    /**
     * FIX-R7 (تصمیم محصول — currency mode سرتاسری): ارز فعال پروژه از
     * currency_mode (irt|usdt) — منبع واحد برای پاداش‌های معرفی.
     * fail-open هم‌سمان settingFlag: خطای خواندن تنظیم ⇒ دیفالت تومان.
     */
    private function resolveActiveCurrency(): string
    {
        try {
            $mode = strtolower(trim(str_value($this->appSettings->get('currency_mode', 'irt'))));
            return $mode === 'usdt' ? 'usdt' : 'irt';
        } catch (\Throwable $e) {
            return 'irt';
        }
    }

    /** R9 راند ۸۸ — کمیسیون چندسطحی فقط با opt-in صریح (پیش‌فرض: خاموش) */
    private function multiTierEnabled(): bool
    {
        return $this->settingFlag('referral_multitier_enabled', '0');
    }

    /**
     * R9 راند ۸۸ — درصد کمیسیون سطح N از تنظیمات (referral_multitier_lN_percent؛ ۵ = ۵٪).
     * مقدار نامعتبر/غایب → پیش‌فرض هم‌سان با رفتار قدیمی (۵/۲/۱) تا در حالت پیش‌فرض رفتار تغییر نکند.
     */
    private function multiTierPercent(int $level): string
    {
        $defaults = [1 => '5', 2 => '2', 3 => '1'];
        $default = $defaults[$level] ?? '0';
        $raw = $this->appSettings->get('referral_multitier_l' . $level . '_percent', $default);
        return is_scalar($raw) && is_numeric((string)$raw) ? (string)$raw : $default;
    }

    /**
     * R9 راند ۸۸ — اجرای کمیسیون چندسطحی با همان گارد سقف روزانهٔ processCommission
     * (کلید و سقف یکسان؛ اعمال پیش از واگذاری) و نگاشت خروجی به قرارداد
     * بازگشتی processCommission (فراخوان‌ها فقط success/commission/message می‌خوانند).
     *
     * @return array<string, mixed>
     */
    private function delegateToMultiTier(int $referrerId, int $referredUserId, string $amount, string $currency): array
    {
        // گارد سقف روزانه — دقیقاً همان گارد مسیر قدیمی (کلید و سقف یکسان)
        $rateLimitKey = "ref_commission_limit:" . date('Y-m-d') . ":" . $referrerId;
        $dailyCount = cache()->increment($rateLimitKey, 1, 86400);
        $dailyMax = (int)(is_numeric($this->appSettings->get('referral_daily_limit', 50)) ? $this->appSettings->get('referral_daily_limit', 50) : 50);
        if ($dailyCount === false) {
            $this->logger->error('referral.commission.ratelimit_unavailable', ['referrer_id' => $referrerId]);
            return ['success' => false, 'message' => 'خطای موقتی در بررسی محدودیت پورسانت. لطفاً بعداً دوباره تلاش کنید.'];
        }
        if ($dailyCount > $dailyMax) {
            cache()->decrement($rateLimitKey, 1);
            return ['success' => false, 'message' => 'محدودیت تعداد پورسانت‌های روزانه برای این معرف به پایان رسیده است.'];
        }

        $multi = $this->processMultiTierCommissions($referredUserId, $amount, $currency);
        if (($multi['success'] ?? false) !== true) {
            return ['success' => false, 'message' => str_value($multi['message'])];
        }

        // نگاشت به شکل خروجی processCommission: «commission» = سهم سطح ۱ (جایگزین درصد تخت)
        $payouts = is_array($multi['payouts'] ?? null) ? $multi['payouts'] : [];
        $level1 = $payouts[1] ?? null;
        $result = [
            'success'    => true,
            'commission' => is_array($level1) ? str_value($level1['amount'] ?? '0.00') : '0.00',
            'payouts'    => $payouts,
            'source'     => 'multi_tier',
        ];
        if (is_array($level1) && !empty($level1['duplicate'])) {
            $result['duplicate'] = true;
        }
        if (isset($multi['skipped'])) {
            $result['skipped'] = str_value($multi['skipped']);
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function processCommission(int $referrerId, string $amount, string $currency, array $context = []): array
    {
        // R8 راند ۸۸ — kill-switch: اولین خط متد؛ no-op خالص (بدون ردیف، بدون شمارنده)
        if ($this->referralCommissionsDisabled()) {
            $this->logger->info('referral.commission.switch_off', ['flow' => 'commission', 'referrer_id' => $referrerId]);
            return ['success' => true, 'commission' => '0.00', 'skipped' => 'referral_disabled'];
        }

        // FIX-R18N (Task 18-N — P2 REVIEW_ROUND18 #4): کاربرِ «معرفی‌شده» یک‌بار و با
        // همان زنجیرهٔ fallbackِ resolverِ چندسطحی (user_id ?? investor_id ??
        // executor_id) resolve می‌شود. پیش از این، رویدادهای executor-keyed مثل
        // جابِ پاداش تسک سفارشی حذف‌شده (فقط executor_id در context) به referred_user_id=0 می‌رسیدند،
        // گارد self-referral روی آن‌ها بی‌اثر بود و چک حلقوی هم skip می‌شد — اکنون
        // مجریِ رویداد دقیقاً مثل مسیر چندسطحی «معرفی‌شدهٔ» رویداد در نظر گرفته
        // می‌شود (تصمیم طراحی: هم‌سمانتی با resolver چندسطحیِ سطح ۷۷۶، نه skip).
        $referredRaw = $context['user_id'] ?? $context['investor_id'] ?? $context['executor_id'] ?? null;
        $referredUserId = is_numeric($referredRaw) ? (int)$referredRaw : 0;

        // R9 راند ۸۸ — چندسطحی فقط با opt-in صریح؛ سطح ۱ جایگزین درصد تخت می‌شود نه جمع‌شدنی (جلوگیری از دوباره‌پرداخت).
        if ($this->multiTierEnabled()) {
            if ($referredUserId > 0) {
                // زنجیره از کاربرِ ارجاع‌شده ساخته می‌شود: سطح ۱ = همان معرف مستقیم (پارامتر اول این متد)
                return $this->delegateToMultiTier($referrerId, $referredUserId, $amount, $currency);
            }
            // بدون شناسهٔ کاربر ارجاع‌شده در context، زنجیره قابل ساخت نیست → مسیر قدیمی تک‌سطحی
        }

        // FIX-R19-A2-3: is_numeric guard — a non-numeric admin-set value (e.g. "5%")
        // previously flowed into bcdiv() outside any try block and threw an uncaught
        // ValueError. Fall back to the default '5' and log a warning instead.
        $rawPercentage = $this->appSettings->get('referral_commission_percent', 5);
        if (!is_numeric($rawPercentage)) {
            $this->logger->warning('referral.commission.invalid_percent_setting', [
                'value' => is_scalar($rawPercentage) ? (string)$rawPercentage : get_debug_type($rawPercentage),
                'fallback' => '5',
            ]);
            $rawPercentage = 5;
        }
        $percentage = (string)$rawPercentage;
        $commissionRatio = bcdiv($percentage, '100', 8);
        $commissionValue = \Core\ValueObjects\Money::fromString((string)$amount)->multiply($commissionRatio)->getAmount();

        // 🛡️ FIX-X139 (D3 — راند 37): پاداش درصدی سطح معرف — پیش از این فیلد
        // referral_bonus_percent فقط در صفحهٔ سطح «نمایشی» بود و هیچ جریان پولی
        // واقعی مصرفش نمی‌کرد. اکنون به کمیسیون معرف اضافه می‌شود (تأمین از سوی
        // پلتفرم؛ بودجهٔ هیچ تبلیغ‌دهنده‌ای درگیر نیست) و در context ثبت می‌ماند.
        $levelBonusPercent = 0.0;
        $levelBonusAmount = '0';
        try {
            $levelBonusPercent = app(\App\Services\User\UserLevelQueryService::class)->getReferralBonusPercent($referrerId);
            if ($levelBonusPercent > 0) {
                $bonusRatio = bcdiv((string)$levelBonusPercent, '100', 8);
                $levelBonusAmount = \Core\ValueObjects\Money::fromString($commissionValue)->multiply($bonusRatio)->getAmount();
                if (bccomp($levelBonusAmount, '0', 2) > 0) {
                    $commissionValue = bcadd($commissionValue, $levelBonusAmount, 8);
                } else {
                    $levelBonusAmount = '0';
                }
            }
        } catch (\Throwable $levelBonusError) {
            // شکست محاسبه پاداش هرگز کمیسیون پایه را نمی‌شکند
            $this->logger->warning('referral.level_bonus.calc_failed', ['error' => $levelBonusError->getMessage()]); // 🛡️ FIX-PS-C2: لاگر non-nullable است
            $levelBonusPercent = 0.0;
            $levelBonusAmount = '0';
        }

        $commission = bcdiv($commissionValue, '1', 2);

        if ($referredUserId > 0 && $referrerId === $referredUserId) {
            return ['success' => false, 'message' => 'امکان واریز پورسانت به خود وجود ندارد.'];
        }

        $investorRaw = $context['investor_id'] ?? $context['user_id'] ?? $context['executor_id'] ?? null;
        $investorId = is_numeric($investorRaw) ? (int)$investorRaw : 0;
        if ($investorId > 0 && $this->detectCircularReferral($investorId, $referrerId)) {
            return ['success' => false, 'message' => 'Circular referral chain detected.'];
        }

        // ROOT FIX: the daily quota used to be incremented *before* the idempotency check, so every
        // retry of the same event burned a slot and eventually rejected legitimate commissions.
        // The idempotency key is now resolved first and an already-processed event short-circuits
        // without touching the counter. The counter is only consumed for genuinely new events, and
        // if the transaction ultimately fails the consumed slot is refunded.
        $commissionIdempotencyKey = $this->commissionIdempotencyKey($referrerId, 'general', $context);
        // FIX-X334 راند ۸۴: پیش‌بررسی idempotency scope-دار به معرف (fail-closed — الگوی X327)
        $preExisting = $this->commissionModel->findByIdempotencyKey($commissionIdempotencyKey, $referrerId);
        if ($preExisting) {
            return ['success' => true, 'commission' => (string)$preExisting->commission_amount, 'duplicate' => true];
        }

        $rateLimitKey = "ref_commission_limit:" . date('Y-m-d') . ":" . $referrerId;
        $dailyCount = cache()->increment($rateLimitKey, 1, 86400);
        $dailyMax = (int)(is_numeric($this->appSettings->get('referral_daily_limit', 50)) ? $this->appSettings->get('referral_daily_limit', 50) : 50);
        // L-16 Fix: این یک مسیر مالی است؛ اگر rate-limiter در دسترس نباشد (increment مقدار false
        // برمی‌گرداند) نباید fail-open شویم و کمیسیون را بدون سقف پردازش کنیم. در این
        // حالت fail-closed می‌شویم تا سقف روزانه قابل دور زدن نباشد (رویداد دوباره رترای می‌شود).
        if ($dailyCount === false) {
            $this->logger->error('referral.commission.ratelimit_unavailable', ['referrer_id' => $referrerId]);
            return ['success' => false, 'message' => 'خطای موقتی در بررسی محدودیت پورسانت. لطفاً بعداً دوباره تلاش کنید.'];
        }
        if ($dailyCount > $dailyMax) {
            cache()->decrement($rateLimitKey, 1);
            return ['success' => false, 'message' => 'محدودیت تعداد پورسانت‌های روزانه برای این معرف به پایان رسیده است.'];
        }

        try {
            // The milestone check below used to sit after a `return`, so it was dead code and
            // milestones were never granted through this path. The result is captured first.
            $commissionResult = $this->transactionWrapper->runWithRetry(function() use ($referrerId, $amount, $currency, $commission, $percentage, $levelBonusPercent, $levelBonusAmount, $context, $referredUserId, $commissionIdempotencyKey) {
                // FIX-F19-06: خوانِ قفلیِ ردیف معرف حالا status/deleted_at را هم
                // برمی‌گرداند (mirror FIX F-A13-02 در awardSignupBonus و FIX F-19-04
                // در creditPendingReferralRewardOnFirstTask): معرفِ بن/تعلیق/حذف‌شده
                // کمیسیون نمی‌گیرد — قفلِ ردیف users بنِ هم‌زمانِ ادمین را روی همین
                // تراکنش سریالایز می‌کند و چکِ وضعیت دیگر race-پذیر نیست. ترتیب
                // قفل دست‌نخورده ماند: ابتدا users، سپس referral_commissions.
                $referrerRow = $this->db->fetch(
                    "SELECT id, status, deleted_at FROM users WHERE id = ? FOR UPDATE",
                    [$referrerId]
                );
                $referrerStatus = is_object($referrerRow) ? strtolower(trim((string)($referrerRow->status ?? ''))) : '';
                if (!$referrerRow
                    || in_array($referrerStatus, ['banned', 'suspended', 'deleted'], true)
                    || !empty($referrerRow->deleted_at)) {
                    return ['blocked' => true, 'referrer_status' => $referrerStatus !== '' ? $referrerStatus : 'missing'];
                }

                // FIX-X334 راند ۸۴: بررسی idempotency داخل تراکنش هم scope-دار به معرف است
                $existingCommission = $this->commissionModel->findByIdempotencyKey($commissionIdempotencyKey, $referrerId);
                if ($existingCommission) {
                    return ['success' => true, 'commission' => (string)$existingCommission->commission_amount, 'duplicate' => true];
                }

                $this->commissionModel->createCommission([
                    'referrer_id' => $referrerId,
                    // FIX-R18N (#4): رویدادهای executor-keyed هم معرفی‌شدهٔ واقعی را
                    // حمل می‌کنند (resolver مشترک) — دیگر referred_user_id=0 نیست.
                    'referred_user_id' => $referredUserId,
                    'amount' => $amount,
                    'commission_amount' => $commission,
                    'currency' => $currency,
                    'status' => 'paid',
                    'source_type' => (string)(is_scalar($context['source_type'] ?? null) ? $context['source_type'] : 'general'),
                    'idempotency_key' => $commissionIdempotencyKey,
                    'context' => json_encode(array_merge($context, [
                        'percentage' => $percentage,
                        'level_bonus_percent' => $levelBonusPercent,
                        'level_bonus_amount' => $levelBonusAmount,
                    ])),
                ]);

                $this->walletService->depositInTransaction($referrerId, (string)$commission, $currency, [
                    'type' => 'referral_commission',
                    'description' => 'کمیسیون معرفی',
                    'idempotency_key' => $commissionIdempotencyKey,
                ]);

                return ['success' => true, 'commission' => $commission];
            });

            // FIX-F19-06: معرف بن/تعلیق/حذف‌شده (زیر قفل، درون تراکنش تشخیص داده شد)
            // — هیچ ردیف کمیسیونی ساخته نشد و هیچ واریزی انجام نشد؛ جای مصرف‌شدهٔ
            // سقف روزانه پس داده می‌شود (هم‌الگوی شاخهٔ duplicate). خروجی هم‌قرارداد
            // kill-switchِ ابتدای همین متد است (success + skipped) تا لیسنرِ outbox
            // این حالتِ همیشگی را «handled» ببیند و رتریِ بی‌فایده
            // (scheduleCompensation تا سقف و بعد هشدار Sentry) برنامه‌ریزی نکند.
            if (!empty($commissionResult['blocked'])) {
                cache()->decrement($rateLimitKey, 1);
                $this->logger->warning('referral.commission.referrer_blocked', [
                    'referrer_id'      => $referrerId,
                    'referrer_status'  => (string)($commissionResult['referrer_status'] ?? 'unknown'),
                    'referred_user_id' => $referredUserId,
                ]);
                return ['success' => true, 'commission' => '0.00', 'skipped' => 'referrer_blocked'];
            }

            // پس از اعطای کمیسیون، میلستون‌های معرف را نیز بررسی و در صورت رسیدن، اهدا کن.
            // A replayed (duplicate) commission must not re-trigger milestone awards.
            if (!empty($commissionResult['success']) && empty($commissionResult['duplicate'])) {
                $this->maybeAwardMilestones($referrerId);

                // FIX-R89-COMMLOG — ثبت لاگ فعالیت «commission» پس از کامِیت موفق تراکنش
                // (بیرون از SQL transaction تا شکست لاگ هرگز روی پول اثر نگذارد؛ log()
                // best-effort است و خودش استثنا نمی‌دهد — ردیف duplicate لاگ نمی‌شود چون
                // پرداخت جدیدی رخ نداده). منبع دادهٔ ضد-فارمینگ/حسابرسی رفرال.
                \App\Models\ReferralActivityLog::log($referrerId, 'commission', null, [
                    'source_type'       => str_value($context['source_type'] ?? 'general'),
                    'amount'            => $amount,
                    'commission_amount' => $commission,
                    'currency'          => $currency,
                    // FIX-R18N (#4): شناسهٔ معرفی‌شدهٔ resolve‌شده (executor-keyed هم پوشش داده می‌شود)
                    'referred_user_id'  => $referredUserId,
                    'daily_cap_applied' => ((int)$dailyCount >= $dailyMax),
                ], $this->db, $this->logger);
            } elseif (!empty($commissionResult['duplicate'])) {
                // A concurrent worker had already recorded it: give the consumed slot back.
                cache()->decrement($rateLimitKey, 1);
            }

            return $commissionResult;
        } catch (\Exception $e) {
            // The event was never recorded, so the reserved quota slot must not be leaked.
            cache()->decrement($rateLimitKey, 1);
            $this->logger->error('commission_error', ['error' => $e->getMessage()]);
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * اعطای بونوس معرفی پس از تأیید محتوای کاربر.
     *
     * @return array<string, mixed>
     */
    /**
     * اعطای بونوس معرفی (بونوسِ ثابت کامل — نه درصدی) پس از تأیید محتوای کاربر.
     *
     * @return array<string, mixed>
     */
    public function checkAndAwardBonus(int $userId, string $context = 'content_approval', int $referenceId = 0): array
    {
        // R8 راند ۸۸ — kill-switch: no-op خالص (بدون ردیف، بدون شمارنده، بدون میلستون)
        if ($this->referralCommissionsDisabled()) {
            $this->logger->info('referral.commission.switch_off', ['flow' => 'content_bonus', 'user_id' => $userId]);
            return ['success' => false, 'message' => 'سیستم کمیسیون معرفی غیرفعال است.', 'awarded' => false];
        }
        $user = $this->userModel->findById($userId);
        if (!$user || empty($user->referred_by)) {
            return ['success' => false, 'message' => 'کاربر معرفی‌شده‌ای ندارد.', 'awarded' => false];
        }

        $referrerId = (int)$user->referred_by;
        $amount = (string)(is_scalar($this->appSettings->get('referral_content_approval_amount', '0')) ? $this->appSettings->get('referral_content_approval_amount', '0') : '');
        if (bccomp($amount, '0', 2) <= 0) {
            return ['success' => false, 'message' => 'بونوس تأیید محتوا پیکربندی نشده است.', 'awarded' => false];
        }
        $currency = (string)(is_scalar($this->appSettings->get('referral_content_approval_currency', 'irt')) ? $this->appSettings->get('referral_content_approval_currency', 'irt') : '');

        $idempotencyKey = "referral_{$userId}_{$context}_{$referenceId}";
        // ایدمپوتنسی: اگر این بونوس قبلاً پرداخت شده، دوباره پرداخت نکن
        // FIX-X334 راند ۸۴: referrer_idِ کمیسیون همین $referrerId است (از referred_by کاربر)؛
        // جست‌وجوی کلید scope-دار به همان معرف انجام می‌شود (fail-closed).
        $existing = $this->commissionModel->findByIdempotencyKey($idempotencyKey, $referrerId);
        if ($existing) {
            return ['success' => true, 'awarded' => true, 'duplicate' => true, 'commission' => (string)$existing->commission_amount];
        }

        try {
            // FIX-X337 راند ۸۴: پارامتر $context در این متد «رشته» است (مثل 'content_approval')؛
            // (array)$context قبلاً آن را به [0 => 'content_approval'] تبدیل می‌کرد و context
            // JSON به‌صورت خراب {"0":"content_approval"} ثبت می‌شد. نرمال‌سازی صریح به آرایه.
            $ctx = []; // 🛡️ FIX-PS-C2: $context همیشه رشته است (قرارداد X337) — چک is_array مرده بود
            $result = $this->transactionWrapper->runWithRetry(function () use ($referrerId, $userId, $amount, $currency, $context, $ctx, $referenceId, $idempotencyKey) {
                // FIX-F19-06: گارد وضعیت معرف زیر قفل ردیف — هم‌الگوی دقیق FIX
                // F-A13-02 در awardSignupBonus (متد دوقلوی همین مسیر): بونوسِ تأیید
                // محتوا به معرفِ بن/تعلیق/حذف‌شده تعلق نمی‌گیرد؛ خوان قفلی با بنِ
                // هم‌زمانِ ادمین race نمی‌کند و نه ردیف کمیسیونی ثبت می‌شود نه واریز.
                $referrerRow = $this->db->fetch(
                    "SELECT id, status, deleted_at FROM users WHERE id = ? FOR UPDATE",
                    [$referrerId]
                );
                $referrerStatus = is_object($referrerRow) ? strtolower(trim((string)($referrerRow->status ?? ''))) : '';
                if (!$referrerRow
                    || in_array($referrerStatus, ['banned', 'suspended', 'deleted'], true)
                    || !empty($referrerRow->deleted_at)) {
                    $this->logger->warning('referral.content_bonus.referrer_blocked', [
                        'user_id'         => $userId,
                        'referrer_id'     => $referrerId,
                        'referrer_status' => $referrerStatus !== '' ? $referrerStatus : 'missing',
                    ]);
                    return ['success' => false, 'message' => 'معرف نامعتبر است.'];
                }

                // بونوس ثابت کامل (به‌جای درصد)
                $this->commissionModel->createCommission([
                    'referrer_id' => $referrerId,
                    'referred_user_id' => $userId,
                    'amount' => $amount,
                    'commission_amount' => $amount,
                    'currency' => $currency,
                    'status' => 'paid',
                    'source_type' => $context,
                    'idempotency_key' => $idempotencyKey,
                    'context' => json_encode(array_merge($ctx, [
                        'reference_id' => $referenceId,
                        'bonus_type' => 'fixed',
                    ]), JSON_UNESCAPED_UNICODE),
                ]);

                $this->walletService->depositInTransaction($referrerId, $amount, $currency, [
                    'type' => 'referral_bonus',
                    'description' => 'بونوس معرفی (تأیید محتوا)',
                    'idempotency_key' => $idempotencyKey,
                ]);

                return ['success' => true, 'commission' => $amount];
            });

            if ($result['success']) {
                $this->maybeAwardMilestones($referrerId);
            }
            return array_merge($result, ['awarded' => $result['success']]);
        } catch (\Exception $e) {
            $this->logger->error('referral_bonus_error', ['error' => $e->getMessage(), 'user_id' => $userId]);
            return ['success' => false, 'message' => $e->getMessage(), 'awarded' => false];
        }
    }

    /**
     * بررسی و اهدای میلستون‌های معرف پس از اعطای هر کمیسیون/بونوس.
     * خطای آن هرگز نباید اعطای اصلی را خراب کند.
     */
    private function maybeAwardMilestones(int $referrerId): void
    {
        try {
            $this->checkAndAwardMilestones($referrerId);
        } catch (\Throwable $e) {
            $this->logger->warning('referral.milestone_check_failed', [
                'referrer_id' => $referrerId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function detectCircularReferral(int $userId, int $proposedReferrerId, int $maxDepth = 10): bool
    {
        if ($userId === $proposedReferrerId) {
            return true;
        }

        $currentReferrerId = $proposedReferrerId;
        $depth = 0;

        while ($currentReferrerId > 0 && $depth < $maxDepth) {
            if ($currentReferrerId === $userId) {
                return true;
            }

            $user = $this->userModel->findById($currentReferrerId);
            if (!$user || empty($user->referred_by)) {
                break;
            }

            $currentReferrerId = (int)$user->referred_by;
            $depth++;
        }

        return false;
    }

    public function getReferrerStats(int $referrerId): ?object
    {
        return $this->commissionModel->getReferrerStats($referrerId);
    }

    /** @param array<string, mixed> $filters
     *  @return list<\stdClass> */
    public function getByReferrer(int $referrerId, array $filters = [], int $limit = 20, int $offset = 0): array
    {
        return $this->commissionModel->getByReferrer($referrerId, $filters, $limit, $offset);
    }

    /** @param array<string, mixed> $filters */
    public function countByReferrer(int $referrerId, array $filters = []): int
    {
        return $this->commissionModel->countByReferrer($referrerId, $filters);
    }

    /** @return list<\stdClass> */
    public function getReferredUsers(int $referrerId, int $limit = 20, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "
            SELECT
                u.id,
                u.full_name,
                u.email,
                u.created_at AS joined_at,
                u.status,
                COALESCE(SUM(CASE WHEN rc.currency='irt' AND rc.status='paid' THEN rc.commission_amount ELSE 0 END), 0) AS earned_irt,
                COALESCE(SUM(CASE WHEN rc.currency='usdt' AND rc.status='paid' THEN rc.commission_amount ELSE 0 END), 0) AS earned_usdt,
                COUNT(rc.id) AS commission_count
            FROM users u
            LEFT JOIN referral_commissions rc
                ON rc.referred_user_id = u.id AND rc.referrer_id = ?
            WHERE u.referred_by = ? AND u.deleted_at IS NULL
            GROUP BY u.id
            ORDER BY u.created_at DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(1, $referrerId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $referrerId, \PDO::PARAM_INT);
        $stmt->bindValue(3, $limit, \PDO::PARAM_INT);
        $stmt->bindValue(4, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    public function countReferredUsers(int $referrerId): int
    {
        $sql = "SELECT COUNT(*) AS count FROM users WHERE referred_by = ? AND deleted_at IS NULL";
        $res = $this->toObject($this->db->fetch($sql, [$referrerId]));
        return (int)($res->count ?? 0);
    }

    /**
     * FIX-R18N (Task 18-N — P1 REVIEW_ROUND18 #15): شمارِ سخت‌گیرانهٔ زیرمجموعه‌های
     * واجدِ شرایط میلستون — فقط کاربرانی که ایمیلشان تأیید شده (email_verified_at
     * ثبت شده) و حذف نشده‌اند. قرینهٔ countReferredUsers با فیلترِ تأیید/فعالیت؛
     * مصرف‌کننده: checkAndAwardMilestones (آستانه‌های میلستون پول‌ساز).
     */
    public function countVerifiedReferredUsers(int $referrerId): int
    {
        $sql = "SELECT COUNT(*) AS count FROM users
                WHERE referred_by = ? AND deleted_at IS NULL AND email_verified_at IS NOT NULL";
        $res = $this->toObject($this->db->fetch($sql, [$referrerId]));
        return (int)($res->count ?? 0);
    }

    public function todaySignupCount(int $referrerId): int
    {
        $sql = "
            SELECT COUNT(*) AS count FROM users
            WHERE referred_by = ?
              AND DATE(created_at) = CURDATE()
              AND deleted_at IS NULL
        ";
        $res = $this->toObject($this->db->fetch($sql, [$referrerId]));
        return (int)($res->count ?? 0);
    }

    public function todaySignupCountByIp(string $ip): int
    {
        $sql = "
            SELECT COUNT(*) AS count FROM referral_activity_logs
            WHERE action = 'signup'
              AND ip_address = ?
              AND DATE(created_at) = CURDATE()
        ";
        $res = $this->toObject($this->db->fetch($sql, [$ip]));
        return (int)($res->count ?? 0);
    }

    /** @param array<string, mixed> $filters
     *  @return array<string, mixed> */
    public function adminList(array $filters = [], int $limit = 30, int $offset = 0): array
    {
        $limit  = \max(1, (int)$limit);
        $offset = \max(0, (int)$offset);

        $sql = "SELECT rc.*,
                   ref.full_name AS referrer_name, ref.email AS referrer_email,
                   r.full_name AS referred_name, r.email AS referred_email
            FROM referral_commissions rc
            LEFT JOIN users ref ON ref.id = rc.referrer_id
            LEFT JOIN users r   ON r.id   = rc.referred_user_id
            WHERE 1=1";

        $params = [];

        if (!empty($filters['status'])) {
            $sql .= " AND rc.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['source_type'])) {
            $sql .= " AND rc.source_type = ?";
            $params[] = $filters['source_type'];
        }
        if (!empty($filters['currency'])) {
            $sql .= " AND rc.currency = ?";
            $params[] = $filters['currency'];
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (
                ref.full_name LIKE ? OR ref.email LIKE ?
                OR r.full_name LIKE ? OR r.email LIKE ?
                OR rc.idempotency_key LIKE ?
            )";
            // FIX-R36-W3 (F-A6b-08): escape LIKE wildcards — same contract as the fixed model
            // copy (ReferralCommission::adminList). Raw %/_ from admin search were
            // wildcard-injectable (R31 closed on the model copy only).
            $s = '%' . $this->escapeLikeValue(str_value($filters['search'])) . '%';
            $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s;
        }

        $sql .= " ORDER BY rc.created_at DESC LIMIT ? OFFSET ?";

        $stmt = $this->db->prepare($sql);
        $index = 1;
        foreach ($params as $val) {
            $stmt->bindValue($index++, $val);
        }
        $stmt->bindValue($index++, $limit, \PDO::PARAM_INT);
        $stmt->bindValue($index++, $offset, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /** @param array<string, mixed> $filters */
    public function adminCount(array $filters = []): int
    {
        $sql = "SELECT COUNT(*) as total
                FROM referral_commissions rc
                LEFT JOIN users ref ON ref.id = rc.referrer_id
                LEFT JOIN users r   ON r.id = rc.referred_user_id
                WHERE 1=1";

        $params = [];

        if (!empty($filters['status'])) {
            $sql .= " AND rc.status = ?";
            $params[] = $filters['status'];
        }
        if (!empty($filters['source_type'])) {
            $sql .= " AND rc.source_type = ?";
            $params[] = $filters['source_type'];
        }
        if (!empty($filters['currency'])) {
            $sql .= " AND rc.currency = ?";
            $params[] = $filters['currency'];
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (
                ref.full_name LIKE ? OR ref.email LIKE ?
                OR r.full_name LIKE ? OR r.email LIKE ?
                OR rc.idempotency_key LIKE ?
            )";
            // FIX-R36-W3 (F-A6b-08): escape LIKE wildcards (see adminList above).
            $s = '%' . $this->escapeLikeValue(str_value($filters['search'])) . '%';
            $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s; $params[] = $s;
        }

        $stmt = $this->db->query($sql, $params);
        /** @var object{total: int}|null $row */
        $row = $stmt->fetch(\PDO::FETCH_OBJ) ?: null;

        return (int)($row->total ?? 0);
    }

    /**
     * FIX-R36-W3 (F-A6b-08): LIKE-wildcard escaping for admin search — mirrors
     * Core\Model::escapeLikeValue (the contract ReferralCommission::adminList already
     * applies) so the service copy and the model copy behave identically.
     */
    private function escapeLikeValue(string $value, int $maxLength = 100): string
    {
        $value = trim($value);
        if (strlen($value) > $maxLength) {
            throw new \InvalidArgumentException("Search term exceeds {$maxLength} characters");
        }
        return addcslashes($value, "\\%_");
    }

    public function globalStats(): object
    {
        // FIX-CY3-A4 (یافتهٔ ۴ بچ CY3): ویوی ادمین total_pending_irt/active_referrers/
        // cancelled_count را می‌خواند ولی این کوئری آن‌ها را نمی‌ساخت ⇒ همیشه ۰ جعلی.
        // حالا کلیدها واقعی‌اند + تفکیک per-currency برای پرداخت‌ها و در-انتظارها.
        $stmt = $this->db->query("
            SELECT
              COUNT(*) as total,
              SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) as pending_count,
              SUM(CASE WHEN status='processing' THEN 1 ELSE 0 END) as processing_count,
              SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) as paid_count,
              SUM(CASE WHEN status='cancelled' THEN 1 ELSE 0 END) as cancelled_count,
              COUNT(DISTINCT CASE WHEN status IN ('pending','processing','paid') THEN referrer_id ELSE NULL END) as active_referrers,
              COALESCE(SUM(CASE WHEN currency='irt'  AND status='paid' THEN commission_amount ELSE 0 END),0) as total_paid_irt,
              COALESCE(SUM(CASE WHEN currency='usdt' AND status='paid' THEN commission_amount ELSE 0 END),0) as total_paid_usdt,
              COALESCE(SUM(CASE WHEN currency='irt'  AND status IN ('pending','processing') THEN commission_amount ELSE 0 END),0) as total_pending_irt,
              COALESCE(SUM(CASE WHEN currency='usdt' AND status IN ('pending','processing') THEN commission_amount ELSE 0 END),0) as total_pending_usdt
            FROM referral_commissions
        ");

        /** @var object $result */
        $result = $stmt->fetch(\PDO::FETCH_OBJ) ?: (object)[];
        return $result;
    }

    /** @return list<\stdClass> */
    public function topReferrers(string $currency = 'irt', int $limit = 5): array
    {
        $limit = \max(1, (int)$limit);

        $stmt = $this->db->prepare("
            SELECT u.id, u.full_name, u.email,
                   COALESCE(SUM(rc.commission_amount),0) as total_commission
            FROM referral_commissions rc
            JOIN users u ON u.id = rc.referrer_id
            WHERE rc.status='paid' AND rc.currency = ?
            GROUP BY u.id
            ORDER BY total_commission DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $currency);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_OBJ);
    }

    /**
     * X366 — صدرنشین «ماه قبل» برای نمایش (هاب کاربر + پنل ادمین).
     * دلیگیت به ReferralCommission::getTopMonthlyReferrer (پنجرهٔ [اول ماه قبل،
     * اول ماه جاری)) — کنترلرها SQL خام ندارند (گیت NoRawSql). null = خالی بودن پنجره.
     *
     * FIX-CY3-A3 (یافتهٔ ۳ بچ CY3): ارز اختیاری — null = ارز فعال پلتفرم.
     * جمع کمیسیون per-currency است تا عدد نمایش‌داده‌شده بی‌معنا نباشد.
     */
    public function previousMonthLeader(?string $currency = null): ?\stdClass
    {
        return $this->commissionModel->getTopMonthlyReferrer($currency);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Core Enhancements & Milestones / RBAC / Multi-tier / Settings Shims
    // ═══════════════════════════════════════════════════════════════════════

    public function getCurrentTier(int $userId): string
    {
        /** @var object{tier_name: string}|null $res */
        $res = $this->toObject($this->db->fetch("SELECT tier_name FROM referral_tiers WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$userId]));
        return $res ? (string)$res->tier_name : 'BRONZE';
    }

    public function checkAndUpgrade(int $userId): object
    {
        $count = $this->countReferredUsers($userId);
        $newTier = 'BRONZE'; $bonus = 1.0;
        if ($count >= 50) { $newTier = 'PLATINUM'; $bonus = 5.0; }
        elseif ($count >= 20) { $newTier = 'GOLD'; $bonus = 3.0; }
        elseif ($count >= 5) { $newTier = 'SILVER'; $bonus = 2.0; }

        // FIX-R19-A2-4: upgrade semantics — INSERT IGNORE never dedupes here because
        // referral_tiers has NO UNIQUE key on user_id (2026_06_10_0041_final_schema_hardening.sql:
        // PK id only), so ON DUPLICATE KEY UPDATE could never fire. Use check-then-update-or-insert
        // (A2 report's sanctioned alternative) so tier upgrades actually persist. Drop the
        // max(1,...) clamp — 0 is a legitimate bonus; floor at 0 only.
        //
        // FIX-R36-W3 (F-A6b-10): the check-then-insert above is a race — concurrent calls could
        // double-insert referral_tiers rows (readers take ORDER BY id DESC LIMIT 1 so the
        // consequence is benign, but the table fills with ghost rows). referral_tiers.user_id
        // cannot get a UNIQUE key without a data-cleanup migration (see register note), so the
        // write is serialized per user with a row lock on the always-present users row inside a
        // transaction — the same users-row-as-mutex pattern used elsewhere in money paths.
        //
        // NOTE (needs-verify answered): referral_tiers.bonus_percent is display-only — the money
        // path reads UserLevelQueryService::getReferralBonusPercent (user levels, FIX-X139); no
        // consumer reads referral_tiers.bonus_percent. Wiring tier bonuses into commissions is a
        // product decision and deliberately NOT done here.
        $startedTransaction = !$this->db->inTransaction();
        try {
            if ($startedTransaction) {
                $this->db->beginTransaction();
            }

            $this->db->fetch("SELECT id FROM users WHERE id = ? FOR UPDATE", [$userId]);

            $bonusPercent = max(0, (int)$bonus);
            $existingTier = $this->toObject($this->db->fetch("SELECT id FROM referral_tiers WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$userId]));
            if ($existingTier !== null && isset($existingTier->id)) {
                $this->db->execute(
                    "UPDATE referral_tiers SET tier_name = ?, bonus_percent = ?, is_active = 1, upgraded_at = NOW() WHERE id = ?",
                    [$newTier, $bonusPercent, (int)$existingTier->id]
                );
            } else {
                $this->db->execute(
                    "INSERT INTO referral_tiers (user_id, tier_name, bonus_percent, is_active, upgraded_at) VALUES (?, ?, ?, 1, NOW())",
                    [$userId, $newTier, $bonusPercent]
                );
            }

            if ($startedTransaction) {
                $this->db->commit();
            }
            return (object)['tier_name' => $newTier, 'bonus_percent' => $bonusPercent, 'name_fa' => $newTier];
        } catch (\Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    public function getScore(int $userId): float
    {
        $user = $this->userModel->findById($userId);
        return $user ? floatval($user->referral_quality_score ?? 85.0) : 85.0;
    }

    public function calculateScore(int $userId): float
    {
        $rate = $this->getConversionRate($userId, 30);
        $score = min(100.0, max(20.0, ($rate['rate'] * 1.5) + 40.0));
        $this->db->execute("UPDATE users SET referral_quality_score = ? WHERE id = ?", [$score, $userId]);
        return $score;
    }

    public function rewardScore(int $userId, int $amount, string $reason): void
    {
        $this->db->execute("UPDATE users SET referral_quality_score = LEAST(100, referral_quality_score + ?) WHERE id = ?", [$amount, $userId]);
    }

    public function penalizeScore(int $userId, int $amount, string $reason): void
    {
        $this->db->execute("UPDATE users SET referral_quality_score = GREATEST(10, referral_quality_score - ?) WHERE id = ?", [$amount, $userId]);
    }

    /** @return list<\stdClass> */
    /**
     * میلستون‌هایی که کاربر واقعاً به آن‌ها رسیده است (بر اساس threshold).
     * @return list<\stdClass>
     */
    public function getUserAchievedMilestones(int $userId): array
    {
        // FIX F-19-05 (گزارش بخش ۱۹ — باقی‌مانده): هم‌ترازی شمارندهٔ «دستاورد" با
        // موتور اعطا — checkAndAwardMilestones از قبل روی شمارِ سخت‌گیرانهٔ
        // countVerifiedReferredUsers کار می‌کند (FIX-R18N #15b) ولی این متدِ نمایشی
        // هنوز countReferredUsers (شمارِ خام، شامل تأییدنشده‌ها) می‌خواند و میلستونِ
        // «رسیده» نشان می‌داد که پاداشش اعطا نمی‌شد. اکنون هر دو یک شمار را می‌خوانند.
        $referralCount = $this->countVerifiedReferredUsers($userId);
        $milestones = $this->db->fetchAll(
            "SELECT * FROM referral_milestones WHERE is_active = 1 ORDER BY threshold_value ASC"
        ) ?: [];

        $achieved = [];
        foreach ($milestones as $m) {
            $threshold = (int)($m->threshold_value ?? 0);
            $type = (string)($m->milestone_type ?? 'referrals');
            if ($type === 'referrals' && $referralCount >= $threshold) {
                $achieved[] = $m;
            }
        }
        return $achieved;
    }

    /**
     * نمای کامل میلستون‌ها برای هاب تک‌صفحه‌ای رفرال (دستاورده + در دسترس).
     * برخلاف متدهای قدیمی، این متد داده را با اسکیمای واقعی جداول
     * referral_milestones و referral_user_milestones می‌سازد.
     *
     * @return array{achieved: list<\stdClass>, available: list<\stdClass>, referral_count: int}
     */
    public function getMilestoneOverview(int $userId): array
    {
        // FIX F-19-05: همان هم‌ترازی — پیشرفت/دستاوردِ نمایشی با همان شمارِ
        // سخت‌گیرانهٔ موتور اعطا (countVerifiedReferredUsers) محاسبه می‌شود تا
        // نوار پیشرفت هرگز ۱۰۰٪/«کسب‌شده" نشان ندهد در حالی که پاداش هنوز
        // اعطا نشده است (شمار خام شامل ثبت‌نام‌های تأییدنشده است).
        $referralCount = $this->countVerifiedReferredUsers($userId);

        $milestones = $this->db->fetchAll(
            "SELECT m.*, um.reward_amount AS paid_reward_amount, um.currency AS paid_currency,
                    um.awarded_at
             FROM referral_milestones m
             LEFT JOIN referral_user_milestones um
                    ON um.milestone_id = m.id AND um.user_id = ?
             WHERE m.is_active = 1
             ORDER BY m.threshold_value ASC",
            [$userId]
        ) ?: [];

        $achieved  = [];
        $available = [];
        foreach ($milestones as $m) {
            $threshold = (int)($m->threshold_value ?? 0);
            $type      = (string)($m->milestone_type ?? 'referrals');
            if ($type !== 'referrals') {
                continue;
            }
            $m->reward_value    = (string)($m->reward_amount ?? '0');
            $m->current_value   = $referralCount;
            if ($referralCount >= $threshold) {
                $m->progress_percent = 100.0;
                $m->reward_currency  = (string)($m->paid_currency ?? $m->currency ?? 'irt');
                $m->reward_paid      = !empty($m->awarded_at);
                $m->achieved_at      = $m->awarded_at ?? null;
                $achieved[] = $m;
            } else {
                $m->progress_percent = $threshold > 0 ? min(100.0, round(($referralCount / $threshold) * 100, 1)) : 0.0;
                $m->reward_currency  = (string)($m->currency ?? 'irt');
                $m->reward_paid      = false;
                $available[] = $m;
            }
        }

        return [
            'achieved'       => $achieved,
            'available'      => $available,
            'referral_count' => $referralCount,
        ];
    }

    /**
     * داده‌های تحلیلی واقعی برای پنل «تحلیل و نمودارها»ی هاب رفرال.
     * فقط از جداول موجود (referral_commissions / referral_clicks) می‌خواند.
     *
     * @return array<string, mixed>
     */
    public function getUserAnalytics(int $userId, int $days = 30): array
    {
        // روند روزانه کمیسیون‌ها
        $trend = $this->getReferralTrend($userId, $days);

        // تفکیک منبع درآمد
        $sourceBreakdown = $this->db->fetchAll(
            "SELECT source_type,
                    COUNT(*) AS count,
                    SUM(CASE WHEN currency = 'usdt' THEN 0 ELSE commission_amount END) AS total_irt,
                    SUM(CASE WHEN currency = 'usdt' THEN commission_amount ELSE 0 END) AS total_usdt
             FROM referral_commissions
             WHERE referrer_id = ?
             GROUP BY source_type
             ORDER BY total_irt DESC",
            [$userId]
        ) ?: [];

        // عملکرد ماهانه (۶ ماه اخیر)
        $monthly = $this->db->fetchAll(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS month,
                    SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) AS paid_commissions,
                    SUM(CASE WHEN status <> 'paid' THEN 1 ELSE 0 END) AS pending_commissions,
                    SUM(CASE WHEN currency = 'usdt' THEN 0 ELSE commission_amount END) AS earned_irt,
                    SUM(CASE WHEN currency = 'usdt' THEN commission_amount ELSE 0 END) AS earned_usdt
             FROM referral_commissions
             WHERE referrer_id = ?
               AND created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
             GROUP BY DATE_FORMAT(created_at, '%Y-%m')
             ORDER BY month DESC",
            [$userId]
        ) ?: [];

        return [
            'trend'             => $trend['data'] ?? [],
            'period_days'       => $days,
            'conversion'        => $this->getConversionRate($userId, $days),
            'source_breakdown'  => $sourceBreakdown,
            'monthly'           => $monthly,
        ];
    }

    /**
     * بررسی و اعطای پاداش میلستون‌های تازه‌رسیده به کاربرِ معرف.
     * هر میلستون فقط یک‌بار اعطا می‌شود (referral_user_milestones).
     * @return array<string, mixed>
     */
    public function checkAndAwardMilestones(int $userId): array
    {
        // FIX-R18N (Task 18-N — P1 REVIEW_ROUND18 #15a): kill-switch هم‌سمان سایر
        // مسیرهای پول‌ساز رفرال — کلید خاموش ⇒ هیچ میلستون جدیدی اعطا نمی‌شود؛
        // میلستون‌های قبلاً اعطا شده دست‌نخورده می‌مانند (referral_user_milestones).
        if ($this->referralCommissionsDisabled()) {
            $this->logger->info('referral.commission.switch_off', ['flow' => 'milestones', 'user_id' => $userId]);
            return [
                'awarded' => [],
                'awarded_count' => 0,
                'referral_count' => 0,
                'achieved' => [],
                'skipped' => 'referral_disabled',
            ];
        }

        $awarded = [];
        $newAwarded = [];
        // FIX-R18N (Task 18-N — P1 REVIEW_ROUND18 #15b): آستانهٔ میلستون‌ها روی شمارِ
        // زیرمجموعه‌های «تأییدشده» (email_verified_at ثبت‌شده، بدون حذف) حساب می‌شود
        // نه شمارِ خام ثبت‌نام — ثبت‌نام‌های دورریز دیگر SILVER/GOLD/PLATINUM نمی‌خرند.
        // idempotencyِ رکوردهای referral_user_milestones دست‌نخورده می‌ماند؛ فقط
        // محاسبهٔ reach شدنِ آستانه سخت‌گیرانه‌تر شده است.
        $referralCount = $this->countVerifiedReferredUsers($userId);

        $milestones = $this->db->fetchAll(
            "SELECT * FROM referral_milestones WHERE is_active = 1 ORDER BY threshold_value ASC"
        ) ?: [];

        // میلستون‌هایی که قبلاً اعطا شده‌اند
        $alreadyAwarded = [];
        $rows = $this->db->fetchAll(
            "SELECT milestone_id FROM referral_user_milestones WHERE user_id = ?", [$userId]
        ) ?: [];
        foreach ($rows as $r) {
            $alreadyAwarded[(int)($r->milestone_id ?? 0)] = true;
        }

        foreach ($milestones as $m) {
            $milestoneId = (int)($m->id ?? 0);
            $threshold = (int)($m->threshold_value ?? 0);
            $type = (string)($m->milestone_type ?? 'referrals');
            $reward = (string)($m->reward_amount ?? '0');
            $currency = (string)($m->currency ?? 'irt');

            $achieved = $type === 'referrals' && $referralCount >= $threshold;
            $already = isset($alreadyAwarded[$milestoneId]);

            if ($achieved && !$already && bccomp($reward, '0', 8) > 0) {
                // اهدای پاداش (idempotent با رکورد referral_user_milestones)
                try {
                    $this->db->beginTransaction();
                    $this->commissionModel->createCommission([
                        'referrer_id' => $userId,
                        // FIX-R14 (آیتم ۳ دور ۱۴ — رفع رگرسیون self-referral):
                        // قبلاً referred_user_id = $userId (id خود معرف) ثبت می‌شد؛
                        // یعنی معرف به‌عنوان «معرفی‌شدهٔ خودش» در JOINهایی مثل
                        // rc.referred_user_id = u.id و گزارش‌های زیرمجموعه ظاهر
                        // می‌شد. پاداش میلستون به هیچ معرفی‌شده‌ای تعلق ندارد ⇒
                        // صفر (هم‌الگوی سایر مسیرهای کمیسیونِ بدون معرفی‌شده در
                        // همین سرویس) — createCommission آن را int(0) ذخیره می‌کند
                        // و هیچ JOIN/user-match نمی‌گیرد.
                        'referred_user_id' => 0,
                        'amount' => $reward,
                        'commission_amount' => $reward,
                        'currency' => $currency,
                        'status' => 'paid',
                        'source_type' => 'milestone',
                        'idempotency_key' => "referral_milestone_{$userId}_{$milestoneId}",
                        'context' => json_encode(['milestone_id' => $milestoneId, 'title' => (string)($m->title ?? '')], JSON_UNESCAPED_UNICODE),
                    ]);
                    $this->walletService->depositInTransaction($userId, $reward, $currency, [
                        'type' => 'referral_milestone',
                        'description' => 'پاداش میلستون معرفی: ' . (string)($m->title ?? ''),
                        'idempotency_key' => "referral_milestone_{$userId}_{$milestoneId}",
                    ]);
                    $this->db->query(
                        "INSERT INTO referral_user_milestones (user_id, milestone_id, reward_amount, currency) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE reward_amount = VALUES(reward_amount), currency = VALUES(currency)",
                        [$userId, $milestoneId, $reward, $currency]
                    );
                    $this->db->commit();
                    $awarded[] = (int)$milestoneId;
                    $newAwarded[] = (string)($m->title ?? '') . ' (' . $reward . ' ' . $currency . ')';
                } catch (\Throwable $e) {
                    if ($this->db->inTransaction()) $this->db->rollback();
                    $this->logger->error('referral_milestone_award_failed', [
                        'user_id' => $userId, 'milestone_id' => $milestoneId, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return [
            'awarded' => $newAwarded,
            'awarded_count' => count($newAwarded),
            'referral_count' => $referralCount,
            'achieved' => $this->getUserAchievedMilestones($userId),
        ];
    }

    /**
     * توزیع پاداش ماهانهٔ صدرنشین جدول رفرال.
     *
     * منطق این متد قبلاً در App\Jobs\Referral\DistributeMonthlyReferralRewardsJob بود و آن Job هرگز
     * به چرخهٔ اجرا تزریق نشده بود؛ کرون همین متدِ خالی را صدا می‌زد و عملاً هیچ پاداشی پرداخت نمی‌شد.
     * R90 فاز N-4: این متد حالا واقعاً از کرون اجرا می‌شود (app/Console/Kernel.php — ورودی ماهانهٔ
     * «referral_monthly_bonus»، اول هر ماه) و فاساد بی‌فراخوان مدیریتِ رفرال (حذف‌شده در موج Round 22-A) به‌جای آن prune می‌شود.
     *
     * @return array<string, mixed>
     */
    public function distributeMonthlyRewards(): array
    {
        // R90 فاز N-4 — گیت opt-in: پاداش ماهانه فقط با کلید صریح روشن می‌شود (پیش‌فرض '0' = خاموش).
        // settingFlag در خطای خواندن fail-open به «پیش‌فرض» است و پیش‌فرض '0' یعنی در خطا هم اجرا نمی‌شود
        // (هم‌سمانت با R8) — عکسِ گیت kill-switch که fail-open به «فعال» است چون رفتار میراثی‌اش فعال بود.
        if (!$this->settingFlag('referral_monthly_bonus_enabled', '0')) {
            $this->logger->info('referral.monthly_bonus.switch_off', []);
            return ['success' => true, 'rewarded' => false, 'bonus_percent' => 0.0];
        }

        // R90 فاز N-4 — ایدمپوتنسی ماهانه در خود موتور: کرون ممکن است در یک ماه بیش از یک‌بار برسد؛
        // رکورد دوم outbox با همان کلید idempotency_key ماهانه ساخته نشود (بدون این گارد اجرای دوباره،
        // ردیف تکراری می‌ساخت). دفاع نهایی بر عهدهٔ مصرف‌کنندهٔ wallet.deposit.requested است
        // (transactions.idempotency_key UNIQUE) — این گارد مانع انباشت ردیف pending تکراری است.
        // X366 — کلید و برچسب period به «ماهِ پاداش‌یافته» (ماه قبل) هم‌راستا شد نه ماهِ اجرای کرون:
        // کرون روز اول ماه M برای پنجرهٔ M-1 اجرا می‌شود؛ قبلاً کلید/لاگ Y-m (ماه جاری) بود که با
        // پنجرهٔ واقعی پاداش هم‌خوان نبود. «first day of last month» به‌جای «-1 month» تا
        // سرریز روزِ ماه (مثلاً 31 → ماه بعدی) هرگز برچسب را خراب نکند (روی روز اول هر دو یکسان‌اند).
        $prevMonth = date('Y-m', strtotime('first day of last month'));
        // FIX-CY3-A3 (یافتهٔ ۳ بچ CY3): سازگاری با کلید پیش-CY3 — آن موتور جمعِ مخلوطِ
        // دو ارز را مبنای پاداش می‌گذاشت؛ اگر ماهی با همان منطق قبلاً پاداش گرفته،
        // همان ماه به‌کلی رد می‌شود تا با کلیدهای per-currency دوباره پرداخت نشود.
        $legacyMonthlyKey = 'referral_top_bonus_' . $prevMonth;
        $alreadyRecorded = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM outbox_events
             WHERE event_type = 'wallet.deposit.requested'
               AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.metadata.idempotency_key')) = ?",
            [$legacyMonthlyKey]
        );
        if ($alreadyRecorded > 0) {
            $this->logger->info('referral.monthly_bonus.already_recorded', ['period' => $prevMonth, 'engine' => 'legacy-mixed']);
            return ['success' => true, 'rewarded' => false, 'bonus_percent' => 0.0, 'period' => $prevMonth, 'skipped' => 'already_recorded_legacy'];
        }

        $percentStr = (string)(is_scalar($this->appSettings->get('referral_top_bonus_percent', 5)) ? $this->appSettings->get('referral_top_bonus_percent', 5) : 5);
        $bonusPercent = float_value($percentStr) / 100;

        // FIX-CY3-A3 (یافتهٔ ۳ بچ CY3 — باگ پولی): referral_commissions دو-ارزی است؛
        // موتور قبلی SUM مخلوطِ تومان+تترِ «یک» نفر را در ارز فعال ضرب در درصد می‌کرد
        // و در همان ارز واریز می‌کرد (مبلغ بی‌معنا). حالا صدرنشینِ هر ارز جداگانه تعیین
        // و پاداشش با «همان ارزِ کمیسیون‌های خودش» و کلید idempotency جداگانهٔ
        // referral_top_bonus_{month}_{currency} پرداخت می‌شود.
        $payouts = [];
        $firstPayout = null;
        foreach (['irt', 'usdt'] as $payoutCurrency) {
            $monthlyKey = 'referral_top_bonus_' . $prevMonth . '_' . $payoutCurrency;
            // FIX-R20-A2: پروب LIKE ('%"idempotency_key":"..."%') به تطبیق JSON حساس‌به-فرمت تبدیل شد.
            // payload (نوشتهٔ OutboxService::record → json_encode آرگومان چهارم) کلید را زیر
            // $.metadata.idempotency_key نگه می‌دارد — نه سطح اول. ستون payload از نوع LONGTEXT است
            // و JSON_EXTRACT/JSON_UNQUOTE ماریا‌دی‌بی (MariaDB) روی آن سالم کار می‌کند (sanity-checked).
            $alreadyRecorded = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM outbox_events
                 WHERE event_type = 'wallet.deposit.requested'
                   AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.metadata.idempotency_key')) = ?",
                [$monthlyKey]
            );
            if ($alreadyRecorded > 0) {
                $this->logger->info('referral.monthly_bonus.already_recorded', ['period' => $prevMonth, 'currency' => $payoutCurrency]);
                continue;
            }

            $top = $this->commissionModel->getTopMonthlyReferrer($payoutCurrency);
            if (!$top) {
                continue;
            }

            // float→decimal: مبلغ پاداش با Money/bc از مجموع decimal همان ارز محاسبه می‌شود
            $bonus = \Core\ValueObjects\Money::fromString((string)($top->total ?? '0'))
                ->multiply(bcdiv($percentStr, '100', 8))
                ->getAmount();

            $payout = [
                'user_id'  => (int)$top->id,
                'username' => str_value($top->username ?? ''),
                'amount'   => $bonus,
                'currency' => $payoutCurrency,
                'total_commissions' => str_value($top->total ?? '0'),
                'recorded' => false,
            ];

            // 🛡️ FIX-DEAD-EVENT-REFERRAL-BONUS (P0 — pre-existing): واریز دقیق مبلغ از
            // مسیر استاندارد wallet.deposit.requested با کلید idempotency ماهانه per-currency
            // (هر ماه/هر ارز حداکثر یک بار واریز، حتی با اجرای چندبارهٔ کرون).
            // FIX-OBS-001: نتیجهٔ record() بررسی می‌شود — false یعنی پاداش بدون رویداد
            // outbox؛ استثنا می‌اندازیم تا کرون retry کند.
            if ($this->outboxService === null) {
                $this->logger->warning('referral.outbox_service_unavailable', [
                    'user_id' => (int)$top->id,
                    'currency' => $payoutCurrency,
                    'note'    => 'monthly leaderboard bonus event was NOT recorded',
                ]);
            } else {
                $recorded = $this->outboxService->record('wallet', (int)$top->id, 'wallet.deposit.requested', [
                    'user_id'   => (int)$top->id,
                    'amount'    => $bonus,
                    'currency'  => $payoutCurrency,
                    'metadata'  => [
                        'type'           => 'referral_leaderboard_bonus',
                        'description'    => 'پاداش صدرنشین جدول رفرال (ماهانه)',
                        'idempotency_key' => $monthlyKey,
                    ],
                ]);
                if (!$recorded) {
                    $this->logger->critical('referral.outbox_record_failed', [
                        'user_id' => (int)$top->id,
                        'period'  => $prevMonth,
                        'currency' => $payoutCurrency,
                    ]);
                    throw new \RuntimeException('ثبت رویداد outbox پاداش رفرال ناموفق بود؛ پرداخت این کاربر باید retry شود.');
                }
                $payout['recorded'] = true;
            }

            // FIX-R89-MONTHLOG — ثبت لاگ فعالیت «monthly_reward» برای هر گیرندهٔ پاداش
            // (best-effort؛ پس از رکورد outbox واریز — شکست لاگ هرگز مانع پاداش نمی‌شود)
            \App\Models\ReferralActivityLog::log((int)$top->id, 'monthly_reward', null, [
                'amount'        => $bonus,
                'currency'      => $payoutCurrency,
                'period'        => $prevMonth,
                'bonus_percent' => $bonusPercent,
                'total_commissions' => str_value($top->total ?? '0'),
            ], $this->db, $this->logger);

            $payouts[] = $payout;
            if ($firstPayout === null) {
                $firstPayout = $payout;
            }
        }

        // کلیدهای legacy (rewarded/user_id/amount/currency) برای مصرف‌کنندهٔ کرون
        // (Console/Kernel.php) حفظ شد؛ rewarded = حداقل یک صدرنشین پیدا و پرداخت شد.
        return [
            'success' => true,
            'rewarded' => $firstPayout !== null,
            'user_id' => $firstPayout['user_id'] ?? null,
            'amount' => $firstPayout['amount'] ?? null,
            'currency' => $firstPayout['currency'] ?? null,
            'bonus_percent' => $bonusPercent,
            'period' => $prevMonth,
            'payouts' => $payouts,
        ];
    }

    /**
     * @return array{
     *   success:bool,
     *   payouts:array<int,array{user_id:int,amount:string,duplicate?:bool}>,
     *   skipped?:string,
     *   message?:string
     * }
     */
    public function processMultiTierCommissions(int $userId, string|float|int $amount, string $currency): array
    {
        $amountStr = (string)$amount;

        // H-05 (پرداخت نادرست): مبنای پرداخت دیگر جعل نمی‌شود. پیش‌تر مقدار <0.01
        // با «1000.00» جایگزین می‌شد و چون داشبورد این متد را با amount=0 صدا می‌زد،
        // روی هر بارگذاری کمیسیون واقعی روی مبلغ ساختگی پرداخت می‌شد.
        if (!is_numeric($amountStr) || bccomp($amountStr, '0', 8) <= 0) {
            return ['success' => true, 'payouts' => [], 'skipped' => 'non_positive_amount'];
        }

        $user = $this->userModel->findById($userId);
        if (!$user || empty($user->referred_by)) {
            return ['success' => true, 'payouts' => []];
        }

        // ساخت زنجیرهٔ سطوح (حداکثر ۳ سطح) با نرخ هر سطح، پیش از ورود به تراکنش.
        /** @var list<array{level:int,user_id:int,ratio:string}> $tiers */
        $tiers = [];
        // R9 راند ۸۸ — نرخ هر سطح از تنظیمات خوانده می‌شود (referral_multitier_lN_percent؛ ۵ = ۵٪)
        // — پیش‌تر هاردکد بود؛ در پیش‌فرض‌ها (۵/۲/۱) رفتار دقیقاً مثل قبل است.
        $ratios = [
            1 => bcdiv($this->multiTierPercent(1), '100', 8),
            2 => bcdiv($this->multiTierPercent(2), '100', 8),
            3 => bcdiv($this->multiTierPercent(3), '100', 8),
        ];
        $chainUser = $user;
        for ($level = 1; $level <= 3; $level++) {
            if (!$chainUser || empty($chainUser->referred_by)) {
                break;
            }
            $payeeId = (int)$chainUser->referred_by;
            $tiers[] = ['level' => $level, 'user_id' => $payeeId, 'ratio' => $ratios[$level]];
            $chainUser = $this->userModel->findById($payeeId);
        }

        if ($tiers === []) {
            return ['success' => true, 'payouts' => []];
        }

        try {
            $payouts = $this->transactionWrapper->runWithRetry(function () use ($userId, $amountStr, $currency, $tiers) {
                $result = [];
                $paidUserIds = []; // جلوگیری از پرداخت به یک کاربر در چند سطح (زنجیرهٔ معیوب/حلقه)

                foreach ($tiers as $tier) {
                    $level = (int)$tier['level'];
                    $payeeId = (int)$tier['user_id'];

                    // H-05 گاردهای «پرداخت نادرست»: گیرندهٔ نامعتبر/خودِ کاربر،
                    // کاربری که در سطح بالاتر پرداخت گرفته، و زنجیرهٔ حلقوی.
                    if ($payeeId <= 0 || $payeeId === $userId) {
                        continue;
                    }
                    if (isset($paidUserIds[$payeeId])) {
                        continue;
                    }
                    if ($this->detectCircularReferral($userId, $payeeId)) {
                        continue;
                    }

                    $tierAmount = bcmul($amountStr, $tier['ratio'], 2);
                    if (bccomp($tierAmount, '0', 8) <= 0) {
                        continue;
                    }

                    $idempotencyKey = hash('sha256', "ref_multi|{$userId}|{$payeeId}|{$level}|{$amountStr}|{$currency}");

                    // قفل ردیف گیرنده تا هم‌زمانی سریالایز شود (هم‌راستا با processCommission).
                    // FIX-F19-06: خوان قفلی حالا status/deleted_at را هم برمی‌گرداند —
                    // گیرندهٔ بن/تعلیق/حذف‌شدهٔ هر سطح (حتی اگر زنجیرهٔ بیرون از
                    // تراکنش هنوز او را معرفی کرده باشد) در همان سطح skip می‌شود و
                    // بقیهٔ سطوح زنجیره مستقل پرداخت می‌شوند. بنِ هم‌زمانِ ادمین روی
                    // همان ردیف سریالایز می‌شود؛ تصمیم بر پایهٔ وضعیتِ زیر قفل است،
                    // نه snapshotِ بی‌قفلِ زمان ساخت زنجیره.
                    $payeeRow = $this->db->fetch(
                        "SELECT id, status, deleted_at FROM users WHERE id = ? FOR UPDATE",
                        [$payeeId]
                    );
                    $payeeStatus = is_object($payeeRow) ? strtolower(trim((string)($payeeRow->status ?? ''))) : '';
                    if (!$payeeRow
                        || in_array($payeeStatus, ['banned', 'suspended', 'deleted'], true)
                        || !empty($payeeRow->deleted_at)) {
                        $this->logger->warning('referral.multi_tier.payee_blocked', [
                            'user_id'      => $userId,
                            'level'        => $level,
                            'payee_id'     => $payeeId,
                            'payee_status' => $payeeStatus !== '' ? $payeeStatus : 'missing',
                        ]);
                        $result[$level] = ['user_id' => $payeeId, 'amount' => '0.00', 'skipped' => 'payee_blocked'];
                        $paidUserIds[$payeeId] = true;
                        continue;
                    }

                    // پیش‌بررسی idempotency (مسیر سریع)؛ گاردِ اتمیک نهایی، UNIQUE(idempotency_key) است.
                    if ($this->commissionModel->findByIdempotencyKey($idempotencyKey)) {
                        $result[$level] = ['user_id' => $payeeId, 'amount' => $tierAmount, 'duplicate' => true];
                        $paidUserIds[$payeeId] = true;
                        continue;
                    }

                    // H-05 (تکرار): ابتدا رکورد کمیسیون (گاردِ اتمیک با UNIQUE) و سپس واریز —
                    // دقیقاً هم‌راستا با processCommission. اگر ثبت کمیسیون ناموفق بود (رقابت روی UNIQUE)،
                    // از واریز این سطح صرف‌نظر می‌شود تا double-deposit رخ ندهد.
                    $created = $this->commissionModel->createCommission([
                        'referrer_id' => $payeeId, 'referred_user_id' => $userId, 'amount' => $amountStr,
                        'commission_amount' => $tierAmount, 'currency' => $currency, 'status' => 'paid',
                        'source_type' => "multi_tier_level_{$level}", 'idempotency_key' => $idempotencyKey,
                        'context' => json_encode(['level' => $level], JSON_UNESCAPED_UNICODE),
                    ]);
                    if ($created === null) {
                        continue;
                    }

                    $this->walletService->depositInTransaction($payeeId, $tierAmount, $currency, [
                        'type' => 'referral_multi_tier', 'level' => $level, 'idempotency_key' => $idempotencyKey,
                    ]);

                    $result[$level] = ['user_id' => $payeeId, 'amount' => $tierAmount];
                    $paidUserIds[$payeeId] = true;
                }

                return $result;
            });

            // FIX-R89-MTLOG — برای هر پارداشت موفقِ سطح، یک ردیف «commission» پس از
            // کامِیت تراکنش ثبت می‌شود (عمداً بیرون از runWithRetry: لاگ روی همان
            // کانکشن داخل تراکنش، با rollback چفت می‌شود و ردیفِ لاگِ «پرداخت‌شده»
            // برای پرداختی که رول‌بک شده می‌ساخت؛ همچنین شکست لاگ نباید پول را بگیرد).
            // سطحِ duplicate لاگ نمی‌شود (پرداخت جدیدی رخ نداده — هم‌قرارداد مسیر قدیمی).
            foreach ($payouts as $mtLevel => $mtPayout) {
                // FIX-F19-06: سطحِ skipped (گیرندهٔ بن/تعلیق/حذف‌شده) پرداختی ندارد —
                // ردیف لاگ «commission» نمی‌گیرد (هم‌خانوادهٔ شاخهٔ duplicate).
                if (!empty($mtPayout['duplicate']) || !empty($mtPayout['skipped'])) {
                    continue;
                }
                \App\Models\ReferralActivityLog::log((int)($mtPayout['user_id'] ?? 0), 'commission', null, [
                    'level'       => (int)$mtLevel,
                    'source_type' => 'multi_tier_level_' . (int)$mtLevel,
                    'amount'      => str_value($mtPayout['amount'] ?? '0'),
                    'currency'    => $currency,
                ], $this->db, $this->logger);
            }

            return ['success' => true, 'payouts' => $payouts];
        } catch (\Throwable $e) {
            $this->logger->error('referral_multi_tier_error', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => $e->getMessage(), 'payouts' => []];
        }
    }

    /** @return array<string, string> */
    public function getSourceTypes(): array
    {
        return ['influencer' => 'اینفلوئنسر', 'vitrine' => 'ویترین', 'custom_task' => 'تسک تعاملی', 'lottery' => 'قرعه‌کشی'];
    }

    /** @param array<string, mixed> $settings */
    public function saveSettings(array $settings): bool
    {
        // FIX-X353 راند ۸۸ — نوشتن به system_settings (جدول زنده) به‌جای settings مرده.
        // پیش‌تر همهٔ کلیدهای فرم ادمین در جدول legacy «settings» می‌نشت که هیچ
        // خواننده‌ای ندارد (AppSettings/Setting از system_settings می‌خوانند) →
        // کل فرم تنظیمات رفرال یک no-op خاموش بود. جدول legacy حذف نمی‌شود؛
        // فقط نوشتنِ این مسیر به آن متوقف می‌شود.
        foreach ((array)$settings as $k => $v) {
            $key = str_value($k);
            $value = is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
            // متادیتای group/type از کاتالوگ (X309) تا رکورد جدید در تب درست پنل دیده شود
            $meta = SettingsCatalog::metaFor($key);
            $this->db->execute(
                "INSERT INTO system_settings (`key`, `value`, `group`, `type`, `is_public`, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 0, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = NOW()",
                [$key, (string)$value, $meta['group'] ?? 'referral', $meta['type'] ?? 'string']
            );
        }
        // ابطال کش تنظیمات (AppSettings::CACHE_KEY = system:settings:v2 + مموی پردازه)
        // تا مقدار تازه بلافاصله — هم در همین پردازه هم در سرور — دیده شود.
        $this->appSettings->clearCache();

        // FIX-R89-SETLOG — لاگ فعالیت «settings_updated» با user_id ادمینِ کنشگر؛
        // منبعِ شناسه دقیقاً همان منبع requireAdminId ادمین (user_id() از سشن) است —
        // سرویس سشن-تزریقی ندارد و امضای متد عمداً تغییر نمی‌کند؛ در مسیر CLI/کرون
        // که سشن نیست ۰ ثبت می‌شود (کنشگر نامشخص). best-effort پس از نوشتن موفق.
        $writtenKeys = array_values(array_map('strval', array_keys((array)$settings)));
        \App\Models\ReferralActivityLog::log((int)(user_id() ?? 0), 'settings_updated', null, [
            'keys'  => $writtenKeys,
            'count' => count($writtenKeys),
        ], $this->db, $this->logger);

        return true;
    }

    /**
     * لغو کمیسیون (فقط pending) — F-19-02 (گزارش بخش ۱۹):
     * UPDATE شرطی «WHERE id=? AND status='pending'» از قبل CAS بود؛ با افزودن
     * وضعیت 'processing' به چرخهٔ پرداخت دسته‌ای (batchPay) این CAS دقیقاً همان
     * گذارِ مشترک است که گزارش خواست: ردیفی که batchPay روی آن گذارِ
     * pending→processing را زده، دیگر قابل لغو نیست (affected=0 ⇒ کنترلر 422
     * «فقط کمیسیون‌های در انتظار قابل لغو هستند» برمی‌گرداند) و payment-دارِ
     * همان ردیف بدون تعارض به پایان می‌رسد — دو مسیر هرگز روی یک ردیف
     * هم‌زمان پیروز نمی‌شوند و status با wallet واگرا نمی‌شود.
     */
    public function cancelCommission(int $id, string $reason): bool
    {
        $affected = $this->db->execute("UPDATE referral_commissions SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND status = 'pending'", [$id]);
        return $affected > 0;
    }

    /** @return array<string, mixed> */
    public function batchPay(string $currency): array
    {
        // FIX-X29 (X26-پترن): ReferralController روی $results['locked'] گارد 409 داشت
        // ولی این متد هرگز کلید 'locked' را برنمی‌گرداند (گارد مرده) → دو اجرای
        // هم‌زمان روی همان commissions ممکن بود. قفل واقعی NX/TTL (الگوی
        // ScoresDecayCommand) اضافه شد؛ در اشغال بودن 'locked'=>true برگردانده می‌شود.
        $redis = null; $lockKey = null;
        try {
            $redis = cache()->redis();
            if ($redis) {
                $lockKey = cache()->redisKey('referral:batch_pay:' . strtolower($currency) . ':lock');
                if (!$redis->set($lockKey, '1', ['nx', 'ex' => 300])) {
                    return ['success' => 0, 'failed' => 0, 'skipped' => 0, 'locked' => true];
                }
            }
        } catch (\Throwable $e) {
            // FIX-R36-W3 (F-A6b-12): the fail-open fallback here is by design (the per-row
            // bp_{id} wallet idempotency still prevents double payment), but it must never be
            // SILENT — without a log line an operator cannot tell a lock-less batch run apart
            // from a locked one when auditing double-execution reports.
            $this->logger->warning('referral.batch_pay.lock_unavailable', [
                'currency' => $currency,
                'error'    => $e->getMessage(),
            ]);
            $redis = null; $lockKey = null; // fail-open
        }

        try {
            // FIX-R18N (Task 18-N — P0 REVIEW_ROUND18 #2): ردیف‌های pendingِ مسیر
            // OAuth (recordPendingReferralRewardForVerifiedUser) که context JSON آن‌ها
            // holding='oauth_first_task' دارد، «ضد-فارمینگ هلد» هستند و هرگز نباید
            // با پرداختِ دسته‌ای ادمین دور زده شوند — اعتبارشان فقط از قلابِ
            // «اولین تسک کامل‌شده» (creditPendingReferralRewardOnFirstTask) با گیتِ
            // ReferralAntiFarmingGate::guardRewardCredit مجاز است.
            // context ستون JSON است؛ فیلتر با LIKE روی مارکر یکتای holding (تولید
            // فقط توسط همین سرویس؛ collation حساس به حالت نیست) + شمارش ردیف‌های
            // حذف‌شده برای لاگ/گزارش.
            //
            // ── F-19-02 (گزارش بخش ۱۹) — بازپذیری ردیف‌های گیرکرده ─────────────
            // علاوه بر pending، ردیف‌هایی که در 'processing' گیر کرده‌اند
            // (کرش بین claim و mark-paid) و از fence ۳۰ دقیقه گذرانده‌اند هم
            // کاندیدا می‌شوند — کلید idempotency پایدار bp_{id} تضمین می‌کند
            // واریزِ دوباره روی چنین ردیفی replay بی‌پرداختِ همان نتیجهٔ قبلی
            // است (ردیف سرانجام paid می‌شود) یا واریزِ واقعیِ هنوز‌انجام‌نشده.
            // fence ۳۰ دقیقه بسیار بلندتر از قفل Redis بچ (300s) است تا ردیفِ
            // بچِ زنده هرگز دوبار claim نشود. updated_at IS NULL پوشش ردیف‌های
            // legacy است که ستون بعداً به جدول اضافه شد و هرگز touch نشدند.
            $excludedHold = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM referral_commissions
                 WHERE status = 'pending' AND currency = ?
                   AND context LIKE '%oauth_first_task%'",
                [$currency]
            );
            $commissions = $this->db->fetchAll(
                "SELECT * FROM referral_commissions
                 WHERE currency = ?
                   AND (context IS NULL OR context NOT LIKE '%oauth_first_task%')
                   AND (
                        status = 'pending'
                        OR (status = 'processing' AND (updated_at IS NULL OR updated_at < NOW() - INTERVAL 30 MINUTE))
                   )",
                [$currency]
            );
            if ($excludedHold > 0) {
                $this->logger->info('referral.batch_pay.excluded_anti_fraud_hold', [
                    'currency'       => $currency,
                    'excluded_count' => $excludedHold,
                    'reason'         => 'oauth_first_task_holding',
                ]);
            }
            $success = 0; $failed = 0; $skipped = 0;
            /** @var list<array{id:int,status:string,reason?:string,transaction_id?:string}> $rows */
            $rows = [];
            foreach ($commissions as $c) {
                // 🔐 M-22 FIX: use the stable per-commission id as the idempotency key. Appending
                // uniqid() made the key non-deterministic, so a retried batchPay could pay the same
                // commission twice. The commission row id is unique and stable across retries.
                $idempotencyKey = "bp_{$c->id}";

                // FIX-X330 راند ۸۴: batchPay قبلاً هر ردیف pending را از مسیر processCommission
                // عبور می‌داد که (۱) به‌جای commission_amountِ ذخیره‌شده، درصدِ
                // referral_commission_percent را دوباره روی amount پایه اعمال می‌کرد
                // (پرداختِ ناهم‌مبلغ برای ردیف‌های از پیش محاسبه‌شده) و (۲) وقتی
                // processCommission به‌دلیل کلید تکراری bp_{id} یا هر خروجی دیگر
                // موفق نمی‌شد، باز هم ردیف را «paid» (paid_at=NOW) علامت می‌زد
                // («پرداخت‌شده بدون پرداخت»).
                // اکنون واریزِ مستقیم و دقیقِ مبلغِ ذخیره‌شده از مسیر استاندارد
                // WalletService::deposit با کلید ایدمپوتنت bp_{id} انجام می‌شود:
                //   - ردیف فقط وقتی paid می‌شود که واریزِ همین اجرا موفق باشد یا
                //     نتیجه، replay ایدمپوتنتِ همان کلید باشد (اثبات اعتبار قبلی)؛
                //   - هر خروجی دیگر (استثنا / تداخل کلید بین‌کاربری fail-closed /
                //     ردِ واریز) ردیف را pending نگه می‌دارد و failure شمرده می‌شود؛
                //   - try/catch سطردرصدی است تا یک ردیف خراب کل بچ را نشکند.
                $amount = str_value($c->commission_amount ?? '0');
                $rowCurrency = strtolower(str_value($c->currency ?? $currency));

                // ── F-19-02 (گزارش بخش ۱۹) — claim اتمیک پیش از واریز ──────────
                // گذار شرطی اتمیک: pending → processing (یا بازپذیری processingِ
                // گیرکرده از پشت fence). فقط اگر همین UPDATE دقیقاً یک ردیف را
                // تغییر داد، واریز انجام می‌شود؛ در غیر این صورت ردیف در همین
                // لحظه توسط مسیر دیگری (لغوی ادمین / بچ موازی) برداشته شده و
                // skip می‌شود — race لغو/پرداخت که قبلاً به UPDATE بی‌شرطِ
                // «WHERE id=?» ختم می‌شد (پرداختِ کمیسیونِ لغوشده + واگرایی
                // status/wallet) بسته است. cancelCommission از سمت خودش روی همان
                // گذار CAS می‌کند (شرط status='pending' آن ردیف processing را
                // رد می‌کند ⇒ ادمین 422 می‌گیرد و دوباره تلاش می‌کند).
                $claimed = (int)$this->db->execute(
                    "UPDATE referral_commissions
                     SET status = 'processing', updated_at = NOW()
                     WHERE id = ?
                       AND (
                            status = 'pending'
                            OR (status = 'processing' AND (updated_at IS NULL OR updated_at < NOW() - INTERVAL 30 MINUTE))
                       )",
                    [$c->id]
                );
                if ($claimed !== 1) {
                    $skipped++;
                    $rows[] = ['id' => (int)$c->id, 'status' => 'skipped', 'reason' => 'not_claimable_pending_transition_lost'];
                    $this->logger->info('referral.batch_pay.row_claim_lost', [
                        'commission_id' => (int)$c->id,
                        'row_status'    => str_value($c->status ?? ''),
                    ]);
                    continue;
                }

                try {
                    if (!is_numeric($amount) || bccomp($amount, '0', 8) <= 0) {
                        // واریز انجام نشد ⇒ ردیف باید به pending برگردد (نه ماندن در processing)
                        $this->db->execute(
                            "UPDATE referral_commissions SET status = 'pending', updated_at = NOW() WHERE id = ? AND status = 'processing'",
                            [$c->id]
                        );
                        $failed++;
                        $rows[] = ['id' => (int)$c->id, 'status' => 'failed', 'reason' => 'invalid_commission_amount'];
                        continue;
                    }

                    $res = $this->walletService->deposit((int)$c->referrer_id, $amount, $rowCurrency, [
                        'type'            => 'referral_commission',
                        'description'     => 'پرداخت دسته‌ای کمیسیون معرفی #' . (int)$c->id,
                        'ref_id'          => str_value($c->id),
                        'ref_type'        => 'referral_commission',
                        'idempotency_key' => $idempotencyKey,
                    ]);

                    if (!empty($res['success'])) {
                        // واریز موفق این اجرا، یا replay ایدمپوتنت همان کلید bp_{id} → ردیف paid می‌شود
                        // (گذار شرطی از processing — CAS با وضعیتی که فقط خودِ این بچ نوشته است)
                        $this->db->execute(
                            "UPDATE referral_commissions SET status = 'paid', paid_at = NOW(), updated_at = NOW() WHERE id = ? AND status = 'processing'",
                            [$c->id]
                        );
                        $success++;
                        $rows[] = ['id' => (int)$c->id, 'status' => 'paid', 'transaction_id' => str_value($res['transaction_id'] ?? '')];
                    } else {
                        // بدون واریز → ردیف باید pending بماند (ممنوع: paid بدون پرداخت)
                        // و از processing نیز خارج شود تا بچ/لغوی بعدی قابل‌برداشت باشد
                        $this->db->execute(
                            "UPDATE referral_commissions SET status = 'pending', updated_at = NOW() WHERE id = ? AND status = 'processing'",
                            [$c->id]
                        );
                        $failed++;
                        $rows[] = ['id' => (int)$c->id, 'status' => 'failed', 'reason' => str_value($res['error'] ?? $res['message'] ?? 'deposit_rejected')];
                    }
                } catch (\Throwable $rowError) {
                    // یک ردیف خراب کل بچ را نمی‌شکند؛ ردیف به pending برمی‌گردد و در گزارش می‌آید
                    // (واریزِ احتمالاً commit شده با کلید bp_{id} در تلاش بعدی replay می‌شود)
                    try {
                        $this->db->execute(
                            "UPDATE referral_commissions SET status = 'pending', updated_at = NOW() WHERE id = ? AND status = 'processing'",
                            [$c->id]
                        );
                    } catch (\Throwable $revertError) {
                        // برگشت به pending هم شکست خورد ⇒ ردیف در processing می‌ماند و
                        // از پشت fence ۳۰ دقیقه توسط بچ بعدی بازپذیرنده است — لاگ حیاتی
                        $this->logger->error('referral.batch_pay.row_revert_failed', [
                            'commission_id' => (int)$c->id,
                            'error'         => $revertError->getMessage(),
                        ]);
                    }
                    $failed++;
                    $rows[] = ['id' => (int)$c->id, 'status' => 'failed', 'reason' => str_value($rowError->getMessage())];
                    $this->logger->error('referral.batch_pay.row_failed', [
                        'commission_id' => (int)$c->id,
                        'referrer_id'   => (int)$c->referrer_id,
                        'error'         => $rowError->getMessage(),
                    ]);
                }
            }
            return ['success' => $success, 'failed' => $failed, 'skipped' => $skipped, 'excluded_anti_fraud_hold' => $excludedHold, 'rows' => $rows];
        } finally {
            if ($redis && $lockKey) {
                try { $redis->del($lockKey); } catch (\Throwable $ignore) {}
            }
        }
    }
}
