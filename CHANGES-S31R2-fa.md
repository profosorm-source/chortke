# گزارش دور S31R2 — تکمیل رفع‌های ناقص، ۴ باقیماندهٔ بخش ۳۲، و یافته‌های جدید بازبینی مستقل

پروژه: Chortke · تاریخ: ۱ دسامبر ۲۰۲۶ · مبنا: کد پس از T31R1 (زیپ chortke-S31R1-fixes)
دامنه (دستور کارفرما): ۱) رفع سه رفعِ ناقص (S31-14 / S31-12 / RV-10)؛ ۲) رفع چهار باقیماندهٔ مستند بخش ۳۲ به ترتیب پیشنهادی (event_code → audit_spool → HMAC/GCM → شکستن SentryModel)؛ ۳) رفع یافته‌های جدید بازبینی R31R2 به‌جز F1 و N1 (به‌درخواست صریح کارفرما — توضیح و تصمیم جداگانه).
F1 و N1 عمداً دست‌نخورده ماندند.

**روش این دور:** هر تغییر با نشانگر `🛡️ FIX-R31R2` / `T32-x` + کامنت فارسی مستند شد. صحت‌سنجی روی MariaDB 11.4 واقعی + PHP 8.4 + PHPUnit 8.5 اجرا شد (این بار باینری php در sandbox موجود بود — برخلاف T31R1 که فقط lint ممکن بود؛ به همین دلیل ۶ خطای تستیِ «رانش‌شده از T31R1» کشف و بسته شد — §۵).

---

## ۱) سه رفع ناقص — تکمیل

| مورد | رفع | فایل |
|---|---|---|
| **S31-14** | `account.deleted` حالا از مسیر استاندارد حسابرسی (AuditTrail::record → AuditRecordedEvent → شنونده) در **audit_trail** ثبت می‌شود (زنجیرهٔ هش + request_id + ip/ua رایگان)؛ گارد idempotency از audit_trail می‌خواند؛ persisted=false ⇒ fail-loud (فلسفهٔ S7-FIX حفظ شد)؛ ردیف audit_logs legacy فقط برای نمای قدیمی «لاگ‌ها» حفظ شد. گزارش انطباق اکنون حذف حساب را می‌بیند. | HandleAccountDeleted.php + AppServiceProvider (کامنت) |
| **S31-12** | catchِ `MetricsCollector::emit` دیگر بی‌صدا نیست — warning با کلاس استثنا، سرکوب‌شده به حداکثر ۱ در دقیقه (static timestamp)؛ fail-soft حفظ شد. | MetricsCollector.php |
| **RV-10** | استریم + حذف CSV/.sha256 در لایهٔ سرویس کپسوله شد: `AdvancedAuditTrail::streamExportToClient` با finally تضمینی؛ کنترلر فقط صدا می‌زند؛ هر فراخوان آینده (مثلاً کرون) نشت PII ندارد. | AdvancedAuditTrail.php + SentryAdminController.php |

## ۲) چهار باقیماندهٔ بخش ۳۲ — همه بسته شد

### T32-1 — بازپخش کرانِ audit_spool.jsonl (بستن TODO ارجاع FIX-S31-23)
- شنونده‌ها: `request_id` ماسک‌شده به payload اسپول اضافه شد (ستون DB از 2026_06_14_0017 موجود بود) + chmod 0600 پس از هر نوشتار.
- **فرمان جدید** `php cli.php audit:spool-replay [--limit=N]` (پیش‌فرض ۵۰۰ خط، سقف ۵۰۰۰):
  - مصرف پیش‌خور اتمیک زیر flock LOCK_EX (نویسنده‌های شنونده هم LOCK_EX — الصاق جدید بلوک می‌شود نه گم);
  - اعتبارسنجی سخت‌گیرانهٔ schema هر خط (کلیدهای مجاز، نوع، سقف طول، تاریخِ «مقداراً» معتبر — regex شکل کافی نیست)؛ خط نامعتبر ⇒ قرنطینه در audit_spool_rejects.jsonl و ادامه (فایل دستکاری‌شده نمی‌تواند رکورد جعلی تزریق کند)؛
  - شکست DB وسط کار ⇒ توقف فوری؛ خط شکسته و بعدی‌ها دست‌نخورده می‌مانند (بدون تکرار، بدون گم‌شدگی)؛ درج مستقیم با AuditTrailModel::createEntry (نه dispatch دوبارهٔ رویداد);
  - کد خروج FIX-C141: 0 موفق/خالی، 1 شکست DB، 2 قرنطینه، 3 اسپول سقف‌گذر (هشدار بلند).
