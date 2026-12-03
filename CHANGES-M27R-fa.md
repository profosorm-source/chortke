# فیکس باقی‌مانده‌های بازبینی ماژول ۲۷ (R-1 و R-2) — M27R

پروژه: Chortke · تاریخ: ۲۸ نوامبر ۲۰۲۶ · مبنا: گزارش بازبینی خط‌به‌خط M27 (`download/Chortke_M27_Review_Verification_FA.docx` — بخش ۷: شش باقی‌مانده)
دستور کاربر: تأیید R-1 و R-2 برای فیکس — مطابق قاعدهٔ کاری: فیکس با نشانگر + پین تست + سوئیت کامل.

## ۱) R-1 — ایندکس (user_id, created_at) روی activity_logs [عملکردی]

**مشکل (R-1):** کرون شبانهٔ ریزش (`CronService::applyInactivityScoreDecay`) با LEFT JOIN تجمیعی روی `activity_logs` می‌خواند ولی این جدول فقط `PRIMARY(id)` و `idx_activity_logs_created(created_at)` داشت؛ هر بچِ ۵۰۰تاییِ keyset کل جدولِ فعالیت را اسکن می‌کرد. کامنت خودِ کد همین کمبود را ثبت کرده بود («پیشنهاد CROSS-DOMAIN در کارلاگ ثبت شد»).

**فیکس (FIX-M27R-R1):**
- مایگریشن `2026_11_28_0001_activity_logs_user_created_index.sql` با `CREATE INDEX IF NOT EXISTS idx_activity_logs_user_created ON activity_logs (user_id, created_at)` — با رانر رسمی `php migrate.php` اجرا و در `schema_migrations` ثبت شد (batch 2).
- کامنت `CronService` به‌روز شد: به‌جای ادعای کهنهٔ «ایندکس ندارد»، به مایگریشن و ایندکس ساخته‌شده ارجاع می‌دهد.

**راستی‌آزمایی DB زنده:**
- `SHOW INDEX` → `idx_activity_logs_user_created (user_id, created_at)` موجود.
- `EXPLAIN` روی همان کوئری بچ کرون → جدول `a` اکنون `type=ref` روی `idx_activity_logs_user_created` با `Using index` (ایندکس پوشش‌دهنده؛ قبلاً اسکن کامل جدول به‌ازای هر بچ).

## ۲) R-2 — بازیابی هفتگی اعتماد فقط برای سوشال [عدالت بین‌ماژولی]

**مشکل (R-2 / نیمه‌کاره‌ماندهٔ T27-10):** `recoverWeekly` فقط با `SOCIAL_TASKS` از Kernel صدا زده می‌شد و منبع کاربرانِ هر دو حلقه (بازیابی و جریمهٔ soft_excess) همیشه `social_task_executions` بود — فارغ از `$context` پاس‌شده. کاربران فعال ماژول‌های دیگر هیچ بازیابی/جریمه‌ای نمی‌گرفتند و تعادل اعتماد همهٔ ماژول‌ها بر اساس فعالیتِ سوشیال شکل می‌گرفت.

**فیکس (FIX-M27R-R2):**
- **نقشهٔ منابع per-context در `TrustService`** (`CONTEXT_SOURCES`): `social_tasks → social_task_executions (executor_id, final_score IS NOT NULL)` · `google_search_tasks → seo_executions (user_id, status='completed')` · `custom_tasks → custom_task_submissions (worker_id, status IN approved/rejected)`. انتخاب کانتکست‌ها هم‌راستا با حلقهٔ ریزش XP در XpService (ماژول‌های تسک)؛ `YOUTUBE_TASKS` عمداً نیست (طبق InfluencerEventListeners به CONTENT تغییر کرده و جدول اجرا ندارد)؛ INVESTMENT/CONTENT/GLOBAL/POPUP_BOOST هم منبع «اجرای تسک با معنای رد‌شدن» ندارند.
- **کانتکست بدون منبع = سکوت امن:** `recoverWeekly` برای کانتکستِ نگاشت‌نشده بدون هیچ کوئری/دلتا برمی‌گردد (`skipped=true` + لاگ debug) — نه بازیابی، نه جریمه.
- **رفع تصادم کلید ایدمپوتنسی بین کانتکست‌ها:** claim در `applyDelta` با کلید خامِ caller کار می‌کند (`score_idemp:{key}`) و کلید قبلی `trust:recovery:{uid}:{هفته}` بین کانتکست‌ها یکی بود — کانتکست دومِ همان هفته بی‌صدا skip می‌شد. اکنون `trust:recovery:{uid}:{domain}:{هفته}` و `trust:penalty:{uid}:{domain}:{هفته}` (هم‌الگوی `evaluate`: trust:{uid}:{domain}:{action}).
- **Kernel:** کرون ۰۱:۳۰ به‌جای فراخوانی تک‌کانتکست، `TrustService::recoverableContexts()` را می‌پیماید و نتیجه را per-context برمی‌گرداند. نام job (`social_task_trust_recovery`) حفظ شد تا هویت رجیستری/لیبل ادمین (CronController) پیوسته بماند — لیبل موجود («بازیابی هفتگی امتیاز اعتماد تسک‌ها») همچنان صادق است.
- **سازگاری صفر-تغییر برای سوشال:** برای SOCIAL_TASKS کوئری بازیابی/جریمه عیناً همان کوئری قبلی است (همان جدول/ستون/شرط‌ها) — پین رگرسیون دارد.

