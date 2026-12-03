/*
 * Legacy financial audit. Read-only by contract: SELECT/metadata inspection only.
 * Run against a snapshot/read replica and preserve every result set as evidence.
 */

SET @audit_schema = DATABASE();

SELECT
    'SCHEMA' AS finding_type,
    table_name,
    table_type,
    engine
FROM information_schema.tables
WHERE table_schema = @audit_schema
  AND table_name IN (
      'transactions', 'transactions_archive', 'ledger_entries',
      'escrow_transactions', 'escrows', 'vitrine_listings'
  )
ORDER BY table_name;

SELECT
    'SCHEMA' AS finding_type,
    expected.table_name,
    expected.column_name,
    CASE WHEN actual.column_name IS NULL THEN 'MISSING' ELSE 'PRESENT' END AS state
FROM (
    SELECT 'transactions' AS table_name, 'transaction_id' AS column_name
    UNION ALL SELECT 'transactions', 'amount'
    UNION ALL SELECT 'transactions', 'currency'
    UNION ALL SELECT 'transactions', 'status'
    UNION ALL SELECT 'transactions_archive', 'transaction_id'
    UNION ALL SELECT 'transactions_archive', 'amount'
    UNION ALL SELECT 'ledger_entries', 'transaction_id'
    UNION ALL SELECT 'ledger_entries', 'debit'
    UNION ALL SELECT 'ledger_entries', 'credit'
    UNION ALL SELECT 'escrow_transactions', 'expires_at'
    UNION ALL SELECT 'escrow_transactions', 'released_at'
    UNION ALL SELECT 'escrow_transactions', 'refunded_at'
    UNION ALL SELECT 'vitrine_listings', 'hold_amount'
    UNION ALL SELECT 'vitrine_listings', 'hold_released'
) AS expected
LEFT JOIN information_schema.columns AS actual
       ON actual.table_schema = @audit_schema
      AND actual.table_name = expected.table_name
      AND actual.column_name = expected.column_name
WHERE actual.column_name IS NULL
   OR actual.column_name IS NOT NULL
ORDER BY expected.table_name, expected.column_name;

SELECT COUNT(*) INTO @have_transactions
FROM information_schema.tables
WHERE table_schema = @audit_schema AND table_name = 'transactions';
SELECT COUNT(*) INTO @have_archive
FROM information_schema.tables
WHERE table_schema = @audit_schema AND table_name = 'transactions_archive';
SELECT COUNT(*) INTO @have_ledger
FROM information_schema.tables
WHERE table_schema = @audit_schema AND table_name = 'ledger_entries';
SELECT COUNT(*) INTO @have_escrow_tx
FROM information_schema.tables
WHERE table_schema = @audit_schema AND table_name = 'escrow_transactions';
SELECT COUNT(*) INTO @have_vitrine
FROM information_schema.tables
WHERE table_schema = @audit_schema AND table_name = 'vitrine_listings';

