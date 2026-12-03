# گزارش دور S33R1 — بخش ۳۳ (بکاپ/کش/نگهداری) دور ۱: T33-01، T33-02+N-01، N-04

پروژه: Chortke · تاریخ: ۳ دسامبر ۲۰۲۶ · مبنا: کد پس از S32R2 (ریپوی profosorm-source)
دامنه (دستور کارفرما): دور ۱ از بازبینی بخش ۳۳ — زنجیرهٔ DR/بکاپ: زمان‌بندِ «تولید» بکاپ نبود و پاک‌سازی صرفاً سن‌محور بود (T33-01)، اسکریپت legacy تلگرامی بکاپ (T33-02 + کرش GLOB_BRACE=N-01)، و ادعای بی‌پشتوانهٔ «پشتیبان‌گیری روزانه» در ویوی آمار (N-04).

## ۱) T33-01 — زمان‌بندی واقعی ساخت بکاپ + حداقل‌نگه‌داری

**مسئله:** تنها مدخل‌های بکاپ در `app/Console/Kernel.php` «مصرف‌کننده» بودند — پاک‌سازی روزانهٔ `database_maintenance` (۰۴:۳۰) و آپلود آف‌سایت `offsite_backup_sync` (۰۵:۱۵) — و هیچ «تولیدکننده‌ای» وجود نداشت. اگر ساخت بکاپ (فراخوانی دستی ادمین) متوقف می‌شد، جاروب ۳۰روزه بدون هیچ شرطی آخرین نسخه‌های سالم را هم حذف می‌کرد (نابودی کامل DR).

### تغییرها (با مارکرهای FIX-T33-01)

| فایل | تغییر |
|---|---|
| `app/Console/Kernel.php` (~خط ۱۹۱۸) | مدخل جدید `database_backup`: `$scheduler->daily('03:25', ...)` — هر شب ۰۳:۲۵ (۲۰ دقیقه پس از اکسپورت مالی ۰۳:۰۵، پیش از پاک‌سازی ۰۴:۳۰ و آپلود آف‌سایت ۰۵:۱۵) `BackupService::createBackup('زمان‌بندی‌شدهٔ شبانه…', BackupLog::TYPE_SCHEDULED)` را صدا می‌زند. شکست (`success!==true` یا `Throwable`) → لاگ `cron.database_backup.failed` + خروجی `['status'=>'failed', …]` (قرارداد FIX-P3-CMD-163؛ هرگز success-like نیست؛ بدون echo — قرارداد FIX-P3-CMD-161). |
| `app/Services/BackupService.php` | ۱) `createBackup(?string $description=null, ?string $type=null)` — پارامتر نوع اختیاری و backward-compatible (هر ۴ فراخوان موجود — کنترلر ادمین، snapshot قبل از restore، ساگاها — تک‌آرگومانی می‌مانند). ۲) متد خصوصی `resolveLogType()`: نرمال‌سازی نوع به منبع یگانهٔ `BackupLog::TYPE_*`؛ ناشناخته/null → `manual` (رفتار موروثی). ۳) هر دو ردیف `logBackup` (موفق ~۹۸۹ / شکست ~۱۰۵۴) اکنون `'type' => $logType` ثبت می‌کنند (قبلاً literal `'manual'`). ۴) `cleanupOldBackups(int $daysToKeep=30, int $minKeepCompleted=7)` — پیش از حذف، `getMinRetentionIds()` پرسیده می‌شود؛ ردیف‌های حفاظت‌شده (`kept_by_policy`) دست‌نخورده می‌مانند؛ شکست پرس‌وجوی حفاظت → **fail-closed**: کل cleanup سقط با `retention_lookup_failed` (هیچ فایلی حذف نمی‌شود). لاگ `backup.cleanup_completed` + خروجی، کلیدهای `kept_by_policy`/`min_keep_completed` را گزارش می‌کنند. |
| `app/Models/BackupLog.php` | ۱) ثابت‌های `TYPE_MANUAL='manual'` / `TYPE_SCHEDULED='scheduled'` (منبع یگانه؛ پیش‌فرض ستون DB همان `manual` می‌ماند — بدون مایگریشن). ۲) متد `getMinRetentionIds(int $minCompleted): array` — تازه‌ترین N نسخهٔ سالم (`status='completed'`؛ با QueryBuilder: orderBy created_at/id DESC + limit) به‌علاوهٔ تازه‌ترین نسخهٔ آپلودشدهٔ آف‌سایت (`offsite_status='uploaded'`؛ SQL خام با `fetch` — همان الگوی getStats). |

