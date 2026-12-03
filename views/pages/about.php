<?php
$title = 'درباره چرتکه';
ob_start();
?>
<?php $extra_css = '<link rel="stylesheet" href="' . asset('assets/css/views/static-pages.css') . '">'; ?>

<div class="acc-wrap">
    <section class="acc-hero">
        <div class="acc-hero__main">
            <div class="acc-hero__icon"><i class="material-icons">info</i></div>
            <div>
                <div class="acc-hero__eyebrow">Chortke Platform</div>
                <h1 class="acc-hero__title">درباره چرتکه</h1>
                <p class="acc-hero__sub">پلتفرم جامع کسب درآمد آنلاین ایرانی در سطح استانداردهای Enterprise</p>
            </div>
        </div>
        <div class="acc-hero__side">
            <a href="<?= url('/login') ?>" class="acc-btn acc-btn-primary"><i class="material-icons">login</i> ورود به پلتفرم</a>
        </div>
    </section>

    <div class="container">
        <!-- معرفی -->
        <div class="acc-card acc-content-box text-center" style="margin-top: -30px;">
            <img src="<?= asset('images/logo-dark.png') ?>" alt="چرتکه" class="mb-4" style="max-width: 180px;">
            <h2>چرتکه چیست؟</h2>
            <p class="lead" style="max-width: 800px; margin: 0 auto;">چرتکه یک پلتفرم نوین برای کسب درآمد آنلاین است. با انجام تسک، راه‌اندازی کمپین تبلیغاتی، سرمایه‌گذاری تتری، و فعالیت در شبکه‌های اجتماعی می‌توانید درآمد واقعی داشته باشید.</p>
        </div>

        <!-- ویژگی‌ها -->
        <div class="acc-grid-3">
            <?php
            $features = [
                ['task_alt','#4caf50','انجام تسک','از لایک اینستاگرام تا نصب اپ. تسک‌های متنوع با پرداخت فوری.'],
                ['campaign','#2196f3','تبلیغات هدفمند','کمپین تبلیغاتی بسازید و هزاران کاربر واقعی جذب کنید.'],
                ['trending_up','#ff9800','سرمایه‌گذاری تتری','با USDT سرمایه‌گذاری کن و از سود روزانه بهره ببر.'],
                ['auto_stories','#9c27b0','استوری اینفلوئنسر','محتوای خود را به هزاران دنبال‌کننده برسانید.'],
                ['group_add','#e91e63','سیستم معرفی','دوستانت را دعوت کن و از فعالیت آن‌ها کمیسیون بگیر.'],
                ['security','#00bcd4','امنیت بالا','احراز هویت ۲ مرحله‌ای، رمزگذاری SSL و نظارت ۲۴ ساعته.'],
            ];
            foreach ($features as [$icon, $color, $title_f, $desc]): ?>
            <div class="acc-feature-box">
                <div class="icon-wrap" style="background: <?= e($color) ?>22; color: <?= e($color) ?>;">
                    <span class="material-icons"><?= e($icon) ?></span>
                </div>
                <h5><?= e($title_f) ?></h5>
                <p><?= e($desc) ?></p>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- آمارها -->
        <div class="acc-stats-banner">
            <?php
            // 28-d: آمار «کاربر فعال» واقعی است (PageController::about → DashboardStatsService، کش ۱ ساعته)؛
            // فقط وقتی آمار در دسترس نباشد (۰/خطا) متن نمایشی قبلی حفظ می‌شود تا صفحه «۰+» خراب نشود.
            $usersNum = (int)($activeUsersCount ?? 0);
            $usersStat = $usersNum > 0 ? fa_number(number_format($usersNum)) . '+' : '۵۰,۰۰۰+';
            $stats = [[$usersStat, 'کاربر فعال'], ['۱,۰۰۰,۰۰۰+', 'تسک انجام شده'], ['۲۰۰+', 'تبلیغ‌دهنده'], ['۹۸٪', 'رضایت کاربران']];
            foreach ($stats as [$num, $label]): ?>
            <div class="acc-stat-big"><div class="acc-stat-big__num"><?= e($num) ?></div><div class="acc-stat-big__lbl"><?= e($label) ?></div></div>
            <?php endforeach; ?>
        </div>

        <!-- ارزش‌ها -->
        <div class="acc-card acc-content-box text-center">
            <h3>ارزش‌های ما</h3>
            <p style="margin:0;">ما در چرتکه باور داریم که هر ایرانی شایسته دسترسی به فرصت‌های واقعی کسب درآمد دیجیتال است.</p>
        </div>
    </div>
</div>

<?php
$content = ob_get_clean();
include view_path('layouts.guest');
?>