<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreateInfluencerOrderRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'influencer_id' => 'required|numeric|min:1',
            'order_type' => 'required|in:story,post,sponsored_post,pin,forward',
            // FIX-R36-W3 (F-A19c-11.3): numeric «1.5 ساعت» را هم می‌پذیرفت و بعد
            // در ستون int سخت‌گیرانه می‌شکست — قید integer.
            // T25-08: فقط مدت‌های قیمت‌گذاری‌شده (۲۴/۴۸/۷۲) مجاز است.
            // FIX-R36-M11: مدت نمایش فقط برای استوری/پست معنا دارد؛ انواع تلگرام
            // (sponsored_post/pin/forward) بر اساس نوع قیمت می‌گیرند نه مدت —
            // required بودن، کلاینت‌های تلگرام را مجبور به انتخاب مدتِ بی‌معنا می‌کرد.
            'duration_hours' => 'nullable|integer|in:24,48,72',
            'caption' => 'nullable|string|max:1000',
            'link' => 'nullable|url|max:500',
            'preferred_publish_time' => 'nullable|string|max:30',
            // 🛡️ FIX-COUPON-STORY-ORDER: کد تخفیف اختیاری برای سفارش اینفلوئنسر.
            // مقدار واقعی تخفیف هرگز از کلاینت پذیرفته نمی‌شود — سرور در
            // InfluencerCommandService::createOrder دوباره اعتبارسنجی و محاسبه می‌کند.
            'coupon_code' => 'nullable|string|max:50',
            // R15 (راند ۸۸): توکن اعتبارسنجی کوپن — hex ۳۲ کاراکتری که از
            // POST /coupons/validate (validation_token) گرفته شده و برای مصرف
            // single-use در redeem بازفرستاده می‌شود. اختیاری است؛ سرور بدون آن
            // از توکن تازهٔ اعتبارسنجیِ خودش استفاده می‌کند (یا null در سقف‌خوردن).
            'coupon_token' => 'nullable|string|regex:/^[a-f0-9]{32}$/i',
        ];
    }
}
