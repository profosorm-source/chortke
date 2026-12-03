<?php

namespace App\Jobs\Notification;

use App\Contracts\JobInterface;

class MarkAllAsReadCountNotificationJob implements JobInterface
{
    public function __construct(
        private \App\Services\Notification\NotificationTracker $tracker
    ) {}

    public function handle(int $userId): int
    {

        // 🛡️ FIX-T29-18c (دور ۱۲): شمارش واقعی به‌جای ۱ ثابت — قبلاً همیشه ۱
        // برمی‌گشت («ساده‌سازی برای حفظ API») و UI کاربر برای ۳۰ اعلانِ خوانده‌شده
        // هم «همه خوانده شدند (۱)» نشان می‌داد. Tracker هم کش unread را می‌ریزد.

        return $this->tracker->markAllAsReadCount($userId);

    }
}
