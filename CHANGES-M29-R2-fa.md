# CHANGES — دور ۲ اصلاح بخش ۲۹ (T29-03، T29-35، T29-25)

پروژه: چرتکه · نسخهٔ مبنا: کامیت `59d2559` (chortke.zip با md5 `c8f3f0ef`) · تاریخ: ۲۴ نوامبر ۲۰۲۶
مبنای برنامه: سند راستی‌آزمایی بخش ۲۹ (`Chortke_Module29_Verification_FA.docx`، جدول ۵ — «ترتیب
پیشنهادی دورهای اصلاح»، دورهٔ ۲: بازطراحی محدودیت‌ها با استثنای انواع حیاتی، مصرف سهمیه پس از
dedupe و ورود زمان به کلید هشدار ادمین).
پیش‌نیاز: دور ۱ (T29-01/T29-02) — `CHANGES-M29-R1-fa.md` — تحویل‌شده و مستقل بازبینی‌شده.

---

## ۱) FIX-T29-03 — انواع حیاتی از محدودیت‌های حذفِ بی‌صدا و تعویق DND معاف‌اند

**یافته (شدت بالا، حکم راستی‌آزمایی: تأیید با اصلاح جزئی):** چهار محرک واقعیِ حذف بی‌صدا:
- سهمیهٔ جاب تکی `SendNotificationJob:80` — پنجرهٔ واقعی **۵ اعلان در ۶۰ دقیقه** است نه ۶۰ ثانیه
  (قرارداد FIX-8a در `core/RateLimiter.php`: آرگومان سوم `attempt` بر حسب دقیقه) ⇒ ششمین
  هشدار ورود/برداشت/KYC در ساعتِ پرترافیک، بی‌صدا و بدون ردیف failed حذف می‌شد.
- سقف ساعت‌انهٔ ۲۰ به‌ازای کاربر (`NotificationPolicyService::checkRateLimit`، کلید فقط-کاربر،
  بدون تفکیک نوع) — مسیر زندهٔ آن از `NotificationService::persistSingleNotification`
  (جاب `ProcessSinglePersist`) می‌گذرد.
- تعویق DND فقط برای اولویت `urgent` (`resolveScheduledTime`) — هشدار ورودِ security
  (اولویت high پس از ارتقای FIX-T1) تا پایان پنجرهٔ «مزاحم نشوید» به تعویق می‌افتد؛ طبق سند
  دور ۱ «تعویق، حذف نیست» و درمانش همین دور بود.
- helper مشترک `notify_admins` — ترانزیت Redis-محورِ ۱۰ در دقیقه به‌ازای نوع، اولویت‌بی‌اطلاع؛
  فیکس EV-6 فقط اسکیپ ۶۰ ثانیه‌ای «داخل» جاب را برای high باز کرده بود.

**اصلاح (چهار گیت + یک کلاه اضطراری):**
1. `NotificationPreferenceService::isCriticalType()` (delegation جدید به مدل دور ۱ با
   نرمال‌سازی نام‌های مستعار) به‌عنوان قرارداد واحد برای همهٔ نقاط تصمیم.
2. `SendNotificationJob`: انواع حیاتی از سهمیهٔ معمولی معاف؛ به‌جایش **کلاه اضطراری مستقل
   «۱۰۰ در ساعت»** روی کلید `notif_limit_critical:{userId}:{type}` — یافتهٔ بازبینی مستقل:
   معافیتِ مطلق + گیت‌های ترجیحِ همیشه-بازِ دور ۱ + نبود کلید idempotency = بردار حلقهٔ
   بالادستیِ بی‌سقف. کلاه ۵ برابر سقف سیاست است و فقط حلقه‌های بیمار را می‌بندد
   (رویداد `notification.critical_emergency_throttled`).
3. `NotificationPolicyService::checkRateLimit`: انواع حیاتی با نوعِ پاس‌شده bypass می‌شوند؛
   **عبور نوع از wrapper خصوصی `NotificationService::checkRateLimit`** — یافتهٔ MAJOR
   بازبینی: بدون آن، معافیت در مسیر زندهٔ persistSingle هرگز فعال نمی‌شد.
4. `NotificationPolicyService::resolveScheduledTime(..., ?string $type = null)`: انواع حیاتی
   از تعویق DND معاف (ارسال فوری). هر چهار فراخوان$type پاس می‌دهند: SendToAll:311،
   SendToSegment:409، SendToAdmins:106، و مسیر persistSingle از طریق wrapper
   `NotificationService::resolveScheduledTime`. امضای قدیمی سه‌آرگومانی سازگار می‌ماند.
5. `helpers/notifications.php::notify_admins`: انواع حیاتی از ترانزیت helper معاف و به
   گیت‌های چندلایهٔ داخل جاب (claim-dedupe، EV-6، dedupe DB) سپرده می‌شوند؛ سایر انواع با
   سقف ۱۰/دقیقه قبلی می‌مانند.

## ۲) FIX-T29-35 — سهمیهٔ نرخ پس از dedupe مصرف می‌شود

