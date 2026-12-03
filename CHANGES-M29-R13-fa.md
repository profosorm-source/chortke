# گزارش تغییرات دور ۱۳ — بستن دو «تأییدنشدهٔ» باقیماندهٔ سند بازبینی بخش ۲۹

پروژه: Chortke · تاریخ: ۲۶ نوامبر ۲۰۲۶ · روش معمول: تست واحد هم‌نشانگر → فیکس با نشانگر 🛡️/🧹 → سوئیت کامل صفر-شکست

پس از دور ۱۲ (باقیمانده‌های ردیابی‌شدهٔ T29-16..T29-19)، بازخوانی کامل سند بازبینی (شامل بخش ۵ «وضعیت فایل‌به‌فایل» و بخش ۶ «محدودیت‌ها») دو مورد از فهرست «تأییدنشده‌ها» را نشان داد که بررسی‌شان در دور ۱۲ مستند شده ولی اقدام عملی روی خودشان باقی مانده بود:

## ۱) T29-17h — حذف کد مردهٔ شکستهٔ EmailQueue::getPendingEmails (🧹)
- **شواهد**: صفر فراخوان در کل مخزن (مسیر زندهٔ پردازش صف: `EmailService::processQueue` ← `EmailDeliveryStore` با claim اتمیک `findAndLock` — بازسازی دور ۶) + `ORDER BY CASE priority WHEN 'urgent'...` که ستون عددی `priority` را با رشته مقایسه می‌کرد (هرگز match نمی‌شد → مرتب‌سازی واقعی فقط `created_at` بود) — دقیقاً همان حدسِ سند: «شاید کد مرده باشد».
- **اقدام**: کل متد + docblock حذف شد؛ جایگزین کامنت تصمیم مستند (🧹 FIX-T29-17h دور ۱۳).
- **تست**: `NotificationRound13Test::dead_broken_get_pending_emails_is_removed` — `method_exists(...) === false` (همان الگوی 17g).

## ۲) T29-17i — حمل clickUrl در data برای اندروید/iOS (🛡️)
- **شواهد** (تأیید حدس سند): `FcmNotificationAdapter::buildPayload` لینک را فقط به `webpush.fcm_options.link` می‌داد (نسخهٔ وب؛ فقط https مطلق با `sanitizeHttpsUrl`). زنجیرهٔ زندهٔ فراخوانی (`ProcessNotificationJob` → `FcmChannel` → `FcmService::sendToUser` ← adapter) `action_url` را به‌عنوان پارامتر جدا می‌فرستد — نه در data. نتیجه: `action_url` نسبی مثل `/wallet` کاملاً حذف می‌شد و اپ‌های موبایل هیچ لینکی نمی‌گرفتند.
- **اقدام**: پیش از حلقهٔ سیاست‌گذاری data، اگر `clickUrl` غیرخالی باشد و caller خودش `data['action_url']` نداده باشد، مسیرِ امنِ همان (با قرارداد واحد `NotificationUrlSanitizer` — نسبی same-site یا مطلقِ http(s) allowlist-شده؛ `javascript:`/`data:` رد) در `data['action_url']` merge می‌شود:
  - merge پیش از حلقه ⇒ همان سیاست‌های خودکار data (کلیدهای رزرو FCM، سقف تعداد/طول/حجم) بدون کپی‌برداری اعمال می‌شود؛
  - `data['action_url']` خودِ caller همیشه برنده است (بدون clobber)؛
  - نامعتبرِ کامل (نه https مطلق برای webpush و نه مسیر امن برای data) ⇒ لاگ `fcm.payload.click_url_dropped_unsafe` (دیدنی، نه بی‌صدا)؛
  - `webpush.fcm_options.link` (وب) دست‌نخورده ماند.
- **نکتهٔ امنیتی**: حامل data همان قرارداد allowlist دامنهٔ FIX-T29-11c را به ارث می‌برد — لینک خارجیِ allowlist-نشده در data حمل نمی‌شود (ضد-فیشینگ با امضای پلتفرم)؛ webpush.link چون در مرورگر باز می‌شود و کاربر نشانی را می‌بیند، همان https معتبر کافی است.
- **تست‌ها** (۴، از طریق رفلکشن `buildPayload` — الگوی P3NotifyAdaptersPinTest):
  - نسبی `/wallet` → در `data.action_url` هست، `webpush` خالی؛
  - مطلق allowlist-شده → هم `webpush.fcm_options.link` هم `data.action_url`؛
  - `javascript:alert(1)` → هیچ‌کدام؛
  - `data['action_url']` خودِ caller هرگز clobber نمی‌شود.

## ۳) وضعیت نهایی هر ۱۹ یافتهٔ سند (راستی‌آزمایی با جاروی نشانگرها)
هر ۱۹ یافته (T29-01 تا T29-19) نشانگر فیکس زندهٔ متناظر در کد دارند (جاروی `FIX-T29-*` روی app/helpers/routes/views/JS/config/cron — جزئیات دورها ۱ تا ۱۳ در CHANGES-M29-R1..R12-fa). این دور، آخرین دو «تأییدنشدهٔ» سند را هم به اقدام رسیداند؛ هیچ آیتم عملیِ بازِ دیگری از سند باقی نمانده.

## ۴) تست‌ها
- **واحد جدید**: `tests/Unit/Services/NotificationRound13Test.php` — ۵ تست / ۸ assertion (۱ حذف کد مرده + ۴ قرارداد حامل data) — سبز.
- **سوئیت کامل**: پس از فیکس‌ها — صفر خطا/صفر شکست (جزئیات در بیانیهٔ تحویل).

## ۵) فایل‌های تغییر‌یافته
- `app/Models/EmailQueue.php` (17h — حذف کد مرده)
- `app/Adapters/Notification/FcmNotificationAdapter.php` (17i — حامل data)
- `tests/Unit/Services/NotificationRound13Test.php` (جدید — ۵ تست)
