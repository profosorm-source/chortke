<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی رد مدرک وریفیکیشن اینفلوئنسر
 * (Admin\InfluencerController::rejectVerification).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 */
class RejectInfluencerVerificationRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'verification_id' => 'required|integer|min:1',
            'reason'          => 'required|string|min:5|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'verification_id.required' => 'شناسه یا دلیل نامعتبر است.',
            'verification_id.integer'  => 'شناسه یا دلیل نامعتبر است.',
            'verification_id.min'      => 'شناسه یا دلیل نامعتبر است.',
            'reason.required'          => 'شناسه یا دلیل نامعتبر است.',
            'reason.min'               => 'دلیل باید حداقل ۵ کاراکتر باشد.',
            'reason.max'               => 'دلیل حداکثر ۱۰۰۰ کاراکتر است.',
        ];
    }
}
