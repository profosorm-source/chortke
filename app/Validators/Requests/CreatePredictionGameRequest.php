<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class CreatePredictionGameRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            // FIX-R36-W3 (F-A19c-03): حد طول‌ها با ستون‌های زندهٔ prediction_games
            // هم‌تراز شد (title 255 / team 100 / sport_type 50) — قبلاً بی‌سقف بود
            // و رشتهٔ طولانی 500 می‌شد.
            'title' => 'required|string|max:255',
            'team_home' => 'required|string|max:100',
            'team_away' => 'required|string|max:100',
            'match_date' => 'required|date',
            'bet_deadline' => 'required|date',
            'min_bet_usdt' => 'required|numeric|min:0.01',
            'max_bet_usdt' => 'required|numeric',
            'commission_percent' => 'required|numeric|min:0|max:30',
            'sport_type' => 'required|string|max:50',
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'عنوان بازی الزامی است.',
            'team_home.required' => 'نام تیم خانه الزامی است.',
            'team_away.required' => 'نام تیم مهمان الزامی است.',
            'match_date.required' => 'تاریخ بازی الزامی است.',
            'bet_deadline.required' => 'مهلت ثبت پیش‌بینی الزامی است.',
            'min_bet_usdt.required' => 'حداقل مبلغ پیش‌بینی الزامی است.',
            'min_bet_usdt.min' => 'حداقل مبلغ پیش‌بینی باید بیشتر از صفر باشد.',
            'max_bet_usdt.required' => 'حداکثر مبلغ پیش‌بینی الزامی است.',
            'commission_percent.required' => 'درصد کمیسیون الزامی است.',
            'commission_percent.min' => 'درصد کمیسیون باید بین ۰ و ۳۰ باشد.',
            'commission_percent.max' => 'درصد کمیسیون باید بین ۰ و ۳۰ باشد.',
            'sport_type.required' => 'نوع ورزش الزامی است.',
        ];
    }

    public function validate(): bool
    {
        if (!parent::validate()) {
            return false;
        }

        // Custom time validations
        $matchTime = strtotime(str_value($this->data['match_date'] ?? ''));
        $deadlineTime = strtotime(str_value($this->data['bet_deadline'] ?? ''));

        if ($deadlineTime >= $matchTime) {
            $this->errors['bet_deadline'] = ['مهلت ثبت پیش‌بینی باید قبل از زمان بازی باشد.'];
            return false;
        }

        if ($deadlineTime <= time()) {
            $this->errors['bet_deadline'] = ['مهلت ثبت پیش‌بینی باید در آینده باشد.'];
            return false;
        }

        // FIX-R36-W3 (F-A19c-11.4): مقایسهٔ پولی با bccomp (قرارداد
        // CreateWithdrawalRequest/ValidateCouponRequest) تا حکم والیدیتور و سرویس
        // روی مقادیر مرزی (مثلاً 0.005) واگرا نرود — float_value گرد می‌کرد.
        $minBet = str_value($this->data['min_bet_usdt'] ?? '0');
        $maxBet = str_value($this->data['max_bet_usdt'] ?? '0');

        if (bccomp($maxBet, $minBet, 8) < 0) {
            $this->errors['max_bet_usdt'] = ['حداکثر مبلغ پیش‌بینی باید بیشتر از حداقل باشد.'];
            return false;
        }

        return true;
    }
}
