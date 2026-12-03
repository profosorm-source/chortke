# CHANGES — دور ۱ اصلاح بخش ۲۹ (T29-01 و T29-02)

پروژه: چرتکه · نسخهٔ مبنا: کامیت `59d2559` (chortke.zip با md5 `c8f3f0ef`) · تاریخ: ۲۴ نوامبر ۲۰۲۶
پیش‌نیاز: سند راستی‌آزمایی بخش ۲۹ (`Chortke_Module29_Verification_FA.docx`) — هر دو یافته «تأیید» بودند.

---

## ۱) FIX-T29-01 — ایمیل‌های تراکنشی حیاتی از گیت ترجیحات عبور می‌کنند

**یافته (شدت بالا):** `EmailService::enqueue` پیش از صف‌کردن، ترجیحات کاربر را برای
`email/system` می‌سنجید؛ بنابراین کاربری که آن را خاموش کرده بود، لینک بازیابی رمز عبور و
هشدار قفل حساب را هم دریافت نمی‌کرد — یعنی انصراف از گیت = انصراف از دسترسی به حساب.

**اصلاح:**
- `enqueue()` پارامتر انتهایی `bool $critical = false` گرفت (سازگار با همهٔ فراخوان‌های فعلی).
- با `critical=true` گیت ترجیحات دور زده می‌شود و عبور با رویداد
  `email.enqueue.critical_bypass` (شامل user_id و موضوع) در لاگ حسابرسی ثبت می‌گردد.
- دو فراخوان حیاتی فلگ را پاس می‌دهند: `sendPasswordResetEmail` و `sendAccountLockedAlert`.
- سایر ایمیل‌ها (خوش‌آمد، KYC، واریز، برداشت، قرعه‌کشی، تیکت) رفتار قبلی را دارند
  (critical پیش‌فرض false) — مطابق دامنهٔ تعیین‌شدهٔ دور ۱.

## ۲) FIX-T29-02 — انواع حیاتی غیرقابل‌خاموش‌شدن

**یافته (شدت بالا):** کاربر (یا مهاجم با نشست) می‌توانست هشدارهای امنیتی را در همهٔ کانال‌ها
خاموش کند؛ `NotificationPolicyService` هیچ استثنایی برای انواع حیاتی نداشت.

**اصلاح (سه لایه):**
1. **سمت خواندن (نقطهٔ فشار):** `NotificationPreference`
   - ثابت `CRITICAL_TYPES = ['security', 'withdrawal', 'kyc']` + `isCriticalType()`/`getCriticalTypes()`.
   - در `isChannelEnabledForPreference` پس از نرمال‌سازی نوع، انواع حیاتی همیشه `true`
     برمی‌گردند — مستقل از کلید master و سوییچ ریز کانال. نام‌های مستعار
     (`login/alert/fraud` → security و `identity/verification` → kyc و `withdraw` → withdrawal)
     خودکار پوشش داده می‌شوند.
   - همهٔ مسیرهای تصمیم (isInAppEnabled/isPushEnabled/isSmsEnabled/isEmailEnabled/
     isNotificationEnabled/getEnabledChannelsForType/canSendInApp/canSendPush/
     getAllowedChannels و سه job همگانی) از همین نقطه می‌گذرند — در بازبینی مستقل تأیید شد.
2. **سمت نوشتن:** `NotificationPreferenceService::updatePreferences` فیلدهای
   `{channel}_{criticalType}` را که کلاینت ارسال کرده، به‌اجبار ۱ ذخیره می‌کند؛
   فیلدهای ارسال‌نشده دست‌نخورده می‌مانند.
