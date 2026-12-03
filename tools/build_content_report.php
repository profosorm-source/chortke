<?php
/**
 * گزارش بخش ۲۴ — محتوا و درآمد محتوا (Word/RTL)
 * اجرا: php tools/build_content_report.php
 */

declare(strict_types=1);

require_once __DIR__ . '/build_content_docx.php';

$blocks = [];

$blocks[] = para('گزارش بررسی عمیق — بخش ۲۴', true, 22, '1F3864', 'center', 60);
$blocks[] = para('محتوا و درآمد محتوا (Content & Content Revenue)', true, 14, '2E5496', 'center', 240);
$blocks[] = table([
    ['قلم', 'مقدار'],
    ['دامنه', '۲۳ فایل جدول بخش ۲۴ (PHP، JS، CSS و ویوها) — ۵٬۵۶۳ خط'],
    ['روش', 'خواندن خط‌به‌خط همهٔ فایل‌ها + ردیابی وابستگی‌ها (روت، اسکیما، کیف پول، تنظیمات، رویدادها، جستجو)'],
    ['تأییدهای اجرایی', 'php -l روی ۸ فایل PHP؛ اجرای دو مجموعه تست مرتبط؛ بازتولید عددی فرمول تقسیم درآمد'],
    ['تاریخ', '۱۰ آبان ۱۴۰۵ (2026-10-30)'],
    ['نتیجه', '۲۳ یافته: ۲ بالا، ۱۱ متوسط، ۱۰ کم'],
], [2200, 7000]);

$blocks[] = heading('۱) خلاصهٔ اجرایی', 1);
$blocks[] = para('این بخش کامل خوانده شد؛ هیچ فایلی از جدول ۲۳ فایل نمونه‌برداری نشده است. تمرکز اصلی گزارش روی سه محور بود: (الف) صحت تقسیم و پرداخت درآمد، (ب) قابلیت سوءاستفاده از مسیر ارسال/تأیید محتوا، (ج) کامل بودن چرخهٔ وضعیت و شفافیت اطلاعات برای کاربر و ادمین.');
$blocks[] = para('دو یافتهٔ «بالا» هر دو مالی‌اند و به‌صورت مستقیم روی مبلغ پرداختی اثر می‌گذارند: نخست، تقسیم درآمد در سطح حرفه‌ای/فعال بیش از ۱۰۰٪ درآمد را توزیع می‌کند (۴۰٪ سایت + ۷۰٪ کاربر = ۱۱۰٪)؛ دوم، تأیید و پرداخت درآمد هیچ ارتباطی با وضعیت فعلی محتوا ندارد، بنابراین درآمد محتوای تعلیق‌شده (مثلاً به‌دلیل کپی بودن) هم قابل تأیید و پرداخت است.');
$blocks[] = table([
    ['شدت', 'تعداد', 'شناسه‌ها'],
    ['بالا', '۲', 'MOD24-01، MOD24-02'],
    ['متوسط', '۱۱', 'MOD24-03 تا MOD24-13'],
    ['کم', '۱۰', 'MOD24-14 تا MOD24-23'],
], [1800, 1200, 6000]);
$blocks[] = para([['نکتهٔ مهم: ', true], ['این گزارش «فهرست یافته» است، نه «فهرست اصلاح». هیچ فایلی در این پاس تغییر داده نشد. یافته‌های هر مورد با شمارهٔ خط آمده تا هر اصلاح مستقل قابل بازبینی باشد.']]);

$blocks[] = pageBreak();

$blocks[] = heading('۲) دامنه و روش', 1);
$blocks[] = para('جدول زیر همان ۲۳ فایلِ بخش ۲۴ در سند ماژول‌ها است؛ همه خط‌به‌خط خوانده شدند. تعداد خط برای بازتولیدپذیری گزارش ذکر شده است.');
$blocks[] = table([
    ['#', 'فایل', 'خط'],
    ['۱', 'app/Controllers/Admin/ContentController.php', '۵۵۰'],
    ['۲', 'app/Controllers/User/ContentController.php', '۳۸۱'],
    ['۳', 'app/Listeners/ContentEventListeners.php', '۴۶۴'],
    ['۴', 'app/Models/ContentAgreement.php', '۷۵'],
    ['۵', 'app/Models/ContentRevenue.php', '۳۲۹'],
    ['۶', 'app/Models/ContentSubmission.php', '۶۴۱'],
    ['۷', 'app/Services/ContentService.php', '۱٬۰۸۴'],
    ['۸', 'app/Validators/Requests/StoreContentRequest.php', '۳۸'],
    ['۹', 'public/assets/css/views/admincontent.css', '۲۷۶'],
    ['۱۰', 'public/assets/css/views/usercontentcreate.css', '۵۴'],
    ['۱۱', 'public/assets/css/views/usercontenthub.css', '۱۲۱'],
    ['۱۲', 'public/assets/js/admin/content.js', '۲۳۵'],
    ['۱۳', 'public/assets/js/views/usercontentcreate.js', '۲۸۴'],
    ['۱۴', 'views/admin/content/_admin-nav.php', '۱۸'],
    ['۱۵', 'views/admin/content/index.php', '۱۹۶'],
    ['۱۶', 'views/admin/content/revenue-create.php', '۱۲۱'],
    ['۱۷', 'views/admin/content/revenues.php', '۱۳۹'],
    ['۱۸', 'views/admin/content/show.php', '۱۷۵'],
    ['۱۹', 'views/user/content/_content-nav.php', '۴۲'],
    ['۲۰', 'views/user/content/create.php', '۴'],
    ['۲۱', 'views/user/content/index.php', '۲۶۰'],
    ['۲۲', 'views/user/content/revenues.php', '۴'],
    ['۲۳', 'views/user/content/show.php', '۷۲'],
], [700, 7100, 900]);