- **کرون جدید** `storage/cron/audit-spool-replay.php` (هر ۵ دقیقه؛ گارد CLI + قفل هم‌پوشانی + خلاصهٔ JSON).
- **تست اجرایی روی MariaDB واقعی:** ۴ خط (۲ معتبر + ۱ legacy بدون request_id + ۱ دستکاری‌شده با تاریخ جعلی) ⇒ درج=۳، قرنطینه=۱، تخلیهٔ کامل، re-run idempotent، زنجیرهٔ prev_hash/hash سه ردیف بازپخش‌شده صحیح پیوند خورد.

### T32-2 — HMAC برای کانفیگ کانال‌ها (بستن تک‌نکتهٔ شایان گزارش T31)
- فرمت v2: `'v2:' + base64(IV(16) ‖ AES-256-CTR ‖ HMAC-SHA256(IV‖CIPHER))` — encrypt-then-MAC؛ کلیدها domain-separated (sha256(APP_KEY|chb-chn-enc) / |chb-chn-mac).
- **دستکاری حالا قابل‌کشف است:** MAC نامعتبر ⇒ رشتهٔ خالی + لاگ بلند (سرکوب ۱/دقیقه) — هرگز ciphertext خام به‌عنوان JSON برنمی‌گردد (malleabilityِ CTR بسته شد).
- سازگاری: ردیف‌های v1 (base64(IV‖CIPHER) با sha256(APP_KEY)) و plaintext میراثی با تحمل خوانده می‌شوند (قرارداد S31-30 حفظ شد) + info-log یک‌بار.
- **چرخش کلید:** `APP_KEY_PREVIOUS` (چند کلید با کاما) — ردیف v2 زیر کلید قبلی در پنجرهٔ گذار معتبر است + پیشنهاد re-save لاگ می‌شود؛ بدون آن ⇒ ردِ صریح. مستندسازی در .env.example.
- ۱۰ تست واحد جدید (roundtrip، IV تصادفی، فلیپ‌بیت ciphertext/MAC، truncate، کلید قبلی، کلید ناشناخته، v1 legacy، plaintext، APP_KEY خالی) — **10/10 سبز**.

### T32-3 — شمارش failed_login بر کد رویداد ثابت (بستن بدهی FIX-S31-31c)
- **مایگریشن جدید** `2026_11_30_0003_t32_security_logs_event_code.sql`: ستون `event_code VARCHAR(50)` + backfill یک‌باره (LIKE پیامی → 'failed_login'/'rate_l') + ایندکس `(event_code, created_at)` — idempotent (اجرای دوم تست شد).
- نویسنده‌ها: SecurityLog::insert ستون جدید (نرمال‌سازی lowercase/[a-z0-9_]، حداکثر ۵۰)؛ AuthService ⇒ 'failed_login'؛ RateLimitMiddleware ⇒ 'rate_limit'.
- هر سه نقطهٔ شمارش (getMetricValue، getSecurityLogStats، getFailedLoginCount) به `event_code = …` ایندکس‌دار مهاجرت کردند با **fallback پیامی فقط برای ردیف‌های گذار** (event_code IS NULL — پس از چرخش retention ۹۰ روزه قابل حذف).
- تست E2E روی MariaDB: نویسندهٔ جدید + ردیف legacy هر دو شمرده شدند؛ پاریتهٔ دو موتور هشدار برقرار؛ تست پین جدید `test_t32_3_failed_login_counts_by_event_code_not_message` (ردیف با کد معتبر ولی پیام بی‌ربط دیده می‌شود) اضافه شد.

