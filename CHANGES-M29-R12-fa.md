# گزارش تغییرات دور ۱۲ — باقیمانده‌های سند بازبینی بخش ۲۹ (T29-16 تا T29-19)

پروژه: Chortke · تاریخ: ۲۶ نوامبر ۲۰۲۶ · روش معمول: تست‌های واحد هم‌نشانگر + فیکس با نشانگر 🛡️/🧹 + ساگای مرورگری ماتریسی «محور × ذهنیت» + سوئیت کامل صفر-شکست

## ۱) T29-16 — لاگ/هشدارها (متوسط)
- **16a — PII در لاگ listener**: `NotificationRequestListener` در مسیر استثنا کل `$event` (title/message/متغیرها) را در لاگ خطا می‌ریخت؛ حالا فقط `event_type` (نوع رویداد، نه محتوا) ثبت می‌شود. اثبات در ساگا: تیکت واقعی با نشانگر یکتای PII → صفر ردپا در لاگ‌های عملیاتی.
- **16b — محتوای کاربر به کانال‌های عملیاتی**: `LogChannel::send` عنوان/متن اعلان کاربر را مستقیم به `sendAlert` (تلگرام/ایمیل/وب‌هوک) می‌فرستاد؛ حالا فقط خلاصهٔ عملیاتیِ بدون محتوا (نوع + شناسهٔ کاربر) می‌رود — خودِ اعلان در DB ثبت می‌ماند.
- **16c — SMS هشدار قابل‌اقدام**: هشدارِ «کانال پیاده‌سازی نشده» حالا راهنمای عملیاتی دارد (غیرفعال‌سازی یا مهاجرت به تلگرام/ایمیل/وب‌هوک)؛ شکست همچنان دیدنی است (FIX-P3-ADP-109).
- **16d — mail() خام حذف شد**: ایمیل هشدار از خط لولهٔ واحد `EmailService::sendDirect` می‌رود (درایور پیکربندی‌شدهٔ MAIL_DRIVER، From از `config('mail.from')`، ارسال SMTP واقعی) — نه `mail()` با From هاردکد `noreply@chortke.com`.
- **16e — عنوان پیش‌فرض تایپ‌محور**: helper `notify()` برای هر نوعی «هشدار امنیتی» می‌گذاشت؛ حالا نقشهٔ تایپ→عنوان (واریز/برداشت/تیکت/KYC/...) با fallback «اعلان سیستمی» — عنوان صریح کاربر همچنان برنده است.

## ۲) T29-17 — قالب‌ها و تحلیل‌ها (پایین)
- **17a — کلید کش engaged با limit**: `top_engaged:{days}` برای همهٔ limitها یکی بود (اولین فراخوانِ کوچک نتیجه را قفل می‌کرد)؛ حالا `top_engaged:{days}:{limit}` (و قرینهٔ least).
- **17b — getPendingScheduled**: ردیف‌های آرشیوشده دیگر برای ارسال زمان‌بندی‌شده «زنده» نمی‌شوند (`is_archived = 0`).
- **17c — recordClick**: کلیکِ اعلان حذف‌شده دیگر ثبت نمی‌شود (CTR آگهی از رویدادهای stale پاک شد).
- **17d — getByType**: اعلان زمان‌بندی‌شدهٔ آینده تا رسیدن زمانش مخفی است (`scheduled_at IS NULL OR scheduled_at <= NOW()`).
- **17e — تجمیع روزانه ایندکس‌پسند**: `DATE(created_at) = ?` (بی‌اثرکنندهٔ ایندکس — full scan روزانه) → بازهٔ نیمه‌باز `created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)`.
- **17f — dispatch تکی دور نمی‌ریزد**: `actionText` به `data['action_text']` merge می‌شود (حامل قراردادی کانال‌ها) و `priority` در `data['priority']` + ردپای لاگ `notif.single_dispatch`؛ قرارداد `data=null` حفظ شد (پین تست‌های یکپارچگی).
- **17g — کد مرده حذف شد**: `EmailService::sendWithdrawalConfirmation` (صفر فراخوان در کل مخزن — اعلان برداشت از مسیر واحد WithdrawalApprovedEvent می‌رود) با تصمیم مستند 🧹 حذف شد.
- **تأییدنشده‌های سند (بررسی‌شده بدون تغییر)**: `recordOpened` کش unread را از دور ۷ باطل می‌کند (FIX-V-02 ✓)؛ API احراز هویت توکنی است و SessionMiddleware در مسیر API ثبت نشده → قفل سشن در long-plood موضوعیت ندارد؛ fallback قالب ناشناخته → قالب system پاس‌گرو (title/message واقعی جایگزین می‌شوند، نه متن خام).

