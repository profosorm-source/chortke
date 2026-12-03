<?php

use App\Services\Notification\NotificationService;

function notify_admins(string $type, string $title, string $message, ?string $url = null, ?array $data = null): int
{
    // 🛡️ FIX-T29-03 (راند ۲ اصلاح بخش ۲۹): انواع حیاتی از ترانزیتِ helper معاف‌اند.
    // این گارد Redis-محور قبل از جاب اجرا می‌شود و اولویت‌بی‌اطلاع است؛ فیکس EV-6
    // فقط «اسکیپ ۶۰ ثانیه‌ای» داخل جاب را برای اولویت high باز کرده بود — یعنی
    // هشدار حیاتیِ یازدهم در دقیقه اینجا بی‌صدا ۰ برمی‌گشت و هرگز به گیت‌های جاب
    // (claim-dedupe، EV-6 و dedupe DB) نمی‌رسید. انواع حیاتی به همان گیت‌های
    // چندلایهٔ داخل جاب سپرده می‌شوند؛ بقیهٔ انواع با سقف ۱۰/دقیقه قبلی می‌مانند.
    if (!app(\App\Services\Notification\NotificationPreferenceService::class)->isCriticalType($type)) {
        $limiter = app(\Core\RateLimiter::class);
        // Throttle to prevent notification flooding
        if (!$limiter->attempt('notify_admins_helper:' . $type, 10, 1)) {
            return 0;
        }
    }

    // Merging URL into data to support the unified sendToAdmins interface
    $data = is_array($data) ? $data : [];
    if ($url !== null) {
        $data['action_url'] = $url;
    }

    $service = app(NotificationService::class);
    return $service->sendToAdmins($type, $title, $message, $data);
}

function unread_notifications_count(?int $userId = null): int
{
    $userId = $userId ?? user_id();
    if (!$userId) return 0;
    
    return app(NotificationService::class)->getUnreadCount($userId);
}

if (!function_exists('notify')) {
    function notify(int $userId, string $type, string $message, ?string $title = null): ?int
    {
        // 🛡️ FIX-T29-16e (دور ۱۲): عنوان پیش‌فرضِ تایپ‌محور — قبلاً هر نوعِ بدون
        // عنوان «هشدار امنیتی» می‌گرفت (اعلان واریز/تیکت/سیستمی هم «هشدار
        // امنیتی»: عنوان گمراه‌کننده برای کاربر).
        if ($title === null) {
            $titles = [
                'deposit'        => 'وضعیت واریز',
                'withdrawal'     => 'وضعیت برداشت',
                'transaction'    => 'تراکنش حساب',
                'ticket'         => 'پشتیبانی',
                'new_ticket'     => 'تیکت جدید',
                'task'           => 'تسک',
                'task_submitted' => 'تسک ارسال‌شده',
                'kyc'            => 'احراز هویت',
                'kyc_submitted'  => 'احراز هویت',
                'security'       => 'هشدار امنیتی',
                'system'         => 'اعلان سیستمی',
                'system_alert'   => 'هشدار سیستم',
            ];
            $title = $titles[$type] ?? 'اعلان سیستمی';
        }
        return app(NotificationService::class)->send($userId, $type, $title, $message);
    }
}