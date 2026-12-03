<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی بررسی گزارش وظیفه توسط ادمین
 * (Admin\ExecutorTaskController::reviewReport).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 */
class ReviewTaskReportRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'report_id'  => 'required|integer|min:1',
            'status'     => 'required|string|in:reviewed,resolved,rejected',
            'admin_note' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'report_id.required' => 'شناسه گزارش الزامی است.',
            'report_id.integer'  => 'شناسه گزارش نامعتبر است.',
            'report_id.min'      => 'شناسه گزارش نامعتبر است.',
            'status.required'    => 'وضعیت نامعتبر است.',
            'status.in'          => 'وضعیت نامعتبر است.',
            'admin_note.max'     => 'یادداشت مدیر حداکثر ۱۰۰۰ کاراکتر است.',
        ];
    }
}
