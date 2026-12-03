<?php
$title = 'AdTube — کسب درآمد از یوتیوب و تبلیغات جایزه‌دار';
$hideSidebar = true;
// FIX-X338 راند ۸۴: متغیر $rewardAds با حذف جریان جعلیِ شبیه‌ساز S2S بی‌مصرف شد.
$tasks = $tasks ?? [];
$stats = $stats ?? [];
$history = $history ?? [];

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای AdTube: تاریخچه تماشا پنل سوم همین هاب است؛
// روت قدیمی /adtube/history فقط alias است و پنل مربوطه را باز می‌کند.
$allowedAdtSections = ['youtube', 'rewards', 'history'];
$initialAdtSection  = in_array(($_GET['section'] ?? ''), $allowedAdtSections, true) ? (string)$_GET['section'] : 'youtube';

ob_start();
?>
<div class="earn-wrap task-market-wrap">
    <!-- Hero Banner -->
    <section class="earn-hero">
        <div class="earn-hero__main">
            <div class="earn-hero__icon" style="background:rgba(239,68,68,0.15); color:#ef4444; border:1px solid #ef4444;"><i class="material-icons">play_circle_filled</i></div>
            <div>
                <div class="earn-hero__eyebrow" style="color:#ef4444;">Earn Hub / AdTube</div>
                <h1 class="earn-hero__title">AdTube — هاب ویدیویی کسب درآمد</h1>
                <p class="earn-hero__sub">ویدیوهای یوتیوب کارفرمایان یا تبلیغات ثانیه‌ای شبکه‌های تبلیغاتی را تماشا کنید و به صورت آنی درآمد بگیرید.</p>
            </div>
        </div>
        <div class="earn-hero__side">
            <a href="<?= url('/adtube/history') ?>" class="adtube-btn-hist" data-adt-section="history"><span class="material-icons">history</span> تاریخچه کسب درآمد</a>
            <a href="<?= url('/tasks') ?>" class="earn-btn earn-btn-panel"><i class="material-icons">arrow_forward</i> بازگشت به بازار تسک‌ها</a>
            <a href="<?= url('/dashboard') ?>" class="earn-btn earn-btn-ghost"><i class="material-icons">dashboard</i> پنل کاربری</a>
        </div>
    </section>

    <!-- Hub Layout with Spoke Nav -->
    <div class="earn-hub-layout">
        <?php $activeSpoke = 'adtube'; include view_path('user.tasks._earn-nav'); ?>

        <main class="earn-hub-main">
            <!-- آمار بالای صفحه -->
            <?php if(!empty($stats)): ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:16px; margin-bottom:28px;">
              <div class="uh-fin-card">
                <div style="font-weight:800; color:#3b82f6; font-size:1.6rem;"><?= fa_number(number_format($stats['total_completed_today'] ?? 0)) ?></div>
                <div class="uh-text-sm">ویدیوهای امروز شما</div>
              </div>
              <div class="uh-fin-card">
                <div style="font-weight:800; color:#10b981; font-size:1.6rem;"><?= fa_number(number_format($stats['active_watching'] ?? 0)) ?></div>
                <div class="uh-text-sm">در حال تماشا</div>
              </div>
              <div class="uh-fin-card">
                <!-- FIX-S20-F3 (بازبینی بخش ۲۰): درآمد امروز واقعی به تفکیک ارز پاداش —
                     قبلاً placeholder ثابت ۰ با label ثابت «تومان» بود؛ ارزِ هر ردیف
                     پاداش از خود execution/ad می‌آید (irt=تومان، usdt=تتر). -->
                <?php
                $earnByCur = is_array($stats['earned_today_by_currency'] ?? null) ? $stats['earned_today_by_currency'] : [];
                if ($earnByCur === []) { $earnByCur = ['irt' => '0']; }
                ?>
                <div style="font-weight:800; color:#f59e0b; font-size:1.6rem;"><?php foreach ($earnByCur as $eCur => $eAmt): ?><?= fa_number(number_format((float)$eAmt)) ?> <span style="font-size:0.85rem; font-weight:600;"><?= strtolower((string)$eCur) === 'usdt' ? 'تتر' : 'تومان' ?></span><?= count($earnByCur) > 1 ? '<br>' : '' ?><?php endforeach; ?></div>
                <div class="uh-text-sm">درآمد امروز</div>
              </div>
            </div>
            <?php endif; ?>

            <!-- ناو تب‌ها (Triple Tabbed Hub) -->
            <ul class="nav adtube-nav-pills" id="adtubeTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $initialAdtSection === 'youtube' ? 'active' : '' ?>" id="tab-youtube" data-bs-toggle="pill" data-bs-target="#content-youtube" data-adt-section="youtube" type="button" role="tab">
                        <span class="material-icons">video_library</span> ۱. ویدیوهای یوتیوبی کارفرما (YouTube AdTube)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $initialAdtSection === 'rewards' ? 'active' : '' ?>" id="tab-rewards" data-bs-toggle="pill" data-bs-target="#content-rewards" data-adt-section="rewards" type="button" role="tab">
                        <span class="material-icons">card_giftcard</span> ۲. تبلیغات ویدیویی جایزه‌دار (Ad Network Rewards)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $initialAdtSection === 'history' ? 'active' : '' ?>" id="tab-history" data-bs-toggle="pill" data-bs-target="#content-history" data-adt-section="history" type="button" role="tab">
                        <span class="material-icons">history</span> ۳. تاریخچه تماشا و درآمد
                    </button>
                </li>
            </ul>

            <!-- بدنه تب‌ها -->
            <div class="tab-content" id="adtubeTabContent">
                
                <!-- تب اول: ویدیوهای یوتیوب -->
                <div class="tab-pane fade <?= $initialAdtSection === 'youtube' ? 'show active' : '' ?>" id="content-youtube" data-adt-panel="youtube" role="tabpanel" tabindex="0">
                    <?php if(empty($tasks)): ?>
                    <div style="background:var(--fin-surface, #11161F); border:1px dashed var(--fin-border-soft, #181F2A); border-radius:20px; padding:50px 20px; text-align:center;">
                        <span class="material-icons text-muted" style="font-size:4rem; opacity:0.5;">play_circle_outline</span>
                        <h5 style="margin-top:16px; font-weight:700;">در حال حاضر ویدیوی یوتیوبی موجود نیست</h5>
                        <p style="color:var(--text-muted, #94a3b8); font-size:0.9rem; margin:0;">بعداً مراجعه کنید. ویدیوهای کارفرمایان به صورت دوره‌ای اضافه می‌شوند.</p>
                    </div>
                    <?php else: ?>
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:20px;">
                    <?php foreach($tasks as $task): ?>
                        <div style="background:var(--fin-surface, #11161F); border:1px solid var(--fin-border-soft, #181F2A); border-radius:20px; overflow:hidden; display:flex; flex-direction:column; padding:20px; box-shadow:0 8px 24px rgba(0,0,0,0.05);">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:14px;">
                                <span style="background:#ef4444; color:#fff; padding:4px 12px; border-radius:10px; font-weight:700; font-size:0.8rem;">YouTube</span>
                                <!-- FIX-S20-F3 + FIX-YT-4: پاداش per-video از price_per_task همان ردیف DB —
                                     قبلاً فیلد ناموجود reward_amount/reward خوانده می‌شد و همیشه صفر چاپ می‌شد (mismatch) -->
                                <span style="font-weight:800; color:#10b981; font-size:1.15rem;"><?= fa_number(number_format($task->price_per_task ?? 0)) ?> <?= strtolower(trim((string)($task->currency ?? 'irt'))) === 'usdt' ? 'تتر' : 'تومان' ?></span>
                            </div>
                            <?php if(!empty($task->youtube_url ?? $task->target_url ?? '')): ?>
                            <div style="margin-bottom:14px; text-align:center;">
                                <?php
                                $ytUrl = $task->youtube_url ?? $task->target_url ?? '';
                                preg_match('/(?:youtube\.com\/watch\?v=|youtu\.be\/)([a-zA-Z0-9_-]{11})/', $ytUrl, $m);
                                $videoId = $m[1] ?? null;
                                ?>
                                <?php if($videoId): ?>
                                <img src="https://img.youtube.com/vi/<?= e($videoId) ?>/mqdefault.jpg" style="width:100%; height:160px; object-fit:cover; border-radius:14px;" alt="thumbnail">
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                            <h6 style="font-weight:700; font-size:1.05rem; margin-bottom:8px;"><?= e(mb_substr($task->title ?? '', 0, 60)) ?></h6>
                            <p style="color:var(--text-muted, #94a3b8); font-size:0.85rem; flex-grow:1; margin-bottom:18px; line-height:1.6;"><?= e(mb_substr($task->description ?? '', 0, 80)) ?></p>
                            <div style="display:flex; justify-content:space-between; font-size:0.8rem; color:var(--text-muted, #94a3b8); margin-bottom:18px; border-top:1px solid var(--fin-border-soft, #181F2A); padding-top:12px;">
                                <span class="uh-inline-flex"><span class="material-icons uh-sdd7e28">timer</span> <?= (int)($task->video_duration_seconds ?? 0) > 0 ? fa_number((int)$task->video_duration_seconds) . ' ثانیه' : 'مدت ثبت‌نشده' ?></span>
                                <span class="uh-inline-flex"><span class="material-icons uh-sdd7e28">groups</span> <?= fa_number(number_format($task->remaining_slots ?? $task->slots_remaining ?? 0)) ?> جای خالی</span>
                            </div>
                            <button class="btn-start-adtube" style="background:#ef4444; color:#fff; border:none; padding:12px; border-radius:12px; font-weight:700; font-size:1rem; cursor:pointer; width:100%; display:flex; align-items:center; justify-content:center; gap:8px; transition:all 0.2s ease;" data-id="<?= e($task->id) ?>">
                                <span class="material-icons">play_arrow</span> شروع تماشای ویدیو
                            </button>
                        </div>
                    <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- تب دوم: تبلیغات جایزه‌دار -->
                <!-- FIX-X338 راند ۸۴: این تب پیش‌تر یک شبیه‌ساز جعلیِ S2S بود — شمارش معکوس ۱۵ ثانیه‌ایِ کلاینت‌ساید که در پایان ادعا می‌کرد نتیجه «بررسی سرور به سرور شده و به‌صورت خودکار به کیف پول واریز می‌شود»؛ در حالی که هیچ SDK، هیچ وب‌هوکی برای این UI وجود ندارد و تراکنش rewarded_video_ad همیشه صفر بوده است (همان الگوی وعدهٔ جعلی X109). اکنون صادقانه و بی‌اثر: بدون دکمهٔ کسب درآمد و بدون شمارش معکوس تا برقراری اتصال واقعی به شبکه‌های تبلیغاتی. -->
                <div class="tab-pane fade <?= $initialAdtSection === 'rewards' ? 'show active' : '' ?>" id="content-rewards" data-adt-panel="rewards" role="tabpanel" tabindex="0">
                    <div style="background:var(--fin-surface, #11161F); border:1px dashed var(--fin-border-soft, #181F2A); border-radius:20px; padding:50px 20px; text-align:center;">
                        <span class="material-icons text-muted" style="font-size:4rem; opacity:0.5;">card_giftcard</span>
                        <h5 style="margin-top:16px; font-weight:700; line-height:1.9;">تماشای ویدیوی پاداش‌دار هنوز به شبکه‌های تبلیغاتی متصل نشده است؛ در حال حاضر واریزی برای این بخش وجود ندارد.</h5>
                        <p style="color:var(--text-muted, #94a3b8); font-size:0.9rem; margin:0;">فعلاً هیچ تماشا یا پاداشی در این بخش انجام نمی‌شود؛ برای کسب درآمد از تب «ویدیوهای یوتیوبی کارفرما» استفاده کنید.</p>
                    </div>
                </div>

                <!-- تب سوم: تاریخچه تماشا (پنل هاب تک‌صفحه‌ای) -->
                <div class="tab-pane fade <?= $initialAdtSection === 'history' ? 'show active' : '' ?>" id="content-history" data-adt-panel="history" role="tabpanel" tabindex="0">
                    <?php if (empty($history)): ?>
                    <div class="card">
                        <div class="card-body text-center py-5">
                            <span class="material-icons icon-xl text-muted">history</span>
                            <h5 class="mt-3 text-muted">تاریخچه‌ای وجود ندارد</h5>
                            <button type="button" class="btn btn-primary mt-2" data-adt-section="youtube" style="font-family:inherit;">شروع تماشا</button>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>ویدیو</th>
                                            <th>پاداش</th>
                                            <th>وضعیت</th>
                                            <th>تاریخ</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($history as $h): ?>
                                        <tr>
                                            <td>
                                                <div class="fw-bold"><?= e(mb_substr($h->ad_title ?? $h->title ?? '—', 0, 50)) ?></div>
                                                <small class="text-muted"><?= e($h->ad_type ?? 'YouTube') ?></small>
                                            </td>
                                            <!-- FIX-S20-F3: واحد از reward_currency خود ردیف تاریخچه -->
                                            <td class="text-success fw-bold"><?= fa_number(number_format($h->reward_amount ?? $h->earned ?? 0)) ?> <?= strtolower(trim((string)($h->reward_currency ?? 'irt'))) === 'usdt' ? 'تتر' : 'تومان' ?></td>
                                            <td>
                                                <?php
                                                    $sc = ['pending'=>'warning','approved'=>'success','rejected'=>'danger','completed'=>'success'];
                                                    $sl = ['pending'=>'در انتظار','approved'=>'تایید','rejected'=>'رد شد','completed'=>'تایید'];
                                                    $st = $h->status ?? 'pending';
                                                ?>
                                                <span class="badge bg-<?= $sc[$st] ?? 'secondary' ?>"><?= e($sl[$st] ?? (string)$st) /* FIX-R36-W3 (F-A4-02): fallback خام status → escape کامل */ ?></span>
                                            </td>
                                            <td class="text-12"><?= e(substr($h->created_at ?? '', 0, 16)) ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <?php $histPage = (int)($historyPage ?? 1); ?>
                    <?php if ($histPage > 1 || count($history) >= 20): ?>
                    <div class="d-flex justify-content-center mt-3">
                        <nav><ul class="pagination pagination-sm">
                            <?php if ($histPage > 1): ?>
                            <li class="page-item"><a class="page-link" href="<?= url('/adtube/history?page=' . ($histPage - 1)) ?>">قبلی</a></li>
                            <?php endif; ?>
                            <li class="page-item active"><a class="page-link" href="#"><?= $histPage ?></a></li>
                            <?php if (count($history) >= 20): ?>
                            <li class="page-item"><a class="page-link" href="<?= url('/adtube/history?page=' . ($histPage + 1)) ?>">بعدی</a></li>
                            <?php endif; ?>
                        </ul></nav>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>

            </div>
        </main>
    </div>
