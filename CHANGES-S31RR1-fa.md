# گزارش دور S31RR1 — بازبینی مجدد بخش ۳۱: ۱۰ یافتهٔ review، همه رفع‌شده

پروژه: Chortke · تاریخ: ۱ دسامبر ۲۰۲۶ · مبنا: کد پس از FINAL-R (زیپ chortke-FINAL-verification-fixes)
دامنه (دستور کارفرما): «بازبینی مجدد بخش ۳۱» — راستی‌آزماییِ رفتاریِ رفع‌های S31 روی استک زنده، نه خواندن کامنت‌ها.

## ۱) روش این دور

1. استک زنده (MariaDB + Redis + PHP 8.4.23، سرور `127.0.0.1:8090`) — هر رفعِ ادعاییِ بخش ۳۱ با شاهدِ اجرایی (کش واقعی Redis، تایمینگ E2E، شبیه‌سازی زنجیرهٔ audit) دوباره آزموده شد.
2. یافته‌ها با برچسب `FIX-S31-REVIEW-*` ثبت و در همین دور رفع شدند (۷ فایل + این کارلاگ).
3. سه الگوی تکرارشونده دیدیم و در جدول §۲ نشانه‌گذاری شد: **(الف)** «رفعی که در مسیر اجرا هرگز اجرا نمی‌شود» (N1/N4/email)، **(ب)** «قراردادِ docblock که رفتار نقش می‌کند» (B6/N3-chain)، **(ج)** «چرخهٔ بی‌پایانِ حالت بد» (N2/N3/C1).

## ۲) یافته‌ها و رفع‌ها (۱۰ مورد)

| # | یافته → رفع | محل (فایل:خط) |
|---|---|---|
| REVIEW-N1 | `cache()->setSeconds()` روی CacheManager وجود ندارد → `\Error` بی‌صدا بلعیده می‌شد ⇒ اسنپ‌شات /status **هرگز کش نمی‌شد** و هر درخواست عمومی پروبِ کامل می‌زد (S31-08/09 را عملاً بی‌اثر). اکنون `cache()->set(..., 30)` — CacheManager::set واحد TTL را ثانیه می‌گیرد. E2E: درخواست اول ۱۰۳۰ms، دومین ۶۲ms. | StatusController.php:120-128 |
| REVIEW-B6 | در رقابتِ قفل بازسازی، صفحهٔ عمومی «unknown/۰ از ۰» می‌داد در حالی که docblock «نسخهٔ کمی‌کهنه» را قول می‌داد. کلید `public_status_snapshot:last_good` (TTL ۳۰۰s) افزوده شد؛ `fallbackSnapshot()` همان را سرو می‌کند. | StatusController.php:129-133, 152-168 |
| REVIEW-B3 | وجودِ رمز پیش‌فرضِ حساب‌های seed، وضعیتِ عمومی را degraded می‌کرد = **نشت غیرمستقیمِ وضعیت داخلی** (پیامد S31-09). seed_credentials از تجمیعِ عمومی حذف شد (`unset`)؛ همچنان در خروجی ادمینی /health/distributed. | StatusController.php:206-213 |
| REVIEW-N2 | رکورد «LATEST DETECTED DEADLOCK» تا deadlock/ری‌استارت بعدی در INNODB STATUS می‌ماند ⇒ یک deadlockِ کهنه readiness را **برای همیشه** degraded (۵۰۳ سراسری — کلاس S31-06). پنجرهٔ تازگی ۹۰۰ ثانیه (const) + شمارندهٔ `fresh_deadlocks`؛ کهنه فقط اطلاعاتی. | HealthCheckService.php:21, 254-276 |
| REVIEW-N4 | سیگنال کوئریِ کند شاخهٔ مرده بود: `getSlowQueries(5)` حداکثر ۵ ردیف می‌دهد و آستانهٔ `>20` ناممکن. اکنون ۲۱ ردیف درخواست می‌شود. | HealthCheckService.php:240-248 |
| REVIEW-N2-email | ذخیره‌کنندهٔ کانال ادمین `to_address` می‌نویسد ولی `sendEmail()` فقط `email` می‌خواند ⇒ هشدار ایمیلیِ کانال‌های ساخته‌شده از پنل **هرگز ارسال نمی‌شد** (بی‌صدا failed). قرارداد: `to_address` اصلی، `email` فقط legacy. | AlertDispatcher.php:528-539 |
| REVIEW-N3 | ردیفِ alert «پایدار در DB ولی تحویل‌نشده» (no_channels/send_failed) باعث می‌شد قاعده مارک نشود ⇒ هر تیکِ کرونِ ۱دقیقه‌ای ردیف جدید system_alerts (throttle ارسالِ critical فقط 60s — کمتر از کرون). اکنون حکمِ `getLastDispatchResult()` خوانده می‌شود؛ ردیفِ ذخیره‌شده با alert_id ⇒ قاعده مارک؛ تحویلِ بعدی مسئولیت dispatcher/صف ارسال. | AlertDispatcher.php:156-173 · AlertRulesEngine.php:208-224 |
| REVIEW-N3-chain | اسکنِ کاملِ زنجیره پس از اولین آرشیو، prev_hashِ غیرصفرِ ردیف اول (اشاره به پیشینِ آرشیوشده) را mismatch می‌گرفت ⇒ **آژیر کاذبِ دائمی**. حالا این حالت `chain_started_after_archive` (هشدار اطلاعاتی) است؛ بازمحاسبهٔ محتوا و chain_fork برای کل جدول فعال. | Models/AuditTrail.php:142-164 |
| REVIEW-E2 | صفحه‌بندی `LogService::query()` بدون tie-breaker روی id بود (هم‌کلاس S31-41) — ردیف‌های created_at یکسان بین صفحات می‌پریدند/تکرار می‌شدند. `ORDER BY created_at DESC, id DESC` با گاردِ `columnExists('id')`. | LogService.php:310-315 |
| REVIEW-C1 | بازپخشِ اسپولِ audit با «خطِ سم» head-of-line blocking داشت (کل بازپخش برای همیشه می‌ایستاد). خطوطِ درج‌نشدنی در `audit_spool_rejects.jsonl` قرنطینه می‌شوند (داده محفوظ)؛ قطعِ DB-wide همچنان توقفِ محافظه‌کارانه با `isDbAlive()`. | AuditSpoolReplayCommand.php:43, 110-186, 335+ |

