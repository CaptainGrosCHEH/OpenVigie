<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// php bin/reset_password.php <identifiant> <nouveau mot de passe> [admin|tech|viewer]
if (PHP_SAPI !== 'cli') exit("CLI uniquement\n");
require dirname(__DIR__) . '/app/bootstrap.php';
[$_, $u, $p, $role] = $argv + [null, null, null, null];
if (!$u || !$p) exit("Usage : php bin/reset_password.php <identifiant> <mot de passe> [rôle]\n");
$hash = password_hash($p, PASSWORD_DEFAULT);
if (val('SELECT 1 FROM users WHERE username = ?', [$u])) {
    db_update('users', ['password_hash' => $hash] + ($role ? ['role' => $role] : []), 'username = ?', [$u]);
    echo "Mot de passe de $u modifié.\n";
} else {
    db_insert('users', ['username' => $u, 'password_hash' => $hash, 'role' => $role ?: 'admin', 'created_at' => time()]);
    echo "Utilisateur $u créé.\n";
}
