<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AdSystemContract;
use App\Contracts\AdsRepositoryInterface;
use App\Contracts\LoggerInterface;
use Core\Database;
use RuntimeException;
use App\Services\EscrowService;
use Core\ValueObjects\Money;
use App\Services\Ads\AdsBudgetSettlementService;
use App\Services\Shared\CouponService;

/**
 * AdSystemManager — مدیریت یکپارچه تمام سیستم‌های تبلیغاتی با الگوی ساگا و اکسرو
 */
/**
 * @phpstan-type AdCreationInput array<string, mixed>
 * @phpstan-type AdCreationResult array{ad_id: int, escrow_id: int, total_amount: string, currency: string, ...}
 */
class AdSystemManager
{
    /** @var array<string, AdSystemContract> */
    private array $adapters = [];
    private AdsRepositoryInterface $adsRepository;
    private Database $db;
    private LoggerInterface $logger;
    private EscrowService $escrow;
    private \App\Services\SagaOrchestrator $sagaOrchestrator;
    private \App\Contracts\WalletServiceInterface $walletService;
    private AdsBudgetSettlementService $adsBudgetSettlement;
    /** 🛡️ FIX-COUPON-ADS-CAMPAIGN: سرویس کوپن برای اعمال تخفیف هنگام ساخت کمپین */
    private ?CouponService $couponService = null;

    /** 🛡️ FIX-X200: idempotency بیرونی ساگا با کلید کلاینت (nullable autowire — الگوی کوپن) */
    private ?\App\Services\Shared\IdempotencyService $idempotencyService = null;

