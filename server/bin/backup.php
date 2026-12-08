<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Sauvegarde de OpenVigie : base de données, configuration, clés et installeurs.
//   sudo -u www-data php bin/backup.php [--dossier /var/backups/openvigie] [--garder 14] [--sans-paquets]
// Lancée chaque nuit par /etc/cron.d/openvigie. Restauration : voir la documentation (« Sauvegardes »).
if (PHP_SAPI !== 'cli') exit("CLI uniquement\n");
require dirname(__DIR__) . '/app/bootstrap.php';

$opt = ['dossier' => (string)cfg('backup_dir', '/var/backups/openvigie'), 'garder' => (int)cfg('backup_keep_days', 14), 'paquets' => true];
for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--dossier') $opt['dossier'] = $argv[++$i] ?? $opt['dossier'];
    elseif ($argv[$i] === '--garder') $opt['garder'] = max(1, (int)($argv[++$i] ?? 14));
    elseif ($argv[$i] === '--sans-paquets') $opt['paquets'] = false;
}
$dest = rtrim($opt['dossier'], '/');
if (!is_dir($dest) && !@mkdir($dest, 0700, true)) {
    fwrite(STDERR, "Dossier de sauvegarde inaccessible : $dest\n");
    @file_put_contents(cfg('data_dir') . '/backup.status', json_encode(['at' => time(), 'ok' => false, 'error' => "dossier $dest inaccessible"]));
    try { alert_raise(null, 'backup', "Sauvegarde nocturne en échec : dossier $dest inaccessible", 'critical'); } catch (Throwable $e) {}
    exit(1);
}
$stamp = date('Ymd-His');
$work = $dest . '/.en-cours-' . $stamp;
mkdir($work, 0700);
$data = rtrim((string)cfg('data_dir'), '/');

try {
    // 1. base de données, copie cohérente sans arrêter le service
    if (db_driver() === 'sqlite') {
        db()->exec("VACUUM INTO " . db()->quote($work . '/openvigie.sqlite'));
    } else {
        $c = cfg('db');
        preg_match('/host=([^;]+)/', $c['dsn'], $h);
        preg_match('/port=(\d+)/', $c['dsn'], $p);
        preg_match('/dbname=([^;]+)/', $c['dsn'], $n);
        // mariadb-dump (MariaDB 11+ : les anciens noms mysql* ne sont plus toujours installés), sinon mysqldump
        $dump = trim((string)shell_exec('command -v mariadb-dump || command -v mysqldump'));
        if ($dump === '') throw new RuntimeException('mariadb-dump introuvable : apt install mariadb-client');
        // identifiants dans un fichier privé (dossier de travail en 0700) plutôt que sur la ligne de commande
        $cnf = $work . '/client.cnf';
        file_put_contents($cnf, "[client]\nuser=\"" . addcslashes((string)$c['user'], '"\\') . "\"\npassword=\"" . addcslashes((string)$c['pass'], '"\\') . "\"\n");
        chmod($cnf, 0600);
        $cmd = sprintf('%s --defaults-extra-file=%s --single-transaction --quick --routines --default-character-set=utf8mb4 -h %s -P %d %s > %s',
            escapeshellarg($dump), escapeshellarg($cnf), escapeshellarg($h[1] ?? '127.0.0.1'), (int)($p[1] ?? 3306),
            escapeshellarg($n[1] ?? 'openvigie'), escapeshellarg($work . '/openvigie.sql'));
        exec($cmd . ' 2>&1', $out, $rc);
        unlink($cnf);
        if ($rc !== 0) throw new RuntimeException(basename($dump) . ' : ' . implode(' ', $out));
    }
    // 2. configuration et clés (sans elles, les mots de passe chiffrés et la connexion à la base sont perdus)
    if (is_file(APP_ROOT . '/config.php')) copy(APP_ROOT . '/config.php', $work . '/config.php');
    foreach (['secret.key', 'database.php', 'ssl'] as $f) {
        if (is_file("$data/$f")) copy("$data/$f", "$work/$f");
    }
    file_put_contents($work . '/VERSION', APP_VERSION . "\n" . date('c') . "\n" . db_driver() . "\n");
    // 3. archive (installeurs des logiciels compris, sauf --sans-paquets)
    $archive = "$dest/openvigie-$stamp.tar.gz";
    $parts = ['-C', $work, '.'];
    if ($opt['paquets'] && is_dir("$data/packages")) $parts = array_merge($parts, ['-C', $data, 'packages']);
    exec('tar -czf ' . escapeshellarg($archive) . ' ' . implode(' ', array_map('escapeshellarg', $parts)) . ' 2>&1', $out, $rc);
    if ($rc !== 0) throw new RuntimeException('tar : ' . implode(' ', $out));
    chmod($archive, 0600);
    // 4. rotation
    $removed = 0;
    foreach (array_merge(glob("$dest/openvigie-*.tar.gz") ?: [], glob("$dest/parcadmin-*.tar.gz") ?: []) as $old) {
        if (filemtime($old) < time() - $opt['garder'] * 86400) { @unlink($old); $removed++; }
    }
    file_put_contents("$data/backup.status", json_encode(['at' => time(), 'file' => $archive, 'size' => filesize($archive), 'ok' => true]));
    try { alert_resolve(null, 'backup'); } catch (Throwable $e2) {}
    printf("%s  sauvegarde %s (%s)%s\n", date('Y-m-d H:i'), $archive, fmt_bytes(filesize($archive)), $removed ? " — $removed ancienne(s) supprimée(s)" : '');
} catch (Throwable $e) {
    file_put_contents("$data/backup.status", json_encode(['at' => time(), 'ok' => false, 'error' => $e->getMessage()]));
    try { alert_raise(null, 'backup', 'Sauvegarde nocturne en échec : ' . $e->getMessage(), 'critical'); } catch (Throwable $e2) {}
    fwrite(STDERR, date('Y-m-d H:i') . '  ÉCHEC de la sauvegarde : ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    // dossier de travail : uniquement les fichiers copiés ci-dessus
    foreach (glob($work . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($work);
}
