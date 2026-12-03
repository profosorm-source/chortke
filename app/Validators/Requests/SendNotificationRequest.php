<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;
use App\Models\Notification;

class SendNotificationRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'target'       => 'required|in:all,segment,user',
            'segment'      => 'nullable|string|max:50',
            // FIX-T5 (باگ T): قبلاً in:info,success,warning,error بود در حالی که دراپ‌داون فرم
            // مقادیر TYPE_* مدل (system/info/marketing/task/security) را می‌فرستد →
            // حتی مقدار پیش‌فرض «سیستمی» رد می‌شد و فیچر ارسال اعلان ادمین هرگز کار نمی‌کرد.
            'type'         => 'required|in:' . implode(',', [
                Notification::TYPE_SYSTEM,
                Notification::TYPE_INFO,
                Notification::TYPE_MARKETING,
                Notification::TYPE_TASK,
                Notification::TYPE_SECURITY,
            ]),
            'title'        => 'required|string|min:2|max:255', // FIX-R36-W3 (F-A19c-03): notifications.title varchar(255) — قبلاً 500 بود
            'message'      => 'required|string|min:2|max:2000',
            'user_id'      => 'nullable|integer|min:1',
            // FIX-T5: urgent (PRIORITY_URGENT مدل) هم در دراپ‌داون فرم هست
            'priority'     => 'nullable|in:low,normal,high,urgent',
            'scheduled_at' => 'nullable|string',
            'action_url'   => 'nullable|string|max:2048',
            'action_text'  => 'nullable|string|max:100',
        ];
    }

    public function validate(): bool
    {
        if (!parent::validate()) {
            return false;
        }

        $validated = $this->validated();

        if (($validated['target'] ?? '') === 'user' && empty($validated['user_id'])) {
            $this->errors['user_id'][] = 'برای ارسال به کاربر مشخص، شناسه کاربر الزامی است';
            return false;
        }

        // FIX-R36-W3 (F-A19c-11.2): scheduled_at قبلاً nullable|string بود و هر رشتهٔ
        // ناسالم تا INSERT پیش می‌رفت (شکست در دیسپچ). فرم ادمین datetime-local است
        // (Y-m-d\TH:i) — هر دو قالب وب و API سمت فرم پذیرفته می‌شود، بقیه 422.
        $scheduledAt = trim(str_value($validated['scheduled_at'] ?? ''));
        if ($scheduledAt !== '') {
            $formats = ['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'];
            $parsed = false;
            foreach ($formats as $fmt) {
                $dt = \DateTime::createFromFormat($fmt, $scheduledAt);
                if ($dt !== false && $dt->format($fmt) === $scheduledAt) {
                    $parsed = true;
                    break;
                }
            }
            if (!$parsed) {
                $this->errors['scheduled_at'][] = 'زمان‌بندی ارسال باید با قالب معتبر تاریخ/ساعت باشد';
                return false;
            }
        }

        return true;
    }

    public function messages(): array
    {
        return [
            'target.required'  => 'هدف ارسال الزامی است',
            'target.in'        => 'هدف ارسال نامعتبر است',
            'type.required'    => 'نوع اعلان الزامی است',
            'type.in'          => 'نوع اعلان نامعتبر است',
            'title.required'   => 'عنوان اعلان الزامی است',
            'title.min'        => 'عنوان باید حداقل ۲ کاراکتر باشد',
            'message.required' => 'متن اعلان الزامی است',
            'message.min'      => 'متن باید حداقل ۲ کاراکتر باشد',
        ];
    }
}
