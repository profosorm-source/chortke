<?php $title = '⚖️ مرکز حل اختلافات'; ?>
<?php ob_start(); ?>



<div class="container-fluid py-4" dir="rtl">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1">⚖️ مرکز حل اختلافات و داوری</h2>
            <p class="text-muted small mb-0">پیگیری چالش‌ها، رد شدن تسک‌ها و اعتراضات مالی شما در یک محیط امن</p>
        </div>
    </div>

    <!-- 🛡️ OPT-IN REWARD VIDEO BANNER (اولویت بررسی پرونده اختلاف) -->
    <?php $disputeExpressQueue = (bool)config('video_rewards.dispute_express_queue', setting('dispute_express_queue', 1)); ?>

    <?php
    /* 🛡️ FIX-T30-40-R4 (نشان «اولویت فعال» — هم‌الگوی فرم تیکت دور R3):
       پاپ‌آپ ویدیو در لحظهٔ موفقیت وعدهٔ «اولویت بررسی پرونده‌های باز» می‌دهد؛ این
       نشان وعده را روی صفحهٔ میزبان پاپ‌آپ زنده نگه می‌دارد (پرونده‌های بازِ کاربر
       در صف داوری با boost_queue_order اولویت می‌گیرند — قرارداد FIX-X117؛ لحن
       «اولویت بررسی» نه «صدر صف» — REV1 دور R3). فقط وقتی بوست واقعاً فعال است
       رندر می‌شود؛ مهلت از مرز داده: boost_active/boost_remaining؛ متن زمان از
       منبع واحد boost_validity_text(). */
    $disputeBoostUid = (int) (user_id() ?? 0);
    $disputeBoostRemainingSec = ($disputeBoostUid > 0 && boost_active('dispute', $disputeBoostUid)) ? boost_remaining('dispute', $disputeBoostUid) : 0;
    ?>
    <?php if ($disputeBoostRemainingSec > 0): ?>
        <div class="alert alert-success d-flex align-items-start gap-2 mb-4">
            <span class="material-icons icon-sm mt-1">bolt</span>
            <div><strong>اولویت بررسی اختلاف (پاداش ویدیو) فعال است.</strong> پرونده‌های اختلاف باز شما در صف بررسی تیم داوری اولویت دارند — اعتبار پاداش: <?= e(boost_validity_text($disputeBoostRemainingSec)) ?>.</div>
        </div>
    <?php endif; ?>
    

    <!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S داوری -->
    
            <?php /* 25-b: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
            /* 🛡️ FIX-T30-40-R4 (هم‌الگوی گزینهٔ A کارفرما برای T30-40 — دور T30R4):
               پیام‌های موفقیت پاپ‌آپ دیگر «پرونده اختلاف شما به صدر صف ... منتقل شد»
               نمی‌گویند (زمان-گذشته + ادعای مطلقِ صدر صف). وعدهٔ واقعی (مصرف‌کننده:
               boost_queue_order در Admin/ExecutorTaskController): «تا پایان اعتبار بوست،
               پرونده‌های اختلاف باز شما در اولویت بررسی تیم داوری قرار می‌گیرند». پنجره از
               boost_ttl() (منبع واحد helpers) می‌آید نه عدد هاردکد ویو — هم‌مقیاس با TTL رجیستری. */
            $disputeBoostWindowHours = (int) round(boost_ttl('dispute') / 3600);
            $rvPrefix = 'dispute'; $rvArea = 'dispute'; $rvModalToken = 'dispute'; $rvStartFn = 'startDisputeRewardedVideo'; $rvHideFn = 'hideDisputeBoostPopupLocal';
            $rvAccent = '#10b981'; $rvAccentRgb = '16,185,129'; $rvHeading = '⚖️ بررسی فوری پرونده اختلاف (Express Arbitration)'; $rvBadge = 'کاملاً اختیاری و هدیه';
            $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، پرونده‌های اختلاف باز شما در اولویت بررسی تیم داوری قرار بگیرند و سریع‌تر رسیدگی شوند؟ پاداش تا ' . (e(fa_digits((string) $disputeBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
            $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: تا ' . (e(fa_digits((string) $disputeBoostWindowHours))) . ' ساعت، پرونده‌های اختلاف باز شما در اولویت بررسی تیم داوری قرار می‌گیرند.'; $rvCloseLabel = 'متوجه شدم';
            $rvCloseJs = 'alert(\'پاداش شما ثبت شد: تا ' . fa_digits((string) $disputeBoostWindowHours) . ' ساعت، پرونده‌های اختلاف باز شما در اولویت بررسی تیم داوری قرار می‌گیرند.\');';
            $rvOpenDelayMs = 1000; // کپی اصلی این نما ۱۰۰۰ms بود (نه ۱۲۰۰) — قرارداد گسترش‌یافتهٔ partial
            include view_path('partials.reward-video-popup');
            ?>