### T32-4 — شکستن SentryModel به مخزن‌های کوچک (نقشهٔ docs/srp-sentry-model-roadmap.md)
- SentryModel ۲,۴۳۶ خطی/۹۷ متد عمومی ⇒ **۷ مخزن + ۳ trait** در `app/Repositories/Sentry/`:
  | فایل | خط | دامنه |
  |---|---|---|
  | SentryErrorRepository | 646 | ایسوها/رخدادها/آمار خطا (۲۴ متد) |
  | SentryAlertRepository | 427 | هشدار/قوانین/کانال‌ها/موتور متریک (۱۶ متد) |
  | SentryAuditRepository | 318 | کوئری‌های audit (۱۳ متد + allowlistها) |
  | SentryQueueRepository | 312 | صف/DLQ/outbox/شکست‌ها (۱۴ متد شامل retry سه‌فازی) |
  | SentryPerformanceRepository | 257 | عملکرد/P95/سری زمانی (۱۰ متد) |
  | SentryEscalationRepository | 276 | escalation/ack/autoResolve (۸ متد) |
  | SentryLogRepository | 72 | لاگ خطای ادمین (۴ متد) |
  | Concerns: MasksPiiData (141) + QueryTools (215) + ResolvesRequestId (29) | 385 | مشترک‌ها |
- **SentryModel = facade ۵۸۱ خطی با همان API**: امضای سازنده پنج‌آرگومانی حفظ شد؛ ۹۶ delegate یک‌خطی؛ ۷ اینترفیس را همچنان implement می‌کند ⇒ **۱۲+ فراخوان بدون یک تغییر**.
- ۷ binding اینترفیس→مخزن در AppServiceProvider ثبت شد (کد جدید باید اینترفیس خاص را تزریق کند).
- **اثبات صحت:** فهرست متدهای عمومی قبل/بعد با Reflection یکسان (۱۳۳ متد)؛ اسکریپت tokenizer: **۱۱۳/۱۱۳ عضو منتقل‌شده بایت-به-بایت یکسان** (SQL/پارامتر/کامنت/نشانگرها)؛ roadmap doc به‌روز (اعداد کهنهٔ ۱۱۸۷ خطی تصحیح شد).

## ۳) یافته‌های جدید بازبینی R31R2 — همه به‌جز F1/N1 رفع شد

### متوسط (۸)
| # | رفع |
|---|---|
| NEW-1 | worst-of در MetricsController::health حالا رتبه‌بندی صریح دارد (fail>warn>pass) — خطای سختِ بعد از warn قبلی دیگر گم نمی‌شود (قبلاً: ۲۰۰ به‌جای ۵۰۳). |
| NEW-2 | /health/distributed وضعیت degraded را منعکس می‌کند (رشتهٔ صادقانه؛ HTTP فقط برای error غیر۲۰۰ می‌ماند — خروج LB فقط برای خطای سخت). |
| NEW-3 | کلیدهای شبح breaker (notif_sms/notif_telegram — الگوی نوشتار ProcessNotificationJob با الگوی خواندن پروب هیچ‌وقت مطابق نبود) حذف؛ oauth_google/oauth_facebook (کلیدهای زندهٔ callWithBreaker) اضافه شد. |
| NEW-4 | واحد TTL در AnalyticsQueryService اصلاح شد — ثابت‌های ثانیه‌ای به Cache::rememberTtlSeconds (قبلاً remember دقیقه‌ای ⇒ آمار ۵ ساعت/۶۰ ساعت کهنه به‌جای ۵ دقیقه/۱ ساعت). |
| P95 | getP95ResponseTime سوگیری نمونه حذف شد — قبلاً ۱۰,۰۰۰ تراکنشِ «سریع‌تر» (ORDER BY ASC LIMIT) ⇒ صدک ~۱۹؛ حالا COUNT + انتخاب ردیفِ دقیق صدک ۹۵ با LIMIT/OFFSET پارامتری. تست ۱۹,۹۹۹ ردیفی: مقدار درست. |
| DUP | بلع فایل اضطراری sentry-monitor حالا checkpoint بایت-دقیق دارد — شکست وسط فایل فقط از نقطهٔ شکست بازتلاش می‌شود (قبلاً: از خط اول ⇒ رویداد تکراری)؛ + شمارش ایسوی تازه با N خط = N (قبلاً ۱ می‌ماند). |
| F2 | JSON_INVALID_UTF8_SUBSTITUTE به همهٔ json_encodeهای ماندگار (storeEvent/storeTransaction/spans) — بایت غیر UTF-8 دیگر کل ستون را بی‌صدا خالی نمی‌کند. |
| F3 | گارد مرزی IP پروپی زنده شد (`_ip`/`_ip_address` به‌جای `-ip` بعد از نرمال‌سازی زیرخط — قبلاً کد مرده و کلیدهای forwarded-ip از ماسک می‌گذشتند). |

