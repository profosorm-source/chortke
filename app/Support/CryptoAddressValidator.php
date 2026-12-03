<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 🛡️ FIX-CH18 + FIX-CH19 (گزارش بخش‌های ۸-۴۰): اعتبارسنج مشترک و کانونیک
 * آدرس کیف پول رمزارزی به تفکیک شبکه.
 *
 * پیشینه: دو قرارداد متناقض در کدبیس بود — CryptoDepositIntent::validateIntentData
 * برای BNB20 الگوی درست EVM (0x + 40 hex) می‌خواست، اما
 * CryptoDepositService::isValidWalletAddress همان الگوی TRC20 (T…) را برای
 * BNB20 هم می‌پذیرفت ⇒ واریز معتبر در مرحلهٔ ثبت رد می‌شد. مسیر برداشت
 * (کاربر + ادمین) اصلاً هیچ validator شبکه‌ای نداشت و آدرس ناسازگار تا
 * مرحلهٔ پرداخت خارجی پیش می‌رفت.
 *
 * این کلاس تنها منبع حقیقت فرمت آدرس است؛ intent، ثبت deposit، گارد
 * درخواست برداشت و تأیید ادمین همه به همین متد وصل می‌شوند.
 */
final class CryptoAddressValidator
{
    /** @var list<string> */
    public const SUPPORTED_NETWORKS = ['TRC20', 'BNB20', 'TON', 'SOL'];

    public static function isValid(string $network, string $address): bool
    {
        $network = strtoupper(trim($network));
        $address = trim($address);
        if ($address === '' || mb_strlen($address) > 190) {
            return false;
        }
        return match ($network) {
            // BNB20 (BEP20/EVM): 0x + 40 hex — الگوی کانونی intent (FIX-CH18)
            'BNB20' => (bool)preg_match('/^0x[a-f0-9]{40}$/i', $address),
            // TRC20 (Tron): Base58 با پیشوند T
            'TRC20' => (bool)preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address),
            // TON: raw workchain:hex یا آدرس friendly base64url
            'TON' => (bool)preg_match('/^(?:0:-?[a-f0-9]{64}|[EU]Q[A-Za-z0-9_-]{46})$/', $address),
            // SOL: Base58 (بدون 0OIl)
            'SOL' => (bool)preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $address),
            default => false,
        };
    }

    /**
     * اعتبارسنجی fail-fast برای مسیر مالی: آدرس ناسازگار با شبکه ⇒ استثنا با
     * پیام گویا (قرارداد یکی‌شده برای وب/API و تأیید ادمین).
     */
    public static function assertValid(string $network, string $address): void
    {
        $network = strtoupper(trim($network));
        if (!in_array($network, self::SUPPORTED_NETWORKS, true)) {
            throw new \App\Exceptions\BusinessException('شبکهٔ انتقال رمزارز معتبر نیست (BNB20، TRC20، TON یا SOL)');
        }
        if (!self::isValid($network, $address)) {
            throw new \App\Exceptions\BusinessException("آدرس کیف پول با شبکهٔ {$network} سازگار نیست");
        }
    }
}
