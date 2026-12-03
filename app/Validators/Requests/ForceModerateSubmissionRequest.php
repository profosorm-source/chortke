<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی تأیید/رد اجباری submission توسط ادمین
 * (Admin\ExecutorTaskController::forceApproveSubmission / forceRejectSubmission).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 * reason فقط در مسیر «رد» استفاده می‌شود و پیش‌فرض آن در کنترلر اعمال می‌گردد.
 */
class ForceModerateSubmissionRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'submission_id' => 'required|integer|min:1',
            'reason'        => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'submission_id.required' => 'شناسه ارسال الزامی است.',
            'submission_id.integer'  => 'شناسه ارسال نامعتبر است.',
            'submission_id.min'      => 'شناسه ارسال نامعتبر است.',
            'reason.max'             => 'دلیل حداکثر ۱۰۰۰ کاراکتر است.',
        ];
    }
}
