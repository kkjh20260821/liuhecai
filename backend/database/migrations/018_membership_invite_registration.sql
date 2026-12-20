-- Allow the local account-wallet registration path to retain its own action/source.
SET @membership_action_check = (
  SELECT tc.CONSTRAINT_NAME
  FROM information_schema.TABLE_CONSTRAINTS tc
  JOIN information_schema.CHECK_CONSTRAINTS cc
    ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
  WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME='membership_purchases'
    AND tc.CONSTRAINT_TYPE='CHECK' AND cc.CHECK_CLAUSE LIKE '%action%' LIMIT 1
);
SET @membership_action_ddl = IF(@membership_action_check IS NULL,'SELECT 1',CONCAT('ALTER TABLE membership_purchases DROP CHECK `',REPLACE(@membership_action_check,'`','``'),'`'));
PREPARE membership_action_stmt FROM @membership_action_ddl;
EXECUTE membership_action_stmt;
DEALLOCATE PREPARE membership_action_stmt;
ALTER TABLE membership_purchases ADD CONSTRAINT ck_membership_purchases_action CHECK (action IN ('RENEWAL','UPGRADE','INVITE_REGISTRATION','ADMIN_MEMBERSHIP'));

SET @membership_source_check = (
  SELECT tc.CONSTRAINT_NAME
  FROM information_schema.TABLE_CONSTRAINTS tc
  JOIN information_schema.CHECK_CONSTRAINTS cc
    ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
  WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME='membership_bindings'
    AND tc.CONSTRAINT_TYPE='CHECK' AND cc.CHECK_CLAUSE LIKE '%source_type%' LIMIT 1
);
SET @membership_source_ddl = IF(@membership_source_check IS NULL,'SELECT 1',CONCAT('ALTER TABLE membership_bindings DROP CHECK `',REPLACE(@membership_source_check,'`','``'),'`'));
PREPARE membership_source_stmt FROM @membership_source_ddl;
EXECUTE membership_source_stmt;
DEALLOCATE PREPARE membership_source_stmt;
ALTER TABLE membership_bindings ADD CONSTRAINT ck_membership_bindings_source CHECK (source_type IN ('USER_PURCHASE','INVITE_REGISTRATION','ADMIN_MEMBERSHIP'));
