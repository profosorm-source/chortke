<?php
/**
 * 🛡️ FIX-BUGREPORT-WIDGET: ویجت شناور گزارش باگ — نسخه‌ی متصل و زنده.
 *
 * ویجت قدیمی (نسخه‌ی قبل از پاک‌سازی) هیچ‌جا include نمی‌شد، JS همراهش
 * placeholder خالی بود و دسته‌بندی‌هایش با ولیدیتور سرور (CreateBugReportRequest)
 * هم‌خوان نبود. این نسخه مستقیماً به POST /bug-reports/store وصل است:
 *   - دسته‌بندی‌ها دقیقاً وایت‌لیست ولیدیتور: ui / functional / performance / security / other
 *   - توضیحات: حداقل ۱۰ و حداکثر ۵۰۰۰ کاراکتر (شمارنده نمایش داده می‌شود)
 *   - اسکرین‌شات اختیاری: jpg/jpeg/png تا ۵ مگابایت (محدودیت سمت سرور)
 *   - page_url / page_title / screen_resolution / device_fingerprint خودکار جمع می‌شوند
 *   - CSRF از متا-تگ + ارسال multipart با fetch
 *
 * استفاده: فقط در layouts/user.php قبل از theme-fab قرار گرفته است.
 * وابستگی JS: public/assets/js/views/bugreportwidget.js (با nonce لود می‌شود).
 */
if (!isset($isLoggedIn) || !$isLoggedIn) {
    return; // فقط کاربران واردشده؛ کنترلر هم requireAuth دارد
}
?>
<!-- دکمه شناور گزارش مشکل (بالای دکمه تم، گوشه چپ پایین) -->
<button type="button" id="bugReportFab" class="bug-fab" title="گزارش مشکل"
        aria-label="گزارش مشکل فنی" aria-haspopup="dialog">
    <span class="material-icons" aria-hidden="true">bug_report</span>
</button>

<!-- مودال گزارش مشکل -->
<div class="modal fade" id="bugReportModal" tabindex="-1" aria-labelledby="bugReportModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title" id="bugReportModalTitle">
                    <span class="material-icons me-1 align-middle" aria-hidden="true">bug_report</span>
                    گزارش مشکل
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <!-- وضعیت موفق -->
                <div id="bugReportSuccess" class="d-none text-center py-4">
                    <span class="material-icons text-success" style="font-size:56px">check_circle</span>
                    <h5 class="mt-3 text-success">گزارش ثبت شد!</h5>
                    <p class="text-muted mb-3">از همکاری شما متشکریم. تیم فنی بررسی خواهد کرد.</p>
                    <p class="small text-muted mb-0">پیگیری: <a href="<?= url('/bug-reports') ?>">گزارش‌های من</a></p>
                </div>

                <!-- فرم گزارش -->
                <form id="bugReportForm" novalidate>
                    <input type="hidden" id="bug_page_url" value="">
                    <input type="hidden" id="bug_page_title" value="">
                    <input type="hidden" id="bug_screen_resolution" value="">
                    <input type="hidden" id="bug_device_fingerprint" value="">

                    <div class="mb-3">
                        <label class="form-label fw-bold" for="bug_category">
                            دسته‌بندی مشکل
                        </label>
                        <select id="bug_category" class="form-select">
                            <!-- دقیقاً وایت‌لیست CreateBugReportRequest -->
                            <option value="other">سایر</option>
                            <option value="ui">مشکل ظاهری (UI)</option>
                            <option value="functional">مشکل عملکردی</option>
                            <option value="performance">مشکل سرعت</option>
                            <option value="security">مشکل امنیتی</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold" for="bug_description">
                            توضیحات مشکل <span class="text-danger">*</span>
                        </label>
                        <textarea id="bug_description" class="form-control" rows="4"
                                  placeholder="لطفاً مشکل را با جزئیات توضیح دهید (حداقل ۱۰ کاراکتر)..."></textarea>
                        <div class="d-flex justify-content-between mt-1">
                            <small class="text-muted">حداقل ۱۰ کاراکتر</small>
                            <small class="text-muted"><span id="bug_char_count">0</span>/5000</small>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label fw-bold" for="bug_screenshot">اسکرین‌شات (اختیاری)</label>
                        <input type="file" id="bug_screenshot" class="form-control" accept="image/jpeg,image/png">
                        <small class="text-muted">حداکثر ۵ مگابایت — فقط JPG / PNG</small>
                    </div>

                    <div class="alert alert-info py-2 mt-3 mb-0">
                        <span class="material-icons me-1 align-middle" style="font-size:18px" aria-hidden="true">info</span>
                        اطلاعات صفحه (آدرس، عنوان، رزولوشن) به‌صورت خودکار برای تسهیل بررسی ضمیمه می‌شود.
                        ارسال‌های بی‌مورد محدودیت نرخ دارند.
                    </div>

                    <div id="bug_error" class="alert alert-danger py-2 mt-3 d-none" role="alert"></div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">انصراف</button>
                <button type="button" class="btn btn-sm btn-warning" id="bugReportSubmitBtn">
                    <span class="material-icons me-1 align-middle" style="font-size:16px" aria-hidden="true">send</span>
                    ارسال گزارش
                </button>
            </div>
        </div>
    </div>
</div>
