<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\LoggerInterface;
use Core\Database;
use App\Models\BankCard;
use App\Models\ManualDeposit;
use App\Services\OutboxService;
use App\Services\Payment\PaymentService;
use App\Services\Settings\AppSettings;

class ManualDepositService
{
    private Database $db;
    private LoggerInterface $logger;
    private \App\Services\Shared\IdempotencyService $idempotencyService;
    private PaymentService $paymentService;
    private ?AppSettings $appSettings;
    private \Core\Encryption $encryption;
 
    /**
     * ROOT FIX (principled): Centralized `toObject` helper (standard pattern).
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if ($data instanceof \stdClass) return $data;
        if (is_object($data) || is_array($data)) return (object)(array)$data;
        return (object)[$data];
    }

    public function __construct(
        Database $db,
        LoggerInterface $logger,
        PaymentService $paymentService,
        \App\Services\Shared\IdempotencyService $idempotencyService,
        ?AppSettings $appSettings = null,
        ?\Core\Encryption $encryption = null
    ) {
        $this->db = $db;
        $this->logger = $logger;
        $this->paymentService = $paymentService;
        $this->idempotencyService = $idempotencyService;
        $this->appSettings = $appSettings;
        $this->encryption = $encryption ?? app(\Core\Encryption::class);
    }

    /**
     * آب‌رسانی رکوردهای واریز دستی برای نمایش ادمین:
     *  - card_number رمزنگاری‌شده (v2:...) به ماسک «XXXX-****-****-XXXX» تبدیل می‌شود
     *    (قبلاً مقدار خام ciphertext با substr در ویو نمایش داده می‌شد)
     *  - reference_number به‌عنوان نام مستعار tracking_code در دسترس قرار می‌گیرد
     */
    private function hydrateDepositRow(\stdClass $row): \stdClass
    {
        // کارت می‌تواند حذف‌شده باشد (LEFT JOIN → card_id خالی)
        if (!empty($row->card_number)) {
            $row->card_number_masked = $this->maskCardNumber((string)$row->card_number, (int)($row->id ?? 0));
        } else {
            $row->card_number_masked = null;
        }

        // سازگاری ویوی review.php که فیلد reference_number را می‌خواند
        if (!isset($row->reference_number) || $row->reference_number === null || $row->reference_number === '') {
            $row->reference_number = $row->tracking_code ?? null;
        }

        return $row;
    }

    /**
     * ماسک امن شماره کارت از مقدار رمزنگاری‌شده — برای نمایش ادمین.
     * مقدار کامل هرگز decrypt و نمایش داده نمی‌شود.
     */
    public function maskCardNumber(string $encryptedCardNumber, int $contextId = 0): ?string
    {
        $plain = $this->encryption->tryDecrypt($encryptedCardNumber);
        if ($plain === null) {
            $this->logger->error('manual_deposit.decrypt.card_failed', [
                'deposit_id' => $contextId,
            ]);
            return '[خوانده نشد]';
        }
        $digits = preg_replace('/\D+/', '', $plain) ?? ''; // 🛡️ FIX-PS-C2: preg_replace می‌تواند null بدهد
        return strlen($digits) >= 8
            ? substr($digits, 0, 4) . '-****-****-' . substr($digits, -4)
            : '****';
    }

