<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
require dirname(__DIR__) . '/app/bootstrap.php';

session_name('openvigie');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; "
    . "connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Cache-Control: no-store');

$p = preg_replace('/[^a-z_]/', '', (string)($_GET['p'] ?? 'dashboard')) ?: 'dashboard';

if ((int)val('SELECT COUNT(*) FROM users') === 0) {
    $p = 'setup';
} elseif (!current_user() && $p !== 'login') {
    $p = 'login';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    // corps de requête plus gros que post_max_size : PHP a tout ignoré
    flash('Envoi trop volumineux pour la configuration PHP (post_max_size = ' . ini_get('post_max_size') . ').', 'err');
    back(url($p));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') csrf_check();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && maintenance_on() && !in_array($p, ['database', 'login', 'logout'], true)) {
    // les modifications faites pendant la copie seraient perdues
    flash('Migration de la base de données en cours : les modifications sont suspendues quelques minutes.', 'err');
    back(url($p));
}

$file = APP_ROOT . '/app/pages/' . $p . '.php';
if ($p[0] === '_' || !is_file($file)) {
    http_response_code(404);
    layout_header('Introuvable');
    echo '<div class="card"><h2>Page introuvable</h2><a href="index.php">Retour</a></div>';
    layout_footer();
    exit;
}
require $file;
