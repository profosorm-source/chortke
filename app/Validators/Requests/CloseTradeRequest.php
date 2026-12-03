<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CloseTradeRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'close_price'        => 'required|numeric|min:0.000001',
            'profit_loss_amount' => 'required|numeric',
            // FIX-X80: درصد اختیاری است — سرور خودش از قیمت باز/بسته محاسبه می‌کند
            'profit_loss_percent' => 'nullable|numeric',
            'close_time'         => 'nullable|date_format:Y-m-d H:i:s',
            // 🛡️ FIX-S17-3: وضعیت بستن ترید وایت‌لیست شد — قبلاً nullable|string بود و
            // CloseTradeJob هر مقدار دلخواه را روی رکورد می‌نوشت (مثلاً 'open' با
            // close_price پرشده ⇒ ترید هرگز تسویه نمی‌شد و ApplyProfitLossToBatchJob
            // آن را نمی‌دید). فقط خروجی‌های مشروع بستن مجازند.
            'status'             => 'nullable|in:closed,stopped',
            'notes'              => 'nullable|string',
        ];
    }

    public function messages(): array
    {
        return [
            'close_price.required'        => 'قیمت بسته شدن الزامی است.',
            'close_price.numeric'         => 'قیمت بسته شدن نامعتبر است.',
            'close_price.min'             => 'قیمت بسته شدن نامعتبر است.',
            'profit_loss_amount.required' => 'مقدار سود/زیان الزامی است.',
            'profit_loss_amount.numeric'  => 'مقدار سود/زیان نامعتبر است.',
        ];
    }
}