SET @sql = IF(
    @have_transactions = 1 AND @have_ledger = 1,
    'SELECT ''P0'' AS severity, ''completed_without_ledger'' AS finding, t.id AS transaction_row_id, t.transaction_id, t.status, t.amount, t.currency FROM transactions AS t LEFT JOIN ledger_entries AS l ON l.transaction_id = t.transaction_id WHERE t.status IN (''completed'', ''settled'') GROUP BY t.id, t.transaction_id, t.status, t.amount, t.currency HAVING COUNT(l.id) = 0',
    'SELECT ''SCHEMA'' AS severity, ''transactions_or_ledger_missing'' AS finding, NULL AS transaction_row_id, NULL AS transaction_id, NULL AS status, NULL AS amount, NULL AS currency'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;

SET @sql = IF(
    @have_transactions = 1 AND @have_ledger = 1,
    'SELECT ''P0'' AS severity, ''ledger_without_transaction'' AS finding, l.id AS ledger_row_id, l.transaction_id, NULL AS status, NULL AS amount, l.currency FROM ledger_entries AS l LEFT JOIN transactions AS t ON t.transaction_id = l.transaction_id WHERE t.id IS NULL',
    'SELECT ''SCHEMA'' AS severity, ''transactions_or_ledger_missing'' AS finding, NULL AS ledger_row_id, NULL AS transaction_id, NULL AS status, NULL AS amount, NULL AS currency'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;

SET @sql = IF(
    @have_ledger = 1,
    'SELECT ''P0'' AS severity, ''ledger_debit_credit_imbalance'' AS finding, l.transaction_id, ROUND(SUM(COALESCE(l.debit, 0)), 8) AS total_debit, ROUND(SUM(COALESCE(l.credit, 0)), 8) AS total_credit, ROUND(ABS(SUM(COALESCE(l.debit, 0)) - SUM(COALESCE(l.credit, 0))), 8) AS absolute_difference FROM ledger_entries AS l GROUP BY l.transaction_id HAVING ABS(SUM(COALESCE(l.debit, 0)) - SUM(COALESCE(l.credit, 0))) > 0.00000001',
    'SELECT ''SCHEMA'' AS severity, ''ledger_entries_missing'' AS finding, NULL AS transaction_id, NULL AS total_debit, NULL AS total_credit, NULL AS absolute_difference'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;

SET @sql = IF(
    @have_transactions = 1 AND @have_archive = 1,
    'SELECT ''P0'' AS severity, ''archive_canonical_mismatch'' AS finding, t.transaction_id, t.id AS canonical_id, a.id AS archive_id, t.amount AS canonical_amount, a.amount AS archive_amount, t.currency AS canonical_currency, a.currency AS archive_currency, t.status AS canonical_status, a.status AS archive_status FROM transactions AS t INNER JOIN transactions_archive AS a ON a.transaction_id = t.transaction_id WHERE NOT (t.amount <=> a.amount) OR NOT (t.currency <=> a.currency) OR NOT (t.status <=> a.status)',
    'SELECT ''SCHEMA'' AS severity, ''transactions_archive_or_transactions_missing'' AS finding, NULL AS transaction_id, NULL AS canonical_id, NULL AS archive_id, NULL AS canonical_amount, NULL AS archive_amount, NULL AS canonical_currency, NULL AS archive_currency, NULL AS canonical_status, NULL AS archive_status'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;

SET @sql = IF(
    @have_escrow_tx = 1,
    'SELECT ''P1'' AS severity, ''expired_escrow_unresolved'' AS finding, e.id, e.order_id, e.order_type, e.amount, e.currency, e.status, e.expires_at, e.released_at, e.refunded_at FROM escrow_transactions AS e WHERE e.expires_at IS NOT NULL AND e.expires_at < UTC_TIMESTAMP() AND (e.released_at IS NULL OR e.refunded_at IS NULL) AND e.status NOT IN (''released'', ''refunded'', ''cancelled'')',
    'SELECT ''SCHEMA'' AS severity, ''escrow_transactions_missing'' AS finding, NULL AS id, NULL AS order_id, NULL AS order_type, NULL AS amount, NULL AS currency, NULL AS status, NULL AS expires_at, NULL AS released_at, NULL AS refunded_at'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;

SET @sql = IF(
    @have_escrow_tx = 1 AND @have_vitrine = 1,
    'SELECT ''P1'' AS severity, ''vitrine_escrow_order_without_listing'' AS finding, e.id AS escrow_id, e.order_id, e.order_type, e.amount, e.currency FROM escrow_transactions AS e LEFT JOIN vitrine_listings AS v ON v.id = CAST(e.order_id AS UNSIGNED) WHERE LOWER(e.order_type) IN (''vitrine'', ''vitrine_listing'', ''listing'') AND v.id IS NULL',
    'SELECT ''SCHEMA'' AS severity, ''escrow_transactions_or_vitrine_listings_missing'' AS finding, NULL AS escrow_id, NULL AS order_id, NULL AS order_type, NULL AS amount, NULL AS currency'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;

SET @sql = IF(
    @have_vitrine = 1,
    'SELECT ''P1'' AS severity, ''positive_vitrine_hold_not_released'' AS finding, v.id AS listing_id, v.user_id, v.hold_amount, v.currency, v.status, v.hold_released, v.hold_released_at FROM vitrine_listings AS v WHERE v.hold_amount > 0 AND v.hold_released = 0 AND v.deleted_at IS NULL AND v.status NOT IN (''cancelled'', ''rejected'')',
    'SELECT ''SCHEMA'' AS severity, ''vitrine_listings_missing'' AS finding, NULL AS listing_id, NULL AS user_id, NULL AS hold_amount, NULL AS currency, NULL AS status, NULL AS hold_released, NULL AS hold_released_at'
);
PREPARE audit_stmt FROM @sql;
EXECUTE audit_stmt;
DEALLOCATE PREPARE audit_stmt;
