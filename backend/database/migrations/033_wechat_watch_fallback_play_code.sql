-- NULL means a WeChat message needs an explicit play or manual selection.
SET @has_fallback_play_code = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema=DATABASE() AND table_name='wechat_salesperson_watch' AND column_name='fallback_play_code'
);
SET @sql = IF(@has_fallback_play_code=0,
  'ALTER TABLE wechat_salesperson_watch ADD COLUMN fallback_play_code VARCHAR(32) NULL AFTER lottery_code',
  'SELECT 1');
PREPARE wechat_play_code FROM @sql;
EXECUTE wechat_play_code;
DEALLOCATE PREPARE wechat_play_code;
