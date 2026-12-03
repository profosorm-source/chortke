<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;
use App\Services\Settings\AppSettings;
use Core\Container;

/**
 * درخواست ایجاد تسک اجتماعی
 * فاز ۳ - Section 8.6 (واقعی)
 */
class CreateSocialTaskRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'platform'        => 'required|in:youtube,instagram,twitter,telegram,aparat',
            'task_type'       => 'required|in:like,comment,subscribe,view,share,follow',
            'target_url'      => 'required|url|max:500', // FIX-R36-W3 (F-A19c-03): social_tasks.target_url varchar(500)
            'reward_amount'   => 'required|numeric|min:100',
            'total_quantity'  => 'required|integer|min:1|max:5000',
            'deadline_hours'  => 'required|integer|min:1|max:72',
            'proof_type'      => 'required|in:screenshot,link,video',
            'idempotency_key' => 'required|string|min:10|max:128',
            // FIX-X16: SocialTaskService::createTask() این فیلدها را با fallback
            // مصرف می‌کند — بدون rules، safeValidated() حذفشان می‌کرد.
            'title'           => 'nullable|string|max:200',
            'description'     => 'nullable|string|max:1000',
            'currency'        => 'nullable|in:irt,usdt',
        ];
    }

    public function validate(): bool
    {
        // FIX-R36-W3 (F-A19c-05): پذیرش case-insensitive ارز — نرمال‌سازی به
        // lowercase (الفبای واحد پروژه) قبل از قاعدهٔ in: سخت‌گیرانه.
        if (isset($this->data['currency']) && is_string($this->data['currency'])) {
            $this->data['currency'] = strtolower(trim($this->data['currency']));
        }
        return parent::validate();
    }

    public function messages(): array
    {
        return [
            'platform.required'      => 'پلتفرم الزامی است',
            'task_type.required'     => 'نوع تسک الزامی است',
            'target_url.required'    => 'لینک هدف الزامی است',
            'target_url.url'         => 'لینک وارد شده معتبر نیست',
            'reward_amount.required' => 'میزان پاداش الزامی است',
            'total_quantity.required'=> 'تعداد الزامی است',
            'deadline_hours.required'=> 'مهلت الزامی است',
            'proof_type.required'    => 'نوع مدرک الزامی است',
            'idempotency_key.required' => 'کلید یکتا الزامی است',
        ];
    }
}
