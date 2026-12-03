<?php
$pageTitle = $pageTitle ?? 'واریزهای دستی';
$deposits = $deposits ?? [];
$currentPage = $currentPage ?? 1;
$totalPages = $totalPages ?? 1;
$total = $total ?? 0;
$status = e($status ?? ''); // FIX-S20-V8: escape تک‌نقطه‌ای در ورودیِ view (whitelist اصلی در کنترلر است)

ob_start();
?>
<div id="depositsRoot" data-base="<?= url('/admin/manual-deposits') ?>" data-verify-url="<?= url('/admin/manual-deposits/verify') ?>" data-reject-url="<?= url('/admin/manual-deposits/reject') ?>"></div>


<div class="main-content">
    <!-- Header -->
    <div class="content-header">
        <h1>مدیریت واریزهای دستی</h1>
        <div class="header-stats">
            <div class="stat-badge pending">
                <i class="material-icons">schedule</i>
                <span><?= fa_number((string)$total) /* FIX-M-VIEW-JALALI: to_jalali روی عدد → خالی/1970؛ شمارنده با fa_number */ ?> در انتظار</span>
            </div>
        </div>
    </div>

    <?php // FIX-X183 (راند ۴۷): شمارندهٔ صف SLA واریز دستی — الگوی KYC/X167 ?>
    <?php if (($slaCounters['promised'] ?? 0) > 0): ?>
    <div class="alert alert-warning" style="display:flex;align-items:center;gap:10px;margin-bottom:16px;">
        <i class="material-icons">timer</i>
        <span><strong><?= fa_number((string)(int)($slaCounters['promised'] ?? 0)) ?> واریز</strong> با وعدهٔ تأیید (manual_deposit_sla_minutes) در صف است<?php if (($slaCounters['breached'] ?? 0) > 0): ?> — <strong style="color:#b91c1c;"><?= fa_number((string)(int)($slaCounters['breached'] ?? 0)) ?> مورد از وعدهٔ خود گذشته</strong><?php endif; ?>.</span>
    </div>
    <?php endif; ?>

    <!-- فیلترها -->
    <div class="filters-card">
        <form method="GET" class="filters-form">
            <div class="filter-group">
                <label>وضعیت:</label>
                <select name="status" class="form-control">
                    <option value="">همه</option>
                    <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>در انتظار</option>
                    <option value="approved" <?= $status === 'approved' ? 'selected' : '' ?>>تأیید شده</option>
                    <option value="rejected" <?= $status === 'rejected' ? 'selected' : '' ?>>رد شده</option>
                </select>
            </div>

            <button type="submit" class="btn btn-primary">
                <i class="material-icons">search</i>
                فیلتر
            </button>

            <?php if ($status): ?>
            <a href="<?= url('/admin/manual-deposits') ?>" class="btn btn-outline">
                <i class="material-icons">clear</i>
                حذف فیلتر
            </a>
            <?php endif; ?>
        </form>
    </div>

    <!-- جدول -->
    <div class="table-card">
        <?php if (empty($deposits)): ?>
        <div class="empty-state">
            <i class="material-icons">account_balance</i>
            <h3>واریزی یافت نشد</h3>
            <p>هیچ درخواست واریز دستی وجود ندارد</p>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>کاربر</th>
                        <th>مبلغ</th>
                        <th>کارت مبدا</th>
                        <th>شماره پیگیری</th>
                        <th>تاریخ واریز</th>
                        <th>ساعت</th>
                        <th>وضعیت</th>
                        <th>عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($deposits as $deposit): ?>
                    <tr>
                        <td>
                            <div class="user-info">
                                <strong><?= e($deposit->full_name ?? 'نامشخص') ?></strong>
                                <small><?= e($deposit->email ?? '') ?></small>
                                <?php if (in_array((int)($deposit->user_id ?? 0), $boostedUserIds ?? [], true)): ?>
                                  <span class="status-badge pending" title="این واریزی با بوستِ پشتیبانی به صدر صف آمده است (FIX-X117)">بوست فعال</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <span class="amount-badge">
                                <?= fa_number(number_format($deposit->amount)) ?> تومان
                            </span>
                        </td>
                        <td>
                            <?php if (!empty($deposit->card_number_masked)): ?>
                            <code class="card-number">
                                <?= e($deposit->card_number_masked) ?>
                            </code>
                            <?php else: ?>
                            <code class="card-number">—</code>
                            <?php endif; ?>
                            <small class="bank-name"><?= e($deposit->bank_name ?? '') ?></small>
                        </td>
                        <td>
                            <code class="tracking-code"><?= e($deposit->tracking_code) ?></code>
                        </td>
                        <td>
                            <span class="date-badge"><?php // FIX-X223 (راند 59): جدول manual_deposits ستون deposit_date ندارد — زمان واقعی ثبت درخواست = created_at (ایسوی #25/#49) ?><?= to_jalali($deposit->created_at ?? null) ?></span>
                        </td>
                        <td>
                            <span class="time-badge" dir="ltr"><?= e($deposit->created_at ? date('H:i', strtotime($deposit->created_at)) : '—') ?></span>
                        </td>
                        <td>
                            <?php
                            // FIX: vocabulary همگام با enum دیتابیس (pending/approved/rejected)؛
                            // قبلاً «verified» فیلتر می‌شد و هیچ‌وقت رکورد تأییدشده دیده نمی‌شد
                            $statusLabels = [
                                'pending'  => 'در انتظار',
                                'approved' => 'تأیید شده',
                                'rejected' => 'رد شده',
                            ];
                            ?>
                            <span class="status-badge <?= e($deposit->status) ?>">
                                <?= e($statusLabels[$deposit->status] ?? $deposit->status) ?>
                            </span>
                            <?php // FIX-X183 (راند ۴۷): وعدهٔ SLA هر ردیف — الگوی KYC/X165 ?>
                            <?php if (($deposit->sla_remaining_minutes ?? null) !== null): ?>
                                <br><span class="status-badge <?= !empty($deposit->sla_breached) ? 'rejected' : 'pending' ?>" title="وعدهٔ تأیید مُهرشده در لحظهٔ ثبت واریز (FIX-X183)">⏳ <?= fa_number((string)max(0, (int)$deposit->sla_remaining_minutes)) ?> دقیقه تا پایان وعده<?= !empty($deposit->sla_breached) ? ' — شکست ✗' : '' ?></span>
                            <?php elseif (($deposit->sla_response_minutes ?? null) !== null): ?>
                                <br><span class="status-badge <?= ((int)$deposit->sla_response_minutes <= (int)($deposit->sla_promised_minutes ?? 0)) ? 'approved' : 'rejected' ?>" title="زمان واقعی پاسخ در برابر وعدهٔ مُهرشده (FIX-X183)">پاسخ در <?= fa_number((string)max(0, (int)$deposit->sla_response_minutes)) ?> دقیقه <?= ((int)$deposit->sla_response_minutes <= (int)($deposit->sla_promised_minutes ?? 0)) ? '✓' : '✗' ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <a href="<?= url('/admin/manual-deposits/review?id=' . $deposit->id) ?>" 
                                   class="btn-icon" 
                                   title="بررسی جزئیات">
                                    <i class="material-icons">visibility</i>
                                </a>
                                <?php if ($deposit->status === 'pending' || $deposit->status === 'under_review'): ?>
                                <button class="btn-icon success" 
                                        data-click="verifyDeposit" data-args="<?= e($deposit->id) ?>" 
                                        title="تأیید">
                                    <i class="material-icons">check_circle</i>
                                </button>
                                <button class="btn-icon danger" 
                                        data-click="showRejectModal" data-args="<?= e($deposit->id) ?>" 
                                        title="رد">
                                    <i class="material-icons">cancel</i>
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination — FIX-R28B: pager دست‌ساز div.pagination (پنجرهٔ ±۲، فیلتر status با چسباندن خام
             رشته) حذف شد → partial مشترک (پنجرهٔ ±۳ + اول/آخر + ارقام فارسی). همان منطق قدیمی «فقط مقدار
             truthy» ($status ? ...) با array_filter بازسازی شد؛ status با http_build_query (query-encoded)
             در $pageUrl کلوژر حفظ می‌شود — هم‌قرارداد RAW خروجی partial. -->
        <?php
        $totalPages = (int)($totalPages ?? 1);
        if ($totalPages > 1):
            $pgFilters = array_filter(['status' => $status ?? null]);
            $pageUrl   = static function (int $i) use ($pgFilters): string {
                return url('/admin/manual-deposits') . '?' . http_build_query(array_merge($pgFilters, ['page' => $i]));
            };
        ?>
        <?php include view_path('partials.pagination'); ?>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- مودال رد واریز -->
