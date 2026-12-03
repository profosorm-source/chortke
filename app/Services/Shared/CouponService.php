<?php

declare(strict_types=1);

namespace App\Services\Shared;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Contracts\LoggerInterface;
use Core\Database;

/**
 * CouponService - سرویس اشتراکی مدیریت کوپن و تخفیف‌ها
 *
 * این سرویس جایگزین App\Services\CouponService شده است.
 */
class CouponService
{
    private \Core\TransactionWrapper $transactionWrapper;
    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private Coupon $couponModel;
    private CouponRedemption $redemptionModel;
    /** 🛡️ FIX-EV-5 (S21): کانال رسمی انتشار رویدادهای دامنه (اختیاری — fail-safe) */
    private ?\App\Contracts\OutboxServiceInterface $outbox;

    /**
     * Centralized toObject (root-cause normalization for DB results).
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }

    public function __construct(
        \Core\TransactionWrapper $transactionWrapper,
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        Coupon $couponModel,
        CouponRedemption $redemptionModel,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {        $this->transactionWrapper = $transactionWrapper;
        $this->db = $db;
        $this->logger = $logger;
        $this->couponModel = $couponModel;
        $this->redemptionModel = $redemptionModel;
        $this->outbox = $outbox;
    }

    private function getTransactionWrapper(): \Core\TransactionWrapper
    {
        return $this->transactionWrapper;
    }

    private function isCouponActive(\stdClass $c): bool
    {
        if (empty($c->active)) return false;
        $now = date('Y-m-d H:i:s');
        if (!empty($c->start_date) && $c->start_date > $now) return false;
        if (!empty($c->end_date) && $c->end_date < $now) return false;
        if (!empty($c->usage_limit) && $c->usage_limit > 0 && $c->usage_count >= $c->usage_limit) return false;
        return true;
    }

    /**
     * مقیاس اعشاری بر اساس واحد پول (فیات=4، کریپتو=8).
     * W4-D: واحد کانونی پلتفرم تومان (IRT) است؛ 'irr'/'rial' فقط برچسب‌های
     * legacy نرمال‌نشده‌اند که همان قرارداد فیات (scale 4) را می‌گیرند —
     * مبلغ هرگز در این سرویس بازمقیاس نمی‌شود.
     */
    private function scaleForCurrency(string $currency): int
    {
        return in_array(strtolower($currency), ['irt', 'irr', 'rial', 'toman'], true) ? 4 : 8;
    }

    /**
     * محاسبهٔ دقیقِ تخفیف و مبلغ نهایی با bcmath (بدون float).
     *
     * @return array{discount: string, final: string}
     */
    private function computeDiscount(\stdClass $coupon, string $amount, string $currency): array
    {
        $scale = $this->scaleForCurrency($currency);
        $value = str_value($coupon->value ?? 0);
        if (!is_numeric($value) || !is_numeric($amount)) {
            return ['discount' => '0', 'final' => is_numeric($amount) ? $amount : '0'];
        }

        if (($coupon->type ?? '') === 'percent') {
            // FIX-R36-W2-F (F-A15-01): دفاع در عمق سمت سرویس — درصدِ بالای ۱۰۰
            // (دادهٔ legacy یا مسیر نویسندهٔ آینده) به ۱۰۰ کلمپ می‌شود؛ کوپن‌های
            // مبلغِ ثابت (fixed) از این شاخه عبور نمی‌کنند و min(value, amount)
            // خودشان را دارند.
            if (bccomp($value, '100', $scale) > 0) {
                $value = '100';
            }
            $discount = bcdiv(bcmul($amount, $value, $scale + 2), '100', $scale);
            $maxDiscount = str_value($coupon->max_discount ?? 0);
            if (is_numeric($maxDiscount)
                && bccomp($maxDiscount, '0', $scale) > 0
                && bccomp($discount, $maxDiscount, $scale) > 0
            ) {
                $discount = $maxDiscount;
            }
            // تخفیف هرگز نباید از خودِ مبلغ خرید بیشتر شود (discount > amount =
            // خریدِ رایگان حتی با درصدِ ≤۱۰۰ و max_discount گمراه‌کننده).
            if (bccomp($discount, $amount, $scale) > 0) {
                $discount = $amount;
            }
        } else {
            // مبلغ ثابت: تخفیف = min(value, amount)
            $discount = bccomp($value, $amount, $scale) < 0 ? $value : $amount;
        }

        // FIX-R36-W2-F1 (F-A15-01): تخفیف منفی (دادهٔ legacy در ستون SIGNED
        // decimal(24,4) یا مسیر نویسندهٔ آینده) یعنی افزایش مبلغ خرید — ناممکنِ
        // منطقی؛ هر دو شاخه کلمپ می‌شوند.
        if (bccomp($discount, '0', $scale) < 0) {
            $discount = '0';
        }

        $final = bcsub($amount, $discount, $scale);
        if (bccomp($final, '0', $scale) < 0) {
            $final = '0';
        }

        return ['discount' => $discount, 'final' => $final];
    }