$blocks[] = heading('وابستگی‌هایی که برای اثبات یافته‌ها بررسی شد', 2);
$blocks[] = bullet('روت‌ها: routes/user.php:191-195 و routes/admin.php:282-295 (شامل CSRF و RateLimit ادمین در routes/admin.php:65).');
$blocks[] = bullet('اسکیما: database/migrations/2026_06_10_0019_final_cleanup.sql (جداول پایه)، 2026_06_20_0007_content_phase1_schema_route_compat.sql (ستون‌های درآمد/تعهدنامه) و 2026_09_21_0002_content_revenues_live_period_unique.php (ایندکس یکتای دورهٔ زنده).');
$blocks[] = bullet('کیف پول: app/Contracts/WalletServiceInterface.php:52 و پیاده‌سازی deposit با کلید idempotency.');
$blocks[] = bullet('رویداد/اعلان: app/Providers/AppServiceProvider.php:357-370 و app/Services/Notification/NotificationService.php:126-150.');
$blocks[] = bullet('جستجوی ادمین: app/Services/Search/AdminSearchGateway.php:51 و 235-305؛ app/Services/Search/AdminSearchProvider.php:148-188.');
$blocks[] = bullet('Transaction/QueryBuilder: core/Database.php:1240-1349 و core/QueryBuilder.php:1031-1063 (برای معتبربودن CAS).');

$blocks[] = pageBreak();

$blocks[] = heading('۳) یافته‌ها', 1);
$blocks[] = para('هر یافته شامل شدت، محل دقیق، شرح، اثر و اصلاح پیشنهادی است. شماره‌ها فقط شناسهٔ گزارش‌اند و ترتیب آن‌ها اولویت اصلاح است.');

/**
 * @param array{id:string,title:string,severity:string,where:string,desc:string,impact:string,fix:string} $f
 */
function finding(array $f): array
{
    $color = $f['severity'] === 'بالا' ? 'C00000' : ($f['severity'] === 'متوسط' ? 'B26B00' : '404040');
    return [
        heading($f['id'] . ' — ' . $f['title'], 2),
        para([['شدت: ', true], [$f['severity'], true, $color], ['   |   محل: ', true], [$f['where']]], false, 0, '', 'right', 80),
        para([['شرح: ', true], [$f['desc']]]),
        para([['اثر: ', true], [$f['impact']]]),
        para([['اصلاح پیشنهادی: ', true], [$f['fix']]]),
    ];
}

$findings = [];

$findings[] = [
    'id' => 'MOD24-01',
    'title' => 'تقسیم درآمد بیش از ۱۰۰٪ در سطح حرفه‌ای و فعال',
    'severity' => 'بالا',
    'where' => 'app/Services/ContentService.php:967-1000 و 1007-1041',
    'desc' => 'سهم سایت از تنظیمات (پیش‌فرض ۴۰٪) محاسبه می‌شود، اما سهم کاربر به‌صورت «۱۰۰ منهای سهم سایت + پاداش سطح» به‌دست می‌آید و پاداش از سهم سایت کم نمی‌شود. با تنظیمات پیش‌فرض: سطح عادی ۶۰٪+۴۰٪=۱۰۰٪، سطح فعال ۶۵٪+۴۰٪=۱۰۵٪، سطح حرفه‌ای ۷۰٪+۴۰٪=۱۱۰٪. سقف تنظیم‌شدهٔ ۸۰٪ هم اجازه می‌دهد جمع به ۱۲۰٪ برسد.',
    'impact' => 'برای هر رکورد درآمد سطح حرفه‌ای، ۱۰٪ بیش از سهم قراردادی به کاربر پرداخت می‌شود و جمع سهم‌های ثبت‌شده با «درآمد کل» رکورد نمی‌خواند؛ گزارش مالی و تسویه هر دو ناسازگار می‌شوند.',
    'fix' => 'سهم سایت را باقی‌مانده تعریف کنید (site = 100 - userShare) یا پاداش را صریحاً از سهم سایت کسر کنید، و پیش از INSERT یک invariant اضافه کنید: site_share_percent + user_share_percent <= 100 (خطا در غیر این صورت).',
];

