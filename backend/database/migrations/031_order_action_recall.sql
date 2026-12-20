-- 031: recall-driven revocation is an append-only order action like any other.
-- The runtime ledger is app_state, but the normalized target tables already
-- constrain `operation`; widen the whitelist so a future normalized writer does
-- not have to invent a second audit trail for WeChat recalls.
SET @oc = (
  SELECT GROUP_CONCAT(CONCAT('DROP CHECK `', cc.constraint_name, '`') SEPARATOR ', ')
  FROM information_schema.check_constraints cc
  JOIN information_schema.table_constraints tc
    ON tc.constraint_schema = cc.constraint_schema AND tc.constraint_name = cc.constraint_name
   AND tc.table_schema = cc.constraint_schema
  WHERE tc.table_schema = DATABASE() AND tc.table_name = 'order_actions'
    AND tc.constraint_type = 'CHECK' AND LOWER(cc.check_clause) LIKE '%operation%'
);
SET @sql = IF(@oc IS NULL OR @oc = '', 'SELECT 1', CONCAT('ALTER TABLE order_actions ', @oc));
PREPARE order_actions_check FROM @sql;
EXECUTE order_actions_check;
DEALLOCATE PREPARE order_actions_check;

SET @rc = (
  SELECT GROUP_CONCAT(CONCAT('DROP CHECK `', cc.constraint_name, '`') SEPARATOR ', ')
  FROM information_schema.check_constraints cc
  JOIN information_schema.table_constraints tc
    ON tc.constraint_schema = cc.constraint_schema AND tc.constraint_name = cc.constraint_name
   AND tc.table_schema = cc.constraint_schema
  WHERE tc.table_schema = DATABASE() AND tc.table_name = 'order_action_receipts'
    AND tc.constraint_type = 'CHECK' AND LOWER(cc.check_clause) LIKE '%operation%'
);
SET @sql = IF(@rc IS NULL OR @rc = '', 'SELECT 1', CONCAT('ALTER TABLE order_action_receipts ', @rc));
PREPARE receipt_check FROM @sql;
EXECUTE receipt_check;
DEALLOCATE PREPARE receipt_check;

ALTER TABLE order_actions
  ADD CONSTRAINT chk_order_actions_operation
  CHECK (operation IN ('delete-selected','delete-current','delete-item','insert-after','recall-selected'));

ALTER TABLE order_action_receipts
  ADD CONSTRAINT chk_order_action_receipts_operation
  CHECK (operation IN ('delete-selected','delete-current','delete-item','insert-after','recall-selected'));