<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreateTransferRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'recipient' => 'required|string|min:3|max:255',
            // FIX-M12-10 (گزارش ماژول ۱۲): منبع واحد حداقل — UI (min=1000/step=1000 +
            // متن «حداقل ۱,۰۰۰ تومان») و سرور قبلاً دو سیاست متفاوت داشتند (۱۰۰ سروری).
            // اکنون هر دو ۱۰۰۰ + enforce عدد صحیح تومان (IRT integer) + سقف مرز درخواست.
            'amount'    => 'required|numeric|min:' . self::MIN_TRANSFER_IRT . '|max:' . self::MAX_TRANSFER_IRT . '|regex:/^\d{1,9}$/',
        ];
    }

    /** FIX-M12-10: سیاست واحد حداقل/سقف انتقال IRT (تومان، عدد صحیح) */
    public const MIN_TRANSFER_IRT = 1000;
    public const MAX_TRANSFER_IRT = 999999999;

    public function validate(): bool
    {
        if (!parent::validate()) {
            return false;
        }

        // FIX-R19-A8-3: مقایسهٔ مبلغ با bccomp (آینهٔ CreateWithdrawalRequest) — نه float
        $amountStr = str_value($this->validated['amount'] ?? '0');
        if (bccomp($amountStr, '0', 8) <= 0) {
            $this->errors['amount'][] = 'مبلغ انتقال باید بیشتر از صفر باشد';
            return false;
        }

        return true;
    }

    public function messages(): array
    {
        return [
            'recipient.required' => 'شناسه گیرنده الزامی است',
            'recipient.min'      => 'شناسه گیرنده نامعتبر است',
            'amount.required'    => 'مبلغ انتقال الزامی است',
            'amount.numeric'     => 'مبلغ باید عدد باشد',
            'amount.min'         => 'حداقل مبلغ انتقال ۱,۰۰۰ تومان است',
            'amount.max'         => 'مبلغ انتقال از سقف مجاز بیشتر است',
            'amount.regex'       => 'مبلغ انتقال باید عدد صحیح تومان باشد (بدون اعشار)',
        ];
    }
}
