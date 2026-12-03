<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;

class MockPaymentGateway implements PaymentGatewayInterface
{
    public function createPayment(string $amount, string $description, string $callbackUrl, array $options = []): array
    {
        return [
            'success' => true,
            'authority' => 'MOCK_AUTH_' . uniqid(),
            'url' => 'https://mock.payment/pay',
            'message' => 'Mock Payment Created'
        ];
    }

    public function verifyPayment(string $authority, string $amount): array
    {
        return [
            'success' => true,
            'ref_id' => 'MOCK_REF_' . uniqid(),
            'amount' => $amount,
            'message' => 'Mock Payment Verified'
        ];
    }

    public function refundPayment(string $authority): array
    {
        return [
            'success' => true,
            'message' => 'Mock Refund Success'
        ];
    }

    public function verifyCallback(array $callbackData): bool
    {
        // FIX-R36-W3 (F-A1-10): متد قبلی «مرده-معیوب» بود — گاردِ production-empty-secret
        // داشت اما با secret کانفیگ‌شده بدون هیچ بررسی امضایی true برمی‌گرداند.
        // اکنون سمانتیک BasePaymentGateway::verifyCallback بازتولید شده (S4-H5/H-07):
        //  ۱) گیت امضا فقط وقتی «منتظرِ امضا» هستیم که payload خودش ادعای امضا دارد؛
        //     callback بدون امضا مثل درگاه‌های بدون-امضا پذیرفته می‌شود — صحتش در
        //     PaymentCommandService با nonce (H-06) + verifyPayment سمت‌سرور + integrity
        //     تأمین می‌شود؛
        //  ۲) با ادعای امضا، HMAC-SHA256 با همان قراردادِ payloadِ بیس
        //     (authority|status|amount) با hash_equals راستی‌آزمایی می‌شود؛
        //  ۳) گاردِ fail-closed پروداکشن (secret خالی/غیرمتنی ⇒ RuntimeException) حفظ شد.
        // سکرت از config/webhook.php می‌آید (env WEBHOOK_SECRET — همان منبع قبلی)،
        // نه خواندن مستقیم env در سرویس.
        $secret = config('webhook.secret');
        $secret = is_string($secret) ? $secret : '';

        if (empty($secret) && (env('APP_ENV') === 'production')) {
            throw new \RuntimeException("WEBHOOK_SECRET is empty for mock gateway callback verification.");
        }

        $signatureRaw = $callbackData['signature'] ?? $callbackData['sign'] ?? '';
        $signature = is_scalar($signatureRaw) ? (string) $signatureRaw : '';
        if ($signature === '') {
            return true; // بدون ادعای امضا — گیت‌های سراسری داخل callback فعال می‌مانند
        }

        if ($secret === '') {
            return false; // ادعای امضا بدون سکرت قابل‌استفاده → رد
        }

        $payload = [];
        if (isset($callbackData['Authority'])) {
            $payload[] = $callbackData['Authority'];
        } elseif (isset($callbackData['authority'])) {
            $payload[] = $callbackData['authority'];
        }

        if (isset($callbackData['Status'])) {
            $payload[] = $callbackData['Status'];
        } elseif (isset($callbackData['status'])) {
            $payload[] = $callbackData['status'];
        }

        if (isset($callbackData['amount'])) {
            $payload[] = is_scalar($callbackData['amount']) ? (string) $callbackData['amount'] : '';
        } elseif (isset($callbackData['Amount'])) {
            $payload[] = is_scalar($callbackData['Amount']) ? (string) $callbackData['Amount'] : '';
        }

        return hash_equals(hash_hmac('sha256', implode('|', $payload), $secret), $signature);
    }

    public function getName(): string { return 'mock'; }
    public function getGatewayName(): string { return 'mock'; }
    public function isActive(): bool { return true; }
}