**رفتار:** MaintenanceService (۰۴:۳۰) و کنترلر ادمین همچنان `cleanupOldBackups(30)` تک‌آرگومانی صدا می‌زنند → حداقل‌نگه‌داری پیش‌فرض ۷ به‌طور خودکار اعمال می‌شود؛ پین Mockery «with(30)» دست‌نخورده معتبر ماند. `minKeepCompleted=0` فقط حداقلِ «تعداد نسخه‌های سالم» را خاموش می‌کند — رفتار کاملاً سن‌محور نمی‌شود: تازه‌ترین نسخهٔ آپلودشدهٔ آف‌سایت همچنان حفاظت می‌شود (تست یکپارچگی ۱ دقیقاً همین را قفل می‌کند: `deleted=2, kept_by_policy=1`). [اصلاح NIT ۵ — بازبینی مستقل]

## ۲) T33-02 + N-01 — بازنشستن اسکریپت legacy تلگرامی

`storage/cron/backup_database.php` **کامل** بازنویسی شد به استابِ بازنشسته (الگوی `storage/cron/cleanup.php`): گارد CLI-only (403 غیر-CLI)، سه پیام `[RETIRED]` روی STDERR با مسیر جایگزین، `exit(2)` (قابل تفکیک در مانیتورینگ crontab).

**دلایل بازنشستگی (در docblock اسکریپت):** کل دیتابیس را بدون رمزنگاری به تلگرام می‌فرستاد (نشت PII/هش رمزها/کیف پول به ثالث — T33-02)؛ بدون `--single-transaction` و بدون ثبت در `backup_logs`؛ پاک‌سازی محلی با الگوی brace در glob روی این بیلد PHP کرش می‌کرد و exit 1 می‌داد (N-01).

**دستور مهاجرت:** `php cron.php --job=database_backup` (زمان‌بندی Kernel، هر شب ۰۳:۲۵ — رمزنگاری CHBKEAP2 + ثبت backup_logs + آپلود آف‌سایت). هیچ تلگرام/GLOB_BRACE/mysqldump/proc_open در فایل نمانده است.

## ۳) N-04 — صداقت ویوی آمار بکاپ

`views/admin/backups/stats.php` (کارت «توصیات»): ادعای بی‌پشتوانهٔ «✓ پشتیبان‌گیری روزانه انجام می‌شود» با واقعیتِ جدید جایگزین شد:
- «✓ پشتیبان‌گیری روزانه زمان‌بندی‌شده انجام می‌شود (job «database_backup»، ساعت ۰۳:۲۵)»
- «✓ پشتیبان‌های قدیمی‌تر از ۳۰ روز حذف می‌شوند؛ حداقل ۷ نسخهٔ سالم و آخرین نسخهٔ آف‌سایت نگه داشته می‌شود»
- «✓ پشتیبان‌ها به طور خودکار فشرده و رمزنگاری می‌شوند (CHBKEAP2)»
- «✓ تمامی بکاپ‌ها در backup_logs ثبت می‌شوند»

## ۴) تست‌ها

**بازپین:**
- `tests/Unit/Services/S26InfraContentFixesTest.php` (تست cleanup/containment): mock جدید `getMinRetentionIds()->andReturn([])` اضافه شد — بدون حفاظت، رفتار تست تغییری نکرده؛ همهٔ assertionهای قبلی دست‌نخورده سبز.
- `tests/Unit/Pin/CosmetPinningTest.php` (`test_c_23_backup_credentials_not_in_argv`): پین‌های قدیمی روی اسکریپتِ فعال (defaults-extra-file/chmod/unlink) با قرارداد بازنشستگی جایگزین شد (`exit(2)`، بدون proc_open/defaults-file، معرفی مسیر جایگزین). قصد A3-N9 (رمز خارج از argv) ساختاً برآورده است — دیگر هیچ mysqldumpی اجرا نمی‌شود.

