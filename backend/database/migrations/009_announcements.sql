-- Normalized target design. Runtime currently commits announcement data in app_state.
CREATE TABLE IF NOT EXISTS announcements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id VARCHAR(32) NOT NULL UNIQUE,
  author_account_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(100) NOT NULL, body MEDIUMTEXT NOT NULL,
  kind VARCHAR(16) NOT NULL, state VARCHAR(16) NOT NULL,
  audience VARCHAR(16) NOT NULL, reminder VARCHAR(8) NOT NULL,
  filter_status VARCHAR(16) NULL, filter_parent_account_id BIGINT UNSIGNED NULL,
  revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
  starts_at DATETIME(6) NOT NULL, ends_at DATETIME(6) NULL,
  published_at DATETIME(6) NULL, withdrawn_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
  FOREIGN KEY (author_account_id) REFERENCES accounts(id),
  FOREIGN KEY (filter_parent_account_id) REFERENCES accounts(id),
  INDEX (state,starts_at,ends_at),
  CHECK (kind IN ('NORMAL','IMPORTANT','MAINTENANCE')),
  CHECK (state IN ('DRAFT','PUBLISHED','WITHDRAWN')),
  CHECK (audience IN ('ALL','SELECTED','FILTER')),
  CHECK (reminder IN ('ONCE','LOGIN')),
  CHECK (revision >= 1), CHECK (ends_at IS NULL OR ends_at > starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcement_recipients (
  announcement_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (announcement_id,account_id),
  FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
  FOREIGN KEY (account_id) REFERENCES accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcement_reads (
  announcement_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
  first_shown_at DATETIME(6) NULL, last_shown_at DATETIME(6) NULL, read_at DATETIME(6) NULL,
  session_acknowledgments JSON NOT NULL,
  PRIMARY KEY (announcement_id,account_id),
  FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
  FOREIGN KEY (account_id) REFERENCES accounts(id),
  CHECK (first_shown_at IS NULL OR last_shown_at >= first_shown_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcement_images (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, public_id VARCHAR(32) NOT NULL UNIQUE,
  announcement_id BIGINT UNSIGNED NOT NULL, position SMALLINT UNSIGNED NOT NULL,
  file_name VARCHAR(160) NOT NULL, content_type VARCHAR(32) NOT NULL,
  byte_size INT UNSIGNED NOT NULL, content_sha256 BINARY(32) NOT NULL, image_bytes MEDIUMBLOB NOT NULL,
  FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE,
  UNIQUE (announcement_id,position), CHECK (position BETWEEN 0 AND 5),
  CHECK (byte_size BETWEEN 1 AND 5242880), CHECK (content_type IN ('image/png','image/jpeg'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A deletion leaves only a content-free result; save/publish receipts are removed in that transaction.
CREATE TABLE IF NOT EXISTS announcement_request_receipts (
  actor_account_id BIGINT UNSIGNED NOT NULL, request_key VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
  target_public_id VARCHAR(32) NOT NULL, operation VARCHAR(12) NOT NULL,
  payload_sha256 BINARY(32) NOT NULL, response_payload JSON NOT NULL, created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (actor_account_id,request_key), INDEX (target_public_id),
  FOREIGN KEY (actor_account_id) REFERENCES accounts(id),
  CHECK (operation IN ('SAVE','PUBLISH','WITHDRAW','DELETE'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