## ۳) T29-18 — باگ‌های UI ادمین (پایین)
- **18a — delete واقعی**: مسیر `POST /admin/notifications/delete/{id}` + `AdminNotificationController::delete` (softDelete مالکیت‌محور با admin_id، 404 برای ناموجود/غیرمالک) + `window.deleteNotification` واقعی در ویو (POST به مسیر زنده + حذف آیتم از DOM + پیام) — از دور ۸-b به بعد دکمهٔ حذف پیام «پیاده‌سازی نشده» می‌داد.
- **18b — فیلتر بدون SyntaxError**: `.badge:contains(...)` (انتخابگر jQuery-فقط — `querySelector` استثنا می‌داد و «اعمال فیلتر» اصلاً کار نمی‌کرد) → مقایسهٔ مستقیم با `item.dataset.type` (ویو حالا `data-type` واقعی روی آیتم می‌گذارد — badge ها «برچسب فارسی» هستند نه کلید نوع).
- **18c — شمارش واقعی**: `MarkAllAsReadCountNotificationJob` همیشه `۱` برمی‌گرداند؛ حالا `Tracker::markAllAsReadCount` (UPDATE + شمارش واقعی + تازه‌سازی کش unread) — کاربر برای N اعلان «N خوانده شد» می‌بیند. به‌علاوه markAllAsRead/markAllAsReadCount فقط اعلان‌های «قابل‌دیدن» را می‌سوزانند (اعلان آیندهٔ نامرئی pre-burn نمی‌شود — هم‌ارز دید 17d).
- **18d — markAsRead idempotent**: رویداد دوباره روی اعلان از-قبل-خوانده rowCount=0 → false → «خطا» در UI بود؛ حالا «از قبل خوانده‌شده» = موفقِ بی‌اثر، فقط ناموجود/متعلق به دیگری false.

## ۴) T29-19 — کد تکراری و جزئیات عملیاتی (پایین)
- **19a — استخراج موتور مشترک blast**: ۱۱ متد مشترک SendToAll/SendToSegment (~۳۰۰ خط تکرار؛ ۶ متد حرف‌به‌حرف یکسان، بقیه فقط در نام رویداد لاگ متفاوت) → `app/Jobs/Notification/Support/BlastBatchSupport.php` با پارامتر scope (`all`/`segment`) برای نام‌های رویداد/کلیدها. هر دو job فقط `handle` + کوئری اختصاصی خود را نگه می‌دارند؛ delegate نازک `sanitizeUrl` برای پین رفلکشن امنیتی حفظ شد. رفتار قراردادی (claim/cursor/idempotency/لاگ‌ها) بی‌تغییر — دودی: ارسال واقعی ALL=۲۰۲ / SEGMENT=۲۰۲ کاربر.
- **19b — منبع واحد batch**: `feature_config('cron_email_batch_size', 'rollout_percentage', 20)` (نام فیچر غلط — همیشه پیش‌فرض برمی‌گشت) → `config('email.queue_batch_size')` (هر دو فراخوان: Kernel `email_queue` + storage/cron/email_queue.php).
- **19c — بستن TOCTOU وب‌هوک/تلگرام**: بعد از `isExternalUrlSafe` (resolve پیش از اتصال)، cURL دوباره resolve می‌کرد (پنجرهٔ DNS rebinding)؛ حالا `CURLOPT_RESOLVE` با `externalUrlResolveOption` (همان الگوی FIX-M2M11 در GoogleJwtVerifier/Payment/Captcha) IPهای عمومیِ لحظهٔ اعتبارسنجی را برای همین اتصال پین می‌کند — هم وب‌هوک هم تلگرام.
- **19d — email_queue_cron.php ساخته نشد (تصمیم مستند)**: ارجاع worklog کهنه است؛ تصمیم مستند M22-CLOSE (حذف دوقلوی cron — پین M22ClosePinningTest) حاکم است و مرجع واحد `storage/cron/email_queue.php` می‌ماند.

