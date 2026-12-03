<?php
$title = 'اعلان‌ها';

ob_start();
?>
<div id="notificationsRoot" data-base="<?= url('/admin/notifications') ?>" data-tpl-save="<?= url('/admin/notifications/templates/save') ?>" data-tpl-delete="<?= url('/admin/notifications/templates/delete') ?>"></div>


<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0">همه اعلان‌ها</h5>
                <button type="button" class="btn btn-sm btn-primary" id="markAllRead">
                    <i class="material-icons">done_all</i>
                    علامت همه به عنوان خوانده شده
                </button>
            </div>

            <!-- فیلترها -->
            <div class="card-body border-bottom">
                <div class="row g-3">
                    <div class="col-md-4">
                        <select id="filterType" class="form-select form-select-sm">
                            <option value="">همه انواع</option>
                            <option value="kyc_submitted">احراز هویت</option>
                            <option value="bank_card_submitted">کارت بانکی</option>
                            <option value="withdrawal_request">درخواست برداشت</option>
                            <option value="deposit_manual">واریز دستی</option>
                            <option value="new_user">کاربر جدید</option>
                            <option value="new_ticket">تیکت جدید</option>
                            <option value="task_submitted">تسک</option>
                            <option value="story_order">سفارش استوری</option>
                            <option value="content_submitted">محتوا</option>
                            <option value="system_alert">هشدار سیستم</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <select id="filterStatus" class="form-select form-select-sm">
                            <option value="">همه وضعیت‌ها</option>
                            <option value="unread">خوانده نشده</option>
                            <option value="read">خوانده شده</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <button type="button" class="btn btn-secondary btn-sm w-100" id="applyFilter">
                            <i class="material-icons">filter_list</i>
                            اعمال فیلتر
                        </button>
                    </div>
                </div>
            </div>

            <div class="card-body p-0">
                <?php if (empty($notifications)): ?>
                    <div class="text-center py-5">
                        <i class="material-icons text-muted">notifications_none</i>
                        <p class="text-muted mt-3">هیچ اعلانی وجود ندارد</p>
                    </div>
                <?php else: ?>
                    <div class="list-group list-group-flush" id="notificationList">
                        <?php
                        // نگاشت type → رنگ و آیکون (چون ستون‌های color/icon در جدول نیستند)
                        $typeMap = [
                            'deposit'            => ['color' => 'success',   'icon' => 'account_balance_wallet'],
                            'withdrawal'         => ['color' => 'warning',   'icon' => 'payments'],
                            'task'               => ['color' => 'info',      'icon' => 'task_alt'],
                            'kyc'                => ['color' => 'warning',   'icon' => 'verified_user'],
                            'lottery'            => ['color' => 'purple',    'icon' => 'casino'],
                            'referral'           => ['color' => 'primary',   'icon' => 'people'],
                            'security'           => ['color' => 'danger',    'icon' => 'security'],
                            // FIX-T1: نوع‌های تاریخی خارج از ثابت‌های مدل که هنوز در DB هستند
                            'danger'             => ['color' => 'danger',    'icon' => 'warning'],
                            'warning'            => ['color' => 'warning',   'icon' => 'warning_amber'],
                            'success'            => ['color' => 'success',   'icon' => 'check_circle'],
                            'investment'         => ['color' => 'success',   'icon' => 'trending_up'],
                            'info'               => ['color' => 'info',      'icon' => 'info'],
                            'system'             => ['color' => 'secondary', 'icon' => 'settings'],
                            'kyc_submitted'      => ['color' => 'warning',   'icon' => 'verified_user'],
                            'bank_card_submitted'=> ['color' => 'info',      'icon' => 'credit_card'],
                            'withdrawal_request' => ['color' => 'danger',    'icon' => 'payments'],
                            'deposit_manual'     => ['color' => 'success',   'icon' => 'account_balance_wallet'],
                            'new_user'           => ['color' => 'primary',   'icon' => 'person_add'],
                            'new_ticket'         => ['color' => 'warning',   'icon' => 'confirmation_number'],
                            'task_submitted'     => ['color' => 'info',      'icon' => 'task_alt'],
                            'story_order'        => ['color' => 'primary',   'icon' => 'auto_stories'],
                            'content_submitted'  => ['color' => 'success',   'icon' => 'article'],
                            'system_alert'       => ['color' => 'danger',    'icon' => 'warning'],
                        ];
                        ?>
                        <?php foreach ($notifications as $notif): ?>
                            <?php
                            // استخراج link، color و icon از ستون‌های واقعی دیتابیس
                            $notifLink  = $notif->action_url ?? null;
                            $notifType  = $notif->type ?? 'system';
                            $notifMeta  = $typeMap[$notifType] ?? ['color' => 'secondary', 'icon' => 'notifications'];
                            $notifColor = $notifMeta['color'];
                            $notifIcon  = $notifMeta['icon'];

                            // 🛡️ FIX (Security-Medium #7, round 8-b) — href امن برای اعلان:
                            // sanitize_url برای URL نسبی «#» برمی‌گرداند و لینک داخلی می‌مُرد.
                            // حالا: مسیر نسبی داخلی → url() (escape شده)؛ فقط http/https مطلق →
                            // sanitize_url؛ هر چیز دیگر (javascript:/data:///host/...) → '#'.
                            $notifHref = '#';
                            if (is_string($notifLink) && trim($notifLink) !== '') {
                                $notifLinkTrim = trim($notifLink);
                                if ($notifLinkTrim[0] === '/'
                                    && !str_starts_with($notifLinkTrim, '//')
                                    && !preg_match('/[\x00-\x1F\x7F]/', $notifLinkTrim)
                                    && !str_contains($notifLinkTrim, '\\')) {
                                    // URL نسبی داخلی — هم‌origin سایت، امن
                                    $notifHref = e(url($notifLinkTrim));
                                } else {
                                    $sanitizedLink = sanitize_url($notifLinkTrim);
                                    if ($sanitizedLink !== '#') {
                                        $notifHref = $sanitizedLink; // sanitize_url خودش htmlspecialchars می‌کند
                                    }
                                }
                            }
                            ?>
                            <!-- 🛡️ FIX-T29-18b (دور ۱۲): کلید نوعِ واقعی روی آیتم — فیلتر سمت
                                 کلاینت قبلاً .badge:contains بود (jQuery-فقط → SyntaxError) و
                                 badge هم «برچسب فارسی» است نه کلید؛ مقایسه با dataset.type. -->
                            <a href="<?= $notifHref ?>"
                               class="list-group-item list-group-item-action notification-item <?= $notif->is_read ? '' : 'unread' ?>"
                               data-id="<?= e($notif->id) ?>"
                               data-type="<?= e($notifType) ?>"
                               data-click="markAsRead" data-args="<?= e($notif->id) ?>">
                                <div class="d-flex align-items-start">
                                    <!-- آیکون -->
                                    <div class="flex-shrink-0">
                                        <div class="rounded-circle bg-<?= e($notifColor) ?> bg-opacity-10 p-3">
                                            <i class="material-icons text-<?= e($notifColor) ?>">
                                                <?= e($notifIcon) ?>
                                            </i>
                                        </div>
                                    </div>

                                    <!-- محتوا -->
                                    <div class="flex-grow-1 ms-3">
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <h6 class="mb-0 <?= $notif->is_read ? 'text-muted' : '' ?>">
                                                <?= e($notif->title) ?>
                                            </h6>
                                            <small class="text-muted">
                                                <?= e(time_ago($notif->created_at)) ?>
                                            </small>
                                        </div>
                                        <p class="mb-1 text-muted small">
                                            <?= e($notif->message) ?>
                                        </p>

                                        <!-- Badge نوع -->
                                        <?php
                                        $typeLabels = [
                                            'kyc_submitted'       => ['label' => 'احراز هویت', 'color' => 'warning'],
                                            'bank_card_submitted'  => ['label' => 'کارت بانکی', 'color' => 'info'],
                                            'withdrawal_request'   => ['label' => 'برداشت',      'color' => 'danger'],
                                            'deposit_manual'       => ['label' => 'واریز',        'color' => 'success'],
                                            'new_user'             => ['label' => 'کاربر جدید',  'color' => 'primary'],
                                            'new_ticket'           => ['label' => 'تیکت',         'color' => 'warning'],
                                            'task_submitted'       => ['label' => 'تسک',          'color' => 'info'],
                                            'story_order'          => ['label' => 'استوری',       'color' => 'primary'],
                                            'content_submitted'    => ['label' => 'محتوا',        'color' => 'success'],
                                            'system_alert'         => ['label' => 'هشدار',        'color' => 'danger'],
                                            'deposit'              => ['label' => 'واریز',        'color' => 'success'],
                                            'withdrawal'           => ['label' => 'برداشت',       'color' => 'warning'],
                                            'task'                 => ['label' => 'تسک',          'color' => 'info'],
                                            'kyc'                  => ['label' => 'احراز هویت',   'color' => 'warning'],
                                            'lottery'              => ['label' => 'قرعه‌کشی',     'color' => 'primary'],
                                            'referral'             => ['label' => 'معرفی',        'color' => 'primary'],
                                            'security'             => ['label' => 'امنیتی',       'color' => 'danger'],
                                            // FIX-T1: نوع‌های تاریخی خارج از ثابت‌های مدل
                                            'danger'               => ['label' => 'بحرانی',      'color' => 'danger'],
                                            'warning'              => ['label' => 'هشدار',        'color' => 'warning'],
                                            'success'              => ['label' => 'موفق',         'color' => 'success'],
                                            'investment'           => ['label' => 'سرمایه‌گذاری', 'color' => 'success'],
                                            'info'                 => ['label' => 'اطلاع‌رسانی',  'color' => 'info'],
                                            'system'               => ['label' => 'سیستم',        'color' => 'secondary'],
                                        ];
                                        $typeBadge = $typeLabels[$notifType] ?? ['label' => $notifType, 'color' => 'secondary'];
                                        ?>
                                        <span class="badge bg-<?= e($typeBadge['color']) ?> badge-sm">
                                            <?= e($typeBadge['label']) ?>
                                        </span>

                                        <?php if (!$notif->is_read): ?>
                                            <span class="badge bg-primary badge-sm badge-new-item ms-1">جدید</span>
                                        <?php endif; ?>
                                    </div>

                                    <!-- دکمه حذف -->
                                    <div class="flex-shrink-0 ms-2">
                                        <button type="button" 
                                                class="btn btn-sm btn-outline-danger btn-delete"
                                                data-id="<?= e($notif->id) ?>"
                                                data-click="deleteNotification" data-args="<?= e($notif->id) ?>" data-stop>
                                            <i class="material-icons">delete</i>
                                        </button>
                                    </div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($notifications)): ?>
                <div class="card-footer text-center">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="loadMore">
                        بارگذاری بیشتر
                    </button>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>



