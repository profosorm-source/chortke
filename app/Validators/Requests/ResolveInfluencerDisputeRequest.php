<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی رأی ادمین در اختلاف سفارش اینفلوئنسر
 * (Admin\InfluencerController::resolveDispute).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input + بررسی دستی به FormRequest (RULES §۱۸).
 */
class ResolveInfluencerDisputeRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'dispute_id'     => 'required|integer|min:1',
            'verdict'        => 'required|string|in:favor_influencer,favor_customer,partial',
            'note'           => 'required|string|min:10|max:2000',
            'refund_percent' => 'nullable|numeric|min:0|max:100',
        ];
    }

    public function messages(): array
    {
        return [
            'dispute_id.required'  => 'شناسه اختلاف الزامی است.',
            'dispute_id.integer'   => 'شناسه اختلاف نامعتبر است.',
            'verdict.required'     => 'رأی الزامی است.',
            'verdict.in'           => 'رأی نامعتبر است.',
            'note.required'        => 'توضیحات رأی الزامی است.',
            'note.min'             => 'توضیحات رأی باید حداقل ۱۰ کاراکتر باشد.',
            'note.max'             => 'توضیحات رأی حداکثر ۲۰۰۰ کاراکتر است.',
            'refund_percent.numeric' => 'درصد بازگشت باید عدد باشد.',
            'refund_percent.min'   => 'درصد بازگشت باید بین ۰ تا ۱۰۰ باشد.',
            'refund_percent.max'   => 'درصد بازگشت باید بین ۰ تا ۱۰۰ باشد.',
        ];
    }
}
