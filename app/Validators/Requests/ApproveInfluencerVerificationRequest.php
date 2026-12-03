<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی تأیید مدرک وریفیکیشن اینفلوئنسر
 * (Admin\InfluencerController::approveVerification).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 */
class ApproveInfluencerVerificationRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'verification_id' => 'required|integer|min:1',
        ];
    }

    public function messages(): array
    {
        return [
            'verification_id.required' => 'شناسه تأیید نامعتبر است.',
            'verification_id.integer'  => 'شناسه تأیید نامعتبر است.',
            'verification_id.min'      => 'شناسه تأیید نامعتبر است.',
        ];
    }
}
