<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی تغییر سطح کاربر توسط ادمین (Admin\LevelController::changeLevel).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 * بررسی‌های مجوزی (خود-تغییری، ادمین دیگر) منطق authorization اند و در کنترلر
 * می‌مانند — این‌جا فقط قرارداد شکل ورودی است.
 */
class ChangeUserLevelRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'user_id' => 'required|integer|min:1',
            'level'   => 'required|string|min:1|max:100',
            'reason'  => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.required' => 'اطلاعات ناقص',
            'user_id.integer'  => 'شناسه کاربر نامعتبر است',
            'level.required'   => 'اطلاعات ناقص',
            'reason.max'       => 'دلیل حداکثر ۵۰۰ کاراکتر است',
        ];
    }
}
