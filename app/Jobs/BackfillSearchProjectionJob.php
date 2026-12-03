<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\LoggerInterface;
use App\Services\Search\SearchIndexer;
use App\Services\Search\SchemaInspector;
use Core\Database;

/**
 * BackfillSearchProjectionJob — پر کردن اولیه‌ی Read-Model جستجو از جداول live.
 *
 * این Job داده‌های موجود را به‌صورت chunk به جدول `search_projections` منتقل می‌کند
 * تا پس از فعال‌سازی CQRS، نتایج جستجو از همان لحظه کامل باشند (نه فقط رکوردهای جدید
 * که از طریق Listener می‌آیند).
 *
 * اجرای امن:
 *   - chunk-based با cursor مبتنی بر id (بدون OFFSET سنگین)
 *   - هر منبع جدا، با بررسی وجود جدول/ستون
 *   - قابل اجرای مجدد (UPSERT) — idempotent
 *
 * پارامترهای data:
 *   source     : نام منبع ('transactions','withdrawals',... یا 'all')
 *   batch_size : اندازه‌ی هر chunk (پیش‌فرض 500)
 *   max_id     : سقف id برای ادامه (داخلی)
 */
class BackfillSearchProjectionJob
{
    private const DEFAULT_BATCH = 500;

    private Database $db;
    private SearchIndexer $indexer;
    private SchemaInspector $schema;
    private LoggerInterface $logger;
    public function __construct(
        Database $db,
        SearchIndexer $indexer,
        SchemaInspector $schema,
        LoggerInterface $logger
    ) {        $this->db = $db;
        $this->indexer = $indexer;
        $this->schema = $schema;
        $this->logger = $logger;

    }

