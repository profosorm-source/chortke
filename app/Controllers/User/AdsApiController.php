<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Services\AdSystemManager;
use App\Models\Ads;
use App\Services\Settings\AppSettings;
use Core\Request;

/**
 * AdsApiController — AJAX endpoints for the Unified Ad Wizard.
 * Provides progressive validation, cost preview, and type metadata.
 */
class AdsApiController extends BaseController
{
    private AdSystemManager $adManager;

    public function __construct(
        AdSystemManager $adManager,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        // 🛡️ FIX-PS-C2: $appSettings هرگز خوانده نمی‌شد (dead) — حذف شد
        $this->adManager = $adManager;
        parent::__construct(null, null, null, null, $logger);
    }

    /**
     * GET /api/ads/type-info
     * Returns metadata, icon, description, and required fields for each ad type.
     */
    public function typeInfo(): void
    {
        $type = $this->request->query('type');
        $types = $this->buildTypeRegistry();

        if ($type && isset($types[$type])) {
            $this->response->json(['success' => true, 'data' => $types[$type]]); // FIX-R20-B1
            return;
        }

        $this->response->json(['success' => true, 'types' => $types]); // FIX-R20-B1
    }

    /**
     * POST /api/ads/validate-field
     * Real-time field validation (single-field AJAX check before full submit).
     */
    public function validateField(): void
    {
        $data = is_array($this->request->input()) ? $this->request->input() : [];

        $type = $data['ad_type'] ?? null;
        $field = $data['field'] ?? null;
        $value = $data['value'] ?? null;

        if (!$type || !$field) {
            $this->response->json(['success' => false, 'message' => 'نوع تبلیغ و نام فیلد الزامی است.']); // FIX-R20-B1
            return;
        }

        try {
            // File fields are validated in /ads/store after upload. For realtime wizard UX,
            // presence of a selected file is enough to unlock the next step.
            if ($type === 'banner' && $field === 'image' && trim((string)$value) !== '') {
                $this->response->json(['success' => true, 'field' => $field, 'errors' => [], 'message' => 'فایل انتخاب شد']); // FIX-R20-B1
                return;
            }

            $adapter = $this->adManager->getAdapter($type);
            // Perform full validation on the partial data available
            $partial = array_merge($data, [$field => $value]);
            $result = $adapter->validate($partial);

            $fieldErrors = [];
            if (!$result['valid']) {
                // Try to extract only errors related to this field
                $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
                foreach ($errors as $err) {
                    if (is_string($err) && (str_contains($err, $field) || $this->fieldMatchesError($field, $err))) {
                        $fieldErrors[] = $err;
                    }
                }
            }

            // FIX-R20-B1: خروجی از طریق لایه Response فریم‌ورک (به‌جای echo خام)
            $this->response->json([
                'success' => empty($fieldErrors),
                'field' => $field,
                'errors' => $fieldErrors,
                'message' => empty($fieldErrors) ? 'معتبر است' : null,
            ]);
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e; // FIX-R20-B1: پاسخ در حال ارسال نباید در catch عمومی قورت داده شود (الگوی AdminAnalyticsController)
        } catch (\Exception $e) {
            $this->logger->warning('api.validate_field.failed', ['type' => $type, 'field' => $field, 'error' => $e->getMessage()]);
            $isDomain = $e instanceof \Core\Exceptions\BusinessException || $e instanceof \InvalidArgumentException;
            $msg = $isDomain ? $e->getMessage() : 'خطا در اعتبارسنجی فیلد';
            $this->response->json(['success' => false, 'message' => $msg]); // FIX-R20-B1
        }
    }

