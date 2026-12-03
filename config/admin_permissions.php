<?php

declare(strict_types=1);

/**
 * نقشهٔ متمرکز مجوزهای پنل مدیریت (RBAC — deny-by-default)
 * -------------------------------------------------------------------
 * منبعِ حقیقتِ واحد برای «هر Controller@action ادمین چه permissionی لازم دارد».
 * توسط App\Middleware\AdminPermissionGuard خوانده می‌شود که روی کل گروه $admin
 * در routes/admin.php اجرا می‌شود.
 *
 * قواعد:
 *  - کلیدها = نامِ کوتاهِ کلاسِ کنترلر (short class name)، نه FQN، تا مستقل از
 *    aliasهای use در routes/admin.php باشد.
 *  - برای هر کنترلر یک 'default' (کمترین سطح = مشاهده) و overrideهای per-method
 *    برای اکشن‌های نویسنده/حساس تعریف می‌شود.
 *  - هر مسیرِ ادمینی که کنترلر/اکشنش اینجا نگاشت نشده باشد، برای کاربرِ غیر
 *    super_admin به‌صورت پیش‌فرض «رد» می‌شود (fail-closed) و در لاگ ثبت می‌گردد.
 *  - super_admin در خودِ گارد/PolicyService بایپس می‌شود و به این نقشه وابسته نیست.
 *
 * گروه‌بندی slugها با ستون group_name جدول permissions هم‌تراز است
 * (به migration مربوطه: 2026_08_08_0001_rbac_full_permissions.sql مراجعه شود).
 */

