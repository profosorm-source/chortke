<?php
/**
 * Tickets Configuration
 *
 * 🛡️ FIX-S30-19 (R77): id دسته‌هایی که تیکتشان «خودکار» اولویت high می‌گیرد
 * (triage پیش‌فرض). قبلاً [1,2,3,4] داخل سرویس هاردکد بود. urgent هرگز
 * خودکار اعمال نمی‌شود — فقط ادمین (updatePriority) تعیینش می‌کند.
 */
return [
    'auto_high_category_ids' => [1, 2, 3, 4],
];
