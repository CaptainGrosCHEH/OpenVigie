<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Copie de la base vers MySQL / MariaDB (utilisé par l'assistant web et par bin/migrate_to_mysql.php)

function maintenance_file(): string { return cfg('data_dir') . '/maintenance.flag'; }
function maintenance_on(): bool { return is_file(maintenance_file()); }
function maintenance_set(bool $on, string $why = ''): void
{
    if ($on) file_put_contents(maintenance_file(), $why . "\n" . time());
    elseif (is_file(maintenance_file())) @unlink(maintenance_file());
}
function db_override_file(): string { return cfg('data_dir') . '/database.php'; }

/** Connexion à la base cible. $t : host, port, name, user, pass (ou dsn pour SQLite, utile aux tests) */
function dbm_connect(array $t): PDO
{
    $dsn = $t['dsn'] ?? sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $t['host'], (int)($t['port'] ?: 3306), $t['name']);
    $pdo = new PDO($dsn, $t['user'] ?? null, $t['pass'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5,
    ]);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        // mode tolérant pendant la copie (valeurs vides dans des colonnes numériques, etc.)
        $pdo->exec("SET NAMES utf8mb4, SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION', FOREIGN_KEY_CHECKS = 0, UNIQUE_CHECKS = 0");
    }
    return $pdo;
}

function dbm_dsn(array $t): string
{
    return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $t['host'], (int)($t['port'] ?: 3306), $t['name']);
}

/** Tables de la base (hors tables internes) */
function dbm_tables(PDO $pdo): array
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }
    return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}

function dbm_columns(PDO $pdo, string $table): array
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $out = [];
        foreach ($pdo->query("PRAGMA table_info($table)") as $c) $out[$c['name']] = strtolower((string)$c['type']);
        return $out;
    }
    $st = $pdo->prepare('SELECT column_name c, data_type t FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
    $st->execute([$table]);
    return array_column($st->fetchAll(PDO::FETCH_ASSOC), 't', 'c');
}

/** Informations sur la cible : version, tables OpenVigie déjà présentes */
function dbm_probe(PDO $dst): array
{
    $driver = $dst->getAttribute(PDO::ATTR_DRIVER_NAME);
    $version = $driver === 'mysql' ? (string)$dst->query('SELECT VERSION()')->fetchColumn() : 'SQLite ' . $dst->query('SELECT sqlite_version()')->fetchColumn();
    $ours = ['settings', 'users', 'agents', 'pc_groups', 'packages', 'tasks', 'metrics'];
    $existing = array_values(array_intersect(dbm_tables($dst), $ours));
    return ['driver' => $driver, 'version' => $version, 'existing' => $existing];
}

/**
 * Crée le schéma sur la cible (vidée au préalable si $wipe) et renvoie la liste des tables à copier avec leur nombre de lignes.
 */
function dbm_prepare(PDO $src, PDO $dst, bool $wipe): array
{
    $driver = $dst->getAttribute(PDO::ATTR_DRIVER_NAME);
    $srcTables = dbm_tables($src);
    $present = dbm_tables($dst);
    if (array_intersect($present, $srcTables)) {
        if (!$wipe) throw new RuntimeException('La base cible contient déjà des tables OpenVigie. Cochez « Remplacer » pour les écraser.');
        foreach (array_intersect($present, $srcTables) as $t) $dst->exec("DROP TABLE IF EXISTS $t");
    }
    $sql = file_get_contents(APP_ROOT . '/app/schema/' . ($driver === 'mysql' ? 'mysql' : 'sqlite') . '.sql');
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (preg_match('/^INSERT/i', $stmt)) continue; // les données viennent de la source
        $dst->exec($stmt);
    }
    apply_migrations($dst, $driver, 1);
    $dstTables = dbm_tables($dst);
    $out = [];
    foreach ($srcTables as $t) {
        if (!in_array($t, $dstTables, true)) continue;
        $out[] = ['table' => $t, 'rows' => (int)$src->query("SELECT COUNT(*) FROM $t")->fetchColumn()];
    }
    // les plus grosses tables en dernier : la progression reste lisible
    usort($out, fn($a, $b) => $a['rows'] <=> $b['rows']);
    return $out;
}

/**
 * Copie une tranche de lignes (par rowid croissant) pendant au plus $budget secondes.
 * Renvoie [lignes copiées, dernier rowid, terminé ?]
 */
function dbm_copy(PDO $src, PDO $dst, string $table, int $after, float $budget = 2.0): array
{
    if (!preg_match('/^\w+$/', $table)) throw new InvalidArgumentException('Table invalide');
    $start = microtime(true);
    $dstCols = dbm_columns($dst, $table);
    $srcCols = array_keys(dbm_columns($src, $table));
    $cols = array_values(array_filter($srcCols, fn($c) => isset($dstCols[$c])));
    $numeric = array_flip(array_filter($cols, fn($c) => preg_match('/int|double|float|decimal|real|numeric/', $dstCols[$c])));
    $quote = $dst->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' : '"';
    $colSql = implode(',', array_map(fn($c) => $quote . $c . $quote, $cols));
    $rowPh = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $chunk = max(1, min(500, intdiv(30000, max(1, count($cols)))));  // reste sous la limite de paramètres
    $copied = 0;
    $last = $after;
    $sel = $src->prepare("SELECT rowid AS __rid, * FROM $table WHERE rowid > ? ORDER BY rowid LIMIT 5000");
    $inTx = false;
    do {
        $sel->execute([$last]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) break;
        $dst->beginTransaction();
        $inTx = true;
        foreach (array_chunk($rows, $chunk) as $part) {
            $vals = [];
            foreach ($part as $r) {
                foreach ($cols as $c) {
                    $v = $r[$c] ?? null;
                    if ($v === '' && isset($numeric[$c])) $v = null;
                    $vals[] = $v;
                }
            }
            $dst->prepare("INSERT INTO $table ($colSql) VALUES " . implode(',', array_fill(0, count($part), $rowPh)))->execute($vals);
        }
        $dst->commit();
        $inTx = false;
        $copied += count($rows);
        $last = (int)end($rows)['__rid'];
        $done = count($rows) < 5000;
    } while (!$done && microtime(true) - $start < $budget);
    if ($inTx) $dst->rollBack();
    return [$copied, $last, $done ?? true];
}

/** Compare le nombre de lignes de chaque table entre source et cible */
function dbm_verify(PDO $src, PDO $dst, array $tables): array
{
    $out = [];
    foreach ($tables as $t) {
        $a = (int)$src->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        $b = (int)$dst->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        $out[] = ['table' => $t, 'source' => $a, 'target' => $b, 'ok' => $a === $b];
    }
    return $out;
}

/** Fait pointer OpenVigie sur la nouvelle base (data/database.php, lu avant config.php) */
function dbm_switch(array $t): void
{
    $conf = ['dsn' => $t['dsn'] ?? dbm_dsn($t), 'user' => $t['user'] ?? null, 'pass' => $t['pass'] ?? null, 'switched_at' => time()];
    $file = db_override_file();
    $tmp = $file . '.tmp';
    file_put_contents($tmp, "<?php\n// Base de données choisie par l'assistant MariaDB (Administration › Base de données).\n"
        . "// Supprimez ce fichier pour revenir à la base définie dans config.php.\nreturn " . var_export($conf, true) . ";\n");
    @chmod($tmp, 0640);
    rename($tmp, $file);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
}