$findings[] = [
    'id' => 'MOD24-02',
    'title' => 'تأیید و پرداخت درآمد بدون توجه به وضعیت محتوا',
    'severity' => 'بالا',
    'where' => 'app/Controllers/Admin/ContentController.php:473-497؛ app/Services/ContentService.php:594-658 و 680-699',
    'desc' => 'در تأیید درآمد فقط وضعیت خودِ رکورد درآمد بررسی می‌شود (pending) و هیچ‌جا وضعیت submission خوانده نمی‌شود. پرداخت هم فقط status=approved را می‌سنجد. تعلیق محتوا (suspendSubmission) هیچ رکورد درآمد pending را لغو نمی‌کند. نتیجه: درآمد محتوایی که به‌دلیل کپی/تخلف تعلیق شده، همچنان قابل تأیید و پرداخت است.',
    'impact' => 'پرداخت برای محتوای متوقف‌شده/متخلف ادامه می‌یابد؛ چون واریز از walletService->deposit انجام می‌شود (پول از هیچ)، زیان مستقیم و بدون قابلیت بازگشت است.',
    'fix' => 'در approve/pay وضعیت submission را هم شرط کنید (فقط published) و در suspend، رکوردهای درآمد pending/approved همان محتوا را به cancelled منتقل کنید؛ همچنین منبع تأمین (حساب درآمد پلتفرم) و ثبت بدهی/درآمد را صریح کنید.',
];

$findings[] = [
    'id' => 'MOD24-03',
    'title' => 'تأیید درآمد با الگوی check-then-act و بدون رویداد',
    'severity' => 'متوسط',
    'where' => 'app/Controllers/Admin/ContentController.php:473-497',
    'desc' => 'ابتدا find و بررسی status خوانده می‌شود و سپس update بی‌قید اجرا می‌شود. برخلاف approve/reject محتوا (ContentService.php:238-248 و 305-316) که CAS دارند، اینجا هیچ شرط وضعیت در UPDATE نیست و نتیجهٔ update فقط برای پیام استفاده می‌شود.',
    'impact' => 'دو ادمین هم‌زمان می‌توانند رکوردی را که در فاصلهٔ خواندن تا نوشتن لغو/پرداخت شده، دوباره «تأیید» کنند؛ reviewed_by/reviewed_at آخرین نویسنده را ثبت می‌کند و رکورد رویداد/ممیزی ندارد.',
    'fix' => 'UPDATE ... WHERE id=? AND status=\'pending\' با بررسی rowCount، سپس ثبت رویداد در outbox (مانند content.approved) و بازگرداندن خطای صریح در صورت رقابت.',
];

$findings[] = [
    'id' => 'MOD24-04',
    'title' => 'سقف «محتوای در انتظار» با وضعیت under_review دور زده می‌شود',
    'severity' => 'متوسط',
    'where' => 'app/Services/ContentService.php:781-788؛ app/Models/ContentSubmission.php:462-475',
    'desc' => 'hasMaxPendingSubmissions فقط STATUS_PENDING را می‌شمارد، در حالی که مدل از قبل متد صحیح hasPendingSubmission را دارد که pending و under_review را با هم می‌شمارد و هیچ‌جا صدا زده نمی‌شود. هر محتوایی که به under_review برود سهمیه را آزاد می‌کند.',
    'impact' => 'کاربر می‌تواند به تعداد نامحدود محتوا در وضعیت «در حال بررسی» انبار کند (سقف پیش‌فرض ۱) و صف بررسی ادمین را پر کند.',
    'fix' => 'از hasPendingSubmission استفاده کنید یا countByUser را برای هر دو وضعیت جمع بزنید؛ تست واحد برای هر دو وضعیت اضافه شود.',
];

$findings[] = [
    'id' => 'MOD24-05',
    'title' => 'تشخیص لینک تکراری فقط تطابق دقیق رشته است',
    'severity' => 'متوسط',
    'where' => 'app/Models/ContentSubmission.php:484-500؛ app/Services/ContentService.php:855-886',
    'desc' => 'isUrlExists با تساوی کامل video_url کار می‌کند، در حالی که اعتبارسنجی فقط پیشوند را می‌سنجد؛ یک ویدیو با https/http متفاوت، پارامتر اضافی (?t=، &list=)، نسخهٔ youtu.be و youtube.com/watch یا اسلش انتهایی، چند رکورد مستقل می‌سازد.',
    'impact' => 'یک ویدیو می‌تواند چند بار ثبت و برای هر رکورد درآمد جداگانه پرداخت شود؛ کنترل «تکراری نبودن» عملاً قابل دور زدن است.',
    'fix' => 'نرمال‌سازی URL پیش از مقایسه (scheme/host کوچک، حذف query و fragment، استخراج شناسهٔ ویدیو برای آپارات/یوتیوب) و ذخیرهٔ url_hash یکتا؛ ایندکس یکتا روی (platform, url_hash).',
];

$findings[] = [
    'id' => 'MOD24-06',
    'title' => 'وضعیت رد/تعلیق بن‌بست است (بدون ارسال مجدد یا رفع تعلیق)',
    'severity' => 'متوسط',
    'where' => 'app/Services/ContentService.php:288-347 و 357-367 و 680-699؛ routes/user.php:191-195',
    'desc' => 'هیچ مسیری برای ویرایش، حذف، ارسال مجدد یا رفع تعلیق وجود ندارد: publish فقط از approved مجاز است، suspend از approved/published به suspended می‌رود و راه بازگشتی ندارد، و چون isUrlExists رکوردهای rejected را هم می‌شمارد، همان لینک دیگر هرگز قابل ارسال نیست.',
    'impact' => 'کاربری که محتوایش با دلیل قابل رفع رد شده (مثلاً عنوان نامناسب) برای همیشه از همان ویدیو محروم می‌شود؛ ادمین هم نمی‌تواند تعلیق اشتباه را برگرداند و باید در DB دستی اصلاح کند.',
    'fix' => 'گذارهای صریح unsuspend (suspended→published/approved) و resubmit (rejected→pending با نسخهٔ جدید) اضافه شود و در بررسی تکراری، رکوردهای rejected/soft-deleted نادیده گرفته شوند.',
];

