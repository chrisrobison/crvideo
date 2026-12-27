CREATE TABLE square_plans (
  environment VARCHAR(10) NOT NULL,
  plan VARCHAR(20) NOT NULL,
  plan_id VARCHAR(64) NOT NULL,
  variation_id VARCHAR(64) NOT NULL,
  price_usd INT UNSIGNED NOT NULL,
  PRIMARY KEY (environment, variation_id)
) ENGINE=InnoDB;

CREATE TABLE org_billing (
  org_id BIGINT UNSIGNED PRIMARY KEY,
  customer_id VARCHAR(64) NULL,
  subscription_id VARCHAR(64) NULL,
  subscription_status VARCHAR(20) NULL,
  subscribed_plan VARCHAR(20) NULL,
  charged_through DATE NULL,
  cancel_date DATE NULL,
  past_due_since BIGINT NULL,
  override_plan VARCHAR(20) NULL,
  override_until BIGINT NULL,
  override_reason VARCHAR(250) NULL,
  synced_at BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY one_owner (subscription_id),
  KEY customer (customer_id),
  FOREIGN KEY (org_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE billing_checkouts (
  order_id VARCHAR(64) PRIMARY KEY,
  org_id BIGINT UNSIGNED NOT NULL,
  plan VARCHAR(20) NOT NULL,
  created_at BIGINT NOT NULL,
  KEY org (org_id),
  FOREIGN KEY (org_id) REFERENCES organizations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE webhook_events (
  event_id VARCHAR(100) PRIMARY KEY,
  type VARCHAR(60) NOT NULL,
  received_at BIGINT NOT NULL
) ENGINE=InnoDB;
