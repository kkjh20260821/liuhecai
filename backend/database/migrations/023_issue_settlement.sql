-- Local reference settlement operation and result projection. Does not debit subscription wallets.
CREATE TABLE IF NOT EXISTS local_settlement_policies (
 lottery_code VARCHAR(16) PRIMARY KEY, revision INT UNSIGNED NOT NULL, policy_json JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS local_settlement_operations (
 operation_id VARCHAR(64) PRIMARY KEY, lottery_code VARCHAR(16) NOT NULL, issue_number VARCHAR(32) NOT NULL,
 generation INT UNSIGNED NOT NULL, action VARCHAR(16) NOT NULL, status VARCHAR(24) NOT NULL,
 completed INT UNSIGNED NOT NULL, total INT UNSIGNED NOT NULL, payload JSON NOT NULL,
 INDEX(lottery_code,issue_number,generation), CHECK(completed<=total)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS local_settlement_order_results (
 operation_id VARCHAR(64) NOT NULL, owner_public_id VARCHAR(128) NOT NULL, order_public_id VARCHAR(64) NOT NULL,
 stake_amount DECIMAL(20,2) NOT NULL, payout_amount DECIMAL(20,2) NOT NULL, rebate_amount DECIMAL(20,2) NOT NULL,
 player_net DECIMAL(20,2) NOT NULL, operator_net DECIMAL(20,2) NOT NULL, allocated_share DECIMAL(20,2) NOT NULL, retained_amount DECIMAL(20,2) NOT NULL,
 before_order JSON NOT NULL, after_hash CHAR(64) NOT NULL, result_json JSON NOT NULL,
 PRIMARY KEY(operation_id,owner_public_id,order_public_id),
 FOREIGN KEY(operation_id) REFERENCES local_settlement_operations(operation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS local_settlement_account_totals (
 operation_id VARCHAR(64) NOT NULL, owner_public_id VARCHAR(128) NOT NULL, totals_json JSON NOT NULL,
 PRIMARY KEY(operation_id,owner_public_id), FOREIGN KEY(operation_id) REFERENCES local_settlement_operations(operation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
