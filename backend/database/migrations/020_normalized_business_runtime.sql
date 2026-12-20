-- Account-scoped runtime bridge for normalized salespeople and orders.
-- Incomplete historical issue metadata remains NULL rather than fabricated.
ALTER TABLE issues
  MODIFY business_date DATE NULL,
  MODIFY open_at DATETIME(6) NULL,
  MODIFY draw_at DATETIME(6) NULL;
ALTER TABLE salespersons
  MODIFY created_at DATETIME(6) NULL,
  MODIFY updated_at DATETIME(6) NULL;
ALTER TABLE draw_results MODIFY published_at DATETIME(6) NULL;
ALTER TABLE orders MODIFY submitted_at DATETIME(6) NULL;

-- A fully removed order can legitimately have a zero current amount. Its
-- removed order_items remain as tombstones in the normalized projection.
SET @order_amount_check = (
  SELECT tc.CONSTRAINT_NAME
  FROM information_schema.TABLE_CONSTRAINTS tc
  JOIN information_schema.CHECK_CONSTRAINTS cc
    ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
  WHERE tc.CONSTRAINT_SCHEMA=DATABASE() AND tc.TABLE_NAME='orders'
    AND tc.CONSTRAINT_TYPE='CHECK' AND cc.CHECK_CLAUSE LIKE '%total_amount%' LIMIT 1
);
SET @order_amount_ddl = IF(@order_amount_check IS NULL,'SELECT 1',CONCAT('ALTER TABLE orders DROP CHECK `',REPLACE(@order_amount_check,'`','``'),'`'));
PREPARE order_amount_stmt FROM @order_amount_ddl;
EXECUTE order_amount_stmt;
DEALLOCATE PREPARE order_amount_stmt;
ALTER TABLE orders ADD CONSTRAINT ck_orders_total_amount_nonnegative CHECK (total_amount >= 0);

CREATE TABLE IF NOT EXISTS runtime_salesperson_links (
  owner_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  owner_account_id BIGINT UNSIGNED NOT NULL,
  salesperson_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY(owner_public_id,public_id),
  UNIQUE(owner_account_id,salesperson_id),
  FOREIGN KEY(owner_public_id) REFERENCES runtime_account_links(public_id),
  FOREIGN KEY(owner_account_id) REFERENCES accounts(id),
  FOREIGN KEY(owner_account_id,salesperson_id) REFERENCES salespersons(owner_account_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS runtime_order_links (
  public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  owner_public_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL UNIQUE,
  payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(6) NOT NULL,
  FOREIGN KEY(owner_public_id) REFERENCES runtime_account_links(public_id),
  FOREIGN KEY(order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_projection_state (
  id TINYINT UNSIGNED PRIMARY KEY,
  content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  projected_at DATETIME(6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
