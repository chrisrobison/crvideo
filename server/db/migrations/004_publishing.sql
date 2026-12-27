CREATE TABLE scheduled_publishes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel_id BIGINT UNSIGNED NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  publish_at BIGINT NOT NULL,
  done_at BIGINT NULL,
  error VARCHAR(255) NULL,
  KEY due (done_at, publish_at),
  FOREIGN KEY (channel_id) REFERENCES channels(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
