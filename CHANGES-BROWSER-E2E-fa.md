# گزارش دور BROWSER-E2E — رفع چهار یافتهٔ اپ کمپین مرورگر واقعی ماژول‌های ۳۰/۳۱/۳۲ (F1–F4)

پروژه: Chortke · تاریخ: ۳ دسامبر ۲۰۲۶ · مبنا: کد پس از S32R2 + کمپین E2E پنج‌دوره‌ای (گزارش `REPORT-E2E-fa.md`)
دامنهٔ این دور: چهار یافتهٔ اپِ باقی‌مانده از کمپین E2E با مرورگر واقعی — دو اصلاح اپ (F1، F2)، یک اصلاح اسکیما+خواندن (F3)، و بستن پروندهٔ باز F4 (ناهم‌خوانی HTML/AJAX جست‌وجو که این‌بار **باگ واقعی اپ** از آب درآمد و رفع شد). بدون تغییر معماری.

## ۱) زمینه

کمپین E2E پنج‌دوره‌ای ماژول‌های ۳۰/۳۱/۳۲ (۱۸۳/۱۸۸ سناریو = ۹۷.۳٪ در دور پایانی) چهار یافتهٔ اپ ثبت کرد:
**F1** (فید فعالیت ادمین با منبع دادهٔ مرده — متوسط)، **F2** (دیالوگ تأیید دوبار در dismiss گزارش تخلف — جزئی/UX)،
**F3** (ستون name کانال اعلان هرگز ذخیره نمی‌شود — جزئی/مدل داده)، **F4** (ناهم‌خوانی HTML/AJAX جست‌وجو — باز).
این بسته هر چهار مورد را رفع و در **مرورگر واقعی** (Playwright/Chromium، رندر کامل JS/فرم/دیالوگ) اعتبارسنجی می‌کند.

## ۲) اصلاحات این دور (۴ مورد + ۲ مایگریشن)

