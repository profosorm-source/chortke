<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی امتیازدهی به تسک سفارشی (CustomTaskController::rateSubmission).
 *
 * 🛡️ FIX-M22-MED (T22-10): نام فیلد از feedback به review_text تغییر کرد —
 * ولیدیتور «feedback» می‌ساخت ولی Job «review_text» می‌خواند؛ نظرها همیشه خالی می‌ماندند.
 *
 * 📜 مهاجرت از Core\Validator::create (ممنوع طبق RULES §۱۸) به FormRequest —
 * قواعد دقیقاً همان قواعد قبلی است؛ فقط قالب به قرارداد واحد ورودی منتقل شد.
 */
class RateSubmissionRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'submission_id' => 'required|integer|min:1',
            'rating'        => 'required|integer|min:1|max:5',
            'review_text'   => 'nullable|string|min:5|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'submission_id.required' => 'شناسه ارسال الزامی است',
            'submission_id.integer'  => 'شناسه ارسال نامعتبر است',
            'rating.required'        => 'امتیاز الزامی است',
            'rating.integer'         => 'امتیاز باید عدد باشد',
            'rating.min'             => 'امتیاز باید بین ۱ تا ۵ باشد',
            'rating.max'             => 'امتیاز باید بین ۱ تا ۵ باشد',
            'review_text.min'        => 'بازخورد باید حداقل ۵ کاراکتر باشد',
            'review_text.max'        => 'بازخورد حداکثر ۱۰۰۰ کاراکتر است',
        ];
    }
}
