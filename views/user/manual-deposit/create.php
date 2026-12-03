<?php
$title = 'واریز کارت به کارت';
ob_start();
?>

<!-- Header -->
<div class="content-header">
    <h1>واریز دستی</h1>
    <a href="<?= url('/wallet/deposit') ?>" class="btn btn-outline">
        <span class="material-icons icon-sm">arrow_forward</span>
        بازگشت
    </a>
</div>

<!-- 🛡️ OPT-IN REWARD VIDEO BANNER (تسریع در تایید فیش واریزی) -->
<?php $depositFastTrackEnabled = (bool)config('video_rewards.deposit_fast_track_enabled', setting('deposit_fast_track_enabled', 1)); ?>
<?php if ($depositFastTrackEnabled): ?>


<!-- 🛡️ مودال امنیتی و شبیه‌ساز S2S واریز دستی -->

            <?php /* 25-b: بلوک FIX-X109 به views/partials/reward-video-popup.php منتقل شد — ids/markup/JS یکسان */
            /* 🛡️ FIX-T30-40-R4 (هم‌الگوی گزینهٔ A کارفرما برای T30-40 — دور T30R4):
               پیام‌های موفقیت پاپ‌آپ دیگر «در اولویت بررسی خزانه قرار گرفت» نمی‌گویند —
               در لحظهٔ موفقیت، فیشی هنوز ثبت نشده و وعدهٔ واقعی (مصرف‌کننده:
               boost_queue_order در Admin/ManualDepositController): «فیشی که تا پنجرهٔ اعتبار
               بوست ثبت می‌کنید، در اولویت بررسی خزانه قرار می‌گیرد». پنجره از boost_ttl()
               (منبع واحد helpers) می‌آید نه عدد هاردکد ویو — هم‌مقیاس با TTL رجیستری. */
            $depositBoostWindowHours = (int) round(boost_ttl('deposit') / 3600);
            $rvPrefix = 'dep'; $rvArea = 'deposit'; $rvModalToken = 'deposit'; $rvStartFn = 'startDepositRewardedVideo'; $rvHideFn = 'hideDepositBoostPopupLocal';
            $rvAccent = '#10b981'; $rvAccentRgb = '16,185,129'; $rvHeading = '⚡ بررسی فوری رسید واریزی در خزانه'; $rvBadge = 'کاملاً اختیاری و هدیه';
            $rvCopyChunk = '<p style="font-size: 1.02rem; color: #cbd5e1; line-height: 1.8; margin-bottom: 30px;">آیا می‌خواهید با تماشای یک ویدیوی تبلیغاتی کوتاه، فیش واریزی که ثبت می‌کنید در اولویت بررسی خزانه قرار بگیرد و پس از تأیید ادمین، موجودی کیف پول شما سریع‌تر شارژ شود؟ پاداش تا ' . (e(fa_digits((string) $depositBoostWindowHours))) . ' ساعت پس از تماشا معتبر است.</p>';
            $rvPlayingTitle = 'در حال پخش ویدیوی تبلیغاتی...'; $rvDoneBody = 'نمایش ویدیو کامل و پاداش شما ثبت شد: فیش واریزی که تا ' . (e(fa_digits((string) $depositBoostWindowHours))) . ' ساعت آینده ثبت کنید، در اولویت بررسی خزانه قرار می‌گیرد.'; $rvCloseLabel = 'متوجه شدم';
            $rvCloseJs = 'alert(\'پاداش شما ثبت شد: فیش واریزی که تا ' . fa_digits((string) $depositBoostWindowHours) . ' ساعت آینده ثبت کنید، با اولویت بررسی قرار می‌گیرد.\');';
            $rvOpenDelayMs = 1000; // کپی اصلی این نما ۱۰۰۰ms بود (نه ۱۲۰۰) — قرارداد گسترش‌یافتهٔ partial
            include view_path('partials.reward-video-popup');
            ?>

<?php endif; ?>

<!-- مراحل واریز -->
<div class="steps-container">
    <div class="step active">
        <div class="step-number">1</div>
        <div class="step-title">واریز به حساب سایت</div>
    </div>
    <div class="step-line"></div>
    <div class="step">
        <div class="step-number">2</div>
        <div class="step-title">ثبت اطلاعات واریز</div>
    </div>
    <div class="step-line"></div>
    <div class="step">
        <div class="step-number">3</div>
        <div class="step-title">بررسی و تأیید</div>
    </div>
