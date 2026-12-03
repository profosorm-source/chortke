<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تأیید ایمیل</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">تأیید ایمیل</h1>
    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        سلام <b style="color:#181A20"><?= e($name ?? 'کاربر گرامی') ?></b>! 👋
        از اینکه به جمع چرتکه پیوستید خوشحالیم 🎉
        برای فعال‌سازی حساب کاربری خود، از یکی از دو روش زیر استفاده کنید:
    </p>

    <!-- روش اول: دکمه لینک -->
    <p style="margin:0 0 12px;font-size:14px;color:#181A20;font-weight:800">روش اول — کلیک روی دکمه:</p>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($verify_url ?? '') ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">✅ تأیید ایمیل</a>
        </td></tr>
    </table>

    <p style="margin:0 0 24px;text-align:center;font-size:13px;color:#B7BEC6">یا</p>

    <!-- روش دوم: کد ۶ رقمی -->
    <p style="margin:0 0 12px;font-size:14px;color:#181A20;font-weight:800">روش دوم — وارد کردن کد:</p>
    <p style="margin:0 0 14px;font-size:13px;color:#5E6673;line-height:2">اگر دکمه بالا کار نکرد، این کد را در صفحه تأیید ایمیل وارد کنید:</p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom:22px">
        <tr>
            <td style="text-align:center;padding-bottom:10px;font-size:12px;color:#8A7410">کد تأیید شما</td>
        </tr>
        <tr>
            <td style="text-align:center">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto">
                    <tr><td style="background:#0B0E11;border-radius:12px;padding:18px 36px">
                        <span dir="ltr" style="font-size:34px;font-weight:800;color:#FCD535;letter-spacing:14px;font-family:'Courier New',monospace"><?= e($verify_code ?? '') ?></span>
                    </td></tr>
                </table>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 8px;font-size:12px;color:#848E9C">لینک مستقیم:</p>
    <div dir="ltr" style="background:#F8F9FA;border-radius:10px;padding:12px 16px;font-size:12px;color:#5E6673;word-break:break-all;margin-bottom:22px"><?= e($verify_url ?? '') ?></div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:rgba(246,70,93,.08);border:1px solid rgba(246,70,93,.3);border-radius:10px;margin-bottom:8px">
        <tr><td style="padding:12px 18px;font-size:12.5px;color:#F6465D;line-height:2">⚠️ <b>توجه:</b> اگر شما این درخواست را نداده‌اید، این ایمیل را نادیده بگیرید.</td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