    /**
     * مقایسهٔ دو مبلغ با تلورانس (برای اعتبارسنجی توکن).
     */
    private function amountsDiffer(mixed $a, mixed $b, string $tolerance = '0.01'): bool
    {
        $as = str_value($a);
        $bs = str_value($b);
        if (!is_numeric($as) || !is_numeric($bs)) {
            return true;
        }
        $diff = bcsub($as, $bs, 8);
        if (str_starts_with($diff, '-')) {
            $diff = substr($diff, 1);
        }
        return bccomp($diff, $tolerance, 8) > 0;
    }

    /**
     * اعتبارسنجی و محاسبه تخفیف
     */
    /**
     * @return array{valid:false,error:string}|array{
     *   valid:true,coupon_id:int,coupon_code:string,original_amount:string|int|float,
     *   discount_amount:string,final_amount:string,currency:string,validation_token:string
     * }
     */
    public function validateAndCalculate(
        string $code,
        string|int|float $amount,
        string $currency,
        int $userId,
        string $applicableTo = 'all'
    ): array {
        $amountStr = (string)$amount;
        $coupon = $this->couponModel->findByCode($code);

        if (!$coupon) {
            return ['valid' => false, 'error' => 'کد تخفیف معتبر نیست'];
        }

        if (!$this->isCouponActive($coupon)) {
            return ['valid' => false, 'error' => 'کد تخفیف منقضی شده یا غیرفعال است'];
        }

        // Double-check usage limit explicitly to safeguard validation context
        if ($coupon->usage_limit !== null && $coupon->usage_limit > 0 && $coupon->usage_count >= $coupon->usage_limit) {
            return ['valid' => false, 'error' => 'ظرفیت استفاده از این کد تخفیف به پایان رسیده است.'];
        }

        if ($coupon->applicable_to !== 'all' && $coupon->applicable_to !== $applicableTo) {
            return ['valid' => false, 'error' => 'این کد تخفیف برای این نوع عملیات قابل استفاده نیست'];
        }

        // FIX-CY3-A6 (یافتهٔ ۶ بچ CY3 — باگ پولی): گارد ناهم‌ارزی — ارزشِ کوپن
        // مبلغ‌ثابت، حداقل خرید و سقف تخفیف همگی در «ارز کوپن» تعریف شده‌اند؛
        // اعمالشان روی خریدِ ارز دیگر یعنی کسر بی‌معنا (مثلاً ۱۰۰ تتر از خرید
        // تومانی). کوپن فقط روی خریدِ هم‌ارز معتبر است (کوپن‌های درصدی هم min/
        // max دو-ارزی دارند ⇒ همان قاعده).
        $couponCurrency = strtolower(str_value($coupon->currency ?? 'irt'));
        if ($couponCurrency !== 'irt' && $couponCurrency !== 'usdt') {
            $couponCurrency = 'irt';
        }
        if ($couponCurrency !== strtolower($currency)) {
            return ['valid' => false, 'error' => sprintf(
                'این کد تخفیف فقط برای خریدهای %s قابل استفاده است',
                $couponCurrency === 'usdt' ? 'تتری' : 'تومانی'
            )];
        }

        if ($coupon->min_purchase !== null
            && bccomp(str_value($coupon->min_purchase), '0', 4) > 0
            && bccomp($amountStr, str_value($coupon->min_purchase), 4) < 0
        ) {
            return ['valid' => false, 'error' => sprintf('مبلغ خرید باید حداقل %s باشد', number_format((float)$coupon->min_purchase))];
        }

        if ($this->redemptionModel->hasUserUsedCoupon($userId, $coupon->id)) {
            return ['valid' => false, 'error' => 'شما قبلاً از این کد تخفیف استفاده کرده‌اید'];
        }

        $calc = $this->computeDiscount($coupon, $amountStr, $currency);
        $discount = $calc['discount'];
        $finalAmount = $calc['final'];
        $couponId = int_value($coupon->id ?? 0);
        $couponCode = str_value($coupon->code ?? '');
        if ($couponId <= 0 || $couponCode === '') {
            throw new \UnexpectedValueException('Coupon model returned an invalid identity.');
        }

        // H-C2 Fix: Generate temporary validation token cached for 15 minutes to guarantee checkout integrity
        $validationToken = bin2hex(random_bytes(16));
        $cacheKey = "coupon_val_token_{$userId}_{$validationToken}";
        $cacheData = [
            'coupon_id' => $couponId,
            'coupon_code' => $couponCode,
            'original_amount' => $amount,
            'discount_amount' => $discount,
            'final_amount' => $finalAmount,
            'currency' => $currency
        ];
        cache()->put($cacheKey, $cacheData, 15);

        return [
            'valid' => true,
            'coupon_id' => $couponId,
            'coupon_code' => $couponCode,
            'original_amount' => $amount,
            'discount_amount' => $discount,
            'final_amount' => $finalAmount,
            'currency' => $currency,
            'validation_token' => $validationToken
        ];
    }

