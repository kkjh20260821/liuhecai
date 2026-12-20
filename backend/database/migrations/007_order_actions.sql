-- Normalized target design. Runtime action transactions currently use app_state.
CREATE TABLE IF NOT EXISTS order_actions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  action_key VARCHAR(100) NOT NULL,
  operation VARCHAR(32) NOT NULL,
  before_orders JSON NOT NULL,
  after_orders JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  UNIQUE (owner_account_id,action_key),
  UNIQUE (owner_account_id,id),
  INDEX (owner_account_id,created_at),
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  CHECK (operation IN ('delete-selected','delete-current','delete-item','insert-after'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_action_receipts (
  owner_account_id BIGINT UNSIGNED NOT NULL,
  action_id BIGINT UNSIGNED NOT NULL,
  operation VARCHAR(32) NOT NULL,
  request_key VARCHAR(100) NOT NULL,
  payload_sha256 BINARY(32) NOT NULL,
  response_payload JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (owner_account_id,operation,request_key),
  FOREIGN KEY (owner_account_id,action_id) REFERENCES order_actions(owner_account_id,id),
  CHECK (operation IN ('delete-selected','delete-current','delete-item','insert-after'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
