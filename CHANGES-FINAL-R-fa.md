# گزارش دور پایانی — راستی‌آزمایی کامل ۹۰ یافته + رفع باقیمانده‌ها

پروژه: Chortke · تاریخ: ۱ دسامبر ۲۰۲۶ · مبنا: کد پس از S31R3 (ریپو + زیپ‌های S31R1/R2/R3)
دامنه (دستور کارفرما): «حالا بررسی کن آیا یافته‌ای رفع نشده مانده یا نه»

## ۱) روش این دور

1. محیط از نو برپا شد (MariaDB + Redis + PHP 8.4.23 + ریپوی تازهٔ GitHub).
2. **نکتهٔ استقرار مهم:** ریپوی رسمی شامل دورهای T30R1–R4 بود ولی **زیپ‌های S31R1/R2/R3 هنوز روی ریپو اعمال نشده بودند** — سه زیپ به‌ترتیب روی کد محلی اعمال شد و راستی‌آزمایی روی «جدیدترین وضعیت تحویلی» انجام شد. (اگر ریپو به‌روز نشده، همین سه زیپ + زیپ این دور باید اعمال شوند.)
3. **هفت بازبین مستقل موازی** هر ۹۰ یافته را دوباره در کد واقعی بررسی کردند (نه ادعای مستندات): T30-01..41 (گزارش بخش ۳۰) + S31-01..50 (گزارش بخش ۳۱). هر یافته با قرارداد «محل + مشکل + معیار رفع» گزارش اولیه سنجیده شد.
4. هر یافته‌ای که «رفع نشده» یا «ناقص» تشخیص خورد، در همین دور رفع شد (فهرست §۲).

## ۲) نتیجهٔ راستی‌آزمایی (پیش از رفع‌های این دور)

| وضعیت | تعداد | شرح |
|---|---|---|
| رفع‌شدهٔ کامل | ۷۳ | با شاهد کد (فایل:خط) تأیید شد |
| ناقص (جزئی باقی مانده) | ۱۴ | T30-07، T30-17، T30-20، T30-24، T30-32، T30-35، T30-38 · S31-18، S31-22، S31-31، S31-32، S31-39، S31-41 (+S31-29 کانفیگ غایب) |
| رفع‌نشده | ۲ | **T30-27** (fallback دسته‌های ساختگی)، **T30-41b** (واژهٔ conversations) |
| به‌تعویقِ مستند | ۱ | S31-48 (جابه‌جایی enum امتیازدهی — خودِ شکستن SentryModel انجام شد: مدل ۲۰۹۸خطی → Facade منسوخ ۵۸۱خطی + ۷ مخزن) |

## ۳) رفع‌های این دور (۱۶ مورد)

### الف) بخش ۳۰

