-- Normalized target design. Current task API uses the atomic app_state store.
CREATE TABLE IF NOT EXISTS quick_tasks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  salesperson_id BIGINT UNSIGNED NULL,
  task_key VARCHAR(100) NOT NULL,
  source_batch_id VARCHAR(100) NULL,
  status VARCHAR(24) NOT NULL,
  raw_text MEDIUMTEXT NOT NULL,
  request_payload JSON NOT NULL,
  payload_sha256 BINARY(32) NOT NULL,
  preview_check CHAR(64) NULL,
  parser_version VARCHAR(100) NOT NULL,
  preview_result JSON NULL,
  transition_history JSON NOT NULL,
  bet_count INT UNSIGNED NULL,
  total_amount DECIMAL(20,2) NULL,
  error_code VARCHAR(100) NULL,
  error_message TEXT NULL,
  created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  UNIQUE (owner_account_id,task_key),
  INDEX (status,created_at),
  INDEX (owner_account_id,salesperson_id,created_at),
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  FOREIGN KEY (salesperson_id) REFERENCES salespersons(id),
  CHECK (status IN ('PENDING','PROCESSING','PREVIEW','SUCCESS','FAILED','CANCELLED')),
  CHECK (bet_count IS NULL OR bet_count BETWEEN 1 AND 5000),
  CHECK (total_amount IS NULL OR total_amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quick_task_orders (
  task_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  group_order INT UNSIGNED NOT NULL,
  PRIMARY KEY (task_id,order_id),
  UNIQUE (order_id),
  UNIQUE (task_id,group_order),
  FOREIGN KEY (task_id) REFERENCES quick_tasks(id),
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
