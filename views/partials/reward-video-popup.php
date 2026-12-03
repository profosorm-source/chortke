<?php
/**
 * Partial: reward-video boost popup — نسخهٔ یکپارچه (Task 24-d / U1، موج Round-24-Wave-3)
 *
 * 🛡️ FIX-POP (تصمیم ۱-A مالک — معماری «برگه/تمبر»): این partial دیگر هیچ پاداشی
 * کلاینت‌ساید صادر نمی‌کند؛ جریان:
 *   ① accept کاربر → POST /rewards/boost-popup/start → جلسهٔ pending (برگه)
 *   ② شمارش/شبیه‌سازِ برچسب‌دار (تا ارائهٔ SDK وب شبکه‌ها) با مدتِ سرور
 *   ③ پایان شمارش → polling state؛ ثبت پاداش فقط توسط postback امضاشدهٔ S2S
 *      شبکه (webhooks/video-reward/{network} با session_id=توکن جلسه) انجام می‌شود.
 * مسیر قدیمی POST accept حذف شد (endpoint در routes حذف شده — هیچ مسیر کلاینتِ
 * پاداش‌دهی وجود ندارد).
 *
 * قرارداد متغیرها — همه باید قبل از include توسط میزبان ست شوند:
 *   $rvPrefix       (string) توکن popup: 'ticket'|'vitrine'|'social'|'with'
 *                   → idها: {prefix}_boost_popup_v1_wrap / _box ، کلید sessionStorage،
 *                     data-actionها: accept_{prefix}_boost_popup_v1 / dismiss_{prefix}_boost_popup_v1
 *   $rvArea         (string) area برای endpointهای /rewards/boost-popup/{state,accept,dismiss}
 *   $rvModalToken   (string) توکن مودال پخش ویدیو ('ticket'|'task'|'withdraw'|…)
 *                   → idها: {token}RewardModalWrap/Box/Icon/IconTxt/Title/Body/Countdown/CloseBtn
 *   $rvStartFn      (string) نام تابع JS شروع ویدیو (start…RewardedVideo)
 *   $rvHideFn       (string) نام تابع JS بستن محلی popup (hide…BoostPopupLocal)
 *   $rvAccent       (string) رنگ اکسنت مودال پخش (hex)
 *   $rvAccentRgb    (string) نسخهٔ rgb همان رنگ برای rgba()
 *   $rvHeading      (string) متن h3 صفحهٔ welcome (plain text — با e() چاپ می‌شود)
 *   $rvBadge        (string) بج بالای متن؛ '' یعنی بدون بج
 *   $rvCopyChunk    (string) RAW HTML بدنهٔ welcome popup (بین آیکون و دکمه‌ها؛
 *                   هر php آن باید در میزبان قبل از include محاسبه/رندر شود)
 *   $rvPlayingTitle (string) عنوان مودال حین پخش
 *   $rvDoneBody     (string) متن innerHTML پس از پایان ویدیو (literal رشتهٔ JS)
 *   $rvCloseLabel   (string) لیبل دکمهٔ بستن مودال پخش
 *   $rvCloseJs      (string) دستور JS بعد از بستن مودال (alert یا redirect)
 *   $rvOpenDelayMs  (int)    تأخیر setTimeout باز شدن welcome popup پس از can_show سرور
 *                   (پیش‌فرض ۱۲۰۰ — کپی‌های ۴گانهٔ اول؛ کپی‌های dep/dispute اصلی ۱۰۰۰ داشتند — Task 25-b)
 */
