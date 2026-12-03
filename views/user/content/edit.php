<?php
/**
 * 🛡️ FIX-MOD24-06 — فرم ویرایش کامل محتوا.
 *
 * همهٔ فیلدهای قابل تنظیم کاربر (پلتفرم، دسته‌بندی، لینک ویدیو، عنوان،
 * توضیحات) پیش‌پر می‌شوند. حالت‌ها:
 *   • rejected  ⇒ نمایش دلیل رد + دکمهٔ «ثبت اصلاحات و ارسال مجدد»
 *   • approved / published ⇒ هشدار: ویرایش = بازگشت به صف بررسی
 *   • pending / under_review ⇒ یادداشت: ویرایش = شروع مجدد بررسی
 * تعهدنامه در ثبت اولیه پذیرفته شده (رکورد ممیزی موجود) — فقط نمایش داده
 * می‌شود؛ محتوای تعلیق‌شده به این صفحه راه ندارد (کنترلر ریدایرکت می‌کند).
 */
$title = 'ویرایش محتوا';
$hideSidebar = true;
$bodyClass = trim((string)($bodyClass ?? '') . ' content-hub-page');
ob_start();

$status = (string)($submission->status ?? '');
$statusLabels = [
    'pending'      => ['در انتظار بررسی', 'cnt-badge-pending'],
    'under_review' => ['در حال بررسی', 'cnt-badge-review'],
    'approved'     => ['تأیید شده', 'cnt-badge-approved'],
    'published'    => ['منتشر شده', 'cnt-badge-published'],
    'rejected'     => ['رد شده', 'cnt-badge-rejected'],
    'suspended'    => ['تعلیق', 'cnt-badge-suspended'],
];
$st = $statusLabels[$status] ?? [$status ?: 'نامشخص', 'cnt-badge-pending'];
$platform = (string)($submission->platform ?? '');
$category = (string)($submission->category ?? '');
$isRejected = ($status === 'rejected');
$isApprovedFamily = in_array($status, ['approved', 'published'], true);
?>
<div class="cnt-wrap">
  <section class="cnt-hero">
    <div>
      <div class="cnt-kicker"><span class="material-icons">edit_note</span> ویرایش محتوا</div>
      <h1>ویرایش «<?= e((string)($submission->title ?? '')) ?>»</h1>
      <p>اصلاحات شما پس از ثبت، دوباره توسط مدیریت بررسی می‌شود.</p>
    </div>
    <div class="cnt-actions">
      <a href="<?= e(url('/content/' . (int)$submission->id)) ?>" class="cnt-btn cnt-btn-ghost"><span class="material-icons">visibility</span> جزئیات محتوا</a>
      <a href="<?= e(url('/content')) ?>" class="cnt-btn cnt-btn-ghost"><span class="material-icons">arrow_forward</span> بازگشت به هاب</a>
    </div>
  </section>

  <main class="cnt-hub-main">
    <section class="cnt-form-card">
      <div class="cnt-form-card__head">
        <h2><span class="material-icons">movie_creation</span> اطلاعات محتوا</h2>
        <span class="cnt-badge <?= e($st[1]) ?>"><?= e($st[0]) ?></span>
      </div>
      <div class="cnt-form-card__body">

        <?php if ($isRejected): ?>
          <div class="alert alert-danger" role="alert">
            <i class="material-icons" aria-hidden="true">cancel</i>
            <div>
              <strong>این محتوا رد شده است.</strong>
              <?php if (!empty($submission->rejection_reason)): ?>
                <p>دلیل رد: <?= nl2br(e((string)$submission->rejection_reason)) ?></p>
              <?php endif; ?>
              <p>اقدام لازم: موارد را اصلاح کنید و «ثبت اصلاحات و ارسال مجدد» را بزنید — محتوا دوباره در صف بررسی قرار می‌گیرد.</p>
            </div>
          </div>
        <?php elseif ($isApprovedFamily): ?>
          <div class="alert alert-warning" role="alert">
            <i class="material-icons" aria-hidden="true">warning</i>
            <div>
              <strong>این محتوا <?= $status === 'published' ? 'منتشر' : 'تأیید' ?> شده است.</strong>
              <!-- 🛡️ FIX-A24-04: هشدار کامل — قبلاً فقط «درآمد جدید ثبت نمی‌شود و پرداخت‌شده‌ها محفوظ است»
                   گفته می‌شد؛ اما درآمدِ قبلاً ثبت‌شده و تأییدشدهٔ «پرداخت‌نشده» هم تا تأیید مجدد
                   قابل پرداخت نیست (گیت وضعیت approved|published در ContentService::payRevenue) -->
              <p>اگر ویرایش کنید، محتوا به صف بررسی بازمی‌گردد؛ تا تأیید مجدد، نه درآمد جدیدی برای آن ثبت می‌شود و نه درآمدِ تأییدشدهٔ پرداخت‌نشده قابل پرداخت است. درآمدهای قبلاً پرداخت‌شده شما محفوظ می‌مانند.</p>
            </div>
          </div>
        <?php else: ?>
          <div class="alert alert-info" role="alert">
            <i class="material-icons" aria-hidden="true">info</i>
            <div>این محتوا در صف بررسی است؛ ویرایش آن باعث شروع مجدد بررسی می‌شود.</div>
          </div>
        <?php endif; ?>

        <form id="contentEditForm" method="POST" novalidate
              data-update-url="<?= e(url('/content/' . (int)$submission->id . '/edit')) ?>"
              data-index-url="<?= e(url('/content')) ?>"
              data-csrf="<?= e(csrf_token()) ?>">
          <input type="hidden" name="_csrf_token" value="<?= csrf_token() ?>">
          <div class="cnt-form-row">
            <div class="form-group">
              <label for="platform">پلتفرم <span class="text-danger">*</span></label>
              <select name="platform" id="platform" class="form-control" required>
                <option value="">انتخاب کنید...</option>
                <option value="aparat" <?= $platform === 'aparat' ? 'selected' : '' ?>>آپارات</option>
                <option value="youtube" <?= $platform === 'youtube' ? 'selected' : '' ?>>یوتیوب</option>
                <option value="upload_center" <?= $platform === 'upload_center' ? 'selected' : '' ?>>آپلود سنتر</option>
              </select>
              <small class="form-text text-muted">محل قرار گرفتن یا دانلود ویدیو را انتخاب کنید.</small>
            </div>
            <div class="form-group">
              <label for="category">دسته‌بندی</label>
              <select name="category" id="category" class="form-control">
                <option value="">انتخاب کنید...</option>
                <?php
                $cats = ['comedy' => 'طنز و کمدی', 'education' => 'آموزشی', 'tech' => 'تکنولوژی', 'cooking' => 'آشپزی', 'music' => 'موسیقی', 'vlog' => 'ولاگ', 'gaming' => 'بازی', 'art' => 'هنر و خلاقیت', 'sport' => 'ورزشی', 'other' => 'سایر'];
                foreach ($cats as $k => $label): ?>
                  <option value="<?= e($k) ?>" <?= $category === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label for="video_url">لینک ویدیو <span class="text-danger">*</span></label>
            <input type="url" name="video_url" id="video_url" class="form-control" dir="ltr" required maxlength="500"
                   value="<?= e((string)($submission->video_url ?? '')) ?>" placeholder="https://...">
            <small class="form-text text-muted" id="url-hint">لینک کامل ویدیو را از مرورگر کپی کنید.</small>
          </div>
          <div class="form-group">
            <label for="title">عنوان ویدیو <span class="text-danger">*</span></label>
            <input type="text" name="title" id="title" class="form-control" maxlength="255" minlength="5" required
                   value="<?= e((string)($submission->title ?? '')) ?>" placeholder="عنوان ویدیوی خود را وارد کنید">
            <small class="form-text text-muted"><span id="title-count"><?= mb_strlen((string)($submission->title ?? '')) ?></span>/255 کاراکتر</small>
          </div>
          <div class="form-group">
            <label for="description">توضیحات</label>
            <textarea name="description" id="description" class="form-control" rows="4" maxlength="2000" placeholder="توضیح کوتاهی درباره ویدیو بنویسید..."><?= e((string)($submission->description ?? '')) ?></textarea>
            <small class="form-text text-muted"><span id="desc-count"><?= mb_strlen((string)($submission->description ?? '')) ?></span>/2000 کاراکتر</small>
          </div>
          <div class="agreement-box">
            <h6><i class="material-icons">gavel</i> تعهدنامه همکاری محتوایی</h6>
            <div class="agreement-text" tabindex="0" role="region" aria-label="متن تعهدنامه"><?= nl2br(e($agreementText ?? '')) ?></div>
            <div class="form-check mt-3">
              <input type="checkbox" class="form-check-input" checked disabled>
              <label class="form-check-label"><strong>این تعهدنامه در ثبت اولیه پذیرفته شده است (<?= e(!empty($submission->agreement_accepted_at) ? to_jalali($submission->agreement_accepted_at) : 'تاریخ ثبت') ?>).</strong></label>
            </div>
          </div>
          <div class="cnt-actions mt-4">
            <button type="submit" id="saveBtn" class="cnt-btn cnt-btn-primary">
              <i class="material-icons"><?= $isRejected ? 'replay' : 'save' ?></i>
              <?= $isRejected ? 'ثبت اصلاحات و ارسال مجدد' : 'ذخیرهٔ ویرایش' ?>
            </button>
            <a href="<?= e(url('/content/' . (int)$submission->id)) ?>" class="cnt-btn cnt-btn-ghost"><i class="material-icons">close</i> انصراف</a>
          </div>
        </form>
      </div>
    </section>
  </main>
</div>



<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/usercontenthub.css') . '"><link rel="stylesheet" href="' . asset('assets/css/views/usercontentcreate.css') . '">';
// 🛡️ FIX-A24-06: JS از ویو به فایل خارجی منتقل شد (هم‌الگوی usercontentcreate.js در index.php)
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/usercontentedit.js') . '"></script>';
include view_path('layouts.user');
?>
