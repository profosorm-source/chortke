# گزارش دور S31RR2 — بازبینی مجددِ بخش ۳۱ پس از S31RR1: ۱۹ یافته، همه رفع‌شده

پروژه: Chortke · تاریخ: ۱ دسامبر ۲۰۲۶ · مبنا: کد پس از S31RR1 (زیپ chortke-S31RR1-fixes)
دامنه (دستور کارفرما): «چون یافته‌های جدید پیدا کردی، دوباره بازبینی کن تا مطمئن بشیم واقعاً هیچ مشکلی یا یافتهٔ جدیدی نداریم».

## ۱) روش این دور

1. سه بازبینی موازی مستقل روی کل سطح بخش ۳۱ (۹ سرویس Sentry، ۱۰ مخزن/trait، کنترلر ادمین، کنترلر وضعیت، مدل‌ها، زمان‌بند، کانفیگ، ۲۱ ویو، اسکریپت‌های cron) + بازبینی رگرسیونیِ خط‌به‌خطِ ۷ فایلِ S31RR1.
2. هر ادعای یافته قبل از پذیرش، با شاهد اجرایی زنده تأیید شد (بنچمارک، بن‌بست عمدی واقعی، اجرای وب از CronController). یک یافتهٔ «متوسط» پس از آزمون زنده **رد شد** (مثبت کاذب — §۴-الف).
3. یک عیب محیطی هم کشف و مستند شد (§۴-ج): دو شکستِ تست فقط با متغیرهای محیطی اجرای phpunit (CHORTKE_TEST_DB_*) تولید می‌شدند، نه با کد.

## ۲) یافته‌ها و رفع‌ها (۱۹ مورد)