</div>

<!-- اطلاعات حساب سایت -->
<div class="account-info-card">
    <h3>
        <span class="material-icons">account_balance</span>
        اطلاعات حساب سایت برای واریز
    </h3>
    
    <div class="info-grid">
        <div class="info-item">
            <span class="label">شماره کارت:</span>
            <div class="value-with-copy">
                <span class="value card-number"><?= e($siteCardNumber) ?></span>
                <button class="copy-btn" data-action="copy-to-clipboard" data-text="<?= e($siteCardNumber) ?>">
                    <span class="material-icons">content_copy</span>
                </button>
            </div>
        </div>

        <?php if ($siteSheba): ?>
        <div class="info-item">
            <span class="label">شماره شبا:</span>
            <div class="value-with-copy">
                <span class="value sheba-number" dir="ltr">IR<?= e($siteSheba) ?></span>
                <button class="copy-btn" data-action="copy-to-clipboard" data-text="IR<?= e($siteSheba) ?>">
                    <span class="material-icons">content_copy</span>
                </button>
            </div>
        </div>
        <?php endif; ?>

        <div class="info-item">
            <span class="label">نام بانک:</span>
            <span class="value"><?= e($siteBankName) ?></span>
        </div>

        <div class="info-item">
            <span class="label">به نام:</span>
            <span class="value">سایت چرتکه</span>
        </div>
    </div>

    <div class="alert alert-warning">
        <span class="material-icons icon-sm">warning</span>
        <div>
            <strong>توجه:</strong>
            حتماً از یکی از کارت‌های تأییدشده خود واریز کنید. واریز از کارت دیگران رد خواهد شد.
        </div>
    </div>
</div>

<?php
/* 🛡️ FIX-T30-40-R4 (نشان «اولویت فعال» — هم‌الگوی فرم تیکت دور R3):
   پاپ‌آپ ویدیو در لحظهٔ موفقیت وعدهٔ «اولویت بررسی خزانه» می‌دهد ولی فیشی هنوز
   ثبت نشده؛ این نشان وعده را در مرز تصمیم (فرم ثبت واریز) زنده نگه می‌دارد و
   مهلت اعتبار را شفاف می‌کند. فقط وقتی بوست واقعاً فعال است رندر می‌شود — همان
   شرط مصرف در boost_queue_order ادمین (قرارداد FIX-X117). مهلت از مرز داده:
   boost_active/boost_remaining — خطای کش = بدون نشان؛ متن زمان از منبع واحد
   boost_validity_text() (R4). */
$depositBoostUid = (int) (user_id() ?? 0);
$depositBoostRemainingSec = ($depositBoostUid > 0 && boost_active('deposit', $depositBoostUid)) ? boost_remaining('deposit', $depositBoostUid) : 0;
?>
<?php if ($depositBoostRemainingSec > 0): ?>
    <div class="alert alert-success d-flex align-items-start gap-2">
        <span class="material-icons icon-sm mt-1">bolt</span>
        <div><strong>اولویت بررسی خزانه (پاداش ویدیو) فعال است.</strong> فیش واریزی که اکنون ثبت می‌کنید در اولویت بررسی خزانه قرار می‌گیرد — اعتبار پاداش: <?= e(boost_validity_text($depositBoostRemainingSec)) ?>.</div>
    </div>
<?php endif; ?>

