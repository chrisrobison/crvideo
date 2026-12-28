CREATE TABLE usage_counters (
  org_id BIGINT UNSIGNED NOT NULL,
  metric VARCHAR(30) NOT NULL,
  period CHAR(7) NOT NULL,
  used INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (org_id, metric, period),
  FOREIGN KEY (org_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB;