| # | نشانه | یافته → رفع | محل |
|---|---|---|---|
| ۱ | **FIX-E2E-F1** (متوسط) | فید «فعالیت‌های اخیر کاربران» داشبورد ادمین از جدول `activities` می‌خواند که **هیچ نویسنده‌ای در کل کدبیس ندارد** (۰ ردیف؛ s32b-09) → فید برای همیشه خالی. منبع به **`audit_trail`** بازنشانی شد (event-driven با ۲۰۰+ نقطهٔ ثبت واقعی): کوئری با JOIN کاربر روی `COALESCE(actor_id, user_id)`، سطل‌بندی نوع با CASE مشترک (login/register/kyc/task/withdraw/deposit/card/ad/other)، برچسب فارسی رویداد، و حذف نویز زیرساختیِ `outbox.*`. قرارداد JS (type/full_name/email/avatar_url/time_ago/description) دست‌نخورده ماند؛ آمار by_type (M-13c، کش 60s) روی همان منبع/سطل‌بندی. گزینهٔ فیلتر «سایر» به dropdown اضافه شد. مایگریشن ایندکس `idx_audit_trail_created_at` برای مسیر ORDER BY جدید. | DashboardQueryService.php · views/admin/dashboard.php · migrations/2026_12_03_0001 |
| ۲ | **FIX-E2E-F2** (جزئی/UX) | فرم dismiss گزارش تخلف `data-confirm` را روی خودِ **فرم** داشت در حالی که `inlineactions.js` هم delegation کلیک با `closest('[data-confirm]')` دارد و هم listener روی `submit` ⇒ **یک کلیک، دو دیالوگ متوالی** window.confirm (s30d-23). فرم‌ها از delegation کلیک **exempt** شدند (`conf.tagName !== 'FORM'`)؛ listener submit هم حالت تودرتو (دکمهٔ data-confirm داخل فرمِ data-confirm) را با `e.submitter` تشخیص می‌دهد و دیالوگ دوم نمی‌گیرد. اندپوینت POST از قبل سالم بود (s30d-23 هارنس‌محور). این رفع **همهٔ فرم‌های data-confirm** (dismiss گزارش، حذف پیام تماس، حذف بنر) را پوشش می‌دهد. | public/assets/js/admin/inlineactions.js |
| ۳ | **FIX-E2E-F3** (جزئی/مدل داده) | فرم کانال اعلان فیلد نام را جمع می‌کند و controller/LogService آن را پاس می‌دهند (گارد `$hasName`) اما ستون `name` در اسکیمای زنده نبود ⇒ نام در ذخیره دور ریخته و لیست به‌جای نام، `channel_type` را نشان می‌داد (s31c-09/10). مایگریشن `ADD COLUMN IF NOT EXISTS name VARCHAR(100) NULL` + SELECT خوانندهٔ settings اکنون `COALESCE(NULLIF(TRIM(name),''), channel_type) AS channel_name` می‌خواند (با probe امنِ information_schema — سازگار با هر دو اسکیمای تاریخی و استقرارهای بدون مایگریشن). | migrations/2026_12_03_0002 · SentryAlertRepository.php |
| ۴ | **FIX-E2E-F4** (باز → رفع) | پیگیری s32a-04: برای q=E2E صفحهٔ HTML `/search` «نتیجه‌ای یافت نشد» رندر می‌کرد در حالی که `/search/ajax` همان کوئری را با نتایج برمی‌گرداند. ریشه: **ویو فقط ۴ دامنه (transactions/tickets/ads/tasks) را رندر می‌کرد اما provider ۱۷ دامنه برمی‌گرداند** — جست‌وجویی که فقط در دامنه‌های دیگر نتیجه داشت، در HTML «بی‌نتیجه» جلوه می‌کرد (باگ واقعی اپ، نه شمارندهٔ هارنس). رفع: total اکنون همهٔ دامنه‌ها را می‌شمارد؛ سکشن اختصاصی «پیام‌های مستقیم» (#/فرستنده/گیرنده/وضعیت خواندن/تاریخ) + سکشن‌های عمومی ۱۲ دامنهٔ دیگر با لیبل فارسی و استخراج صادقانهٔ بهترین فیلد (بدون ساخت دادهٔ غلط) رندر می‌شوند. | views/user/search/results.php |

## ۳) اعتبارسنجی (سه‌لایه)

- **PHPUnit کامل: ۴٬۸۸۶ تست / ۲۳٬۹۵۱ assertion — سبز** (۰ خطا / ۰ شکست / ۱ skip مستند pre-existing). یک شکست محیطیِ اولیه (آلودگی outbox توسط سرور dev در حال اجرا — preflight خودِ تست دستور پاکسازی می‌داد) با `DELETE FROM outbox_events WHERE status IN ('pending','dlq')` (قرارداد خود تست) رفع و مجدداً سبز شد.
- **مایگریشن‌ها:** `php migrate.php` → «Executed 2 migrations»؛ تأیید اسکیما: `idx_audit_trail_created_at` روی audit_trail و ستون `name` روی notification_channels موجود است.
- **مرورگر واقعی (Chromium، نشست‌های مجزا، الگوی کاربر واقعی):**
  - **F1:** داشبورد ادمین → فید **۲۰ آیتم واقعی** (نه خالی): «مدیر تست — ورود مدیر — لحظاتی پیش — admin@chortke.ir»؛ API `recent-activity` → `success:true, total:171, by_type:{login:109, other:62}`؛ فیلتر other/login هر دو فعال؛ فیلتر نوعِ بدون داده طبق طراحی Task 4-c به all برمی‌گردد. اسکرین‌شات: `f1-admin-activity-feed.png`.
  - **F2:** گزارش pending #2 → کلیک «رد گزارش» با confirm شمارنده‌دار: **دقیقاً ۱ دیالوگ** (قبلاً ۲)، پیام درست؛ لغو → بدون ارسال؛ تأیید → PRG، وضعیت DB `dismissed/action=dismiss/resolved_by=3` + رویداد ممیزی `admin.message_report_dismissed` ثبت شد و صفحهٔ گزارش «تعیین تکلیف شده» را نشان داد. اسکرین‌شات: `f2-dismiss-single-confirm.png`.
  - **F3:** مودال افزودن کانال → نوع=email، نام «کانال ایمیل تست F3»، آدرس → ذخیره ۲۰۰؛ **DB: ردیف ۳ با name='کانال ایمیل تست F3'**؛ لیست UI نام و آدرس را نشان می‌دهد (ردیف‌های قدیمی بدون نام، fallback صادقانه به نوع). اسکرین‌شات: `f3-channel-name-saved.png`.
  - **F4:** ورود user@ و `/search?q=E2E` → سکشن‌های «پیام‌های مستقیم» (۲ ردیف: شناسه/فرستنده/گیرنده/خوانده‌شده/تاریخ جلالی) و «اعلان‌ها» (۲ ردیف) رندر شدند، آمار کل = ۴، بدون «نتیجه‌ای یافت نشد». **پاریتهٔ HTML/AJAX دقیق:** `/search/ajax?q=E2E` و `/search?q=E2E` (Accept:JSON) هر دو `direct_messages:2 + notifications:2, total:4` — ناهم‌خوانی E2E بسته شد. اسکرین‌شات: `f4-search-html-dm-section.png`.
  - کنسول مرورگر: بدون خطا؛ لاگ سرور در پنجرهٔ تست: **صفر Fatal/Warning/500** (فقط نویزهای مستندشده).

## ۴) استقرار

- جایگزینی **۵ فایل**: `app/Services/AdminDashboard/DashboardQueryService.php`، `app/Repositories/Sentry/SentryAlertRepository.php`، `public/assets/js/admin/inlineactions.js`، `views/admin/dashboard.php`، `views/user/search/results.php`.
- افزودن **۲ مایگریشن**: `database/migrations/2026_12_03_0001_e2e_f1_audit_trail_created_index.sql` و `database/migrations/2026_12_03_0002_e2e_f3_notification_channels_name.sql` → اجرای `php migrate.php` (هر دو idempotent).
- بدون dump-autoload، بدون فرمان backfill، بدون تغییر env/کلید.

## ۵) اثر جانبی مثبت

رویداد `admin.message_report_dismissed` که در تست F2 ثبت شد، بلافاصله در فید فعالیت ادمین (F1) با برچسب فارسی «رد گزارش تخلف پیام» ظاهر شد — دو اصلاح این دور یکدیگر را زنده تأیید کردند.
