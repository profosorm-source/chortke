# گزارش دور T31 — پایش، لاگ، Audit Trail، Sentry داخلی، KPI، سلامت و متریک

پروژه: Chortke · تاریخ: ۳۰ نوامبر ۲۰۲۶ · مبنا: کد پس از T30R4
دامنه (دستور کارفرما): گزارش بخش ۳۱ (۵۰ یافته — ۶ بالا، ۳۴ متوسط، ۹ پایین، ۱ اطلاعاتی) — «یکبار دقیق یافته‌ها را بررسی کن، بعد یکبار دیگر کامل دقیق خط‌به‌خط بدون سطحی‌نگری بررسی مجدد انجام بده تا هیچ یافته یا خطایی جا نماند و همه مشکلات رفع شوند.»

**روش این دور (سه پاس):**
1. **پاس ۱ — راستی‌آزمایی:** هر ۵۰ یافتهٔ گزارش با کد واقعی تطبیق داده شد (۴۷ تأیید کامل، ۲ بخشی، ۱ نیمه‌اصلاح‌شده از دورهای قبل).
2. **پاس ۲ — رفع:** همهٔ یافته‌ها رفع شدند (توصیف پایین). هر تغییر با نشانگر `🛡️ FIX-S31-XX` + کامنت فارسی مستند است.
3. **پاس ۳ — بررسی مجدد خط‌به‌خط:** سه بازبین مستقل کل فایل‌های بخش ۳۱ را خط‌به‌خط دوباره خواندند؛ ۱۷ نقص باقی‌مانده/جديد (از جمله سه رگرسیون در خود رفع‌های پاس ۲) پیدا و همان‌جا رفع شدند. SQL مایگریشن‌ها روی MariaDB 11.4 واقعی (اجرای دومرحله‌ای برای idempotency) و ۲۰ ویوی ادمین با هارنس رندر آزموده شدند.

---

## ۱) یافته‌های شدت بالا (۶)

### S31-01 — ذخیرهٔ آرگومان‌های خام (رمز/توکن) در stack trace
`app/Utils/Sentry/StackTraceAnalyzer.php` + `docker/php/custom.ini`
- آرگومان‌های فریم فقط به «نوع/طول» خلاصه می‌شوند (`summarizeVars` → `string(12)`, `object(Foo)`) — هیچ مقدار خام در sentry_events.stack_trace نمی‌رود؛ `vars_redacted: true` برای پرهیز از آزمون‌های آینده.
- context سورس به ۳ خط محدود و فایل‌های `config/ .env settings secret credential apikey private` کاملاً مستثنا شدند.
- لایهٔ دوم ini: `zend.exception_ignore_args = On` در custom.ini.

### S31-02 — XSS ذخیره‌شده در صندوق ایمیل ادمین + نمایش OTP/لینک ریست
`app/Controllers/Admin/LogController.php` + `views/admin/logs/mailbox.php`
- بدنهٔ ایمیل فقط در `iframe sandbox=""` (بدون script/فرم/ناوبری، origin مات) رندر می‌شود؛ COEP با XHR احراز-هویت‌شده → srcdoc دور زده شد.
- پاک‌کنندهٔ دفاع-در-عمق: `<svg/onload>` (مرز `/`)، `href=javascript:/vbscript/data:`، `iframe/object/embed/base/form/script` کامل، `srcdoc`، هندلرهای on* با مرز کامل.
- خواندن استریمی (fgets + بافر حلقوی فقط ۱۰۰ رکورد / فقط خط هدف در mailboxShow) — کل فایل دیگر در حافظه بار نمی‌شود.
- OTP/توکن در **موضوع** نامه‌ها mask (۴+ رقم → دو رقم آخر)؛ صندوق و بدنه در تولید (`MAIL_DRIVER≠log`) کاملاً غیرفعال با پیام جایگزین (بازبینی پاس ۳ دروازهٔ mailboxShow را هم بست).

