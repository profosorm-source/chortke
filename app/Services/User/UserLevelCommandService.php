<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\UserLevel;
use App\Models\UserLevelHistory;
use App\Models\User;
use Core\Database;
use App\Contracts\LoggerInterface;
use App\Services\Settings\AppSettings;
use Core\TransactionWrapper;

class UserLevelCommandService
{
    private UserLevel $levelModel;
    private AppSettings $appSettings;
    private TransactionWrapper $transactionWrapper;
    private Database $db;
    private LoggerInterface $logger;
    private \App\Contracts\WalletServiceInterface $walletService;
    private ?\App\Models\UserLevelHistory $historyModel = null;
    private ?\App\Models\Score $scoreModel = null;
    // S5-M1 FIX (S33-B5 audit): the property was never assigned — every
    // adminChangeLevel() call hit the null guard and silently returned false.
    // The container now injects it via the optional constructor parameter.
    private ?\App\Services\User\UserService $userService = null;
    // 🛡️ FIX-M27R-R5: اعلانِ تغییر دستی سطح — تا امروز تغییر دستی/ریست ادمین فقط
    // تاریخچه می‌نوشت و کاربر هیچ خبری نمی‌گرفت (در حالی که ارتقای خودکار از مسیر
    // LevelUpgradedEvent → HandleLevelUpgraded اعلان دارد). Nullable-DI هم‌الگوی
    // بقیهٔ وابستگی‌های اختیاری این سرویس.
    private ?\App\Contracts\NotificationServiceInterface $notificationService = null;

    public function __construct(
        TransactionWrapper $transactionWrapper,
        Database $db,
        LoggerInterface $logger,
        UserLevel $levelModel,
        AppSettings $appSettings,
        \App\Contracts\WalletServiceInterface $walletService,
        ?\App\Models\UserLevelHistory $historyModel = null,
        ?\App\Models\Score $scoreModel = null,
        ?\App\Services\User\UserService $userService = null,
        ?\App\Contracts\NotificationServiceInterface $notificationService = null
    ) {
        $this->transactionWrapper = $transactionWrapper;
        $this->db = $db;
        $this->logger = $logger;
        $this->levelModel = $levelModel;
        $this->appSettings = $appSettings;
        $this->walletService = $walletService;
        $this->historyModel = $historyModel;
        $this->scoreModel = $scoreModel;
        $this->userService = $userService;
        $this->notificationService = $notificationService;
    }

    private function fetchObject(\PDOStatement $statement): ?\stdClass
    {
        $row = $statement->fetch(\PDO::FETCH_OBJ);
        return $row instanceof \stdClass ? $row : null;
    }

        /**
     * T27-11: مجموع xp_global چند کاربر در یک کوئری (هم‌معنا با Score::getDomainScore).
     *
     * @param int[] $userIds
     * @return array<int, float>
     */
    private function getXpGlobalBatch(array $userIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_filter($userIds, fn($i) => $i > 0)), 1000) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->db->fetchAll(
                "SELECT entity_id, COALESCE(SUM(delta), 0) AS total
                 FROM score_events
                 WHERE entity_type = 'user' AND domain = 'xp_global' AND entity_id IN ({$in})
                 GROUP BY entity_id",
                $chunk
            ) ?: [];
            foreach ($rows as $r) {
                $out[(int)$r->entity_id] = (float)$r->total;
            }
        }
        return $out;
    }

    /**
     * T27-11: گیت‌های سطح چند کاربر در دو کوئری گروهی (هم‌معنا با getUserGateStats).
     *
     * @param int[] $userIds
     * @return array<int, array{active_days:int, completed_tasks:int, total_earning:float, total_earning_usdt:float}>
     */
    private function getUserGateStatsBatch(array $userIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_filter($userIds, fn($i) => $i > 0)), 1000) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $base = $this->db->fetchAll(
                "SELECT u.id, COALESCE(u.active_days_count, 0) AS active_days,
                        COALESCE(s.total_tasks, 0) AS completed_tasks,
                        COALESCE(s.total_earned, 0) AS total_earning
                 FROM users u LEFT JOIN user_stats s ON s.user_id = u.id
                 WHERE u.id IN ({$in})",
                $chunk
            ) ?: [];
            $tx = $this->db->fetchAll(
                "SELECT user_id, COUNT(*) AS cnt,
                        COALESCE(SUM(CASE WHEN currency = 'irt'  THEN amount ELSE 0 END), 0) AS irt,
                        COALESCE(SUM(CASE WHEN currency = 'usdt' THEN amount ELSE 0 END), 0) AS usdt
                 FROM transactions
                 WHERE user_id IN ({$in}) AND status = 'completed' AND type IN ('task_reward','reward','earning')
                 GROUP BY user_id",
                $chunk
            ) ?: [];
            $txMap = [];
            foreach ($tx as $t) { $txMap[(int)$t->user_id] = $t; }
            foreach ($base as $b) {
                $uid = (int)$b->id;
                $t = $txMap[$uid] ?? null;
                $out[$uid] = [
                    'active_days'        => (int)($b->active_days ?? 0),
                    'completed_tasks'    => max((int)($b->completed_tasks ?? 0), (int)($t->cnt ?? 0)),
                    'total_earning'      => max((float)($b->total_earning ?? 0), (float)($t->irt ?? 0)),
                    'total_earning_usdt' => (float)($t->usdt ?? 0),
                ];
            }
        }
        return $out;
    }

