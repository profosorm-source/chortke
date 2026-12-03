<?php
$title = 'تسک‌های شبکه اجتماعی';
$hideSidebar = true;
ob_start();
?>

<div class="earn-wrap task-market-wrap">
    <section class="earn-hero task-market-hero">
        <div class="earn-hero__main">
            <div class="earn-hero__icon"><i class="material-icons">groups</i></div>
            <div>
                <div class="earn-hero__eyebrow">Social Tasks</div>
                <h1 class="earn-hero__title">تسک‌های شبکه اجتماعی</h1>
                <p class="earn-hero__sub">این بخش در بازار یکپارچه تسک‌ها نمایش داده می‌شود. با فیلتر Social می‌توانید فقط همین تسک‌ها را ببینید.</p>
            </div>
        </div>
        <div class="earn-hero__side">
            <a href="<?= url('/tasks?type=social') ?>" class="earn-btn earn-btn-primary"><i class="material-icons">dynamic_feed</i> مشاهده در بازار تسک‌ها</a>
            <a href="<?= url('/social-tasks/dashboard') ?>" class="earn-btn earn-btn-ghost"><i class="material-icons">dashboard</i> داشبورد من</a>
        </div>
    </section>

    <div class="earn-hub-layout">
        <?php $activeSpoke = 'social'; include view_path('user.tasks._earn-nav'); ?>
        <main class="earn-hub-main">
            <div class="earn-alert earn-alert-info"><i class="material-icons">info</i><div>برای تجربه بهتر، تسک‌های اجتماعی همراه با تسک‌های SEO و سفارشی در صفحه یکپارچه بازار تسک‌ها قرار گرفته‌اند.</div></div>

            <?php
            /* 🛡️ FIX-T30-40-R4 (نشان «اولویت فعال» — هم‌الگوی فرم تیکت دور R3):
               پاپ‌آپ ویدیو در لحظهٔ موفقیت وعدهٔ «اولویت بررسی و تأیید اجراها» می‌دهد؛
               این نشان وعده را روی صفحهٔ میزبانِ پاپ‌آپ زنده نگه می‌دارد (اجرای تسک
               در بازار تسک‌ها ثبت می‌شود و مصرف‌کنندهٔ بوست صف ادمین است — قرارداد
               FIX-X117). فقط وقتی بوست واقعاً فعال است رندر می‌شود؛ مهلت از مرز داده:
               boost_active/boost_remaining؛ متن زمان از منبع واحد boost_validity_text(). */
            $socialBoostUid = (int) (user_id() ?? 0);
            $socialBoostRemainingSec = ($socialBoostUid > 0 && boost_active('social', $socialBoostUid)) ? boost_remaining('social', $socialBoostUid) : 0;
            ?>
            <?php if ($socialBoostRemainingSec > 0): ?>
                <div class="earn-alert earn-alert-success"><i class="material-icons">bolt</i><div><strong>اولویت بررسی و تأیید تسک‌های اجتماعی (پاداش ویدیو) فعال است.</strong> اجراهای تسک اجتماعی شما که در انتظار بررسی است، تا پایان اعتبار پاداش در اولویت بررسی و تأیید قرار می‌گیرد — اعتبار پاداش: <?= e(boost_validity_text($socialBoostRemainingSec)) ?>.</div></div>
            <?php endif; ?>
            
            <!-- 🛡️ OPT-IN REWARD VIDEO BANNER (نمایش تسک‌های اختصاصی با درآمد بالاتر) -->
            <!-- 🛡️ FIX-X146 (راند 37): متغیر مردهٔ vipTaskMultiplier حذف شد — تنظیم
                 vip_task_multiplier هیچ مصرف‌کننده‌ای نداشت (جانشین واقعی‌اش در
                 X137: xp_level_multiplier برای XP سراسری کاربران سطح‌بالا). -->
            

            <!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S تسک‌ها -->
            
            <?php /* U1/Round24-Wave3: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
            /* 🛡️ FIX-T30-40-R4 (هم‌الگوی گزینهٔ A کارفرما برای T30-40 — دور T30R4):
               پیام‌های موفقیت پاپ‌آپ دیگر «اجراهای شما به صدر صف ... منتقل شد» نمی‌گویند
               (زمان-گذشته + ادعای مطلقِ صدر صف). وعدهٔ واقعی (مصرف‌کننده: boost_queue_order
               در Admin/SocialTaskController): «تا پایان اعتبار بوست، اجراهای تسک اجتماعیِ
               در انتظار بررسی شما در اولویت بررسی و تأیید قرار می‌گیرند». پنجره از boost_ttl()
               (منبع واحد helpers) می‌آید نه عدد هاردکد ویو.
               ریدایرکت «ورود به فید VIP» هم حذف شد — پارامتر vip بدون هیچ مصرف‌کننده‌ای
               در کل کد است (جستجوی سراسری: صفر خواننده) و «فید VIP» وجود ندارد؛ دکمهٔ بستن
               هم‌الگوی سایر میزبان‌ها «متوجه شدم» + alert صادقانه است. */
            $socialBoostWindowHours = (int) round(boost_ttl('social') / 3600);
            $rvPrefix = 'social'; $rvArea = 'social'; $rvModalToken = 'task'; $rvStartFn = 'startTaskRewardedVideo'; $rvHideFn = 'hideSocialBoostPopupLocal';
            $rvAccent = '#d4af37'; $rvAccentRgb = '212,175,55'; $rvHeading = '⭐ اولویت بررسی و تأیید تسک‌های اجتماعی'; $rvBadge = 'کاملاً اختیاری و هدیه';
            $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، اجراهای تسک اجتماعی شما در اولویت بررسی و تأیید ادمین قرار بگیرند؟ پاداش تا ' . (e(fa_digits((string) $socialBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
            $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: تا ' . (e(fa_digits((string) $socialBoostWindowHours))) . ' ساعت، اجراهای تسک اجتماعی شما در اولویت بررسی و تأیید ادمین قرار می‌گیرند.'; $rvCloseLabel = 'متوجه شدم';
            $rvCloseJs = 'alert(\'پاداش شما ثبت شد: تا ' . fa_digits((string) $socialBoostWindowHours) . ' ساعت، اجراهای تسک اجتماعی شما در اولویت بررسی و تأیید قرار می‌گیرند.\');';
            include view_path('partials.reward-video-popup');
            ?>

            <section class="earn-spoke-grid">
                <a href="<?= url('/tasks?type=social&platform=instagram') ?>" class="earn-spoke-card"><span class="earn-spoke-card__icon"><i class="material-icons">photo_camera</i></span><span class="earn-spoke-card__body"><strong>Instagram</strong><small>فالو، لایک و تعامل</small></span></a>
                <a href="<?= url('/tasks?type=social&platform=telegram') ?>" class="earn-spoke-card"><span class="earn-spoke-card__icon"><i class="material-icons">send</i></span><span class="earn-spoke-card__body"><strong>Telegram</strong><small>عضویت و تعامل کانال</small></span></a>
                <a href="<?= url('/tasks?type=social&sort=highest_price') ?>" class="earn-spoke-card"><span class="earn-spoke-card__icon"><i class="material-icons">payments</i></span><span class="earn-spoke-card__body"><strong>پاداش بالا</strong><small>مرتب‌سازی بر اساس درآمد</small></span></a>
            </section>
        </main>
    </div>
</div>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userearn.css') . '">';
include view_path('layouts.user');
?>
