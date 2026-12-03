<?php

namespace App\Controllers\User;

use App\Contracts\WalletServiceInterface;
use App\Services\Withdrawal\WithdrawalUserService;
use App\Services\Withdrawal\WithdrawalQueryService;
use App\Services\BankCardService;
use App\Services\User\UserService;
use App\Services\AntiFraud\RiskDecisionService;
use App\Validators\Requests\CreateWithdrawalRequest;
use App\Services\Settings\AppSettings;
use Core\Logger;
use App\Controllers\User\BaseUserController;

class WithdrawalController extends BaseUserController
{
    private BankCardService $bankCardService;
    private WalletServiceInterface $walletService;
    private WithdrawalUserService $withdrawalUserService;
    private WithdrawalQueryService $withdrawalQueryService;
    private AppSettings $appSettings;

    public function __construct(
        BankCardService $bankCardService,
        WalletServiceInterface $walletService,
        WithdrawalUserService $withdrawalUserService,
        WithdrawalQueryService $withdrawalQueryService,
        UserService $userService,
        Logger $logger,
        AppSettings $appSettings
    ) {
        parent::__construct(null, null, null, null, $logger);
        $this->bankCardService = $bankCardService;
        $this->walletService = $walletService;
        $this->withdrawalUserService = $withdrawalUserService;
        $this->withdrawalQueryService = $withdrawalQueryService;
        $this->userService = $userService;
        $this->logger = $logger;
        $this->appSettings = $appSettings;
    }

    /**
     * لودر مشترک داده‌های هاب تک‌صفحه‌ای برداشت.
     * 🛡️ تکمیل معماری هاب: لیست درخواست‌ها و فرم ثبت، هر دو پنل همین صفحه هستند
     * و داده‌ی هر دو باید همیشه موجود باشد. برخلاف اکشن create، اینجا هیچ
     * ریدایرکتی وجود ندارد؛ وضعیت guard ها به ویو پاس می‌شود تا پنل فرم،
     * پیام مناسب (KYC/کارت/محدودیت روزانه) را درون‌خطی نمایش دهد.
     *
     * @return array<string, mixed>
     */
    private function hubData(int $userId): array
    {
        // FIX-S34-B14-F20 (گزارش بخش ۱۴): صفحه‌بندی تاریخچهٔ برداشت — قبلاً بدون
        // مسیر صفحه‌بندی به سقف ۵۰ رکورد محدود بود و رکوردهای قدیمی‌تر (پیگیری مالی،
        // جست‌وجوی شناسه، تماس پشتیبانی) از UI قابل دسترسی نبودند.
        $wdPage  = $this->request->int('page', 1);
        $wdPage  = max(1, $wdPage);
        $wdLimit = 10;
        $withdrawals = $this->withdrawalQueryService->getUserWithdrawals(
            $userId,
            null,
            null,
            $wdLimit,
            ($wdPage - 1) * $wdLimit
        );
        $wdTotal  = $this->withdrawalQueryService->countUserWithdrawals($userId);
        $wdPages  = max(1, (int)ceil($wdTotal / $wdLimit));

        $siteCurrency = config('site_currency', 'irt');
        $summary = $this->walletService->getWalletSummary($userId);
        $isKycVerified = $this->userService->isKycVerified($userId);
        $hasPending = $this->withdrawalQueryService->hasPendingWithdrawal($userId);
        $canWithdrawToday = (bool)($summary->can_withdraw_today ?? false);

        $cards = [];
        $hasVerifiedCards = true;
        if ($siteCurrency === 'irt') {
            $cards = $this->bankCardService->getUserCards($userId, 'verified');
            $hasVerifiedCards = !empty($cards);
        }

        $minWithdrawal = $siteCurrency === 'usdt'
            ? str_value(config('min_withdrawal_usdt', '10'))
            : str_value(config('min_withdrawal_irt', '50000'));

        return [
            'withdrawals'      => $withdrawals,
            'summary'          => $summary,
            'cards'            => $cards,
            'siteCurrency'     => $siteCurrency,
            'minWithdrawal'    => $minWithdrawal,
            'isKycVerified'    => $isKycVerified,
            'hasPending'       => $hasPending,
            'canWithdrawToday' => $canWithdrawToday,
            'hasVerifiedCards' => $hasVerifiedCards,
            // FIX-S34-B14-F20: متادیتای صفحه‌بندی تاریخچه
            'wdPage'           => $wdPage,
            'wdPages'          => $wdPages,
            'wdTotal'          => $wdTotal,
        ];
    }

