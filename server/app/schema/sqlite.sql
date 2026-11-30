-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
CREATE TABLE settings (
  name TEXT PRIMARY KEY,
  value TEXT
);

CREATE TABLE users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'viewer',
  created_at INTEGER NOT NULL,
  last_login INTEGER
);

CREATE TABLE agents (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  uuid TEXT NOT NULL UNIQUE,
  secret TEXT NOT NULL,
  machine_id TEXT,
  hostname TEXT NOT NULL,
  platform TEXT NOT NULL,
  os_name TEXT,
  os_version TEXT,
  arch TEXT,
  ip TEXT,
  public_ip TEXT,
  mac TEXT,
  logged_user TEXT,
  agent_version TEXT,
  cpu_pct REAL,
  mem_pct REAL,
  disk_pct REAL,
  uptime INTEGER,
  last_seen INTEGER,
  last_metric_at INTEGER,
  enrolled_at INTEGER NOT NULL,
  inventory TEXT,
  inventory_at INTEGER,
  ad_dn TEXT,
  rustdesk_id TEXT,
  rustdesk_password TEXT,
  rustdesk_hash TEXT,
  notes TEXT
);
CREATE INDEX idx_agents_machine ON agents(machine_id);
CREATE INDEX idx_agents_host ON agents(hostname);

CREATE TABLE pc_groups (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  description TEXT,
  source TEXT NOT NULL DEFAULT 'local',
  ad_dn TEXT,
  is_all INTEGER NOT NULL DEFAULT 0,
  created_at INTEGER NOT NULL
);

CREATE TABLE group_members (
  group_id INTEGER NOT NULL,
  agent_id INTEGER NOT NULL,
  source TEXT NOT NULL DEFAULT 'manual',
  PRIMARY KEY (group_id, agent_id, source)
);
CREATE INDEX idx_gm_agent ON group_members(agent_id);

CREATE TABLE packages (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  version TEXT,
  platform TEXT NOT NULL,
  description TEXT,
  file_name TEXT,
  file_sha256 TEXT,
  file_size INTEGER,
  install_cmd TEXT,
  uninstall_cmd TEXT,
  detect_type TEXT NOT NULL DEFAULT 'none',
  detect_value TEXT,
  created_at INTEGER NOT NULL,
  updated_at INTEGER
);

CREATE TABLE group_packages (
  group_id INTEGER NOT NULL,
  package_id INTEGER NOT NULL,
  action TEXT NOT NULL DEFAULT 'install',
  PRIMARY KEY (group_id, package_id)
);

CREATE TABLE package_state (
  agent_id INTEGER NOT NULL,
  package_id INTEGER NOT NULL,
  status TEXT NOT NULL,
  action TEXT,
  attempts INTEGER NOT NULL DEFAULT 0,
  updated_at INTEGER,
  message TEXT,
  PRIMARY KEY (agent_id, package_id)
);

CREATE TABLE tasks (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  agent_id INTEGER NOT NULL,
  type TEXT NOT NULL,
  package_id INTEGER,
  payload TEXT,
  status TEXT NOT NULL DEFAULT 'pending',
  created_at INTEGER NOT NULL,
  created_by TEXT,
  sent_at INTEGER,
  done_at INTEGER,
  exit_code INTEGER,
  output TEXT
);
CREATE INDEX idx_tasks_agent ON tasks(agent_id, status);

CREATE TABLE software (
  agent_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  version TEXT,
  publisher TEXT
);
CREATE INDEX idx_soft_agent ON software(agent_id);
CREATE INDEX idx_soft_name ON software(name);

CREATE TABLE metrics (
  agent_id INTEGER NOT NULL,
  ts INTEGER NOT NULL,
  cpu REAL,
  mem REAL,
  disk REAL
);
CREATE INDEX idx_metrics ON metrics(agent_id, ts);

CREATE TABLE alerts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  agent_id INTEGER,
  type TEXT NOT NULL,
  level TEXT NOT NULL DEFAULT 'warning',
  message TEXT,
  created_at INTEGER NOT NULL,
  resolved_at INTEGER
);
CREATE INDEX idx_alerts_open ON alerts(agent_id, type, resolved_at);

CREATE TABLE audit_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ts INTEGER NOT NULL,
  username TEXT,
  ip TEXT,
  action TEXT NOT NULL,
  details TEXT
);
