<?php
$title = 'کسب درآمد از محتوا (هاب تک‌صفحه‌ای)';
$hideSidebar = true;
$bodyClass = trim((string)($bodyClass ?? '') . ' content-hub-page');
ob_start();
$submissions = $submissions ?? [];
$stats = $stats ?? [];
$revenues = $revenues ?? [];
$totalPaid = $totalPaid ?? 0;
$totalPending = $totalPending ?? 0;
$revTotalPages = $revTotalPages ?? 1;
$revCurrentPage = $revCurrentPage ?? 1;

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای: محتواهای من، ارسال محتوا و درآمدها، هر سه
// پنل همین صفحه هستند؛ روترهای /content/create و /content/revenues صرفاً alias هستند.
$allowedSections = ['overview', 'submit', 'revenues'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'overview';

$statusMeta = static function (string $status): array {
    return match ($status) {
        'pending' => ['در انتظار', 'cnt-badge-pending', 'hourglass_empty'],
        'under_review' => ['در حال بررسی', 'cnt-badge-review', 'rate_review'],
        'approved' => ['تأیید شده', 'cnt-badge-approved', 'check_circle'],
        'published' => ['منتشر شده', 'cnt-badge-published', 'public'],
        'rejected' => ['رد شده', 'cnt-badge-rejected', 'cancel'],
        'suspended' => ['تعلیق', 'cnt-badge-suspended', 'block'],
        default => [$status ?: 'نامشخص', 'cnt-badge-pending', 'help'],
    };
};
$platformLabel = static fn($p): string => match ((string)$p) {
    'aparat' => 'آپارات',
    'youtube' => 'یوتیوب',
    'upload_center' => 'آپلود سنتر',
    default => (string)$p,
};
$revStatusMeta = static fn($s): array => match ((string)$s) {
    'pending' => ['در انتظار تأیید', 'cnt-badge-pending'],
    'approved' => ['آماده پرداخت', 'cnt-badge-review'],
    'paid' => ['پرداخت شده', 'cnt-badge-paid'],
    'cancelled' => ['لغو شده', 'cnt-badge-rejected'],
    default => [(string)$s ?: 'نامشخص', 'cnt-badge-pending'],
};
?>
<div class="cnt-wrap">
  <section class="cnt-hero">
    <div>
      <div class="cnt-kicker"><span class="material-icons">movie_creation</span> کسب درآمد از محتوا</div>
      <h1>مرکز محتوای من</h1>
      <p>ویدیوهای خود را ثبت کنید؛ پس از تأیید و انتشار، درآمد دوره‌ای شما محاسبه و پرداخت می‌شود.</p>
    </div>
    <div class="cnt-actions">
      <button type="button" class="cnt-btn cnt-btn-primary" data-cnt-section="submit"><span class="material-icons">upload_file</span> ارسال محتوای جدید</button>
      <button type="button" class="cnt-btn cnt-btn-ghost" data-cnt-section="revenues"><span class="material-icons">payments</span> درآمدهای من</button>
    </div>
  </section>

  <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only; in-page sidebar removed -->
    <main class="cnt-hub-main">
      <!-- تب‌های ناوبری هاب محتوا (تک‌صفحه‌ای) -->
      <nav class="cnt-hub-subnav" aria-label="بخش‌های هاب محتوا" style="display:flex; gap:10px; margin-bottom:22px; border-bottom:1px solid var(--cnt-border,#181F2A); padding-bottom:12px; flex-wrap:wrap;">
        <button type="button" class="<?= $initialSection === 'overview' ? 'active' : '' ?> cnt-hub-tab" data-cnt-section="overview" style="background:transparent; border:none; color:inherit; font-weight:700; padding:9px 16px; border-radius:11px; cursor:pointer; display:inline-flex; align-items:center; gap:7px; font-family:inherit; font-size:0.92rem;">
          <span class="material-icons" style="font-size:19px; color:#3b82f6;">video_library</span> محتواهای من
        </button>
        <button type="button" class="<?= $initialSection === 'submit' ? 'active' : '' ?> cnt-hub-tab" data-cnt-section="submit" style="background:transparent; border:none; color:inherit; font-weight:700; padding:9px 16px; border-radius:11px; cursor:pointer; display:inline-flex; align-items:center; gap:7px; font-family:inherit; font-size:0.92rem;">
          <span class="material-icons" style="font-size:19px; color:#10b981;">upload_file</span> ارسال محتوا
        </button>
        <button type="button" class="<?= $initialSection === 'revenues' ? 'active' : '' ?> cnt-hub-tab" data-cnt-section="revenues" style="background:transparent; border:none; color:inherit; font-weight:700; padding:9px 16px; border-radius:11px; cursor:pointer; display:inline-flex; align-items:center; gap:7px; font-family:inherit; font-size:0.92rem;">
          <span class="material-icons" style="font-size:19px; color:#F0B90B;">payments</span> درآمدها
        </button>
      </nav>
      <style nonce="<?= e(csp_nonce()) ?>">
        .cnt-hub-panel{display:none;}
        .cnt-hub-panel.active{display:block;}
        .cnt-hub-tab.active{background:rgba(59,130,246,0.15)!important; color:#3b82f6!important;}
        button.cnt-btn{font-family:inherit;text-align:start;}
      </style>

      <!-- ═══ پنل ۱: محتواهای من ═══ -->
      <div class="cnt-hub-panel <?= $initialSection === 'overview' ? 'active' : '' ?>" data-cnt-panel="overview">
      <section class="cnt-stats">
        <article class="cnt-stat-card"><span class="cnt-stat-icon"><i class="material-icons">video_library</i></span><div><small>کل محتواها</small><strong><?= fa_number((int)($stats['total'] ?? 0)) ?></strong></div></article>
        <article class="cnt-stat-card"><span class="cnt-stat-icon"><i class="material-icons">hourglass_empty</i></span><div><small>در انتظار</small><strong><?= fa_number((int)($stats['pending'] ?? 0)) ?></strong></div></article>
        <article class="cnt-stat-card"><span class="cnt-stat-icon"><i class="material-icons">public</i></span><div><small>منتشر شده</small><strong><?= fa_number((int)($stats['published'] ?? 0)) ?></strong></div></article>
        <article class="cnt-stat-card"><span class="cnt-stat-icon"><i class="material-icons">payments</i></span><div><small>درآمد دریافتی</small><strong><?= fa_number(number_format((float)($totalRevenue ?? 0))) ?></strong></div></article>
      </section>

      <?php if (empty($submissions)): ?>
        <section class="cnt-card cnt-empty">
          <span class="material-icons">ondemand_video</span>
          <h2>هنوز محتوایی ثبت نکرده‌اید</h2>
          <p>اولین ویدیوی خود را ثبت کنید تا پس از بررسی مدیریت وارد مسیر درآمدزایی شود.</p>
          <button type="button" class="cnt-btn cnt-btn-primary" data-cnt-section="submit"><span class="material-icons">upload_file</span> ارسال محتوا</button>
        </section>
      <?php else: ?>
        <section class="cnt-list">
          <?php foreach ($submissions as $item): $meta = $statusMeta((string)($item->status ?? '')); ?>
            <article class="cnt-content-card">
              <div class="cnt-content-card__top">
                <span class="cnt-card-icon"><i class="material-icons">play_circle</i></span>
                <div>
                  <h2 class="cnt-card-title"><?= e($item->title ?? 'بدون عنوان') ?></h2>
                  <div class="cnt-card-meta"><?= e($platformLabel($item->platform ?? '')) ?> · <?= e(!empty($item->created_at) ? to_jalali($item->created_at) : '—') ?></div>
                </div>
                <span class="cnt-badge <?= e($meta[1]) ?>"><i class="material-icons icon-xs"><?= e($meta[2]) ?></i><?= e($meta[0]) ?></span>
              </div>
              <div class="cnt-card-foot">
                <small><?= e(mb_substr((string)($item->description ?? ''), 0, 120)) ?></small>
                <div class="cnt-actions">
                  <?php /* 🛡️ FIX-MOD24-06: دکمهٔ ویرایش در کارت لیست — به‌جز تعلیق‌شده (قفل ادمین) */ ?>
                  <?php if (($item->status ?? '') !== 'suspended'): ?>
                    <a href="<?= e(url('/content/' . (int)$item->id . '/edit')) ?>" class="cnt-btn cnt-btn-ghost"><span class="material-icons">edit</span> <?= ($item->status ?? '') === 'rejected' ? 'اصلاح و ارسال مجدد' : 'ویرایش' ?></a>
                  <?php endif; ?>
                  <a href="<?= e(url('/content/' . (int)$item->id)) ?>" class="cnt-btn cnt-btn-ghost"><span class="material-icons">visibility</span> جزئیات</a>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>
      </div><!-- /cnt-hub-panel overview -->

      <!-- ═══ پنل ۲: ارسال محتوا ═══ -->
      <div class="cnt-hub-panel <?= $initialSection === 'submit' ? 'active' : '' ?>" data-cnt-panel="submit">
      <section class="cnt-form-card">
        <div class="cnt-form-card__head"><h2><span class="material-icons">edit_note</span> اطلاعات محتوا</h2></div>
        <div class="cnt-form-card__body">
          <div class="alert alert-info" role="alert">
            <i class="material-icons" aria-hidden="true">info</i>
            <div>ویدیو می‌تواند در آپارات، یوتیوب یا یک آپلودسنتر معتبر باشد. درآمد از ماه سوم پس از تأیید محاسبه می‌شود.</div>
          </div>
          <form id="contentForm" method="POST" novalidate data-store-url="<?= e(url('/content/store')) ?>" data-index-url="<?= e(url('/content')) ?>" data-csrf="<?= e(csrf_token()) ?>">
            <input type="hidden" name="_csrf_token" id="_csrf_token" value="<?= csrf_token() ?>">
            <div class="cnt-form-row">
              <div class="form-group">
                <label for="platform">پلتفرم <span class="text-danger">*</span></label>
                <select name="platform" id="platform" class="form-control" required>
                  <option value="">انتخاب کنید...</option>
                  <option value="aparat">آپارات</option>
                  <option value="youtube">یوتیوب</option>
                  <option value="upload_center">آپلود سنتر</option>
                </select>
                <small id="platform-help" class="form-text text-muted">محل قرار گرفتن یا دانلود ویدیو را انتخاب کنید.</small>
                <div class="invalid-feedback" id="platform-error"></div>
              </div>
              <div class="form-group">
                <label for="category">دسته‌بندی</label>
                <select name="category" id="category" class="form-control">
                  <option value="">انتخاب کنید...</option>
                  <option value="comedy">طنز و کمدی</option><option value="education">آموزشی</option><option value="tech">تکنولوژی</option><option value="cooking">آشپزی</option><option value="music">موسیقی</option><option value="vlog">ولاگ</option><option value="gaming">بازی</option><option value="art">هنر و خلاقیت</option><option value="sport">ورزشی</option><option value="other">سایر</option>
                </select>
              </div>
            </div>
            <div class="form-group">
              <label for="video_url">لینک ویدیو <span class="text-danger">*</span></label>
              <input type="url" name="video_url" id="video_url" class="form-control" dir="ltr" placeholder="https://www.youtube.com/watch?v=..." required maxlength="500">
              <small class="form-text text-muted" id="url-hint">لینک کامل ویدیو را از مرورگر کپی کنید.</small>
              <div class="invalid-feedback" id="video_url-error"></div>
            </div>
            <div class="form-group">
              <label for="title">عنوان ویدیو <span class="text-danger">*</span></label>
              <input type="text" name="title" id="title" class="form-control" maxlength="255" minlength="5" placeholder="عنوان ویدیوی خود را وارد کنید" required>
              <small class="form-text text-muted"><span id="title-count">0</span>/255 کاراکتر</small>
              <div class="invalid-feedback" id="title-error"></div>
            </div>
            <div class="form-group">
              <label for="description">توضیحات</label>
              <textarea name="description" id="description" class="form-control" rows="4" maxlength="2000" placeholder="توضیح کوتاهی درباره ویدیو بنویسید..." ></textarea>
              <small class="form-text text-muted"><span id="descCount">0</span>/2000 کاراکتر</small>
            </div>
            <div class="agreement-box">
              <h6><i class="material-icons">gavel</i> تعهدنامه همکاری محتوایی</h6>
              <div class="agreement-text" tabindex="0" role="region" aria-label="متن تعهدنامه"><?= nl2br(e($agreementText ?? '')) ?></div>
              <div class="form-check mt-3">
                <input type="checkbox" name="agreement_accepted" id="agreement_accepted" value="1" class="form-check-input" required>
                <label for="agreement_accepted" class="form-check-label"><strong>تمامی شرایط را مطالعه کردم و می‌پذیرم.</strong></label>
                <div class="invalid-feedback" id="agreement-error">پذیرش تعهدنامه الزامی است.</div>
              </div>
            </div>
            <div class="cnt-actions mt-4">
              <button type="submit" id="submitBtn" class="cnt-btn cnt-btn-primary" disabled aria-busy="false"><i class="material-icons">send</i> ارسال محتوا</button>
              <button type="reset" class="cnt-btn cnt-btn-ghost" id="resetBtn"><i class="material-icons">refresh</i> پاک کردن فرم</button>
            </div>
          </form>
        </div>
      </section>
      </div><!-- /cnt-hub-panel submit -->

      <!-- ═══ پنل ۳: درآمدها ═══ -->
      <div class="cnt-hub-panel <?= $initialSection === 'revenues' ? 'active' : '' ?>" data-cnt-panel="revenues">
      <section class="cnt-stats">
        <article class="cnt-stat-card"><span class="cnt-stat-icon"><i class="material-icons">check_circle</i></span><div><small>پرداخت‌شده</small><strong><?= fa_number(number_format((float)$totalPaid)) ?></strong></div></article>
        <article class="cnt-stat-card"><span class="cnt-stat-icon"><i class="material-icons">schedule</i></span><div><small>در انتظار</small><strong><?= fa_number(number_format((float)$totalPending)) ?></strong></div></article>
      </section>
      <?php if (empty($revenues)): ?>
        <section class="cnt-card cnt-empty"><span class="material-icons">payments</span><h2>درآمدی ثبت نشده</h2><p>پس از انتشار و ثبت درآمد توسط مدیریت، پرداخت‌های شما اینجا نمایش داده می‌شود.</p></section>
      <?php else: ?>
        <section class="cnt-list">
          <?php foreach ($revenues as $r): $st = $revStatusMeta($r->status ?? ''); $sid = (int)($r->submission_id ?? $r->content_id ?? 0); ?>
          <article class="cnt-revenue-card">
            <div class="cnt-content-card__top">
              <span class="cnt-card-icon"><i class="material-icons">payments</i></span>
              <div>
                <h2 class="cnt-card-title"><?= e($r->video_title ?? ('محتوا #' . $sid)) ?></h2>
                <div class="cnt-card-meta">دوره <?= e($r->period ?? '—') ?> · <?= e(!empty($r->created_at) ? to_jalali($r->created_at) : '—') ?></div>
              </div>
              <span class="cnt-badge <?= e($st[1]) ?>"><?= e($st[0]) ?></span>
            </div>
            <div class="campaign-metrics mt-3">
              <div><small>درآمد کل</small><strong><?= fa_number(number_format((float)($r->total_revenue ?? $r->gross_amount ?? $r->amount ?? 0))) ?></strong></div>
              <div><small>خالص شما</small><strong><?= fa_number(number_format((float)($r->net_user_amount ?? $r->amount ?? 0))) ?></strong></div>
              <div><small>بازدید</small><strong><?= fa_number((int)($r->views ?? 0)) ?></strong></div>
            </div>
            <?php if ($sid > 0): ?><div class="cnt-card-foot"><small>شناسه محتوا: #<?= fa_number($sid) ?></small><a class="cnt-btn cnt-btn-ghost" href="<?= e(url('/content/' . $sid)) ?>"><span class="material-icons">visibility</span> جزئیات محتوا</a></div><?php endif; ?>
          </article>
          <?php endforeach; ?>
        </section>
        <?php if ($revTotalPages > 1): ?><div class="pagination-wrapper"><?php for ($i=1; $i <= $revTotalPages; $i++): ?><a href="<?= e(url('/content/revenues?page=' . $i)) ?>" class="pagination-btn <?= $i === $revCurrentPage ? 'active' : '' ?>"><?= e($i) ?></a><?php endfor; ?></div><?php endif; ?>
      <?php endif; ?>
      </div><!-- /cnt-hub-panel revenues -->
    </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای محتوا: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.cnt-hub-panel[data-cnt-panel]');
    var tabBtns = document.querySelectorAll('[data-cnt-section]');

    function showCntSection(section) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.cnt-hub-panel[data-cnt-panel="' + section + '"]');
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) {
            if (b.classList.contains('cnt-hub-tab')) b.classList.toggle('active', b.getAttribute('data-cnt-section') === section);
        });

        try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            var section = btn.getAttribute('data-cnt-section');
            if (section) {
                showCntSection(section);
                try { history.pushState(null, '', '?section=' + section); } catch (err) {}
            }
        });
    });

    // حالت اولیه از URL
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    urlSection = String(urlSection).replace(/[^a-zA-Z0-9_-]/g, ''); /* FIX-R36-W3 (F-A4-04): ?section= خام داخل querySelector می‌توانست SyntaxError بدهد و JS هاب را بکشد */
    if (urlSection !== 'overview') {
        showCntSection(urlSection);
    }
});
</script>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/usercontenthub.css') . '"><link rel="stylesheet" href="' . asset('assets/css/views/usercontentcreate.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/usercontentcreate.js') . '"></script>';
include view_path('layouts.user');
?>
