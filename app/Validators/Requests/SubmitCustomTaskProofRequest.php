<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * درخواست ارسال مدرک (Proof) برای تسک سفارشی
 */
class SubmitCustomTaskProofRequest extends BaseFormRequest
{
    public function rules(): array
    {
        // FIX-M22-MED (T22-18): idempotency_key حذف شد — هرگز ذخیره/چک نمی‌شد
        // (دِداپ واقعی = CAS UPDATE روی status است). proof_file هم از قواعد ورودیِ
        // کلاینت حذف شد — کانال فایل فقط از نتیجهٔ آپلود سرور می‌آید.
        //
        // 🧾 FIX-M22-CLOSE (D2-edge): min:10 فقط برای نوع text — برای url/file/
        // screenshot/video، متنِ همراه داوطلبانه است؛ قبلاً متن کوتاهِ اختیاریِ
        // این انواع کل ارسال را با ۴۲۲ «مدرک متنی باید حداقل ۱۰ کاراکتر باشد»
        // می‌بست در حالی که اسکمای همان نوع (CustomTaskProofSchema) قبلاً پاس
        // شده بود. proof_type را فراخوان‌کننده‌ها (کنترلر وب + SubmitProofJob)
        // از ردیف submission محاسبه و روی payload می‌نویسند — مقدار کلاینت
        // overwrite می‌شود و معتمد نیست.
        $proofType = strtolower(trim(str_value($this->data['proof_type'] ?? 'text')));
        $textRule = $proofType === 'text'
            ? 'nullable|string|min:10|max:2000'
            : 'nullable|string|max:2000';
        return [
            'task_execution_id' => 'required|integer|min:1',
            'proof_text'        => $textRule,
            'proof_url'         => 'nullable|url|max:1000',
            'proof_code'        => 'nullable|string|min:2|max:255',
            'proof_data'        => 'nullable|string|max:4000', // در عمل فایل آپلود شده مدیریت می‌شود
        ];
    }

    public function messages(): array
    {
        return [
            'task_execution_id.required' => 'شناسه اجرای تسک الزامی است',
            'proof_text.min'             => 'مدرک متنی باید حداقل ۱۰ کاراکتر باشد',
            'proof_text.max'             => 'مدرک متنی نمی‌تواند بیشتر از ۲۰۰۰ کاراکتر باشد',
            'proof_url.url'              => 'لینک مدرک معتبر نیست',
        ];
    }
}