| # | یافته → رفع | محل (فایل:خط) |
|---|---|---|
| RR2-A | echo در فرمانِ زمان‌بندی‌شدهٔ audit:spool-replay (هر ۵ دقیقه در Kernel) — همان closure از CronControllerِ وب ادمین اجرا می‌شود (FIX-P3-CMD-164 برای AdPush اصلاح شده بود ولی اینجا مانده بود) ⇒ خروجی JSON خراب + «headers already sent». اکنون out() فقط CLI واقعی؛ وب → error_log. **اثبات زنده:** اجرای وب از /admin/cron/run → JSON سالم، بدنه فقط exit=0، پیام در لاگ سرور. | AuditSpoolReplayCommand.php:65-80, 119, 136, 288 |
| RR2-B | قفل ضد stampede بدون توکنِ مالکیت: بازسازی کندتر از TTL ۱۰s ⇒ finally قفلِ «وارث» را حذف می‌کرد ⇒ بازسازی هم‌پوشان. اکنون lock()/unlock() توکن‌دار هسته (Lua compare-and-del). | StatusController.php:105-121, 144-153 |
| RR2-C | verified_content_count ردیف‌های content_mismatch (دستکاری آشکار) را هم «تأییدشده» می‌شمرد ⇒ شاخص در نقضِ دستکاری خوش‌بین. | AuditTrail.php:242-248 |
| RR2-D | fallbackSnapshot فقط ۲ فیلد از last_good را اعتبارسنجی می‌کرد (نه ۴ فیلد مثل getSnapshot) ⇒ undefined-key در index/api. | StatusController.php:169-179 |
| RR2-E1..E5 | ۵ صفحه‌بندی بدون tie-breaker (issues، failed-jobs، outbox-DLQ، event-failures، error-logs) — هم‌کلاس S31-41/REVIEW-E2: ردیف‌های هم‌ثانیه بین صفحات تکرار/حذف. اکنون `ORDER BY <ts> DESC, id DESC`. | SentryErrorRepository:478 · SentryQueueRepository:169, 95, 139 · SentryLogRepository:50 |
| RR2-F | هیوریستیک قرنطینهٔ «خط سم» شکست‌های گذرا/سراسری DB (1205/1213/اتصال/منابع/اسکیما) را هم قرنطینه می‌کرد ⇒ رکورد حسابرسیِ سالم از زنجیره حذف. اکنون خطاهای درایوریِ گذرا/اسکیما = توقف محافظه‌کارانه (بدون قرنطینه)؛ فقط خطاهای ردیف‌محور مسیر poison می‌روند؛ ناشناخته‌ها = آزمونِ خطِ بعدی (رفتار C1 حفظ). | AuditSpoolReplayCommand.php:48-56, 90-104, 203-214 |
| RR2-G | قرنطینه سطر را به ۴۰۹۶ نویسه می‌برید در حالی که سطر تا ~۶۵KB مجاز است ⇒ «حفظ کامل داده در rejects» نیمه‌کار. اکنون ۱۳۱۰۷۲. | AuditSpoolReplayCommand.php:398 |
| RR2-H | **هستهٔ نگهداشت Sentry فقط در storage/cron/sentry-monitor.php سیم‌کشی بود که نصب دستی crontab می‌خواهد** — بلعِ صف اضطراری، escalation/auto-resolve، پاکسازی+راستی‌آزمایی زنجیره، آمار روزانه، unmute، هشدار سلامت روی استقرار پیش‌فرض (cron.php تنها) **هرگز اجرا نمی‌شد** و sentry_emergency.jsonl دوباره بی‌سقف رشد می‌کرد (هم‌کلاس FIX-S31-23). فرمان جدید sentry:monitor در زمان‌بند اصلی (هر ۵ دقیقه)؛ همان flock و همان کلیدهای گیتِ اسکریپت میراثی ⇒ نصب هم‌زمانِ هر دو، هرگز دوبل‌اجرا نمی‌سازد. **اثبات زنده:** ۱۷ خط اضطراری واقعی ingest شد؛ exit=0؛ اجرای وب موفق. | SentryMonitorCommand.php (جدید) · Kernel.php:269-281 · bootstrap/app.php:356-359 |
| RR2-I | هشدار Health-Score بدون کول‌داون: هر تیک ۵دقیقه‌ای تا وقتی score<60 یک system_alerts + پوش کانال می‌ساخت (throttle ارسال high=300s/critical=60s ≤ فاصلهٔ تیک). اکنون گیت ۳۰دقیقه‌ای مشترک بین فرمان و اسکریپت میراثی. | SentryMonitorCommand.php:241-258 · sentry-monitor.php:472-495 |
| RR2-J | کلید مردهٔ `rollout_percentage` برای بازهٔ cron (کلید rollout است نه interval؛ هیچ تعریفی ندارد) + خطر everyMinutes(0)=هر-تیک اگر روزی مقدار rollout واقعی بگیرد. اکنون کلید صریح + کران min=1. | Kernel.php:286-301 |
| RR2-K | escalateIssue تنها گذارِ بدون گارد در خانوادهٔ مخازن (سوراخ CFG071): هر وضعیتی حتی resolved/muted → escalated. اکنون allowlist {unresolved, escalated} (عین پنجرهٔ مصرف‌کنندهٔ فعلی = صفر تغییر رفتار مسیر زنده). | SentryEscalationRepository.php:41-48, 64-80 |
| RR2-L | ماسک PII الگوی «کلید:«مقدار کوتیشه»» برای pin/otp/cvv/cvc/card_number نداشت (فقط password-family) ⇒ مقدار حساسِ حاوی جداکننده نصفه ماسک می‌شد و دنباله در پیام می‌ماند (مثال: {"pin":"12,34"} → pin=[MASKED],34"}). اکنون هم‌مجموعهٔ الگوی بی‌کوتیش. | MasksPiiData.php:112-125 |
| RR2-M | هدر x-request-id بدون برش به VARCHAR(128) می‌رسید ⇒ 1406 در storeEventRecord ⇒ **کل رخداد خطا بی‌صدا drop**. اکنون mb_strcut(128). | ResolvesRequestId.php:25-32 |
| RR2-N | بازنویسی اسپول fwrite تک‌فراخوانی — نوشتنِ «کوتاه» (بازگشت int<طول) بی‌صدا ردیف‌های حسابرسی را می‌گم کرد. اکنون حلقهٔ write-all + fail-loud. | AuditSpoolReplayCommand.php:267-285 |
| RR2-O | breadcrumbها فقط بعد از موفقیت captureException پاک می‌شدند؛ مسیرهای خروج زودهنگام و captureMessage/Anomaly هرگز ⇒ در workerهای طولانی‌عمر breadcrumb خطای قبل به رخداد بی‌ربط بعدی می‌چسبید. اکنون clear در finally هر سه متد capture. | SentryErrorMonitor.php:141-144, 203-206, 260-263 |
| RR2-P | تقارن قرارداد هشدار: captureException/Anomaly هشدار می‌فرستادند ولی captureMessage هرگز — پیام critical (مثل شکست BackupService) فقط ذخیره می‌شد. اکنون همان گیت سطح (error+) + پاک‌سازی RVA. | SentryErrorMonitor.php:239-248 |
| RR2-Q | ورودی تاریخ ادمین (گزارش انطباق/ممیزی/CSV) بدون اعتبارسنجی به literal تاریخ ناقص می‌رسید ⇒ خطای DB در sql_mode سخت‌گیر. اکنون نرمال‌سازی Y-m-d در مرز کنترلر. **اثبات زنده:** date_from=banana → صفحه سالم؛ تاریخ معتبر → فیلتر ۵۰ ردیف. | SentryAdminController.php:473-493, 333-335, 354-359, 377-379 |
| RR2-R | **سیگنال deadlock عملاً نامرئی بود، دو لایه:** (۱) PRIVILEGE PROCESS سراسری است و GRANT ALL ON db.* آن را نمی‌دهد ⇒ SHOW ENGINE INNODB STATUS برای کاربر اپ همیشه خطا و getDeadlockInfo همیشه [] (fail-open بی‌نشانه). اکنون وضعیت پروب fail-visible در خروجی health. (۲) **انحراف tz (لبهٔ مستند S31-03 — اثبات زنده):** مُهر LATEST DETECTED DEADLOCK با «ساعت سیستم DB» چاپ می‌شود (آزمون: هر دو تراکنشِ deadlock دار tz جلسه +03:30 داشتند، مهر UTC چاپ شد) ولی PHP آن را با tz خودش (Tehran) تفسیر می‌کرد ⇒ skew ۳.۵ ساعته ⇒ fresh_deadlocks همیشه ۰ = رفع REVIEW-N2 عملاً بی‌اثر. اکنون «ساعت سیستم DB» نمونه‌برداری و مقایسهٔ مهر با همان (خطای تفسیر مشترک حذف می‌شود). **اثبات زنده:** بن‌بست واقعی → fresh_deadlocks=1 → database=degraded → readiness=degraded → صفحهٔ عمومی «عملکرد کندتر از حالت عادی». | DatabaseAnalyzerService.php:474-507 (getSystemClockNow) · HealthCheckService.php:253-288 |
| RR2-S | SentryErrorMonitor همیشه با environment هاردکد production ساخته می‌شد (بدون config) ⇒ تفکیک محیط ایسوها در staging بی‌اثر. اکنون SENTRY_ENVIRONMENT با پیش‌فرض production (رفتار استقرارهای موجود دقیقاً حفظ). | config/sentry.php:13-18 · AppServiceProvider.php:629-638 |
| + تشخیص | پیام خطای استثنا در لاگ شبیه‌سازی رخداد ذخیره نمی‌شد («generic failure (see logs)» ولی لاگ علت را نمی‌گفت) — در عیب‌یابی این دور ۲۰ دقیقه هزینه کرد. اکنون error=$e->getMessage() ثبت می‌شود. | SimulateTraceableEventCommand.php:107 |

## ۳) صحت‌سنجی این دور

- **بازرگرسیونی S31RR1:** هر ۱۰ یافتهٔ REVIEW-* دوباره خط‌به‌خط تأیید شد (۱۰/۱۰ VERIFIED-FIXED) — از جمله قرارداد ثانیه‌ای CacheManager، to_address/email، حکم dispatch روی رویداد، و زنجیرهٔ پس از آرشیو.
- **Lint:** ۲۱ فایل بدون خطای سینتکس.
- **تست واحد — سوئیت کامل روی کد رفع‌شده:** **۴۸۸۶ تست، ۲۳۹۷۴ assertion، ۰ خطا، ۰ شکست** (۱ skip مستند — پین R16). دو شکست اولیهٔ اجرا صرفاً محیطی بود (§۴-ج).
- **E2E زنده (مرورگر headless + سرور واقعی):** اجرای وبِ audit_spool_replay و sentry_monitor از /admin/cron/run → JSON سالم + exit=0 · /admin/sentry و /admin/sentry/audit رندر سالم · تاریخ خراب بدون ۵۰۰، تاریخ معتبر فیلتر ۵۰ ردیف · /status عمومی: degraded + «دیتابیس: کند عملکرد» بدون عدد ظرفیتی (S31-09 پابرجا) · لاگ سرور: صفر Fatal/Warning/Notice.
- **اثبات‌های اختصاصی deadlock:** (۱) ساخت بن‌بست واقعی → degraded زنده؛ (۲) سلب PROCESS → پیام شفاف denied؛ (۳) اعطای مجدد → سیگنال برمی‌گردد.
- اسکرین‌شات‌ها: `s31rr2-audit-baddates.png`، `s31rr2-sentry-dashboard.png`، `s31rr2-status-degraded.png`.

## ۴) موارد مستندشده (بدون تغییر کد — آگاهانه)

**الف) مثبت کاذب ردشده با آزمون زنده:** ادعای «فرمت مُهر deadlock در MariaDB با regex نمی‌خواند» — روی MariaDB 11.4.5 استک مرجع، خروجی واقعی `2026-12-01 16:52:18` (فرمت کامل) است و regex مطابقت می‌دهد؛ پذیرفته نشد.

