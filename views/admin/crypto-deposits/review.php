<?php
$title = 'بررسی واریز رمزارز';

ob_start();
?>
<div id="depositsRoot"
     data-base="<?= url('/admin/crypto-deposits') ?>"
     data-deposit-id="<?= (int)($deposit->id ?? 0) ?>"
     data-preflight-url="<?= url('/admin/crypto-deposits/preflight') ?>"
     data-verify-url="<?= url('/admin/crypto-deposits/verify') ?>"
     data-reject-url="<?= url('/admin/crypto-deposits/reject') ?>"></div>
<?php
$deposit = $deposit ?? null;
$user = $user ?? null;
$explorerUrl = $explorerUrl ?? null;
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0">بررسی واریز USDT #<?= (int)($deposit->id ?? 0) ?></h4>
    <a href="<?= url('/admin/crypto-deposits') ?>" class="btn btn-outline-secondary btn-sm">
        <i class="material-icons align-middle">arrow_forward</i> بازگشت
    </a>
</div>

<div class="row g-4">
    <div class="col-md-4">
        <div class="card">
            <div class="card-header"><h6 class="mb-0">اطلاعات کاربر</h6></div>
            <div class="card-body">
                <p><strong>نام:</strong> <?= e($user->full_name ?? '—') ?></p>
                <p><strong>ایمیل:</strong> <?= e($user->email ?? '—') ?></p>
                <p><strong>KYC:</strong>
                    <?php // 🔒 FIX-KYC-ENUM: منطق دودویی حذف شد (rejected/expired «در انتظار» چاپ می‌شد) — منبع واحد هلپر نمایشی KYC ?>
                    <?php $kyc=$user->kyc_status??'none'; ?>
                    <span class="badge bg-<?= $kyc==='verified'?'success':(in_array($kyc,['rejected','expired'],true)?'danger':'warning') ?>">
                        <?= user_kyc_status_label($kyc) ?>
                    </span>
                </p>
            </div>
        </div>
    </div>

    <div class="col-md-8">
        <div class="card">
            <div class="card-header"><h6 class="mb-0">جزئیات تراکنش</h6></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="text-muted small">مقدار (USDT):</label>
                        <p class="fs-5 fw-bold text-primary"><?= fa_number(number_format((float)($deposit->amount ?? $deposit->declared_amount ?? 0), 4)) ?></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">شبکه:</label>
                        <p><span class="badge bg-info"><?= strtoupper(e($deposit->network ?? '—')) ?></span></p>
                    </div>
                    <div class="col-12">
                        <label class="text-muted small">TxHash:</label>
                        <p class="font-monospace small">
                            <?= e($deposit->tx_hash ?? '—') ?>
                            <?php if ($explorerUrl && !empty($deposit->tx_hash)): ?>
                                <a href="<?= e($explorerUrl) ?>" rel="noopener noreferrer" target="_blank" class="btn btn-sm btn-outline-info ms-2">
                                    <i class="material-icons align-middle">open_in_new</i> Explorer
                                </a>
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">وضعیت:</label>
                        <p>
                            <?php
                            /* FIX-S33-H4: ستون کانونی verification_status خوانده می‌شود (legacy status فقط fallback ردیف‌های خیلی قدیمی) — نقشهٔ کامل مقادیر مدل: pending/manual_review/verified/auto_verified/rejected */
                            $vsStatus = (string)($deposit->verification_status ?? $deposit->status ?? '');
                            $stMap=['pending'=>['در انتظار','warning'],'manual_review'=>['در بررسی','info'],'pending_review'=>['در بررسی','info'],'verified'=>['تأیید شده','success'],'auto_verified'=>['تأیید خودکار','success'],'completed'=>['تأیید شده','success'],'rejected'=>['رد شده','danger'],'expired'=>['منقضی','secondary']];
                            $si=$stMap[$vsStatus]??[$vsStatus !== '' ? $vsStatus : '—','secondary'];
                            ?>
                            <span class="badge bg-<?= e($si[1]) ?>"><?= e($si[0]) ?></span>
                        </p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">تاریخ ثبت:</label>
                        <p><?= to_jalali($deposit->created_at) ?></p>
                    </div>
                </div>
            </div>
        </div>

        <?php /* FIX-S33-H4: گیت عملیات روی ستون کانونی verification_status — پس از رد/تأیید دیگر «عملیات» برای ردیفِ بسته نشان داده نمی‌شد (legacy status عقب می‌ماند) */ ?>
        <?php if (in_array((string)($deposit->verification_status ?? ''), ['pending', 'manual_review'])): ?>
        <div class="card mt-3">
            <div class="card-header"><h6 class="mb-0">عملیات</h6></div>
            <div class="card-body">
                <div class="d-flex gap-2">
                    <button class="btn btn-success" data-click="doApprove">
                        <i class="material-icons align-middle">check_circle</i> تأیید واریز
                    </button>
                    <button class="btn btn-danger" data-click="showReject">
                        <i class="material-icons align-middle">cancel</i> رد واریز
                    </button>
                </div>
                <div id="rejectBox" class="mt-3">
                    <textarea id="rejectReason" class="form-control" rows="2" placeholder="دلیل رد..."></textarea>
                    <button class="btn btn-danger btn-sm mt-2" data-click="doReject">تأیید رد</button>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>



<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/deposits.js') . '"></script>';
include view_path('layouts.admin'); ?>

