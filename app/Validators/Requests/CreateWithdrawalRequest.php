<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;
use App\Services\Settings\AppSettings;
use App\Exceptions\BusinessException;

/**
 * فرم درخواست برداشت وجه
 *
 * لایه Input Validation + اعتبارسنجی اولیه بیزینسی
 * استفاده در WithdrawalController::store()
 */
class CreateWithdrawalRequest extends BaseFormRequest
{
    protected ?AppSettings $appSettings = null;

    public function setAppSettings(AppSettings $settings): void
    {
        $this->appSettings = $settings;
    }
    public function rules(): array
    {
        $rules = [
            // FIX-S34-B14-F01 (گزارش بخش ۱۴): قاعدهٔ عمومی «min:1000» برای همهٔ ارزها
            // برداشت‌های متعارف USDT در بازهٔ ۱۰ تا کمتر از ۱۰۰۰ را در لایهٔ فرم وب
            // مسدود می‌کرد و چکِ حداقل ارزیِ تنظیمی (AppSettings) را کد مرده می‌کرد.
            // کفِ واقعی هر ارز فقط از منبع واحد سیاست (حداقل ارزی در validate())
            // سنجیده می‌شود — مثبت بودن مبلغ هم همان‌جا با bccomp تضمین می‌شود.
            'amount'           => 'required|numeric',
            // Ensure amount is positive and valid
            'currency'         => 'required|in:IRT,USDT',
            'idempotency_key'  => 'required|string|min:10|max:128',
            'user_description' => 'nullable|string|max:500',
        ];

        $currency = strtoupper(str_value($this->data['currency'] ?? 'IRT'));

        if ($currency === 'IRT') {
            $rules['bank_card_id'] = 'required|integer|min:1';
        } else {
            $rules['crypto_wallet']   = 'required|string|min:10|max:120';
            $rules['crypto_network']  = 'required|in:BNB20,TRC20,TON,SOL';
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'amount.required'           => 'مبلغ برداشت الزامی است',
            'amount.numeric'            => 'مبلغ باید عدد باشد',
            'amount.min'                => 'مبلغ وارد شده کمتر از حداقل مجاز است',
            'currency.required'         => 'انتخاب ارز الزامی است',
            'currency.in'               => 'ارز انتخاب شده معتبر نیست',
            'bank_card_id.required'     => 'انتخاب کارت بانکی الزامی است',
            'crypto_wallet.required'    => 'آدرس والت کریپتو الزامی است',
            'crypto_network.required'   => 'انتخاب شبکه الزامی است',
            'idempotency_key.required'  => 'کلید یکتای درخواست الزامی است',
            'user_description.max'      => 'توضیحات نمی‌تواند بیش از ۵۰۰ کاراکتر باشد',
        ];
    }

    public function validate(): bool
    {
        // FIX-R36-W3 (F-A19c-05): نرمال‌سازی case ارز «قبل» از اعتبارسنجی —
        // قاعده in:IRT,USDT سخت‌گیرانهٔ case بود و کلاینتِ API با «usdt» کوچک 422
        // می‌گرفت. خروجیِ validated همان شکل بزرگِ امروز (قرارداد فرم وب و سرویس) می‌ماند.
        if (isset($this->data['currency']) && is_string($this->data['currency'])) {
            $this->data['currency'] = strtoupper(trim($this->data['currency']));
        }

        if (!parent::validate()) {
            return false;
        }

        $validated = $this->validated();
        $currency = strtoupper(str_value($validated['currency'] ?? 'IRT'));
        $amountStr = str_value($validated['amount'] ?? '0');

        if (bccomp($amountStr, '0', 8) <= 0) {
            $this->errors['amount'][] = 'مبلغ برداشت باید بیشتر از صفر باشد';
            return false;
        }

        if ($this->appSettings !== null) {
            $minKey = $currency === 'IRT' ? 'min_withdrawal_irt' : 'min_withdrawal_usdt';
            $defaultMin = $currency === 'IRT' ? '50000' : '10';
            $minAmountStr = str_value($this->appSettings->get($minKey, $defaultMin));

            if (bccomp($amountStr, $minAmountStr, 8) < 0) {
                $this->errors['amount'][] = "حداقل مبلغ برداشت برای {$currency} برابر {$minAmountStr} است";
                return false;
            }

            // چک اعشاری برای تومان با بررسی امن رشته‌ای
            if ($currency === 'IRT' && str_contains($amountStr, '.') && preg_match('/\.[0-9]*[1-9]/', $amountStr)) {
                $this->errors['amount'][] = 'مبلغ تومان نمی‌تواند اعشاری باشد';
                return false;
            }
        } else {
            // FIX-S34-B14-F01: حالت فالبکِ بدون AppSettings هم باید ارزآگاه باشد —
            // قبلاً کفِ ۱۰۰۰۰ تومانی روی USDT هم اعمال می‌شد (رفتار ناسازگار).
            $fallbackMin = $currency === 'USDT' ? '10' : '10000';
            if (bccomp($amountStr, $fallbackMin, 8) < 0) {
                $this->errors['amount'][] = $currency === 'USDT'
                    ? 'حداقل مبلغ برداشت ۱۰ تتر است'
                    : 'حداقل مبلغ برداشت ۱۰۰۰۰ تومان است';
                return false;
            }
        }

        return true;
    }
}