$findings[] = [
    'id' => 'MOD24-07',
    'title' => 'خروجی CSV بی‌صدا به ۲۰۰ ردیف محدود می‌شود',
    'severity' => 'متوسط',
    'where' => 'app/Controllers/Admin/ContentController.php:314؛ app/Services/Search/AdminSearchProvider.php:170-188؛ app/Services/Search/AdminSearchGateway.php:154-157 و 252',
    'desc' => 'کنترلر ۵۰۰۰ ردیف می‌خواهد و Provider همان ۵۰۰۰ را می‌پذیرد، اما Gateway برای export هم به searchContent عادی فوروارد می‌کند و searchTable سقف سخت min(200, limit) دارد.',
    'impact' => 'گزارش مالی/عملیاتی ناقص دانلود می‌شود و کاربر هیچ هشدار یا شمارنده‌ای از بریدگی نمی‌بیند (فایل با هدر کامل اما ۲۰۰ ردیف).',
    'fix' => 'برای export یک مسیر مستقل با سقف مشخص و صفحه‌بندی داخلی (batch) بسازید، یا سقف searchTable را به پارامتر صریح scope گره بزنید و در پاسخ تعداد کل/بریده‌شدن را برگردانید.',
];

$findings[] = [
    'id' => 'MOD24-08',
    'title' => 'در حالت جستجو، نام کاربر از فهرست ادمین حذف می‌شود',
    'severity' => 'متوسط',
    'where' => 'app/Services/Search/AdminSearchGateway.php:51 و 289-293؛ views/admin/content/index.php:128',
    'desc' => 'رجیستری برای content یک JOIN به users دارد اما SELECT همیشه فقط «{$alias}.*» است؛ بنابراین user_name/user_email در نتایج نیست و ویو به «نامشخص» برمی‌گردد.',
    'impact' => 'هنگام جستجو (سناریوی اصلی بررسی ادمین) ستون کاربر بی‌مصرف می‌شود و ادمین نمی‌تواند محتوا را به کاربر نسبت دهد.',
    'fix' => 'برای ماژول content، انتخاب صریح cs.*, u.full_name AS user_name, u.email AS user_email را در رجیستری/ساخت SELECT پشتیبانی کنید (ویو از قبل همین نام‌ها را می‌خواند).',
];

$findings[] = [
    'id' => 'MOD24-09',
    'title' => 'گزارش مالی ارزها را مخلوط می‌کند و «پرداخت‌شده» را اشتباه محاسبه می‌کند',
    'severity' => 'متوسط',
    'where' => 'app/Models/ContentRevenue.php:304-319',
    'desc' => 'getFinancialStats همهٔ ردیف‌ها را بدون GROUP BY currency جمع می‌زند، در حالی که هر رکورد می‌تواند irt یا usdt باشد. هم‌زمان total_user_paid مجموع net_user_amount در همهٔ وضعیت‌ها (از جمله pending و cancelled) است، در حالی که فیلد paid_amount جداگانه برای همین کار وجود دارد.',
    'impact' => 'کارت‌های «درآمد کل» و «پرداخت‌شده» در پنل ادمین عددی بی‌معنا (اختلاط تومان و تتر) یا متورم نشان می‌دهند و مبنای تصمیم مالی می‌شوند.',
    'fix' => 'آمار را بر اساس currency گروه‌بندی و در ویو به تفکیک نمایش دهید؛ total_user_paid را حذف یا به «جمع خالص همهٔ وضعیت‌ها» تغییر نام دهید و paid_amount را مبنا بگیرید.',
];

$findings[] = [
    'id' => 'MOD24-10',
    'title' => 'جمع درآمد کاربر بدون فیلتر is_deleted محاسبه می‌شود',
    'severity' => 'متوسط',
    'where' => 'app/Models/ContentSubmission.php:241-248 در برابر app/Models/ContentRevenue.php:160-177؛ views/user/content/index.php:84 و 185-186',
    'desc' => 'در getUserContentData، جمع total_paid/total_pending از content_revenues بدون «is_deleted = 0» گرفته می‌شود، اما getTotalUserRevenue (که در همان صفحه برای کارت‌های درآمد استفاده می‌شود) این فیلتر را دارد.',
    'impact' => 'دو عدد متفاوت برای یک مفهوم در یک صفحه؛ رکوردهای حذف‌شده در یک کارت شمرده می‌شوند و در کارت دیگر نه.',
    'fix' => 'به کوئری getUserContentData شرط is_deleted = 0 اضافه شود و برای حذف دوپلیکیشن، منبع واحد (getTotalUserRevenue) در هر دو کارت استفاده شود.',
];