    /**
     * ثبت مصرف کوپن
     *
     * 🛡️ FIX-10a-F4 (R10 audit P2): مصرفِ نهایی دیگر فقط «قفل + سقف ظرفیت» نیست —
     * اعتبارسنجیِ کامل در لحظهٔ مصرف و درونِ همان تراکنشِ قفل‌دار انجام می‌شود:
     * فعال‌بودن/بازهٔ زمانی (isCouponActive)، applicability (اگر $applicableTo پاس شود)
     * و min_purchase. همچنین تخفیفِ اعمالی با تخفیفِ تازه‌محاسبه‌شدهٔ تحتِ قفل مقایسه
     * می‌شود: اگر تخفیفِ درخواستی بیش از سقفِ مجازِ فعلیِ کوپن باشد (کوپن بین preview
     * و redeem ویرایش/غیرفعال/منقضی شده)، InvalidStateException → rollback کاملِ
     * سفارش/کمپین (fail-closed؛ کاربر مجدداً اعتبارسنجی می‌کند). پیش از این، یک
     * preview معتبر تا پایانِ TTL توکن (۱۵ دقیقه) قابلِ مصرف بود حتی اگر کوپن در
     * فاصله‌اش غیرفعال/منقضی شده باشد.
     *
     * @param string|null $applicableTo محدودهٔ کاربرد ('story_order'، 'ads_campaign' و …)؛
     *                                  null = بررسی applicability انجام نمی‌شود (سازگاریِ رو به عقب)
     */
    public function redeem(
        int $couponId,
        int $userId,
        string $originalAmount,
        string $discountAmount,
        string $finalAmount,
        string $currency,
        string $entityType,
        ?int $entityId = null,
        ?string $validationToken = null,
        ?string $applicableTo = null
    ): bool {
        $result = $this->getTransactionWrapper()->runWithRetry(function() use (
            $couponId, $userId, $originalAmount, $discountAmount, $finalAmount, $currency, $entityType, $entityId, $validationToken, $applicableTo
        ) {
            // H-C2 Fix: Verify validation token parameter integrity if supplied
            if ($validationToken !== null) {
                $cacheKey = "coupon_val_token_{$userId}_{$validationToken}";
                $cacheData = cache()->get($cacheKey);
                
                if (!is_array($cacheData)) {
                    throw new \Core\Exceptions\InvalidStateException('توکن اعتبارسنجی کد تخفیف نامعتبر یا منقضی شده است. لطفا مجددا کد تخفیف را اعتبارسنجی کنید.');
                }

                $cachedCouponId = $cacheData['coupon_id'] ?? null;
                $cachedOriginal = $cacheData['original_amount'] ?? null;
                $cachedDiscount = $cacheData['discount_amount'] ?? null;
                $cachedFinal = $cacheData['final_amount'] ?? null;
                $cachedCurrency = $cacheData['currency'] ?? null;

                $hasValidShape = (is_int($cachedCouponId) || (is_string($cachedCouponId) && is_numeric($cachedCouponId)))
                    && (is_int($cachedOriginal) || is_float($cachedOriginal) || (is_string($cachedOriginal) && is_numeric($cachedOriginal)))
                    && (is_int($cachedDiscount) || is_float($cachedDiscount) || (is_string($cachedDiscount) && is_numeric($cachedDiscount)))
                    && (is_int($cachedFinal) || is_float($cachedFinal) || (is_string($cachedFinal) && is_numeric($cachedFinal)))
                    && is_string($cachedCurrency);

                if (!$hasValidShape) {
                    throw new \Core\Exceptions\InvalidStateException('ساختار توکن اعتبارسنجی کد تخفیف نامعتبر است.');
                }

                // Verify parameters match exactly.
                if (
                    (int)$cachedCouponId !== $couponId ||
                    $this->amountsDiffer($cachedOriginal, $originalAmount) ||
                    $this->amountsDiffer($cachedDiscount, $discountAmount) ||
                    $this->amountsDiffer($cachedFinal, $finalAmount) ||
                    strtolower($cachedCurrency) !== strtolower($currency)
                ) {
                    throw new \Core\Exceptions\InvalidStateException('پارامترهای اعتبارسنجی کد تخفیف با مقادیر نهایی مغایرت دارند. لطفا مجددا تلاش کنید.');
                }

                // FIX-R15C: مصرف توکن به «بعد از» موفقیت کاملِ عملیات DB منتقل شد؛
                // قبلاً اینجا (قبل از findWithLock/insert) forget می‌شد و اگر هر
                // مرحلهٔ DB شکست می‌خورد یا تراکنش retry می‌شد، توکن سوخته بود و
                // کاربر مجبور به اعتبارسنجی مجدد بود.
            }

            // Architectural Fix: Utilize locked Model locator instead of writing inline RAW FOR UPDATE.
            $coupon = $this->couponModel->findWithLock($couponId);
            if (!$coupon) {
                return false;
            }

            // ═══ 🛡️ FIX-10a-F4 (R10 audit P2): اعتبارسنجیِ کامل در لحظهٔ مصرف (تحتِ قفل) ═══
            // ۱) فعال‌بودن و بازهٔ زمانی: کوپنِ غیرفعال/منقضی/آینده — حتی اگر preview
            //    معتبر و توکن زنده باشد — دیگر مصرف نمی‌شود.
            // ۲) applicability و min_purchase: عینِ قواعد validateAndCalculate، اما اکنون
            //    سمتِ مصرف (منبع حقیقت = ردیف قفل‌شده، نه کش/توکن).
            // ۳) تخفیفِ اعمالی هرگز نباید از سقفِ مجازِ فعلی بیشتر شود؛ در غیر این صورت
            //    کوپن بین preview و redeem تغییر کرده و مصرف باید rollback شود.
            if (!$this->isCouponActive($coupon)) {
                throw new \Core\Exceptions\InvalidStateException('کد تخفیف منقضی شده یا غیرفعال است. لطفا مجددا کد تخفیف را اعتبارسنجی کنید.');
            }

            if ($applicableTo !== null
                && ($coupon->applicable_to ?? 'all') !== 'all'
                && (string)($coupon->applicable_to ?? 'all') !== $applicableTo
            ) {
                throw new \Core\Exceptions\InvalidStateException('این کد تخفیف برای این نوع عملیات قابل استفاده نیست.');
            }

            if ($coupon->min_purchase !== null
                && bccomp(str_value($coupon->min_purchase), '0', 4) > 0
                && bccomp($originalAmount, str_value($coupon->min_purchase), 4) < 0
            ) {
                throw new \Core\Exceptions\InvalidStateException(
                    sprintf('مبلغ خرید باید حداقل %s باشد. لطفا مجددا کد تخفیف را اعتبارسنجی کنید.', number_format((float)$coupon->min_purchase))
                );
            }

            $freshAuthorized = $this->computeDiscount($coupon, $originalAmount, $currency);
            if (bccomp($discountAmount, $freshAuthorized['discount'], $this->scaleForCurrency($currency)) > 0) {
                throw new \Core\Exceptions\InvalidStateException('مبلغ تخفیف با وضعیت فعلی کد تخفیف هم‌خوان نیست. لطفا مجددا کد تخفیف را اعتبارسنجی کنید.');
            }
            // ═══ پایان FIX-10a-F4 ═══

            // H-C2 & H-C3 Fix: Pessimistic lock on user usage + idempotency
            if ($this->redemptionModel->hasUserUsedCouponForUpdate($userId, $couponId)) {
                throw new \Core\Exceptions\InvalidStateException('کد تخفیف قبلا توسط این کاربر استفاده شده است.');
            }

            if ($coupon->usage_limit !== null && (int)$coupon->usage_count >= (int)$coupon->usage_limit) {
                throw new \Core\Exceptions\InvalidStateException('ظرفیت استفاده از این کد تخفیف به پایان رسیده است.');
            }

            // Idempotency: prevent double spend if entity already has a coupon applied
            $existing = $this->toObject($this->db->query(
                "SELECT id FROM coupon_redemptions WHERE entity_type = ? AND entity_id = ? LIMIT 1",
                [$entityType, $entityId]
            )->fetch());
            if ($existing) {
                throw new \Core\Exceptions\InvalidStateException('برای این تراکنش قبلاً کد تخفیف اعمال شده است.');
            }

            $redemptionId = $this->redemptionModel->create([
                'coupon_id' => $couponId,
                'user_id' => $userId,
                'original_amount' => $originalAmount,
                'discount_amount' => $discountAmount,
                'final_amount' => $finalAmount,
                'currency' => $currency,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'ip_address' => \get_client_ip()
            ]);

            if (!$redemptionId) {
                throw new \Core\Exceptions\ApplicationException('خطا در ثبت رکورد استفاده از کد تخفیف.');
            }

            $success = $this->couponModel->incrementUsage($couponId);
            if (!$success) {
                throw new \Core\Exceptions\ApplicationException('خطا در بروزرسانی تعداد استفاده از کد تخفیف.');
            }

            // Success Structured Logging
            $this->logger->info('coupon.redeemed', [
                'coupon_id' => $couponId,
                'user_id' => $userId,
                'discount' => $discountAmount,
                'final' => $finalAmount,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
            ]);

            // FIX-R15C / FIX-R20-A3: مصرف توکن به «بعد از» موفقیت کاملِ runWithRetry (commit واقعی)
            // منتقل شد — ببینید پس از بسته‌شدن closure در پایین متد. قبلاً forget درون closure بود:
            // اگر commit یا retry پس از closure شکست می‌خورد، توکن سوخته بود در حالی که
            // redemption ثبت نشده بود و کاربر مجبور به اعتبارسنجی مجدد بود.
            return true;
        });

        // FIX-R20-A3: consume the one-time validation token only AFTER runWithRetry has
        // committed successfully (the closure body runs before COMMIT, so any forget inside
        // it could burn the token while the redemption did not happen).
        // Accepted trade-off: a sub-millisecond double-submit window opens between commit
        // and this forget; it is closed by the redemption idempotency machinery
        // (hasUserUsedCouponForUpdate row-lock + the per-entity coupon_redemptions guard),
        // so a racing second submit can never double-spend.
        if ($result && $validationToken !== null) {
            cache()->forget("coupon_val_token_{$userId}_{$validationToken}");
        }

        return $result;
    }

