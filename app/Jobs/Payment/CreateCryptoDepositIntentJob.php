<?php

declare(strict_types=1);

namespace App\Jobs\Payment;

class CreateCryptoDepositIntentJob
{
    private \App\Contracts\LoggerInterface $logger;
    private \App\Services\Settings\AppSettings $appSettings;
    private \App\Models\CryptoDepositIntent $intentModel;
    private \App\Services\CryptoDeposit\CryptoIntentSupportService $intentSupport;
    private \App\Contracts\AntiFraud\FraudGuardInterface $fraudGuard;
    /**
     * FIX-X81 (بازآرایی وابستگی حلقوی): قبلاً این Job به CryptoDepositService
     * وابسته بود در حالی‌که خود Service برای createIntent به این Job واگذار
     * می‌کرد (Service → Job → Service). اکنون اولیت‌های مشترک به
     * CryptoIntentSupportService منتقل شد و وابستگی Job به Service حذف شد.
     */
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        \App\Services\Settings\AppSettings $appSettings,
        \App\Models\CryptoDepositIntent $intentModel,
        \App\Services\CryptoDeposit\CryptoIntentSupportService $intentSupport,
        \App\Contracts\AntiFraud\FraudGuardInterface $fraudGuard
    ) {        $this->logger = $logger;
        $this->appSettings = $appSettings;
        $this->intentModel = $intentModel;
        $this->intentSupport = $intentSupport;
        $this->fraudGuard = $fraudGuard;
}

    /** @return array<string, mixed> */
