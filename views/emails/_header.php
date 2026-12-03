<?php
/**
 * Email Header Partial — اسکلت مصوب Round 24 (پالت چرتکه: مشکی #0B0E11 / طلایی #FCD535 / سفید #EAECEF)
 * ساختار جدول‌محور + استایل کامل inline + dir=rtl (سازگار Gmail/Outlook/موبایل)
 * این partial هدر مشکی (لوگو + زیرعنوان + چیپ تاریخ)، نوار طلایی ۴px را رندر و سلول بدنه را باز می‌کند؛
 * سلول بدنه و جدول کل در _footer.php بسته می‌شود.
 * FIX R24 (P1): کلاس‌های قدیمی (.container/.content/…) که هیچ‌جا تعریف نشده بودند حذف شدند.
 */
$__siteName = setting('site_name', 'چرتکه');
$__siteUrl  = url('/');
$__dateChip = to_jalali(date('Y-m-d'), 'Y/m/d');
?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;margin:0 auto;background:#FFFFFF;border-radius:14px;overflow:hidden;box-shadow:0 4px 24px rgba(16,24,40,.08);font-family:'Vazirmatn',Tahoma,Arial,sans-serif;direction:rtl">
    <!-- هدر مشکی -->
    <tr>
        <td style="background:#0B0E11;padding:22px 32px;direction:rtl;text-align:right">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td style="text-align:right">
                        <a href="<?= e($__siteUrl) ?>" style="text-decoration:none;"><span style="font-size:22px;font-weight:800;color:#FCD535;letter-spacing:.5px"><?= e($__siteName) ?></span></a>
                        <span style="font-size:11px;color:#848E9C;display:block;margin-top:2px">پلتفرم سرمایه‌گذاری و درآمد</span>
                    </td>
                    <td style="text-align:left;vertical-align:top">
                        <span style="display:inline-block;background:#1E2329;color:#EAECEF;font-size:11px;padding:5px 12px;border-radius:99px"><?= e($__dateChip) ?></span>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
    <!-- نوار وضعیت طلایی -->
    <tr><td style="background:#FCD535;height:4px;line-height:4px;font-size:0">&nbsp;</td></tr>
    <!-- بدنه (بسته‌شدن در _footer.php) -->
    <tr>
        <td style="padding:32px 32px 8px;direction:rtl;text-align:right;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