**یافته (متوسط، تأیید):** سهمیهٔ `notif_limit` قبل از INSERT (خط ۸۰ در برابر خط ۱۰۶) مصرف
می‌شد؛ بازپخش outbox یک رویداد تکراری، سهمیهٔ کاربر را خالی می‌کرد و اعلان‌های واقعی بعدی
حذف می‌شدند (NotificationRequestListener نتیجهٔ null را هم موفق لاگ می‌کند).

**اصلاح:** در `SendNotificationJob::handle` پیش از سهمیه، کلید idempotency (همان قرارداد
`resolveIdempotencyKey`) حل و با پرس‌وجویی هم‌مقیاس با ایندکس یکتا
`uniq_notif_idem_user_channel (idempotency_key, user_id, channel)` بررسی می‌شود؛ ردیف موجود
⇒ بازگشت همان id بدون مصرف سهمیه (لاگ `notification.replay_quota_preserved`). قرارداد
UPSERT (`LAST_INSERT_ID(id)`) دست‌نخورده است؛ رقابت هم‌زمانِ نادر بی‌خطر می‌ماند چون
ایندکس یکتا dedupe نهایی را تضمین می‌کند. مقدار حل‌شده یک‌بار به create هم می‌رسد.

## ۳) FIX-T29-25 — هشدارهای ادمین: کلید زمان‌دار و شمارش صادق

**یافته (متوسط، تأیید):** کلید dedupe اعلان ادمین‌ها فقط hash محتوا بود؛ claim کش ۶۰۰ ثانیه
می‌میرد ولی کلید `idempotency_key` در DB همیشگی است ⇒ هشدارهای متن-ثابت
(HandleRateLimitExceeded، AlertAdminOnCriticalFeatureChange و…) فقط یک‌بار در «عمر سیستم»
ثبت می‌شدند درحالی‌که خروجی جاب با `count($inAppRecords)` آن‌ها را «ارسال‌شده» گزارش می‌کرد.

**اصلاح (دقیقاً پیشنهاد گزارش):**
1. سبد زمانی «ساعت» (`date('YmdH')`) وارد payload کلید شد — متد جدید
   `SendToAdminsNotificationJob::buildClaimKey` (تست‌پذیر، سبد صریح قابل تزریق). کلید claim و
   event_id پیلود FCM هر دو از همان کلید می‌آیند ⇒ پنجرهٔ dedupe پوش با in-app هم‌خوان است.
   کلید build پیش از تزریق event_id فراخوانی می‌شود تا hash خودش را در خودش نگنجاند.
2. شمارش خروجی با `rowCount()` خودِ INSERT — با `ON DUPLICATE KEY UPDATE id = id`
   (بدون تغییر = affected صفر، DSN بدون `MYSQL_ATTR_FOUND_ROWS`) تعداد «ردیف واقعاً
   درج‌شده» گزارش می‌شود، نه تلاش‌شده‌ها.

## ۴) بازبینی مستقل (قانون ۵) — دو مرحله

- **نوبت اول — REJECTED (یک MAJOR یک MINOR):** ① wrapper خصوصی نوع را حذف می‌کرد و
  معافیت سقف ساعت‌انه در مسیر زنده کد مرده بود؛ ② بردار سیل انواع حیاتی بدون کلید
  idempotency. چهار نوت دیگر تأییدی بود (تطابق SQL با ایندکس یکتا، معنای rowCount در
  ماریادبی، ترتیب buildClaimKey/event_id، امضاهای سازگار).
- **نوبت دوم پس از رفع — APPROVED:** هر دو یافته با تست سطح wrapper و کلاه اضطراری
  بسته شد. دو یادداشت غیرمسدودکننده باقی است (پایین، محدودهٔ آگاهانه).

## ۵) رویدادهای محیطی حین تست (قانون ۴)

- **آلودگی کانتینر از هارنس تست:** تست‌های helper، mock سرویس‌ها را در کانتینر جهانی bind
  می‌کردند؛ mock سخت‌گیرِ RateLimiter به گارد ضدتقلب هم می‌رسید و fail-closed دو تست
  Influencer/lottery را می‌شکست. رفع: پاک‌سازی bindingها با `Container::forget` در tearDown
  (هیچ تست دیگری این سه abstract را از کانتینر نمی‌گیرد — پیش از رفع تأیید شد).
- **امتیاز fraud انباشته از اجراهای E2E مرورگری:** سه رویداد `session_anomaly` (+۱۵) برای
  کاربر ۱ حین اجراهای مرورگریِ امروز، امتیاز fraud را به ۴۵ (بالاتر از آستانهٔ limit=۴۰
  `RiskDecisionService`) رسانده بود و عملیات مالی تست را می‌بست. رفع: حذف ردیف‌های
  تست-تولیدِ امروز از `score_events` (دیتابیس تست؛ پنجرهٔ طبیعی decay آن‌ها ۲۴ ساعت است).
  الگوی شناخته‌شده: پس از هر باتری مرورگری سنگین، پیش از سوئیت کامل، این پاکسازی لازم است.

