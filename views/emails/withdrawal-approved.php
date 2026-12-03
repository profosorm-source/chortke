<!DOCTYPE html>
<html dir="rtl" lang="fa">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>✅ برداشت شما تأیید شد</title>
</head>
<body style="margin:0;padding:24px 12px;background:#F3F5F7;direction:rtl;font-family:'Vazirmatn',Tahoma,Arial,sans-serif">
    <?php include __DIR__ . "/_header.php"; ?>

    <h1 style="margin:0 0 6px;font-size:19px;color:#181A20;font-weight:800">✅ برداشت شما تأیید شد</h1>
    <p style="margin:0 0 22px;font-size:14px;color:#5E6673;line-height:2">
        درخواست برداشت شما با موفقیت پردازش و مبلغ به حساب شما واریز شد.
    </p>

    <!-- کارت مبلغ -->
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#FFF9E6;border:1px solid #FCD535;border-radius:12px;margin-bottom:22px">
        <tr>
            <td style="padding:20px 24px;text-align:center;direction:rtl">
                <div style="font-size:12px;color:#8A7410;margin-bottom:6px">مبلغ برداشت‌شده</div>
                <div style="font-size:28px;font-weight:800;color:#181A20"><?= e($amount ?? '—') ?> <?= e(($currency ?? '') === 'usdt' ? 'USDT' : 'تومان') ?></div>
            </td>
        </tr>
    </table>

    <!-- جدول جزئیات -->
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #EAECEF;border-radius:12px;overflow:hidden;margin-bottom:22px;font-size:13.5px">
        <tr>
            <td style="padding:12px 18px;background:#F8F9FA;color:#5E6673;width:38%;border-bottom:1px solid #EAECEF">تاریخ پردازش:</td>
            <td style="padding:12px 18px;color:#181A20;font-weight:600;border-bottom:1px solid #EAECEF"><?= e($date ?? to_jalali(date('Y-m-d'))) ?></td>
        </tr>
        <tr>
            <td style="padding:12px 18px;background:#F8F9FA;color:#5E6673">وضعیت:</td>
            <td style="padding:12px 18px"><span style="background:rgba(14,203,129,.12);color:#0ECB81;font-size:12px;font-weight:700;padding:4px 12px;border-radius:6px">تأیید و واریز شده</span></td>
        </tr>
    </table>

    <p style="margin:0 0 24px;font-size:14px;color:#5E6673;line-height:2">
        معمولاً وجه ظرف ۱ تا ۳ روز کاری به حساب بانکی شما واریز می‌شود.
        در صورت عدم دریافت، با پشتیبانی تماس بگیرید.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px">
        <tr><td style="background:#FCD535;border-radius:10px">
            <a href="<?= e($wallet_url ?? url('/wallet')) ?>" style="display:inline-block;padding:14px 44px;font-size:15px;font-weight:800;color:#000000;text-decoration:none;font-family:'Vazirmatn',Tahoma,sans-serif">مشاهده کیف پول</a>
        </td></tr>
    </table>

    <?php include __DIR__ . "/_footer.php"; ?>
</body>
</html>