    /**
     * POST /api/ads/preview-cost
     * Calculates budget, site fee, and total cost without side effects.
     *
     * 🛡️ FIX-ADS-PREVIEW-BASIS (pre-existing): برای کمپین‌های بودجه‌ای (seo/banner/
     * notification) پیش‌نمایش قبلاً min_payout×۱ نشان می‌داد (چون min_payout داخل
     * price_per_task می‌افتاد) در حالی که موقع ثبت، خودِ بودجه برداشت می‌شد.
     * همچنین کارمزد حالا مستقیماً از همان آداپتورِ ثبت (calculateCost) گرفته می‌شود
     * تا کلید/پیش‌فرض‌ها (مثل seo=15% و notification=15%) بین پیش‌نمایش و برداشت
     * واقعی هرگز مغایرت نداشته باشد.
     *
     * 🛡️ FIX-COUPON-ADS-CAMPAIGN: پارامتر coupon_code → همان موتور محاسبه‌ی ثبت
     * (AdSystemManager::quoteCoupon) پاسخ می‌دهد؛ قانون تقسیم تخفیف:
     * اول از کارمزد، مازاد از بودجه کمپین.
     */
    public function previewCost(): void
    {
        $data = is_array($this->request->input()) ? $this->request->input() : [];

        $type = $data['ad_type'] ?? null;
        $pricePerTask = (float) ($data['price_per_task'] ?? 0);
        $quantity = (int) ($data['total_count'] ?? $data['quantity'] ?? $data['expected_users'] ?? 1);
        $budget = (float) ($data['budget'] ?? $data['total_budget'] ?? 0);

        if (!$type) {
            $this->response->json(['success' => false, 'message' => 'نوع تبلیغ الزامی است.']); // FIX-R20-B1
            return;
        }

        try {
            $adapter = $this->adManager->getAdapter((string)$type);

            // مبنای بودجه — دقیقاً مثل AdSystemManager::create:
            // انواع بودجه‌ای → خودِ بودجه؛ انواع تسکی → قیمت×تعداد
            $isBudgetBased = in_array($type, ['seo', 'banner', 'notification'], true);
            if ($isBudgetBased && $budget > 0) {
                $totalBudget = $budget;
            } elseif ($pricePerTask > 0) {
                $totalBudget = $pricePerTask * max(1, $quantity);
            } else {
                $totalBudget = $budget;
            }

            // FIX-CY3-A6 (یافتهٔ ۶ بچ CY3): ارز پیش‌نمایش از فرم ویزارد (فیلد
            // انتخاب ارز) یا ارز فعال پلتفرم — قبلاً 'irt' هاردکد بود و در حالت
            // تتری پروژه، مبالغ پیش‌نمایش با برچسب غلط نمایش داده می‌شد.
            $currency = strtolower(trim(str_value($data['currency'] ?? '')));
            if ($currency !== 'irt' && $currency !== 'usdt') {
                $currency = function_exists('currency_active') ? currency_active() : 'irt';
                if ($currency !== 'usdt') $currency = 'irt';
            }
            // کارمزد از همان آداپتور ثبت (تک‌منبع حقیقت — بدون تکرار کلیدهای تنظیمات)
            $feeStr = $this->adManager->calculateCost((string)$type, (string)$totalBudget, $data);
            $siteFee = (float)$feeStr;
            $totalWithFee = $totalBudget + $siteFee;

            // Estimate reach (برای سئو، هر بازدید ≈ حداقل پرداخت)
            $reachPrice = $pricePerTask > 0 ? $pricePerTask : (float)($data['min_payout'] ?? 0);
            $estimatedReach = $this->estimateReach((string)$type, $quantity, $budget, $reachPrice);

            $preview = [
                'base_budget' => round($totalBudget, 2),
                'site_fee_percent' => $totalBudget > 0 ? round(($siteFee / $totalBudget) * 100, 2) : 0,
                'site_fee_amount' => round($siteFee, 2),
                'total_with_fee' => round($totalWithFee, 2),
                'estimated_reach' => $estimatedReach,
                'currency' => $currency,
                'currency_label' => function_exists('currency_label') ? currency_label($currency) : ($currency === 'usdt' ? 'تتر' : 'تومان'),
            ];

            // ═══ 🛡️ FIX-COUPON-ADS-CAMPAIGN: پیش‌نمایش تخفیف ═══
            $couponCode = strtoupper(trim((string)($data['coupon_code'] ?? '')));
            if ($couponCode !== '') {
                $userId = (int)user_id();
                $quote = $this->adManager->quoteCoupon((string)$type, $userId, $data);
                if (empty($quote['ok'])) {
                    $preview['coupon'] = [
                        'valid' => false,
                        'coupon_code' => $couponCode,
                        'message' => str_value($quote['error'] ?? 'کد تخفیف معتبر نیست.'),
                    ];
                } else {
                    // R15 (راند ۸۸): validation_token به کلاینت برمی‌گردد تا در
                    // /ads/store به‌عنوان coupon_token بازفرستاده و در مرحله‌ی
                    // apply_coupon مصرف شود (single-use binding).
                    $preview['coupon'] = [
                        'valid' => true,
                        'coupon_code' => str_value($quote['coupon_code'] ?? $couponCode),
                        'discount_amount' => (float)($quote['discount'] ?? 0),
                        'fee_discount' => (float)($quote['fee_discount'] ?? 0),
                        'budget_discount' => (float)($quote['budget_discount'] ?? 0),
                        'base_budget' => (float)($quote['base_budget'] ?? $totalBudget),
                        'site_fee_amount' => (float)bcsub((string)($quote['fee'] ?? '0'), (string)($quote['fee_discount'] ?? '0'), 8),
                        'effective_budget' => (float)($quote['effective_budget'] ?? 0),
                        'effective_total_count' => $quote['effective_total_count'] ?? null,
                        'total_with_fee' => (float)($quote['paid'] ?? $totalWithFee),
                        'validation_token' => str_value($quote['validation_token'] ?? ''),
                        'message' => 'کد تخفیف اعمال شد.',
                    ];
                }
            }

            // FIX-R20-B1: خروجی از طریق لایه Response فریم‌ورک (به‌جای echo خام)
            $this->response->json([
                'success' => true,
                'preview' => $preview,
            ]);
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e; // FIX-R20-B1: پاسخ در حال ارسال نباید در catch عمومی قورت داده شود (الگوی AdminAnalyticsController)
        } catch (\Exception $e) {
            $this->logger->warning('api.preview_cost.failed', ['type' => $type, 'error' => $e->getMessage()]);
            $isDomain = $e instanceof \Core\Exceptions\BusinessException || $e instanceof \InvalidArgumentException;
            $msg = $isDomain ? $e->getMessage() : 'خطا در محاسبه هزینه کمپین';
            $this->response->json(['success' => false, 'message' => $msg]); // FIX-R20-B1
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return array<string, array<string, mixed>> */
    private function buildTypeRegistry(): array
    {
        $registry = [
            'social_task' => [
                'label' => 'شبکه‌های اجتماعی',
                'icon' => 'group',
                'description' => 'فالو، لایک، کامنت، عضویت و... در اینستاگرام، تلگرام و توییتر',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'عنوان تبلیغ', 'required' => true],
                    ['name' => 'platform', 'type' => 'select', 'label' => 'پلتفرم', 'options' => ['instagram', 'telegram', 'twitter', 'tiktok'], 'required' => true],
                    ['name' => 'task_type', 'type' => 'select', 'label' => 'نوع تسک', 'options' => ['follow', 'like', 'comment', 'share', 'join', 'subscribe'], 'required' => true],
                    ['name' => 'target_link', 'type' => 'text', 'label' => 'آیدی یا لینک صفحه', 'required' => true, 'placeholder' => '@username یا https://...'],
                    ['name' => 'price_per_task', 'type' => 'number', 'label' => 'پاداش هر تسک (تومان)', 'min' => 100, 'step' => 100, 'required' => true],
                    ['name' => 'total_count', 'type' => 'number', 'label' => 'تعداد تسک', 'min' => 1, 'required' => true],
                    ['name' => 'description', 'type' => 'textarea', 'label' => 'توضیحات تکمیلی', 'required' => false],
                ],
                'fee_percent_key' => 'social_task_site_fee_percent',
                'min_price_key' => 'social_task_min_price',
            ],
            'adtube' => [
                'label' => 'AdTube',
                'icon' => 'play_circle',
                'description' => 'نمایش ویدیوهای یوتیوب — کاربران برای تماشای ویدیو پاداش دریافت می‌کنند',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'عنوان ویدیو', 'required' => true],
                    ['name' => 'target_link', 'type' => 'url', 'label' => 'لینک ویدیوی یوتیوب', 'required' => true, 'placeholder' => 'https://youtube.com/watch?v=...'],
                    // 🛡️ FIX-YT-7 (تصمیم ۲-گزینه A): مدت واقعی ویدیو اجباری — بدون پیش‌فرض
                    ['name' => 'video_duration_seconds', 'type' => 'number', 'label' => 'مدت واقعی ویدیو (ثانیه)', 'min' => 10, 'max' => 7200, 'step' => 5, 'required' => true, 'hint' => 'مدت دقیق ویدیو را وارد کنید؛ تایمر تماشا و تسویه پاداش بر همین مدت سنجیده می‌شود و اختلاف بیش از ۱۰٪ با پلیر واقعی، اجرا را نامعتبر می‌کند.'],
                    ['name' => 'price_per_task', 'type' => 'number', 'label' => 'پاداش هر نمایش (تومان)', 'min' => 100, 'step' => 100, 'required' => true],
                    ['name' => 'total_count', 'type' => 'number', 'label' => 'تعداد نمایش', 'min' => 1, 'required' => true],
                    ['name' => 'description', 'type' => 'textarea', 'label' => 'توضیحات', 'required' => false],
                ],
                'fee_percent_key' => 'adtube_site_fee_percent',
                'min_price_key' => 'adtube_min_price_per_view',
            ],
            'custom_task' => [
                'label' => 'تسک سفارشی',
                'icon' => 'assignment',
                'description' => 'ثبت‌نام، نصب اپ، کد، لینک، فایل یا هر مأموریت سفارشی با مدرک تعریف‌شده',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'عنوان تسک', 'required' => true],
                    ['name' => 'description', 'type' => 'textarea', 'label' => 'شرح تسک', 'required' => true],
                    ['name' => 'link', 'type' => 'url', 'label' => 'لینک هدف (اختیاری)', 'required' => false],
                    ['name' => 'proof_type', 'type' => 'select', 'label' => 'نوع مدرک', 'options' => ['text', 'code', 'url', 'screenshot', 'file', 'video'], 'required' => true],
                    ['name' => 'proof_description', 'type' => 'textarea', 'label' => 'دستورالعمل مدرک', 'required' => true, 'hint' => 'دقیق بنویسید چه چیزی قابل قبول است؛ مثال: کد پیگیری، لینک پروفایل، اسکرین‌شات، فایل PDF و ...'],
                    ['name' => 'price_per_task', 'type' => 'number', 'label' => 'پاداش هر تسک (تومان)', 'min' => 100, 'step' => 100, 'required' => true],
                    ['name' => 'total_count', 'type' => 'number', 'label' => 'تعداد درخواست', 'min' => 1, 'required' => true],
                    ['name' => 'deadline_hours', 'type' => 'number', 'label' => 'مهلت انجام (ساعت)', 'min' => 1, 'max' => 168, 'default' => 24, 'required' => false],
                ],
                'fee_percent_key' => 'custom_task_site_fee_percent',
                'min_price_key' => 'custom_task_min_price',
            ],
            'seo' => [
                'label' => 'سئو و کلیک',
                'icon' => 'search',
                'description' => 'جستجوی گوگل، بازدید سایت و کلیک هدفمند',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'عنوان کمپین', 'required' => true],
                    ['name' => 'target_link', 'type' => 'url', 'label' => 'آدرس سایت', 'required' => true],
                    ['name' => 'keyword', 'type' => 'text', 'label' => 'کلمه کلیدی', 'required' => true],
                    ['name' => 'budget', 'type' => 'number', 'label' => 'بودجه کل (تومان)', 'min' => 50000, 'step' => 1000, 'required' => true],
                    ['name' => 'min_payout', 'type' => 'number', 'label' => 'حداقل پرداخت (تومان)', 'min' => 1000, 'required' => true],
                    ['name' => 'max_payout', 'type' => 'number', 'label' => 'حداکثر پرداخت (تومان)', 'min' => 1000, 'required' => true],
                    // 🛡️ FIX-SEO-23-01 (فاز ۲ — وضعیت سه‌حالته): کانال اثبات فرود این آگهی.
                    // off = همان مهر کلیک فاز ۱ (پیش‌فرض)؛ pixel/postback = توکن فرود به
                    // آدرس هدف الصاق می‌شود و پلهٔ پاداش ۳ (سقف کامل) با تأیید تبلیغ‌دهنده
                    // باز می‌شود. کد پیکسل/راز پست‌بک و دکمهٔ تست بعد از ثبت، در صفحهٔ
                    // جزئیات آگهی در دسترس است (SeoProofController).
                    ['name' => 'seo_landing_proof_mode', 'type' => 'select', 'label' => 'اثبات فرود (ضدتقلب فاز ۲)', 'required' => true, 'default' => 'off', 'options' => [
                        ['value' => 'off',      'label' => 'غیرفعال — فقط اثبات کلیک (سقف پاداش ۸۵٪)'],
                        ['value' => 'pixel',    'label' => 'پیکسل — تصویر ردیاب روی صفحهٔ فرود (سقف ۱۰۰٪)'],
                        ['value' => 'postback', 'label' => 'پست‌بک — فراخوانی امضاشدهٔ سرور به سرور (سقف ۱۰۰٪)'],
                    ], 'hint' => 'با فعال‌سازی، پارامتر ckp به آدرس هدف الصاق می‌شود و پس از ثبت آگهی، کد آماده + دکمهٔ تست در صفحهٔ جزئیات آگهی قرار می‌گیرد. فرود اثبات‌شده پاداش را به سقف کامل می‌رساند.'],
                    ['name' => 'description', 'type' => 'textarea', 'label' => 'توضیحات', 'required' => false],
                ],
                'fee_percent_key' => 'seo_ad_site_fee_percent',
                'min_price_key' => 'seo_ad_min_payout',
            ],
            'notification' => [
                'label' => 'نوتیفیکیشن تبلیغاتی',
                'icon' => 'notifications_active',
                'description' => 'ارسال پیام تبلیغاتی هدفمند در مرکز اعلان‌ها و Push کاربران',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'عنوان پیام', 'required' => true],
                    ['name' => 'body', 'type' => 'textarea', 'label' => 'متن پیام', 'required' => true],
                    ['name' => 'target_link', 'type' => 'url', 'label' => 'لینک مقصد اختیاری', 'required' => false, 'placeholder' => 'https://...'],
                    ['name' => 'budget', 'type' => 'number', 'label' => 'بودجه کل (تومان)', 'min' => 1000, 'step' => 1000, 'required' => true],
                    ['name' => 'scheduled_time', 'type' => 'datetime-local', 'label' => 'زمان پیشنهادی ارسال', 'required' => false],
                ],
                'fee_percent_key' => 'notification_ad_fee_percent',
                'min_price_key' => 'notification_ad_min_budget',
            ],
            'banner' => [
                'label' => 'بنر',
                'icon' => 'image',
                'description' => 'نمایش بنر در سایت چرتکه',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'label' => 'عنوان بنر', 'required' => true],
                    ['name' => 'placement', 'type' => 'select', 'label' => 'موقعیت نمایش', 'options' => ['header', 'sidebar', 'footer', 'inline', 'popup'], 'required' => true],
                    ['name' => 'target_link', 'type' => 'url', 'label' => 'لینک مقصد', 'required' => true],
                    ['name' => 'image', 'type' => 'file', 'label' => 'تصویر بنر', 'required' => true, 'accept' => 'image/*'],
                    ['name' => 'budget', 'type' => 'number', 'label' => 'بودجه کل (تومان)', 'min' => 100000, 'step' => 10000, 'required' => true],
                    ['name' => 'start_date', 'type' => 'datetime-local', 'label' => 'تاریخ شروع', 'required' => false],
                    ['name' => 'end_date', 'type' => 'datetime-local', 'label' => 'تاریخ پایان', 'required' => false],
                ],
                'fee_percent_key' => 'banner_fee_percent',
                'min_price_key' => 'banner_min_budget',
            ],
        ];

        // ═══ FIX-CY3-A6 (یافتهٔ ۶ بچ CY3): فرم ویزارد آگهی دو-ارزی ═══
        // ۱) برچسب‌های «(تومان)» از ارز فعال پیروی می‌کنند (منبع واحد: currency_label)
        // ۲) فیلد انتخاب «ارز کمپین» به همهٔ انواع اضافه می‌شود — دیفالت = ارز فعال
        //    (سناریوی «کل پروژه تتر»: فرم خودکار تتر می‌شود؛ کاربر می‌تواند تومان انتخاب کند)
        // ۳) در حالت تتر، حداقل‌های HTML (min/step تومانی مثل ۱۰۰/۵۰۰۰۰) به مقیاس
        //    دلال تتر نرمال می‌شوند (گارد واقعی سمت سرور با min_price_key همان است)
        $activeCur = 'irt';
        if (function_exists('currency_active')) {
            $activeCur = currency_active() === 'usdt' ? 'usdt' : 'irt';
        }
        $curLabel = function_exists('currency_label') ? currency_label($activeCur) : ($activeCur === 'usdt' ? 'تتر' : 'تومان');
        foreach ($registry as &$typeDef) {
            if (!isset($typeDef['fields']) || !is_array($typeDef['fields'])) {
                continue;
            }
            // FIX-PHPSTAN (بچ phpstan-2026-10-30): گاردهای دفاعی isset/is_string روی
            // رجیستری ثابت، عمداً با نوع عمداً-گسترده دیده می‌شوند (شکل فیلدها
            // قراردادِ درحال-تکامل ویزارد است؛ گارد نباید با هر افزودن فیلد مرده شود).
            /** @var array<string, mixed> $f */
            foreach ($typeDef['fields'] as &$f) {
                if (isset($f['label']) && is_string($f['label'])) {
                    $f['label'] = str_replace('(تومان)', '(' . $curLabel . ')', $f['label']);
                }
                if (isset($f['placeholder']) && is_string($f['placeholder'])) {
                    $f['placeholder'] = str_replace('تومان', $curLabel, $f['placeholder']);
                }
                if ($activeCur === 'usdt' && ($f['type'] ?? '') === 'number'
                    && isset($f['min']) && is_numeric($f['min']) && (float)$f['min'] >= 100) {
                    $f['min'] = 0.01;
                    $f['step'] = 0.01;
                }
            }
            unset($f);
            $typeDef['fields'][] = [
                'name' => 'currency',
                'type' => 'select',
                'label' => 'ارز کمپین',
                'options' => [
                    ['value' => 'irt', 'label' => 'تومان'],
                    ['value' => 'usdt', 'label' => 'تتر'],
                ],
                'default' => $activeCur,
                'required' => true,
                'hint' => 'بودجه و پاداش‌های کمپین از کیف پول همین ارز نگه داشته و تسویه می‌شود.',
            ];
        }
        unset($typeDef);
        return $registry;
    }

    private function fieldMatchesError(string $field, string $error): bool
    {
        $map = [
            'title' => ['عنوان', 'title'],
            'platform' => ['پلتفرم', 'platform'],
            'task_type' => ['نوع تسک', 'task_type', 'task type'],
            'target_link' => ['لینک', 'link', 'آدرس', 'url'],
            'price_per_task' => ['قیمت', 'price', 'پاداش', 'budget'],
            'total_count' => ['تعداد', 'count', 'quantity'],
            'description' => ['توضیحات', 'description'],
            'link' => ['لینک', 'link'],
            'proof_type' => ['مدرک', 'proof'],
            'proof_description' => ['دستورالعمل', 'proof_description'],
            'deadline_hours' => ['مهلت', 'deadline'],
            'keyword' => ['کلمه کلیدی', 'keyword'],
            'min_payout' => ['حداقل پرداخت', 'min_payout'],
            'max_payout' => ['حداکثر پرداخت', 'max_payout'],
            'placement' => ['موقعیت', 'placement'],
            'image' => ['تصویر', 'image', 'banner'],
            'start_date' => ['تاریخ شروع', 'start_date'],
            'end_date' => ['تاریخ پایان', 'end_date'],
            'body' => ['متن', 'body', 'message'],
            'scheduled_time' => ['زمان ارسال', 'scheduled_time'],
        ];

        $keywords = $map[$field] ?? [$field];
        foreach ($keywords as $kw) {
            if (str_contains($error, $kw)) return true;
        }
        return false;
    }

    private function estimateReach(string $type, int $quantity, float $budget, float $price): int
    {
        if (in_array($type, ['seo', 'banner', 'notification'], true)) {
            return $type === 'seo' && $price > 0 && $budget > 0 ? max(1, (int)floor($budget / $price)) : max(1, $quantity);
        }
        return max(1, $quantity);
    }
}