<?php
$content = ob_get_clean();

/*
 * 🛡️ FIX (Security-Medium #7, round 8-b) — توابع اکشن سراسری (window.*):
 * inlineactions.js برای data-click فقط window.markAsRead / window.deleteNotification
 * را resolve می‌کند؛ نسخه‌های IIFE-اسکوپ‌شدهٔ notifications.js هرگز wired نمی‌شدند و
 * هر دو دکمه مرده بودند.
 *  ۱) markAsRead → روتِ واقعی موجود: POST /admin/notifications/mark-read/{id}
 *     (routes/admin.php:141 → AdminNotificationController::markAsRead)؛
 *  ۲) deleteNotification → 🛡️ FIX-T29-18a (دور ۱۲): روت واقعی
 *     POST /admin/notifications/delete/{id} (routes/admin.php ←
 *     AdminNotificationController::delete → softDelete مالکیت‌محور) اضافه شد؛
 *     قبلاً (دور ۸-b) مسیر/متد وجود نداشت و پیام «پیاده‌سازی نشده» جایگزین بود.
 * دکمهٔ حذف داخل <a> است؛ capture-listener فقط preventDefault می‌کند تا کلیکِ حذف
 * باعث ناوبری لینک والد نشود (خود data-click توسط inlineactions اجرا می‌شود).
 */
