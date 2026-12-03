<?php $layout='user'; ob_start();
// 🛡️ FIX-R3-F7 (LOW): قرارداد فیلدها با کوئری findByIdWithAd هم‌تراز شد —
// کوئری «a.title as ad_title, a.description as ad_description, a.link as video_link»
// برمی‌گرداند؛ قبلاً ویو youtube_url/target_url و title/description می‌خواند و
// در مسیر عادی هیچ لینک/عنوانی نمایش داده نمی‌شد. کلیدهای قدیمی به‌عنوان
// fallback حفظ شدند (سازگاری با ردیف‌های حاصل از مسیرهای دیگر).
$ytUrl = $task->video_link ?? $task->youtube_url ?? $task->target_url ?? '';
// 🛡️ FIX-R3-F5 (P2): استخراج شناسهٔ ویدیو فقط از allowlist سخت‌گیرانهٔ یوتیوب
// (https + هاست مجاز + الگوهای کانونی) — helpers/security.php::youtube_video_id
$videoId = function_exists('youtube_video_id') ? youtube_video_id($ytUrl) : null;
// لینک خارجیِ fallback فقط روی همان allowlist (بدون ID قابل‌استخراج) مجاز است
$fallbackLinkAllowed = $videoId === null && $ytUrl !== '' && function_exists('youtube_watch_link_allowed') && youtube_watch_link_allowed($ytUrl);
// 🛡️ FIX-YT-3/7 (تصمیم ۲-گزینه A) + FIX-R1-2: مدت سنجش صفحه = «قرارداد سرور»
// (requiredWatchSeconds = بیشینهٔ مدت ویدیو و کف سراسری — از کنترلر پاس داده می‌شود)؛
// اگر ثبت نشده بود، مدت رکورد اجرا؛ در نبود هر دو = fail-closed (بدون هیچ پیش‌فرض).
$duration = (int)($requiredWatchSeconds ?? 0);
if ($duration <= 0 && isset($task->video_duration) && (int)$task->video_duration > 0) {
    $duration = (int)$task->video_duration;
}
$durationMissing = $duration <= 0;
?>
<div class="content-header d-flex justify-content-between align-items-center">
  <div>
    <h4 class="page-title mb-1"><span class="material-icons text-danger">play_circle</span> تماشای ویدیو</h4>
    <p class="text-muted mb-0 small"><?= e($task->ad_title ?? $task->title ?? '') ?></p>
  </div>
  <a href="<?= url('/adtube') ?>" class="btn btn-outline-secondary btn-sm">
    <span class="material-icons icon-sm align-middle">arrow_back</span> بازگشت
  </a>
</div>