3. **صادق‌سازی UI:** در `views/user/notifications/preferences.php` سلول‌های انواع حیاتی
   قفل‌شده (`data-critical="1"`، checked+disabled، برچسب «🔒 همیشه فعال») رندر می‌شوند و
   زیر کلیدهای master توضیح سیاست اضافه شد. در JS، `applyChannelState` این ورودی‌ها را
   هرگز unlock نمی‌کند و حلقهٔ بج‌آپدیت آن‌ها را مستثنا کرده است. payload ساز JS
   (querySelectorAll روی checkbox ها) فیلدهای قفل‌شده را هم با مقدار ۱ می‌فرستد.

**محدودهٔ آگاهانه (خارج از دور ۱):** تعویق DND برای انواع حیاتی (T29-03) و اسکیپ
۶۰ ثانیه‌ای ادمین‌ها در همین دور اصلاح نمی‌شوند — تعویق، «حذف» نیست و در دور ۲ درمان می‌شود.

---

## ۳) FIX-T29-PIN — تعمیر سه تست pin معیوب (قانون ۴ — رفع جداگانهٔ باگ بی‌ربط)

در اجرای سوئیت کامل Unit، سه تست pin به‌دلیل آپلود ۲۳ نوامبر می‌شکستند: اسناد
`CHANGES-N22FIX-fa.md`، `CHANGES-M22-MED-fa.md` و `FIXES-MANIFEST.txt` از ریشهٔ پروژه
به `docs/` منتقل شده‌اند ولی سه تست همچنان مسیر ریشه را می‌خواندند
(`file_get_contents` → "No such file or directory" و یک assert file_exists).

| فایل تست | اصلاح | نتیجه پس از رفع |
|---|---|---|
| `tests/Unit/Pin/R52M2225PinningTest.php` | مسیر به `docs/CHANGES-N22FIX-fa.md` | OK (۲۲ تست) |
| `tests/Unit/Pin/V22ResidualsPinningTest.php` | مسیر به `docs/CHANGES-M22-MED-fa.md` | OK (۸ تست) |
| `tests/Unit/Pin/CosmetPinningTest.php` | مسیر به `docs/FIXES-MANIFEST.txt` | OK (۳۳ تست) |

این سه مورد با T29 بی‌ربط‌اند و صرفاً «جابه‌جایی سند در آپلود بالادستی» را در تست‌ها
همگام می‌کنند؛ محتوای pinها دست نخورده باقی مانده است.

## ۴) FIX-T29-ASSETS — رفع ۴۰۴های asset برند یافت‌شده در لایهٔ مرورگری (قانون ۴ — از پیش‌موجود)

پایش کنسول JS در تست مرورگری Playwright (`tests/browser_notification.js`) روی صفحات
لاگین/داشبورد/اعلان‌ها/ترجیحات، **۱۴ خطای HTTP 404** نشان داد: قالب‌ها و پیش‌فرض‌های
`SettingsCatalog` به فایل‌های برندی ارجاع می‌دهند که هرگز در ریپو آپلود نشده بودند
(لوگوها پس از آپلود ادمین به‌صورت مشتق تولید می‌شوند، ولی نسخهٔ اولیه غایب بود):

| مسیر گم‌شده | مصرف‌کننده |
|---|---|
| `public/assets/images/logo.png` | پیش‌فرض `site_logo` — site_logo_full |
| `public/assets/images/logo-icon.png` | پیش‌فرض `site_logo_footer` |
| `public/assets/images/logo-icon-180.png` | پیش‌فرض `site_favicon_apple` |
| `public/assets/images/favicon.png` | پیش‌فرض `site_favicon` |
| `public/images/pwa-icon-{192,512}.png` و `pwa-icon-maskable-{192,512}.png` | `public/manifest.json` |

دو فایل موجود نیز **استاب خراب ۱×۱ پیکسل** بودند: `public/images/logo-dark.png`
(لوگوی صفحهٔ `views/pages/about.php` → نامرئی) و `public/images/favicon.png`.

