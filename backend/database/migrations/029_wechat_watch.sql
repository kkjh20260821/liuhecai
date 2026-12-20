SET @wx_sql = IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='wechat_salesman_bind' AND column_name='wx_account'), 'SELECT 1',
 'ALTER TABLE wechat_salesman_bind DROP PRIMARY KEY, ADD wx_account VARBINARY(64) NOT NULL DEFAULT '''' AFTER tenant_id, ADD PRIMARY KEY (tenant_id,wx_account,group_id,sender_id)');
PREPARE wx_stmt FROM @wx_sql;
EXECUTE wx_stmt;
DEALLOCATE PREPARE wx_stmt;
UPDATE wechat_salesman_bind SET auto_submit=0 WHERE wx_account='';
CREATE TABLE IF NOT EXISTS wechat_watch_group (
 tenant_id VARBINARY(191) NOT NULL, wx_account VARBINARY(64) NOT NULL, group_id VARBINARY(64) NOT NULL,
 group_name VARCHAR(128) NOT NULL, mode VARCHAR(10) NOT NULL, source VARCHAR(16) NOT NULL, last_receipt CHAR(64) DEFAULT NULL,
 PRIMARY KEY (tenant_id,wx_account,group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
