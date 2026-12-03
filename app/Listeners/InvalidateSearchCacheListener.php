<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\TaskCompletedEvent;
use App\Services\Cache\CacheInvalidationService;
use Core\Event;

/**
 * 🛡️ FIX-R22-B7 — شنوندهٔ باطل‌سازی کش جست‌وجو (تکمیل FIX-S20-ISCL/DEADFILE)
 *
 * زمینهٔ تاریخی: FIX-S20 تولیدکننده‌های رویدادهای search-bust را داشت ولی کلاس
 * شنونده هرگز ساخته و وصل نشد («مستند‌شده ولی اجرا‌نشده» — همان الگوی R21-B).
 *
 * 🛡️ M-07 (بخش ۳۲): باطل‌سازی هدفمند — رفتار قبلی روی «هر» رویداد (به‌ویژه
 * TaskCompletedEvent که در پلتفرم تسک بسیار پرتکرار است) کل تگ search را flush
 * می‌کرد: کش جستجو عملاً بی‌اثر + ریسک stampede (sMembers/del روی مجموعهٔ بزرگ
 * کلیدها). اکنون:
 *   - رویداد مالک‌دار (payload دارای user_id) → فقط تگ per-user همان کاربر
 *     (search:user:{id}) — همهٔ کلیدهای UserSearchProvider زیر همین تگ می‌نشینند؛
 *   - رویداد ماژولی (prediction/lottery/…) → فقط تگ‌های همان ماژول؛
 *   - فقط وقتی نه کاربر و نه ماژولی شناخته نشود (حالت ناشناخته) فلش کلی تگ
 *     search به‌عنوان fallback محافظه‌کارانه می‌ماند.
 *
 * نکتهٔ نام رویداد: dispatcher پیلودهای غیر-Event را در GenericEvent بی‌نام می‌پیچد؛
 * بنابراین نام دقیق رویداد مثل الگوی bootstrap ($projectionSyncEvents) توسط closure
 * ثبت‌کننده به صریح به handle() تزریق می‌شود.
 */
final class InvalidateSearchCacheListener
{
    public function __construct(
        private readonly CacheInvalidationService $cacheInvalidation,
    ) {
    }

    /** @param object|array<string, mixed> $payload */
    public function handle(string $eventName, object|array $payload = []): void
    {
        $module = match ($eventName) {
            'prediction.created', 'prediction.updated' => 'prediction',
            'lottery.created'                          => 'lottery',
            'ticket.created'                           => 'ticket',
            // تسک تکمیل‌شده فضای نام ماژول جست‌وجوی اختصاصی ندارد — فقط per-user.
            TaskCompletedEvent::class                  => null,
            default                                    => null,
        };

        $userId = $this->payloadUserId($payload);

        if ($module !== null) {
            $this->cacheInvalidation->invalidateModuleSearch($module);
        }

        if ($userId > 0) {
            // M-07: هدفمند — فقط کلیدهای جستجوی همین کاربر (تگ search:user:{id}).
            $this->cacheInvalidation->invalidateSearch($userId);
            return;
        }

        if ($module === null) {
            // نه کاربر، نه ماژول — fallback قدیمی (فلش کل تگ search) می‌ماند تا
            // رویدادِ ناشناختهٔ آینده دادهٔ کهنه پشت کش نگذارد.
            $this->cacheInvalidation->invalidateSearch();
        }
        // ماژول شناخته شد ولی کاربر نه → فلش ماژول کافی است؛ کلیدهای user-scoped
        // هیچ دادهٔ ماژولِ عمومی ندارند (UserSearchProvider فقط scope=user می‌خواند).
    }

    /**
     * استخراج user_id از پیلود (آرایهٔ کانونیک یا Event). مقدار نامعتبر → 0.
     *
     * @param object|array<string, mixed> $payload
     */
    private function payloadUserId(object|array $payload): int
    {
        $data = $payload instanceof Event ? $payload->getData() : $payload;
        if (!is_array($data)) {
            return 0;
        }

        $raw = $data['user_id'] ?? $data['userId'] ?? null;
        if (is_int($raw)) {
            return max(0, $raw);
        }
        if (is_string($raw) && ctype_digit($raw)) {
            return max(0, (int)$raw);
        }

        return 0;
    }
}