public function handle(
        int $userId,
        string $network,
        string $requestedAmount,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): array {
        $network = strtoupper(trim((string)$network));
        $intentValidation = $this->validateCryptoIntentInput($userId, $network, $requestedAmount);
        if ($intentValidation !== null) {
            return $intentValidation;
        }

        // LOW-09: Defensively sanitize raw user-supplied IP addresses to safeguard system telemetry
        $cleanIp = null;
        if ($ipAddress !== null) {
            $cleanIp = \filter_var($ipAddress, \FILTER_VALIDATE_IP) ?: null;
        }

        $this->logger->info('crypto.intent.create.started', [
            'user_id' => $userId,
            'network' => $network,
            'requested_amount' => $requestedAmount
        ]);

        // 🛡️ گیت ضدتقلب تراکنش کریپتو (Velocity check & Global policies)
        $risk = $this->fraudGuard->checkAction($userId, 'crypto.deposit', [
            'amount'      => $requestedAmount,
            'currency'    => 'usdt',
            'network'     => $network,
            'ip'          => $cleanIp,
            'user_agent'  => $userAgent
        ]);

        if (!$risk['allowed']) {
            $reason = (string)($risk['reason'] ?? 'security_block');
            $this->logger->warning('crypto.intent_blocked_by_fraud_guard', [
                'user_id' => $userId,
                'amount'  => $requestedAmount,
                'reason'  => $reason
            ]);
            $reasonLabel = $reason === 'velocity_limit' ? 'تجاوز از سقف مجاز واریز کریپتو' : $reason;
            return ['success' => false, 'message' => 'امکان ثبت درخواست شارژ رمزارز به دلایل امنیتی مسدود شد. دلیل: ' . $reasonLabel];
        }

        // FIX-C101 (یافتهٔ ۱۰۱): انقضای intent به بازهٔ امن [5 دقیقه، 24 ساعت] محدود می‌شود —
        // قبلاً مقدار 0/منفی از تنظیمات، intent فوری‌منقضی و مقدار نجومی، قفل طولانی می‌ساخت.
        $expireMinutes = \App\Constants\CryptoConstants::clampIntentExpireMinutes(
            int_value($this->appSettings->get('crypto_intent_expire_minutes', \App\Constants\CryptoConstants::DEFAULT_INTENT_EXPIRE_MINUTES))
        );

        $open = $this->intentModel->getOpenIntentForUser($userId);
        if ($open && \strtotime($open->expires_at) < \time()) {
            // Auto-expire it right here to avoid blocking new intent creations (H-01)
            $this->intentModel->expireIfPassed((int)$open->id);
            $open = null;
        }

        if ($open) {
            $this->logger->info('crypto.intent.existing', [
                'user_id' => $userId,
                'intent_id' => $open->id ?? null
            ]);
            return [
                'success' => true,
                'message' => 'شما یک درخواست فعال دارید',
                // FIX-X38b: هم‌شکل‌سازی با پاسخ intent تازه (کلیدهای تخت) —
                // قبلاً فقط 'intent' تو‌در‌تو بود و JS کلیدهای تخت را می‌خواند → فرم خالی می‌ماند
                'intent_id' => (int) ($open->id ?? 0),
                'network' => $open->network ?? $network,
                'requested_amount' => $open->requested_amount ?? $requestedAmount,
                'expected_amount' => $open->expected_amount ?? null,
                'to_wallet' => $open->to_wallet ?? null,
                'expires_at' => $open->expires_at ?? null,
                'intent' => $open,
            ];
        }

        $toWallet = match ($network) {
            'BNB20' => $this->appSettings->get('site_usdt_bnb20_address'),
            'TRC20' => $this->appSettings->get('site_usdt_trc20_address'),
            'TON'   => $this->appSettings->get('site_usdt_ton_address'),
            'SOL'   => $this->appSettings->get('site_usdt_sol_address'),
            default => null,
        };
        if (!$toWallet) {
            $this->logger->error('crypto.intent.no_wallet', [
                'user_id' => $userId,
                'network' => $network
            ]);
            return ['success' => false, 'message' => 'ولت این شبکه تنظیم نشده است'];
        }

        // FIX-X71 (بحرانی-پیکربندی): اعتبارسنجی فرمت آدرس ولت سایت پیش از حلقهٔ
        // تولید intent. آدرس پیکربندی‌شده‌ی TRC20 (۳۲ کاراکتر) فرمت معتبر
        // TRON (T + ۳۳ base58 = ۳۴ کاراکتر) را نداشت → InvalidArgumentException
        // در validateIntentData → همهٔ intentها با «خطای سیستمی» fail می‌شدند
        // و کل قابلیت واریز کریپتو مرده بود. اکنون خطای پیکربندیِ صریح
        // به ادمین گزارش می‌شود (لاگ config) و پیام کاربر شفاف است.
        $walletFormatPatterns = [
            'BNB20' => '/^0x[a-f0-9]{40}$/i',
            'TRC20' => '/^T[1-9A-HJ-NP-Za-km-z]{33}$/',
            'TON'   => '/^(?:0:-?[a-f0-9]{64}|[EU]Q[A-Za-z0-9_-]{46})$/',
            'SOL'   => '/^[1-9A-HJ-NP-Za-km-z]{32,44}$/',
        ];
        $pattern = $walletFormatPatterns[$network] ?? null;
        if ($pattern !== null && !preg_match($pattern, str_value($toWallet))) { // 🛡️ FIX-PS-C2
            $this->logger->error('crypto.intent.site_wallet_invalid', [
                'channel'    => 'crypto',
                'config'     => true,
                'user_id'    => $userId,
                'network'    => $network,
                'address_len' => strlen(str_value($toWallet)), // 🛡️ FIX-PS-C2
                'hint'       => 'مقدار تنظیم‌شدهٔ ولت سایت با فرمت شبکه مطابقت ندارد — لطفاً از پنل مدیریت تنظیمات اصلاح شود',
            ]);
            return ['success' => false, 'message' => 'آدرس ولت سایت برای این شبکه نامعتبر پیکربندی شده است. لطفاً به پشتیبانی اطلاع دهید.'];
        }

        // H-01: Auto-cleanup expired intents before creating a new one to prevent memory leak / stale claims
        try {
            $this->cleanupExpiredIntents();
        } catch (\Throwable $cleanupErr) {
            $this->logger->warning('crypto.intent.cleanup.failed', ['error' => $cleanupErr->getMessage()]);
        }

        $maxRetryIntents = max(1, int_value($this->appSettings->get('crypto_intent_max_retries', 5)));
        $attempt = 0;
        $id = null;
        $expected = null;
        $expiresAt = null;

        try {
            while ($attempt < $maxRetryIntents) {

                try {
                    // Generate a unique expected amount candidate
                    $expected = $this->intentSupport->generateUniqueAmount($network, $requestedAmount);
                    $this->intentModel->validateIntentData($network, $expected, str_value($toWallet));
                    $expiresAt = \date('Y-m-d H:i:s', \time() + ($expireMinutes * 60));

                    // FIX-R36-W3 (F-A17-08): create اتمیک شرطی به‌جای check-then-create —
                    // دو درخواست هم‌زمان دیگر نمی‌توانند دو intent باز بسازند؛
                    // گارد NOT EXISTS داخل خود INSERT ارزیابی می‌شود.
                    $id = $this->intentModel->createIfNoOpenIntent([
                        'user_id' => $userId,
                        'currency' => 'USDT',
                        'amount' => $requestedAmount,
                        'address' => $toWallet,
                        'network' => $network,
                        'requested_amount' => $requestedAmount,
                        'expected_amount' => $expected,
                        'to_wallet' => $toWallet,
                        'expires_at' => $expiresAt,
                        'ip_address' => $cleanIp,
                        'user_agent' => $userAgent,
                        'created_at' => \date('Y-m-d H:i:s'),
                        'updated_at' => \date('Y-m-d H:i:s'),
                    ]);

                    if ($id > 0) {
                        // FIX-S33-M10 (گزارش بخش ۱۳): بستن پنجرهٔ مسابقهٔ «مبلغ یکتا» —
                        // قفل cache مبلغ پیش از INSERT آزاد می‌شود؛ اگر در همین فاصله
                        // کاربر دیگری همان (network, expected_amount) را درج کرده باشد
                        // (اینندکس‌ها UNIQUE نیستند)، ردیف تازه‌ی خودمان را حذف و با
                        // مبلغ بعدی تلاش می‌کنیم (همان سقف maxRetryIntents). بدون این
                        // بازبینی، دو کاربر می‌توانستند یک مبلغ دقیق یکسان بگیرند و
                        // تطبیق تراکنش بلاکچین با کاربر مبهم شود.
                        try {
                            if ($this->intentModel->countAmountCollisionExcluding((int)$id, $network, (string)$expected) > 0
                                && $this->intentModel->deleteOwnOpenIntent((int)$id)) {
                                $this->logger->warning('crypto.intent.amount_collision_window_detected', [
                                    'user_id' => $userId,
                                    'network' => $network,
                                    'attempt' => $attempt + 1,
                                ]);
                                $id = null;
                                $expected = null;
                                $attempt++;
                                if ($attempt >= $maxRetryIntents) {
                                    throw new \RuntimeException("امکان تولید درخواست واریز منحصر به فرد به دلیل ترافیک بالا در این لحظه وجود ندارد. لطفا مجددا تلاش کنید.");
                                }
                                continue;
                            }
                        } catch (\RuntimeException $collisionErr) {
                            throw $collisionErr;
                        } catch (\Throwable $collisionCheckErr) {
                            // بازبینی هرگز ساختِ intent سالم را نمی‌شکند (defense-only)
                            $this->logger->warning('crypto.intent.amount_collision_check_failed', [
                                'error' => $collisionCheckErr->getMessage(),
                            ]);
                        }
                        break; // Success! Exit retry loop
                    }

                    // مسابقه باخته شد: intent باز دیگری برنده شده. مثل شاخهٔ
                    // «شما یک درخواست فعال دارید» پاسخ بده (رفتار تکرار-سازگار).
                    $winner = $this->intentModel->getOpenIntentForUser($userId);
                    if ($winner !== null) {
                        $this->logger->info('crypto.intent.race_lost_existing_kept', [
                            'user_id' => $userId,
                            'winner_intent_id' => (int)($winner->id ?? 0),
                        ]);
                        return [
                            'success' => true,
                            'message' => 'شما یک درخواست فعال دارید',
                            'intent_id' => (int)($winner->id ?? 0),
                            'network' => $winner->network ?? $network,
                            'requested_amount' => $winner->requested_amount ?? $requestedAmount,
                            'expected_amount' => $winner->expected_amount ?? null,
                            'to_wallet' => $winner->to_wallet ?? null,
                            'expires_at' => $winner->expires_at ?? null,
                            'intent' => $winner,
                        ];
                    }
                    // برنده در همین فاصله منقضی/claim شده — transient؛ با مقدار
                    // یکتای بعدی دوباره تلاش کن (همان سقف maxRetryIntents).
                    $attempt++;
                    if ($attempt >= $maxRetryIntents) {
                        throw new \RuntimeException("امکان تولید درخواست واریز منحصر به فرد به دلیل ترافیک بالا در این لحظه وجود ندارد. لطفا مجددا تلاش کنید.");
                    }
                    continue;
                } catch (\Exception $e) {

                    // If it is a duplicate entry exception (23000), let's retry
                    if ($e instanceof \PDOException && ($e->getCode() === '23000' || \str_contains($e->getMessage(), 'Duplicate entry'))) {
                        $attempt++;
                        if ($attempt >= $maxRetryIntents) {
                            throw new \RuntimeException("امکان تولید درخواست واریز منحصر به فرد به دلیل ترافیک بالا در این لحظه وجود ندارد. لطفا مجددا تلاش کنید.");
                        }
                        continue; // Retry with next attempt
                    }
                    throw $e; // Rethrow other exceptions
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('crypto.intent.create.failed', [
                'channel' => 'crypto',
                'user_id' => $userId,
                'network' => $network,
                'requested_amount' => $requestedAmount,
                'error' => $e->getMessage(),
                'exception' => \get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return ['success' => false, 'message' => ($e instanceof \RuntimeException) ? $e->getMessage() : 'خطای سیستمی در ساخت درخواست'];
        }

        $this->logger->info('crypto.intent.created', [
            'user_id' => $userId,
            'intent_id' => $id,
            'network' => $network,
            'requested_amount' => $requestedAmount,
            'expected_amount' => $expected,
            'expires_at' => $expiresAt
        ]);

        return [
            'success' => true,
            'message' => 'Intent ساخته شد',
            'intent_id' => (int) $id,
            'network' => $network,
            'requested_amount' => $requestedAmount,
            'expected_amount' => $expected,
            'to_wallet' => $toWallet,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validateCryptoIntentInput(int $userId, string $network, string $requestedAmount): ?array
    {
        if ($userId <= 0) {
            return ['success' => false, 'message' => 'کاربر نامعتبر است'];
        }

        $networkDefaults = [
            'TRC20' => true,
            'BNB20' => true,
            'TON' => false,
            'SOL' => false,
        ];
        if (!array_key_exists($network, $networkDefaults)) {
            return ['success' => false, 'message' => 'شبکه نامعتبر است'];
        }
        // Admin-managed settings can enable a shipped network without a code
        // deploy. Defaults preserve the existing feature policy (TRC20/BNB20).
        $configured = $this->appSettings->get('crypto_network_' . strtolower($network) . '_enabled', $networkDefaults[$network] ? 'true' : 'false');
        $enabled = is_bool($configured) ? $configured : filter_var($configured, FILTER_VALIDATE_BOOLEAN);
        if (!$enabled) {
            return ['success' => false, 'message' => 'این شبکه در حال حاضر توسط مدیریت غیرفعال است'];
        }

        if (!is_numeric($requestedAmount) || \bccomp($requestedAmount, '0', 8) <= 0) {
            return ['success' => false, 'message' => 'مبلغ واریز باید مثبت باشد'];
        }

        $minRaw = $this->appSettings->get('min_crypto_deposit_usdt', 1);
        $min = is_numeric($minRaw) ? (string)$minRaw : '1';
        if (\bccomp($requestedAmount, $min, 8) < 0) {
            return ['success' => false, 'message' => "حداقل مبلغ واریز {$min} USDT است"];
        }

        return null;
    }

    private function cleanupExpiredIntents(): int
    {
        return $this->intentSupport->cleanupExpiredIntents();
    }

}
