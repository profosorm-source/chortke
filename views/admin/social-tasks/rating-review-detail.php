<?php
$title = 'مدیریت';
ob_start();
// FIX-F21-04 (بازبینی بخش ۲۱): ستارهٔ نهایی یک‌بار به int در بازهٔ [0,5] قید
// می‌شود و همهٔ مصرف‌ها (هر دو حلقهٔ ستاره و چاپ عدد) از همان متغیر کانونی
// می‌خوانند — مقدار خام $review->stars دیگر مستقیماً در HTML چاپ نمی‌شود.
// (مسیر write از قبل محدود است: SocialTaskService::rateTask با max(1,min(5,…))،
// SeoController::rate با گارد ۱-۵ و ستون DB از نوع TINYINT UNSIGNED — این
// escape سطح خروجی، لایهٔ دفاعی دوم طبق توصیهٔ گزارش است، نه تنها لایه.)
$stars = max(0, min(5, (int)($review->stars ?? 0)));
?>
<div class="container py-4">
    <div class="row">
        <div class="col-md-8 mx-auto">
            <a href="<?= url('/admin/social-task-reviews') ?>" class="btn btn-outline-secondary mb-3">
                ← بازگشت
            </a>

            <div class="card shadow-sm">
                <div class="card-header bg-primary text-white">
                    <h5 class="m-0"><?= h($title) ?></h5>
                </div>

                <div class="card-body">
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong>امتیاز‌دهنده:</strong><br>
                                <?= h($review->rater_name) ?> (<?= $review->rater_type === 'executor' ? 'انجام‌دهنده' : 'تبلیغ‌دهنده' ?>)
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <strong>کاربر امتیاز‌شده:</strong><br>
                                <?= h($review->rated_name) ?>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <strong>تسک:</strong><br>
                        <?= h($review->execution_title) ?>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <strong>امتیاز:</strong>
                            <div class="alert alert-warning">
                                <?php for ($i = 0; $i < $stars; $i++): ?>
                                    <span>★</span>
                                <?php endfor; ?>
                                <?php for ($i = $stars; $i < 5; $i++): ?>
                                    <span class="text-muted">★</span>
                                <?php endfor; ?>
                                (<?= $stars ?>/۵)
                            </div>
                        </div>
                        <div class="col-md-6">
                            <strong>تاریخ ارسال:</strong><br>
                            <?= to_jalali($review->created_at ?? null, 'Y/m/d H:i') ?: '—' ?>
                        </div>
                    </div>

                    <div class="mb-3">
                        <strong>نظر:</strong>
                        <div class="alert alert-light">
                            <?= nl2br(h($review->comment)) ?: '<em class="text-muted">هیچ نظری ثبت نشده</em>' ?>
                        </div>
                    </div>

                    <div class="row mb-4">
                        <div class="col-md-6">
                            <strong>وضعیت:</strong>
                            <div>
                                <span class="badge bg-warning"><?= $review->status ?></span>
                            </div>
                        </div>
                        <?php if (!empty($review->reviewed_at)): ?>
                            <div class="col-md-6">
                                <strong>بررسی‌شده توسط:</strong><br>
                                مدیر <?= to_jalali($review->reviewed_at ?? null, 'Y/m/d H:i') ?: '—' ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($review->status === 'pending'): ?>
                        <div class="alert alert-info mb-4">
                            <strong>اقدام:</strong> این نظر برای تایید یا رد منتظر است
                        </div>

                        <form id="moderateForm" method="POST" action="<?= url('/admin/social-task-reviews/' . $review->id . '/moderate') ?>">
                            <?= csrf_field() ?>

                            <div class="d-flex gap-2">
                                <button
                                    type="submit"
                                    class="btn btn-success"
                                    data-set-value="approve" data-target="#action"
                                >
                                    ✓ تایید
                                </button>
                                <button
                                    type="submit"
                                    class="btn btn-danger"
                                    data-set-value="reject" data-target="#action"
                                >
                                    ✕ رد
                                </button>
                            </div>

                            <input type="hidden" id="action" name="action" value="">
                        </form>
                    <?php else: ?>
                        <div class="alert alert-<?= $review->status === 'approved' ? 'success' : 'danger' ?>">
                            این نظر <?= $review->status === 'approved' ? 'تایید' : 'رد' ?> شده‌است.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
/* FIX-R13B: فوتر عمومی (layouts.footer) حذف شد — لایوت ادمین فوتر خودش را دارد
   و این include باعث رندر دوبارهٔ فوتر مهمان داخل بدنهٔ پنل ادمین می‌شد */
$content = ob_get_clean();
include view_path('layouts.admin');
?>