$adminNotifJs = <<<'JS'
(function () {
    'use strict';
    var root = document.getElementById('notificationsRoot');
    var NOTIF_BASE = root ? (root.getAttribute('data-base') || '') : '';
    var CSRF = window.csrfToken
        || ((document.querySelector('meta[name="csrf-token"]') || {}).content || '');

    function toast(type, msg) {
        if (window.notyf && typeof window.notyf[type] === 'function') {
            window.notyf[type](msg);
        }
    }

    window.markAsRead = function (id) {
        if (id === null || id === undefined || id === '') { return; }
        var item = document.querySelector('.notification-item[data-id="' + id + '"]');
        fetch(NOTIF_BASE + '/mark-read/' + encodeURIComponent(id), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }
        }).then(function (res) {
            return res.json().catch(function () { return {}; });
        }).then(function (data) {
            if (data && data.success) {
                if (item) {
                    item.classList.remove('unread');
                    var newBadge = item.querySelector('.badge-new-item');
                    if (newBadge) { newBadge.remove(); }
                }
            } else {
                toast('error', (data && data.message) || 'عملیات ناموفق بود');
            }
        }).catch(function () {
            toast('error', 'خطا در ارتباط با سرور');
        });
    };

    window.deleteNotification = function (id) {
        if (id === null || id === undefined || id === '') { return; }
        var item = document.querySelector('.notification-item[data-id="' + id + '"]');
        // 🛡️ FIX-T29-18a (دور ۱۲): POST به مسیر واقعی delete/{id} — قبلاً پیام
        // «پیاده‌سازی نشده» بود چون روت/متد سمت سرور وجود نداشت.
        fetch(NOTIF_BASE + '/delete/' + encodeURIComponent(id), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }
        }).then(function (res) {
            return res.json().catch(function () { return {}; });
        }).then(function (data) {
            if (data && data.success) {
                if (item) {
                    item.remove();
                    if (!document.querySelectorAll('.notification-item').length) {
                        var list = document.getElementById('notificationList');
                        if (list) {
                            list.innerHTML = '<div class="text-center py-5">'
                                + '<i class="material-icons text-muted" style="font-size: 60px;">notifications_none</i>'
                                + '<p class="text-muted mt-3">هیچ اعلانی وجود ندارد</p></div>';
                        }
                    }
                }
                toast('success', data.message || 'حذف شد');
            } else {
                toast('error', (data && data.message) || 'اعلان یافت نشد');
            }
        }).catch(function () {
            toast('error', 'خطا در ارتباط با سرور');
        });
    };

    // کلیک روی دکمهٔ حذف (داخل لینک والد) نباید صفحه را جابه‌جا کند
    document.addEventListener('click', function (e) {
        if (e.target.closest('.btn-delete')) {
            e.preventDefault();
        }
    }, true);
})();
JS;

$scripts = ($scripts ?? '')
    . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/notifications.js') . '"></script>'
    . '<script nonce="' . e(csp_nonce()) . '">' . $adminNotifJs . '</script>';
include view_path('layouts.admin');
?>
