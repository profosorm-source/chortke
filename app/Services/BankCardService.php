<?php

namespace App\Services;

use App\Contracts\LoggerInterface;
use App\Models\BankCard;
use App\Models\User;

class BankCardService
{
    private \App\Models\User $userModel;
    private BankCard $model;
    private \Core\Encryption $encryption;
    private \App\Contracts\ValidatorFactoryInterface $validatorFactory;
    private \App\Services\Shared\IdempotencyService $idempotencyService;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        \App\Models\BankCard $model,
        \App\Models\User $userModel,
        \Core\Encryption $encryption,
        \App\Contracts\ValidatorFactoryInterface $validatorFactory,
        \App\Services\Shared\IdempotencyService $idempotencyService
    ) {
        $this->db = $db;
        $this->logger = $logger;

        $this->model          = $model;
        $this->userModel      = $userModel;
        $this->encryption     = $encryption;
        $this->validatorFactory = $validatorFactory;
        $this->idempotencyService = $idempotencyService;
    }

    /**
     * ROOT-CAUSE HELPER (principled, consistent with UserService + Model::normalizeToObject)
     * Guarantees object result from any DB/Model layer.
     * This is the single place in this service for array→object normalization.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) {
            return null;
        }
        if (is_object($data)) {
            /** @var \stdClass $data */
            return $data;
        }
        if (is_array($data)) {
            return (object)$data;
        }
        return (object)(array)$data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(int $userId, array $data): array
    {
        $data['card_number'] = preg_replace('/\D/', '', $this->normalizeDigits(str_value($data['card_number'] ?? '')));
        $data['card_holder'] = trim(str_value($data['card_holder'] ?? ''));
        // FIX-S34-B14-F09: مقدار نرمال‌شدهٔ canonical ذخیره می‌شود (نه ورودی خام) —
        // فرم فاصله‌دار/خط‌تیره‌دار/۲۴رقمی همگی به IR+24رقم تبدیل و یکسان ذخیره می‌شوند.
        $data['iban'] = $this->normalizeIban(str_value($data['iban'] ?? ''));

        $validator = $this->validatorFactory->make($data, [
            'card_number' => 'required',
            // FIX-S34-B14-F08: سقف ورودی نام دارنده — ترکیب با مهاجرت VARCHAR(512)
            // تضمین می‌کند ciphertext قالب v2 هیچ‌گاه از ظرفیت ستون عبور نمی‌کند.
            'card_holder' => 'required|min:3|max:255',
            'iban' => 'nullable'
        ]);

        $validator->custom('card_number', function($val) {
            return $this->validateLuhn($val);
        }, 'شماره کارت وارد شده نامعتبر است');

        $validator->custom('iban', function($val) {
            return $val === '' || $this->validateIban($val);
        }, 'شماره شبا نامعتبر است');

        $result = $validator->result();
        if (!$result['valid']) {
            return ['success' => false, 'message' => $this->firstValidationError($result)];
        }

        $cardNumber = (string)$data['card_number'];
        $holder = (string)$data['card_holder'];
        $iban = $data['iban'];

        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) {
        return ['success' => false, 'message' => 'کاربر یافت نشد'];
        }

        if (!$this->matchName($holder, (string)($user->full_name ?? ''))) {
            return ['success' => false, 'message' => 'نام دارنده کارت با نام کاربری شما مطابقت ندارد'];
        }

        $explicitKey = $data['idempotency_key'] ?? null;

        return $this->idempotencyService->executeWithTransaction('bank_card.create', $userId, $data, function() use ($userId, $cardNumber, $holder, $iban, $data) {
            $startedTransaction = !$this->db->inTransaction();
            if ($startedTransaction) {
                $this->db->beginTransaction();
            }
            try {
                // FIX-R36-W3 (F-A12-20): قفل ردیف کاربر پیش از شمارش — دو درخواستِ
                // هم‌زمان قبلاً هر دو count=3 می‌خواندند و ۵ کارت می‌ساختند
                // (check-then-insert). قفل users-row ثبت کارت را per-user
                // سریالایز می‌کند (هم‌الگوی mutex ارجاع W3-D).
                $this->db->query("SELECT id FROM users WHERE id = ? FOR UPDATE", [$userId]);

                $count = (int)$this->model->countUserCards($userId);
                if ($count >= 4) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'حداکثر ۴ کارت بانکی مجاز است'];
                }

                $encryptedCardNumber = $this->encryption->encrypt($cardNumber, 'bank.card_number');
                $cardHash = hash_hmac('sha256', $cardNumber, secure_key());
                $stmt = $this->db->prepare("SELECT id FROM bank_cards WHERE card_hash = ? AND deleted_at IS NULL FOR UPDATE");
                $stmt->execute([$cardHash]);
                if ($stmt->fetch()) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'این شماره کارت قبلاً ثبت شده است'];
                }

                // FIX-T2: انتخاب دستی کاربر به‌عنوان fallback برای BINهای ناشناخته محترم شمرده می‌شود
                $bankName = $this->detectBankName($cardNumber, str_value($data['bank_name'] ?? ''));

                $card = $this->model->createBankCard([
                    'user_id' => $userId,
                    'card_number' => $encryptedCardNumber,
                    'card_hash' => $cardHash,
                    'owner_name' => $this->encryption->encrypt($holder, 'bank.owner_name'),
                    'bank_name' => $bankName,
                    'sheba' => $iban ?: null,
                    'iban' => $iban ?: null,
                    'status' => 'pending',
                    // FIX: bool در binding به '' تبدیل می‌شد (strict mode → 500)؛ همیشه int بفرست
                    'is_default' => ($count === 0) ? 1 : 0,
                ]);

                if (!$card) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'خطا در ایجاد کارت'];
                }

                if ($startedTransaction) {
                    $this->db->commit();
                }
                $this->logger->info('bankcard.created', ['user_id' => $userId, 'card_id' => $card->id ?? 0]);

                $message = 'کارت ثبت شد و در انتظار تأیید است';
                return ['success' => true, 'message' => $message, 'card_id' => (int)($card->id ?? 0)];

            } catch (\PDOException $e) {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                // خطای کلید یکتا (کارت تکراری)
                if ((string)$e->getCode() === '23000' || ($e->errorInfo[1] ?? null) === 1062) {
                    return ['success' => false, 'message' => 'این شماره کارت قبلاً ثبت شده است'];
                }
                throw $e;
            } catch (\Throwable $e) {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                throw $e;
            }
        }, str_value($explicitKey));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateByUser(int $userId, int $cardId, array $data): array
    {
        $rawCard = $this->toObject($this->model
            ->where('id', $cardId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->first());

        $card = $this->toObject($rawCard);
        if (!$card) {
        return ['success' => false, 'message' => 'کارت یافت نشد'];
        }

        $data['card_holder'] = trim(str_value($data['card_holder'] ?? ''));
        // FIX-S34-B14-F09: همان قرارداد create — ذخیرهٔ canonical در update.
        $data['iban'] = $this->normalizeIban(str_value($data['iban'] ?? ''));

        $validator = $this->validatorFactory->make($data, [
            // FIX-S34-B14-F08: همان سقف ورودی create
            'card_holder' => 'required|min:3|max:255',
            'iban' => 'nullable'
        ]);

        $validator->custom('iban', function($val) {
            return $val === '' || $this->validateIban($val);
        }, 'شماره شبا نامعتبر است');

        $result = $validator->result();
        if (!$result['valid']) {
            return ['success' => false, 'message' => $this->firstValidationError($result)];
        }

        $holder = $data['card_holder'];
        $iban = $data['iban'];

        $user = $this->toObject($this->userModel->find($userId));
        if (!$user) {
        return ['success' => false, 'message' => 'کاربر یافت نشد'];
        }

        if (!$this->matchName($holder, (string)($user->full_name ?? ''))) {
            return ['success' => false, 'message' => 'نام دارنده کارت با نام کاربری شما مطابقت ندارد'];
        }

        $ok = $this->model->update($cardId, [
            'owner_name' => $this->encryption->encrypt($holder, 'bank.owner_name'),
            'sheba' => $iban ?: null,
                    'iban' => $iban ?: null,
            'status' => 'pending',
            'rejection_reason' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        if (!$ok) return ['success' => false, 'message' => 'خطا در ویرایش کارت'];

        $this->logger->info('bankcard.updated', ['user_id' => $userId, 'card_id' => $cardId]);

        return ['success' => true, 'message' => 'کارت ویرایش شد و در انتظار تأیید مجدد است'];
    }

    /** @return array<string, mixed> */
    public function softDeleteByUser(int $userId, int $cardId): array
    {
        $deleted = $this->model->deleteForUser($cardId, $userId);
        if (!$deleted) return ['success' => false, 'message' => 'خطا در حذف کارت (شاید در تراکنش‌ها استفاده شده)'];

        return ['success' => true, 'message' => 'کارت حذف شد'];
    }

    /** @return array<string, mixed> */
    public function setPrimary(int $userId, int $cardId): array
    {
        $rawCard = $this->toObject($this->model
            ->where('id', $cardId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->where('status', 'verified')
            ->first());

        $card = $this->toObject($rawCard);
        if (!$card) {
        return ['success' => false, 'message' => 'کارت یافت نشد یا تأیید نشده است'];
        }

        $ok = $this->model->setDefault($cardId, $userId);
        return ['success' => (bool)$ok, 'message' => $ok ? 'کارت اصلی تنظیم شد' : 'خطا در تنظیم کارت اصلی'];
    }

    /** @return array<string, mixed> */
    public function adminVerify(int $adminId, int $cardId, bool $approve, ?string $reason = null): array
    {
        $startedTransaction = !$this->db->inTransaction();
        if ($startedTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $rawCard = $this->toObject($this->db->query(
                "SELECT * FROM bank_cards WHERE id = :id FOR UPDATE",
                ['id' => $cardId]
            )->fetch(\PDO::FETCH_OBJ));

            $card = $this->toObject($rawCard);
            if (!$card) {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                return ['success' => false, 'message' => 'کارت یافت نشد'];
            }

            if (!empty($card->deleted_at)) {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                return ['success' => false, 'message' => 'کارت حذف شده است و قابل تأیید نیست'];
            }

            if (($card->status ?? '') !== 'pending') {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                return ['success' => false, 'message' => 'این کارت در وضعیت معلق قرار ندارد'];
            }

            if ($approve) {
                // Fetch user to strictly comply with the KYC / DB Integrity Rule
                $user = $this->toObject($this->userModel->find((int)$card->user_id));
                if (!$user) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'کاربر یافت نشد'];
                }

                if (($user->kyc_status ?? '') !== 'verified') {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'کاربر احراز هویت نشده است'];
                }

                // 🛡️ FIX-M10-13 (گزارش ماژول ۱۰): گیتِ صلاحیتِ واحد — فقط users.kyc_status
                // کافی نبود (بدون expires_at / ردیفِ verified). fail-closed در خطا.
                if (!app(\App\Services\KYC\KycEligibilityService::class)->isEligible((int)$card->user_id)) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'احراز هویت کاربر معتبر نیست یا منقضی شده است'];
                }

                try {
                    // FIX-M2M12: decrypt مقید به context مقصد — جابه‌جایی ciphertext ستون‌ها رد می‌شود
                    $decryptedOwnerName = $this->encryption->decryptForContext((string)$card->owner_name, 'bank.owner_name');
                } catch (\Throwable $e) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    $this->logger->error('bankcard.decrypt.failed', [
                        'card_id' => $cardId,
                        'column'  => 'owner_name',
                        'error'   => $e->getMessage(),
                    ]);
                    return ['success' => false, 'message' => 'خطا در رمزگشایی اطلاعات کارت؛ به پشتیبانی اطلاع دهید'];
                }
                if (!$this->matchName($decryptedOwnerName, (string)($user->full_name ?? ''))) {
                    if ($startedTransaction && $this->db->inTransaction()) {
                        $this->db->rollback();
                    }
                    return ['success' => false, 'message' => 'نام دارنده کارت با نام احراز هویت شده کاربر مطابقت ندارد'];
                }
            }

            $status = $approve ? 'verified' : 'rejected';
            $ok = $this->model->updateStatus($cardId, $status, $reason, $adminId);

            if (!$ok) {
                if ($startedTransaction && $this->db->inTransaction()) {
                    $this->db->rollback();
                }
                return ['success' => false, 'message' => 'خطا در بروزرسانی وضعیت'];
            }

            if ($startedTransaction) {
                $this->db->commit();
            }
            return ['success' => true, 'message' => $approve ? 'کارت تأیید شد' : 'کارت رد شد'];

        } catch (\Throwable $e) {
            if ($startedTransaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('bankcard.admin_verify.failed', ['card_id' => $cardId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در فرآیند تأیید کارت بانکی'];
        }
    }

    /**
     * FIX-BANKCARD-MSG: قبلاً پیام جنریک «اطلاعات ورودی نامعتبر است» به کاربر
     * نمایش داده می‌شد حتی وقتی خطای مشخص (مثل «شماره شبا نامعتبر است»)
     * در errors موجود بود؛ کاربر نمی‌فهمید کدام فیلد مشکل دارد.
     */
    /**
     * 🛡️ FIX-PS-C2
     *
     * @param array<string, mixed> $result
     */
    private function firstValidationError(array $result): string
    {
        $errors = $result['errors'] ?? null; // 🛡️ FIX-PS-C2: گارد آرایه — مقدار mixed است
        foreach ((is_array($errors) ? $errors : []) as $fieldErrors) {
            if (is_array($fieldErrors) && $fieldErrors !== []) {
                $first = reset($fieldErrors);
                if (is_string($first) && trim($first) !== '') {
                    return $first;
                }
            }
        }
        return str_value($result['message'] ?? 'اطلاعات ورودی نامعتبر است');
    }

    /**
     * FIX-S34-B14-F09 (گزارش بخش ۱۴): نرمال‌سازی واحد شبا — تنها منبعِ نرمال‌سازی
     * برای اعتبارسنجی، ذخیره‌سازی و استعلام. قبلاً validateIban فقط روی متغیر محلی
     * نرمال می‌کرد و مقدار خام (فاصله‌دار/خط‌تیره‌دار/بدون IR) ذخیره می‌شد؛ نتیجه:
     * استعلامِ مرحله بعد در BankInquiryManager رد می‌شد (regex سخت‌گیرانه فقط IR+24رقم).
     */
    public function normalizeIban(string $iban): string
    {
        $iban = strtoupper(str_replace([' ', '-'], '', trim($iban)));
        // FIX(bug#5): فرم UI شبای ۲۴ رقمی بدون پیشوند IR تولید می‌کند (فیلتر input
        // حروف را حذف می‌کند). پیشوند IR را خودکار اضافه می‌کنیم تا با فرمت
        // استاندارد ۲۶ کاراکتری هم‌تراز شود.
        if (ctype_digit($iban) && strlen($iban) === 24) {
            $iban = 'IR' . $iban;
        }
        return $iban;
    }

    private function validateIban(string $iban): bool
    {
        $iban = $this->normalizeIban($iban);
        if (strlen((string)$iban) !== 26) {
            return false;
        }
        if (substr($iban, 0, 2) !== 'IR') {
            return false;
        }

        $check = substr($iban, 4) . substr($iban, 0, 4);
        $check = str_replace(['I', 'R'], ['18', '27'], $check);

        return bcmod($check, '97') === '1';
    }

    private function normalizeDigits(string $str): string
    {
        $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $num     = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $str = str_replace($persian, $num, $str);
        return str_replace($arabic, $num, $str);
    }

    private function validateLuhn(string $cardNumber): bool
    {
        $length = strlen((string)$cardNumber);
        if ($length < 15 || $length > 19 || !ctype_digit($cardNumber)) {
            return false;
        }
        $sum = 0;
        $shouldDouble = false;
        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int)$cardNumber[$i];
            if ($shouldDouble) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $shouldDouble = !$shouldDouble;
        }
        return $sum % 10 === 0;
    }

    private function matchName(string $a, string $b): bool
    {
        $aClean = preg_replace('/\s+/', ' ', $a);
        $bClean = preg_replace('/\s+/', ' ', $b);
        $a = \mb_strtolower(trim($aClean === null ? '' : $aClean), 'UTF-8');
        $b = \mb_strtolower(trim($bClean === null ? '' : $bClean), 'UTF-8');
        if ($a === '' || $b === '') return false;
        if ($a === $b) return true;

        $titles = ['سید ', 'سیده ', 'میر ', 'آقا ', 'خانم '];
        $aClean = str_replace($titles, '', $a);
        $bClean = str_replace($titles, '', $b);

        if (str_replace(' ', '', $aClean) === str_replace(' ', '', $bClean)) return true;

        $sim = 0;
        similar_text($aClean, $bClean, $sim);

        $lev = levenshtein($aClean, $bClean);
        $maxLen = max(strlen((string)$aClean), strlen((string)$bClean));
        $levSim = $maxLen > 0 ? (1 - $lev / $maxLen) * 100 : 0;

        return $sim >= 90 && $levSim >= 90;
    }

    private function detectBankName(string $cardNumber, string $userSelected = ''): string
    {
        $bin = substr($cardNumber, 0, 6);
        // FIX-BANK-BIN-MAP: بانک‌های ملت/رفاه/ملل/قوامین/گردشگری/معارف که در فرم
        // انتخاب می‌شدند ولی در این نگاپ نبودند → «نامشخص» ذخیره می‌شد.
        // FIX-T2: بانک دی/خاورمیانه/مهر ایران اضافه شد (دی در select فرم بود ولی در این نگاپ نه).
        $banks = [
            '603799' => 'بانک ملی',
            '589210' => 'بانک سپه',
            '610433' => 'بانک ملت',
            '991975' => 'بانک ملت',
            '627961' => 'بانک صنعت و معدن',
            '603770' => 'بانک کشاورزی',
            '628023' => 'بانک مسکن',
            '627760' => 'پست بانک',
            '502908' => 'بانک توسعه تعاون',
            '627412' => 'بانک اقتصاد نوین',
            '622106' => 'بانک پارسیان',
            '502229' => 'بانک پاسارگاد',
            '639607' => 'بانک صادرات',
            '627488' => 'بانک کارآفرین',
            '621986' => 'بانک سامان',
            '639346' => 'بانک سینا',
            '504706' => 'بانک شهر',
            '636214' => 'بانک آینده',
            '505785' => 'بانک تجارت',
            '589463' => 'بانک رفاه',
            '606256' => 'بانک ملل',
            '639599' => 'بانک قوامین',
            '505801' => 'بانک گردشگری',
            '606373' => 'بانک معارف',
            '502910' => 'بانک دی',
            '505416' => 'بانک خاورمیانه',
            '502938' => 'بانک مهر ایران',
        ];
        // FIX-T2: قبلاً برای BIN ناشناخته همیشه «نامشخص» ذخیره می‌شد و انتخاب دستی
        // کاربر کاملاً نادیده گرفته می‌شد (در تضاد با راهنمای فرم). اکنون:
        // ۱) BIN شناخته‌شده → نگاپ (مقدم بر انتخاب کاربر، هم‌راستا با JS)
        // ۲) BIN ناشناخته + بانک مشخص انتخاب‌شده → انتخاب کاربر
        // ۳) BIN ناشناخته + «سایر» یا خالی → «نامشخص»
        if (isset($banks[$bin])) {
            return $banks[$bin];
        }
        $userSelected = trim($userSelected);
        if ($userSelected !== '' && $userSelected !== 'سایر') {
            // یکنواختی داده: نگاپ سرور همیشه «بانک X» ذخیره می‌کند؛ انتخاب دستی هم هم‌قالب شود
            return mb_strpos($userSelected, 'بانک') === false ? 'بانک ' . $userSelected : $userSelected;
        }
        return 'نامشخص';
    }

    public function findById(int $cardId): ?\stdClass
    {
        $card = $this->toObject($this->model->find($cardId));
        if ($card && isset($card->id)) {
            $card->card_number = $this->safeDecrypt((string)($card->card_number ?? ''), 'card_number', $cardId);
            $card->owner_name  = $this->safeDecrypt((string)($card->owner_name ?? ''),  'owner_name',  $cardId);
        }
        return $card;
    }

    /**
     * Wrapper that logs and returns a sentinel on decryption failure so a
     * single corrupted row cannot break a listing page.
     */
    private function safeDecrypt(string $payload, string $column, int $cardId): string
    {
        if ($payload === '') return '';
        // FIX-M2M12: decrypt مقید به context کامل ستون ('bank.card_number'/'bank.owner_name')
        $plain = $this->encryption->tryDecryptForContext($payload, 'bank.' . $column);
        if ($plain === null) {
            $this->logger->error('bankcard.decrypt.failed', [
                'card_id' => $cardId,
                'column'  => $column,
            ]);
            return '[CORRUPTED]';
        }
        return $plain;
    }

    /**
     * دریافت کارت‌های بانکی کاربر (اتصال به جدول اصلی bank_cards)
     *
     * 🛡️ FIX-S26C-F2: خروجی این متد «فقط» PAN ماسک‌شده می‌دهد (فرمت نمایش
     * XXXX-****-****-XXXX همان‌طور که ویوها رندر می‌کنند) — PAN کامل هرگز
     * از سرویسِ فهرست بیرون نمی‌رود؛ جریان‌های داخلی که PAN کامل لازم دارند
     * از findById/getCardById استفاده کنند.
     */
    /** @return list<\stdClass> */
    public function getUserCards(int $userId, ?string $status = null): array
    {
        $cards = $this->fetchDecryptedCards($userId, $status);
        foreach ($cards as $card) {
            if (isset($card->card_number)) {
                $card->card_number = $this->maskPanDisplay((string)$card->card_number);
            }
        }
        return $cards;
    }

    /** فهرست رمزگشایی‌شدهٔ کامل (فقط برای مسیرهای داخلی/API-mask و نه رندر مستقیم) */
    /** @return list<\stdClass> */
    private function fetchDecryptedCards(int $userId, ?string $status = null): array
    {
        $rawCards = $this->model->getUserCards($userId, $status);
        $cards = [];
        foreach ($rawCards as $raw) {
            $card = $this->toObject($raw);
            if ($card && isset($card->id)) {
                $card->card_number = $this->safeDecrypt((string)($card->card_number ?? ''), 'card_number', (int)($card->id ?? 0));
                $card->owner_name  = $this->safeDecrypt((string)($card->owner_name ?? ''),  'owner_name',  (int)($card->id ?? 0));
                $cards[] = $card;
            }
        }
        return $cards;
    }

    /**
     * 🛡️ FIX-S26C-F2 — ماسک نمایشی PAN با گروه‌بندی ویو: XXXX-****-****-XXXX.
     * PAN کوتاه/خراب (< ۸ رقم) = کاملاً ماسک ('****').
     */
    private function maskPanDisplay(string $cardNumber): string
    {
        $digits = preg_replace('/\D/', '', $cardNumber) ?? '';
        if (strlen($digits) < 8) {
            return '****';
        }
        return substr($digits, 0, 4) . '-****-****-' . substr($digits, -4);
    }

    /** Backward-compatible API wrapper used by Api\WalletController. */
    /** @return list<\stdClass> */
    public function listForUser(int $userId, ?string $status = null): array
    {
        return $this->getUserCards($userId, $status);
    }

    /**
     * P1-2 FIX (S33 audit): PAN-safe card list for API/JSON responses.
     *
     * The HTML views mask the PAN at render time, but the API endpoint
     * (Api\WalletController::bankCardsList) serialized the FULL decrypted
     * card number straight into the JSON response. API callers must only
     * ever see the last 4 digits — the full PAN stays server-side for the
     * render-time masking views and internal flows.
     *
     * @return list<\stdClass>
     */
    public function listForUserMasked(int $userId, ?string $status = null): array
    {
        $cards = $this->fetchDecryptedCards($userId, $status);
        foreach ($cards as $card) {
            if (isset($card->card_number)) {
                $card->card_number = $this->maskPan((string)$card->card_number);
            }
        }
        return $cards;
    }

    /**
     * Mask everything but the last 4 digits of a card number.
     * Non-digit separators are ignored; short/garbage values collapse to '****'.
     */
    public function maskPan(string $cardNumber): string
    {
        $digits = preg_replace('/\D/', '', $cardNumber) ?? '';
        $len = strlen($digits);
        if ($len < 4) {
            return '****';
        }
        return str_repeat('*', $len - 4) . substr($digits, -4);
    }

    /**
     * یافتن یک کارت تأیید شده برای کاربر خاص
     */
    public function findVerifiedCardForUser(int $userId, int $cardId): ?\stdClass
    {
        $card = $this->findById($cardId);
        // FIX-S34-B14-F03 (گزارش بخش ۱۴): شرط deleted_at — حذف نرم، status را دست
        // نمی‌زند؛ قبلاً کارت verifiedِ حذف‌شده برای درخواست برداشت «واجد شرایط»
        // باقی می‌ماند (در تضاد با فهرست کارت‌های فعال که deleted_at را فیلتر می‌کند).
        if ($card && isset($card->id) && (int)$card->user_id === $userId
            && ($card->status ?? '') === 'verified'
            && ($card->deleted_at ?? null) === null) {
            return $card;
        }
        return null;
    }

    /**
     * دریافت کارت‌های در انتظار بررسی (برای پنل مدیریت)
     */
    /** @return list<\stdClass> */
    public function getPendingCards(int $limit = 50, int $offset = 0): array
    {
        $rawCards = $this->model->getPendingCards($limit, $offset);
        $cards = [];
        foreach ($rawCards as $raw) {
            $card = $this->toObject($raw);
            if ($card && isset($card->id)) {
                $card->card_number = $this->safeDecrypt((string)$card->card_number, 'card_number', (int)($card->id ?? 0));
                $card->owner_name  = $this->safeDecrypt((string)$card->owner_name,  'owner_name',  (int)($card->id ?? 0));
                $cards[] = $card;
            }
        }
        return $cards;
    }
}