    /**
     * 🛡️ FIX-PS-C2: داک‌بلاک تک‌خطی قبلی @return را ثبت نمی‌کرد (تگ وسط خط).
     *
     * @param list<mixed> $rows
     * @return list<\stdClass>
     */
    private function hydrateDepositRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $obj = $this->toObject($r);
            if ($obj !== null) {
                $out[] = $this->hydrateDepositRow($obj);
            }
        }
        return $out;
    }

    /**
     * ثبت یک درخواست واریز دستی جدید.
     */
    /** حداقل مبلغ واریز (تومان) — هم‌ارزش قانون فرم وب (C03-باگ۱: باید در لایهٔ سرویس هم باشد) */
    private const MIN_AMOUNT = '10000';

    /** پیش‌فرض سقفِ الزامِ رسید در نبودِ تنظیم (C03-باگ۲) */
    private const RECEIPT_THRESHOLD_DEFAULT = '5000000';

    /** فقط مسیرِ تولیدشدهٔ UploadService (C03-باگ۱: receipt_path کلاینت پذیرفته نمی‌شود) */
    private const RECEIPT_PATH_PATTERN = '#^receipts/[a-f0-9]{8,64}\.(jpg|png|webp|gif)$#i';

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(int $userId, array $data, ?string $receiptPath = null): array
    {
        $bankCardId   = int_value($data['bank_card_id'] ?? 0);
        $amount       = str_value($data['amount'] ?? '0');
        $trackingCode = trim(str_value($data['tracking_code'] ?? ''));
        $description  = trim(mb_substr(str_value($data['user_description'] ?? ''), 0, 500));

        // FIX-S33-R17 (گزارش بخش ۱۳): لحظهٔ واریز بانکی اعلامی کاربر — فرم دو فیلد
        // required دارد (deposit_date/deposit_time) ولی کنترلر/سرویس آن‌ها را دور
        // می‌ریختند و INSERT فقط NOW() ثبت می‌کرد؛ زمان بانکی گم و تطبیق رسید مخدوش
        // می‌شد. اکنون parse دقیق + گارد «آینده ممنوع» + ذخیره در ستون deposited_at
        // (مایگریشن 2026_10_07_0002).
        $depositDate = trim(str_value($data['deposit_date'] ?? ''));
        $depositTime = trim(str_value($data['deposit_time'] ?? ''));
        $depositedAt = null;
        if ($depositDate !== '' && $depositTime !== '') {
            $parsedTs = strtotime($depositDate . ' ' . $depositTime);
            $validFormat = preg_match('/^\d{4}-\d{2}-\d{2}$/', $depositDate) === 1
                && preg_match('/^\d{2}:\d{2}$/', $depositTime) === 1;
            if (!$validFormat || $parsedTs === false) {
                return ['success' => false, 'message' => 'تاریخ یا ساعت واریز بانکی نامعتبر است'];
            }
            if ($parsedTs > time() + 3600) {
                return ['success' => false, 'message' => 'تاریخ واریز بانکی نمی‌تواند در آینده باشد'];
            }
            $depositedAt = date('Y-m-d H:i:s', $parsedTs);
        }

        // ─────────────────────────────────────────────────────────────────────
        // C03-باگ۱: گاردهای پول در خود سرویس (وب و API هر دو از همین مسیر).
        // پیش‌تر فقط وب آن‌ها را داشت و API می‌توانست کارت تأییدنشده/مالِ
        // دیگران، مبلغ ۱ تومانی و receipt_path دلخواه ثبت کند.
        // (W4-D: واحد داخلی تومان است — «ریال» در کامنتِ قدیمی واژهٔ به‌جامانده بود.)
        // ─────────────────────────────────────────────────────────────────────
        if ($bankCardId <= 0) {
            return ['success' => false, 'message' => 'انتخاب کارت بانکی الزامی است'];
        }
        // FIX-R36-W3 (F-A1-12): نرمال‌سازی کانال‌محورِ سرویس — این سرویس گیتِ مشترکِ وب+API
        // است و قبلاً الگویش تا ۸ رقم اعشار را می‌پذیرفت (API از فرم-ولیدیتور وب عبور
        // نمی‌کند). شارژ دستی هم مثل شارژ آنلاین فقط «تومانِ صحیح» می‌پذیرد تا ردیف
        // اعشاریِ غیرقابل‌تسویه ساخته نشود.
        if (!preg_match('/^\d{1,16}$/', $amount) || bccomp($amount, '0', 8) <= 0) {
            return ['success' => false, 'message' => 'مبلغ واریز نامعتبر است؛ مبلغ باید عدد صحیح تومان و بدون اعشار باشد'];
        }
        if (bccomp($amount, self::MIN_AMOUNT, 8) < 0) {
            return ['success' => false, 'message' => 'حداقل مبلغ واریز ۱۰,۰۰۰ تومان است'];
        }
        if ($trackingCode === '' || mb_strlen($trackingCode) > 128) {
            return ['success' => false, 'message' => 'شماره پیگیری الزامی است (حداکثر ۱۲۸ کاراکتر)'];
        }

        // کارت باید «تأییدشده» و «متعلق به همین کاربر» باشد (الگوی findVerifiedCardForUser وب).
        $card = $this->toObject($this->db->fetch(
            'SELECT id, user_id, status FROM bank_cards WHERE id = ? LIMIT 1',
            [$bankCardId]
        ));
        if ($card === null || (int)($card->user_id ?? 0) !== $userId || ($card->status ?? '') !== 'verified') {
            return ['success' => false, 'message' => 'کارت بانکی نامعتبر است؛ باید کارت تأییدشده‌ی خودتان باشد'];
        }

        // C03-باگ۱: رسید فقط خروجی UploadService (مسیر استاندارد)، نه هر رشته‌ای از کلاینت.
        if ($receiptPath !== null && trim($receiptPath) !== '') {
            if (!preg_match(self::RECEIPT_PATH_PATTERN, trim($receiptPath))) {
                return ['success' => false, 'message' => 'مسیر فایل رسید نامعتبر است'];
            }
        } else {
            // C03-باگ۲: رسید برای مبالغ بالای سقف اجباری است (تأیید کور ممنوع).
            $threshold = $this->appSettings?->get('manual_deposit_receipt_threshold', self::RECEIPT_THRESHOLD_DEFAULT)
                ?? self::RECEIPT_THRESHOLD_DEFAULT;
            $threshold = is_numeric($threshold) ? (string)$threshold : self::RECEIPT_THRESHOLD_DEFAULT;
            if (bccomp($amount, $threshold, 8) >= 0) {
                return [
                    'success' => false,
                    'message' => 'برای واریزهای بالای ' . number_format((float)$threshold) . ' تومان، تصویر فیش واریز الزامی است',
                ];
            }
        }

        // C03-باگ۶: کلید idempotencyِ پیش‌فرض به‌جای hash کل payload (حاوی توضیح کاربر)،
        // روی «شماره پیگیری» استوار است؛ تغییر توضیح = ردیف تکراری نمی‌سازد.
        $explicitKey = $data['idempotency_key'] ?? null;
        $explicitKey = is_string($explicitKey) && trim($explicitKey) !== '' ? trim($explicitKey) : null;
        $effectiveIdempotencyKey = $explicitKey ?: 'tracking_' . $trackingCode;

        return $this->idempotencyService->executeWithTransaction(
            'manual_deposit.create',
            $userId,
            [
                'bank_card_id'  => $bankCardId,
                'amount'        => $amount,
                'tracking_code' => $trackingCode,
            ],
            function () use ($userId, $bankCardId, $amount, $trackingCode, $description, $receiptPath, $depositedAt) {
                // C03-باگ۵: هم‌زمان فقط یک درخواست در انتظار (پیش‌تر ده‌ها pending ممکن بود).
                if ((new ManualDeposit($this->db))->hasPendingDeposit($userId, true)) {
                    return ['success' => false, 'message' => 'در حال حاضر یک درخواست واریز در انتظار بررسی دارید؛ پس از تعیین تکلیف آن، دوباره تلاش کنید'];
                }

                // C03-باگ۶: پیش‌چک تکراری بودن شماره پیگیری → پیام فارسی به‌جای خطای خام UNIQUE.
                $dup = $this->db->fetch(
                    'SELECT id FROM manual_deposits WHERE tracking_code = ? LIMIT 1',
                    [$trackingCode]
                );
                if ($dup !== null && $dup !== false) {
                    return ['success' => false, 'message' => 'این شماره پیگیری قبلاً ثبت شده است'];
                }

                try {
                    // FIX-X182 (راند ۴۷): مُهر وعدهٔ SLA در لحظهٔ ثبت — مقدار تنظیم
                    // پنل ادمین فقط برای این درخواست منجمد می‌شود (صداقت تنظیمی).
                    $slaMinutes = max(1, int_value(setting('manual_deposit_sla_minutes', 120)));
                    $stmt = $this->db->prepare(
                        "INSERT INTO manual_deposits
                            (user_id, card_id, bank_card_id, amount, tracking_code, deposited_at, user_description, receipt_path, status, created_at, updated_at, sla_promised_minutes, sla_promised_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW(), NOW(), ?, NOW())"
                    );
                    $stmt->execute([
                        $userId,
                        $bankCardId,
                        $bankCardId,
                        $amount,
                        $trackingCode,
                        $depositedAt,
                        $description,
                        $receiptPath,
                        $slaMinutes,
                    ]);
                } catch (\PDOException $e) {
                    // مسابقهٔ همزمان روی UNIQUE(tracking_code) → پیام کاربرپسند.
                    if ((string)$e->getCode() === '23000') {
                        return ['success' => false, 'message' => 'این شماره پیگیری قبلاً ثبت شده است'];
                    }
                    throw $e;
                }

                $depositId = (int)$this->db->lastInsertId();

                $this->logger->info('manual_deposit.created', [
                    'deposit_id' => $depositId,
                    'user_id'    => $userId,
                    'amount'     => $amount,
                ]);

                return ['success' => true, 'deposit_id' => $depositId];
            },
            $effectiveIdempotencyKey
        );
    }

    /** @return list<\stdClass> */
    public function listByStatus(string $status, int $limit, int $offset): array
    {
        $model = new ManualDeposit($this->db);
        return $this->hydrateDepositRows($model->getAll($status, $limit, $offset));
    }

    /** FIX-R15B (M#2): شمارش واقعی با همان شرط فهرست status= — برای صفحه‌بندی صحیح */
    public function countByStatus(string $status): int
    {
        $model = new ManualDeposit($this->db);
        return $model->countAll($status);
    }

    /** FIX-R15B (M#2): شمارش صف pending (status IN ('pending','under_review')) — همان شرط getPendingDeposits */
    public function countPending(): int
    {
        $model = new ManualDeposit($this->db);
        return $model->countPendingDeposits();
    }

    /** @return list<\stdClass> */
    public function listPending(int $limit, int $offset): array
    {
        $model = new ManualDeposit($this->db);
        return $this->hydrateDepositRows($model->getPendingDeposits($limit, $offset));
    }

    /**
     * FIX-S33-R19: تاریخچهٔ کاربر از مسیر join-دار مدل + hydration مشترک
     * (card_number ماسک‌شده + reference_number = tracking_code) — ویوی تاریخچهٔ
     * کاربر دیگر فیلدِ خالی نشان نمی‌دهد.
     *
     * @return list<\stdClass>
     */
    public function listUserDeposits(int $userId, int $limit = 20, int $offset = 0): array
    {
        $rows = (new ManualDeposit($this->db))->getUserDeposits($userId, null, $limit, $offset);
        return $this->hydrateDepositRows($rows);
    }

    /**
     * FIX-S33-R20c: پیش‌چک تکراری بودن شماره پیگیری «قبل از آپلود رسید» —
     * replay فرم با فایل جدید دیگر فایل بی‌مرجع نمی‌سازد. true = قبلاً ثبت شده است.
     */
    public function trackingCodeExists(string $trackingCode): bool
    {
        $row = $this->db->fetch(
            'SELECT id FROM manual_deposits WHERE tracking_code = ? LIMIT 1',
            [trim($trackingCode)]
        );
        return $row !== null && $row !== false;
    }

    public function getDeposit(int $depositId): ?\stdClass
    {
        $model = new ManualDeposit($this->db);
        $obj = $this->toObject($model->find($depositId));
        return $obj !== null ? $this->hydrateDepositRow($obj) : null;
    }

    public function getCard(int $cardId): ?\stdClass
    {
        return $this->toObject((new BankCard($this->db))->find($cardId));
    }

    /**
     * FIX-X183 (راند ۴۷): شمارندهٔ صف SLA واریز دستی — چند واریزِ در انتظار،
     * وعدهٔ تأیید مُهرشده دارند و چند مورد از وعدهٔ خود گذشته‌اند.
     * مصرف‌کننده: نوار شمارندهٔ صف ادمین (views/admin/manual-deposits/index.php).
     * الگو: KYCQueryService::getSlaCounters (FIX-X167).
     *
     * @return array{promised: int, breached: int}
     */
    /**
     * FIX-S33-R18: SLA شامل under_review هم هست — ردیف‌های در-بررسی وعدهٔ مهرشده دارند و از شمارنده جدا نمی‌شوند
     * @return array<string, int>
     */
    public function getSlaCounters(): array
    {
        $row = $this->toObject($this->db->fetch(
            "SELECT COUNT(*) AS promised,
                    COALESCE(SUM(CASE WHEN sla_promised_at + INTERVAL sla_promised_minutes MINUTE < NOW()
                                      THEN 1 ELSE 0 END), 0) AS breached
             FROM manual_deposits
             WHERE status IN ('pending', 'under_review')
               AND sla_promised_minutes IS NOT NULL AND sla_promised_minutes > 0
               AND sla_promised_at IS NOT NULL"
        ));

        return [
            'promised' => (int)($row->promised ?? 0),
            'breached' => (int)($row->breached ?? 0),
        ];
    }

    public function approve(int $adminId, int $depositId, string $note): bool
    {
        $this->logger->info('manual_deposit.approve_requested', [
            'admin_id' => $adminId, 
            'deposit_id' => $depositId
        ]);
        
        try {
            // C03-باگ۳: یادداشت ادمین تا لایهٔ payment می‌رود و در admin_note ذخیره می‌شود.
            $result = $this->paymentService->approveManualDeposit($depositId, $adminId, $note === '' ? null : $note);
            
            if (is_array($result) && ( (isset($result['success']) && $result['success'] === true) || isset($result['tx_id']) )) {
                $this->logger->info('manual_deposit.approved', ['deposit_id' => $depositId]);
                return true;
            }
            
            $this->logger->error('manual_deposit.approve_failed', [
                'deposit_id' => $depositId, 
                'result' => $result,
                'error' => $result['message'] ?? 'Unknown error'
            ]);

            if (env('APP_ENV') === 'testing') {
                throw new \RuntimeException('Manual deposit approval failed: ' . ($result['message'] ?? 'Unknown error'));
            }

            return false;
        } catch (\Throwable $e) {
            $this->logger->error('manual_deposit.approve_exception', [
                'deposit_id' => $depositId,
                'error' => $e->getMessage()
            ]);
            if (env('APP_ENV') === 'testing') {
                throw $e;
            }
            return false;
        }
    }

    public function reject(int $adminId, int $depositId, string $reason): bool
    {
        $this->logger->info('manual_deposit.reject_requested', [
            'admin_id' => $adminId, 
            'deposit_id' => $depositId
        ]);
        
        try {
            $this->db->beginTransaction();
            $model = new ManualDeposit($this->db);
            $deposit = $model->findForUpdate($depositId);
            
            if (!$deposit) {
                throw new \Core\Exceptions\NotFoundException('درخواست واریز یافت نشد');
            }
            
            // 🔐 M-27 FIX + FIX-S33-R18: فقط وضعیت‌های بازِ بررسی‌پذیر رد می‌شوند —
            // under_review در فهرست صف هست ولی reject قبلاً آن را نامعتبر می‌دانست
            // (ردیف در صف، بدون خروج ممکن). deposit تأیید/ردشده همچنان بسته است.
            if (!in_array(($deposit->status ?? null), ['pending', 'under_review'], true)) {
                $this->db->commit();
                $this->logger->warning('manual_deposit.reject_skipped_non_pending', [
                    'deposit_id' => $depositId,
                    'status' => $deposit->status ?? null,
                    'admin_id' => $adminId,
                ]);
                return false;
            }

            $model->updateStatus($depositId, 'rejected', $reason, $adminId);
            $this->db->commit();
            
            $this->logger->info('manual_deposit.rejected', [
                'deposit_id' => $depositId, 
                'admin_id' => $adminId
            ]);
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('manual_deposit.reject_failed', [
                'deposit_id' => $depositId, 
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
}