</div>

<!-- FIX-X338 راند ۸۴: مودال شبیه‌ساز S2S (شمارش معکوس جعلی) به‌هم جریان مرده‌اش حذف شد — هیچ مسیر واقعی واریزی برای این UI وجود ندارد؛ مودال بدون این جریان فقط markup یتیم بود. -->

<script nonce="<?= e($cspNonce ?? '') ?>">
// FIX-X338 راند ۸۴: توابع startRewardedVideo/closeRewardModal و شمارش معکوسِ جعلیِ «تایید S2S و واریز خودکار» حذف شدند — جریان مرده‌ای که هیچ SDK/وب‌هوکی پشتش نبود و صرفاً وعدهٔ درآمد جعلی می‌داد.

// 🛡️ هاب تک‌صفحه‌ای AdTube: همگام‌سازی URL با تب فعال (الگوی هاب‌های دیگر)
document.addEventListener('DOMContentLoaded', function() {
    // دکمه‌های تب: pushState با section
    document.querySelectorAll('#adtubeTabs [data-adt-section]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var section = btn.getAttribute('data-adt-section');
            if (section) { try { history.pushState(null, '', '?section=' + section); } catch (err) {} }
        });
    });
    // لینک «تاریخچه کسب درآمد» در هیرو و دکمه‌های داخل پنل‌ها: سوییچ کلاینت‌ساید
    // (href فقط fallback بدون-JS است)
    document.querySelectorAll('[data-adt-section]:not(.nav-link)').forEach(function(el) {
        el.addEventListener('click', function(e) {
            var section = el.getAttribute('data-adt-section');
            var tabBtn = section ? document.querySelector('#adtubeTabs [data-adt-section="' + section + '"]') : null;
            if (tabBtn) {
                e.preventDefault();
                tabBtn.click();
                try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
            }
        });
    });
});
</script>

<?php
$content = ob_get_clean();
/* FIX-M22-MED (D/dead-css): usertasksfeed.css و useradtasks.css حذف شدند (سلکتورهای
   مرده) — این صفحه به userearn.css سوئیچ شد تا .icon-xl (منتقل‌شده) و کلاس‌های
   earn-* و task-market-wrap که همین صفحه و _earn-nav استفاده می‌کنند واقعاً استایل بگیرند. */
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userearn.css') . '"><link rel="stylesheet" href="' . asset('assets/css/views/useradtubehub.css') . '">';
$scripts = '<script nonce="' . e($cspNonce ?? '') . '" src="' . asset('assets/js/views/useradtubeindex.js') . '"></script>';
include view_path('layouts.user');
?>