$__rvPrefix      = (string)($rvPrefix ?? '');
$__rvArea        = (string)($rvArea ?? '');
$__rvModalToken  = (string)($rvModalToken ?? '');
$__rvStartFn     = (string)($rvStartFn ?? '');
$__rvHideFn      = (string)($rvHideFn ?? '');
$__rvAccent      = (string)($rvAccent ?? '#3b82f6');
$__rvAccentRgb   = (string)($rvAccentRgb ?? '37,99,235');
$__rvHeading     = (string)($rvHeading ?? '');
$__rvBadge       = (string)($rvBadge ?? '');
$__rvCopyChunk   = (string)($rvCopyChunk ?? '');
$__rvPlayingTitle= (string)($rvPlayingTitle ?? 'در حال پخش ویدیوی تبلیغاتی...');
$__rvDoneBody    = (string)($rvDoneBody ?? '');
$__rvCloseLabel  = (string)($rvCloseLabel ?? '');
$__rvCloseJs     = (string)($rvCloseJs ?? '');
$__rvOpenDelayMs = (int)($rvOpenDelayMs ?? 1200);
$__rvCloseFn     = 'close' . ucfirst($__rvModalToken) . 'RewardModal';
unset($rvPrefix, $rvArea, $rvModalToken, $rvStartFn, $rvHideFn, $rvAccent, $rvAccentRgb,
      $rvHeading, $rvBadge, $rvCopyChunk, $rvPlayingTitle, $rvDoneBody, $rvCloseLabel, $rvCloseJs,
      $rvOpenDelayMs);
?>
<!-- 🛡️ OPT-IN WELCOME POPUP MODAL -->
<div class="reward-modal-wrap" id="<?= e($__rvPrefix) ?>_boost_popup_v1_wrap" style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15,23,42,0.85); backdrop-filter: blur(8px); z-index: 9998; display: flex; align-items: center; justify-content: center; opacity: 0; pointer-events: none; transition: all 0.3s ease;">
    <div class="reward-modal-box" style="width: 100%; max-width: 520px; background: #1e293b; border-radius: 24px; padding: 38px 32px; text-align: center; color: #fff; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.6); border: 1px solid rgba(59,130,246,0.3); transform: scale(0.9); transition: all 0.3s ease;" id="<?= e($__rvPrefix) ?>_boost_popup_v1_box">
        <div style="width: 72px; height: 72px; background: rgba(59,130,246,0.2); border: 2px solid #3b82f6; border-radius: 20px; display: flex; align-items: center; justify-content: center; color: #3b82f6; margin: 0 auto 20px;">
            <span class="material-icons" style="font-size: 2.8rem;">speed</span>
        </div>
        <h3 style="font-size: 1.35rem; font-weight: 700; margin-bottom: 12px; color: #fff;"><?= e($__rvHeading) ?></h3>
        <?php if ($__rvBadge !== ''): ?>
        <span style="display: inline-block; background: rgba(59,130,246,0.15); color: #60a5fa; font-size: 0.85rem; font-weight: 600; padding: 4px 12px; border-radius: 20px; margin-bottom: 18px;"><?= e($__rvBadge) ?></span>
        <?php endif; ?>
        <?= $__rvCopyChunk ?>
        <?php if (filter_var(setting('popup_test_mode', true), FILTER_VALIDATE_BOOLEAN)): ?>
        <!-- FIX-R2-HONEST (بازبین R2، قانون ۶): افشای صادقانهٔ حالت آزمایشی — شبیه‌سازِ
             برچسب‌دار تأییدیهٔ S2S واقعی ندارد؛ کاربر باید بداند ثبت نهایی پس از
             پیکربندی کلید/تگ واقعی شبکه انجام می‌شود. -->
        <div style="background: rgba(245,158,11,0.12); border: 1px solid rgba(245,158,11,0.4); color: #fbbf24; font-size: 0.8rem; line-height: 1.7; border-radius: 12px; padding: 8px 12px; margin-bottom: 18px;">
            حالت آزمایشی: جریان با «شبیه‌سازِ برچسب‌دار» تمرین می‌شود؛ تأییدیهٔ نهایی S2S پس از پیکربندی کلیدها و تگ واقعی شبکه فعال خواهد شد.
        </div>
        <?php endif; ?>
        <div style="display: flex; gap: 14px; flex-direction: column;">
            <button type="button" data-action="accept_<?= e($__rvPrefix) ?>_boost_popup_v1" style="background: #2563eb; color: #fff; border: none; padding: 14px 24px; border-radius: 14px; font-weight: 700; font-size: 1.05rem; cursor: pointer; box-shadow: 0 10px 20px -5px rgba(37,99,235,0.4); transition: all 0.2s ease; display: flex; align-items: center; justify-content: center; gap: 10px; width: 100%;">
                <span class="material-icons">play_circle_outline</span> تماشای ویدیوی کوتاه تبلیغاتی
            </button>
            <button type="button" data-action="dismiss_<?= e($__rvPrefix) ?>_boost_popup_v1" style="background: transparent; color: #94a3b8; border: 1px solid rgba(255,255,255,0.15); padding: 12px 24px; border-radius: 14px; font-weight: 600; font-size: 0.95rem; cursor: pointer; transition: all 0.2s ease; width: 100%;">
                خیر، متشکرم (انصراف)
            </button>
        </div>
    </div>
