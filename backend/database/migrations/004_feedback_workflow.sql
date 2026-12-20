-- Normalized target design; current API persists feedback metadata in app_state.
-- These additions keep the already-applied 002 migration unchanged.
CREATE TABLE IF NOT EXISTS feedback_ticket_metadata (
  ticket_id BIGINT UNSIGNED PRIMARY KEY,
  public_id VARCHAR(64) NOT NULL UNIQUE,
  organization_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  deleted_at DATETIME(6) NULL,
  FOREIGN KEY (ticket_id) REFERENCES feedback_tickets(id),
  CHECK (organization_version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feedback_message_metadata (
  message_id BIGINT UNSIGNED PRIMARY KEY,
  public_id VARCHAR(64) NOT NULL UNIQUE,
  kind VARCHAR(24) NOT NULL,
  side VARCHAR(8) NOT NULL,
  actor_name VARCHAR(128) NOT NULL,
  FOREIGN KEY (message_id) REFERENCES feedback_messages(id),
  CHECK (kind IN ('MESSAGE','PROCESSED','START','RESOLVE','REOPEN','ADMIN_CLOSE','ADMIN_REOPEN')),
  CHECK (side IN ('USER','ADMIN'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feedback_reads (
  ticket_id BIGINT UNSIGNED NOT NULL,
  reader_account_id BIGINT UNSIGNED NOT NULL,
  reader_side VARCHAR(8) NOT NULL,
  read_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (ticket_id,reader_account_id,reader_side),
  FOREIGN KEY (ticket_id) REFERENCES feedback_tickets(id),
  FOREIGN KEY (reader_account_id) REFERENCES accounts(id),
  CHECK (reader_side IN ('USER','ADMIN'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feedback_attachments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(32) NOT NULL UNIQUE,
  message_id BIGINT UNSIGNED NOT NULL,
  file_name VARCHAR(160) NOT NULL,
  content_type VARCHAR(32) NOT NULL,
  storage_key CHAR(32) NOT NULL UNIQUE,
  byte_size INT UNSIGNED NOT NULL,
  content_sha256 BINARY(32) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (message_id) REFERENCES feedback_messages(id),
  CHECK (byte_size BETWEEN 1 AND 5242880),
  CHECK (content_type IN ('image/png','image/jpeg','image/webp'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS feedback_request_receipts (
  actor_account_id BIGINT UNSIGNED NOT NULL,
  actor_side VARCHAR(8) NOT NULL,
  request_id VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
  payload_sha256 BINARY(32) NOT NULL,
  operation VARCHAR(128) NOT NULL,
  result JSON NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (actor_account_id,actor_side,request_id),
  FOREIGN KEY (actor_account_id) REFERENCES accounts(id),
  CHECK (actor_side IN ('USER','ADMIN'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