    /**
     * فرم برداشت وجه — پنل create همان هاب؛ guard های مستقیم حفظ شده‌اند
     */
    public function create(): void
    {
        $userId = (int)$this->userId();

        try {
            $user = $this->userService->find($userId);

            if (!$user || !$this->userService->isKycVerified($userId)) {
                $this->session->setFlash('error', 'برای برداشت وجه ابتدا باید احراز هویت کنید');
                $this->response->redirect(url('kyc'));
                return;
            }

            if ($this->withdrawalQueryService->hasPendingWithdrawal($userId)) {
                $this->session->setFlash('error', 'شما یک درخواست برداشت در انتظار دارید');
                $this->response->redirect(url('wallet'));
                return;
            }

            $summary = $this->walletService->getWalletSummary($userId);
            if (!$summary->can_withdraw_today) {
                $this->session->setFlash('error', 'شما امروز یکبار برداشت کرده‌اید');
                $this->response->redirect(url('wallet'));
                return;
            }

            $siteCurrency = config('site_currency', 'irt');
            if ($siteCurrency === 'irt') {
                $cards = $this->bankCardService->getUserCards($userId, 'verified');
                if (empty($cards)) {
                    $this->session->setFlash('error', 'ابتدا باید کارت بانکی خود را ثبت و تأیید کنید');
                    $this->response->redirect(url('bank-cards/create'));
                    return;
                }
            }

            $this->view('user/withdrawal/create', $this->hubData($userId));

        } catch (\Throwable $e) {
            $this->logger->error('withdrawal.create.failed', [
                'channel' => 'withdrawal',
                'user_id' => $userId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.create',
            ]);
            $this->session->setFlash('error', 'خطا در بارگذاری صفحه برداشت');
            $this->response->redirect(url('wallet'));
        }
    }

