# گزارش دور R2V1 — به‌روزرسانی تست‌های پینینگ + پاک‌سازی نهایی بخش ۳۰

پروژه: Chortke · تاریخ: ۲۹ نوامبر ۲۰۲۶ · مبنا: کد پس از R1+R2 (ریپوی 93dbe9d + فیکس‌های دو دور)
دامنه (دستور کارفرما): به‌روزرسانی ۷ تست پینینگ (۶ منسوخ R1 + DirectMessageServiceTest:174 از بازبینی R2) + بررسی کامل اصلاح همهٔ یافته‌ها + رفع باقی‌مانده‌ها + بازبینی مجدد + تست‌های کامل

## ۱) روش کار (قوانین اسکیل ۱۲گانه)

- استک واقعی: PHP 8.4.23 (static) + MariaDB 11.4.5 + Redis 7.2.12 روی `php -S 127.0.0.1:8090`.
- هر فیکس با تست مرورگر واقعی (agent-browser/Chromium، ۴ سشن موازی: کاربر×۲، پشتیبان، ادمین) سناریوهای چندوجهی (قانون ۲).
- دو بازبینی مستقل با ایجنت‌های جداگانه بدون دید استدلال‌های نشست (قانون ۵): R2-V1 (ممیزی همهٔ ۵۵ یافته) و R2-V2 (بازبینی تغییرات همین دور) — هر دو تأیید.
- بدون کد موقتی (قانون ۳)؛ دیف حداقلی هم‌الگوی پروژه (قانون ۱۰).

## ۲) به‌روزرسانی ۷ تست پینینگ

| تست | تغییر |
|---|---|
| `R76ModerationGovernancePinningTest::test_source_contracts_r76` | بلاک S30-12 (نشانگرهای FIX-S30-12 + decode-پیش‌از-escape) → پین قرارداد FIX-CH33: `e()` روی خروجی در ۸ ویو + پیش‌نمایش `e(mb_substr(متن خام))` + عدم وجود `mb_substr(html_entity_decode` |
| `R77…::test_s30_21_overlong_escaped_subject_rejected` | تغییر نام → `…_raw_subject_rejected_and_specials_stored_raw`: ۲۰۰ کاراکتر «&» خام معتبر و دقیقاً خام ذخیره می‌شود؛ ۲۵۶ کاراکتر رد (گارد mb_strlen) |
| `R77…::test_s30_26_set_suspicious_toggles_flag` | پین کامل T30-38: چک وجود قبل از UPDATE + toggle بی‌تغییر idempotent (بدون UPDATE دوم) + ردیف ناموجود = شکست صریح |
| `TicketServiceTest::create_ticket_rate_limited` | پین ترتیب T30-35: mock چک دسته (db->fetch) قبل از attempt؛ سهمیه پس از اعتبارسنجی |
| `R78…::test_s30_22_filter_boundaries_and_banned_words` | الگوی مستقل از PCRE `(?<!\d)(?:0)?9[0-9]{9}(?!\d)` (T30-08) + حذف gap/bet (T30-07) + هر دو فهرست پیام‌رسان‌ها |
| `R78…::test_s30_36_38_dm_model_and_delete_semantics` | پین N7/T30-14: حذف مکرر idempotent (`!empty($message->deleted_at)`→true) + `recountUnreadFromSource` از منبع حقیقت (به‌جای UNREAD_PREFIX روی ردیف پیام) |
| `DirectMessageServiceTest::send_message_success` | پیام فیکسچر با کاراکترهای خاص (`<b>خام</b> & "قانونی"`) + expectation ذخیرهٔ خام (بازگشت escape-در-ذخیره را لو می‌دهد) |

## ۳) ممیزی کامل یافته‌ها (R2-V1 — ایجنت مستقل)

هر ۴۱ یافتهٔ T30 (جز T30-40 که به‌درستی به‌تعویق افتاده) + هر ۱۴ یافتهٔ N + یکسان‌سازی DM + قابلیت T30-32 در کد و DB زنده و تست‌ها تأیید شد. **سه مورد باقی‌مانده یافت و رفع شد:**

