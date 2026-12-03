<?php
$title = 'سطح کاربری من';
ob_start();
?>

<div class="content-header">
  <h4 class="page-title mb-1">
    <span class="material-icons text-primary">workspace_premium</span>
    سطح کاربری من
  </h4>
  <p class="text-muted mb-0 small">با فعالیت بیشتر یا خرید، سطح خود را ارتقا دهید و از مزایای ویژه بهره‌مند شوید</p>
</div>

<?php if ($progress && $progress->current): ?>
<!-- سطح فعلی -->
<div class="card mt-3">
  <div class="card-body text-center py-4">
    <div class="level-icon-circle mx-auto mb-3" data-level-color="<?= e($progress->current->color ?? '#ccc') ?>">
      <span class="material-icons level-icon" data-level-color="<?= e($progress->current->color ?? '#ccc') ?>">
        <?= e($progress->current->icon ?? 'workspace_premium') ?>
      </span>
    </div>
    <h4 class="level-name mb-2" data-level-color="<?= e($progress->current->color ?? '#333') ?>">
      <?= e($progress->current->name ?? 'نامشخص') ?>
    </h4>

    <?php if (isset($progress->level_type) && $progress->level_type === 'purchased' && !empty($progress->level_expires_at)): ?>
    <span class="badge bg-info small">خریداری‌شده — انقضا: <?= to_jalali($progress->level_expires_at) ?></span>
    <?php else: ?>
    <span class="badge bg-success bg-opacity-15 text-success small">کسب شده با فعالیت</span>
    <?php endif; ?>

    <p class="text-muted mt-2 mb-0 small">
      امتیاز تجربی شما: <strong class="text-primary"><?= fa_number(number_format((float)($progress->total_xp ?? 0), 0)) ?></strong> XP
      <?php if ((float)($progress->xp_multiplier ?? 1.0) > 1.0): ?>
      <span class="badge bg-warning text-dark ms-1">ضریب XP ویژه ×<?= fa_number($progress->xp_multiplier) ?></span>
      <?php endif; ?>
      <br>فعالیت ماهانه: <strong><?= $progress->monthly_active_days ?? 0 ?></strong> روز
    </p>
  </div>
</div>

<!-- پاداش‌های فعلی -->
<div class="card mt-3">
  <div class="card-header">
    <h6 class="card-title mb-0">
      <span class="material-icons text-success icon-lg align-middle">card_giftcard</span>
      مزایای سطح فعلی شما
    </h6>
  </div>
  <div class="card-body">
    <div class="row">
      <div class="col-md-4 col-6 mb-3 text-center">
        <h5 class="text-primary mb-1"><?= e($bonuses->earning_bonus_percent) ?>%</h5>
        <small class="text-muted">افزایش درآمد تسک</small>
      </div>
      <div class="col-md-4 col-6 mb-3 text-center">
        <h5 class="text-info mb-1"><?= e($bonuses->referral_bonus_percent) ?>%</h5>
        <small class="text-muted">افزایش کمیسیون معرفی</small>
      </div>
      <div class="col-md-4 col-6 mb-3 text-center">
        <h5 class="text-warning mb-1">+<?= e($bonuses->daily_task_limit_bonus) ?></h5>
        <small class="text-muted">سقف تسک روزانه</small>
      </div>
      <div class="col-md-4 col-6 mb-3 text-center">
        <h5 class="text-success mb-1"><?= fa_number(number_format($bonuses->withdrawal_limit_bonus)) ?></h5>
        <small class="text-muted">افزایش سقف برداشت</small>
      </div>
      <div class="col-md-4 col-6 mb-3 text-center">
        <h5 class="mb-1"><?= $bonuses->priority_support ? '✅' : '❌' ?></h5>
        <small class="text-muted">پشتیبانی اولویت‌دار</small>
      </div>
      <div class="col-md-4 col-6 mb-3 text-center">
        <h5 class="mb-1"><?= $bonuses->special_badge ? '✅' : '❌' ?></h5>
        <small class="text-muted">نشان ویژه</small>
      </div>
    </div>
  </div>
</div>

