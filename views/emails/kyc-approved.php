<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>✅ احراز هویت تأیید شد</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">✅ احراز هویت تأیید شد</h1>
    <p style="margin:0 0 22px;font-size:14px;color:#5E6673;line-height:2">
        سلام <b style="color:#181A20"><?= e($name ?? 'کاربر گرامی') ?></b>،
        خبر خوب! مدارک احراز هویت شما پس از بررسی توسط تیم ما <b style="color:#181A20">تأیید شد</b>.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:22px">
        <tr><td style="padding:14px 18px">
            <h3 style="margin:0 0 10px;font-size:15px;color:#181A20;font-weight:800">🎉 وضعیت جدید حساب شما:</h3>
            <ul style="margin:0;padding-inline-start:18px;font-size:13.5px;color:#5E6673;line-height:2.2">
                <li>سطح احراز هویت حساب شما ارتقا یافت</li>
                <li>سقف برداشت روزانه شما مطابق سطح جدید افزایش یافت</li>
                <li>دسترسی شما به همهٔ امکانات پلتفرم باز شد</li>
            </ul>
        </td></tr>
    </table>

    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        برای مشاهدهٔ جزئیات سطح حساب و سقف‌های جدید، وارد پنل کاربری خود شوید.
        اگر شما درخواست احراز هویت نداده‌اید، فوراً با پشتیبانی تماس بگیرید.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($kyc_url ?? url('/kyc')) ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">مشاهدهٔ وضعیت احراز هویت</a>
        </td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
