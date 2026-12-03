<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DirectMessage;
use Core\Redis;
use Core\Database;
use App\Services\Settings\AppSettings;
use App\Services\User\UserSettingsService;
use App\Contracts\LoggerInterface;

/**
 * DirectMessageService - Facade / Orchestrator for Direct Messages
 * Delegates to DirectMessageCommandService and DirectMessageQueryService.
 */
class DirectMessageService
{


    private DirectMessageCommandService $commandService;
    private DirectMessageQueryService $queryService;

    public function __construct(
        Redis $redis,
        Database $db,
        LoggerInterface $logger,
        DirectMessage $directMessageModel,
        AppSettings $appSettings,
        UserSettingsService $userSettingsService,
        ?\App\Contracts\OutboxServiceInterface $outbox = null
    ) {
        $this->commandService = new DirectMessageCommandService(
            $redis, $db, $logger, $directMessageModel, $appSettings, $userSettingsService, $outbox
        );
        $this->queryService = new DirectMessageQueryService(
            $redis, $logger, $directMessageModel, $appSettings
        );
    }

    /**
     * @param array<int, array<string, mixed>>|null $attachments
     * @return array<string, mixed>
     */
    public function sendMessage(
        int $senderId,
        int $recipientId,
        string $message,
        ?array $attachments = null,
        ?bool $isEncrypted = false
    ): array {
        return $this->commandService->sendMessage($senderId, $recipientId, $message, $attachments, $isEncrypted);
    }

    // 🛡️ FIX-S30-09 (R75): مسدودسازی کاربر — نوشتن روی user_blocks
    /** @return array<string, mixed> */
    public function blockUser(int $blockerId, int $blockedId): array
    {
        return $this->commandService->blockUser($blockerId, $blockedId);
    }

    /** @return array<string, mixed> */
    public function unblockUser(int $blockerId, int $blockedId): array
    {
        return $this->commandService->unblockUser($blockerId, $blockedId);
    }

    public function isBlockedBy(int $blockerId, int $blockedId): bool
    {
        return $this->commandService->isBlockedBy($blockerId, $blockedId);
    }

    /** @return array<int, array<string, mixed>> */
    public function getConversation(
        int $userId,
        int $otherUserId,
        int $limit = 50,
        int $offset = 0
    ): array {
        return $this->queryService->getConversation($userId, $otherUserId, $limit, $offset);
    }

    /**
     * 🛡️ FIX-T30-17 (T30R2): پیام‌های تازهٔ مکالمه بعد از cursor — پولینگ زندهٔ چت
     * @return array<int, array<string, mixed>>
     */
    public function getConversationAfter(int $userId, int $otherUserId, int $afterId, int $limit = 50): array
    {
        return $this->queryService->getConversationAfter($userId, $otherUserId, $afterId, $limit);
    }

    /** 🛡️ FIX-T30-17 (T30R2): receipt زندهٔ خوانده‌شدن — بالاترین id پیام ارسالیِ خوانده‌شده */
    public function getMaxReadSentId(int $userId, int $otherUserId): int
    {
        return $this->queryService->getMaxReadSentId($userId, $otherUserId);
    }

    /** 🛡️ FIX-T30-17 (T30R2): id پیام‌های حذف‌شدهٔ مکالمه — همگام‌سازی حذف در پولینگ */
    public function getDeletedMessageIds(int $userId, int $otherUserId): array
    {
        return $this->queryService->getDeletedMessageIds($userId, $otherUserId);
    }

    /** @return array<int, array<string, mixed>> */
    public function getConversations(int $userId, int $limit = 20, int $offset = 0): array
    {
        return $this->queryService->getConversations($userId, $limit, $offset);
    }

    /** Backward-compatible API wrapper used by Api\UserController. */
    /** @return array<string, mixed> */
    /** 🛡️ FIX-N12 (R78): total واقعی مکالمات */
    public function countConversations(int $userId): int
    {
        return $this->queryService->countConversations($userId);
    }

    /** 🛡️ FIX-R77-O1 (R78): پیوست + پیام مالکیتش (گیت دانلود) */
    public function getAttachmentWithMessage(int $attachmentId): ?\stdClass
    {
        return $this->queryService->getAttachmentWithMessage($attachmentId);
    }

    /**
     * 🛡️ FIX-R77-O1 (R78): پیوست‌های پیام‌های مکالمه
     * @param list<int> $messageIds
     * @return list<\stdClass>
     */
    public function getAttachmentsForMessages(array $messageIds): array
    {
        return $this->queryService->getAttachmentsForMessages($messageIds);
    }

    /** @return array<string, mixed> */
    public function getUserConversations(int $userId, int $limit = 20, int $offset = 0): array
    {
        $conversations = $this->getConversations($userId, $limit, $offset);
        return [
            'conversations' => $conversations,
            // 🛡️ FIX-N12 (R78): total واقعی از DB — قبلاً count(صفحه) بود و
            // صفحه‌بندی UI از صفحهٔ دوم به بعد قطع می‌شد.
            'total' => $this->queryService->countConversations($userId),
        ];
    }

    /** @return array<string, mixed>|null */
    public function getUserInfo(int $userId, ?int $requesterId = null): ?array
    {
        return $this->queryService->getUserInfo($userId, $requesterId);
    }

    public function setTyping(int $userId, int $recipientId, bool $isTyping = true): void
    {
        $this->commandService->setTyping($userId, $recipientId, $isTyping);
    }

    /** @return array<int, int> */
    public function getTypingUsers(int $userId, ?int $fromUserId = null): array
    {
        // 🛡️ FIX-S30-24 (R77): from ⇒ کلید مستقیم به‌جای SCAN
        return $this->queryService->getTypingUsers($userId, $fromUserId);
    }

    public function hasConversation(int $userId, int $otherUserId): bool
    {
        return $this->queryService->hasConversation($userId, $otherUserId);
    }

    public function markAsRead(int $userId, int $otherUserId): void
    {
        // اصلاح کلیدی معماری CQRS (CQRS Mutation Guard):
        // هدایت عملیات تغییر وضعیت خوانده‌شدن به سرویس Command به جای Query جهت رعایت اصل تفکیک مسئولیت‌ها و حل باگ فراخوانی متد ناموجود
        $this->commandService->markAsRead($userId, $otherUserId);
    }

    public function deleteMessage(int $messageId, int $userId): bool
    {
        return $this->commandService->deleteMessage($messageId, $userId);
    }

    public function addReaction(int $messageId, int $userId, string $emoji): bool
    {
        return $this->commandService->addReaction($messageId, $userId, $emoji);
    }

    public function getUnreadCount(int $userId, ?int $fromUserId = null): int
    {
        return $this->queryService->getUnreadCount($userId, $fromUserId);
    }
}