$findings[] = [
    'id' => 'MOD24-11',
    'title' => 'قانون «دو ماه پس از تأیید» در سطح کاربر سنجیده می‌شود، نه همان محتوا',
    'severity' => 'متوسط',
    'where' => 'app/Models/ContentSubmission.php:512-539؛ app/Services/ContentService.php:437-442؛ متن تعهدنامه: app/Services/ContentService.php:47',
    'desc' => 'getActiveMonths از MIN(approved_at) همهٔ محتواهای کاربر محاسبه می‌شود. بنابراین کاربری که یک محتوای قدیمی دارد، برای محتوای تازه‌تأییدشده هم بلافاصله واجد ثبت درآمد است. متن تعهدنامه و راهنمای UI صریحاً «دو ماه اول پس از تأیید» (per content) را گفته‌اند.',
    'impact' => 'اجرای نادرست قرارداد: درآمد محتوای تازه در ماه اول پرداخت می‌شود؛ همچنین متن تعهدنامه (سند حقوقی) با رفتار سیستم نمی‌خواند.',
    'fix' => 'مبنای انتظار را approved_at همان submission قرار دهید (و در صورت نیاز هر دو شرط: دو ماه از تأیید محتوا و دو ماه از اولین تأیید کاربر)، سپس متن ویو/تعهدنامه را با هم هم‌تراز کنید.',
];

$findings[] = [
    'id' => 'MOD24-12',
    'title' => 'پیش‌نمایش محاسبهٔ فرم ادمین با محاسبهٔ واقعی سرور اختلاف دارد',
    'severity' => 'متوسط',
    'where' => 'views/admin/content/revenue-create.php:14؛ public/assets/js/admin/content.js:181 و 197-200؛ app/Services/ContentService.php:1007-1041',
    'desc' => 'پیش‌نمایش سهم کاربر را همیشه «۱۰۰ منهای سهم سایت» می‌گیرد و پاداش سطح (فعال/حرفه‌ای تا ۸۰٪) را نمی‌شناسد، در حالی که سرور همان پاداش را اعمال می‌کند.',
    'impact' => 'ادمین پیش از ثبت، عددی غیرواقعی (مثلاً ۶۰٪) می‌بیند و رکورد با ۷۰٪ ذخیره می‌شود؛ اعتماد به فرم و بازبینی مالی از دست می‌رود.',
    'fix' => 'درصد سهم کاربر (و سطح) را از سرور در data-attribute بدهید یا پیش‌نمایش را حذف و فقط خلاصهٔ ذخیره‌شده را نشان دهید.',
];

$findings[] = [
    'id' => 'MOD24-13',
    'title' => 'مسیر لغو درآمد وجود ندارد؛ وضعیت cancelled مرده است',
    'severity' => 'متوسط',
    'where' => 'app/Models/ContentRevenue.php:22؛ app/Controllers/Admin/ContentController.php:471-507؛ views/admin/content/revenues.php:18 و 98-102',
    'desc' => 'ثابت STATUS_CANCELLED تعریف شده و ویوها برچسب «لغو شده» دارند، اما هیچ کد یا اندپوینتی این وضعیت را ست نمی‌کند؛ تنها اقدام‌های موجود «تأیید» و «پرداخت» است.',
    'impact' => 'رکورد درآمد اشتباه (مثلاً دورهٔ تکراری یا مبلغ غلط) فقط دو سرنوشت دارد: پرداخت شود یا با SQL دستی اصلاح شود؛ هیچ راه ممیزی‌شده‌ای برای لغو نیست.',
    'fix' => 'اکشن cancel با دلیل، CAS روی وضعیت‌های pending/approved و رویداد ممیزی اضافه شود؛ رکوردهای cancelled از آمار «در انتظار» و از پرداخت حذف شوند.',
];

$findings[] = [
    'id' => 'MOD24-14',
    'title' => 'لینک اقدام اعلان‌های محتوا گم می‌شود',
    'severity' => 'کم',
    'where' => 'app/Listeners/ContentEventListeners.php:328-331 و 394-397؛ app/Services/Notification/NotificationService.php:126-150؛ views/user/notifications/index.php:72',
    'desc' => 'Listenerها action_url را داخل آرایهٔ data می‌گذارند، اما ستون action_url جدول اعلان از پارامتر named $actionUrl پر می‌شود و data فقط در ستون data ذخیره می‌شود؛ ویو هم فقط action_url ستون را می‌خواند.',
    'impact' => 'اعلان «تأیید شد» و «منتشر شد» دکمهٔ میان‌بر به صفحهٔ محتوا ندارد؛ کاربر باید دستی مسیر را پیدا کند.',
    'fix' => 'در هر سه فراخوانی، actionUrl: "/content/{$submissionId}" را به‌صورت پارامتر named پاس دهید (و action_url را از data حذف کنید).',
];

$findings[] = [
    'id' => 'MOD24-15',
    'title' => 'ثبت انتشار بدون CAS (رقابت دو ادمین)',
    'severity' => 'کم',
    'where' => 'app/Services/ContentService.php:357-383',
    'desc' => 'وضعیت approved خوانده می‌شود و سپس Model::update بدون شرط وضعیت اجرا می‌شود؛ برخلاف approve/reject که CAS دارند.',
    'impact' => 'دو درخواست هم‌زمان هر دو موفق گزارش می‌شوند، published_url/published_by دومی اولی را بازنویسی می‌کند و رویداد content.published دو بار منتشر می‌شود (اعلان تکراری).',
    'fix' => 'UPDATE ... WHERE id=? AND status=\'approved\' و بررسی rowCount پیش از ثبت رویداد.',
];