**فایل‌های جدید:**
- `tests/Unit/Console/S33R1BackupSchedulingPinTest.php` (۸۵ خط، `@group architecture`): پین سیم‌کاری Kernel (daily 03:25 + نام job + BackupService + TYPE_SCHEDULED + مارکر FIX)، ترتیب زمانی ۰۳:۰۵ < ۰۳:۲۵ < ۰۴:۳۰/۰۵:۱۵، قرارداد استاب بازنشسته (exit 2، بدون تلگرام/GLOB_BRACE)، و سازگاری ویوی stats با Kernel (N-04).
- `tests/Unit/Services/S33R1BackupRetentionTest.php` (۱۸۵ خط [به‌روزشده پس از §۸]): حداقل‌نگه‌داری (ردیف حفاظت‌شده زنده می‌ماند)، fail-closed روی شکست retention (فایل حذف نمی‌شود)، `minKeepCompleted=0` = حذف سن‌محور به‌جز حفاظت آف‌سایت، نرمال‌سازی `resolveLogType` (null/bogus→manual، scheduled→scheduled)، ثابت‌های مدل + کوئری retention، ثبت `'type' => $logType` در هر دو ردیف success/failure، و پین منبعِ رساندنِ `kept_by_policy` به پیام flash ادمین (نیت ۷ بازبینی — §۸).

## ۵) صحت‌سنجی

- `php -l` روی هر ۹ فایل تغییر/جدید: بدون خطای سینتکس.
- PHPUnit هدفمند (همه سبز):

```
CHORTKE_TEST_DB_USER=chortke CHORTKE_TEST_DB_PASS=chortke_pass php vendor/bin/phpunit <فایل>
S33R1BackupSchedulingPinTest.php   → OK (4 tests, 28 assertions)
S33R1BackupRetentionTest.php       → OK (6 tests, 24 assertions)
S26InfraContentFixesTest.php       → OK (14 tests, 49 assertions)
MaintenanceAndAuxiliaryTest.php    → OK (3 tests, 16 assertions)
OffsiteBackupServiceTest.php       → OK (14 tests, 38 assertions)
Pin/CosmetPinningTest.php          → OK (33 tests, 154 assertions)
```

- رگرسیون پین‌های وابسته به Kernel (همگی سبز): M22SweepSchedulingPinTest (3/12)، S25ServicesContentOpsSecurityPinning (10 — ۱ skip مستند pre-existing)، R52M2225Pinning (22/64)، M28R62 (15/94)، M28R65 (5/30)، M28R66 (5/31)، M27Residual (9/37)، LotteryChanceScoresCronWindow (9/26)، SystemCameraCleanupSchedule (6/18)، S18CommandsSecurity (8/26)، R78Section30 (25/342)، InfluencerModule25PhaseThree (10/30)، R18CameraFixes (9/27)، PredictionSection18Fixes (9/27).
- پروب زندهٔ رجیستری: `php cron.php --job=database_backup` → «database_backup: queued» (ثبت موفق job در Scheduler؛ بدون fatal). `BackupService` از Container ساخته می‌شود؛ `getMinRetentionIds(7)` روی DB زنده بدون خطا اجرا شد.
- دیف‌ها در `/tmp/s33r1-diffs/` (نسخهٔ pristine از `/home/z/dl/chortke.zip`).
- **[NIT ۹ — یادداشت محیط] `.env` سندباکس** `DB_DUMP_PATH=/home/z/opt/mariadb/bin/mysqldump` گرفت (رفعِ محیطیِ مخصوص سندباکس برای پروب‌های زنده — mysqldump در این سندباکس روی PATH نیست؛ **جزو زیپ تحویلی نیست**، فقط پیکربندی محلیِ ماشین تست).

## ۶) انحراف‌های مستند از دستور (با دلیل)

1. **جای‌گذاری مدخل Kernel:** دستور می‌گفت «بین `database_maintenance` و `dashboard_mv_refresh`» درج شود؛ اما تست پینِ مأمور (مقایسهٔ موقعیت متن `daily('04:30'` با `daily('03:25'`) چنین جای‌گذاری‌ای را نقض می‌کرد (`04:30` تنها یک‌بار در فایل است و قبل از نقطهٔ درج می‌آمد). مدخل — با محتوای عیناً یکسان — **بلافاصله پیش از** مدخل `database_maintenance` (پس از `outbox_publisher`) درج شد؛ ترتیب زمانی و همه‌ٔ قراردادها حفظ شد و تست‌ها بدون تغییر سبز ماندند (و روایت «تولیدکننده پیش از مصرف‌کننده» در فایل هم بهتر دیده می‌شود).
2. **واژگان استاب بازنشسته:** قالب استاب در دستور، توکن `GLOB_BRACE` را در docblock/پیام ذکر می‌کرد؛ در حالی که هم تست پین (`assertStringNotContainsString('GLOB_BRACE')`) و هم خودِ الزامات دستور («no GLOB_BRACE») فقدانِ آن توکن را می‌خواهند. عبارت به «الگوی brace در glob» بازنویسی شد (فقدانِ استفاده، حفظ توضیح).
3. **یک بازپین اضافی:** `CosmetPinningTest::test_c_23` (خارج فهرست دستور) اسکریپت فعالِ قدیمی را پین می‌کرد و پس از بازنشستگی می‌شکست — طبق قاعدهٔ «تست‌های پین‌کنندهٔ رفتار قدیمی باید بازپین و مستند شوند» بازپین شد (§۴).