/**
     * 🛡️ FIX-X150 (B7 — راند 37): آمار گیت‌های ارتقا برای یک کاربر.
     * منابع: active_days_count از users + total_tasks / total_earned از
     * user_stats (بدون ردیف = صفر). مصرف‌کننده: getEligibleLevel.
     *
     * @return array{active_days: int, completed_tasks: int, total_earning: float, total_earning_usdt: float}
     */
    private function getUserGateStats(int $userId): array
    {
        $row = $this->db->fetch(
            "SELECT COALESCE(u.active_days_count, 0) AS active_days,
                    COALESCE(s.total_tasks, 0) AS completed_tasks,
                    COALESCE(s.total_earned, 0) AS total_earning
             FROM users u
             LEFT JOIN user_stats s ON s.user_id = u.id
             WHERE u.id = ?
             LIMIT 1",
            [$userId]
        );

        // T27-09: هیچ کدی user_stats را به‌روز نمی‌کند؛ درآمد/تعداد تسک واقعی از تراکنش‌های
        // پاداش (همان تعریفِ KpiStatistics: task_reward|reward|earning، completed) به تفکیک ارز.
        $tx = $this->db->fetch(
            "SELECT COUNT(*) AS cnt,
                    COALESCE(SUM(CASE WHEN currency = 'irt'  THEN amount ELSE 0 END), 0) AS irt,
                    COALESCE(SUM(CASE WHEN currency = 'usdt' THEN amount ELSE 0 END), 0) AS usdt
             FROM transactions
             WHERE user_id = ? AND status = 'completed' AND type IN ('task_reward','reward','earning')",
            [$userId]
        );

        return [
            'active_days'     => (int)($row->active_days ?? 0),
            'completed_tasks' => max((int)($row->completed_tasks ?? 0), (int)($tx->cnt ?? 0)),
            'total_earning'   => max((float)($row->total_earning ?? 0), (float)($tx->irt ?? 0)),
            'total_earning_usdt' => (float)($tx->usdt ?? 0),
        ];
    }

    public function isEnabled(): bool
    {
        return (bool)$this->appSettings->get('user_levels_enabled', true);
    }

    public function recordDailyActivity(int $userId): void
    {
        if (!$this->isEnabled()) return;

        $today = date('Y-m-d');

        try {
            $this->transactionWrapper->runWithRetry(function() use ($userId, $today) {
                $stmt = $this->db->prepare("SELECT last_active_date FROM users WHERE id = ? FOR UPDATE");
                $stmt->execute([$userId]);
                $userRow = $this->fetchObject($stmt);

                if (!$userRow || $userRow->last_active_date === $today) {
                    return;
                }

                $this->db->prepare("
                    UPDATE users 
                    SET last_active_date = ?, 
                        active_days_count = active_days_count + 1,
                        monthly_active_days = monthly_active_days + 1
                    WHERE id = ?
                ")->execute([$today, $userId]);

                $this->logger->info('user_levels.daily_activity_recorded', ['user_id' => $userId]);
            });
        } catch (\Throwable $e) {
            $this->logger->error('user_levels.record_activity.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 🛡️ FIX-R49-N8: fallback شاخهٔ auto — اگر هیچ سطحی شایسته نبود (مثلاً XP
     * منفی)، کمترین سطح فعال (هم‌الگوی checkExpiredPurchases)؛ نه نگه‌داشتنِ
     * slug دستیِ قبلی (مزایا می‌ماندند).
     */
    private function getLowestActiveLevelSlug(): ?string
    {
        try {
            $stmt = $this->db->prepare("SELECT slug FROM user_levels WHERE is_active = 1 ORDER BY sort_order ASC LIMIT 1");
            $stmt->execute();
            $slug = $stmt->fetchColumn();
            return is_string($slug) && $slug !== '' ? $slug : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Admin-forced level change (manual override).
     */
    public function adminChangeLevel(int $userId, string $newLevel, string $reason = 'تغییر توسط مدیر'): bool
    {
        try {
            if ($this->userService === null) {
                return false;
            }
            $user = $this->userService->findById($userId);
            if (!$user) return false;

            // T27-06: slug «auto» = رها کردن سطح دستی و بازگشت به محاسبهٔ خودکار؛ هر مقدار دیگر باید سطحِ موجود باشد.
            $isAutoReset = $newLevel === 'auto';
            if (!$isAutoReset) {
                $exists = $this->db->prepare("SELECT COUNT(*) FROM user_levels WHERE slug = ? AND is_active = 1");
                $exists->execute([$newLevel]);
                if ((int)$exists->fetchColumn() === 0) {
                    return false;
                }
                // 🛡️ FIX-R49-N8: is_active=1 — تا امروز سطحِ غیرفعال/deactivate‌شده هم
                // از سوی ادمین قابل ست‌کردن بود (برخلاف purchaseLevel که فعال بودن را
                // چک می‌کند) و کاربر به سطحی که محصول غیرفعالش کرده بود برمی‌گشت.
            }

            // 🛡️ M-39 FIX: previously the level UPDATE and the history INSERT ran as two independent
            // auto-committed statements. If the history write failed the user's level had already
            // changed with NO audit record, and a concurrent purchase/expiry could interleave
            // between the read and the write (lost update). We now run both inside a single
            // retryable transaction and re-read the current level under FOR UPDATE — mirroring the
            // purchaseLevel() pattern in this same service — so the change and its audit trail are
            // atomic and serialized against concurrent level mutations.
            // 🛡️ FIX-M27R-R5: closure به‌جای true یک آرایهٔ ['old','new','mode'] برمی‌گرداند
            // تا پس از commit، اعلانِ تغییر سطح با دلیل ادمین به کاربر ارسال شود.
            $change = $this->transactionWrapper->runWithRetry(function() use ($userId, $newLevel, $reason, $isAutoReset) {
                $stmt = $this->db->prepare("SELECT level_slug FROM users WHERE id = ? FOR UPDATE");
                $stmt->execute([$userId]);
                $locked = $this->fetchObject($stmt);
                if (!$locked) {
                    return false;
                }
                // FIX راند ۷۷ (ستون شبح): users ستون level ندارد (level_slug واقعی است؛ پیش‌تر در SELECT بود ولی fallback هیچ‌وقت fire نمی‌شد).
                $oldLevel = $locked->level_slug ?? 'unknown';

                if ($isAutoReset) {
                    // 🛡️ FIX-R49-N8 (راند ۴۹ — یافتهٔ N8): تا امروز شاخهٔ auto فقط
                    // level_type را آزاد می‌کرد — slug دستیِ قبلی (و مزایایش) تا
                    // کرون ۰۲:۰۰ بعدی باقی می‌ماند و هیچ ردیف تاریخچه‌ای هم نوشته
                    // نمی‌شد. اکنون زیر همان قفل FOR UPDATE، سطحِ شایسته با
                    // XP/گیت‌های تازه بازمحاسبه و level_slug فوراً بازنویسی
                    // می‌شود + ردیف تاریخچهٔ admin_reset ثبت می‌گردد. اگر شایستگی
                    // محاسبه نشود، fallback = حفظ slug فعلی (رفتار قبلی).
                    $freshXpMap = $this->getXpGlobalBatch([$userId]);
                    $freshXp = (float)($freshXpMap[$userId] ?? 0.0);
                    $gates   = $this->getUserGateStats($userId);
                    $eligible = $this->levelModel->getEligibleLevel(
                        $freshXp,
                        $gates['active_days'],
                        $gates['completed_tasks'],
                        $gates['total_earning'],
                        $gates['total_earning_usdt']
                    );
                    $targetSlug = $eligible->slug ?? ($this->getLowestActiveLevelSlug() ?? $oldLevel);

                    $this->db->execute(
                        "UPDATE users SET level_slug = ?, level_type = 'auto', level_expires_at = NULL, updated_at = NOW() WHERE id = ?",
                        [$targetSlug, $userId]
                    );

                    if ($this->historyModel) {
                        $this->historyModel->createHistory([
                            'user_id'     => $userId,
                            'from_level'  => $oldLevel,
                            'to_level'    => $targetSlug,
                            'change_type' => 'admin_reset',
                            'reason'      => $reason,
                            'metadata'    => json_encode(['admin_id' => user_id(), 'total_xp' => $freshXp], JSON_UNESCAPED_UNICODE),
                        ]);
                    }

                    return ['old' => $oldLevel, 'new' => $targetSlug, 'mode' => 'auto_reset'];
                }

                // level_type='manual': موتور خودکار (ارتقا/تنزل شبانه) سطح تعیین‌شدهٔ ادمین را بازنویسی نمی‌کند
                $this->db->execute(
                    "UPDATE users SET level_slug = ?, level_type = 'manual', level_expires_at = NULL, updated_at = NOW() WHERE id = ?",
                    [$newLevel, $userId]
                );

                // Record in history (inside the same transaction as the level change)
                if ($this->historyModel) {
                    $this->historyModel->createHistory([
                        'user_id'     => $userId,
                        'from_level'  => $oldLevel,
                        'to_level'    => $newLevel,
                        'change_type' => 'admin_manual',
                        'reason'      => $reason,
                        'metadata'    => json_encode(['admin_id' => user_id()], JSON_UNESCAPED_UNICODE),
                    ]);
                }

                return ['old' => $oldLevel, 'new' => $newLevel, 'mode' => 'manual'];
            });

            if ($change === false || !is_array($change)) {
                return false;
            }

            // 🛡️ FIX-M27R-R5 — اعلانِ تغییر دستی سطح (پس از commit، best-effort):
            // کاربر باید بداند سطحش عوض شده و چرا (دلیلِ متنیِ ادمین در متن اعلان).
            // تنزل/ارتقای خودکارِ موتور شبانه از قبل اعلان ارتقا دارد (LevelUpgradedEvent)
            // و تنزل خودکار به‌عمد ساکت است — اینجا فقط کنشِ دستی ادمین پوشش داده می‌شود.
            // هر خطایی فقط لاگ می‌شود؛ نتیجهٔ عملیات ادمین (true) تغییری نمی‌کند.
            try {
                $this->notificationService?->send(
                    $userId,
                    'level_changed',
                    'تغییر سطح حساب شما',
                    sprintf(
                        'سطح حساب شما توسط پشتیبانی از «%s» به «%s» تغییر کرد.%s',
                        str_value($change['old']),
                        str_value($change['new']),
                        $reason !== '' ? ' دلیل: ' . $reason : ''
                    ),
                    [
                        'old_level' => str_value($change['old']),
                        'new_level' => str_value($change['new']),
                        'mode'      => str_value($change['mode']),
                        'reason'    => $reason,
                    ],
                    null,
                    null,
                    \App\Models\Notification::PRIORITY_NORMAL
                );
            } catch (\Throwable $notifyError) {
                $this->logger->warning('level.admin_change_notify_failed', [
                    'user_id' => $userId,
                    'error'   => $notifyError->getMessage(),
                ]);
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('level.admin_change_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function purchaseLevel(int $userId, string $levelSlug, string $currency = 'irt'): array
    {
        if (!$this->isEnabled()) {
            return ['success' => false, 'message' => 'سیستم سطوح کاربری غیرفعال است'];
        }

        $level = $this->levelModel->findBySlug($levelSlug);
        if (!$level || !$level->is_active) {
            return ['success' => false, 'message' => 'سطح انتخاب شده معتبر نیست'];
        }

        // 🛡️ S27C-F7 (FIX-R18B — restore): خرید سطح با مدت تهی/صفر/منفی باید
        // «پیش از پرداخت» رد شود — purchase_duration_days<=0 یعنی expiresAt
        // در گذشته می‌افتد و پول برای سطحی کسر می‌شود که بلافاصله منقضی است.
        $durationDays = (int)($level->purchase_duration_days ?? 0);
        if ($durationDays <= 0) {
            return ['success' => false, 'message' => 'مدت اعتبار نامعتبر است'];
        }

        $price = ($currency === 'usdt') ? (string)$level->purchase_price_usdt : (string)$level->purchase_price_irt;
        if (bccomp($price, '0', 2) <= 0) {
            return ['success' => false, 'message' => 'این سطح قابل خرید نیست'];
        }

        // 🛡️ FIX-X155 (راند 37 — نشت درآمد): WalletService::pay وقتی کلید صریح
        // نگیرد، کلید idempotency را از (user|pay|amount|currency|ip) می‌سازد —
        // یعنی دو خریدِ جدا از همان سطح با همان مبلغ/IP کلید یکسان می‌گرفتند و
        // IdempotencyService پاسخ موفق قبلی را «بازپخش» می‌کرد: سطح دوم رایگان!
        // (شواهد زنده: ledger دیروز ۵۰۰هزار بدهکار، خرید امروز بدون هیچ بدهی.)
        // کلید یکتا برای هر تلاش — و بیرون از retry-loop ساخته می‌شود تا retryهای
        // درون‌تراکنشی همان کلید را بازاستفاده کنند (دوبار‌کسر در retry ممنوع).
        $purchaseIdemKey = 'level_purchase_' . $userId . '_' . $level->slug . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));

        try {
            $purchasedFrom = null;
            $purchasedTo = null;
            $result = $this->transactionWrapper->runWithRetry(function() use ($userId, $level, $price, $currency, $purchaseIdemKey, &$purchasedFrom, &$purchasedTo) {
                // 1. Get current user info
                $stmt = $this->db->prepare("SELECT level_slug, level_type, level_expires_at FROM users WHERE id = ? FOR UPDATE");
                $stmt->execute([$userId]);
                $user = $this->fetchObject($stmt);
                
                if (!$user) {
                    return ['success' => false, 'message' => 'کاربر یافت نشد'];
                }

                // 🛡️ FIX-R50-N16 (راند ۵۰ — یافتهٔ N16): فقط «نگهداریِ فعالِ» همان سطح
                // بلاک می‌کند — سطح خریداری‌شدهٔ منقضی (تا کرون ۰۲:۰۰ بعدی که
                // checkExpiredPurchases آن را بازنشانی کند) قابل خریدِ مجدد است. تا
                // امروز فقط برابری slug چک می‌شد و کاربرِ سطحِ منقضی پیام گمراه‌کنندهٔ
                // «در این سطح هستید» می‌گرفت. auto/manual هرگز منقضی نمی‌شوند.
                $isExpiredPurchase = (
                    (string)($user->level_type ?? 'auto') === 'purchased'
                    && $user->level_expires_at !== null
                    && ($expTs = strtotime((string)$user->level_expires_at)) !== false
                    && $expTs <= time()
                );

                if ($user->level_slug === $level->slug && !$isExpiredPurchase) {
                    return ['success' => false, 'message' => 'شما در حال حاضر در این سطح هستید'];
                }

                // FIX-R36-W3 (F-A13-06): گارد «خریدِ سطح پایین‌تر ممنوع» — مقایسهٔ
                // sort_order (منبع واحدِ رتبهٔ سطح، همان‌که موتور ارگانیک و
                // checkExpiredPurchases استفاده می‌کنند). قبلاً فقط برابریِ slug بلاک
                // بود؛ کاربرِ سطح‌بالا می‌توانست با پولِ کامل سطحِ پایین‌تر بخرد (پرداخت
                // برای از دست دادن مزایا — بدون هیچ قاعدهٔ بیزینسی) و موتور ارگانیک هم تا
                // انقضا نمی‌توانست برگرداند (level_type='purchased'). سطحِ فعلیِ ناشناخته
                // (سطح یتیم/حذف‌شده) گارد را skip می‌کند تا خریدِ مجاز مسدود نشود.
                // 🛡️ FIX-R50-N16: خریدِ مجددِ «همان سطحِ منقضی» هم‌تراز است ولی مجاز —
                // گارد فقط برای سطح‌های دیگری که واقعاً در نگهداری‌اند اعمال می‌شود.
                if (!$isExpiredPurchase && is_string($user->level_slug) && $user->level_slug !== '') {
                    $curSortStmt = $this->db->prepare("SELECT sort_order FROM user_levels WHERE slug = ? LIMIT 1");
                    $curSortStmt->execute([(string)$user->level_slug]);
                    $currentLevelRow = $this->fetchObject($curSortStmt);
                    if ($currentLevelRow && (int)$level->sort_order <= (int)$currentLevelRow->sort_order) {
                        return ['success' => false, 'message' => 'خرید سطح پایین‌تر یا هم‌ترازِ سطح فعلی مجاز نیست'];
                    }
                }

                $purchasedFrom = (string)$user->level_slug;
                $purchasedTo = (string)$level->slug;

                // 2. Anti-fraud check before financial operation
                assert_fraud_allowed($userId, 'user.level_purchase', ['amount' => $price, 'currency' => $currency, 'level' => $level->slug]);

                // 3. Perform Payment
                // 🛡️ FIX-X155: کلید idempotency یکتای هر تلاش به pay پاس داده می‌شود
                $payResult = $this->walletService->pay($userId, $price, $currency, [
                    'reason' => 'purchase_level',
                    'level' => $level->slug,
                    'idempotency_key' => $purchaseIdemKey
                ]);

                if (!$payResult['success']) {
                    return ['success' => false, 'message' => 'موجودی کافی نیست یا خطای بانکی رخ داده است'];
                }

                // 3. Update User Level
                // T27-13: روزهای باقی‌ماندهٔ سطح خریداری‌شدهٔ قبلی به دورهٔ جدید اضافه می‌شود (نسوزد)
                $carriedSeconds = 0;
                if ((string)($user->level_type ?? '') === 'purchased' && !empty($user->level_expires_at)) {
                    $prevExpiry = strtotime((string)$user->level_expires_at);
                    if ($prevExpiry !== false && $prevExpiry > time()) {
                        $carriedSeconds = $prevExpiry - time();
                    }
                }
                $expiresAt = date('Y-m-d H:i:s', (strtotime("+{$level->purchase_duration_days} days") ?: time()) + $carriedSeconds);
                $this->db->prepare("
                    UPDATE users 
                    SET level_slug = ?, 
                        level_type = 'purchased', 
                        level_expires_at = ? 
                    WHERE id = ?
                ")->execute([$level->slug, $expiresAt, $userId]);

                // 4. Record History
                $historyModel = $this->historyModel;
                $historyModel?->createHistory([
                    'user_id' => $userId,
                    'from_level' => $user->level_slug,
                    'to_level' => $level->slug,
                    'change_type' => 'purchase',
                    'reason' => "خرید سطح {$level->name}",
                    'metadata' => ['price' => $price, 'currency' => $currency, 'expires_at' => $expiresAt, 'carried_over_days' => round($carriedSeconds / 86400, 2)]
                ]);

                $this->logger->info('user_levels.purchased', ['user_id' => $userId, 'level' => $level->slug, 'price' => $price]);

                return ['success' => true, 'message' => "سطح شما با موفقیت به {$level->name} ارتقا یافت"];
            });

            // 🛡️ FIX-X149 (راند 37): خرید سطح هم رویداد LevelUpgradedEvent بفرستد تا
            // اعلان + نشان (X143) هم‌راستا با ارتقای ارگانیک صادر شود — پیش از این
            // خریداران هیچ اعلان/نشان نمی‌گرفتند (dispatch پس از commit — الگوی L-29).
            if (($result['success'] ?? false) && $purchasedFrom !== null) {
                try {
                    $dispatcher = \Core\Container::getInstance()->make(\Core\EventDispatcher::class);
                    $dispatcher->dispatch(
                        \App\Events\LevelUpgradedEvent::class,
                        new \App\Events\LevelUpgradedEvent($userId, (string)$purchasedFrom, str_value($purchasedTo), 'purchase') // 🛡️ FIX-PS-C2: گارد $purchasedFrom !== null بالاتر تضمین می‌کند
                    );
                } catch (\Throwable $purchaseEventError) {
                    $this->logger->error('user_levels.level_upgraded_event.dispatch_failed', ['user_id' => $userId, 'error' => $purchaseEventError->getMessage()]);
                }
            }

            return $result;
        } catch (\Core\Exceptions\InsufficientBalanceException $e) {
            // 🛡️ FIX-X162 (راند 40): کمبود موجودی یک شرط کسب‌وکاریِ انتظارشده است نه
            // خطای سیستمی — WalletMutationService برای کسر ناموفق استثنا پرت می‌کند و
            // آن استثنا به catch-all می‌افتاد؛ کاربر با کیف خالی پیام گمراه‌کنندهٔ
            // «خطای سیستمی در فرآیند خرید» می‌دید. الگوی رسمی نگاشت پیام کسب‌وکاری
            // (InfluencerCommandService) — این استثنا نخست گرفته می‌شود و پیام صادقانه
            // برمی‌گردد؛ خطاهای واقعی سیستم همچنان در catch-all با لاگ error می‌روند.
            $this->logger->info('user_levels.purchase.insufficient_balance', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'موجودی کیف پول برای این خرید کافی نیست'];
        } catch (\Throwable $e) {
            $this->logger->error('user_levels.purchase.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['success' => false, 'message' => 'خطای سیستمی در فرآیند خرید'];
        }
    }

    public function checkUpgrade(int $userId): void
    {
        if (!$this->isEnabled()) return;

        try {
            $upgraded = null;
            $this->transactionWrapper->runWithRetry(function() use ($userId, &$upgraded) {
                // 1. Get user current level and total global XP
                // 🛡️ FIX-X151 (راند 37): level_type هم خوانده می‌شود — سطح‌های
                // خریداری‌شده (purchased) صاحبِ چرخهٔ خودشان هستند (خرید/انقضا) و
                // موتور ارگانیک حق بازنویسی‌شان را ندارد. پیش از این، اولین XP پس
                // از خرید، سطح خریداری‌شده را با سطح ارگانیک له می‌کرد — شواهد
                // واقعی: user_level_history ردیف ۲۱:۱۹:۴۳ («earned vip→silver»
                // بلافاصله پس از خرید VIP) — خرید عملاً بی‌ارزش می‌شد.
                $stmt = $this->db->prepare("SELECT level_slug, level_type FROM users WHERE id = ? FOR UPDATE");
                $stmt->execute([$userId]);
                $user = $this->fetchObject($stmt);
                if (!$user) return;
                if ((string)($user->level_type ?? 'auto') !== 'auto') {
                    return; // سطح خریداری‌شده: تا انقضا دست‌نخورده می‌ماند
                }

                $scoreModel = $this->scoreModel;
                $totalXp = $scoreModel?->getDomainScore($userId, 'xp_global') ?? 0;

                // 2. Find the highest eligible level
                // 🛡️ FIX-X150 (B7): گیت‌های روز فعال/تسک/درآمد همزمان اعمال می‌شوند.
                $gates = $this->getUserGateStats($userId);
                $eligibleLevel = $this->levelModel->getEligibleLevel(
                    (float)$totalXp,
                    $gates['active_days'],
                    $gates['completed_tasks'],
                    $gates['total_earning'],
                    $gates['total_earning_usdt']
                );
                if (!$eligibleLevel) return;

                // 3. Upgrade if eligible level is different from current level
                if ($user->level_slug !== $eligibleLevel->slug) {
                    $this->db->prepare("UPDATE users SET level_slug = ? WHERE id = ?")
                             ->execute([$eligibleLevel->slug, $userId]);

                    $historyModel = $this->historyModel;
                    $historyModel?->createHistory([
                        'user_id' => $userId,
                        'from_level' => $user->level_slug,
                        'to_level' => $eligibleLevel->slug,
                        'change_type' => 'earned',
                        'reason' => "ارتقا بر اساس امتیاز (XP: {$totalXp})",
                        'metadata' => ['total_xp' => $totalXp]
                    ]);

                    $this->logger->info('user_levels.upgraded', [
                        'user_id' => $userId,
                        'from' => $user->level_slug,
                        'to' => $eligibleLevel->slug,
                        'xp' => $totalXp
                    ]);

                    // L-29 Fix: اطلاعات ارتقا را نگه می‌داریم تا پس از commit رویداد dispatch شود.
                    $upgraded = [
                        'from' => (string)$user->level_slug,
                        'to' => (string)$eligibleLevel->slug,
                    ];
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('user_levels.check_upgrade.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return;
        }

        // L-29 Fix: پس از commit موفق، LevelUpgradedEvent را dispatch می‌کنیم تا اعلان/بج/audit اجرا شود.
        if ($upgraded !== null) {
            try {
                $dispatcher = \Core\Container::getInstance()->make(\Core\EventDispatcher::class);
                $dispatcher->dispatch(
                    \App\Events\LevelUpgradedEvent::class,
                    new \App\Events\LevelUpgradedEvent($userId, $upgraded['from'], $upgraded['to'], 'automatic')
                );
            } catch (\Throwable $e) {
                $this->logger->error('user_levels.level_upgraded_event.dispatch_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * 🛡️ M-33 FIX: XP-based downgrades for auto (non-purchased) levels.
     *
     * Was a hard-coded `return []` stub — the nightly scheduler (Console\Kernel 02:00
     * 'user_levels') called it and always downgraded nobody, so users whose global XP fell below
     * their current level threshold (e.g. via inactivity decay) kept an inflated level forever.
     * Now we scan auto-level users and demote anyone whose XP-eligible level is strictly lower
     * than their current level. Purchased levels are intentionally skipped here — their lifecycle
     * is owned by checkExpiredPurchases(). Each demotion runs in its own retryable, row-locked
     * transaction with an audit history row.
     *
     * @return array<int, array{user_id:int, from:string, to:string}>
     */
    public function checkDowngrades(): array
    {
        if (!$this->isEnabled()) return [];

        $downgraded = [];
        $batchSize  = 5000;
        $lastId     = 0;
        $guard      = 0;
        try {
            // M-33 / cursor: به‌جای یک batch ثابتِ 5000، با cursor بر پایهٔ id تا خالی‌شدنِ
            // کامل ادامه می‌دهیم تا هیچ کاربری در backlog نماند. هر batch همچنان 5000تایی
            // است (سقفِ حافظه) و چون cursor همواره رو به جلو می‌رود، هیچ ردیفی دوباره پردازش نمی‌شود.
            do {
                if (++$guard > 100000) { // شیرِ اطمینان در برابر حلقهٔ بی‌پایان
                    $this->logger->warning('user_levels.check_downgrades.guard_tripped', ['last_id' => $lastId]);
                    break;
                }

                $rows = $this->db->fetchAll(
                    // T27-09: سطحِ غیرفعال/حذف‌شده نباید کاربر را برای همیشه گیر بیندازد (LEFT JOIN + sort بی‌نهایت)
                    "SELECT u.id, u.level_slug, COALESCE(l.sort_order, 2147483647) AS sort_order
                     FROM users u
                     LEFT JOIN user_levels l ON l.slug = u.level_slug AND l.is_active = 1
                     WHERE COALESCE(u.level_type, 'auto') = 'auto'
                       AND u.id > ?
                       AND COALESCE(l.sort_order, 2147483647) > COALESCE((SELECT MIN(sort_order) FROM user_levels WHERE is_active = 1), 0)
                     ORDER BY u.id ASC
                     LIMIT {$batchSize}",
                    [$lastId]
                ) ?: [];
                $fetched = count($rows);

                // T27-11: به‌جای ۴+ کوئری برای هر کاربر، XP و گیت‌ها یک‌جا برای کل batch خوانده می‌شوند
                $batchIds = [];
                foreach ($rows as $r) { $batchIds[] = (int)($r->id ?? 0); }
                $xpMap    = $this->getXpGlobalBatch($batchIds);
                $gateMap  = $this->getUserGateStatsBatch($batchIds);

            foreach ($rows as $row) {
                $userId = (int)($row->id ?? 0);
                if ($userId > $lastId) {
                    $lastId = $userId; // پیشرویِ cursor صرف‌نظر از نتیجهٔ پردازش
                }
                if ($userId <= 0) continue;
                $currentSlug = (string)($row->level_slug ?? '');
                $currentSort = (int)($row->sort_order ?? 0);

                $totalXp = $xpMap[$userId] ?? 0.0;
                // 🛡️ FIX-X150 (B7): گیت‌ها در تشخیص سطحِ شایسته (برای تنزل هم)
                $gates = $gateMap[$userId] ?? $this->getUserGateStats($userId);
                $eligible = $this->levelModel->getEligibleLevel(
                    (float)$totalXp,
                    $gates['active_days'],
                    $gates['completed_tasks'],
                    $gates['total_earning'],
                    $gates['total_earning_usdt']
                );
                if (!$eligible) continue;

                // Only act when the eligible level is genuinely lower than the current one.
                if ((int)$eligible->sort_order >= $currentSort || $eligible->slug === $currentSlug) {
                    continue;
                }

                try {
                    // FIX-S2QA-V4: نتیجهٔ re-check زیر قفل برگردانده می‌شود تا dispatch
                    // فقط پس از تنزلِ واقعی انجام شود (قبلاً رویداد/اعلان/audit کاذب در
                    // هم‌پوشانی کرون یا تغییر هم‌زمان سطح صادر می‌شد).
                    $actualFrom = null;
                    $actualTo = null;
                    $actualXp = 0.0;
                    $didDowngrade = $this->transactionWrapper->runWithRetry(function() use ($userId, &$actualFrom, &$actualTo, &$actualXp): bool {
                        $stmt = $this->db->prepare("SELECT level_slug, level_type FROM users WHERE id = ? FOR UPDATE");
                        $stmt->execute([$userId]);
                        $locked = $this->fetchObject($stmt);
                        if (!$locked) return false;
                        // Re-check under lock: skip if it became purchased or already at/below target.
                        if ((string)($locked->level_type ?? 'auto') !== 'auto') return false;
                        $lockedSlug = (string)($locked->level_slug ?? '');
                        if ($lockedSlug === '') return false;

                        // 🛡️ FIX-R49-N10 (راند ۴۹ — یافتهٔ N10): تا امروز re-check زیر
                        // قفل فقط slug/type را می‌سنجید؛ بین snapshot دسته‌ای و قفل،
                        // ارتقای هم‌زمان (ScoreUpdateListener→checkUpgrade) یا رشد XP
                        // می‌توانست کاربرِ تازه-ارتقایافته را با XP کهنه تنزل دهد
                        // (پنجرهٔ رقابتِ بزرگ‌تر از قبلِ T27-11). اکنون XP/گیت‌ها زیر
                        // قفل دوباره خوانده و شایستگی دوباره محاسبه می‌شود؛ تنزل
                        // فقط وقتی معتبر است که سطحِ شایستهٔ «تازه» هنوز واقعاً
                        // پایین‌تر از سطحِ فعلیِ زیر قفل باشد.
                        $lockedSortStmt = $this->db->prepare("SELECT COALESCE(sort_order, 2147483647) FROM user_levels WHERE slug = ? AND is_active = 1");
                        $lockedSortStmt->execute([$lockedSlug]);
                        $lockedSort = (int)$lockedSortStmt->fetchColumn();

                        $freshXpMap = $this->getXpGlobalBatch([$userId]);
                        $freshXp = (float)($freshXpMap[$userId] ?? 0.0);
                        $gates = $this->getUserGateStats($userId);
                        $freshEligible = $this->levelModel->getEligibleLevel(
                            $freshXp,
                            $gates['active_days'],
                            $gates['completed_tasks'],
                            $gates['total_earning'],
                            $gates['total_earning_usdt']
                        );
                        if (!$freshEligible) return false;
                        if ((string)$freshEligible->slug === $lockedSlug) return false;
                        if ((int)$freshEligible->sort_order >= $lockedSort) return false;

                        $this->db->prepare("UPDATE users SET level_slug = ?, updated_at = NOW() WHERE id = ?")
                                 ->execute([$freshEligible->slug, $userId]);

                        $this->historyModel?->createHistory([
                            'user_id'     => $userId,
                            'from_level'  => $lockedSlug,
                            'to_level'    => (string)$freshEligible->slug,
                            'change_type' => 'downgraded',
                            'reason'      => "تنزل خودکار بر اساس امتیاز (XP: {$freshXp})",
                            'metadata'    => ['total_xp' => $freshXp],
                        ]);
                        $actualFrom = $lockedSlug;
                        $actualTo = (string)$freshEligible->slug;
                        $actualXp = $freshXp;
                        return true;
                    });

                    if ($didDowngrade === true) {
                        $fromSlug = $actualFrom ?? $currentSlug;
                        $toSlug = $actualTo ?? (string)$eligible->slug;
                        $downgraded[] = ['user_id' => $userId, 'from' => $fromSlug, 'to' => $toSlug];
                        $this->dispatchLevelDowngraded($userId, $fromSlug, $toSlug, 'downgraded');
                        $this->logger->info('user_levels.downgraded', [
                            'user_id' => $userId, 'from' => $fromSlug, 'to' => $toSlug, 'xp' => $actualXp,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('user_levels.downgrade.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
                }
            }
            } while ($fetched === $batchSize);
        } catch (\Throwable $e) {
            $this->logger->error('user_levels.check_downgrades.failed', ['error' => $e->getMessage()]);
        }

        return $downgraded;
    }

    /**
     * 🛡️ M-33 FIX: expire purchased (VIP/subscription) levels whose paid window has ended.
     *
     * Was a hard-coded `return 0` stub, so a purchased level with a past level_expires_at was
     * never reverted — users kept paid VIP perks indefinitely for free. Now we target exactly the
     * expired rows (indexed by idx_users_level_expires_at), and for each one revert level_type to
     * 'auto', clear the expiry, and set the level back to whatever the user's global XP actually
     * earns them (falling back to the lowest active level). Runs per-user in a row-locked,
     * retryable transaction with an audit row.
     *
     * @return int number of expired purchases processed
     */
    public function checkExpiredPurchases(): int
    {
        if (!$this->isEnabled()) return 0;

        $processed = 0;
        $batchSize = 5000;
        $lastId    = 0;
        $guard     = 0;
        try {
            // M-33 / cursor: تا خالی‌شدنِ کاملِ ردیف‌های منقضی ادامه می‌دهیم تا backlog نماند.
            do {
                if (++$guard > 100000) { // شیرِ اطمینان
                    $this->logger->warning('user_levels.check_expired_purchases.guard_tripped', ['last_id' => $lastId]);
                    break;
                }

                $rows = $this->db->fetchAll(
                    "SELECT id, level_slug FROM users
                     WHERE level_type = 'purchased'
                       AND level_expires_at IS NOT NULL
                       AND level_expires_at < NOW()
                       AND id > ?
                     ORDER BY id ASC
                     LIMIT {$batchSize}",
                    [$lastId]
                ) ?: [];
                $fetched = count($rows);

            // XP و گیت‌ها عمداً زیر قفل ردیف و برای هر کاربر خوانده می‌شوند (این مسیر کم‌حجم است)
            foreach ($rows as $row) {
                $userId = (int)($row->id ?? 0);
                if ($userId > $lastId) {
                    $lastId = $userId;
                }
                if ($userId <= 0) continue;

                try {
                    $didProcess = $this->transactionWrapper->runWithRetry(function() use ($userId) {
                        $stmt = $this->db->prepare(
                            "SELECT level_slug, level_type, level_expires_at FROM users WHERE id = ? FOR UPDATE"
                        );
                        $stmt->execute([$userId]);
                        $locked = $this->fetchObject($stmt);
                        if (!$locked) return false;
                        // Re-validate under lock: still purchased AND still expired.
                        if ((string)($locked->level_type ?? '') !== 'purchased') return false;
                        $expiresAt = $locked->level_expires_at ?? null;
                        if ($expiresAt === null || strtotime((string)$expiresAt) === false || strtotime((string)$expiresAt) >= time()) {
                            return false;
                        }

                        $totalXp = $this->scoreModel?->getDomainScore($userId, 'xp_global') ?? 0.0;
                        // 🛡️ FIX-X150 (B7): بازگشت پس از انقضا هم با گیت‌های واقعی کاربر
                        $gates = $this->getUserGateStats($userId);
                        $eligible = $this->levelModel->getEligibleLevel(
                            (float)$totalXp,
                            $gates['active_days'],
                            $gates['completed_tasks'],
                            $gates['total_earning'],
                            $gates['total_earning_usdt']
                        );
                        $targetSlug = $eligible->slug ?? ($this->levelModel->getEligibleLevel(0.0, 0, 0, 0.0)->slug ?? 'silver');

                        $this->db->prepare(
                            "UPDATE users SET level_slug = ?, level_type = 'auto', level_expires_at = NULL, updated_at = NOW() WHERE id = ?"
                        )->execute([$targetSlug, $userId]);

                        $this->historyModel?->createHistory([
                            'user_id'     => $userId,
                            'from_level'  => (string)$locked->level_slug,
                            'to_level'    => (string)$targetSlug,
                            'change_type' => 'expired',
                            'reason'      => 'انقضای سطح خریداری‌شده (VIP)',
                            'metadata'    => ['total_xp' => $totalXp, 'previous_type' => 'purchased'],
                        ]);

                        return ['from' => (string)$locked->level_slug, 'to' => (string)$targetSlug];
                    });

                    // FIX-S1QA-P9: گارد is_array مطابق الگوی پروژه (ReferralService/WalletService) —
                    // استنتاج template در PHPStan نوع false را به bool گسترش می‌دهد و در شاخهٔ
                    // truthy به true تبدیلش می‌کند؛ کلوژر فقط array یا false برمی‌گرداند.
                    if (is_array($didProcess)) {
                        $processed++;
                        $this->dispatchLevelDowngraded($userId, $didProcess['from'], $didProcess['to'], 'expired');
                        $this->logger->info('user_levels.purchase_expired', ['user_id' => $userId]);
                    }
                } catch (\Throwable $e) {
                    $this->logger->error('user_levels.expire_purchase.failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
                }
            }
            } while ($fetched === $batchSize);
        } catch (\Throwable $e) {
            $this->logger->error('user_levels.check_expired_purchases.failed', ['error' => $e->getMessage()]);
        }

        return $processed;
    }

    /** T27-13: اعلان/audit/برداشتن نشان — پس از commit؛ شکست رویداد نباید کار شبانه را بشکند. */
    private function dispatchLevelDowngraded(int $userId, string $from, string $to, string $reason): void
    {
        try {
            \Core\Container::getInstance()->make(\Core\EventDispatcher::class)->dispatch(
                \App\Events\LevelDowngradedEvent::class,
                new \App\Events\LevelDowngradedEvent($userId, $from, $to, $reason)
            );
        } catch (\Throwable $e) {
            $this->logger->error('user_levels.level_downgraded_event.dispatch_failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 🛡️ FIX-M27R-R6 (باقی‌ماندهٔ R-6 بازبینی ماژول ۲۷): ریست ماهانه قبلاً یک
     * `UPDATE users SET monthly_active_days = 0` سراسری بدون شرط بود — روی جدول
     * بزرگِ کاربران همهٔ ردیف‌ها در «یک» تراکنش قفل می‌شدند و نوشتن‌های همزمان
     * (ثبت فعالیت روزانه، خرید، ...) برای طول کل UPDATE بلاک می‌شد.
     * اکنون:
     *   ۱) شرط `monthly_active_days > 0` — کاربرانِ غیرفعال (که از قبل صفرند)
     *      دیگر لمس نمی‌شوند و در عمل ردیف‌های بازنویسی‌شده به‌شدت کم می‌شود؛
     *   ۲) بچ‌کلیدستهٔ بازهٔ id (۱۰۰۰ ردیف در هر تراکنش، هم‌الگوی
     *      purgeExpiredBlacklists) — هر بچ قفلِ کوتاه دارد و بین بچ‌ها
     *      نوشتن‌های همزمان فرصت عبور می‌یابند.
     * @return int تعداد ردیف‌های واقعاً ریست‌شده
     */
    public function monthlyReset(): int
    {
        try {
            $maxIdRow = $this->db->fetch("SELECT COALESCE(MAX(id), 0) AS max_id FROM users");
            $maxId = (int)($maxIdRow->max_id ?? 0);
            if ($maxId <= 0) {
                return 0;
            }

            $batchSize = 1000;
            $total = 0;
            $lastId = 0;
            while ($lastId < $maxId) {
                $upperId = min($lastId + $batchSize, $maxId);
                $affected = (int)$this->db->execute(
                    "UPDATE users SET monthly_active_days = 0
                     WHERE monthly_active_days > 0 AND id > ? AND id <= ?",
                    [$lastId, $upperId]
                );
                $total += $affected;
                $lastId = $upperId;
            }
            return $total;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
