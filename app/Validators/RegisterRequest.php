<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * RegisterRequest
 *
 * اعتبارسنجی فرم ثبت‌نام کاربر جدید.
 */
class RegisterRequest extends BaseFormRequest
{
    public function rules(): array
    {
        $minLength = int_value(config('auth.password.min_length', 12));
        return [
            'full_name' => 'required|string|min:3|max:255',
            // FIX-R18N (Task 18-N — P2 #19/18-C-10): rule «unique:users,email» حذف شد —
            // همین مسیر از validateRegister فقط برای فرم ثبت‌نام استفاده می‌شود و پیامِ
            // unique ('این ایمیل قبلاً ثبت شده است') افشای وجود ایمیل می‌داد. اعتبارِ
            // یکتایی به UNIQUE(users.email) در لایهٔ DB سپرده می‌شود و تلاش تکراری با
            // پاسخ عمومی رد می‌شود (افشا صفر؛ ثبت‌نام کاربر جدید دست‌نخورده).
            'email'     => 'required|email',
            // 🛡️ S7-FIX (F-A7-03): تطبیق تکرار رمز سمت سرور — قبلاً password_confirmation
            // از allowlist کنترلر عبور می‌کرد ولی هیچ مقایسه‌ای نمی‌شد؛ حساب با «رمزِ اول»
            // ساخته می‌شد درحالی‌که کاربر مقدار دوم را تأییدشده فرض می‌کرد.
            'password'  => "required|min:{$minLength}",
            'password_confirmation' => 'required|same:password',
            'username'  => 'nullable|string|min:3|max:64|unique:users,username',
        ];
    }

    public function validate(): bool
    {
        // Normalize email
        if (!empty($this->data['email'])) {
            $this->data['email'] = mb_strtolower(trim(str_value($this->data['email'])), 'UTF-8');
        }

        if (!parent::validate()) {
            return false;
        }

        // Password similarity check (MEDIUM-M8 Fix)
        $password = str_value($this->data['password'] ?? '');
        $policyErrors = PasswordPolicy::validate($password, [
            'username'  => $this->data['username'] ?? '',
            'email'     => $this->data['email'] ?? '',
            'full_name' => $this->data['full_name'] ?? '',
        ]);
        if (!empty($policyErrors)) {
            $this->errors['password'] = array_merge($this->errors['password'] ?? [], $policyErrors);
            return false;
        }

        return true;
    }

    public function messages(): array
    {
        $minLength = int_value(config('auth.password.min_length', 12));
        return [
            'full_name.required' => 'نام و نام خانوادگی الزامی است',
            'full_name.min'      => 'نام و نام خانوادگی باید حداقل ۳ کاراکتر باشد',
            'full_name.max'      => 'نام و نام خانوادگی بیش از حد طولانی است',
            'email.required'     => 'ایمیل الزامی است',
            'email.email'        => 'ایمیل وارد شده معتبر نیست',
            // FIX-R36-W3 (F-A19c-11.1): پیام مردهٔ 'email.unique' حذف شد —
            // قانونش با FIX-R18N (ضدافشای وجود ایمیل) برداشته شده بود و هرگز
            // fire نمی‌شد (باستانی‌شناسی گمراه‌کننده).
            'password.required'  => 'رمز عبور الزامی است',
            'password.min'       => "رمز عبور باید حداقل {$minLength} کاراکتر باشد",
            'username.min'       => 'نام کاربری باید حداقل ۳ کاراکتر باشد',
            'username.max'       => 'نام کاربری بیش از حد طولانی است',
            'username.unique'    => 'این نام کاربری قبلاً استفاده شده است',
        ];
    }
}