### پایین (۱۶)
F4 (chmod 0600 بلافاصله پس از fopen سازندهٔ breaker) · F5 (برش mb-امن normalizeMessage) · N2 (سنیتایزر ایمیل: اسکیم انتیتی-انکود `javascript&colon;` + `jav&#x09;ascript` + حذف meta/link/frame/frameset — تست رفتاری ۷ سناریو؛ style عمداً حفظ شد: بدون اجرای کد در sandbox و لازمِ رندر ایمیل) · N3 (برچسب خنثی «در حال بررسی» برای unknown در status.js) · N4 (reload داشبورد فقط وقتی tab visible) · N5 (درصد صفر = «بدون تغییر» نه «↓۰٪») · N6 (نمودارها دورهٔ انتخابی را می‌گیرند نه ثابت ۷ روز) · N7 (خواندن کانال‌ها در برابر دو اسکیمای ناسازگار با fallback) · NEW-5 (پنجرهٔ ۲۴ ساعته برای failed/compensation_failed در probeSaga — رسوب مادام‌العمر حذف شد) · NEW-6 (پیش‌پاکسازی UPDATE در مایگریشن 0001 قبل از CONVERT DECIMAL + PerformanceLog::insert NULL به‌جای ۰ جعلی) · NEW-8 (فایل‌های آرشیو از تولد 0600 با umask(0177) حین ساخت) · NEW-9 (tie-breaker id در getForUser) · array_filter نابِ falsy در BreadcrumbCollector (status_code=0 حفظ) · maskPiiString: شکست PCER محتوا را خالی نمی‌کند · stuck_sagas از پنجرهٔ $minutes قانون می‌خواند + random_int به‌جای mt_rand (پین S24) · پنجرهٔ unmute کرون با گیت کش ساعتی (نه دقیقهٔ ۵ شکننده) · **سیم‌کشی تولیدیِ verifyChainIntegrity** در بلوک روزانهٔ کرون (قابلیت خفته: هیچ فراخوان تولیدی نداشت؛ حالا هر روز کل زنجیره راستی‌آزمایی و خطا/شاخه fail-loud لاگ می‌شود).

## ۴) مایگریشن‌ها (۱ جدید + ۱ ویرایش)

1. **`2026_11_30_0003_t32_security_logs_event_code.sql` (جدید)** — T32-3؛ idempotent (دوبار روی MariaDB 11.4 تست شد).
2. **`2026_11_30_0001_t31_sentry_alerts_schema.sql` (ویرایش)** — NEW-6: UPDATE پاک‌سازیِ مقادیر غیرعددی value پیش از MODIFY (abort 1406 در حالت strict بسته شد). ⚠️ اگر 0001 را قبلاً با موفقیت اجرا کرده‌اید، اجرای دوبارهٔ فایلِ به‌روز بی‌ضرر است (گاردها + UPDATE idempotent).

⚠️ ترتیب استقرار: مایگریشن‌ها → کد. (event_code و ستون‌های T31 هر دو با گارد IF NOT EXISTS.)

## ۵) کشف جانبی: رانش تست‌های T31R1 (این بار سوئیت واقعاً اجرا شد)

در T31R1 باینری php در sandbox نبود ⇒ فقط lint؛ ۶ فایل تستی نسبت به تغییرات آن دور رانش کرده بودند و هیچ‌وقت اجرا نشده بودند. همه بسته شدند:
- AuditTrailServiceTest: انتظار beginTransaction/commit حذف‌شده (FIX-S31-04).
- FinancialIntegrityTest: mock ردیف‌ها را صعودی می‌داد در حالی که کوئری DESC + reverse است.
- SentryRepositorySecurityTest (۴ مورد): system_alerts جدید در acknowledgeAlert، ESCAPE در LIKE، rowCount در reopenIssue.
- S24 pin: exec واحدِ مجاز detectRelease (۰→۱) + **mt_rand واقعی در rollPersistSample به random_int تبدیل شد** (کد، نه تست).
- S15: false-positive ماسک `token_name` — گِرد پسوند فراداده‌ای به Logger اضافه شد (token_name/secret_id/apikey_label… ماسک نمی‌شوند؛ token/refresh_token می‌شوند).
- S18: نشانهٔ ماسک '[redacted]' منبع واحد (FIX-S31-42).
- HealthCheckSagaStatusTest: mock دو-کوئری‌ای probeSaga.

