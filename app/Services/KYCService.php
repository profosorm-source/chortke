<?php

namespace App\Services;

use App\Services\KYC\KYCCommandService;
use App\Services\KYC\KYCQueryService;
use App\Services\Notification\NotificationService;
use App\Contracts\LoggerInterface;
use App\Models\KYCVerification;
use Core\Database;
use Core\Encryption;
use Core\RateLimiter;
use App\Services\Search\SearchQuery;
use App\Data\SearchResult;

/**
 * KYCService — Facade
 * Logic به KYCCommandService و KYCQueryService منتقل شده.
 */
class KYCService
{
    /**
     * Centralized toObject (root-cause normalization for DB results).
     * Guarantees object (never array/mixed) before any ->prop access.
     */
    private function toObject(mixed $data): ?\stdClass
    {
        if ($data === null || $data === false) return null;
        // 🛡️ FIX-PS-C2: قرارداد لایهٔ مدل normalizeToObject است — همیشه stdClass.
        if ($data instanceof \stdClass) return $data;
        if (is_object($data)) return (object)(array)$data;
        if (is_array($data)) return (object)$data;
        return (object)(array)$data;
    }


    private KYCCommandService $commandService;
    private KYCQueryService $queryService;
    // BUGFIX-CTRL-RAW-SQL-2026-06: keep a reference to the model so the
    // admin-side concurrency lock and document cleanup can be exposed
    // without re-instantiating it (or letting the controller talk to
    // Database directly the way it used to).
    private KYCVerification $kycModel;

    public function __construct(
        LoggerInterface $logger,
        Database $db,
        KYCVerification $kycModel,
        UploadService $uploadService,
        \App\Adapters\KycFaceVerificationAdapter $aiAdapter,
        Encryption $encryption,
        RateLimiter $rateLimiter,
        NotificationService $notificationService,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        $this->kycModel = $kycModel;
        $this->commandService = new KYCCommandService(
            $logger, $db,
            $uploadService,
            $kycModel,
            $aiAdapter,
            $encryption,
            $rateLimiter,
            $notificationService,
            $outbox
        );
        $this->queryService = new KYCQueryService($logger, $db, $kycModel, $encryption);
    }

    // ─── Admin operations exposed for KYCController ────────────

    /**
     * BUGFIX-CTRL-RAW-SQL-2026-06: thin proxy to KYCVerification::lockForReview().
     * Returns true if this admin acquired (or refreshed) the review lock.
     */
    public function lockForReview(int $kycId, int $adminId, int $staleMinutes = 30): bool
    {
        return $this->kycModel->lockForReview($kycId, $adminId, $staleMinutes);
    }

    /**
     * BUGFIX-CTRL-RAW-SQL-2026-06: thin proxy to KYCVerification::deleteDocuments().
     */
    public function deleteDocuments(int $kycId): bool
    {
        return $this->kycModel->deleteDocuments($kycId);
    }

    /**
     * 🛡️ FIX-M10-H12: ردیف‌های مدرک برای صفحهٔ review ادمین.
     * @return list<\stdClass>
     */
    public function getDocuments(int $kycId): array
    {
        return $this->kycModel->getDocuments($kycId);
    }

    // ─── Command ────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data
     * @param array<int|string, mixed> $files
     * @return array<string, mixed>
     */
    public function submitKYC(int $userId, array $data, array $files): array
    { return $this->commandService->submit($userId, $data, $files); }

    /** @return array<string, mixed> */
    public function verifyKYC(int $kycId, int $adminId): array
    { return $this->commandService->verify($kycId, $adminId); }

    /** @return array<string, mixed> */
    public function rejectKYC(int $kycId, int $adminId, string $reason): array
    { return $this->commandService->reject($kycId, $adminId, $reason); }

    // ─── Query ──────────────────────────────────────────────────

    public function isApproved(int $userId): bool
    { return $this->queryService->isApproved($userId); }

    /** @return array<string, mixed> */
    public function canSubmitKYC(int $userId): array
    { return $this->queryService->canSubmitKYC($userId); }

    /** @return array<string, mixed> */
    public function detectPhotoshop(string $imagePath): array
    { return $this->queryService->detectPhotoshop($imagePath); }

    /**
     * 🛡️ FIX-PS-C2: مسیر SearchQuery → SearchResult؛ مسیر آرایه‌ای (کنترلرها) → list<\stdClass>.
     *
     * @return list<\stdClass>|\App\Services\Search\SearchResult
     */
    public function getAll(mixed $query = [], int|bool $limitOrMask = 20, int $offset = 0, bool $maskPII = false): mixed
    {
        if ($query instanceof SearchQuery) {
            return $this->queryService->getAll($query, (bool)$limitOrMask);
        }

        // FIX-KYC-ENCRYPTED-LIST: مسیر آرایه‌ای (کنترلر ادمین) قبلاً مستقیم به مدل
        // می‌رفت و ciphertext خام v2:... نمایش داده می‌شد. اکنون مثل مسیر SearchQuery
        // از کوئری‌سرویس عبور می‌کند تا رمزگشایی + ماسک PII اعمال شود.
        return $this->queryService->getAllByFilters(
            is_array($query) ? $query : [],
            is_int($limitOrMask) ? $limitOrMask : 20,
            $offset,
            $maskPII
        );
    }

    /** @param array<string, mixed> $filters */
    public function count(array $filters = []): int
    { return $this->queryService->count($filters); }

    /**
     * FIX-X167: شمارنده‌های SLA صف KYC.
     * 🛡️ FIX-PS-C2: داک‌بلاک تک‌خطی قبلی @return را ثبت نمی‌کرد (تگ وسط خط).
     *
     * @return array{promised: int, breached: int}
     */
    public function getSlaCounters(): array
    { return $this->queryService->getSlaCounters(); }

    /** FIX-X168: رکورد KYC کاربر خودش با رمزگشایی + ماسک PII */
    public function findForUser(int $userId): ?\stdClass
    { return $this->queryService->findByUserIdMasked($userId); }

    public function find(int $id, bool $maskPII = false): ?\stdClass
    {
        $result = $this->toObject($this->queryService->find($id, $maskPII));
        if (!$result) { return null; }
        // Already normalized inside queryService, but ensure guard at facade too
        if (isset($result->id)) {
            return $result;
        }
        return null;
    }

    /** @return array<string, mixed> */
    public function getStatsByStatus(): array
    { return $this->queryService->getStatsByStatus(); }

    public function deleteVerificationImage(int $id): bool
    { return $this->queryService->deleteVerificationImage($id); }
}
