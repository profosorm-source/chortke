<?php

declare(strict_types=1);

namespace App\Validators\Requests;

use App\Enums\SocialPlatform;
use App\Validators\BaseFormRequest;

class StoreSocialAccountRequest extends BaseFormRequest
{
    public function rules(): array
    {
        // FIX-F21-02-LT (بازبینی بخش ۲۱ — پیشنهاد بلندمدت، بستهٔ ۷): allow-list
        // پلتفرم از منبع واحد SocialPlatform تولید می‌شود — همان enum که
        // درپ‌داون UI (SocialAccountController::index/showCreate از
        // forSelect)، labelهای نمایش (مدل + helper) و سهمیه‌های کیفیت حساب
        // (SocialAccountService) را می‌سازد. از این پس افزودن/حذف پلتفرم =
        // یک تغییر در یک فایل؛ UI هرگز چیزی نمی‌دهد که validator نپذیرد
        // (باگ F21-02: تیک‌تاک در UI بود ولی در allow-list نبود).
        // یادداشت schema: ستون user_social_accounts.platform در DB از نوع
        // ENUM ۸مقداری است ( instagram/telegram/youtube/twitter/tiktok/
        // aparat/linkedin/other ) — مجموعهٔ cases() همین enum دقیقاً همان
        // قرارداد persistence است؛ رجیسترپذیرها ۵ مورد‌اند (aparat مالِ تسک
        // اجتماعی است؛ linkedin/other فقط سازگاری DB/label).
        return [
            'provider' => 'required|in:' . SocialPlatform::validationRule(),
            // FIX-R36-W3 (F-A19c-08): نام قاعده عمداً provider_user_id می‌ماند —
            // SocialAccountService::normalizeAccountData آن را به‌عنوان alias
            // username/account_handle مصرف می‌کند (ستون DB «provider_id» است ولی
            // این فیلد مپِ مستقیم DB نیست؛ تغییر نام = بازنویسی زنجیرهٔ کنترلر/سرویس).
            'provider_user_id' => 'required|string|min:3|max:100',
            // FIX-R36-W3 (F-A19c-08): access_token سقف نداشت و در social_accounts
            // هیچ ستونی ندارد — این مقدار هرگز persisted نمی‌شود (در
            // SocialAccountService::register داخل whitelist ستون‌ها drop می‌شود).
            // سقف + مستندسازی drop-on-floor تا کسی برای «رفع هشدار» توکن خام را
            // persist نکند؛ حذف کامل فیلد = تغییر قرارداد کلاینت (پیشنهاد جداگانه).
            'access_token' => 'nullable|string|max:1000',
        ];
    }
}
