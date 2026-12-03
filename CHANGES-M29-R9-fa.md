# تغییرات دور ۹ بخش ۲۹ — T29-10 (پاداش آگهی) + T29-11 (ارسال همگانی ادمین)

## ۱) FIX-T29-10a — سه گیت سروری برای پاداش shown/opened
| فایل | تغییر |
|---|---|
| `app/Controllers/User/NotificationController.php` | متد `isServerVerifiedAdEngagement`: G1 تحویلِ ثبت‌شده (ردیف deliver در ad_delivery_events همان (ad,user) — از `Notification::lastNotificationAdDeliveredAt`)، G2 پنجرهٔ ۷۲ ساعت پس از تحویل، G3 سقف نرخ روزانهٔ per-user (`ads.engagement_daily_cap` پیش‌فرض ۵۰، کش Redis). fail-closed مالی در خطای زیرساخت. eventShown/eventOpened هر دو گیت را شرط کردند. |
| `app/Models/Notification.php` | متد `lastNotificationAdDeliveredAt` (SQL در مدل — قرارداد NoRawSql)؛ fail-closed. |
| `app/Services/Notification/NotificationService.php` | bridge به مدل. |

## ۲) FIX-T29-10b — پاسخ شفاف
هر دو endpoint پاسخ `server_verified` را می‌دهند (true یعنی پاداش گرفته/قابل‌گرفتن؛ false یعنی گیت سروری رد کرد).

## ۳) FIX-T29-11b — تأیید دوم broadcast امنیتی
`Admin/NotificationController::send` — target=all/segment با type=security فقط با `confirm_security=1`؛ فرم `views/admin/notifications/send.php` چک‌باکس هشدار + toggle JS (`notificationssend.js`).

## ۴) FIX-T29-11c — allowlist دامنه
`NotificationUrlSanitizer::allowedDomains` — env `NOTIFICATION_ALLOWED_DOMAINS` + دامنهٔ خودِ پلتفرم (APP_URL/APP_ALLOWED_HOSTS)؛ مطلق بیرون allowlist → null.

## ۵) FIX-T29-11d — sanitizer واحد
`app/Services/Notification/NotificationUrlSanitizer.php` — قرارداد واحد؛ چهار sanitizeUrl خصوصی در SendNotificationJob/SendToSegment/SendToAdmins/SendToAll به wrapper نازک آن مهاجرت (مسیر نسبی مجاز، javascript:/data: رد، C0/C1 رد، مطلق با allowlist).

## ۶) FIX-T29-11e — click خارجی با صفحهٔ هشدار
click() برای action_url مطلقِ allowlist-نشده → `GET /redirect/notice?to=…` (روت جدید `$auth`) — view `views/user/notifications/redirect-notice.php` مقصد را شفاف نشان می‌دهد؛ ادامه فقط با کلیک صریح (بدون متا-رفرش).

## ۷) تست‌ها
- `tests/Unit/Services/NotificationUrlSanitizerRound9Test.php` — ۷/۷ (نسبی مجاز، javascript رد، allowlist، زیردامنه/لوک‌الایک، isExternalUntrusted، C0/C1).
- `tests/Unit/Services/AdEngagementServerVerifyRound9Test.php` — ۳/۱۵ پین سورس (سیم‌کشی گیت در هر دو مسیر + شاخه‌های سه‌گانه + SQL در مدل).
- هم‌ترازسازی: S17 (نسبی مجاز — قرارداد واحد؛ allowlist example.com)، S18 (allowlist env در setUp/tearDown)، .env rotation flip (V1 تازه/V2=legacy/CURRENT=v1) پس از بازیافت سندباکس.
- phpstan روی ۸ فایل تغییریافته: **No errors**.
- سوئیت کامل: **۴۷۷۱ تست / ۲۳۲۳۵ assertion / صفر شکست** (۱ skip پیش‌موجود).

## ۸) ساگای چندوجهی مرورگر واقعی — ۲۱/۲۱
`tests/browser_r9_engagement_security_saga.js` — ۵ طرف (کاربر/ادمین مرورگر، سرویس‌ها، DB، Redis):
S0 ثبت‌نام؛ S1 shown بدون تحویل ⇒ server_verified=false؛ S2 با deliver ⇒ true؛ S3 سقف نرخ ⇒ false؛ S4 click فیشینگ ⇒ /redirect/notice + مقصد شفاف + دکمهٔ صریح؛ S5 broadcast امنیتی بدون تیک ⇒ خطای تأیید دوم (ادمین واقعی)؛ S6 sanitizer CLI (NULL فیشینگ/نسبی مجاز/javascript رد)؛ S7 رگرسیون UI.

## ۹) دود مرورگر
browser_notification 1/1؛ grand lifecycle saga **100% PASS**.

## ۱۰) نکات بازیافت محیط (نشست ۱۶)
سندباکس بازیافت شد: سرویس‌ها (Redis/MariaDB/Web) باز‌راه‌اندازی، vendor با composer از کش، .env بازسازی از example با APP_KEY/secrets/APP_BASE_PATH=/chortke و قرارداد rotation flip. STATE به‌روز شد.
