-- Batched local business cleanup. Private payload retains the frozen original-record audit.
CREATE TABLE IF NOT EXISTS local_issue_deletions (
 job_id VARCHAR(64) PRIMARY KEY, lottery_code VARCHAR(16) NOT NULL, issue_number VARCHAR(32) NOT NULL,
 status VARCHAR(24) NOT NULL, completed INT UNSIGNED NOT NULL, total INT UNSIGNED NOT NULL,
 payload JSON NOT NULL, INDEX(lottery_code,issue_number), CHECK(completed<=total)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS local_issue_deletion_fences (
 lottery_code VARCHAR(16) NOT NULL, issue_number VARCHAR(32) NOT NULL, job_id VARCHAR(64) NOT NULL,
 windows_json JSON NOT NULL, PRIMARY KEY(lottery_code,issue_number),
 FOREIGN KEY(job_id) REFERENCES local_issue_deletions(job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
