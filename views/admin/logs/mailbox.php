<?php
/**
 * FEAT-R11 — صندوق ایمیل محیطی (Dev Mailbox)
 * نمایش storage/logs/mail.log (خروجی MAIL_DRIVER=log) به‌صورت صندوق ورودی.
 * فقط-خواندنی؛ بدنه در iframe سندباکس‌شده رندر می‌شود (بدون script/فرم).
 *
 * متغیرها: $emails (list)، $limit
 */
$title = $title ?? 'صندوق ایمیل محیطی';
$emails = $emails ?? [];
$limit = (int)($limit ?? 100);

/* انتخاب فعال فعلی برای پنل پیش‌نمایش (کوئری ?show=idx) */
$showIdx = isset($_GET['show']) ? (int)$_GET['show'] : null;
$showIdx = ($showIdx !== null && $showIdx >= 0) ? $showIdx : null;

ob_start();
?>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h5 class="mb-0 d-flex align-items-center gap-2">
            <span class="material-icons text-warning" aria-hidden="true">local_post_office</span>
            صندوق ایمیل محیطی
        </h5>
        <small class="text-muted">
            خروجی درایور MAIL_DRIVER=log — <?= e(fa_number(count($emails))) ?> نامهٔ اخیر (سقف <?= e(fa_number($limit)) ?>)
        </small>
    </div>

    <div class="card-body">
        <?php if (!empty($mailbox_disabled)): ?>
            <?php /* FIX-S31-02: صندوق فقط در درایور log فعال است؛ در production (smtp) پیام جایگزین */ ?>
            <div class="empty-box py-4">
                <span class="empty-box__icon"><span class="material-icons">mail_off</span></span>
                <p class="empty-box__title">صندوق ایمیل محیطی غیرفعال است</p>
                <p class="empty-box__desc">
                    این صفحه فقط در حالت MAIL_DRIVER=log (محیط توسعه/QA) فعال است.
                    در تولید، ایمیل‌ها از SMTP ارسال می‌شوند و محتوایی برای نمایش وجود ندارد.
                </p>
            </div>
        <?php elseif (empty($emails)): ?>
            <div class="empty-box py-4">
                <span class="empty-box__icon"><span class="material-icons">inbox</span></span>
                <p class="empty-box__title">صندوق خالی است</p>
                <p class="empty-box__desc">
                    هنوز ایمیلی ارسال نشده یا MAIL_DRIVER=log نیست.
                    با جریان‌هایی مثل ثبت‌نام/بازیابی رمز، ایمیل‌ها اینجا ظاهر می‌شوند.
                </p>
            </div>
        <?php else: ?>
            <div class="mailbox-layout">
                <!-- ─── لیست نامه‌ها ─── -->
                <div class="mailbox-list" role="list" aria-label="لیست ایمیل‌های ارسال‌شده">
                    <?php foreach ($emails as $m): ?>
                        <?php $isActive = ($showIdx !== null && $showIdx === (int)$m['idx']); ?>
                        <a role="listitem"
                           class="mailbox-item <?= $isActive ? 'is-active' : '' ?>"
                           href="<?= url('/admin/logs/mailbox?show=' . (int)$m['idx']) ?>">
                            <div class="mailbox-item__row">
                                <span class="material-icons mailbox-item__icon" aria-hidden="true">mail</span>
                                <span class="mailbox-item__subject"><?= e($m['subject']) ?></span>
                                <span class="mailbox-item__time" dir="ltr"><?= e($m['ts'] !== '' ? date('H:i', strtotime($m['ts'])) : '') ?></span>
                            </div>
                            <div class="mailbox-item__row mailbox-item__meta">
                                <span dir="ltr"><?= e($m['to']) ?></span>
                                <span dir="ltr" class="mailbox-item__date"><?= e($m['ts']) ?></span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- ─── پیش‌نمایش ─── -->
                <div class="mailbox-preview">
                    <?php if ($showIdx === null): ?>
                        <div class="empty-box py-5">
                            <span class="empty-box__icon"><span class="material-icons">open_in_full</span></span>
                            <p class="empty-box__title">نامه‌ای را انتخاب کنید</p>
                            <p class="empty-box__desc">برای پیش‌نمایش بدنهٔ ایمیل، از لیست یک نامه را باز کنید.</p>
                        </div>
                    <?php else: ?>
                        <?php
                            $current = null;
                            foreach ($emails as $m) {
                                if ((int)$m['idx'] === $showIdx) { $current = $m; break; }
                            }
                        ?>
                        <?php if ($current === null): ?>
                            <div class="alert alert-warning mb-0">این نامه دیگر در بازهٔ <?= e(fa_number($limit)) ?> تای اخیر نیست.</div>
                        <?php else: ?>
                            <div class="mailbox-preview__head">
                                <div>
                                    <div class="mailbox-preview__subject"><?= e($current['subject']) ?></div>
                                    <div class="mailbox-preview__meta" dir="ltr">
                                        <?= e($current['from']) ?> → <?= e($current['to']) ?>
                                    </div>
                                </div>
                                <span class="badge bg-secondary">فقط-خواندنی</span>
                            </div>
                            <?php /* 🛡️ بدنه با XHR احراز-هویت‌شده بارگذاری و به‌صورت srcdoc تزریق می‌شود.
                                   چرا iframe مستقیم نه؟ COEP: credentialless سراسری (SecurityHeadersMiddleware)
                                   کوکی‌ها را از ناوبری iframe حذف می‌کند → اپ مهمان می‌بیند → 302.
                                   sandbox="" کامل‌ترین حالت است: بدون script/فرم/ناوبری، origin مات.
                                   اسکریپت‌ها در کنترلر هم از بدنه حذف شده‌اند (دفاع در عمق). */ ?>
                            <iframe class="mailbox-preview__frame"
                                    title="پیش‌نمایش بدنهٔ ایمیل"
                                    sandbox=""
                                    loading="lazy"
                                    data-mail-body="<?= url('/admin/logs/mailbox/' . $showIdx) ?>"
                                    srcdoc="<p style='font-family:sans-serif;color:#6c757d'>در حال بارگذاری پیش‌نمایش…</p>"></iframe>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<style>
