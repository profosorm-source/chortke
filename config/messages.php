<?php

declare(strict_types=1);

/**
 * پیکربندی پیام‌های یکپارچه و استاندارد فارسی پروژه چرتکه (Chortke Platform Messages Config)
 */
return [
    'auth' => [
        'expired'      => 'نشست شما منقضی شد. لطفاً دوباره وارد شوید.',
        'unauthorized' => 'احراز هویت لازم است.',
    ], /* 🛡️ FIX-S30-43 (R78): auth.required مرده — حذف شد */
    'permission' => [
        'forbidden' => 'شما دسترسی لازم برای انجام این عملیات را ندارید.',
        'unauthorized' => 'دسترسی غیرمجاز',
    ],
    'security' => [
        /* 🛡️ FIX-S30-43 (R78): csrf_invalid و rate_limited مرده بودند — حذف شدند */
        'suspicious'   => 'فعالیت مشکوکی از حساب شما شناسایی شد.',
        'high_risk'    => 'به دلیل ریسک بالا، دسترسی شما موقتاً محدود شد.',
        'challenge_2fa'=> 'به دلیل ریسک امنیتی، لطفا تایید دو مرحله ای را تکمیل کنید.',
    ],
    /* 🛡️ FIX-S30-43 (R78): maintenance.active و validation.failed مرده بودند (بدون
       مصرف‌کننده) — حذف شدند. */
];
