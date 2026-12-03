<?php
$title = 'قوانین و مقررات';
ob_start();
?>
<?php $extra_css = '<link rel="stylesheet" href="' . asset('assets/css/views/static-pages.css') . '">'; ?>

<div class="acc-wrap">
    <section class="acc-hero">
        <div class="acc-hero__main">
            <div class="acc-hero__icon"><i class="material-icons">gavel</i></div>
            <div>
                <div class="acc-hero__eyebrow">Chortke Platform</div>
                <h1 class="acc-hero__title">قوانین و مقررات</h1>
                <p class="acc-hero__sub">لطفاً پیش از استفاده از خدمات چرتکه این قوانین را مطالعه کنید</p>
            </div>
        </div>
        <div class="acc-hero__side">
            <a href="<?= url('/login') ?>" class="acc-btn acc-btn-primary"><i class="material-icons">login</i> ورود به پلتفرم</a>
        </div>
    </section>

    <div class="container">
        <div class="acc-grid-legal">
            
            <!-- فهرست مطالب -->
            <aside class="acc-toc-card">
                <h6><span class="material-icons">list</span> فهرست مطالب</h6>
                <ol>
                    <li><a href="#section-1">کلیات و تعاریف</a></li>
                    <li><a href="#section-2">شرایط ثبت‌نام</a></li>
                    <li><a href="#section-3">تعهدات کاربر</a></li>
                    <li><a href="#section-4">قوانین مالی و کیف پول</a></li>
                    <li><a href="#section-5">تسک‌ها و فعالیت‌ها</a></li>
                    <li><a href="#section-6">سرمایه‌گذاری</a></li>
                    <li><a href="#section-7">ممنوعیت‌ها</a></li>
                    <li><a href="#section-8">تغییرات و خاتمه</a></li>
                </ol>
            </aside>

            <!-- محتوای اصلی -->
            <main class="acc-content-card">
                <div class="acc-alert-box">
                    <span class="material-icons">info</span>
                    <div>با ثبت‌نام در چرتکه، شما این قوانین را خوانده و پذیرفته‌اید. آخرین بروزرسانی: <strong>بهار ۱۴۰۴</strong></div>
                </div>

                <div id="section-1" class="terms-section">
                    <h2><span class="terms-section-number">۱</span> کلیات و تعاریف</h2>
                    <p>چرتکه یک پلتفرم آنلاین برای کسب درآمد از طریق انجام تسک، تبلیغات، سرمایه‌گذاری و سایر فعالیت‌های دیجیتال است.</p>
                    <ul>
                        <li>«سایت» به چرتکه و تمامی زیرمجموعه‌های آن اطلاق می‌شود</li>
                        <li>«کاربر» هر شخص حقیقی است که در سایت ثبت‌نام کرده</li>
                        <li>«تسک» به فعالیت‌هایی گفته می‌شود که با انجام آن‌ها درآمد کسب می‌کنید</li>
                        <li>«موجودی» به مبلغ تومانی یا تتری در کیف پول کاربر گفته می‌شود</li>
                    </ul>
                </div>

                <div id="section-2" class="terms-section">
                    <h2><span class="terms-section-number">۲</span> شرایط ثبت‌نام</h2>
                    <ul>
                        <li>حداقل سن ثبت‌نام ۱۸ سال تمام است</li>
                        <li>هر شخص فقط مجاز به داشتن یک حساب کاربری است</li>
                        <li>ثبت‌نام با اطلاعات واقعی و صحیح الزامی است</li>
                        <li>استفاده از VPN یا IP خارجی ممنوع است</li>
                        <li>شماره موبایل معتبر ایرانی الزامی است</li>
                    </ul>
                </div>

                <div id="section-3" class="terms-section">
                    <h2><span class="terms-section-number">۳</span> تعهدات کاربر</h2>
                    <ul>
                        <li>انجام صحیح و واقعی تسک‌ها (بدون استفاده از ربات یا ابزار خودکار)</li>
                        <li>عدم ثبت اطلاعات جعلی یا تکراری</li>
                        <li>رعایت قوانین شبکه‌های اجتماعی هنگام انجام تسک</li>
                        <li>عدم سوءاستفاده از سیستم معرفی (referral)</li>
                        <li>حفظ محرمانگی اطلاعات حساب کاربری</li>
                    </ul>
                </div>

                <div id="section-4" class="terms-section">
                    <h2><span class="terms-section-number">۴</span> قوانین مالی و کیف پول</h2>
                    <ul>
                        <li>واریز وجه فقط از طریق درگاه‌های رسمی سایت مجاز است</li>
                        <li>برداشت روزانه محدود به یک بار است</li>
                        <li>احراز هویت (KYC) برای برداشت وجه الزامی است</li>
                        <li>واریز کارت به کارت فقط از کارت بانکی ثبت‌شده کاربر مجاز است</li>
                        <li>سایت در قبال تراکنش‌های ناموفق ناشی از خطای کاربر مسئولیتی ندارد</li>
                        <li>کارمزد برداشت طبق تعرفه‌ای است که در پنل مدیریت اعلام می‌شود</li>
                    </ul>
                </div>

                <div id="section-5" class="terms-section">
                    <h2><span class="terms-section-number">۵</span> تسک‌ها و فعالیت‌ها</h2>
                    <ul>
                        <li>انجام هر تسک باید با مدرک معتبر (تصویر/ویدیو) همراه باشد</li>
                        <li>مدرک جعلی یا تکراری منجر به تعلیق حساب می‌شود</li>
                        <li>هر تسک دارای مهلت انجام مشخص است</li>
                        <li>درآمد تسک‌ها پس از تأیید مدیریت به کیف پول اضافه می‌شود</li>
                        <li>اعتراض به رد شدن تسک باید ظرف ۴۸ ساعت از طریق تیکت ارسال شود</li>
                    </ul>
                </div>

                <div id="section-6" class="terms-section">
                    <h2><span class="terms-section-number">۶</span> سرمایه‌گذاری</h2>
                    <div class="terms-tip">
                        <strong>توجه:</strong> سرمایه‌گذاری در چرتکه دارای ریسک است. مقدار سود و زیان طبق اعلام مدیریت اعمال می‌شود.
                    </div>
                    <ul>
                        <li>سرمایه‌گذاری بر اساس تتر (USDT) انجام می‌شود</li>
                        <li>برداشت سود فقط هفتگی امکان‌پذیر است</li>
                        <li>سرمایه‌گذاری در هر پلن تا پایان دوره قابل برداشت نیست</li>
                        <li>سود و زیان روزانه توسط تیم تریدینگ اعلام می‌شود</li>
                    </ul>
                </div>

                <div id="section-7" class="terms-section">
                    <h2><span class="terms-section-number">۷</span> ممنوعیت‌ها</h2>
                    <ul>
                        <li>استفاده از ابزار، ربات یا نرم‌افزار خودکار</li>
                        <li>داشتن بیش از یک حساب کاربری</li>
                        <li>تبانی بین کاربران برای کسب سود غیرواقعی</li>
                        <li>پول‌شویی یا هرگونه فعالیت غیرقانونی</li>
                        <li>انتشار محتوای غیراخلاقی یا غیرقانونی</li>
                        <li>فروش یا واگذاری حساب کاربری به دیگران</li>
                    </ul>
                </div>

                <div id="section-8" class="terms-section">
                    <h2><span class="terms-section-number" style="background:#dc2626;">۸</span> تغییرات و خاتمه</h2>
                    <ul>
                        <li>چرتکه حق تغییر این قوانین را در هر زمان دارد</li>
                        <li>تغییرات از طریق اعلانیه در سایت اطلاع‌رسانی می‌شود</li>
                        <li>نقض قوانین می‌تواند منجر به تعلیق یا حذف حساب شود</li>
                        <li>در صورت تعلیق، موجودی پس از بررسی قابل برداشت است</li>
                    </ul>
                </div>

            </main>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.guest');
?>