<?php if (empty($disputes)): ?>
        <div class="text-center py-5 bg-light rounded-4 border border-dashed">
            <span class="material-icons text-muted mb-3 icon-60">verified_user</span>
            <h4 class="fw-bold">هیچ اختلافی یافت نشد!</h4>
            <p class="text-muted">شما پرونده فعال یا بسته‌شده‌ای در این بخش ندارید. بسیار عالی است!</p>
        </div>
    <?php else: ?>
        <div class="row">
            <div class="col-12">
                <?php foreach ($disputes as $d): 
                    $isClosed = in_array($d->status, $model::CLOSED_STATUSES);
                    $indicatorClass = $isClosed ? 'bg-closed' : ($d->status === 'under_review' ? 'bg-review' : 'bg-open');
                ?>
                    <div class="dispute-card p-3 p-md-4">
                        <div class="row align-items-center g-3">
                            <div class="col-md-6">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="flex-shrink-0 text-center rounded-3 p-2 bg-light min-w-60">
                                        <span class="small text-muted d-block">کد پرونده</span>
                                        <span class="fw-bold">#<?= $d->id ?></span>
                                    </div>
                                    <div>
                                        <div class="d-flex align-items-center gap-2 mb-1">
                                            <span class="status-indicator <?= $indicatorClass ?>"></span>
                                            <span class="badge bg-light text-dark border"><?= e($model->statusLabel($d->status)) ?></span>
                                            <span class="small text-muted"><?= e($d->ref_type === 'task' ? 'مربوط به تسک' : ($d->ref_type === 'order' ? 'مربوط به سفارش' : 'عمومی')) ?></span>
                                        </div>
                                        <h6 class="fw-bold mb-0 line-clamp-1"><?= e($d->reason) ?></h6>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="col-md-4 border-end-md text-md-end">
                                <div class="small text-muted">آخرین بروزرسانی:</div>
                                <div class="fw-semibold"><?= e(to_jalali($d->updated_at)) ?></div>
                            </div>

                            <div class="col-md-2 text-end">
                                <a href="<?= url("/disputes/{$d->id}") ?>" class="btn btn-primary rounded-pill btn-sm px-4 py-2 w-100 shadow-sm">
                                    مشاهده پرونده <i class="material-icons small align-middle ms-1">visibility</i>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php /* 🛡️ FIX-S36-B15-S17: ناوبری صفحه‌بندی — قبلاً page/total/limit از کنترلر می‌آمد ولی هیچ کنترلی در ویو نبود؛ پرونده‌های بعد از بیستم از رابط قابل دسترس نبودند. */ ?>
        <?php $totalPages = max(1, (int)ceil(((int)($total ?? 0)) / max(1, (int)($limit ?? 20)))); ?>
        <?php if ($totalPages > 1): ?>
            <?php $pageUrl = function (int $i): string {
                $qs = $_GET; $qs['page'] = $i;
                return '?' . http_build_query($qs);
            }; ?>
            <?php include view_path('partials.pagination'); ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php 
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userdisputesindex.css') . '">';
$content = ob_get_clean(); 
include view_path('layouts.user'); 
?>
