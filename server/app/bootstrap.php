<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '0.7.12');

// config.php : propre à chaque serveur (écrit par deploy/install-server.sh, jamais versionné) ;
// à défaut, les valeurs d'exemple de config.sample.php (essai, développement)
$GLOBALS['CONFIG'] = require APP_ROOT . (is_file(APP_ROOT . '/config.php') ? '/config.php' : '/config.sample.php');
// base choisie par l'assistant MariaDB : prioritaire sur config.php
if (is_file(($GLOBALS['CONFIG']['data_dir'] ?? APP_ROOT . '/data') . '/database.php')) {
    $GLOBALS['CONFIG']['db_config_file'] = 'config.php';
    $GLOBALS['CONFIG']['db_sqlite'] = $GLOBALS['CONFIG']['db'];
    $GLOBALS['CONFIG']['db'] = require ($GLOBALS['CONFIG']['data_dir'] ?? APP_ROOT . '/data') . '/database.php';
}
// ancien nom par défaut (config.php d'avant le renommage) : remplacé ; un nom personnalisé est conservé
if (($GLOBALS['CONFIG']['app_name'] ?? 'ParcAdmin') === 'ParcAdmin') $GLOBALS['CONFIG']['app_name'] = 'OpenVigie';
date_default_timezone_set($GLOBALS['CONFIG']['timezone'] ?? 'Europe/Paris');

require __DIR__ . '/helpers.php';
require __DIR__ . '/db.php';
require __DIR__ . '/crypto.php';
require __DIR__ . '/alerts.php';
require __DIR__ . '/notify.php';
require __DIR__ . '/groups.php';
require __DIR__ . '/policy.php';
require __DIR__ . '/packages_lib.php';
require __DIR__ . '/scripts_lib.php';
require __DIR__ . '/updates_lib.php';
require __DIR__ . '/signing.php';
require __DIR__ . '/dbmigrate.php';
require __DIR__ . '/ad.php';
require __DIR__ . '/layout.php';

foreach ([cfg('data_dir'), cfg('packages_dir'), cfg('agent_dir'), cfg('data_dir') . '/tmp'] as $d) {
    if (!is_dir($d)) @mkdir($d, 0770, true);
}

db_init();
