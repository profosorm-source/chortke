<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DataExport;
use App\Models\KYCVerification;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSetting;
use App\Models\Wallet;
use Core\Cache;
use Core\Database;
use App\Contracts\LoggerInterface;

/**
 * DataExportService — صادرکردن داده‌های کاربر
 */
class DataExportService
{


    private DataExport $exportModel;
    private User $userModel;
    private Transaction $transactionModel;
    private Wallet $walletModel;
    private KYCVerification $kycVerificationModel;
    private UserSetting $userSettingModel;
    private Database $db;

    private \App\Contracts\LoggerInterface $logger;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        DataExport $exportModel,
        User $userModel,
        Transaction $transactionModel,
        Wallet $walletModel,
        KYCVerification $kycVerificationModel,
        UserSetting $userSettingModel,
        Database $db
    ) {
        $this->logger = $logger;
        $this->exportModel = $exportModel;
        $this->userModel = $userModel;
        $this->transactionModel = $transactionModel;
        $this->walletModel = $walletModel;
        $this->kycVerificationModel = $kycVerificationModel;
        $this->userSettingModel = $userSettingModel;
        $this->db = $db;
    }

    /**
     * ایجاد درخواست صادرکردن
     */
    public function requestExport(int $userId, string $format): ?int
    {
        if (!in_array($format, ['json', 'csv'], true)) {
            $this->logger->warning('data_export.invalid_format', ['format' => $format, 'user_id' => $userId]);
            return null;
        }

        try {
            $exportId = $this->exportModel->createExport($userId, $format);
            $this->logger->info('data_export.requested', ['user_id' => $userId, 'format' => $format, 'export_id' => $exportId]);
            return $exportId;
        } catch (\Exception $e) {
            $this->logger->error('data_export.request_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Task 4-c (یافتهٔ ۳ — سهمیه/dedup): آخرین خروجی «تکمیل‌شده»ٔ کاربر در
     * بازهٔ $withinSeconds اخیر — برای جلوگیری از regenerate کردن خروجی کامل
     * روی هر POST پشت‌سرهم.
     *
     * @return array<string, mixed>|null
     */
    public function findRecentCompletedExport(int $userId, int $withinSeconds = 600): ?array
    {
        try {
            $row = $this->exportModel->findRecentCompleted($userId, $withinSeconds);
            return is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            $this->logger->error('data_export.recent_completed_lookup_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Task 4-c (یافتهٔ ۳ — سهمیه): سقف تعداد رکورد خروجی هر کاربر. اگر کاربر
     * از قبل $maxRecords رکورد دارد، قدیمی‌ترین‌ها (ردیف + فایل روی دیسک با
     * همان الگوی containment/lock پاکسازیِ انقضا) حذف می‌شوند تا رکورد جدید
     * در سقف جا بگیرد — خروجی‌های بی‌سقف پشت‌سرهم دیگر رشد نمی‌کنند.
     */
    public function enforceUserExportQuota(int $userId, int $maxRecords = 10): int
    {
        $pruned = 0;
        try {
            $rows = $this->exportModel->getUserExports($userId, 1000);
            if (count((array)$rows) < $maxRecords) {
                return 0;
            }

            // قدیمی‌ترین‌ها = انتهای لیست نزولی؛ با ردیف جدیدِ در راه سقف پر می‌شود
            $surplus = array_slice((array)$rows, max(0, $maxRecords - 1));

            $baseExportDir = realpath(storage_path('exports'));
            $baseDirFormatted = $baseExportDir !== false ? rtrim($baseExportDir, '/\\') . DIRECTORY_SEPARATOR : '';

            foreach ($surplus as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $exportId = is_numeric($row['id'] ?? null) ? (int)$row['id'] : 0;
                if ($exportId <= 0) {
                    continue;
                }

                // حذف فایل — همان منطق deleteExpiredExports: containment زیر
                // storage/exports + قفل .lock برای جلوگیری از race با دانلود/پاکسازی
                $filePath = is_scalar($row['file_path'] ?? null) ? (string)$row['file_path'] : '';
                if ($filePath !== '' && $baseDirFormatted !== '') {
                    $realPath = realpath($filePath);
                    if ($realPath !== false && str_starts_with($realPath, $baseDirFormatted)) {
                        $lockFile = $realPath . '.lock';
                        if (!file_exists($lockFile)) {
                            touch($lockFile);
                            try {
                                if (file_exists($realPath)) {
                                    unlink($realPath);
                                }
                            } finally {
                                @unlink($lockFile);
                            }
                        }
                    }
                }

                if ($this->exportModel->deleteById($exportId)) {
                    $pruned++;
                }
            }

            if ($pruned > 0) {
                $this->logger->info('data_export.user_quota_pruned', ['user_id' => $userId, 'deleted' => $pruned]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('data_export.user_quota_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
        return $pruned;
    }

    /**
     * Task 4-c (یافتهٔ ۴): ردیف‌های pending/processing یتیم (بیش از $staleSeconds)
     * به‌عنوان failed با پیام «منقضی شده — درخواست ناقص» علامت می‌خورند تا
     * پاکسازی روزانهٔ خروجی‌ها هرگز روی ردیف‌های همیشه-pending گیر نکند.
     */
    public function failStalePendingExports(int $staleSeconds = 3600): int
    {
        try {
            $count = $this->exportModel->failStalePending($staleSeconds, 'منقضی شده — درخواست ناقص');
            if ($count > 0) {
                $this->logger->info('data_export.stale_pending_failed', ['count' => $count]);
            }
            return $count;
        } catch (\Throwable $e) {
            $this->logger->error('data_export.stale_pending_failed_error', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * 🔓 FIX-M08-3 (Section 32): علامت‌گذاری رکورد خروجی به‌عنوان failed — قبلاً
     * مسیر شکست (محتوای null/خطای ذخیره) رکورد را pending نگه می‌داشت و پیام
     * موفقیت به کاربر نشان می‌داد. ایدمپوتنت است (saveExportFile خودش در catch
     * همین وضعیت را می‌نویسد) و برای مسیرهای شکستِ پیش از ذخیرهٔ فایل فراخوانی می‌شود.
     */
    public function markExportFailed(int $exportId, string $error): void
    {
        try {
            $this->exportModel->updateStatus($exportId, 'failed', null, $error);
        } catch (\Throwable $e) {
            $this->logger->error('data_export.mark_failed_error', ['export_id' => $exportId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 🔓 FIX-M08-2 (Section 32): فهرست خروجی‌های اخیر کاربر برای نمایش در صفحهٔ
     * تنظیمات (شامل فلگ downloadable) — file_path عمداً به ویو نشت نمی‌کند.
     *
     * @return list<array<string, mixed>>
     */
    public function listUserExports(int $userId, int $limit = 10): array
    {
        try {
            $rows = $this->exportModel->getUserExports($userId, $limit);
        } catch (\Exception $e) {
            $this->logger->error('data_export.list_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return [];
        }

        $list = [];
        foreach ((array)$rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $expiresAt = is_scalar($row['expires_at'] ?? null) ? (string)$row['expires_at'] : '';
            $notExpired = $expiresAt !== '' && strtotime($expiresAt) > time();
            $status = is_scalar($row['status'] ?? null) ? (string)$row['status'] : '';
            $list[] = [
                'id' => (int)($row['id'] ?? 0),
                'format' => is_scalar($row['format'] ?? null) ? (string)$row['format'] : '',
                'status' => $status,
                'requested_at' => is_scalar($row['requested_at'] ?? null) ? (string)$row['requested_at'] : '',
                'expires_at' => $expiresAt,
                'error_message' => is_scalar($row['error_message'] ?? null) ? (string)$row['error_message'] : '',
                'downloadable' => ($status === 'completed' && !empty($row['file_path']) && $notExpired),
            ];
        }
        return $list;
    }

    /**
     * 🔓 FIX-M08-2 (Section 32): توزیع فایل خروجی برای endpoint امن دانلود —
     * مالکیت (id+user_id)، وضعیت completed، انقضای ۳۰روزه، اعتبارسنجی مسیر
     * (basename بدون پیمایش + containment زیر storage/exports) و الگوی نام
     * export_{id}_{timestamp}.{format} چک می‌شوند؛ خروجی هرگز مسیر فایل را
     * به فراخواننده نمی‌دهد (فقط مسیر مطلق تأییدشده برای سرو درون-پردازشی).
     *
     * @return array{ok: bool, code: int, message: string, path?: string, filename?: string, format?: string}
     */
    public function resolveUserExportFile(int $exportId, int $userId): array
    {
        if ($exportId <= 0 || $userId <= 0) {
            return ['ok' => false, 'code' => 404, 'message' => 'خروجی مورد نظر یافت نشد.'];
        }

        try {
            $row = $this->exportModel->findUserExport($exportId, $userId);
        } catch (\Exception $e) {
            $this->logger->error('data_export.resolve_failed', ['export_id' => $exportId, 'user_id' => $userId, 'error' => $e->getMessage()]);
            return ['ok' => false, 'code' => 500, 'message' => 'خطا در یافتن فایل خروجی.'];
        }

        if (!$row) {
            return ['ok' => false, 'code' => 404, 'message' => 'خروجی مورد نظر یافت نشد.'];
        }

        $status = is_scalar($row['status'] ?? null) ? (string)$row['status'] : '';
        if ($status !== 'completed') {
            return ['ok' => false, 'code' => 409, 'message' => 'این خروجی هنوز تکمیل نشده است.'];
        }

        $filePath = is_scalar($row['file_path'] ?? null) ? (string)$row['file_path'] : '';
        if ($filePath === '') {
            return ['ok' => false, 'code' => 404, 'message' => 'فایل این خروجی دیگر موجود نیست.'];
        }

        $expiresAt = is_scalar($row['expires_at'] ?? null) ? (string)$row['expires_at'] : '';
        if ($expiresAt === '' || strtotime($expiresAt) <= time()) {
            return ['ok' => false, 'code' => 410, 'message' => 'مهلت دریافت این فایل (۳۰ روز) به پایان رسیده است.'];
        }

        // اعتبارسنجی مسیر: containment زیر دایرکتوری exports + basename مقید به الگوی
        // نام‌گذاری همین رکورد (saveExportFile: export_{id}_{timestamp}.{format}) —
        // مسیر ذخیره‌شده مطلق است، پس فقط مؤلفهٔ نام فایل با الگو و id این رکورد
        // سنجیده می‌شود تا هیچ مسیر خارج از پوشه/هیچ فایل دیگری سرو نشود.
        $baseDir = realpath(storage_path('exports'));
        $realPath = realpath($filePath);
        $baseDirFormatted = $baseDir !== false ? rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR : '';
        if ($realPath === false || $baseDirFormatted === '' || !str_starts_with($realPath, $baseDirFormatted)) {
            $this->logger->warning('data_export.path_outside_base_rejected', ['export_id' => $exportId, 'user_id' => $userId]);
            return ['ok' => false, 'code' => 404, 'message' => 'فایل این خروجی دیگر موجود نیست.'];
        }
        $format = is_scalar($row['format'] ?? null) ? (string)$row['format'] : 'json';
        $storedBasename = basename($filePath);
        $namePattern = '/^export_' . (int)$exportId . '_\d+\.(?:' . preg_quote($format, '/') . ')$/i';
        if ($storedBasename === ''
            || preg_match('/[\\/\\\\\0]/', $storedBasename) === 1
            || preg_match($namePattern, $storedBasename) !== 1
            || $storedBasename !== basename($realPath)) {
            $this->logger->warning('data_export.path_basename_rejected', ['export_id' => $exportId, 'user_id' => $userId]);
            return ['ok' => false, 'code' => 404, 'message' => 'فایل این خروجی دیگر موجود نیست.'];
        }
        if (!is_file($realPath) || !is_readable($realPath)) {
            return ['ok' => false, 'code' => 404, 'message' => 'فایل این خروجی دیگر موجود نیست.'];
        }

        return [
            'ok' => true,
            'code' => 200,
            'message' => '',
            'path' => $realPath,
            'filename' => $storedBasename,
            'format' => $format,
        ];
    }

    /**
     * صادرکردن داده‌های JSON
     */
    public function exportJSON(int $userId): ?string
    {
        try {
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return null;
            }

            // Task 4-c (یافتهٔ ۲ — PII): زیرمجموعه‌ها «کاربران ثالث»‌اند؛ خروجی
            // قبلی id/username/email/created_at آن‌ها را مستقیم به مالک درخواست
            // می‌داد (نشت دادهٔ شخصی افراد دیگر). تصمیم GDPR-correct: خروجی
            // data-export مخصوص «مالک» است، پس فقط خلاصهٔ بی‌شناسه می‌گیرد —
            // تعداد کل + تاریخ اولین/آخرین زیرمجموعه (بدون هیچ id/نام/ایمیل).
            $referralsSummary = $this->db->fetch(
                "SELECT COUNT(*) AS count, MIN(created_at) AS first_referral, MAX(created_at) AS last_referral
                 FROM users WHERE referred_by = ?",
                [$userId]
            );
            $referralsSummary = is_object($referralsSummary)
                ? (array)$referralsSummary
                : ['count' => 0, 'first_referral' => null, 'last_referral' => null];

            // Comprehensive data export (Finding #10)
            $data = [
                'user' => $this->sanitizeUserData($user),
                'transactions' => $this->getUserTransactions($userId),
                'wallet' => $this->getUserWallet($userId),
                'kyc' => $this->getUserKYC($userId),
                'settings' => $this->getUserSettings($userId),
                'notifications' => $this->db->fetchAll("SELECT id, type, title, message, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1000", [$userId]) ?: [],
                'direct_messages' => $this->db->fetchAll("SELECT id, sender_id, recipient_id, is_read, created_at FROM direct_messages WHERE sender_id = ? OR recipient_id = ? ORDER BY id DESC LIMIT 1000", [$userId, $userId]) ?: [],
                // 🔓 FIX-M08-4 (Section 32): SELECT * + شرط OR (user_id/worker_id)
                // حذف شد — دادهٔ طرف مقابل (worker_id در ردیف‌های user_id=?) و ستون‌های
                // عملیاتی حساس (worker_ip/fingerprint/metadata/proof_data) همراه
                // دادهٔ کاربر می‌آمد. اکنون فقط ردیف‌هایی که خودِ کاربر مجری آن‌هاست
                // (worker_id = ?) با فهرست ستون صریحِ داده‌های خودش برمی‌گردد.
                'custom_task_submissions' => $this->db->fetchAll(
                    "SELECT id, task_id, status, proof_url, proof_text, reward_amount, reward_currency,
                            reward_paid, submitted_at, approved_at, created_at, updated_at
                     FROM custom_task_submissions WHERE worker_id = ? ORDER BY id DESC LIMIT 1000",
                    [$userId]
                ) ?: [],
                // 🔓 FIX-S32R2-1 (Section 32 / M-08): SELECT * + سقف‌نداشتن — همان
                // سبک custom_task_submissions بالا: فهرست ستون صریحِ داده‌های خودِ
                // مجری (worker_ip/fingerprint/user_agent/device_context/behavior_data/
                // score_breakdown و امتیازهای تله‌متری ضدتقلب حذف شدند) + LIMIT 1000.
                'social_task_executions' => $this->db->fetchAll(
                    "SELECT id, ad_id, executor_id, status, decision, proof_url, proof_text,
                            reward_amount, reward_currency, reward_paid, submitted_at,
                            completed_at, reviewed_at, created_at, updated_at
                     FROM social_task_executions WHERE executor_id = ? ORDER BY id DESC LIMIT 1000",
                    [$userId]
                ) ?: [],
                // Task 4-c (یافتهٔ ۲): خلاصهٔ بی‌شناسه (PII تصمیم — به کامنت بالای متد)
                'referrals' => $referralsSummary,
                // 🔓 FIX-S32R2-1 (Section 32 / M-08): SELECT * + سقف‌نداشتن — فقط
                // ستون‌های مالکیت/شرط/مبلغ/وضعیت/تاریخِ خودِ کاربر + LIMIT 1000.
                'prediction_bets' => $this->db->fetchAll(
                    "SELECT id, user_id, game_id, prediction, amount, amount_usdt, currency, status,
                            payout_amount, payout_usdt, payment_transaction_id, payout_transaction_id,
                            refund_transaction_id, is_deleted, settled_at, created_at, updated_at
                     FROM prediction_bets WHERE user_id = ? ORDER BY id DESC LIMIT 1000",
                    [$userId]
                ) ?: [],
                // 🔓 FIX-S32R2-1 (Section 32 / M-08): SELECT * + سقف‌نداشتن —
                // admin_note (یادداشت داخلی ادمین) و ownership_code (رازِ اثبات
                // مالکیت) حذف شدند؛ بقیه ستون‌های خودِ آگهی + LIMIT 1000.
                'vitrine_listings' => $this->db->fetchAll(
                    "SELECT id, user_id, seller_id, buyer_id, title, description, category, platform,
                            type, listing_type, username, creation_date, specs, member_count,
                            price, price_usdt, min_price_usdt, offer_price_usdt, currency, hold_amount,
                            status, escrow_status, bought_at, accepted_at, expires_at,
                            created_at, updated_at, deleted_at
                     FROM vitrine_listings WHERE seller_id = ? ORDER BY id DESC LIMIT 1000",
                    [$userId]
                ) ?: [],
                'exported_at' => date('Y-m-d H:i:s'),
                'timezone' => date_default_timezone_get(),
            ];

            return (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        } catch (\Exception $e) {
            $this->logger->error('data_export.json_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * صادرکردن داده‌های CSV
     *
     * 🔓 FIX-M08-5 (Section 32): CSV فقط خلاصه بود — اکنون جزئیات تراکنش‌ها (همان
     * فیلدهای JSON: شناسه/نوع/مبلغ/وضعیت/تاریخ) ردیف‌به‌ردیف درج می‌شود و سقف
     * تراکنش‌ها در هر دو قالب ۱۰۰ → ۱۰۰۰ رفت (getUserTransactions).
     */
    public function exportCSV(int $userId): ?string
    {
        try {
            $user = $this->userModel->findById($userId);
            if (!$user) {
                return null;
            }
            $user = (array)$user;

            // 🔓 FIX-H07-6/M09-3 (Section 32): هم‌قرارداد ExportService — عدد منفیٔ
            // خالص دیگر کوت نمی‌شود؛ = + @ / Tab/CR خام / «-» غیرعددی کوت می‌شوند.
            $sanitize = static function(mixed $val): string {
                $str = str_value($val ?? '');
                $quote = false;
                if ($str !== '' && ($str[0] === "\t" || $str[0] === "\r")) {
                    $quote = true;
                } else {
                    $trimmed = ltrim($str, " \t\r\n");
                    if ($trimmed !== '') {
                        $first = $trimmed[0];
                        if ($first === '=' || $first === '+' || $first === '@') {
                            $quote = true;
                        } elseif ($first === '-') {
                            $quote = preg_match('/^-(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) !== 1;
                        }
                    }
                }
                if ($quote) {
                    $str = "'" . $str;
                }
                return '"' . str_replace('"', '""', $str) . '"';
            };

            $csv = "نام,مقدار\n";

            // اطلاعات کاربر
            $csv .= "نام کاربری," . $sanitize($user['username'] ?? '') . "\n";
            $csv .= "نام کامل," . $sanitize($user['full_name'] ?? '') . "\n";
            $csv .= "ایمیل," . $sanitize($user['email'] ?? '') . "\n";
            $csv .= "موبایل," . $sanitize($user['mobile'] ?? 'ندارد') . "\n";
            $csv .= "تاریخ عضویت," . $sanitize($user['created_at'] ?? '') . "\n";

            // تراکنش‌ها (جزئیات + خلاصه) — 🔓 FIX-M08-5 (Section 32)
            $transactions = $this->getUserTransactions($userId);
            $csv .= "\n--- تراکنش‌ها (۱۰۰۰ مورد آخر) ---\n";
            $csv .= "شناسه,نوع,مبلغ,وضعیت,تاریخ\n";
            foreach ($transactions as $transaction) {
                $csv .= str_value($transaction['id'] ?? '') . ','
                    . $sanitize($transaction['type'] ?? '') . ','
                    . str_value($transaction['amount'] ?? '0') . ','
                    . $sanitize($transaction['status'] ?? '') . ','
                    . $sanitize($transaction['created_at'] ?? '') . "\n";
            }
            $csv .= "\nکل تراکنش‌ها," . count($transactions) . "\n";
            $totalAmount = array_sum(array_map(fn(array $t): float => float_value($t['amount'] ?? 0), $transactions));
            $csv .= "کل مبلغ," . $totalAmount . " تومان\n";

            // آمار کیف‌پول
            $wallet = $this->getUserWallet($userId);
            $csv .= "\n--- کیف‌پول ---\n";
            $csv .= "موجودی," . $sanitize(($wallet['balance'] ?? 0) . " تومان") . "\n";

            return $csv;
        } catch (\Exception $e) {
            $this->logger->error('data_export.csv_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * ذخیره فایل صادرشده
     */
    public function saveExportFile(int $exportId, string $format, string $content): ?string
    {
        try {
            $timestamp = date('YmdHis');
            $filename = "export_{$exportId}_{$timestamp}.{$format}";
            $exportDir = storage_path("exports");
            $filepath = $exportDir . "/{$filename}";

            // Finding #9 Fix: Secure permissions 0700 for dir and 0600 for files
            if (!is_dir($exportDir)) {
                mkdir($exportDir, 0700, true);
            }
            @chmod($exportDir, 0700);

            $tempFile = tempnam($exportDir, 'tmp_exp_');
            if ($tempFile !== false) {
                file_put_contents($tempFile, $content);
                chmod($tempFile, 0600);
                rename($tempFile, $filepath);
                chmod($filepath, 0600);
            } else {
                file_put_contents($filepath, $content);
                chmod($filepath, 0600);
            }

            // بروزرسانی وضعیت
            $this->exportModel->updateStatus($exportId, 'completed', $filepath);

            $this->logger->info('data_export.file_saved', ['export_id' => $exportId, 'filepath' => $filepath]);
            return $filepath;
        } catch (\Exception $e) {
            $this->logger->error('data_export.save_failed', ['export_id' => $exportId, 'error' => $e->getMessage()]);
            // Task 4-c (یافتهٔ ۷): پیام خام استثنا ممکن است مسیر سرور داشته باشد
            // و error_message به جدول «خروجی‌های اخیر» کاربر نشت می‌کند — جزئیات
            // واقعی فقط در لاگ (بالای همین catch)؛ کاربر پیام عمومی می‌بیند.
            $this->exportModel->updateStatus($exportId, 'failed', null, 'خطای داخلی هنگام تولید خروجی');
            return null;
        }
    }

    /**
     * حذف فایل‌های منقضی
     */
    public function deleteExpiredExports(): int
    {
        try {
            $expiredExports = $this->exportModel->getExpiredExports();
            $deleted = 0;

            $baseExportDir = realpath(storage_path('exports'));

            foreach ($expiredExports as $export) {
                $filePath = is_array($export) && is_scalar($export['file_path'] ?? null)
                    ? (string)$export['file_path']
                    : '';
                if ($filePath !== '') {
                    $realPath = realpath($filePath);
                    // 🛡️ Path Containment Fix (Issue #25): Ensure base dir has trailing separator
                    $baseDirFormatted = $baseExportDir !== false ? rtrim($baseExportDir, '/\\') . DIRECTORY_SEPARATOR : '';
                    if ($realPath !== false && $baseDirFormatted !== '' && (str_starts_with($realPath, $baseDirFormatted) || $realPath === rtrim($baseDirFormatted, '/\\'))) {
                        $lockFile = $realPath . '.lock';
                        if (file_exists($lockFile)) {
                            continue;
                        }
                        
                        touch($lockFile);
                        try {
                            if (file_exists($realPath)) {
                                unlink($realPath);
                            }
                            $exportId = is_array($export) && is_numeric($export['id'] ?? null) ? (int)$export['id'] : 0;
                            $this->exportModel->clearFilePath($exportId);
                            $deleted++;
                        } finally {
                            @unlink($lockFile);
                        }
                    } else {
                        $exportId = is_array($export) && is_numeric($export['id'] ?? null) ? (int)$export['id'] : 0;
                            $this->exportModel->clearFilePath($exportId);
                    }
                } else {
                    $exportId = is_array($export) && is_numeric($export['id'] ?? null) ? (int)$export['id'] : 0;
                            $this->exportModel->clearFilePath($exportId);
                }
            }

            $this->logger->info('data_export.expired_deleted', ['count' => $deleted]);
            return $deleted;
        } catch (\Exception $e) {
            $this->logger->error('data_export.delete_expired_failed', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * دریافت تراکنش‌های کاربر
     *
     * 🔓 FIX-M08-5 (Section 32): سقف ۱۰۰ → ۱۰۰۰ — «خروجی داده‌های کاربر» با ۱۰۰
     * تراکنش آخر برای کاربران فعال ناقص بود (هر دو قالب JSON/CSV از همین متد تغذیه می‌شوند).
     */
    /** @return list<array<string, mixed>> */
    private function getUserTransactions(int $userId): array
    {
        return $this->transactionModel->getRecentByUserId($userId, 1000);
    }

    /**
     * دریافت کیف‌پول کاربر
     */
    /** @return array<string, mixed> */
    private function getUserWallet(int $userId): array
    {
        $wallet = $this->walletModel->findByUserId($userId);
        if (!$wallet) {
            return [];
        }

        return [
            'balance_irt' => floatval($wallet->balance_irt ?? 0),
            'balance_usdt' => floatval($wallet->balance_usdt ?? 0),
            'locked_irt' => floatval($wallet->locked_irt ?? 0),
            'locked_usdt' => floatval($wallet->locked_usdt ?? 0),
            'total_irt' => floatval($wallet->balance_irt ?? 0) + floatval($wallet->locked_irt ?? 0),
            'total_usdt' => floatval($wallet->balance_usdt ?? 0) + floatval($wallet->locked_usdt ?? 0),
            'currency' => 'multi',
            'balance' => floatval($wallet->balance_irt ?? 0),
        ];
    }

    /**
     * دریافت KYC کاربر
     */
    /** @return array<string, mixed> */
    private function getUserKYC(int $userId): array
    {
        $kyc = $this->kycVerificationModel->findByUserId($userId);
        if (!$kyc) {
            return [];
        }

        return [
            'status' => $kyc->status,
            'verified_at' => $kyc->verified_at ?? null,
            'document_type' => $kyc->document_type ?? null,
        ];
    }

    /**
     * دریافت تنظیمات کاربر
     */
    /** @return array<string, mixed> */
    private function getUserSettings(int $userId): array
    {
        $settings = $this->userSettingModel->getUserSettings($userId);

        $result = [];
        foreach ($settings as $setting) {
            $item = (array)$setting;
            $k = (string)($item['setting_key'] ?? '');
            if ($k !== '') {
                $result[$k] = $item['setting_value'] ?? null;
            }
        }
        return $result;
    }

    /**
     * پاکسازی داده‌های حساس
     */
    /** @return array<string, mixed> */
    private function sanitizeUserData(mixed $user): array
    {
        $userArray = is_object($user) ? get_object_vars($user) : (is_array($user) ? $user : []);
        return [
            'id' => $userArray['id'] ?? null,
            'username' => $userArray['username'] ?? null,
            'full_name' => $userArray['full_name'] ?? null,
            'email' => $userArray['email'] ?? null,
            'mobile' => $userArray['mobile'] ?? null,
            'kyc_status' => $userArray['kyc_status'] ?? null,
            'created_at' => $userArray['created_at'] ?? null,
            'updated_at' => $userArray['updated_at'] ?? null,
        ];
    }
}
