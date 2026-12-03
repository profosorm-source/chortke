<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class JoinLotteryRequest extends BaseFormRequest
{
    public function __construct(array $data = [])
    {
        if (!isset($data['round_id']) && function_exists('app')) {
            $req = app(\Core\Request::class);
            if ($req && $req->param('id')) {
                $data['round_id'] = $req->param('id');
            }
        }
        parent::__construct($data);
    }

    public function rules(): array
    {
        return [
            // FIX-R36-W3 (F-A19c-11.3): numeric -> integer (ستون round_id از نوع int).
            'round_id' => 'required|integer|min:1',
            // FIX-R36-W3 (F-A19c-10): هم‌ترازی idempotency_key با بقیهٔ مسیرهای پولی
            // (CreateWithdrawalRequest/CreateDepositRequest) — قبلاً بی‌کران بود؛
            // کلید یک‌حرفی هم از نبوغ برخوردی-پاک‌سازی رد می‌شد، کلید بلند هم 500 می‌شد
            // (idempotency_keys.key varchar(191)).
            'idempotency_key' => 'nullable|string|min:10|max:128',
        ];
    }
}
