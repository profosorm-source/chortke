<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreateBannerRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'title' => 'required|string|min:3|max:255',
            'placement' => 'required|string|max:100', // FIX-R36-W3 (F-A19c-03): banners.placement varchar(100)
            'link' => 'nullable|url|max:500', // FIX-R36-W3 (F-A19c-03): banners.link varchar(500)
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'عنوان بنر الزامی است.',
            'title.min' => 'عنوان بنر باید حداقل ۳ کاراکتر باشد.',
            'placement.required' => 'جایگاه بنر الزامی است.',
            'link.url' => 'لینک بنر نامعتبر است.',
        ];
    }
}
