CREATE TABLE metrics_hourly (
  channel_key VARCHAR(100) NOT NULL,
  hour BIGINT NOT NULL,
  metric VARCHAR(12) NOT NULL,
  program_hash CHAR(32) NOT NULL DEFAULT '',
  program VARCHAR(190) NOT NULL DEFAULT '',
  value BIGINT NOT NULL,
  PRIMARY KEY (channel_key, hour, metric, program_hash)
) ENGINE=InnoDB;

CREATE TABLE metrics_sessions (
  channel_key VARCHAR(100) NOT NULL,
  day CHAR(10) NOT NULL,
  session_hash CHAR(32) NOT NULL,
  seconds INT NOT NULL DEFAULT 0,
  PRIMARY KEY (channel_key, day, session_hash)
) ENGINE=InnoDB;

CREATE TABLE metrics_minutes (
  channel_key VARCHAR(100) NOT NULL,
  minute BIGINT NOT NULL,
  viewers INT NOT NULL,
  PRIMARY KEY (channel_key, minute)
) ENGINE=InnoDB;