    /**
     * اعتبارسنجی و ثبت مصرف کوپن به صورت کاملاً اتمیک (حل Race Condition)
     */
    /**
     * @return array{
     *   success:bool,message?:string,coupon_id?:int,original_amount?:string,
     *   discount_amount?:string,final_amount?:string,redemption_id?:int
     * }
     */
    public function validateAndRedeem(
        int $userId,
        string $code,
        string $amount,
        string $currency,
        string $entityType,
        ?int $entityId = null,
        string $applicableTo = 'all'
    ): array {
        return $this->getTransactionWrapper()->runWithRetry(function() use (
            $userId, $code, $amount, $currency, $entityType, $entityId, $applicableTo
        ) {
            $coupon = $this->couponModel->findByCodeWithLock($code);
            if (!$coupon) {
                return ['success' => false, 'message' => 'کد تخفیف معتبر نیست'];
            }
            $couponId = int_value($coupon->id ?? 0);
            if ($couponId <= 0) {
                throw new \UnexpectedValueException('Locked coupon row has no valid id.');
            }

            if (!$this->isCouponActive($coupon)) {
                return ['success' => false, 'message' => 'کد تخفیف منقضی شده یا غیرفعال است'];
            }

            // بررسی محدودیت استفاده کلی با قفل FOR UPDATE
            if ($coupon->usage_limit !== null && $coupon->usage_limit > 0 && $coupon->usage_count >= $coupon->usage_limit) {
                return ['success' => false, 'message' => 'ظرفیت استفاده از این کد تخفیف به پایان رسیده است.'];
            }

            if ($coupon->applicable_to !== 'all' && $coupon->applicable_to !== $applicableTo) {
                return ['success' => false, 'message' => 'این کد تخفیف برای این نوع عملیات قابل استفاده نیست'];
            }

            // FIX-CY3-A6 (یافتهٔ ۶ بچ CY3): همان گارد ناهم‌ارزی validateAndCalculate —
            // دفاع در عمق در لحظهٔ مصرفِ تحت قفل (preview معتبر نمی‌تواند در بازهٔ میان
            // اعتبارسنجی و مصرف، به خرید ارز دیگری وصل شود).
            $redeemCouponCurrency = strtolower(str_value($coupon->currency ?? 'irt'));
            if ($redeemCouponCurrency !== 'irt' && $redeemCouponCurrency !== 'usdt') {
                $redeemCouponCurrency = 'irt';
            }
            if ($redeemCouponCurrency !== strtolower($currency)) {
                return ['success' => false, 'message' => sprintf(
                    'این کد تخفیف فقط برای خریدهای %s قابل استفاده است',
                    $redeemCouponCurrency === 'usdt' ? 'تتری' : 'تومانی'
                )];
            }

            if ($coupon->min_purchase !== null
                && bccomp(str_value($coupon->min_purchase), '0', 4) > 0
                && bccomp($amount, str_value($coupon->min_purchase), 4) < 0
            ) {
                return ['success' => false, 'message' => sprintf('مبلغ خرید باید حداقل %s باشد', number_format((float)$coupon->min_purchase))];
            }

            // بررسی استفاده قبلی کاربر با قفل FOR UPDATE
            if ($this->redemptionModel->hasUserUsedCouponForUpdate($userId, $couponId)) {
                return ['success' => false, 'message' => 'شما قبلاً از این کد تخفیف استفاده کرده‌اید'];
            }

            // جلوگیری از ثبت مجدد برای همان ماهیت (Idempotency)
            $existing = $this->toObject($this->db->query(
                "SELECT id FROM coupon_redemptions WHERE entity_type = ? AND entity_id = ? FOR UPDATE",
                [$entityType, $entityId]
            )->fetch());
            if ($existing) {
                return ['success' => false, 'message' => 'برای این تراکنش قبلاً کد تخفیف اعمال شده است.'];
            }

            // محاسبه تخفیف
            $calc = $this->computeDiscount($coupon, $amount, $currency);
            $discount = $calc['discount'];
            $finalAmount = $calc['final'];

            $redemptionId = $this->redemptionModel->create([
                'coupon_id' => $couponId,
                'user_id' => $userId,
                'original_amount' => $amount,
                'discount_amount' => $discount,
                'final_amount' => $finalAmount,
                'currency' => $currency,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'ip_address' => \get_client_ip()
            ]);

            if (!$redemptionId) {
                throw new \Core\Exceptions\ApplicationException('خطا در ثبت رکورد استفاده از کد تخفیف.');
            }

            $success = $this->couponModel->incrementUsage($couponId);
            if (!$success) {
                throw new \Core\Exceptions\ApplicationException('خطا در بروزرسانی تعداد استفاده از کد تخفیف.');
            }

            $this->logger->info('coupon.redeemed', [
                'coupon_id' => $couponId,
                'user_id' => $userId,
                'discount' => $discount,
                'final' => $finalAmount,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
            ]);

            return [
                'success' => true,
                'coupon_id' => $couponId,
                'original_amount' => $amount,
                'discount_amount' => $discount,
                'final_amount' => $finalAmount,
                'redemption_id' => (int)$redemptionId
            ];
        });
    }