### الف) N4 ناقص — replay سهمیهٔ ریت‌لیمیت می‌سوزاند (بالا)
- مشکل: در `TicketCommandService::create/reply`، `rateLimiter->attempt` قبل از لایهٔ idempotency اجرا می‌شد — دبل‌سابمیت/ریتری با همان کلید، پاسخ کش‌شدهٔ صحیح برمی‌گرداند ولی یک واحد سهمیهٔ ۳/ساعت یا ۵/ساعت می‌سوزاند.
- فیکس (الگوی canonیکال `WalletService::transfer` — FIX-M1BR01):
  - `core/IdempotencyKey.php`: استخراج بدنهٔ مشترک peek در `peekCompletedByKey` + متد عمومی جدید `peekCompletedRaw(key, actorId, expectedPayload)` — همان قرارداد فقط-خواندنی (بدون INSERT/قفل/تراکنش، خطای DB → null/fail-open) ولی با کلید خامِ فرمول `executeWithTransaction` (`{scope}_{explicitKey}` — آن مسیر برخلاف `run()` هش نمی‌سازد).
  - `IdempotencyService::replayIfCompletedTransaction(scope, actorId, explicitKey, expectedPayload)`.
  - `TicketCommandService::create`: peek با کلید صریح **قبل از** attempt (ترتیب نهایی: اعتبارسنجی ← peek ← سهمیه — T30-35 دست‌نخورده). payload mismatch ⇒ ادامهٔ جریان عادی تا collision-check مرکزی همان 409 را بدهد.
  - `TicketCommandService::reply`: همان peek در ابتدای متد (قبل از سهمیهٔ کاربر؛ مسیر ادمین هم سهمیهٔ replay نمی‌سوزاند).
- تست پین جدید: `R77…::test_n4_replay_peek_precedes_quota_burn` (ادعای موقعیت peek < attempt در هر دو جریان + فرمول کلید).
- **تست مرورگر واقعی (۵ درخواست متوالی):** A (موفق/سهمیه ۱) → A-replay (موفق، همان تیکت، سهمیه نسوزید — DB بدون ردیف جدید) → B (۲) → C (۳) → D (**رد ۴۲۹ سهمیه**) — یعنی دقیقاً ۳ ساخت واقعی + replay رایگان. شمارندهٔ Redis = سهم‌سپاری صحیح.

### ب) آمار «کل conversations» از ردیف صفحهٔ جاری (هم‌جنس T30-20)
- `views/user/messages/index.php`: `count($conversations)` (حداکثر ۲۰) → `int_value($total_conversations ?? 0)` (کل واقعی از `countConversations` — از قبل به ویو پاس می‌شد ولی مصرف نمی‌شد).
- تست پین جدید `R78…::test_n9_conversations_total_stat_uses_real_total` + **تست مرورگر**: ۲۸ گفتگوی تستی → آمار ۲۸ در حالی که صفحه فقط ردیف‌های صفحهٔ اول را نشان می‌دهد (stat ≠ pageRows). دادهٔ تستی پس از تست پاک شد.

### ج) شاخهٔ dismiss در نظارت 200/error برمی‌گرداند (نقص پوشش T30-22)
- فیکس R1 فقط شاخهٔ approve را 422 کرده بود؛ dismiss در خطای دامنه (گزارش تعیین‌تکلیف‌شده) `200 + success:false` می‌داد. اکنون شاخهٔ AJAX-خطا 422 JSON (آینهٔ approve)؛ مسیر مرورگر (فلش+ریدایرکت R15B) و شاخهٔ موفقیت دست‌نخورده.
- تست پین `R78…::test_s30_22_dismiss_domain_failure_returns_422` + **تست مرورگر**: رد گزارش pending → 200 موفق؛ رد مجدد همان گزارش → **422** «خطا در رد گزارش».

### د) دو پین کهنهٔ pre-existing (قانون ۴ — حین تست ظاهر شد، رفع شد)
- `S23…Test`: شمارندهٔ قالب‌های ایمیل ۹→۱۰ + `contact-reply` در فهرست مجاز (اثر قابلیت R2).
- `ContactServiceTest::69`: expectation «Validation failed» → پیام فارسی واقعی «ارائه توکن و پاسخ کپچا الزامی است.» (اثر FIX-T30-L4b دور R1).

