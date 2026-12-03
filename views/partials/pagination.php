<?php
/**
 * Partial: نوار صفحه‌بندی عمومی ادمین (Bootstrap RTL)
 *
 * FIX-M-VIEW-PARTIAL: views/admin/email-queue/index.php این فایل را include می‌کرد
 * ولی views/partials/pagination.php وجود نداشت → صفحه‌بندی صف ایمیل هرگز رندر نمی‌شد.
 *
 * قرارداد متغیرها (همه fail-safe با پیش‌فرض):
 *   $page | $currentPage  شمارهٔ صفحهٔ جاری (۱ مبنا)
 *   $totalPages           تعداد کل صفحات
 *   $pageUrl              اختیاری — callable سازندهٔ URL صفحه (int $i): string؛
 *                         در نبودش، مسیر فعلی + فیلترهای GET (به‌جز page) حفظ می‌شود.
 *
 * FIX-R27B — قرارداد خروجی:
 *   ۱) خروجی callableِ $pageUrl عیناً و بدون escaping (RAW) echo می‌شود → فراخوان موظف است رشتهٔ
 *      query-encoded بدهد (مثل خروجی http_build_query) و base مسیر را خودش بسازد.
 *   ۲) همهٔ اعداد نمایشی این partial (صفحهٔ اول، پنجرهٔ میانی، صفحهٔ آخر) داخلاً از fa_number عبور
 *      می‌کنند → ارقام فارسی یکدست در تمام مصرف‌کننده‌ها.
 *
 * FIX-R28B — ریست state:
 *   ۱) هر include state داخلی خودش را می‌سازد و در پایان unset می‌کند → چند include در یک ویو امن است
 *      (دومی $__pg* یا $pageUrl اولی را به ارث نمی‌برد و fallback تازهٔ خودش را می‌سازد).
 *   ۲) متغیرهای قرارداد مصرف‌شده ($page، $currentPage، $pageUrl) هم در پایان unset می‌شوند — اثبات شده
 *      هیچ مصرف‌کنندهٔ فعلی بعد از include آن‌ها را نمی‌خواند (گزارش 28-b).
 */
$__pgCurrent = (int)($page ?? $currentPage ?? ($_GET['page'] ?? 1));
$__pgTotal   = max(1, (int)($totalPages ?? 1));
if ($__pgCurrent < 1) { $__pgCurrent = 1; }
if ($__pgCurrent > $__pgTotal) { $__pgCurrent = $__pgTotal; }

/* مسیر فعلی بدون query-string — شامل base path (مثل /chortke/admin/email-queue) */
$__pgBase = strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?') ?: '/';

if (!isset($__pgPageUrl) || !is_callable($__pgPageUrl)) {
    $__pgPageUrl = $pageUrl ?? null; // FIX-R24: قرارداد مستند $pageUrl خوانده شود ($__pgPageUrl همچنان fallback است)
}
if (!is_callable($__pgPageUrl)) {
    $__pgPageUrl = static function (int $i) use ($__pgBase): string {
        $__pgQuery = $_GET;
        $__pgQuery['page'] = $i;
        return e($__pgBase . '?' . http_build_query($__pgQuery));
    };
}
?>
<nav class="mt-3 d-flex justify-content-center" aria-label="صفحه‌بندی">
    <ul class="pagination mb-0">
        <li class="page-item <?= $__pgCurrent <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= ($__pgPageUrl)(max(1, $__pgCurrent - 1)) ?>" aria-label="صفحه قبل">&laquo;</a>
        </li>
        <?php
        /* پنجرهٔ لغزندهٔ حداکثر ۷ صفحه دور از صفحهٔ جاری — هم‌روحیهٔ سایر لیست‌های ادمین */
        $__pgFrom = max(1, $__pgCurrent - 3);
        $__pgTo   = min($__pgTotal, $__pgCurrent + 3);
        if ($__pgFrom > 1): ?>
            <li class="page-item"><a class="page-link" href="<?= ($__pgPageUrl)(1) ?>"><?= e(fa_number('1')) ?></a></li>
            <?php if ($__pgFrom > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
        <?php endif; ?>
        <?php for ($__pgI = $__pgFrom; $__pgI <= $__pgTo; $__pgI++): ?>
        <li class="page-item <?= $__pgI === $__pgCurrent ? 'active' : '' ?>" <?= $__pgI === $__pgCurrent ? 'aria-current="page"' : '' ?>>
            <a class="page-link" href="<?= ($__pgPageUrl)($__pgI) ?>"><?= e(fa_number((string)$__pgI)) ?></a>
        </li>
        <?php endfor; ?>
        <?php if ($__pgTo < $__pgTotal): ?>
            <?php if ($__pgTo < $__pgTotal - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
            <li class="page-item"><a class="page-link" href="<?= ($__pgPageUrl)($__pgTotal) ?>"><?= e(fa_number((string)$__pgTotal)) ?></a></li>
        <?php endif; ?>
        <li class="page-item <?= $__pgCurrent >= $__pgTotal ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= ($__pgPageUrl)(min($__pgTotal, $__pgCurrent + 1)) ?>" aria-label="صفحه بعد">&raquo;</a>
        </li>
    </ul>
</nav>
<?php
/* FIX-R28B: ریست کامل state بعد از هر include (تحقق وعدهٔ docblock بالا):
 *   - متغیرهای داخلی $__pg* → دوباره‌include در یک ویو، state قبلی را به ارث نمی‌برد؛
 *   - متغیرهای قرارداد مصرف‌شده ($page، $currentPage، $pageUrl) → فراخوانی نباید بعد از include
 *     به آن‌ها تکیه کند (تک‌include در هر ۲۰ مصرف‌کنندهٔ فعلی — اثبات grep در گزارش 28-b). */
unset($__pgCurrent, $__pgTotal, $__pgBase, $__pgPageUrl, $__pgQuery, $__pgFrom, $__pgTo, $__pgI, $page, $currentPage, $pageUrl);
?>
