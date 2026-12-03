<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی بدنه‌های ادمین که فقط «دلیل اختیاری» دارند
 * (لغو کمیسیون رفرال و اکشن‌های مشابه).
 *
 * 📜 بازمصرف‌پذیر — به‌جای ساخت یک کلاس per اکشن برای بدنه‌های تک‌فیلدی.
 */
class AdminActionReasonRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'reason' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'reason.max' => 'دلیل حداکثر ۵۰۰ کاراکتر است',
        ];
    }
}
