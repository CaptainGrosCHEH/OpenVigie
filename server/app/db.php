<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Couche d'accès aux données — requêtes portables SQLite / MySQL

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $c   = cfg('db');
    $dsn = $c['dsn'];
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if (str_starts_with($dsn, 'mysql:')) {
        $opts[PDO::MYSQL_ATTR_FOUND_ROWS]   = true;
        $opts[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET NAMES utf8mb4';
        $opts[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
    }
    if (str_starts_with($dsn, 'sqlite:')) {
        $dir = dirname(substr($dsn, 7));
        if (!is_dir($dir)) mkdir($dir, 0770, true);
    }
    $pdo = new PDO($dsn, $c['user'] ?? null, $c['pass'] ?? null, $opts);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA busy_timeout=5000');
    }
    return $pdo;
}

function db_driver(): string
{
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function q(string $sql, array $p = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($p);
    return $st;
}

function rows(string $sql, array $p = []): array
{
    return q($sql, $p)->fetchAll();
}

function row(string $sql, array $p = []): ?array
{
    $r = q($sql, $p)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $p = [])
{
    $r = q($sql, $p)->fetchColumn();
    return $r === false ? null : $r;
}

function db_insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = "INSERT INTO $table (" . implode(',', $cols) . ') VALUES (' .
        implode(',', array_fill(0, count($cols), '?')) . ')';
    q($sql, array_values($data));
    return (int)db()->lastInsertId();
}

function db_update(string $table, array $data, string $where, array $wp = []): int
{
    $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($data)));
    return q("UPDATE $table SET $set WHERE $where", array_merge(array_values($data), $wp))->rowCount();
}

function db_tx(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Placeholders "?, ?, ?" pour un IN (...) */
function in_ph(array $a): string
{
    return implode(',', array_fill(0, max(1, count($a)), '?'));
}

function db_init(): void
{
    // seule la détection est protégée : une erreur de migration ne doit jamais être prise pour une base vide
    try {
        db()->query('SELECT 1 FROM settings LIMIT 1');
        $exists = true;
    } catch (PDOException $e) {
        $exists = false; // tables absentes : création
    }
    if ($exists) {
        db_migrate();
        return;
    }
    $file = __DIR__ . '/schema/' . (db_driver() === 'mysql' ? 'mysql' : 'sqlite') . '.sql';
    $sql  = file_get_contents($file);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        db()->exec($stmt);
    }
    setting_set('schema_version', '1');
    setting_set('enroll_token', bin2hex(random_bytes(16)));
    setting_set('heartbeat_interval', '60');
    setting_set('policy_interval', '15');
    setting_set('inventory_hours', '24');
    setting_set('offline_minutes', '15');
    setting_set('disk_threshold', '90');
    setting_set('ad_inherit', '1');
    db_insert('pc_groups', [
        'name' => 'Tous les postes',
        'description' => 'Groupe automatique contenant tous les postes du parc',
        'source' => 'local', 'is_all' => 1, 'created_at' => time(),
    ]);
    db_migrate();
}

/**
 * Migrations incrémentales. Chaque étape : requête commune, tableau ['sqlite' => …, 'mysql' => …],
 * ou fonction PHP (reçoit le PDO). Utilisées aussi par l'assistant MariaDB sur la base cible.
 */
