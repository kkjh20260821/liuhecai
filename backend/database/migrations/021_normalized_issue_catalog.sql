-- Preserve source-visible draw metadata and the exact catalog membership/current pointer.
SET @has_winning_metadata = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema=DATABASE() AND table_name='draw_results' AND column_name='winning_metadata'
);
SET @winning_metadata_ddl = IF(@has_winning_metadata=0,
  'ALTER TABLE draw_results ADD COLUMN winning_metadata JSON NULL AFTER regular_numbers',
  'SELECT 1');
PREPARE winning_metadata_stmt FROM @winning_metadata_ddl;
EXECUTE winning_metadata_stmt;
DEALLOCATE PREPARE winning_metadata_stmt;

CREATE TABLE IF NOT EXISTS runtime_issue_catalog_state (
  lottery_code VARCHAR(24) PRIMARY KEY,
  current_issue_number VARCHAR(32) NOT NULL,
  draw_time TIME NOT NULL,
  source_ref VARCHAR(255) NOT NULL,
  origin VARCHAR(255) NULL,
  captured_at DATETIME(6) NULL,
  snapshot_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  FOREIGN KEY (lottery_code,current_issue_number)
    REFERENCES issues(lottery_code,issue_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS runtime_issue_catalog_entries (
  lottery_code VARCHAR(24) NOT NULL,
  issue_number VARCHAR(32) NOT NULL,
  source_ordinal INT UNSIGNED NOT NULL,
  PRIMARY KEY (lottery_code,issue_number),
  UNIQUE KEY uq_issue_catalog_order (lottery_code,source_ordinal),
  FOREIGN KEY (lottery_code,issue_number)
    REFERENCES issues(lottery_code,issue_number)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