<!-- فرم ثبت واریز -->
<div class="form-card">
    <h3>ثبت اطلاعات واریز</h3>
    
    <form method="POST" action="<?= url('/wallet/deposit/manual') ?>" enctype="multipart/form-data" id="depositForm">
        <?= csrf_field() ?>
        
        <!-- Hidden Security Fields -->
        <input type="hidden" name="idempotency_key" id="idempotencyKey" value="">
        <input type="hidden" name="device_fingerprint" id="deviceFingerprint" value="">
        <?php /* FIX-OP3: فیلد مردهٔ request_timestamp حذف شد (هیچ مصرف‌کننده‌ای در backend ندارد) */ ?>

        <div class="form-row">
            <div class="form-group">
                <label for="card_id">کارت بانکی شما: <span class="required">*</span></label>
                <select id="card_id" name="card_id" class="form-control" required>
                    <option value="">انتخاب کنید</option>
                    <?php foreach ($cards as $card): ?>
                    <?php /* FIX-S33-R20a: old هم با کلید card_id و هم bank_card_id (کلید واقعی کنترلر) بازپر می‌شود */ ?>
                    <option value="<?= e($card->id) ?>" <?= ((($old['card_id'] ?? $old['bank_card_id'] ?? '') == $card->id) ? 'selected' : '') ?>>
                        <?= e(substr($card->card_number, 0, 4)) ?>-****-****-<?= e(substr($card->card_number, -4)) ?> 
                        (<?= e($card->bank_name) ?>)
                        <?= $card->is_default ? '⭐' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <small class="form-text">کارتی که از آن واریز کرده‌اید را انتخاب کنید</small>
            </div>

            <div class="form-group">
                <label for="amount">مبلغ واریزی (تومان): <span class="required">*</span></label>
                <input type="number" 
                       id="amount" 
                       name="amount" 
                       class="form-control" 
                       placeholder="مثال: 100000"
                       min="10000"
                       step="1"
                       value="<?= e($old['amount'] ?? '') ?>"
                       required>
                <small class="form-text">حداقل مبلغ: 10,000 تومان — هر عدد صحیحی (بدون الزام مضرب هزار)</small>
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="tracking_code">شماره پیگیری: <span class="required">*</span></label>
                <input type="text" 
                       id="tracking_code" 
                       name="tracking_code" 
                       class="form-control ltr" 
                       placeholder="مثال: 123456789"
                       value="<?= e($old['tracking_code'] ?? '') ?>"
                       required>
                <small class="form-text">شماره پیگیری تراکنش بانکی</small>
            </div>

            <div class="form-group">
                <label for="deposit_date">تاریخ واریز: <span class="required">*</span></label>
                <input type="date" 
                       id="deposit_date" 
                       name="deposit_date" 
                       class="form-control" 
                       max="<?= date('Y-m-d') ?>"
                       value="<?= e($old['deposit_date'] ?? date('Y-m-d')) ?>"
                       required>
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="deposit_time">ساعت واریز: <span class="required">*</span></label>
                <input type="time" 
                       id="deposit_time" 
                       name="deposit_time" 
                       class="form-control" 
                       value="<?= e($old['deposit_time'] ?? date('H:i')) ?>"
                       required>
            </div>

            <div class="form-group">
                <label for="receipt_image">تصویر فیش واریز:</label>
                <input type="file" 
                       id="receipt_image" 
                       name="receipt_image" 
                       class="form-control" 
                       accept="image/*">
                <?php /* FIX-S33-R20d: آستانهٔ الزام رسید از تنظیم سیستم به فرم اعلام می‌شود — خطای دیرهنگام پس از submit برنمی‌گشت */ ?>
                <small class="form-text">حداکثر 2MB - فرمت: JPG, PNG — برای مبالغ <?= e(number_format((float)($receiptThreshold ?? 5000000))) ?> تومان و بالاتر <strong>الزامی</strong> است</small>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary btn-lg">
                <span class="material-icons">check</span>
                ثبت درخواست واریز
            </button>
            <a href="<?= url('/wallet/deposit') ?>" class="btn btn-outline btn-lg">
                انصراف
            </a>
        </div>
    </form>
</div>

<!-- راهنما -->
<div class="help-card">
    <h4>
        <span class="material-icons icon-sm">help</span>
        راهنمای واریز دستی
    </h4>
    <ol>
        <li>ابتدا از یکی از کارت‌های تأییدشده خود به حساب سایت واریز کنید</li>
        <li>اطلاعات دقیق واریز (شماره پیگیری، تاریخ و ساعت) را در فرم بالا وارد کنید</li>
        <li>در صورت امکان، تصویر فیش واریز را آپلود کنید (سرعت تأیید بیشتر می‌شود)</li>
        <li>درخواست شما حداکثر ظرف 2 تا 24 ساعت بررسی و تأیید می‌شود</li>
        <li>پس از تأیید، مبلغ به کیف پول شما افزوده می‌شود</li>
    </ol>
</div>

<?php
$content = ob_get_clean();
$styles = '<link rel="stylesheet" href="' . asset('assets/css/views/usermanualdeposit.css') . '">';
$scripts = '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/views/usermanualdepositcreate.js') . '"></script>';
include view_path('layouts.user');
?>