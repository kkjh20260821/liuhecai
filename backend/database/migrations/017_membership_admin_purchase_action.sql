-- Extend the normalized purchase action set without rewriting existing transactions.
SET @membership_action_check = (
  SELECT tc.CONSTRAINT_NAME
  FROM information_schema.TABLE_CONSTRAINTS tc
  JOIN information_schema.CHECK_CONSTRAINTS cc
    ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
  WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME='membership_purchases'
    AND tc.CONSTRAINT_TYPE='CHECK' AND cc.CHECK_CLAUSE LIKE '%action%'
  LIMIT 1
);
SET @membership_action_ddl = IF(@membership_action_check IS NULL,
  'SELECT 1',
  CONCAT('ALTER TABLE membership_purchases DROP CHECK `', REPLACE(@membership_action_check,'`','``'), '`')
);
PREPARE membership_action_stmt FROM @membership_action_ddl;
EXECUTE membership_action_stmt;
DEALLOCATE PREPARE membership_action_stmt;
ALTER TABLE membership_purchases
  ADD CONSTRAINT ck_membership_purchases_action CHECK (action IN ('RENEWAL','UPGRADE','ADMIN_MEMBERSHIP'));
