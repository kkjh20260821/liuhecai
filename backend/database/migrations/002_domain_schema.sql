-- Forward schema for normalized modules. Current demo API uses app_state only.
-- MySQL >= 8.0.16. Cross-row ledger balance must be checked in application transactions.

CREATE TABLE IF NOT EXISTS accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  login_name VARCHAR(191) NOT NULL UNIQUE, display_name VARCHAR(64) NOT NULL,
  password_hash VARCHAR(255) NOT NULL, parent_account_id BIGINT UNSIGNED NULL,
  account_type VARCHAR(32) NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
  auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL, deleted_at DATETIME(6) NULL,
  FOREIGN KEY (parent_account_id) REFERENCES accounts(id), INDEX (parent_account_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  session_hash BINARY(32) NOT NULL UNIQUE, device_label VARCHAR(128) NOT NULL,
  user_agent VARCHAR(512) NOT NULL, ip VARBINARY(16) NULL, auth_version BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL, last_active_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL, revoked_at DATETIME(6) NULL,
  FOREIGN KEY (account_id) REFERENCES accounts(id), INDEX (account_id,revoked_at,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS salespersons (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  linked_account_id BIGINT UNSIGNED NULL, name VARCHAR(64) NOT NULL, kind VARCHAR(32) NOT NULL,
  share_rate DECIMAL(7,4) NOT NULL DEFAULT 0, wechat_name VARCHAR(128) NOT NULL DEFAULT '',
  wechat_id VARCHAR(128) NOT NULL DEFAULT '', remark VARCHAR(500) NOT NULL DEFAULT '',
  record_self_message BOOLEAN NOT NULL DEFAULT FALSE, version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE', created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL, deleted_at DATETIME(6) NULL,
  CHECK (share_rate BETWEEN 0 AND 100), FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  FOREIGN KEY (linked_account_id) REFERENCES accounts(id), UNIQUE (owner_account_id,id), INDEX (owner_account_id,status,name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS play_definitions (
  code VARCHAR(40) PRIMARY KEY, group_code VARCHAR(24) NOT NULL, label VARCHAR(40) NOT NULL,
  selection_kind VARCHAR(24) NOT NULL, selection_size TINYINT UNSIGNED NOT NULL,
  supports_drag_head BOOLEAN NOT NULL, single_selection BOOLEAN NOT NULL,
  max_combinations INT UNSIGNED NOT NULL DEFAULT 5000, active BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS play_config_sets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  salesperson_id BIGINT UNSIGNED NULL, scope VARCHAR(32) NOT NULL, scope_key VARCHAR(100) NOT NULL,
  name VARCHAR(64) NOT NULL, version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  FOREIGN KEY (owner_account_id,salesperson_id) REFERENCES salespersons(owner_account_id,id),
  UNIQUE (owner_account_id,scope_key), UNIQUE (owner_account_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS play_configs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  config_set_id BIGINT UNSIGNED NOT NULL, play_code VARCHAR(40) NOT NULL, enabled BOOLEAN NOT NULL,
  odds_a DECIMAL(16,6) NOT NULL, odds_b DECIMAL(16,6) NULL,
  rebate_a DECIMAL(7,4) NOT NULL, rebate_b DECIMAL(7,4) NULL,
  FOREIGN KEY (owner_account_id,config_set_id) REFERENCES play_config_sets(owner_account_id,id),
  FOREIGN KEY (play_code) REFERENCES play_definitions(code), UNIQUE (owner_account_id,config_set_id,play_code),
  CHECK (odds_a >= 0 AND rebate_a BETWEEN 0 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS issues (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, lottery_code VARCHAR(24) NOT NULL,
  issue_number VARCHAR(32) NOT NULL, business_date DATE NOT NULL, open_at DATETIME(6) NOT NULL,
  close_at DATETIME(6) NULL, draw_at DATETIME(6) NULL, status VARCHAR(24) NOT NULL,
  result_version INT UNSIGNED NOT NULL DEFAULT 0, UNIQUE (lottery_code,issue_number), INDEX (lottery_code,draw_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS draw_results (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, issue_id BIGINT UNSIGNED NOT NULL,
  version INT UNSIGNED NOT NULL, regular_numbers JSON NOT NULL, special_number TINYINT UNSIGNED NOT NULL,
  attribute_version VARCHAR(64) NOT NULL, source_ref VARCHAR(255) NOT NULL, published_at DATETIME(6) NOT NULL,
  FOREIGN KEY (issue_id) REFERENCES issues(id), UNIQUE (issue_id,version), CHECK (special_number BETWEEN 1 AND 49)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_issue_settings (
  account_id BIGINT UNSIGNED NOT NULL, lottery_code VARCHAR(24) NOT NULL,
  daily_open_time TIME NOT NULL, version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (account_id,lottery_code), FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  salesperson_id BIGINT UNSIGNED NULL, issue_id BIGINT UNSIGNED NOT NULL,
  order_number VARCHAR(64) NOT NULL, mode VARCHAR(24) NOT NULL, raw_text LONGTEXT NULL,
  status VARCHAR(24) NOT NULL, total_amount DECIMAL(20,2) NOT NULL,
  rebate_amount DECIMAL(20,2) NULL, payout_amount DECIMAL(20,2) NULL, settlement_amount DECIMAL(20,2) NULL,
  config_snapshot JSON NOT NULL, ruleset_version VARCHAR(64) NOT NULL, attribute_version VARCHAR(64) NOT NULL,
  submitted_at DATETIME(6) NOT NULL, settled_at DATETIME(6) NULL, deleted_at DATETIME(6) NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id), FOREIGN KEY (issue_id) REFERENCES issues(id),
  FOREIGN KEY (owner_account_id,salesperson_id) REFERENCES salespersons(owner_account_id,id),
  UNIQUE (owner_account_id,order_number), UNIQUE (owner_account_id,id),
  INDEX (owner_account_id,issue_id,salesperson_id,submitted_at), CHECK (total_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL, line_no INT UNSIGNED NOT NULL, play_code VARCHAR(40) NOT NULL,
  selection JSON NOT NULL, selection_key VARCHAR(255) NOT NULL, combination_count INT UNSIGNED NOT NULL,
  stake_per_unit DECIMAL(20,2) NOT NULL, gross_amount DECIMAL(20,2) NOT NULL,
  config_snapshot JSON NOT NULL, status VARCHAR(24) NOT NULL,
  FOREIGN KEY (owner_account_id,order_id) REFERENCES orders(owner_account_id,id),
  FOREIGN KEY (play_code) REFERENCES play_definitions(code), UNIQUE (owner_account_id,order_id,line_no),
  CHECK (combination_count BETWEEN 1 AND 5000 AND stake_per_unit > 0 AND gross_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS submission_receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  request_key VARCHAR(100) NOT NULL, payload_hash BINARY(32) NOT NULL, status VARCHAR(24) NOT NULL,
  order_ids JSON NOT NULL, response_data JSON NOT NULL, created_at DATETIME(6) NOT NULL, expires_at DATETIME(6) NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id), UNIQUE (owner_account_id,request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feedback_tickets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  assigned_admin_id BIGINT UNSIGNED NULL, category VARCHAR(32) NOT NULL, title VARCHAR(60) NOT NULL,
  body VARCHAR(1200) NOT NULL, status VARCHAR(24) NOT NULL, latest_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL, archived_at DATETIME(6) NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id), FOREIGN KEY (assigned_admin_id) REFERENCES accounts(id),
  INDEX (owner_account_id,status,updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feedback_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ticket_id BIGINT UNSIGNED NOT NULL,
  author_account_id BIGINT UNSIGNED NOT NULL, body VARCHAR(1200) NOT NULL,
  sequence_no INT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (ticket_id) REFERENCES feedback_tickets(id), FOREIGN KEY (author_account_id) REFERENCES accounts(id),
  UNIQUE (ticket_id,sequence_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  public_device_id VARCHAR(64) NOT NULL UNIQUE, platform VARCHAR(32) NOT NULL,
  credential_hash BINARY(32) NULL, label VARCHAR(128) NOT NULL, last_seen_at DATETIME(6) NULL,
  revoked_at DATETIME(6) NULL, FOREIGN KEY (owner_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, code VARCHAR(40) NOT NULL,
  version INT UNSIGNED NOT NULL, name VARCHAR(64) NOT NULL, price DECIMAL(20,2) NOT NULL,
  service_days INT UNSIGNED NOT NULL, benefits JSON NOT NULL, enabled BOOLEAN NOT NULL,
  UNIQUE (code,version), CHECK (price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  plan_id BIGINT UNSIGNED NOT NULL, state VARCHAR(24) NOT NULL, start_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL, version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  FOREIGN KEY (account_id) REFERENCES accounts(id), FOREIGN KEY (plan_id) REFERENCES plans(id), INDEX (account_id,state,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invitations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, inviter_account_id BIGINT UNSIGNED NOT NULL,
  invited_account_id BIGINT UNSIGNED NOT NULL UNIQUE, trial_slot_used BOOLEAN NOT NULL DEFAULT FALSE,
  created_at DATETIME(6) NOT NULL, FOREIGN KEY (inviter_account_id) REFERENCES accounts(id),
  FOREIGN KEY (invited_account_id) REFERENCES accounts(id), CHECK (inviter_account_id <> invited_account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wallets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL, available_balance DECIMAL(20,2) NOT NULL DEFAULT 0,
  frozen_balance DECIMAL(20,2) NOT NULL DEFAULT 0, version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  FOREIGN KEY (account_id) REFERENCES accounts(id), UNIQUE (account_id,currency),
  CHECK (available_balance >= 0 AND frozen_balance >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ledger_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, reference_type VARCHAR(40) NOT NULL,
  reference_id VARCHAR(100) NOT NULL, idempotency_key VARCHAR(191) NOT NULL UNIQUE,
  currency CHAR(3) NOT NULL, status VARCHAR(24) NOT NULL, reversal_of_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NOT NULL, posted_at DATETIME(6) NOT NULL,
  FOREIGN KEY (reversal_of_id) REFERENCES ledger_transactions(id), FOREIGN KEY (created_by) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ledger_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, transaction_id BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL, direction ENUM('DEBIT','CREDIT') NOT NULL,
  amount DECIMAL(20,2) NOT NULL, balance_after DECIMAL(20,2) NOT NULL, category VARCHAR(40) NOT NULL,
  posted_at DATETIME(6) NOT NULL, FOREIGN KEY (transaction_id) REFERENCES ledger_transactions(id),
  FOREIGN KEY (wallet_id) REFERENCES wallets(id), INDEX (wallet_id,id), CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor_id BIGINT UNSIGNED NULL,
  owner_account_id BIGINT UNSIGNED NULL, action VARCHAR(100) NOT NULL, entity_type VARCHAR(64) NOT NULL,
  entity_id VARCHAR(100) NOT NULL, request_id VARCHAR(100) NULL, metadata JSON NOT NULL,
  created_at DATETIME(6) NOT NULL, FOREIGN KEY (actor_id) REFERENCES accounts(id),
  INDEX (owner_account_id,created_at), INDEX (actor_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

