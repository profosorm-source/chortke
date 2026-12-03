<?php
/**
 * صفحهٔ عمومی «وضعیت سیستم»
 * داده‌ها از StatusController (کش ۳۰ثانیه‌ای) می‌آیند — بدون اطلاعات حساس.
 * 🛡️ FIX-S31-47: کلیدها با قرارداد فعلی StatusController هم‌تراز و بازبینی شدند —
 * overall / components{key,label,icon,status,details} / generatedAt / uptimeDays
 * (= platform_age_days). هیچ عدد ظرفیتی (تأخیر/عمق صف/درصد دیسک) دریافت یا
 * نمایش داده نمی‌شود؛ details از کنترلر همیشه آرایهٔ خالی می‌آید.
 */
$title = 'وضعیت سیستم | چرتکه';
ob_start();

/** تبدیل وضعیت به برچسب/رنگ فارسی */
$statusMeta = function (string $status): array {
    return match ($status) {
        'ok'       => ['label' => 'عملیاتی',     'cls' => 'st-ok',       'icon' => 'check_circle'],
        'degraded' => ['label' => 'کند عملکرد',  'cls' => 'st-degraded', 'icon' => 'warning'],
        'error'    => ['label' => 'اختلال',      'cls' => 'st-error',    'icon' => 'error'],
        'disabled' => ['label' => 'غیرفعال',     'cls' => 'st-disabled', 'icon' => 'pause_circle'],
        default    => ['label' => 'نامشخص',      'cls' => 'st-unknown',  'icon' => 'help'],
    };
};

$overallMeta = match ($overall) {
    'ok'       => ['label' => 'همه سرویس‌ها سالم هستند',   'icon' => 'verified',       'cls' => 'ov-ok'],
    'degraded' => ['label' => 'عملکرد کندتر از حالت عادی', 'icon' => 'report_problem', 'cls' => 'ov-degraded'],
    'error'    => ['label' => 'اختلال در سرویس‌ها',        'icon' => 'dangerous',      'cls' => 'ov-error'],
    default    => ['label' => 'وضعیت در حال بررسی',        'icon' => 'hourglass_top',  'cls' => 'ov-degraded'],
};

$okCount  = count(array_filter($components, fn ($c) => $c['status'] === 'ok'));
$totalCount = count($components);
$percentOk = $totalCount > 0 ? round(($okCount / $totalCount) * 100) : 0;

$extra_css = '<link rel="stylesheet" href="' . asset('assets/css/views/status.css') . '">';
?>
<?php /* 28-d: اسکریپت به‌روزرسانی زندهٔ صفحه در متغیر $extra_js (نه $scripts) نزدیک انتهای
   همین فایل ساخته می‌شود و layouts/guest آن را انتهای body چاپ می‌کند
   ($scripts = $scripts ?? $extra_js ?? '') */ ?>

