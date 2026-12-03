<?php

declare(strict_types=1);

namespace App\Services\Settings;

/**
 * 🛡️ SETTINGS-CATALOG (X305/X306) — منبع یگانهٔ حقیقتِ تنظیمات پنل مدیریت
 * ─────────────────────────────────────────────────────────────────────
 * پیش از این راند، پنل تنظیمات ۱۰ تب داشت که ۶ تبش کاملاً خالی بود و
 * ~۸۰ کلیدِ واقعاً-خوانده‌شده توسط کد (appSettings->get / setting) هیچ
 * رکوردی در DB و هیچ تبّی در پنل نداشتند؛ یعنی ادمین آنها را نمی‌دید و
 * تنها راه تغییرشان ویرایش کد بود. همچنین ۶ گروه دادهٔ موجود (referral/
 * prediction/payment/app/currency/session) تب نداشتند.
 *
 * این کاتالوگ «همهٔ» کلیدهای قابل‌تنظیم پروژه را به‌صورت ساختاریافته
 * تعریف می‌کند (کلید، مقدار پیش‌فرض هم‌سان با هاردکدِ کد، نوع، توضیح
 * فارسی) و AppSettings::getByCategory بر اساس آن:
 *   ۱) تبِ خالی را خودکار seed می‌کند (ادامهٔ الگوی قبلی، اما عمومی)
 *   ۲) کلیدهای کم‌شدهٔ هر تب را در اولین بازدید تکمیل می‌کند
 *   ۳) گروه‌های قدیمیِ به‌هم‌ریخته (payment/app/currency/session و
 *      کلیدهای اشتباه-گروه‌شدهٔ video_ads) را یک‌بار به تب درست منتقل می‌کند
 *
 * قانون طلایی: مقدارِ پیش‌فرضِ هر کلید «دقیقاً» همان مقداری است که
 * پیش‌تر در کد هاردکد بود → seed شدن، رفتار سیستم را تغییر نمی‌دهد،
 * فقط آن را قابل‌مشاهده و قابل‌ویرایش می‌کند. حذف رکورد از DB = بازگشت
 * به همان پیش‌فرض کد (consume کننده‌ها default دارند).
 */
