<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی خرید سطح توسط کاربر (User\LevelController::purchase).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 * currency طبق الفبای واحد ارز پروژه (lowercase: irt/usdt) قید شده است.
 */
class PurchaseLevelRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'level'    => 'required|string|min:1|max:100',
            'currency' => 'nullable|string|in:irt,usdt',
        ];
    }

    public function messages(): array
    {
        return [
            'level.required' => 'انتخاب سطح الزامی است',
            'currency.in'    => 'ارز نامعتبر است (irt یا usdt)',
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
}