<div class="status-page" id="statusPage" data-api-url="<?= e(url('/status/api')) ?>">

    <!-- ═══ هدر وضعیت کلی ═══ -->
    <section class="status-hero" id="statusHero">
        <div class="status-hero__inner">
            <div class="status-hero__pulse <?= e($overallMeta['cls']) ?>" aria-hidden="true">
                <span class="material-icons"><?= e($overallMeta['icon']) ?></span>
                <span class="status-hero__ripple"></span>
            </div>
            <h1 class="status-hero__title"><?= e($overallMeta['label']) ?></h1>
            <p class="status-hero__sub">
                پایش زندهٔ زیرساخت پلتفرم چرتکه — آخرین بررسی:
                <time datetime="<?= e($generatedAt) ?>"><?= e(to_jalali($generatedAt, 'H:i:s — Y/m/d')) ?></time>
            </p>

            <div class="status-hero__meter" role="img"
                 aria-label="<?= e(fa_number((string)$percentOk)) ?> درصد سرویس‌ها عملیاتی">
                <div class="status-hero__meter-fill" style="width: <?= e($percentOk) ?>%;"></div>
            </div>
            <div class="status-hero__meter-caption" id="statusMeterCaption">
                <?= e(fa_number((string)$okCount)) ?> از <?= e(fa_number((string)$totalCount)) ?> سرویس کاملاً عملیاتی
            </div>

            <div class="status-live" id="statusLive" role="status" aria-live="polite">
                <span class="status-live__dot" aria-hidden="true"></span>
                <!-- 🛡️ FIX-S31-47: ۶۰→۳۰ — هم‌قفلی با کش ۳۰ثانیه‌ای اسنپ‌شات سمت سرور
                     و با متن بخش «توضیحات» (که ۳۰ ثانیه می‌گوید) یکدست شد. -->
                به‌روزرسانی زنده فعال است — هر <span class="status-live__interval"><?= e(fa_number('30')) ?></span> ثانیه
            </div>
        </div>
    </section>

    <!-- ═══ کارت‌های اجزای سیستم ═══ -->
    <section class="status-grid" aria-label="وضعیت اجزای سیستم" id="statusGrid">
        <?php foreach ($components as $component): ?>
            <?php $meta = $statusMeta($component['status']); ?>
            <article class="status-card <?= e($meta['cls']) ?>" data-component="<?= e($component['key']) ?>">
                <header class="status-card__head">
                    <span class="status-card__icon" aria-hidden="true">
                        <span class="material-icons"><?= e($component['icon']) ?></span>
                    </span>
                    <span class="status-card__dot <?= e($meta['cls']) ?>" aria-hidden="true"></span>
                    <span class="status-card__state">
                        <span class="material-icons status-card__state-icon"><?= e($meta['icon']) ?></span>
                        <?= e($meta['label']) ?>
                    </span>
                </header>

                <h2 class="status-card__title"><?= e($component['label']) ?></h2>

                <?php if (!empty($component['details'])): ?>
                    <dl class="status-card__details">
                        <?php foreach ($component['details'] as $detail): ?>
                            <div class="status-card__detail">
                                <dt><?= e($detail['label']) ?></dt>
                                <dd><?= e($detail['value']) ?></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                <?php else: ?>
                    <p class="status-card__empty">بدون جزئیات بیشتر</p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>

    <!-- ═══ توضیحات ═══ -->
    <section class="status-notes">
        <div class="status-notes__card">
            <h3>
                <span class="material-icons">info</span>
                این صفحه چیست؟
            </h3>
            <p>
                وضعیت لحظه‌ای زیرساخت پلتفرم (دیتابیس، کش، صف پردازش، ذخیره‌سازی، درگاه‌های پرداخت و سرویس ایمیل)
                را به‌صورت عمومی نمایش می‌دهد. داده‌ها هر <?= e(fa_number('30')) ?> ثانیه به‌روزرسانی می‌شوند و
                اطلاعات حساسی در آن منتشر نمی‌شود.
            </p>
            <div class="status-notes__legend">
                <span class="status-legend-chip"><i class="dot st-ok"></i> عملیاتی</span>
                <span class="status-legend-chip"><i class="dot st-degraded"></i> کند عملکرد</span>
                <span class="status-legend-chip"><i class="dot st-error"></i> اختلال</span>
                <span class="status-legend-chip"><i class="dot st-disabled"></i> غیرفعال</span>
            </div>
            <div class="status-notes__actions">
                <a href="<?= url('/') ?>" class="status-btn">
                    <span class="material-icons">home</span>
                    بازگشت به خانه
                </a>
                <a href="<?= url('/contact') ?>" class="status-btn status-btn--ghost">
                    <span class="material-icons">support_agent</span>
                    گزارش مشکل
                </a>
            </div>
            <p class="status-notes__uptime">
                <span class="material-icons">history</span>
                عمر پلتفرم: <?= e(fa_number((string)$uptimeDays)) ?> روز
            </p>
        </div>
    </section>

</div>

