<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Téléchargement d'un binaire d'agent depuis la console (utilisateur connecté)
$f = basename((string)($_GET['f'] ?? ''));
$path = cfg('agent_dir') . '/' . $f;
if (!preg_match('/^vigie-agent-[a-z]+-[a-z0-9]+(\.exe)?$/', $f) || !is_file($path)) {
    flash('Fichier introuvable.', 'err');
    redirect(url('settings') . '#enroll');
}
header('Content-Type: application/octet-stream');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: attachment; filename="' . $f . '"');
readfile($path);
exit;