## ۷) یافتهٔ اجرایی دور ۱ (FIX-S33R1-B1) — باگ جایگزین‌شوندهٔ select در getOlderThanRecords

**باگ (اثبات‌شده با پروب زندهٔ ۴):** `BackupLog::getOlderThanRecords()` ستون‌ها را زنجیره‌ای می‌خواند — `->select('id')->select('file_path')` — در حالی که `QueryBuilder::select()` (core/QueryBuilder.php ~۱۰۷–۱۱۸) لیست ستون‌ها را **جایگزین** می‌کند (`$this->select = array_values($columns)`)، نه الحاق. نتیجه: SQL واقعی `SELECT file_path` بود بدون `id` → `$recordId = 0` برای همهٔ ردیف‌ها → ۱) `deleteByIds` هرگز صدا زده نمی‌شد (حذف رکوردهای backup_logs عملاً خاموش — ردیف‌های stale تا ابد انباشته می‌شدند و «قابل جاروبِ دوباره» نبودند)، ۲) حفاظت id-محور حداقل‌نگه‌داری (`protectedMap`) هرگز match نمی‌شد — ردیف‌های سالم/آپلودشدهٔ حفاظت‌شده هم در معرض حذفِ فقط-سن‌محور بودند (دقیقاً ریسک T33-01 که FIX-T33-01 برایش آمده بود).

**کجا پیدا شد:** پروب زندهٔ ۴ (سرویس واقعی از Container روی MariaDB/دیسک واقعی). تست‌های Unit این لایه را نمی‌دیدند چون `getOlderThanRecords` را با Mockery ماک می‌کردند — خروجیِ ماک‌شده id داشت، کوئری واقعی نداشت. آزمایش temp-subclass (بازنویسی یک‌خطی متد) قبل از رفع نهایی، بازگشت id و رفتار صحیح را اثبات کرد.

**رفع یک‌خطی:** در `app/Models/BackupLog.php` (getOlderThanRecords):

```php
// قبل (باگ): زنجیرهٔ select — فراخوان دوم لیست را جایگزین می‌کرد
->select('id')
->select('file_path')
// بعد (رفع): هر دو ستون در یک فراخوان variadic — همان الگوی getRecentBackups
->select('id', 'file_path')
```

(همراه کامنت مارکر `[FIX-S33R1-B1]` بالای خط.)

**جاروب کل کدبیس برای همان تله:** `rg -Un "select\([^)]+\)[[:space:]]*->select\("` روی `app/` و `core/` (+ جست‌وجوی multiline پروژه‌گسترده با `selectRaw/selectUnsafe` و پرانتزهای تودرتو): **صفر مورد دیگر** — تنها مورد موجود همین BackupLog بود که رفع شد. هیچ فیکس `[FIX-S33R1-B2]` لازم نشد و هیچ موردی برای بازبینی flag نشد.

**تست‌های رگرسیون جدید:**
- `tests/Unit/Services/S33R1BackupRetentionTest.php` — تست جدید `get_older_than_records_selects_id_and_file_path_in_one_call`: پین منبع (`select('id', 'file_path')` حاضر؛ زنجیرهٔ قدیمی `select('id')->select('file_path')` غایب). فایل حالا ۸ تست / ۲۸ assertion (پس از پین نیت ۷ — §۸).
- `tests/Integration/Services/S33R1BackupCleanupIntegrationTest.php` (جدید) — رگرسیون **زنده-DB** روی همان لایه‌ای که ماک‌ها می‌پوشانندش: مدل/Database/دیسک واقعی (`storage/backups` واقعی از طریق `PathResolver`)، درج فیکسچر از مسیر خودِ مدل (`logBackup` با created_at صریح — همان مسیر تولید BackupService)، و سرویس واقعی با لاگر Mockery (سبک S26). تست ۱: ۲ قدیمی + ۱ آپلودشده → `cleanup(30, 0)` ⇒ deleted=2, kept_by_policy=1، فایل‌ها حذف، و **ردیف‌ها واقعاً از DB حذف می‌شوند** (قلب رگرسیون B1). تست ۲: ۵ completed همه ۴۰روزه → `cleanup(30, 3)` ⇒ deleted=2, kept_by_policy=3 (فقط min-keep حفاظت است؛ بدون تکیه بر پنجرهٔ زمانی). tearDown دفاعی (حذف `s33r1it_%` ردیف/فایل) — اجرای دومِ پشت‌سرهم سبز و baseline تمیز (count=0، dir خالی). پس از بازبینی مستقل، setUp پیش‌شرط صدا دارد: DB باید از ردیف‌های بیگانهٔ `backup_logs` خالی باشد وگرنه تست skip می‌شود (§۸).

