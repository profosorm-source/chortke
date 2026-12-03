<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>خوش آمدید! 🎉</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">خوش آمدید! 🎉</h1>
    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        سلام <b style="color:#181A20"><?= e($name ?? $email ?? 'کاربر گرامی') ?></b>!
        از اینکه به خانواده چرتکه پیوستید خوشحالیم! حساب کاربری شما با موفقیت ایجاد شد.
    </p>

    <h3 style="margin:0 0 14px;font-size:15px;color:#181A20;font-weight:800">چه کارهایی می‌توانید انجام دهید؟</h3>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:10px">
        <tr><td style="padding:14px 18px;font-size:13.5px;color:#5E6673;line-height:2"><b style="color:#181A20">💼 انجام تسک‌ها</b><br>با انجام تسک‌های ساده درآمد کسب کنید</td></tr>
    </table>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:10px">
        <!-- 🛡️ FIX-T29-14c (دور ۱۱ — سند T29-14): متن قبلی وعدهٔ بازدهیِ تضمینیِ
             دوره‌ای بود (ریسک حقوقی)؛ شرح واقعی بدون وعدهٔ بازدهی. -->
        <tr><td style="padding:14px 18px;font-size:13.5px;color:#5E6673;line-height:2"><b style="color:#181A20">📈 سرمایه‌گذاری</b><br>مشاهدهٔ طرح‌های سرمایه‌گذاری و شرایط دقیق هر طرح در پنل شما</td></tr>
    </table>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:10px">
        <tr><td style="padding:14px 18px;font-size:13.5px;color:#5E6673;line-height:2"><b style="color:#181A20">🎲 قرعه‌کشی روزانه</b><br>شانس برنده شدن جوایز نقدی</td></tr>
    </table>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F8F9FA;border-radius:10px;margin-bottom:24px">
        <tr><td style="padding:14px 18px;font-size:13.5px;color:#5E6673;line-height:2"><b style="color:#181A20">👥 دعوت دوستان</b><br>از معرفی دوستان کمیسیون دریافت کنید</td></tr>
    </table>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= url('dashboard') ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">شروع کنید</a>
        </td></tr>
    </table>

    <p style="margin:0 0 8px;font-size:14px;color:#5E6673;line-height:2"><b style="color:#181A20">کد معرف شما:</b> <?= e($referral_code ?? '') ?></p>

    <p dir="ltr" style="margin:0 0 8px;font-size:12px;color:#848E9C;line-height:1.9;text-align:left;word-break:break-all">
        <?= e(url('register?ref=' . ($referral_code ?? ''))) ?>
    </p>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
