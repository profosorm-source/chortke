<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Contracts\LoggerInterface;

/**
 * SearchProjectionListener — همگام‌سازی Read-Model جستجو با رویدادهای دامنه (CQRS Write→Read).
 *
 * این Listener جایگزین فایل خالی پیشین `Search\DomainActivityListener` است و
 * تنها مسئولیت آن، به‌روزرسانی جدول `search_projections` در پاسخ به رویدادهای
 * دامنه است. هیچ side-effect دیگری (مالی/نوتیفیکیشن/...) اینجا انجام نمی‌شود تا
 * مرز مسئولیت با `App\Listeners\DomainActivityListener` حفظ شود.
 *
 * طراحی fail-safe: هر خطا فقط لاگ می‌شود و هرگز جریان اصلی دامنه را نمی‌شکند.
 */
final class SearchProjectionListener
{
    private SearchIndexer $indexer;
    private LoggerInterface $logger;
    private \Core\Database $db;
    public function __construct(
        SearchIndexer $indexer,
        LoggerInterface $logger,
        \Core\Database $db
    ) {        $this->indexer = $indexer;
        $this->db = $db;
        $this->logger = $logger;

    }

    /** @param array<string, mixed> $payload */
    private function payloadId(array $payload, string ...$keys): int|string
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;
            if (is_int($value) || is_string($value)) {
                return $value;
            }
        }

        return 0;
    }

    /**
     * نقطه‌ی ورود واحد؛ نام رویداد را به handler مناسب map می‌کند.
     */
    /** @param array<string, mixed> $data */
    public function handle(string|object $event, array $data = []): void
    {
        [$eventName, $payload] = $this->normalize($event, $data);

        try {
            match ($eventName) {
                // ── معاملات / مالی ──
                // 🛡️ FIX-S23-C8: 'wallet.mutation.completed' (FIX-EV-4، WalletService:206) تنها
                // رویدادِ واقعیِ موتاسیون کیف‌پول است — payload شامل transaction_id/user_id/result.
                // نام‌های قدیمی wallet.deposit/withdraw.completed در آرایهٔ bootstrap حذف شدند
                // (صفر تولیدکننده) اما آرم‌ها به‌عنوان قابلیتِ قابل‌فراخوانی مستقیم حفظ شده‌اند.
                'wallet.deposit.completed',
                'wallet.withdraw.completed',
                'wallet.pay.completed',
                'wallet.mutation.completed'   => $this->indexTransaction($payload),
                'withdrawal.created',
                'withdrawal.approved'         => $this->indexWithdrawal($payload),
                'deposit.manual_created',
                'deposit.manual_approved'     => $this->indexManualDeposit($payload),

                // ── محتوا و تسک ──
                'content.created',
                'content.approved'            => $this->indexContent($payload),

                // ── ویترین ──
                'vitrine.listing_created',
                'vitrine.listing_updated'     => $this->indexVitrine($payload),
                'vitrine.listing_removed',
                'vitrine.listing_expired'     => $this->deactivate('vitrine', $this->payloadId($payload, 'id', 'listing_id')),

                // ── تیکت ──
                'ticket.created',
                'ticket.updated'              => $this->indexTicket($payload),

                // ── پیام مستقیم ──
                'direct_message.sent'         => $this->indexDirectMessage($payload),
                'direct_message.deleted',
                'message.deleted'             => $this->deactivateDirectMessage($payload),

                // ── اینفلوئنسر ──
                'influencer.profile_updated'  => $this->indexInfluencer($payload),

                // ── Prediction ──
                'prediction.created',
                'prediction.updated'          => $this->indexPrediction($payload),
                'prediction.deleted'          => $this->deactivate('prediction', $this->payloadId($payload, 'id')),

                // ── Lottery ──
                'lottery.created',
                'lottery.updated'             => $this->indexLottery($payload),
                'lottery.deleted'             => $this->deactivate('lottery', $this->payloadId($payload, 'id')),

                // ── Investment ──
                'investment.created',
                'investment.updated'          => $this->indexInvestment($payload),
                'investment.deleted'          => $this->deactivate('investment', $this->payloadId($payload, 'id')),

                // ── Bank Card ──
                'bank_card.created',
                'bank_card.updated'           => $this->indexBankCard($payload),
                'bank_card.deleted'           => $this->deactivate('bank_card', $this->payloadId($payload, 'id')),

                // ── KYC ──
                'kyc.created',
                'kyc.updated',
                'kyc.approved',
                'kycapproved',
                'k.y.c.approved'              => $this->indexKyc($payload),

                // ── Escrow ──
                'escrow.created',
                'escrow.updated',
                'escrow.released'              => $this->indexEscrow($payload),

                // ── Social Task ──
                'social_task.created',
                'social_task.updated',
                'social_task_execution.created',
                'social_task_execution.updated',
                'task.completed'                => $this->indexSocialTask($payload),
                'social_task.deleted'           => $this->deactivate('social_task', $this->payloadId($payload, 'id')),

                // ── Crypto Deposit ──
                'crypto_deposit.created',
                'crypto_deposit.updated',
                'crypto_deposit.completed'      => $this->indexCryptoDeposit($payload),

                // ── Message Moderation (Ticket Messages) ──
                'ticket_message.created',
                'ticket_message.moderated'      => $this->indexTicketMessage($payload),

                // ── Coupon ──
                'coupon.created',
                'coupon.updated'              => $this->indexCoupon($payload),
                'coupon.deleted'              => $this->deactivate('coupon', $this->payloadId($payload, 'id')),

                // ── حذف عمومی ──
                'account.deleted'             => $this->deactivateOwner(
                    isset($payload['user_id']) && (is_int($payload['user_id']) || (is_string($payload['user_id']) && is_numeric($payload['user_id'])))
                        ? (int)$payload['user_id']
                        : 0
                ),

                default                       => null,
            };
        } catch (\Throwable $e) {
            $this->logger->warning('search.projection.sync_failed', [
                'event' => $eventName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Handlers
    // ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $d */
    private function indexTransaction(array $d): void
    {
        $result = is_array($d['result'] ?? null) ? $d['result'] : $d;
        $id = int_value($result['transaction_db_id'] ?? $d['transaction_db_id'] ?? 0);
        $txId = str_value($result['transaction_id'] ?? $d['transaction_id'] ?? '');
        $userId = int_value($d['user_id'] ?? 0);
        if ($id <= 0 && $txId === '') {
            return;
        }

        $title = trim(($result['type'] ?? 'transaction') . ' ' . ($result['amount'] ?? ''));
        $content = trim(($result['description'] ?? '') . ' ' . $txId);

        // FIX-R36-W3 (F-A14-09): fallback crc32($txId) حذف شد — برخورد crc32 با
        // entity_id واقعی ردیف‌های دیگر می‌توانست projection یک تراکنش دیگر را
        // overwrite کند (UNIQUE entity_type+entity_id). بدون transaction_db_id →
        // skip+log (FIX-S23-C8: payload واقعی همیشه transaction_db_id دارد).
        if ($id <= 0) {
            $this->logger->warning('search.projection.transaction_without_db_id', ['transaction_id' => $txId]);
            return;
        }

        $this->dualScope('transaction', $id, $userId, 'transactions', $txId, $title, $content, [
            'transaction_id' => $txId,
            'amount'   => $result['amount'] ?? null,
            'currency' => $result['currency'] ?? null,
            'status'   => $result['status'] ?? null,
            'type'     => $result['type'] ?? null,
        ]);
    }

    /** @param array<string, mixed> $d */
    private function indexWithdrawal(array $d): void
    {
        $id = int_value($d['id'] ?? $d['withdrawal_id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $userId = int_value($d['user_id'] ?? 0);
        $ref = str_value($d['tracking_code'] ?? $d['transaction_id'] ?? '');
        $this->dualScope('withdrawal', $id, $userId, 'withdrawals', $ref,
            'withdrawal ' . ($d['amount'] ?? ''),
            trim($ref . ' ' . ($d['status'] ?? '')),
            [
                'tracking_code' => $d['tracking_code'] ?? null,
                'amount' => $d['amount'] ?? null,
                'status' => $d['status'] ?? null,
            ]
        );
    }

    /** @param array<string, mixed> $d */
    private function indexManualDeposit(array $d): void
    {
        $id = int_value($d['deposit_id'] ?? $d['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $userId = int_value($d['user_id'] ?? 0);
        $ref = str_value($d['tracking_code'] ?? $d['transaction_id'] ?? '');
        $this->dualScope('manual_deposit', $id, $userId, 'manual_deposits', $ref,
            'manual deposit ' . ($d['amount'] ?? ''),
            trim($ref . ' ' . ($d['status'] ?? '')),
            ['tracking_code' => $d['tracking_code'] ?? null, 'amount' => $d['amount'] ?? null, 'status' => $d['status'] ?? null]
        );
    }

    /** @param array<string, mixed> $d */
    private function indexContent(array $d): void
    {
        // 🛡️ FIX-S23-C8: payload واقعیِ content.approved/outbox (ContentService:231) کلید
        // submission_id دارد — قبلاً هر دو مسیر content.created/content.approved چون کلیدِ
        // id/content_id را پیدا نمی‌کردند، صامت return می‌شدند.
        $id = int_value($d['content_id'] ?? $d['id'] ?? $d['submission_id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $userId = int_value($d['user_id'] ?? 0);
        $this->dualScope('content', $id, $userId, 'content', str_value($d['title'] ?? ''),
            str_value($d['title'] ?? ''),
            trim(str_value($d['description'] ?? ''). ' ' . str_value($d['video_url'] ?? '')),
            ['title' => $d['title'] ?? null, 'status' => $d['status'] ?? null, 'platform' => $d['platform'] ?? null]
        );
    }

    /** @param array<string, mixed> $d */
    private function indexVitrine(array $d): void
    {
        $id = int_value($d['id'] ?? $d['listing_id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        // FIX-S32 (بخش ۳۲): scope=user هم‌تراز با خوانندهٔ UserSearchGateway —
            // ویترین مالک (seller) در جستجوی شخصی خودش از projection می‌خواند؛
            // خریدار (buyer) همچنان از مسیر live fallback می‌گیرد (پوشش projection فقط seller).
        $this->indexer->index(
            'vitrine', $id,
            str_value($d['title'] ?? ''),
            trim(str_value($d['description'] ?? ''). ' ' . str_value($d['username'] ?? '')),
            [
                'title' => $d['title'] ?? null,
                'price_usdt' => $d['price_usdt'] ?? null,
                'status' => $d['status'] ?? null,
                'username' => $d['username'] ?? null,
            ],
            ($d['status'] ?? 'active') !== 'deleted',
            int_value($d['seller_id'] ?? 0)?: null,
            'user',
            'vitrines',
            str_value($d['username'] ?? ''));
    }

    /** @param array<string, mixed> $d */
    private function indexTicket(array $d): void
    {
        $id = int_value($d['ticket_id'] ?? $d['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $userId = int_value($d['user_id'] ?? 0);
        $this->dualScope('ticket', $id, $userId, 'tickets', str_value($d['ticket_code'] ?? ''),
            str_value($d['subject'] ?? ''),
            trim(str_value($d['subject'] ?? ''). ' ' . str_value($d['status'] ?? '')),
            ['subject' => $d['subject'] ?? null, 'status' => $d['status'] ?? null, 'priority' => $d['priority'] ?? null]
        );
    }

    /** @param array<string, mixed> $d */
    private function indexDirectMessage(array $d): void
    {
        $id = int_value($d['id'] ?? $d['message_id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        // پیام مستقیم بین دو طرف؛ هر دو طرف باید بتوانند جستجو کنند → دو رکورد
        $senderId = int_value($d['sender_id'] ?? 0);
        $recipientId = int_value($d['recipient_id'] ?? 0);
        $message = str_value($d['message'] ?? '');

        foreach (array_filter([$senderId, $recipientId]) as $ownerId) {
            $this->indexer->index(
                'direct_message',
                // entity_id منحصربه‌فرد per owner تا UNIQUE(entity_type, entity_id) نشکند.
                // FIX-R36-W3 (F-A14-07): شناسهٔ واقعی پیام فقط در metadata.message_id —
                // hydrate برای این entity_type، id را از metadata برمی‌گرداند تا
                // مصرف‌کننده‌ها لینک/اکشن روی «شناسهٔ ناموجود» نسازند.
                (int)($id * 10 + ($ownerId === $senderId ? 1 : 2)),
                'message',
                $message,
                ['message_id' => $id, 'sender_id' => $senderId, 'recipient_id' => $recipientId],
                true,
                $ownerId,
                'user',
                'direct_messages',
                null
            );
        }
    }

    /** @param array<string, mixed> $d */
    private function indexInfluencer(array $d): void
    {
        $id = int_value($d['profile_id'] ?? $d['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $this->indexer->index(
            'influencer', $id,
            str_value($d['username'] ?? ''),
            trim(str_value($d['bio'] ?? ''). ' ' . str_value($d['platform'] ?? ''). ' ' . str_value($d['page_url'] ?? '')),
            ['username' => $d['username'] ?? null, 'platform' => $d['platform'] ?? null, 'status' => $d['status'] ?? null],
            ($d['status'] ?? 'active') !== 'deleted',
            int_value($d['user_id'] ?? 0)?: null,
            'module',
            'influencers',
            str_value($d['username'] ?? ''));
    }

    /** @param array<string, mixed> $d */
    private function indexSocialTask(array $d): void
    {
        // FIX-R36-W3 (F-A14-10): جداسازی هویت — قبلاً execution_id ?? task_id ?? id
        // بین رویدادهای «تسک» و «اجرا» مشترک بود و دو entity متفاوت با id برابر
        // روی یک ردیف projection همدیگر را overwrite می‌کردند. اکنون:
        // execution → entity_type='social_task_execution'، task → 'social_task'
        // (module ثابت 'social_tasks' می‌ماند تا registry گیت‌وی نشکند؛
        // execution events امروز تولیدکننده ندارند — لاتنت).
        if (isset($d['execution_id']) && int_value($d['execution_id']) > 0) {
            $id = int_value($d['execution_id']);

            $userId = int_value($d['user_id'] ?? 0);
            $title = str_value($d['title'] ?? 'Social Task Execution');
            $platform = str_value($d['platform'] ?? '');
            $status = str_value($d['status'] ?? '');

            $this->dualScope(
                'social_task_execution', $id, $userId, 'social_tasks', str_value($d['execution_ref'] ?? '') ?: $platform,
                $title,
                trim($title . ' ' . $platform . ' ' . $status),
                ['platform' => $platform, 'status' => $status, 'title' => $title]
            );
            return;
        }

        $id = int_value($d['task_id'] ?? $d['id'] ?? 0);
        if ($id <= 0) return;
        
        $userId = int_value($d['user_id'] ?? 0);
        $title = str_value($d['title'] ?? 'Social Task');
        $platform = str_value($d['platform'] ?? '');
        $status = str_value($d['status'] ?? '');
        
        $this->dualScope(
            'social_task', $id, $userId, 'social_tasks', $platform, 
            $title, 
            trim($title . ' ' . $platform . ' ' . $status),
            ['platform' => $platform, 'status' => $status, 'title' => $title]
        );
    }

    /** @param array<string, mixed> $d */
    private function indexCryptoDeposit(array $d): void
    {
        $id = int_value($d['deposit_id'] ?? $d['id'] ?? 0);
        if ($id <= 0) return;
        
        $userId = int_value($d['user_id'] ?? 0);
        $txHash = str_value($d['tx_hash'] ?? $d['transaction_hash'] ?? '');
        $wallet = str_value($d['wallet_address'] ?? $d['address'] ?? '');
        $network = str_value($d['network'] ?? '');
        $amount = str_value($d['amount'] ?? '');
        
        $this->dualScope(
            'crypto_deposit', $id, $userId, 'crypto_deposits', $txHash, 
            'Crypto Deposit ' . $amount, 
            trim($txHash . ' ' . $wallet . ' ' . $network),
            ['tx_hash' => $txHash, 'wallet_address' => $wallet, 'network' => $network, 'amount' => $amount]
        );
    }

    /** @param array<string, mixed> $d */
    private function indexTicketMessage(array $d): void
    {
        $id = int_value($d['message_id'] ?? $d['id'] ?? 0);
        if ($id <= 0) return;
        
        $userId = int_value($d['user_id'] ?? 0);
        $ticketId = int_value($d['ticket_id'] ?? 0);
        $content = str_value($d['content'] ?? $d['message'] ?? '');
        
        $this->dualScope(
            'ticket_message', $id, $userId, 'ticket_messages', (string)$ticketId, 
            'Ticket Message #' . $ticketId, 
            $content,
            ['ticket_id' => $ticketId]
        );
    }

    // ─────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────

    /**
     * نمایه‌گذاری در scope=user (مالک) — رکورد متعلق به یک کاربر.
     */
    /** @param array<string, mixed> $metadata */
    private function dualScope(
        string $entityType,
        int $entityId,
        int $ownerId,
        string $module,
        ?string $ref,
        string $title,
        string $content,
        array $metadata
    ): void {
        if ($entityId <= 0) {
            return;
        }
        $this->indexer->index(
            $entityType,
            $entityId,
            $title !== '' ? $title : $entityType,
            $content,
            $metadata,
            true,
            $ownerId > 0 ? $ownerId : null,
            'user',
            $module,
            $ref
        );
    }

    private function deactivate(string $entityType, int|string $entityId): void
    {
        $id = (int)$entityId;
        if ($id > 0) {
            $this->indexer->deactivate($entityType, $id);
        }
    }

    /** @param array<string, mixed> $payload */
    private function deactivateDirectMessage(array $payload): void
    {
        $id = $this->payloadId($payload, 'message_id', 'id');
        if ((int)$id > 0) {
            $this->indexer->deactivateDirectMessage((int)$id);
        }
    }

    private function deactivateOwner(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        // غیرفعال‌سازی نرم تمام projectionهای کاربر حذف‌شده
        try {
            $database = $this->db;
            $database->execute(
                "UPDATE search_projections SET is_active = 0, updated_at = NOW() WHERE owner_id = ?",
                [$userId]
            );
            $this->logger->info('search.projection.owner_deactivated', ['user_id' => $userId]);
        } catch (\Throwable $e) {
            $this->logger->warning('search.projection.owner_deactivation_failed', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function normalize(string|object $event, array $data): array
    {
        if (is_object($event)) {
            $eventData = method_exists($event, 'getData') ? (array)$event->getData() : [];
            if (method_exists($event, 'getName')) {
                return [(string)$event->getName(), $eventData];
            }
            $ref = new \ReflectionClass($event);
            $short = preg_replace('/Event$/', '', $ref->getShortName());
            $name = strtolower((string)preg_replace('/([a-z0-9])([A-Z])/', '$1.$2', (string)$short));
            return [$name, $eventData];
        }

        return [$event, $data];
    }

    /** @param array<string, mixed> $d */
    private function indexPrediction(array $d): void
    {
        $id = int_value($d['id'] ?? $d['game_id'] ?? 0);
        if ($id <= 0) return;
        // FIX-R36-W3 (F-A14-08): whitelist فیلدهای نمایشی — کل payload به‌عنوان
        // metadata نسخهٔ دوم در search_projections می‌گرفت (data-sprawl PII).
        $meta = array_intersect_key($d, array_flip(['title', 'description', 'status', 'sport_type', 'team_home', 'team_away']));
        // 🛡️ M-04 (بخش ۳۲): نام ماژول با Backfill و رجیستری یکسان شد ('prediction'
        // مفرد) و بازیِ پیش‌بینی عمومی است → scope='module' (قبلاً dualScope با
        // 'predictions' جمع نوشته می‌شد و با UNIQUE(entity_type, entity_id) ردیف
        // backfill را بازنویسی می‌کرد).
        $this->indexer->index(
            'prediction',
            $id,
            str_value($d['title'] ?? 'Prediction Game'),
            str_value($d['description'] ?? ''),
            $meta,
            empty($d['deleted_at']),
            null,
            'module',
            'prediction',
            null
        );
    }

    /** @param array<string, mixed> $d */
    private function indexLottery(array $d): void
    {
        $id = int_value($d['id'] ?? $d['round_id'] ?? 0);
        if ($id <= 0) return;
        // FIX-R36-W3 (F-A14-08): whitelist فیلدهای نمایشی.
        $meta = array_intersect_key($d, array_flip(['title', 'description', 'status', 'type', 'round_number', 'draw_date']));
        // 🛡️ M-04 (بخش ۳۲): هم‌تراز با Backfill — 'lottery' مفرد + scope='module'
        // (موجودیت عمومی؛ قبلاً 'lotteries' جمع با scope=user نوشته می‌شد).
        $this->indexer->index(
            'lottery',
            $id,
            str_value($d['title'] ?? 'Lottery Round'),
            str_value($d['description'] ?? ''),
            $meta,
            empty($d['deleted_at']),
            null,
            'module',
            'lottery',
            null
        );
    }

    /** @param array<string, mixed> $d */
    private function indexInvestment(array $d): void
    {
        $id = int_value($d['id'] ?? $d['investment_id'] ?? 0);
        if ($id <= 0) return;
        $userId = int_value($d['user_id'] ?? 0);
        // FIX-R36-W3 (F-A14-08): whitelist فیلدهای نمایشی.
        $meta = array_intersect_key($d, array_flip(['amount', 'currency', 'status', 'plan_name', 'profit_earned', 'created_at']));
        // 🛡️ M-04 (بخش ۳۲): نام ماژول با Backfill یکسان شد ('investment' مفرد) —
        // data مالک‌دار است و scope=user (مسیر خوانندهٔ زنده) می‌ماند.
        $this->dualScope('investment', $id, $userId, 'investment', null, 'Investment ' . ($d['amount'] ?? ''), str_value($d['status'] ?? ''), $meta);
    }

    /** @param array<string, mixed> $d */
    private function indexBankCard(array $d): void
    {
        $id = int_value($d['id'] ?? $d['card_id'] ?? 0);
        if ($id <= 0) return;
        $userId = int_value($d['user_id'] ?? 0);
        // FIX-R36-W3 (F-A14-08): whitelist سخت‌گیرانه — شماره کارت/sheba/PAN هرگز
        // نباید در metadata projection نسخهٔ دوم بگیرند.
        $meta = array_intersect_key($d, array_flip(['bank_name', 'status', 'created_at']));
        $this->dualScope('bank_card', $id, $userId, 'bank_cards', null, 'Bank Card', str_value($d['bank_name'] ?? ''), $meta);
    }

    /** @param array<string, mixed> $d */
    private function indexKyc(array $d): void
    {
        $id = int_value($d['id'] ?? $d['kyc_id'] ?? 0);
        if ($id <= 0) return;
        $userId = int_value($d['user_id'] ?? 0);
        // FIX-R36-W3 (F-A14-08): whitelist سخت‌گیرانه — national_id/تصاویر/شناسه‌ها
        // هرگز نباید در metadata projection کپی شوند.
        $meta = array_intersect_key($d, array_flip(['status', 'created_at']));
        $this->dualScope('kyc', $id, $userId, 'kyc', null, 'KYC Submission', str_value($d['status'] ?? ''), $meta);
    }

    /** @param array<string, mixed> $d */
    private function indexEscrow(array $d): void
    {
        $id = int_value($d['id'] ?? $d['escrow_id'] ?? 0);
        if ($id <= 0) return;
        $userId = int_value($d['user_id'] ?? 0);
        // FIX-R36-W3 (F-A14-08): whitelist فیلدهای نمایشی.
        $meta = array_intersect_key($d, array_flip(['status', 'amount', 'currency', 'created_at']));
        // 🛡️ M-04 (بخش ۳۲): نام ماژول با Backfill یکسان شد ('escrow' مفرد).
        $this->dualScope('escrow', $id, $userId, 'escrow', null, 'Escrow #' . $id, str_value($d['status'] ?? ''), $meta);
    }

    /** @param array<string, mixed> $d */
    private function indexCoupon(array $d): void
    {
        $id = int_value($d['id'] ?? $d['coupon_id'] ?? 0);
        if ($id <= 0) return;
        $userId = int_value($d['user_id'] ?? 0);
        // FIX-R36-W3 (F-A14-08): whitelist فیلدهای نمایشی.
        $meta = array_intersect_key($d, array_flip(['code', 'type', 'status', 'description', 'discount_percent']));
        $this->dualScope('coupon', $id, $userId, 'coupons', str_value($d['code'] ?? ''), 'Coupon ' . ($d['code'] ?? ''), str_value($d['description'] ?? ''), $meta);
    }
}
