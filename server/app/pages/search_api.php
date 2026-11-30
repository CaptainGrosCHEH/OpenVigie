<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Recherche globale (Ctrl+K) : postes, groupes, logiciels, scripts, pages
header('Content-Type: application/json; charset=utf-8');
$q = trim((string)($_GET['q'] ?? ''));
$out = [];
$add = function (string $sec, string $ico, string $label, string $href, string $hint = '') use (&$out) {
    $out[] = ['sec' => $sec, 'ico' => $ico, 'label' => $label, 'href' => $href, 'hint' => $hint];
};
$pages = ['dashboard' => 'Tableau de bord', 'agents' => 'Postes', 'groups' => 'Groupes', 'packages' => 'Logiciels (catalogue)',
    'hardware' => 'Inventaire matériel', 'software' => 'Inventaire logiciel', 'scripts' => 'Scripts', 'tasks' => 'Tâches', 'alerts' => 'Alertes'];
if (can('admin')) $pages += ['settings' => 'Réglages', 'ad' => 'Active Directory', 'users' => 'Utilisateurs', 'audit' => 'Journal d\'audit', 'database' => 'Base de données (MariaDB)'];

if ($q === '') {
    foreach (array_slice($pages, 0, 9, true) as $k => $l) $add('Aller à', '→', $l, url($k));
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}
$like = '%' . strtolower($q) . '%';
$since = time() - online_seconds();
foreach (rows('SELECT id, hostname, ip, logged_user, model, last_seen, platform FROM agents
               WHERE lower(hostname) LIKE ? OR ip LIKE ? OR lower(logged_user) LIKE ? OR lower(serial) LIKE ? OR rustdesk_id LIKE ? OR lower(model) LIKE ?
               ORDER BY CASE WHEN lower(hostname) LIKE ? THEN 0 ELSE 1 END, hostname LIMIT 8',
             [$like, $like, $like, $like, $like, $like, strtolower($q) . '%']) as $a) {
    $add('Postes', (int)$a['last_seen'] >= $since ? '🟢' : '⚪', $a['hostname'], url('agent', ['id' => $a['id']]),
        trim(($a['ip'] ?? '') . ' · ' . ($a['logged_user'] ?: ($a['model'] ?? '')), ' ·'));
}
foreach (rows('SELECT id, name FROM pc_groups WHERE lower(name) LIKE ? ORDER BY name LIMIT 5', [$like]) as $g) {
    $add('Groupes', '◫', $g['name'], url('group', ['id' => $g['id']]));
}
foreach (rows('SELECT id, name, version, platform FROM packages WHERE lower(name) LIKE ? ORDER BY name LIMIT 5', [$like]) as $p) {
    $add('Catalogue de logiciels', '⬢', $p['name'] . ($p['version'] ? ' ' . $p['version'] : ''), url('package', ['id' => $p['id']]), PLATFORMS[$p['platform']] ?? '');
}
foreach (rows('SELECT name, COUNT(*) n FROM software WHERE lower(name) LIKE ? GROUP BY name ORDER BY n DESC LIMIT 5', [$like]) as $s) {
    $add('Logiciels installés', '☰', $s['name'], url('software', ['q' => $s['name']]), $s['n'] . ' poste(s)');
}
$n = 0;
foreach (all_scripts() as $s) {
    if (mb_stripos($s['name'] . ' ' . $s['description'], $q) === false) continue;
    $add('Scripts', '›_', $s['name'], url('scripts', ['k' => $s['key']]), PLATFORMS[$s['platform']] ?? '');
    if (++$n >= 5) break;
}
foreach ($pages as $k => $l) if (mb_stripos($l, $q) !== false) $add('Pages', '→', $l, url($k));
echo json_encode($out, JSON_UNESCAPED_UNICODE);
