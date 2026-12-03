<?php

declare(strict_types=1);

namespace App\Repositories\Sentry\Concerns;

/**
 * 🛡️ T32-4 (SPLIT-7REPOS): تعیین request-id مسیرهای نوشتن — عیناً و byte-identical
 * از App\Models\SentryModel منتقل شد. state این trait متعلق به خودش است؛ کلاس میزبان
 * باید آن را از constructor پاس دهد (اختیاری — null یعنی fallback به هدر درخواست جاری).
 */
trait ResolvesRequestId
{
    /** 🧹 DI-CLEANUP (2026-08-24): request-id از طریق تزریق (اختیاری) تأمین می‌شود
     *  تا مدل به context درخواست جاری وابسته نباشد (جایگزین app()->request در بدنه‌ی متدها). */
    private ?string $requestId = null;

    /** فقط یک نقطه‌ی fallback: اگر requestId تزریق نشده باشد (مثلاً ساخت دستی
     *  در tests/ابزار)، از درخواست جاری خوانده می‌شود — وگرنه خالی. */
    private function currentRequestId(): string
    {
        if ($this->requestId !== null) {
            return $this->requestId;
        }
        // 🛡️ FIX-S31RR2-M: هدر x-request-id به سقف ستون (sentry_events.request_id
        // VARCHAR(128)) بریده می‌شود — مقدار بلندتر قبلاً تا ۱۴۰۶ (Data too long)
        // در storeEventRecord می‌رفت و «کل رخداد خطا» بی‌صدا drop می‌شد (رفتار
        // پایش: مقدار تشخیصی هرگز نباید رکورد را قربانی بگیرد).
        $rid = \function_exists('app') && app()->request
            ? str_value(app()->request->header('x-request-id') ?? '')
            : '';
        return $rid !== '' ? mb_strcut($rid, 0, 128, 'UTF-8') : '';
    }
}