### S31-03 — زنجیرهٔ هش audit محتوا را راستی‌آزمایی نمی‌کرد + پس از آرشیو همیشه خطا
`app/Models/AuditTrail.php` + `tests/Unit/FinancialIntegrityTest.php`
- `buildChainPayload()` منبع واحد ساخت payload شد — هش در **ثبت** و **راستی‌آزمایی** از یک قالب محاسبه می‌شود؛ تغییر event/context/user_id بدون دست‌زدن به hash ⇒ `content_mismatch`.
- `request_id` حالا در INSERT ذخیره می‌شود (ستون از مایگریشن 2026_06_14_0017 موجود بود)؛ ردیف‌های legacy (request_id تهی) ⇒ فقط warning `content_unverifiable_legacy`.
- بررسی از **جدیدترین** ردیف‌ها شروع می‌شود (limit=0 = کل زنجیره)؛ شروع از میانهٔ زنجیره (پس از آرشیو، با MIN(id)) «ادامهٔ زنجیره» تلقی می‌شود نه خطای دائمی؛ شاخه‌شدن هم‌زمانی ⇒ خطای `chain_fork`.

### S31-04 — قفل سراسری FOR UPDATE روی آخرین ردیف audit
`app/Models/AuditTrail.php`
- SELECT ... FOR UPDATE حذف شد؛ INSERT تکی اتمیک است و تراکنش تجاری بیرونی (واریز/برداشت) دیگر پشت صف ثبت‌های audit نمی‌ایستد. شاخه‌شدن ممکن (قبلاً هم بود) توسط `chain_fork` **گزارش** می‌شود — صدق‌تر از ادعای صحت کاذب.

### S31-05 — ناسازگاری واحد زمان کوئری (ثانیه ↔ میلی‌ثانیه)
`app/Services/Sentry/SentryExceptionHandler.php::trackQuery`
- تولیدکنندهٔ یگانه (core/Database با microtime) «ثانیه» می‌دهد؛ تبدیل ×۱۰۰۰ در مرز واحد انجام می‌شود؛ مانیتور به قرارداد میلی‌ثانیه‌اش می‌ماند — `is_slow` و `getSlowQueries(100)` حالا واقعاً کار می‌کنند.

### S31-06 — /health/ready برای شاخص‌های تجمعی تاریخی 503 می‌داد
`app/Services/Health/HealthCheckService.php` + `config/health.php`
- readiness فقط وابستگی‌های حیاتی همین نود: DB/Redis/دیسک (+ صف اختیاری، پیش‌فرض خاموش). پراب‌های تجمعی (DLQ/outbox failed/saga/breaker/seed) به `checkDependencies()` (عمق سراسری: /health/distributed) منتقل شدند **با پنجرهٔ ۱ ساعت** (DLQ: failed_at≥۱h، outbox: failed ۱h اخیر، saga: started/running قدیمی‌تر از ۳۰ دقیقه — حالت گذرای عادی دیگر flap نمی‌زند). خطر حذف کل نودها از LB برطرف شد.

## ۲) یافته‌های متوسط (۳۴) — خلاصهٔ رفع‌ها

