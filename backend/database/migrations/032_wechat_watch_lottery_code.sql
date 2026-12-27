-- Group-level market binding for automatic WeChat intake. Existing rows remain unbound.
SET @has_lottery_code = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema=DATABASE() AND table_name='wechat_salesperson_watch' AND column_name='lottery_code'
);
SET @sql = IF(@has_lottery_code=0,
  'ALTER TABLE wechat_salesperson_watch ADD COLUMN lottery_code VARCHAR(16) NULL AFTER generation',
  'SELECT 1');
PREPARE wechat_lottery_code FROM @sql;
EXECUTE wechat_lottery_code;
DEALLOCATE PREPARE wechat_lottery_code;

-- No legacy group gets an implicit Macau/Hong Kong assignment.
UPDATE wechat_salesperson_watch
SET auto_submit=0, auto_since=NULL
WHERE lottery_code IS NULL AND (auto_submit<>0 OR auto_since IS NOT NULL);