    /** @return ?\stdClass */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data instanceof \stdClass) return $data;
        if (is_array($data)) return (object)$data;
        return null;
    }

    /** @param array<string, AdSystemContract> $adapters */
    public function __construct(
        Database $db,
        LoggerInterface $logger,
        array $adapters,
        AdsRepositoryInterface $adsRepository,
        EscrowService $escrow,
        \App\Services\SagaOrchestrator $sagaOrchestrator,
        \App\Contracts\WalletServiceInterface $walletService,
        AdsBudgetSettlementService $adsBudgetSettlement,
        ?CouponService $couponService = null,
        ?\App\Services\Shared\IdempotencyService $idempotencyService = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->adapters = $this->setAdapters($adapters);
        $this->adsRepository = $adsRepository;
        $this->escrow = $escrow;
        $this->sagaOrchestrator = $sagaOrchestrator;
        $this->walletService = $walletService;
        $this->adsBudgetSettlement = $adsBudgetSettlement;
        $this->couponService = $couponService;
        $this->idempotencyService = $idempotencyService;
    }

    /**
     * @param array<string, AdSystemContract> $adapters
     * @return array<string, AdSystemContract>
     */
    private function setAdapters(array $adapters): array
    {
        foreach ($adapters as $type => $adapter) {
            if (!($adapter instanceof AdSystemContract)) {
                throw new \InvalidArgumentException('Ad adapter map is invalid');
            }
        }
        return $adapters;
    }

    /** @param AdCreationInput $data */
    private function decimalInput(array $data, string $key, string $fallback = '0'): string
    {
        $value = $data[$key] ?? null;
        return is_scalar($value) && is_numeric((string)$value) ? (string)$value : $fallback;
    }

    /**
     * 🛡️ FIX-COUPON-ADS-CAMPAIGN — قانون تقسیم تخفیف (تصمیم مالک محصول):
     * «تخفیف اول از کارمزد بخوره؛ اگر بیشتر بود و نیاز شد از بودجه کمپین هم کم بشه.»
     *
     * D_fee = min(D, F)      → از حاشیه کارمزد پلتفرم کسر می‌شود
     * D_budget = D − D_fee   → مازاد، از بودجه کمپین کم می‌شود
     * paid   = B + F − D     → مبلغ واقعی برداشت/قفل در اسکرو
     * B_net  = B − D_budget  → بودجه مؤثر کمپین (روی رکورد ads)
     * p_eff  = p × (F−D_fee)/F → درصد کارمزد مؤثر که در site_commission_percent
     *                            ذخیره می‌شود و همه‌ی مسیرهای تسویه می‌خوانندش.
     *
     * اثبات سلامت اسکرو (solvency): جمع کسرهای عمر کمپین =
     *   پاداش‌ها + کارمزد چکیده‌شده = B_net + B_net×p_eff
     * حالت D ≤ F  ⟹ D_budget=0 ⟹ B_net=B و B×p_eff = F−D ⟹ جمع = B+F−D = paid ✓
     * حالت D > F  ⟹ D_fee=F ⟹ p_eff=0 ⟹ جمع = B_net = B−(D−F) = paid ✓
     * یعنی در هر دو رژیم، اسکرو «دقیقاً» تا صفر مصرف می‌شود (بدون کسری منفی).
     *
     * @return array{fee_discount: string, budget_discount: string, paid: string, budget_net: string, fee_percent_eff: string}
     */
    public static function splitCouponDiscount(string $budget, string $fee, string $feePercent, string $discount): array
    {
        $scale = 8;
        $budget = is_numeric($budget) ? $budget : '0';
        $fee = is_numeric($fee) ? $fee : '0';
        $feePercent = is_numeric($feePercent) ? $feePercent : '0';
        $discount = is_numeric($discount) ? $discount : '0';

        if (bccomp($discount, '0', $scale) < 0) {
            $discount = '0';
        }
        $total = bcadd($budget, $fee, $scale);
        if (bccomp($total, '0', $scale) <= 0) {
            return ['fee_discount' => '0', 'budget_discount' => '0', 'paid' => '0', 'budget_net' => '0', 'fee_percent_eff' => '0'];
        }
        // تخفیف هرگز از کل مبلغ سفارش بزرگ‌تر نمی‌شود
        if (bccomp($discount, $total, $scale) > 0) {
            $discount = $total;
        }

        $feeDiscount = bccomp($discount, $fee, $scale) > 0 ? $fee : $discount;
        $budgetDiscount = bcsub($discount, $feeDiscount, $scale);
        $paid = bcsub($total, $discount, $scale);
        $budgetNet = bcsub($budget, $budgetDiscount, $scale);

        // درصد کارمزد مؤثر (گرد‌کردن به پایین در ۲ رقم — جهت امنِ سلامت اسکرو)
        $feePercentEff = '0';
        if (bccomp($fee, '0', $scale) > 0 && bccomp($feePercent, '0', $scale) > 0) {
            $feeNet = bcsub($fee, $feeDiscount, $scale);
            if (bccomp($feeNet, '0', $scale) > 0) {
                $feePercentEff = bcdiv(bcmul($feePercent, $feeNet, $scale + 4), $fee, 2);
            }
        }

        return [
            'fee_discount' => $feeDiscount,
            'budget_discount' => $budgetDiscount,
            'paid' => $paid,
            'budget_net' => $budgetNet,
            'fee_percent_eff' => $feePercentEff,
        ];
    }

    /**
     * 🛡️ FIX-SEO23-COUPON-READER (گام ③ — باگ واقعی کوپن): خوانندهٔ گمشدهٔ
     * coupon_site_commission_percent — قرینِ خوانندهٔ coupon_charge_total در
     * مرحلهٔ calculate_and_hold_funds.
     *
     * پیش‌تر این کلید در پیلاد ساگا «نوشته» می‌شد (AdSystemManager::create،
     * بعد از resolveCouponForCreation) اما هیچ خواننده‌ای نداشت؛ درصد کارمزد
     * مؤثرِ کوپن فقط از کانال موازیِ closure درون apply_coupon به ردیف ads
     * می‌رسید و کلید پیلاد دادهٔ مرده بود. گزارش ماژول ۲۳ (SEO-23-03) از همین
     * نقطه «واگرایی اسکرو/بودجه» را استنباط کرد (در بازبینی رد شد — اسکرو از
     * ابتدا «بودجه + کارمزد» پر می‌شود)؛ ریشهٔ سوءبرداشت، همین کانالِ نیمه‌مرده
     * بود: طراحی، قراردادیِ متقارن را القا می‌کرد (charge: coupon_charge_total
     * → خوانده می‌شود؛ commission: coupon_site_commission_percent → هرگز
     * خوانده نمی‌شد).
     *
     * قرارداد جدید (هم‌الگوی amount-match در coupon_charge_total):
     *   - کلید غایب/خالی → مقدار quote (سازگاری پسرو؛ کانال پیلاد خاموش است).
     *   - کلید موجود و هم‌ارز quote (bccomp مقیاس ۲) → همان مقدار از کانال پیلاد.
     *   - کلید موجود ولی مغایر/نامعتبر → ApplicationException ⇒ rollback کل ساگا
     *     (fail-loud؛ واگراییِ دو کانال هرگز بی‌صدا به ردیف مالی نمی‌رسد).
     *
     * @param array<string, mixed> $ctx زمینهٔ ساگا (شامل احتمالی coupon_site_commission_percent)
     * @param array<string, mixed> $coupon نتیجهٔ resolveCouponForCreation (مرجع fee_percent_eff)
     * @return string درصد کارمزد مؤثرِ قابل‌اعتماد برای UPDATE ads.site_commission_percent
     */
    public static function resolveCouponCommissionChannel(array $ctx, array $coupon): string
    {
        $quoteEff = str_value($coupon['fee_percent_eff'] ?? '0');
        $payload = $ctx['coupon_site_commission_percent'] ?? null;
        if ($payload === null || (is_string($payload) && trim($payload) === '')) {
            return $quoteEff;
        }
        if (!is_scalar($payload) || !is_numeric((string)$payload) || bccomp((string)$payload, '0', 8) < 0) {
            throw new \Core\Exceptions\ApplicationException('درصد کارمزد مؤثر کمپین (کوپن) در پیلاد ساگا معتبر نیست؛ ثبت کمپین لغو شد.');
        }
        if (bccomp((string)$payload, $quoteEff, 2) !== 0) {
            throw new \Core\Exceptions\ApplicationException('درصد کارمزد مؤثر کمپین با استعلام کد تخفیف مغایرت دارد؛ ثبت کمپین لغو شد.');
        }
        return (string)$payload;
    }

    /**
     * 🛡️ FIX-COUPON-ADS-CAMPAIGN — استعلام (Quote) کوپن برای کمپین.
     * منبع واحد محاسبه برای پیش‌نمایش (AdsApiController::previewCost) و ثبت
     * نهایی (create)؛ هر دو مسیر دقیقاً همین اعداد را می‌بینند.
     *
     * R15 (راند ۸۸): نتیجه شامل validation_token مینت‌شده توسط
     * validateAndCalculate است تا کلاینت آن را در ثبت نهایی بازفرستد و در
     * مرحله‌ی apply_coupon مصرف شود (single-use binding).
     *
     * @param AdCreationInput $data
     * @return array{ok: bool, error?: string, coupon_id?: int, coupon_code?: string,
     *   base_budget?: string, fee?: string, fee_percent?: string, original_total?: string,
     *   discount?: string, fee_discount?: string, budget_discount?: string,
     *   paid?: string, budget_net?: string, effective_budget?: string,
     *   effective_total_count?: ?int, fee_percent_eff?: string, validation_token?: string}
     */
    public function quoteCoupon(string $type, int $userId, array $data): array
    {
        $noCoupon = ['ok' => true, 'coupon_id' => 0, 'coupon_code' => '', 'discount' => '0'];
        $couponCode = strtoupper(trim(str_value($data['coupon_code'] ?? '')));
        if ($couponCode === '') {
            return $noCoupon;
        }
        if ($this->couponService === null) {
            return ['ok' => false, 'error' => 'سیستم کد تخفیف در دسترس نیست.'];
        }
        if (function_exists('feature_enabled') && !feature_enabled('coupons')) {
            return ['ok' => false, 'error' => 'سیستم کد تخفیف غیرفعال است.'];
        }

        $adapter = $this->getAdapter($type);

        // بازتولید همان منطق مرحله‌ی calculate_and_hold_funds برای B (بودجه پایه)
        $amountStr = $this->decimalInput($data, 'total_budget', $this->decimalInput($data, 'budget'));
        $pricePerTask = $this->decimalInput($data, 'price_per_task');
        if (bccomp($amountStr, '0', 8) <= 0
            && bccomp($pricePerTask, '0', 8) > 0
            && in_array($type, ['social_task', 'custom_task', 'adtube'], true)
        ) {
            $quantityValue = $data['total_count'] ?? $data['total_quantity'] ?? $data['quantity'] ?? 1;
            $quantity = is_scalar($quantityValue) && is_numeric((string)$quantityValue) ? max(1, (int)$quantityValue) : 1;
            $amountStr = Money::fromString($pricePerTask, 'irt')->multiply((string)$quantity)->getAmount();
        }
        if (bccomp($amountStr, '0', 8) <= 0) {
            return ['ok' => false, 'error' => 'ابتدا بودجه کمپین را مشخص کنید و سپس کد تخفیف را اعمال کنید.'];
        }

        $currencyValue = $data['currency'] ?? 'irt';
        $currency = is_string($currencyValue) ? strtolower($currencyValue) : 'irt';
        // W4-D قرارداد کانونی تک‌ارز: irr/rial فقط «برچسب» کلاینت است نه واحدِ مبلغ؛
        // مبلغ داخلی همیشه تومان می‌ماند (بدون ×10/÷10 — مقیاس فقط در مرز درگاه بانکی).
        if ($currency === 'irr' || $currency === 'rial') $currency = 'irt';

        $money = Money::fromString($amountStr, $currency);
        // کارمزد دقیقاً از همان آداپتوری که موقع ثبت کم می‌کند (بدون تکرار کلیدها)
        $fee = Money::fromString($adapter->calculateCost($amountStr, $data), $currency)->getAmount();
        $originalTotal = $money->add(Money::fromString($fee, $currency))->getAmount();
        if (bccomp($originalTotal, '0', 8) <= 0) {
            return ['ok' => false, 'error' => 'مبلغ کمپین برای اعمال کد تخفیف معتبر نیست.'];
        }

        // درصد کارمزد اسمی از روی نسبت F/B بازسازی می‌شود
        // PS-fix: $amountStr پس از گارد خط ۱۹۷ (return در صورت <= 0) همیشه مثبت است؛
        // شاخهٔ else سه‌تایی مرده بود (یافتهٔ PHPStan) — حذف، رفتار یکسان.
        $feePercent = bcdiv(bcmul($fee, '100', 12), $amountStr, 6);

        $preview = $this->couponService->validateAndCalculate(
            $couponCode,
            $originalTotal,
            $currency,
            $userId,
            'ads_campaign'
        );
        if (empty($preview['valid'])) {
            return ['ok' => false, 'error' => str_value($preview['error'] ?? 'کد تخفیف معتبر نیست.')];
        }

        $discount = str_value($preview['discount_amount'] ?? '0');
        $split = self::splitCouponDiscount($money->getAmount(), $fee, $feePercent, $discount);

        // بودجه مؤثر: انواع تسکی → قیمت×تعدادِ کف؛ انواع بودجه‌ای → خودِ بودجه
        $effectiveBudget = $split['budget_net'];
        $effectiveCount = null;
        if (in_array($type, ['social_task', 'custom_task', 'adtube'], true) && bccomp($pricePerTask, '0', 8) > 0) {
            $effectiveCount = (int)bcdiv($split['budget_net'], $pricePerTask, 0);
            if ($effectiveCount < 1) {
                return ['ok' => false, 'error' => 'با این تخفیف، بودجه برای حتی یک تسک هم کافی نیست.'];
            }
            $effectiveBudget = bcmul($pricePerTask, (string)$effectiveCount, 8);
        }
        if (bccomp($effectiveBudget, '0', 8) <= 0) {
            return ['ok' => false, 'error' => 'مبلغ تخفیف بزرگ‌تر از بودجه کمپین است.'];
        }
        if ($type === 'seo') {
            $minPayout = $this->decimalInput($data, 'min_payout');
            if (bccomp($minPayout, '0', 8) > 0 && bccomp($effectiveBudget, $minPayout, 8) < 0) {
                return ['ok' => false, 'error' => 'با این تخفیف، بودجه کمپین از حداقل پرداخت کمتر می‌شود.'];
            }
        }

        return [
            'ok' => true,
            'coupon_id' => (int)($preview['coupon_id'] ?? 0),
            'coupon_code' => $couponCode,
            'base_budget' => $money->getAmount(),
            'fee' => $fee,
            'fee_percent' => $feePercent,
            'original_total' => $originalTotal,
            'discount' => $discount,
            'fee_discount' => $split['fee_discount'],
            'budget_discount' => $split['budget_discount'],
            'paid' => $split['paid'],
            'budget_net' => $split['budget_net'],
            'effective_budget' => $effectiveBudget,
            'effective_total_count' => $effectiveCount,
            'fee_percent_eff' => $split['fee_percent_eff'],
            // R15 (راند ۸۸): توکن اعتبارسنجی تک‌مصرف (TTL ۱۵ دقیقه) — کلاینت آن را
            // در /ads/store به‌عنوان coupon_token بازمی‌فرستد؛ در غیاب آن، جریانِ
            // create از همین توکن (تازه‌مینت‌شده با مبالغ خودش) استفاده می‌کند.
            'validation_token' => str_value($preview['validation_token'] ?? ''),
        ];
    }

    /**
     * 🛡️ FIX-COUPON-ADS-CAMPAIGN — پوششِ create() روی quoteCoupon:
     * خطاهای اعتبارسنجی به Exception تبدیل می‌شوند تا ساگا شروع نشود.
     *
     * R15 (راند ۸۸): خروجی شامل validation_token (تازه‌مینت‌شده‌ی همین جریان
     * با مبالغ نهایی) است — به‌عنوان fallback مصرف توکن در apply_coupon.
     *
     * @param AdCreationInput $data
     * @return array{coupon_id: int, coupon_code: string, discount: string, original_total: string, paid: string, budget_net: string, fee_percent_eff: string, fee_discount: string, budget_discount: string, effective_budget: string, effective_total_count: ?int, validation_token?: string}
     */
    private function resolveCouponForCreation(string $type, int $userId, array $data): array
    {
        $quote = $this->quoteCoupon($type, $userId, $data);
        if (empty($quote['ok'])) {
            throw new \InvalidArgumentException(str_value($quote['error'] ?? 'کد تخفیف معتبر نیست.'));
        }
        if ((int)($quote['coupon_id'] ?? 0) <= 0) {
            return ['coupon_id' => 0, 'coupon_code' => '', 'discount' => '0', 'original_total' => '0', 'paid' => '0', 'budget_net' => '0', 'fee_percent_eff' => '0', 'fee_discount' => '0', 'budget_discount' => '0', 'effective_budget' => '0', 'effective_total_count' => null];
        }
        // 🛡️ FIX-PS-C2: بازسازی صریح شکل نهایی (کلیدهای ok/error از قرارداد خروجی حذف می‌شوند)
        return [
            'coupon_id'             => (int)($quote['coupon_id'] ?? 0),
            'coupon_code'           => str_value($quote['coupon_code'] ?? ''),
            'discount'              => str_value($quote['discount'] ?? '0'),
            'original_total'        => str_value($quote['original_total'] ?? '0'),
            'paid'                  => str_value($quote['paid'] ?? '0'),
            'budget_net'            => str_value($quote['budget_net'] ?? '0'),
            'fee_percent_eff'       => str_value($quote['fee_percent_eff'] ?? '0'),
            'fee_discount'          => str_value($quote['fee_discount'] ?? '0'),
            'budget_discount'       => str_value($quote['budget_discount'] ?? '0'),
            'effective_budget'      => str_value($quote['effective_budget'] ?? '0'),
            'effective_total_count' => is_int($quote['effective_total_count'] ?? null) ? $quote['effective_total_count'] : null,
            'validation_token'      => str_value($quote['validation_token'] ?? ''),
        ];
    }

    /**
     * 🛡️ FIX-COUPON-ADS-CAMPAIGN — اعمال بودجه‌ی مؤثر روی فیلدهای دیتای ساخت:
     * انواع تسکی (price×count): تعداد کم می‌شود تا اینواریانت بودجه=قیمت×تعداد حفظ شود؛
     * انواع بودجه‌ای: خود بودجه کم می‌شود. باقیمانده‌ی کف (floor) در اسکرو می‌ماند
     * و موقع بستن کمپین به تبلیغ‌دهنده برمی‌گردد.
     *
     * @param AdCreationInput $data
     * @return AdCreationInput
     */
    private function applyCouponBudgetToPayload(string $type, array $data, string $effectiveBudget, ?int $effectiveCount): array
    {
        if (in_array($type, ['social_task', 'custom_task', 'adtube'], true) && $effectiveCount !== null) {
            $data['total_count'] = $effectiveCount;
            $data['total_quantity'] = $effectiveCount;
            $data['quantity'] = $effectiveCount;
            $data['total_budget'] = $effectiveBudget;
            $data['budget'] = $effectiveBudget;
        } else {
            // seo / banner / notification — بودجه آزاد
            $data['budget'] = $effectiveBudget;
            $data['total_budget'] = $effectiveBudget;
        }
        return $data;
    }

    /**
     * ایجاد آگهی جدید با امنیت اتمیک (ساگا)
     */
    /**
     * @param AdCreationInput $data
     * @param string|null $payloadFingerprint 🛡️ FIX-S20-CLOSE-F3: اثر انگشت محتوای پیلاد — در لایهٔ idempotency ثبت می‌شود تا همان کلید با پیلاد متفاوت، به‌جای replay بی‌صدا، برخورد ۴۰۹ بگیرد.
     * @return AdCreationResult
     */
    public function create(string $type, int $userId, array $data, ?string $idempotencyKey = null, ?string $payloadFingerprint = null): array
    {
        $adapter = $this->getAdapter($type);
        $orchestrator = $this->sagaOrchestrator;
        $walletService = $this->walletService;

        // ═══ 🛡️ FIX-R3-F1 (P1) — دفاع در عمق (مرز سرویس) ═══
        // کلیدهای مالی داخلی هرگز از ورودی کاربر پذیرفته نمی‌شوند؛ coupon_charge_total
        // فقط پس از resolveCouponForCreation (اعتبارسنجی سمتِ سرورِ کوپن) و از روی
        // paid همان quote ست می‌شود. بدون این unset، پیلودِ خام می‌توانست مبلغ
        // برداشت/اسکرو را از بودجهٔ واقعی کمپین جدا کند (کمپینِ زیرِ سرمایه).
        unset($data['coupon_charge_total'], $data['coupon_site_commission_percent']);

        // ═══ 🛡️ FIX-COUPON-ADS-CAMPAIGN (بخش ۱/۳) ═══
        // تخفیف فقط سمت سرور محاسبه می‌شود؛ مبلغ واقعی برداشت (paid) و بودجه‌ی
        // مؤثر جایگزین فیلدهای دیتا می‌شوند تا آداپتور و اسکرو همیشه اعداد
        // سازگار ببینند. مرحله‌ی ۲ (charge override) و ۳ (redeem saga step) پایین‌تر.
        $coupon = $this->resolveCouponForCreation($type, $userId, $data);
        $hasCoupon = $coupon['coupon_id'] > 0 && $coupon['coupon_code'] !== '';
        if ($hasCoupon) {
            // ═══ R15 (راند ۸۸) — انتخاب توکن اعتبارسنجی برای apply_coupon ═══
            // توکن کلاینت (از پیش‌نمایش previewCost) در اولویت است؛ اگر کلاینت
            // توکن معتبری نفرستاده باشد، توکنِ تازه‌مینت‌شده‌ی همین جریان
            // (validateAndCalculate داخل quoteCoupon — دقیقاً با همین مبالغ)
            // استفاده می‌شود. مغایرت/انقضای توکن → InvalidStateException با پیام
            // فارسی و rollback کامل ساگا (کاربر دوباره اعتبارسنجی می‌کند).
            $clientToken = trim(str_value($data['coupon_token'] ?? ''));
            $clientToken = preg_match('/^[a-f0-9]{32}$/i', $clientToken) ? strtolower($clientToken) : '';
            $coupon['validation_token'] = $clientToken !== ''
                ? $clientToken
                : str_value($coupon['validation_token'] ?? '');
            $data = $this->applyCouponBudgetToPayload(
                $type,
                $data,
                $coupon['effective_budget'],
                is_int($coupon['effective_total_count'] ?? null) ? $coupon['effective_total_count'] : null
            );
            $data['coupon_charge_total'] = $coupon['paid'];
            $data['coupon_site_commission_percent'] = $coupon['fee_percent_eff'];
        }

        $self = $this;
        // BUGFIX-SAGA-TX-ROOT: قبلاً فقط مرحله‌ی اول (calculate_and_hold_funds) با
        // beginTransaction/commit مجزا محافظت می‌شد؛ مراحل بعدی (create_ad_record،
        // bind_ad_escrow) کاملاً بدون تراکنش بودند. اگر یکی از آن‌ها fail می‌شد، وجه
        // قبلاً از کیف پول کسر و escrow ایجاد شده بود و فقط با جبران‌سازی جداگانه
        // (نه atomic) برگردانده می‌شد. اکنون کل Saga در یک تراکنش واحد اجرا می‌شود.
        $runSaga = function () use ($orchestrator, $walletService, $type, $userId, $data, $idempotencyKey, $self, $coupon) {
        return $this->db->transactional(function () use ($orchestrator, $walletService, $type, $userId, $data, $idempotencyKey, $self, $coupon) {
        return $orchestrator
            ->setSaga("ad_creation_{$type}", array_merge($data, [
                'user_id' => $userId,
                'ad_type' => $type,
                'idempotency_key' => $idempotencyKey,
            ]))
            ->addStep(
                'calculate_and_hold_funds',
                function($ctx) use ($self, $userId, $walletService, $coupon) {
                    // ═══ 🛡️ FIX-R3-F1 (بخش الف) — اثبات اعتبار کوپن «پیش از» اجرای مالی ═══
                    // اگر ساگا قرار است با کوپن اجرا شود، سرویس کوپن باید در دسترس باشد و
                    // توکن اعتبارسنجی (کلاینت یا تازه‌مینت‌شدهٔ همین جریان) پیش از برداشت
                    // موجود باشد؛ وگرنه کل ساگا همین‌جا (بدون هر گونه دست‌زدگی به کیف)
                    // شکست می‌خورد. مصرف/تطبیقِ کاملِ توکن با مبالغ در مرحلهٔ apply_coupon
                    // توسط CouponService::redeem انجام می‌شود و هر مغایرت rollback کامل است.
                    if ((int)($coupon['coupon_id'] ?? 0) > 0) {
                        if ($self->getCouponService() === null) {
                            throw new \Core\Exceptions\ApplicationException('سیستم کد تخفیف در دسترس نیست؛ ساخت کمپین لغو شد.');
                        }
                        if (trim(str_value($coupon['validation_token'] ?? '')) === '') {
                            throw new \Core\Exceptions\ApplicationException('توکن اعتبارسنجی کد تخفیف برای برداشت مالی موجود نیست؛ ساخت کمپین لغو شد.');
                        }
                    }
                    $adapter = $self->getAdapter($ctx['ad_type']);
                    $amountStr = $self->decimalInput($ctx, 'total_budget', $self->decimalInput($ctx, 'budget'));
                    if (bccomp($amountStr, '0', 8) <= 0) {
                        $quantityValue = $ctx['total_count'] ?? $ctx['total_quantity'] ?? $ctx['quantity'] ?? 1;
                        $quantity = is_scalar($quantityValue) && is_numeric((string)$quantityValue) ? max(1, (int)$quantityValue) : 1;
                        $price = $self->decimalInput($ctx, 'price_per_task');
                        $amountStr = Money::fromString($price, 'irt')->multiply((string)$quantity)->getAmount();
                    }
                    $currencyValue = $ctx['currency'] ?? 'irt';
                    $currency = is_string($currencyValue) ? strtolower($currencyValue) : 'irt';
                    // W4-D قرارداد کانونی تک‌ارز: irr/rial فقط «برچسب» کلاینت است نه واحدِ مبلغ؛
                    // مبلغ داخلی همیشه تومان می‌ماند (بدون ×10/÷10 — مقیاس فقط در مرز درگاه بانکی).
                    if ($currency === 'irr' || $currency === 'rial') $currency = 'irt';
                    $money = Money::fromString($amountStr, $currency);
                    $feeMoney = Money::fromString($adapter->calculateCost($amountStr, $ctx), $currency);
                    $total = $money->add($feeMoney)->getAmount();

                    // ═══ 🛡️ FIX-COUPON-ADS-CAMPAIGN (بخش ۲/۳) + FIX-R3-F1 (بخش ب) ═══
                    // با کوپن، مبلغ قفل/برداشت = paid از پیش محاسبه‌شده‌ی سرور
                    // (B + F − D) — نه بازمحاسبه‌ی بودجه‌ی مؤثر + کارمزد کامل.
                    // FIX-R3-F1: override فقط وقتی معتبر است که (۱) کوپنِ معتبرِ سرور
                    // در همین ساگا resolve شده باشد و (۲) مقدار ctx دقیقاً با paid
                    // همان quote برابر باشد (amount-match-with-quote). هر مغایرت یعنی
                    // دستکاری پیلود → شروع مالی با مبلغِ محاسبه‌شدهٔ سرویس، نه کلاینت.
                    $chargeOverride = $ctx['coupon_charge_total'] ?? null;
                    if (is_scalar($chargeOverride) && is_numeric((string)$chargeOverride)
                        && bccomp((string)$chargeOverride, '0', 8) > 0
                    ) {
                        if ((int)($coupon['coupon_id'] ?? 0) <= 0
                            || !is_numeric((string)$coupon['paid'])
                            || bccomp((string)$chargeOverride, (string)$coupon['paid'], 8) !== 0
                        ) {
                            throw new \Core\Exceptions\ApplicationException('مبلغ برداشت کمپین با استعلام کد تخفیف مغایرت دارد؛ ثبت لغو شد.');
                        }
                        $total = (string)$chargeOverride;
                    }

                    // 1. Create Escrow Record
                    // C06-باگ۴: کلید idempotency کلاینت (در صورت وجود) به escrow و
                    // کیف پول هر دو داده می‌شود تا دابل‌کلیک/retry دو hold نسازد.
                    $holdKey = ($ctx['idempotency_key'] ?? null) !== null && (string)$ctx['idempotency_key'] !== ''
                        ? 'ad_create_' . $ctx['ad_type'] . '_' . (string)$ctx['idempotency_key']
                        : 'ad_create_' . $ctx['ad_type'] . '_' . (string)$ctx['saga_execution_id'];
                    $res = $self->escrow->holdFunds(
                        $ctx['saga_execution_id'],
                        "ad_creation_{$ctx['ad_type']}",
                        $userId,
                        $userId,
                        (string)$total,
                        $currency,
                        $holdKey
                    );

                    if (empty($res['ok'])) throw new \Core\Exceptions\ApplicationException(is_string($res['error'] ?? null) ? $res['error'] : 'خطا در رزرو وجه');

                    // 2. Anti-fraud check before financial operation
                    assert_fraud_allowed($userId, 'ad.budget_withdraw', ['amount' => (string)$total, 'ad_type' => $ctx['ad_type']]);

                    // 3. Actually deduct funds from wallet
                    $withdrawal = $walletService->withdraw($userId, (string)$total, $currency, [
                        'type' => 'ad_creation_hold',
                        'saga_id' => $ctx['saga_execution_id'],
                        'ad_type' => $ctx['ad_type'],
                        'idempotency_key' => $holdKey,
                    ]);

                    if (!$withdrawal['success']) {
                        throw new \Core\Exceptions\InsufficientBalanceException(is_string($withdrawal['message'] ?? null) ? $withdrawal['message'] : 'موجودی کیف پول کافی نیست');
                    }

                    if (!isset($res['escrow_id'])) {
                        throw new \Core\Exceptions\ApplicationException('شناسه escrow ایجادشده معتبر نیست');
                    }
                    return ['escrow_id' => $res['escrow_id'], 'total_amount' => $total, 'currency' => $currency];
                },
                function($err, $res) use ($self, $userId) {
                    // The whole creation saga is inside Database::transactional().
                    // Wallet hold, escrow row and idempotency record are rolled back
                    // together by the outer transaction. Compensating with deposit
                    // or state-only refund here would double-credit balance or leave
                    // locked funds inconsistent.
                    $self->logger->warning('ad_creation.financial_compensation_deferred_to_transaction_rollback', [
                        'user_id' => $userId,
                        'escrow_id' => $res['escrow_id'] ?? null,
                        'error' => $err->getMessage(),
                    ]);
                }
            )
            ->addStep(
                'create_ad_record',
                function($ctx) use ($self, $userId) {
                    $adapter = $self->getAdapter($ctx['ad_type']);
                    // C06-باگ۴: گارد replay — اگر همین کلید idempotency قبلاً اجرا شده و
                    // اسکرو به آگهی bind شده باشد، آگهیِ موجود برگردانده می‌شود
                    // (نه ساخت آگهی دوم با همان اسکرو).
                    if (($ctx['idempotency_key'] ?? null) !== null && (string)$ctx['idempotency_key'] !== ''
                        && !empty($ctx['escrow_id'])
                    ) {
                        $bound = $self->db->fetch(
                            "SELECT order_id FROM escrow_transactions WHERE id = ? AND order_id <> ? AND order_id <> '' LIMIT 1",
                            [(int)$ctx['escrow_id'], (string)$ctx['saga_execution_id']]
                        );
                        if ($bound !== null && $bound !== false && is_object($bound) && isset($bound->order_id) && (string)$bound->order_id !== '') {
                            $existingAd = $self->db->fetch(
                                "SELECT id FROM ads WHERE id = ? AND user_id = ? AND type = ? AND deleted_at IS NULL LIMIT 1",
                                [(int)$bound->order_id, $userId, $ctx['ad_type']]
                            );
                            if ($existingAd !== null && $existingAd !== false && is_object($existingAd) && isset($existingAd->id)) {
                                return ['ad_id' => (int)$existingAd->id];
                            }
                        }
                    }
                    // فراخوانی آداپتر برای ایجاد رکورد (آداپترها باید برای عدم مدیریت تراکنش اصلاح شوند)
                    $result = $adapter->create($userId, $ctx);
                    if (empty($result['success'])) throw new \Core\Exceptions\ApplicationException(is_string($result['message'] ?? null) ? $result['message'] : 'خطا در ثبت آگهی');
                    $resultData = is_array($result['data'] ?? null) ? $result['data'] : [];
                    $adId = $resultData['id'] ?? $result['ad_id'] ?? null;
                    if (!is_int($adId) && !(is_string($adId) && ctype_digit($adId))) throw new \Core\Exceptions\ApplicationException('شناسه آگهی ایجادشده معتبر نیست');
                    return ['ad_id' => (int)$adId];
                },
                function($err, $res) use ($self) {
                    if (isset($res['ad_id'])) {
                        $self->adsRepository->update($res['ad_id'], ['status' => 'rejected']);
                    }
                }
            )
            ->addStep(
                'bind_ad_escrow',
                function($ctx) use ($self) {
                    if (!empty($ctx['escrow_id']) && !empty($ctx['ad_id'])) {
                        $orderType = match (is_string($ctx['ad_type'] ?? null) ? $ctx['ad_type'] : '') {
                            'custom_task' => 'custom_task_budget',
                            'seo' => 'seo_ad_budget',
                            'social_task' => 'social_task_budget',
                            'adtube' => 'adtube_budget',
                            'banner' => 'banner_budget',
                            'notification' => 'notification_ad_budget',
                            default => 'ad_creation_' . (is_string($ctx['ad_type'] ?? null) ? $ctx['ad_type'] : 'unknown'),
                        };
                        if (in_array($orderType, ['custom_task_budget', 'seo_ad_budget', 'social_task_budget', 'adtube_budget', 'banner_budget', 'notification_ad_budget'], true)) {
                            $self->db->query(
                                "UPDATE escrow_transactions SET order_id = ?, order_type = ?, updated_at = NOW() WHERE id = ?",
                                [(string)$ctx['ad_id'], $orderType, (int)$ctx['escrow_id']]
                            );
                            // C06-باگ۸: اسکرو بعد از bind باید pending → in_escrow شود؛
                            // وگرنه کدهایی که فقط in_escrow را می‌پذیرند این کمپین را
                            // «بدون اسکرو» می‌بینند. فقط اگر هنوز pending است.
                            $escrowState = $self->db->fetch(
                                "SELECT status FROM escrow_transactions WHERE id = ? LIMIT 1",
                                [(int)$ctx['escrow_id']]
                            );
                            if ($escrowState !== null && $escrowState !== false && is_object($escrowState)
                                && ($escrowState->status ?? null) === 'pending'
                            ) {
                                $confirmed = $self->escrow->confirmHold(
                                    (int)$ctx['ad_id'],
                                    (string)$orderType,
                                    (int)$ctx['user_id'],
                                    'ad_creation_confirm_' . (string)$ctx['ad_id']
                                );
                                if (empty($confirmed['ok'])) {
                                    throw new \Core\Exceptions\ApplicationException(is_string($confirmed['error'] ?? null) ? $confirmed['error'] : 'خطا در تأیید صندوق امانات کمپین.');
                                }
                            }
                        }
                    }
                    return [];
                },
                null
            )
            ->addStep(
                'apply_coupon',
                function($ctx) use ($self, $userId, $coupon) {
                    // ═══ 🛡️ FIX-COUPON-ADS-CAMPAIGN (بخش ۳/۳) ═══
                    // ثبت اتمیک مصرف کوپن داخل همان تراکنشِ ساگا (الگوی story_order):
                    // اگر رقبی آخرین ظرفیت را برده باشد، کل ساخت کمپین rollback می‌شود.
                    if (!is_array($coupon) || (int)($coupon['coupon_id'] ?? 0) <= 0) {
                        return ['coupon_redeemed' => false];
                    }
                    $adId = (int)($ctx['ad_id'] ?? 0);
                    if ($adId <= 0) {
                        throw new \Core\Exceptions\ApplicationException('شناسه کمپین برای ثبت کد تخفیف نامعتبر است.');
                    }

                    // Replay guard: اگر همین کمپین قبلاً کوپن خورده باشد (idempotent
                    // retry)، ثبت دوباره نکن و موفق برگرد (بدون خطا).
                    $already = $self->db->fetch(
                        "SELECT id FROM coupon_redemptions WHERE entity_type = ? AND entity_id = ? LIMIT 1",
                        ['ads_campaign', $adId]
                    );
                    if ($already !== null && $already !== false) {
                        return ['coupon_redeemed' => true, 'replayed' => true];
                    }

                    $couponService = $self->getCouponService();
                    if ($couponService === null) {
                        throw new \Core\Exceptions\ApplicationException('سیستم کد تخفیف در دسترس نیست؛ ساخت کمپین لغو شد.');
                    }
                    // R15 راند ۸۸ — توکن اعتبارسنجی اکنون مصرف می‌شود (single-use binding بین اعتبارسنجی و برداشت):
                    // توکن کلاینت در صورت حضور، وگرنه توکن تازه‌ی validateAndCalculateِ همین جریانِ ساخت؛
                    // هر دو با مبالغِ همین redeem هم‌خوان مینت شده‌اند، پس همیشه مصرف می‌شوند.
                    $redeemToken = trim(str_value($coupon['validation_token'] ?? ''));
                    $redeemed = $couponService->redeem(
                        (int)$coupon['coupon_id'],
                        $userId,
                        (string)$coupon['original_total'],
                        (string)$coupon['discount'],
                        (string)$coupon['paid'],
                        is_string($ctx['currency'] ?? null) ? (string)$ctx['currency'] : 'irt',
                        'ads_campaign',
                        $adId,
                        $redeemToken !== '' ? $redeemToken : null,
                        // 🛡️ FIX-10a-F4 (R10 audit P2): اعتبارسنجیِ کاملِ لحظهٔ مصرف
                        // (فعال/انقضا/applicability/min_purchase/سقف تخفیف) درونِ همان
                        // تراکنشِ ساگا — کوپنِ غیرفعال/منقضی‌شده بین quote و apply
                        // کل ساخت کمپین را rollback می‌کند (fail-closed).
                        'ads_campaign'
                    );
                    if (!$redeemed) {
                        throw new \Core\Exceptions\ApplicationException('ثبت مصرف کد تخفیف ناموفق بود؛ کمپین ثبت نشد.');
                    }

                    // درصد کارمزد مؤثر روی رکورد کمپین ذخیره می‌شود تا همه‌ی مسیرهای
                    // تسویه (delivery burn / partial release) با نرخِ پس از تخفیف
                    // کار بکنند. آداپترها مقدار تنظیمات عمومی را نوشته‌اند؛ اینجا
                    // override می‌شود.
                    // 🛡️ FIX-SEO23-COUPON-READER: مقدار از کانال پیلاد خوانده می‌شود
                    // (coupon_site_commission_percent) با گارد تطابق با quote —
                    // قرینِ coupon_charge_total؛ واگرایی دو کانال = fail-loud + rollback.
                    $feePercentEff = self::resolveCouponCommissionChannel(is_array($ctx) ? $ctx : [], $coupon);
                    $self->db->query(
                        "UPDATE ads SET site_commission_percent = ?, updated_at = NOW() WHERE id = ?",
                        [$feePercentEff, $adId]
                    );

                    // متادیتای کمپین برای شفافیت مالی و پنل ادمین
                    $existingMeta = $self->db->fetch("SELECT metadata FROM ads WHERE id = ? LIMIT 1", [$adId]);
                    $meta = [];
                    if ($existingMeta !== null && $existingMeta !== false && is_object($existingMeta)
                        && is_string($existingMeta->metadata ?? null) && $existingMeta->metadata !== ''
                    ) {
                        $decoded = json_decode($existingMeta->metadata, true);
                        if (is_array($decoded)) $meta = $decoded;
                    }
                    $meta['coupon'] = [
                        'coupon_id'       => (int)$coupon['coupon_id'],
                        'coupon_code'     => (string)$coupon['coupon_code'],
                        'discount_amount' => (string)$coupon['discount'],
                        'fee_discount'    => (string)($coupon['fee_discount'] ?? '0'),
                        'budget_discount' => (string)($coupon['budget_discount'] ?? '0'),
                        'paid_amount'     => (string)$coupon['paid'],
                        'original_total'  => (string)$coupon['original_total'],
                    ];
                    $self->db->query(
                        "UPDATE ads SET metadata = ?, updated_at = NOW() WHERE id = ?",
                        [json_encode($meta, JSON_UNESCAPED_UNICODE), $adId]
                    );

                    $self->logger->info('ads.coupon_applied', [
                        'ad_id'      => $adId,
                        'coupon_id'  => (int)$coupon['coupon_id'],
                        'user_id'    => $userId,
                        'discount'   => (string)$coupon['discount'],
                        'paid'       => (string)$coupon['paid'],
                        'fee_percent_eff' => (string)($coupon['fee_percent_eff'] ?? '0'),
                    ]);
                    return ['coupon_redeemed' => true];
                },
                null
            )
            ->execute();
        });
        };

        // 🛡️ FIX-X200 (راند ۵۲): idempotency بیرونیِ ساگا با کلید کلاینت.
        // قبلاً retry/double-click با همان کلید، escrow.holdFunds را با
        // order_id=ساگای تازه صدا می‌زد و CORE-049 (مقایسهٔ امضای پیلود) آن را
        // «Collision» می‌گرفت → rollback کامل → پیام عمومیِ گمراه‌کننده به کلاینت
        // (هرچند پول همیشه امن بود). حالا کلیدِ بیرونیِ ثابت، نتیجهٔ اصلی
        // (همان ad_id) را به replay برمی‌گرداند — همان قصد C06-باگ۴.
        // توجه: callback عمداً فقط «نتیجهٔ حداقلی ۴فیلدی» را برمی‌گرداند چون
        // انبار idempotency نتیجه‌های بزرگ را به ۲۰ کلید اول برش می‌زد و ad_id می‌افتاد.
        $finalize = function ($sagaResult): array {
            if (!is_array($sagaResult) || !isset($sagaResult['ad_id'], $sagaResult['escrow_id'], $sagaResult['total_amount'], $sagaResult['currency'])
                || !is_int($sagaResult['ad_id']) || !is_int($sagaResult['escrow_id']) || !is_string($sagaResult['total_amount']) || !is_string($sagaResult['currency'])) {
                throw new \RuntimeException('Ad creation saga returned an invalid result');
            }
            return [
                'ad_id'        => (int)$sagaResult['ad_id'],
                'escrow_id'    => (int)$sagaResult['escrow_id'],
                'total_amount' => (string)$sagaResult['total_amount'],
                'currency'     => (string)$sagaResult['currency'],
            ];
        };

        if ($idempotencyKey !== null && trim((string)$idempotencyKey) !== '' && $this->idempotencyService !== null) {
            // 🛡️ FIX-S20-CLOSE-F3 (پایان‌کار بازبینی S20 — یافتهٔ ۲ — شکاف ب): پیلادِ
            // ثبت‌شده در idempotency دیگر خالی نیست — اثر انگشتِ محتوای فرمان در
            // آن می‌نشیند (data_hash در IdempotencyKey::run). نتیجه:
            //   - retry همان فرمان (همان محتوا + همان کلید) → همان نتیجه replay؛
            //   - همان کلید + محتوای متفاوت → RuntimeException 409 (Collision)
            //     از لایهٔ CORE-049 — نه replay بی‌صدای نتیجهٔ قدیمی.
            $signaturePayload = ($payloadFingerprint !== null && $payloadFingerprint !== '')
                ? ['payload_fingerprint' => $payloadFingerprint]
                : [];
            $result = $this->idempotencyService->execute(
                'ad_creation_saga',
                $userId,
                $signaturePayload,
                fn () => $finalize($runSaga()),
                'ad_create_' . $type . '_' . trim((string)$idempotencyKey)
            );
        } else {
            $result = $finalize($runSaga());
        }

        if (!is_array($result)) {
            throw new \RuntimeException('Ad creation saga returned an invalid result');
        }
        /** @var AdCreationResult $result */
        return $result;
    }

    /**
     * دریافت Adapter برای نوع سیستم
     */
    public function getAdapter(string $type): AdSystemContract
    {
        if (!isset($this->adapters[$type])) {
            throw new RuntimeException("نوع سیستم تبلیغاتی '{$type}' نامعتبر است.");
        }
        return $this->adapters[$type];
    }

    /**
     * 🛡️ FIX-COUPON-ADS-CAMPAIGN — دسترسی امن به سرویس کوپن (nullable autowire)
     */
    public function getCouponService(): ?CouponService
    {
        return $this->couponService;
    }

    // سایر متدها (بدون تغییر منطق قبلی برای حفظ سازگاری)
    /**
     * @param AdCreationInput $data
     * @return array<string, mixed>
     */
    public function validateAd(string $type, array $data, bool $isUpdate = false): array { return $this->getAdapter($type)->validate($data, $isUpdate); }
    public function isExpired(string $type, int $adId): bool { return $this->getAdapter($type)->isExpired($adId); }
    /** @param AdCreationInput $context */
    public function calculateCost(string $type, string $amount, array $context = []): string { return $this->getAdapter($type)->calculateCost($amount, $context); }
    /** @return list<\stdClass> */
    public function getUserAds(int $userId): array { return $this->adsRepository->where('user_id', '=', $userId)->whereNull('deleted_at')->orderBy('created_at', 'DESC')->get() ?: []; }
    /** @return array{success: bool, message: string, is_active?: int, status?: string} */
    public function toggleAdStatus(int $adId, int $userId): array {
        $ad = $this->toObject($this->adsRepository->find($adId));
        if (!$ad || !isset($ad->id) || (int)$ad->user_id !== $userId) return ['success' => false, 'message' => 'آگهی یافت نشد.'];
        if (in_array((string)$ad->status, ['completed', 'rejected', 'cancelled', 'expired'], true)) {
            return ['success' => false, 'message' => 'این کمپین قابل توقف/فعال‌سازی نیست.'];
        }
        // 🛡️ FIX H-13 (admin-approval bypass): کمپین‌های در انتظار بررسی/تأیید
        // مدیریت (و پیش‌نویس‌ها) از این مسیرِ مالک قابل toggle نیستند — قبلاً
        // دو بار toggle روی کمپین pending_review (توقفِ مجازی با is_active=0 و
        // سپس فعال‌سازی) آن را بدون تأیید ادمین active می‌کرد. فعال‌سازی مجدد
        // فقط از وضعیت paused (کمپینِ قبلاً تأییدشده) و توقف فقط از وضعیت‌های
        // زنده (active/approved) مجاز است؛ تأیید از مسیر ادمین
        // (AdsBudgetSettlementService::applyAdminAction) انجام می‌شود.
        $currentStatus = (string)$ad->status;
        $currentActive = (int)($ad->is_active ?? 1);
        $isLiveState = in_array($currentStatus, ['active', 'approved'], true);
        $isPausedState = $currentStatus === 'paused'
            || ($isLiveState && $currentActive === 0);
        if (!$isLiveState && !$isPausedState) {
            if (in_array($currentStatus, ['pending', 'pending_review', 'draft'], true)) {
                return ['success' => false, 'message' => 'این کمپین در انتظار بررسی/تأیید مدیریت است و تا تأیید ادمین قابل توقف یا فعال‌سازی نیست.'];
            }
            return ['success' => false, 'message' => 'این کمپین در وضعیت فعلی قابل توقف/فعال‌سازی نیست.'];
        }
        $newStatus = $isPausedState ? 'active' : 'paused';
        $newActive = $isPausedState ? 1 : 0;
        $this->adsRepository->update($adId, ['is_active' => $newActive, 'status' => $newStatus, 'updated_at' => date('Y-m-d H:i:s')]);
        return ['success' => true, 'message' => $newActive ? 'کمپین فعال شد.' : 'کمپین متوقف شد.', 'is_active' => $newActive, 'status' => $newStatus];
    }

    /**
     * User cancellation is authorized and settled by the same canonical budget
     * path used by administrator actions and lifecycle reconciliation. This
     * prevents the manager from duplicating wallet/locked/escrow mutations.
     *
     * @return array{success: bool, message: string, refund_amount?: string}
     */
    public function cancelAd(int $adId, int $userId, string $reason = 'لغو توسط تبلیغ‌دهنده'): array
    {
        /** @var array{success: bool, message: string, refund_amount?: string} $result */
        $result = $this->adsBudgetSettlement->refundRemainingBudget(
            $adId,
            'cancelled',
            $reason,
            'user_' . $userId,
            $userId
        );
        return $result;
    }

    /**
     * دریافت آمار خلاصه آگهی‌های کاربر (برای داشبورد تبلیغ‌دهنده)
     */
    /** @return array<string, mixed> */
    public function getAdSummary(int $userId): array
    {
        // Compatibility: older installations may not have the phase-4 spent_budget column yet.
        // UI summary must not fail before migrations are applied; fall back to total_budget - remaining_budget.
        $spentExpr = $this->adsColumnExists('spent_budget')
            ? 'COALESCE(spent_budget, total_budget - remaining_budget)'
            : '(total_budget - remaining_budget)';

        $stats = $this->toObject($this->db->fetch(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status IN ('active','approved') THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN status IN ('pending','pending_review') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = 'paused' THEN 1 ELSE 0 END) AS paused,
                SUM(CASE WHEN status IN ('rejected','cancelled','expired') THEN 1 ELSE 0 END) AS closed,
                COALESCE(SUM(total_budget), 0) AS total_budget,
                COALESCE(SUM(remaining_budget), 0) AS remaining_budget,
                COALESCE(SUM({$spentExpr}), 0) AS spent_budget,
                COALESCE(SUM(impressions), 0) AS total_impressions,
                COALESCE(SUM(clicks), 0) AS total_clicks
             FROM ads WHERE user_id = ? AND deleted_at IS NULL",
            [$userId]
        ));
        // FIX-S20-F3 (بازبینی بخش ۲۰): تجمیع مالی «به تفکیک ارز» — ردیف‌های irt و
        // usdt قهرمان‌های ناهم‌واحدند و SUM تختِ قبلی، مانیتای IRT را با تترِ USDT
        // جمع می‌زد و در UI با label ثابت «تومان» چاپ می‌شد. جمع تخت فقط برای
        // سازگاری مصرف‌کننده‌های قدیمی (عدد شمارش‌محور، نه پول) نگه داشته شده؛
        // مصرف‌کنندهٔ مالی باید فقط از «by_currency» بخواند.
        $byCurrencyRows = $this->db->fetchAll(
            "SELECT
                COALESCE(currency, 'irt') AS currency,
                COUNT(*) AS total,
                COALESCE(SUM(total_budget), 0) AS total_budget,
                COALESCE(SUM(remaining_budget), 0) AS remaining_budget,
                COALESCE(SUM({$spentExpr}), 0) AS spent_budget
             FROM ads WHERE user_id = ? AND deleted_at IS NULL
             GROUP BY COALESCE(currency, 'irt')",
            [$userId]
        ) ?: [];
        $byCurrency = [];
        // C06-باگ۳: آمار مالی باید decimal (رشته) بماند تا با لجر/کیف (DECIMAL) یکی باشد؛
        // float فقط در ویو برای نمایش گرد می‌شود، نه در سرویس.
        $decimalField = static function (mixed $value): string {
            if (!is_scalar($value)) return '0';
            $str = (string)$value;
            return is_numeric($str) ? $str : '0';
        };
        foreach ($byCurrencyRows as $row) {
            $cur = strtolower((string)($row->currency ?? 'irt'));
            if ($cur === '' || !in_array($cur, ['irt', 'usdt'], true)) {
                $cur = 'irt';
            }
            $byCurrency[$cur] = [
                'total'            => (int)($row->total ?? 0),
                'total_budget'     => $decimalField($row->total_budget ?? 0),
                'remaining_budget' => $decimalField($row->remaining_budget ?? 0),
                'spent_budget'     => $decimalField($row->spent_budget ?? 0),
            ];
        }
        return [
            'total'             => (int)($stats->total ?? 0),
            'active'            => (int)($stats->active ?? 0),
            'pending'           => (int)($stats->pending ?? 0),
            'completed'         => (int)($stats->completed ?? 0),
            'paused'            => (int)($stats->paused ?? 0),
            'closed'            => (int)($stats->closed ?? 0),
            'total_budget'      => $decimalField($stats->total_budget ?? 0),
            'total_invested'    => $decimalField($stats->total_budget ?? 0),
            'remaining_budget'  => $decimalField($stats->remaining_budget ?? 0),
            'spent_budget'      => $decimalField($stats->spent_budget ?? 0),
            'total_impressions' => (int)($stats->total_impressions ?? 0),
            'total_clicks'      => (int)($stats->total_clicks ?? 0),
            // FIX-S20-F3: کلید جدید — جمع‌های مالی به تفکیک ارز (['irt' => […], 'usdt' => […]])
            'by_currency'       => $byCurrency,
        ];
    }

    private function adsColumnExists(string $column): bool
    {
        static $cache = [];
        $column = (string)preg_replace('/[^a-zA-Z0-9_]/', '', $column);
        if ($column === '') return false;
        if (array_key_exists($column, $cache)) return $cache[$column];
        try {
            $exists = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ads' AND COLUMN_NAME = ?",
                [$column]
            ) > 0;
            return $cache[$column] = $exists;
        } catch (\Throwable) {
            return $cache[$column] = false;
        }
    }

    /**
     * دریافت اجراها/کلیک‌ها/submissionهای یک آگهی بر اساس نوع
     */
    /** @return list<\stdClass> */
    public function getAdExecutions(int $adId, string $type): array
    {
        try {
            return match ($type) {
                'custom_task' => $this->db->query(
                    "SELECT s.*, u.username, u.full_name, COALESCE(u.full_name, u.username, CONCAT('کاربر #', s.worker_id)) AS executor
                     FROM custom_task_submissions s
                     LEFT JOIN users u ON u.id = s.worker_id
                     WHERE s.task_id = ? ORDER BY s.created_at DESC LIMIT 100",
                    [$adId]
                )->fetchAll(\PDO::FETCH_OBJ) ?: [],
                'social_task' => $this->db->query(
                    "SELECT e.*, u.username, u.full_name
                     FROM social_task_executions e
                     LEFT JOIN users u ON u.id = e.executor_id
                     WHERE e.ad_id = ? ORDER BY e.created_at DESC LIMIT 100",
                    [$adId]
                )->fetchAll(\PDO::FETCH_OBJ) ?: [],
                'seo' => $this->db->query(
                    "SELECT ex.*, u.username, u.full_name
                     FROM seo_executions ex
                     LEFT JOIN users u ON u.id = ex.user_id
                     WHERE ex.ad_id = ? ORDER BY ex.created_at DESC LIMIT 100",
                    [$adId]
                )->fetchAll(\PDO::FETCH_OBJ) ?: [],
                'adtube' => $this->db->query(
                    "SELECT av.*, u.username, u.full_name
                     FROM adtube_views av
                     LEFT JOIN users u ON u.id = av.executor_id
                     WHERE av.ad_id = ? ORDER BY av.created_at DESC LIMIT 100",
                    [$adId]
                )->fetchAll(\PDO::FETCH_OBJ) ?: [],
                'banner' => $this->db->query(
                    "SELECT bc.*, u.username, u.full_name
                     FROM banner_clicks bc
                     LEFT JOIN users u ON u.id = bc.user_id
                     WHERE bc.banner_id = ? ORDER BY bc.clicked_at DESC LIMIT 100",
                    [$adId]
                )->fetchAll(\PDO::FETCH_OBJ) ?: [],
                default => [],
            };
        } catch (\Throwable $e) {
            $this->logger->warning('ad_system.get_executions_failed', [
                'ad_id' => $adId, 'type' => $type, 'error' => $e->getMessage()
            ]);
            return [];
        }
    }
}
