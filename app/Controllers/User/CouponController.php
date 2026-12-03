<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Services\Shared\CouponService;
use App\Models\CouponRedemption;
use App\Controllers\User\BaseUserController;
use Core\Database;

class CouponController extends BaseUserController
{
    private CouponService $couponService;
    private CouponRedemption $redemptionModel;

    public function __construct(
        CouponRedemption $redemptionModel,
        CouponService $couponService,
        ?\App\Contracts\LoggerInterface $logger = null
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->couponService = $couponService;
        $this->redemptionModel = $redemptionModel;
    }

    /**
     * اعتبارسنجی کوپن (AJAX)
     * POST /user/coupons/validate
     */
    public function validate(): void
    {
        // 🛡️ FIX-S15-4: سهمیهٔ اختصاصی حدس‌زنی کد (۱۰/دقیقه per user) — قبل از هر
        // پردازشی؛ مسیرهای /coupons/validate و /coupons/apply هر دو به همین متد
        // می‌رسند. سقف عمومی ۶۰/دقیقهٔ گروه مسیر لایهٔ دوم باقی می‌ماند.
        \App\Policies\RateLimitPolicy::enforce('coupon_validate', (int) user_id(), true);

        // FIX-R19-A4-4: خواندن JSON از لایهٔ Request (X160) — نه php://input خام
        $decoded = $this->request->json();
        $data = is_array($decoded) ? $decoded : [];

        // 📜 قرارداد واحد ورودی (RULES §۱۸)
        $request = new \App\Validators\Requests\ValidateCouponRequest($data);
        if (!$request->validate()) {
            $errors = $request->errors();
            $firstValue = reset($errors);
            $firstError = is_array($firstValue) ? reset($firstValue) : $firstValue;
            $this->response->json([
                'success' => false,
                'message' => is_string($firstError) && $firstError !== '' ? $firstError : 'اطلاعات ارسالی ناقص است',
            ]);
            return;
        }
        $validated = $request->safeValidated(); // FIX-X16
        $code = trim(str_value($validated['code'] ?? ''));
        $amount = str_value($validated['amount'] ?? 0);
        $currency = str_value($validated['currency'] ?? '') ?: 'irt';
        $applicableTo = str_value($validated['applicable_to'] ?? '') ?: 'all';
        $userId = (int) user_id();

        $result = $this->couponService->validateAndCalculate(
            $code,
            $amount,
            $currency,
            $userId,
            $applicableTo
        );

        if ($result['valid']) {
            $this->response->json([
                'success' => true,
                'data' => [
                    'coupon_id' => $result['coupon_id'],
                    'coupon_code' => $result['coupon_code'],
                    'original_amount' => $result['original_amount'],
                    'discount_amount' => $result['discount_amount'],
                    'final_amount' => $result['final_amount'],
                    'validation_token' => $result['validation_token']
                ],
                'message' => sprintf('کد تخفیف با موفقیت اعمال شد. تخفیف: %s', number_format(float_value($result['discount_amount'] ?? 0)))
            ]);
        } else {
            $this->response->json([
                'success' => false,
                'message' => $result['error']
            ]);
        }
    }

    /**
     * تاریخچه استفاده از کوپن‌ها
     * GET /user/coupons/history
     */
    public function history(): void
    {
        $userId = (int) user_id();
        $history = $this->redemptionModel->getUserHistory($userId);

        // CSP Rendering Bug Fix: استفاده از $this->view جهت انتساب صحیح خروجی به شیء Response
        $this->view('user/coupons/history', [
            'history' => $history,
            'user' => auth()
        ]);
    }

    /**
     * Master E2E Functional Browser Verification for Section 8.3 Coupon Bounded Domain Operations (CP-01 to CP-06)
     */
}
