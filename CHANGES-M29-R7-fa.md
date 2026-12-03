# CHANGES — دور ۷ اصلاح بخش ۲۹ (T29-06 + T29-07 + T29-22 + V-01)

## ۱. FIX-T29-06 — صف ایمیل: ستون‌ها، reaper، فیلتر سن، ماسک توکن
- ماگریشن `2026_11_25_0001_email_queue_meta_columns.php` (idempotent): ستون‌های `template` VARCHAR(191) و `variables` JSON به email_queue اضافه شدند.
- `saveToDatabase`: درج کامل `user_id`/`template`/`variables` — JOIN جست‌وجوی ادمین دیگر تهی نیست و متادیتا بعد از TTL ردیس نمی‌مانَد (در schema_migrations با checksum ثبت شد).
- `reapStaleSending(15m)` + کرون `email_stale_sending_reaper` هر ۵ دقیقه: ردیف sending متوفی → pending (پیش‌تر cleanup آن‌ها را حذف می‌کرد = ایمیل حیاتی گم‌شده).
- `retryAllFailed(48h)`: فقط ردیف‌های جوان retry می‌شوند (لینک‌های منقضی نه).
- `maskTokenizedLinks`: مقدار پارامترهای token/reset_token/verification_token/otp/code در body ذخیره‌شده به `[REDACTED]` ماسک — در هر سه لایهٔ DB INSERT، متا Redis و فایل fallback. ایمیل ارسالی واقعی سالم می‌ماند.

## ۲. FIX-T29-07 — چرخهٔ عمر توکن FCM
- `AuthSessionManager::logout`: حذف توکن FCM کوکی دستگاه (`removeDeviceByToken`، گارد مالکیت، fail-safe).
- `logoutAll`: `removeAllDevicesForUser` — خروج از همه‌جا همهٔ توکن‌ها را هم می‌گیرد.
- سقف توکن: `saveUserToken` با LRU-eviction فرا-سقف (۱۰ دستگاه، ORDER BY updated_at DESC).
- `SENDER_ID_MISMATCH` از هر دو فهرست purge حذف شد (خطای سطح-پروژه ≠ توکن مرده؛ purge انبوه در دیپلوی غلط کل پایگاه توکن را می‌پاکید).

## ۳. FIX-T29-22 — قفل واحد دو-مسیرهٔ صف ایمیل
- `findAndLock` مسیر id یونیک: همان CAS عددی pending→sending را روی ردیف DB می‌گیرد (resolveDbId) — کرون/جوب دیگر هر دو نمی‌توانند ببرند.
- `markAsSent` مسیر عددی: نگاشت معکوس با SCAN dbmap و پاکسازی meta/claim/dbmap یونیک.

## ۴. FIX-V-02 — باطل‌سازی کش unread در opened
- `NotificationTracker::recordOpened` (wrapper جدید): بعد از تغییر واقعی ردیف، `invalidateUnreadCache` — بج تا TTL کهنه نمی‌مانَد. `recordShown` عمداً کش نمی‌ریزد (فقط آمار).
- `NotificationService::recordOpened/recordShown` از Tracker عبور می‌کنند.

## ۵. تست‌ها
- `EmailRound7Test` ۷/۷، `FcmRound7Test` ۵/۵، `RecordOpenedCacheInvalidationTest` ۳/۳ — همه سبز.
- هم‌ترازی تست‌های دور ۶ با ستون‌های جدید INSERT (اندیس priority 6) و query دوم eviction در FcmMultiDeviceTest.
- phpstan روی ۷ فایل تغییر‌یافته: No errors.
- ساگای چندوجهی مرورگر واقعی `tests/browser_r7_email_queue_saga.js` + `tests/Support/r7_email_helper.php` (خودم تعریف کردم — سناریوهای ذهنی S1-S6 با ۵ طرف: مرورگر کاربر، ادمین، کرون PHP-CLI، MariaDB، Redis): **۱۱/۱۲ سبز** — S1 ستون‌ها/کرون/JOIN، S2 ماسک DB در برابر توکن سالم mail.log، S3 قفل واحد دو-مسیره، S4 reaper واقعی روی ردیف کهنه، S5/S6 (بج opened/حذف FCM در logout) به‌دلیل رمز نداشتن کاربر seed اجرا نشد — این دو رفتار در Unit تست‌قفل شده‌اند (RecordOpenedCacheInvalidationTest + W2E1AuthFixesTest).