| # | رفع | فایل |
|---|---|---|
| T30-27 | fallback دسته‌های ساختگی حذف شد (`?: [پشتیبانی فنی/امور مالی]` → `?: []`) + مسیر legacy باگ (`?: 1`) با خطای روشن رد می‌شود + فرم ساخت تیکت حالت صریح «دسته‌ای تعریف نشده» را نشان می‌دهد | TicketQueryService، TicketService، views/user/tickets/index.php |
| T30-41b | «کل conversations:» → «کل گفتگوها:» | views/user/messages/index.php |
| T30-20 | کارت «تیکت‌های باز» از `total_all` کنترلر (شمارش بدون فیلتر) می‌خواند — قبلاً با `?status=open` عدد فیلترشده می‌داد | views/user/tickets/index.php |
| T30-35 | سهمیهٔ گزارش باگ API بعد از گارد screenshot و CreateBugReport مصرف می‌شود (۴ جریان دیگر از T30R1 درست بودند؛ این یک مسیر جا مانده بود) | Api/UserController |
| T30-38 | بستنِ دوبارهٔ تیکت/گزارشِ بسته = پاسخ idempotent صادقانه، بدون UPDATE دوم و بدون لاگ تکراری | TicketCommandService، TicketService |
| T30-24 | خطای سطح PHP در آپلود (بزرگ‌تر از upload_max_filesize، دریافت ناقص، …) دیگر بی‌صدا skip نمی‌شود — helper مشترک `upload_error_message()` + 422 + پاک‌سازی یتیم‌ها، هم تیکت هم پیام مستقیم | TicketController، MessageController، helpers |
| T30-32 | باز کردن پیام تماس فقط پیامِ هنوز-نخوانده را علامت می‌زند (GET ایدمپوتنت) — «نخوانده» ادمین دیگر با رفرش بی‌اثر نمی‌شود | Admin/ContactController |
| T30-17 | ناوبری «پیام‌های قدیمی‌تر ← / → جدیدتر» بالای چت — پیام‌های قدیمی‌تر از ۵۰ اخیر فقط با دست‌کاری ?page= قابل دیدن بودند | MessageController + views/user/messages/show.php |
| T30-07 | دامنهٔ تک-برچسبی فقط با TLDهای اصلی (com/ir/org/net) و برچسب ≥۳ نویسه‌ایِ آغازشده با حرف؛ io/me/co فقط در دامنهٔ زیردامنه‌دار — نمونه‌های مثبت‌کاذب گزارش (item.io، mr.net، «نسخه 2.me») با تست PCRE واقعی عبور داده شدند و دامنه‌های واقعی (mysite.ir، a.b.com، x.y.me، www.…، sub.domain.io) همچنان بلاک. دو الگوی مردهٔ نقطه‌محور روی $cleaned (که نقطه‌ها را حذف می‌کند) نیز حذف شدند | DirectMessageCommandService |

### ب) بخش ۳۱

| # | رفع | فایل |
|---|---|---|
| S31-18 + S31-39 | `storeEvent(): ?string` — شکست persist و drop توسط rate-limit هر دو **null** برمی‌گردانند (نه event_id جعلی)؛ هر دو نقطهٔ فراخوان هشدار (`captureException`/`captureAnomaly`) فقط با رویدادِ واقعاً ذخیره‌شده alert می‌فرستند | SentryErrorMonitor |
| S31-22 | محاسبات مردهٔ داشبورد حذف شدند — `trends` (۲× analyzeTrends) و `escalation_stats` هرگز در ویو رندر نمی‌شدند (داده‌های روند در analytics و escalation در alerts موجودند) | SentryAdminController |
| S31-31 | سه سنجهٔ صف (failed_jobs/queue_dlq/dlq_size) پنجرهٔ زمانی قانون را می‌گیرند (`failed_at`/`updated_at` — هم‌ستون پروب‌های سلامت)؛ کامنت KNOWN_METRICS هم‌راستا شد | SentryAlertRepository، AlertRulesEngine |
| S31-32 | probe ساختار `SHOW COLUMNS ... LIKE 'is_slow'` با کش static درون-فرایندی فقط یک‌بار در هر پردازش اجرا می‌شود (قبلاً در هر فراخوان ارزیابی قوانین) | SystemTelemetryModel |
| S31-41 | `date_to` فقط-تاریخ در مسیر AdvancedAuditTrail به بازهٔ نیمه‌باز `< ابتدای روز بعد` تبدیل شد — کل روزِ آخر دیگر حذف نمی‌شود؛ مقدار تاریخ-زمان عیناً `<=` می‌ماند | SentryAuditRepository |
| S31-29 | فایل `config/sentry.php` ارسال شد — چوب‌کلیدهای `performance.max_stored_queries` و `performance.sample_rate` برای اپراتور آشکار/قابل‌تنظیم (با env) | config/sentry.php |
| S31-23 | بازپخش اسپولِ audit در زمان‌بند اصلی cron.php (هر ۵ دقیقه) — قبلاً فقط با نصب دستی crontab اجرا می‌شد و روی استقرار پیش‌فرض اسپول هرگز تخلیه نمی‌شد | Console/Kernel |

