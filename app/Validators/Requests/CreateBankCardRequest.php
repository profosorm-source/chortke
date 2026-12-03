<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreateBankCardRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'card_number' => 'required|string|min:16|max:16',
            'cardholder_name' => 'required|string|min:3|max:100',
            'sheba' => 'nullable|string|max:30', // FIX-R36-W3 (F-A19c-03): bank_cards.sheba varchar(30) — IBAN با فاصله/طول بیشتر قبلاً 500 می‌شد
            // FIX-X16: FIX-T2 از bank_name (انتخاب دستی کاربر برای BIN ناشناخته)
            // استفاده می‌کند — باید در rules باشد وگرنه safeValidated() آن را دور می‌ریزد.
            'bank_name' => 'nullable|string|max:100',
        ];
    }
}
