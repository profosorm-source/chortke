# گزارش دور ۱۶ — بازبینی عمیق فایل‌به‌فایل کل بخش ۲۹

پروژه: Chortke · تاریخ: ۲۷ نوامبر ۲۰۲۶ · روش: **خواندن کامل تک‌تک فایل‌های بخش ۲۹** (نه الگومحور — خودِ کد، خط‌به‌خط)

## ۱) دامنه

هر ۹۶ فایل جدول فایل‌به‌فایل سند + سه فایل موتورِ جدول‌نشده که بخش به آن‌ها وابسته است (`BlastBatchSupport`، `NotificationUrlSanitizer`، `Notification` مدل). مجموعاً ۹۹ فایل / ~۱۹٬۶۰۰ خط خوانده شد. در حین کار دو حادثهٔ زیرساختی محیط هم رخ داد و ترمیم شد (رکورد در بخش ۴).

## ۲) نتیجهٔ کلی

بازبینی عمیق، دو یافتهٔ واقعیِ جدید به دست داد (هر دو از جنس «نیمه‌کاره‌ماندنِ یک فیکس» — دقیقاً همان کلاسی که فقط با خواندن کامل کد پیدا می‌شود)؛ بقیهٔ فایل‌ها با قراردادهای مستند سند سازگار بودند.

## ۳) دو یافتهٔ جدید — هر دو فیکس و پین شدند

### ۳-۱) FIX-T29-15e — جابه‌جایی bind ستون‌های group_key/idempotency_key در جاب ادمین‌ها (بالا)
- **کشف**: در `SendToAdminsNotificationJob::handle`، ترتیب ستون‌های INSERT `(..., channel, group_key, idempotency_key)` بود ولی پارامترها به ترتیب `channel, idempotencyKey, groupKey` بسته می‌شدند.
- **اثر عملی (با وجود ایندکس `uniq_notif_idem_user_channel`)**: ستون idempotency_key مقدارِ «type» می‌گرفت ⇒ دومین هشدارِ **متفاوتِ** همان نوع برای همان ادمین با `ON DUPLICATE KEY UPDATE id=id` **بی‌صدا drop می‌شد** — از دست رفتن هشدار امنیتی. (دو خواهر — SendToAll/SendToSegment از موتور BlastBatchSupport — ترتیب درست داشتند؛ فقط جاب ادمین‌ها استثنا بود.)
- **فیکس**: ترتیب bind هم‌تراز ستون‌ها (group_key اول، idempotency_key آخر — هم‌قرارداد `BlastBatchSupport::bulkInsert`).
- **پین**: `NotificationDeepReview16Test::distinct_admin_alerts_of_same_type_both_persist` — دو هشدار متفاوت هم‌نوع (priority=high برای عبور از rate-limit ادمین) باید هر دو ذخیره شوند؛ پیش از فیکس این تست fail است.

### ۳-۲) FIX-T29-15d — پین DNS تلگرامِ مرده (متوسط)
- **کشف**: در `LogNotificationAdapter::sendTelegram`، متغیر `$pinnedTelegramResolve` محاسبه می‌شد (کامنت ۱۹c ادعای پین دارد) ولی closure فقط `($url, $data)` را capture می‌کرد و `CURLOPT_RESOLVE` ست نمی‌شد — پنجرهٔ TOCTOU/DNS-rebinding که FIX-T29-19c برای وب‌هوک بسته بود، برای تلگرام باز ماند (کد مردهٔ گمراه‌کننده).
- **فیکس**: پاس پین به هر دو closure + اعمال `CURLOPT_RESOLVE` (همان الگوی `sendWebhook`).
- **پین**: `NotificationDeepReview16Test::telegram_dns_pin_is_actually_applied_to_curl` (پین سطح-سورس هم‌الگوی تست‌های رفلکشن S17).

### ۳-۳) یافته ۳ — نشتی mock در کانتینر سراسری از تست (تست-هارنس)
- **کشف**: `NotificationRound12Test::notify_helper_default_title_is_type_aware` سرویس mock شده را با `Container::instance()` در کانتینرِ سراسریِ پروسه می‌بگذارد و در tearDown بازنمی‌گرداند؛ `Mockery::close()` انتظارها را می‌بندد ولی نمونهٔ مرده در کانتینر می‌ماند. دو تستِ خواهر (NotificationLimitsRound2Test، S18p6NotificationUnityTest) بهداشتِ `forget()` در tearDown دارند — این یکی استثنا بود. با افزودن فایل تست جدید، ترتیب کشف فایل‌سیستم جابه‌جا شد و نمونهٔ مرده به `NotificationRound15Test` نشت کرد (۴ خطای «No matching handler»).
- **فیکس**: `forget(NotificationService)` در tearDown (هم‌الگوی دو خواهر).