$findings[] = [
    'id' => 'MOD24-16',
    'title' => 'محدودیت طول در مدل بر مبنای بایت است، نه کاراکتر',
    'severity' => 'کم',
    'where' => 'app/Models/ContentSubmission.php:597-611 در برابر core/Validator.php:177 و 204',
    'desc' => 'اعتبارسنج درخواست از mb_strlen استفاده می‌کند (کاراکتر)، اما validateCreateData از strlen (بایت). عنوان ۱۵۰ کاراکتری فارسی یا توضیح ۱۲۰۰ کاراکتری فارسی از فیلتر اول رد می‌شود ولی در مدل استثنا می‌خورد.',
    'impact' => 'کاربر پیام عمومی «خطا در ثبت محتوا. لطفاً دوباره تلاش کنید.» می‌گیرد، بدون خطای فیلد؛ نرخ شکست ظاهری بالا و پشتیبانی بی‌دلیل.',
    'fix' => 'در مدل از mb_strlen استفاده شود و پیام خطا به BusinessException با نام فیلد تبدیل شود تا در فرم نمایش داده شود.',
];

$findings[] = [
    'id' => 'MOD24-17',
    'title' => 'فیلتر دسته‌بندی در پنل ادمین بی‌اثر است',
    'severity' => 'کم',
    'where' => 'app/Controllers/Admin/ContentController.php:51؛ app/Models/ContentSubmission.php:300-326 و 360-386؛ app/Services/Search/AdminSearchGateway.php:51',
    'desc' => 'کنترلر پارامتر category را می‌خواند و به مدل/جستجو می‌دهد، اما نه مدل و نه رجیستری جستجو آن را اعمال می‌کنند و فرم ویو هم فیلد دسته‌بندی ندارد.',
    'impact' => 'هر لینک یا یکپارچه‌سازی آینده با ?category=... بی‌صدا همهٔ محتواها را برمی‌گرداند (فیلتر نادیده گرفته می‌شود).',
    'fix' => 'یا شرط category را با allowlist مقادیر به getAll/countAll و فیلترهای رجیستری اضافه کنید، یا پارامتر را از کنترلر حذف کنید.',
];

$findings[] = [
    'id' => 'MOD24-18',
    'title' => 'فهرست «محتواهای من» صفحه‌بندی ندارد',
    'severity' => 'کم',
    'where' => 'app/Controllers/User/ContentController.php:52-95؛ views/user/content/index.php:79-114 در برابر 211',
    'desc' => 'hubData برای فهرست محتواها total/currentPage/totalPages را محاسبه می‌کند، اما پنل overview هیچ لینک صفحه‌بندی ندارد؛ فقط فهرست درآمدها صفحه‌بندی دارد.',
    'impact' => 'کاربری که بیش از ۱۰ محتوا دارد فقط ۱۰ مورد اول را می‌بیند و راهی برای دیدن بقیه (جز تغییر دستی ?page=) ندارد.',
    'fix' => 'partial صفحه‌بندی موجود را با حفظ status و section=overview به پنل اول اضافه کنید.',
];

$findings[] = [
    'id' => 'MOD24-19',
    'title' => 'در جزئیات محتوا، وضعیت درآمد نمایش داده نمی‌شود',
    'severity' => 'کم',
    'where' => 'views/user/content/show.php:52-63',
    'desc' => 'برای هر رکورد درآمد فقط دوره و «خالص» چاپ می‌شود؛ pending/approved/paid و ارز رکورد نمایش داده نمی‌شود (برخلاف صفحهٔ فهرست درآمدها که وضعیت دارد).',
    'impact' => 'کاربر مبلغ پرداخت‌نشده را با پرداخت‌شده اشتباه می‌گیرد و تیکت پشتیبانی می‌سازد.',
    'fix' => 'برچسب وضعیت و واحد پول (currency_label) مانند views/user/content/index.php:192-205 اضافه شود.',
];

$findings[] = [
    'id' => 'MOD24-20',
    'title' => 'نتیجهٔ به‌روزرسانی وضعیت پس از پرداخت نادیده گرفته می‌شود',
    'severity' => 'کم',
    'where' => 'app/Services/ContentService.php:641-646 و 694-699',
    'desc' => 'خروجی revenueModel->update و submissionModel->update بررسی نمی‌شود؛ تابع در هر دو حالت success برمی‌گرداند. در payRevenue اگر UPDATE صفر ردیف بزند، واریز انجام شده اما وضعیت paid ثبت نمی‌شود (کلید idempotency از پرداخت دوباره جلوگیری می‌کند).',
    'impact' => 'رکورد درآمد در وضعیت approved می‌ماند در حالی که پول واریز شده؛ گزارش‌ها و تلاش بعدی ادمین گمراه‌کننده می‌شود.',
    'fix' => 'خروجی update را بررسی و در صورت false استثنا بزنید تا rollback رخ دهد؛ برای تعلیق هم همین‌گونه شکست را صریح کنید.',
];