function migrations(): array
{
    return [
        2 => [
            'ALTER TABLE packages ADD COLUMN kind VARCHAR(20)',
            'ALTER TABLE packages ADD COLUMN ref VARCHAR(255)',
            'ALTER TABLE metrics ADD COLUMN net_rx DOUBLE',
            'ALTER TABLE metrics ADD COLUMN net_tx DOUBLE',
            'ALTER TABLE metrics ADD COLUMN mem_used BIGINT',
            'ALTER TABLE agents ADD COLUMN mem_used BIGINT',
            'ALTER TABLE agents ADD COLUMN mem_total BIGINT',
            'ALTER TABLE agents ADD COLUMN net_rx DOUBLE',
            'ALTER TABLE agents ADD COLUMN net_tx DOUBLE',
            'ALTER TABLE agents ADD COLUMN volumes TEXT',
            'ALTER TABLE agents ADD COLUMN live_until BIGINT',
            'ALTER TABLE agents ADD COLUMN inventory_error TEXT',
            "UPDATE packages SET kind = 'custom' WHERE kind IS NULL",
        ],
        3 => [
            'ALTER TABLE pc_groups ADD COLUMN rules TEXT',
            'ALTER TABLE pc_groups ADD COLUMN rules_match VARCHAR(10)',
        ],
        4 => ['ALTER TABLE agents ADD COLUMN rustdesk_installed INTEGER'],
        5 => ['ALTER TABLE agents ADD COLUMN rustdesk_log TEXT'],
        6 => ['ALTER TABLE agents ADD COLUMN offline_minutes INTEGER'],
        7 => [
            // matériel dénormalisé : tri, filtres et règles sans relire l'inventaire JSON (parcs de 1000+ postes)
            'ALTER TABLE agents ADD COLUMN manufacturer VARCHAR(255)',
            'ALTER TABLE agents ADD COLUMN model VARCHAR(255)',
            'ALTER TABLE agents ADD COLUMN serial VARCHAR(255)',
            'ALTER TABLE agents ADD COLUMN chassis VARCHAR(50)',
            'ALTER TABLE agents ADD COLUMN cpu_name VARCHAR(255)',
            'ALTER TABLE agents ADD COLUMN cpu_cores INTEGER',
            'ALTER TABLE agents ADD COLUMN ram_total BIGINT',
            'ALTER TABLE agents ADD COLUMN disk_total BIGINT',
            'ALTER TABLE agents ADD COLUMN bios_version VARCHAR(100)',
            'ALTER TABLE agents ADD COLUMN os_install VARCHAR(20)',
            // groupes imbriqués, catégories de logiciels
            'ALTER TABLE pc_groups ADD COLUMN parent_id INTEGER',
            'ALTER TABLE packages ADD COLUMN category VARCHAR(50)',
            // bibliothèque de scripts
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS scripts (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT,
                category TEXT, platform TEXT NOT NULL, shell TEXT NOT NULL, content TEXT NOT NULL, created_by TEXT, created_at INTEGER NOT NULL, updated_at INTEGER)',
             'mysql' => 'CREATE TABLE IF NOT EXISTS scripts (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, description TEXT NULL,
                category VARCHAR(100) NULL, platform VARCHAR(20) NOT NULL, shell VARCHAR(20) NOT NULL, content MEDIUMTEXT NOT NULL, created_by VARCHAR(100) NULL,
                created_at BIGINT NOT NULL, updated_at BIGINT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            // historique de supervision : agrégats horaires conservés 13 mois
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS metrics_hourly (agent_id INTEGER NOT NULL, ts INTEGER NOT NULL, samples INTEGER, cpu_avg REAL, cpu_max REAL,
                mem_avg REAL, mem_max REAL, disk_max REAL, rx_avg REAL, rx_max REAL, tx_avg REAL, tx_max REAL, PRIMARY KEY (agent_id, ts))',
             'mysql' => 'CREATE TABLE IF NOT EXISTS metrics_hourly (agent_id INT NOT NULL, ts BIGINT NOT NULL, samples INT NULL, cpu_avg DOUBLE NULL, cpu_max DOUBLE NULL,
                mem_avg DOUBLE NULL, mem_max DOUBLE NULL, disk_max DOUBLE NULL, rx_avg DOUBLE NULL, rx_max DOUBLE NULL, tx_avg DOUBLE NULL, tx_max DOUBLE NULL,
                PRIMARY KEY (agent_id, ts)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            // index utiles à grande échelle
            'CREATE INDEX idx_agents_seen ON agents(last_seen)',
            'CREATE INDEX idx_agents_platform ON agents(platform)',
            'CREATE INDEX idx_tasks_status ON tasks(status)',
            'CREATE INDEX idx_alerts_resolved ON alerts(resolved_at)',
            'CREATE INDEX idx_metrics_ts ON metrics(ts)',
            'CREATE INDEX idx_gm_group ON group_members(group_id)',
            'CREATE INDEX idx_ps_package ON package_state(package_id, status)',
            fn(PDO $pdo) => backfill_hardware_columns($pdo),
        ],
        8 => [
            // catégorie des logiciels déjà présents dans le catalogue
            function (PDO $pdo) {
                $upd = $pdo->prepare('UPDATE packages SET category = ? WHERE id = ?');
                foreach ($pdo->query("SELECT id, name FROM packages WHERE category IS NULL OR category = ''")->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    $upd->execute([guess_category((string)$p['name']), $p['id']]);
                }
            },
        ],
        9 => [
            // mises à jour des logiciels
            'ALTER TABLE packages ADD COLUMN auto_update INTEGER',
            'ALTER TABLE agents ADD COLUMN updates_count INTEGER',
            'ALTER TABLE agents ADD COLUMN updates_at BIGINT',
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS package_updates (agent_id INTEGER NOT NULL, package_id INTEGER NOT NULL, detail TEXT,
                installed TEXT, available TEXT, detected_at INTEGER, failures INTEGER DEFAULT 0, last_error TEXT, PRIMARY KEY (agent_id, package_id))',
             'mysql' => 'CREATE TABLE IF NOT EXISTS package_updates (agent_id INT NOT NULL, package_id INT NOT NULL, detail TEXT NULL,
                installed VARCHAR(100) NULL, available VARCHAR(100) NULL, detected_at BIGINT NULL, failures INT DEFAULT 0, last_error TEXT NULL,
                PRIMARY KEY (agent_id, package_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            'CREATE INDEX idx_pu_package ON package_updates(package_id)',
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS software_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, agent_id INTEGER NOT NULL, name TEXT,
                ref TEXT, version TEXT, available TEXT, source TEXT)',
             'mysql' => 'CREATE TABLE IF NOT EXISTS software_updates (id INT AUTO_INCREMENT PRIMARY KEY, agent_id INT NOT NULL, name VARCHAR(255) NULL,
                ref VARCHAR(255) NULL, version VARCHAR(100) NULL, available VARCHAR(100) NULL, source VARCHAR(20) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            'CREATE INDEX idx_su_agent ON software_updates(agent_id)',
            'CREATE INDEX idx_su_ref ON software_updates(ref)',
        ],
        10 => [
            // signature des paquets et des commandes
            'ALTER TABLE packages ADD COLUMN manifest_blob TEXT',
            'ALTER TABLE packages ADD COLUMN manifest_sig TEXT',
            'ALTER TABLE packages ADD COLUMN signed_by VARCHAR(100)',
            'ALTER TABLE packages ADD COLUMN signed_at BIGINT',
            'ALTER TABLE tasks ADD COLUMN sign_id INTEGER',
            'ALTER TABLE agents ADD COLUMN signing_fp VARCHAR(64)',
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS sign_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, status TEXT NOT NULL,
                summary TEXT, envelope TEXT, sig TEXT, created_at INTEGER, created_by TEXT, signed_at INTEGER, signed_by TEXT)',
             'mysql' => 'CREATE TABLE IF NOT EXISTS sign_requests (id INT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL,
                summary VARCHAR(255) NULL, envelope MEDIUMTEXT NULL, sig TEXT NULL, created_at BIGINT NULL, created_by VARCHAR(100) NULL,
                signed_at BIGINT NULL, signed_by VARCHAR(100) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            'CREATE INDEX idx_tasks_sign ON tasks(sign_id)',
        ],
        11 => [
            // logiciels : composants système / applications
            'ALTER TABLE software ADD COLUMN is_system INTEGER',
        ],
        12 => [
            // exception par poste à un déploiement de groupe (logiciel désinstallé de ce poste seulement)
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS package_exclusions (agent_id INTEGER NOT NULL, package_id INTEGER NOT NULL, created_at INTEGER, created_by TEXT,
                PRIMARY KEY (agent_id, package_id))',
             'mysql' => 'CREATE TABLE IF NOT EXISTS package_exclusions (agent_id INT NOT NULL, package_id INT NOT NULL, created_at BIGINT NULL, created_by VARCHAR(100) NULL,
                PRIMARY KEY (agent_id, package_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
        ],
        13 => [
            // 0.7.0 : notifications e-mail / Teams, postes critiques, installation à l'arrêt du poste
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS notify_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at INTEGER NOT NULL, event TEXT, level TEXT,
                agent_id INTEGER, alert_key TEXT, title TEXT, body TEXT, sent_at INTEGER, attempts INTEGER DEFAULT 0, error TEXT)',
             'mysql' => 'CREATE TABLE IF NOT EXISTS notify_queue (id INT AUTO_INCREMENT PRIMARY KEY, created_at BIGINT NOT NULL, event VARCHAR(20), level VARCHAR(20),
                agent_id INT NULL, alert_key VARCHAR(120), title VARCHAR(255), body TEXT, sent_at BIGINT NULL, attempts INT DEFAULT 0, error VARCHAR(500),
                INDEX (sent_at), INDEX (alert_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            ['sqlite' => 'CREATE INDEX IF NOT EXISTS notify_queue_sent ON notify_queue (sent_at)', 'mysql' => null], // index déjà créé avec la table
            ['sqlite' => 'CREATE INDEX IF NOT EXISTS notify_queue_key ON notify_queue (alert_key)', 'mysql' => null],
            'ALTER TABLE agents ADD COLUMN critical INTEGER DEFAULT 0',
            'ALTER TABLE group_packages ADD COLUMN timing VARCHAR(10)',
        ],
        14 => [
            // 0.7.4 : liste des processus (dernier relevé, demandé à la demande depuis la console)
            ['sqlite' => 'CREATE TABLE IF NOT EXISTS agent_processes (agent_id INTEGER PRIMARY KEY, ts INTEGER, data TEXT)',
             'mysql' => 'CREATE TABLE IF NOT EXISTS agent_processes (agent_id INT PRIMARY KEY, ts BIGINT, data MEDIUMTEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
            'ALTER TABLE agents ADD COLUMN proc_until INTEGER DEFAULT 0',
        ],
    ];
}

function apply_migrations(PDO $pdo, string $driver, int $from, ?callable $done = null): int
{
    $current = $from;
    foreach (migrations() as $version => $steps) {
        if ($current >= $version) continue;
        foreach ($steps as $i => $step) {
            try {
                if (is_callable($step)) { $step($pdo); continue; }
                $sql = is_array($step) ? ($step[$driver] ?? null) : $step;
                if ($sql === null || $sql === '') continue; // étape sans objet pour ce moteur
                $pdo->exec($sql);
            } catch (PDOException $e) {
                // colonne ou index déjà présent (migration partiellement appliquée) : on continue
                if (!preg_match('/duplicate|exists|already/i', $e->getMessage())) {
                    throw new RuntimeException("Mise à jour de la base (version $version, étape " . ($i + 1) . ') : ' . $e->getMessage(), 0, $e);
                }
            }
        }
        $current = $version;
        if ($done) $done($version); // progression enregistrée version par version
    }
    return $current;
}

function db_migrate(): void
{
    $current = (int)(val("SELECT value FROM settings WHERE name = 'schema_version'") ?? 1);
    $last = max(array_keys(migrations()));
    if ($current >= $last) return;
    // un seul processus migre (installateur, cron, console, agents…) ; les autres attendent ou patientent
    $lock = @fopen(cfg('data_dir') . '/migrate.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        if (defined('PARC_API')) {
            http_response_code(503);
            header('Retry-After: 60');
            header('Content-Type: application/json');
            exit('{"ok":false,"error":"Mise à jour du serveur en cours, réessayez dans une minute."}');
        }
        flock($lock, LOCK_EX); // attend la fin de la migration en cours
    }
    try {
        $current = (int)(val("SELECT value FROM settings WHERE name = 'schema_version'") ?? 1);
        if ($current >= $last) return;
        if (db_driver() === 'sqlite') db()->exec('PRAGMA busy_timeout=120000');
        apply_migrations(db(), db_driver(), $current, fn($v) => setting_set('schema_version', (string)$v));
    } finally {
        if (db_driver() === 'sqlite') db()->exec('PRAGMA busy_timeout=5000');
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

/** Recopie dans les colonnes de agents les informations matérielles de l'inventaire JSON */
function backfill_hardware_columns(PDO $pdo): void
{
    $st = $pdo->query('SELECT id, inventory FROM agents WHERE inventory IS NOT NULL');
    $upd = $pdo->prepare('UPDATE agents SET manufacturer = ?, model = ?, serial = ?, chassis = ?, cpu_name = ?, cpu_cores = ?,
        ram_total = ?, disk_total = ?, bios_version = ?, os_install = ? WHERE id = ?');
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $h = hardware_columns(json_decode((string)$r['inventory'], true) ?: []);
        $upd->execute(array_merge(array_values($h), [$r['id']]));
    }
}

/** Colonnes matérielles extraites d'un inventaire */
function hardware_columns(array $inv): array
{
    $disk = 0;
    foreach ($inv['disks'] ?? [] as $d) $disk += (int)($d['size'] ?? 0);
    $cut = fn($v, $n = 255) => $v === null || $v === '' ? null : mb_substr(trim((string)$v), 0, $n);
    return [
        'manufacturer' => $cut($inv['system']['manufacturer'] ?? null),
        'model' => $cut($inv['system']['model'] ?? null),
        'serial' => $cut($inv['system']['serial'] ?? null),
        'chassis' => $cut($inv['system']['chassis'] ?? null, 50),
        'cpu_name' => $cut($inv['cpu']['name'] ?? null),
        'cpu_cores' => isset($inv['cpu']['cores']) ? (int)$inv['cpu']['cores'] : null,
        'ram_total' => isset($inv['memory']['total']) ? (int)$inv['memory']['total'] : null,
        'disk_total' => $disk ?: null,
        'bios_version' => $cut($inv['bios']['version'] ?? null, 100),
        'os_install' => $cut($inv['os']['install_date'] ?? null, 20),
    ];
}

// ---- Réglages (table clé/valeur) ----------------------------------------

function settings_all(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = [];
        foreach (rows('SELECT name, value FROM settings') as $r) $cache[$r['name']] = $r['value'];
    }
    return $cache;
}

function setting(string $name, $default = null)
{
    $all = settings_all();
    return array_key_exists($name, $all) && $all[$name] !== null ? $all[$name] : $default;
}

function setting_set(string $name, $value): void
{
    $value = $value === null ? null : (string)$value;
    if (db_update('settings', ['value' => $value], 'name = ?', [$name]) === 0) {
        db_insert('settings', ['name' => $name, 'value' => $value]);
    }
    settings_all(true);
}