## ۶. یادداشت بازبینی مستقل
- Preflight بعد از ثبت ماگریشن در schema_migrations سبز شد.
- W2E1AuthFixesTest: خروجی logger فیکس شد (logger->error mock شده بود، حالا shouldIgnoreMissing کافی است).
- محدودیت: S5/S6 ساگا به کاربر دارای رمز معلوم نیاز دارند — در اجرای بعدی با ثبت‌نام تازه (فلش rate-limit قبلی) تکمیل می‌شود.

## ۷. تکمیل‌کنندهٔ دور ۷ (نشست ۱۴) — ساگا 17/17 + رفع دو شکست مالی
- **ساگای چندوجهی مرورگر واقعی به 17/17 کامل رسید** (S1-S6): ریشه‌یابی‌های هارنس:
  ① فعال‌سازی ایمیل باید «قبل از لاگین» باشد (AuthMiddleware روی verify-pending سخت‌گیر است)؛
  ② کپچای فرم با زوج (token,question) از /captcha/refresh?type=math — captcha_token مخفی با evaluate ست می‌شود (fill روی hidden کار نمی‌کند)؛
  ③ موبایل تست یکتا در هر ران (تکراری = ردِ اعتبارسنجی)؛
  ④ notifId باید از خروجی SEEDED:<id> پارس شود (کل رشته ⇒ notification_id=0 ⇒ opened روی هیچ‌ریزی)؛
  ⑤ مسیر fetch با پیشوند اپ (APP_BASE_PATH=/chortke)؛
  ⑥ کوکی fcm_token از context مرورگر (addCookies) نه document.cookie.
  تأیید نهایی: ثبت‌نام واقعی مرورگر → uid پویا → بج unread اول/آخر (کاهش بلافاصله پس از opened = FIX-V-02 در مرورگر واقعی) → توکن FCM در logout حذف شد.
- **دو شکست تست مالی Vitrine رفع شد**: «serialize of PDO» فقط علامت گمراه‌کنندهٔ child-process بود؛ ریشه: آلودگی ledger_entries (platform_revenue جمعِ تست‌های قبلی 18.95 ⇒ assertion 1.00 شکست). setUp هر دو فایل (T26VitrineRegressionTest + VitrineEscrowCommissionInvariantTest) اکنون اسناد usdt حساب‌های درگیر را پاک می‌کند (FIX-T29-R7-POLLUTION). نتیجه: T26 10/10، VitrineEscrow 2/2.
- دود مرورگر: browser_notification 1/1 و grand lifecycle saga 100% PASS (۰ خطای کنسول JS).
- کل فایل‌های این دور: ۲۲ فایل (۱۶ قبلی + ۲ تست مالی اصلاح‌شده + ساگای نهایی‌شده + هتلپر کامل‌شده).
## ۸. نتیجهٔ نهایی (نشست ۱۴ — پایان دور ۷)
- سوئیت کامل PHPUnit: **۴۷۵۱ تست / ۲۳۱۷۹ assertion / صفر شکست** (۱ skip پیش‌موجود R16C، ۰ risky).
- ساگای چندوجهی مرورگر واقعی: **17/17**. دود مرورگر: notification 1/1 + grand saga 100% (۰ خطای کنسول).
- تست مالی سوم (EscrowPartialSettlementInvariantTest) هم همان الگوی آلودگی ledger داشت و پاک‌سازی setUp گرفت (۱/۱، ۳۵ assertion).
- W2E1AuthFixesTest: نویز خروجی risky با هدایت error_log به temp + ob_start تمیز شد (۱۲/۱۲ OK).