<?php

namespace App\Controllers\User;

use App\Models\UserLevel;
use App\Models\UserLevelHistory;
use App\Services\User\UserLevelService;
use App\Controllers\User\BaseUserController;

class LevelController extends BaseUserController
{
    private \App\Services\User\UserLevelService $levelService;
    private \App\Models\UserLevel $levelModel;
    private \App\Models\UserLevelHistory $historyModel;

    public function __construct(
        \App\Services\User\UserLevelService $levelService,
        \App\Models\UserLevel $levelModel,
        \App\Models\UserLevelHistory $historyModel
    , ?\App\Contracts\LoggerInterface $logger = null) {
        parent::__construct(null, null, null, null, $logger);
        $this->levelService  = $levelService;
        $this->levelModel    = $levelModel;
        $this->historyModel  = $historyModel;
    }

    /**
     * صفحه سطح‌بندی کاربر
     */
    public function index(): string
    {
                $userId = (int)$this->userId();

        $progress = $this->levelService->getProgress($userId);
        $allLevels = $this->levelModel->all([]);
        $history = $this->historyModel->getByUser($userId, 15, 0);
        $bonuses = $this->levelService->getUserBonuses($userId);

        $currencyMode = setting('currency_mode', 'irt');

        return view('user.level.index', [
            'progress' => $progress,
            'allLevels' => $allLevels,
            'history' => $history,
            'bonuses' => $bonuses,
            'currencyMode' => $currencyMode,
        ]);
    }

    /**
     * خرید سطح (Ajax)
     */
    public function purchase(): void
    {
                        
        $decodedBody = json_decode((file_get_contents('php://input') ?: ''), true);
        $body = is_array($decodedBody) ? $decodedBody : [];

        // 📜 قرارداد واحد ورودی: FormRequest + قید الفبای ارز (irt/usdt).
        $request = new \App\Validators\Requests\PurchaseLevelRequest($body);
        if (!$request->validate()) {
            $errors = $request->errors();
            $firstValue = reset($errors);
            $firstError = is_array($firstValue) ? reset($firstValue) : $firstValue;
            $this->response->json(['success' => false, 'message' => is_string($firstError) && $firstError !== '' ? $firstError : 'اطلاعات ورودی نامعتبر است', 'errors' => $errors], 422);
            return;
        }
        $validated = $request->safeValidated();
        $levelSlug = str_value($validated['level'] ?? '');
        // FIX-R7: ارز پیش‌فرض خرید سطح = ارز فعال پروژه (currency_mode؛ پیش‌فرض irt)
        // — کاربر همچنان می‌تواند صریحاً انتخاب کند؛ فقط fallback از حالت پروژه می‌آید.
        $currency = str_value($validated['currency'] ?? '') ?: (\function_exists('currency_active') ? currency_active() : 'irt');



        $userId = (int)$this->userId();
        $result = $this->levelService->purchaseLevel($userId, $levelSlug, $currency);

        $statusCode = $result['success'] ? 200 : 422;
        $this->response->json($result, $statusCode);
    }
}