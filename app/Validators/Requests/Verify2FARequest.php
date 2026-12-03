<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class Verify2FARequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            // 🛡️ S7-FIX (S7-F07): هم‌قراردادی با کنترلر (TwoFactorController::verify) —
            // کدِ بازیابیِ ۲۴کاراکتری documented هم مجاز است؛ قبلاً validator دقیقاً
            // ۶ رقم می‌خواست و در صورت wiringِ آینده، recovery بی‌صدا مسدود می‌شد.
            'code' => 'required|string|min:6|max:24',
        ];
    }

    public function validate(): bool
    {
        if (!parent::validate()) {
            return false;
        }

        $code = str_value($this->validated['code'] ?? '');
        // قرارداد دقیق کنترلر: TOTP شش‌رقمی OR کد بازیابی ۲۴کاراکتری الفباعددی
        $isTotp = preg_match('/^[0-9]{6}$/', $code) === 1;
        $isRecovery = preg_match('/^[A-Z0-9]{24}$/i', $code) === 1;
        if (!$isTotp && !$isRecovery) {
            $this->errors['code'][] = 'کد معتبر (۶ رقم یا کد بازیابی ۲۴ کاراکتری) وارد کنید';
            return false;
        }

        return true;
    }

    public function messages(): array
    {
        return [
            'code.required' => 'کد تأیید الزامی است',
            'code.min'      => 'کد معتبر (۶ رقم یا کد بازیابی ۲۴ کاراکتری) وارد کنید',
            'code.max'      => 'کد معتبر (۶ رقم یا کد بازیابی ۲۴ کاراکتری) وارد کنید',
        ];
    }
}
