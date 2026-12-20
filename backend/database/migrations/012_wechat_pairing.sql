-- Normalized target for the JSON pairing contract; runtime remains app_state/JSON until repository cutover.
CREATE TABLE IF NOT EXISTS client_devices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_account_id BIGINT UNSIGNED NOT NULL,
  public_device_id VARCHAR(128) NOT NULL UNIQUE, platform VARCHAR(24) NOT NULL,
  label VARCHAR(128) NOT NULL, app_version VARCHAR(64) NULL, credential_hash BINARY(32) NULL,
  status VARCHAR(24) NOT NULL, last_seen_at DATETIME(6) NULL, revoked_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL, FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  INDEX (owner_account_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pairing_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, pairing_id VARCHAR(64) NOT NULL UNIQUE,
  owner_account_id BIGINT UNSIGNED NOT NULL, device_id BIGINT UNSIGNED NOT NULL,
  token_hash BINARY(32) NOT NULL, state VARCHAR(24) NOT NULL,
  expires_at DATETIME(6) NOT NULL, approved_by BIGINT UNSIGNED NULL,
  approved_at DATETIME(6) NULL, consumed_at DATETIME(6) NULL, created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id), FOREIGN KEY (device_id) REFERENCES client_devices(id),
  FOREIGN KEY (approved_by) REFERENCES accounts(id), INDEX (device_id,state,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
