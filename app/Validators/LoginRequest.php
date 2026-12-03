<?php

declare(strict_types=1);

namespace App\Validators;

/**
 * LoginRequest
 *
 * اعتبارسنجی فرم ورود به سیستم.
 *
 * FIX-R36-W3 (F-A19c-09): قرارداد واقعی این کلاس ترکیبی است و نباید فریب
 * ظاهرش را خورد:
 *  ۱) validate() کاملاً override می‌شود و هرگز parent::validate()/Factory را
 *     صدا نمی‌زند ⇒ rules()/messages() به‌عنوان «قواعد اجراشونده» مرده‌اند؛
 *  ۲) با این حال rules() نقش دومِ حیاتی دارد: کلیدهایش allowlist
 *     safeValidated() هستند (FIX-X16) — کلاینت AuthController::login پس از
 *     validate() فقط password/remember را از safeValidated() می‌خواند؛ حذف
 *     'remember' از rules همان باگ تاریخی PS-fix را بازتولید می‌کند؛
 *  ۳) 'identifier' اینجا فقط presence/length چک می‌شود و هیچ‌جا مصرف
 *     نمی‌شود — ورود فقط با ایمیل است (AuthController::login از $request->str('email')
 *     و findByCredentials(email) استفاده می‌کند). اتصال login با نام‌کاربری =
 *     تصمیم محصول؛ تا آن زمان این فیلد ورودیِ پذیرفته-بی‌اثر است.
 */
class LoginRequest extends BaseFormRequest
{
    public function rules(): array
    {
        // ⚠️ اجرا نمی‌شوند (validate() override است) — صرفاً allowlist
        // safeValidated() + قرارداد مستند. حذف کلیدها = سقوط فیلد از خروجی.
        return [
            'password' => 'required|string',
            // PS-fix (e2e کشف کرد): «remember» باید در rules اعلام شود تا از فیلتر
            // safeValidated() عبور کند — پیش از این چک‌باکس «مرا به خاطر بسپار»
            // همیشه نادیده گرفته می‌شد و توکن remember هرگز صادر نمی‌شد (قرارداد
            // H-03: توکن فقط پس از تأیید عامل دوم برای یادآوریِ صریح صادر می‌شود).
            'remember' => 'nullable|string',
        ];
    }

    public function validate(): bool
    {
        // Normalize before running rules
        if (!empty($this->data['email'])) {
            $this->data['email'] = mb_strtolower(trim(str_value($this->data['email'])), 'UTF-8');
        }
        if (!empty($this->data['identifier'])) {
            $this->data['identifier'] = mb_strtolower(trim(str_value($this->data['identifier'])), 'UTF-8');
        }

        // At least email or identifier must exist
        if (empty($this->data['email']) && empty($this->data['identifier'])) {
            $this->errors['login'][] = 'نام کاربری یا ایمیل الزامی است.';
            return false;
        }

        // MEDIUM-05 Fix: Prevent DoS from extremely large inputs
        if (!empty($this->data['email']) && strlen(str_value($this->data['email'])) > 255) {
            $this->errors['login'][] = 'ایمیل نامعتبر است (بیش از حد طولانی).';
            return false;
        }
        if (!empty($this->data['identifier']) && strlen(str_value($this->data['identifier'])) > 255) {
            $this->errors['login'][] = 'شناسه کاربری نامعتبر است (بیش از حد طولانی).';
            return false;
        }

        if (empty($this->data['password'])) {
            $this->errors['password'][] = 'رمز عبور الزامی است.';
            return false;
        }
        // Prevent bcrypt CPU exhaustion
        if (strlen(str_value($this->data['password'])) > 255) {
            $this->errors['password'][] = 'رمز عبور نامعتبر است (بیش از حد طولانی).';
            return false;
        }

        $this->validated = $this->data;
        return true;
    }

    public function messages(): array
    {
        return [];
    }
}
