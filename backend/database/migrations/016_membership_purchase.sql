-- Immutable local wallet membership purchase projection (incremental only).
CREATE TABLE IF NOT EXISTS membership_plan_snapshots (
  snapshot_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  content_hash CHAR(64) CHARACTER SET ascii NOT NULL,
  catalog_version VARCHAR(100) NOT NULL, plan_code VARCHAR(40) NOT NULL, plan_revision BIGINT UNSIGNED NOT NULL,
  plan_name VARCHAR(64) NOT NULL, price DECIMAL(20,2) NOT NULL, duration_days SMALLINT UNSIGNED NOT NULL,
  active BOOLEAN NOT NULL, sort_order INT NOT NULL, ranking_limit BIGINT UNSIGNED NOT NULL,
  permissions JSON NOT NULL, source_mode VARCHAR(32) NOT NULL, observed_at DATETIME(6) NULL, created_at DATETIME(6) NOT NULL,
  UNIQUE(content_hash), CHECK(price>=0), CHECK(duration_days BETWEEN 1 AND 366), CHECK(ranking_limit>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_purchases (
  purchase_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, quote_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payer_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, beneficiary_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  snapshot_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, binding_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  action VARCHAR(16) NOT NULL, plan_price DECIMAL(20,2) NOT NULL, credit_amount DECIMAL(20,2) NOT NULL,
  payment_amount DECIMAL(20,2) NOT NULL, reward_amount DECIMAL(20,2) NOT NULL, net_cost DECIMAL(20,2) NOT NULL,
  status VARCHAR(16) NOT NULL, origin VARCHAR(40) NOT NULL, response_payload JSON NOT NULL, committed_at DATETIME(6) NOT NULL,
  UNIQUE(quote_id), FOREIGN KEY(snapshot_id) REFERENCES membership_plan_snapshots(snapshot_id),
  FOREIGN KEY(payer_public_id) REFERENCES runtime_account_links(public_id), FOREIGN KEY(beneficiary_public_id) REFERENCES runtime_account_links(public_id),
  CHECK(action IN ('RENEWAL','UPGRADE')), CHECK(status='SUCCESS'), CHECK(plan_price>=0 AND credit_amount>=0 AND payment_amount>=0 AND reward_amount>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_bindings (
  binding_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, account_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_type VARCHAR(24) NOT NULL, source_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, snapshot_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  quoted_at DATETIME(6) NOT NULL, effective_at DATETIME(6) NOT NULL, expires_at_at_commit DATETIME(6) NOT NULL,
  membership_revision BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL,
  FOREIGN KEY(account_public_id) REFERENCES runtime_account_links(public_id), FOREIGN KEY(snapshot_id) REFERENCES membership_plan_snapshots(snapshot_id),
  CHECK(source_type IN ('USER_PURCHASE','ADMIN_MEMBERSHIP'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_cost_coverage (
  segment_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, account_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  binding_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, status VARCHAR(16) NOT NULL, components JSON NOT NULL,
  total_cents BIGINT UNSIGNED NOT NULL, start_at DATETIME(6) NOT NULL, expires_at DATETIME(6) NOT NULL,
  financial_only BOOLEAN NOT NULL DEFAULT TRUE, created_at DATETIME(6) NOT NULL,
  FOREIGN KEY(account_public_id) REFERENCES runtime_account_links(public_id), FOREIGN KEY(binding_id) REFERENCES membership_bindings(binding_id),
  CHECK(status IN ('ACTIVE','SUPERSEDED')), CHECK(financial_only=TRUE), CHECK(expires_at>start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_coverage_events (
  event_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, account_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  segment_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, event_type VARCHAR(40) NOT NULL,
  purchase_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, reason VARCHAR(100) NOT NULL, created_at DATETIME(6) NOT NULL,
  FOREIGN KEY(account_public_id) REFERENCES runtime_account_links(public_id), FOREIGN KEY(segment_id) REFERENCES membership_cost_coverage(segment_id),
  CHECK(event_type IN ('CARRIED_AS_CREDIT','ADMIN_REPLACEMENT_NO_CREDIT'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_purchase_intents (
  quote_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, payer_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  beneficiary_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, request_id_hash BINARY(32) NOT NULL, terms JSON NOT NULL,
  quoted_at DATETIME(6) NOT NULL, valid_until DATETIME(6) NOT NULL, consumed_purchase_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at DATETIME(6) NOT NULL, UNIQUE(payer_public_id,request_id_hash), FOREIGN KEY(payer_public_id) REFERENCES runtime_account_links(public_id),
  FOREIGN KEY(beneficiary_public_id) REFERENCES runtime_account_links(public_id), CHECK(valid_until>quoted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_purchase_receipts (
  payer_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, request_id_hash BINARY(32) NOT NULL, quote_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  purchase_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NULL, response_payload JSON NOT NULL, created_at DATETIME(6) NOT NULL,
  PRIMARY KEY(payer_public_id,request_id_hash), FOREIGN KEY(payer_public_id) REFERENCES runtime_account_links(public_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS membership_purchase_projection_state (
  id TINYINT UNSIGNED PRIMARY KEY, last_root_revision BIGINT UNSIGNED NOT NULL DEFAULT 0, ready_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS wallet_adjustment_offsets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, event_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  reference_id VARCHAR(100) NOT NULL, adjustment_kind VARCHAR(24) NOT NULL, amount DECIMAL(20,2) NOT NULL,
  reason VARCHAR(500) NOT NULL, created_at DATETIME(6) NOT NULL, CHECK(amount>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS wallet_event_metadata (
  event_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  origin VARCHAR(40) NOT NULL, direction ENUM('DEBIT','CREDIT') NOT NULL,
  FOREIGN KEY(event_public_id) REFERENCES normalized_wallet_events(event_public_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
