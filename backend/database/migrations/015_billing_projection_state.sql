CREATE TABLE IF NOT EXISTS billing_projection_state (
  id TINYINT UNSIGNED PRIMARY KEY,
  projected_at DATETIME(6) NOT NULL,
  CHECK (id=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