## ۴) تست مرورگر واقعی (قانون ۲ — ۴ سشن موازی؛ نتایج اعلام شد)

| سناریو | نتیجه |
|---|---|
| N4: دبل‌سابمیت تیکت با کلید یکسان → همان ticket_id؛ سهمیهٔ Redis فقط ۳ واحد برای ۴ درخواست (replay رایگان)؛ پنجمین = 429 | ✅ |
| N4: پیام «موفقیت ثبت شد» در replay همان پاسخ موفق | ✅ |
| آمار messages index: total=28 ≠ ردیف‌های صفحه | ✅ |
| نظارت: رد گزارش → 200؛ رد مجدد → 422 JSON | ✅ |
| چت دو کاربر همزمان (u1↔seed_support): ارسال `<b>بولد</b> & "کوتیشن" و <img onerror>` → append زنده بدون reload (marker زنده) | ✅ |
| متن دقیقاً literal در هر دو طرف؛ دریافت زنده در سشن مقابل ≤۵ث (پولینگ، marker زنده)؛ DB خام (SELECT) | ✅ |
| پاسخ تیکت با `<i>…</i> & "…" و <script>` از UI → DB خام + نمایش literal | ✅ |
| پاسخ ادمین پیام تماس با کاراکترهای خاص → DB خام + ویو escape + ایمیل با متن escape در mail.log | ✅ |
| اکشن باگ ادمین: `POST /admin/bug-reports/2/status` (JSON) → 200 + تغییر DB؛ `…/priority` critical → 200 (T30-01/T30-11) | ✅ |
| کنسول ۴ سشن بدون خطا؛ لاگ‌های سرور بدون ERROR/FATAL | ✅ |

## ۵) وضعیت تست‌ها

| سوئیت | نتیجه |
|---|---|
| پینینگ بخش ۳۰ (R74/R75/R76/R77/R78/R79) | ۵۴ تست/۳۳۶ assertion — OK |
| TicketServiceTest + DirectMessageServiceTest | ۱۷ تست — OK |
| رفتاری (Moderation×۳ + TicketCommand) | ۱۶ تست — OK |
| کل tests/Unit/Services | ۱۷۸۱ تست/۶۶۲۷ assertion — OK (۱ skip قدیمی S25 aspirational) |
| کل tests/Integration/ContainerBacked/Services (شامل ContactServiceTest اصلاح‌شده) | ۷۶ تست — OK |

`php -l` هر ۷ فایل PHP تغییریافته: بدون خطا.

## ۶) پوشش (۱۲ فایل)

| گروه | فایل‌ها |
|---|---|
| تست | ۷ (R76, R77, R78, TicketServiceTest, DirectMessageServiceTest, S23, ContactServiceTest) |
| هسته | ۱ (core/IdempotencyKey.php — peekCompletedByKey + peekCompletedRaw) |
| سرویس | ۲ (IdempotencyService — replayIfCompletedTransaction؛ TicketCommandService — peek×۲) |
| کنترلر | ۱ (Admin/MessageModerationController — dismiss 422) |
| ویو | ۱ (user/messages/index.php — آمار total) |

## ۷) موارد برای اطلاع کارفرما (قانون ۱۱)

1. **T30-40** همچنان به‌تعویق (بازطراحی محصولی پاپ‌آپ ویدیو) — تأیید شد که رفتار قدیمی است.
2. مشاهدات طراحی بازبینی R2-V2 (بدون اقدام): peek در reply خارج از try قرار دارد (peek خودش fail-open است — ریسک عملی صفر)؛ مسیر mismatch سهمیه را قبل از 409 می‌سوزاند (آگاهانه — مستند در کامنت).
3. داده‌های تست این دور (۲۵ کاربر bulk + گفتگوها + کلیدهای سهمیه) پس از تست پاک شدند (قانون ۷)؛ تیکت/پیام/پاسخ‌های تستی طبق رویهٔ دورهای قبل در DB ماندند (دادهٔ تستی اعلام شد).
