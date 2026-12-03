<?php
$title = 'سیاست حریم خصوصی';
ob_start();
?>
<?php $extra_css = '<link rel="stylesheet" href="' . asset('assets/css/views/static-pages.css') . '">'; ?>

<div class="acc-wrap">
    <section class="acc-hero">
        <div class="acc-hero__main">
            <div class="acc-hero__icon"><i class="material-icons">privacy_tip</i></div>
            <div>
                <div class="acc-hero__eyebrow">Chortke Platform</div>
                <h1 class="acc-hero__title">سیاست حریم خصوصی</h1>
                <p class="acc-hero__sub">اطلاعات شما برای ما امانت است</p>
            </div>
        </div>
        <div class="acc-hero__side">
            <a href="<?= url('/login') ?>" class="acc-btn acc-btn-primary"><i class="material-icons">login</i> ورود به پلتفرم</a>
        </div>
    </section>

    <div class="container">
        <!-- خلاصه تصویری -->
        <div class="acc-grid-4">
            <?php
            $boxes = [
                ['lock','#0284c7','رمزگذاری اطلاعات','داده‌های شما با SSL رمزگذاری می‌شود'],
                ['enhanced_encryption','#16a34a','عدم فروش داده','اطلاعات شما به هیچ‌کس فروخته نمی‌شود'],
                ['delete_forever','#ea580c','حق حذف','می‌توانی حساب و داده‌هایت را حذف کنی'],
                ['notifications','#9333ea','اطلاع‌رسانی','از هر تغییر مطلع می‌شوی'],
            ];
            foreach ($boxes as [$icon, $color, $title_box, $desc]): ?>
            <div class="acc-privacy-box">
                <div class="icon-wrap" style="background: <?= e($color) ?>22; color: <?= e($color) ?>;">
                    <span class="material-icons"><?= e($icon) ?></span>
                </div>
                <h6><?= e($title_box) ?></h6>
                <p><?= e($desc) ?></p>
            </div>
            <?php endforeach; ?>
        </div>

        <main class="acc-content-card">
            <h2>۱. اطلاعاتی که جمع‌آوری می‌کنیم</h2>
            <p>برای ارائه خدمات، اطلاعات زیر را جمع‌آوری می‌کنیم:</p>
            <ul>
                <li>نام، نام خانوادگی، ایمیل و شماره موبایل هنگام ثبت‌نام</li>
                <li>اطلاعات هویتی (کارت ملی و سلفی) برای احراز هویت</li>
                <li>اطلاعات کارت‌های بانکی برای پرداخت و برداشت</li>
                <li>آدرس IP، نوع مرورگر و اطلاعات دستگاه برای امنیت</li>
                <li>تاریخچه فعالیت‌ها، تراکنش‌ها و تسک‌ها</li>
            </ul>

            <h2>۲. نحوه استفاده از اطلاعات</h2>
            <p>اطلاعات جمع‌آوری‌شده صرفاً برای اهداف زیر استفاده می‌شود:</p>
            <ul>
                <li>احراز هویت و جلوگیری از تقلب</li>
                <li>پردازش تراکنش‌های مالی</li>
                <li>ارسال اعلان‌ها و اطلاعیه‌های مهم</li>
                <li>بهبود خدمات و تجربه کاربری</li>
                <li>رعایت الزامات قانونی</li>
            </ul>

            <h2>۳. حفاظت از اطلاعات</h2>
            <ul>
                <li>تمامی ارتباطات با SSL/TLS رمزگذاری می‌شوند</li>
                <li>رمزهای عبور با الگوریتم Argon2id هش می‌شوند</li>
                <li>اطلاعات پرداخت با استانداردهای PCI-DSS حفظ می‌شوند</li>
                <li>دسترسی به اطلاعات محدود به کارکنان مجاز است</li>
                <li>سیستم تشخیص نفوذ ۲۴ ساعته فعال است</li>
            </ul>

            <h2>۴. اشتراک‌گذاری اطلاعات</h2>
            <p>اطلاعات شما <strong>هرگز</strong> به دلایل تجاری به اشخاص ثالث فروخته نمی‌شود. اطلاعات فقط در موارد زیر ممکن است به اشتراک گذاشته شود:</p>
            <ul>
                <li>الزامات قانونی و دستورات قضایی</li>
                <li>درگاه‌های پرداخت برای پردازش تراکنش‌ها</li>
                <li>سرویس‌های امنیتی برای جلوگیری از تقلب</li>
            </ul>

            <h2>۵. حقوق کاربران</h2>
            <ul>
                <li><strong>دسترسی:</strong> می‌توانی کلیه اطلاعات خود را مشاهده کنی</li>
                <li><strong>اصلاح:</strong> اطلاعات نادرست را از طریق پنل تصحیح کن</li>
                <li><strong>حذف:</strong> با درخواست به پشتیبانی، حساب و داده‌هایت حذف می‌شود</li>
                <li><strong>محدودیت پردازش:</strong> می‌توانی درخواست محدودیت پردازش بدی</li>
            </ul>

            <h2>۶. کوکی‌ها</h2>
            <p>سایت از کوکی‌های ضروری برای عملکرد و از کوکی‌های تحلیلی برای بهبود تجربه استفاده می‌کند. می‌توانی کوکی‌های غیرضروری را در مرورگر خود غیرفعال کنی.</p>

            <h2>۷. تغییرات در سیاست</h2>
            <p>هرگونه تغییر در این سیاست از طریق ایمیل و اعلان در پنل کاربری اطلاع‌رسانی می‌شود. ادامه استفاده از سایت پس از اطلاع‌رسانی به منزله پذیرش تغییرات است.</p>

            <h2>۸. تماس</h2>
            <p>برای سوالات مرتبط با حریم خصوصی می‌توانی از طریق <a href="<?= url('/contact') ?>">صفحه تماس با ما</a> یا ایمیل <a href="mailto:<?= e(setting('contact_email','privacy@chortke.ir')) ?>"><?= e(setting('contact_email','privacy@chortke.ir')) ?></a> با ما در ارتباط باشی.</p>
        </main>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.guest');
?>