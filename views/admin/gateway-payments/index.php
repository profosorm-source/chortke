<?php
$pageTitle = $pageTitle ?? 'بررسی پرداخت‌های آنلاین معلق';
$payments = $payments ?? [];

ob_start();
?>


<!-- 🛡️ FIX-ADMIN-PAGE-JS-DATA: بوت‌استرپ JSON برای JS صفحه (استخراج‌شده CSP) -->
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="gateway-payments-index-data"><?= json_encode(['_csrf_token', csrf_token(), url('/admin/gateway-payments/verify')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<div class="main-content">
    <!-- Header -->
    <div class="content-header">
        <h1>مدیریت پرداخت‌های آنلاین معلق (Pending Verification)</h1>
        <div class="header-stats">
            <div class="stat-badge pending">
                <i class="material-icons">schedule</i>
                <span><?= count($payments) ?> تراکنش در انتظار بررسی</span>
            </div>
        </div>
    </div>

    <!-- جدول -->
    <div class="table-card">
        <?php if (empty($payments)): ?>
        <div class="empty-state">
            <i class="material-icons">credit_card</i>
            <h3>پرداخت معلقی یافت نشد</h3>
            <?php /* FIX-S33-R06: پیام قبلی «همه تراکنش‌ها موفق تأیید شده‌اند» غلط بود — خالی‌بودن صف به معنی نبود مشکل نیست (ردیف‌های >۲۴h یا failed اینجا نمی‌آیند) */ ?>
            <p>هیچ پرداخت معلقی در صف بررسی دستی نیست. این صفحه فقط تراکنش‌های pending_verification را نشان می‌دهد؛ وضعیت کامل تراکنش‌ها را در بخش «تراکنش‌ها» ببینید.</p>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>شناسه پرداخت</th>
                        <th>کاربر</th>
                        <th>درگاه</th>
                        <th>کارت بانکی</th>
                        <th>مبلغ تراکنش</th>
                        <th>شناسه مرجع (Authority)</th>
                        <th>تاریخ ایجاد</th>
                        <th>خطای درگاه (آخرین وضعیت)</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payments as $pay): ?>
                    <?php 
                        $resData = @json_decode($pay->response_data ?? '', true) ?: [];
                        $attempts = $resData['verification_attempts'] ?? 0;
                        $lastError = $resData['verification_error'] ?? 'خطای ناشناخته در اتصال درگاه';
                    ?>
                    <tr>
                        <td>
                            <code>#<?= e($pay->id) ?></code>
                        </td>
                        <td>
                            <div class="user-info">
                                <strong>شناسه کاربر: <?= e($pay->user_id) ?></strong>
                                <small ><?= e($pay->email ?? $pay->mobile ?? '') ?></small>
                            </div>
                        </td>
                        <td>
                            <span class="status-badge">
                                <?= strtoupper(e($pay->gateway)) ?>
                            </span>
                        </td>
                        <td>
                            <?php /* FIX-S33-R06: ستون «کارت بانکی» قبلاً مقدار ساختگی ****-...-**** رندر می‌کرد (card_last4 در query/model وجود خارجی نداشت) — به شناسهٔ کارت ارجاع صادقانه تبدیل شد */ ?>
                            <code class="card-number">
                                <?= ((int)($pay->bank_card_id ?? 0) > 0) ? 'کارت #' . (int)$pay->bank_card_id : '—' ?>
                            </code>
                        </td>
                        <td>
                            <span class="amount-badge">
                                <!-- FIX-CYB (بچ تومان): مبلغ پرداخت با ارز خودش (payment_logs.currency) -->
                                <?= fa_number(number_format((float)$pay->amount)) ?> <?= function_exists('currency_label') ? currency_label(strtolower(trim((string)($pay->currency ?? 'irt')))) : 'تومان' ?>
                            </span>
                        </td>
                        <td>
                            <code class="tracking-code"><?= e($pay->authority) ?></code>
                        </td>
                        <td>
                            <span class="date-badge" dir="ltr"><?= e($pay->created_at) ?></span>
                        </td>
                        <td>
                            <div title="<?= e($lastError) ?>">
                                <span class="text-danger">
                                    <i class="material-icons">error_outline</i>
                                    <?= e($lastError) ?>
                                </span>
                                <?php if ($attempts > 0): ?>
                                <small class="text-muted">(تعداد تلاش: <?= (int)$attempts /* FIX-R36-W3 (F-A5-05) */ ?>)</small>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <button class="btn btn-sm btn-success" data-click="verifyPayment" data-args="<?= e($pay->id) ?>|<?= e($pay->authority) ?>">
                                    <i class="material-icons">check_circle</i>
                                    استعلام و تأیید
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>




<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/gatewaypaymentsindex.js') . '"></script>';
include view_path('layouts.admin');
?>