    /**
     * ثبت درخواست برداشت - با Request Validation + Idempotency
     */
    public function store(): void
    {
        $userId = (int) user_id();

        try {
            $request = new CreateWithdrawalRequest($this->request->all());
            $request->setAppSettings($this->appSettings);
            
            if (!$request->validate()) {
                $this->response->json([
                    'success' => false,
                    'message' => 'خطای اعتبارسنجی',
                    'errors'  => $request->errors()
                ], 422);
                return;
            }

            // FIX-X16: safeValidated — فقط فیلدهای rules؛ _csrf_token و فیلدهای
            // تزریق‌شده (مثل status/user_id) هرگز به سرویس مالی نمی‌رسند.
            $validated = $request->safeValidated();
            $idempotencyKey = str_value($validated['idempotency_key'] ?? '');
            $requestIdHeader = $this->request->header('X-Request-ID');
            $requestId = is_string($requestIdHeader) && trim($requestIdHeader) !== ''
                ? trim($requestIdHeader)
                : 'withdrawal-' . substr(hash('sha256', $idempotencyKey), 0, 32);
            $payload = array_merge($validated, [
                // Retries carrying the same idempotency key must produce the same
                // payload fingerprint; a random server request ID caused false
                // idempotency collisions after the first committed withdrawal.
                'request_id'   => $requestId,
                'ip'           => get_client_ip(),
                'user_agent'   => get_user_agent(),
                'fingerprint'  => generate_device_fingerprint(),
            ]);

            $result = $this->withdrawalUserService->requestFromUser($userId, $payload);

            $this->response->json([
                'success' => (bool)($result['success'] ?? false),
                'message' => $result['message'] ?? 'خطا',
                'data'    => $result['data'] ?? null,
            ], !empty($result['success']) ? 200 : 422);

        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\App\Exceptions\BusinessException $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.store.business_exception',
            ]);
            $this->response->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        } catch (\App\Exceptions\TechnicalException $e) {
            // FIX-S34-B14-F14 (گزارش بخش ۱۴): خطای فنیِ زیرساخت (DB/Outbox/مدل/ساگا)
            // هرگز با متن واقعی به کاربر نمی‌رود — قبلاً RuntimeExceptionها با جزئیات
            // فنی (متن SQL/جدول/ساگا) به پاسخ وب نشت می‌کردند. متن کامل فقط در
            // لاگ/Sentry؛ کلاینت پیام عمومیِ امن می‌گیرد.
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.store.technical_exception',
            ]);
            $this->logger->error('withdrawal.technical.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            $this->response->json([
                'success' => false,
                'message' => 'خطای غیرمنتظره در پردازش درخواست رخ داد. لطفاً دوباره تلاش کنید.'
            ], 422);
        } catch (\RuntimeException $e) {
            // FIX-S34-B14-F14: RuntimeExceptionهای ساگا/کیف‌پول اینجا پیام‌های دامنهٔ
            // منتخب‌اند (موجودی ناکافی، کیف منجمد و…) — کاربر-رو می‌مانند؛ خطاهای فنی
            // از مسیر TechnicalException بالا با پیام عمومی تفکیک شده‌اند.
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.store.runtime_exception',
            ]);
            $this->logger->warning('withdrawal.business_rule.failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            $this->response->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 422);
        } catch (\Throwable $e) {
            $this->logger->error('withdrawal.request.controller.failed', [
                'channel'   => 'withdrawal',
                'user_id'   => $userId,
                'error'     => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.store',
            ]);
            $this->response->json([
                'success' => false,
                'message' => 'خطای سرور'
            ], 500);
        }
    }

    public function cancel(): void
    {
        $userId = (int) user_id();
        $withdrawalId = (int)($this->request->param('id') ?? 0);

        if ($withdrawalId <= 0) {
            $this->response->json([
                'success' => false,
                'message' => 'شناسه برداشت نامعتبر است',
            ], 422);
            return;
        }

        try {
            $result = $this->withdrawalUserService->cancelPendingWithdrawal($userId, $withdrawalId);

            $this->response->json([
                'success' => (bool)($result['success'] ?? false),
                'message' => $result['message'] ?? 'خطا در لغو برداشت',
                'data' => ['withdrawal_id' => $result['withdrawal_id'] ?? $withdrawalId],
            ], !empty($result['success']) ? 200 : 422);
        } catch (\Core\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('withdrawal.cancel.controller.failed', [
                'channel' => 'withdrawal',
                'user_id' => $userId,
                'withdrawal_id' => $withdrawalId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.cancel',
            ]);
            $this->response->json([
                'success' => false,
                'message' => 'خطای سرور در لغو برداشت'
            ], 500);
        }
    }

    public function index(): void
    {
        $userId = (int)$this->userId();

        try {
            // 🛡️ هاب تک‌صفحه‌ای: /withdrawals هم لیست و هم فرم ثبت را در پنل‌های
            // خود دارد؛ داده فرم بدون ریدایرکت (با guard های درون‌خطی) لود می‌شود.
            $this->view('user/withdrawal/index', $this->hubData($userId));

        } catch (\Throwable $e) {
            $this->logger->error('withdrawal.index.failed', [
                'channel' => 'withdrawal',
                'user_id' => $userId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
            ]);

            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, [
                'operation' => 'withdrawal.user.index',
            ]);
            $this->session->setFlash('error', 'خطا در دریافت لیست برداشت‌ها');
            $this->response->redirect(url('wallet'));
        }
    }

    public function limitsInfo(): void
    {
        $userId   = (int)user_id();
        $currency = strtoupper(str_value($this->request->get('currency', 'IRT')));
        
        if (!in_array($currency, ['IRT', 'USDT'], true)) {
            $currency = 'IRT';
        }

        $info = $this->withdrawalQueryService->getLimitsForUser($userId, $currency);

        $this->response->json([
            'success' => true,
            'limits'  => $info,
        ]);
    }

}
