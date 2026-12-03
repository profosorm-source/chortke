<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class UpdateGeneralSettingsRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'language'    => 'required|in:fa,en',
            'timezone'    => 'required|string|max:50',
            'theme'       => 'required|in:light,dark,auto',
            'date_format' => 'required|in:jalali,gregorian',
            // 🔒 FIX-M8-08 (راند ۱۶): items_per_page دیگر از request خام خوانده
            // نمی‌شود — rule بازهٔ سرویس (validateSetting: 10..100) را زودتر در
            // لایهٔ validation اعمال می‌کند تا batch کل با پیام عمومی شکست نخورد.
            'items_per_page' => 'nullable|integer|min:10|max:100',
        ];
    }

    public function messages(): array
    {
        return [
            'language.required'    => 'زبان الزامی است',
            'language.in'          => 'زبان نامعتبر است',
            'timezone.required'    => 'منطقه زمانی الزامی است',
            'theme.required'       => 'پوسته الزامی است',
            'theme.in'             => 'پوسته نامعتبر است',
            'date_format.required' => 'فرمت تاریخ الزامی است',
            'date_format.in'       => 'فرمت تاریخ نامعتبر است',
            // FIX-M8-08
            'items_per_page.integer' => 'تعداد آیتم در هر صفحه باید عدد صحیح باشد',
            'items_per_page.min'     => 'تعداد آیتم در هر صفحه باید حداقل ۱۰ باشد',
            'items_per_page.max'     => 'تعداد آیتم در هر صفحه نمی‌تواند بیش از ۱۰۰ باشد',
        ];
    }
}
