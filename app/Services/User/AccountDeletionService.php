<?php
declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use App\Models\AccountDeletionLog;
use Core\Database;
use App\Contracts\LoggerInterface;
use App\Services\CustomTask\AdminCustomTaskService;
use Core\EventDispatcher;
use App\Services\DistributedLockService;

use App\Models\Wallet;

/**
 * AccountDeletionService — حذف حساب کاربران
 */
class AccountDeletionService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        if (is_object($data)) {
            /** @var \stdClass $data */
            return $data;
        }
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }

    private function rowValue(mixed $row, string $key): mixed
    {
        if (is_object($row)) {
            return get_object_vars($row)[$key] ?? null;
        }
        if (is_array($row)) {
            return $row[$key] ?? null;
        }
        return null;
    }


    /** L-27 Fix: actor سیستمی برای حذف‌های خودکار (به‌جای deleted_by = NULL) جهت پاسخگویی حسابرسی */
    private const SYSTEM_ACTOR_ID = 0;

    private User $userModel;
    private AccountDeletionLog $deletionLogModel;

    private AdminCustomTaskService $customTaskService;

    private DistributedLockService $lockService;

    private \Core\Database $db;
    private \App\Contracts\LoggerInterface $logger;
    private \App\Services\SagaOrchestrator $sagaOrchestrator;

    // S7-FIX (EVT-001): outbox تراکنشی — رویدادِ پس‌حذف داخل همان تراکنشِ ساگا
    // ثبت می‌شود تا با commit حذف، «پایدار» باشد؛ ناشر (OutboxPublisher) با retry/DLQ
    // آن را اجرا می‌کند و dispatchِ گم‌شده دیگر یافتهٔ بی‌بازگشت نیست.
    private ?\App\Services\OutboxService $outbox;

    // S5-M3 FIX: وابستگی‌های اختیاری پاک‌سازی پس از commit (اگر تزریق نشوند،
    // پاک‌سازی مرتبط با لاگ هشدار رد می‌شود — ساگای حذف هرگز به‌خاطر این‌ها fail نمی‌کند)
    private ?\Core\Cache $cache;
    private ?\App\Services\Auth\SessionService $sessionService;
    private ?\App\Services\UploadService $uploadService;

    /**
     * FIX-R18C (بازگردانی قرارداد گم‌شده): سرویس تسویهٔ اسکروی باز هنگام حذف حساب.
     * درخت تحویل‌شده این وابستگی را از سازنده و بدنهٔ کلاس از دست برده بود در حالی‌که
     * AdminCustomTaskService::cancelActiveTasksForUser (بند مستند پارامتر هشتم) و
     * دو فایل تستِ AccountDeletionSettlementTest / S18p5DeletionGuardAndWithdrawalNoticeTest
     * همین قرارداد (FIX-S24-DELETION-FUNDS) را پین می‌کنند.
     */
    private \App\Domain\Financial\Services\FinancialEscrowService $escrow;

    public function __construct(
        \Core\Database $db,
        \App\Contracts\LoggerInterface $logger,
        User $userModel,
        AccountDeletionLog $deletionLogModel,
        AdminCustomTaskService $customTaskService,
        DistributedLockService $lockService,
        \App\Services\SagaOrchestrator $sagaOrchestrator,
        \App\Domain\Financial\Services\FinancialEscrowService $escrow,
        ?\Core\Cache $cache = null,
        ?\App\Services\Auth\SessionService $sessionService = null,
        ?\App\Services\UploadService $uploadService = null,
        ?\App\Services\OutboxService $outbox = null
    ) {
        $this->db = $db;
        $this->logger = $logger;


        $this->userModel = $userModel;
        $this->deletionLogModel = $deletionLogModel;
        $this->customTaskService = $customTaskService;
        $this->lockService = $lockService;
        $this->sagaOrchestrator = $sagaOrchestrator;
        $this->escrow = $escrow;
        $this->cache = $cache;
        $this->sessionService = $sessionService;
        $this->uploadService = $uploadService;
        $this->outbox = $outbox;
    }

    /**
     * حذف خودکار درخواست‌های منقضی
     * این متد باید توسط Cron Job هر روز اجرا شود
     */
    public function processExpiredDeletionRequests(): int
    {
        try {
            // H23 Fix: ارتقای سیستم قفل به سرویس توزیع‌شده جهت تضمین ایمنی کلاستر و جلوگیری از Deadlock
            return $this->lockService->synchronized('cron_account_deletion_lock', function() {
                $expiredRequests = $this->deletionLogModel->getExpiredDeletionRequests();
                $deletedCount = 0;

                if (empty($expiredRequests)) {
                    return 0;
                }

                // ✅ N+1 FIX: یک query برای همه wallet‌ها به جای N query
                $userIds = array_map(static function (mixed $row): int {
                    $data = get_object_vars($row);
                    return is_numeric($data['user_id'] ?? null) ? (int)$data['user_id'] : 0;
                }, $expiredRequests);
                $placeholders = implode(',', array_fill(0, count($userIds), '?'));
                $walletRows = $this->db->fetchAll(
                    "SELECT user_id, balance_irt, balance_usdt FROM wallets WHERE user_id IN ({$placeholders})",
                    $userIds
                );
                /** @var array<int, \stdClass> $walletsMap */
                $walletsMap = [];
                if (is_array($walletRows)) {
                    foreach ($walletRows as $w) {
                        $walletsMap[(int)$w->user_id] = $w;
                    }
                }
                // ───────────────────────────────────────────────────────

                foreach ($expiredRequests as $request) {
                    $requestData = get_object_vars($request);
                    $userId = is_numeric($requestData['user_id'] ?? null) ? (int)$requestData['user_id'] : 0;

                    // Pre-check wallet balance از map — بدون query اضافه
                    $wallet = $walletsMap[$userId] ?? null;
                    if ($wallet && ((float)$wallet->balance_irt > 0 || (float)$wallet->balance_usdt > 0)) {
                        // Cancel the deletion request to preserve customer funds
                        $this->deletionLogModel->cancelDeletionRequest($userId);
                        $this->logger->warning('account_deletion.cancelled_due_to_positive_balance', [
                            'user_id'     => $userId,
                            'balance_irt'  => $wallet->balance_irt,
                            'balance_usdt' => $wallet->balance_usdt
                        ]);
                        continue;
                    }

                    // L-27 Fix: مهلت پیام از config و ثبت actor سیستمی (به‌جای NULL)
                    $graceDays = max(1, int_value(config('account.deletion_grace_days', 7)));
                    if ($this->deleteUserAccount($userId, "Automated deletion after {$graceDays}-day period", self::SYSTEM_ACTOR_ID)) {
                        $deletedCount++;
                    }
                }

                $this->logger->info('account_deletion.automated_completed', ['count' => $deletedCount]);
                return $deletedCount;
            }, ttl: 60, waitTimeout: 0);
        } catch (\RuntimeException $e) {
            $this->logger->warning('account_deletion.cron_skipped_mutex_busy', ['reason' => $e->getMessage()]);
            return 0;
        } catch (\Exception $e) {
            $this->logger->error('account_deletion.automated_failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * حذف کامل حساب کاربر با امنیت ساگا
     */
    public function deleteUserAccount(int $userId, ?string $reason = null, ?int $deletedBy = null): bool
    {
        $saga = $this->sagaOrchestrator;

        // S5-M3 FIX: مصنوع‌های یافت‌شده حین purge برای پاک‌سازی پس از commit
        // (فایل‌های KYC/اکسپورت روی دیسک + پلتفرم‌های کش FCM)
        $orphanArtifacts = ['kyc_files' => [], 'export_files' => [], 'fcm_platforms' => []];

        try {
            $user = $this->userModel->findById($userId);
            if (!$user) return false;

            // FIX-S16-2 (state-machine guard، fail-closed): ساگای مخربِ purge فقط برای درخواستِ
            // «requested» مجاز است. قبلاً هیچ پیش‌شرط وضعیتی نبود: getUserDeletionRequest در کنترلر
            // status IN ('requested','cancelled') را می‌پذیرفت ⇒ حذفِ حسابِ کاربری که درخواستش را
            // «لغو» کرده ممکن بود، و recordDeletion (WHERE status='requested') صفر ردیف می‌زد ⇒
            // پاک‌سازی کامل بدون هیچ ردِ حسابرسی. همین گارد مسیر کرون را هم می‌بندد (مسابقهٔ
            // «لغوِ هم‌زمان بین واکشی صف منقضی‌ها و اجرای ساگا»).
            $deletionRequest = $this->deletionLogModel->getUserDeletionRequest($userId);
            if (!$deletionRequest || (string)($deletionRequest->status ?? '') !== 'requested') {
                $this->logger->warning('account_deletion.blocked_non_requested', [
                    'user_id' => $userId,
                    'status'  => $deletionRequest->status ?? null,
                    'actor'   => $deletedBy,
                ]);
                return false;
            }

            // BUGFIX-SAGA-TX-ROOT: مشابه FinancialEscrowService — بدون Transaction Root
            // ممکن است بین حذف داده‌های کاربر (purge_user_data) و غیرفعال‌سازی حساب
            // (deactivate_user) خطا رخ دهد و حساب در وضعیت ناقص (داده‌ها حذف‌شده ولی
            // هنوز فعال) باقی بماند. کل Saga داخل یک تراکنش اتمیک اجرا می‌شود.
            // FIX-R36-W1 (بازگردانی سیم‌کشی S28 گم‌شده در بازسازی sandbox):
            // ایمیل اصلی برای رویداد AccountDeletedEvent پیش از تراکنش و ناشناس‌سازی
            // خوانده می‌شود (کپچر داخل step-closure تو در تو اسکوپ ندارد — PHP).
            $originalEmail = (string)($this->db->fetchColumn("SELECT email FROM users WHERE id = ?", [$userId]) ?? '');
            $this->db->transactional(function () use ($saga, $userId, $reason, $deletedBy, $originalEmail, &$orphanArtifacts) {
            return $saga->setSaga('account_deletion', ['user_id' => $userId, 'reason' => $reason, 'deleted_by' => $deletedBy, 'email' => $originalEmail])
                ->addStep(
                    // S7-FIX (DEL-002): claim اتمیکِ درخواست «داخل» تراکنشِ ساگا —
                    // پیش‌بررسیِ بیرونِ تراکنش فقط fast-path است و مسابقهٔ «لغو هم‌زمان»
                    // را نمی‌بندد. اکنون بین پیش‌بررسی و commit، هر cancelDeletion
                    // (شرط status='requested') رقابت را می‌بازد و ساگا با rollback
                    // کامل متوقف می‌شود: فقط یکی از cancel/force برنده می‌شود.
                    'claim_deletion_request',
                    function($ctx) {
                        $uid = (int)$ctx['user_id'];
                        $claimed = $this->db->execute(
                            "UPDATE account_deletion_logs SET status = 'processing'
                             WHERE user_id = ? AND status = 'requested'",
                            [$uid]
                        );
                        if ($claimed !== 1) {
                            throw new \Core\Exceptions\InvalidStateException(
                                'درخواست حذف در وضعیت requested نیست (لغو یا حذف هم‌زمان) — ساگا متوقف شد'
                            );
                        }
                        return $ctx;
                    }
                )
                ->addStep(
                    'cleanup_tasks_and_verify_balance',
                    function($ctx) {
                        $this->customTaskService->cancelActiveTasksForUser($ctx['user_id']);
                        $wallet = $this->toObject($this->db->selectOne("SELECT balance_irt, balance_usdt FROM wallets WHERE user_id = ? FOR UPDATE", [$ctx['user_id']]));
                        if ($wallet && ((float)$wallet->balance_irt > 0 || (float)$wallet->balance_usdt > 0)) {
                            throw new \Core\Exceptions\InvalidStateException('امکان حذف حساب با موجودی مثبت وجود ندارد');
                        }
                        return $ctx;
                    }
                )
                ->addStep(
                    // FIX-R18C (FIX-S23-C1 + FIX-S24-DELETION-FUNDS بازگردانی‌شده): بستن
                    // موقعیت‌های باز و تسویهٔ اسکروها «داخل تراکنشِ همان ساگا» و پیش از
                    // purge — fail-closed: هر شکستِ تسویه کل ساگا را rollback می‌کند.
                    'close_open_trades_and_submissions',
                    function($ctx) {
                        $uid = (int)$ctx['user_id'];

                        // FIX-S23-C1: سرمایه‌گذاری زنده (active/frozen/suspended) دیگر حذف حساب
                        // را بلاک نمی‌کند — داخل تراکنش بسته می‌شود (bookkeeping باقی می‌ماند).
                        $this->db->execute(
                            "UPDATE investments SET status = 'closed', deleted_at = NOW(), updated_at = NOW()
                             WHERE user_id = ? AND status IN ('active','frozen','suspended')
                               AND (deleted_at IS NULL OR deleted_at = 0)",
                            [$uid]
                        );

                        // FIX-S24: تسویهٔ اسکروهای باز با primitiveهای کانونیک + خنثی‌سازی
                        // کارِ در انتظارِ روی کمپین‌های خود کاربر.
                        $this->settleOpenEscrowsToWallet($uid);

                        return $ctx;
                    }
                )
                ->addStep(
                    'purge_user_data',
                    function($ctx) use (&$orphanArtifacts) {
                        $uid = (int)$ctx['user_id'];

                        // ── S5-H3 FIX (S33-B5 audit) — به‌روزرسانی FIX-R18D ──────
                        // Three DELETEs below referenced non-existent columns and
                        // threw SQL errors, rolling back the WHOLE deletion saga —
                        // meaning NO account could ever actually be deleted:
                        //   1) password_resets has no user_id (schema: email/token/
                        //      created_at) — tokens are keyed by EMAIL.
                        //   2) search_projections has no user_id — canonical ownership
                        //      key IS owner_id (schema reconciliation 2026_06_12 +
                        //      SearchProjectionListener deactivate/byOwner).
                        //   3) kyc_documents has no user_id (keyed by kyc_id →
                        //      kyc_verifications.user_id).

                        // Finding #2 Fix: Comprehensive purge of all personal data, tokens & credentials
                        $this->db->query("DELETE FROM user_sessions WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM notifications WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM bank_cards WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM api_tokens WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM trusted_devices WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM user_oauth WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM user_social_accounts WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM social_accounts WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM two_factor_codes WHERE user_id = ?", [$uid]);
                        // Reset tokens are keyed by email — fetch BEFORE any anonymization step.
                        $userEmail = (string)($this->db->fetchColumn("SELECT email FROM users WHERE id = ?", [$uid]) ?? '');
                        if ($userEmail !== '') {
                            $this->db->query("DELETE FROM password_resets WHERE email = ?", [$userEmail]);
                        }

                        // ── S5-M3 FIX (S33-B5 audit): جمع‌آوری مسیر فایل‌های KYC/اکسپورت
                        // و پلتفرم‌های FCM «پیش از» حذف ردیف‌ها؛ حذف فیزیکی فایل و
                        // پاک‌سازی کش، پس از commit انجام می‌شود تا rollback ساگا
                        // فایل/کش را از ردیفِ زنده جدا نکند.
                        foreach ($this->db->select(
                            "SELECT file_path FROM kyc_documents WHERE kyc_id IN (SELECT id FROM kyc_verifications WHERE user_id = ?)",
                            [$uid]
                        ) as $row) {
                            $p = $this->rowValue($row, 'file_path');
                            if (is_string($p) && $p !== '') {
                                $orphanArtifacts['kyc_files'][] = $p;
                            }
                        }
                        // 🛡️ FIX-M10-H9 (گزارش جامع M10): تصویرِ اصلیِ KYC (ستون
                        // verification_image) هم جمع می‌شود — قبلاً فقط kyc_documents
                        // خوانده می‌شد و فایلِ اصلی پس از حذفِ حساب orphan می‌ماند
                        // (نقضِ حذفِ کاملِ داده). فرمتِ مسیر: kyc/<filename>.
                        foreach ($this->db->select(
                            "SELECT verification_image FROM kyc_verifications WHERE user_id = ? AND verification_image IS NOT NULL AND verification_image <> '' AND verification_image <> '[DELETED]'",
                            [$uid]
                        ) as $row) {
                            $img = $this->rowValue($row, 'verification_image');
                            if (is_string($img) && $img !== '') {
                                $orphanArtifacts['kyc_files'][] = 'kyc/' . basename($img);
                            }
                        }
                        foreach ($this->db->select("SELECT file_path FROM data_exports WHERE user_id = ?", [$uid]) as $row) {
                            $p = $this->rowValue($row, 'file_path');
                            if (is_string($p) && $p !== '') {
                                $orphanArtifacts['export_files'][] = $p;
                            }
                        }
                        foreach ($this->db->select("SELECT DISTINCT platform FROM user_devices WHERE user_id = ?", [$uid]) as $row) {
                            $pl = $this->rowValue($row, 'platform');
                            if (is_string($pl) && $pl !== '') {
                                $orphanArtifacts['fcm_platforms'][] = $pl;
                            }
                        }

                        // Collect FCM platforms before deleting the device rows.
                        $this->db->query("DELETE FROM user_devices WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM data_exports WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM search_projections WHERE owner_id = ?", [$uid]);
                        $this->db->query("DELETE FROM user_typing_patterns WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM user_fingerprints WHERE user_id = ?", [$uid]);
                        $this->db->query("DELETE FROM kyc_documents WHERE kyc_id IN (SELECT id FROM kyc_verifications WHERE user_id = ?)", [$uid]);
                        $this->db->query("DELETE FROM kyc_verifications WHERE user_id = ?", [$uid]);

                        // 🛡️ FIX-S31 (یادداشت worklog راند ۳۰): آزادسازیِ نرمِ رجیستری
                        // کد ملی — پیشتر ردیفِ kyc_national_code_registry پس از حذف حساب
                        // تا ابد claimed می‌ماند و کد ملیِ کاربرِ حذف‌شده حتی برای خودِ
                        // شخصِ واقعی (پس از ثبت‌نام مجدد) قابلِ تأیید KYC نبود. اکنون
                        // ردیف «آزادِ منطقی» می‌شود (released_at) ولی حفظ می‌شود: هشِ
                        // HMAC شبه‌ناشناس + release_reason ردپای حسابرسی/ضدتقلب را
                        // نگه می‌دارند و claimNationalCodeInTx ردیفِ آزادشده را با
                        // claim_count++ برای کاربرِ جدید بازپس می‌گیرد (re-claim).
                        //   • داخلِ تراکنشِ ساگا = fail-closed هم‌سانِ بقیهٔ purge —
                        //     شکست ⇒ rollback کل حذف (بدونِ «حذفِ نصفه»).
                        //   • گاردِ released_at IS NULL = idempotent برای هر اجرای مجدد.
                        $releasedRows = (int) $this->db->execute(
                            "UPDATE kyc_national_code_registry
                             SET released_at = NOW(), release_reason = ?
                             WHERE user_id = ? AND released_at IS NULL",
                            ['account_deletion', $uid]
                        );
                        if ($releasedRows > 0) {
                            $this->logger->info('account_deletion.national_code_registry_released', [
                                'user_id'       => $uid,
                                'released_rows' => $releasedRows,
                            ]);
                        }
                        return $ctx;
                    }
                )
                ->addStep(
                    'deactivate_user',
                    function($ctx) {
                        $uid = (int)$ctx['user_id'];
                        $suffix = bin2hex(random_bytes(4));
                        $anonMobile = '09' . str_pad((string)$uid, 9, '0', STR_PAD_LEFT);
                        // Finding #3 Fix: Complete PII anonymization in users table
                        // FIX-X296 (راند ۷۱): users ستون first_name/last_name/ip_address/
                        // two_factor_recovery_codes ندارد — نام واقعی در full_name است و
                        // پاک‌سازی IP با last_ip انجام می‌شود؛ بقیهٔ ستون‌های شبح حذف شدند.
                        // S5-M3 FIX (S33-B5 audit): ستون‌های PII اضافی (birth_date/gender/
                        // address) هم ناشناس می‌شوند؛ password دیگر ثابتِ حدس‌پذیر
                        // DELETED_ACCOUNT نیست — هش تصادفیِ per-deletion (دفاع در عمق).
                        $anonPasswordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                        // (کپچر ایمیل اصلی FIX-R36-W1 پیش از تراکنش انجام می‌شود)
                        $this->db->query(
                            "UPDATE users SET status = 'deleted', deleted_at = NOW(),
                             email = CONCAT('deleted_', id, '_', ?, '@anon.chortke.ir'),
                             username = CONCAT('deleted_', id, '_', ?),
                             mobile = ?,
                             full_name = 'کاربر حذف‌شده',
                             national_id = NULL,
                             birth_date = NULL,
                             gender = NULL,
                             address = NULL,
                             password = ?,
                             remember_token = NULL,
                             two_factor_secret = NULL,
                             avatar = NULL,
                             bio = NULL,
                             last_ip = '0.0.0.0',
                             account_deletion_requested_at = NULL,
                             account_deletion_expires_at = NULL
                             WHERE id = ?",
                            [$suffix, $suffix, $anonMobile, $anonPasswordHash, $uid]
                        );
                        $recorded = $this->deletionLogModel->recordDeletion($uid, $ctx['deleted_by'], $ctx['reason']);
                        if (!$recorded) {
                            // S7-FIX (DEL-002): صفر ردیف یعنی رقابت را باخته‌ایم —
                            // پاک‌سازی بدون ردِ حسابرسی ممنوع؛ کل ساگا rollback می‌شود.
                            throw new \Core\Exceptions\InvalidStateException(
                                'ثبت ردیف حذف در account_deletion_logs ناموفق بود (رقابت هم‌زمان) — ساگا rollback شد'
                            );
                        }
                        return $ctx;
                    }
                )
                ->addStep(
                    // S7-FIX (EVT-001): رویدادِ reconcile پس‌حذف، داخلِ همان تراکنشِ ساگا
                    // در outbox پایدار می‌شود (الگوی transactional-outbox پروژه — هم‌خانوادهٔ
                    // EmailService). کلید idempotency تضمین می‌کند هر حذف دقیقاً یک رکورد؛
                    // ناشر (cron/daemon) با retry و DLQ اجرایش را تضمین می‌کند و شکستِ
                    // شنونده دیگر «بسته‌شدن بی‌صدا» نیست (قبلاً Throwable فقط warning
                    // می‌شد و cleanup/audit نهایی هرگز بازTRYABLE نبود).
                    'record_durable_reconciliation_event',
                    function($ctx) {
                        if ($this->outbox === null) {
                            return $ctx; // fallback: مسیر legacy direct-dispatch پس از commit
                        }
                        $recorded = $this->outbox->record(
                            'account_deletion',
                            (string)(int)$ctx['user_id'],
                            'account.deleted.reconciliation',
                            [
                                'job'  => \App\Jobs\AccountDeleted\AccountDeletedReconciliationJob::class,
                                'data' => [
                                    'user_id' => (int)$ctx['user_id'],
                                    'email'   => (string)($ctx['email'] ?? ''),
                                    'reason'  => (string)($ctx['reason'] ?? 'account deletion'),
                                ],
                            ],
                            null,
                            null,
                            null,
                            null,
                            1,
                            'account_deleted_reconciliation_' . (int)$ctx['user_id']
                        );
                        if (!$recorded) {
                            throw new \Core\Exceptions\InvalidStateException(
                                'ثبت رویداد پایدار پس‌حذف در outbox ناموفق بود — ساگا rollback شد'
                            );
                        }
                        return $ctx;
                    }
                )
                ->execute();
            });

            // ── S5-M3 FIX: پاک‌سازی پس از commit — فایل‌های KYC/اکسپورت روی دیسک،
            // کش FCM و ابطال سشن‌های زنده (best-effort، غیرمرگبار) ──
            $this->cleanupDeletionArtifacts($userId, $orphanArtifacts);

            // 🛡️ S7-FIX (EVT-001): dispatch مستقیمِ پس از commit فقط در حالتِ نبودِ
            // outbox (fallback legacy) اجرا می‌شود. در مسیر استاندارد، رویداد داخل
            // تراکنشِ ساگا در outbox پایدار شده و OutboxPublisher آن را با retry/DLQ
            // اجرا می‌کند — double-dispatch نداریم و شکستِ dispatch دیگر رویداد را
            // نمی‌کشد. (حالت fail-open قبلی فقط به‌عنوان fallback حفظ شد.)
            if ($this->outbox === null) {
                try {
                    \Core\Container::getInstance()->make(\Core\EventDispatcher::class)
                        ->dispatch(\App\Events\AccountDeletedEvent::class, new \App\Events\AccountDeletedEvent(
                            (int) $userId,
                            (string) $originalEmail,
                            (string) ($reason ?? 'account deletion')
                        ));
                } catch (\Throwable $eventDispatchEx) {
                    // dispatch رویداد نباید موفقیت ساگای حذف را خراب کند (fail-open آگاهانه)
                    $this->logger->warning('account_deletion.event_dispatch_failed', [
                        'user_id' => $userId,
                        'error'   => $eventDispatchEx->getMessage(),
                    ]);
                }
            }

            $this->logger->info('account_deletion.success', ['user_id' => $userId]);
            return true;

        } catch (\Throwable $e) {
            $this->logger->error('account_deletion.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * FIX-R18C (بازگردانی FIX-S24-DELETION-FUNDS): تسویهٔ اسکروهای بازِ کاربر هنگام حذف حساب.
     *
     * قرارداد پین‌شده در AccountDeletionSettlementTest و S18p5DeletionGuardAndWithdrawalNoticeTest:
     *  ۱) اسکروهای disputed → به جریان رسمی رسیدگی اختلاف واگذار می‌شوند (هیچ refundی اجرا
     *     نمی‌شود؛ هشدار account_deletion.disputed_escrows_left_for_admin ثبت می‌شود).
     *  ۲) اسکروی بازِ سمت خریدار → primitive کانونیک refundHeldBudget (انواع بودجه‌ای:
     *     social_task_budget/vitrine_order/...) یا refundEscrowToBuyer (P2P: custom_deal)
     *     با کلید idempotency اختصاصی acct_del_escrow_{id} و metadata حذف حساب.
     *  ۳) اسکروی بازِ سمت فروشنده → استرداد وجه به خریدارِ طرف مقابل (refundEscrowToBuyer).
     *  ۴) شکستِ هر refund → InvalidStateException (fail-closed؛ rollback کل ساگا).
     *  ۵) اجراهای در انتظار (social_task_executions) و ارسالی‌های در انتظار (custom_task_submissions)
     *     روی کمپین‌های خود کاربر خنثی و در لاگ escrows_settled شمرده می‌شوند.
     *
     * این متد باید داخل تراکنشِ ساگا صدا زده شود (refundHeldBudget خودش با inTransaction
     * به تراکنشِ محیطی می‌پیوندد).
     */
    private function settleOpenEscrowsToWallet(int $userId): void
    {
        // ۱) اسکروهای disputed — واگذار به ادمین، غیرمسدودکننده
        $disputedCount = (int)($this->db->fetchColumn(
            "SELECT COUNT(*) FROM escrow_transactions WHERE status = 'disputed' AND (buyer_id = ? OR seller_id = ?)",
            [$userId, $userId]
        ) ?? 0);
        if ($disputedCount > 0) {
            $this->logger->warning('account_deletion.disputed_escrows_left_for_admin', [
                'user_id'        => $userId,
                'disputed_count' => $disputedCount,
            ]);
        }

        // ۲) اسکروهای باز (pending/in_escrow/partial) — تسویه با primitive کانونیک
        $openEscrows = $this->db->fetchAll(
            "SELECT id, order_id, order_type, buyer_id, seller_id, amount, currency, status
             FROM escrow_transactions
             WHERE (buyer_id = ? OR seller_id = ?) AND status IN ('pending','in_escrow','partial')
             ORDER BY id FOR UPDATE",
            [$userId, $userId]
        );
        $settled = 0;
        foreach (is_array($openEscrows) ? $openEscrows : [] as $row) {
            $escrow = $this->toObject($row);
            if ($escrow === null) {
                continue;
            }
            $escrowId  = (int)$escrow->id;
            $buyerId   = (int)$escrow->buyer_id;
            $sellerId  = (int)($escrow->seller_id ?? 0);
            $orderType = (string)($escrow->order_type ?? '');
            $key       = 'acct_del_escrow_' . $escrowId;

            // کاربرِ حذف‌شده «فروشنده» است؟ ذی‌نفعِ استرداد باید خریدارِ طرف مقابل باشد.
            $isSellerSide = ($sellerId === $userId && $buyerId !== $userId);

            if ($isSellerSide || $orderType === 'custom_deal') {
                // مسیر کانونیک P2P — وجه به خریدارِ ردیف اسکرو مسترد می‌شود.
                $result = $this->escrow->refundEscrowToBuyer(
                    $escrowId,
                    $buyerId,
                    $isSellerSide
                        ? 'حذف حساب کاربر فروشنده — استرداد وجه اسکرو به خریدار'
                        : 'حذف حساب کاربر — تسویهٔ اسکروی باز به نفع خریدار',
                    'account_deletion',
                    $key
                );
            } else {
                // اسکروهای بودجه‌ای (social_task_budget / vitrine_order / ...) —
                // قرارداد AdsBudgetSettlementService با metadata حذف حساب.
                $result = $this->escrow->refundHeldBudget(
                    $escrowId,
                    $buyerId,
                    'حذف حساب کاربر — تسویهٔ اسکروی باز به نفع خریدار',
                    'account_deletion',
                    $key,
                    ['deletion_side' => 'buyer', 'order_type' => $orderType]
                );
            }

            if (!is_array($result) || (bool)($result['ok'] ?? false) !== true) {
                // fail-closed: شکست تسویه = شکست حذف حساب (rollback ساگا)
                $error = $result['error'] ?? null;
                $errorMessage = is_scalar($error) ? (string)$error : 'دلیل نامشخص';
                throw new \Core\Exceptions\InvalidStateException(
                    'تسویهٔ اسکروی باز #' . $escrowId . ' هنگام حذف حساب ناموفق بود: '
                    . $errorMessage
                );
            }
            $settled++;
        }

        // ۳) خنثی‌سازی کارِ در انتظارِ ورودی روی کمپین‌های خود کاربر
        $cancelledExecutions = (int)$this->db->execute(
            "UPDATE social_task_executions ste
             JOIN ads a ON a.id = ste.ad_id
             SET ste.status = 'expired', ste.updated_at = NOW()
             WHERE a.user_id = ? AND ste.status = 'pending'",
            [$userId]
        );
        $cancelledSubmissions = (int)$this->db->execute(
            "UPDATE custom_task_submissions s
             JOIN ads a ON a.id = s.task_id
             SET s.status = 'rejected', s.reviewed_at = NOW()
             WHERE a.user_id = ? AND s.status = 'pending'",
            [$userId]
        );

        $this->logger->info('account_deletion.escrows_settled', [
            'user_id'                 => $userId,
            'escrows_settled'         => $settled,
            'disputed_count'          => $disputedCount,
            'incoming_work_cancelled' => $cancelledExecutions + $cancelledSubmissions,
        ]);
    }

    /**
     * S5-M3 FIX (S33-B5 audit): پاک‌سازی مصنوع‌های به‌جامانده از حذف حساب —
     * پس از commit ساگا و best-effort (هر شکست فقط لاگ می‌شود؛ نباید نتیجهٔ
     * حذف حساب را ناموفق جلوه دهد):
     *   ۱) ابطال سشن‌های زنده (الگوی H1: ردیف user_sessions + کلیدهای Redis)
     *   ۲) کش توکن FCM (TTL ۳۰روزه) برای هر پلتفرم ثبت‌شدهٔ کاربر
     *   ۳) فایل‌های اسناد KYC روی دیسک (مسیر نسبی — UploadService خودش
     *      نرمال‌سازی و containment دارد)
     *   ۴) فایل‌های اکسپورت داده (مسیر مطلق + containment سخت‌گیرانه زیر storage/exports)
     *
     * @param array{kyc_files: list<string>, export_files: list<string>, fcm_platforms: list<string>} $artifacts
     */
    private function cleanupDeletionArtifacts(int $userId, array $artifacts): void
    {
        // ۱) سشن‌های زنده
        if ($this->sessionService !== null) {
            try {
                $this->sessionService->invalidateAllUserSessions($userId);
            } catch (\Throwable $e) {
                $this->logger->warning('account_deletion.session_invalidate_failed', [
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        // ۲) کش توکن FCM
        if ($this->cache !== null) {
            foreach ($artifacts['fcm_platforms'] as $platform) {
                try {
                    $this->cache->forget("fcm_token:user:{$userId}:{$platform}");
                } catch (\Throwable $e) {
                    $this->logger->warning('account_deletion.fcm_cache_clear_failed', [
                        'user_id'  => $userId,
                        'platform' => $platform,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }
        }

        // ۳) فایل‌های KYC
        foreach ($artifacts['kyc_files'] as $relPath) {
            if ($this->uploadService === null) {
                break;
            }
            try {
                $this->uploadService->delete($relPath);
            } catch (\Throwable $e) {
                $this->logger->warning('account_deletion.kyc_file_delete_failed', [
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        // ۴) فایل‌های اکسپورت داده (Path containment — مشابه DataExportService::deleteExpiredExports)
        $baseDir = realpath(storage_path('exports'));
        $baseFormatted = $baseDir !== false ? rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR : '';
        foreach ($artifacts['export_files'] as $absPath) {
            try {
                if ($baseFormatted === '') {
                    break;
                }
                $real = realpath($absPath);
                if ($real === false || !str_starts_with($real, $baseFormatted)) {
                    continue; // مسیر خارج از پوشهٔ exports — حذف نمی‌شود
                }
                if (is_file($real)) {
                    @unlink($real);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('account_deletion.export_file_delete_failed', [
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * ثبت درخواست حذف حساب برای API/User settings بدون اجرای حذف فوری.
     */
    /**
     * @return array<string, mixed>
     */
    public function requestDeletion(int $userId, string $reason = ''): array
    {
        if ($userId <= 0) {
            return ['success' => false, 'message' => 'کاربر نامعتبر است.'];
        }

        try {
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return ['success' => false, 'message' => 'کاربر یافت نشد.'];
            }

            // L-27 Fix: ردیف معتبر account_deletion_logs باید ساخته شود؛ در غیر این صورت
            // کرون (که فقط جدول لاگ را می‌خواند) هرگز این درخواست را اجرا نمی‌کند.
            // همچنین مهلت از یک منبع واحد config می‌آید (پیش‌تر users=30روز و log=7روز ناسازگار بودند).
            $graceDays = max(1, int_value(config('account.deletion_grace_days', 7)));

            try {
                // S7-FIX (DEL-001): ثبت لاگِ requested و هم‌ترازسازی فلگ‌های users
                // حالا در «یک» تراکنش اتمیک‌اند — قبلاً لاگ جدا commit می‌شد و شکستِ
                // UPDATE users کاربر را ناموفق نشان می‌داد درحالی‌که کرون درخواستِ
                // زندهٔ حذف را در انتظار داشت (واگرایی log/users + حذف ناخواسته).
                $this->db->transactional(function () use ($userId, $reason, $graceDays) {
                    $this->deletionLogModel->createDeletionRequestInTx($userId, $reason);
                    $this->db->query(
                        "UPDATE users SET account_deletion_requested_at = NOW(), account_deletion_expires_at = DATE_ADD(NOW(), INTERVAL {$graceDays} DAY) WHERE id = ?",
                        [$userId]
                    );
                    return true;
                });
            } catch (\RuntimeException $e) {
                return ['success' => false, 'message' => 'درخواست حذف حساب قبلاً ثبت شده است.'];
            }

            $this->logger->warning('account_deletion.requested', [
                'user_id' => $userId,
                'reason' => $reason,
                'grace_days' => $graceDays,
            ]);

            return ['success' => true, 'message' => 'درخواست حذف حساب ثبت شد.'];
        } catch (\Throwable $e) {
            $this->logger->error('account_deletion.request_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطا در ثبت درخواست حذف اکانت'];
        }
    }

    /**
     * بررسی اینکه حساب در انتظار حذف است یا نه
     */
    public function isPendingDeletion(int $userId): bool
    {
        $request = $this->deletionLogModel->getUserDeletionRequest($userId);
        return $request !== null && $request->status === 'requested';
    }

    /**
     * دریافت اطلاعات درخواست حذف
     */
    public function getDeletionRequest(int $userId): ?\stdClass
    {
        return $this->deletionLogModel->getUserDeletionRequest($userId);
    }

    /**
     * لغو درخواست حذف
     */
    public function cancelDeletion(int $userId): bool
    {
        try {
            // Finding #4 Fix: Cancel deletion request in both account_deletion_logs and users table
            // FIX-CMD167/CMD168 (یافته‌های ۱۶۷ و ۱۶۸): نتیجهٔ claim اتمیک مدل نادیده
            // گرفته نمی‌شود — قبلاً حتی وقتی UPDATE گارددار (WHERE status='requested')
            // صفر ردیف می‌زد (درخواست فعال وجود نداشت یا force هم‌زمان برنده شده بود)،
            // این متد همچنان فلگ‌های users را پاک و true برمی‌گرداند؛ یعنی لغوی که
            // اتفاق نیفتاده «موفق» گزارش می‌شد و ردِ حسابرسی عملیاتی می‌شد. اکنون فقط
            // در صورت بردِ claim اتمیک، فلگ‌ها پاک و true برگردانده می‌شود.
            $claimed = $this->deletionLogModel->cancelDeletionRequest($userId);
            if (!$claimed) {
                $this->logger->info('account_deletion.cancel_noop', [
                    'user_id' => $userId,
                    'reason' => 'no_active_request_or_lost_race',
                ]);
                return false;
            }
            $this->db->query(
                "UPDATE users SET account_deletion_requested_at = NULL, account_deletion_expires_at = NULL WHERE id = ?",
                [$userId]
            );
            $this->logger->info('account_deletion.cancelled', ['user_id' => $userId]);
            return true;
        } catch (\Exception $e) {
            $this->logger->error('account_deletion.cancel_failed', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * دریافت تاریخچه حذف‌ها برای ادمین
     */
    /**
     * @return list<\stdClass>
     */
    /** @return array<int, object> */
    public function getDeletionHistory(int $limit = 50, int $offset = 0): array
    {
        // LOW-02: Bound pagination inputs to defend against excessive memory usage
        $safeLimit = max(1, min(250, $limit));
        $safeOffset = max(0, $offset);

        return $this->deletionLogModel->getDeletionHistory($safeLimit, $safeOffset);
    }
}
