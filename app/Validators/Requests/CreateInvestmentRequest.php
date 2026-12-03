<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreateInvestmentRequest extends BaseFormRequest
{
    // R32 (ممیزی R30): خودتزریق risk_accepted=1 در constructor حذف شد —
    // وقتی کاربر چک‌باکس را تیک نمی‌زد، چون checkbox تیک‌نخورده اصلاً POST
    // نمی‌شود، اینجا بی‌صدا ۱ تزریق می‌شد و گیت پذیرش ریسک (هم سمت
    // Validator و هم گارد RISK_NOT_ACCEPTED در InvestmentCommandService)
    // عملاً همیشه خاموش بود. اکنون غیبت فیلد ⇒ خطای required (۴۲۲) و
    // مقدار 0 ⇒ گارد سرویس با پیام دوستانه رد می‌کند.

    public function rules(): array
    {
        return [
            'amount'          => 'required|numeric|min:1',
            'risk_accepted'   => 'required',
            // FIX-R36-W3 (F-A19c-10): هم‌ترازی idempotency_key با بقیهٔ مسیرهای پولی
            // (min:10|max:128 — سقف DB: idempotency_keys.key varchar(191)).
            'idempotency_key' => 'nullable|string|min:10|max:128',
        ];
    }

    public function messages(): array
    {
        return [
            'risk_accepted.required' => 'پذیرش ریسک سرمایه‌گذاری الزامی است.',
        ];
    }
}
