<?php
$title = 'بررسی واریز دستی';

ob_start();
?>
<div id="depositsRoot" data-base="<?= url('/admin/manual-deposits') ?>" data-deposit-id="<?= (int)($deposit->id ?? 0) ?>"></div>
<?php
$deposit = $deposit ?? null;
$user = $user ?? null;
$card = $card ?? null;
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0">بررسی واریز دستی #<?= (int)($deposit->id ?? 0) ?></h4>
    <a href="<?= url('/admin/manual-deposits') ?>" class="btn btn-outline-secondary btn-sm">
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
            </div>
        </div>
    </div>

    <div class="col-md-8">
        <div class="card">
            <div class="card-header"><h6 class="mb-0">جزئیات واریز</h6></div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="text-muted small">مبلغ:</label>
                        <p class="fs-5 fw-bold text-success"><?= fa_number(number_format((float)($deposit->amount ?? 0))) ?> <small>تومان</small></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">وضعیت:</label>
                        <p>
                            <?php
                            $stMap=['pending'=>['در انتظار','warning'],'approved'=>['تأیید شده','success'],'rejected'=>['رد شده','danger']];
                            $si=$stMap[$deposit->status??'']??[$deposit->status??'—','secondary'];
                            ?>
                            <span class="badge bg-<?= e($si[1]) ?>"><?= e($si[0]) ?></span>
                        </p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">کارت مبدأ:</label>
                        <p class="font-monospace"><?= e($deposit->card_number_masked ?? $card->card_number_masked ?? '—') ?></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">تاریخ واریز:</label>
                        <?php /* FIX-QA4: ستون deposit_date وجود خارجی دارد (warning «Undefined property»)؛
                               تاریخ واقعی واریز = approved_at (تأیید ادمین) وگرنه — */ ?>
                        <p><?= !empty($deposit->approved_at) ? to_jalali($deposit->approved_at) : '—' ?></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">شماره پیگیری:</label>
                        <p class="font-monospace"><?= e($deposit->tracking_code ?? '—') ?></p>
                    </div>
                    <div class="col-6">
                        <label class="text-muted small">تاریخ ثبت درخواست:</label>
                        <p><?= to_jalali($deposit->created_at) ?></p>
                    </div>
                </div>

                <?php if (!empty($deposit->receipt_path)): ?>
                <div class="mt-3">
                    <label class="text-muted small">رسید واریز:</label>
                    <div class="mt-1">
                        <?php $ext = strtolower(pathinfo($deposit->receipt_path, PATHINFO_EXTENSION)); ?>
                        <?php if (in_array($ext,['jpg','jpeg','png','gif','webp'])): ?>
                            <img src="<?= e(url('/file/view/' . ltrim($deposit->receipt_path,'/'))) /* FIX-R36-W3 (F-A5-02): url() خام → e() (الگوی safe همسایه kyc/review) */ ?>"
                                 class="img-fluid rounded aggr-cleaned" alt="تصویر رسید واریز">
                        <?php else: ?>
                            <a href="<?= e(url('/file/view/' . ltrim($deposit->receipt_path,'/'))) /* FIX-R36-W3 (F-A5-02) */ ?>"
                               class="btn btn-sm btn-outline-primary" rel="noopener noreferrer" target="_blank">
                                <i class="material-icons align-middle">download</i> دانلود رسید
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php /* FIX-S33-R18: عملیات برای under_review هم فعال است — ردیف در صف هست ولی صفحهٔ جزئیات بدون دکمه می‌ماند؛ backend approve/reject هر دو under_review را می‌پذیرند */ ?>
        <?php if (in_array(($deposit->status ?? ''), ['pending', 'under_review'])): ?>
        <div class="card mt-3">
            <div class="card-header"><h6 class="mb-0">عملیات</h6></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">یادداشت ادمین (اختیاری):</label>
                    <input type="text" id="adminNote" class="form-control" placeholder="یادداشت...">
                </div>
                <div class="d-flex gap-2">
                    <button class="btn btn-success" data-click="doApprove">
                        <i class="material-icons align-middle">check_circle</i> تأیید و اعتبارگذاری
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



<?php $content = ob_get_clean();
/* FIX-M-VIEW-DEPOSIT: deposits.js دکمه‌های review را به /admin/manual-deposits/{id}/approve|reject می‌فرستد
   که در routes/admin.php وجود ندارند → تأیید/رد همیشه 404 می‌شد.
   روت‌های واقعی: POST /admin/manual-deposits/verify (deposit_id + admin_note)
                  POST /admin/manual-deposits/reject (deposit_id + rejection_reason) — هر دو خروجی JSON.
   Override بعد از deposits.js درج می‌شود تا window.doApprove/doReject به همان قرارداد کنترلر برسد. */
$manualDepositCsrf = e(csp_nonce());
$scripts = ($scripts ?? '')
    . '<script nonce="' . $manualDepositCsrf . '" src="' . asset('assets/js/admin/deposits.js') . '"></script>'
    . '<script nonce="' . $manualDepositCsrf . '">
(function () {
    "use strict";
    function metaCsrf() {
        var m = document.querySelector("meta[name=csrf-token]");
        return m ? m.getAttribute("content") : "";
    }
    function rootData(k) {
        var r = document.getElementById("depositsRoot");
        return (r && r.dataset[k]) || "";
    }
    function postAction(action, payload) {
        var token = window.csrfToken || metaCsrf();
        var body = new FormData();
        body.append("deposit_id", rootData("depositId"));
        body.append("_csrf_token", token);
        Object.keys(payload || {}).forEach(function (k) { body.append(k, payload[k] || ""); });
        return fetch(rootData("base") + "/" + action, {
            method: "POST",
            body: body,
            headers: { "X-CSRF-Token": token, "X-Requested-With": "XMLHttpRequest" }
        }).then(function (r) { return r.json(); });
    }
    window.doApprove = function () {
        if (!confirm("آیا از تأیید این واریز مطمئنید؟")) return;
        var noteEl = document.getElementById("adminNote");
        postAction("verify", { admin_note: noteEl ? noteEl.value : "" })
            .then(function (res) {
                if (res && res.success) { location.href = rootData("base"); }
                else { alert((res && res.message) || "خطا در تأیید واریز"); }
            })
            .catch(function () { alert("خطا در ارتباط با سرور"); });
    };
    window.doReject = function () {
        var reasonEl = document.getElementById("rejectReason");
        var reason = reasonEl ? reasonEl.value.trim() : "";
        if (!reason) { alert("دلیل رد الزامی است"); return; }
        postAction("reject", { rejection_reason: reason })
            .then(function (res) {
                if (res && res.success) { location.href = rootData("base"); }
                else { alert((res && res.message) || "خطا در رد واریز"); }
            })
            .catch(function () { alert("خطا در ارتباط با سرور"); });
    };
})();
</script>';
include view_path('layouts.admin'); ?>