## فایل‌های تغییریافته (۹ فایل)

| فایل | تغییر |
|---|---|
| `app/Services/Notification/NotificationPreferenceService.php` | isCriticalType (delegation قراردادی به مدل دور ۱) |
| `app/Jobs/Notification/SendNotificationJob.php` | FIX-T29-35 پیش‌بررسی replay + FIX-T29-03 معافیت با کلاه اضطراری ۱۰۰/ساعت |
| `app/Services/Notification/NotificationPolicyService.php` | bypass انواع حیاتی در checkRateLimit + پارامتر type در resolveScheduledTime (DND) |
| `app/Services/Notification/NotificationService.php` | عبور نوع از wrapper خصوصی + ارسال نوع در persistSingle و resolveScheduledTime |
| `app/Jobs/Notification/SendToAllNotificationJob.php` | پاس $type به resolveScheduledTime |
| `app/Jobs/Notification/SendToSegmentNotificationJob.php` | پاس $type به resolveScheduledTime |
| `app/Jobs/Notification/SendToAdminsNotificationJob.php` | FIX-T29-25: buildClaimKey سبد ساعت + rowCount صادق + پاس $type |
| `helpers/notifications.php` | معافیت انواع حیاتی از ترانزیت notify_admins |
| `tests/Unit/Services/NotificationLimitsRound2Test.php` | ۱۷ تست / ۲۲ assertion جدید — جدول پایین |

## تست‌ها (قانون ۲)

- **جدول:** `NotificationLimitsRound2Test` — ۱۷ تست / ۲۲ assertion، همه OK:
  کلاه اضطراری انواع حیاتی (مصرف کلید مستقل + بی‌لمسیِ کلید معمولی)؛ بستن حلقهٔ بیمار
  (attempt=false ⇒ null + warning)؛ replay با کلید موجود بدون مصرف سهمیه و با «قفل ترتیب»
  (isCriticalType عمداً بی‌انتظار تا اگر جریان به سهمیه برسد تست بشکند)؛ replay-check بدون
  short-circuit اعلان تازه؛ bypass سقف ساعت‌انه در لایهٔ سیاست + رگرسیون انواع دیگر؛
  DND: معافیت حیاتی، تعویق غیرحیاتی، حفظ urgent، سازگاری امضای سه‌آرگومانی؛
  کلید ادمین: تفاوت بین دو سبد ساعت و ثبات درون سبد؛ rowCount صادق (۲ درج ⇒ ۲،
  تکراری ⇒ ۰) با capture کل idempotency_key در پارامترهای INSERT؛ helper: بی‌ترانزیتی بودن
  انواع حیاتی و برجا بودن سقف ۱۰/دقیقه برای بقیه؛ و تست سطح wrapper برای عبور نوع
  (یافتهٔ بازبینی).
- **رگرسیون گسترده:** سوئیت کامل `tests/Unit` — **۴۲۴۰ تست / ۱۹۲۹۶ assertion، صفر شکست و
  صفر خطا** (۱ skip از پیش‌موجود: pin آرزوشدهٔ bulkCustomSql — مستند R16). دایرهٔ هدفمند
  Services: ۱۶۷۰/۶۲۶۳ سبز.
- **مرورگر (دود):** `browser_notification.js` — ۴ گام سبز، ۰ خطای کنسول JS (تغییرات دور ۲
  بک‌اند است و UI را نمی‌بندد).
- `php -l` روی هر ۹ فایل: پاک.

## نوانس‌ها و محدودهٔ آگاهانه

- پنجرهٔ «۵ در ۶۰ دقیقه» سهمیهٔ معمولی همان‌که هست حفظ شد (استفادهٔ درستِ قرارداد دقیقه)؛
  درمان، استثنای انواع حیاتی بود نه شل‌کردن سقف برای ترافیک عادی.
- یادداشت LOW بازبینی (غیرمسدودکننده): مسیر bulk
  (`PersistBulkInAppNotificationJob:105` → persistSingle) برای انواع حیاتی کلاه اضطراری
  قرینه ندارد — مواجهه با «فهرست گیرندگان صریح bulk» محدود است و با سیاست دور ۱ سازگار؛
  در دور بعدی همراه T29-04/27 (دورهٔ ۴ برنامه) درمان متقارن می‌گیرد.
- یادداشت INFO: برای انواع حیاتی با کلید تازه، در رقابت نادر، attempt کلاه اضطراری حتی اگر
  UPSERT dedupe کند مصرف می‌شود — انحراف حسابداری ناچیز و پذیرفتنی.

## نکتهٔ استقرار

نیازی به مایگریشن/دستور جانبی نیست. کلید Redis جدید کلاه اضطراری از خالی شروع می‌شود؛
تنظیمات و کش `user_prefs:{id}` بی‌تغییرند. پس از استقرار، رفتار معافیت مستقل از کش اعمال
می‌شود (بازگشت‌ها همان قرارداد قبلی را دارند).
