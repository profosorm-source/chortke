<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ContentSubmission;
use App\Models\ContentRevenue;
use App\Models\ContentAgreement;
use Core\Cache;
use Core\TransactionWrapper;
use Core\EventDispatcher;
use App\Contracts\LoggerInterface;
use Core\Exceptions\BusinessException;
use App\Services\Settings\AppSettings;

/**
 * سرویس مدیریت محتوا
 *
 * @package App\Services
 */
class ContentService
{
    // Constants برای business rules
    private const PROFESSIONAL_TIER_MONTHS = 12;
    private const PROFESSIONAL_TIER_SUBMISSIONS = 10;
    private const ACTIVE_TIER_MONTHS = 6;
    private const ACTIVE_TIER_SUBMISSIONS = 5;

    private ContentSubmission $submissionModel;
    private ContentRevenue $revenueModel;
    private ContentAgreement $agreementModel;
    private AppSettings $appSettings;
    private ?\App\Services\Shared\IdempotencyService $idempotencyService = null;
    private ?\App\Contracts\WalletServiceInterface $walletService = null;
    private ?\App\Contracts\OutboxServiceInterface $outboxService = null;
            // متن تعهدنامه
    private const AGREEMENT_TEXT = <<<EOT
تعهدنامه همکاری محتوایی با مجموعه چرتکه

اینجانب با آگاهی کامل از شرایط زیر، محتوای خود را برای انتشار در کانال‌های مجموعه ارسال می‌نمایم:

۱. تمامی محتوای ارسالی متعلق به مجموعه چرتکه خواهد بود و حق انتشار، ویرایش و حذف آن با مجموعه است.
۲. حتی در صورت خروج، بن شدن یا عدم فعالیت در سایت، حق شکایت از مجموعه بابت محتوای منتشرشده را ندارم.
۳. حق حذف، گزارش یا شکایت از محتوای منتشرشده در یوتیوب، آپارات یا سایر شبکه‌ها را ندارم.
۴. درآمد حاصل از محتوا بر اساس نسبت تعیین‌شده بین من و مجموعه تقسیم خواهد شد.
۵. دو ماه اول پس از تأیید، هیچ سودی تعلق نمی‌گیرد.
۶. محتوای ارسالی باید اصل و متعلق به خودم باشد. در صورت کپی بودن، مسئولیت قانونی با اینجانب است.
۷. در صورت تخلف، مجموعه حق تعلیق یا مسدودسازی حساب و توقف پرداخت‌ها را دارد.

با تأیید این تعهدنامه، تمام شرایط فوق را می‌پذیرم.
EOT;

    private \App\Contracts\LoggerInterface $logger;
    private \Core\Database $db;
    private TransactionWrapper $transactionWrapper;
    private ?\App\Services\AntiFraud\VideoFingerprintService $videoFingerprintService = null;

    /**
     * ROOT-CAUSE HELPER (principled, consistent with Model + other Services)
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

    private function stringValue(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? trim((string)$value) : $default;
    }

    private function wallet(): \App\Contracts\WalletServiceInterface
    {
        if ($this->walletService === null) {
            throw new \RuntimeException('WalletService must be injected into ContentService');
        }

        return $this->walletService;
    }

    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        \Core\Database $db,
        ContentSubmission $submissionModel,
        ContentRevenue $revenueModel,
        ContentAgreement $agreementModel,
        TransactionWrapper $transactionWrapper,
        AppSettings $appSettings,
        ?\App\Contracts\OutboxServiceInterface $outboxService = null,
        ?\App\Services\Shared\IdempotencyService $idempotencyService = null,
        ?\App\Contracts\WalletServiceInterface $walletService = null,
        ?\App\Services\AntiFraud\VideoFingerprintService $videoFingerprintService = null
    ) {        $this->logger = $logger;
        $this->db = $db;

                $this->submissionModel = $submissionModel;
        $this->revenueModel = $revenueModel;
        $this->agreementModel = $agreementModel;
        $this->transactionWrapper = $transactionWrapper;
        $this->appSettings = $appSettings;
        $this->outboxService = $outboxService;
        $this->idempotencyService = $idempotencyService;
        $this->walletService = $walletService;
        $this->videoFingerprintService = $videoFingerprintService;
    }

    /**
     * ارسال محتوای جدید
     *
     * @param int $userId
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws BusinessException
     */
    public function submitContent(int $userId, array $data): array
    {
        try {
            // 🛡️ FIX-Q4-MOD24-23: سقف روزانهٔ ارسال — قبل از سهمیهٔ صف بررسی می‌شود
            // (۰ = بی‌سقف، همان رفتار قدیم). ترتیب مهم است: تست سقف روزانه با
            // تنظیمِ سهمیهٔ صف ۰/پر باید پیام «سقف روزانه» بگیرد، نه پیام صف.
            if ($this->hasReachedDailySubmissionCap($userId)) {
                throw new \Core\Exceptions\BusinessException('سقف ارسال محتوا در روز پر شده است. لطفاً فردا دوباره تلاش کنید.');
            }

            // 🛡️ FIX-Q4-MOD24-04: سهمیهٔ «در صف بررسی» = pending + under_review
            // (قبلاً فقط pending شمرده می‌شد و under_review از سهمیه فرار می‌کرد)
            if ($this->hasMaxPendingSubmissions($userId)) {
                throw new \Core\Exceptions\BusinessException('شما حداکثر تعداد مجاز محتوای در انتظار را دارید. لطفاً تا تعیین وضعیت آن‌ها صبر کنید.');
            }

            // Validate platform
            $platform = $this->stringValue($data['platform'] ?? '');
            if (!$this->isValidPlatform($platform)) {
                throw new \Core\Exceptions\BusinessException('پلتفرم انتخابی نامعتبر است.');
            }
            $data['platform'] = $platform;

            // Validate & sanitize URL
            $videoUrl = $this->sanitizeUrl($this->stringValue($data['video_url'] ?? ''));
            if (!$this->validateVideoUrl($videoUrl, $platform)) {
                throw new \Core\Exceptions\BusinessException(sprintf(
                        'لینک ویدیو نامعتبر است. لطفاً لینک صحیح از %s وارد کنید.',
                        $platform
                    ));
            }

            // Check duplicate URL
            // 🛡️ FIX-Q4-MOD24-05: تطابق بر url_hash نرمال‌شده — لینک متفاوتِ همان
            // ویدیو (youtu.be در برابر watch?v=، پارامتر اضافه) تکراری است.
            if ($this->submissionModel->isUrlExists($videoUrl, null, $platform)) {
                throw new \Core\Exceptions\BusinessException('این لینک ویدیو قبلاً ثبت شده است.');
            }

            // Validate agreement
            if (empty($data['agreement_accepted'])) {
                throw new \Core\Exceptions\BusinessException('لطفاً تعهدنامه همکاری را بخوانید و تأیید کنید.');
            }

            // Create submission and agreement in transaction
            $result = $this->transactionWrapper->run(function() use ($userId, $videoUrl, $data) {
                // Create submission
                $submissionId = $this->createSubmission($userId, $videoUrl, $data);

                if (!$submissionId) {
                    throw new BusinessException('خطا در ثبت محتوا.');
                }

                // Create agreement record
                // 🛡️ FIX-CH22: شناسهٔ agreement بررسی می‌شود — قبلاً خروجی
                // createAgreement discard می‌شد؛ شکست خام INSERT (بدون exception)
                // submission با agreement_accepted=1 بدون رکورد تعهدنامهٔ قابل‌ممیزی
                // (IP/fingerprint) commit می‌کرد.
                $agreementId = $this->createAgreement($userId, $submissionId);
                if (!$agreementId) {
                    throw new BusinessException('ثبت تعهدنامهٔ همکاری ناموفق بود (FIX-CH22) — کل ثبت محتوا rollback شد.');
                }

                return $submissionId;
            });

            $submissionId = $result;

            // 🛡️ FIX-A24-02: ثبت اثر انگشت ویدیو فقط پس از موفقیت ثبتِ محتوا
            // (قبلاً در زمان اعتبارسنجی می‌نوشت — ریسک اشغال لینک قبل از ثبت)
            $this->recordVideoFingerprint($videoUrl, $platform);

            // 🛡️ FIX-DEAD-EVENT: رویداد content.submitted هیچ listener ای ندارد
            // (صف بررسی ادمین از پنل قابل مشاهده است) → رکورد بی‌اثر حذف شد.

            // Log activity
            $this->logger->info('content_submission', ['message' => "User {$userId} submitted content #{$submissionId}"]);

            // Clear cache
            return ['success' => true, 'message' => 'محتوای شما با موفقیت ثبت شد و در صف بررسی قرار گرفت.', 'data' => ['submission_id' => $submissionId]];

        } catch (BusinessException $e) {
            $this->logger->error('content.submission.business_failed', [
                'user_id'   => $userId,
                'error'     => $e->getMessage(),
                'exception' => \get_class($e),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, ['operation' => 'content.submitContent']);
            $this->logger->error('content.submission.unexpected_failed', [
                'user_id'   => $userId,
                'error'     => $e->getMessage(),
                'exception' => \get_class($e),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در ثبت محتوا. لطفاً دوباره تلاش کنید.');
        }
    }

    /**
     * تأیید محتوا (ادمین)
     *
     * @param int $submissionId
     * @param int $adminId
     * @return array<string, mixed>
     */
    public function approveSubmission(int $submissionId, int $adminId): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
        if (!$submission) {
                throw new \Core\Exceptions\BusinessException('محتوا یافت نشد.');
        }

            if (!$this->canBeApproved($submission->status)) {
                throw new \Core\Exceptions\BusinessException('وضعیت محتوا اجازه تأیید را نمی‌دهد.');
            }

            $now = date('Y-m-d H:i:s');

            // 🛡️ FIX-CH23: claim اتمیک با CAS — UPDATE شرطی به وضعیت‌های مجاز؛
            // rowCount=0 یعنی رقابت (approve/reject هم‌زمان) ⇒ شکست صریح به‌جای
            // last-writer-wins و eventهای ناسازگار با وضعیت نهایی.
            $claimed = $this->db->table('content_submissions')
                ->where('id', $submissionId)
                ->whereIn('status', [ContentSubmission::STATUS_PENDING, ContentSubmission::STATUS_UNDER_REVIEW])
                ->update([
                    'status' => ContentSubmission::STATUS_APPROVED,
                    'approved_at' => $now,
                    'approved_by' => $adminId,
                ]);
            if (!$claimed) {
                throw new \Core\Exceptions\BusinessException('وضعیت محتوا در حین بررسی توسط فرایند دیگری تغییر کرد.');
            }

            $this->outboxService?->record('content', $submissionId, 'content.approved', [
                'submission_id' => $submissionId,
                'user_id' => $submission->user_id,
                'approved_by' => $adminId,
            ]);

            $this->logger->info('content_approval', ['message' => "Admin {$adminId} approved content #{$submissionId}"]);
            return ['success' => true, 'message' => 'محتوا با موفقیت تأیید شد.', 'data' => []];

        } catch (BusinessException $e) {
            $this->logger->error('content.approval.business_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.approveSubmission', 'submission_id' => $submissionId]);
            $this->logger->error('content.approval.failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در تأیید محتوا.');
        }
    }