### ۳-۴) موارد بررسی‌شده و تأیید «یافته نیست»
- **تسویهٔ کلیک آگهی بدون گیت‌های shown/opened**: تأیید شد `AdsBudgetSettlementService::settleNotificationView` با کلید ایدمپوتنسی per-(notification, eventType) و `FOR UPDATE` کار می‌کند (FIX-N-05) — کلیک مکرر یک‌بار تسویه می‌شود؛ یافته نیست.
- یک کاراکتر چینی اشتباهی در کامنت فارسی `SmsNotificationAdapter` (خط ۴۹۲) — صرفاً نمایشی؛ تغییر داده نشد تا diff فیکس‌ها تمیز بماند.

## ۴) حوادث زیرساختی محیط (این دور) و ترمیم

- بازیافت سندباکس: ۱۷۱ جدول فاسد (خاموشی ناگهانی وسط رایت‌های سوئیت) + DROP ناقص با «ورودی یتیم فرهنگ‌دادهٔ InnoDB» (خطای ۱۰۵۰ روی `CREATE TABLE IF NOT EXISTS` با information_schema تهی). ترمیم نهایی: دیتادایر اولیهٔ پاک `/home/z` (mysql سالم) → کپی به /tmp → حذف SQL-درست پایگاه‌ها → **بازسازی کامل از ۲۶۷ مهاجرت (۰ خطا)**.
- `restore_env_full.sh` ارتقا یافت: بازیابی خودکار دیتادایر فاسد از مبنا + بازسازی خودکار + اصلاح‌های `.env` (DB_NAME/APP_BASE_PATH) در همان اسکریپت — بازیافت‌های بعدی یک‌دستوری‌اند.

## ۵) پوشش خوانده‌شده (خلاصه به تفکیک)

| گروه | فایل‌ها | یافته |
|---|---|---|
| کنترلرها (۵) + Listener | User/Admin/RealTime/EmailQueue + NotificationRequestListener | پاک |
| سرویس‌های Notification/* (۱۲) + WebSocketService | همهٔ متدها شامل longPoll/markerها/bulkhead | پاک |
| مدل‌ها (۳) | Notification ۱۳۹۷ خط (کامل)، NotificationPreference، EmailQueue | پاک |
| آداپترها (۴) | Fcm ۹۵۶ (کامل)، Sms، Log، Push | **15d در Log** |
| کانال‌ها (۵) | Sms/Fcm/Push/Log | پاک |
| جاب‌ها (۲۳ + BlastBatchSupport + Cleanup + PersistBulk + Process + SendEmail) | همه | **15e در SendToAdmins** |
| ایمیل | EmailService ۱۰۷۳، EmailDeliveryStore ۷۵۸، cron×۲، قالب‌های ایمیل (۶) | پاک (ستون‌های 15a زنده) |
| ویوها (۱۰) + JS (۹) | همه escape/CSRF/confirm بررسی شد | پاک |
| Validatorها (۳) + helper + قراردادها (۳) | کامل | پاک |
| موتورهای جدول‌نشده (۳) | BlastBatchSupport/UrlSanitizer/(model counted) | پاک |

## ۶) نتیجهٔ سوئیت

**۴۸۳۳ تست / ۲۳٬۴۶۴ assertion / صفر خطا / صفر شکست / ۱ skip مستند قدیمی (پین آرمانی S25 خارج از بخش ۲۹)** — PHPUNIT-EXIT=0. (مبنا: R15 = ۴۸۳۱؛ +۲ تست پین دور ۱۶.)

## ۷) فایل‌های تغییر‌یافته این دور

- `app/Adapters/Notification/LogNotificationAdapter.php` (15d)
- `app/Jobs/Notification/SendToAdminsNotificationJob.php` (15e)
- `tests/Unit/Services/NotificationDeepReview16Test.php` (جدید — ۲ تست پین)
- `tests/Unit/Services/NotificationRound12Test.php` (بهداشت کانتینر — یافته ۳)
- `scripts/restore_env_full.sh` (ترمیم محیط — خارج از بسته)