$findings[] = [
    'id' => 'MOD24-21',
    'title' => 'معنای تنظیم سقف پاداش با کد یکی نیست',
    'severity' => 'کم',
    'where' => 'app/Services/Settings/SettingsCatalog.php:129-133؛ app/Services/ContentService.php:1018-1028',
    'desc' => 'توضیح تنظیم content_professional_max_percent «سقف درصد پاداش» است، اما کد آن را سقف «کل سهم کاربر» می‌گیرد: min(base+bonus, max). اگر ادمین آن را ۱۲ (یعنی حداکثر ۱۲٪ پاداش) بگذارد، نتیجه max(base, 12) = base می‌شود و پاداش عملاً صفر می‌شود.',
    'impact' => 'تنظیم درست از دید ادمین، رفتار معکوس تولید می‌کند و چون سکوت است، تا شکایت کاربران دیده نمی‌شود.',
    'fix' => 'یا فرمول را به «پاداش = min(bonus, bonusCap)» تغییر دهید (و سقف کل را جدا کنید)، یا برچسب/توضیح تنظیم را به «سقف سهم کاربر» اصلاح کنید.',
];

$findings[] = [
    'id' => 'MOD24-22',
    'title' => 'محاسبهٔ پول با float و گرد کردن دو رقم',
    'severity' => 'کم',
    'where' => 'app/Services/ContentService.php:967-997؛ اسکیما: database/migrations/2026_06_20_0007_content_phase1_schema_route_compat.sql:49-58',
    'desc' => 'همهٔ مبالغ با float_value و round(..., 2) محاسبه می‌شوند، در حالی که ستون‌ها DECIMAL(24,8) هستند و پروژه در مسیرهای دیگر از bcmath استفاده می‌کند. برای USDT (۸ رقم اعشار) دو رقم گرد کردن، خطای واقعی است.',
    'impact' => 'اختلاف سنت/واحد در هر رکورد، جمع سهم‌ها با درآمد کل برابر نمی‌شود و در حجم بالا اختلاف انباشته می‌شود.',
    'fix' => 'محاسبه را با bcmath و scale=8 انجام دهید (bcadd/bcmul/bcdiv) و گرد کردن نهایی را فقط هنگام نمایش اعمال کنید.',
];

$findings[] = [
    'id' => 'MOD24-23',
    'title' => 'ارسال محتوا rate limit و گارد ضدتقلب ندارد',
    'severity' => 'کم',
    'where' => 'app/Services/ContentService.php:125-212؛ routes/user.php:193',
    'desc' => 'تنها محدودیت، سقف محتوای pending است. برخلاف تسک سئو و تسک سفارشی که سقف روزانه/ساعتی و بررسی IP دارند، اینجا نه سقف روزانه است و نه ثبت IP/فینگرprint برای تحلیل سوءاستفاده (IP فقط در تعهدنامه ذخیره می‌شود).',
    'impact' => 'با دور زدن سقف pending (MOD24-04) و تنوع‌دادن URL (MOD24-05) می‌توان حجم بالایی محتوای تکراری/بی‌ارزش ثبت کرد.',
    'fix' => 'سقف روزانهٔ ارسال از تنظیمات + شمارش بر اساس user/IP و ثبت رخداد سوءاستفاده در fraud log اضافه شود؛ همین قواعد در لایهٔ سرویس اعمال شود نه فقط کنترلر.',
];

foreach ($findings as $f) {
    foreach (finding($f) as $b) {
        $blocks[] = $b;
    }
}

$blocks[] = pageBreak();

$blocks[] = heading('۴) کنترل‌هایی که در همین پاس سالم بودند', 1);
$blocks[] = para('برای پرهیز از سیاه‌نمایی، موارد زیر بررسی و سالم تشخیص داده شد:');
$blocks[] = bullet('CAS در تأیید/رد محتوا: QueryBuilder::update در core/QueryBuilder.php:1061-1063 با rowCount برمی‌گردد و Model::update (core/Model.php:826-830) آن را به bool تبدیل می‌کند؛ بنابراین بررسی if (!$claimed) در ContentService.php:246 و 314 معتبر است.');
$blocks[] = bullet('ثبت درآمد: قفل ردیف submission با SELECT ... FOR UPDATE (ContentService.php:454-458) به‌همراه ایندکس یکتای دورهٔ زنده (2026_09_21_0002) از دو رکورد درآمد برای یک (submission, period) جلوگیری می‌کند.');
$blocks[] = bullet('پرداخت: findForUpdate + تراکنش + کلید idempotency در wallet باعث می‌شود تلاش دوباره پول دوم واریز نکند (ContentService.php:597-657).');
$blocks[] = bullet('گیت KYC روی POST و GET (User/ContentController.php:105-118، 143-155 و 179-200) و CSRF روی همهٔ POSTهای ادمین (routes/admin.php:65 و 282-295).');
$blocks[] = bullet('تعلیق، اعلان کاربر را از طریق outbox می‌فرستد (ContentService.php:705-721) و listenerها در AppServiceProvider.php:357-370 واقعاً register شده‌اند (رویداد مرده نداریم).');
$blocks[] = bullet('خروجی‌های ویو برای title/description/rejection_reason همه escape شده‌اند (e/nl2br)؛ مسیر XSS ذخیره‌شده در این بخش دیده نشد.');
$blocks[] = bullet('تفکیک مالکیت در show کاربر با کاربر جاری بررسی می‌شود (User/ContentController.php:258-262) و PDO با EMULATE_PREPARES=false (core/Database.php:266) نوع user_id را int برمی‌گرداند، پس مقایسهٔ سختگیرانه درست کار می‌کند.');

