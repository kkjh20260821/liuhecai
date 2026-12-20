-- Normalized target schema. Runtime exports currently use the app_state transaction.
CREATE TABLE IF NOT EXISTS order_exports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  export_key VARCHAR(100) NOT NULL,
  export_type ENUM('TABLE','IMAGE') NOT NULL,
  order_snapshot JSON NOT NULL,
  newly_counted INT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL,
  UNIQUE(owner_account_id,export_key), UNIQUE(owner_account_id,id),
  FOREIGN KEY(owner_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_export_usage (
  owner_account_id BIGINT UNSIGNED NOT NULL,
  lottery_code VARCHAR(16) NOT NULL,
  issue_number CHAR(7) NOT NULL,
  order_key VARCHAR(100) NOT NULL,
  first_export_id BIGINT UNSIGNED NOT NULL,
  exported_at DATETIME(6) NOT NULL,
  PRIMARY KEY(owner_account_id,lottery_code,issue_number,order_key),
  FOREIGN KEY(owner_account_id,first_export_id) REFERENCES order_exports(owner_account_id,id),
  CHECK(lottery_code IN ('MACAU','HONGKONG')),
  CHECK(issue_number REGEXP '^[0-9]{7}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_export_receipts (
  owner_account_id BIGINT UNSIGNED NOT NULL,
  request_key VARCHAR(100) NOT NULL,
  export_id BIGINT UNSIGNED NOT NULL,
  payload_sha256 BINARY(32) NOT NULL,
  response_payload JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY(owner_account_id,request_key),
  FOREIGN KEY(owner_account_id,export_id) REFERENCES order_exports(owner_account_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
