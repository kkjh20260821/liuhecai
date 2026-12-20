-- Normalized design; runtime review transactions still use app_state.
CREATE TABLE IF NOT EXISTS order_revisions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  target_order_id BIGINT UNSIGNED NOT NULL,
  revision_key VARCHAR(100) NOT NULL,
  operation VARCHAR(32) NOT NULL,
  before_orders JSON NOT NULL,
  after_orders JSON NOT NULL,
  trace_result JSON NOT NULL,
  trace_check CHAR(64) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  UNIQUE (owner_account_id,revision_key),
  UNIQUE (owner_account_id,id),
  INDEX (owner_account_id,target_order_id,created_at),
  FOREIGN KEY (owner_account_id,target_order_id) REFERENCES orders(owner_account_id,id),
  CHECK (operation IN ('text-review','reparse','reparse-source','save-modification'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_text_reviews (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL,
  revision_id BIGINT UNSIGNED NOT NULL,
  original_text MEDIUMTEXT NOT NULL,
  range_start INT UNSIGNED NOT NULL COMMENT 'UTF-16 code units, inclusive',
  range_end INT UNSIGNED NOT NULL COMMENT 'UTF-16 code units, exclusive',
  annotation_text TEXT NOT NULL,
  ruleset_version VARCHAR(100) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  UNIQUE (owner_account_id,order_id,revision_id,range_start,range_end),
  FOREIGN KEY (owner_account_id,order_id) REFERENCES orders(owner_account_id,id),
  FOREIGN KEY (owner_account_id,revision_id) REFERENCES order_revisions(owner_account_id,id),
  CHECK (range_start < range_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_review_receipts (
  owner_account_id BIGINT UNSIGNED NOT NULL,
  target_order_id BIGINT UNSIGNED NOT NULL,
  request_key VARCHAR(100) NOT NULL,
  payload_sha256 BINARY(32) NOT NULL,
  response_payload JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (owner_account_id,target_order_id,request_key),
  FOREIGN KEY (owner_account_id,target_order_id) REFERENCES orders(owner_account_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
