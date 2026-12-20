-- Runtime identity bridge and normalized billing projections.
-- The JSON state remains the source of truth for JSON mode; MySQL mode mirrors
-- the same mutation inside the app_state transaction so the normalized tables
-- are queryable without weakening account isolation or idempotency.
CREATE TABLE IF NOT EXISTS runtime_account_links (
  public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  account_id BIGINT UNSIGNED NOT NULL UNIQUE,
  created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS runtime_subscription_links (
  public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  subscription_id BIGINT UNSIGNED NOT NULL UNIQUE,
  owner_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (subscription_id) REFERENCES subscriptions(id),
  FOREIGN KEY (owner_public_id) REFERENCES runtime_account_links(public_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  request_hash BINARY(32) NOT NULL,
  response_payload JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  UNIQUE (owner_account_id,request_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS reward_accruals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  source_reference VARCHAR(100) NOT NULL,
  ledger_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  amount DECIMAL(20,2) NOT NULL,
  rate_percent DECIMAL(7,4) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (owner_account_id) REFERENCES accounts(id),
  UNIQUE (owner_account_id,ledger_public_id),
  CHECK (amount > 0 AND rate_percent BETWEEN 0 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

