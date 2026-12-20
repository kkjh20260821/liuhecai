SET @wechat_auto_submit_exists = (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'wechat_salesman_bind' AND column_name = 'auto_submit'
);
SET @wechat_auto_submit_sql = IF(
    @wechat_auto_submit_exists = 0,
    'ALTER TABLE wechat_salesman_bind ADD COLUMN auto_submit TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER enabled',
    'SELECT 1'
);
PREPARE wechat_auto_submit_stmt FROM @wechat_auto_submit_sql;
EXECUTE wechat_auto_submit_stmt;
DEALLOCATE PREPARE wechat_auto_submit_stmt;
