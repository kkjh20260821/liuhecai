-- Read-only parsing runs. No order, balance or settlement writes are performed by these jobs.
CREATE TABLE IF NOT EXISTS local_current_document_runs (
 run_id VARCHAR(64) PRIMARY KEY, scope_key CHAR(64) NOT NULL, lottery_code VARCHAR(16) NOT NULL,
 status VARCHAR(24) NOT NULL, completed INT UNSIGNED NOT NULL, total INT UNSIGNED NOT NULL,
 payload JSON NOT NULL, INDEX(scope_key,lottery_code), CHECK(completed<=total)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