## ۶) صحت‌سنجی

- **PHPUnit (اولین اجرای واقعی پس از T31R1):** `tests/Unit` = **۴,۴۰۴ تست / ۲۰,۰۸۶ ادعا — OK** (۱ skip مستندِ قدیمی R16). تست‌های جدید: ChannelConfigCryptoTest (۱۰)، T32-3 pin (۱).
- **E2E روی MariaDB 11.4 واقعی + PHP 8.4 + Redis:** بازپخش اسپول (درج/قرنطینه/تخلیه/idempotency + زنجیرهٔ هش)، مسیر event_code دو-موتوری، P95 بی‌سوگیری (۱۹,۹۹۹ ردیف)، هر دو مایگریشن دوبار، سنیتایزر ایمیل ۷ سناریو.
- **Lint:** ۵۴ فایل تغییر-یافته/جدید (۵۳ PHP + ۱ JS با node --check) — بدون خطا.
- **رندر:** ۴ ویوی تغییر-یافته با هارنس PHP واقعی (status، logs/dashboard، logs/error-details، sentry/issues) — بدون fatal، div متوازن.
- **تقسیم SentryModel:** Reflection قبل/بعد یکسان + tokenizer ۱۱۳/۱۱۳ بایت-ایستا.

## ۷) F1 و N1 — طبق دستور صریح کارفرما رفع نشدند (منتظر تصمیم)

- **F1 (بالا):** StackTraceAnalyzer فریم‌ها را با کلیدهای abs_path/filename می‌سازد ولی سه مصرف‌کننده در SentryErrorMonitor `$frame['file']` می‌خوانند ⇒ همیشه null ⇒ اثر انگشت هشدار به «عنوان» برمی‌گردد (بمباران system_alerts) و sentry_issues.culprit همیشه NULL.
- **N1 (متوسط):** testChannel کانفیگ رمزشده را decrypt نمی‌کند ⇒ تستِ هر کانال ذخیره‌شده (پس از S31-30) همیشه با پیام گمراه‌کننده شکست می‌خورد.

## ۸) فهرست فایل‌ها (۵۵ فایل: ۴۵ تغییر + ۱۰ جدید)

**جدید (۱۰):** AuditSpoolReplayCommand.php · storage/cron/audit-spool-replay.php · مایگریشن 0003 · ۷ مخزن + ۳ trait (۱۱ فایل Repositories/*) · ChannelConfigCryptoTest.php — *(شمارش دقیق: ۱۴ فایل جدید)*

**تغییر (۴۱):** HandleAccountDeleted · AppServiceProvider · MetricsCollector · AdvancedAuditTrail · SentryAdminController · SecurityLog · AuthService · RateLimitMiddleware · SentryModel (→facade) · SystemTelemetryModel · AlertRulesEngine · PersistAuditRecordListener · AuditCircuitBreakerState · AlertDispatcher · MetricsController · HealthCheckController · HealthCheckService · AnalyticsQueryService · sentry-monitor.php · SentryErrorMonitor · SentryPerformanceMonitor · SentryExceptionHandler · BreadcrumbCollector · Services/AuditTrail · Models/AuditTrail · PerformanceLog · LogController · core/Logger · bootstrap/app.php · مایگریشن 0001 · status.php · logs/dashboard.php · logs/error-details.php · sentry/issues.php · logsdashboard.js · .env.example · docs/srp-sentry-model-roadmap.md · + ۷ فایل تستی به‌روز.

**حذف دستی هنگام استقرار:** هیچ (فایل یتیم show.php در T31R1 حذف شده بود).

## ۹) باقیماندهٔ پیشنهادی (بخش ۳۳+)

1. **تصمیم F1/N1** (پیشنهاد تحویل شده به کارفرما — §۷).
2. Phase 3 نقشهٔ SentryModel: مهاجرت ۱۲ فراخوان به تزریق اینترفیس خاص + بازنشستگی facade (اختیاری؛ bindingها آماده‌اند).
3. دو مورد کوچک مستند در CHANGES-S31: DI لاگر برای catchهای ساکت SecurityLog/SystemLog/PerformanceLog؛ اسکن پویای breakerهای پیشوند-دار (crypto_api_{host}/sms_{provider}).
