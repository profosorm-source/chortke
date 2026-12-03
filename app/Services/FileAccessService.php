<?php

namespace App\Services;

use App\Models\FileAccess;
use App\Contracts\LoggerInterface;
class FileAccessService
{


    private FileAccess $fileModel;
    /** پوشه‌هایی که بدون احراز هویت قابل دسترسی هستند */
    private const PUBLIC_FOLDERS = ['avatars', 'banners', 'captcha'];

    /** FIX-R36-W3 (F-A12-06): منبع واحد لیست پوشه‌های عمومی — UploadService::PUBLIC_FOLDERS
     * (+ captcha که ریشهٔ فیزیکی‌اش storage/captcha است ولی محتوایش عمومی).
     * قبلاً دو لیست واگرا بودند («captcha» اینجا، «site-images» آنجا) و هر تغییری
     * در یکی دیگری را stale می‌گذاشت (مهمان از مسیر گیت‌دار 403 می‌گرفت). */
    /** @return list<string> */
    private function publicFolders(): array
    {
        return array_values(array_unique(array_merge(
            \App\Services\UploadService::PUBLIC_FOLDERS,
            self::PUBLIC_FOLDERS
        )));
    }

    /** پوشه‌های حساس که دسترسی باید لاگ شود */
    private const SENSITIVE_FOLDERS = ['kyc', 'receipts', 'dispute-evidence'];

    private \App\Contracts\LoggerInterface $logger;
    private \App\Services\Shared\PolicyService $policy;
    public function __construct(
        \App\Contracts\LoggerInterface $logger,
        FileAccess $fileModel,
        ?\App\Services\Shared\PolicyService $policy = null
    ) {        $this->logger = $logger;

                $this->fileModel = $fileModel;
                $this->policy = $policy ?? app(\App\Services\Shared\PolicyService::class);
    }
    /** @return array<string, mixed> */
    public function checkAccess(string $folder, string $filename, ?int $userId, bool $isAdmin): array
    {
        // ── ادمین: دسترسی کامل ──────────────────────────────────────────────
        // 🛡️ FIX-M10-H4 (گزارش جامع M10): پوشهٔ KYC دیگر با is_adminِ خام bypass
        // نمی‌شود — مجوزِ ریزدانهٔ kyc.pii لازم است (reviewer ممتاز). قبلاً هر
        // حسابِ is_admin=1 (حتی support با مجوزِ محدود) با URL مستقیم به همهٔ
        // مدارک KYC دسترسی داشت و گیتِ kyc.pii صفحهٔ review را دور می‌زد.
        if ($isAdmin) {
            if ($folder === 'kyc' && $userId !== null) {
                if (!$this->policy->authorizeById('kyc.pii', (int)$userId)) {
                    $this->logger->warning('file_access.kyc_pii_denied', [
                        'user_id' => (int)$userId,
                        'folder'  => $folder,
                        'file'    => $filename,
                    ]);
                    return $this->deny_result('دسترسی به مدارک هویتی نیازمند مجوز kyc.pii است');
                }
                // audit دسترسیِ ادمین به مدارک (الزام گزارش: ثبتِ actor)
                $this->logger->info('file_access.kyc_pii_admin', [
                    'user_id' => (int)$userId,
                    'folder'  => $folder,
                    'file'    => $filename,
                ]);
            }
            return $this->allow();
        }

        // ── عمومی ────────────────────────────────────────────────────────────
        if (in_array($folder, $this->publicFolders(), true)) {
            return $this->allow();
        }

        // ── از اینجا login الزامی است ────────────────────────────────────────
        if (!$userId) {
            return $this->deny_result('برای مشاهده این فایل باید وارد سیستم شوید');
        }

        // ── per-folder ───────────────────────────────────────────────────────
        return match ($folder) {
            'kyc'                                             => $this->accessKyc($filename, $userId),
            'receipts'                                        => $this->accessReceipt($filename, $userId),
            'task-proofs'                                     => $this->accessTaskProof($filename, $userId),
            'task-samples'                                    => $this->accessTaskSample($filename, $userId),
            'ad-tasks'                                        => $this->accessAdTaskSample($filename, $userId),
            'dispute-evidence'                                => $this->accessDisputeEvidence($filename, $userId),
            'story-proofs', 'inf-proof'                       => $this->accessStoryProof($filename, $userId),
            'story-media', 'inf-brief'                        => $this->accessStoryMedia($filename, $userId),
            'influencer', 'influencer-profiles', 'influencer-verification' => $this->accessInfluencerProfile($filename, $userId),
            'ticket-attachments'                              => $this->accessTicketAttachment($filename, $userId),
            // 🛡️ FIX-T30-N1: پوشهٔ bug-reports از نگاشت ticket_messages جدا شد —
            // مالکیت اسکرین‌شات گزارش باگ از خود bug_reports.screenshot_path.
            'bug-reports'                                     => $this->accessBugReportAttachment($filename, $userId),
            'messages'                                        => $this->accessMessageAttachment($filename, $userId),
            default                                           => $this->deny_result('پوشه ناشناخته است'),
        };
    }

