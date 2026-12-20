CREATE TABLE IF NOT EXISTS wechat_salesperson_watch (
 tenant_id VARBINARY(191) NOT NULL, wx_account VARBINARY(64) NOT NULL, salesperson_id VARBINARY(64) NOT NULL,
 group_id VARBINARY(64) NULL, group_name VARCHAR(128) NOT NULL, match_status VARCHAR(16) NOT NULL,
 mode VARCHAR(10) NOT NULL, started_at BIGINT NULL, auto_submit TINYINT NOT NULL DEFAULT 0,
 auto_since BIGINT NULL, revision BIGINT NOT NULL, generation CHAR(32) NOT NULL,
 PRIMARY KEY (tenant_id,wx_account,salesperson_id), INDEX room_lookup (tenant_id,wx_account,group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
