# گزارش دور S31R3 — رفع F1 و N1 (تصمیم کارفرما) + دو بدهی کوچک مستند + تست مرورگر واقعی چندوجهی

پروژه: Chortke · تاریخ: ۱ دسامبر ۲۰۲۶ · مبنا: کد پس از S31R2 (زیپ chortke-S31R2-fixes)
دامنه (دستور کارفرما): «رفع باقیمانده‌های کوچیک و دو موردی که نیاز بود به تصمیم، طبق پیشنهاد خودت شروع کن به رفع و در آخر حتماً تست‌های لازم با مرورگر واقعی را برای همهٔ بخش‌های ۳۱ با سناریوهای چندوجهی بصورت کامل انجام بده.»

استک تست: MariaDB 11.4.5 + Redis + PHP 8.4.23 (سرور توسعهٔ داخلی `php -S 127.0.0.1:8090 dev-router.php`) + مرورگر headless واقعی (agent-browser/Chromium).

---

## ۱) F1 (بالا) — کلید `file` در فریم‌های StackTraceAnalyzer

**پیاده‌سازی:** `app/Utils/Sentry/StackTraceAnalyzer.php` — `'file' => $relativePath` در هر فریم (کنار abs_path/filename موجود). سه مصرف‌کننده (`generateFingerprint` / `handleAlerting`-metadata / `getCulprit`) و ویوی issue-details (زنجیرهٔ `filename ?? file ?? abs_path`) بدون تغییر مقدار واقعی می‌گیرند.

**اثبات E2E (تست مرورگر):**
- سه استثنای واقعی (A، B، تکرار A — پیام یکسان، فایل/خط متفاوت) از مسیر `SentryExceptionHandler::captureException`:
  - ایسو ۳۹ (`f1_scene_a.php in {main}`, count=2 — A+تکرار dedup شدند) و ایسو ۴۰ (`f1_scene_b.php in {main}`, count=1) — **دو fingerprint متفاوت با عنوان یکسان** = گروه‌بندی فایل-محور ✓؛ قبل از رفع هر سه در یک ایسو (خطوط یکسان بودند!) با culprit=NULL جمع می‌شدند.
  - صفحهٔ error-details: «مکان خطا — فایل: f1_scene_a.php in {main}» پر است؛ متادیتای alert ارسالی در لاگ: `"file":"/home/z/tmp-s31r3/seed.php","line":34` (رویداد زندهٔ خطای واقعی همان جلسه) ✓
- **بازگشایی ایسوی حل‌شده:** ایسو ۴۰ از UI resolve شد → استثنای مجدد ⇒ status از resolved به unresolved برگشت با count=2 ✓ (کوری اپراتور بسته ماند).

**اثر جانبی آگاهانه:** اثر انگشتِ ایسوهای قدیمی با جدید یکی نمی‌شود ⇒ اولین رخدادِ مجددِ هر ایسوی قدیمی، ایسوی تازه می‌سازد (در ازای درست‌شدن throttle/dedup — تشریح‌شده در پیشنهاد و پذیرفته‌شده توسط کارفرما؛ برای استقرار تازه بی‌هزینه).

## ۲) N1 (متوسط) — رمزگشایی کانفیگ کانال در testChannel

**پیاده‌سازی:** `app/Controllers/Admin/LogController.php::testChannel` — ابتدا `AlertDispatcher::decryptChannelConfig` (v2 سخت‌گیر + legacy تحمل‌پذیر)، سپس اعتبارسنجی محلی.

**اثبات E2E (تست مرورگر، ۴ مسیر):**
1. کانال تلگرام با توکن بلندِ ساختگی + chat_id عددی از فرم UI ذخیره شد (config = `v2:…` در DB) → دکمهٔ «تست» → `200 {success:true, checked_locally:true}` ✓ (قبل از رفع: همیشه «Bot Token خیلی کوتاه است»)
2. کانفیگ خالی → پیام صادقانهٔ «کانفیگ کانال خالی است — دوباره ذخیره کنید» (۴۲۲)
3. یک بیتِ ciphertext تامپر شد → «قابل رمزگشایی نیست (MAC نامعتبر یا چرخش APP_KEY بدون APP_KEY_PREVIOUS)» + لاگ بلند INTEGRITY FAILURE در سرور (۴۲۲)
4. بازیابی → ۲۰۰ مجدد ✓
- (کانال با توکن کوتاه پیش از ذخیره در لایهٔ کنترلر رد می‌شود — دفاع لایه‌ای سالم.)

