-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
CREATE TABLE settings (
  name VARCHAR(100) NOT NULL PRIMARY KEY,
  value MEDIUMTEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(100) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL DEFAULT 'viewer',
  created_at BIGINT NOT NULL,
  last_login BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE agents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  uuid VARCHAR(64) NOT NULL UNIQUE,
  secret VARCHAR(128) NOT NULL,
  machine_id VARCHAR(128) NULL,
  hostname VARCHAR(255) NOT NULL,
  platform VARCHAR(20) NOT NULL,
  os_name VARCHAR(255) NULL,
  os_version VARCHAR(100) NULL,
  arch VARCHAR(20) NULL,
  ip VARCHAR(64) NULL,
  public_ip VARCHAR(64) NULL,
  mac VARCHAR(64) NULL,
  logged_user VARCHAR(255) NULL,
  agent_version VARCHAR(32) NULL,
  cpu_pct DOUBLE NULL,
  mem_pct DOUBLE NULL,
  disk_pct DOUBLE NULL,
  uptime BIGINT NULL,
  last_seen BIGINT NULL,
  last_metric_at BIGINT NULL,
  enrolled_at BIGINT NOT NULL,
  inventory MEDIUMTEXT NULL,
  inventory_at BIGINT NULL,
  ad_dn VARCHAR(512) NULL,
  rustdesk_id VARCHAR(32) NULL,
  rustdesk_password VARCHAR(255) NULL,
  rustdesk_hash VARCHAR(64) NULL,
  notes TEXT NULL,
  INDEX idx_agents_machine (machine_id),
  INDEX idx_agents_host (hostname)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE pc_groups (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  description TEXT NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'local',
  ad_dn VARCHAR(512) NULL,
  is_all TINYINT NOT NULL DEFAULT 0,
  created_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE group_members (
  group_id INT NOT NULL,
  agent_id INT NOT NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'manual',
  PRIMARY KEY (group_id, agent_id, source),
  INDEX idx_gm_agent (agent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE packages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  version VARCHAR(64) NULL,
  platform VARCHAR(20) NOT NULL,
  description TEXT NULL,
  file_name VARCHAR(255) NULL,
  file_sha256 VARCHAR(64) NULL,
  file_size BIGINT NULL,
  install_cmd TEXT NULL,
  uninstall_cmd TEXT NULL,
  detect_type VARCHAR(20) NOT NULL DEFAULT 'none',
  detect_value TEXT NULL,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE group_packages (
  group_id INT NOT NULL,
  package_id INT NOT NULL,
  action VARCHAR(20) NOT NULL DEFAULT 'install',
  PRIMARY KEY (group_id, package_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE package_state (
  agent_id INT NOT NULL,
  package_id INT NOT NULL,
  status VARCHAR(20) NOT NULL,
  action VARCHAR(20) NULL,
  attempts INT NOT NULL DEFAULT 0,
  updated_at BIGINT NULL,
  message TEXT NULL,
  PRIMARY KEY (agent_id, package_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tasks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  agent_id INT NOT NULL,
  type VARCHAR(20) NOT NULL,
  package_id INT NULL,
  payload MEDIUMTEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  created_at BIGINT NOT NULL,
  created_by VARCHAR(100) NULL,
  sent_at BIGINT NULL,
  done_at BIGINT NULL,
  exit_code INT NULL,
  output MEDIUMTEXT NULL,
  INDEX idx_tasks_agent (agent_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE software (
  agent_id INT NOT NULL,
  name VARCHAR(255) NOT NULL,
  version VARCHAR(128) NULL,
  publisher VARCHAR(255) NULL,
  INDEX idx_soft_agent (agent_id),
  INDEX idx_soft_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE metrics (
  agent_id INT NOT NULL,
  ts BIGINT NOT NULL,
  cpu DOUBLE NULL,
  mem DOUBLE NULL,
  disk DOUBLE NULL,
  INDEX idx_metrics (agent_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE alerts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  agent_id INT NULL,
  type VARCHAR(40) NOT NULL,
  level VARCHAR(20) NOT NULL DEFAULT 'warning',
  message TEXT NULL,
  created_at BIGINT NOT NULL,
  resolved_at BIGINT NULL,
  INDEX idx_alerts_open (agent_id, type, resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ts BIGINT NOT NULL,
  username VARCHAR(100) NULL,
  ip VARCHAR(64) NULL,
  action VARCHAR(100) NOT NULL,
  details TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
