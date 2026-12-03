-- ══════════════════════════════════════════════════════════════════
-- فیکسچرهای تست مرورگر دور M27R-R3..R6 (پیش‌نیاز سناریوها)
-- فقط پیش‌نیازها؛ خودِ اکشن‌ها از UI واقعی (مرورگر) زده می‌شوند.
-- ══════════════════════════════════════════════════════════════════
USE chortk;

-- ── R-5: کاربر ۱ سطحش برنز باشد تا تغییر دستی به نقره‌ای تغییر واقعی باشد
UPDATE users SET level_slug='bronze', level_type='auto' WHERE id=1;

-- ── R-6: چند کاربر فعالیت ماهانهٔ صفر-نباشند داشته باشند
UPDATE users SET monthly_active_days=5 WHERE id IN (1,2,3,4);
UPDATE users SET monthly_active_days=0 WHERE id > 4;

-- ── R-3 سوشال: کمپین + اسکرو مرکزی + اجرای submitted + کیف پول‌ها
INSERT INTO ads (id, user_id, title, description, type, platform, task_type, price_per_task,
                 total_budget, remaining_budget, spent_budget, total_count, remaining_count,
                 pending_count, completed_count, currency, site_commission_percent, status,
                 is_active, link, target_url, created_by, created_at, updated_at)
VALUES (99001, 2, 'کمپین تست R-3 اعتماد', 'تست فعال‌سازی task_approved', 'task', 'instagram', 'follow',
        1000, 5000, 5000, 0, 5, 5, 1, 0, 'irt', 0.00, 'active', 1,
        'https://example.com/post', 'https://example.com/post', 2, NOW(), NOW());

INSERT INTO escrow_transactions (order_id, order_type, buyer_id, seller_id, amount, currency, status, held_at)
VALUES ('99001', 'social_task_budget', 2, 1, 5000, 'irt', 'in_escrow', NOW());

INSERT INTO wallets (user_id, balance_irt, locked_irt, balance_usdt) VALUES (2, 10000, 5000, 0)
ON DUPLICATE KEY UPDATE balance_irt=10000, locked_irt=5000;

INSERT INTO social_task_executions (ad_id, executor_id, status, proof_url, reward_amount,
                                    reward_currency, reward_paid, submitted_at, created_at, updated_at)
VALUES (99001, 1, 'submitted', 'https://example.com/proof.jpg', 1000, 'irt', 0, NOW(), NOW(), NOW());

INSERT INTO wallets (user_id, balance_irt, locked_irt, balance_usdt) VALUES (1, 500, 0, 0)
ON DUPLICATE KEY UPDATE balance_irt=500, locked_irt=0;

-- ── R-3 سرمایه‌گذاری: سرمایه‌گذاری فعال + درخواست برداشت کامل (full_close)
INSERT INTO investments (user_id, amount, currency, current_balance, status, profit_earned, total_profit, total_loss,
                         plan_id, start_date, created_at, updated_at)
VALUES (1, 100000, 'irt', 100000, 'active', 0, 0, 0, 0, NOW(), NOW(), NOW());

INSERT INTO investment_withdrawals (investment_id, user_id, amount, currency, status, type, created_at, updated_at)
SELECT id, 1, 100000, 'irt', 'pending', 'full_close', NOW(), NOW() FROM investments WHERE user_id=1 ORDER BY id DESC LIMIT 1;

-- ── R-3 تقلب: امتیاز تقلب کاربر ۳ بالای آستانهٔ بلاک (لوکال ≥ ۹۵)
INSERT INTO scores (user_id, domain, score, updated_at) VALUES (3, 'fraud', 99, NOW())
ON DUPLICATE KEY UPDATE score=99;