## ۳) پین تست‌ها — `tests/Unit/Pin/M27ResidualFixesPinningTest.php` (۸ تست)

| تست | قرارداد پین‌شده |
|---|---|
| r1 migration | فایل مایگریشن + DDL ایندکس + نشانگر FIX-M27R-R1 |
| r1 cron comment | حذف ادعای کهنهٔ «ایندکس ندارد» + ارجاع FIX-M27R-R1/2026_11_28_0001 |
| r2 contexts | `recoverableContexts()` دقیقاً سه ماژول تسک؛ بدون youtube_tasks |
| r2 unmapped skip | INVESTMENT ⇒ هیچ fetchAll/applyDelta/getScore؛ `skipped=true` |
| r2 custom source | کوئری از custom_task_submissions با worker_id؛ کلید ایدمپوتنسی شامل `:trust_custom_tasks:` |
| r2 social regression | همان social_task_executions + executor_id + final_score IS NOT NULL قبلی؛ کلید شامل `:trust_social_tasks:` |
| r2 penalty key | جریمهٔ google_search با کلید شامل `:trust_google_search_tasks:` و reject_count |
| r2 kernel wiring | Kernel از `TrustService::recoverableContexts()` می‌پیماید؛ فراخوانی هاردکد تک‌کانتکست حذف شده |

## ۴) نتایج

- پین‌ها + Trust/Gamification/R49: ۲۴ تست سبز (۴۳۶ms).
- phpstan (سطح ۹، مسیر رسمی app/): سه فایل تغییرکرده — **No errors**.
- سوئیت کامل: **۴۸۵۰ تست / ۲۳٬۵۳۰ assertion / ۰ شکست / ۱ skip مستندِ پیش‌موجود** (S25 aspirational pin). تنها شکست اولیهٔ اجرای اول، آلودگی صف اشتراکی توسط سرور توسعهٔ روشن (۵ ردیف کهنه در queues/outbox) بود — مرتبط با فیکس‌ها نبود؛ طبق دستور خود تستِ پیش‌پرواز پاک شد و سوئیت سرتاسر صفر-شکست شد.

## ۵) فایل‌های تغییرکرده

| فایل | نوع | تغییر |
|---|---|---|
| `database/migrations/2026_11_28_0001_activity_logs_user_created_index.sql` | جدید | ایندکس (user_id, created_at) |
| `app/Services/Gamification/TrustService.php` | ویرایش | CONTEXT_SOURCES + recoverableContexts + منبع per-context + کلیدهای دامنه‌دار |
| `app/Console/Kernel.php` | ویرایش | پیمایش recoverableContexts در کرون ۰۱:۳۰ |
| `app/Services/Cron/CronService.php` | ویرایش | به‌روزرسانی کامنت عملکردی decay (FIX-M27R-R1) |
| `tests/Unit/Pin/M27ResidualFixesPinningTest.php` | جدید | ۸ پین تست |

**باقی‌مانده‌های بعدی (از گزارش M27):** R-3 (تصمیم محصولی: فعال‌سازی یا حذف دو اکشن مردهٔ استراتژی اعتماد) · R-4 (یکنوایی sort_order↔min_score) · R-5 (اعلان تغییر دستی سطح) · R-6 (بچ‌کردن monthlyReset) — هر چهار مورد جزئی/تصمیمی.
