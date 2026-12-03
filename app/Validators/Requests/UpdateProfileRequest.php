<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class UpdateProfileRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'full_name'   => 'nullable|string|min:3|max:100',
            'mobile'      => 'nullable|string|min:10|max:15',
            'national_id' => 'nullable|string|min:10|max:10',
            'birth_date'  => 'nullable|string|max:10',
            'gender'      => 'nullable|in:male,female,other',
            'address'     => 'nullable|string|max:500',
            // FIX-M8-01 (راند ۱۶): هم‌ترازِ سقفِ سرویس (validateProfileUpdate: ۵۰۰) —
            // قبلاً ۱۰۰۰ اینجا و ۵۰۰ سرویس بود؛ ردِ دیرهنگام با پیام عمومی.
            'bio'         => 'nullable|string|max:500',
            'website'     => 'nullable|string|max:255',
            'location'    => 'nullable|string|max:100',
            'avatar'      => 'nullable|string|max:255',
            // 🔒 FIX-M8-CURRENT-PASSWORD (راند ۱۶ — اولویت ۱ گزارش): قراردادِ
            // احراز مجددِ تغییر موبایل/کد ملی کامل شد. ریشهٔ واقعی: Validator::validated()
            // فقط فیلدهای دارای rule را برمی‌گرداند؛ current_password rule نداشت ⇒
            // از خروجی validated() می‌افتاد و هرگز به ProfileService نمی‌رسید —
            // حتی با POST صحیح، سرویس همیشه «تأیید رمز الزامی است» می‌داد (اثبات
            // تست MCP2). کنترلر فوروارد می‌کند، سرویس آن را فقط برای «تغییر واقعی»
            // موبایل/کد ملی الزامی می‌داند و هرگز به DB نمی‌نویسد (خارج از
            // allowedFields) — nullable تا عدمِ تغییرِ فیلدهای امنیتی بی‌اثر بماند.
            'current_password' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'full_name.min'      => 'نام باید حداقل ۳ کاراکتر باشد',
            'full_name.max'      => 'نام نمی‌تواند بیش از ۱۰۰ کاراکتر باشد',
            'mobile.min'         => 'شماره موبایل نامعتبر است',
            'national_id.min'    => 'کد ملی باید ۱۰ رقم باشد',
            'national_id.max'    => 'کد ملی باید ۱۰ رقم باشد',
            'gender.in'          => 'جنسیت نامعتبر است',
            'address.max'        => 'آدرس نمی‌تواند بیش از ۵۰۰ کاراکتر باشد',
            'bio.max'            => 'بیوگرافی نمی‌تواند بیش از ۱۰۰۰ کاراکتر باشد',
            'website.max'        => 'وبسایت نمی‌تواند بیش از ۲۵۵ کاراکتر باشد',
        ];
    }
}