**ب) باقیمانده‌های آگاهانه (وراثت از دورهای قبل + موارد جدید Info):**
1. S31-12 (exporter جدا)، S31-17 (هشدار سینک روی فایل sync)، S31-49 (کش ساعته password_verify) — تصمیم‌های مستند دورهای قبل.
2. RouteAuditCommand exit(1) مستقیم (ابزار dev فقط-CLI؛ در زمان‌بند نیست).
3. «کُندی» ۱۰۰ms کوئری در برابر آستانهٔ ۱۰۰۰ms تراکنش — دو مقیاس عمدی؛ تغییر آستانه رفتار هشدار را جابه‌جا می‌کند (ثبت برای تصمیم محصول).
4. کد سازگار بی‌مصرف (acknowledgeSentryIssue/escalateAlert/avgTableColumn) — interface-pinned.
5. fallbackِ تابع cache() روی Core\Cache (واحد دقیقه در برابر ثانیهٔ CacheManager) — در مسیر عادی بوت‌شده دست‌نیافتنی.
6. cleanup_sentry هفتگی eventهای یتیمِ issueهای حذف‌شده را می‌گذارد — پاکسازی ۹۰روزهٔ event خودش می‌پوشاند (بدون FK).
7. TZ تراکت ترندها: جلسهٔ DB +03:30 و APP_TIMEZONE تهران هم‌راستا طراحی شده‌اند (DATE() ستون با tz جلسه) — سازگار؛ deadlock مهرش را با ساعت سیستم چاپ می‌کند که همین دور با RR2-R حل شد.

