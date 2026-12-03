<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * AdminRequiredReasonRequest — 🛡️ FIX-S9-25 (گزارش بخش ۹)
 *
 * برای اکشن‌های مخرب/دارای اثر (بن، رد برداشت، استرداد، حذف، لغو مالی)
 * «دلیل» باید اجباری باشد تا ردپای «چرا» در ممیزی ثبت شود — کلاسِ
 * AdminActionReasonRequest دلیل را nullable می‌پذیرد و برای بدنه‌های
 * اختیاری-دلیل مناسب است.
 *
 * 📜 بازمصرف‌پذیر: کنترلرهای اکشن‌های حساس (بخش‌های ۵ تا ۸ و ۳۰ به بعد —
 * کنترلرهای برداشت/کاربر/تیکت) می‌توانند از همین کلاس استفاده کنند.
 */
class AdminRequiredReasonRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'reason' => 'required|string|min:3|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'ثبت دلیل این عملیات الزامی است',
            'reason.min'      => 'دلیل باید حداقل ۳ کاراکتر باشد',
            'reason.max'      => 'دلیل حداکثر ۵۰۰ کاراکتر است',
        ];
    }
}