    /**
     * رد محتوا (ادمین)
     *
     * @param int $submissionId
     * @param int $adminId
     * @param string $reason
     * @return array<string, mixed>
     */
    public function rejectSubmission(int $submissionId, int $adminId, string $reason): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
        if (!$submission) {
                throw new \Core\Exceptions\BusinessException('محتوا یافت نشد.');
        }

            if (!$this->canBeRejected($submission->status)) {
                throw new \Core\Exceptions\BusinessException('وضعیت محتوا اجازه رد را نمی‌دهد.');
            }

            // Sanitize reason
            $reason = $this->sanitizeText($reason);

            // 🛡️ FIX-CH23: claim اتمیک با CAS (آینهٔ approve) — بدون قفل/شرط وضعیت،
            // دو ادمین یا retry هم‌زمان تصمیم متضاد ثبت می‌کردند.
            $claimed = $this->db->table('content_submissions')
                ->where('id', $submissionId)
                ->whereIn('status', [ContentSubmission::STATUS_PENDING, ContentSubmission::STATUS_UNDER_REVIEW])
                ->update([
                    'status' => ContentSubmission::STATUS_REJECTED,
                    'rejection_reason' => $reason,
                    'rejected_by' => $adminId,
                    'rejected_at' => date('Y-m-d H:i:s'),
                    // 🛡️ FIX-Q4-MOD24-06: ردِ قابل‌رفع، url_hash را آزاد می‌کند —
                    // وگرنه UNIQUE(url_hash) ارسال مجددِ همان ویدیو توسط همان
                    // کاربر را برای همیشه می‌بست (رد فقط ردیف را از isUrlExists
                    // خارج می‌کرد، نه از قید یکتایی).
                    'url_hash' => null,
                ]);
            if (!$claimed) {
                throw new \Core\Exceptions\BusinessException('وضعیت محتوا در حین بررسی توسط فرایند دیگری تغییر کرد.');
            }

                        $this->outboxService?->record('content', $submissionId, 'content.rejected', [
                'submission_id' => $submissionId,
                'user_id' => $submission->user_id,
                'rejected_by' => $adminId,
                'reason' => $reason
            ]);

$this->logger->info('content_rejection', ['message' => "Admin {$adminId} rejected content #{$submissionId}: {$reason}"]);
            return ['success' => true, 'message' => 'محتوا رد شد.', 'data' => []];

        } catch (BusinessException $e) {
            $this->logger->error('content.rejection.business_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.rejectSubmission', 'submission_id' => $submissionId]);
            $this->logger->error('content.rejection.failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در رد محتوا.');
        }
    }

    /**
     * انتشار محتوا (ادمین)
     *
     * @param int $submissionId
     * @param int $adminId
     * @param string $publishedUrl
     * @return array<string, mixed>
     */
    public function publishSubmission(int $submissionId, int $adminId, string $publishedUrl, string $channelName = ''): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
        if (!$submission) {
                throw new \Core\Exceptions\BusinessException('محتوا یافت نشد.');
        }

            if ($submission->status !== ContentSubmission::STATUS_APPROVED) {
                throw new \Core\Exceptions\BusinessException('فقط محتوای تأیید شده قابل انتشار است.');
            }

            // Validate URL
            $publishedUrl = filter_var($publishedUrl, FILTER_SANITIZE_URL);
            if (!filter_var($publishedUrl, FILTER_VALIDATE_URL)) {
                throw new \Core\Exceptions\BusinessException('لینک انتشار نامعتبر است.');
            }

            $now = date('Y-m-d H:i:s');

            $this->submissionModel->update($submissionId, [
                'status' => ContentSubmission::STATUS_PUBLISHED,
                'published_at' => $now,
                'published_url' => $publishedUrl,
                'published_by' => $adminId,
                'channel_name' => $this->sanitizeText($channelName),
            ]);

            $this->outboxService?->record('content', $submissionId, 'content.published', [
                'submission_id' => $submissionId,
                'user_id' => $submission->user_id,
                'published_by' => $adminId,
                'published_url' => $publishedUrl,
                'channel_name' => $channelName
            ]);

