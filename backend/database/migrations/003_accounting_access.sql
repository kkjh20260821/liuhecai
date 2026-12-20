-- Normalized target schema. Runtime still persists these entities in app_state.
-- Application validates scopes against OVERVIEW / MEMBERS / PAYMENTS.
CREATE TABLE IF NOT EXISTS accounting_grants (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id VARCHAR(64) NOT NULL UNIQUE,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  ledger_key VARCHAR(64) NOT NULL,
  code_hash BINARY(32) NOT NULL UNIQUE,
  code_hint CHAR(19) NOT NULL,
  scopes JSON NOT NULL,
  starts_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  revoked_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL,
  last_used_at DATETIME(6) NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  INDEX (owner_account_id,created_at),
  INDEX (expires_at,revoked_at),
  CHECK (expires_at > starts_at),
  CHECK (JSON_TYPE(scopes) = 'ARRAY' AND JSON_LENGTH(scopes) BETWEEN 1 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS accounting_guest_sessions (
  session_hash BINARY(32) PRIMARY KEY,
  grant_id BIGINT UNSIGNED NOT NULL,
  scopes JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  revoked_at DATETIME(6) NULL,
  FOREIGN KEY (grant_id) REFERENCES accounting_grants(id),
  INDEX (grant_id,revoked_at,expires_at),
  CHECK (expires_at > created_at),
  CHECK (JSON_TYPE(scopes) = 'ARRAY' AND JSON_LENGTH(scopes) BETWEEN 1 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
