-- Forward additions after 009: preserve targeted recipient display identities and minimal deletion audit.
CREATE TABLE IF NOT EXISTS announcement_recipient_snapshots (
  announcement_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
  username VARCHAR(191) NOT NULL, display_name VARCHAR(128) NOT NULL,
  membership_status VARCHAR(16) NOT NULL DEFAULT '',
  PRIMARY KEY (announcement_id,account_id),
  FOREIGN KEY (announcement_id,account_id) REFERENCES announcement_recipients(announcement_id,account_id) ON DELETE CASCADE,
  CHECK (membership_status IN ('','TRIAL','PAID','EXPIRED'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcement_audit (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_public_id VARCHAR(32) NOT NULL, actor_account_id BIGINT UNSIGNED NOT NULL,
  operation VARCHAR(12) NOT NULL, created_at DATETIME(6) NOT NULL,
  FOREIGN KEY (actor_account_id) REFERENCES accounts(id), INDEX (target_public_id,id),
  CHECK (operation IN ('SAVE','PUBLISH','WITHDRAW','DELETE'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
