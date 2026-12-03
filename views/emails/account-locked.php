<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>هشدار امنیتی</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">حساب شما موقتاً قفل شد</h1>
    <p style="margin:0 0 16px;font-size:14px;color:#5E6673;line-height:2">
        سلام <b style="color:#181A20"><?= e($name ?? 'کاربر گرامی') ?></b>،
        به دلیل تلاش‌های ناموفق مکرر برای ورود به حساب شما، حساب کاربری‌تان
        <b style="color:#181A20">به‌صورت موقت قفل</b> شد. این اقدام برای محافظت از حساب شماست.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:22px">
        <tr><td style="padding:14px 18px">
            <div style="margin:0 0 8px;font-size:13.5px;color:#181A20;font-weight:800">جزئیات رویداد:</div>
            <ul style="margin:0;padding-inline-start:18px;font-size:13.5px;color:#5E6673;line-height:2.2">
                <li>زمان: <?= e($time ?? '') ?></li>
                <li>آدرس IP: <span dir="ltr"><?= e($ip ?? 'نامشخص') ?></span></li>
            </ul>
        </td></tr>
    </table>

    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        می‌توانید پس از گذشت مدت قفل موقت، دوباره با رمز عبور صحیح وارد شوید
        یا از گزینه «بازیابی رمز عبور» استفاده کنید.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($security_url ?? url('/settings/security')) ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">بررسی امنیت حساب</a>
        </td></tr>
    </table>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:rgba(246,70,93,.08);border:1px solid rgba(246,70,93,.3);border-radius:10px;margin-bottom:8px">
        <tr><td style="padding:12px 18px;font-size:12.5px;color:#F6465D;line-height:2">⚠️ <b>اگر شما نبودید:</b> اگر این تلاش ورود را شما انجام نداده‌اید، فوراً رمز عبور خود را تغییر دهید و ورود دومرحله‌ای (2FA) را فعال کنید.</td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