return [
    // ── تماس با ما (🛡️ FIX-S30-10 — R75: صندوق پیام‌های فرم تماس) ──────
    // نکتهٔ کلید: پین S20 نگاشت را با «نام واقعی کلاس» (ContactController در
    // فضای‌نام Admin — پس از resolve شدن alias مسیر) تطبیق می‌دهد، نه alias.
    'ContactController' => [
        'default' => 'contact_messages.view',
        // 🛡️ FIX-T30-32 (T30R2 — بازبینی مستقل R2-REVIEW-B): نگاشت ریزدانهٔ متدهای
        // نوشتاری در «منبع حقیقت واحد» گارد — هم‌الگوی BugReportController؛
        // (کنترلر هم چک مستقل دارد — defense-in-depth)
        'methods' => [
            'reply'      => 'contact_messages.reply',
            'markUnread' => 'contact_messages.update',
            'delete'     => 'contact_messages.delete',
        ],
    ],

    // ── تبلیغات (داشبورد یکپارچه) ─────────────────────────────────────
    'AdminAdsController' => [
        'default' => 'ads.view',
        'methods' => [
            'bulkAction' => 'ads.manage',
            'action'     => 'ads.manage',
        ],
    ],

    // ── پیش‌بینی ───────────────────────────────────────────────────────
    'PredictionController' => [
        'default' => 'prediction.view',
        'methods' => [
            'store' => 'prediction.manage', 'update' => 'prediction.manage',
            'closeBetting' => 'prediction.manage',
            'settle' => 'prediction.settle', 'cancel' => 'prediction.refund',
        ],
    ],
    // ── ویترین ──────────────────────────────────────────────────────────
    'VitrineController' => [
        'default' => 'vitrine.view',
        'methods' => [
            'saveSettings' => 'vitrine.manage', 'approve' => 'vitrine.manage',
            'reject' => 'vitrine.manage', 'resolve' => 'vitrine.dispute',
            'releaseFunds' => 'vitrine.finance', 'refund' => 'vitrine.finance',
        ],
    ],

    // ── داشبورد ───────────────────────────────────────────────────────
    'DashboardController' => [
        'default' => 'dashboard.view',
    ],

    // ── کاربران ────────────────────────────────────────────────────────
    'UserController' => [
        'default' => 'user.manage.view',
        'methods' => [
            'create'    => 'user.manage.edit',
            'store'     => 'user.manage.edit',
            'edit'      => 'user.manage.edit',
            'update'    => 'user.manage.edit',
            'ban'       => 'user.manage.ban',
            'unban'     => 'user.manage.ban',
            'suspend'   => 'user.manage.ban',
            'unsuspend' => 'user.manage.ban',
            'verifyEmail'             => 'user.manage.verify_email',
            'resendVerificationEmail' => 'user.manage.verify_email',
        ],
    ],

    // ── احراز هویت (KYC) ───────────────────────────────────────────────
    'KYCController' => [
        'default' => 'kyc.view',
        'methods' => [
            // 🛡️ FIX-M10-04 (گزارش ماژول ۱۰): صفحهٔ review به مجوزِ مستقلِ PII محدود شد —
            // kyc.view (که support دارد) دیگر به کد ملی/تاریخ تولدِ رمزگشایی‌شده و فایلِ
            // مدرک دسترسی ندارد؛ فقط reviewer ممتاز (admin/super_admin با kyc.pii).
            'review'          => 'kyc.pii',
            'verify'          => 'kyc.manage',
            'reject'          => 'kyc.manage',
            'markAsReviewing' => 'kyc.manage',
            'deleteImage'     => 'kyc.manage',
        ],
    ],

    // ── لاگ‌ها ──────────────────────────────────────────────────────────
    'LogController' => [
        'default' => 'logs.view',
        'methods' => [
            'cleanup'      => 'logs.manage',
            'resolveError' => 'logs.manage',
            'saveChannel'  => 'logs.manage',
            'testChannel'  => 'logs.manage',
            // FIX-X89: endpoint toggle قواعد هشدار (روت + مجوز اضافه شد؛
            // پیش از این JS به مسیر unrouted می‌زد → 404 برای ادمین)
            'toggleRule'   => 'logs.manage',
        ],
    ],

    // ── اعلان‌ها ─────────────────────────────────────────────────────────
    // 🛡️ FIX-T29-18e (دور ۱۴): نگاشتِ اکشن delete جا افتاده بود (مسیرِ
    // FIX-T29-18a دور ۱۲) → fallback به default یعنی notifications.view —
    // یعنی اکشنِ تخریبیِ حذفِ اعلان فقط با مجوز «مشاهده»! اکنون مثل سایر
    // اکشن‌های نویسندهٔ اعلان‌ها، notifications.manage لازم دارد.
    'NotificationController' => [
        'default' => 'notifications.view',
        'methods' => [
            'showSend'       => 'notifications.send',
            'send'           => 'notifications.send',
            'saveTemplate'   => 'notifications.manage',
            'deleteTemplate' => 'notifications.manage',
            'delete'         => 'notifications.manage',
            'markAsRead'     => 'notifications.manage',
            'markAllAsRead'  => 'notifications.manage',
        ],
    ],

    // ── مالی: کارت بانکی ────────────────────────────────────────────────
    'BankCardController' => [
        'default' => 'finance.card.view',
        'methods' => [
            'verify' => 'finance.card.approve',
            'reject' => 'finance.card.approve',
        ],
    ],

    // ── مالی: واریز دستی ────────────────────────────────────────────────
    'ManualDepositController' => [
        'default' => 'finance.deposit.view',
        'methods' => [
            'verify' => 'finance.deposit.approve',
            'reject' => 'finance.deposit.approve',
        ],
    ],

    // ── مالی: واریز کریپتو ──────────────────────────────────────────────
    'CryptoDepositController' => [
        'default' => 'finance.crypto.view',
        'methods' => [
            'verify' => 'finance.crypto.approve',
            'reject' => 'finance.crypto.approve',
            // 🛡️ FIX-S9-10 (گزارش بخش ۹): متدِ POST جدید دیگر به default (سطح view)
            // سقوط نمی‌کند — preflight گامِ آماده‌سازیِ تأیید است؛ صریح با مجوزِ approve.
            'preflight' => 'finance.crypto.approve',
        ],
    ],

    // ── مالی: برداشت ────────────────────────────────────────────────────
    'WithdrawalController' => [
        'default' => 'finance.withdrawal.view',
        'methods' => [
            'process' => 'finance.withdrawal.approve',
            'reject'  => 'finance.withdrawal.approve',
        ],
    ],

    // ── مالی: تراکنش‌ها ─────────────────────────────────────────────────
    // Support receives the default view permission only; reverse remains admin-only.
    'TransactionController' => [
        'default' => 'finance.transaction.view',
        'methods' => [
            'reverse' => 'finance.transaction.approve',
        ],
    ],

    // ── مالی: پرداخت درگاه ──────────────────────────────────────────────
    'OnlinePaymentController' => [
        'default' => 'finance.transaction.view',
        'methods' => [
            'verify' => 'finance.transaction.approve',
        ],
    ],

    // ── حساب‌های اجتماعی ────────────────────────────────────────────────
    'SocialAccountController' => [
        'default' => 'social_accounts.view',
        'methods' => [
            'verify' => 'social_accounts.manage',
            'reject' => 'social_accounts.manage',
        ],
    ],

    // ── وظایف سفارشی (تعریف/نمایش) ──────────────────────────────────────
    'AdTaskController' => [
        'default' => 'custom_tasks.view',
        'methods' => [
            'approve' => 'custom_tasks.manage',
        ],
    ],

    // ── وظایف سفارشی (مجری/داوری) ───────────────────────────────────────
    'ExecutorTaskController' => [
        'default' => 'custom_tasks.view',
        'methods' => [
            'replyDispute'          => 'custom_tasks.manage',
            'forceApproveSubmission'=> 'custom_tasks.manage',
            'forceRejectSubmission' => 'custom_tasks.manage',
            'resolveDispute'        => 'custom_tasks.manage',
            // FIX-S14-5: متد جهش‌یافته (تغییر وضعیت گزارش + رد تسک در رأی fraud)
            // تا این بچ به default ('custom_tasks.view') سقوط می‌کرد:
            'reviewReport'          => 'custom_tasks.manage',
        ],
    ],

    // ── نقش‌ها ───────────────────────────────────────────────────────────
    'RoleController' => [
        'default' => 'roles.view',
        'methods' => [
            'create' => 'roles.manage',
            'store'  => 'roles.manage',
            'edit'   => 'roles.manage',
            'update' => 'roles.manage',
            'delete' => 'roles.manage',
            'toggle' => 'roles.manage',
        ],
    ],

    // ── معرف‌ها (رفرال) ─────────────────────────────────────────────────
    'ReferralController' => [
        'default' => 'referrals.view',
        'methods' => [
            'settings'     => 'referrals.manage',
            'saveSettings' => 'referrals.manage',
            'cancel'       => 'referrals.manage',
            'batchPay'     => 'referrals.manage',
        ],
    ],

    // ── سطوح ──────────────────────────────────────────────────────────────
    'LevelController' => [
        'default' => 'settings.view',
        'methods' => [
            'create'          => 'settings.edit',
            'store'           => 'settings.edit',
            'edit'            => 'settings.edit',
            'update'          => 'settings.edit',
            'destroy'         => 'settings.edit',
            'changeUserLevel' => 'users.edit',
        ],
    ],

    // ── اینفلوئنسر ──────────────────────────────────────────────────────
    'InfluencerController' => [
        'default' => 'influencer.view',
        'methods' => [
            'orders'               => 'influencer.view',
            'profiles'             => 'influencer.view',
            'verificationRequests' => 'influencer.view',
            'disputes'             => 'influencer.view',
            'approveProfile'       => 'influencer.moderate',
            'approveVerification'  => 'influencer.moderate',
            'rejectVerification'   => 'influencer.moderate',
            'resolveDispute'       => 'influencer.moderate',
        ],
    ],

    // ── محتوا ─────────────────────────────────────────────────────────────
    'ContentController' => [
        'default' => 'content.view',
        'methods' => [
            'bulkApprove'    => 'content.manage',
            'bulkReject'     => 'content.manage',
            'approve'        => 'content.manage',
            'reject'         => 'content.manage',
            'publish'        => 'content.manage',
            'suspend'        => 'content.manage',
            'createRevenue'  => 'content.manage',
            'storeRevenue'   => 'content.manage',
            'revenueApprove' => 'content.manage',
            'revenuePay'     => 'content.manage',
        ],
    ],

    // ── سرمایه‌گذاری ────────────────────────────────────────────────────
    'InvestmentController' => [
        'default' => 'investment.view',
        'methods' => [
            'tradeCreate'       => 'investment.manage',
            'tradeStore'        => 'investment.manage',
            'tradeClose'        => 'investment.manage',
            'applyProfitForm'   => 'investment.manage',
            'applyProfit'       => 'investment.manage',
            'withdrawalApprove' => 'investment.manage',
            'withdrawalReject'  => 'investment.manage',
            'suspend'           => 'investment.manage',
        ],
    ],

    // ── قرعه‌کشی ─────────────────────────────────────────────────────────
    'LotteryController' => [
        'default' => 'lottery.view',
        'methods' => [
            'create'          => 'lottery.manage',
            'store'           => 'lottery.manage',
            'generateNumbers' => 'lottery.manage',
            'finalizeDaily'   => 'lottery.manage',
            'selectWinner'    => 'lottery.manage',
            'cancel'          => 'lottery.manage',
        ],
    ],

    // ── بنرها ─────────────────────────────────────────────────────────────
    'BannerController' => [
        'default' => 'banners.view',
        'methods' => [
            'togglePlacement' => 'banners.manage',
            'updatePlacement' => 'banners.manage',
            'store'           => 'banners.manage',
            'update'          => 'banners.manage',
            'approve'         => 'banners.manage',
            'reject'          => 'banners.manage',
            'delete'          => 'banners.manage',
            'toggle'          => 'banners.manage',
        ],
    ],

    // ── تبلیغات SEO ─────────────────────────────────────────────────────
    'SeoAdController' => [
        'default' => 'seo.view',
        'methods' => [
            'approve' => 'seo.manage',
            'reject'  => 'seo.manage',
            'pause'   => 'seo.manage',
        ],
    ],

    // ── گزارش‌های باگ ───────────────────────────────────────────────────
    'BugReportController' => [
        'default' => 'bug_reports.view',
        'methods' => [
            'updateStatus'     => 'bug_reports.update_status',
            'updatePriority'   => 'bug_reports.update_priority',
            'addComment'       => 'bug_reports.manage',
            'toggleSuspicious' => 'bug_reports.manage',
            'delete'           => 'bug_reports.manage',
        ],
    ],

    // ── KPI ───────────────────────────────────────────────────────────────
    'KpiController' => [
        'default' => 'kpi.view',
        'methods' => [
            'exportUsers'        => 'kpi.export',
            'exportTransactions' => 'kpi.export',
            'exportSummary'      => 'kpi.export',
        ],
    ],

    // ── تنظیمات سیستم ───────────────────────────────────────────────────
    'SystemSettingController' => [
        'default' => 'admin.view_settings',
        'methods' => [
            'update'      => 'admin.edit_settings',
            'uploadImage' => 'admin.edit_settings',
            'removeImage' => 'admin.edit_settings',
        ],
    ],

    // ── تیکت‌ها ──────────────────────────────────────────────────────────
    'TicketController' => [
        'default' => 'tickets.view_all',
        'methods' => [
            'reply'        => 'tickets.reply',
            'changeStatus' => 'tickets.manage',
            'assign'       => 'tickets.assign',
        ],
    ],

    // ── کوپن‌ها ──────────────────────────────────────────────────────────
    'CouponController' => [
        'default' => 'coupons.view',
        'methods' => [
            'create'       => 'coupons.manage',
            'store'        => 'coupons.manage',
            'delete'       => 'coupons.manage',
            'toggleActive' => 'coupons.manage',
            'update'       => 'coupons.manage',
        ],
    ],

    // ── ضدتقلب: داشبورد ─────────────────────────────────────────────────
    'FraudDashboardController' => [
        'default' => 'fraud.view',
    ],

    // ── ضدتقلب: مدیریت لیست سیاه ────────────────────────────────────────
    'FraudManagementController' => [
        'default' => 'fraud.view',
        'methods' => [
            'blockIP'         => 'fraud.manage',
            'unblockIP'       => 'fraud.manage',
            'blockDevice'     => 'fraud.manage',
            'unblockDevice'   => 'fraud.manage',
            'resetFraudScore' => 'fraud.manage',
        ],
    ],

    // ── ضدتقلب: امتیاز ریسک ─────────────────────────────────────────────
    'FraudController' => [
        'default' => 'fraud.view',
        'methods' => [
            'recalculateScore' => 'fraud.manage',
            'executeActions'   => 'fraud.manage',
            'clearFlags'       => 'fraud.manage',
            'suspendUser'      => 'fraud.manage',
            'unsuspendUser'    => 'fraud.manage',
        ],
    ],

    // ── ضدتقلب: صف بررسی گزارش‌های تخلف ────────────────────────────────
    // FIX-S12-2 (تصمیم کاربر — راه ترکیبی): تا پیش از این، این کنترلر خارج از
    // نقشه بود ⇒ برای هر غیرسوپرادمین 403 (deny-by-default). slugهای fraud.view /
    // fraud.manage از قبل در جدول permissions هستند (خواهرِ دو کنترلر بالا) —
    // پس نقشه‌گذاری بدون هیچ تغییری در دادهٔ RBAC انجام شد.
    'FraudReportsAdminController' => [
        'default' => 'fraud.view',
        'methods' => [
            'review'  => 'fraud.manage',
            'dismiss' => 'fraud.manage',
        ],
    ],

    // ── تصمیم ممیزی S12 (ثبت‌شده به‌درخواست کاربر — 2026-09-15): ─────────
    // چهار کنترلر سیستمی عمداً خارج از نقشه می‌مانند و عملاً super_admin-only
    // هستند (deny-by-default برای بقیه): CronController، CacheAdminController،
    // ApiTokenAdminController، EmailQueueController (routes/system.php).
    // دلیل: عملیات سیستمی/وابسته‌به-زیرساخت (اجرای job، flush کش، لغو توکن API)
    // با هیچ slug موجودی هم‌معنا نیست؛ ساختن گروه system.* بدون نیاز واقعیِ
    // اپراتور غیرسوپر، سطح حمله را بی‌دلیل بالا می‌برد (اصل کمترین اختیار).
    // اگر در آینده اپراتور غیرسوپر لازم شد: گروه system.view/system.manage
    // (seed + نقشهٔ این ۴ کنترلر) اضافه شود. تا آن زمان هر تلاشِ دسترسی
    // غیرسوپر در لاگ گارد ثبت می‌شود (AdminPermissionGuard::deny).

    // ── فیچرفلگ‌ها ───────────────────────────────────────────────────────
    'FeatureFlagController' => [
        'default' => 'features.view',
        'methods' => [
            'toggle'         => 'features.manage',
            'create'         => 'features.manage',
            'update'         => 'features.manage',
            'advancedUpdate' => 'features.manage',
            'delete'         => 'features.manage',
        ],
    ],

    // ── ردگیری حسابرسی ──────────────────────────────────────────────────
    'AuditTrailController' => [
        'default' => 'audit.view',
        'methods' => [
            'export' => 'audit.export',
        ],
    ],

    // ── خروجی‌گیری ───────────────────────────────────────────────────────
    'AdminExportController' => [
        'default' => 'export.view',
        'methods' => [
            'users'        => 'admin.export.users',
            'transactions' => 'admin.export.transactions',
            'withdrawals'  => 'admin.export.withdrawals',
            'auditTrail'   => 'admin.export.audit',
        ],
    ],

    // ── حذف حساب ─────────────────────────────────────────────────────────
    'AccountDeletionManagementController' => [
        'default' => 'account_deletion.view',
        'methods' => [
            'forceDelete'    => 'account_deletion.manage',
            'cancelDeletion' => 'account_deletion.manage',
        ],
    ],

    // ── پشتیبان‌گیری ─────────────────────────────────────────────────────
    'BackupManagementController' => [
        'default' => 'backups.view',
        'methods' => [
            'createBackup'  => 'backups.manage',
            'restoreBackup' => 'backups.manage',
            'verifyBackup'  => 'backups.manage',
            'cleanup'       => 'backups.manage',
            // [FIX-R91-B] آپلود آف‌سایت — همان مجوز مدیریت پشتیبان‌ها
            'offsiteSync'   => 'backups.manage',
            'offsiteTest'   => 'backups.manage',
        ],
    ],

    // ── سلامت پایگاه‌داده ───────────────────────────────────────────────
    'DatabaseHealthController' => [
        'default' => 'database.view',
    ],

    // ── سلامت زیرساخت (MetricsController@health — routes/system.php) ──
    // FIX-R19-A8-8: GET /admin/health فقط Auth+Admin بود و بدون AdminPermissionGuard
    // برای هر نقشِ ادمین قابل خواندن بود؛ حالا مثل DatabaseHealthController مجاور
    // با slug موجودِ 'database.view' نگاشت شد (بدون نیاز به seed جدید؛ فقط GET).
    'MetricsController' => [
        'default' => 'database.view',
    ],

    // ── جستجوی ادمین ─────────────────────────────────────────────────────
    'SearchController' => [
        'default' => 'search.admin',
    ],

    // ── سیاست‌های ریسک ──────────────────────────────────────────────────
    'RiskPolicyController' => [
        'default' => 'risk_policies.view',
        'methods' => [
            'update' => 'risk_policies.manage',
        ],
    ],

    // ── مدیریت امتیاز کاربران ───────────────────────────────────────────
    'ScoreManagementController' => [
        'default' => 'scores.view',
        'methods' => [
            'adjustScore'      => 'scores.manage',
            'revokeAdjustment' => 'scores.manage',
        ],
    ],

    // ── Sentry / پایش خطا ───────────────────────────────────────────────
    'SentryAdminController' => [
        'default' => 'sentry.view',
        'methods' => [
            'resolveIssue'     => 'sentry.manage',
            'muteIssue'        => 'sentry.manage',
            'retryFailedJob'   => 'sentry.manage',
            'forgetFailedJob'  => 'sentry.manage',
            'acknowledgeAlert' => 'sentry.manage',
            'exportAudit'      => 'sentry.manage',
            'generateReport'   => 'sentry.manage',
            // FIX-S14-5: متدهای جهش‌یافتهٔ DLQ/event-failures تا این بچ بدون
            // نگاشت بودند و به default ('sentry.view') سقوط می‌کردند — نقشِ
            // فقط-نمایش می‌توانست رکورد DLQ را حذف/بازیابی کند:
            'retryOutboxEvent'  => 'sentry.manage',
            'deleteOutboxEvent' => 'sentry.manage',
            'deleteEventFailure' => 'sentry.manage',
        ],
    ],

    // ── آنالیتیکس ────────────────────────────────────────────────────────
    'AdminAnalyticsController' => [
        'default' => 'analytics.view',
        'methods' => [
            'exportReport' => 'analytics.export',
        ],
    ],

    // ── وظایف اجتماعی (Social Task) ─────────────────────────────────────
    'SocialTaskController' => [
        'default' => 'social_tasks.view',
        'methods' => [
            'approve'          => 'social_tasks.manage',
            'reject'           => 'social_tasks.manage',
            'pause'            => 'social_tasks.manage',
            'resume'           => 'social_tasks.manage',
            'cancel'           => 'social_tasks.manage',
            'flagExecution'    => 'social_tasks.manage',
            'overrideDecision' => 'social_tasks.manage',
            'moderateRating'   => 'social_tasks.manage',
            'adjustTrust'      => 'social_tasks.manage',
        ],
    ],

    // ── نظارت بر پیام‌ها ────────────────────────────────────────────────
    'MessageModerationController' => [
        'default' => 'messages.moderate',
        // 🛡️ FIX-S9-10 (گزارش بخش ۹): اکشن‌های POST صریح شدند — قبلاً به default
        // سقوط می‌کردند («deny-by-default» فقط در سطح کلاس بود نه متد).
        'methods' => [
            'approve' => 'messages.moderate',
            'dismiss' => 'messages.moderate',
        ],
    ],
];
