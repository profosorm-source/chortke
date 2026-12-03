# گزارش دور S33R2 — بخش ۳۳ (بکاپ/کش/نگهداری) دور ۲: زنجیرهٔ یکپارچگی بازیابی (DR)

پروژه: Chortke · تاریخ: ۴ دسامبر ۲۰۲۶ · مبنا: کد پس از S33R1 (کامیت 8b3bc32 — آخرین HEAD ریپوی profosorm-source، تطبیق MD5 زیپ رسمی تأیید شد طبق قانون ۹)

## ۱) مبنای این دور

دو گزارش کارفرما — «گزارش بررسی بخش ۳۳» (۱۴ یافتهٔ T33-01..T33-14) و «گزارش راستی‌آزمایی و بازبینی مستقل» (حکم هر ۱۴ یافته + ۷ یافتهٔ N-01..N-07) و بخش یافته‌های بازبین دوم (M33*) — روی کد فعلی (پس از S33R1 که خود T33-01، T33-02+N-01 و N-04 را رفع کرده بود) راستی‌آزمایی شد و سپس اصلاح انجام گرفت.

**حکم بررسی گزارش‌ها (پیش از شروع رفع):** هر دو گزارش از نظر فنی معتبر و دقیق تأیید شدند. تمام یافته‌های کلیدی این دور روی کد فعلی با شاهد اجرایی بازتولید شد:
- M33A-01 با PHP واقعی بازتولید شد: آرشیو gzip بریدهٔ ۴۰٪ → `gzread` هرگز `false` نمی‌دهد و ۱۰۵KB از ۲۷۶KB «بی‌خطا» استخراج می‌شود در حالی که zcat خطای «unexpected end of file» می‌دهد (سند رفتار zlib؛ سد واقعی = گیت پانوشت دامپ).
- M33H-01 با اثبات مسیر تأیید شد: `view_path('errors/_service-unavailable.php')` به `views/errors/_service-unavailable/php.php` (ناموجود) ترجمه می‌شود + همان باگ در `views/errors/503.php` هم کشف و ثبت شد (قانون ۴) و در همین دور رفع گردید.
- M33A-02 با آزمایش openssl تأیید شد: خروجی `-out` روی فایلِ از-پیش-موجود مجوز را حفظ می‌کند (پس پیش‌ساختِ 0600 مؤثر است) ولی فایل تازه با umask پیش‌فرض 0644 ساخته می‌شود.

## ۲) دامنهٔ این دور (بخش باقی‌ماندهٔ «دور ۱ — زنجیرهٔ DR» از ترتیب پیشنهادی گزارش‌ها)

T33-01 ✅(S33R1 قبلاً) · **T33-04** · **M33A-01** · **M33A-02** · **M33A-03** · **M33A-04** · **M33A-05** · **M33H-01** (شامل 503.php) · **N-02**

## ۳) تغییرها (با مارکرهای FIX-S33R2-*)