<?php
// اسکریپت به‌روزرسانی زندهٔ صفحه (polling روی /status/api — همان کش ۳۰ثانیه‌ای سمت سرور)
// لایوت گست متغیر $extra_js را انتهای body چاپ می‌کند.
$extra_js = '<script nonce="' . e(csp_nonce()) . '">'
    . '(function(){'
    . 'var root=document.getElementById("statusPage");if(!root)return;'
    . 'var API=root.getAttribute("data-api-url");'
    . 'var INTERVAL=30000;/* FIX-S31-47: هم‌قدم با کش ۳۰ثانیه‌ای سرور */'
    . 'var STATUS_META={ok:{label:"عملیاتی",cls:"st-ok",icon:"check_circle"},degraded:{label:"کند عملکرد",cls:"st-degraded",icon:"warning"},error:{label:"اختلال",cls:"st-error",icon:"error"},disabled:{label:"غیرفعال",cls:"st-disabled",icon:"pause_circle"},unknown:{label:"نامشخص",cls:"st-unknown",icon:"help"}};'
    . 'var OVERALL_META={ok:{label:"همه سرویس‌ها سالم هستند",icon:"verified",cls:"ov-ok"},degraded:{label:"عملکرد کندتر از حالت عادی",icon:"report_problem",cls:"ov-degraded"},error:{label:"اختلال در سرویس‌ها",icon:"dangerous",cls:"ov-error"},unknown:{label:"وضعیت در حال بررسی",icon:"hourglass_top",cls:"ov-unknown",style:"color:var(--st-disabled);background:rgba(107,114,128,0.12);box-shadow:0 0 0 1px rgba(107,114,128,0.25)"}};'
    . '/* 🛡️ FIX-R31R2 (N3): unknown→«وضعیت در حال بررسی» با خاکستریِ پالت (--st-disabled) — هم‌تراز رندر سمت سرور؛ قبلاً پس از اولین poll به degraded می‌افتاد */'
    . 'function esc(s){var d=document.createElement("div");d.textContent=s==null?"":String(s);return d.innerHTML.replace(/"/g,"&quot;").replace(/\'/g,"&#39;");}' /* FIX-R36-W3 (F-A8-06): esc اکنون کوتیشن‌ها را هم escape می‌کند — استفاده در attribute دابل-کوتیشن innerHTML (renderCard) */
    . 'function faNum(s){return String(s==null?"":s).replace(/[0-9]/g,function(d){return "۰۱۲۳۴۵۶۷۸۹"[d];});}'
    . 'function jalaliTime(iso){var m=/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}$/.exec(String(iso||""));if(!m)return esc(iso);var p=iso.split(/[- :]/);return faNum(p[3]+":"+p[4]+":"+p[5])+" — "+faNum(p[0]+"/"+p[1]+"/"+p[2]);}'
    . 'function renderCard(c){var meta=STATUS_META[c.status]||STATUS_META.unknown;var h="<article class=\"status-card "+meta.cls+"\" data-component=\""+esc(c.key)+"\">";'
    . 'h+="<header class=\"status-card__head\">";h+="<span class=\"status-card__icon\" aria-hidden=\"true\"><span class=\"material-icons\">"+esc(c.icon)+"</span></span>";'
    . 'h+="<span class=\"status-card__dot "+meta.cls+"\" aria-hidden=\"true\"></span>";h+="<span class=\"status-card__state\"><span class=\"material-icons status-card__state-icon\">"+meta.icon+"</span>"+esc(meta.label)+"</span></header>";'
    . 'h+="<h2 class=\"status-card__title\">"+esc(c.label)+"</h2>";'
    . 'var d=c.details||[];if(d.length){h+="<dl class=\"status-card__details\">";for(var i=0;i<d.length;i++){h+="<div class=\"status-card__detail\"><dt>"+esc(d[i].label)+"</dt><dd>"+esc(d[i].value)+"</dd></div>";}h+="</dl>";}else{h+="<p class=\"status-card__empty\">بدون جزئیات بیشتر</p>";}'
    . 'return h+"</article>";}'
    . 'function render(data){if(!data||!data.success||!data.components)return;'
    . 'var om=OVERALL_META[data.overall]||OVERALL_META.unknown;'
    . 'var hero=document.getElementById("statusHero");if(hero){'
    . 'var pulse=hero.querySelector(".status-hero__pulse");if(pulse){pulse.className="status-hero__pulse "+om.cls;pulse.style.cssText=om.style||"";var ic=pulse.querySelector(".material-icons");if(ic)ic.textContent=om.icon;}'
    . 'var t=hero.querySelector(".status-hero__title");if(t)t.textContent=om.label;'
    . 'var sub=hero.querySelector(".status-hero__sub time");if(sub)sub.textContent=jalaliTime(data.generated_at);'
    . 'var fill=hero.querySelector(".status-hero__meter-fill");if(fill)fill.style.width=data.total_count?Math.round(data.ok_count*100/data.total_count)+"%":"0%";'
    . 'var cap=document.getElementById("statusMeterCaption");if(cap)cap.textContent=faNum(data.ok_count)+" از "+faNum(data.total_count)+" سرویس کاملاً عملیاتی";'
    . 'var meter=hero.querySelector(".status-hero__meter");if(meter)meter.setAttribute("aria-label",faNum(data.total_count?Math.round(data.ok_count*100/data.total_count):0)+" درصد سرویس‌ها عملیاتی");}'
    . 'var grid=document.getElementById("statusGrid");if(grid){var h="";for(var i=0;i<data.components.length;i++)h+=renderCard(data.components[i]);grid.innerHTML=h;}'
    . 'document.title="وضعیت سیستم | چرتکه";}'
    . 'function poll(){if(!navigator.onLine)return;fetch(API,{headers:{"Accept":"application/json"},credentials:"same-origin"}).then(function(r){if(!r.ok)throw new Error(r.status);return r.json();}).then(render).catch(function(){});}'
    . 'setInterval(poll,INTERVAL);'
    . '})();'
    . '</script>';
?>
<?php $content = ob_get_clean(); ?>
<?php include view_path('layouts.guest'); ?>