**ج) نکتهٔ محیطی کشف‌شده (خارج از کد):** اجرای phpunit بدون `CHORTKE_TEST_DB_USER/PASS` باعث می‌شود فرزند CLI از ترکیب «DB_USER=root از env + DB_PASS از .env» ساخته شود (env() مقدار تهی متغیر محیطی را «غیرحاضر» می‌شمارد و به .env سقوط می‌کند). این رفتار پیش‌فرض برای استقرارهای واقعی (متغیرهای سازگار یا غایب) مشکل نمی‌سازد؛ نکتهٔ اجرای تست در محیط با .env متفاوت مستند شد.

**د) هشدار استقرار:** ریپو GitHub تا FINAL-R + S31RR1 به‌روز **نیست** — S31RR1 و این دور در بسته‌های zip تحویل می‌شوند. ترتیب اعمال: chortke-S31R1 → R2 → R3 → FINAL → **S31RR1 → S31RR2**. برای فعال‌سازی پایش deadlock: `GRANT PROCESS ON *.* TO '<db_user>'@'<host>'` (اختیاری — بدون آن، خروجی health وضعیت denied را شفاف نشان می‌دهد).

## ۵) وضعیت نهایی

- ۱۹ یافتهٔ این دور رفع شد (۶ متوسط + ۱۳ کم) + ۱ مثبت کاذب ردشده با آزمون زنده + ۱ نکتهٔ محیطی مستند.
- ۲۱ فایل: StatusController · SentryAdminController · AuditTrail · AlertDispatcher · ۵ مخزن/۲ trait Sentry · SentryErrorMonitor · HealthCheckService · DatabaseAnalyzerService · Kernel · bootstrap/app.php · config/sentry.php · AppServiceProvider · AuditSpoolReplay · **SentryMonitor (جدید)** · sentry-monitor.php · SimulateTraceableEvent.
- سوئیت کامل سبز؛ سه اثبات زندهٔ E2E (کرون وب، deadlock، تاریخ).

**هیچ یافتهٔ این بازبینی بدون رفع یا مستندسازی آگاهانه نمانده است.**