</div>

<div class="reward-modal-wrap" id="<?= e($__rvModalToken) ?>RewardModalWrap" style="position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15,23,42,0.9); backdrop-filter: blur(10px); z-index: 9999; display: flex; align-items: center; justify-content: center; opacity: 0; pointer-events: none; transition: all 0.3s ease;">
    <div class="reward-modal-box" style="width: 100%; max-width: 580px; background: #1e293b; border-radius: 24px; padding: 45px; text-align: center; color: #fff; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.5); border: 1px solid rgba(255,255,255,0.1); transform: scale(0.9); transition: all 0.3s ease;" id="<?= e($__rvModalToken) ?>RewardModalBox">
        <div style="width: 80px; height: 80px; background: rgba(<?= e($__rvAccentRgb) ?>,0.2); border: 2px solid <?= e($__rvAccent) ?>; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: <?= e($__rvAccent) ?>; margin: 0 auto 25px;" id="<?= e($__rvModalToken) ?>RewardModalIcon"><span class="material-icons" style="font-size: 3.2rem;" id="<?= e($__rvModalToken) ?>RewardModalIconTxt">hourglass_empty</span></div>
        <h3 style="font-size: 1.6rem; font-weight: 700; margin-bottom: 15px;" id="<?= e($__rvModalToken) ?>RewardModalTitle"><?= e($__rvPlayingTitle) ?></h3>
        <!-- FIX-POP (تصمیم ۱-A — آماده‌سازی فعال‌سازی): کانتینر تگ وب شبکه — در mode=tag
             مارک‌آپ ادمین (تنظیم {network}_web_ad_tag) با جایگزینی __RV_SUB_ID__ → توکن جلسه
             همین‌جا تزریق می‌شود؛ در mode=simulator مخفی می‌ماند. -->
        <div id="<?= e($__rvModalToken) ?>RewardTagBox" style="display:none; margin: 0 auto 18px; min-height: 90px; max-width: 480px; background: #0f172a; border: 1px dashed rgba(255,255,255,0.2); border-radius: 16px; padding: 10px; overflow: hidden; text-align: initial;"></div>
        <p style="font-size: 1.1rem; color: #94a3b8; line-height: 1.8; margin-bottom: 35px;" id="<?= e($__rvModalToken) ?>RewardModalBody"><span id="<?= e($__rvModalToken) ?>RewardNote">لطفاً تا پایان شمارش معکوس صفحه را ترک نکنید.</span> <br><strong style="font-size:1.4rem; color:<?= e($__rvAccent) ?>;" id="<?= e($__rvModalToken) ?>RewardCountdown">15</strong> ثانیه باقی‌مانده</p>
        <button type="button" class="btn btn-primary btn-lg w-100 fw-bold" style="border-radius:16px; display:none;" id="<?= e($__rvModalToken) ?>RewardCloseBtn" data-action="<?= e($__rvCloseFn) ?>"><?= e($__rvCloseLabel) ?></button>
    </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