| # | یافته | تغییر | محل |
|---|---|---|---|
| ۱ | **T33-04a** | فهرست سیاه اسکیماهای سیستمی (`mysql`/`sys`/`information_schema`/`performance_schema` — با `strtolower`، پیش از کوئری SCHEMATA) در `validateTargetDatabaseName`؛ بازیابی روی اسکیمای سیستمی استثنای صریح می‌دهد. | BackupService.php (validateTargetDatabaseName) |
| ۲ | **T33-04b** | فعال‌سازی خودکار حالت تعمیر برای بازیابیِ پایگاه دادهٔ زنده: `activateRestoreMaintenance()` (UPSERT اتمیک `system_settings` — الگوی `Setting::set` — + بی‌اعتبارسازی کش تنظیمات با `AppSettings::clearCache()` از container — الگوی SystemSettingController) و `deactivateRestoreMaintenance()` در `finally` فقط اگر خودمان روشن کرده باشیم. **بازبینی مستقل #۴:** در شکست import/راستی‌آزمایی حالت تعمیر روشن می‌ماند (fail-closed) و پیام خطا به ادمین می‌گوید — سایت روی دیتابیس احتمالاً نیمه‌بازیابی‌شده بازگشایی نمی‌شود. | BackupService.php (restoreBackup + ۴ متد خصوصی کمکی) |
| ۳ | **T33-04c** | `verifyRestoredDatabase()`: اتصال PDO تازه به مقصد پس از import؛ نبود جدول هستهٔ `users` = شکست صریح بازیابی ناقص؛ شمار ردیف‌ها در لاگ `backup.restored` و خروجی (`verified_users_rows`) می‌آید. | BackupService.php |
| ۴ | **T33-04d** | سقف استخراج gzip قابل‌پیکربندی: `BACKUP_MAX_EXTRACT_MB` (env، خواندن تازه در هر فراخوانی — الگوی `parseLegacyKeyMap`؛ مقدار نامعتبر/≤0 → پیش‌فرض امن ۲۰۴۸MB به‌جای ۵۰۰MB هاردکد). مستندسازی در `.env.example`. | BackupService.php (maxExtractedBytes) + .env.example |
| ۵ | **T33-04e** | `@set_time_limit(0)` با گارد `function_exists` — import سنگین در درخواست وب دیگر با timeout پیش‌فرض نمی‌میرد (تا مهاجرت کامل به صف). | BackupService.php (restoreBackup) |
| ۶ | **M33A-01** | `extractGzipSafely()`: `gzread === false` → استثنا؛ `fwrite === false` → استثنا؛ سقف bomb در همان چانک؛ همهٔ handleها در finally بسته می‌شوند. **گیت پایانی یکپارچگی:** `sqlDumpLooksComplete()` — ۸KB انتهای دامپ باید پانوشت استاندارد `-- Dump completed` mysqldump را داشته باشد (دامپ بریده/ناقص fail-closed رد می‌شود؛ تولیدکنندهٔ خود پروژه هرگز `--skip-comments` نمی‌دهد و restore فقط فایل‌های ثبت‌شده در backup_logs را می‌پذیرد). | BackupService.php |
| ۷ | **M33A-02 + N-02** | `createSecureTempPath()`: فایل خروجی رمزگشایی (دامپ plaintext کامل) از «لحظهٔ تولد» 0600 (الگوی FIX-R31R2 در AuditTrail: `umask(0177)` حین `fopen`) و فایل پایهٔ `tempnam` (بدون پسوند — یتیم N-02) بلافاصله `unlink` می‌شود. | BackupService.php |
| ۸ | **M33A-03** | `--port=%d --default-character-set=%s` صریح در هر دو دستور `mysqldump` (create) و `mysql` (restore)؛ `databaseConnectionConfig` کلیدهای `port`/`charset` را برمی‌گرداند (پیش‌تر نادیده گرفته می‌شدند). | BackupService.php |
| ۹ | **M33A-04** | ترتیب جدید restore: اعتبارسنجی نام فایل + realpath + checksum + رمزگشایی + استخراج + گیت پانوشت، همه «پیش از» snapshot اضطراری — فایل خراب/نامعتبر دیگر هزینهٔ دو dump کامل + آپلود best-effort را تحمیل نمی‌کند. | BackupService.php (restoreBackup) |
| ۱۰ | **M33A-05** | مقایسهٔ checksum با `hash_equals` (زمان-ثابت — الگوی خودِ `verifyPayloadMac`) به‌جای `!==` خام. | BackupService.php |
| ۱۱ | **M33H-01** | `include __DIR__ . '/_service-unavailable.php'` در هر دو `views/errors/maintenance.php` و `views/errors/503.php` (باگ view_path که نقطه را به جداکنندهٔ مسیر تبدیل می‌کرد و مسیر ناموجود + Warning + نشت مسیر فایل‌سیستم می‌ساخت). | هر دو ویو |