**اصلاح:** تولید ۱۰ فایل PNG شفاف با نشان هندسی «چرتکه» (قاب گردگوشه + سه میله +
مهره‌های ۲/۳/۴) با پالت خود سایت (`#00bcd4`، `#4FC3F7`، `#075E68`) و وردمارک فارسی
«چرتکه» (رندر با raqm — بدون گلیف گمشده)؛ نسخهٔ `logo-dark` با رنگ متن روشن برای
زمینهٔ تیره و نسخه‌های maskable با زمینهٔ پر در ناحیهٔ امن PWA. هیچ تغییری در کد
اپلیکیشن لازم نشد — مسیرها همان انتظار سیستم‌اند.

**تأیید:** هر ۱۰ نشانی → HTTP 200؛ اجرای مجدد `browser_notification.js`: خطای کنسول JS
**از ۱۴ به ۰**؛ اجرای مجدد `browser_grand_lifecycle_saga.js`: همچنان 100% PASS.

## ۵) FIX-E2E-VITRINE-URL — نشانی نادرست در saga حیات کامل (قانون ۴ — باگ خودِ تست)

گام ۶ saga به `/vitrine/create` می‌رفت که چنین مسیری در `routes/missing.php` وجود
ندارد (مسیرهای واقعی: `/vitrine/sell/create` → `VitrineController::create` و
`/vitrine/wanted/create` → `createWanted`) و ۴۰۴ می‌گرفت. نشانی به `/vitrine/sell/create`
اصلاح شد؛ باگ در تست بود نه اپ — هیچ فایل اپلیکیشنی تغییر نکرد.

## فایل‌های تغییریافته (۲۰ فایل)

| فایل | تغییر |
|---|---|
| `app/Models/NotificationPreference.php` | CRITICAL_TYPES + isCriticalType/getCriticalTypes + force-on در isChannelEnabledForPreference |
| `app/Services/Notification/NotificationPreferenceService.php` | نرمال‌سازی سمت نوشتن در updatePreferences |
| `app/Services/EmailService.php` | پارامتر critical + دورزدن گیت با لاگ حسابرسی + دو فراخوان حیاتی |
| `views/user/notifications/preferences.php` | قفل سوییچ‌های حیاتی + یادداشت سیاست زیر کلیدهای master |
| `public/assets/js/views/usernotificationspreferences.js` | عدم unlock و عدم بازنویسی بج انواع حیاتی |
| `tests/Unit/Services/NotificationCriticalTypesTest.php` | ۹ تست جدید (۴۰ assertion) — جدول پایین |
| `tests/Unit/Pin/R52M2225PinningTest.php` | FIX-T29-PIN: مسیر سند → docs/ |
| `tests/Unit/Pin/V22ResidualsPinningTest.php` | FIX-T29-PIN: مسیر سند → docs/ |
| `tests/Unit/Pin/CosmetPinningTest.php` | FIX-T29-PIN: مسیر مانیفست → docs/ |
| `public/assets/images/logo.png` | FIX-T29-ASSETS: بنر کامل برند ۳۲۹×۹۶ شفاف (جدید) |
| `public/assets/images/logo-icon.png` | FIX-T29-ASSETS: نشان مربعی ۲۵۶×۲۵۶ (جدید) |
| `public/assets/images/logo-icon-180.png` | FIX-T29-ASSETS: آیکون اپل ۱۸۰×۱۸۰ (جدید) |
| `public/assets/images/favicon.png` | FIX-T29-ASSETS: فاوآیکون ۶۴×۶۴ (جدید) |
| `public/images/pwa-icon-192.png` | FIX-T29-ASSETS: آیکون PWA (جدید) |
| `public/images/pwa-icon-512.png` | FIX-T29-ASSETS: آیکون PWA (جدید) |
| `public/images/pwa-icon-maskable-192.png` | FIX-T29-ASSETS: آیکون maskable با زمینهٔ پر (جدید) |
| `public/images/pwa-icon-maskable-512.png` | FIX-T29-ASSETS: آیکون maskable با زمینهٔ پر (جدید) |
| `public/images/logo-dark.png` | FIX-T29-ASSETS: جایگزینی استاب ۱×۱ با بنر زمینهٔ تیره |
| `public/images/favicon.png` | FIX-T29-ASSETS: جایگزینی استاب ۱×۱ با فاوآیکون واقعی |
| `tests/browser_grand_lifecycle_saga.js` | FIX-E2E-VITRINE-URL: `/vitrine/create` → `/vitrine/sell/create` |

