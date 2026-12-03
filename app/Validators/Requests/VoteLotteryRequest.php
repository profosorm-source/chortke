<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Validators\BaseFormRequest;

class VoteLotteryRequest extends BaseFormRequest
{
    public function __construct(array $data = [])
    {
        if (!isset($data['round_id']) && function_exists('app')) {
            $req = app(\Core\Request::class);
            if ($req && $req->param('id')) {
                $data['round_id'] = $req->param('id');
            }
        }
        if (!isset($data['voted_number']) && isset($data['choice'])) {
            // FIX-S17-F05 (بازبینی بخش ۱۷): مسیر alias قدیمی باید «دقیقاً همان گیتِ
            // فیلد canonical» را پاس کند — قبلاً is_numeric + (int) کست خام انجام
            // می‌داد: «1.9» به 1 تبدیل و به‌عنوان رأی معتبر ثبت می‌شد، در حالی که
            // فیلد canonical همان مقدار را با قاعدهٔ integer (FILTER_VALIDATE_INT)
            // رد می‌کرد — یعنی مسیر legacy از مسیر اصلی سست‌تر بود.
            // اکنون فقط مقدارِ صحیحِ کامل منتقل می‌شود؛ اعشار («1.9»/1.9)، نمای
            // علمی («1e1») و صفرهای پیشرو («007») دیگر ساکت تصحیح نمی‌شوند و
            // requiredِ voted_number درخواست را 422 می‌کند (رفتار درست: رد).
            $canonical = \filter_var($data['choice'], FILTER_VALIDATE_INT);
            if ($canonical !== false) {
                $data['voted_number'] = $canonical;
            }
        }
        // FIX-R36-W3 (F-A19c-06): default پنهان 7 حذف شد — قبلاً payload خالی/خراب
        // بی‌سروصدا رأی 7 ثبت می‌کرد (قید required این خط را به 422 تبدیل می‌کند).
        parent::__construct($data);
    }

    public function rules(): array
    {
        return [
            // FIX-R36-W3 (F-A19c-11.3): numeric -> integer (ستون‌های int).
            // FIX-S17-F05 (توصیهٔ §4.4): حد بالا با ستون DB هم‌تراh شد —
            // round_id و daily_number_id در MariaDB INT(10) UNSIGNED هستند
            // (حداکثر 4294967295)؛ مقدار بزرگ‌تر قبلاً از اعتبارسنجی رد می‌شد
            // و در INSERT با خطای خام DB می‌شکست — اکنون 422 تمیز.
            'round_id' => 'nullable|integer|min:1|max:4294967295',
            'daily_number_id' => 'nullable|integer|min:1|max:4294967295',
            'voted_number' => 'required|integer|min:1|max:49',
        ];
    }

    public function messages(): array
    {
        return [
            // FIX-S17-F05: پیام روشن برای کلاینت‌های legacy که هنوز «choice»
            // می‌فرستند — خطای required روی voted_number برایشان معنادار شود.
            'voted_number.required' => 'شماره رأی الزامی است',
            'voted_number.integer' => 'شماره رأی باید عدد صحیح باشد',
            'voted_number.min' => 'شماره رأی باید بین ۱ تا ۴۹ باشد',
            'voted_number.max' => 'شماره رأی باید بین ۱ تا ۴۹ باشد',
        ];
    }
}
