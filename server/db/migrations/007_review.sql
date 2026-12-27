CREATE TABLE content_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  org_id BIGINT UNSIGNED NOT NULL,
  key_hash CHAR(64) NOT NULL,
  canonical_key VARCHAR(1100) NOT NULL,
  title VARCHAR(300) NOT NULL,
  description VARCHAR(2000) NOT NULL DEFAULT '',
  state VARCHAR(12) NOT NULL DEFAULT 'pending',
  note VARCHAR(500) NULL,
  provenance TEXT NULL,
  source_signature CHAR(64) NULL,
  checked_at BIGINT NOT NULL DEFAULT 0,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at BIGINT NULL,
  created_at BIGINT NOT NULL,
  UNIQUE KEY org_item (org_id, key_hash),
  KEY state (state, created_at),
  FOREIGN KEY (org_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE content_reviews (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  item_id BIGINT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  state VARCHAR(12) NOT NULL,
  note VARCHAR(500) NULL,
  created_at BIGINT NOT NULL,
  KEY item (item_id),
  FOREIGN KEY (item_id) REFERENCES content_items(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE blocked_keys (
  key_hash CHAR(64) PRIMARY KEY,
  canonical_key VARCHAR(1100) NOT NULL,
  state VARCHAR(12) NOT NULL,
  reason VARCHAR(500) NOT NULL,
  complaint_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at BIGINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE complaints (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(32) NOT NULL UNIQUE,
  type VARCHAR(10) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'received',
  org_id BIGINT UNSIGNED NULL,
  channel_name VARCHAR(100) NULL,
  canonical_key VARCHAR(1100) NULL,
  claimant_name VARCHAR(200) NULL,
  claimant_email VARCHAR(255) NULL,
  description TEXT NOT NULL,
  counter_notice TEXT NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL,
  KEY status (status, created_at),
  KEY org (org_id)
) ENGINE=InnoDB;

CREATE TABLE complaint_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  complaint_id BIGINT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  status VARCHAR(16) NOT NULL,
  note VARCHAR(500) NULL,
  created_at BIGINT NOT NULL,
  FOREIGN KEY (complaint_id) REFERENCES complaints(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE lineups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind VARCHAR(10) NOT NULL,
  region VARCHAR(8) NOT NULL DEFAULT '',
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  channels TEXT NOT NULL,
  UNIQUE KEY one (kind, region, name)
) ENGINE=InnoDB;

CREATE TABLE user_lineups (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  data TEXT NOT NULL,
  updated_at BIGINT NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE announcements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message VARCHAR(500) NOT NULL,
  audience VARCHAR(12) NOT NULL,
  ends_at BIGINT NULL,
  created_at BIGINT NOT NULL
) ENGINE=InnoDB;

ALTER TABLE channels ADD COLUMN featured TINYINT NOT NULL DEFAULT 0, ADD COLUMN review_note VARCHAR(500) NULL, ADD COLUMN listed_at BIGINT NULL;

ALTER TABLE media_assets ADD COLUMN etag VARCHAR(80) NULL;