## تست‌ها (قانون ۲)

- **جدید:** `NotificationCriticalTypesTest` — ۹ تست / ۴۰ assertion، همه OK:
  ۱) انواع حیاتی در هر ۴ کانال با همهٔ سوییچ‌های خاموش فعال می‌مانند؛
  ۲) نام‌های مستعار حیاتی پوشش داده می‌شوند؛
  ۳) رگرسیون: انواع غیرحیاتی (system/marketing/task) همچنان از ترجیحات کاربر پیروی می‌کنند؛
  ۴) `getEnabledChannelsForType` برای نوع حیاتی هر ۴ کانال را می‌دهد؛
  ۵) قرارداد helpers؛
  ۶) نرمال‌سازی سمت نوشتن (فیلد حیاتی ارسالی اجباراً ۱، غیرحیاتی دست‌نخورده)؛
  ۷) دورزدن گیت در مسیر critical اثبات می‌شود (mock سخت‌گیر بدون انتظار برای گیت) + لاگ حسابرسی؛
  ۸) رگرسیون: مسیر non-critical همچنان skip می‌شود؛
  ۹) سناریوی کامل بازیابی رمز برای کاربری که ایمیل را خاموش کرده — ایمیل صف می‌شود.
- **رگرسیون گسترده:** سوئیت کامل `tests/Unit` و فایل‌های حساس
  (`S5LowFindingsRegressionTest`، `S24ServicesPlatformSecurityPinningTest`،
  `AllSupportAndMessagingModulesBehaviorTest` و ۱۷ فایل اعلان/ایمیل) — نتیجه در پیام نهایی گزارش می‌شود.
- **لایهٔ مرورگری (Playwright 1.61.1 + کرومیوم):** `browser_notification.js` — هر ۴ گام
  سبز و **۰ خطای کنسول JS** (پیش از FIX-T29-ASSETS: ۱۴ خطای 404)؛
  `browser_grand_lifecycle_saga.js` — **100% PASS** (پس از FIX-E2E-VITRINE-URL بدون
  خطای 404)؛ بلوک‌های اعلان spec بزرگ (`A7`، `NAT1`، `NAT2`، `NAT3`) — پاس.
  دو مورد `NAT4`/`NAT10` خارج از این زیپ در محیط سندباکس در مرحلهٔ لاگین شکست می‌خورند:
  فرض دیتابیس ایزولهٔ E2E (کاربر DB `chortke`) در این محیط برقرار نیست و ریست
  risk-counter بی‌اثر است — محیطی، نه رگرسیون؛ تست نوشتنِ مسیر فیکس (A7/NAT2) پاس است.
- Smoke محیطی: `health=ok`، صفحهٔ اصلی HTTP 200.

## بازبینی مستقل (قانون ۵)

ایجنت بازبین مستقل، شش محور (کامل بودن گیت‌ها، نبود مسیر bypass در نوشتن، سازگاری
فراخوان‌های enqueue، هم‌خوانی JS/UI، انضباط دامنه، کیفیت تست) را با diff در برابر
نسخهٔ مبنا بررسی کرد — حکم نهایی: **APPROVED** بدون تغییر الزامی.

## نکتهٔ استقرار

نیازی به مایگریشن/دستور جانبی نیست؛ تغییرات فقط کد اپلیکیشن + یک فایل تست است.
کش `user_prefs:{id}` (TTL ۵ دقیقه) پس از استقرار طبیعی منقضی می‌شود و رفتار جدید
سمت خواندن مستقل از مقدار کش اعمال می‌گردد.