### ج) تست‌ها (به‌روزرسانی پین‌ها به قراردادهای جدید + رفع سه شکست کهنه)

| فایل | تغییر |
|---|---|
| tests/Unit/Services/R74Section30UrgentPinningTest.php | پین closeBugReport به قرارداد جدید fetch(id+status) + تست جدید «بستنِ دوباره = idempotent no-op» (T30-38) |
| tests/Integration/ContainerBacked/Services/AccountDeletionEventWiringTest.php | ثبت PersistAuditRecordListener در تست (سیمِ هم‌قرارداد پروداکشن) — رفع شکست fail-loud بودنِ S31R3 زیر گارد PHPUnit |
| tests/Integration/ContainerBacked/Services/AuthServiceTest.php | statement سازگار برای prepare() در setUp — رفع دو شکست مسیر T32-3 |

### د) فهرست فایل‌های این دور (۲۲ + ۳ تست)

`CHANGES-FINAL-R-fa.md` · `config/sentry.php` (جدید) · `helpers/functions.php` · `app/Console/Kernel.php` · `app/Services/{TicketQueryService, TicketService, TicketCommandService, DirectMessageCommandService}.php` · `app/Controllers/Api/UserController.php` · `app/Controllers/User/{TicketController, MessageController}.php` · `app/Controllers/Admin/{ContactController, SentryAdminController}.php` · `app/Services/Sentry/ErrorMonitoring/SentryErrorMonitor.php` · `app/Repositories/Sentry/{SentryAlertRepository, SentryAuditRepository}.php` · `app/Services/Sentry/Alerting/AlertRulesEngine.php` · `app/Models/SystemTelemetryModel.php` · `views/user/tickets/index.php` · `views/user/messages/{index, show}.php` · سه فایل تست بالا

## ۴) باقیمانده‌های مستند (بدون تغییر کد — آگاهانه)

1. **T30-23**: طرح سهمیهٔ فرم تماس (سراسری ۶۰۰/ساعت + هر IP ۱۰/ساعت + اثرانگشت ۳/ساعت + ایمیل ۵/روز با کپچا) مصوبهٔ T30R1 است؛ سهمیهٔ ایمیلی همچنان با ایمیل قربانی قابل سوزاندن است (پشت کپچا) — اصلاح کامل نیاز به تأیید انسانی قوی‌تر دارد.
2. **T30-15**: اگر «بعضی» کلیدهای Redis زنده بمانند و بقیه منقضی شوند، مجموع Redis می‌تواند کمتر از DB بشمارَد (بازشماری کامل فقط در حالت کلید خالی/صفر اجرا می‌شود) — لبهٔ نادر، اثر فقط نمایش عدد.
3. **S31-40**: فهرست حساس سطح سینکِ LogService توکن‌سازی camelCase ندارد (همهٔ مسیرهای نوشتن از Core\Logger عبور می‌کنند که pre-redact می‌کند — شکاف فقط دفاع-در-عمق است).
4. **S31-13**: اگر APP_KEY خالی/openssl غایب باشد آرشیو 0600 ولی رمزنشده می‌ماند (تنزل مستند).

## ۵) صحت‌سنجی این دور

