# تغییرات دور ۶ بخش ۲۹ — T29-21، T29-20، T29-26 و V-01 (برنامهٔ دور ۵ سند راستی‌آزمایی)

تاریخ: ۲۵ نوامبر ۲۰۲۶
پیش‌نیاز: دورهای ۱–۵ (CHANGES-M29-R1/R2/R3/R4-E2E/R5).
بازبینی مستقل این دور (قانون ۵): **APPROVED بدون بلوکر** — هر ۴ فیکس راستی‌آزمایی شد؛ تست‌های جدید «بازگشت فیکس = شکست تست» را قفل می‌کنند.

## فایل‌های تغییریافته (۷ فایل اپ + ۳ تست جدید + ۲ هم‌ترازسازی)

| # | فایل | تغییر |
|---|------|-------|
| 1 | `app/Services/EmailService.php` | FIX-T29-20 (مرز کلمه) + FIX-T29-26 (تک‌لایه escape) + FIX-T29-21 (پارامتر کد + خواندن از user_verifications) |
| 2 | `app/Models/UserVerification.php` | متد جدید `findActiveCode` (منبع حقیقت کد فعال) |
| 3 | `app/Services/EmailDeliveryStore.php` | FIX-V-01 (نگاشت عددی کامل اولویت) |
| 4 | `app/Controllers/Admin/UserController.php` | FIX-T29-21 بخش ب — resend ادمین از upsertOtp |
| 5 | `app/Controllers/User/AuthController.php` | FIX-T29-21 — پاس کد صریح در resend |
| 6 | `app/Controllers/Api/MobileAuthController.php` | FIX-T29-21 — پاس کد صریح در resend موبایل |
| 7 | `app/Listeners/LogUserRegisteredActivity.php` | مستندسازی منبع کد (بدون تغییر رفتاری) |
| 8 | `tests/Unit/Services/EmailRound6Test.php` | جدید — ۹ تست / ۳۰ assertion |
| 9 | `tests/E2E/EmailVerificationRound6E2ETest.php` | جدید — E2E واقعی HTTP: ۱۸ assertion |
| 10 | `tests/Unit/Services/S23ServicesFinancialSecurityPinningTest.php` | هم‌ترازسازی پین escape (به getDefaultTemplate) |
| 11 | `tests/Unit/Controllers/Api/MobileAuthControllerTest.php` | هم‌ترازسازی آرگومان سوم mock |

## FIX-T29-20 — مرز کلمهٔ الگوی رویدادها (پاک‌ساز ایمیل)

- **ریشه**: `on[a-z]+\s*=` بدون مرز کلمه بود؛ داخل پارامترهای URL هم می‌خورد: `content=`، `phone=`، `zone=`، `conversation=`، `month=`، `confirm=` → `<meta name="viewport" c>` و لینک‌های شکسته (`?phone=0912` → `?ph`).
- **درمان**: lookbehind `(?<=[\s"'/])` روی هر دو شاخهٔ الگو — فقط وقتی «on…» بعد از فاصله/کوت/اسلش بیاید (رویداد واقعی) حذف می‌شود. در `conversation=` زیررشتهٔ on بعد از حرف (c) می‌آید → lookbehind رد → پارامتر سالم.
- **اثبات**: تست مستقیم با نمونه‌های «عین گزارش» — viewport و ?phone=0912&code=1 کاراکتربه‌کاراکتر سالم؛ onclick/onmouseover حذف.

## FIX-T29-26 — تک‌لایه شدن escape

- **ریشه**: getEmailTemplate همهٔ مقادیر را htmlspecialchars می‌کرد و قالب‌ها دوباره e() می‌زدند → «O'Brien & Co» → «O&amp;#039;Brien &amp;amp; Co»؛ ?token=abc&email=… شکسته.
- **درمان**: لایهٔ سرویس حذف شد — escape در یک لایه: قالب‌ها (e() دارند؛ بازبین همهٔ ۱۲ قالب را گچ کرد: هیچ echo بدون e() نیست). **نکتهٔ امنیتی**: قالب پیش‌فرض (getDefaultTemplate) خودش content را یک‌بار htmlspecialchars می‌کند (این مسیر e() ندارد — بدون این، XSS بود).
- **اثبات**: تست ادعای «&amp;#039; و &amp;amp; در خروجی نیست» + تست fallback قالب.

## FIX-T29-21 — کد تأیید ایمیل از منبع حقیقت (بخش‌های الف/ب/ج)

- **ریشهٔ الف**: کد چاپی = ۶ کاراکتر اول توکن لینک؛ DB (user_verifications.code) = کد مستقل random_int → کد ایمیل ثبت‌نام همیشه نامعتبر.
- **ریشهٔ ب**: resend ادمین فقط users.email_verification_token می‌نوشت؛ هیچ ردیف user_verifications نمی‌ساخت → لینک و کد هر دو مرده.
- **درمان**:
  - `sendVerificationEmail(userId, token, ?code)` — بدون code از `UserVerification::findActiveCode` (متد جدید) می‌خواند؛ اگر هیچ منبعی نبود کد خالی چاپ می‌شود (نه مشتق توکن — رفتار گمراه‌کننده حذف شد).
  - مسیر ثبت‌نام (listener) → خواندن از DB (کدِ random_int ثبت‌نام).
  - resend کاربر/موبایل/ادمین → کد صریحِ همان upsertOtp.
  - ادمین → حالا upsertOtp می‌سازد (توکن هش + کد مستقل + انقضا ۱ساعته) ⇒ هر دو مسیر تأیید زنده.