    /**
     * دریافت آمار کوپن
     */
    /** @return array<string, mixed> */
    public function getCouponStatistics(int $couponId): array
    {
        $coupon = $this->toObject($this->couponModel->find($couponId));
        return [
            'coupon' => $coupon,
            'stats' => $this->redemptionModel->getCouponStats($couponId),
            'recent_uses' => $this->redemptionModel->getCouponHistory($couponId, 10)
        ];
    }

    /**
     * آمار کلی سیستم کوپن
     */
    /** @return array<string, mixed> */
    public function getOverallStatistics(): array
    {
        return [
            'overall' => $this->redemptionModel->getOverallStats(),
            'active_coupons_count' => count($this->couponModel->getActiveCoupons()),
            'expired_coupons_count' => count($this->couponModel->getExpiredCoupons()),
            'today_redemptions_count' => count($this->redemptionModel->getTodayRedemptions())
        ];
    }

    /**
     * تمام کوپن‌ها دریافت کنید (با pagination)
     */
    /** @return array<int, object> */
    public function all(?int $limit = null, int $offset = 0): array
    {
        if ($limit === null) {
            return $this->couponModel->getAll(100, $offset);
        }
        
        return $this->couponModel->getAll($limit, $offset);
    }

    /**
     * کوپن کد سے تلاش کنید
     */
    public function findByCode(string $code): ?object
    {
        return $this->couponModel->findByCode($code);
    }