    /** @param array<string, mixed> $data */
    /** @param array<string, mixed> $data */
public function handle(array $data = []): void
    {
        $source = str_value($data['source'] ?? 'all');
        $batch = max(50, min(2000, int_value($data['batch_size'] ?? self::DEFAULT_BATCH)));

        $sources = $source === 'all' ? array_keys($this->map()) : [$source];
        $totals = [];
        $failed = [];

        foreach ($sources as $src) {
            try {
                $totals[$src] = $this->backfillSource($src, $batch);
            } catch (\Throwable $e) {
                $failed[] = $src;
                $this->logger->error('search.backfill.source_failed', [
                    'source' => $src,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 🛡️ M-04 (بخش ۳۲): صداقت خروجی — قبلاً حتی با شکست «همهٔ» sourceها پیام
        // «completed» چاپ می‌شد و CLI با کد 0 خارج می‌شد. اکنون شکست کامل →
        // exception → BackfillSearchProjectionCommand با exit(1) و پیام خطا.
        if ($failed !== [] && count($failed) === count($sources)) {
            throw new \RuntimeException(
                'search.backfill.all_sources_failed: ' . implode(', ', $failed)
            );
        }

        $this->logger->info('search.backfill.completed', ['totals' => $totals, 'failed_sources' => $failed]);
    }

    private function backfillSource(string $source, int $batch): int
    {
        $map = $this->map();
        if (!isset($map[$source])) {
            // 🛡️ M-04 (بخش ۳۲): source ناشناخته = شکست سخت (نه warning بی‌صدا) —
            // در حالت تک-source باعث all_sources_failed و exit غیرصفر CLI می‌شود.
            throw new \InvalidArgumentException("Unknown backfill source: {$source}");
        }

        $def = $map[$source];
        $table = $def['table'];
        if (!$this->schema->tableExists($table)) {
            return 0;
        }

        $existingCols = $this->schema->getColumns($table);
        $lastId = 0;
        $processed = 0;

        while (true) {
            $rows = $this->db->fetchAll(
                "SELECT * FROM `{$table}` WHERE id > ? ORDER BY id ASC LIMIT {$batch}",
                [$lastId]
            );
            if (empty($rows)) {
                break;
            }

            $projectionRows = [];
            foreach ($rows as $row) {
                $lastId = (int)$row->id;
                $built = ($def['build'])($row, $existingCols);
                if (!is_array($built)) {
                    continue;
                }
                // 🛡️ M-04: build می‌تواند یک ردیف (assoc) یا لیستی از ردیف‌ها برگرداند
                // (پیام مستقیم = دو ردیف per-recipient مثل Listener).
                $projectionRows = array_merge(
                    $projectionRows,
                    array_is_list($built) ? $built : [$built]
                );
            }

            $this->indexer->indexBatch(array_values(array_filter($projectionRows)));
            $processed += count($rows);

            if (count($rows) < $batch) {
                break;
            }
        }

        $this->logger->info('search.backfill.source_done', ['source' => $source, 'processed' => $processed]);
        return $processed;
    }

    /**
     * تعریف منابع backfill. هر build یک ردیف live را به ردیف projection تبدیل می‌کند.
     *
     * @return array<string,array{table:string, build:callable}>
     */
    private function map(): array
    {
        $col = static fn($row, $name, $default = null) => property_exists($row, $name) ? $row->$name : $default;

        return [
            'transactions' => [
                'table' => 'transactions',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'transaction',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'transactions',
                    'ref'         => (string)($r->transaction_id ?? ''),
                    'title'       => trim((string)($r->type ?? 'transaction') . ' ' . (string)($r->amount ?? '')),
                    'content'     => trim((string)($r->description ?? '') . ' ' . (string)($r->transaction_id ?? '') . ' ' . (string)($r->ref_id ?? '')),
                    'metadata'    => [
                        'transaction_id' => $r->transaction_id ?? null,
                        'amount' => $r->amount ?? null,
                        'currency' => $r->currency ?? null,
                        'status' => $r->status ?? null,
                        'type' => $r->type ?? null,
                        'created_at' => $r->created_at ?? null,
                    ],
                ],
            ],
            'withdrawals' => [
                'table' => 'withdrawals',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'withdrawal',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'withdrawals',
                    'ref'         => (string)($r->tracking_code ?? $r->transaction_id ?? ''),
                    'title'       => 'withdrawal ' . (string)($r->amount ?? ''),
                    'content'     => trim((string)($r->tracking_code ?? '') . ' ' . (string)($r->transaction_id ?? '') . ' ' . (string)($r->status ?? '')),
                    'metadata'    => ['tracking_code' => $r->tracking_code ?? null, 'amount' => $r->amount ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                ],
            ],
            'manual_deposits' => [
                'table' => 'manual_deposits',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'manual_deposit',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'manual_deposits',
                    'ref'         => (string)($r->tracking_code ?? $r->transaction_id ?? ''),
                    'title'       => 'manual deposit ' . (string)($r->amount ?? ''),
                    'content'     => trim((string)($r->tracking_code ?? '') . ' ' . (string)($r->transaction_id ?? '') . ' ' . (string)($r->status ?? '')),
                    'metadata'    => ['tracking_code' => $r->tracking_code ?? null, 'amount' => $r->amount ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                ],
            ],
            'tickets' => [
                'table' => 'tickets',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'ticket',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'tickets',
                    'ref'         => (string)($r->ticket_id ?? ''),
                    'title'       => (string)($r->subject ?? ''),
                    'content'     => trim((string)($r->subject ?? '') . ' ' . (string)($r->status ?? '')),
                    'metadata'    => ['subject' => $r->subject ?? null, 'status' => $r->status ?? null, 'priority' => $r->priority ?? null, 'created_at' => $r->created_at ?? null],
                ],
            ],
            'content' => [
                'table' => 'content_submissions',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'content',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'content',
                    'ref'         => null,
                    'title'       => (string)($r->title ?? ''),
                    'content'     => trim((string)($r->title ?? '') . ' ' . (string)($r->description ?? '') . ' ' . (string)($r->video_url ?? '')),
                    'metadata'    => ['title' => $r->title ?? null, 'status' => $r->status ?? null, 'platform' => $r->platform ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => (int)($r->is_deleted ?? 0) === 0,
                ],
            ],
            'vitrines' => [
                'table' => 'vitrine_listings',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'vitrine',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->seller_id ?? 0) ?: null,
                    // FIX-S32: scope=user هم‌تراز با خوانندهٔ UserSearchGateway (پوشش seller)
                    'scope'       => 'user',
                    'module'      => 'vitrines',
                    'ref'         => (string)($r->username ?? ''),
                    'title'       => (string)($r->title ?? ''),
                    'content'     => trim((string)($r->title ?? '') . ' ' . (string)($r->description ?? '') . ' ' . (string)($r->username ?? '')),
                    'metadata'    => ['title' => $r->title ?? null, 'price_usdt' => $r->price_usdt ?? null, 'status' => $r->status ?? null, 'username' => $r->username ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'influencers' => [
                'table' => 'influencer_profiles',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'influencer',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'module',
                    'module'      => 'influencers',
                    'ref'         => (string)($r->username ?? ''),
                    'title'       => (string)($r->username ?? ''),
                    'content'     => trim((string)($r->username ?? '') . ' ' . (string)($r->bio ?? '') . ' ' . (string)($r->platform ?? '') . ' ' . (string)($r->page_url ?? '')),
                    'metadata'    => ['username' => $r->username ?? null, 'platform' => $r->platform ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'ads' => [
                'table' => 'ads',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'ad',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'ads',
                    'ref'         => (string)($r->keyword ?? ''),
                    'title'       => (string)($r->title ?? ''),
                    'content'     => trim((string)($r->title ?? '') . ' ' . (string)($r->description ?? '') . ' ' . (string)($r->keyword ?? '')),
                    'metadata'    => ['title' => $r->title ?? null, 'type' => $r->type ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                    // FIX (Task 4-a-1 / F-9a): آگهیِ soft-delete‌شده دیگر به‌صورت فعال
                    // پروجکت نمی‌شود — قبلاً is_active غایب بود و deleted ads فعال
                    // می‌ماند؛ گیت coverage برای مالکِ آگهی حذف‌شده mismatch می‌داد و
                    // دائم live می‌رفت (آینهٔ سایر sourceها).
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'prediction' => [
                'table' => 'prediction_games',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'prediction',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => null,
                    'scope'       => 'module',
                    'module'      => 'prediction',
                    'ref'         => (string)($r->sport_type ?? ''),
                    'title'       => (string)($r->title ?? ''),
                    'content'     => trim((string)($r->title ?? '') . ' ' . (string)($r->team_home ?? '') . ' ' . (string)($r->team_away ?? '')),
                    'metadata'    => ['title' => $r->title ?? null, 'status' => $r->status ?? null, 'sport_type' => $r->sport_type ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'lottery' => [
                'table' => 'lottery_rounds',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'lottery',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => null,
                    'scope'       => 'module',
                    'module'      => 'lottery',
                    'ref'         => (string)($r->type ?? ''),
                    'title'       => 'Lottery ' . (string)($r->id ?? ''),
                    'content'     => trim('Lottery ' . (string)($r->type ?? '') . ' ' . (string)($r->status ?? '')),
                    'metadata'    => ['type' => $r->type ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                ],
            ],
            'investments' => [
                'table' => 'investments',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'investment',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    // 🛡️ M-04 (بخش ۳۲): سرمایه‌گذاری دادهٔ مالک‌دار است — مثلِ
                    // Listener و مسیر خواننده (UserSearchGateway، scope=user)
                    // scope='user' نوشته می‌شود (قبلاً 'module' بود و هیچ خواننده‌ای
                    // نداشت؛ با UNIQUE(entity_type, entity_id) ردیف listener را
                    // بازنویسی می‌کرد).
                    'scope'       => 'user',
                    'module'      => 'investment',
                    'ref'         => (string)($r->id ?? ''),
                    'title'       => 'Investment ' . (string)($r->id ?? ''),
                    'content'     => trim('Investment ' . (string)($r->status ?? '')),
                    'metadata'    => ['status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'direct_messages' => [
                'table' => 'direct_messages',
                // 🛡️ M-04 (بخش ۳۲): پیام مستقیم دو مصرف‌کننده دارد — backfill قبلی یک
                // ردیف scope='module' برای فرستنده می‌ساخت در حالی که خواننده
                // (UserSearchGateway::direct_messages) scope='user' می‌خواند. اکنون
                // مثل SearchProjectionListener::indexDirectMessage دو ردیف
                // per-recipient با entity_id مصنوعی (id*10+1|2) نوشته می‌شود —
                // idempotent با listener (همان UNIQUE key) و hydrate از
                // metadata.message_id شناسهٔ واقعی را برمی‌گرداند.
                'build' => static fn($r, $cols) => array_values(array_filter([
                    (int)($r->sender_id ?? 0) > 0
                        ? [
                            'entity_type' => 'direct_message',
                            'entity_id'   => (int)($r->id * 10 + 1),
                            'owner_id'    => (int)($r->sender_id ?? 0),
                            'scope'       => 'user',
                            'module'      => 'direct_messages',
                            'ref'         => null,
                            'title'       => 'message',
                            'content'     => trim((string)($r->message ?? '')),
                            'metadata'    => [
                                'message_id'   => (int)($r->id ?? 0),
                                'sender_id'    => $r->sender_id ?? null,
                                'recipient_id' => $r->recipient_id ?? null,
                                'created_at'   => $r->created_at ?? null,
                            ],
                            'is_active'   => empty($r->deleted_at),
                        ] : null,
                    (int)($r->recipient_id ?? 0) > 0
                        ? [
                            'entity_type' => 'direct_message',
                            'entity_id'   => (int)($r->id * 10 + 2),
                            'owner_id'    => (int)($r->recipient_id ?? 0),
                            'scope'       => 'user',
                            'module'      => 'direct_messages',
                            'ref'         => null,
                            'title'       => 'message',
                            'content'     => trim((string)($r->message ?? '')),
                            'metadata'    => [
                                'message_id'   => (int)($r->id ?? 0),
                                'sender_id'    => $r->sender_id ?? null,
                                'recipient_id' => $r->recipient_id ?? null,
                                'created_at'   => $r->created_at ?? null,
                            ],
                            'is_active'   => empty($r->deleted_at),
                        ] : null,
                ])),
            ],
            'coupons' => [
                'table' => 'coupons',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'coupon',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => null,
                    // FIX (Task 4-a-1 / F-9b): scope به 'user' هم‌تراز شد با
                    // SearchProjectionListener::indexCoupon (dualScope → scope='user').
                    // قبلاً backfill 'module' می‌نوشت؛ با UNIQUE(entity_type, entity_id)
                    // نوشته‌های backfill و listener روی یک رکورد با هم می‌جنگیدند
                    // (نوسان scope بعد از هر backfill/رویداد).
                    'scope'       => 'user',
                    'module'      => 'coupons',
                    'ref'         => (string)($r->code ?? ''),
                    'title'       => (string)($r->code ?? ''),
                    'content'     => trim((string)($r->code ?? '') . ' ' . (string)($r->type ?? '') . ' ' . (string)($r->applicable_to ?? '')),
                    'metadata'    => ['code' => $r->code ?? null, 'type' => $r->type ?? null, 'active' => $r->active ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'bank_cards' => [
                'table' => 'bank_cards',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'bank_card',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'bank_cards',
                    // 🛡️ FIX-R18-M17: PII ماسک می‌شود — فقط ۴ رقم/کاراکتر آخر؛ شماره کارت و
                    // شبا به‌صورت متن‌لخت هرگز به projection (ref/content/metadata) نمی‌رود.
                    'ref'         => self::maskTail($r->sheba ?? ''),
                    'title'       => (string)($r->bank_name ?? ''),
                    'content'     => trim(self::maskTail($r->card_number ?? '') . ' ' . self::maskTail($r->sheba ?? '') . ' ' . (string)($r->bank_name ?? '')),
                    'metadata'    => ['card_number' => self::maskTail($r->card_number ?? ''), 'sheba' => self::maskTail($r->sheba ?? ''), 'bank_name' => $r->bank_name ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                    'is_active'   => empty($r->deleted_at),
                ],
            ],
            'kyc_verifications' => [
                'table' => 'kyc_verifications',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'kyc',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->user_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'kyc',
                    // 🛡️ M-04 (بخش ۳۲): ستون واقعی جدول national_code است (رمز
                    // با AES) — national_id موجود نیست و خواندنش همیشه null بود.
                    // ماسک روی مقدار رمزشده معنای نمایشی ندارد ولی قرارداد PII حفظ
                    // می‌شود؛ متن قابل‌جستجو همان rejection_reason است.
                    'ref'         => self::maskHead($r->national_code ?? ''),
                    'title'       => 'KYC ' . self::maskHead($r->national_code ?? ''),
                    'content'     => trim(self::maskHead($r->national_code ?? '') . ' ' . (string)($r->rejection_reason ?? '')),
                    'metadata'    => ['status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                ],
            ],
            'escrows' => [
                'table' => 'escrows',
                'build' => static fn($r, $cols) => [
                    'entity_type' => 'escrow',
                    'entity_id'   => (int)$r->id,
                    'owner_id'    => (int)($r->buyer_id ?? 0) ?: null,
                    'scope'       => 'user',
                    'module'      => 'escrow',
                    'ref'         => (string)($r->transaction_id ?? ''),
                    'title'       => 'Escrow ' . (string)($r->transaction_id ?? ''),
                    'content'     => trim('Escrow ' . (string)($r->transaction_id ?? '') . ' ' . (string)($r->status ?? '')),
                    'metadata'    => ['transaction_id' => $r->transaction_id ?? null, 'status' => $r->status ?? null, 'created_at' => $r->created_at ?? null],
                ],
            ],
        ];
    }

    /**
     * 🛡️ FIX-R18-M17: ماسک‌سازی PII برای search_projections.
     * maskTail: فقط ۴ کاراکتر آخر حفظ (شماره کارت / شبا)؛ بقیه ستاره.
     * بدون purge ردیف‌های موجود (طبق قرارداد فیکس — هیچ نوشتن DB اینجا انجام نمی‌شود).
     */
    private static function maskTail(mixed $value): string
    {
        $v = str_value(preg_replace('/\s+/', '', str_value($value)));
        if ($v === '') return '';
        $len = strlen($v);
        if ($len <= 4) return str_repeat('*', $len);
        return str_repeat('*', $len - 4) . substr($v, -4);
    }

    /**
     * 🛡️ FIX-R18-M17: ماسک‌سازی PII — ۳ کاراکتر اول حفظ (کد ملی)؛ بقیه ستاره.
     */
    private static function maskHead(mixed $value): string
    {
        $v = str_value(preg_replace('/\s+/', '', str_value($value)));
        if ($v === '') return '';
        $len = strlen($v);
        if ($len <= 3) return str_repeat('*', $len);
        return substr($v, 0, 3) . str_repeat('*', $len - 3);
    }
}
