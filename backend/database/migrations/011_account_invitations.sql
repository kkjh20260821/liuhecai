-- Target schema only; runtime continues to transact through app_state.
CREATE TABLE IF NOT EXISTS account_profiles (
  account_id BIGINT UNSIGNED PRIMARY KEY,
  public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  organization_depth SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  membership_status VARCHAR(16) NOT NULL DEFAULT 'TRIAL',
  expires_at DATETIME(6) NULL,
  reward_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
  revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
  roles JSON NOT NULL, permissions JSON NOT NULL, remark VARCHAR(500) NOT NULL DEFAULT '',
  FOREIGN KEY (account_id) REFERENCES accounts(id),
  CHECK (membership_status IN ('DEMO','TRIAL','PAID')),
  CHECK (reward_rate BETWEEN 0 AND 100), CHECK (revision > 0),
  CHECK (JSON_TYPE(roles) = 'ARRAY' AND JSON_TYPE(permissions) = 'ARRAY')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invite_account_drafts (
  draft_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  reserved_login VARCHAR(191) NOT NULL UNIQUE,
  expires_at DATETIME(6) NOT NULL, created_at DATETIME(6) NOT NULL,
  consumed_at DATETIME(6) NULL, invited_account_id BIGINT UNSIGNED NULL UNIQUE,
  request_hash BINARY(32) NULL, password_proof VARCHAR(255) NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  FOREIGN KEY (invited_account_id) REFERENCES accounts(id),
  INDEX (owner_account_id,consumed_at,expires_at),
  CHECK (expires_at > created_at),
  CHECK ((consumed_at IS NULL AND invited_account_id IS NULL AND request_hash IS NULL AND password_proof IS NULL)
      OR (consumed_at IS NOT NULL AND invited_account_id IS NOT NULL AND request_hash IS NOT NULL AND password_proof IS NOT NULL)),
  CHECK (invited_account_id IS NULL OR owner_account_id <> invited_account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
