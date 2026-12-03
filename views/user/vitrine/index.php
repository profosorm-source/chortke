<?php
$title = 'ویترین — بازار دیجیتال (هاب تک‌صفحه‌ای)';
$hideSidebar = true;

// 🛡️ تکمیل معماری هاب تک‌صفحه‌ای ویترین: همه بخش‌های ماژول (بازار فروش،
// خریداران، آگهی‌های من، خریدهای من، درخواست‌های من و فرم ثبت) به‌صورت پنل‌های
// همین صفحه تعریف می‌شوند؛ روترهای قدیمی صرفاً alias هستند و پنل مربوطه را
// باز می‌کنند (الگوی هاب تبلیغات/رفرال/سرمایه‌گذاری).
$allowedSections = ['market', 'wanted', 'listings', 'purchases', 'requests', 'create'];
$initialSection  = in_array(($_GET['section'] ?? ''), $allowedSections, true) ? (string)$_GET['section'] : 'market';

$listingType = ($listingType ?? 'sell') === 'buy' ? 'buy' : 'sell';
$isBuy       = $listingType === 'buy';
$canTrade    = is_array($canTrade ?? null) ? $canTrade : ['ok' => true, 'message' => ''];

$filters        = $filters ?? [];
$wantedFilters  = $wantedFilters ?? [];
$listings       = $listings ?? [];
$wantedListings = $wantedListings ?? [];
$myListings     = $myListings ?? [];
$purchases      = $purchases ?? [];
$requests       = $requests ?? [];
$categories     = $categories ?? [];
$platforms      = $platforms ?? [];
$statuses       = $statuses ?? [];

$statusColors = [
  'pending'=>'warning','active'=>'success','in_escrow'=>'primary',
  'disputed'=>'danger','sold'=>'secondary','cancelled'=>'secondary','rejected'=>'danger',
];
$reqStatusColors = ['pending'=>'warning','accepted'=>'success','rejected'=>'danger','cancelled'=>'secondary'];
$reqStatusLabels = ['pending'=>'در انتظار','accepted'=>'پذیرفته شد','rejected'=>'رد شد','cancelled'=>'لغو شد'];
ob_start();
?>