final class SettingsCatalog
{
    /**
     * نقشهٔ کامل: دسته → فهرست seedها.
     * هر seed: ['key','value','type','desc'] — type یکی از:
     * string | number | boolean | text | json | secret | image
     *
     * @return array<string, list<array{key:string,value:string,type:string,desc:string}>>
     */
    public static function all(): array
    {
        return [
            // ─────────────────────────────────────────────
            // عمومی و برند
            // ─────────────────────────────────────────────
            'general' => [
                ['key' => 'site_name',             'value' => 'چرتکه',        'type' => 'string', 'desc' => 'نام نمایشی سایت — سایدبارها، هدر پنل، متا تایتل و ایمیل‌ها'],
                ['key' => 'site_primary_color',    'value' => '#1565c0',       'type' => 'string', 'desc' => 'رنگ اصلی برند (کد HEX) — استفاده در نقاط رنگی برند'],
                ['key' => 'app.name',              'value' => 'Chortke',       'type' => 'string', 'desc' => 'نام سیستمی اپلیکیشن (لاتین) — لاگ‌ها و گزارش‌ها'],
                ['key' => 'app.timezone',          'value' => 'Asia/Tehran',   'type' => 'string', 'desc' => 'منطقهٔ زمانی مرجع سیستم (مثال: Asia/Tehran)'],
                ['key' => 'currency.default',      'value' => 'IRT',           'type' => 'string', 'desc' => 'ارز پیش‌فرض نمایش قیمت‌ها (IRT یا USDT)'],
                ['key' => 'currency_mode',         'value' => 'irt',           'type' => 'string', 'desc' => 'ارز فعال کل پروژه (irt = تومان، usdt = تتر) — رکوردهای جدید همهٔ بخش‌ها (سرمایه‌گذاری، قرعه‌کشی، پورسانت و...) با این ارز ساخته می‌شوند؛ تغییر آن کد را دست نمی‌زند'],
                ['key' => 'user_levels_enabled',   'value' => '1',             'type' => 'boolean', 'desc' => 'فعال‌بودن سیستم سطح‌بندی کاربران (سطح/XP نمایش داده شود)'],
                ['key' => 'system_admin_user_id',  'value' => '1',             'type' => 'number', 'desc' => 'شناسهٔ کاربری مدیر ارشد سیستم (گیرندهٔ اعلان‌های سیستمی)'],
                ['key' => 'maintenance_mode',      'value' => '0',             'type' => 'boolean', 'desc' => 'حالت تعمیر و نگهداری سایت — غیرفعال یعنی سایت برای همه باز است'],
                ['key' => 'maintenance_allowed_ips', 'value' => '[]',          'type' => 'json',   'desc' => 'آرایهٔ JSON آی‌پی‌های مجاز در حالت تعمیر (مثال: ["127.0.0.1"])'],
                ['key' => 'maintenance_message',     'value' => 'سایت در حال بروزرسانی است...', 'type' => 'text', 'desc' => 'پیام نمایش‌داده‌شده به بازدیدکنندگان در حالت تعمیر'],
            ],

            // ─────────────────────────────────────────────
            // بانکی و پرداخت (حواله، کارت، سقف‌ها، SLA)
            // ─────────────────────────────────────────────
            'banking' => [
                ['key' => 'site_irt_bank_name',        'value' => '',                           'type' => 'string', 'desc' => 'نام بانک حساب واریز دستی نمایش‌داده‌شده به کاربر'],
                ['key' => 'site_irt_card_number',      'value' => '',                           'type' => 'string', 'desc' => 'شماره کارت واریز دستی بانکی'],
                ['key' => 'site_irt_account_number',   'value' => '',                           'type' => 'string', 'desc' => 'شماره حساب واریز دستی بانکی'],
                ['key' => 'site_irt_sheba',            'value' => '',                           'type' => 'string', 'desc' => 'شماره شبا واریز دستی بانکی (بدون IR خطا نمی‌شود؛ با IR وارد شود)'],
                ['key' => 'payment.min_deposit',       'value' => '10000',    'type' => 'number', 'desc' => 'حداقل مبلغ واریز (تومان)'],
                ['key' => 'payment.max_deposit',       'value' => '50000000', 'type' => 'number', 'desc' => 'سقف هر واریز (تومان) — FIX-M11-R22-27: منبع واحد برای API موبایل'],
                ['key' => 'payment.max_withdrawal_daily', 'value' => '50000000', 'type' => 'number', 'desc' => 'سقف مجموع برداشت روزانه (تومان)'],
                // FIX-R36-W3 (F-A6a-07): keys realigned to the single enforced source of truth —
                // the withdrawal guard and CreateWithdrawalRequest read min_withdrawal_irt/
                // min_withdrawal_usdt (defaults 50000/10). The old min_withdraw_* keys had a
                // different default (10000/5) and fed the wallet advisory only.
                ['key' => 'min_withdrawal_irt',        'value' => '50000',    'type' => 'number', 'desc' => 'حداقل مبلغ هر درخواست برداشت (تومان)'],
                ['key' => 'min_withdrawal_usdt',       'value' => '10',       'type' => 'number', 'desc' => 'حداقل مبلغ هر درخواست برداشت تتر (USDT)'],
                ['key' => 'withdrawal_sla_minutes',    'value' => '120',      'type' => 'number', 'desc' => 'دقایق وعدهٔ پردازش درخواست برداشت (SLA) — FIX-X180'],
                ['key' => 'manual_deposit_sla_minutes', 'value' => '120',     'type' => 'number', 'desc' => 'دقایق وعدهٔ تأیید واریز دستی (SLA) — FIX-X181'],
                ['key' => 'withdraw_priority_hours',   'value' => '2',        'type' => 'number', 'desc' => 'ساعات تسریع در واریز برداشت برای کاربران فعالِ تبلیغ'],
                ['key' => 'deposit_fast_track_enabled', 'value' => '1',       'type' => 'boolean', 'desc' => 'پرچم تسریع در تأیید فیش واریزی'],
            ],

            // ─────────────────────────────────────────────
            // ارز دیجیتال (شبکه‌ها، تأییدیه‌ها، قراردادها، API)
            // ─────────────────────────────────────────────
            'crypto' => [
                ['key' => 'min_crypto_deposit_usdt',        'value' => '1',                                   'type' => 'number', 'desc' => 'حداقل مبلغ واریز ارز دیجیتال (USDT)'],
                ['key' => 'crypto_min_confirmations_trc20', 'value' => '19',                                  'type' => 'number', 'desc' => 'حداقل تأییدیهٔ شبکه برای واریز TRC20 (تتر روی ترون)'],
                ['key' => 'crypto_min_confirmations_bnb20', 'value' => '15',                                  'type' => 'number', 'desc' => 'حداقل تأییدیهٔ شبکه برای واریز BEP20 (تتر روی بی‌ان‌بی چین)'],
                ['key' => 'crypto_intent_expire_minutes',   'value' => '30',                                  'type' => 'number', 'desc' => 'مدت اعتبار (دقیقه) نیتِ واریز رمزارزی قبل از انقضا'],
                ['key' => 'crypto_max_auto_check_attempts', 'value' => '5',                                   'type' => 'number', 'desc' => 'حداکثر تلاش خودکار بررسی وضعیت تراکنش روی زنجیره'],
                ['key' => 'crypto_api_timeout',             'value' => '15',                                  'type' => 'number', 'desc' => 'تایم‌اوت (ثانیه) فراخوانی APIهای بلاکچین'],
                ['key' => 'crypto_provider_requests_per_minute', 'value' => '30',                             'type' => 'number', 'desc' => 'سقف درخواست دقیقه‌ای به ارائه‌دهندگان بلاکچین (ریت‌لیمیت)'],
                ['key' => 'crypto_api_allowed_hosts',       'value' => '',                                    'type' => 'text',   'desc' => 'فهرست سفید دامنه‌های مجاز API رمزارز — هر خط یک دامنه (خالی = پیش‌فرض سیستمی)'],
                ['key' => 'crypto_contract_trc20_usdt',     'value' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',  'type' => 'string', 'desc' => 'آدرس قرارداد USDT روی شبکهٔ ترون (TRC20) — فقط با احتیاط تغییر دهید'],
                ['key' => 'crypto_contract_bnb20_usdt',     'value' => '0x55d398326f99059ff775485246999027b3197955', 'type' => 'string', 'desc' => 'آدرس قرارداد USDT روی بی‌ان‌بی چین (BEP20) — فقط با احتیاط تغییر دهید'],
                ['key' => 'site_usdt_trc20_address',        'value' => '', 'type' => 'string', 'desc' => 'آدرس کیف پول سایت برای دریافت تتر TRC20'],
                ['key' => 'site_usdt_bnb20_address',        'value' => '', 'type' => 'string', 'desc' => 'آدرس کیف پول سایت برای دریافت تتر BEP20'],
                ['key' => 'site_usdt_sol_address',          'value' => '', 'type' => 'string', 'desc' => 'آدرس کیف پول سایت برای دریافت تتر روی سولانا (SPL)'],
                ['key' => 'site_usdt_ton_address',          'value' => '', 'type' => 'string', 'desc' => 'آدرس کیف پول سایت برای دریافت تتر روی تون (TON)'],
                ['key' => 'solana_rpc_url',                 'value' => 'https://api.mainnet-beta.solana.com', 'type' => 'string', 'desc' => 'آدرس RPC سولانا برای بررسی تراکنش‌ها'],
                ['key' => 'toncenter_api_key',              'value' => '', 'type' => 'secret', 'desc' => 'کلید API سرویس TON Center (اختیاری — برای ریت‌لیمیت بالاتر)'],
                ['key' => 'bscscan_api_key',                'value' => '', 'type' => 'secret', 'desc' => 'کلید API BscScan برای بررسی تراکنش‌های BEP20'],
            ],

            // ─────────────────────────────────────────────
            // کیف پول
            // ─────────────────────────────────────────────
            'wallet' => [
                ['key' => 'wallet_supported_currencies',   'value' => '["irt","usdt"]', 'type' => 'json', 'desc' => 'ارزهای مجاز کیف پول — آرایهٔ JSON مثل ["irt","usdt"]'],
                ['key' => 'withdrawal_stuck_timeout_hours', 'value' => '2',             'type' => 'number', 'desc' => 'ساعات توقف برداشتِ pending پیش از لغو خودکار و بازگشت وجه به کیف پول؛ برداشتِ processing هرگز خودکار لغو نمی‌شود و فقط برای ادمین ارجاع می‌خورد (FIX-S35-B14-P1/P3 — جاب زمان‌بندی)'],
            ],

            // ─────────────────────────────────────────────
            // تسک‌ها و محتوا
            // ─────────────────────────────────────────────
            'task' => [
                ['key' => 'custom_task_enabled',             'value' => '1',   'type' => 'boolean', 'desc' => 'فعال‌بودن ماژول تسک‌های سفارشی'],
                ['key' => 'custom_task_kyc_required',        'value' => '1',   'type' => 'boolean', 'desc' => 'الزام احراز هویت برای ساخت تسک سفارشی'],
                ['key' => 'custom_task_min_price_irt',       'value' => '5000', 'type' => 'number', 'desc' => 'حداقل قیمت تسک سفارشی (تومان)'],
                ['key' => 'custom_task_min_price_usdt',      'value' => '0.5', 'type' => 'number', 'desc' => 'حداقل قیمت تسک سفارشی تتری (USDT)'],
                ['key' => 'custom_task_site_fee_percent',    'value' => '10',  'type' => 'number', 'desc' => 'درصد کارمزد سایت از هر تسک سفارشی'],
                ['key' => 'custom_task_auto_approve_hours',  'value' => '48',  'type' => 'number', 'desc' => 'ساعات تایید خودکارِ تحویل تسک اگر کارفرما پاسخ ندهد'],
                ['key' => 'custom_task_max_daily_submissions', 'value' => '20', 'type' => 'number', 'desc' => 'سقف ثبت پاسخ روزانه به تسک‌ها برای هر کاربر'],
                ['key' => 'custom_task_min_rating_text_length', 'value' => '20', 'type' => 'number', 'desc' => 'حداقل طول متن نظر/امتیاز کارفرما'],
                ['key' => 'custom_task_rating_enabled',      'value' => '1',   'type' => 'boolean', 'desc' => 'فعال‌بودن سیستم امتیازدهی کارفرما به مجری'],
                ['key' => 'custom_task_requires_admin_review', 'value' => '0', 'type' => 'boolean', 'desc' => 'تایید دستوریِ ادمین پیش از انتشار هر تسک سفارشی'],
                ['key' => 'social_task_requires_admin_review', 'value' => '0', 'type' => 'boolean', 'desc' => 'تایید دستوریِ ادمین برای تسک‌های شبکه‌های اجتماعی'],
                ['key' => 'content_tax_percent',             'value' => '9',   'type' => 'number', 'desc' => 'درصد مالیات بر درآمد فروش محتوا'],
                ['key' => 'content_site_share_percent',      'value' => '40',  'type' => 'number', 'desc' => 'درصد سهم سایت از فروش محتوا (باقی سهم سازنده)'],
                ['key' => 'content_professional_bonus_percent', 'value' => '10', 'type' => 'number', 'desc' => 'درصد پاداش محتوای حرفه‌ای (تاییدشده ویژه)'],
                ['key' => 'content_professional_max_percent', 'value' => '80',  'type' => 'number', 'desc' => 'سقف درصد پاداش محتوای حرفه‌ای'],
                ['key' => 'content_active_bonus_percent',    'value' => '5',   'type' => 'number', 'desc' => 'درصد پاداش محتوای فعال (فروش‌دار)'],
                ['key' => 'content_active_max_percent',      'value' => '75',  'type' => 'number', 'desc' => 'سقف درصد پاداش محتوای فعال'],
                ['key' => 'content_max_pending_submissions', 'value' => '1',   'type' => 'number', 'desc' => 'سقف محتوای در انتظار تایید برای هر سازنده'],
                ['key' => 'seo_max_tasks_per_hour',          'value' => '5',   'type' => 'number', 'desc' => 'سقف انجام تسک‌های سئو در ساعت برای هر کاربر'],
                ['key' => 'seo_max_ip_tasks_per_hour',       'value' => '10',  'type' => 'number', 'desc' => 'سقف تسک‌های سئو در ساعت برای هر آی‌پی (ضد تقلب)'],
                ['key' => 'camera_signal_bonus',             'value' => '5',   'type' => 'number', 'desc' => 'پاداش سیگنال دوربین در راستی‌آزمایی (امتیاز اعتماد)'],
                ['key' => 'camera_verification_expiry',      'value' => '120', 'type' => 'number', 'desc' => 'اعتبار (روز) راستی‌آزمایی دوربین قبل از الزام تمدید'],
                ['key' => 'camera_spot_check_ratio',         'value' => '0.5', 'type' => 'number', 'desc' => 'نرخ نمونه‌گیری تصادفی فریم در تأیید دوربین (دورهٔ اول ۰٫۵ = نیمی از چالش‌ها؛ برای برگشت به حالت عادی ۰٫۲ = یک از هر پنج؛ صفر = غیرفعال). نمونه فقط درون‌حافظه‌ای بررسی و هرگز ذخیره نمی‌شود — تصمیم D1 مالک. بدون رضایت کاربر نمونه‌گیری انجام نمی‌شود و حکم pass صادر نمی‌شود'],
                ['key' => 'camera_pass_audit_ratio',         'value' => '0.05', 'type' => 'number', 'desc' => 'نسبت بازبینی تصادفی توسط ادمین برای اجراهایی که حکم pass دوربین گرفته‌اند (۰٫۰۵ = ۵٪؛ صفر = غیرفعال). این اجراها پاداش خودکار نمی‌گیرند و به صف بررسی دستی می‌روند'],
                ['key' => 'camera_pass_daily_limit',         'value' => '10',  'type' => 'number', 'desc' => 'سقف تعداد حکم pass دوربین برای هر کاربر در ۲۴ ساعت؛ بیش از آن به بررسی دستی ادمین می‌رود (صفر = غیرفعال)'],
                ['key' => 'camera_spot_image_max_bytes',     'value' => '61440', 'type' => 'number', 'desc' => 'سقف بایتِ هر تصویر نمونهٔ تصادفی دوربین (پیش‌فرض ۶۰KB، JPEG حداکثر ~۳۲۰ پیکسل) — تصویر بزرگ‌تر پذیرفته نمی‌شود و حکم weak می‌گیرد'],
                // FIX-MERGE-R7 (بازگردانی نام CY2): بستهٔ R7 این کلید را به نام
                // قدیمی‌ترِ R18 (camera_requests_retention_days) برمی‌گرداند در حالی که
                // SystemCleanupCommand فعلی (CY2) و پین تست آن دقیقاً همین نام
                // camera_retention_days را می‌خوانند — نام CY2 مبنا شد.
                ['key' => 'camera_retention_days',           'value' => '30',   'type' => 'number', 'desc' => 'عمر نگه‌داری رکوردهای چالش دوربین (social_camera_requests) قبل از پاک‌سازی دسته‌ای کرونِ شبانهٔ ۰۴:۰۰ (کف ۱ / سقف ۳۶۵۰ روز؛ پیش‌فرض ۳۰ روز) — خوانده‌شده توسط SystemCleanupCommand'],
                ['key' => 'play_integrity_mock',             'value' => '0',   'type' => 'boolean', 'desc' => 'حالت آزمایشی Play Integrity بدون کلید گوگل — فقط در محیط local/testing فعال می‌شود و در production اثری ندارد (توکن آزمایشی: mock-integrity.<sha256(nonce)>). راهنما: docs/PLAY-INTEGRITY-SETUP-fa.md'],
            ],

            // ─────────────────────────────────────────────
            // اینفلوئنسر و استوری
            // ─────────────────────────────────────────────
            'influencer' => [
                ['key' => 'influencer_enabled',                 'value' => '1',  'type' => 'boolean', 'desc' => 'فعال‌بودن ماژول اینفلوئنسر مارکتینگ'],
                ['key' => 'influencer_fee_percent',             'value' => '15', 'type' => 'number', 'desc' => 'درصد کارمزد سایت از هر سفارش اینفلوئنسر'],
                ['key' => 'influencer_min_followers',           'value' => '1000', 'type' => 'number', 'desc' => 'حداقل فالوور برای ثبت‌نام اینفلوئنسر'],
                ['key' => 'influencer_buyer_check_hours',       'value' => '24', 'type' => 'number', 'desc' => 'ساعات مهلت بررسی و پذیرش سفارش توسط خریدار'],
                ['key' => 'influencer_dispute_rate_limit',      'value' => '3',  'type' => 'number', 'desc' => 'سقف بازکردن داوری برای هر سفارش'],
                ['key' => 'influencer_order_rate_limit_per_hour', 'value' => '5', 'type' => 'number', 'desc' => 'سقف ثبت سفارش در ساعت برای هر کاربر (ضد اسپم)'],
                ['key' => 'influencer_rep_complete_points',     'value' => '10', 'type' => 'number', 'desc' => 'امتیاز اعتبار مثبت برای تکمیل موفق سفارش'],
                ['key' => 'influencer_rep_reject_points',       'value' => '-3', 'type' => 'number', 'desc' => 'امتیاز اعتبار منفی برای رد/بی‌توجهی به سفارش'],
                ['key' => 'influencer_categories',              'value' => '',   'type' => 'text',   'desc' => 'دسته‌بندی‌های مجاز اینفلوئنسر — هر خط یک دسته (خالی = پیش‌فرض سیستمی)'],
                ['key' => 'story_accept_deadline_hours',        'value' => '12', 'type' => 'number', 'desc' => 'مهلت (ساعت) اینفلوئنسر برای پذیرش سفارش استوری'],
                ['key' => 'story_publish_deadline_hours',       'value' => '48', 'type' => 'number', 'desc' => 'مهلت (ساعت) انتشار پس از پذیرش سفارش؛ پس از آن وجه به خریدار برمی‌گردد و اینفلوئنسر جریمه می‌شود'],
                ['key' => 'story_publish_deadline_hours_long',  'value' => '72', 'type' => 'number', 'desc' => 'مهلت (ساعت) انتشار برای سفارش‌های پست ۷۲ساعته'],
                ['key' => 'story_publish_miss_penalties',       'value' => '5,10,20', 'type' => 'text', 'desc' => 'جریمهٔ پلکانی اعتبار برای تخلف اول، دوم و سوم‌به‌بعد عدم‌انتشار (جداشده با کاما)؛ تخلف سوم در ۹۰ روز = تعلیق پروفایل'],
                ['key' => 'story_publish_miss_fine_percents',   'value' => '0,5,10', 'type' => 'text', 'desc' => 'جریمهٔ مالی پلکانی عدم‌انتشار (درصد مبلغ سفارش از کیف اینفلوئنسر) برای تخلف اول، دوم و سوم‌به‌بعد؛ جداشده با کاما؛ ۰ = بدون جریمهٔ مالی'],
                ['key' => 'story_payment_deadline_hours',       'value' => '2',  'type' => 'number', 'desc' => 'مهلت (ساعت) پرداخت سفارش؛ پس از آن سفارش پرداخت‌نشده منقضی می‌شود'],
                ['key' => 'story_admin_escalation_sla_hours',   'value' => '72', 'type' => 'number', 'desc' => 'SLA (ساعت) بررسی پرونده‌های ارجاع‌شده به ادمین؛ پس از آن هشدار ثبت می‌شود'],
                ['key' => 'influencer_telegram_min_cpm_irt',    'value' => '0',  'type' => 'number', 'desc' => 'حداقل قیمت هر ۱۰۰۰ بازدید (CPM) برای تعرفهٔ تلگرام در حالت ریالی؛ ۰ = بدون کف'],
                ['key' => 'influencer_telegram_min_cpm_usdt',   'value' => '0',  'type' => 'number', 'desc' => 'حداقل قیمت هر ۱۰۰۰ بازدید (CPM) برای تعرفهٔ تلگرام در حالت تتری؛ ۰ = بدون کف'],
                ['key' => 'story_peer_resolution_hours',       'value' => '24', 'type' => 'number', 'desc' => 'مهلت (ساعت) مرحلهٔ داوری همتا برای اختلاف استوری'],
            ],

            // ─────────────────────────────────────────────
            // ویترین و معاملات امانی
            // ─────────────────────────────────────────────
            'marketplace' => [
                ['key' => 'vitrine_min_price_usdt',      'value' => '1',      'type' => 'number', 'desc' => 'حداقل قیمت آگهی ویترین (USDT)'],
                ['key' => 'vitrine_max_price_usdt',      'value' => '100000', 'type' => 'number', 'desc' => 'حداکثر قیمت آگهی ویترین (USDT)'],
                ['key' => 'vitrine_min_price',           'value' => '1',      'type' => 'number', 'desc' => 'حداقل قیمت آگهی ویترین (تومان)'],
                ['key' => 'vitrine_max_price',           'value' => '100000', 'type' => 'number', 'desc' => 'حداکثر قیمت آگهی ویترین (تومان)'],
                ['key' => 'vitrine_commission_percent',  'value' => '5',      'type' => 'number', 'desc' => 'درصد کمیسیون سایت از فروش موفق ویترین'],
                ['key' => 'vitrine_escrow_days',         'value' => '3',      'type' => 'number', 'desc' => 'مدت نگهداشت وجه در امانت (روز) پیش از تسویه'],
                ['key' => 'vitrine_payment_window_hours', 'value' => '24',    'type' => 'number', 'desc' => 'مهلت پرداخت خریدار پس از پذیرش درخواست (ساعت)؛ پس از آن آگهی آزاد می‌شود'],
                ['key' => 'vitrine_listing_expiry_days', 'value' => '30',    'type' => 'number', 'desc' => 'طول عمر آگهی فعال ویترین (روز)؛ پس از آن آگهی به‌صورت خودکار منقضی و بسته می‌شود (۰ = بدون انقضا)'],
                ['key' => 'vitrine_kyc_required',        'value' => '1',      'type' => 'boolean', 'desc' => 'الزام احراز هویت برای ثبت آگهی در ویترین'],
                ['key' => 'vitrine_max_active_per_user', 'value' => '5',      'type' => 'number', 'desc' => 'سقف آگهی فعال هم‌زمان برای هر کاربر'],
                ['key' => 'vitrine_free_bump_enabled',   'value' => '1',      'type' => 'boolean', 'desc' => 'پرچم نردبان و درخشان کردن آگهی در ویترین'],
                ['key' => 'escrow_expiry_hours',         'value' => '48',     'type' => 'number', 'desc' => 'مهلت (ساعت) تایید/رد گیرنده قبل از بازگشت خودکار وجه امانی'],
                ['key' => 'escrow_in_escrow_expiry_days','value' => '30',     'type' => 'number', 'desc' => 'مهلت (روز) انقضای خودکار اسکروهای تأییدشده (in_escrow) تا سقف expires_at — پس از آن وجه به خریدار بازمی‌گردد و خریدار و فروشنده اعلان می‌گیرند'],
            ],

            // ─────────────────────────────────────────────
            // سرمایه‌گذاری
            // ─────────────────────────────────────────────
            'investment' => [
                // FIX-R7 (currency mode سرتاسری): سقف‌های سرمایه‌گذاری per-currency
                // شدند — الگوی min_withdrawal_irt/min_withdrawal_usdt. کلید‌های قدیمی
                // investment_min_amount/investment_max_amount (USDT-مقیاس) فقط به‌عنوان
                // fallback برای حالت usdt خوانده می‌شوند (نصب‌های موجود که مقدار دلخواه
                // دارند حفظ می‌شود)؛ سرویس‌ها کلید جدید را مقدم می‌خوانند.
                ['key' => 'investment_min_amount_irt',              'value' => '500000',    'type' => 'number', 'desc' => 'حداقل مبلغ سرمایه‌گذاری (تومان)'],
                ['key' => 'investment_max_amount_irt',              'value' => '500000000', 'type' => 'number', 'desc' => 'حداکثر مبلغ سرمایه‌گذاری (تومان)'],
                ['key' => 'investment_min_amount_usdt',             'value' => '10',    'type' => 'number', 'desc' => 'حداقل مبلغ سرمایه‌گذاری (تتر)'],
                ['key' => 'investment_max_amount_usdt',             'value' => '10000', 'type' => 'number', 'desc' => 'حداکثر مبلغ سرمایه‌گذاری (تتر)'],
                ['key' => 'investment_min_amount',                  'value' => '10',    'type' => 'number', 'desc' => 'منسوخ (legacy) — سقف USDT قدیمی؛ فقط fallback حالت تتر'],
                ['key' => 'investment_max_amount',                  'value' => '10000', 'type' => 'number', 'desc' => 'منسوخ (legacy) — سقف USDT قدیمی؛ فقط fallback حالت تتر'],
                ['key' => 'investment_site_fee_percent',            'value' => '10',    'type' => 'number', 'desc' => 'درصد کارمزد سایت از سود سرمایه‌گذاری'],
                ['key' => 'investment_tax_percent',                 'value' => '9',     'type' => 'number', 'desc' => 'درصد مالیات سرمایه‌گذاری'],
                ['key' => 'investment_default_profit_loss_percent', 'value' => '0',     'type' => 'number', 'desc' => 'درصد پیش‌فرض سود/زیان دوره‌ای اگر محاسبه‌گر سرویس در دسترس نباشد'],
                ['key' => 'investment_batch_size',                  'value' => '100',   'type' => 'number', 'desc' => 'اندازهٔ دستهٔ پردازش در جاب‌های توزیع سود (عملکرد سرور)'],
            ],

            // ─────────────────────────────────────────────
            // زیرمجموعه‌گیری
            // ─────────────────────────────────────────────
            'referral' => [
                ['key' => 'referral_commission_percent',          'value' => '5',    'type' => 'number', 'desc' => 'درصد کمیسیون پایه از فعالیت زیرمجموعه'],
                ['key' => 'referral_daily_limit',                 'value' => '50',   'type' => 'number', 'desc' => 'سقف دعوت موفق روزانه برای هر کاربر'],
                ['key' => 'referral_signup_bonus',                'value' => '1000', 'type' => 'number', 'desc' => 'جایزهٔ ثبت‌نام با کد معرف (تومان)'],
                ['key' => 'referral_signup_bonus_usdt',           'value' => '0',    'type' => 'number', 'desc' => 'جایزهٔ ثبت‌نام با کد معرف (USDT)'],
                // FIX-R14 (آیتم ۵ دور ۱۴) — بونوس شروع معرفی‌شده: هنگام تأیید ایمیل
                // به خودِ معرفی‌شده پرداخت می‌شود (ReferralService::awardStartBonus)؛
                // FIX-R16A (Task 16-A) — فعال‌سازی با تصمیم مالک پروژه: پیش‌فرض
                // کاتالوگ از «0 = خاموش» به ۵۰۰۰ تومان تغییر کرد و ردیف زندهٔ
                // system_settings هم روی 5000 گذاشته شد. همچنان idempotent و
                // تابع سقف روزانهٔ referral_start_bonus_daily_cap.
                ['key' => 'referral_start_bonus',                 'value' => '5000',  'type' => 'number', 'desc' => 'بونوس شروع برای کاربر معرفی‌شده هنگام تأیید ایمیل (تومان؛ 0 = خاموش)'],
                ['key' => 'referral_start_bonus_usdt',            'value' => '0',     'type' => 'number', 'desc' => 'FIX-R7: بونوس شروع در حالت ارز تتر (USDT؛ 0 = خاموش) — فقط وقتی currency_mode=usdt خوانده می‌شود'],
                // FIX-R16A (Task 16-A) — سقف روزانهٔ مجموع بونوس شروع: پیش از واریز،
                // جمع تراکنش‌های referral_start_bonus «امروز» (تایم‌زون سایت) با این
                // سقف سنجیده می‌شود؛ عبور از سقف = skip با لاگ (غیرمسدودکننده).
                // 0 = بی‌سقف. ردیف زندهٔ system_settings هم با همین مقدار seed شد.
                ['key' => 'referral_start_bonus_daily_cap',       'value' => '100000', 'type' => 'number', 'desc' => 'سقف مجموع پرداخت بونوس شروع در یک روز (تومان؛ 0 = بی‌سقف)'],
                ['key' => 'referral_content_approval_amount',     'value' => '5000', 'type' => 'number', 'desc' => 'حداقل مبلغ خرید محتوا برای شمول کمیسیون معرف (تومان)'],
                ['key' => 'referral_content_approval_currency',   'value' => 'irt',  'type' => 'string', 'desc' => 'ارز شرط کمیسیون محتوا — irt یا usdt'],
                // R90 فاز N-4 — پران ۵ کلید بی‌مصرف از کاتالوگ: task/investment/vip/story percent
                // (موتور زنده فقط referral_commission_percent تخت را می‌خواند) و referral_boost_percent
                // (آخرین مصرف‌کننده‌اش پاپ‌آپ جعلی X109 بود که حذف شد). ردیف‌های DB توسط هماهنگ‌کننده حذف می‌شوند.
                ['key' => 'referral_influencer_regular_percent',  'value' => '5',    'type' => 'number', 'desc' => 'درصد کمیسیون معرف از درآمد اینفلوئنسر عادی'],
                ['key' => 'referral_influencer_pro_percent',      'value' => '10',   'type' => 'number', 'desc' => 'درصد کمیسیون معرف از درآمد اینفلوئنسر حرفه‌ای'],
                ['key' => 'referral_top_bonus_percent',           'value' => '5',    'type' => 'number', 'desc' => 'درصد پاداش اضافه برترین معرف‌های ماه'],
                // R8 راند ۸۸ — کلید kill-switch که فرم ادمین می‌نوشت اما هیچ مصرف‌کننده‌ای نداشت (X353: در جدول مرده می‌رفت)
                ['key' => 'referral_commission_enabled',          'value' => '1',    'type' => 'boolean', 'desc' => 'کلید خاموش/روشن کل سیستم کمیسیون معرفی — خاموش = هیچ کمیسیون/بونوس رفرال پرداخت نمی‌شود'],
                // R9 راند ۸۸ — موتور چندسطحی فقط با opt-in صریح؛ سطح ۱ جایگزین درصد تخت می‌شود نه جمع‌شدنی
                ['key' => 'referral_multitier_enabled',           'value' => '0',    'type' => 'boolean', 'desc' => 'کمیسیون چندسطحی (تا ۳ سطح بالا) — پیش‌فرض خاموش؛ فعال‌سازی جایگزین درصد تختِ سطح ۱ می‌شود'],
                ['key' => 'referral_multitier_l1_percent',        'value' => '5',    'type' => 'number', 'desc' => 'درصد کمیسیون چندسطحی — سطح ۱ (معرف مستقیم)'],
                ['key' => 'referral_multitier_l2_percent',        'value' => '2',    'type' => 'number', 'desc' => 'درصد کمیسیون چندسطحی — سطح ۲ (معرفِ معرف)'],
                ['key' => 'referral_multitier_l3_percent',        'value' => '1',    'type' => 'number', 'desc' => 'درصد کمیسیون چندسطحی — سطح ۳ (معرفِ معرفِ معرف)'],
                // R90 فاز N-4 — پاداش ماهانهٔ صدرنشین معرفی فقط با opt-in صریح (پیش‌فرض خاموش)؛
                // مصرف‌کننده: ReferralService::distributeMonthlyRewards از کرون اول هر ماه — مبلغ از referral_top_bonus_percent
                ['key' => 'referral_monthly_bonus_enabled',       'value' => '0',    'type' => 'boolean', 'desc' => 'پاداش ماهانه صدرنشین معرفی — خاموش = کرون اول ماه هیچ پاداشی ثبت نمی‌کند (گیت opt-in)'],
            ],

            // ─────────────────────────────────────────────
            // پیش‌بینی و قرعه‌کشی
            // ─────────────────────────────────────────────
            'prediction' => [
                ['key' => 'prediction_commission_percent',       'value' => '5',  'type' => 'number', 'desc' => 'درصد کمیسیون سایت از برد هر پیش‌بینی'],
                ['key' => 'prediction_rollover_reserve_usdt',    'value' => '0',  'type' => 'number', 'desc' => 'مبلغ ذخیرهٔ انتقالی جایزهٔ پیش‌بینی (USDT)'],
                ['key' => 'prediction_no_winner_rollover_percent', 'value' => '50', 'type' => 'number', 'desc' => 'درصدِ از بانک بدون‌برنده که به دورهٔ بعد منتقل می‌شود'],
                ['key' => 'prediction_no_winner_site_percent',   'value' => '50', 'type' => 'number', 'desc' => 'درصدِ از بانک بدون‌برنده که سهم سایت می‌شود'],
                ['key' => 'lottery_chance_boost',                'value' => '25', 'type' => 'number', 'desc' => 'درصد افزایش شانس قرعه‌کشی برای کاربران فعالِ تبلیغ'],
                // FIX-MERGE-R7 (بازگردانی S17): بستهٔ R7 (پایهٔ کهنه) این کلید را از
                // کاتالوگ حذف کرده بود؛ کرون با پیش‌فرض ۱۴ کار می‌کرد ولی اپراتور
                // دیگر نمی‌توانست عمق بک‌فیل را از پنل تنظیم کند (FIX-S17-01).
                ['key' => 'lottery_score_backfill_days',         'value' => '14', 'type' => 'number', 'desc' => 'عمق بک‌فیل کرونِ امتیاز شانس قرعه‌کشی (۰۳:۲۰): چند روز اخیر (شامل دیروز) برای پردازشِ تاریخ‌های claimنشده بررسی شود؛ تاریخِ امروز هرگز پردازش نمی‌شود. کف ۱ (FIX-S17-01)'],
            ],

            // ─────────────────────────────────────────────
            // تبلیغات و بنر
            // ─────────────────────────────────────────────
            'ads' => [
                ['key' => 'banner_fee_percent',              'value' => '12', 'type' => 'number', 'desc' => 'درصد کارمزد سایت از هر کمپین بنری'],
                ['key' => 'banner_min_budget',               'value' => '100', 'type' => 'number', 'desc' => 'حداقل بودجهٔ شروع کمپین بنر (USDT)'],
                ['key' => 'banner_requires_admin_review',    'value' => '1',  'type' => 'boolean', 'desc' => 'تایید دستوریِ ادمین پیش از انتشار هر بنر'],
                ['key' => 'banner_startup_slider_fee_percent', 'value' => '2', 'type' => 'number', 'desc' => 'درصد کارمزد اسلایدر صفحهٔ اصلی (بنر استارتاپ)'],
                ['key' => 'adtube_min_price_per_view',       'value' => '100', 'type' => 'number', 'desc' => 'حداقل هزینهٔ هر بازدید در تبلیغ ویدیویی (تومان)'],
                ['key' => 'adtube_site_fee_percent',         'value' => '20', 'type' => 'number', 'desc' => 'درصد کارمزد سایت از تبلیغ‌های ویدیویی آدتیوب'],
                ['key' => 'adtube_requires_admin_review',    'value' => '0',  'type' => 'boolean', 'desc' => 'تایید دستوریِ ادمین برای ویدیوهای آدتیوب'],
                // 🛡️ FIX-YT-8 (راند YT): رسمی‌سازی کلیدهای AdTube که کد با fallback می‌خواند —
                // قبلاً adtube_watch_duration_seconds فقط در کد بود و در پنل ادمین دیده/ویرایش نمی‌شد.
                ['key' => 'adtube_watch_duration_seconds',   'value' => '30', 'type' => 'number', 'desc' => 'کف سراسری مدت تماشا (ثانیه) — مدت هر ویدیو اگر بیشتر باشد ملاک است؛ تسویه هیچ‌وقت کمتر از خود ویدیو نیست'],
                ['key' => 'adtube_max_watches_per_day',      'value' => '5',  'type' => 'number', 'desc' => 'سقف روزانهٔ تماشای پاداش‌دار AdTube برای هر کاربر'],
                ['key' => 'adtube_cooldown_min_hours',       'value' => '24', 'type' => 'number', 'desc' => 'حداقل کول‌داون هر ویدیو برای هر کاربر پس از اجرای قطعی‌شده (ساعت)'],
                ['key' => 'adtube_cooldown_max_hours',       'value' => '72', 'type' => 'number', 'desc' => 'حداکثر کول‌داون هر ویدیو برای هر کاربر پس از اجرای قطعی‌شده (ساعت) — مقدار واقعی شبه‌تصادفی بین حداقل و حداکثر'],
                ['key' => 'adtube_duration_mismatch_percent','value' => '10', 'type' => 'number', 'desc' => 'درصد اختلاف مجاز مدت پلیر واقعی با مدت ثبت‌شدهٔ ویدیو؛ بیش از آن = رد اجرا با برچسب mismatch'],
                ['key' => 'adtube_max_starts_per_hour',      'value' => '12', 'type' => 'number', 'desc' => 'حداکثر درخواست شروع تماشا در ساعت برای هر کاربر (داعش ضدتقلب)'],
                ['key' => 'notification_ad_fee_percent',     'value' => '15', 'type' => 'number', 'desc' => 'درصد کارمزد تبلیغ درون‌اعلان'],
                ['key' => 'notification_ad_requires_admin_review', 'value' => '1', 'type' => 'boolean', 'desc' => 'تایید دستوریِ ادمین برای تبلیغ‌های درون‌اعلان'],
                ['key' => 'seo_ad_site_fee_percent',         'value' => '15', 'type' => 'number', 'desc' => 'درصد کارمزد سایت از تسک‌های تبلیغ سئو'],
                ['key' => 'seo_ad_requires_admin_review',    'value' => '0',  'type' => 'boolean', 'desc' => 'تایید دستوریِ ادمین برای تبلیغ‌های سئو'],
            ],

            // ─────────────────────────────────────────────
            // تبلیغات ویدیویی جایزه‌دار (تعرفهٔ شبکه‌ها)
            // ─────────────────────────────────────────────
            'video_ads' => [
                ['key' => 'tapsell_base_rate_irt', 'value' => '150',  'type' => 'number', 'desc' => 'مبلغ پایهٔ هر بازدید تپسل (تومان)'],
                ['key' => 'tapsell_user_share',    'value' => '70',   'type' => 'number', 'desc' => 'درصد سهم کاربر از درآمد تپسل'],
                ['key' => 'admob_base_rate_usdt',  'value' => '0.02', 'type' => 'number', 'desc' => 'مبلغ پایهٔ هر بازدید ادموب (USDT)'],
                ['key' => 'admob_user_share',      'value' => '70',   'type' => 'number', 'desc' => 'درصد سهم کاربر از درآمد ادموب'],
                // راند ۸۴ — تکمیل ۸ کلیدِ تعرفه/سهمِ باقی‌ماندهٔ شبکه‌های ویدیویی (همراه FIX-X332/X333):
                // آداپتورهای AdVideoRewardManager این کلیدها را با همین پیش‌فرض‌ها می‌خوانند
                // (settings->getFloat با fallback) اما در کاتالوگ و تبِ ادمین غایب بودند →
                // پیش‌فرض‌ها عیناً همان fallback کد است → صفر تغییر رفتار، فقط قابل‌مشاهده/ویرایش می‌شوند.
                ['key' => 'adivery_base_rate_irt',    'value' => '140',   'type' => 'number', 'desc' => 'مبلغ پایهٔ هر بازدید ادیوری (تومان)'],
                ['key' => 'adivery_user_share',       'value' => '70',    'type' => 'number', 'desc' => 'درصد سهم کاربر از درآمد ادیوری'],
                ['key' => 'sabavision_base_rate_irt', 'value' => '160',   'type' => 'number', 'desc' => 'مبلغ پایهٔ هر بازدید صباویژن (تومان)'],
                ['key' => 'sabavision_user_share',    'value' => '70',    'type' => 'number', 'desc' => 'درصد سهم کاربر از درآمد صباویژن'],
                ['key' => 'unity_base_rate_usdt',     'value' => '0.025', 'type' => 'number', 'desc' => 'مبلغ پایهٔ هر بازدید یونیتی (USDT)'],
                ['key' => 'unity_user_share',         'value' => '70',    'type' => 'number', 'desc' => 'درصد سهم کاربر از درآمد یونیتی'],
                ['key' => 'applovin_base_rate_usdt',  'value' => '0.018', 'type' => 'number', 'desc' => 'مبلغ پایهٔ هر بازدید اپ‌لووین (USDT)'],
                ['key' => 'applovin_user_share',      'value' => '70',    'type' => 'number', 'desc' => 'درصد سهم کاربر از درآمد اپ‌لووین'],
                // راند ۸۱ — رسمی‌سازی ۶ سایه‌کلید باقی‌مانده (الگوی کاتالوگ-محور راند ۷۸/۷۹):
                // این کلیدها در verifyS2SHmacِ AdVideoRewardManager با «config() با fallback به AppSettings»
                // خوانده می‌شوند و عمداً در config/services.php ثبت نشده‌اند — ثبت در config، مقدار ثابت فایل
                // را همیشه برمی‌گرداند و لایهٔ ادمین (AppSettings) را سایه می‌زند؛ پس فقط کاتالوگ.
                // پیش‌فرضِ خالی = دقیقاً همان fallback فعلی کد (settings->get(..., '')) → صفر تغییر رفتار.
                ['key' => 'tapsell_webhook_secret',    'value' => '', 'type' => 'secret', 'desc' => 'کلید HMAC وب‌هوک تپسل برای تأیید امضای S2S پاداش ویدیو (خالی = تأیید HMAC این شبکه غیرفعال)'],
                ['key' => 'adivery_webhook_secret',    'value' => '', 'type' => 'secret', 'desc' => 'کلید HMAC وب‌هوک ادیوری برای تأیید امضای S2S پاداش ویدیو (خالی = تأیید HMAC این شبکه غیرفعال)'],
                ['key' => 'sabavision_webhook_secret', 'value' => '', 'type' => 'secret', 'desc' => 'کلید HMAC وب‌هوک صباویژن برای تأیید امضای S2S پاداش ویدیو (خالی = تأیید HMAC این شبکه غیرفعال)'],
                ['key' => 'admob_webhook_secret',      'value' => '', 'type' => 'secret', 'desc' => 'کلید HMAC وب‌هوک ادموب برای تأیید امضای S2S پاداش ویدیو (خالی = تأیید HMAC این شبکه غیرفعال)'],
                ['key' => 'unity_webhook_secret',      'value' => '', 'type' => 'secret', 'desc' => 'کلید HMAC وب‌هوک یونیتی برای تأیید امضای S2S پاداش ویدیو (خالی = تأیید HMAC این شبکه غیرفعال)'],
                ['key' => 'applovin_webhook_secret',   'value' => '', 'type' => 'secret', 'desc' => 'کلید HMAC وب‌هوک اپ‌لووین برای تأیید امضای S2S پاداش ویدیو (خالی = تأیید HMAC این شبکه غیرفعال)'],
                // ═══ FIX-POP (تصمیم‌های ۱-A/۲-A مالک) — زیرساخت جلسهٔ تماشای پاپ‌آپ پاداش‌دار ═══
                // معماری «برگه/تمبر»: start یک جلسهٔ pending می‌سازد؛ پاداش فقط با postback
                // امضاشدهٔ S2S همان جلسه ثبت می‌شود (XP per-section + بوست صف؛ بدون هیچ پول).
                ['key' => 'popup_test_mode', 'value' => '1', 'type' => 'boolean', 'desc' => 'حالت آزمایشی پاپ‌آپ: شبکهٔ بدون SDK/تگ وب با «شبیه‌سازِ برچسب‌دار» نمایش داده شود؛ پس از دریافت کلیدها و تگ واقعی شبکه‌ها خاموش کنید'],
                ['key' => 'popup_max_starts_per_hour', 'value' => '10', 'type' => 'number', 'desc' => 'حداکثر شروع جلسهٔ تماشای پاپ‌آپ در ساعت برای هر کاربر+IP (ضدتقلب)'],
                ['key' => 'popup_session_ttl_minutes', 'value' => '30', 'type' => 'number', 'desc' => 'عمر جلسهٔ تماشای پاپ‌آپ (دقیقه) — تأییدیهٔ S2S پس از انقضای جلسه پذیرفته نمی‌شود'],
                ['key' => 'popup_ad_duration_seconds', 'value' => '15', 'type' => 'number', 'desc' => 'مدت ویدیوی پاپ‌آپ (ثانیه) — مبنای شمارش سرور و حداقل فاصلهٔ تأییدیهٔ S2S'],
                // ═══ FIX-F21-01 (گزینهٔ C — گام ۳ مالک): attestation واقعی اندروید ═══
                // کلید عملیاتی Play Integrity برای راستی‌آزمایی سرور-به-سرور توکن
                // Integrity کلاینت در جریان تأیید دوربین. «فقط سیگنال تقویتی» —
                // خالی بودنش (کاربران بازار/بدون GMS) هرگز مسیر را fail نمی‌کند.
                ['key' => 'play_integrity_api_key', 'value' => '', 'type' => 'secret', 'desc' => 'کلید API عملیاتی Play Integrity (گوگل) برای decode سرور-به-سرور توکن attestation اندروید در تأیید دوربین (خالی = attestation غیرفعال؛ فلو دوربین بدون آن کار می‌کند — سیگنال تقویتی، نه شرط)'],
                // XP انگیزشی به‌تفکیک بخش (تصمیم ۲-A: هدف فقط ایجاد انگیزه است — هیچ پولی پرداخت نمی‌شود)
                ['key' => 'popup_xp_social',   'value' => '10', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش تسک‌های اجتماعی (سقف: یک‌بار در شبانه‌روز به‌ازای هر بخش)'],
                ['key' => 'popup_xp_kyc',      'value' => '15', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش احراز هویت'],
                ['key' => 'popup_xp_ticket',   'value' => '10', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش تیکت پشتیبانی'],
                ['key' => 'popup_xp_withdraw', 'value' => '15', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش برداشت (علاوه بر بوست اولویت صف برداشت)'],
                ['key' => 'popup_xp_dispute',  'value' => '10', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش اختلافات'],
                ['key' => 'popup_xp_deposit',  'value' => '10', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش واریز دستی'],
                ['key' => 'popup_xp_vitrine',  'value' => '10', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش ویترین'],
                ['key' => 'popup_xp_lottery',  'value' => '10', 'type' => 'number', 'desc' => 'XP پاداش پاپ‌آپ بخش قرعه‌کشی (علاوه بر افزایش شانس)'],
                ['key' => 'xp_boost_daily_amount', 'value' => '50', 'type' => 'number', 'desc' => 'XP واقعیِ روزانهٔ «پاداش تماشای ویدیو» داشبورد (claim-boost) — جایگزین وعدهٔ بی‌اثر قبلی'],
                // جای تعیین‌شدهٔ SDK/تگ وب شبکه‌ها (تصمیم ۱-A): پس از دریافت از هر شبکه،
                // کد/اسکریپت تگ وبش اینجا چسبانده می‌شود؛ پاپ‌آپ همان را به‌جای شبیه‌ساز پخش می‌کند.
                ['key' => 'tapsell_web_ad_tag',    'value' => '', 'type' => 'text', 'desc' => 'تگ/اسنیپت وب تپسل (در صورت ارائهٔ SDK وب) — خالی = نمایش شبیه‌ساز در حالت آزمایشی؛ دامنهٔ اسکریپت تگ باید در whitelist CSP اضافه شود'],
                ['key' => 'adivery_web_ad_tag',    'value' => '', 'type' => 'text', 'desc' => 'تگ/اسنیپت وب ادیوری — خالی = نمایش شبیه‌ساز در حالت آزمایشی؛ دامنهٔ اسکریپت تگ باید در whitelist CSP اضافه شود'],
                ['key' => 'sabavision_web_ad_tag', 'value' => '', 'type' => 'text', 'desc' => 'تگ/اسنیپت وب صباویژن (تیزر وب) — خالی = نمایش شبیه‌ساز در حالت آزمایشی؛ دامنهٔ اسکریپت تگ باید در whitelist CSP اضافه شود'],
                ['key' => 'admob_web_ad_tag',      'value' => '', 'type' => 'text', 'desc' => 'تگ/اسنیپت وب ادموب (در صورت ارائه) — خالی = نمایش شبیه‌ساز در حالت آزمایشی؛ دامنهٔ اسکریپت تگ باید در whitelist CSP اضافه شود'],
                ['key' => 'unity_web_ad_tag',      'value' => '', 'type' => 'text', 'desc' => 'تگ/اسنیپت وب یونیتی (در صورت ارائه) — خالی = نمایش شبیه‌ساز در حالت آزمایشی؛ دامنهٔ اسکریپت تگ باید در whitelist CSP اضافه شود'],
                ['key' => 'applovin_web_ad_tag',   'value' => '', 'type' => 'text', 'desc' => 'تگ/اسنیپت وب اپ‌لووین (در صورت ارائه) — خالی = نمایش شبیه‌ساز در حالت آزمایشی؛ دامنهٔ اسکریپت تگ باید در whitelist CSP اضافه شود'],
            ],

            // ─────────────────────────────────────────────
            // اعلان‌ها
            // ─────────────────────────────────────────────
            'notification' => [
                ['key' => 'notif_rate_max_hour',      'value' => '20', 'type' => 'number', 'desc' => 'سقف اعلان در ساعت برای هر کاربر (ضد اسپم)'],
                ['key' => 'notif_rate_window_minutes', 'value' => '60', 'type' => 'number', 'desc' => 'بازهٔ شمارش ریت‌لیمیت اعلان (دقیقه)'],
                ['key' => 'outbox_publish_interval',  'value' => '60', 'type' => 'number', 'desc' => 'فاصلهٔ اجرای انتشار رویدادهای Outbox (ثانیه) — کمتر = ارسال سریع‌تر با بار بیشتر'],
            ],

            // ─────────────────────────────────────────────
            // جستجو و سئو
            // ─────────────────────────────────────────────
            'seo' => [
                ['key' => 'search.cache_ttl',               'value' => '300', 'type' => 'number', 'desc' => 'مدت کش نتایج جستجوی پنل (ثانیه)'],
                ['key' => 'seo_fraud_vpn_cidr_blocklist',   'value' => '',    'type' => 'text',   'desc' => 'بلک‌لیست CIDR آی‌پی‌های VPN/دیتاسنتر برای تسک‌های سئو — هر خط یک رنج مثل 45.128.0.0/12'],
                ['key' => 'seo_fraud_proxy_header_detection', 'value' => '0', 'type' => 'boolean', 'desc' => 'تشخیص پروکسی از روی هدرهای X-Forwarded-For در تسک‌های سئو'],
                // 🛡️ FIX-SEO-23-01: سقف پاداش تعامل غیرقابل‌اثبات تا آماده‌شدن کانال سنجش سرورمحور
                ['key' => 'seo_unverified_payout_cap_percent', 'value' => '60', 'type' => 'number', 'desc' => 'سقف پاداش تسک سئو با سیگنال‌های تعاملیِ صرفاً ادعاشده از سمت کلاینت — درصدی از بازهٔ حداقل تا حداکثر پاداش (۱۰۰ = بدون سقف)؛ پلهٔ ۱ از ۳ پلهٔ پاداش فاز ۲'],
                // 🛡️ FIX-SEO-23-01 (فاز ۱ — ریدایرکت شمارنده): سقف مستقل برای اجراهایی که
                // کلیکشان با مهر سرور (click_counted_at از مسیر ‎/seo/{id}/go/{token}‎)
                // اثبات شده. فاز ۲ (پلهٔ پاداش): پیش‌فرض از ۱۰۰ به ۸۵ پایین آمد تا پلهٔ ۳
                // (فرود اثبات‌شده) معنا بگیرد — برای بازگشت به رفتار فاز ۱، ۱۰۰ بگذارید.
                ['key' => 'seo_click_proven_payout_cap_percent', 'value' => '85', 'type' => 'number', 'desc' => 'پلهٔ ۲ از ۳: سقف پاداش تسک سئو با کلیکِ اثبات‌شدهٔ سرورمحور (مهر ریدایرکت شمارنده، بدون اثبات فرود) — درصدی از بازهٔ حداقل تا حداکثر پاداش (فاز ۱: ۱۰۰؛ فاز ۲: ۸۵)'],
                // 🛡️ FIX-SEO-23-01 (فاز ۲ — اثبات فرود): پلهٔ ۳ — فرود واقعی روی سایت هدف
                // با پیکسل/پست‌بک تأیید شده (ads.seo_landing_proof_mode فعال)؛ پیش‌فرض
                // ۱۰۰ = فقط بازهٔ min/max خود آگهی.
                ['key' => 'seo_landing_proven_payout_cap_percent', 'value' => '100', 'type' => 'number', 'desc' => 'پلهٔ ۳ از ۳: سقف پاداش تسک سئو با فرودِ اثبات‌شده (پیکسل/پست‌بک تبلیغ‌دهنده) — درصدی از بازهٔ حداقل تا حداکثر پاداش (۱۰۰ = فقط بازهٔ آگهی)'],
                // 🛡️ FIX-R52-T23-12: انقضای اجراهای started رهاشده — بدون این، جایگاه
                // روزِ کاربر (slot_date) و سهمیه‌های ساعتی/روزانه تا ابد قفل می‌ماند.
                ['key' => 'seo_execution_expire_hours', 'value' => '24', 'type' => 'number', 'desc' => 'انقضای خودکار اجراهای سئوی شروع‌شده ولی هرگز تکمیل‌نشده (ساعت؛ ۰ = انقضا خاموش) — جایگاه روز آزاد و شمارنده‌های سقف بازتنظیم می‌شوند'],
                // 🛡️ FIX-R56-T23-14 (تصمیم محصولی راند ۵۶): معماری rate-limit کانال‌های
                // ردیابی سئو — شمارش per-token پیکسل + سقف کلی per-IP مشترک px/go.
                // پیکسل هنگام عبور از سقف GIF سالم بدون ثبت برمی‌گرداند؛ go همان 429
                // را نگه می‌دارد. پیش‌فرض‌ها = همان پیش‌فرضِ کد (قانون طلایی کاتالوگ).
                ['key' => 'seo_px_rate_limit_per_token', 'value' => '30', 'type' => 'number', 'desc' => 'سقف درخواست پیکسل اثبات فرود به‌ازای هر توکن در دقیقه (شمارش در تمام IPها) — عبور از سقف: GIF بدون ثبت'],
                ['key' => 'seo_tracking_rate_limit_per_ip', 'value' => '300', 'type' => 'number', 'desc' => 'سقف کلی درخواست‌های ردیابی سئو (پیکسل + ریدایرکت go) به‌ازای هر IP در دقیقه — محافظ در برابر چرخش/حدس توکن'],
            ],

            // ─────────────────────────────────────────────
            // امنیت، نشست و حریم خصوصی
            // ─────────────────────────────────────────────
            'security' => [
                ['key' => 'session.lifetime',                 'value' => '1800',     'type' => 'number', 'desc' => 'طول عمر نشست (ثانیه) — پیش‌فرض ۳۰ دقیقه'],
                ['key' => 'session_idle_timeout_seconds',     'value' => '900',      'type' => 'number', 'desc' => 'تایم‌اوت بی‌فعالیتی نشست (ثانیه) — ۹۰۰ = ۱۵ دقیقه'],
                ['key' => 'verification_otp_length',          'value' => '8',        'type' => 'number', 'desc' => 'طول کد یک‌بارمصرف (OTP)'],
                ['key' => 'verification_otp_validity_hours',  'value' => '24',       'type' => 'number', 'desc' => 'اعتبار (ساعت) درخواست‌های راستی‌آزمایی/OTP'],
                ['key' => 'upload_default_max_bytes',         'value' => '5242880',  'type' => 'number', 'desc' => 'حجم پیش‌فرض مجاز آپلود (بایت) — ۵ مگابایت'],
                ['key' => 'upload_absolute_max_bytes',        'value' => '10485760', 'type' => 'number', 'desc' => 'سقف مطلق آپلود برای هیچ ماژولی نمی‌تواند رد شود (بایت) — ۱۰ مگابایت'],
                ['key' => 'dm_max_message_length',            'value' => '5000',     'type' => 'number', 'desc' => 'حداکثر طول هر پیام خصوصی (کاراکتر)'],
                ['key' => 'dm_encryption_key',                'value' => '',         'type' => 'secret', 'desc' => 'کلید رمزنگاری پیام‌های خصوصی (خالی = رمزنگاری غیرفعال؛ تغییرش پیام‌های قبلی را ناخوانا می‌کند!)'],
                ['key' => 'score_threshold_alert_cooldown_seconds', 'value' => '86400', 'type' => 'number', 'desc' => 'بازه خنک‌سازی (ثانیه) اعلان‌های آستانه‌ای نمرهٔ اعتماد برای هر کاربر'],
                ['key' => 'kyc_express_minutes',              'value' => '15',       'type' => 'number', 'desc' => 'دقایق بررسی و تأیید فوری مدارک هویتی (SLA)'],
                ['key' => 'ticket_vip_sla_minutes',           'value' => '30',       'type' => 'number', 'desc' => 'دقایق اولویت پاسخگویی تیکت کاربران VIP (SLA)'],
                ['key' => 'dispute_express_queue',            'value' => '1',        'type' => 'boolean', 'desc' => 'پرچم ارجاع فوری داوری به داور ارشد'],
                ['key' => 'sentry.auto_resolve_enabled',      'value' => '0',        'type' => 'boolean', 'desc' => 'بستن خودکار ایسوهای قدیمی سنتری'],
                ['key' => 'sentry.auto_resolve_days',         'value' => '90',       'type' => 'number', 'desc' => 'روزِ بدون رخداد قبل از بسته‌شدن خودکار ایسوی سنتری'],
                ['key' => 'sentry.auto_resolve_max_count',    'value' => '5',        'type' => 'number', 'desc' => 'سقف بستن خودکار ایسو در هر اجرای جاب'],
            ],

            // ─────────────────────────────────────────────
            // ضدتقلب و نمرهٔ اعتماد
            // ─────────────────────────────────────────────
            'antifraud' => [
                ['key' => 'antifraud_min_trust_score',  'value' => '60', 'type' => 'number', 'desc' => 'حداقل نمرهٔ اعتماد برای دسترسی کامل به ماژول‌ها'],
                ['key' => 'antifraud_soft_min_score',   'value' => '40', 'type' => 'number', 'desc' => 'آستانهٔ هشدار نرم (محدودیت جزئی) نمرهٔ اعتماد'],
                ['key' => 'antifraud_min_task_score',   'value' => '70', 'type' => 'number', 'desc' => 'حداقل نمرهٔ کیفیت تسک برای پذیرش خودکار'],
                ['key' => 'antifraud_max_risk_score',   'value' => '30', 'type' => 'number', 'desc' => 'حداکثر نمرهٔ ریسک مجاز قبل از مسدودسازی'],
                ['key' => 'behavioral_min_interactions', 'value' => '5', 'type' => 'number', 'desc' => 'حداقل تعامل برای شناخته‌شدن رفتار طبیعی کاربر'],
                ['key' => 'behavioral_min_seconds',     'value' => '4',  'type' => 'number', 'desc' => 'حداقل ثانیهٔ حضور در صفحه برای احتساب تعامل واقعی'],
                ['key' => 'behavior_farm_time_threshold', 'value' => '3', 'type' => 'number', 'desc' => 'آستانهٔ (ساعت) الگوی زمانی مشکوک مزرعه‌ای در رفتار'],
                ['key' => 'login_risk_window_seconds',  'value' => '1800', 'type' => 'number', 'desc' => 'پنجرهٔ زمانی شمارش ورودهای ناموفق (ثانیه) — ۱۸۰۰ = ۳۰ دقیقه'],
                ['key' => 'login_risk_limit_1',         'value' => '1',  'type' => 'number', 'desc' => 'حد ورود ناموفق برای سطح ریسک ۱'],
                ['key' => 'login_risk_score_1',         'value' => '25', 'type' => 'number', 'desc' => 'نمرهٔ ریسک سطح ۱ ورود مشکوک'],
                ['key' => 'login_risk_limit_2',         'value' => '2',  'type' => 'number', 'desc' => 'حد ورود ناموفق برای سطح ریسک ۲'],
                ['key' => 'login_risk_score_2',         'value' => '40', 'type' => 'number', 'desc' => 'نمرهٔ ریسک سطح ۲ ورود مشکوک'],
                ['key' => 'login_risk_limit_3',         'value' => '3',  'type' => 'number', 'desc' => 'حد ورود ناموفق برای سطح ریسک ۳'],
                ['key' => 'login_risk_score_3',         'value' => '65', 'type' => 'number', 'desc' => 'نمرهٔ ریسک سطح ۳ ورود مشکوک'],
                ['key' => 'login_risk_limit_4',         'value' => '4',  'type' => 'number', 'desc' => 'حد ورود ناموفق برای سطح ریسک ۴ (شدید)'],
                ['key' => 'login_risk_score_4',         'value' => '85', 'type' => 'number', 'desc' => 'نمرهٔ ریسک سطح ۴ ورود مشکوک'],
                ['key' => 'trust_thresh_low',           'value' => '40', 'type' => 'number', 'desc' => 'آستانهٔ اعتماد پایین'],
                ['key' => 'trust_thresh_med',           'value' => '60', 'type' => 'number', 'desc' => 'آستانهٔ اعتماد متوسط'],
                ['key' => 'trust_thresh_high',          'value' => '80', 'type' => 'number', 'desc' => 'آستانهٔ اعتماد بالا'],
                ['key' => 'trust_thresh_crit',          'value' => '20', 'type' => 'number', 'desc' => 'آستانهٔ اعتماد بحرانی (زیر آن = مسدودی)'],
                ['key' => 'trust_mod_verycrit',         'value' => '-10', 'type' => 'number', 'desc' => 'تعدیل اعتماد برای وضعیت فوق‌بحرانی'],
                ['key' => 'trust_mod_crit',             'value' => '-5',  'type' => 'number', 'desc' => 'تعدیل اعتماد برای وضعیت بحرانی'],
                ['key' => 'trust_mod_low',              'value' => '0',   'type' => 'number', 'desc' => 'تعدیل اعتماد برای وضعیت پایین'],
                ['key' => 'trust_mod_med',              'value' => '5',   'type' => 'number', 'desc' => 'تعدیل اعتماد برای وضعیت متوسط'],
                ['key' => 'trust_mod_high',             'value' => '10',  'type' => 'number', 'desc' => 'تعدیل اعتماد برای وضعیت بالا'],
                ['key' => 'restriction_trust_limit_low',   'value' => '60', 'type' => 'number', 'desc' => 'حد اعتماد برای محدودیت سطح low (نسبت تسک/جایزه ۶۰٪)'],
                ['key' => 'restriction_trust_limit_medium', 'value' => '40', 'type' => 'number', 'desc' => 'حد اعتماد برای محدودیت سطح medium (نسبت ۳۰٪)'],
                ['key' => 'restriction_trust_limit_high',  'value' => '20', 'type' => 'number', 'desc' => 'حد اعتماد برای محدودیت سطح high (نسبت ۱۰٪)'],
                ['key' => 'scoring_weight_behavior',    'value' => '0.2',  'type' => 'number', 'desc' => 'وزن رفتار در محاسبهٔ نمرهٔ ریسک (۰ تا ۱)'],
                ['key' => 'scoring_weight_interaction', 'value' => '0.25', 'type' => 'number', 'desc' => 'وزن تعامل در محاسبهٔ نمرهٔ ریسک (۰ تا ۱)'],
                ['key' => 'scoring_weight_time',        'value' => '0.3',  'type' => 'number', 'desc' => 'وزن زمان در محاسبهٔ نمرهٔ ریسک (۰ تا ۱)'],
                // FIX راند ۷۸ (کشف URL ×۲): endpoint سرویس جغرافیای ip-api قابل‌تنظیم شد.
                // placeholder {ip} اجباری است؛ نسخهٔ رایگان ip-api فقط HTTP است (HTTPS نیازمند کلید pro)؛
                // سرویس lookupIPAPI در صورت نبود placeholder به پیش‌فرض برمی‌گردد.
                ['key' => 'antifraud_geo_ipapi_url', 'value' => 'http://ip-api.com/json/{ip}?fields=status,country,countryCode,city,lat,lon,timezone', 'type' => 'string', 'desc' => 'قالب URL سرویس جغرافیایی ip-api با placeholder اجباری {ip} — نسخهٔ رایگان فقط HTTP است؛ برای HTTPS از کلید pro استفاده کنید'],
            ],

            // ─────────────────────────────────────────────
            // کپچا
            // ─────────────────────────────────────────────
            'captcha' => [
                ['key' => 'captcha_enabled',        'value' => '1',    'type' => 'boolean', 'desc' => 'فعال/غیرفعال بودن کپچا در کل سایت'],
                ['key' => 'captcha_type',           'value' => 'math', 'type' => 'string',  'desc' => 'نوع پیش‌فرض: math / image / behavioral / recaptcha_v2 / recaptcha_v3'],
                ['key' => 'recaptcha_site_key',     'value' => '',     'type' => 'string',  'desc' => 'Site Key گوگل reCAPTCHA (خالی = fallback به env)'],
                ['key' => 'recaptcha_secret_key',   'value' => '',     'type' => 'secret',  'desc' => 'Secret Key گوگل reCAPTCHA (خالی = fallback به env)'],
                ['key' => 'recaptcha_v3_threshold', 'value' => '0.5',  'type' => 'number',  'desc' => 'آستانه امتیاز reCAPTCHA v3 (۰ ربات تا ۱ انسان)'],
                ['key' => 'captcha_expire_minutes', 'value' => '5',    'type' => 'number',  'desc' => 'مدت اعتبار چالش کپچا به دقیقه'],
                ['key' => 'captcha_max_attempts',   'value' => '3',    'type' => 'number',  'desc' => 'حداکثر تلاش اشتباه قبل از قفل موقت'],
            ],

            // ─────────────────────────────────────────────
            // اپلیکیشن موبایل (FIX راند ۷۸ — کشف URL ×۲)
            // سه کلید پیش‌تر فقط با config() و کلیدهای شبحِ app.mobile.* خوانده
            // می‌شدند که در config.php وجود نداشتند → مقدار هاردکد همیشه برمی‌گشت.
            // اکنون قابل‌مشاهده و قابل‌ویرایش‌اند؛ مصرف‌کننده: AppConfigController.
            // ─────────────────────────────────────────────
            'mobile' => [
                ['key' => 'mobile_min_app_version',     'value' => '1.0.0', 'type' => 'string', 'desc' => 'کمینهٔ نسخهٔ اپ موبایل — نسخهٔ کلاینتِ پایین‌تر از آن آپدیت اجباری می‌گیرد (force_update)'],
                ['key' => 'mobile_latest_app_version',  'value' => '1.2.0', 'type' => 'string', 'desc' => 'آخرین نسخهٔ منتشرشدهٔ اپ موبایل — به کلاینت در /api/v1/config اعلام می‌شود'],
                ['key' => 'mobile_update_url',          'value' => 'https://chortke.com/app/download', 'type' => 'string', 'desc' => 'نشانی دانلود آخرین نسخهٔ اپ موبایل — به کلاینت در /api/v1/config اعلام می‌شود؛ باید URL واقعی و قابل‌دسترس باشد'],
            ],

            // ─────────────────────────────────────────────
            // امتیازها (XP)
            // ─────────────────────────────────────────────
            'xp' => [
                ['key' => 'xp_custom_task',              'value' => '10',   'type' => 'number', 'desc' => 'XP اعطایی برای تکمیل هر تسک سفارشی'],
                ['key' => 'xp_content_approval',         'value' => '50',   'type' => 'number', 'desc' => 'XP اعطایی برای تایید هر محتوا'],
                ['key' => 'xp_influencer_order_complete', 'value' => '2',   'type' => 'number', 'desc' => 'XP اعطایی به خریدار پس از تکمیل سفارش اینفلوئنسر'],
                ['key' => 'xp_influencer_verified',      'value' => '5',    'type' => 'number', 'desc' => 'XP اعطایی پس از تایید هویت اینفلوئنسر'],
                ['key' => 'xp_per_payment_unit',         'value' => '10000', 'type' => 'number', 'desc' => 'هر X تومان واریز از درگاه = ۱ XP'],
                ['key' => 'xp_max_per_payment',          'value' => '500',  'type' => 'number', 'desc' => 'سقف XP قابل دریافت در هر پرداخت'],
                ['key' => 'xp_growth_rate',              'value' => '50',   'type' => 'number', 'desc' => 'درصد سرعت ارتقای سطح کاربری'],
                ['key' => 'xp_synergy_mult_2',           'value' => '1.1',  'type' => 'number', 'desc' => 'ضریب هم‌افزایی با فعالیت در ۲ ماژول (1.1 = ۱۰٪ بیشتر)'],
                ['key' => 'xp_synergy_mult_3',           'value' => '1.25', 'type' => 'number', 'desc' => 'ضریب هم‌افزایی با فعالیت در ۳ ماژول'],
                ['key' => 'xp_synergy_mult_4',           'value' => '1.4',  'type' => 'number', 'desc' => 'ضریب هم‌افزایی با فعالیت در ۴ ماژول و بیشتر'],
                ['key' => 'xp_synergy_daily_cap',        'value' => '0.15', 'type' => 'number', 'desc' => 'حداکثر رشد روزانهٔ ضریب هم‌افزایی نسبت به دیروز'],
                ['key' => 'xp_decay_day1',               'value' => '0.05',  'type' => 'number', 'desc' => 'درصد ریزش روز اول غیبت (کاربر عادی؛ 0.05 = ۵٪)'],
                ['key' => 'xp_decay_day2',               'value' => '0.04', 'type' => 'number', 'desc' => 'درصد ریزش روز دوم غیبت (کاربر عادی)'],
                ['key' => 'xp_decay_day3',               'value' => '0.03', 'type' => 'number', 'desc' => 'درصد ریزش روز سوم غیبت (کاربر عادی)'],
                ['key' => 'xp_decay_after',              'value' => '0.02', 'type' => 'number', 'desc' => 'درصد ریزش روزهای بعد از سوم (کاربر عادی)'],
                ['key' => 'xp_decay_vip_first_day',      'value' => '0.5',  'type' => 'number', 'desc' => 'درصد ریزش روز اول غیبت (سطح‌های ویژه)'],
                ['key' => 'xp_decay_vip_rest',           'value' => '0.1',  'type' => 'number', 'desc' => 'درصد ریزش روزهای بعد (سطح‌های ویژه)'],
                ['key' => 'xp_vip_decay_min_sort',       'value' => '20',   'type' => 'number', 'desc' => 'حداقل sort_order سطح برای رژیم ریزش ویژه (۲۰ = نقره‌ای به بالا)'],
                ['key' => 'xp_daily_cap_per_context',    'value' => '500',  'type' => 'number', 'desc' => 'سقف XP روزانه برای هر ماژول به‌ازای هر کاربر (۰ = بی‌سقف) — ضدتقلب'],
                ['key' => 'xp_level_multiplier',         'value' => '1.5',  'type' => 'number', 'desc' => 'ضریب XP سراسری کاربران سطح‌بالا (1.5 = ۵۰٪ بیشتر)'],
                ['key' => 'xp_level_multiplier_min_sort', 'value' => '30',  'type' => 'number', 'desc' => 'حداقل sort_order سطح برای ضریب XP (۳۰ = طلایی به بالا)'],
            ],

            // ─────────────────────────────────────────────
            // تماس و پشتیبانی — توسط صفحهٔ /contact خوانده می‌شود
            // ─────────────────────────────────────────────
            'contact' => [
                ['key' => 'contact_email',    'value' => 'support@chortke.ir', 'type' => 'string', 'desc' => 'ایمیل پشتیبانی — نمایش در صفحهٔ تماس'],
                ['key' => 'contact_phone',    'value' => '',                   'type' => 'string', 'desc' => 'تلفن ارتباطی — نمایش در صفحهٔ تماس (خالی = مخفی)'],
                ['key' => 'telegram_support', 'value' => 'chortke_support',    'type' => 'string', 'desc' => 'آیدی تلگرام پشتیبانی — نمایش در صفحهٔ تماس (بدون @)'],
            ],

            // ─────────────────────────────────────────────
            // بکاپ آف‌سایت — حلقهٔ کامل DR [FIX-R91-B]: آپلود بکاپ‌های رمزشده (.enc) به مقصد خارجی
            // تصمیم امنیتی [X371 — راند ۹۳، جایگزین تصمیم plaintext راند ۹۱]: مقدارِ کلیدهای
            // نوع secret دیگر plaintext ذخیره نمی‌شود؛ در مسیر نوشتن (SettingsManager) با پاکت
            // «CHBSEC1|keyv=<n>|ts=<ISO8601>|<base64(openssl aes-256-cbc-salt-pbkdf2-iter10000)>»
            // مهر و موم می‌شوند (App\Services\Settings\SecretBox؛ passphrase = bin2hex(sha256(APP_KEY))
            // — همان خانوادهٔ مشتق پاکت بکاپ CHBKEAP1). خوانش‌ها شفاف بازگشایی می‌شوند
            // (AppSettings::castValue) و کش ردیس system:settings:v2 فقط فرم رمزنگاری‌شده را
            // نگه می‌دارد. پاکت‌های فاقد پیشوند (plaintext میراثی) تا نخستین بازنویسی بدون
            // تغییر پاس می‌شوند (مهاجرت نرم).
            // ─────────────────────────────────────────────
            'offsite' => [
                ['key' => 'offsite_backup_enabled', 'value' => '0',    'type' => 'boolean', 'desc' => 'آپلود خودکار بکاپ‌های رمزشده به مقصد خارجی — پیش‌فرض خاموش؛ جاروب شبانه/بلافاصله پس از هر بکاپ'],
                ['key' => 'offsite_driver',         'value' => 's3',   'type' => 'string',  'desc' => 'درایور مقصد آف‌سایت — s3 یا ftp'],
                ['key' => 'offsite_s3_endpoint',    'value' => '',     'type' => 'string',  'desc' => 'آدرس پایهٔ S3 سازگار (مثل https://s3.example.com) — فقط scheme://host[:port]، path-style'],
                ['key' => 'offsite_s3_bucket',      'value' => '',     'type' => 'string',  'desc' => 'نام باکت مقصد — فقط نام باکت، بدون مسیر'],
                ['key' => 'offsite_s3_region',      'value' => 'us-east-1', 'type' => 'string', 'desc' => 'منطقهٔ امضای SigV4 (برای اکثر سازگارها us-east-1 درست است)'],
                ['key' => 'offsite_s3_access_key',  'value' => '',     'type' => 'string',  'desc' => 'کلید دسترسی (Access Key) S3'],
                ['key' => 'offsite_s3_secret_key',  'value' => '',     'type' => 'secret',  'desc' => 'کلید مخفی (Secret Key) S3 — در UI ماسک می‌شود'],
                ['key' => 'offsite_s3_prefix',      'value' => 'chortke', 'type' => 'string', 'desc' => 'پیشوند کلید شیء در مقصد (مثل chortke/backup_....enc)'],
                ['key' => 'offsite_ftp_host',       'value' => '',     'type' => 'string',  'desc' => 'میزبان FTP/FTPS (بدون scheme و پورت)'],
                ['key' => 'offsite_ftp_port',       'value' => '21',   'type' => 'number',  'desc' => 'پورت FTP (پیش‌فرض ۲۱)'],
                ['key' => 'offsite_ftp_user',       'value' => '',     'type' => 'string',  'desc' => 'نام کاربری FTP'],
                ['key' => 'offsite_ftp_pass',       'value' => '',     'type' => 'secret',  'desc' => 'رمز عبور FTP — در UI ماسک می‌شود'],
                ['key' => 'offsite_ftp_secure',     'value' => '1',    'type' => 'boolean', 'desc' => 'FTPS صریح اجباری (TLS — معادل --ssl-reqd)؛ خاموش = FTP ساده (نام‌رمز، فقط شبکهٔ مطمئن)'],
                ['key' => 'offsite_ftp_path',       'value' => '/backups', 'type' => 'string', 'desc' => 'پوشهٔ مقصد روی سرور FTP (باید از قبل موجود باشد)'],
            ],

            // ─────────────────────────────────────────────
            // تصاویر و لوگو (آپلود)
            // ─────────────────────────────────────────────
            'images' => [
                ['key' => 'site_logo',          'value' => 'assets/images/logo.png',         'type' => 'image', 'desc' => 'لوگوی اصلی برند — سایدبار پنل کاربر و ادمین، هدر صفحهٔ ورود ادمین، ناوبار مهمان (پیشنهادی: PNG شفاف با نسبت حدود ۳٫۴:۱ مثل ۳۲۹×۹۶)'],
                ['key' => 'site_logo_footer',   'value' => 'assets/images/logo-icon.png',    'type' => 'image', 'desc' => 'نشان فوتر — جعبهٔ مربعی ۶۰×۶۰ (خالی = از لوگوی اصلی استفاده می‌شود؛ پیشنهادی: نشان مربعی)'],
                ['key' => 'site_favicon',       'value' => 'assets/images/favicon.png',      'type' => 'image', 'desc' => 'فاوآیکون مرورگر (پیشنهادی: PNG مربعی ۶۴×۶۴)'],
                ['key' => 'site_favicon_apple', 'value' => 'assets/images/logo-icon-180.png','type' => 'image', 'desc' => 'آیکن صفحهٔ اصلی iOS — Apple Touch Icon (پیشنهادی: PNG مربعی ۱۸۰×۱۸۰)'],
                ['key' => 'site_og_image',      'value' => '',                               'type' => 'image', 'desc' => 'تصویر اشتراک‌گذاری شبکه‌های اجتماعی — Open Graph (پیشنهادی: ۱۲۰۰×۶۳۰)'],
            ],
        ];
    }

    /**
     * لیبل فارسی و ترتیب تب‌ها — منبع یکتا برای کنترلر و ویو.
     * @return array<string, string>
     */
    public static function categories(): array
    {
        return [
            'general'     => 'عمومی و برند',
            'images'      => 'تصاویر و لوگو',
            'banking'     => 'بانکی و پرداخت',
            'crypto'      => 'ارز دیجیتال',
            'wallet'      => 'کیف پول',
            'task'        => 'تسک‌ها و محتوا',
            'influencer'  => 'اینفلوئنسر و استوری',
            'marketplace' => 'ویترین و معاملات',
            'investment'  => 'سرمایه‌گذاری',
            'referral'    => 'زیرمجموعه‌گیری',
            'prediction'  => 'پیش‌بینی و قرعه‌کشی',
            'ads'         => 'تبلیغات و بنر',
            'video_ads'   => 'ویدیوی جایزه‌دار',
            'notification' => 'اعلان‌ها',
            'seo'         => 'جستجو و سئو',
            'security'    => 'امنیت و نشست',
            'antifraud'   => 'ضدتقلب و اعتماد',
            'captcha'     => 'کپچا',
            'xp'          => 'امتیازها (XP)',
            'offsite'     => 'بکاپ آف‌سایت',
            'contact'     => 'تماس و پشتیبانی',
            'mobile'      => 'اپلیکیشن موبایل',
        ];
    }

    /**
     * seedهای یک دسته (یا null اگر دسته در کاتالوگ نیست).
     * @return list<array{key:string,value:string,type:string,desc:string}>|null
     */
    public static function seedsFor(string $category): ?array
    {
        $all = self::all();
        return $all[$category] ?? null;
    }

    /**
     * FIX راند ۷۸ (X309): متادیتای (گروه، نوع) یک کلید از کاتالوگ — برای
     * ساخت رکورد درست هنگام INSERT از مسیر SettingsManager::set. خروجی null
     * یعنی کلید خارج از کاتالوگ است و رفتار قدیمی (group پیش‌فرض) رخ می‌دهد.
     *
     * @return array{group:string,type:string}|null
     */
    public static function metaFor(string $key): ?array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::all() as $group => $seeds) {
                foreach ($seeds as $seed) {
                    $map[$seed['key']] = ['group' => $group, 'type' => (string)$seed['type']];
                }
            }
        }
        return $map[$key] ?? null;
    }

    /**
     * 🛡️ یک‌بار-برای-همیشه: نقشهٔ مهاجرت گروهِ رکوردهای قدیمی به تب درست.
     * کلید → گروهِ درستِ کاتالوگ. اجرای آن رکوردهای اشتباه-گروه‌شدهٔ
     * (مثلاً کلیدهای مالی زیر group='video_ads' یا group='payment') را
     * به تب واقعی‌شان منتقل می‌کند؛ بدون تغییر مقدار/نوع/توضیح.
     *
     * @return array<string, string> key => correctGroup
     */
    public static function groupMigrations(): array
    {
        $map = [];
        foreach (self::all() as $group => $seeds) {
            foreach ($seeds as $seed) {
                $map[$seed['key']] = $group;
            }
        }
        return $map;
    }
}