<!-- پیشرفت تا سطح بعدی -->
<?php if (!$progress->is_max && $progress->next): ?>
<div class="card mt-3">
  <div class="card-header">
    <h6 class="card-title mb-0">
      <span class="material-icons text-warning icon-lg align-middle">trending_up</span>
      پیشرفت تا سطح «<?= e($progress->next->name) ?>»
    </h6>
  </div>
  <div class="card-body">
    <!-- نوار پیشرفت کلی -->
    <div class="mb-3">
      <div class="d-flex justify-content-between mb-1 small">
        <span>پیشرفت کلی</span>
        <span class="fw-bold"><?= e($progress->progress) ?>%</span>
      </div>
      <div class="progress progress-thin">
        <div class="progress-bar" style="width: <?= e($progress->progress) ?>%;" data-level-color="<?= e($progress->next->color ?? '#4fc3f7') ?>"></div>
      </div>
      <?php
      // 🛡️ X192 (راند ۴۹ — فرمول نسبی): «چقدر مانده» از دادهٔ زندهٔ همان منبع حقیقت.
      // قید «شرط امتیازی» عمدی است — گیت‌های دیگر (روز/تسک/درآمد) در جزئیات پایین نشان داده می‌شوند.
      $remainXp = (float)($progress->next->min_score ?? 0) - (float)($progress->total_xp ?? 0);
      ?>
      <p class="text-muted small mb-0 mt-1">
        <?php if ($remainXp > 0): ?>
          شرط امتیازی: <strong class="text-primary"><?= fa_number(number_format($remainXp, 0)) ?></strong> XP دیگر تا سطح «<?= e($progress->next->name) ?>».
        <?php else: ?>
          شرط امتیازی سطح «<?= e($progress->next->name) ?>» کامل شده ✅ — سایر شرایط (در صورت فعال بودن) در جزئیات زیر.
        <?php endif; ?>
      </p>
    </div>

    <!-- جزئیات -->
    <?php foreach ($progress->details as $detail): ?>
    <div class="mb-2">
      <div class="d-flex justify-content-between small">
        <span><?= e($detail->label) ?></span>
        <span>
          <strong><?= is_float($detail->current) ? fa_number(number_format($detail->current)) : e($detail->current) /* FIX-R36-W3 (F-A4-06): شاخهٔ non-float هم اکنون escape می‌شود */ ?></strong>
          / <?= is_float($detail->required) ? fa_number(number_format($detail->required)) : e($detail->required) /* FIX-R36-W3 (F-A4-06) */ ?>
        </span>
      </div>
      <div class="progress progress-thin">
        <div class="progress-bar bg-info" style="width: <?= e($detail->percent) ?>%;"></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php
// ═════════════════════════════════════════════════════════════════════════
// X373 (راند ۹۳) — «جدول امتیاز ماهانه» از لجر score_events.
// کنترلرِ این صفحه (LevelController) خارج از مالکیت این راند است؛ خواندنِ
// سرویسِ static-callable در ویو، الگوی مجاز خانه است (views/layouts/user.php
// از app(Service) در ویو استفاده می‌کند). خواندن fail-open است تا خرابیِ
// جدول امتیاز هیچ‌گاه صفحهٔ سطح را ۵۰۰ نکند.
// ═════════════════════════════════════════════════════════════════════════
$lbTop = [];
$lbChampion = null;
$lbMyRank = null;
$lbMedals = [1 => '🥇', 2 => '🥈', 3 => '🥉'];
try {
    $lbTop = \App\Services\Score\MonthlyLeaderboard::top(10);
    $lbChampion = \App\Services\Score\MonthlyLeaderboard::championOfPreviousMonth();
    $lbCurrentUserId = (int)(user_id() ?? 0);
    if ($lbCurrentUserId > 0) {
        $lbMyRank = \App\Services\Score\MonthlyLeaderboard::rankFor($lbCurrentUserId);
    }
} catch (\Throwable $lbEx) {
    // fail-open: جدول امتیاز اختیاری است — صفحهٔ سطح باید همیشه بالا بیاید
}
?>