## ۳) صحت‌سنجی این دور

- **Lint:** هر ۷ فایل تغییرکرده با `php -l` — بدون خطای سینتکس.
- **تست واحد — سوئیت کامل:** **۴۸۸۶ تست، ۲۳۹۷۲ assertion، ۰ خطا، ۰ شکست** (۱ skip مستند — همان پین aspirational R16).
- **کش Redis (شاهد زندهٔ N1/B6):** کلیدهای `chortke:public_status_snapshot` (TTL↘ از ۳۰s) و `chortke:public_status_snapshot:last_good` (TTL↘ از ۳۰۰s) — پیشوند `chortke:` از config/redis.php است؛ الگوی بدون پیشوند طبیعتاً خالی برمی‌گردد. تایمینگ E2E /status: اول ۱۰۳۰ms → دوم ۶۲ms (کش واقعاً hit می‌شود).
- **E2E HTTP:** /status=200 · /status/api=200 (JSON: overall=ok، ۷ از ۸ جزء، بدون عدد ظرفیتی) · /health=200 · /=200 · لاگ سرور بدون Fatal/Warning/Notice.
- **شبیه‌سازی زنجیره (N3-chain):** پس از آرشیو → success=true + هشدار chain_started_after_archive؛ جنسیسِ تمیز → بدون هشدار؛ دستکاریِ وسط زنجیره → mismatch همچنان آشکار (رگرسیون نداریم).

## ۴) باقیمانده‌های مستند (بدون تغییر کد — آگاهانه/انتقالی)

1. **S31-12**: متریک‌ها exporterِ جدا ندارند (Pull از Redis/لاگ) — تصمیم طراحی؛ نصب exporter به اپراتور است.
2. **S31-17**: نوشتنِ هشدارِ سینکِ breaker در SentryExceptionHandler روی فایل sync (flock) می‌ماند — تلاش ×۳ و مسیر fail-soft گارد شده؛ حذف sync کامل، هزینه/ریسک بیشتری از نفعش دارد.
3. **S31-49**: `password_verify` روی حساب‌های seed به‌معنای تحت‌اللفظیِ «کرونِ روزانه» نیست — هزینهٔ CPU با کشِ ۱ ساعته حل شده؛ تغییر چرخهٔ عمر کش عمداً نگه داشته شد.
4. **S31-03 (لبهٔ tz):** تفسیر `detected_at`/timestamp های INNODB به TZ سرور وابسته است — در استقرارِ تک-Zone درست، در چند-Zone نیازمند قفلِ صریحِ timezone است.
5. **KPI منبعِ مرده:** یک سنجهٔ KPI از activity_logs می‌خواند در حالی که آن منبع عملاً نوشته نمی‌شود (عدد صرفاً نمایشی/صفر).
6. **جمعِ ارز-تختِ referral:** `SUM(commission_amount)` روی ارزهای ناهم‌نام در آمار referral تجمیع می‌شود (عدد نمایشی؛ تفکیک کامل در CYB-TOMAN ثبت است).
7. **ماسکِ نامتقارنِ Logger facade:** ماسک‌کردن «پیام» در Logger facade با مسیر trace/exception هم‌قد نمی‌شود (همهٔ مسیرهای اصلی از pre-redact می‌گذرند — دفاع-در-عمق).

## ۵) وضعیت نهایی

- ۱۰/۱۰ یافتهٔ این دورِ بازبینی رفع شد (۴ باگِ «هرگز اجرا نمی‌شود»، ۳ نقضِ قرارداد رفتاری، ۲ حلقهٔ بی‌پایان، ۱ صفحه‌بندی).
- ۷ فایل: StatusController · HealthCheckService · AlertDispatcher · AlertRulesEngine · Models/AuditTrail · LogService · AuditSpoolReplayCommand (+ این کارلاگ).
- بستهٔ تحویل: `chortke-S31RR1-fixes.zip` (کارت §۴-د FINAL: «اگر ریپو به‌روز نشده، زیپ‌ها را به‌ترتیب اعمال کنید» — این زیپ بعد از chortke-FINAL-verification-fixes.zip).

**هیچ یافتهٔ این بازبینی بدون رفع یا مستندسازی آگاهانه نمانده است.**
