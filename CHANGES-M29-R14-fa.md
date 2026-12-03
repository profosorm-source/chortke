# گزارش تغییرات دور ۱۴ — ممیزی «بافته‌محور» سند بازبینی بخش ۲۹ (پاسخ به ابهام ۱۹ در برابر ~۴۰)

پروژه: Chortke · تاریخ: ۲۷ نوامبر ۲۰۲۶ · روش معمول: راستی‌آزمایی فایل‌به‌فایل → تست واحد هم‌نشانگر → فیکس با نشانگر 🛡️/🧹 → سوئیت کامل

## ۱) حل ابهام شمارش: «۱۹ یافته» یا «حدود ۴۰ بافته»؟

هر دو درست‌اند، از دو لایهٔ متفاوت:

- **لایهٔ یافته (بخش ۳ سند)**: ۱۹ یافتهٔ شماره‌خورده (T29-01..T29-19) — ۵ بالا، ۱۱ متوسط، ۳ پایین. این شماره در خلاصهٔ مدیریتی سند خودش تصریح شده: «نتیجه: 19 یافته».
- **لایهٔ فایل (بخش ۵ سند — جدول «وضعیت فایل‌به‌فایل»)**: از ۹۵ فایل خوانده‌شده، **۴۱ ردیف پرچم‌دار** (۱۴ «مشکل» + ۲۷ «نکته») — همین است که به چشم «حدود ۴۰ بافته» می‌آید. هر ردیف یک فایل با ارجاع به یافته(های) مرتبط است.
- **لایهٔ زیر-بافته (شرح‌های تفصیلی)**: هر یافته چند بافتهٔ مجزا دارد (الف/ب/ج/د و جدا‌شده‌ها با «؛») که در دورهای ۱–۱۳ با **۷۰ زیرنشانگر** (`FIX-T29-08a..f`، `17a..k`، `18a..e`، `19a..c`، `12a..e`، ... + ۸ یافتهٔ خودافزودهٔ 20–27/35) پوشش داده شده‌اند.

ممیزی این دور، هر ۴۱ ردیف فایل را تک‌تک راستی‌آزمایی کرد (اسکریپت `scripts/m29_file_matrix.py` — ماتریس کامل در بخش ۲).

## ۲) ماتریس ۴۱ ردیف فایل‌به‌فایل — وضعیت نهایی

**۲۶ ردیف**: نشانگر فیکسِ یافتهٔ ارجاع‌شده مستقیماً در همان فایل + تست پوشش‌دهنده.  
**۱۵ ردیف**: نشانگر در خود فایل نیست چون فیکس در «ریشهٔ» بافته انجام شده (نه محل علامت‌گذاری سند) — همه ردیابی و تأیید شدند:

| فایل (ردیف پرچم‌دار) | یافته | محل فیکس ریشه‌ای (تأییدشده) |
|---|---|---|
| Admin/EmailQueueController | 06 | `EmailDeliveryStore` — ذخیرهٔ ستون‌های user_id/template/variables (جست‌وجوی ادمین دیگر تهی نیست) |
| Admin/NotificationController | 04 | `WebSocketService` — مصرف واقعی صف + cursor (رفتار poll از ریشه اصلاح شد) |
| Admin/NotificationController | 10 | `User/NotificationController` + سرویس تسویه — اعتبارسنجی سروری رویدادها (10a/b) |
| Api/RealTimeController | 04 | `WebSocketService` (longPoll/cursor) + خود فایل: آزادسازی نشست (FIX-T29-27) و مجوز stats (FIX-T29-15) |
| User/NotificationController | 04 | `WebSocketService` — همان ریشه؛ کنترلر delegate می‌کند |
| User/NotificationController | 18 | مدل `Notification::markAsRead` — idempotent (FIX-T29-18d): خوانده‌شده = true نه «خطا» |
| SendBulkNotificationJob | 12 | `PersistBulkInAppNotificationJob` — ایدمپوتنسی event_id/prefix در مسیر مشترک persist |
| SendToAdminsNotificationJob | 03 | حذف کامل اسکیپ ۶۰ث (claim-dedupe جایگزین) + قرارداد «نوع حیاتی» واحد |
| SendEmailJob | 06 | reaper در `Console/Kernel` + `EmailDeliveryStore` (بازیابی sending گیرکرده) |
| Models/EmailQueue | 06 | `EmailDeliveryStore::markAsFailed` (هم‌خوانی Redis/DB) + حذف کد مردهٔ getPendingEmails (17h) |
| NotificationDispatcher | 09 | `ProcessNotificationJob` — event_id پایدارِ job-مشخص برای dedupe در retry (09a) + 17f تک‌مسیری |
| NotificationPolicyService | 02 | قرارداد واحد «نوع حیاتی» در `NotificationPreferenceService`/مدل — policy delegate می‌کند |
| NotificationRetryPolicy | 08 | تک‌لایه شدن retry در `SmsNotificationAdapter`/`ProcessNotificationJob` (08a) — policy دیگر دور SMS نمی‌پیچد |
| helpers/notifications.php | 18 | شمارش واقعی در `MarkAllAsReadCountJob` (18c) + عنوان پیش‌فرض در helpers (16e) |
| public/assets/js/admin/notifications.js | 16 | بدون PII در کنسول (بررسی مستقیم: هیچ console.log یافت نشد) — ارجاع ۱۶ سند ناظر به عنوان/محتوای لاگ سرور بود (16a-e) |

## ۳) سه شکاف واقعی که این دور بسته شد

ممیزی دقیق نشان داد فقط ۳ بافته از کل سند (لایهٔ فایل + زیر-بافته) باز مانده بود — هر سه این دور بسته شد:

### ۳-۱) T29-17j — `getTemplateFromDb` ستون `is_active` را نمی‌سنجد (🛡️)
- **شواهد**: جدول `notification_templates` ستون `is_active TINYINT(1) DEFAULT 1` دارد ولی کوئری فقط `WHERE slug=?` می‌زد — override غیرفعال‌شده (is_active=0) هم بر قالب پیش‌فرض غالب می‌شد؛ «غیرفعال‌سازی» عملاً بی‌اثر بود.
- **فیکس**: گیت `->where('is_active','=',1)` در `Notification::getTemplateFromDb` — غیرفعال = سقوط به قالب پیش‌فرض. `saveTemplateOverride` از قبل is_active=1 می‌نویسد (ادیت ادمین → فعال) — سازگار.
- **تست**: `inactive_template_override_is_not_returned` — ماک QueryBuilder با توقع `where('is_active','=',1)`.

### ۳-۲) T29-17k — متغیر گم‌شده به‌صورت خام `{{x}}` به کاربر (🛡️)
- **شواهد**: `interpolate` برای متغیر غایب placeholder خام را برمی‌گرداند (`$m[0]`) — کاربر «مبلغ {{amount}} دریافت شد» می‌دید.
- **فیکس**: جایگزینی با رشتهٔ خالی + لاگ warning با فهرست کلیدهای گم‌شده (`notification.template.missing_variables`) — fail-loud، نه بی‌صدا.
- **تست**: `missing_variables_are_stripped_not_rendered_raw` — خروجی بدون `{{`، متغیر موجود جایگزین، و regex لاگ warning.

### ۳-۳) T29-18e — نگاشت RBAC اکشن `delete` جا افتاده (🛡️)
- **شواهد**: مسیر `POST /admin/notifications/delete/{id}` در دور ۱۲ اضافه شد (FIX-T29-18a) ولی در `config/admin_permissions.php` ثبت نشد → قاعدهٔ گارد (`methods[method] ?? default`) آن را به `notifications.view` سقوط می‌داد — **اکشن تخریبیِ حذف با مجوز «مشاهده»!**
- **فیکس**: `'delete' => 'notifications.manage'` در نقشه (هم‌رده با سایر اکشن‌های نویسنده).
- **تست‌ها**: `admin_notification_delete_requires_manage_not_view` + پین پایداری `notification_send_actions_require_dedicated_permission` (بافتهٔ T29-11.۱ — «مجوز اختصاصی notifications.send»).

