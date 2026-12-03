<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class LotteryRoundRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'required|string|min:3|max:255',
            'type' => 'required|in:weekly,monthly',
            'entry_fee' => 'required|numeric|min:0',
            'prize_amount' => 'required|numeric|min:0',
            // FIX-R36-W3 (F-A19c-11.3): numeric قبلاً «1.5» را هم می‌پذیرفت و بعد
            // در ستون int unsigned سخت‌گیرانه می‌شکست — قید integer.
            'duration_days' => 'required|integer|min:1|max:31',
            'start_date' => 'required|date',
            // FIX-S17-F04 (بازبینی بخش ۱۷): قاعدهٔ مقایسه‌ای سمت سرور — قبلاً هر دو
            // فیلد فقط required|date بودند و درخواست مستقیم (دورزدن چک UI ادمین)
            // می‌توانست end_date قبل از start_date بفرستد؛ مرز مساوی مجاز است
            // (قرارداد گزارش بازبینی: end_date ≥ start_date).
            'end_date' => 'required|date|after_or_equal:start_date',
            // FIX-X16: prize_description از X14 جزو whitelist ذخیره است — باید در
            // rules هم باشد تا safeValidated() آن را نگه دارد.
            'prize_description' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'عنوان قرعه‌کشی الزامی است',
            'title.min' => 'عنوان باید حداقل ۳ کاراکتر باشد',
            'type.required' => 'نوع قرعه‌کشی الزامی است',
            'type.in' => 'نوع قرعه‌کشی نامعتبر است',
            'entry_fee.required' => 'هزینه ورودی الزامی است',
            'entry_fee.numeric' => 'هزینه ورودی باید عدد باشد',
            'prize_amount.required' => 'مبلغ جایزه الزامی است',
            'prize_amount.numeric' => 'مبلغ جایزه باید عدد باشد',
            'duration_days.required' => 'مدت زمان قرعه‌کشی الزامی است',
            'duration_days.numeric' => 'مدت زمان باید عدد باشد',
            'start_date.required' => 'تاریخ شروع الزامی است',
            'end_date.required' => 'تاریخ پایان الزامی است',
            'end_date.after_or_equal' => 'تاریخ پایان باید برابر یا بعد از تاریخ شروع باشد',
        ];
    }
}
