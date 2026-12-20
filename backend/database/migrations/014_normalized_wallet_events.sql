CREATE TABLE IF NOT EXISTS normalized_wallet_events (
  event_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  owner_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  transaction_id BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL,
  event_type VARCHAR(40) NOT NULL,
  amount DECIMAL(20,2) NOT NULL,
  balance_before DECIMAL(20,2) NOT NULL,
  balance_after DECIMAL(20,2) NOT NULL,
  reference_id VARCHAR(100) NOT NULL,
  description VARCHAR(500) NOT NULL,
  posted_at DATETIME(6) NOT NULL,
  FOREIGN KEY (owner_public_id) REFERENCES runtime_account_links(public_id),
  FOREIGN KEY (transaction_id) REFERENCES ledger_transactions(id),
  FOREIGN KEY (wallet_id) REFERENCES wallets(id),
  UNIQUE (transaction_id,wallet_id,event_type),
  INDEX (owner_public_id,posted_at,event_public_id),
  CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
