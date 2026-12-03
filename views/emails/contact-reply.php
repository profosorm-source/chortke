<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>💬 پاسخ به پیام شما — تماس با چرتکه</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">💬 پاسخ به پیام شما</h1>
    <p style="margin:0 0 22px;font-size:14px;color:#5E6673;line-height:2">
        سلام <b style="color:#181A20"><?= e($name ?? 'کاربر گرامی') ?></b>،
        تیم پشتیبانی چرتکه به پیام شما از فرم «تماس با ما» پاسخ داد.
    </p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:14px">
        <tr><td style="padding:14px 18px;font-size:13.5px;color:#5E6673;line-height:2">
            <b style="color:#181A20">موضوع پیام:</b> <?= e($contact_subject ?? '—') ?>
            <?php if (!empty($contact_id)): ?>
            <br><b style="color:#181A20">شماره پیام:</b> #<?= (int)$contact_id ?>
            <?php endif; ?>
        </td></tr>
    </table>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border:1px solid #EAECEF;border-radius:10px;margin-bottom:22px">
        <tr><td style="padding:14px 18px">
            <div style="margin:0 0 6px;font-size:13px;color:#181A20;font-weight:800">پاسخ پشتیبانی:</div>
            <div style="font-size:13.5px;color:#5E6673;line-height:2"><?= e($reply_text ?? '—') ?></div>
        </td></tr>
    </table>

    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        برای پیگیری بیشتر می‌توانید دوباره از فرم «تماس با ما» استفاده کنید.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($contact_url ?? url('/contact')) ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">تماس با ما</a>
        </td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
