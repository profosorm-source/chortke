<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreateVitrineListingRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'listing_type' => 'required|in:sell,buy',
            'category' => 'required|string|in:page,channel,group,vps,vpn,website,other', // T26-15: هم‌خوان با VitrineListing::categories() // FIX-R36-W3 (F-A19c-03): vitrine_listings.category varchar(100)
            'platform' => 'nullable|string|in:telegram,instagram,twitter,youtube,tiktok,rubika,bale,eitaa,other', // T26-15: هم‌خوان با VitrineListing::platforms() // FIX-R36-W3 (F-A19c-03): vitrine_listings.platform varchar(100)
            'title' => 'required|string|min:5|max:200',
            'description' => 'required|string|min:20|max:5000',
            'price_usdt' => 'required|numeric|min:0', // T26-09: بازهٔ واقعی از vitrine_min/max_price_usdt در CreateVitrineListingJob/کنترلر اعمال می‌شود; // FIX-R19-A8-4: پارتیتی سرویس (vitrine_min/max_price_usdt)
            // T26-15: فیلدهای اختیاری با سقف هم‌خوان با ستون‌های DB
            'specs' => 'nullable|string|max:5000',
            'username' => 'nullable|string|max:100',
            'member_count' => 'nullable|integer|min:0|max:2000000000',
            'creation_date' => 'nullable|date',
            'min_price_usdt' => 'nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'listing_type.required' => 'نوع آگهی الزامی است.',
            'listing_type.in' => 'نوع آگهی نامعتبر است.',
            'category.required' => 'دسته‌بندی الزامی است.',
            'title.required' => 'عنوان آگهی الزامی است.',
            'title.min' => 'عنوان آگهی باید حداقل ۵ کاراکتر باشد.',
            'title.max' => 'عنوان آگهی باید حداکثر ۲۰۰ کاراکتر باشد.',
            'description.required' => 'توضیحات آگهی الزامی است.',
            'description.min' => 'توضیحات آگهی باید حداقل ۲۰ کاراکتر باشد.',
            'description.max' => 'توضیحات آگهی باید حداکثر ۵۰۰۰ کاراکتر باشد.',
            'price_usdt.required' => 'قیمت الزامی است.',
            'price_usdt.numeric' => 'قیمت باید عددی باشد.',
            'price_usdt.min' => 'قیمت باید حداقل ۱ USDT باشد.',
            'price_usdt.max' => 'قیمت نمی‌تواند بیش از ۱۰۰۰۰۰ USDT باشد.',
        ];
    }
}
