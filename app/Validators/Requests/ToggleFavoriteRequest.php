<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Enums\ModuleContext;
use App\Validators\BaseFormRequest;

class ToggleFavoriteRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'type' => 'required|string|max:50',
            'id'   => 'required|integer|min:1',
            // FIX-M1M3: context باید یکی از مقادیر enum باشد؛ مقدار ناشناخته 422 می‌گیرد نه fallback
            'context' => 'required|string|max:50|in:' . implode(',', ModuleContext::values()),
        ];
    }
}