<div class="modal" id="rejectModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3>رد واریز دستی</h3>
            <button class="modal-close" data-click="closeRejectModal">
                <i class="material-icons">close</i>
            </button>
        </div>
        <form id="rejectForm">
            <?= csrf_field() ?>
            <input type="hidden" id="reject_deposit_id" name="deposit_id">
            
            <div class="modal-body">
                <div class="form-group">
                    <label for="rejection_reason">دلیل رد: <span class="required">*</span></label>
                    <textarea id="rejection_reason" 
                              name="rejection_reason" 
                              class="form-control" 
                              rows="4"
                              placeholder="لطفاً دلیل رد واریز را به صورت واضح توضیح دهید..."
                              required></textarea>
                    <small class="form-text">این پیام به کاربر نمایش داده می‌شود</small>
                </div>

                <div class="common-reasons">
                    <strong>دلایل متداول:</strong>
                    <button type="button" class="reason-btn" data-click="setReason" data-args="شماره پیگیری نامعتبر است">
                        شماره پیگیری نادرست
                    </button>
                    <button type="button" class="reason-btn" data-click="setReason" data-args="مبلغ واریزی با مبلغ ثبت شده مطابقت ندارد">
                        عدم تطابق مبلغ
                    </button>
                    <button type="button" class="reason-btn" data-click="setReason" data-args="واریز از کارت دیگری انجام شده است">
                        کارت نامتعلق
                    </button>
                    <button type="button" class="reason-btn" data-click="setReason" data-args="اطلاعات ثبت شده صحیح نیست">
                        اطلاعات نادرست
                    </button>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-outline" data-click="closeRejectModal">انصراف</button>
                <button type="submit" class="btn btn-danger">
                    <i class="material-icons">cancel</i>
                    رد واریز
                </button>
            </div>
        </form>
    </div>
</div>



<?php
$content = ob_get_clean();
$scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/deposits.js') . '"></script>';
include view_path('layouts.admin');
?>
