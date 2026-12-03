<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>❌ احراز هویت رد شد</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">❌ احراز هویت رد شد</h1>
    <p style="margin:0 0 22px;font-size:14px;color:#5E6673;line-height:2">
        سلام <b style="color:#181A20"><?= e($name ?? 'کاربر گرامی') ?></b>،
        متأسفانه مدارک احراز هویت شما پس از بررسی توسط تیم ما تأیید نشد.
    </p>

    <?php if (!empty($reason)): ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:rgba(246,70,93,.08);border:1px solid rgba(246,70,93,.3);border-radius:10px;margin-bottom:22px">
        <tr><td style="padding:14px 18px">
            <div style="margin:0 0 6px;font-size:13px;color:#F6465D;font-weight:800">دلیل رد:</div>
            <div style="font-size:13.5px;color:#F6465D;line-height:2"><?= nl2br(e($reason)) ?></div>
        </td></tr>
    </table>
    <?php endif; ?>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:22px">
        <tr><td style="padding:14px 18px">
            <h3 style="margin:0 0 10px;font-size:15px;color:#181A20;font-weight:800">📋 برای احراز هویت مجدد:</h3>
            <ul style="margin:0;padding-inline-start:18px;font-size:13.5px;color:#5E6673;line-height:2.2">
                <li>تصویر کارت ملی باید واضح و خوانا باشد</li>
                <li>سلفی با کارت ملی در دست باید به وضوح چهره را نشان دهد</li>
                <li>اطمینان حاصل کنید نور کافی وجود دارد</li>
                <li>اطلاعات وارد‌شده با مدارک تطابق داشته باشد</li>
            </ul>
        </td></tr>
    </table>

    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        می‌توانید مدارک اصلاح‌شده را مجدداً ارسال کنید. در صورت نیاز به راهنمایی، با پشتیبانی تماس بگیرید.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($kyc_url ?? url('/kyc')) ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">ارسال مجدد مدارک</a>
        </td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
