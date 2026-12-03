<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی تأیید/رد وظیفه‌ی سفارشی توسط ادمین
 * (Admin\AdTaskController::approve).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 */
class ModerateCustomTaskRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'task_id'  => 'required|integer|min:1',
            'decision' => 'required|string|in:approve,reject',
            'reason'   => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'task_id.required'  => 'شناسه وظیفه الزامی است.',
            'task_id.integer'   => 'شناسه وظیفه نامعتبر است.',
            'decision.required' => 'تصمیم نامعتبر.',
            'decision.in'       => 'تصمیم نامعتبر.',
            'reason.max'        => 'دلیل حداکثر ۱۰۰۰ کاراکتر است.',
        ];
    }
}