## ۳) DI لاگر برای catchهای ساکت (بدهی CHANGES-S31 §8.4)

`SecurityLog` / `SystemLog` / `PerformanceLog` — لاگر ارجاع‌شده در catchها هرگز تزریق نمی‌شد (null دائمی ⇒ بی‌ردپا). حل تنبل `auditLogger()` (فقط هنگام اجرای catch؛ helper fail-safe به FallbackLogger) + `setLogger()` صریح. سازنده/امضاها دست‌نخورده ⇒ فراخوان‌ها و تست‌ها بی‌تغییر.

## ۴) اسکن پویای breakerهای پیشوند-دار (بدهی CHANGES-S31 §8.5)

- `core/CircuitBreaker.php`: رجیستری رانتی — هر نامی که **حداقل یک‌بار شکست ثبت کند** در `circuit_breaker:registry` (JSON در Cache، TTL ۳۰ روز، سقف ۲۰۰ FIFO، به‌روزرسانی زیر withLock) می‌نشیند؛ ثبت در مسیر شکست ⇒ hot-pathِ reset() بی‌هزینه.
- قرارداد «دیده‌نشدن»: شکست رجیستری با error_log خام بلعیده می‌شود — لاگر تزریقی تماس اضافه نمی‌گیرد ⇒ پین‌های S7/C60 دست‌نخورده (سوئیت کامل سبز).
- `HealthCheckService::monitoredBreakerServices()`: فهرست ایستا + نام‌های sanitize-شدهٔ رجیستری (regex `[A-Za-z0-9_.:-]{1,100}`، بدون تکرار)؛ خواندن fail-safe. هر دو مصرف‌کننده (پروب سلامت + MetricsController::health) خودکار پویا شدند.

**اثبات E2E:** سه نام پویا (crypto_api_blockstream.info / sms_kavenegar / log_notif_webhook_example.com) در رجیستری کش → `/admin/health` هر سه را در states نشان داد (۱۸ نام = ۱۵ ثابت + ۳ پویا) ✓

## ۵) یافته‌های تازهٔ تست مرورگر واقعی — ۵ مورد، همه همان‌جا رفع شد

تست چندوجهی دقیقاً همان چیزی را پیدا کرد که تست‌های واحد/CLI نمی‌بینند:

| # | یافته | رفع |
|---|---|---|
| B-1 | **ذخیرهٔ کانال اعلان عملاً ناممکن بود:** قید قدیمی `CHECK(json_valid(config))` روی notification_channels با قرارداد رمزنگاری S31-30/T32-2 تعارض — هر INSERT کانال رمزشده با خطای 4025 «CONSTRAINT config failed» شکست می‌خورد (پیام ادمین: «ذخیره کانال در پایگاه‌داده ناموفق بود»). در DBهای بدون این قید قدیمی دیده نمی‌شد. | مایگریشن جدید `2026_12_01_0001_t31r3_notification_channels_config_drop_json_check.sql` — حذف قید با MODIFY (MariaDB قید inline ستونی را با DROP CONSTRAINT حذف نمی‌کند — خطای 1091 با وجود وجود قید!)؛ alert_levels حفظ شد؛ idempotent (دوبار تست شد) |
| B-2 | **وضعیت کلی /admin/health همیشه warnِ کاذب:** عبارت سه‌تایی بازنویسی R31R2 (`$redisStatus === 'fail' ? 'fail' : 'warn'`) حتی برای Redisِ سالمِ pass هم warn تولید می‌کرد — هر ۵ چک pass، کلی warn! | MetricsController — نگاشت صحیح: pass→pass، غیر pass→warn (مطابق قصد FIX-S31-10؛ 503 برای خطای سخت DB می‌ماند). E2E: status=pass با ۱۸ breaker |
| B-3 | **نشت هشدار Deprecated به CSV خروجی:** PHP 8.4 پارامتر $escape را بدون مقدار explicit کنار می‌گذارد؛ `<br><b>Deprecated: fputcsv()...` در فایل CSV ادمین ظاهر می‌شد | fputcsv با `',', '"', '\\'` صریح در AdvancedAuditTrail (سربرگ+ردیف‌ها) + Console/Kernel (۲ نقطه) — رفتار بایت-به-بایت قدیمی حفظ شد (سازگاری sha256). E2E: CSV تمیز، hasDeprecated=false |
| B-4 | **پاپ‌اور «جزئیات رویداد» در /admin/audit-trail هرگز باز نمی‌شد:** Bootstrap 5 مقدار attributeهای JSON-شکل را خودش JSON.parse می‌کند ⇒ data-bs-content به‌صورت object به گزینهٔ content می‌رسید ⇒ TypeError type-check | audittrail.js: `content: el.getAttribute('data-bs-content') \|\| ''` (نمایش متن امن، html:false). E2E: کلیک → پاپ‌اور با JSON context باز شد |
| B-5 | **JS صفحه‌-level بدون cache-buster:** `$scripts` ویوها در لی‌اوت خام emit می‌شود (برخلاف اسکریپت‌های لی‌اوت با ?v=) ⇒ تغییر rفع B-4 به کاربرِ با کش قدیمی نمی‌رسید | ویوی audit-trail: `?v=asset_ver()` + bump نسخهٔ پیش‌فرض 1.1.0→1.1.1 در bootstrap (سازوکار FIX-R15D). E2E: src جدید با ?v=1.1.1 لود شد |

## ۶) سناریوهای تست مرورگر (۱۸ خانواده — خلاصهٔ نتایج)

| سناریو | نتیجه |
|---|---|
| ۱. لاگین ادمین (superadmin) → داشبورد | ✓ رندر کامل، ۱۱۷ عنصر تعاملی، بدون خطا |
| ۲. داشبورد Sentry | ✓ خطاهای امروز ۴۴ / Issues ۲۵ / Health 56.9 / ایسوهای داغ + رویدادهای اخیر با دادهٔ زنده |
| ۳. Issues + جزئیات (F1) | ✓ دو ایسوی F1 با culprit متفاوت؛ فریم‌های stack + breadcrumbs + events در جزئیات |
| ۴. Resolve + بازگشایی خودکار | ✓ resolve از UI → استثنای مجدد → reopen با count=2 |
| ۵. Mute (12h) | ✓ status=muted |
| ۶. Alerts + تأیید (S31-21) | ✓ دکمهٔ تأیید → POST → is_active=0 + acknowledged_at در DB → خروج از فهرست فعال؛ ۲ هشدار F1 تأیید شد |
| ۷. کانال‌ها + N1 | ✓ ذخیرهٔ v2 + تست ۴ مسیر (§۲) |
| ۸. /admin/health (NEW-1/3 + رجیستری) | ✓ pass صحیح + ۱۸ breaker شامل ۳ نام پویا |
| ۹. /health، /health/distributed (NEW-2)، /health/ready | ✓ ok / degraded (منعکس‌شده، HTTP 200) / ok |
| ۱۰. گزارش انطباق (S31-14) | ✓ ردیف `account.deleted` (user 3312) از رویداد واقعی AccountDeletedEvent در /admin/sentry/audit |
| ۱۱. Audit trail + فیلتر event + پاپ‌اور context (B-4) | ✓ فیلتر account.deleted → ردیف با ایمیل ماسک؛ پاپ‌اور JSON باز شد |
| ۱۲. CSV خروجی (RV-10) | ✓ استریم ۲۰۰ + Content-Disposition + **صفر فایل باقی‌مانده** در exports/ + رویداد audit خودِ export (RV-17) + بدون Deprecated (B-3) |
| ۱۳. KPI + آنالیتیکس | ✓ میانگین پاسخ واقعی 72.11ms، دسترس‌پذیری ۹۳.۸٪ با یادداشت صادقانه؛ بدون خطای JS |
| ۱۴. داشبورد لاگ‌ها + error-details | ✓ نمودارها/شمارنده‌ها با دادهٔ واقعی؛ خطاهای مشابه با fingerprint (۱ مورد)؛ مکان خطا با culprit پر |
| ۱۵. صندوق ایمیل (گیت driver) | ✓ درست غیرفعال با پیام روشن (MAIL_DRIVER=smtp) |
| ۱۶. status عمومی | ✓ ۶/۸ عملیاتی + polling ۳۰s + یک سرویس degraded صادقانه |
| ۱۷. کرون‌های بخش ۳۱ | ✓ sentry-monitor (escalation هفت هشدار + unmute)؛ audit-spool-replay: درج=۱ + قرنطینه=۱ + تخلیه + idempotent |
| ۱۸. واکنش‌گرایی موبایل (390px) | ✓ بدون overflow-x در status و admin/sentry |