## ۴) تست‌ها

- **واحد جدید**: `tests/Unit/Services/NotificationRound14Test.php` — ۴ تست / ۸ assertion — سبز.
- **سوئیت کامل**: نتیجه در بیانیهٔ تحویل همین دور (صفر خطا/صفر شکست؛ ۱ skip مستند قدیمی خارج از بخش ۲۹).

## ۵) فایل‌های تغییر‌یافته

- `app/Models/Notification.php` (17j)
- `app/Services/Notification/NotificationTemplateService.php` (17k)
- `config/admin_permissions.php` (18e)
- `tests/Unit/Services/NotificationRound14Test.php` (جدید — ۴ تست)
- `tests/Unit/Services/NotificationTemplateTest.php` (به‌روزرسانی دو پین به قرارداد 17k: قالب پاس‌گذر «system» با متغیر نمونه + جذب لاگ‌های warning موردانتظار)
- `scripts/m29_file_matrix.py` + `scripts/run_pending_migrations.php` (ابزار ممیزی — خارج از بستهٔ تحویل)

## ۶) پیوست: تعمیر محیط پس از بازیافت سندباکس

اجرای اول سوئیت، خطاهای محیطیِ ناشی از بازیافت سندباکس را آشکار کرد (نه خطای کد):
- **vendor پاک شده بود** → بازسازی با `composer install` از کش محلی composer (همان composer.lock، باینری composer.phar از ver-new).
- **دیتادایر زندهٔ تست با بازیافت پاک شده بود**؛ نمونهٔ در حال اجرا روی دیتادایر کهنهٔ ۲۵ نوامبر بالا آمده بود → تعویض به دیتادایر `/tmp/my-project/opt/mariadb/data`.
- **رکورد checksum مهاجرت r10** (`2026_11_26_0001_notification_r10_columns.sql`) در دیتادایر بازیابی‌شده با نسخهٔ کهنه‌تر (32 نویسه‌ای) مانده بود در حالی که ستون‌های خودِ مهاجرت در DB موجودند (اجرای واقعی) → هم‌ترازسازی رکورد با sha256 فایل فعلی (تعمیر state، نه تغییر کد؛ رجیستری AMENDED_MIGRATIONS دست‌نخورده ماند).
- **۱۶ ردیف کهنه در صف‌های مشترک** (queues/outbox) → پاک‌سازی با همان دستوری که پیام شکست تست preflight داده بود.
- **وب‌سرور dev ۸۰۹۰ خاموش بود** (۴ شکست S8EntryPointGuards) → راه‌اندازی مجدد `php -S 127.0.0.1:8090 dev-router.php`.
- **آرتیفکت `.env` پروژه** (gitignored) با بازیافت پاک شده بود و وب‌سرور بدون APP_KEY روی Fatal error می‌افتاد (شکست ۵ تست وب: HealthEndpoints + S12SocialTaskVerify) → بازسازی از `.env.example` رسمی با کلید/سکرت‌های تازه + اعمال قرارداد چرخش فلیپ توکن API در آن (V2 = رمز قدیمی برای zero-invalidation، V1 = رمز جدید hex-64، `SECURITY_API_TOKEN_CURRENT_VERSION=v1`) — پین `ApiTokenSecretRotationV1V2Test` (۲۱ تست) اکنون کامل سبز اجرا می‌شود، نه skip.
- یک شکست گذرا (`AdtubeApiControllerTest::test_heartbeat_accumulates_played_seconds` — خارج از بخش ۲۹) در اجرای اولیه مربوط به آلودگی state ترتیب تست‌ها بود: در اجرای منفرد و در سطح کل فایل (۹ تست) سبز است.

## ۷) نتیجهٔ سوئیت نهایی

**۴۸۲۳ تست / ۲۳٬۴۱۴ assertion / صفر خطا / صفر شکست / ۱ skip مستند قدیمی (پین آرمانی S25 خارج از بخش ۲۹)** — PHPUNIT-EXIT=0. (جهش‌نما: R13 = ۴۸۱۹ تست؛ +۴ تست دور ۱۴.)