$this->logger->info('content_publish', ['message' => "Admin {$adminId} published content #{$submissionId}"]);
            return ['success' => true, 'message' => 'محتوا با موفقیت منتشر شد.', 'data' => []];

        } catch (BusinessException $e) {
            $this->logger->error('content.publish.business_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.publishSubmission', 'submission_id' => $submissionId]);
            $this->logger->error('content.publish.failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در انتشار محتوا.');
        }
    }

    /**
     * ثبت درآمد محتوا (ادمین)
     *
     * @param int $submissionId
     * @param int $adminId
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function recordRevenue(int $submissionId, int $adminId, array $data): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
        if (!$submission) {
                throw new \Core\Exceptions\BusinessException('محتوا یافت نشد.');
        }

            if ($submission->status !== ContentSubmission::STATUS_PUBLISHED) {
                throw new \Core\Exceptions\BusinessException('فقط برای محتوای منتشرشده می‌توان درآمد ثبت کرد.');
            }

            // Check minimum active months
            $activeMonths = $this->submissionModel->getActiveMonths($submission->user_id);
            if ($activeMonths < ContentSubmission::MIN_MONTHS_FOR_REVENUE) {
                $remaining = ContentSubmission::MIN_MONTHS_FOR_REVENUE - $activeMonths;
                throw new \Core\Exceptions\BusinessException(sprintf('کاربر هنوز به حداقل زمان فعالیت نرسیده. %d ماه دیگر باقی مانده.', $remaining));
            }

            // Validate period format (YYYY-MM)
            $period = $this->validatePeriod($this->stringValue($data['period'] ?? ''));
            if (!$period) {
                throw new \Core\Exceptions\BusinessException('فرمت دوره نامعتبر است. (مثال: 1404-01)');
            }

            // FIX-R36-W3 (F-A12-18): check-then-act بسته شد — قفل ردیف submission
            // داخل تراکنش، دو ادمینِ هم‌زمان را سریالایز می‌کند تا برای یک
            // (submission_id, period) دو ردیف درآمد ثبت نشود (بدون نیاز به
            // migration؛ unique-index پیشنهاد آینده باقی است — cross-domain).
            $this->db->beginTransaction();
            $this->db->query(
                "SELECT id FROM content_submissions WHERE id = ? FOR UPDATE",
                [$submissionId]
            );

            // Check duplicate period (inside submission-row lock)
            if ($this->revenueModel->existsForPeriod($submissionId, $period)) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException("درآمد برای دوره {$period} قبلاً ثبت شده است.");
            }

            // Calculate shares
            $revenueData = $this->calculateRevenue($submission->user_id, $data);

            // Create revenue record
            $revenueId = $this->revenueModel->create(array_merge($revenueData, [
                'submission_id' => $submissionId,
                'user_id' => $submission->user_id,
                'period' => $period,
                'views' => int_value($data['views'] ?? 0),
                'status' => ContentRevenue::STATUS_PENDING,
                'created_by' => $adminId,
            ]));

            if (!$revenueId) {
                $this->db->rollback();
                throw new BusinessException('خطا در ثبت درآمد.');
            }

            $this->db->commit();

            // 🛡️ FIX-DEAD-EVENT: رویداد content.revenue_recorded هیچ listener ای
            // ندارد (رکورد درآمد در content_revenues منبع حقیقت است) → حذف شد.

$this->logger->info('content_revenue', ['message' => "Admin {$adminId} added revenue #{$revenueId} for content #{$submissionId}"]);
            return ['success' => true, 'message' => 'درآمد با موفقیت ثبت شد.', 'data' => ['revenue_id' => $revenueId]];

        } catch (BusinessException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->logger->error('content.revenue.business_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.recordRevenue', 'submission_id' => $submissionId]);
            $this->logger->error('content.revenue.unexpected_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در ثبت درآمد.');
        }
    }

    /**
     * ایجاد درآمد محتوا (ادمین) - wrapper with idempotency support
     *
     * @param array<string, mixed> $data
     * @param int $adminId
     * @param string|null $idempotencyKey
     * @return array<string, mixed>
     */
    public function createRevenue(array $data, int $adminId, ?string $idempotencyKey = null): array
    {
        try {
            $submissionId = int_value($data['submission_id'] ?? 0);
            if ($submissionId <= 0) {
                throw new \Core\Exceptions\BusinessException('ID محتوا نامعتبر است.');
            }

            $totalRevenue = float_value($data['total_revenue'] ?? 0);
            if ($totalRevenue <= 0) {
                throw new \Core\Exceptions\BusinessException('مبلغ درآمد باید بیشتر از صفر باشد.');
            }

            $period = trim(str_value($data['period'] ?? ''));
            if (empty($period)) {
                throw new \Core\Exceptions\BusinessException('دوره درآمد الزامی است.');
            }

            $payload = [
                'submission_id' => $submissionId,
                'admin_id' => $adminId,
                'period' => $period,
                'total_revenue' => $totalRevenue,
            ];

            $explicitKey = $idempotencyKey !== null && $idempotencyKey !== '' ? $idempotencyKey : null;

            if ($this->idempotencyService) {
                return $this->idempotencyService->execute('content.createRevenue', $adminId, $payload, function () use (
                    $submissionId,
                    $adminId,
                    $data
                ) {
                    return $this->recordRevenue($submissionId, $adminId, $data);
                }, $explicitKey);
            }

            return $this->recordRevenue($submissionId, $adminId, $data);

        } catch (BusinessException $e) {
            $this->logger->error('content.createRevenue.business_failed', [
                'submission_id' => int_value($data['submission_id'] ?? 0),
                'admin_id' => $adminId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.createRevenue']);
            $this->logger->error('content.createRevenue.failed', [
                'submission_id' => int_value($data['submission_id'] ?? 0),
                'admin_id' => $adminId,
                'error' => $e->getMessage(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در ثبت درآمد.');
        }
    }

    /**
     * پرداخت درآمد به کیف پول کاربر (ادمین)
     *
     * @param int $revenueId
     * @param int $adminId
     * @return array<string, mixed>
     */
    public function payRevenue(int $revenueId, int $adminId): array
    {
        try {
            $this->db->beginTransaction();
            $revenue = $this->revenueModel->findForUpdate($revenueId);

            if (!$revenue) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException('رکورد درآمد یافت نشد.');
            }

            if ($revenue->status === \App\Models\ContentRevenue::STATUS_PAID) {
                $this->db->commit();
                return ['success' => true, 'message' => 'این درآمد قبلاً پرداخت شده است.', 'data' => ['already_paid' => true]];
            }

            if ($revenue->status !== \App\Models\ContentRevenue::STATUS_APPROVED) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException('فقط درآمدهای تأیید شده قابل پرداخت هستند.');
            }

            // 🛡️ FIX-MOD24-02: پرداخت به وضعیتِ محتوای مبدأ گره خورد — درآمدِ
            // محتوای تعلیق‌شده/ردشده قابل پرداخت نیست. قبلاً فقط وضعیت خودِ
            // رکورد درآمد بررسی می‌شد و تعلیق محتوا هیچ رکورد درآمدی را متوقف
            // نمی‌کرد (پول از هیچ واریز می‌شد).
            // ترتیب قفل‌ها: ردیف درآمد (findForUpdate بالا) → خواندن submission؛
            // suspendSubmission همیشه اول submission را قفل می‌کند ⇒ بدون deadlock.
            $submissionId = (int)($revenue->submission_id ?? $revenue->content_id ?? 0);
            $submission = $submissionId > 0
                ? $this->toObject($this->submissionModel->find($submissionId))
                : null;
            if (!$submission
                || !in_array((string)$submission->status, [ContentSubmission::STATUS_APPROVED, ContentSubmission::STATUS_PUBLISHED], true)) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException('وضعیت محتوا اجازهٔ پرداخت نمی‌دهد (محتوا تعلیق/رد شده یا معتبر نیست).');
            }

            $amount = (string)($revenue->net_user_amount ?? $revenue->amount ?? '0');
            if (bccomp($amount, '0', 8) <= 0) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException('مبلغ قابل پرداخت معتبر نیست.');
            }

            $currency = strtolower((string)($revenue->currency ?? 'irt')) === 'usdt' ? 'usdt' : 'irt';
            $depositResult = $this->wallet()->deposit(
                (int)$revenue->user_id,
                $amount,
                $currency,
                [
                    'type' => 'content_revenue',
                    'revenue_id' => $revenueId,
                    'submission_id' => (int)($revenue->submission_id ?? $revenue->content_id ?? 0),
                    'period' => (string)($revenue->period ?? ''),
                    'description' => 'درآمد محتوا - دوره ' . (string)($revenue->period ?? ''),
                    'idempotency_key' => "content_revenue_payment_{$revenueId}",
                ]
            );

            if (empty($depositResult['success'])) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException('خطا در واریز به کیف پول: ' . ($depositResult['message'] ?? ''));
            }

            // 🛡️ FIX-MOD24-20: نتیجهٔ update بررسی می‌شود — اگر UPDATE صفر ردیف بزند
            // (رکورد هم‌زمان تغییر/حذف کرده)، واریز انجام‌شده rollback می‌شود تا
            // «پول واریزشده + رکورد approved» ناهم‌خوان باقی نماند.
            if (!$this->revenueModel->update($revenueId, [
                'status'         => \App\Models\ContentRevenue::STATUS_PAID,
                'paid_at'        => date('Y-m-d H:i:s'),
                'transaction_id' => $depositResult['transaction_id'] ?? null,
                'paid_by_admin'  => $adminId,
            ])) {
                $this->db->rollback();
                throw new \Core\Exceptions\BusinessException('ثبت وضعیت «پرداخت‌شده» ناموفق بود؛ تراکنش لغو شد.');
            }

            $this->outboxService?->record('content_revenue', (int)$revenueId, 'content.revenue.payment_recorded', [
                'revenue_id' => $revenueId,
                'user_id' => (int)$revenue->user_id,
                'submission_id' => (int)($revenue->submission_id ?? $revenue->content_id ?? 0),
                'amount' => $amount,
                'currency' => $currency,
                'transaction_id' => $depositResult['transaction_id'] ?? null,
            ]);

            $this->db->commit();
            return ['success' => true, 'message' => 'درآمد با موفقیت پرداخت شد.', 'data' => ['transaction_id' => $depositResult['transaction_id'] ?? null]];
        } catch (\Core\Exceptions\BusinessException $e) {
            if ($this->db->inTransaction()) $this->db->rollback();
            $this->logger->error('content.revenue.pay_failed', [
                'revenue_id' => $revenueId,
                'error'      => $e->getMessage()
            ]);
            throw $e;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollback();
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, null, ['operation' => 'content.payRevenue', 'revenue_id' => $revenueId]);
            $this->logger->error('content.revenue.pay_failed', [
                'revenue_id' => $revenueId,
                'error'      => $e->getMessage()
            ]);
            throw new \Core\Exceptions\BusinessException('خطای سیستمی در پرداخت درآمد.');
        }
    }

    /**
     * تأیید درآمد محتوا (ادمین)
     *
     * 🛡️ FIX-MOD24-02: وضعیت محتوای مبدأ هم شرط می‌شود — درآمد محتوای
     * تعلیق‌شده/ردشده قابل تأیید نیست (قبلاً فقط وضعیت خود رکورد درآمد
     * خوانده می‌شد و suspendSubmission هیچ رکوردی را متوقف نمی‌کرد).
     * 🛡️ FIX-MOD24-03: claim اتمیک با CAS — UPDATE شرطی روی status='pending'
     * با بررسی rowCount (هم‌الگوی approve/reject محتوا در FIX-CH23)؛
     * check-then-act قبلی اجازه می‌داد دو ادمین هم‌زمان یک رکورد لغوشده را
     * «تأیید» کنند.
     *
     * @param int $revenueId
     * @param int $adminId
     * @return array<string, mixed>
     */
    public function approveRevenue(int $revenueId, int $adminId): array
    {
        try {
            $revenue = $this->toObject($this->revenueModel->find($revenueId));
            if (!$revenue) {
                throw new BusinessException('رکورد درآمد یافت نشد.');
            }
            if ((string)($revenue->status ?? '') !== ContentRevenue::STATUS_PENDING) {
                throw new BusinessException('فقط درآمدهای در انتظار قابل تأیید هستند.');
            }

            // 🛡️ FIX-MOD24-02: گیت وضعیت محتوای مبدأ.
            $submissionId = (int)($revenue->submission_id ?? $revenue->content_id ?? 0);
            $submission = $submissionId > 0
                ? $this->toObject($this->submissionModel->find($submissionId))
                : null;
            if (!$submission
                || !in_array((string)$submission->status, [ContentSubmission::STATUS_APPROVED, ContentSubmission::STATUS_PUBLISHED], true)) {
                throw new BusinessException('وضعیت محتوا اجازهٔ تأیید درآمد نمی‌دهد (محتوا تعلیق/رد شده است).');
            }

            // 🛡️ FIX-MOD24-03: CAS — فقط اگر هنوز pending باشد.
            $claimed = $this->db->table('content_revenues')
                ->where('id', $revenueId)
                ->where('status', ContentRevenue::STATUS_PENDING)
                ->update([
                    'status'      => ContentRevenue::STATUS_APPROVED,
                    'reviewed_by' => $adminId,
                    'reviewed_at' => date('Y-m-d H:i:s'),
                ]);
            if (!$claimed) {
                throw new BusinessException('وضعیت درآمد در حین بررسی توسط فرایند دیگری تغییر کرد؛ دوباره تلاش کنید.');
            }

            $this->logger->info('content_revenue', ['message' => "Admin {$adminId} approved revenue #{$revenueId}"]);
            return ['success' => true, 'message' => 'درآمد تأیید شد.', 'data' => ['revenue_id' => $revenueId]];
        } catch (BusinessException $e) {
            $this->logger->error('content.revenue_approve.business_failed', [
                'revenue_id' => $revenueId,
                'admin_id'   => $adminId,
                'error'      => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.approveRevenue', 'revenue_id' => $revenueId]);
            $this->logger->error('content.revenue_approve.failed', [
                'revenue_id' => $revenueId,
                'admin_id'   => $adminId,
                'error'      => $e->getMessage(),
            ]);
            throw new BusinessException('خطا در تأیید درآمد.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function suspendSubmission(int $submissionId, int $adminId, string $reason): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
        if (!$submission) {
                throw new \Core\Exceptions\BusinessException('محتوا یافت نشد.');
        }

            if (!in_array($submission->status, [ContentSubmission::STATUS_APPROVED, ContentSubmission::STATUS_PUBLISHED], true)) {
                throw new BusinessException('فقط محتوای تأییدشده یا منتشرشده قابل تعلیق است.');
            }

            $reason = $this->sanitizeText($reason);

            // 🛡️ FIX-MOD24-02 (+13): تعلیق داخل تراکنشِ با قفل ردیف submission
            // انجام می‌شود (سریال‌شدن با payRevenue/recordRevenue که همین ردیف را
            // می‌خوانند/قفل می‌کنند) و رکوردهای درآمدِ بازِ همان محتوا (pending/
            // approved) به cancelled می‌روند — درآمد محتوای تعلیق‌شده دیگر قابل
            // تأیید/پرداخت نیست. رکوردهای paid (تاریخچهٔ مالی واقعی) دست‌نخورده
            // می‌مانند. ترتیب قفل: همیشه submission → revenue (پایین به بالا)؛
            // payRevenue فقط ردیف درآمد را قفل می‌کند و submission را بدون قفل
            // می‌خواند ⇒ حلقهٔ deadlock وجود ندارد.
            $cancelledRevenues = $this->transactionWrapper->run(function () use ($submissionId, $adminId, $reason): int {
                $lockedRow = $this->db->query(
                    "SELECT id, status FROM content_submissions WHERE id = ? FOR UPDATE",
                    [$submissionId]
                )->fetch(\PDO::FETCH_OBJ);
                /** @var \stdClass|null $locked */
                $locked = $lockedRow instanceof \stdClass ? $lockedRow : null;
                if (!$locked
                    || !in_array((string)$locked->status, [ContentSubmission::STATUS_APPROVED, ContentSubmission::STATUS_PUBLISHED], true)) {
                    throw new BusinessException('فقط محتوای تأییدشده یا منتشرشده قابل تعلیق است.');
                }

                // 🛡️ FIX-MOD24-20 (بخش تعلیق): نتیجهٔ update بررسی می‌شود.
                if (!$this->submissionModel->update($submissionId, [
                    'status' => ContentSubmission::STATUS_SUSPENDED,
                    'rejection_reason' => $reason,
                    'suspended_by' => $adminId,
                    'suspended_at' => date('Y-m-d H:i:s'),
                ])) {
                    throw new BusinessException('به‌روزرسانی وضعیت محتوا ناموفق بود؛ تعلیق لغو شد.');
                }

                return $this->revenueModel->cancelOpenBySubmission((int)$submissionId, $adminId, 'تعلیق محتوا: ' . $reason);
            });

            // 🛡️ FIX-DEAD-EVENT-SUSPEND-NOTIFY (P1 — pre-existing): رویداد
            // content.suspended هیچ listener ای ندارد → کاربر از تعلیق محتوایش
            // بی‌خبر می‌ماند (محتوا بدون اطلاع از کانالش حذف می‌شود). اصلاح با
            // الگوی استاندارد notification.requested (رویداد بی‌اثر حذف شد).
            try {
                $this->outboxService?->record('notification', (int)$submission->user_id, 'notification.requested', [
                    'user_id'    => (int)$submission->user_id,
                    'type'       => 'content_suspended',
                    'title'      => 'محتوای شما تعلیق شد ⚠️',
                    'message'    => "محتوای شما (شناسه {$submissionId}) تعلیق شد. دلیل: " . ($reason !== '' ? $reason : 'نامشخص'),
                    'data'       => [
                        'submission_id' => (int)$submissionId,
                        'reason'        => $reason,
                    ],
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('content.suspend_notify_failed', [
                    'submission_id' => $submissionId,
                    'error' => $e->getMessage(),
                ]);
            }

$this->logger->info('content_suspended', ['message' => "Admin {$adminId} suspended content #{$submissionId}: {$reason}"]);
            return ['success' => true, 'message' => 'محتوا تعلیق شد.', 'data' => []];

        } catch (BusinessException $e) {
            $this->logger->error('content.suspension.business_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.suspendSubmission', 'submission_id' => $submissionId]);
            $this->logger->error('content.suspension.failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
                'file'          => $e->getFile(),
                'line'          => $e->getLine(),
            ]);
            throw new \Core\Exceptions\BusinessException('خطا در تعلیق محتوا.');
        }
    }

    /**
     * 🛡️ FIX-MOD24-06 — ویرایش کامل محتوا توسط کاربر (فرم کامل + بازارسال بعد از رد).
     *
     * وضعیت‌های قابل ویرایش: pending / under_review / rejected / approved /
     * published. محتوای «تعلیق‌شده» (قفل ادمین) قابل ویرایش نیست — رفع تعلیق
     * فقط از مسیر ادمین (unsuspendSubmission) است.
     *
     * هر ویرایش موفق، محتوا را به «در صف بررسی» (pending) برمی‌گرداند:
     *   • rejected → pending = بازارسالِ اصلاح‌شده (URL ردشده با excludeId=خودش آزاد است)
     *   • approved/published → pending = بازبینی مجدد (محتوای تأییدشده پس از
     *     تغییرِ ماهوی دوباره باید بررسی شود — «تأییدِ قدیمی» به محتوای جدید
     *     تعلق ندارد). درآمدهای قبلی (paid) دست‌نخورده می‌مانند و درآمد جدید
     *     تا تأیید مجدد ثبت نمی‌شود (گیت وضعیت payRevenue/recordRevenue).
     *
     * @param int $userId مالک (برابری با submission.user_id الزامی)
     * @param int $submissionId
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws BusinessException
     */
    public function updateSubmission(int $userId, int $submissionId, array $data): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
            if (!$submission) {
                throw new BusinessException('محتوا یافت نشد.');
            }

            if ((int)$submission->user_id !== $userId) {
                // مالکیت: ویرایش محتوای دیگران هرگز نباید ممکن باشد
                throw new BusinessException('دسترسی به این محتوا وجود ندارد.');
            }

            $editableStatuses = [
                ContentSubmission::STATUS_PENDING,
                ContentSubmission::STATUS_UNDER_REVIEW,
                ContentSubmission::STATUS_REJECTED,
                ContentSubmission::STATUS_APPROVED,
                ContentSubmission::STATUS_PUBLISHED,
            ];
            if (!in_array((string)$submission->status, $editableStatuses, true)) {
                throw new BusinessException('این محتوا در وضعیت فعلی قابل ویرایش نیست (محتوای تعلیق‌شده فقط از طریق پشتیبانی قابل رفع است).');
            }

            // اعتبارسنجی هم‌ارز ثبت جدید
            $platform = $this->stringValue($data['platform'] ?? '');
            if (!$this->isValidPlatform($platform)) {
                throw new BusinessException('پلتفرم انتخابی نامعتبر است.');
            }

            $videoUrl = $this->sanitizeUrl($this->stringValue($data['video_url'] ?? ''));
            // 🛡️ FIX-A24-02: بازرسی ضدتقلب فقط برای لینک/پلتفرمِ «جدید» —
            // ویرایش بدون تغییر لینک نباید ویدیوی خود مالک را دوباره بازرسی کند
            // (هشدار کاذب تکراری برای خود رکورد)
            $isNewVideoForOwner = (
                (string)$submission->video_url !== $videoUrl
                || (string)$submission->platform !== $platform
            );
            if (!$this->validateVideoUrl($videoUrl, $platform, $isNewVideoForOwner)) {
                throw new BusinessException(sprintf(
                    'لینک ویدیو نامعتبر است. لطفاً لینک صحیح از %s وارد کنید.',
                    $platform
                ));
            }

            // یگانگی URL — خودِ رکورد مستثناست؛ محتوای «ردشدهٔ» دیگران آزاد است (FIX-MOD24-06)
            // 🛡️ FIX-A24-04/T24-01: مثل مسیر ثبت، تطابق بر url_hash نرمال‌شده با
            // platform — قبلاً مقایسهٔ خام video_url بود و variant های همان ویدیو
            // (youtu.be در برابر watch?v=، پارامتر اضافه) از یکتایی فرار می‌کردند
            if ($this->submissionModel->isUrlExists($videoUrl, (int)$submissionId, $platform)) {
                throw new BusinessException('این لینک ویدیو قبلاً توسط محتوای دیگری ثبت شده است.');
            }

            $title = $this->sanitizeText($this->stringValue($data['title'] ?? ''));
            if (mb_strlen($title) < 5) {
                throw new BusinessException('عنوان باید حداقل ۵ کاراکتر باشد.');
            }
            $description = $this->sanitizeText($this->stringValue($data['description'] ?? ''));
            $category = $this->sanitizeText($this->stringValue($data['category'] ?? ''));

            // CAS اتمیک روی وضعیت‌های قابل ویرایش — اگر ادمین هم‌زمان تعلیق/رد کند،
            // ویرایش کاربر بی‌اثر می‌شود (نوشتن روی وضعیتِ جدیدِ ادمین ممنوع).
            $claimed = $this->db->table('content_submissions')
                ->where('id', '=', (int)$submissionId)
                ->whereIn('status', $editableStatuses)
                ->update([
                    'platform'    => $platform,
                    'video_url'   => $videoUrl,
                    'url'         => $videoUrl,
                    // 🛡️ FIX-A24-04/T24-01: بازسازی url_hash پس از ویرایش — هش
                    // همیشه با (platform, url) فعلی رکورد هم‌خوان است؛ platform
                    // جزو هش است و تغییر آن بدون بازسازی، فضای یکتایی را جابه‌جا
                    // می‌کرد (هش کهنه می‌ماند و یکتایی نرمال‌شده دور زده می‌شد)
                    'url_hash'    => ContentSubmission::hashVideoUrl($platform, $videoUrl) ?: null,
                    'title'       => $title,
                    'description' => $description,
                    'category'    => $category,
                    'status'      => ContentSubmission::STATUS_PENDING,
                ]);
            if (!$claimed) {
                throw new BusinessException('وضعیت محتوا در حین ویرایش توسط فرایند دیگری تغییر کرد؛ صفحه را نوسازی کنید.');
            }

            // 🛡️ FIX-A24-02: ثبت اثر انگشت فقط پس از موفقیت ویرایش و فقط وقتی
            // (platform, url) واقعاً عوض شده — ویدیوی بدون تغییر، از ثبت اولیه
            // در corpus است و دوباره ثبت نمی‌شود (مستثنا کردن مالک)
            if ($isNewVideoForOwner) {
                $this->recordVideoFingerprint($videoUrl, $platform);
            }

            $wasResubmission = ((string)$submission->status === ContentSubmission::STATUS_REJECTED);
            $this->logger->info('content_submission_updated', [
                'user_id'       => $userId,
                'submission_id' => $submissionId,
                'from_status'   => (string)$submission->status,
                'resubmission'  => $wasResubmission,
            ]);

            return [
                'success' => true,
                'message' => $wasResubmission
                    ? 'اصلاحات شما ثبت شد و محتوا برای بررسی مجدد در صف قرار گرفت.'
                    : 'محتوای شما به‌روزرسانی و برای بررسی مجدد در صف قرار گرفت.',
                'data' => ['submission_id' => $submissionId],
            ];

        } catch (BusinessException $e) {
            $this->logger->error('content.update.business_failed', [
                'user_id'       => $userId,
                'submission_id' => $submissionId,
                'error'         => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $userId, ['operation' => 'content.updateSubmission', 'submission_id' => $submissionId]);
            $this->logger->error('content.update.failed', [
                'user_id'       => $userId,
                'submission_id' => $submissionId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
            ]);
            throw new BusinessException('خطا در به‌روزرسانی محتوا.');
        }
    }

    /**
     * 🛡️ FIX-MOD24-06 — رفع تعلیق محتوا توسط ادمین (نقضِ متقارنِ suspendSubmission).
     *
     * تعلیق همیشه از approved/published اتفاق می‌افتد؛ رفع تعلیق به approved
     * برمی‌گرداند (چرخهٔ انتشار با یک publish مجدد توسط ادمین بسته می‌شود —
     * published_url/channel_name حفظ شده‌اند). درآمدهای لغوشدهٔ زمان تعلیق،
     * لغوشده می‌مانند (تاریخچهٔ مالی واقعی)؛ درآمد جدید برای محتوای رفع‌تعلیق‌شده
     * قابل ثبت است چون payRevenue/recordRevenue گیت وضعیت approved|published دارند.
     *
     * الگوی امنیتی هم‌ارز تعلیق: تراکنش + قفل ردیف + بازبینی وضعیت زیر قفل +
     * بررسی نتیجهٔ update (MOD24-20).
     *
     * @param int $submissionId
     * @param int $adminId
     * @return array<string, mixed>
     * @throws BusinessException
     */
    public function unsuspendSubmission(int $submissionId, int $adminId, string $reason = ''): array
    {
        try {
            $submission = $this->toObject($this->submissionModel->find((int)$submissionId));
            if (!$submission) {
                throw new BusinessException('محتوا یافت نشد.');
            }

            if ((string)$submission->status !== ContentSubmission::STATUS_SUSPENDED) {
                throw new BusinessException('فقط محتوای تعلیق‌شده قابل رفع تعلیق است.');
            }

            $restoredStatus = str_value($this->transactionWrapper->run(function () use ($submissionId): string {
                $lockedRow = $this->db->query(
                    "SELECT id, status, published_url FROM content_submissions WHERE id = ? FOR UPDATE",
                    [$submissionId]
                )->fetch(\PDO::FETCH_OBJ);
                /** @var \stdClass|null $locked */
                $locked = $lockedRow instanceof \stdClass ? $lockedRow : null;
                if (!$locked || (string)$locked->status !== ContentSubmission::STATUS_SUSPENDED) {
                    throw new BusinessException('فقط محتوای تعلیق‌شده قابل رفع تعلیق است.');
                }

                // 🛡️ FIX-Q4-MOD24-06: رفع تعلیق بن‌بست نبود — suspended به «وضعیتِ
                // پیش از تعلیق» برمی‌گردد: اگر محتوا قبلاً منتشر شده بود
                // (published_url موجود) به published وگرنه به approved.
                $restoredStatus = trim((string)($locked->published_url ?? '')) !== ''
                    ? ContentSubmission::STATUS_PUBLISHED
                    : ContentSubmission::STATUS_APPROVED;

                // 🛡️ FIX-MOD24-20: نتیجهٔ update بررسی می‌شود — rowCount=0 یعنی خطای واقعی.
                if (!$this->submissionModel->update($submissionId, [
                    'status'           => $restoredStatus,
                    'rejection_reason' => null,
                    'suspended_by'     => null,
                    'suspended_at'     => null,
                ])) {
                    throw new BusinessException('به‌روزرسانی وضعیت محتوا ناموفق بود؛ رفع تعلیق لغو شد.');
                }

                return $restoredStatus;
            }));

            // اطلاع‌رسانی به کاربر — هم‌ارز تعلیق (الگوی notification.requested)
            try {
                $this->outboxService?->record('notification', (int)$submission->user_id, 'notification.requested', [
                    'user_id' => (int)$submission->user_id,
                    'type'    => 'content_unsuspended',
                    'title'   => 'تعلیق محتوای شما برداشته شد',
                    'message' => "محتوای شما (شناسه {$submissionId}) به حالت تأییدشده بازگشت.",
                    'data'    => ['submission_id' => (int)$submissionId],
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('content.unsuspend_notify_failed', [
                    'submission_id' => $submissionId,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->logger->info('content_unsuspended', ['message' => "Admin {$adminId} unsuspended content #{$submissionId}", 'reason' => $reason, 'restored_status' => $restoredStatus]);
            return [
                'success' => true,
                'message' => 'تعلیق محتوا برداشته شد و محتوا به وضعیت پیش از تعلیق بازگشت.',
                'data' => ['restored_status' => $restoredStatus],
            ];

        } catch (BusinessException $e) {
            $this->logger->error('content.unsuspension.business_failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            \App\Services\Sentry\SentryExceptionHandler::captureException($e, $adminId, ['operation' => 'content.unsuspension', 'submission_id' => $submissionId]);
            $this->logger->error('content.unsuspension.failed', [
                'submission_id' => $submissionId,
                'admin_id'      => $adminId,
                'error'         => $e->getMessage(),
                'exception'     => \get_class($e),
            ]);
            throw new BusinessException('خطا در رفع تعلیق محتوا.');
        }
    }

    /**
     * دریافت متن تعهدنامه
     *
     * @return string
     */
    public function getAgreementText(): string
    {
        return self::AGREEMENT_TEXT;
    }

    /**
     * دریافت تنظیمات محتوا
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return [
            'site_share_percent' => float_value($this->appSettings->get('content_site_share_percent', 40)),
            'tax_percent' => float_value($this->appSettings->get('content_tax_percent', 9)),
            'min_months' => ContentSubmission::MIN_MONTHS_FOR_REVENUE,
            'allowed_platforms' => ContentSubmission::ALLOWED_PLATFORMS,
            'max_pending' => int_value($this->appSettings->get('content_max_pending_submissions', 1)),
        ];
    }

    // ============ Private Helper Methods ============

    /**
     * بررسی تعداد محتوای در انتظار
     *
     * @param int $userId
     * @return bool
     */
    private function hasMaxPendingSubmissions(int $userId): bool
    {
        $limit = int_value($this->appSettings->get('content_max_pending_submissions', 1));
        if ($limit <= 0) {
            // ۰ = بی‌سقف (هم‌راستا با سقف روزانه) — نه «هر تعداد ≥ ۰»
            return false;
        }
        // 🛡️ FIX-Q4-MOD24-04: شمارش با ستون‌های وضعیتِ صف (pending+under_review)
        return $this->submissionModel->countByUserInStatuses(
            $userId,
            [ContentSubmission::STATUS_PENDING, ContentSubmission::STATUS_UNDER_REVIEW]
        ) >= $limit;
    }

    /**
     * سقف روزانهٔ ارسال محتوا (MOD24-23)
     *
     * @param int $userId
     * @return bool
     */
    private function hasReachedDailySubmissionCap(int $userId): bool
    {
        $cap = int_value($this->appSettings->get('content_max_submissions_per_day', 10));
        if ($cap <= 0) {
            return false; // ۰ = بی‌سقف — رفتار قدیم حفظ می‌شود
        }
        return $this->submissionModel->countCreatedTodayByUser($userId) >= $cap;
    }

    /**
     * بررسی اعتبار پلتفرم
     *
     * @param string $platform
     * @return bool
     */
    private function isValidPlatform(string $platform): bool
    {
        return in_array($platform, ContentSubmission::ALLOWED_PLATFORMS, true);
    }

    /**
     * Sanitize URL
     *
     * @param string $url
     * @return string
     */
    private function sanitizeUrl(string $url): string
    {
        $url = trim((string)$url);
        $url = filter_var($url, FILTER_SANITIZE_URL) ?: '';
        if (empty($url)) {
            throw new \InvalidArgumentException('Empty URL');
        }

        $parsed = parse_url($url);
        if (!$parsed || !in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Invalid URL scheme');
        }

        $host = strtolower($parsed['host'] ?? '');
        $blockedHosts = ['localhost', '127.0.0.1', '0.0.0.0', '::1'];
        if (in_array($host, $blockedHosts, true) || empty($host)) {
            throw new \InvalidArgumentException('Blocked host');
        }

        return $url;
    }

    /**
     * Sanitize text
     *
     * @param string $text
     * @return string
     */
    private function sanitizeText(string $text): string
    {
        // FIX-R36-W3 (F-A12-09): ذخیرهٔ خام، escape فقط هنگام رندر — قبلاً مقدار
        // e()-شده در DB می‌نشینید و همهٔ ویوهای مصرف‌کننده (admin/content/* و
        // user/content/*) خودشان e()/$h دارند → متن دوبار-انکود ("&amp;amp;lt;")
        // نمایش داده می‌شد. تمام print-siteهای این فیلدها escape دارند (نمونه‌گردی شد؛
        // هیچ خروجی {!! خام روی این فیلدها وجود ندارد).
        return trim($text);
    }

    /**
     * بررسی اعتبار URL ویدیو
     * 🛡️ S31 — اتصال VideoFingerprintService (بستهٔ «الف» — log-only):
     * پس از اعتبارسنجی موفقِ لینک aparat/youtube، اثر انگشت ویدیو چک و
     * «فقط لاگ» می‌شود؛ تکراری‌بودن block نمی‌کند (تصمیم کاربر، بستهٔ S31).
     * 🛡️ FIX-A24-02: بازرسی فقط-خواندنی است (ثبت در recordVideoFingerprint
     * پس از موفقیت) و برای ویرایشِ بدون تغییر لینک انجام نمی‌شود.
     *
     * @param string $url
     * @param string $platform
     * @param bool $inspectForAntiFraud بازرسی ضدتقلب فقط وقتی لینک/پلتفرم جدید است
     * @return bool
     */
    private function validateVideoUrl(string $url, string $platform, bool $inspectForAntiFraud = true): bool
    {
        if (empty($url)) {
            return false;
        }

        // اگر آپلودسنتر باشد، هر لینک معتبری قابل قبول است
        if ($platform === ContentSubmission::PLATFORM_UPLOAD_CENTER) {
            return (bool)filter_var($url, FILTER_VALIDATE_URL);
        }

        if ($platform === ContentSubmission::PLATFORM_APARAT) {
            $valid = (bool)preg_match('/^https?:\/\/(www\.)?aparat\.com\/v\//i', $url);
            if ($valid && $inspectForAntiFraud) {
                $this->inspectVideoForAntiFraud($url, $platform);
            }
            return $valid;
        }

        if ($platform === ContentSubmission::PLATFORM_YOUTUBE) {
            $valid = (bool)preg_match(
                '/^https?:\/\/(www\.)?(youtube\.com\/watch\?v=|youtu\.be\/)/i',
                $url
            );
            if ($valid && $inspectForAntiFraud) {
                $this->inspectVideoForAntiFraud($url, $platform);
            }
            return $valid;
        }

        return false;
    }

    /**
     * 🛡️ S31 — فراخوانِ امنِ VideoFingerprintService در حالت log-only:
     * سرویس اختیاری است (nullable — هم‌الگوی outboxService/walletService) و
     * هیچ خطایی نباید مسیر submission را بشکند (defensive try/catch بیرونی).
     */
    private function inspectVideoForAntiFraud(string $url, string $platform): void
    {
        try {
            if ($this->videoFingerprintService === null) {
                return;
            }
            $this->videoFingerprintService->inspect($url, $platform);
        } catch (\Throwable $e) {
            $this->logger->warning('content.video_fingerprint.inspect_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * 🛡️ FIX-A24-02 — ثبت اثر انگشت ویدیو فقط پس از موفقیت ثبت/ویرایش.
     *
     * قبلاً checkDuplicate در زمانِ اعتبارسنجی در corpus می‌نوشت (ریسک اشغال
     * لینک با بازرسیِ زودهنگام و هشدار کاذب برای ویرایش مالک). اکنون نوشتن
     * فقط از این نقطه (پس از commit) و بهترین‌تلاش انجام می‌شود — شکست،
     * مسیر محتوا را نمی‌شکند.
     */
    private function recordVideoFingerprint(string $videoUrl, string $platform): void
    {
        try {
            if ($this->videoFingerprintService === null) {
                return;
            }
            $this->videoFingerprintService->recordFingerprint($videoUrl, $platform);
        } catch (\Throwable $e) {
            $this->logger->warning('content.video_fingerprint.record_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Validate period format
     *
     * @param string $period
     * @return string|false
     */
    private function validatePeriod(string $period)
    {
        if (preg_match('/^\d{4}-\d{2}$/', $period)) {
            return $period;
        }
        return false;
    }

    /**
     * ایجاد رکورد submission
     *
     * @param int $userId
     * @param string $videoUrl
     * @param array<string, mixed> $data
     * @return int|null
     */
    private function createSubmission(int $userId, string $videoUrl, array $data): ?int
    {
        return $this->submissionModel->create([
            'user_id' => $userId,
            'platform' => $this->stringValue($data['platform'] ?? ''),
            'video_url' => $videoUrl,
            'title' => $this->sanitizeText($this->stringValue($data['title'] ?? '')),
            'description' => $this->sanitizeText($this->stringValue($data['description'] ?? '')),
            'category' => $this->sanitizeText($this->stringValue($data['category'] ?? '')),
            'agreement_accepted' => 1,
            'agreement_accepted_at' => date('Y-m-d H:i:s'),
            'agreement_ip' => get_client_ip(),
            'agreement_fingerprint' => generate_device_fingerprint(),
        ]);
    }

    /**
     * ایجاد رکورد agreement
     *
     * @return int|null شناسهٔ agreement — null = شکست ثبت (caller موظف به rollback)
     */
    private function createAgreement(int $userId, int $submissionId): ?int
    {
        return $this->agreementModel->create([
            'user_id' => $userId,
            'submission_id' => $submissionId,
            'agreement_text' => self::AGREEMENT_TEXT,
            'ip_address' => get_client_ip(),
            'user_agent' => get_user_agent(),
            'device_fingerprint' => generate_device_fingerprint(),
        ]);
    }

    /**
     * محاسبه درآمد
     *
     * @param int $userId
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function calculateRevenue(int $userId, array $data): array
    {
        $totalRevenue = float_value($data['total_revenue'] ?? 0);

        // Get settings
        $configuredSiteSharePercent = float_value($this->appSettings->get('content_site_share_percent', 40));
        $taxPercent = float_value($this->appSettings->get('content_tax_percent', 9));

        // Calculate user share percent based on tier
        $userSharePercent = $this->calculateUserSharePercent($userId, $configuredSiteSharePercent);

        // 🛡️ FIX-MOD24-01 (تک‌منبع حقیقت): سهم سایت = باقی‌ماندهٔ سهم کاربر.
        // قبلاً سهم سایت مستقل از تنظیمات (پیش‌فرض ۴۰٪) گرفته می‌شد و پاداش
        // سطح کاربر (فعال +۵ / حرفه‌ای +۱۰) از آن کسر نمی‌شد؛ جمع توزیع تا
        // ۱۱۰٪ (و با سقف ۸۰٪ تا ۱۲۰٪) درآمد می‌رسید و رکوردهای سطح حرفه‌ای
        // ۱۰٪ بیش از درآمد کل توزیع می‌کردند. اکنون سهم سایت همیشه باقی‌مانده
        // است ⇒ جمع سهم‌ها دقیقاً ۱۰۰٪.
        if ($userSharePercent > 100.0) {
            // تنظیمات ناسازگار (سهم سایت منفی / سقف سطح > ۱۰۰) — fail-loud،
            // نه توزیع بیش از ۱۰۰٪ و نه سهم سایتِ منفی.
            throw new BusinessException('تنظیمات تقسیم درآمد نامعتبر است: سهم کاربر بیش از ۱۰۰٪ محاسبه شد.');
        }
        $siteSharePercent = round(100.0 - $userSharePercent, 2);

        // 🛡️ FIX-Q4-MOD24-22: مبالغ با bcmath در scale=8 محاسبه می‌شوند (ستون‌ها
        // DECIMAL(24,8) هستند) — گرد کردن float دو رقمی برای USDT خطای واقعی بود
        // (۰٫۱۲۳۴۵۶۷۸ تتر با سهم ۴۰٪ ⇒ ۰٫۰۴، نه ۰٫۰۴۹۳۸۲۷۱). bcmath در scale 8
        // truncate می‌کند (round نیم‌به‌بالا نیست) — جمع سهم‌ها هرگز از درآمد کل
        // بزرگ‌تر نمی‌شود (اختلاف حداکثر ۱e-8 = کفِ همین truncate).
        $total8 = bcmul(sprintf('%.8f', $totalRevenue), '1', 8);
        $siteShareAmount = bcmul($total8, bcdiv(sprintf('%.8f', $siteSharePercent), '100', 8), 8);
        $userShareAmount = bcmul($total8, bcdiv(sprintf('%.8f', $userSharePercent), '100', 8), 8);
        $taxAmount = bcmul($userShareAmount, bcdiv(sprintf('%.8f', $taxPercent), '100', 8), 8);
        $netUserAmount = bcsub($userShareAmount, $taxAmount, 8);

        // Determine currency
        $currency = $this->appSettings->get('currency_mode', 'irt') === 'usdt' ? 'usdt' : 'irt';

        // 🛡️ FIX-MOD24-01 (invariant پیش از INSERT): هیچ توزیعی نمی‌تواند بیش از
        // ۱۰۰٪ درآمد کل باشد. مقایسهٔ مبالغ حالا با bccomp در scale 8 انجام
        // می‌شود (FIX-Q4-MOD24-22) — بدون تلورانسِ شناور دو-رقمی.
        if ($userSharePercent + $siteSharePercent > 100.005
            || bccomp(bcadd($siteShareAmount, $userShareAmount, 8), $total8, 8) === 1) {
            throw new BusinessException('خطای invariant تقسیم درآمد: جمع سهم‌ها از درآمد کل بیشتر است.');
        }

        return [
            'total_revenue' => $totalRevenue,
            'site_share_percent' => $siteSharePercent,
            'site_share_amount' => $siteShareAmount,
            'user_share_percent' => $userSharePercent,
            'user_share_amount' => $userShareAmount,
            'tax_percent' => $taxPercent,
            'tax_amount' => $taxAmount,
            'net_user_amount' => $netUserAmount,
            'currency' => $currency,
        ];
    }

    /**
     * پیش‌نمایش سهم کاربر برای فرم (FIX-Q4-MOD24-12) — همان مسیر محاسبهٔ سرور.
     * قبلاً فرم ادمین همیشه «۱۰۰ − سهم سایت» را نشان می‌داد و پاداش سطح
     * (فعال/حرفه‌ای) را از دست می‌داد؛ اکنون این متد همان قرارداد
     * resolveUserShareTier را برمی‌گرداند.
     *
     * @param int $userId
     * @return array{tier: string, user_percent: float, site_percent: float, tax_percent: float}
     */
    public function getUserSharePreview(int $userId): array
    {
        $configuredSiteSharePercent = float_value($this->appSettings->get('content_site_share_percent', 40));
        $taxPercent = float_value($this->appSettings->get('content_tax_percent', 9));

        $resolved = $this->resolveUserShareTier($userId, 100.0 - $configuredSiteSharePercent);
        $userPercent = round((float)$resolved['percent'], 2);

        return [
            'tier'         => $resolved['tier'],
            'user_percent' => $userPercent,
            'site_percent' => round(100.0 - $userPercent, 2),
            'tax_percent'  => $taxPercent,
        ];
    }

    /**
     * محاسبه درصد سهم کاربر بر اساس سطح فعالیت
     *
     * @param int $userId
     * @param float $siteSharePercent
     * @return float
     */
    private function calculateUserSharePercent(int $userId, float $siteSharePercent): float
    {
        return $this->resolveUserShareTier($userId, 100.0 - $siteSharePercent)['percent'];
    }

    /**
     * تعیین tier و درصد سهم کاربر — منبع واحد حقیقت برای recordRevenue و
     * getUserSharePreview (FIX-Q4-MOD24-12: پیش‌نمایش = همان مسیر سرور).
     *
     * @param int $userId
     * @param float $baseUserPercent
     * @return array{tier: string, percent: float}
     */
    private function resolveUserShareTier(int $userId, float $baseUserPercent): array
    {
        $activeMonths = $this->submissionModel->getActiveMonths($userId);
        $totalSubmissions = $this->submissionModel->countByUser(
            $userId,
            ContentSubmission::STATUS_PUBLISHED
        );

        // Professional tier
        $profBonus = float_value($this->appSettings->get('content_professional_bonus_percent', 10));
        $profMax   = float_value($this->appSettings->get('content_professional_max_percent', 80));
        if ($activeMonths >= self::PROFESSIONAL_TIER_MONTHS &&
            $totalSubmissions >= self::PROFESSIONAL_TIER_SUBMISSIONS) {
            // FIX-R36-W3 (F-A12-17): tier هرگز نباید سهم کاربر را از پایهٔ tier عادی
            // کمتر کند — اگر ادمین سقف/بونوس را نادرست (پایین‌تر از پایه) تنظیم کند،
            // max(base, …) وارونگی نیت tier را می‌بندد.
            return ['tier' => 'professional', 'percent' => max(
                $baseUserPercent,
                min($baseUserPercent + $profBonus, $profMax)
            )];
        }

        // Active tier
        $actBonus = float_value($this->appSettings->get('content_active_bonus_percent', 5));
        $actMax   = float_value($this->appSettings->get('content_active_max_percent', 75));
        if ($activeMonths >= self::ACTIVE_TIER_MONTHS &&
            $totalSubmissions >= self::ACTIVE_TIER_SUBMISSIONS) {
            // FIX-R36-W3 (F-A12-17): همان گارد کف برای tier فعال.
            return ['tier' => 'active', 'percent' => max(
                $baseUserPercent,
                min($baseUserPercent + $actBonus, $actMax)
            )];
        }

        // Normal tier
        return ['tier' => 'normal', 'percent' => $baseUserPercent];
    }

    /**
     * بررسی امکان تأیید
     *
     * @param string $status
     * @return bool
     */
    private function canBeApproved(string $status): bool
    {
        return in_array($status, [
            ContentSubmission::STATUS_PENDING,
            ContentSubmission::STATUS_UNDER_REVIEW
        ], true);
    }

    /**
     * بررسی امکان رد
     *
     * @param string $status
     * @return bool
     */
    private function canBeRejected(string $status): bool
    {
        return in_array($status, [
            ContentSubmission::STATUS_PENDING,
            ContentSubmission::STATUS_UNDER_REVIEW
        ], true);
    }

    /**
     * ارسال نوتیفیکیشن درآمد
     *
     * @param object $submission
     * @param array<string, mixed> $revenueData
     * @param string $period
     * @return array<string, mixed>
     */

    
}