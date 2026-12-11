-- LeadWave v1 schema (MySQL 5.7+/MariaDB 10.3+)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS workspaces (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  plan VARCHAR(40) NOT NULL DEFAULT 'starter',
  status ENUM('active','paused') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('superadmin','owner','agent') NOT NULL DEFAULT 'agent',
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (workspace_id),
  CONSTRAINT fk_users_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS wa_accounts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL,
  waba_id VARCHAR(40) NOT NULL,
  phone_number_id VARCHAR(40) NOT NULL UNIQUE,
  display_phone VARCHAR(40) NULL,
  verified_name VARCHAR(150) NULL,
  quality_rating VARCHAR(20) NULL,
  access_token_enc TEXT NOT NULL,
  connected_via ENUM('manual','embedded_signup') NOT NULL DEFAULT 'manual',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (workspace_id),
  CONSTRAINT fk_wa_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS contacts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL,
  wa_id VARCHAR(32) NOT NULL,
  name VARCHAR(150) NULL,
  email VARCHAR(190) NULL,
  tags VARCHAR(255) NULL,
  opted_in TINYINT(1) NOT NULL DEFAULT 0,
  opted_in_at DATETIME NULL,
  opt_in_source VARCHAR(80) NULL,
  source VARCHAR(40) NOT NULL DEFAULT 'manual',
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_ws_wa (workspace_id, wa_id),
  CONSTRAINT fk_contacts_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS conversations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL,
  wa_account_id INT UNSIGNED NOT NULL,
  contact_id INT UNSIGNED NOT NULL,
  last_message_at DATETIME NULL,
  last_inbound_at DATETIME NULL,
  last_preview VARCHAR(255) NULL,
  unread INT UNSIGNED NOT NULL DEFAULT 0,
  lead_stage ENUM('new','contacted','qualified','site_visit','won','lost','junk') NOT NULL DEFAULT 'new',
  junk_reason VARCHAR(30) NULL,
  lead_value DECIMAL(12,2) NULL,
  assigned_user_id INT UNSIGNED NULL,
  ad_source_type VARCHAR(30) NULL,
  ad_source_id VARCHAR(60) NULL,
  ad_source_url VARCHAR(500) NULL,
  ad_headline VARCHAR(255) NULL,
  ad_body TEXT NULL,
  ctwa_clid VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_acct_contact (wa_account_id, contact_id),
  KEY (workspace_id, last_message_at),
  KEY (workspace_id, lead_stage),
  CONSTRAINT fk_conv_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
  CONSTRAINT fk_conv_acct FOREIGN KEY (wa_account_id) REFERENCES wa_accounts(id) ON DELETE CASCADE,
  CONSTRAINT fk_conv_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  conversation_id INT UNSIGNED NOT NULL,
  direction ENUM('in','out') NOT NULL,
  type VARCHAR(30) NOT NULL DEFAULT 'text',
  body TEXT NULL,
  wamid VARCHAR(190) NULL,
  status VARCHAR(20) NULL,
  error_text VARCHAR(500) NULL,
  sent_by_user_id INT UNSIGNED NULL,
  media_path VARCHAR(500) NULL,
  media_mime VARCHAR(100) NULL,
  media_filename VARCHAR(255) NULL,
  payload MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_wamid (wamid),
  KEY (conversation_id, id),
  CONSTRAINT fk_msg_conv FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS templates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL,
  wa_account_id INT UNSIGNED NOT NULL,
  meta_id VARCHAR(40) NULL,
  name VARCHAR(120) NOT NULL,
  language VARCHAR(15) NOT NULL,
  category VARCHAR(30) NULL,
  status VARCHAR(30) NULL,
  body_text TEXT NULL,
  param_count INT NOT NULL DEFAULT 0,
  components MEDIUMTEXT NULL,
  synced_at DATETIME NULL,
  UNIQUE KEY uniq_tpl (wa_account_id, name, language),
  CONSTRAINT fk_tpl_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
  CONSTRAINT fk_tpl_acct FOREIGN KEY (wa_account_id) REFERENCES wa_accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS broadcasts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  workspace_id INT UNSIGNED NOT NULL,
  wa_account_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  template_id INT UNSIGNED NOT NULL,
  params_json TEXT NULL,
  audience_tag VARCHAR(80) NULL,
  status ENUM('draft','sending','done','cancelled') NOT NULL DEFAULT 'draft',
  total INT NOT NULL DEFAULT 0,
  sent INT NOT NULL DEFAULT 0,
  failed INT NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL,
  CONSTRAINT fk_bc_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS broadcast_recipients (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  broadcast_id INT UNSIGNED NOT NULL,
  contact_id INT UNSIGNED NOT NULL,
  status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  wamid VARCHAR(190) NULL,
  error_text VARCHAR(500) NULL,
  KEY (broadcast_id, status),
  KEY idx_br_wamid (wamid),
  CONSTRAINT fk_br_bc FOREIGN KEY (broadcast_id) REFERENCES broadcasts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  email VARCHAR(190) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_la_ip (ip, created_at),
  KEY idx_la_email (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (user_id),
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS webhook_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  signature_ok TINYINT(1) NOT NULL DEFAULT 0,
  body MEDIUMTEXT NULL,
  error_text VARCHAR(500) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
