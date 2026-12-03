<?php $title = 'ایجاد دوره قرعه‌کشی';  ob_start(); ?>
<div id="lotteryRoot" data-base="<?= url('/admin/lottery') ?>" data-store="<?= url('/admin/lottery/store') ?>"></div>

<div class="content-header">
    <h4><i class="material-icons">add_circle</i> ایجاد دوره جدید</h4>
    <a href="<?= url('/admin/lottery') ?>" class="btn btn-outline-secondary btn-sm"><i class="material-icons">arrow_back</i> بازگشت</a>
</div>

<div class="card">
    <div class="card-body">
        <!-- FIX-X24: novalidate تا اعتبارسنجی فارسیِ سفارشی (lottery.js) همیشه اجرا شود؛
             پیام‌های native مرورگر بدون کنترل ما هستند و در برخی سناریوها submit را بی‌اثر می‌کردند. -->
        <form id="roundForm" novalidate>
  <input type="hidden" name="_csrf_token" value="<?= csrf_token() ?>">
            <div class="form-row">
                <div class="form-group col-md-6">
                    <label>عنوان دوره <span class="text-danger">*</span></label>
                    <input type="text" name="title" class="form-control" required placeholder="مثال: قرعه‌کشی هفته اول تیر">
                </div>
                <div class="form-group col-md-3">
                    <label>نوع</label>
                    <select name="type" class="form-control">
                        <option value="weekly">هفتگی</option>
                        <option value="monthly">ماهانه</option>
                    </select>
                </div>
                <div class="form-group col-md-3">
                    <label>مدت (روز)</label>
                    <input type="number" name="duration_days" class="form-control" value="7" min="1" max="31">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group col-md-3">
                    <label>هزینه ورود <span class="text-danger">*</span></label>
                    <!-- FIX-X24b: پیش‌فرض 0 دورهٔ مرده می‌ساخت (شرکت با بلیط ۰ رد می‌شود) -->
                    <input type="number" name="entry_fee" class="form-control" value="10000" min="1" step="0.01" required>
                </div>
                <div class="form-group col-md-3">
                    <label>ارز</label>
                    <select name="currency" class="form-control">
                        <option value="irt">تومان</option>
                        <option value="usdt">تتر</option>
                    </select>
                </div>
                <div class="form-group col-md-3">
                    <label>مبلغ جایزه <span class="text-danger">*</span></label>
                    <input type="number" name="prize_amount" class="form-control" min="0" step="0.01" required>
                </div>
                <div class="form-group col-md-3">
                    <label>توضیح جایزه</label>
                    <!-- FIX-CYB (بچ تومان): مثالِ توضیح جایزه با ارز فعال دورهٔ جدید (currency_mode) -->
                    <input type="text" name="prize_description" class="form-control" placeholder="مثال: 500 <?= function_exists('currency_label') ? currency_label() : 'تومان' ?> نقدی">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group col-md-6">
                    <label>تاریخ شروع <span class="text-danger">*</span></label>
                    <input type="datetime-local" name="start_date" class="form-control" required>
                </div>
                <div class="form-group col-md-6">
                    <label>تاریخ پایان <span class="text-danger">*</span></label>
                    <input type="datetime-local" name="end_date" class="form-control" required>
                </div>
            </div>
            <small class="form-text text-muted mb-2">
                <i class="material-icons" style="vertical-align:middle;font-size:14px;">info</i>
                اگر تاریخ‌ها را خالی بگذارید، شروع (یک ساعت بعد) و پایان (بر اساس «مدت») به‌صورت خودکار پر می‌شوند.
            </small>
            <button type="submit" class="btn btn-primary" id="submitBtn">
                <i class="material-icons">save</i> ایجاد دوره
            </button>
        </form>
    </div>
</div>



<?php $content = ob_get_clean(); $scripts = ($scripts ?? '') . '<script nonce="' . e(csp_nonce()) . '" src="' . asset('assets/js/admin/lottery.js') . '"></script>';
include view_path('layouts.admin'); ?>