$blocks[] = heading('۵) اعتبارسنجی انجام‌شده', 1);
$blocks[] = table([
    ['بررسی', 'نتیجه'],
    ['php -l روی ۸ فایل PHP بخش', 'بدون خطای نحوی'],
    ['PHPUnit: tests/Unit/Services/ContentServiceTest.php + S25ServicesContentOpsSecurityPinningTest.php', 'OK (۵ تست، ۷ assertion)'],
    ['بازتولید عددی فرمول تقسیم درآمد', 'عادی ۱۰۰٪، فعال ۱۰۵٪، حرفه‌ای ۱۱۰٪ از درآمد کل'],
    ['بررسی اسکیما و وجود ستون‌های مورد استفاده', 'ستون‌های درآمد/تعهدنامه/انتشار موجودند (migration 0007)'],
    ['بررسی register شدن listenerها', 'content.approved/rejected/published و payment_recorded ثبت شده‌اند'],
], [5200, 3600]);

$blocks[] = heading('۶) آنچه تأیید نشد', 1);
$blocks[] = para('برای صداقت گزارش، این موارد در این پاس انجام نشد و ادعای پوشش آن‌ها را نمی‌کنم:');
$blocks[] = bullet('اجرای سناریوی واقعی HTTP روی محیط زنده (ورود ادمین، ثبت درآمد، تأیید، پرداخت) و سنجش تغییرات واقعی DB؛ همهٔ یافته‌ها از کد و اسکیما استخراج شده‌اند.');
$blocks[] = bullet('تست بار/همزمانی برای اثبات عملی رقابت در MOD24-03 و MOD24-15 (استدلال از الگوی کد است، نه از اجرای دو درخواست هم‌زمان).');
$blocks[] = bullet('رندر بصری فایل Word؛ فقط صحت ساختار OOXML، باز شدن zip و وجود متن بررسی شده است (Word/LibreOffice روی این سیستم نصب نیست).');
$blocks[] = bullet('بررسی ماژول‌های همسایه (۲۲ و ۲۳) در این پاس تکرار نشد؛ گزارش ۲۳ قبلاً کامل بود.');

$blocks[] = heading('۷) ترتیب پیشنهادی اصلاح', 1);
$blocks[] = table([
    ['گام', 'اقدام', 'یافته‌ها'],
    ['۱', 'بستن نشت مالی تقسیم سهم (invariant + فرمول)', 'MOD24-01'],
    ['۲', 'گره‌زدن پرداخت به وضعیت محتوا و لغو درآمدهای معلق در تعلیق', 'MOD24-02، MOD24-13'],
    ['۳', 'اتمیک‌کردن تأیید/انتشار و بررسی نتیجهٔ update', 'MOD24-03، MOD24-15، MOD24-20'],
    ['۴', 'سخت‌کردن ضدتکرار و سقف‌ها (URL نرمال، under_review، سقف روزانه)', 'MOD24-04، MOD24-05، MOD24-23'],
    ['۵', 'رفع بن‌بست وضعیت‌ها و صفحه‌بندی/نمایش وضعیت', 'MOD24-06، MOD24-18، MOD24-19'],
    ['۶', 'اصلاح گزارش‌ها (CSV، جستجو، ارز، is_deleted، پیش‌نمایش)', 'MOD24-07 تا MOD24-12'],
    ['۷', 'پاک‌سازی معنایی تنظیمات و دقت اعشار', 'MOD24-21، MOD24-22'],
], [700, 5600, 2300]);

$blocks[] = para('پایان گزارش — بخش ۲۴.', true, 11, '404040', 'center', 0);

$document = documentXml($blocks);
$date = gmdate('Y-m-d\TH:i:s\Z');
$title = 'گزارش بخش ۲۴ — محتوا و درآمد محتوا';

$outPath = __DIR__ . '/../REPORT-MODULE24-CONTENT-fa.docx';
if (is_file($outPath)) {
    unlink($outPath);
}

$zip = new ZipArchive();
if ($zip->open($outPath, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "cannot create docx\n");
    exit(1);
}

$zip->addFromString('[Content_Types].xml', contentTypesXml());
$zip->addFromString('_rels/.rels', rootRelsXml());
$zip->addFromString('word/document.xml', $document);
$zip->addFromString('word/styles.xml', stylesXml());
$zip->addFromString('word/_rels/document.xml.rels', docRelsXml());
$zip->addFromString('docProps/core.xml', coreXml($title, $date));
$zip->addFromString('docProps/app.xml', appXml());
$zip->close();

$size = filesize($outPath);
$paras = substr_count($document, '<w:p>') + substr_count($document, '<w:p ');
$tables = substr_count($document, '<w:tbl>');
fwrite(STDOUT, "built: {$outPath} ({$size} bytes), paragraphs≈{$paras}, tables={$tables}\n");