## ۵) تست‌ها (همه سبز)
- **تست واحد جدید**: `tests/Unit/Services/NotificationRound12Test.php` — ۱۴ تست / ۲۹ assertion (۱۶a بدون dump، 16b بدون محتوا، 16e عنوان تایپ‌محور، 17a کلید کش با limit، 17b/c/d/e قراردادهای SQL، 17f حمل actionText/priority، 17g حذف کد مرده، 18c شمارش واقعی + کش، 18d سه سناریوی idempotent، 19a scope نامعتبر).
- **پین‌ها/تست‌های موجود هم‌تراز شدند** (رفتار عمداً تغییر کرده، نه پسرفت): ChannelsTest (قرارداد خلاصهٔ ضدعفونی‌شده)، S17 رفلکشن (delegate نازک)، IdentityRound3 (سورس موتور مشترک)، CosmetPinning c_24 (منبع config جدید)، S23 (۹ فراخوان قالب پس از حذف کد مرده)، ModelTest markAsRead (قرارداد idempotent).
- **ساگای مرورگری ماتریسی**: `tests/browser_r12_round12_saga.js` — **۳۶/۳۶ سبز**؛ محورها A16/A17/A18/A19 × ذهنیت‌های P1 کاربر عادی (اعلان آینده مخفی، خواندنِ دوباره بدون خطا، شمارش واقعی «۴»، عنوان «وضعیت واریز») / P2 مهاجم (نشت صفر نشانگر PII در لاگ‌های عملیاتی از فرم تیکت واقعی، mark-read اعلان قربانی رد می‌شود و ردیفش دست‌نخورده می‌ماند) / P3 ادمین (فیلتر نوع واقعی بدون SyntaxError و پنهان‌سازی صحیح، حذف واقعی از DOM+DB از طریق `window.deleteNotification` زنده، مالکیت‌محوری حذف، mark-read دوباره موفق، broadcast واقعی از فرم با confirmAction به ۲۱۵ کاربر با پیشرفت completed، dedup ارسال دوباره، cron با منبع config).
- **تست واحد دسترسی ادمین (T29-15a) + ساگای دور ۱۱**: معتبر و دست‌نخورده.

## ۶) سوئیت کامل
۴۸۱۴ تست / ۲۳٬۳۶۳+ assertion / صفر خطا / صفر شکست (پس از پاک‌سازی صف‌های مشترک — smoke تست‌های blast صف را آلوده کرده بود که preflight به‌درستی گزارش کرد).

## ۷) فایل‌های تغییر‌یافته
- `app/Listeners/NotificationRequestListener.php` (16a)
- `app/Services/Notification/Channels/LogChannel.php` (16b)
- `app/Adapters/Notification/LogNotificationAdapter.php` (16c + 16d + 19c)
- `helpers/notifications.php` (16e)
- `app/Services/Notification/NotificationAnalyticsService.php` (17a)
- `app/Models/Notification.php` (17b/c/d/e + 18d + فیلتر دید markAllAsRead*)
- `app/Services/Notification/NotificationDispatcher.php` (17f)
- `app/Services/EmailService.php` (17g — حذف کد مرده)
- `app/Services/Notification/NotificationTracker.php` + `app/Jobs/Notification/MarkAllAsReadCountNotificationJob.php` (18c)
- `routes/admin.php` + `app/Controllers/Admin/NotificationController.php` + `views/admin/notifications/index.php` + `public/assets/js/admin/notifications.js` (18a/b)
- `app/Jobs/Notification/Support/BlastBatchSupport.php` (جدید — 19a) + بازنویسی delegate دو job
- `app/Console/Kernel.php` + `config/config.php` + `storage/cron/email_queue.php` (19b)
- تست‌ها: `NotificationRound12Test.php` (جدید)، `r12_helper.php` (جدید)، `browser_r12_round12_saga.js` (جدید) + ۶ پین/تست هم‌ترازشده