    /**
     * کوپن ID سے تلاش کنید
     */
    public function find(int $id): ?\stdClass
    {
        $c = $this->toObject($this->couponModel->find($id));
        return $c;
    }

    /**
     * نیا کوپن بنائیں
     */
    /** @param array<string, mixed> $data */
    public function create(array $data): ?int
    {
        // Validate code exists
        $codeValue = $data['code'] ?? null;
        if (!is_string($codeValue) || trim($codeValue) === '') {
            $this->logger->warning('coupon.create.empty_code');
            return null;
        }
        $code = strtoupper(trim($codeValue));

        // Check for duplicates
        if ($this->couponModel->findByCode($code)) {
            $this->logger->warning('coupon.create.duplicate', ['code' => $code]);
            return null;
        }

        // Ensure data has defaults
        $data['code'] = $code;
        $data['usage_count'] = $data['usage_count'] ?? 0;
        $data['created_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');

        try {
            $result = $this->couponModel->create($data);

            if ($result) {
                $this->logger->info('coupon.created', ['code' => $data['code'], 'id' => $result]);

                // 🛡️ FIX-EV-5 (S21): رویداد coupon.created هرگز تولید نمی‌شد → پروجکشن
                // جستجوی کوپن‌ها فقط با backfill به‌روز می‌شد.
                try {
                    $this->outbox?->record('coupon', (int)$result, 'coupon.created', [
                        'id'         => (int)$result,
                        'coupon_id'  => (int)$result,
                        'code'       => $data['code'],
                        'description' => is_scalar($data['description'] ?? null) ? (string)$data['description'] : '',
                    ]);
                } catch (\Throwable $evEx) {
                    $this->logger->warning('coupon.created.outbox_failed', ['error' => $evEx->getMessage()]);
                }
            }

            return is_int($result) && $result > 0 ? $result : null;
        } catch (\Exception $e) {
            $this->logger->error('coupon.create.failed', ['code' => $data['code'], 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * کوپن کو اپ‌ڈیٹ کنید
     */
    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): bool
    {
        $coupon = $this->toObject($this->couponModel->find($id));
        if (!$coupon) {
            $this->logger->warning('coupon.update.not_found', ['id' => $id]);
            return false;
        }

        // Prevent code changes if not provided
        if (array_key_exists('code', $data)) {
            $newCodeValue = $data['code'];
            if (!is_string($newCodeValue) || trim($newCodeValue) === '') return false;
            $newCode = strtoupper(trim($newCodeValue));
            if ($newCode !== str_value($coupon->code ?? '')) {
                if ($this->couponModel->findByCode($newCode)) {
                    $this->logger->warning('coupon.update.duplicate_code', ['id' => $id, 'code' => $newCode]);
                    return false;
                }
                $data['code'] = $newCode;
            }
        }

        $data['updated_at'] = date('Y-m-d H:i:s');

        try {
            $result = $this->couponModel->update($id, $data);

            if ($result) {
                $this->logger->info('coupon.updated', ['id' => $id, 'fields' => array_keys($data)]);
            }

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('coupon.update.failed', ['id' => $id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * کوپن کو حذف کنید
     */
    public function delete(int $id): bool
    {
        $coupon = $this->toObject($this->couponModel->find($id));
        if (!$coupon) {
            $this->logger->warning('coupon.delete.not_found', ['id' => $id]);
            return false;
        }

        try {
            $result = $this->couponModel->delete($id);

            if ($result) {
                $this->logger->info('coupon.deleted', ['id' => $id, 'code' => $coupon->code]);

                // 🛡️ FIX-EV-5 (S21): رویداد coupon.deleted — غیرفعال‌سازی پروجکشن جستجو.
                try {
                    $this->outbox?->record('coupon', (int)$id, 'coupon.deleted', [
                        'id'   => (int)$id,
                        'code' => is_scalar($coupon->code ?? null) ? (string)$coupon->code : '',
                    ]);
                } catch (\Throwable $evEx) {
                    $this->logger->warning('coupon.deleted.outbox_failed', ['error' => $evEx->getMessage()]);
                }
            }

            return $result;
        } catch (\Exception $e) {
            $this->logger->error('coupon.delete.failed', ['id' => $id, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * کوپن کی حالت toggle کنید (فعال/غیرفعال)
     */
    public function toggle(int $id): bool
    {
        $coupon = $this->toObject($this->couponModel->find($id));
        if (!$coupon) {
            return false;
        }

        $newStatus = !$coupon->active;
        return $this->update($id, ['active' => $newStatus ? 1 : 0]);
    }

    /**
     * کوپنز کو صفحہ بندی کے ساتھ تلاش کنید
     */
    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function paginate(int $page = 1, int $perPage = 20, array $filters = []): array
    {
        // Secure architectural refactor: Replace dynamic raw concatenations with Safe Query Builder
        $query = $this->db->table('coupons')->whereNull('deleted_at');

        if (!empty($filters['status'])) {
            $query->where('active', '=', $filters['status'] === 'active' ? 1 : 0);
        }

        if (!empty($filters['type'])) {
            $query->where('type', '=', $filters['type']);
        }

        if (!empty($filters['search'])) {
            // FIX (Round-18 P2): escape LIKE wildcards in the user-supplied term
            // (value only, surrounding %…% untouched) — admin-scope DoS lens.
            $sanitizedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], str_value($filters['search']));
            $search = '%' . $sanitizedSearch . '%';
            $query->where(function ($q) use ($search) {
                $q->where('code', 'LIKE', $search)
                  ->orWhere('description', 'LIKE', $search);
            });
        }

        $total = $query->count();

        $coupons = $this->toObject($query->orderBy('created_at', 'DESC')
            ->limit($perPage)
            ->offset(($page - 1) * $perPage)
            ->get());

        return [
            'data' => $coupons ?? [],
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => ceil($total / $perPage),
        ];
    }

    /**
     * Wrap closures within atomic database transactions.
     */
    protected function transaction(callable $callback, int $maxRetries = 3): mixed
    {
        $started = !$this->db->inTransaction();
        if ($started) {
            $this->db->beginTransaction();
        }
        try {
            $result = $callback();
            if ($started) {
                $this->db->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($started && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }
    /**
     * دریافت لیست تاریخچه استفاده از کوپن‌ها
     */
    /** @return list<\stdClass> */
    public function getRedemptions(int $limit = 100, int $offset = 0): array
    {
        // FIX-R15C: قبلاً limit/offset نادیده گرفته می‌شد و همیشه all() (کل جدول) برمی‌گشت.
        // صفحه‌بندی واقعی از مدل (همان join کد/کاربر).
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        /** @var list<\stdClass> $redemptions */
        $redemptions = $this->redemptionModel->getAll($limit, $offset);
        return $redemptions;
    }
}
