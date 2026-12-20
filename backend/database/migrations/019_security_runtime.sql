-- Independent security records: business app_state and normalized ledgers are never updated.
CREATE TABLE IF NOT EXISTS security_control (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    control_json LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO security_control(id,revision,control_json) VALUES(1,0,'{}');
CREATE TABLE IF NOT EXISTS security_records (
    space VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    record_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_json LONGTEXT NOT NULL,
    occurred_at DOUBLE NOT NULL,
    PRIMARY KEY(space,record_key),
    KEY security_records_time(space,occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
