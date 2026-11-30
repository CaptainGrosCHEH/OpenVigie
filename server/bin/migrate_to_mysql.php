<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Copie de la base SQLite vers MySQL/MariaDB en ligne de commande.
// L'assistant web (Administration › Base de données) fait la même chose avec une barre de progression.
//
// 1. Créer la base vide et l'utilisateur :
//      CREATE DATABASE openvigie CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
//      CREATE USER 'openvigie'@'localhost' IDENTIFIED BY 'motdepasse';
//      GRANT ALL PRIVILEGES ON openvigie.* TO 'openvigie'@'localhost';
// 2. sudo -u www-data php bin/migrate_to_mysql.php <hôte> <base> <utilisateur> <mot de passe> [port] [--remplacer]
//    → copie, vérifie, puis écrit data/database.php (OpenVigie bascule aussitôt sur MariaDB).
if (PHP_SAPI !== 'cli') exit("CLI uniquement\n");
require dirname(__DIR__) . '/app/bootstrap.php';

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '--remplacer'));
$wipe = in_array('--remplacer', $argv, true);
[$host, $name, $user, $pass, $port] = $args + [null, null, null, '', 3306];
if (!$host || !$name || !$user) {
    exit("Usage : php bin/migrate_to_mysql.php <hôte> <base> <utilisateur> <mot de passe> [port] [--remplacer]\n");
}
if (db_driver() !== 'sqlite') exit("OpenVigie n'utilise pas SQLite actuellement : rien à migrer.\n");
if (!extension_loaded('pdo_mysql')) exit("Extension pdo_mysql absente : apt install php" . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . "-mysql\n");

$target = ['host' => $host, 'port' => (int)$port, 'name' => $name, 'user' => $user, 'pass' => $pass];
try {
    $dst = dbm_connect($target);
    echo 'Connecté à ', dbm_probe($dst)['version'], "\n";
    maintenance_set(true, 'Migration CLI');
    sleep(2);
    echo "Création du schéma…\n";
    $tables = dbm_prepare(db(), $dst, $wipe);
    foreach ($tables as $t) {
        $after = 0; $n = 0;
        do {
            [$c, $after, $done] = dbm_copy(db(), $dst, $t['table'], $after, 5.0);
            $n += $c;
            printf("\r  %-16s %10s / %s", $t['table'], number_format($n, 0, ',', ' '), number_format($t['rows'], 0, ',', ' '));
        } while (!$done);
        echo "\n";
    }
    $bad = array_filter(dbm_verify(db(), $dst, array_column($tables, 'table')), fn($v) => !$v['ok']);
    if ($bad) {
        foreach ($bad as $b) echo "  ✗ {$b['table']} : {$b['target']} lignes copiées sur {$b['source']}\n";
        throw new RuntimeException('vérification échouée');
    }
    dbm_switch($target);
    maintenance_set(false);
    audit('database.migrate_done', "$host/$name (CLI)");
    echo "Terminé : OpenVigie utilise maintenant MariaDB (data/database.php).\n";
    echo "Pour revenir à SQLite : supprimez ou renommez data/database.php.\n";
} catch (Throwable $e) {
    maintenance_set(false);
    fwrite(STDERR, "Échec : " . $e->getMessage() . "\nOpenVigie reste sur SQLite, sans perte de données.\n");
    exit(1);
}