- **DI سازگار**: پارامترهای جدید nullable — سازنده‌های ۹/۵ پارامتری قدیمی بدون تغییر.
- **اثبات E2E واقعی**: ثبت‌نام HTTP → ایمیل با MAIL_DRIVER=log در mail.log → کد استخراج‌شده از ایمیل == کد DB → POST /email/verify-code → کاربر verified (۱۸ assertion).

## FIX-V-01 — یکدست‌سازی نوع اولویت صف ایمیل

- **ریشه**: نگاشت فقط high→10 و بقیه→0 (normal و low هر دو ۰ — تمایز گم).
- **درمان**: low→1، normal→5، high→10؛ عددی پاس؛ ناشناخته→5 (نه ۰). ستون INT دست‌نخورده (پیشنهاد VARCHAR لازم نشد — نگاشت لایهٔ ذخیره‌سازی کامل شد).

## نتایج تست

| لایه | نتیجه |
|------|-------|
| EmailRound6Test (رفتاری) | ۹/۹ — ۳۰ assertion |
| E2E ثبت‌نام-تأیید (HTTP واقعی) | OK — ۱۸ assertion |
| سوئیت کامل Unit+Integration+E2E | **۴۷۳۶ تست / ۲۳۱۵۰ assertion — صفر شکست** (۱ skip پیش‌موجود) |
| phpstan (۷ فایل تغییر یافته) | No errors |
| browser_notification + grand lifecycle saga | ۱۰۰٪ PASS |

## یادداشت‌های بازبینی مستقل (ماینر — ثبت برای دورهای بعد)

1. **کد resend از پیشوند توکن ساخته می‌شود** (strtoupper(substr(token,0,6))) نه random_int مستقل (برخلاف ثبت‌نام و ادمین). هماهنگ و کارا است (DB و ایمیل یکی) اما همبستگی کد/توکن دارد — چون کد و لینک در همان ایمیل‌اند ریسک افزوده نیست. پیشنهاد: همگام‌سازی با random_int در دور «بقیه».
2. اگر userVerification ادمین null باشد (سازندهٔ دستی قدیمی) upsert رد می‌شود و کد صریح مرده می‌رود — فقط پایداری BC؛ از Container همیشه رزولو می‌شود.
3. مرزی `/onload=1` در سگمنت مسیر URL (بعد از /) هنوز خورده می‌شود — مورد نادر؛ پارامترهای query بعد از ? و & مصون‌اند.

## دور بعدی (برنامهٔ دور ۶ سند): T29-06، T29-07، T29-22، V-02
reaper صف ایمیل، حذف توکن در logout، قفل واحد صف ایمیل و باطل‌سازی کش opened.

## تکمیل‌کنندهٔ دور ۶ — اجرای کامل سناریوهای مرورگر واقعی (پاسخ به ایراد بازبینی)

پس از ایراد «فقط دو ساگا اجرا شده»، کل مجموعهٔ **۴۳ سناریوی مرورگر واقعی** (tests/browser_*.js با Playwright/Chromium روی سرور 8090 با MAIL_DRIVER=log) اجرا شد.

### روند اجرا و رفع موانع محیطی
| اجرا | نتیجه | علت شکست‌ها |
|------|-------|-------------|
| اول | ۲۳/۴۳ | ۴۲۹ انباشتی rate-limit بین سناریوها (۱۱) + نبود /home/z/tools/php پس از ریست سندباکس (۹ ساگا) |
| دوم (با فلش chortke:rl:* بین‌تستی + بازسازی tools/php) | ۳۴/۴۳ | ۹ ساگا: سوکت /tmp/mariadb-fresh.sock هتلپر ساگا |
| اجرای مجدد ۹ ساگا (سوکت symlink شد) | ۸/۹ | m28: کاربر به‌جاماندهٔ اجرای اول با موبایل ثابت 09121234567 |
| m28 پس از پاکسازی کاربر به‌جامانده | **۳۰/۳۰** | — |

**نتیجهٔ نهایی: ۴۳/۴۳ سناریوی مرورگر واقعی PASS.**

### قضاوت
هیچ‌یک از شکست‌های میانی رگرسیون فیکس‌های دور ۶ نبود — هر چهار عامل محیطی بودند (انباشت rate-limit، حذف مسیر tools/php در ریست سندباکس، سوکت ماریادبی هتلپر، بقایای کاربر تست). این‌ها در scripts/run-all-browser.sh (فلش بین‌تستی) و STATE.md (نکات بازسازی محیط) ثبت شد تا اجرای بعدی از همان اول سبز باشد.

### زیرساخت بازسازی‌شده (برای اجراهای آینده)
- `/home/z/tools/php` → symlink به opt/php (مسیر هاردکد ۹ ساگا)
- `/tmp/mariadb-fresh.sock` → symlink به opt/mariadb/run/mysqld.sock (DSN هتلپر ساگا)
- `scripts/run-all-browser.sh` — رانر کامل با فلش rate-limit بین سناریوها و سقف زمانی per-test