<div class="fin-wrap">
  <!-- Hero -->
  <section class="fin-hero">
    <div class="fin-hero__main">
      <div class="fin-hero__icon" style="background:rgba(240,185,11,0.15); color:#F0B90B; border:1px solid #F0B90B;">
        <span class="material-icons">storefront</span>
      </div>
      <div>
        <div class="fin-hero__eyebrow" style="color:#F0B90B;">Vitrine Marketplace Hub</div>
        <h1 class="fin-hero__title">ویترین — بازار دیجیتال</h1>
        <p class="fin-hero__sub">خرید و فروش امن پیج، کانال، گروه، VPS، فیلترشکن، سایت و ابزارها با تضمین Escrow و پرداخت USDT.</p>
      </div>
    </div>
    <div class="fin-hero__side">
      <a href="<?= url('/vitrine/sell/create') ?>" class="fin-btn fin-btn-primary" data-vit-section="create" data-vit-mode="sell" style="background:#F0B90B; color:#0b0e11; font-weight:800; border:none;"><i class="material-icons">add_circle</i> ثبت آگهی فروش</a>
      <a href="<?= url('/dashboard') ?>" class="fin-btn fin-btn-ghost"><i class="material-icons">dashboard</i> پنل کاربری</a>
    </div>
  </section>

  <!-- FIX-HUB-NAV-DEDUP: navigation = tab bar only; in-page sidebar removed -->
    <main class="fin-hub-main">

      <!-- تب‌های ناوبری هاب ویترین (تک‌صفحه‌ای) -->
      <nav class="vit-hub-subnav" aria-label="بخش‌های هاب ویترین" style="display:flex; gap:10px; margin-bottom:24px; border-bottom:1px solid var(--fin-border-soft,#181F2A); padding-bottom:14px; flex-wrap:wrap;">
        <button type="button" class="<?= $initialSection === 'market' ? 'active' : '' ?> vit-hub-tab" data-vit-section="market" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
          <span class="material-icons" style="font-size:20px; color:#F0B90B;">store</span> بازار فروش
        </button>
        <button type="button" class="<?= $initialSection === 'wanted' ? 'active' : '' ?> vit-hub-tab" data-vit-section="wanted" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
          <span class="material-icons" style="font-size:20px; color:#3b82f6;">search</span> خریداران
        </button>
        <button type="button" class="<?= $initialSection === 'listings' ? 'active' : '' ?> vit-hub-tab" data-vit-section="listings" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
          <span class="material-icons" style="font-size:20px; color:#10b981;">list_alt</span> آگهی‌های من
        </button>
        <button type="button" class="<?= $initialSection === 'purchases' ? 'active' : '' ?> vit-hub-tab" data-vit-section="purchases" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
          <span class="material-icons" style="font-size:20px; color:#8b5cf6;">shopping_cart</span> خریدهای من
        </button>
        <button type="button" class="<?= $initialSection === 'requests' ? 'active' : '' ?> vit-hub-tab" data-vit-section="requests" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
          <span class="material-icons" style="font-size:20px; color:#f59e0b;">forward_to_inbox</span> درخواست‌های من
        </button>
        <button type="button" class="<?= $initialSection === 'create' ? 'active' : '' ?> vit-hub-tab" data-vit-section="create" data-vit-mode="sell" style="background:transparent; border:none; color:inherit; font-weight:700; padding:10px 18px; border-radius:12px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-family:inherit; font-size:0.95rem;">
          <span class="material-icons" style="font-size:20px; color:#ec4899;">add_circle</span> ثبت آگهی
        </button>
      </nav>
      <style nonce="<?= e(csp_nonce()) ?>">
        .vit-hub-panel{display:none;}
        .vit-hub-panel.active{display:block;}
        .vit-hub-tab.active{background:rgba(240,185,11,0.15)!important; color:#F0B90B!important;}
        /* FIX-X124: کادر طلایی آگهی بوست‌دار — هم‌رنگ هویت طلایی ویترین (#F0B90B) */
        .vitrine-card-boosted{border:2px solid #F0B90B !important; box-shadow:0 8px 22px -8px rgba(240,185,11,0.55); position:relative;}
        .vitrine-card-boosted::before{content:"★"; position:absolute; top:8px; left:12px; color:#F0B90B; font-size:0.95rem; opacity:0.9;}
        .vitrine-card-boosted .badge.bg-warning{background:#F0B90B !important; color:#0b0e11 !important; font-weight:700;}
      </style>

      <?php
      /* 🛡️ FIX-T30-40-R4 (نشان «اولویت فعال» — هم‌الگوی فرم تیکت دور R3):
         وعدهٔ پاپ‌آپ ویترین دو بخش مکانیزم‌دار دارد: ① آگهی‌های فعالِ شما با نشان
         طلایی در صدر نمای پیش‌فرض بازار (FIX-X124 — VitrineService)؛ ② آگهی جدیدی
         که ثبت می‌کنید در اولویت بررسی ادمین (boost_queue_order). این نشان هر دو
         وعده را روی مرز تصمیم (هاب ویترین — بازار/آگهی‌های من/ثبت آگهی) زنده نگه
         می‌دارد. فقط وقتی بوست واقعاً فعال است رندر می‌شود؛ مهلت از مرز داده:
         boost_active/boost_remaining؛ متن زمان از منبع واحد boost_validity_text(). */
      $vitrineBoostUid = (int) (user_id() ?? 0);
      $vitrineBoostRemainingSec = ($vitrineBoostUid > 0 && boost_active('vitrine', $vitrineBoostUid)) ? boost_remaining('vitrine', $vitrineBoostUid) : 0;
      ?>
      <?php if ($vitrineBoostRemainingSec > 0): ?>
          <div class="fin-alert fin-alert-success"><i class="material-icons">bolt</i><div><strong>بوست ویترین (پاداش ویدیو) فعال است.</strong> آگهی‌های فعال شما با نشانِ طلایی در صدر نمای پیش‌فرض بازار دیده می‌شوند و آگهی جدیدی که ثبت می‌کنید در اولویت بررسی قرار می‌گیرد — اعتبار پاداش: <?= e(boost_validity_text($vitrineBoostRemainingSec)) ?>.</div></div>
      <?php endif; ?>

      <!-- ═══════════════ پنل ۱: بازار فروش ═══════════════ -->
      <div class="vit-hub-panel <?= $initialSection === 'market' ? 'active' : '' ?>" data-vit-panel="market">

<!-- 🛡️ OPT-IN REWARD VIDEO BANNER (اولویت بررسی آگهی ویترین) -->
<?php $vitrineFreeBumpEnabled = (bool)config('video_rewards.vitrine_free_bump_enabled', setting('vitrine_free_bump_enabled', 1)); ?>
<?php if ($vitrineFreeBumpEnabled): ?>


<!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S ویترین -->

            <?php /* U1/Round24-Wave3: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
            /* 🛡️ FIX-T30-40-R4 (هم‌الگوی گزینهٔ A کارفرما برای T30-40 — دور T30R4):
               پیام‌های موفقیت پاپ‌آپ دیگر «آگهی شما به صدر صف ... منتقل شد»
               نمی‌گویند (زمان-گذشته + ادعای مطلقِ صدر صفِ بررسی). وعدهٔ واقعی دو بخش است،
               هر دو مکانیزم‌دار: ① در پنجرهٔ اعتبار بوست، آگهی‌های فعالِ شما در بازار عمومی
               با نشانِ طلایی «بوست فعال» و در صدر نمای پیش‌فرض دیده می‌شوند (FIX-X124 —
               VitrineService/boost_active_user_ids)؛ ② آگهی جدیدی که ثبت می‌کنید در اولویت
               بررسی ادمین قرار می‌گیرد (boost_queue_order در Admin/VitrineController). پنجره از
               boost_ttl() (منبع واحد helpers) می‌آید نه عدد هاردکد ویو. */
            $vitrineBoostWindowHours = (int) round(boost_ttl('vitrine') / 3600);
            $rvPrefix = 'vitrine'; $rvArea = 'vitrine'; $rvModalToken = 'vitrine'; $rvStartFn = 'startVitrineRewardedVideo'; $rvHideFn = 'hideVitrineBoostPopupLocal';
            $rvAccent = '#d4af37'; $rvAccentRgb = '212,175,55'; $rvHeading = '🔥 اولویت بررسی و نمایش سریع‌تر آگهی'; $rvBadge = 'کاملاً اختیاری و هدیه';
            $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، آگهی‌های شما با نشانِ طلایی «بوست فعال» در صدر لیست عمومی بازار (نمای پیش‌فرض) دیده شوند و آگهی جدیدی که ثبت می‌کنید در اولویت بررسی و تأیید ادمین قرار بگیرد؟ پاداش تا ' . (e(fa_digits((string) $vitrineBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
            $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: تا ' . (e(fa_digits((string) $vitrineBoostWindowHours))) . ' ساعت، آگهی‌های شما با نشانِ طلایی در صدر لیست عمومی بازار نمایش داده می‌شوند و آگهی جدیدی که ثبت کنید در اولویت بررسی قرار می‌گیرد.'; $rvCloseLabel = 'متوجه شدم';
            $rvCloseJs = 'alert(\'پاداش شما ثبت شد: تا ' . fa_digits((string) $vitrineBoostWindowHours) . ' ساعت، آگهی‌های شما با نشان طلایی در صدر بازار دیده می‌شوند؛ آگهی جدید نیز با اولویت بررسی می‌شود.\');';
            include view_path('partials.reward-video-popup');
            ?>

<?php endif; ?>

<div class="card mt-3">
  <div class="card-body py-2">
    <form method="GET" action="<?= url('/vitrine') ?>" class="row g-2 align-items-end">
      <input type="hidden" name="section" value="market">
      <div class="col-6 col-md-2">
        <label class="form-label small mb-1">دسته‌بندی</label>
        <select name="category" class="form-select form-select-sm">
          <option value="">همه دسته‌ها</option>
          <?php foreach ($categories as $k => $v): ?>
            <option value="<?= e($k) ?>" <?= ($filters['category'] ?? '') === $k ? 'selected' : '' ?>>
              <?= e($v) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-6 col-md-2">
        <label class="form-label small mb-1">پلتفرم</label>
        <select name="platform" class="form-select form-select-sm">
          <?php foreach ($platforms as $k => $v): ?>
            <option value="<?= e($k) ?>" <?= ($filters['platform'] ?? '') === $k ? 'selected' : '' ?>>
              <?= e($v) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label small mb-1">جستجو</label>
        <input type="text" name="search" class="form-control form-control-sm"
               placeholder="عنوان، توضیحات، نام کاربری..."
               value="<?= e($filters['search'] ?? '') ?>">
      </div>
      <div class="col-6 col-md-1">
        <label class="form-label small mb-1">از قیمت</label>
        <input type="number" name="min_price" class="form-control form-control-sm"
               placeholder="USDT" value="<?= e($filters['min_price'] ?? '') ?>" min="0" step="0.01">
      </div>
      <div class="col-6 col-md-1">
        <label class="form-label small mb-1">تا قیمت</label>
        <input type="number" name="max_price" class="form-control form-control-sm"
               placeholder="USDT" value="<?= e($filters['max_price'] ?? '') ?>" min="0" step="0.01">
      </div>
      <div class="col-6 col-md-1">
        <label class="form-label small mb-1">مرتب‌سازی</label>
        <select name="sort" class="form-select form-select-sm">
          <option value="newest"     <?= ($filters['sort'] ?? '') === 'newest'    ? 'selected' : '' ?>>جدیدترین</option>
          <option value="price_asc"  <?= ($filters['sort'] ?? '') === 'price_asc' ? 'selected' : '' ?>>ارزان‌ترین</option>
          <option value="price_desc" <?= ($filters['sort'] ?? '') === 'price_desc'? 'selected' : '' ?>>گران‌ترین</option>
          <option value="members"    <?= ($filters['sort'] ?? '') === 'members'   ? 'selected' : '' ?>>بیشترین عضو</option>
        </select>
      </div>
      <div class="col-6 col-md-2 d-flex gap-1">
        <button class="btn btn-primary btn-sm flex-fill">
          <span class="material-icons icon-sm">search</span> جستجو
        </button>
        <a href="<?= url('/vitrine') ?>" class="btn btn-outline-secondary btn-sm">
          <span class="material-icons icon-sm">refresh</span>
        </a>
      </div>
    </form>
  </div>
</div>

<!-- نتایج -->
<div class="d-flex justify-content-between align-items-center mt-3 mb-2">
  <span class="text-muted small"><?= fa_number(number_format($total)) ?> آگهی یافت شد</span>
</div>

<?php if (empty($listings)): ?>
  <div class="text-center py-5">
    <span class="material-icons text-muted icon-xl">storefront</span>
    <p class="text-muted mt-2">هیچ آگهی فعالی با این فیلترها یافت نشد.</p>
    <a href="<?= url('/vitrine') ?>" class="btn btn-outline-primary btn-sm">نمایش همه</a>
  </div>
<?php else: ?>

<div class="row g-3">
  <?php foreach ($listings as $l): ?>
  <?php
    $catIcons = [
      'page' => 'person', 'channel' => 'campaign', 'group' => 'group',
      'vps' => 'dns', 'vpn' => 'vpn_lock', 'website' => 'language', 'other' => 'sell'
    ];
    $catIcon  = $catIcons[$l->category] ?? 'sell';
    $catLabel = $categories[$l->category] ?? $l->category;
    $platLabel= $platforms[$l->platform] ?? $l->platform;
  ?>
  <div class="col-12 col-md-6 col-lg-4">
    <!-- FIX-X124: کادر طلایی بوست — آگهی بوست‌دار در نمای پیش‌فرض صدر لیست است و اینجا برجسته می‌شود -->
    <div class="card h-100 vitrine-card<?= !empty($l->boosted) ? ' vitrine-card-boosted' : '' ?>">
      <div class="card-body">
        <!-- هدر کارت -->
        <div class="d-flex justify-content-between align-items-start mb-2">
          <div class="d-flex gap-1 flex-wrap">
            <span class="badge bg-primary bg-opacity-10 text-primary">
              <span class="material-icons icon-xs"><?= $catIcon ?></span>
              <?= e($catLabel) ?>
            </span>
            <?php if ($platLabel): ?>
            <span class="badge bg-secondary bg-opacity-10 text-secondary"><?= e($platLabel) ?></span>
            <?php endif; ?>
          </div>
          <!-- نشان‌های فروشنده -->
          <div class="d-flex gap-1 align-items-center">
          <?php if (!empty($l->boosted)): ?>
          <span class="badge bg-warning text-dark" title="این آگهی با بوستِ پشتیبانی، در صدر لیست عمومی (نمای پیش‌فرض) نمایش داده می‌شود (FIX-X124)">
            <span class="material-icons icon-xs">star</span> بوست فعال
          </span>
          <?php endif; ?>
          <?php if (($l->seller_kyc ?? '') === 'verified'): ?>
          <span class="badge bg-success" title="فروشنده احراز هویت شده">
            <span class="material-icons icon-xs">verified</span>
          </span>
          <?php endif; ?>
          </div>
        </div>

        <!-- عنوان -->
        <h6 class="fw-bold mb-1 text-truncate" title="<?= e($l->title) ?>">
          <?= e(mb_substr($l->title, 0, 60)) ?>
        </h6>

        <!-- اطلاعات -->
        <?php if (!empty($l->username) && ((int)($l->seller_id ?? 0) === (int)user_id() || is_admin())): ?>
        <div class="small text-muted mb-1">
          <span class="material-icons icon-xs">alternate_email</span>
          <?= e($l->username) ?>
        </div>
        <?php endif; ?>

        <?php if ($l->member_count > 0): ?>
        <div class="small text-muted mb-2">
          <span class="material-icons icon-xs">group</span>
          <?= fa_number(number_format($l->member_count)) ?> عضو/فالوور
        </div>
        <?php endif; ?>

        <!-- توضیحات کوتاه -->
        <p class="small text-secondary mb-3 vitrine-desc">
          <?= e(mb_substr($l->description, 0, 120)) ?>
        </p>

        <!-- قیمت و دکمه -->
        <div class="d-flex justify-content-between align-items-center mt-auto">
          <div>
            <span class="fw-bold text-success fs-6"><?= fa_number(number_format((float)$l->price_usdt, 2)) ?></span>
            <span class="small text-muted"> USDT</span>
          </div>
          <a href="<?= url('/vitrine/' . $l->id) ?>" class="btn btn-sm btn-outline-primary">
            مشاهده
          </a>
        </div>

        <!-- فروشنده -->
        <div class="mt-2 pt-2 border-top d-flex align-items-center justify-content-between">
          <span class="small text-muted">
            <span class="material-icons icon-xs">person</span>
            <?= e($l->seller_name ?? '—') ?>
          </span>
          <?php if (!empty($l->seller_tier)): ?>
          <span class="badge bg-warning bg-opacity-20 text-warning badge-xs">
            <?= e($l->seller_tier) ?>
          </span>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- Pagination -->
<?php if ($pages > 1): ?>
<nav class="d-flex justify-content-center mt-4">
  <ul class="pagination pagination-sm mb-0">
    <?php if ($page > 1): ?>
    <li class="page-item">
      <a class="page-link" href="?<?= http_build_query(array_merge($filters, ['page' => $page - 1, 'section' => 'market'])) ?>">
        <span class="material-icons icon-sm">chevron_right</span>
      </a>
    </li>
    <?php endif; ?>
    <?php $pgTotal = (int)$pages; $pgItems = [1]; $wStart = max(2, $page - 2); $wEnd = min($pgTotal - 1, $page + 2);
    if ($wStart > 2) { $pgItems[] = '…'; }
    for ($i = $wStart; $i <= $wEnd; $i++) { $pgItems[] = $i; }
    if ($pgTotal > 1 && $wEnd < $pgTotal - 1) { $pgItems[] = '…'; }
    if ($pgTotal > 1) { $pgItems[] = $pgTotal; } ?>
    <?php foreach ($pgItems as $i): ?>
    <?php if ($i === '…'): ?>
    <li class="page-item disabled"><span class="page-link">…</span></li>
    <?php else: ?>
    <li class="page-item <?= $i === $page ? 'active' : '' ?>">
      <a class="page-link" href="?<?= http_build_query(array_merge($filters, ['page' => $i, 'section' => 'market'])) ?>">
        <?= fa_number($i) ?>
      </a>
    </li>
    <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($page < $pages): ?>
    <li class="page-item">
      <a class="page-link" href="?<?= http_build_query(array_merge($filters, ['page' => $page + 1, 'section' => 'market'])) ?>">
        <span class="material-icons icon-sm">chevron_left</span>
      </a>
    </li>
    <?php endif; ?>
  </ul>
</nav>
<?php endif; ?>

<?php endif; ?>
      </div><!-- /vit-hub-panel market -->

      <!-- ═══════════════ پنل ۲: خریداران (متقاضیان) ═══════════════ -->
      <div class="vit-hub-panel <?= $initialSection === 'wanted' ? 'active' : '' ?>" data-vit-panel="wanted">
  <div class="d-flex gap-2">
    <a href="<?= url('/vitrine/wanted/create') ?>" class="btn btn-info btn-sm text-white" data-vit-section="create" data-vit-mode="buy">
      <span class="material-icons icon-sm">add</span> ثبت درخواست خرید
    </a>
  </div>

<!-- فیلتر -->
<div class="card mt-3">
  <div class="card-body py-2">
    <form method="GET" action="<?= url('/vitrine') ?>" class="row g-2 align-items-end">
      <input type="hidden" name="section" value="wanted">
      <div class="col-6 col-md-3">
        <select name="category" class="form-select form-select-sm">
          <option value="">همه دسته‌ها</option>
          <?php foreach ($categories as $k => $v): ?>
          <option value="<?= e($k) ?>" <?= ($wantedFilters['category'] ?? '') === $k ? 'selected' : '' ?>>
            <?= e($v) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-6 col-md-3">
        <select name="platform" class="form-select form-select-sm">
          <?php foreach ($platforms as $k => $v): ?>
          <option value="<?= e($k) ?>" <?= ($wantedFilters['platform'] ?? '') === $k ? 'selected' : '' ?>>
            <?= e($v) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-9 col-md-4">
        <input type="text" name="search" class="form-control form-control-sm"
               placeholder="جستجو..." value="<?= e($wantedFilters['search'] ?? '') ?>">
      </div>
      <div class="col-3 col-md-2">
        <button class="btn btn-primary btn-sm w-100">جستجو</button>
      </div>
    </form>
  </div>
</div>

<div class="d-flex justify-content-between align-items-center mt-3 mb-2">
  <span class="text-muted small"><?= fa_number(number_format($wantedTotal ?? 0)) ?> درخواست خرید یافت شد</span>
</div>

<?php if (empty($wantedListings)): ?>
<div class="text-center py-5 mt-2">
  <span class="material-icons text-muted icon-xl">search</span>
  <p class="text-muted mt-2">هیچ درخواست خریدی یافت نشد.</p>
</div>
<?php else: ?>

<div class="row g-3 mt-1">
  <?php foreach ($wantedListings as $l): ?>
  <?php
    $catIcons = ['page'=>'person','channel'=>'campaign','group'=>'group',
                 'vps'=>'dns','vpn'=>'vpn_lock','website'=>'language','other'=>'search'];
    $icon  = $catIcons[$l->category]   ?? 'search';
    $cat   = $categories[$l->category] ?? $l->category;
    $plat  = $platforms[$l->platform]  ?? '';
  ?>
  <div class="col-12 col-md-6 col-lg-4">
    <div class="card h-100 border-info border-opacity-25">
      <div class="card-body">
        <!-- هدر -->
        <div class="d-flex justify-content-between align-items-start mb-2">
          <div class="d-flex gap-1 flex-wrap">
            <span class="badge bg-info bg-opacity-15 text-info">
              <span class="material-icons icon-xs"><?= $icon ?></span>
              <?= e($cat) ?>
            </span>
            <?php if ($plat): ?>
            <span class="badge bg-secondary bg-opacity-10 text-secondary"><?= e($plat) ?></span>
            <?php endif; ?>
          </div>
          <span class="badge bg-info text-white badge-xs">خریدار</span>
        </div>

        <!-- عنوان -->
        <h6 class="fw-bold mb-1"><?= e(mb_substr($l->title, 0, 60)) ?></h6>

        <!-- توضیحات -->
        <p class="small text-secondary mb-2 vitrine-desc-3">
          <?= e(mb_substr($l->description, 0, 140)) ?>
        </p>

        <!-- بودجه -->
        <div class="d-flex justify-content-between align-items-center">
          <div>
            <span class="small text-muted">بودجه: </span>
            <span class="fw-bold text-info"><?= fa_number(number_format((float)$l->price_usdt, 2)) ?> USDT</span>
          </div>
          <div class="text-muted small">
            <span class="material-icons icon-xs">person</span>
            <?= e($l->seller_name ?? '—') ?>
            <?php if (($l->seller_kyc ?? '') === 'verified'): ?>
            <span class="material-icons text-success icon-xs" title="KYC">verified</span>
            <?php endif; ?>
          </div>
        </div>

        <!-- دکمه -->
        <a href="<?= url('/vitrine/' . $l->id) ?>" class="btn btn-sm btn-outline-info w-100 mt-2">
          مشاهده و ارسال پیشنهاد
        </a>
      </div>
      <div class="card-footer bg-transparent py-1 px-3">
        <span class="small text-muted">
          <?= to_jalali($l->created_at ?? '', 'Y/m/d') ?>
        </span>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<?php if (($wantedPages ?? 1) > 1): ?>
<nav class="d-flex justify-content-center mt-4">
  <ul class="pagination pagination-sm mb-0">
    <?php if (($wantedPage ?? 1) > 1): ?>
    <li class="page-item">
      <a class="page-link" href="?<?= http_build_query(array_merge($wantedFilters, ['page' => $wantedPage - 1, 'section' => 'wanted'])) ?>">
        <span class="material-icons icon-sm">chevron_right</span>
      </a>
    </li>
    <?php endif; ?>
    <?php $pgTotal = (int)$wantedPages; $pgItems = [1]; $wStart = max(2, $wantedPage - 2); $wEnd = min($pgTotal - 1, $wantedPage + 2);
    if ($wStart > 2) { $pgItems[] = '…'; }
    for ($i = $wStart; $i <= $wEnd; $i++) { $pgItems[] = $i; }
    if ($pgTotal > 1 && $wEnd < $pgTotal - 1) { $pgItems[] = '…'; }
    if ($pgTotal > 1) { $pgItems[] = $pgTotal; } ?>
    <?php foreach ($pgItems as $i): ?>
    <?php if ($i === '…'): ?>
    <li class="page-item disabled"><span class="page-link">…</span></li>
    <?php else: ?>
    <li class="page-item <?= $i === $wantedPage ? 'active' : '' ?>">
      <a class="page-link" href="?<?= http_build_query(array_merge($wantedFilters, ['page' => $i, 'section' => 'wanted'])) ?>">
        <?= fa_number($i) ?>
      </a>
    </li>
    <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($wantedPage < $wantedPages): ?>
    <li class="page-item">
      <a class="page-link" href="?<?= http_build_query(array_merge($wantedFilters, ['page' => $wantedPage + 1, 'section' => 'wanted'])) ?>">
        <span class="material-icons icon-sm">chevron_left</span>
      </a>
    </li>
    <?php endif; ?>
  </ul>
</nav>
<?php endif; ?>

<?php endif; ?>
      </div><!-- /vit-hub-panel wanted -->

      <!-- ═══════════════ پنل ۳: آگهی‌های من ═══════════════ -->
      <div class="vit-hub-panel <?= $initialSection === 'listings' ? 'active' : '' ?>" data-vit-panel="listings">
  <div class="d-flex gap-2">
    <a href="<?= url('/vitrine/sell/create') ?>" class="btn btn-primary btn-sm" data-vit-section="create" data-vit-mode="sell">
      <span class="material-icons icon-sm">add</span> ثبت آگهی فروش
    </a>
    <a href="<?= url('/vitrine/wanted/create') ?>" class="btn btn-outline-primary btn-sm" data-vit-section="create" data-vit-mode="buy">
      <span class="material-icons icon-sm">search</span> ثبت درخواست خرید
    </a>
  </div>

<?php $catIconsMine = ['page'=>'person','channel'=>'campaign','group'=>'group','vps'=>'dns','vpn'=>'vpn_lock','website'=>'language','other'=>'sell']; ?>
<?php if (empty($myListings)): ?>
    <div class="text-center py-5 mt-4">
      <span class="material-icons text-muted icon-xl">storefront</span>
      <p class="text-muted mt-2">هنوز آگهی‌ای ثبت نکرده‌اید.</p>
      <div class="d-flex justify-content-center gap-2">
        <a href="<?= url('/vitrine/sell/create') ?>" class="btn btn-primary btn-sm" data-vit-section="create" data-vit-mode="sell">ثبت آگهی فروش</a>
        <a href="<?= url('/vitrine/wanted/create') ?>" class="btn btn-outline-primary btn-sm" data-vit-section="create" data-vit-mode="buy">درخواست خرید</a>
      </div>
    </div>
<?php else: ?>
    <div class="card"><div class="card-body p-0"><div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead class="table-light">
          <tr><th>#</th><th>نوع</th><th>دسته / پلتفرم</th><th>عنوان</th><th>قیمت</th><th>وضعیت</th><th>تاریخ ثبت</th><th>عملیات</th></tr>
        </thead>
        <tbody>
          <?php foreach ($myListings as $l): ?>
          <?php
            $sc = $statusColors[$l->status] ?? 'secondary';
            $ic = $catIconsMine[$l->category] ?? 'sell';
            $cl = $categories[$l->category] ?? $l->category;
            $sl = $statuses[$l->status] ?? $l->status;
            $isSell = $l->listing_type === 'sell';
          ?>
          <tr>
            <td class="text-muted small"><?= e($l->id) ?></td>
            <td><span class="badge bg-<?= $isSell ? 'success' : 'info' ?> bg-opacity-15 text-<?= $isSell ? 'success' : 'info' ?>"><?= $isSell ? 'فروش' : 'خرید' ?></span></td>
            <td>
              <div class="d-flex flex-column gap-1">
                <span class="badge bg-primary bg-opacity-10 text-primary badge-sm">
                  <span class="material-icons icon-xs"><?= $ic ?></span> <?= e($cl) ?>
                </span>
                <?php if (!empty($l->platform)): ?>
                <span class="badge bg-secondary bg-opacity-10 text-secondary badge-xs"><?= e($l->platform) ?></span>
                <?php endif; ?>
              </div>
            </td>
            <td>
              <a href="<?= url('/vitrine/' . $l->id) ?>" class="fw-medium text-decoration-none text-dark">
                <?= e(mb_substr($l->title, 0, 50)) ?><?= mb_strlen($l->title) > 50 ? '...' : '' ?>
              </a>
              <?php if ($l->status === 'in_escrow' && $l->buyer_name): ?>
              <div class="small text-muted">خریدار: <?= e($l->buyer_name) ?></div>
              <?php endif; ?>
            </td>
            <td class="fw-bold text-success">
              <?= fa_number(number_format((float)$l->price_usdt, 2)) ?> USDT
              <?php if ($l->offer_price_usdt && $l->offer_price_usdt != $l->price_usdt): ?>
              <div class="small text-warning">(توافقی: <?= fa_number(number_format((float)$l->offer_price_usdt, 2)) ?>)</div>
              <?php endif; ?>
            </td>
            <td>
              <span class="badge bg-<?= $sc ?>"><?= e($sl) ?></span>
              <?php if ($l->status === 'in_escrow' && $l->escrow_deadline): ?>
              <div class="small text-muted mt-1">
                <span class="material-icons icon-xs">schedule</span> <?= e(to_jalali($l->escrow_deadline ?? '', 'Y/m/d')) ?>
              </div>
              <?php endif; ?>
              <?php if ($l->status === 'rejected' && $l->rejection_reason): ?>
              <div class="small text-danger mt-1" title="<?= e($l->rejection_reason) ?>">
                <span class="material-icons icon-xs">error</span> <?= e(mb_substr($l->rejection_reason, 0, 30)) ?>...
              </div>
              <?php endif; ?>
            </td>
            <td class="small text-muted"><?= to_jalali($l->created_at ?? '', 'Y/m/d') ?></td>
            <td>
              <a href="<?= url('/vitrine/' . $l->id) ?>" class="btn btn-outline-primary btn-sm" title="مشاهده">
                <span class="material-icons icon-sm">visibility</span>
              </a>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div></div></div>
<?php endif; ?>
      </div><!-- /vit-hub-panel listings -->

      <!-- ═══════════════ پنل ۴: خریدهای من ═══════════════ -->
      <div class="vit-hub-panel <?= $initialSection === 'purchases' ? 'active' : '' ?>" data-vit-panel="purchases">
<?php if (empty($purchases)): ?>
<div class="text-center py-5 mt-4">
  <span class="material-icons text-muted icon-xl">shopping_cart</span>
  <p class="text-muted mt-2">هنوز خریدی انجام نداده‌اید.</p>
  <a href="<?= url('/vitrine') ?>" class="btn btn-primary btn-sm" data-vit-section="market">مشاهده آگهی‌های فروش</a>
</div>
<?php else: ?>

<div class="row g-3 mt-2">
  <?php foreach ($purchases as $l): ?>
  <?php
    $sc = $statusColors[$l->status] ?? 'secondary';
    $sl = $statuses[$l->status]     ?? $l->status;
    $cl = $categories[$l->category] ?? $l->category;
    $amount = $l->offer_price_usdt ?? $l->price_usdt;
  ?>
  <div class="col-12 col-md-6">
    <div class="card h-100">
      <div class="card-body">
        <div class="d-flex justify-content-between mb-2">
          <span class="badge bg-primary bg-opacity-10 text-primary"><?= e($cl) ?></span>
          <span class="badge bg-<?= $sc ?>"><?= e($sl) ?></span>
        </div>
        <h6 class="fw-bold mb-1">
          <a href="<?= url('/vitrine/' . $l->id) ?>" class="text-decoration-none text-dark">
            <?= e(mb_substr($l->title, 0, 60)) ?>
          </a>
        </h6>
        <div class="small text-muted mb-2">فروشنده: <?= e($l->seller_name ?? '—') ?></div>

        <div class="d-flex justify-content-between align-items-center">
          <span class="fw-bold text-success"><?= fa_number(number_format((float)$amount, 2)) ?> USDT</span>
          <span class="small text-muted"><?= to_jalali($l->updated_at ?? '', 'Y/m/d') ?></span>
        </div>

        <?php if ($l->status === 'in_escrow'): ?>
        <div class="alert alert-primary small mt-2 mb-1 py-1 px-2">
          <span class="material-icons icon-xs">lock</span>
          پول در escrow — منتظر تایید شما
        </div>
        <div class="d-flex gap-1 mt-2">
          <a href="<?= url('/vitrine/' . $l->id) ?>" class="btn btn-success btn-sm flex-fill">
            تایید دریافت
          </a>
          <a href="<?= url('/vitrine/' . $l->id) ?>" class="btn btn-outline-danger btn-sm">
            <span class="material-icons icon-sm">gavel</span>
          </a>
        </div>
        <?php elseif ($l->status === 'sold'): ?>
        <div class="alert alert-secondary small mt-2 mb-0 py-1 px-2">
          <span class="material-icons icon-xs">done_all</span>
          معامله تکمیل شده
          <?= $l->auto_confirmed ? '(تایید خودکار)' : '' ?>
        </div>
        <?php elseif ($l->status === 'disputed'): ?>
        <div class="alert alert-danger small mt-2 mb-0 py-1 px-2">
          <span class="material-icons icon-xs">gavel</span>
          اختلاف در حال بررسی
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<?php endif; ?>
      </div><!-- /vit-hub-panel purchases -->

      <!-- ═══════════════ پنل ۵: درخواست‌های من ═══════════════ -->
      <div class="vit-hub-panel <?= $initialSection === 'requests' ? 'active' : '' ?>" data-vit-panel="requests">
<?php if (empty($requests)): ?>
<div class="text-center py-5 mt-4">
  <span class="material-icons text-muted icon-xl">forward_to_inbox</span>
  <p class="text-muted mt-2">هنوز درخواستی ثبت نکرده‌اید.</p>
  <a href="<?= url('/vitrine') ?>" class="btn btn-primary btn-sm" data-vit-section="market">مشاهده آگهی‌های فروش</a>
</div>
<?php else: ?>

<div class="row g-3 mt-2">
  <?php foreach ($requests as $r): ?>
  <?php
    $status    = $r->status ?? 'pending';
    $sc        = $reqStatusColors[$status] ?? 'secondary';
    $sl        = $reqStatusLabels[$status] ?? $status;
    $offer     = $r->offer_price ?? null;
  ?>
  <div class="col-12 col-md-6">
    <div class="card h-100">
      <div class="card-body">
        <div class="d-flex justify-content-between mb-2">
          <span class="badge bg-primary bg-opacity-10 text-primary"><?= e($r->platform ?? $r->category ?? '—') ?></span>
          <span class="badge bg-<?= $sc ?>"><?= e($sl) ?></span>
        </div>
        <h6 class="fw-bold mb-1">
          <a href="<?= url('/vitrine/' . (int)$r->listing_id) ?>" class="text-decoration-none text-dark">
            <?= e(mb_substr($r->listing_title ?? ('آگهی #' . $r->listing_id), 0, 60)) ?>
          </a>
        </h6>

        <?php if (!empty($r->message)): ?>
        <div class="small text-muted mb-2"><?= e(mb_substr($r->message, 0, 120)) ?></div>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center">
          <?php if ($offer !== null): ?>
            <span class="fw-bold text-success"><?= fa_number(number_format((float)$offer, 2)) ?> USDT</span>
          <?php else: ?>
            <span class="small text-muted">قیمت پیشنهادی ندارد</span>
          <?php endif; ?>
          <span class="small text-muted"><?= to_jalali($r->created_at ?? '', 'Y/m/d') ?></span>
        </div>

        <?php if (!empty($r->responded_at)): ?>
        <div class="small text-muted mt-2">
          <span class="material-icons icon-xs">schedule</span>
          پاسخ: <?= to_jalali($r->responded_at ?? '', 'Y/m/d H:i') ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<?php endif; ?>
      </div><!-- /vit-hub-panel requests -->

      <!-- ═══════════════ پنل ۶: ثبت آگهی / درخواست خرید ═══════════════ -->
      <div class="vit-hub-panel <?= $initialSection === 'create' ? 'active' : '' ?>" data-vit-panel="create">

<?php if (empty($canTrade['ok'])): ?>
  <!-- 🛡️ هاب تک‌صفحه‌ای: قفل تجارت به‌صورت پیام inline (بدون ریدایرکت) -->
  <div class="alert alert-warning d-flex gap-2 align-items-start mt-3">
    <span class="material-icons icon-lg mt-1">lock</span>
    <div>
      <strong>امکان ثبت آگهی ندارید:</strong> <?= e($canTrade['message'] ?? '') ?>
      <div class="mt-2 d-flex gap-2 flex-wrap">
        <a href="<?= url('/kyc') ?>" class="btn btn-sm btn-primary">رفتن به احراز هویت</a>
        <a href="<?= url('/vitrine') ?>" class="btn btn-sm btn-outline-secondary" data-vit-section="market">بازگشت به بازار ویترین</a>
      </div>
    </div>
  </div>
<?php else: ?>

  <!-- سوییچر نوع ثبت (فروش/خرید) -->
  <div class="d-flex gap-2 mb-0 mt-2" id="vitModeSwitcher" role="tablist" aria-label="نوع ثبت در ویترین">
    <button type="button" id="vitModeSell" class="btn btn-sm <?= $isBuy ? 'btn-outline-success' : 'btn-success' ?>" data-vit-mode="sell" style="font-family:inherit;">
      <span class="material-icons icon-sm">sell</span> فروش
    </button>
    <button type="button" id="vitModeBuy" class="btn btn-sm <?= $isBuy ? 'btn-info text-white' : 'btn-outline-info' ?>" data-vit-mode="buy" style="font-family:inherit;">
      <span class="material-icons icon-sm">search</span> خرید
    </button>
  </div>

<!-- راهنما -->
<div class="alert alert-info mt-3 d-flex gap-2 align-items-start">
  <span class="material-icons icon-lg mt-1">info</span>
  <div class="small">
    <span data-vit-mode-text="sell" <?= $isBuy ? 'style="display:none;"' : '' ?>>
      <strong>آگهی فروش:</strong> توضیحات کاملی از چیزی که می‌فروشید بنویسید.
      پس از بررسی توسط تیم ویترین، آگهی شما منتشر می‌شود. <br>
      <strong>نکته:</strong> تصویر پذیرفته نمی‌شود — همه اطلاعات باید به‌صورت متنی باشند.
    </span>
    <span data-vit-mode-text="buy" <?= $isBuy ? '' : 'style="display:none;"' ?>>
      <strong>درخواست خرید:</strong> مشخص کنید دنبال چه چیزی هستید. فروشندگانی که آگهی مناسب دارند با شما تماس می‌گیرند.
    </span>
  </div>
</div>

<form action="<?= url('/vitrine/store') ?>" method="POST" class="mt-3" id="vitrineForm">
  <?= csrf_field() ?>
  <input type="hidden" name="listing_type" value="<?= e($listingType) ?>" id="vitListingType">

  <div class="row g-3">

    <!-- ستون اصلی -->
    <div class="col-lg-8">

      <!-- اطلاعات پایه -->
      <div class="card mb-3">
        <div class="card-header">
          <h6 class="card-title mb-0">
            <span class="material-icons icon-lg align-middle">info</span>
            اطلاعات پایه
          </h6>
        </div>
        <div class="card-body">
          <div class="row g-3">

            <!-- دسته‌بندی -->
            <div class="col-md-6">
              <label class="form-label fw-medium">
                دسته‌بندی <span class="text-danger">*</span>
              </label>
              <select name="category" class="form-select" required id="categorySelect">
                <option value="">انتخاب کنید...</option>
                <?php foreach ($categories as $k => $v): ?>
                <option value="<?= e($k) ?>"><?= e($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- پلتفرم -->
            <div class="col-md-6" id="platformWrap">
              <label class="form-label fw-medium">پلتفرم</label>
              <select name="platform" class="form-select" id="platformSelect">
                <?php foreach ($platforms as $k => $v): ?>
                  <?php if ($k === '') continue; ?>
                  <option value="<?= e($k) ?>"><?= e($v) ?></option>
                <?php endforeach; ?>
              </select>
              <div class="form-text">برای VPS، فیلترشکن یا سایت انتخاب پلتفرم اختیاری است</div>
            </div>

            <!-- عنوان -->
            <div class="col-12">
              <label class="form-label fw-medium">
                عنوان آگهی <span class="text-danger">*</span>
              </label>
              <input type="text" name="title" class="form-control" required
                     maxlength="300" minlength="5"
                     placeholder="<?= $isBuy ? 'مثال: خریدار کانال تلگرام با بیش از ۵۰۰۰ عضو' : 'مثال: فروش کانال تلگرام ۱۰ هزار عضو فارسی' ?>">
              <div class="form-text"><span id="titleCount">0</span>/300 کاراکتر</div>
            </div>

          </div>
        </div>
      </div>

      <!-- توضیحات -->
      <div class="card mb-3">
        <div class="card-header">
          <h6 class="card-title mb-0">
            <span class="material-icons icon-lg align-middle">article</span>
            توضیحات کامل <span class="text-danger">*</span>
          </h6>
        </div>
        <div class="card-body">
          <textarea name="description" class="form-control" rows="7" required
                    minlength="20" id="descTextarea"
                    placeholder="<?= $isBuy
                      ? "مثال:\n- دنبال کانال تلگرام با حداقل ۵۰۰۰ عضو واقعی فارسی هستم\n- موضوع: خبری، علمی، سرگرمی\n- بودجه: تا ۵۰ USDT\n- تاریخ ساخت: حداقل ۲ سال"
                      : "مثال:\n- کانال تلگرام با ۱۰,۰۰۰ عضو فارسی\n- موضوع: آموزشی - برنامه‌نویسی\n- میانگین بازدید هر پست: ۲۰۰۰\n- تاریخ تأسیس: فروردین ۱۴۰۰\n- دلیل فروش: عدم وقت کافی\n- امکانات: ادمین اصلی، پسورد ایمیل متصل"
                    ?>"></textarea>
          <div class="form-text mt-1">
            <span id="descCount">0</span> کاراکتر — حداقل ۲۰ کاراکتر
          </div>
        </div>
      </div>

      <!-- مشخصات فنی -->
      <div class="card mb-3">
        <div class="card-header">
          <h6 class="card-title mb-0">
            <span class="material-icons icon-lg align-middle">settings</span>
            مشخصات فنی <span class="text-muted fw-normal text-12">(اختیاری)</span>
          </h6>
        </div>
        <div class="card-body">
          <textarea name="specs" class="form-control" rows="4"
                    placeholder="<?= $isBuy
                      ? "مشخصات مورد نیاز:\n- حداقل ممبر: ...\n- حداقل بازدید: ...\n- موضوع پرفری: ..."
                      : "مشخصات فنی:\n- نام کاربری فعلی: ...\n- تعداد ادمین: ...\n- سابقه درآمد: ...\n- وضعیت کپی‌رایت: ..."
                    ?>"></textarea>
          <div class="form-text">اطلاعات تخصصی‌تر که در توضیحات جای نمی‌گیرند</div>
        </div>
      </div>

    </div>

    <!-- ستون جانبی -->
    <div class="col-lg-4">

      <!-- آمار -->
      <div class="card mb-3" id="statsCard">
        <div class="card-header">
          <h6 class="card-title mb-0">
            <span class="material-icons icon-lg align-middle">bar_chart</span>
            آمار و ارقام
          </h6>
        </div>
        <div class="card-body">
          <div class="mb-3" id="usernameWrap">
            <label class="form-label fw-medium">نام کاربری / آدرس</label>
            <input type="text" name="username" class="form-control form-control-sm"
                   placeholder="@username یا t.me/...">
          </div>
          <div class="mb-3" id="memberWrap">
            <label class="form-label fw-medium">تعداد عضو / فالوور</label>
            <input type="number" name="member_count" class="form-control form-control-sm"
                   min="0" placeholder="0">
          </div>
          <div class="mb-0" id="dateWrap">
            <label class="form-label fw-medium">تاریخ تأسیس / ساخت</label>
            <input type="date" name="creation_date" class="form-control form-control-sm"
                   max="<?= date('Y-m-d') ?>">
          </div>
        </div>
      </div>

      <!-- قیمت -->
      <div class="card mb-3">
        <div class="card-header">
          <h6 class="card-title mb-0">
            <span class="material-icons icon-lg align-middle">payments</span>
            قیمت (USDT)
          </h6>
        </div>
        <div class="card-body">
          <div class="mb-3">
            <label class="form-label fw-medium">
              <span data-vit-mode-text="sell" <?= $isBuy ? 'style="display:none;"' : '' ?>>قیمت فروش</span>
              <span data-vit-mode-text="buy" <?= $isBuy ? '' : 'style="display:none;"' ?>>حداکثر بودجه</span>
              <span class="text-danger">*</span>
            </label>
            <div class="input-group">
              <input type="number" name="price_usdt" class="form-control" required
                     min="1" step="0.01"
                     placeholder="0.00">
              <span class="input-group-text">USDT</span>
            </div>
          </div>
          <div class="mb-0" id="minPriceWrap" <?= $isBuy ? 'style="display:none;"' : '' ?>>
            <label class="form-label fw-medium">حداقل قیمت قابل قبول</label>
            <div class="input-group">
              <input type="number" name="min_price_usdt" class="form-control form-control-sm"
                     min="0" step="0.01" placeholder="اختیاری">
              <span class="input-group-text">USDT</span>
            </div>
            <div class="form-text">اگر خریدار قیمت پایین‌تری پیشنهاد داد، تا این حد قابل مذاکره است</div>
          </div>
        </div>
      </div>

      <!-- دکمه ارسال -->
      <div class="d-grid gap-2">
        <button type="submit" class="btn btn-primary" id="submitBtn">
          <span class="material-icons icon-lg align-middle">send</span>
          <span data-vit-mode-text="sell" <?= $isBuy ? 'style="display:none;"' : '' ?>>ثبت آگهی فروش</span>
          <span data-vit-mode-text="buy" <?= $isBuy ? '' : 'style="display:none;"' ?>>ثبت درخواست خرید</span>
        </button>
        <a href="<?= url('/vitrine') ?>" class="btn btn-outline-secondary btn-sm" data-vit-section="market">انصراف</a>
      </div>

      <!-- راهنمای مختصر -->
      <div class="card mt-3 border-0 bg-light">
        <div class="card-body py-2 px-3">
          <p class="small text-muted mb-1 fw-medium">قوانین ویترین:</p>
          <ul class="small text-muted mb-0 ps-3">
            <li>فقط محصولات متنی پذیرفته می‌شوند</li>
            <li>کمیسیون: <?= e(setting('vitrine_commission_percent', '5')) ?>٪ از مبلغ معامله</li>
            <li>پس از پرداخت، <?= e(setting('vitrine_escrow_days', '3')) ?> روز مهلت تست</li>
            <li>پشتیبانی در صورت اختلاف</li>
          </ul>
        </div>
      </div>

    </div>
  </div>
</form>

<?php endif; ?>
      </div><!-- /vit-hub-panel create -->

    </main>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', function() {
    // 🛡️ هاب تک‌صفحه‌ای ویترین: سوییچ پنل‌ها + همگام‌سازی URL (الگوی هاب تبلیغات)
    var panels = document.querySelectorAll('.vit-hub-panel[data-vit-panel]');
    var tabBtns = document.querySelectorAll('[data-vit-section]');

    function showVitSection(section) {
        panels.forEach(function(p) { p.classList.remove('active'); });
        var target = document.querySelector('.vit-hub-panel[data-vit-panel="' + section + '"]');
        if (target) target.classList.add('active');

        tabBtns.forEach(function(b) {
            if (b.classList.contains('vit-hub-tab')) {
                b.classList.toggle('active', b.getAttribute('data-vit-section') === section);
            }
        });
        try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (err) {}
    }

    // سوییچر حالت فروش/خرید در پنل ثبت
    var VIT_MODE_PLACEHOLDERS = {
        title: {
            sell: 'مثال: فروش کانال تلگرام ۱۰ هزار عضو فارسی',
            buy:  'مثال: خریدار کانال تلگرام با بیش از ۵۰۰۰ عضو'
        },
        desc: {
            sell: "مثال:\n- کانال تلگرام با ۱۰,۰۰۰ عضو فارسی\n- موضوع: آموزشی - برنامه‌نویسی\n- میانگین بازدید هر پست: ۲۰۰۰\n- تاریخ تأسیس: فروردین ۱۴۰۰\n- دلیل فروش: عدم وقت کافی\n- امکانات: ادمین اصلی، پسورد ایمیل متصل",
            buy:  "مثال:\n- دنبال کانال تلگرام با حداقل ۵۰۰۰ عضو واقعی فارسی هستم\n- موضوع: خبری، علمی، سرگرمی\n- بودجه: تا ۵۰ USDT\n- تاریخ ساخت: حداقل ۲ سال"
        },
        specs: {
            sell: "مشخصات فنی:\n- نام کاربری فعلی: ...\n- تعداد ادمین: ...\n- سابقه درآمد: ...\n- وضعیت کپی‌رایت: ...",
            buy:  "مشخصات مورد نیاز:\n- حداقل ممبر: ...\n- حداقل بازدید: ...\n- موضوع پرفری: ..."
        }
    };

    function setVitMode(mode) {
        var hidden = document.getElementById('vitListingType');
        if (hidden) hidden.value = mode;

        // متن‌های وابسته به حالت
        document.querySelectorAll('[data-vit-mode-text]').forEach(function(el) {
            el.style.display = el.getAttribute('data-vit-mode-text') === mode ? '' : 'none';
        });

        // placeholder های وابسته به حالت
        var titleInput = document.querySelector('#vitrineForm [name="title"]');
        var descInput  = document.getElementById('descTextarea');
        var specsInput = document.querySelector('#vitrineForm [name="specs"]');
        if (titleInput) titleInput.placeholder = VIT_MODE_PLACEHOLDERS.title[mode] || '';
        if (descInput)  descInput.placeholder  = VIT_MODE_PLACEHOLDERS.desc[mode] || '';
        if (specsInput) specsInput.placeholder = VIT_MODE_PLACEHOLDERS.specs[mode] || '';

        // فیلد حداقل قیمت فقط برای فروش
        var minWrap = document.getElementById('minPriceWrap');
        if (minWrap) minWrap.style.display = mode === 'sell' ? '' : 'none';

        // دکمه‌های سوییچر
        var sellBtn = document.getElementById('vitModeSell');
        var buyBtn  = document.getElementById('vitModeBuy');
        if (sellBtn) {
            sellBtn.classList.toggle('btn-success', mode === 'sell');
            sellBtn.classList.toggle('btn-outline-success', mode !== 'sell');
        }
        if (buyBtn) {
            buyBtn.classList.toggle('btn-info', mode === 'buy');
            buyBtn.classList.toggle('text-white', mode === 'buy');
            buyBtn.classList.toggle('btn-outline-info', mode !== 'buy');
        }
    }

    tabBtns.forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            var section = btn.getAttribute('data-vit-section');
            if (!section || !document.querySelector('.vit-hub-panel[data-vit-panel="' + section + '"]')) {
                return; // لینک‌های بیرونی (مثلاً پنل ناموجود) به رفتار عادی مرورگر
            }
            e.preventDefault();
            showVitSection(section);
            var mode = btn.getAttribute('data-vit-mode');
            if (section === 'create' && mode) setVitMode(mode);
            try { history.pushState(null, '', '?section=' + section); } catch (err) {}
        });
    });

    // حالت اولیه از URL (پشتیبانی از لینک‌های ?section=)
    var urlSection = new URLSearchParams(window.location.search).get('section') || '<?= e($initialSection) ?>';
    urlSection = String(urlSection).replace(/[^a-zA-Z0-9_-]/g, ''); /* FIX-R36-W3 (F-A4-04): ?section= خام داخل querySelector می‌توانست SyntaxError بدهد و JS هاب را بکشد */
    if (urlSection !== 'market') {
        showVitSection(urlSection);
    }
});
</script>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/userfinance.css') . '"><link rel="stylesheet" href="' . asset('assets/css/views/uservitrineindex.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/uservitrinecreate.js') . '"></script>';
include view_path('layouts.user');
?>