**صحت‌سنجی (بازاجرا):** `php -l` هر ۳ فایل؛ PHPUnit هدفمند همه سبز (S33R1BackupRetentionTest 7/26، S33R1BackupCleanupIntegrationTest دوبار 2/18، S26InfraContentFixesTest 14/49، MaintenanceAndAuxiliaryTest 3/16، CosmetPinningTest 33/154)؛ **پروب زندهٔ ۴ بازاجرا** (`/tmp/s33r1bugfix_probe.php`): `deleted=3, kept_by_policy=1`، فایل‌های old1-3 حذف، a1-a8+upl باقی، ردیف‌ها ۱۳→۹ (۸ اخیر + upl؛ ردیف failed هم حذف شد)، و پس از پاک‌سازی baseline (count=0، dir خالی) — ALL CHECKS PASSED. دیف/کپی‌های به‌روزشده در `/tmp/s33r1-diffs/`.

## ۸) بازبینی مستقل (قانون پنجم)

حکم بازبین: **«آمادهٔ تحویل»** — بدون BLOCKER/MAJOR. مصیر یافته‌ها:

- **۲ یافتهٔ MINOR (جداسازی تست‌های یکپارچگی):** قطعیت تست ۲ به نبودِ ردیف‌های completed بیگانه در `backup_logs` وابسته بود و تست ۱ با `cleanup(30, 0)` روی DB مشترک، ردیف/فایل قدیمیِ بیگانه را هم حذف می‌کرد. **رفع شد:** پیش‌شرط صدا در `setUp()` تست یکپارچگی — شمارش `file_path IS NULL OR file_path NOT LIKE 's33r1it\_%'` و در صورت >0، `markTestSkipped` با پیام صریحِ «DB تستِ خالیِ اختصاصی لازم است» (یافته‌های ۲/۳).
- **NIT 7 (پیام flash ادمین):** نتیجهٔ `kept_by_policy` سرویس به ادمین نمی‌رسید و «حذفِ کمتر از انتظار» بی‌توضیح می‌ماند. **رفع شد:** `BackupManagementController::cleanup()` اکنون `$kept` را از نتیجه می‌خواند، به context لاگ `admin.backup.cleanup` می‌افزاید و در پیام success می‌آورد — «... (N نسخهٔ سالم/آف‌سایت مطابق حداقل‌نگه‌داری نگه داشته شد)» + پین منبع جدید `admin_cleanup_flash_surfaces_kept_by_policy` (S33R1BackupRetentionTest). جست‌وجوی `rg "پاک‌سازی انجام شد" tests/` هیچ پینی روی رشتهٔ قبلی نشان نداد — بازپین لازم نشد.
- **NITهای ۵/۶/۹ (دقت همین مستند):** عبارت `minKeepCompleted=0` (§۱)، شمارش خط کهنهٔ تست (§۴) و یادداشت `DB_DUMP_PATH` (§۵) — در همین نسخه اصلاح شد.
- **پذیرفته‌شده بدون تغییر:**
  - ارجاع‌های کهنه در مستندات تاریخیِ منجمد (docs/FIX-CRON.md و هم‌ردیفان) — طبق عرف خانه، فایل‌های FIX-* منجمد می‌مانند؛ روایت جاری همین فایل است.
  - خط‌پایان LF در استاب بازنشستهٔ `storage/cron/backup_database.php` — pre-existing/mixed و از نظر عملکرد بی‌اثر.
  - کد مردهٔ `getOlderThan`/`deleteOlderThan` در `BackupLog` — به پاک‌سازی دور بعد موکول شد (خارج از دامنهٔ S33R1).
  - یادداشت first-occurrence در پین ترتیب (ordering-pin) — پذیرفته شد.

