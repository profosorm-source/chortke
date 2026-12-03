<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

/**
 * اعتبارسنجی حل اختلاف وظایف سفارشی توسط ادمین
 * (Admin\ExecutorTaskController::resolveDispute).
 *
 * 📜 مهاجرت از بدنه‌ی خام php://input به FormRequest (RULES §۱۸).
 * نکته: نرمال‌سازی مترادف‌های decision (worker_wins→executor و…)
 * و alias فیلد worker_percent→executor_percent قبل از ساخت این Request
 * در کنترلر انجام می‌شود تا قواعد این‌جا ساده و قطعی بمانند.
 */
class ResolveExecutorDisputeRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'dispute_id'       => 'required|integer|min:1',
            'decision'         => 'required|string|in:executor,advertiser,split',
            'admin_note'       => 'nullable|string|max:1000',
            // FIX-R36-W3 (F-A19c-04): قبلاً nullable|numeric بی‌سقف بود — 0 یا منفی
            // به دیسپوت می‌رسید و DisputeService آن را بی‌صدا 50/50 می‌کرد. هم‌تراز با
            // ResolveInfluencerDisputeRequest (0..100)؛ مقدار غایب همچنان مجاز است.
            'executor_percent' => 'nullable|numeric|min:0|max:100',
        ];
    }

    public function validate(): bool
    {
        if (!parent::validate()) {
            return false;
        }

        $validated = $this->validated();

        // FIX-R36-W3 (F-A19c-04، تکمیل): فقط برای رأی split درصد معنادار است —
        // اگر صفر/غایب برسد، DisputeService:300 آن را بی‌صدا ۵۰/۵۰ می‌کند؛
        // اینجا صریحاً 422 می‌دهیم تا رأی ادمین هیچ‌وقت بی‌صدا تغییر نکند
        // (سرویس مشترک دست‌نخورده ماند — دامنهٔ A6b).
        if (($validated['decision'] ?? '') === 'split') {
            $percent = $validated['executor_percent'] ?? null;
            if ($percent === null || !is_numeric($percent) || bccomp(str_value($percent), '0', 8) <= 0) {
                $this->errors['executor_percent'][] = 'برای رأی ترکیبی، درصد مجری باید عددی بزرگ‌تر از صفر باشد.';
                return false;
            }
        }

        return true;
    }

    public function messages(): array
    {
        return [
            'dispute_id.required'      => 'شناسه اختلاف الزامی است.',
            'dispute_id.integer'       => 'شناسه اختلاف نامعتبر است.',
            'dispute_id.min'           => 'شناسه اختلاف نامعتبر است.',
            'decision.required'        => 'تصمیم نامعتبر است.',
            'decision.in'              => 'تصمیم نامعتبر است.',
            'admin_note.max'           => 'یادداشت مدیر حداکثر ۱۰۰۰ کاراکتر است.',
            'executor_percent.numeric' => 'درصد مجری باید عددی باشد.',
            'executor_percent.min'     => 'درصد مجری باید بین ۰ تا ۱۰۰ باشد.',
            'executor_percent.max'     => 'درصد مجری باید بین ۰ تا ۱۰۰ باشد.',
        ];
    }
}
