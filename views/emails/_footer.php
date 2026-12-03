<?php
/**
 * Email Footer Partial — اسکلت مصوب Round 24
 * سلول بدنهٔ بازشده در _header.php را می‌بندد و فوتر (خط قرمز امنیتی + لینک‌های طلایی + کپی‌رایت) را رندر می‌کند.
 */
$__siteName = setting('site_name', 'چرتکه');
$__siteUrl  = url('/');
$__year     = to_jalali(date('Y-m-d'), 'Y');
?>
        </td>
    </tr>
    <!-- فوتر -->
    <tr>
        <td style="padding:24px 32px 28px;border-top:1px solid #EAECEF;direction:rtl;text-align:right">
            <p style="margin:0 0 10px;font-size:12px;color:#F6465D;line-height:2">🔒 هرگز رمز عبور یا کد تأیید خود را با هیچ‌کس — حتی پشتیبانی <?= e($__siteName) ?> — به اشتراک نگذارید.</p>
            <p style="margin:0 0 14px;font-size:12px;color:#848E9C;line-height:2">
                <a href="<?= e(url('/contact')) ?>" style="color:#F0B90B;text-decoration:none">پشتیبانی</a> &nbsp;·&nbsp;
                <a href="<?= e(url('/help')) ?>" style="color:#F0B90B;text-decoration:none">راهنما</a> &nbsp;·&nbsp;
                <a href="<?= e($__siteUrl) ?>" style="color:#F0B90B;text-decoration:none">وب‌سایت</a>
            </p>
            <p style="margin:0;font-size:11px;color:#B7BEC6;line-height:1.9">این ایمیل به‌صورت خودکار ارسال شده است — لطفاً پاسخ ندهید.<br>&copy; <?= $__year ?> <?= e($__siteName) ?> · تمامی حقوق محفوظ است</p>
        </td>
    </tr>
</table>
