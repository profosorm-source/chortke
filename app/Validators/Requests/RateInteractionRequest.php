<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Enums\ModuleContext;
use App\Validators\BaseFormRequest;

class RateInteractionRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'type' => 'required|string|max:50',
            'id'   => 'required|integer|min:1',
            'rating' => 'required|integer|min:1|max:5',
            // FIX-SOCGUARD-01: توازن API/وب — کامنتِ امتیاز (nullable) قبلاً توسط
            // safeValidated بی‌صدا حذف می‌شد؛ اکنون برای هر دو شاخهٔ گاردشدهٔ
            // seo_task و social_task به سرویس می‌رسد (RatingService::rate — FIX-R15C).
            'comment' => 'nullable|string|max:1000',
            // FIX-M1M3: context باید یکی از مقادیر enum باشد؛ مقدار ناشناخته 422 می‌گیرد نه fallback
            'context' => 'required|string|max:50|in:' . implode(',', ModuleContext::values()),
        ];
    }
}
