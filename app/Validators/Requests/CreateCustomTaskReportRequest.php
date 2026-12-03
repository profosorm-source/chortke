<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی ثبت گزارش تخلف تسک سفارشی توسط کاربر.
 *
 * 🧾 FIX-M22-CLOSE (D2-N8): intake سمت کاربر — قرارداد با allowlist دلیلِ
 * همان برچسب‌هایی که پنل ادمین (InteractionModel::taskReportReasonLabels)
 * و مسیر اینفلوئنسر (InfluencerCommandService::reportOrder) به کار می‌برند.
 */
class CreateCustomTaskReportRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'reason'      => 'required|string|in:spam,fraud,inappropriate,misleading,other',
            'description' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'دلیل گزارش الزامی است.',
            'reason.in'       => 'دلیل گزارش نامعتبر است.',
            'description.max' => 'توضیحات گزارش حداکثر ۱۰۰۰ کاراکتر است.',
        ];
    }
}