<div class="row mt-3 justify-content-center">
  <div class="col-md-10">
    <div class="card">
      <div class="card-body">

        <?php if($videoId): ?>
        <div class="ratio ratio-16x9 mb-3">
          <!-- youtube-nocookie.com: حالت privacy-enhanced یوتیوب — کوکی tracking برای کاربر ست نمی‌شود -->
          <!-- FIX-YT-7: enablejsapi=1 برای خواندن مدت واقعی پلیر (IFrame API) و راستی‌آزمایی mismatch -->
          <iframe id="ytFrame"
            src="https://www.youtube-nocookie.com/embed/<?= e($videoId) ?>?autoplay=1&rel=0&enablejsapi=1"
            allow="autoplay; encrypted-media" allowfullscreen
            title="پخش‌کننده ویدیوی AdTube"
            referrerpolicy="strict-origin-when-cross-origin"></iframe>
        </div>
        <?php elseif($fallbackLinkAllowed): ?>
        <!-- 🛡️ FIX-R3-F5: fallback خارجی فقط برای هاست‌های allowlist یوتیوب (https) — نه هر URL -->
        <div class="alert alert-info">
          <a href="<?= sanitize_url($ytUrl) ?>" rel="noopener noreferrer" target="_blank" class="btn btn-danger mb-3">
            <span class="material-icons icon-sm align-middle">open_in_new</span> باز کردن ویدیو در یوتیوب
          </a>
        </div>
        <?php elseif($ytUrl !== ''): ?>
        <!-- 🛡️ FIX-R3-F5: لینک نامعتبر (دامنهٔ غیرمجاز/http/بدون ID) دیگر به بیرون لینک نمی‌شود -->
        <div class="alert alert-warning">لینک این ویدیو معتبر نیست؛ لطفاً از فهرست AdTube ویدیوی دیگری را انتخاب کنید.</div>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center mb-3">
          <div>
            <div class="fw-bold"><?= e($task->ad_title ?? $task->title ?? '') ?></div>
            <small class="text-muted"><?= e($task->ad_description ?? $task->description ?? '') ?></small>
          </div>
          <div class="text-center">
            <!-- FIX-S20-F3 (بازبینی بخش ۲۰): واحد پاداش از ارز خود کمپین —
                 findByIdWithAd ست a.currency as reward_currency را برمی‌گرداند؛
                 پاداش‌های USDT دیگر «تومان» نشان داده نمی‌شوند. -->
            <div class="fw-bold text-success fs-5"><?= fa_number(number_format($task->reward_amount ?? $task->reward ?? 0)) ?> <?= strtolower(trim((string)($task->reward_currency ?? 'irt'))) === 'usdt' ? 'تتر' : 'تومان' ?></div>
            <small class="text-muted">پاداش</small>
          </div>
        </div>

        <?php if ($durationMissing): ?>
        <!-- 🛡️ FIX-YT-7: fail-closed — بدون مدت ثبت‌شده، تماشا/تسویه مجاز نیست (بدون هیچ پیش‌فرض) -->
        <div class="alert alert-danger d-flex align-items-center gap-2">
          <span class="material-icons">block</span>
          <div>مدت واقعی این ویدیو در سیستم ثبت نشده است؛ تماشای این کمپین ممکن نیست. لطفاً از فهرست AdTube ویدیوی دیگری را انتخاب کنید.</div>
        </div>
        <?php else: ?>
        <!-- 🛡️ FIX-S20-CLOSE-F1: شمارش فقط «هنگام پخش واقعی» پیش می‌رود؛ سیگنال پخش هر
             چند ثانیه به سرور می‌رود و بدون آن پاداشی ثبت نمی‌شود (تسویهٔ fail-closed). -->
        <div class="alert alert-warning d-flex align-items-center gap-2" id="waitAlert">
          <span class="material-icons">timer</span>
          <div>برای دریافت پاداش، ویدیو را حداقل <strong><?= $duration ?> ثانیه</strong> «در حال پخش» تماشا کنید.
            زمان فقط هنگام پخش واقعی پیش می‌رود: <strong id="countdown"><?= $duration ?></strong> ثانیه باقی‌مانده</div>
        </div>
        <?php endif; ?>

        <form method="POST" action="<?= url("/adtube/{$execution->id}/submit") ?>" id="submitForm">
          <?= csrf_field() ?>
          <!-- 🛡️ FIX-R3-F2: چالش تک‌مصرفِ سمت‌سرور (showExecute مینت می‌کند، submit با hash_equals می‌سنجد) -->
          <input type="hidden" name="watch_challenge" id="watchChallenge" value="<?= e($watchChallenge ?? '') ?>">
          <input type="hidden" name="watched_seconds" id="watchedSeconds" value="0">
          <input type="hidden" name="watch_time" id="watchTime" value="0">
          <input type="hidden" name="progress_percent" id="progressPercent" value="0">
          <!-- 🛡️ FIX-S20-CLOSE-F1: فیلد مخفی playback_speed حذف شد — سرور دیگر هیچ ادعای
               سرعتی را در پاداش نمی‌پذیرد (کلمپ ۱×)؛ سرور فقط مقدار غیرممکن (>۲.۵x)
               را به‌عنوان نشانهٔ دستکاری رد می‌کند. -->
          <!-- 🛡️ FIX-YT-7: مدت واقعی گزارش‌شدهٔ پلیر (IFrame API) برای سنجش mismatch در سرور -->
          <input type="hidden" name="player_duration" id="playerDuration" value="0">
          <button type="submit" class="btn btn-success w-100" id="btnSubmit" disabled>
            <span class="material-icons icon-sm align-middle">check_circle</span>
            تایید تماشا و دریافت پاداش
          </button>
        </form>
      </div>
    </div>
  </div>
</div>



<?php
$content = ob_get_clean();
$styles = '';
$scripts = '';
if ($durationMissing) {
    // بدون مدت ثبت‌شده: اسکریپت تایمر لازم نیست — دکمه هم غیرفعال می‌ماند
    $scripts = '';
} else {
    // 🛡️ FIX-S20-CLOSE-F1: cache-bust بر اساس خود فایل (filemtime) — پلیر جدید (با
    // سیگنال پخش) باید حتماً جای نسخهٔ کش‌شدهٔ قدیمی بنشیند؛ وابسته به bump
    // دستی ASSET_VERSION نیست.
    $playerJsPath = public_path('assets/js/views/useradtubeexecute.js');
    $playerJsVer = is_string($playerJsPath) && $playerJsPath !== '' && is_file($playerJsPath)
        ? (string)filemtime($playerJsPath)
        : e(asset_ver());
    $scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/useradtubeexecute.js') . '?v=' . $playerJsVer . '" data-duration="' . (int)$duration . '"></script>';
}
include view_path('layouts.user');
?>
