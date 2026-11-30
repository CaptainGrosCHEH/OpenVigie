<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Configuration OpenVigie — modèle. Copiez-le en config.php (deploy/install-server.sh le fait pour vous).
return [
    // --- Base de données -------------------------------------------------
    // SQLite (par défaut)
    'db' => [
        'dsn'  => 'sqlite:' . __DIR__ . '/data/openvigie.sqlite',
        'user' => null,
        'pass' => null,
    ],
    // MySQL / MariaDB : utilisez plutôt l'assistant (Administration › Base de données), qui copie les données
    // et écrit data/database.php (prioritaire sur ce réglage). Configuration manuelle possible :
    // 'db' => [
    //     'dsn'  => 'mysql:host=127.0.0.1;dbname=openvigie;charset=utf8mb4',
    //     'user' => 'openvigie',
    //     'pass' => 'changeme',
    // ],

    'app_name'     => 'OpenVigie',
    'timezone'     => 'Europe/Paris',
    'data_dir'     => __DIR__ . '/data',
    'packages_dir' => __DIR__ . '/data/packages',
    'agent_dir'    => __DIR__ . '/data/agent',   // binaires pour l'auto-mise à jour

    // Tolérance d'horloge pour la signature des requêtes agent (secondes)
    'clock_skew'   => 300,

    // Si le serveur est derrière un reverse proxy de confiance
    'trust_proxy'  => false,
    // Session de la console : déconnexion après 8 h d'inactivité (et au plus tard après 24 h)
    'session_idle' => 8 * 3600,
    // Sauvegardes (bin/backup.php, chaque nuit) : dossier et durée de conservation en jours
    'backup_dir'       => '/var/backups/openvigie',
    'backup_keep_days' => 14,

    // Licence AGPL-3.0 : si vous modifiez OpenVigie, mettez vos modifications à disposition des utilisateurs
    // de la console et indiquez ici leur adresse (lien « code source » en bas de la console).
    // 'source_url' => 'https://github.com/votre-compte/openvigie',
];