صفحات رندر-شده بدون خطا: sentry/{dashboard,issues,issue-details,failed-jobs,outbox-dlq,event-failures,performance,analytics,alerts,audit,security} · logs/{dashboard,errors,error-details,audit,security,system,mailbox,notification-settings} · kpi{,/financial,/users} · analytics/system-health · audit-trail{,/stats} · status · health* · admin/health.

## ۷) تست‌های خودکار

- **سوئیت واحد:** `4,409 tests / 20,164 assertions — OK` (۱ skip مستند قدیمی R16) با PHP 8.4.23 — دو بار (قبل و بعد از یافته‌های B-1..B-5).
- **۵ تست پین جدید:** `SentryStackTraceAnalyzerFileKeyTest` (۳ — وجود/ارزش/مسیر نسبی کلید file + اجزای fingerprint و basename(culprit)) + `CircuitBreakerServiceNameRegistryTest` (۲ — ثبت دقیقاً یک‌بار در رجیستری؛ نامرئی‌بودن شکست رجیستری برای مسیر recordFailure با strict-mock).
- **Lint:** ۱۵ فایل PHP + ۱ JS (node --check) — بدون خطا.

## ۸) مایگریشن

`database/migrations/2026_12_01_0001_t31r3_notification_channels_config_drop_json_check.sql` (B-1) — idempotent (دوبار روی MariaDB 11.4.5 تست شد). ترتیب استقرار: مایگریشن → کد (saveChannel به محض رمزنگاری می‌نویسد؛ بدون این مایگریشن روی DBهای قدیمی ذخیره شکست می‌خورد).

## ۹) فهرست فایل‌های این دور (۱۵)

**تغییر (۱۲):** `app/Utils/Sentry/StackTraceAnalyzer.php` · `app/Controllers/Admin/LogController.php` · `app/Models/{SecurityLog,SystemLog,PerformanceLog}.php` · `core/CircuitBreaker.php` · `app/Services/Health/HealthCheckService.php` · `app/Controllers/MetricsController.php` (B-2) · `app/Services/Sentry/Audit/AdvancedAuditTrail.php` (B-3) · `app/Console/Kernel.php` (B-3) · `bootstrap/app.php` (B-5) · `views/admin/audit-trail/index.php` (B-5) · `public/assets/js/admin/audittrail.js` (B-4)
**جدید (۳):** مایگریشن 2026_12_01_0001 (B-1) · دو فایل تست پین
**اسکرین‌شات‌های گواهی (۱۸):** `s31r3-01..18-*.png` در بستهٔ تحویل

## ۱۰) باقیماندهٔ پیشنهادی (بخش ۳۳+)

1. Phase 3 نقشهٔ SentryModel: مهاجرت ۱۲ فراخوان به تزریق اینترفیس خاص + بازنشستگی facade (اختیاری).
2. تعمیم cache-buster به همهٔ JSهای صفحه‌-level (الان فقط لی‌اوت و audit-trail دارند) — جاروی واحد با regex روی $scripts یا مهاجرت به emit مرکزی.
3. پس از چرخش کامل دادهٔ event_code (retention ۹۰ روزه)، fallback پیامی شمارش‌های امنیتی حذف شود (T32-3).