<!-- جدول امتیاز ماهانه -->
<div class="card mt-3">
  <div class="card-header">
    <h6 class="card-title mb-0">
      <span class="material-icons text-warning icon-lg align-middle">emoji_events</span>
      جدول امتیاز ماهانه
    </h6>
  </div>
  <div class="card-body">

    <!-- صدرنشین ماه قبل -->
    <div class="row mb-3">
      <div class="col-12">
        <?php if (!empty($lbChampion)): ?>
        <div class="alert alert-warning bg-opacity-10 mb-0 d-flex align-items-center">
          <span class="material-icons me-2">military_tech</span>
          <div class="small">
            صدرنشین ماه قبل: <strong><?= e($lbChampion['name'] !== '' ? $lbChampion['name'] : 'کاربر #' . $lbChampion['user_id']) ?></strong>
            با <strong class="text-primary"><?= fa_number(number_format((float)$lbChampion['total'], 0)) ?></strong> XP
          </div>
        </div>
        <?php else: ?>
        <p class="text-muted small mb-0">هنوز صدرنشینی ثبت نشده</p>
        <?php endif; ?>
      </div>
    </div>

    <!-- ده نفر برتر این ماه -->
    <div class="table-responsive">
      <table class="table table-hover mb-2 small">
        <thead>
          <tr><th>رتبه</th><th>کاربر</th><th>XP ماه جاری</th></tr>
        </thead>
        <tbody>
          <?php if (empty($lbTop)): ?>
          <tr><td colspan="3" class="text-center text-muted py-3">هنوز امتیازی در این ماه ثبت نشده است.</td></tr>
          <?php else: ?>
          <?php foreach ($lbTop as $lbRow): ?>
          <tr<?= ($lbMyRank !== null && (int)$lbRow['rank'] === (int)$lbMyRank) ? ' class="table-warning"' : '' ?>>
            <td><?= $lbMedals[(int)$lbRow['rank']] ?? fa_number((int)$lbRow['rank']) ?></td>
            <td><?= e($lbRow['name'] !== '' ? $lbRow['name'] : 'کاربر #' . $lbRow['user_id']) ?></td>
            <td><strong><?= fa_number(number_format((float)$lbRow['total'], 0)) ?></strong></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- رتبهٔ شما -->
    <?php if ($lbMyRank !== null): ?>
    <p class="text-muted small mb-0">
      رتبهٔ شما در این ماه: <strong class="text-primary"><?= $lbMedals[(int)$lbMyRank] ?? fa_number((int)$lbMyRank) ?></strong>
      (<?= fa_number((int)$lbMyRank) ?>)
    </p>
    <?php endif; ?>

  </div>
</div>

<!-- تمام سطوح + خرید -->
<div class="card mt-3">
  <div class="card-header">
    <h6 class="card-title mb-0">
      <span class="material-icons text-primary icon-lg align-middle">stars</span>
      سطوح موجود
    </h6>
  </div>
  <div class="card-body">
    <div class="row">
      <?php foreach ($allLevels as $level): ?>
      <?php $isCurrent = ($progress && $progress->current && $progress->current->slug === $level->slug); ?>
      <div class="col-lg-3 col-md-6 mb-3">
        <div class="card h-100 level-card <?= $isCurrent ? 'border-primary' : '' ?>" data-level-color="<?= e($level->color) ?>">
          <div class="card-body text-center">
            <div class="level-icon-circle mx-auto mb-2" data-level-color="<?= e($level->color) ?>">
              <span class="material-icons level-icon" data-level-color="<?= e($level->color) ?>">
                <?= e($level->icon ?? 'workspace_premium') ?>
              </span>
            </div>
            <h6 class="level-name mb-1" data-level-color="<?= e($level->color) ?>"><?= e($level->name) ?></h6>

            <?php if ($isCurrent): ?>
            <span class="badge bg-success mb-2">سطح فعلی شما</span>
            <?php endif; ?>

            <ul class="list-unstyled text-start small mb-2">
              <li>📈 افزایش درآمد: <strong><?= e($level->earning_bonus_percent) ?>%</strong></li>
              <li>👥 کمیسیون معرفی: <strong>+<?= e($level->referral_bonus_percent) ?>%</strong></li>
              <li>📋 سقف تسک: <strong>+<?= e($level->daily_task_limit_bonus) ?></strong></li>
              <?php if ($level->priority_support): ?><li>⭐ پشتیبانی اولویت‌دار</li><?php endif; ?>
              <?php if ($level->special_badge): ?><li>🏅 نشان ویژه</li><?php endif; ?>
            </ul>

            <hr class="my-2">

            <div class="small text-muted">
              <strong>شرایط فعالیت:</strong><br>
              <?= e($level->min_active_days) ?> روز | <?= e($level->min_completed_tasks) ?> تسک
              <?php if ($level->min_total_earning > 0): ?>
              <br><?= fa_number(number_format($level->min_total_earning)) ?> تومان درآمد
              <?php endif; ?>
              <?php /* FIX-CYB (بچ تومان): آستانهٔ تتری هم هنگام تنظیم نمایش داده می‌شود — سطح‌ها دو آستانهٔ مستقل دارند */ ?>
              <?php if ((float)($level->min_total_earning_usdt ?? 0) > 0): ?>
              <br><?= fa_number(number_format((float)$level->min_total_earning_usdt, 2)) ?> USDT درآمد
              <?php endif; ?>
            </div>

            <?php
            $canBuy = !$isCurrent && ($level->purchase_price_irt > 0 || $level->purchase_price_usdt > 0);
            $price = $currencyMode === 'usdt' ? $level->purchase_price_usdt : $level->purchase_price_irt;
            $priceLabel = $currencyMode === 'usdt' ? fa_number(number_format($price, 2)) . ' USDT' : fa_number(number_format($price)) . ' تومان';
            ?>

            <?php if ($canBuy && $price > 0): ?>
            <button class="btn btn-sm btn-outline-primary mt-2 w-100 btn-buy-level"
                    data-slug="<?= e($level->slug) ?>"
                    data-name="<?= e($level->name) ?>"
                    data-price="<?= e($price) ?>"
                    data-price-label="<?= e($priceLabel) ?>"
                    data-currency="<?= e($currencyMode) ?>">
              خرید <?= e($priceLabel) ?>
            </button>
            <?php elseif ($level->slug === 'bronze'): ?>
            <span class="text-muted small">سطح پیش‌فرض</span>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<!-- هشدار سقوط سطح -->