- **Lint:** هر ۲۲ فایل تغییرکرده با PHP 8.4 — بدون خطای سینتکس.
- **تست الگوی مستقل (PCRE واقعی):** ۱۰ نمونهٔ عبور + ۹ نمونهٔ بلاک برای الگوهای دامنهٔ جدید — همه مطابق انتظار (فقط foo.co.uk عبور می‌کند که در الگوی قبلی هم همین‌طور بود — uk هرگز در فهرست TLD نبود؛ رگرسیون نیست).
- **تست واحد — سوئیت کامل:** `phpunit` با ۱G حافظه و اعتبارنامهٔ تست (`CHORTKE_TEST_DB_USER/PASS`): **۴۸۸۶ تست، ۲۳۹۷۲ assertion، ۰ خطا، ۰ شکست** (۱ skip مستند — پین aspirational رد‌شدهٔ R16). سه خطای کهنهٔ محیطی نیز در همین دور رفع شد:
  - *AccountDeletionEventWiringTest*: گارد PHPUnit در AppServiceProvider ثبت PersistAuditRecordListener را متوقف می‌کرد ولی fail-loud بودنِ auditِ S31R3 به آن وابسته شد — تست هم‌اکنون سیمِ هم‌قرارداد پروداکشن را خودش ثبت می‌کند.
  - *AuthServiceTest (۲ تست)*: مسیر ورود ناموفق از T32-3 رکورد security_logs می‌نویسد؛ mock دی‌بی بچه‌mock بدون-expectation از PDOStatement می‌ساخت — statement سازگار به setUp اضافه شد.
  - *DistributedPatternsTest*: زیرپروسس CLI، env فرعی PHPUnit (root/پسورد خالی) را به ارث می‌برد و به DB وصل نمی‌شد — اجرای صحیح با متغیرهای CHORTKE_TEST_DB_USER/PASS (اصلاح پیکربندی اجرا، نه کد).
- **E2E مرورگر (Chromium واقعی روی 127.0.0.1:8090):**
  - صفحه‌بندی چت (T30-17): /messages/2 = ۵۰ پیام + ناوبری؛ کلیک «پیام‌های قدیمی‌تر» → ?page=2 با ۱۳ پیام + «→ پیام‌های جدیدتر» + «صفحهٔ ۲» ✓ (یک نقص لبه در خود همین رفع — دسترسی شیء‌ای به آرایهٔ other_user — همان‌جا اصلاح و دوباره E2E شد)
  - کارت‌های هاب (T30-20): با ?status=closed هر دو کارت «کل تیکت‌ها=۱» و «تیکت‌های باز=۱» بی‌فیلتر ماندند ✓
  - فرم دستهٔ تیکت (T30-27): ۴ دستهٔ واقعی seed (انتخاب کنید…/پشتیبانی فنی/مالی/حساب کاربری/سایر موارد) ✓؛ ثبت تیکت E2E تا /tickets/show/1 موفق
  - «کل گفتگوها:» فارسی (T30-41b) ✓
  - داشبورد Sentry ادمین پس از حذف محاسبات مرده (S31-22) بدون خطا رندر شد؛ صفحهٔ /status عمومی فقط سطح‌بالا (۷ از ۸ سرویس) بدون عدد ظرفیتی (S31-09) ✓
  - console/errors مرورگر در همهٔ صفحات بررسی‌شده: پاک
- **زمان‌بند:** `cron.php` / `cli.php cron:schedule` کارت audit:spool-replay را فهرست می‌کند؛ اجرای مستقیم آن no-op خالیِ spool را تأیید کرد (S31-23) ✓
- **آزمون زندهٔ پنجرهٔ سنجه (S31-31):** درج ردیف failed_jobs با قدمت ۵ روز → all-time=1 اما `getMetricValue('failed_jobs', 60)=0` — پنجره واقعاً فیلتر می‌کند (قبلاً 1 برمی‌گشت) ✓

## ۶) وضعیت نهایی ۹۰ یافته پس از این دور

بخش ۳۰: **۴۱/۴۱** — ۴۰ رفع کامل + T30-23 با طرح مصوب/مستند (باقیماندهٔ آگاهانهٔ §۴-۱).
بخش ۳۱: **۴۹/۴۹** (+S31-50 اطلاعاتی) — ۴۸ رفع کامل + S31-48 جابه‌جایی enum به‌تعویق مستند (خودِ شکستن God-model انجام شد).

**هیچ یافته‌ای از دو گزارش، بدون رفع یا مستندسازی آگاهانه نمانده است.**
