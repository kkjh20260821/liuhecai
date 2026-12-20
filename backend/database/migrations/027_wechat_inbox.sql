CREATE TABLE IF NOT EXISTS wechat_inbox (
    tenant_id VARBINARY(191) NOT NULL,
    receipt_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    wx_account VARBINARY(64) NOT NULL,
    group_id VARBINARY(64) NOT NULL,
    msg_id VARBINARY(20) NOT NULL,
    sender_id VARBINARY(64) NOT NULL,
    status VARCHAR(16) NOT NULL,
    order_ids JSON NOT NULL,
    payload JSON NOT NULL,
    PRIMARY KEY (tenant_id, receipt_id),
    UNIQUE KEY uk_inbox_idempotent (tenant_id, wx_account, group_id, msg_id),
    KEY idx_group_sender (tenant_id, group_id, sender_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS wechat_salesman_bind (
    tenant_id VARBINARY(191) NOT NULL,
    group_id VARBINARY(64) NOT NULL,
    sender_id VARBINARY(64) NOT NULL,
    salesperson_id VARBINARY(64) NOT NULL,
    enabled TINYINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    PRIMARY KEY (tenant_id, group_id, sender_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