<div class="alert mt-3 level-warning">
  <div class="d-flex align-items-start">
    <span class="material-icons me-2 text-warning">warning</span>
    <div class="small text-warning">
      <strong>توجه مهم:</strong>
      اگر در یک ماه کمتر از <strong><?= setting('level_downgrade_inactive_days', 3) ?> روز</strong> فعالیت داشته باشید، سطح شما (در صورت کسب با فعالیت) به سطح برنز بازمی‌گردد.
      سطوح خریداری‌شده تا پایان مدت اعتبار حفظ می‌شوند.
    </div>
  </div>
</div>

<!-- تاریخچه -->
<div class="card mt-3 mb-4">
  <div class="card-header">
    <h6 class="card-title mb-0">
      <span class="material-icons text-primary icon-lg align-middle">history</span>
      تاریخچه تغییرات سطح
    </h6>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0 small">
        <thead>
          <tr><th>#</th><th>از سطح</th><th>به سطح</th><th>نوع</th><th>دلیل</th><th>تاریخ</th></tr>
        </thead>
        <tbody>
          <?php if (empty($history)): ?>
          <tr><td colspan="6" class="text-center text-muted py-3">تاریخچه‌ای وجود ندارد.</td></tr>
          <?php else: ?>
          <?php
          // 🛡️ FIX-X153 (راند 37): مقادیر واقعی انجین (earned/downgraded/expired/admin_manual)
          // قبلاً در نگاشت برچسب‌ها نبودند و تاریخچه، کلید خام انگلیسی نشان می‌داد.
          $typeLabels = [
            'earned' => 'ارتقا', 'upgrade' => 'ارتقا',
            'downgraded' => 'سقوط', 'downgrade' => 'سقوط',
            'purchase' => 'خرید',
            'expired' => 'انقضا', 'expire' => 'انقضا',
            'admin_manual' => 'ادمین', 'admin' => 'ادمین',
            'reset' => 'ریست',
          ];
          $typeClasses = [
            'earned' => 'badge-success', 'upgrade' => 'badge-success',
            'downgraded' => 'badge-danger', 'downgrade' => 'badge-danger',
            'purchase' => 'badge-info',
            'expired' => 'badge-warning', 'expire' => 'badge-warning',
            'admin_manual' => 'badge-secondary', 'admin' => 'badge-secondary',
            'reset' => 'badge-secondary',
          ];
          ?>
          <?php foreach ($history as $idx => $h): ?>
          <tr>
            <td class="text-muted"><?= $idx + 1 ?></td>
            <td><?= e($h->from_level_name ?? $h->from_level ?? '—') ?></td>
            <td><strong><?= e($h->to_level_name ?? $h->to_level) ?></strong></td>
            <td><span class="badge <?= $typeClasses[$h->change_type] ?? '' ?>"><?= e($typeLabels[$h->change_type] ?? $h->change_type) ?></span></td>
            <td class="small"><?= e($h->reason ?? '—') ?></td>
            <td class="small"><?= to_jalali($h->created_at ?? '') ?></td>
          </tr>
          <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userlevelindex.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/userlevelindex.js') . '" data-purchase-url="' . e(url('/level/purchase')) . '"></script>';
include view_path('layouts.user');
?>
