<?php
$title = 'خروجی‌گیری داده';
ob_start();
?>

<div class="main-content">
<div class="container-fluid py-4">

    <div class="mb-4">
        <h4 class="mb-1">📥 مرکز خروجی‌گیری</h4>
        <p class="text-muted mb-0">خروجی CSV از هر بخش با فیلترهای دلخواه</p>
    </div>

    <div class="row g-4">

        <!-- کاربران -->
        <div class="col-md-6">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-primary text-white">
                    <h6 class="mb-0"><span class="material-icons align-middle">people</span> خروجی کاربران</h6>
                </div>
                <div class="card-body">
                    <form action="<?= url('/admin/export/users') ?>" method="GET">
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small">از تاریخ</label>
                                <input type="date" name="from" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">تا تاریخ</label>
                                <input type="date" name="to" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">وضعیت KYC</label>
                                <select name="kyc_status" class="form-select form-select-sm">
                                    <?php // 🔒 FIX-KYC-ENUM: گزینه‌ها کامل شد — قبلاً unverified (پیش‌فرض واقعی کاربران!) و expired/under_review غایب بودند و فیلتر اصلاً به کنترلر پاس نمی‌شد. مقادیر = دامنهٔ users.kyc_status؛ برچسب‌های وضعیت از منبع واحد KycStatus. ?>
                                    <option value="">همه</option>
                                    <option value="unverified">احراز نشده</option>
                                    <?php foreach (\App\Enums\KycStatus::labelsMap() as $kycOpt => $kycLabel): ?>
                                    <option value="<?= e($kycOpt) ?>"><?= e($kycLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small">سطح</label>
                                <select name="level_slug" class="form-select form-select-sm">
                                    <?php
                                    // 🔓 FIX-H07-3 (Section 32): گزینه‌ها از منبع واحد واقعی
                                    // (جدول user_levels) رندر می‌شوند — قبلاً فقط
                                    // silver/gold/vip هاردکد بود و bronze/platinum/diamond
                                    // (۳ سطح فعال واقعی) از فرم غایب بودند ⇒ فیلترِ آن سطوح
                                    // غیرممکن. الگو: KycStatus::labelsMap همین ویو.
                                    $levelOptions = [];
                                    try {
                                        $levelOptions = (array) app(\App\Models\UserLevel::class)->getActiveLevels();
                                    } catch (\Throwable $levelErr) {
                                        $levelOptions = []; // fail-open: «همه» می‌ماند
                                    }
                                    ?>
                                    <option value="">همه</option>
                                    <?php foreach ($levelOptions as $levelOpt): ?>
                                        <?php $levelSlugOpt = is_scalar($levelOpt->slug ?? null) ? (string)$levelOpt->slug : ''; ?>
                                        <?php if ($levelSlugOpt !== ''): ?>
                                    <option value="<?= e($levelSlugOpt) ?>"><?= e(is_scalar($levelOpt->name ?? null) ? (string)$levelOpt->name : $levelSlugOpt) ?></option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <button class="btn btn-primary btn-sm mt-3 w-100">
                            <span class="material-icons align-middle">download</span>
                            دانلود CSV
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- تراکنش‌ها -->
        <div class="col-md-6">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-success text-white">
                    <h6 class="mb-0"><span class="material-icons align-middle">receipt_long</span> خروجی تراکنش‌ها</h6>
                </div>
                <div class="card-body">
                    <form action="<?= url('/admin/export/transactions') ?>" method="GET">
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small">از تاریخ</label>
                                <input type="date" name="from" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">تا تاریخ</label>
                                <input type="date" name="to" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">نوع</label>
                                <select name="type" class="form-select form-select-sm">
                                    <?php // 🔓 FIX-H07-2 (Section 32): مقادیر گزینه‌ها با مقادیر واقعی ستون
                                    // transactions.type هم‌تراز شدند — قبلاً withdrawal (مقدار واقعی:
                                    // withdraw) و reward (مقدار واقعی: task_reward — reward فقط alias قدیمی)
                                    // ارسال می‌شد و خروجی CSV خالی می‌شد. commission_site همان مقداری است
                                    // که کوئری‌های درآمد سایت (TransactionQuery/KpiStatistics) می‌شناسند. ?>
                                    <option value="">همه</option>
                                    <option value="deposit">واریز</option>
                                    <option value="withdraw">برداشت</option>
                                    <option value="task_reward">پاداش تسک</option>
                                    <option value="commission_site">کمیسیون سایت</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small">ارز</label>
                                <select name="currency" class="form-select form-select-sm">
                                    <option value="">همه</option>
                                    <option value="irt">IRT</option>
                                    <option value="usdt">USDT</option>
                                </select>
                            </div>
                        </div>
                        <button class="btn btn-success btn-sm mt-3 w-100">
                            <span class="material-icons align-middle">download</span>
                            دانلود CSV
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- برداشت‌ها -->
        <div class="col-md-6">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-warning text-dark">
                    <h6 class="mb-0"><span class="material-icons align-middle">payments</span> خروجی برداشت‌ها</h6>
                </div>
                <div class="card-body">
                    <form action="<?= url('/admin/export/withdrawals') ?>" method="GET">
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small">از تاریخ</label>
                                <input type="date" name="from" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">تا تاریخ</label>
                                <input type="date" name="to" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">وضعیت</label>
                                <select name="status" class="form-select form-select-sm">
                                    <option value="">همه</option>
                                    <?php // 🔓 FIX-H07 (تکمیلی): گزینهٔ cancelled با ENUM واقعی withdrawals.status
                                          // (pending/processing/completed/rejected/cancelled) هم‌تراز شد. ?>
                                    <option value="pending">در انتظار</option>
                                    <option value="processing">در حال پردازش</option>
                                    <option value="completed">تکمیل</option>
                                    <option value="rejected">رد شده</option>
                                    <option value="cancelled">لغو شده</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small">ارز</label>
                                <select name="currency" class="form-select form-select-sm">
                                    <?php // 🔓 FIX-H07-1: مقادیر ارز با enum واقعی DB هم‌مقیاس شدند (irt/usdt) ?>
                                    <option value="">همه</option>
                                    <option value="irt">IRT</option>
                                    <option value="usdt">USDT</option>
                                </select>
                            </div>
                        </div>
                        <button class="btn btn-warning btn-sm mt-3 w-100 text-dark">
                            <span class="material-icons align-middle">download</span>
                            دانلود CSV
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Audit Trail -->
        <div class="col-md-6">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-danger text-white">
                    <h6 class="mb-0"><span class="material-icons align-middle">security</span> خروجی Audit Trail</h6>
                </div>
                <div class="card-body">
                    <form action="<?= url('/admin/export/audit-trail') ?>" method="GET">
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small">از تاریخ</label>
                                <input type="date" name="from" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="form-label small">تا تاریخ</label>
                                <input type="date" name="to" class="form-control form-control-sm">
                            </div>
                            <div class="col-12">
                                <label class="form-label small">نوع رویداد</label>
                                <input type="text" name="event" class="form-control form-control-sm"
                                       placeholder="مثلاً: user.kyc_approved">
                            </div>
                            <div class="col-12">
                                <label class="form-label small">User ID (اختیاری)</label>
                                <input type="number" name="user_id" class="form-control form-control-sm"
                                       placeholder="شناسه کاربر">
                            </div>
                        </div>
                        <button class="btn btn-danger btn-sm mt-3 w-100">
                            <span class="material-icons align-middle">download</span>
                            دانلود CSV
                        </button>
                    </form>
                </div>
            </div>
        </div>

    </div>

    <!-- راهنما -->
    <div class="card border-0 bg-light mt-4">
        <div class="card-body">
            <h6 class="mb-2">📌 نکات مهم</h6>
            <ul class="mb-0 small text-muted">
                <li>فایل‌های CSV با BOM ذخیره می‌شوند و به درستی در Excel با فارسی نمایش داده می‌شوند.</li>
                <?php // 🔓 FIX-H07-4 (Section 32): ادعای «stream بدون سقف» صادقانه شد — سقف حداکثر ۵۰۰۰ ردیف
                      // وجود دارد و در صورت برخورد به سقف، ردیف یادداشت در انتهای فایل اضافه می‌شود. ?>
                <li>خروجی‌ها به صورت stream ارسال می‌شوند، اما هر فایل حداکثر <strong>۵٬۰۰۰ ردیف</strong> دارد؛ اگر خروجی به این سقف برسد، ردیف یادداشت «#NOTE: خروجی در سقف بریده شد…» در انتهای فایل درج می‌شود — برای باقی داده‌ها فیلترها را محدودتر کنید (بازه تاریخ/وضعیت/ارز).</li>
                <li>هر خروجی‌گیری در Audit Trail ثبت می‌شود.</li>
            </ul>
        </div>
    </div>

</div>
</div>
<?php
$content = ob_get_clean();
include view_path('layouts.admin');
?>