### نکات پیاده‌سازی
- `readMaintenanceModeRaw` هم‌تراز `AppSettings::castValue(boolean)` شد (بازبینی مستقل #۲): هر مقداری جز `false/0/no/off/خالی` روشن است — مقدار اگزوتیک مثل `yes` دیگر خاموش فرض نمی‌شود و `finally` حالت تعمیرِ از-قبل-روشن را نمی‌بندد.
- توصیهٔ باقی‌ماندهٔ گزارش (انتقال کامل restore به صف/CLI worker) عمداً به دور بعدی موکول شد تا دیف این دور حداقلی و مطابق الگو بماند (قانون ۱۰); تا آن زمان سقف زمان + حالت تعمیر خودکار + راستی‌آزمایی پس از بازیابی، ریسک اجرای همگام را می‌پوشانند.

## ۴) تست‌ها (قانون ۲)

**فایل جدید:** `tests/Unit/Services/S33R2RestoreIntegrityTest.php` — ۱۳ تست / ۵۵ assertion، همگی سبز:
- استخراج کامل بایت‌به‌بایت gz سالم؛ آرشیو بریده (سند رفتار zlib + رد گیت پانوشت)؛ سقف bomb (SecurityException)؛ گیت پانوشت مثبت/منفی.
- رد اسکیماهای سیستمی (شامل `MYSQL`) «بدون نیاز به DB» (اثبات ردِ پیش از کوئری).
- مجوز ۰۶۰۰ فایل موقت + نبود فایل یتیم؛ سقف env (مقدار معتبر/نامعتبر → ۲۰۴۸MB) با بازگردانی env در finally.
- رندر واقعی `maintenance.php` بدون Warning/نشت مسیر + پین include مستقیم هر دو ویو.
- پین متن `--port`/`--default-character-set` (۲ occurrence هرکدام) + کلیدهای `port`/`charset` پیکربندی.
- پین ترتیب restore: checksum پیش از snapshot، activate پیش از import، deactivate در finally با شرط `if ($maintenanceActivated && $restoreOutcomeOk) {` (بازبینی مستقل #۴)، verify پس از exec، `hash_equals`، فهرست سیاه.
- هم‌ترازی `readMaintenanceModeRaw` با castValue (۹ مقدار مرزی با Mockery — بازبینی مستقل #۲).

**تست‌های مرتبط موجود (همگی سبز، بدون تغییر):**
```
S33R1BackupRetentionTest.php   → OK (8 tests, 28 assertions)
S26InfraContentFixesTest.php   → OK (14 tests, 49 assertions)
S25ServicesContentOpsSecurityPinningTest.php → OK (10 tests, 359 assertions, 1 skipped — skip قبلی و مستند: پین آرمانی R16، بدون ارتباط این دور)
OffsiteBackupServiceTest.php   → OK (14 tests, 38 assertions)
MaintenanceAndAuxiliaryTest.php → OK (3 tests, 16 assertions)
S33R1BackupSchedulingPinTest.php → OK (4 tests, 28 assertions)
```

## ۵) پروب‌های اجرایی زنده (قانون ۲ — سناریوی واقعی)

**پروب ۱ — زنجیرهٔ کامل DR روی محیط زنده** (`scripts/s33r2_probe_wrapper.sh` + `scripts/s33r2_restore_probe.php`، با باینری واقعی mariadb-dump/mysql و رمزنگاری CHBKEAP2):
1. `createBackup` واقعی با دستور جدید (86KB .enc) ✓
2. restore آف-تارگت به پایگاه DR تمرینی `chortk_dr_probe`: checksum → رمزگشایی با MAC → استخراج سخت‌گیرانه + گیت پانوشت → import با `--port/--default-character-set` → راستی‌آزمایی (`users rows = 4` = تطبیق کامل با زنده) ✓
3. restore زنده: `maintenance_mode` 0 → (activated + deactivated در لاگ: رخدادهای `backup.restore_maintenance_activated`/`_deactivated` ثبت شد) → 0 ✓ · `verified_users_rows = 4` ✓
4. بهداشت موقت‌ها: صفر فایل یتیم `dbdec_*` بدون پسوند و صفر `dbrestore_*` باقی‌مانده (N-02) ✓
5. فیکسچرها طبق قانون ۷ پاک شدند (بکاپ پروب + ردیف backup_logs + پایگاه DR).

**پروب ۲ — صفحهٔ ۵۰۳ حالت تعمیر روی HTTP واقعی** (`scripts/s33r2_maintenance_view_probe.sh`):
- روشن‌کردن maintenance (نوشتن در system_settings): `GET /` → **HTTP 503، 1141 bytes، بدون Warning، بدون نشت مسیر فایل‌سیستم، title صحیح «در حال بروزرسانی | چرتکه»، ۷ ارجاع کلاس maintenance-* در مارک‌آپ طراحی‌شده** ✓ (صفحهٔ قدیمی: Warning + مسیر + بدون مارک‌آپ)
- خاموش‌کردن + بی‌اعتبارسازی کش تنظیمات → `GET /` → **HTTP 200** ✓ (این پروب ضمناً اهمیت گام `clearCache` در restore را اثبات کرد: بدون آن، کارگرهای دیگر تا ۶۰ دقیقه مقدار کهنه می‌بینند.)

## ۶) بازبینی مستقل (قانون ۵)

بازبین مستقل (بدون دیدن استدلال‌های این نشست) هر ۹ محور (الف تا ی) را روی کد نهایی تأیید کرد: «همهٔ موارد مطابق ادعا پیاده شده و تأیید می‌شوند»؛ هیچ باگ بحرانی، نشت فایل موقت، تزریق SQL/شل یا رگرسیون آشکار یافت نشد. ۶ یافتهٔ جزئی/مرزی گزارش شد که ۲ مورد اقدام‌پذیر بود و هر دو در همین دور اعمال شد:
1. هم‌ترازی منطق روشن‌بودن با castValue (بخش ۳) — اعمال شد + تست.
2. ماندن حالت تعمیر در شکست بازیابی (fail-closed) — اعمال شد + پین تست.
۴ مورد باقی‌مانده جزئی/تئوریک در بازبینی (گیت پانوشت فقط در مسیر فشرده؛ حساسیت case در تعیین offTarget؛ best-effort بودن clearCache در خرابی جزئی کش؛ حلقهٔ نظری gzeof) مستند و پذیرفته شد — هیچ‌کدام بلاکر نیستند و در سند بازبینی با شرح ثبت شده‌اند.

## ۷) فایل‌های تغییریافته

- `app/Services/BackupService.php` (T33-04a..e، M33A-01..05، N-02، R2#۲/#۴)
- `views/errors/maintenance.php` (M33H-01)
- `views/errors/503.php` (M33H-01 — کشف قانون ۴)
- `.env.example` (BACKUP_MAX_EXTRACT_MB)
- `tests/Unit/Services/S33R2RestoreIntegrityTest.php` (جدید — ۱۳ تست)
- `tests/Unit/Services/S26InfraContentFixesTest.php` (قانون ۴/۷ — پاک‌سازی فیکسچرهای موقت در tearDown)
- `tests/Unit/Services/OffsiteBackupServiceTest.php` (قانون ۴/۷ — پاک‌سازی فیکسچر موقت پایه در tearDown)

## ۷-ب) اصلاح جانبی حین تست (قانون ۴) و هشدار الگو (قانون ۱۱)

**یافتهٔ جانبی حین اجرای تست‌های این دور:** دو فایل تست خود پروژه (`S26InfraContentFixesTest` و `OffsiteBackupServiceTest`) فیکسچرهای موقت خود را در `/tmp` باقی می‌گذاشتند (`s26_maint_*`، `s26_backup_base_*`، `s26_victim_*.sql`، `oss_test_base_<pid>`) و با هر اجرای سوئیت انباشته می‌شدند — نقض قانون ۷ در لایهٔ تست. در همین دور رفع شد: هر دو فایل اکنون در `tearDown` فیکسچرهای خود را (حذف بازگشتی) پاک می‌کنند. صحت با اجرای مجدد تأیید شد (صفر فایل باقی‌مانده). **هشدار الگو (قانون ۱۱):** الگوی «تست فیکسچر موقت می‌سازد بدون tearDown پاک‌کننده» ممکن است در سایر فایل‌های تست پروژه هم باشد — پیشنهاد می‌شود در دور بهداشت (دور ۵) یک بازبینی واحد روی این الگو در کل `tests/` انجام شود.

## ۸) باقی‌مانده برای دورهای بعد (طبق ترتیب گزارش‌ها)

- دور ۳ (آف‌سایت/نگهداشت): T33-06، T33-08، M33B-03/04، M33D-01..05
- دور ۴ (دسترسی/بازخورد/پایش): T33-03باقیمانده، T33-05، T33-09، T33-12، N-03، M33C-01/02، M33E-01/03/04، M33F-01/02/03
- دور ۵ (کد مرده/بهداشت): T33-10، T33-11، T33-13، T33-14، N-05..07، M33G-*
- مهاجرت کامل restore به صف/CLI worker (توصیهٔ بلندمدت T33-04) و کلید مستقل بکاپ/پایان عمر CHBKEAP1 (T33-07، دور ۲ گزارش)
