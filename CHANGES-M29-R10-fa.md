# تغییرات دور ۱۰ بخش ۲۹ — T29-12 (مدل Notification) + T29-13 (ترجیحات و انواع)

## ۱) FIX-T29-12a — ستون‌های image_url/group_key واقعی شدند
مایگریشن `2026_11_26_0001_notification_r10_columns.sql` (+ایندکس `idx_notifications_user_group`)، بازگشت به fillable و INSERT مدل `create()`، عبور `group_key` در `persistInAppNotification` و `SendNotificationJob`؛ درج `group_key` هویت blast در `SendToAll/SendToSegment/SendToAdmins` (گروه‌بندی UI اکنون کار می‌کند — FIX-X219 منسوخ).

## ۲) FIX-T29-12b — فیلتر polling
`getNewNotificationsAfterId`: `AND is_deleted = 0 AND is_archived = 0` — اعلان حذف‌شده/بایگانی‌شده در polling دوباره ظاهر نمی‌شود.

## ۳) FIX-T29-12c — پیمایش پایدار (keyset)
`getActiveUsersIdsInBatches` و `chunkUsersBySegment`: OFFSET حذف، `id > cursor ORDER BY id` — بدون جاافتادن/تکرار گیرنده در broadcast.

## ۴) FIX-T29-12d — شکست واقعی، نه «ارسال‌شده»
ستون جدید `send_failed_at`؛ `markStaleScheduledAsFailed` دیگر sent_at/بایگانی جعلی نمی‌گذارد؛ `getPendingScheduled` ردیف‌های شکست‌خورده را اسکن نمی‌کند.

## ۵) FIX-T29-12e — حفاظت cleanup + ایدمپوتنسی bulk
`NotificationCleanupJob`: انواع `security/deposit/withdrawal` از DELETE سخت معاف (حذف نرمِ دسته‌ای با LIMIT) — سابقهٔ مالی/امنیتی می‌ماند. `NotificationService::sendBulk` هنگام نبودِ prefix خودش هویت یکتا می‌سازد؛ `PersistBulkInAppNotificationJob` برای payloadهای legacy کلید قطعی از محتوا می‌سازد — retry دیگر اعلان تکراری نمی‌سازد.

## ۶) FIX-T29-13a — نگاشت marketing صریح + fail-closed
`NotificationPreference::normalizeType`: جدول alias صریح (promo/campaign/ad/vitrine/newsletter/offer → marketing؛ dispute/submission/rating → task) + نگاشت از پیشوند کلید مرکب (`vitrine_new_listing` → marketing). `SendFromTemplateNotificationJob`: پیشوندهای واقعی پروژه + پیش‌فرض ناشناخته → `marketing` (نه system) — opt-out بازاریابی دیگر دور زده نمی‌شود.

## ۷) FIX-T29-13b — updateForUser با تضمین ردیف
`getOrCreate` پیش از UPDATE — کاربر بدون ردیفِ ترجیح، «ذخیره شد» جعلی نمی‌گیرد.

## ۸) FIX-T29-13c — fallback کش خراب
`getPreferences`: JSON خراب/غیر-آبجکت در کش = miss (لاگ + forget + بازنویشی سالم) — دیگر استثنا نمی‌پرتاب.

## ۹) FIX-T29-13d — DND درست
`getNextDndEndTime` پنجره را در timezone «کاربر» می‌بیند و به زمان سرور (scheduled_at) برمی‌گرداند؛ ساعت نامعتبر → InvalidArgumentException صریح + کنترلر 422 با پیام (نه سقوط بی‌صدا به 23:00/07:00).

## ۱۰) تست‌ها
- `NotificationModelRound10Test` — ۹ تست/۴۱ assertion (پایداری ستون‌ها، گروه‌بندی، فیلتر polling، پوشش کامل keyset ۱۲ کاربر/chunk=5، پین سورس، شکست واقعی، حفاظت cleanup، ایدمپوتنسی PersistBulk، prefix یکتای sendBulk).
- `NotificationPreferenceRound10Test` — ۷ تست/۳۸ assertion (گیت marketing برای aliasها، نگاشت task، getOrCreate، ترمیم کش خراب، DND توکیویی، رد ساعت نامعتبر، پین نگاشت قالب).
- هم‌ترازسازی: S16 (SELECT پیش از UPDATE)، S25 pin، NotificationLimitsRound2 (پین اندیسی → شمارش عضویت)، M28R64 (لیترال 5000)، rotation .env پس از بازیافت سندباکس.
- phpstan روی ۱۲ فایل: **No errors**. سوئیت کامل: **۴۷۸۷ تست / ۲۳۳۱۴ assertion / صفر شکست** (۱ skip پیش‌موجود).

## ۱۱) ساگای مرورگر واقعی — ۲۹/۲۹
`tests/browser_r10_notification_prefs_saga.js` (۵ طرف: کاربر/ادمین/DB/کش/سرویس): S0 ثبت‌نام+ورود+baseline؛ S1 poll فقط اعلان زنده (حذف/بایگانی فیلتر)؛ S2 حذف از UI → عدم بازگشت در poll؛ S3 ذخیرهٔ DND + رد 422 ساعت نامعتبر + همگامی فرم؛ S4 گیت marketing end-to-end (opt-out پیش‌فرض → suppressed؛ opt-in → می‌رسد) با ادمین واقعی؛ S5 رگرسیون.

## ۱۲) نکات بازیافت محیط (نشست ۱۷)
سندباکس بازیافت شد: rsync سورس کامل، Redis/MariaDB/Web باز‌راه‌اندازی، composer install از کش، .env بازسازی (rotation-flip + APP_BASE_PATH=/chortke + DB chortk + MAIL=log). صف‌های کهنه پاک شد (قرارداد Preflight). STATE به‌روز شد.