    public function isSensitiveFolder(string $folder): bool
    {
        return in_array($folder, self::SENSITIVE_FOLDERS, true);
    }

    public function logAccess(string $folder, string $filename, string $action, ?int $userId, string $ip): void
    {
        if ($userId === null) {
            return;
        }

        try {
            $this->fileModel->logFileAccess($folder, $filename, $userId, $action, $ip);
        } catch (\Throwable $logEx) {
            // 🛡️ FIX-S10-10: شکستِ ثبتِ دسترسی دیگر «بی‌صدا» نیست — دسترسی به
            // حساس‌ترین فایل‌ها باید ردپای ممیزی داشته باشد؛ لاگ + Sentry.
            $this->logger->warning('file_access.audit_write_failed', [
                'folder' => $folder,
                'file'   => $filename,
                'action' => $action,
                'user_id' => $userId,
                'error'  => $logEx->getMessage(),
            ]);
        }
    }

    public function logDeniedAccess(string $folder, string $filename, ?int $userId, string $ip): void
    {
        $logUserId = $userId ?? 0;

        // H-09 Fix: Log security warnings to system logs for brute force detection
        $this->logger->warning('file.access.denied', [
            'folder' => $folder,
            'filename' => $filename,
            'user_id' => $logUserId,
            'ip' => $ip
        ]);

        try {
            $this->fileModel->logDeniedFileAccess($folder, $filename, $logUserId, $ip);
        } catch (\Throwable) {
            // silent
        }
    }
    /** @return array<string, mixed> */
    private function allow(): array
    {
        return ['allowed' => true, 'reason' => ''];
    }
    /** @return array<string, mixed> */
    private function deny_result(string $reason): array
    {
        return ['allowed' => false, 'reason' => $reason];
    }
    /** @return array<string, mixed> */
    private function accessKyc(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkKycOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا متعلق به شما نیست');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    private function accessReceipt(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkReceiptOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا متعلق به شما نیست');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    private function accessTaskProof(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkTaskProofOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }

    /** @return array<string, mixed> */
    private function accessTaskSample(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkTaskSampleOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }

    /** @return array<string, mixed> */
    private function accessAdTaskSample(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkAdTaskSampleOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }

    /** @return array<string, mixed> */
    private function accessDisputeEvidence(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkDisputeEvidenceOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    private function accessStoryProof(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkStoryProofOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    private function accessStoryMedia(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkStoryMediaOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    private function accessInfluencerProfile(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkInfluencerProfileOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا متعلق به شما نیست');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    /** @return array<string, mixed> */
    private function accessMessageAttachment(string $filename, int $userId): array
    {
        // M-14 FIX: only the sender or recipient of the direct message may view its attachment.
        if (!$this->fileModel->checkMessageAttachmentOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }
    /** @return array<string, mixed> */
    /**
     * 🛡️ FIX-T30-N1: دسترسی مالک به اسکرین‌شات گزارش باگ
     * (ادمین از شاخهٔ isAdmin بالاتر دسترسی کامل دارد).
     */
    private function accessBugReportAttachment(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkBugReportAttachmentOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }

    private function accessTicketAttachment(string $filename, int $userId): array
    {
        if (!$this->fileModel->checkTicketAttachmentOwnership($filename, $userId)) {
            return $this->deny_result('فایل یافت نشد یا دسترسی غیرمجاز');
        }

        return $this->allow();
    }
}
