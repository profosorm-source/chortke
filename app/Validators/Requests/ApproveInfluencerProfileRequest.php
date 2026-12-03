<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی تصمیم ادمین روی پروفایل اینفلوئنسر
 * (Admin\InfluencerController::approveProfile).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input + بررسی دستی به FormRequest (RULES §۱۸).
 * قواعد همان قواعد قبلی است: decision از مجموعه‌ی مجاز و reason برای
 * reject/suspend حداقل ۵ کاراکتر.
 */
class ApproveInfluencerProfileRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'profile_id' => 'required|integer|min:1',
            // 🛡️ FIX-R56-D1b: reopen = بازگشایی اداری پروفایل ردشده به «در بررسی ادمین»
            'decision'   => 'required|string|in:approve,reject,suspend,reopen',
            'reason'     => 'nullable|string|max:1000',
        ];
    }

    public function validate(): bool
    {
        if (!parent::validate()) {
            return false;
        }

        // قاعده‌ی شرطی (همان منطق قبلی کنترلر): رد/تعلیق بدون دلیل کافی ممنوع.
        // 🛡️ FIX-R56-D1b: بازگشایی هم مثل رد/تعلیق دلیل الزامی دارد (تصمیم
        // محصولی راند ۵۶ — اصلاح اشتباه ادمینی باید قابل ردیابی باشد).
        $decision = str_value($this->validated['decision'] ?? '');
        $reason = trim(str_value($this->validated['reason'] ?? ''));
        if (in_array($decision, ['reject', 'suspend', 'reopen'], true) && mb_strlen($reason) < 5) {
            $this->errors['reason'][] = 'دلیل باید حداقل ۵ کاراکتر باشد.';
            return false;
        }

        return true;
    }

    public function messages(): array
    {
        return [
            'profile_id.required' => 'شناسه پروفایل الزامی است.',
            'profile_id.integer'  => 'شناسه پروفایل نامعتبر است.',
            'decision.required'   => 'تصمیم الزامی است.',
            'decision.in'         => 'پارامترهای نامعتبر.',
            'reason.max'          => 'دلیل حداکثر ۱۰۰۰ کاراکتر است.',
        ];
    }
}
