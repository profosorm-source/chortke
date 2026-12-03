<?php

declare(strict_types=1);

namespace App\Validators;

use Core\Validator;
use Core\Exceptions\ValidationException;
use App\Contracts\ValidatorFactoryInterface;

abstract class BaseFormRequest
{
    /** @var array<string, mixed> */
    protected array $data;
    /** @var array<string, list<string>> */
    protected array $errors = [];
    /** @var array<string, mixed>|null */
    protected ?array $validated = null;

    private static ?ValidatorFactoryInterface $validatorFactory = null;

    /** @param array<string, mixed> $data */
    public function __construct(array $data = []) {
        $this->data = $data;
    }

    /**
     * تنظیم ValidatorFactory سراسری — باید در bootstrap/AppServiceProvider فراخوانی شود
     */
    public static function setValidatorFactory(ValidatorFactoryInterface $factory): void
    {
        self::$validatorFactory = $factory;
    }

    /** @return array<string, mixed> */
    abstract public function rules(): array;

    /** @return array<string, mixed> */
    public function messages(): array
    {
        return [];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function validate(): bool
    {
        if (!$this->authorize()) {
            $this->errors = ['authorization' => ['Unauthorized request.']];
            return false;
        }

        if (self::$validatorFactory !== null) {
            $validator = self::$validatorFactory->make($this->data, $this->rules(), $this->messages());
        } else {
            // FIX-P4-3: در مسیر fallback هم پیام‌های سفارشی همراه سازنده پاس داده شوند
            $validator = new Validator($this->data, $this->rules(), null, $this->messages());
        }

        if ($validator->fails()) {
            $this->errors = $validator->errors();
            return false;
        }

        $this->validated = $validator->validated();
        return true;
    }

    /**
     * Validate and throw ValidationException on failure.
     * Simplifies controller code: one call instead of validate()+if(fails()).
     *
     * @return array Validated data
     * @throws ValidationException
     */
    /** @return array<string, mixed> */
    public function validateOrFail(): array
    {
        if (!$this->validate()) {
            throw new ValidationException(
                $this->errors,
                'اطلاعات ورودی نامعتبر است'
            );
        }
        return $this->validated ?? [];
    }

    /** @return array<string, mixed> */
    public function validated(): array
    {
        return $this->validated ?? [];
    }

    /**
     * FIX-M1M2: دسترسی صریح و نام‌دار به ورودی خام.
     * validated() دیگر هرگز ورودی تیم را تحویل نمی‌دهد؛ اگر مصرف‌کننده‌ای
     * آگاهانه به دادهٔ تیم نیاز دارد، باید این متد را صریحاً صدا بزند.
     *
     * @return array<string, mixed>
     */
    public function input(): array
    {
        return $this->data;
    }

    /**
     * 🛡️ FIX-X16: تنها فیلدهای تعریف‌شده در rules() را برمی‌گرداند.
     *
     * ریشهٔ X11: Validator::data() کل ورودی خام را برمی‌گرداند (شامل _csrf_token و
     * هر فیلد اضافهٔ فرم) و validated() همان را به کنترلر می‌دهد. هر مسیری که
     * آرایه را wholesale به سرویس/مدل پاس دهد یا INSERT خام می‌کند («Unknown column
     * _csrf_token») یا در بدترین حالت mass-assignment می‌شود.
     *
     * کنترلرهای حساس مالی/ادمین به‌تدریج به این متد مهاجرت می‌کنند (ران ۱۴:
     * Withdrawal/Investment/Lottery/Transfer/Coupon/BankCard/SocialTask/
     * Admin.Lottery/Admin.Notification).
     *
     * @return array<string, mixed>
     */
    public function safeValidated(): array
    {
        $data = $this->validated ?? [];
        if ($data === []) {
            return [];
        }

        $safe = [];
        foreach (array_keys($this->rules()) as $field) {
            if (is_string($field) && array_key_exists($field, $data)) {
                $safe[$field] = $data[$field];
            }
        }

        return $safe;
    }

    public function fails(): bool
    {
        return !empty($this->errors);
    }

    /** @return array<string, mixed> */
    public function errors(): array
    {
        return $this->errors;
    }
}
