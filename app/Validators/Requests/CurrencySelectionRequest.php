<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی انتخاب ارز در بدنه‌های Ajax (پرداخت دسته‌ای رفرال و مشابه).
 *
 * 📜 بازمصرف‌پذیر — الفبای واحد ارز پروژه: lowercase «irt» یا «usdt».
 */
class CurrencySelectionRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'currency' => 'nullable|string|in:irt,usdt',
        ];
    }

    public function messages(): array
    {
        return [
            'currency.in' => 'ارز نامعتبر',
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
