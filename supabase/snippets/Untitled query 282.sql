BEGIN;

-- Align all 30 drifted rows (6 bookings x 5 rows) to bookings.audit_month (check-out month)
UPDATE ledger_transactions lt
SET audit_month = b.audit_month,
    source_key  = 'bk:' || lt.booking_id || ':' || lt.unit_id || ':' || lt.category_id || ':' || to_char(b.audit_month, 'YYYY-MM')
FROM bookings b
WHERE lt.booking_id = b.id
  AND lt.origin IN ('booking', 'rule')
  AND lt.audit_month <> b.audit_month;

-- Verification 1: Expect 0 rows (no drift left)
SELECT b.id, b.audit_month AS booking_month, lt.audit_month AS ledger_month, COUNT(*) AS rows_drifted
FROM bookings b
JOIN ledger_transactions lt ON lt.booking_id = b.id
WHERE lt.origin IN ('booking', 'rule')
  AND lt.audit_month <> b.audit_month
GROUP BY 1, 2, 3;

-- Verification 2: Expect 6 bookings x 5 rows each, with audit_month matching key_ym
-- (Also lets you inspect transaction_date before deciding whether to align it to check_out)
SELECT lt.booking_id,
       lt.audit_month,
       split_part(lt.source_key, ':', 5) AS key_ym,
       lt.transaction_date,
       COUNT(*) AS row_count
FROM ledger_transactions lt
WHERE lt.booking_id IN (7, 23, 41, 113, 133, 150)
GROUP BY 1, 2, 3, 4
ORDER BY 1, 2;

-- Verification 3: Confirm no NULL source_keys on automated rows and manual rows untouched
-- Expect: booking/false/false = 137, rule/false/false = 552, rule/true/false = 18,
--         manual/false/true = 1, manual/true/true = 42
SELECT origin,
       (booking_id IS NULL) AS is_monthly_or_standalone,
       (source_key IS NULL) AS is_null_key,
       COUNT(*)
FROM ledger_transactions
GROUP BY 1, 2, 3
ORDER BY 1, 2, 3;

-- Commit only if Verifications 1–3 match expectations:
COMMIT;
-- Otherwise:
-- ROLLBACK;