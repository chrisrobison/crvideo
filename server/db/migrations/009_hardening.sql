-- Hardening: uniform utf8mb4 collation on tables from 003-008, missing indexes,
-- O(1) channel_assets lookup for media.php, and multi-org complaint_strikes tracking.

ALTER TABLE usage_counters CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE scheduled_publishes CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE square_plans CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE org_billing CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE billing_checkouts CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE webhook_events CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE media_assets CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE content_items CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE content_reviews CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE blocked_keys CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE complaints CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE complaint_events CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE lineups CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE user_lineups CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE announcements CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE metrics_hourly CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE metrics_sessions CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE metrics_minutes CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE media_assets ADD KEY idx_parent (parent_id), ADD KEY idx_status_expires (status, expires_at);
ALTER TABLE content_items ADD KEY idx_key_hash (key_hash), ADD KEY idx_state_checked (state, checked_at);
ALTER TABLE metrics_sessions ADD KEY idx_day (day);
ALTER TABLE metrics_minutes ADD KEY idx_minute (minute);
ALTER TABLE rate_limits ADD KEY idx_window (window_start);
ALTER TABLE auth_tokens ADD KEY idx_expires (expires_at);
ALTER TABLE billing_checkouts ADD KEY idx_created (created_at);

ALTER TABLE channels ADD COLUMN assets_indexed TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE channel_assets (
  channel_id BIGINT UNSIGNED NOT NULL,
  asset_public_id CHAR(32) NOT NULL,
  PRIMARY KEY (channel_id, asset_public_id),
  KEY idx_asset (asset_public_id),
  CONSTRAINT fk_channel_assets_channel FOREIGN KEY (channel_id) REFERENCES channels(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE complaint_strikes (
  complaint_id BIGINT UNSIGNED NOT NULL,
  org_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (complaint_id, org_id),
  KEY idx_org (org_id),
  CONSTRAINT fk_complaint_strikes_complaint FOREIGN KEY (complaint_id) REFERENCES complaints(id) ON DELETE CASCADE,
  CONSTRAINT fk_complaint_strikes_org FOREIGN KEY (org_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO complaint_strikes (complaint_id, org_id)
SELECT id, org_id FROM complaints WHERE type = 'copyright' AND status = 'actioned' AND org_id IS NOT NULL;
