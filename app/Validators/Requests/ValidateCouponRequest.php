<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی درخواست اعمال کوپن (User\CouponController::validate).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 * قاعده‌ی «مبلغ باید بزرگ‌تر از صفر باشد» مثل قبل با BCMath بررسی می‌شود.
 */
class ValidateCouponRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'code'          => 'required|string|min:1|max:100',
            'amount'        => 'required|numeric',
            'currency'      => 'nullable|string|in:irt,usdt',
            'applicable_to' => 'nullable|string|max:50',
        ];
    }

    public function validate(): bool
    {
        // FIX-R36-W3 (F-A19c-05): نرمال‌سازی case ارز قبل از اعتبارسنجی (in: سخت‌گیرانه
        // است) — الفبای واحد پروژه lowercase؛ مقدارِ قبلاً-معتبر تغییری نمی‌کند.
        if (isset($this->data['currency']) && is_string($this->data['currency'])) {
            $this->data['currency'] = strtolower(trim($this->data['currency']));
        }

        if (!parent::validate()) {
            return false;
        }

        $amount = str_value($this->validated['amount'] ?? '0');
        if (!is_numeric($amount) || bccomp($amount, '0', 8) <= 0) {
            $this->errors['amount'][] = 'اطلاعات ارسالی ناقص است';
            return false;
        }

        return true;
    }

    public function messages(): array
    {
        return [
            'code.required'   => 'اطلاعات ارسالی ناقص است',
            'amount.required' => 'اطلاعات ارسالی ناقص است',
            'amount.numeric'  => 'اطلاعات ارسالی ناقص است',
            'currency.in'     => 'ارز نامعتبر است (irt یا usdt)',
        ];
    }
}
