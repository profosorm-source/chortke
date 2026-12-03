<?php

namespace App\Jobs\Notification;

use App\Contracts\JobInterface;
use App\Services\Notification\NotificationTemplateService;

class SendFromTemplateNotificationJob implements JobInterface
{
    public function __construct(
        private NotificationTemplateService $templateService,
        private SendNotificationJob $sender
    ) {}

    /** @param array<string, mixed> $vars */
    /** @param array<string, mixed> $vars */
public function handle(
        int    $userId,
        string $templateKey,
        array  $vars       = [],
        string $priority   = 'normal',
        ?string $actionUrl = null,
        ?string $actionText= null,
        ?string $groupKey  = null,
        ?string $scheduledAt = null
    ): ?int
    {
        
        $rendered = $this->templateService->renderTemplate($templateKey, $vars);
        $prefix = strtolower((string)preg_replace('/[^A-Za-z0-9_]/', '', explode('_', $templateKey)[0]));
        
        $allowedTypes = [
            'deposit' => 'deposit',
            'withdrawal' => 'withdrawal',
            'task' => 'task',
            'kyc' => 'kyc',
            'lottery' => 'lottery',
            'referral' => 'referral',
            'security' => 'security',
            'investment' => 'investment',
            'info' => 'info',
            'marketing' => 'marketing',
            // 🛡️ FIX-T29-13a (دور ۱۰): پیشوندهای واقعی قالب‌های فعال — سند
            // T29-13: aliasهای فعالیت تسک (dispute/submission/rating از
            // فراخوان‌های پروژه: dispute_resolved، submission_rejected، …) قبلاً
            // به 'system' سقوط می‌کردند؛ اکنون 'task'.
            'dispute' => 'task',
            'submission' => 'task',
            'rating' => 'task',
            'custom' => 'task',
        ];

        // 🛡️ FIX-T29-13a (دور ۱۰ — پیش‌فرض fail-closed برای تبلیغی): پیشوند
        // ناشناخته دیگر 'system' (پیش‌فرض روشن) نمی‌شود — سند T29-13: قالب‌های
        // تبلیغی مثل vitrine_new_listing از opt-out بازاریابی عبور می‌کردند.
        // هر پیشوند ثبت‌نشده = دسته‌بندی نامشخص ⇒ 'marketing' (پیش‌فرض خاموش)
        // تا رضایت کاربر هرگز با «ناشناخته» دور زده نشود. الگوی ثبت پیشوند
        // جدید: یک alias صریح به $allowedTypes اضافه کنید.
        $type = $allowedTypes[$prefix] ?? 'marketing';
        $title = $rendered['title'] ?? null;
        $message = $rendered['message'] ?? null;
        if (!is_string($title) || !is_string($message)) {
            throw new \UnexpectedValueException('Notification template must render string title and message.');
        }

        return $this->sender->handle(
            $userId,
            $type,
            $title,
            $message,
            $vars,
            $actionUrl,
            $actionText,
            $priority,
            null,
            null,
            $groupKey ?? $templateKey,
            $scheduledAt
        );
    }
}
