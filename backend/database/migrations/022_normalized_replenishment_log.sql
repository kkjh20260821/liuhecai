CREATE TABLE IF NOT EXISTS tema_replenishments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  issue_id BIGINT UNSIGNED NOT NULL,
  public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation_type ENUM('AVERAGE','NUMBERS') NOT NULL,
  operation_value DECIMAL(11,2) NOT NULL,
  odds DECIMAL(8,3) NOT NULL,
  total_amount DECIMAL(11,2) NOT NULL,
  number_count TINYINT UNSIGNED NOT NULL,
  numbers_json JSON NOT NULL,
  number_amounts_json JSON NOT NULL,
  view_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  request_payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_payload JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  UNIQUE KEY uq_tema_replenishment_public_id (owner_account_id,public_id),
  UNIQUE KEY uq_tema_replenishment_request_id (owner_account_id,request_id),
  UNIQUE KEY uq_tema_replenishment_owner_id (owner_account_id,id),
  KEY ix_tema_replenishment_issue (owner_account_id,issue_id,created_at),
  CONSTRAINT fk_tema_replenishment_owner FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_tema_replenishment_issue FOREIGN KEY (issue_id) REFERENCES issues(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tema_replenishment_items (
  replenishment_id BIGINT UNSIGNED NOT NULL,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  line_no TINYINT UNSIGNED NOT NULL,
  number_value TINYINT UNSIGNED NOT NULL,
  amount DECIMAL(11,2) NOT NULL,
  PRIMARY KEY (replenishment_id,line_no),
  UNIQUE KEY uq_tema_replenishment_number (replenishment_id,number_value),
  CONSTRAINT fk_tema_replenishment_item_owner FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_tema_replenishment_item_parent FOREIGN KEY (owner_account_id,replenishment_id)
    REFERENCES tema_replenishments(owner_account_id,id) ON DELETE CASCADE,
  CONSTRAINT chk_tema_replenishment_number CHECK (number_value BETWEEN 1 AND 49),
  CONSTRAINT chk_tema_replenishment_item_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
