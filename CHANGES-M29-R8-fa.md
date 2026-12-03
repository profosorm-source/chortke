# تغییرات دور ۸ بخش ۲۹ — T29-08 (پیامک) + T29-09 (ProcessNotificationJob)

## ۱) FIX-T29-08a — لایهٔ retry واحد پیامک (حذف ۶-فراخوانیِ تو‌درتو)
| فایل | تغییر |
|---|---|
| `app/Adapters/Notification/SmsNotificationAdapter.php` | `send()` دیگر `retryTransient(3)` نمی‌پیچد؛ یک تلاش واحد زیر `callWithBreaker`. retry مالک یگانه = `NotificationRetryPolicy` (پالیسی sms: ۲ تلاش). حداکثر فراخوانی provider از ۶ به ۲ کاهش یافت (ارسال مضاعف/هزینهٔ مضاعف حذف شد). |

## ۲) FIX-T29-08b — سقف طول پیامک قبل از provider
| فایل | تغییر |
|---|---|
| `SmsNotificationAdapter.php` | `MAX_MESSAGE_CHARS=670` (۵ segment فارسی/UCS-2). پیام خالی/بلند ⇒ false «قبل» از هر فراخوانی شبکه (هزینهٔ segment ناگهانی حذف شد). |

## ۳) FIX-T29-08c — آلارم ادمین روی خطای «حساب ارائه‌دهنده»
| فایل | تغییر |
|---|---|
| `SmsNotificationAdapter.php` | در PermanentFailure جنس حساب (api_error/RetStatus/missing key/401-403/418…) ⇒ `sendToAdmins('security','اختلال حساب پیامک',…,high)` با dedup کش ۳۰دقیقه‌ای (`sms_provider_account_alert`) — سیل شکست هم‌زمان فقط یک اعلان. fail-safe: خطای آلارم مسیر send را نمی‌شکند. شمارهٔ نامعتبر (خطای خود پیامک) آلارم نمی‌سازد. |

## ۴) FIX-T29-08d — عنوان SmsChannel دیگر بی‌استفاده نیست
| فایل | تغییر |
|---|---|
| `app/Services/Notification/Channels/SmsChannel.php` | عنوان غیرخالی با `":\n"` به سرِ متن می‌چسبد (سقف طول کل در آداپتر). عنوان خالی رفتار قبلی. |

## ۵) FIX-T29-08e — نتیجهٔ هشدارهای امنیتی/برداشت بررسی می‌شود
| فایل | تغییر |
|---|---|
| `app/Jobs/ProcessNotificationJob.php` | false از `sendSecurityAlertToUser`/`sendWithdrawalAlertToUser` ⇒ RuntimeException ⇒ retry/DLQ (قبلاً بی‌صدا «موفق»). |

## ۶) FIX-T29-08f — گارد ترجیح در dispatch تکی
| فایل | تغییر |
|---|---|
| `app/Services/Notification/NotificationDispatcher.php` | `dispatch()` با `data.type` غیرحیاتی خاموش ⇒ skip با success=true (نه شکست) — type-only، هم‌قرارداد bulk (FIX-R36-W3). لاگ `notif.single_preference_filtered`. |

## ۷) FIX-T29-09a — event_id پایدارِ جاب-مشخص برای dedupe کل batch
| فایل | تغییر |
|---|---|
| `ProcessNotificationJob.php` | اگر payload.data فاقد event_id است ⇒ hash deterministic (channel|title|message|user_ids|action_url) ساخته و به data تزریق می‌شود ⇒ `sendToChannel` برای هر (channel,event_id,user) claim اتمیک `notif_sent` می‌گیرد ⇒ retry کل جاب به تحویل‌شده‌ها دوباره پوش نمی‌زند (ریشهٔ T29-09 سند). |

## ۸) FIX-T29-09b — recordAdDeliveries بدون break
| فایل | تغییر |
|---|---|
| `ProcessNotificationJob.php` | اولین خطای DB حلقه را نمی‌شکند؛ هر ردیف مستقل لاگ و ادامه — delivered کم‌حساب/استرداد بیش‌ازحدِ onFinalFailure حذف شد (INSERT IGNORE همچنان idempotent). |

## ۹) FIX-T29-09c — شاخهٔ bulk SMS (موفقیت کاذب حذف شد)
| فایل | تغییر |
|---|---|
| `ProcessNotificationJob.php` | count(user_ids)>1 دیگر «هیچ» نمی‌کند؛ از `dispatchBulk('sms',…)` با گارد ترجیح per-user می‌گذرد؛ شکست ⇒ retry/DLQ مثل FCM. |

## ۱۰) تست‌ها
- `tests/Unit/Services/SmsRound8Test.php` — ۵ تست (۸a منبع-پین، ۸b گیت طول با reflection-force، ۸d×۲ عنوان، ۸f ترجیح dispatch تکی).
- `tests/Unit/Services/ProcessNotificationJobRound8Test.php` — ۵ تست (P1 event_id تزریقی + deterministic، P2/P3 هشدار security/withdrawal شکست‌دار، P4 bulk sms به dispatchBulk، P5 بدون break).
- `tests/Unit/Services/NotificationChannelsTest.php` — هم‌ترازسازی 08d (عنوان چسبیده).
- phpstan ۴ فایل تغییریافته: **No errors**.
- سوئیت کامل: **۴۷۶۱ تست / ۲۳۱۹۹ assertion / صفر شکست** (۱ skip پیش‌موجود R16C).

## ۱۱) ساگای چندوجهی مرورگر واقعی — 12/12
`tests/browser_r8_notification_sms_saga.js` — ۵ طرف (مرورگر کاربر، سرویس‌های اپ، قرارداد handle-worker، MariaDB، Redis):
- S0: ثبت‌نام تازه در مرورگر (کپچا از refresh با evaluate، موبایل یکتا، فعال‌سازی قبل از لاگین — الگوی دور ۷).
- S1 (08f): ترجیح `push_marketing` خاموش در DB ⇒ dispatch تکی skip (نه شکست).
- S2 (09a): PNJ بدون گیرندهٔ توکن‌دار ⇒ شکست صادقانه + claim آزادشده برای retry.
- S3 (08e): security sms شکست ⇒ FAILED — نتیجه دیگر بی‌صدا نیست.
- S4 (08b): پیام ۷۰۰گلسی از گیت length رد؛ پیام کوتاه تا provider (فقط بلند گرفته می‌شود).
- S5 (09b): ledger ad_delivery سالم.
- S6: صفحهٔ اعلان‌ها بعد از همهٔ پس‌زمینه‌ها رندر شد (رگرسیون UI).

## ۱۲) دود مرورگر
`browser_notification.js` 1/1؛ `browser_grand_lifecycle_saga.js` **100% PASS** (۰ خطای کنسول JS؛ فلش rate-limit بین‌رانی الزامی است).