| # | رفع (فایل اصلی) |
|---|---|
| S31-07 | liveness فقط «پردازش پاسخ‌گو» — حافظهٔ میزبان صرفاً متریک است؛ restart-loop کاذب حذف شد (HealthCheckService) |
| S31-08 | TTL کش /status واقعاً ۳۰ ثانیه شد (setSeconds نه set=۳۰ دقیقه) + قفل ضد stampede با Cache::add (StatusController) |
| S31-09 | /status عمومی فقط وضعیت سطح‌بالا؛ هیچ عدد ظرفیتی (تأخیر DB/صف/DLQ/disk) افشا نمی‌شود؛ seed_credentials هرگز در خروجی عمومی نیست (StatusController) |
| S31-10 | وضعیت کلی /health از worst-of همهٔ checks؛ لاگ critical با throttle کش؛ نام breakerها از منبع واحدِ واقعی (monitoredBreakerServices — بازبینی پاس ۳ نام‌های مردهٔ crypto را حذف و نام‌های واقعی fcm_batch/vandar_iban/google_jwks/recaptcha را افزود) (MetricsController + HealthCheckService) |
| S31-11 | TYPE متریک‌های پنجره‌ای gauge شد (نام صادقانه app_requests_last5m)؛ متریک‌های per-process حذف؛ احراز هویت مانیتورینگ مشترک + پشتیبانی Bearer (پاریته با HealthCheck — بازبینی پاس ۳) (MetricsController) |
| S31-12 | MetricsCollector: تگ پرکاردینالیتی رد می‌شود؛ سقف سری‌ها در Redis واقعی؛ TTL ۳۰→۷ روز؛ هر متریک لاگ info نمی‌نویسد؛ خطاها دیگر بی‌صدا نیستند |
| S31-13 | آرشیو audit با AES-256-CTR (کلید sha256(APP_KEY)، فرمت [16B IV][cipher]) و مجوز 0600 (فایل‌های خام هم از لحظهٔ ساخت 0600 — پاس ۳)؛ نگهداری `max(365, config)` روز (Services/AuditTrail) |
| S31-14 | نام رویدادهای بحرانی واقعی (۱۱ نام زندهٔ کد)؛ actor_email به SELECT اضافه شد؛ unique_categories واقعی؛ **فایل CSV و .sha256 پس از استریم unlink می‌شوند** (SentryModel + AdvancedAuditTrail + SentryAdminController) |
| S31-15 | mute unmute کرون: `JSON_UNQUOTE(JSON_EXTRACT(...))` + CAST DATETIME (sentry-monitor.php) |
| S31-16 | قفل flock ضد هم‌پوشانی؛ گیت اجرای روزانه با کلید کش؛ DELETE بچ‌های ۵۰۰۰تایی با ۲۰۰ms تنفس (sentry-monitor.php) |
| S31-17 | فایل breaker به `storage/app/` با 0600 + مهاجرت یک‌باره از /tmp + تلاش مجدد flock×۳ (کم‌شماری/خطای باز-نادیده رفع شد) (SentryExceptionHandler) |
| S31-18 | برش UTF-8 با mb_strcut در همهٔ نقاط (عنوان/پیام خطا، کوئری‌ها، breadcrumb) — رویدادهای فارسی دیگر گم نمی‌شوند (SentryErrorMonitor + PerformanceMonitor + BreadcrumbCollector — بازبینی پاس ۳ دو نقطهٔ جاافتاده را گرفت) |
| S31-19 | uptime واقعی: نسبت دقایق دارای تراکنش ok در پنجره (≥۹۰٪)؛ بدون داده خنثی (SentryModel::getUptimeStatus) |
| S31-20 | muteIssueFor(ثانیه) با کلمپ ۶۰ث..۳۰روز؛ DashboardService مدت را با regex واحد-دار می‌فهمد (12h=۱۲ ساعت نه ۱۲ روز)؛ اکشن‌های resolve/mute/ack شناسه را از **route param** می‌خوانند؛ exportAudit فیلترها را از POST body (SentryModel + DashboardService + SentryAdminController) |
| S31-21 | acknowledgeAlert روی **system_alerts** (acknowledged_at + is_active=0، rowCount>0)؛ جریان قدیمی issue با نام صادقانه acknowledgeSentryIssue حفظ شد؛ EscalationManager نتیجهٔ واقعی را منتقل می‌کند؛ reopenIssue/toggleAlertRule/forgetFailedJob از affected rows؛ دکمهٔ «تأیید» در صفحهٔ هشدارها + sentryalerts.js (SentryModel + EscalationManager + alerts view) |
| S31-22 | کلیدهای performance هم‌تراز؛ داشبورد Sentry همهٔ داده‌های overview را رندر می‌کند (ایسوهای داغ/رویدادها/outbox/کرون)؛ analytics جدول‌های خوانا به‌جای JSON خام؛ صفحه‌بندی برای issues/failed-jobs/outbox-dlq؛ issue-details فریم‌های stack trace + breadcrumbs را نشان می‌دهد؛ JS مرده حذف شد |
| S31-23 | شنونده‌های audit در شکست DB رکورد را به `storage/logs/audit_spool.jsonl` می‌ریزند (گارد ۲۰MB؛ reason فقط کلاس استثنا) — fail-open ⇒ spool پایدار (Listeners) |
| S31-24 | retryFailedJob سه‌فازی Queue (claim 'requeueing'+lease→commit؛ push بیرون tx؛ حذف پس از تأیید؛ برگشت claim در شکست push)؛ forget با گارد processing/requeueing (SentryModel) |
| S31-25 | یکتایی (fingerprint, environment) + `INSERT ... ON DUPLICATE KEY UPDATE` در createIssue (شمارش واقعی، بدون گم‌شدن رخداد هم‌زمان/میان‌محیطی) + گارد lastInsertId صفر (مایگریشن 0001 + SentryModel) |
| S31-26 | severity='warning' به ENUM system_alerts اضافه شد (مایگریشن 0001) |
| S31-27 | «هفتهٔ قبل» با offset=1 (نه ۷=هفت هفته قبل!)؛ zero-fill سری روزانهٔ خطاها؛ اسپایک فقط با همسایهٔ مثبت و حداقل ۳؛ آستانهٔ جهت شیب نسبی (TrendAnalyzer) |
| S31-28 | الگوی کلید PII با مرز کلمه (shipping/mapping دیگر ماسک نمی‌شوند)؛ الگوی JSON-quoted؛ ارقام فقط کارت(۱۶+) و موبایل ایران — زمان‌ها/مبالغ می‌مانند (SentryModel::maskPii*) |
| S31-29 | سقف کوئری‌های ذخیره‌شده ۵۰×۲۰۰ کاراکتر (config)؛ شمارش واقعی کوئری/N+1 حفظ می‌شود؛ نرمال‌سازی نام تراکنش (uuid/hex/عدد/slug)؛ 404 ذخیره نمی‌شود؛ نشت حافظه فقط با >۳۰s + ≥۳ نمونهٔ صعودی؛ sampling rate (SentryPerformanceMonitor) |
| S31-30 | رمزنگاری AES-256-CTR کانفیگ کانال‌ها (encrypt/decryptChannelConfig — نوشتن در LogService::saveNotificationChannel، خواندن مداراگر، نمایش بدون راز)؛ وب‌هوک فقط https؛ موضوع ایمیل RFC2047؛ dispatch نتیجهٔ واقعی (در سیم‌کشی واقعی event-bus از طریق AlertRequestedEvent حمل می‌شود — بازبینی پاس ۳) (AlertDispatcher + LogService + LogController) |
| S31-31 | KNOWN_METRICS هم‌تراز ۱:۱ با match-arms مدل؛ متریک ناشناخته ⇒ قانون هرگز ارزیابی نمی‌شود + warning (AlertRulesEngine) |
| S31-32 | performance_logs: value DECIMAL(14,4) + is_slow + duration_ms + دو ایندکس (مایگریشن 0001)؛ LogPerformanceJob ستون‌ها را واقعاً می‌نویسد (بازبینی پاس ۳ — HIGH)؛ fallback شمارش کند بدون ستون CAST(value) می‌گیرد (SystemTelemetryModel) |
| S31-33 | سلامت سیستم از تله‌متری واقعی (performance_transactions + sentry_events) با پنجرهٔ زمانی؛ cpu نامشخص (null)؛ uptime=نمایندهٔ دسترس‌پذیری پنجره نه SLA؛ period واقعاً اعمال می‌شود (AnalyticsService + AdminAnalyticsController + view) |
| S31-34 | index() فیلتر type واقعی؛ dashboard() پنجرهٔ واقعی + مقایسه با دورهٔ قبل (نه صفر ثابت/پیش‌بینی خالی)؛ errorDetails دادهٔ واقعی sentry + خطاهای مشابه با fingerprint؛ apiStats از sentry_events؛ saveChannel پیاده‌سازی کامل (CSRF اول، allow-list، رمزنگاری کانفیگ، audit بدون راز)؛ testChannel اعتبارسنجی محلی بدون شبکه؛ cleanup با CSRF+POST+audit قبل از حذف+آرشیو gz امنیتی قبل از حذف سخت؛ صفحهٔ تنظیمات فرم واقعی (LogController + LogService + views) |
| S31-35 | userHistory شناسه را از route می‌خواند («کاربر #0» رفع شد)؛ export به‌طور پیش‌فرض maskPii — خام فقط با مجوز audit.export.raw + raw=1؛ IP هم mask می‌شود (AuditTrailController + ExportService) |
| S31-36 | همهٔ شاخص‌های ساختگی KPI: میانگین پاسخ null وقتی داده نیست (۲.۵ ساختگی حذف)؛ اولین پاسخ ادمین واقعی از ticket_messages؛ in_progress واقعی؛ churn پنجره‌ای (۶۰→۳۰ روز) با banned؛ «نرخ اجرا» به‌جای تبدیل؛ لاتری بدون JOIN متورم + رأی امروز واقعی؛ سرمایه‌گذاری per-currency؛ کمیسیون ارجاع فقط paid؛ catch نهایی fraud لاگ می‌شود (KpiStatistics + views) |
| S31-37 | exportSummary با authorizeById(kpi.export) + RateLimiter ۵/ساعت + audit «قبل» از stream؛ chartData کلمپ ۱..۹۰ روز؛ getTopUsers کش ۱۰ دقیقه (KpiController) |
| S31-38 | بلع فایل لاگ اضطراری به کرون منتقل شد (rename اتمیک → .processing → persist → حذف فقط پس از موفقیت؛ پارک .failed پس از ۳ شکست)؛ DashboardService::syncEmergencyLogs فقط no-op مستند (sentry-monitor.php + DashboardService) |
| S31-39 | رویدادهای dropشدهٔ rate-limit شمارش و گزارش می‌شوند؛ release از **commit hash** (نه نام branch)؛ sanitizeTextualSecrets الگوی JSON-quoted گرفت؛ رویدادِ sanitize-شده به alerting می‌رود (نه raw) (SentryErrorMonitor — بازبینی پاس ۳) |
| S31-40 | پاکسازی Logger: توکن‌سازی کلید (camelCase/kebab/زیررشته‌ای مهارشده — company/keyword دیگر قربانی نمی‌شوند؛ refreshToken/x-api-key/passwd می‌شوند)؛ ماسک Bearer/JSON/key=value/key: در خود پیام/trace/exception؛ FallbackLogger از همان redactor (core/Logger + FallbackLogger) |

## ۳) یافته‌های پایین (۹) و اطلاعاتی

| # | رفع |
|---|---|
| S31-41 | بازهٔ نیمه‌باز sargable (نه DATE(created_at))؛ ORDER BY با id tie-breaker؛ سقف limit/offset؛ فیلتر event در findAllPaginated (AuditTrail) |
| S31-42 | sanitizeContext شنونده از Logger::redact منبع واحد (حذف false-positiveهای company/keyword)؛ request_id (ستون و x-request-id و _request_id) mask ۸ نویسه + ***؛ AuditRegistryEvent صادقانه فقط-لاگ مستند شد |
| S31-43 | events_24h واقعی (زیرکوئری)؛ hotspot از sentry_issues.culprit با JOIN (ستون روی sentry_events اصلاً وجود نداشت!)؛ کندترین‌ها با پنجرهٔ ۲۴h؛ سری زمانی با intervalMinutes واقعی (FROM_UNIXTIME bucket)؛ escapeLike برای LIKEهای audit؛ حذف DEFAULT های 50/2 ساختگی performance_transactions (SentryModel + مایگریشن) |
| S31-44 | کلمپ page≥۱ و days ۱..۹۰ و whitelist metric/period در همهٔ ورودی‌های SentryAdmin/Log/KPI |
| S31-45 | ترتیب تشخیص OS/مرورگر درست (Android قبل Linux؛ iOS قبل macOS؛ Edg/OPR/SamsungBrowser)؛ شاخهٔ Tablet قابل‌دسترس؛ viewport_width صادقانه (ContextEnricher) |
| S31-46 | کد خروج فرمان: error→1، degraded→2؛ پارسر .env دستی (نقل‌قول/${VAR}/کامنت)؛ کاربر DB پیش‌فرض chortke نه root (DistributedHealthCommand) |
| S31-47 | کلیدهای status.php هم‌تراز کنترلر؛ polling واقعی ۳۰ ثانیه + حالت unknown خنثی؛ شمارش جعلی 503 حذف (دکمهٔ تلاش مجدد دستی)؛ HTML ویجت متوازن (17/17) و برچسب‌های صادقانهٔ ۲۴ ساعت (views + JS) |
| S31-48 | MetricType مستند شد (enum امتیاز کاربر، نه متریک مانیتورینگ) — انتقال به ماژول امتیازدهی به‌عنوان پیگیری ثبت شد |
| S31-49 | password_verify روی حساب‌های seed با کش ۱ ساعته — هزینهٔ CPU از مسیر probe حذف شد (HealthCheckService) |
| S31-50 | اطلاعاتی — بدون اقدام (نکات مثبت حفظ شدند) |

## ۴) یافته‌های پاس ۳ (بررسی مجدد خط‌به‌خط) — ۱۷ مورد

| # | شدت | شرح |
|---|---|---|
| RV-1 | بالا | `ESCAPE \\` در SQL جستجوی audit سینتکس نامعتبر بود (خطای 1064 روی هر جستجو/CSV با فیلتر event/context_search) — اصلاح و روی MariaDB تست شد |
| RV-2 | بالا | getIssueTitle هنوز substr خام روی پیام فارسی داشت ⇒ INSERT کل رویداد می‌مُرد (خطای 1366) — mb_strcut؛ + دو دوقلوی sanitizeQuery/addQuery |
| RV-3 | بالا | نتیجهٔ dispatch فقط روی instance محلی بود؛ در سیم‌کشی واقعی (instanceهای جدا) همیشه true ⇒ قوانین با throttle هم «ارسال‌شده» مارک می‌شدند — نتیجه از طریق AlertRequestedEvent حمل می‌شود |
| RV-4 | بالا | LogPerformanceJob ستون is_slow جدید را نمی‌نوشت (فقط JSON) ⇒ قانون slow_requests همیشه ۰ — INSERT اصلاح شد |
| RV-5 | متوسط | پیام خامِ sanitize-نشده به system_alerts و کانال‌های اعلان می‌رفت — کپی sanitize-شده به alerting |
| RV-6 | متوسط | ستون `system_alerts.sent_at` هیچ‌وقت در مایگریشن‌ها ساخته نشده بود ولی markAlertAsSent می‌نوشت ⇒ هر ارسال موفق «شکست» — مایگریشن 0002 (+ ایندکس) |
| RV-7 | متوسط | دروازهٔ driver در mailboxShow نبود (بک‌door تولید) — بسته شد |
| RV-8 | متوسط | stats.php audit کلیدهای event_types/by_type را می‌خواند که سرویس نمی‌داد — از $eventTypes واقعی |
| RV-9 | متوسط | ۵ ویو صفحه‌بندی کنترلر را نادیده می‌گرفتند (صفحهٔ ۲ غیرقابل‌دسترس) — partial مشترک pagination |
| RV-10 | متوسط | CSV خروجی audit سنتـری + checksum برای همیشه روی دیسک می‌ماند — unlink پس از استریم |
| RV-11 | متوسط | ۴ نام breaker مرده (crypto_*) — منبع نام واقعی/زنده |
| RV-12 | متوسط | Bearer در /metrics پشتیبانی نمی‌شد (پاریته با health) — هر دو گیت هم‌ویژگی |
| RV-13 | متوسط | خطای کلید نمایش failed_or_dlq در فرمان سلامت (نام کلید عوض شده بود) — کلیدهای واقعی |
| RV-14 | متوسط | بلع فایل اضطراری: شکست خواندن ⇒ unlink بی‌صدا (از دست رفتن داده) — مسیر attempts/.failed |
| RV-15 | متوسط | `?token=…` اولین پارامتر query از ماسک Logger پاس می‌شد — کلاس پیشوند کامل شد |
| RV-16 | پایین | fallback شمارش کندِ بدون ستون همهٔ ردیف‌ها را «کند» می‌شمرد — CAST(value) |
| RV-17 | پایین | views/admin/logs/show.php یتیم (کنترلرش سال‌ها حذف شده) — فایل حذف شد؛ + toggleRule بدون CSRF صریح؛ + exportAudit سنتـری بدون audit خودش |

**تک‌نکتهٔ شایان گزارش (رفع نشده — پیگیری):** AES-256-CTR بدون MAC (malleability نظری)؛ HMAC/GCM هنگام چرخش کلید APP_KEY قابل افزودن است.

## ۵) مایگریشن‌ها (۲ فایل جدید — هر دو روی MariaDB 11.4 تست شدند؛ اجرای دوم بی‌خطا)

1. `database/migrations/2026_11_30_0001_t31_sentry_alerts_schema.sql` — S31-25/26/32/43 (+ ایندکس‌های created_at پنجره‌ای)
2. `database/migrations/2026_11_30_0002_t31rv_a_system_alerts_sent_at.sql` — ستون gمزشدهٔ sent_at (RV-6) + ایندکس is_active,is_sent

⚠️ **ترتیب استقرار:** ابتدا مایگریشن‌ها، سپس کد (LogPerformanceJob به is_slow ارجاع می‌دهد). اگر ردیف‌های تکراری (fingerprint,environment) از قبل موجود باشد ADD UNIQUE متوقف می‌شود — ادغام دستی لازم است (عمدی؛ هدر مایگریشن).

## ۶) صحت‌سنجی

- **Lint:** همهٔ ۶۸+ فایل PHP تغییر یافته با PHP 8.4 — بدون خطای سینتکس.
- **SQL:** اجرای هر دو مایگریشن دوبار روی MariaDB 11.4 واقعی (idempotent)؛ INSERT severity='warning'؛ UPDATE ستون sent_at؛ یکتایی fingerprint+environment (درج دو محیط موفق، ON DUPLICATE روی ردیف درست count را بالا برد)؛ حذف DEFAULT 50/2.
- **رندر:** ۲۰ ویوی ادمین/عمومی تغییر یافته با هارنس PHP واقعی رندر شدند (بدون fatal؛ div متوازن).
- **قراردادها:** muteIssueFor / acknowledgeAlert(system_alerts) / encrypt→decrypt کانال / KNOWN_METRICS ↔ match-arms / تراکنش سه‌فازی صف — همهٔ فراخوان‌ها cross-check شدند.
- **تست:** `tests/Unit/FinancialIntegrityTest.php` (زنجیرهٔ هش: پیوند درست، شاخه=fork، legacy=warning) به‌روز شد.

## ۷) فهرست فایل‌ها (۶۸ فایل + ۲ مایگریشن + ۱ JS جدید)

**هستهٔ Sentry:** StackTraceAnalyzer، BreadcrumbCollector، ContextEnricher، SentryExceptionHandler، SentryErrorMonitor، SentryPerformanceMonitor، AlertDispatcher، AlertRulesEngine، EscalationManager، TrendAnalyzer، DashboardService، AdvancedAuditTrail، SentryModel، AlertRequestedEvent
**کنترلرها:** LogController، SentryAdminController، KpiController، AuditTrailController، AdminAnalyticsController، StatusController، MetricsController، DistributedHealthCommand
**سرویس‌ها/مدل‌ها/زیرساخت:** AnalyticsService، LogService، AuditTrail(service)، AuditTrail(model)، KpiStatistics، SystemTelemetryModel، MetricsCollector، HealthCheckService، ExportService، core/Logger، FallbackLogger، LogPerformanceJob، Listeners×۳، storage/cron/sentry-monitor.php، docker/php/custom.ini
**ویوها/JS:** views/admin/sentry×۱۲، views/admin/logs×۸، views/admin/kpi×۴، views/admin/analytics/system-health، views/admin/audit-trail/stats، views/pages/status، views/partials/sentry-widget، js: sentryalerts(جدید)/sentrydashboard/footer-status/errors503
**مایگریشن‌ها:** 2026_11_30_0001، 2026_11_30_0002
**تست:** tests/Unit/FinancialIntegrityTest.php

**حذف دستی هنگام استقرار:** `views/admin/logs/show.php` (فایل یتیم — کنترلرش حذف شده بود؛ صفر ارجاع).

## ۸) باقیماندهٔ پیشنهادی (برای بخش ۳۲+)

1. بازپخش کرانِ `audit_spool.jsonl` (کرون) — TODO ارجاع FIX-S31-23.
2. HMAC/GCM برای کانفیگ کانال‌ها هنگام چرخش APP_KEY.
3. شمارش failed_login بر کد رویداد ثابت (نه LIKE پیام فارسی).
4. DI لاگر برای catchهای SecurityLog/SystemLog/PerformanceLog (الان ساکت).
5. پویا-اسکن breakerهای پیشوند-دار (crypto_api_{host} و sms_{provider}).
6. شکستن SentryModel ۲۱۰۰خطی به مخزن‌های کوچک (نقشهٔ موجود docs/srp-sentry-model-roadmap.md).
