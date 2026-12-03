<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>بازیابی رمز عبور</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">بازیابی رمز عبور</h1>
    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        درخواست بازیابی رمز عبور برای حساب شما دریافت شد.
        برای تنظیم رمز عبور جدید، روی دکمه زیر کلیک کنید:
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($reset_url) ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">بازیابی رمز عبور</a>
        </td></tr>
    </table>

    <p style="margin:0 0 22px;font-size:12px;color:#848E9C;line-height:2">
        اگر دکمه کار نکرد، لینک زیر را کپی کرده و در مرورگر باز کنید:
        <br>
        <a dir="ltr" href="<?= e($reset_url) ?>" style="color:#F0B90B;text-decoration:none;word-break:break-all"><?= e($reset_url) ?></a>
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:14px">
        <tr><td style="padding:14px 18px;font-size:12.5px;color:#5E6673;line-height:2">ℹ️ <b style="color:#181A20">نکته:</b> این لینک فقط برای <b style="color:#181A20">۱ ساعت</b> معتبر است.</td></tr>
    </table>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:rgba(246,70,93,.08);border:1px solid rgba(246,70,93,.3);border-radius:10px;margin-bottom:8px">
        <tr><td style="padding:12px 18px;font-size:12.5px;color:#F6465D;line-height:2">⚠️ <b>هشدار امنیتی:</b> اگر شما درخواست بازیابی رمز نداده‌اید، این ایمیل را نادیده بگیرید و فوراً رمز عبور خود را تغییر دهید.</td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