/* FEAT-R11 — استایل صندوق ایمیل (محلی به این صفحه) */
.mailbox-layout {
    display: grid;
    grid-template-columns: minmax(280px, 380px) 1fr;
    gap: 16px;
    align-items: start;
}
@media (max-width: 900px) {
    .mailbox-layout { grid-template-columns: 1fr; }
}
.mailbox-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 560px;
    overflow-y: auto;
    padding-inline-end: 4px;
}
.mailbox-item {
    display: block;
    padding: 10px 12px;
    border: 1px solid var(--bs-border-color, #dee2e6);
    border-radius: 10px;
    text-decoration: none;
    color: inherit;
    background: var(--bs-body-bg, #fff);
    transition: border-color 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
}
.mailbox-item:hover { border-color: #F0B90B; box-shadow: 0 2px 10px -4px rgba(240, 185, 11, 0.4); }
.mailbox-item.is-active { border-color: #F0B90B; background: rgba(240, 185, 11, 0.07); }
.mailbox-item:focus-visible { outline: 2px solid #F0B90B; outline-offset: 1px; }
.mailbox-item__row { display: flex; align-items: center; gap: 8px; }
.mailbox-item__icon { font-size: 18px; color: #F0B90B; flex: none; }
.mailbox-item__subject {
    font-weight: 600;
    font-size: 13.5px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.mailbox-item__time { margin-inline-start: auto; font-size: 11.5px; color: #6c757d; }
.mailbox-item__meta { margin-top: 4px; justify-content: space-between; font-size: 11.5px; color: #6c757d; }
.mailbox-item__date { direction: ltr; }

.mailbox-preview {
    border: 1px solid var(--bs-border-color, #dee2e6);
    border-radius: 12px;
    overflow: hidden;
    min-height: 420px;
    display: flex;
    flex-direction: column;
    background: var(--bs-body-bg, #fff);
}
.mailbox-preview__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 16px;
    border-bottom: 1px solid var(--bs-border-color, #dee2e6);
    background: rgba(240, 185, 11, 0.06);
}
.mailbox-preview__subject { font-weight: 700; font-size: 14.5px; }
.mailbox-preview__meta { font-size: 12px; color: #6c757d; margin-top: 2px; }
.mailbox-preview__frame {
    flex: 1;
    width: 100%;
    min-height: 480px;
    border: 0;
    background: #fff;
}
@media (prefers-reduced-motion: reduce) {
    .mailbox-item { transition: none; }
}
</style>

<?php /* FEAT-R11: بارگذاری بدنهٔ ایمیل با XHR احراز-هویت‌شده → srcdoc (دور زدن محدودیت COEP credentialless برای iframeها) */ ?>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    'use strict';
    var frame = document.querySelector('iframe.mailbox-preview__frame[data-mail-body]');
    if (!frame) return;
    var url = frame.getAttribute('data-mail-body');
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.text();
        })
        .then(function (html) { frame.srcdoc = html; })
        .catch(function () {
            frame.srcdoc = '<p style="font-family:sans-serif;color:#dc3545;text-align:center;padding:24px">بارگذاری پیش‌نمایش ناموفق بود.</p>';
        });
})();
</script>

<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