// ═══ FIX-POP — معماری «برگه/تمبر» (تصمیم ۱-A مالک) ═══
// کلاینت هیچ‌گاه خودش پاداش صادر نمی‌کند:
//   start (POST) → جلسهٔ pending (برگه) → شمارش/شبیه‌ساز یا تگ شبکه با مدتِ سرور
//   → پایان → polling state؛ ثبت پاداش فقط توسط postback امضاشدهٔ S2S شبکه انجام می‌شود.
// 🛡️ FIX-POP-B3: اسنپ‌شات پوستهٔ اصلی بدنه در زمانِ لود اسکریپت (پیش از هر paint) —
// paintهای پایانی body.innerHTML را بازنویسی و Note/Countdown را نابود می‌کنند؛
// تلاش مجدد بدون بازسازی پوسته روی countTxt=null می‌پرید (حلقهٔ خطای ابدی).
const __rvBodyOrigHtml_<?= $__rvModalToken ?> = (function(){
    var b = document.getElementById('<?= $__rvModalToken ?>RewardModalBody');
    return b ? b.innerHTML : '';
})();
// 🛡️ FIX-S20-CLOSE-F2 (پایان‌کار بازبینی S20 — یافتهٔ ۵): نقاشی بدنهٔ خطا بدون innerHTML —
// msg می‌تواند از پاسخ سرور (data.message) بیاید و هرگز نباید به‌عنوان HTML
// تفسیر شود (XSS). متن فقط از طریق textContent می‌نشیند؛ دکمهٔ تلاش مجدد هم
// با createElement ساخته می‌شود.
function __rvPaintErrorBody_<?= $__rvModalToken ?>(body, msg, withRetry) {
    if (!body) return;
    body.replaceChildren();
    var p = document.createElement('p');
    p.style.cssText = 'font-size:1rem;color:#f87171;margin:0 0 12px;';
    p.textContent = msg || 'خطای نامشخص.';
    body.appendChild(p);
    if (withRetry) {
        var b = document.createElement('button');
        b.type = 'button';
        b.id = '<?= $__rvModalToken ?>rvRetryBtn';
        b.className = 'btn btn-sm btn-outline-primary';
        b.textContent = 'تلاش مجدد';
        body.appendChild(b);
    }
}
function <?= $__rvStartFn ?>(network, duration, mode, sessionToken, tagHtml) {
    const modal = document.getElementById('<?= $__rvModalToken ?>RewardModalWrap');
    const box = document.getElementById('<?= $__rvModalToken ?>RewardModalBox');
    const title = document.getElementById('<?= $__rvModalToken ?>RewardModalTitle');
    const body = document.getElementById('<?= $__rvModalToken ?>RewardModalBody');
    const closeBtn = document.getElementById('<?= $__rvModalToken ?>RewardCloseBtn');
    const bodyOrigHtml = __rvBodyOrigHtml_<?= $__rvModalToken ?>; // FIX-POP-B3: اسنپ‌شات زمان-لود
    // FIX-R2-CLOSE (بازبین R2): action اصلی دکمهٔ بستن — پس از خطا، بستن «خنثی» می‌شود
    // (بدون alert موفقیت میزبان) و در paintهای بعدی بازیابی می‌شود.
    const closeActionOrig = closeBtn ? (closeBtn.getAttribute('data-action') || '<?= $__rvCloseFn ?>') : null;
    if (body && document.getElementById('<?= $__rvModalToken ?>RewardCountdown') === null) {
        body.innerHTML = bodyOrigHtml; // FIX-POP-B3: بازسازی پوستهٔ نابودشده (تلاش مجدد)
    }
    const note = document.getElementById('<?= $__rvModalToken ?>RewardNote');
    const icon = document.getElementById('<?= $__rvModalToken ?>RewardModalIconTxt');
    const iconBox = document.getElementById('<?= $__rvModalToken ?>RewardModalIcon');
    const countTxt = document.getElementById('<?= $__rvModalToken ?>RewardCountdown');

    modal.style.opacity = '1';
    modal.style.pointerEvents = 'auto';
    box.style.transform = 'scale(1)';
    const safeNetwork = String(network || '').replace(/[^a-z0-9_\-]/gi, '');
    const isSim = mode === 'simulator';
    title.innerText = isSim
        ? ('شبیه‌ساز پخش ویدیوی شبکهٔ ' + safeNetwork + ' (حالت آزمایشی)')
        : ('در حال پخش ویدیوی تبلیغاتی ' + safeNetwork + '...');
    if (note) {
        note.innerText = isSim
            ? 'SDK وب این شبکه هنوز پیکربندی نشده؛ این شبیه‌سازِ برچسب‌دار همان جریان واقعی (صدور برگه + تأیید S2S شبکه) را طی می‌کند. لطفاً تا پایان شمارش صفحه را ترک نکنید.'
            : 'لطفاً تا پایان پخش صفحه را ترک نکنید.';
    }
    iconBox.style.borderColor = '<?= $__rvAccent ?>';
    iconBox.style.background = 'rgba(<?= $__rvAccentRgb ?>,0.2)';
    iconBox.style.color = '<?= $__rvAccent ?>';
    icon.innerText = 'hourglass_empty';
    closeBtn.style.display = 'none';

    let timer = Math.max(1, parseInt(duration, 10) || 1);
    if (countTxt) { countTxt.innerText = timer; }

    // 🛡️ FIX-POP (تصمیم ۱-A — آماده‌سازی فعال‌سازی): در حالت tag، تگ وب ادمین با
    // جایگزینی __RV_SUB_ID__ → توکن جلسه تزریق می‌شود تا شبکه در postback S2S همان
    // sub_id را برگرداند (حلقهٔ برگه/تمبر). اسکریپت‌های داخل innerHTML هرگز اجرا
    // نمی‌شوند — گره‌های <script> دستی بازسازی و nonce همین صفحه به inline ها
    // داده می‌شود (CSP). مقصد SDK خارجی وابسته به whitelist CSP deploy است.
    const tagBox = document.getElementById('<?= $__rvModalToken ?>RewardTagBox');
    if (isSim) {
        if (tagBox) { tagBox.style.display = 'none'; tagBox.innerHTML = ''; }
    } else if (tagBox && tagHtml && String(tagHtml).trim() !== '') {
        try {
            const subId = String(sessionToken || '').replace(/[^a-zA-Z0-9_\-]/g, ''); // توکن hex ۴۰ کاراکتری — پاک‌سازی دفاعی
            const holder = document.createElement('div');
            holder.innerHTML = String(tagHtml).split('__RV_SUB_ID__').join(subId);
            holder.querySelectorAll('script').forEach((old) => {
                const s = document.createElement('script');
                for (const a of old.attributes) { try { s.setAttribute(a.name, a.value); } catch (e) {} }
                if (!s.hasAttribute('src')) {
                    const own = document.querySelector('script[nonce]');
                    const n = own ? (own.nonce || own.getAttribute('nonce') || '') : '';
                    if (n !== '') { s.setAttribute('nonce', n); }
                }
                s.textContent = old.textContent;
                old.parentNode.replaceChild(s, old);
            });
            tagBox.innerHTML = '';
            tagBox.appendChild(holder);
            tagBox.style.display = 'block';
        } catch (e) {
            // تگ ناسازگار → شبیه‌سازی محتوای خالی نه crash؛ جریان S2S مستقل از تگ ادامه دارد
        }
    } else if (tagBox) {
        tagBox.style.display = 'none';
    }

    // 🛡️ FIX-S36-B15-S14 + FIX-POP: موفقیت فقط پس از تأیید واقعی سرور (state=accepted
    // که فقط توسط postback امضاشدهٔ S2S شبکه نوشته می‌شود) نقاشی می‌شود؛ نه با پایان تایمر.
    const stateUrl = "<?= url('/rewards/boost-popup/state') ?>";
    const stateArea = '<?= $__rvArea ?>';
    const csrfHeaders = { 'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]')||{}).content || '', 'X-Requested-With': 'XMLHttpRequest' };
    let pollIv = null;
    const stopPoll = () => { if (pollIv) { clearInterval(pollIv); pollIv = null; } };
    const paintState = (state, msg) => {
        stopPoll();
        if (state !== 'failed' && closeBtn) {
            // FIX-R2-CLOSE: بازیابی action میزبان در مسیرهای غیرخطا
            closeBtn.setAttribute('data-action', closeActionOrig);
            closeBtn.onclick = null;
        }
        if (state === 'pending') {
            iconBox.style.borderColor = '<?= $__rvAccent ?>';
            iconBox.style.background = 'rgba(<?= $__rvAccentRgb ?>,0.2)';
            iconBox.style.color = '<?= $__rvAccent ?>';
            icon.innerText = 'hourglass_empty';
            title.innerText = 'نمایش ویدیو به پایان رسید — در انتظار تأیید شبکه...';
            body.innerHTML = '<p style="font-size:1rem;color:#94a3b8;margin:0;">نتیجه از سرورِ شبکهٔ تبلیغاتی (S2S) تأیید می‌شود؛ چند لحظه صبر کنید.</p>';
            closeBtn.style.display = 'none';
        } else if (state === 'success') {
            iconBox.style.borderColor = '#10b981';
            iconBox.style.background = 'rgba(16,185,129,0.2)';
            iconBox.style.color = '#10b981';
            icon.innerText = 'verified_user';
            title.innerText = 'تماشای شما توسط شبکه تأیید و پاداش ثبت شد!';
            body.innerHTML = '<?= $__rvDoneBody ?>';
            closeBtn.style.display = 'block';
        } else {
            iconBox.style.borderColor = '#ef4444';
            iconBox.style.background = 'rgba(239,68,68,0.15)';
            iconBox.style.color = '#ef4444';
            icon.innerText = 'error_outline';
            title.innerText = 'تأیید پاداش انجام نشد';
            // 🛡️ FIX-S20-CLOSE-F2: msg از مسیر textContent می‌نشیند — نه innerHTML (XSS)
            __rvPaintErrorBody_<?= $__rvModalToken ?>(body, msg || 'خطای نامشخص در ارتباط با سرور.', true);
            closeBtn.style.display = 'block';
            // FIX-R2-CLOSE (بازبین R2): در حالت خطا، بستن باید «خنثی» باشد — action میزبان
            // (که در ۷ میزبان alert موفقیت دارد) حذف و بستنِ بدون پیام جایگزین می‌شود؛
            // وگرنه کاربرِ خطادیده پیام «پاداش ثبت شد» می‌شنود (نقض قانون ۶).
            closeBtn.removeAttribute('data-action');
            closeBtn.onclick = function () {
                if (window.<?= $__rvStartFn ?>PollStop) { try { window.<?= $__rvStartFn ?>PollStop(); } catch (e) {} }
                modal.style.opacity = '0';
                modal.style.pointerEvents = 'none';
            };
            document.getElementById('<?= $__rvModalToken ?>rvRetryBtn')?.addEventListener('click', () => <?= $__rvPrefix ?>_popupSubmitStart());
        }
    };
    // FIX-R2-HONEST (بازبین R2): پولینگ صادقانه — در شبیه‌ساز (بدون تگ واقعی) هیچ postback
    // واقعی‌ای در راه نیست؛ ۲ دقیقه انتظار بیهوده و وعدهٔ توخالی است (قانون ۶) → ۶ تلاش (~۱۸ث).
    // در حالت tag واقعی، شبکه ممکن است دیرتر postback کند → سقف کامل ۴۰ تلاش (~۲دقیقه).
    const pollMaxTries = isSim ? 6 : 40;
    const pollState = () => {
        let tries = 0;
        pollIv = setInterval(() => {
            tries++;
            fetch(stateUrl + '?area=' + encodeURIComponent(stateArea), { headers: csrfHeaders })
                .then(r => r.json())
                .then(d => {
                    const st = d && d.data ? String(d.data.state || '') : '';
                    if (st === 'accepted') { paintState('success'); }
                    else if (tries > pollMaxTries) {
                        paintState('failed', isSim
                            ? 'حالت آزمایشی: تأییدیهٔ S2S واقعی از شبیه‌ساز صادر نمی‌شود — ثبت نهایی پاداش پس از پیکربندی کلیدها و تگ واقعی شبکه انجام خواهد شد.'
                            : 'تأییدیه از شبکهٔ تبلیغاتی نرسید؛ اگر ویدیو را کامل دیده‌اید چند دقیقه دیگر دوباره تلاش کنید.');
                    }
                })
                .catch(() => {});
        }, 3000);
    };
    window.<?= $__rvStartFn ?>PollStop = stopPoll;

    const interval = setInterval(() => {
        timer--;
        if (countTxt) { countTxt.innerText = timer; }
        if (timer <= 0) {
            clearInterval(interval);
            paintState('pending');
            pollState();
        }
    }, 1000);
}
// FIX-POP: صدور برگهٔ تماشا (جلسهٔ pending) — خروجی: توکن/شبکه/مدت/حالت؛ هیچ پاداشی این‌جا نیست.
function <?= $__rvPrefix ?>_popupSubmitStart() {
    const wrap = document.getElementById('<?= $__rvModalToken ?>RewardModalWrap');
    const box = document.getElementById('<?= $__rvModalToken ?>RewardModalBox');
    const title = document.getElementById('<?= $__rvModalToken ?>RewardModalTitle');
    const body = document.getElementById('<?= $__rvModalToken ?>RewardModalBody');
    if (wrap) { wrap.style.opacity = '1'; wrap.style.pointerEvents = 'auto'; }
    if (box) { box.style.transform = 'scale(1)'; }
    if (title) { title.innerText = 'در حال آماده‌سازی ویدیو...'; }
    if (body) { body.innerHTML = '<p style="font-size:1rem;color:#94a3b8;margin:0;">لطفاً چند لحظه صبر کنید.</p>'; }
    fetch("<?= url('/rewards/boost-popup/start') ?>", {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]')||{}).content || '' },
        body: JSON.stringify({ area: '<?= $__rvArea ?>' })
    })
    .then(async (r) => {
        let data = {};
        try { data = await r.json(); } catch (_) {}
        if (r.ok && data.success === true && data.data && data.data.session_token) {
            <?= $__rvStartFn ?>(data.data.network, data.data.duration_seconds, data.data.mode, data.data.session_token, data.data.tag_html);
        } else {
            <?= $__rvStartFn ?>Error(data.message || ('خطای سرور (کد ' + r.status + ').'));
        }
    })
    .catch(() => <?= $__rvStartFn ?>Error('خطای ارتباط با سرور — اتصال خود را بررسی کنید.'));
}
// نقاشی صادقانهٔ خطا بدون جلسه (مثلاً وقتی هیچ شبکه‌ای پیکربندی نشده)
function <?= $__rvStartFn ?>Error(msg) {
    const wrap = document.getElementById('<?= $__rvModalToken ?>RewardModalWrap');
    const box = document.getElementById('<?= $__rvModalToken ?>RewardModalBox');
    const title = document.getElementById('<?= $__rvModalToken ?>RewardModalTitle');
    const body = document.getElementById('<?= $__rvModalToken ?>RewardModalBody');
    const iconBox = document.getElementById('<?= $__rvModalToken ?>RewardModalIcon');
    const icon = document.getElementById('<?= $__rvModalToken ?>RewardModalIconTxt');
    const closeBtn = document.getElementById('<?= $__rvModalToken ?>RewardCloseBtn');
    if (wrap) { wrap.style.opacity = '1'; wrap.style.pointerEvents = 'auto'; }
    if (box) { box.style.transform = 'scale(1)'; }
    if (iconBox) { iconBox.style.borderColor = '#ef4444'; iconBox.style.background = 'rgba(239,68,68,0.15)'; iconBox.style.color = '#ef4444'; }
    if (icon) { icon.innerText = 'error_outline'; }
    if (title) { title.innerText = 'پخش ویدیو ممکن نشد'; }
    // 🛡️ FIX-S20-CLOSE-F2: msg (از data.message سرور) از مسیر textContent می‌نشیند — نه innerHTML (XSS)
    if (body) { __rvPaintErrorBody_<?= $__rvModalToken ?>(body, msg || 'خطای نامشخص.', true); }
    if (closeBtn) { closeBtn.style.display = 'block'; }
    document.getElementById('<?= $__rvModalToken ?>rvRetryBtn')?.addEventListener('click', () => <?= $__rvPrefix ?>_popupSubmitStart());
}
function <?= $__rvCloseFn ?>() {
    if (window.<?= $__rvStartFn ?>PollStop) { try { window.<?= $__rvStartFn ?>PollStop(); } catch(e){} }
    document.getElementById('<?= $__rvModalToken ?>RewardModalWrap').style.opacity = '0';
    document.getElementById('<?= $__rvModalToken ?>RewardModalWrap').style.pointerEvents = 'none';
    <?= $__rvCloseJs ?>
}
// ═══ wiring استاندارد پاپ‌آپ بوست (قرارداد X106/X89) ═══
function open_<?= $__rvPrefix ?>_boost_popup_v1() {
    var wrap = document.getElementById('<?= $__rvPrefix ?>_boost_popup_v1_wrap');
    var box = document.getElementById('<?= $__rvPrefix ?>_boost_popup_v1_box');
    if (wrap && box) { wrap.style.opacity = '1'; wrap.style.pointerEvents = 'auto'; box.style.transform = 'scale(1)'; }
}
function <?= $__rvHideFn ?>() {
    var wrap = document.getElementById('<?= $__rvPrefix ?>_boost_popup_v1_wrap');
    if (wrap) { wrap.style.opacity = '0'; wrap.style.pointerEvents = 'none'; }
    try { sessionStorage.setItem('<?= $__rvPrefix ?>_boost_popup_v1', '1'); } catch(e){}
}
function dismiss_<?= $__rvPrefix ?>_boost_popup_v1() {
    <?= $__rvHideFn ?>();
    // FIX-X109: انصراف صریح — ثبت سرور (۷ روز آرامش)
    fetch("<?= url('/rewards/boost-popup/dismiss') ?>", { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]')||{}).content || '' }, body: JSON.stringify({ area: '<?= $__rvArea ?>' }) }).catch(() => {});
}
function accept_<?= $__rvPrefix ?>_boost_popup_v1() {
    <?= $__rvHideFn ?>();
    setTimeout(() => { <?= $__rvPrefix ?>_popupSubmitStart(); }, 200);
}
window.ChortkeActions = Object.assign(window.ChortkeActions || {}, {
    'accept_<?= $__rvPrefix ?>_boost_popup_v1': accept_<?= $__rvPrefix ?>_boost_popup_v1,
    'dismiss_<?= $__rvPrefix ?>_boost_popup_v1': dismiss_<?= $__rvPrefix ?>_boost_popup_v1,
    '<?= $__rvCloseFn ?>': <?= $__rvCloseFn ?>
});
window.addEventListener('DOMContentLoaded', () => {
    try { if (sessionStorage.getItem('<?= $__rvPrefix ?>_boost_popup_v1')) return; } catch(e){}
    // FIX-X109: حکم نمایش با state سرور (نه فقط sessionStorage) — FIX-POP:
    // can_show از سرور فقط وقتی true است که شبکهٔ قابل‌استفاده‌ای وجود داشته باشد.
    fetch("<?= url('/rewards/boost-popup/state') ?>?area=<?= $__rvArea ?>", { headers: { 'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]')||{}).content || '' } })
        .then(r => r.json())
        .then(d => { if (d && d.success && d.data && d.data.can_show) { setTimeout(open_<?= $__rvPrefix ?>_boost_popup_v1, <?= $__rvOpenDelayMs ?>); } })
        .catch(() => {});
});
</script>
