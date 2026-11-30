<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Exports CSV (séparateur ; pour Excel FR)
$what = (string)($_GET['what'] ?? 'agents');

function csv_out(string $name, array $header, iterable $lines): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header, ';');
    foreach ($lines as $l) fputcsv($out, csv_safe((array)$l), ';');
    exit;
}

audit('export', $what);

if ($what === 'software') {
    $q = trim((string)($_GET['q'] ?? ''));
    $lines = rows('SELECT a.hostname, s.name, s.version, s.publisher FROM software s JOIN agents a ON a.id = s.agent_id
                   WHERE lower(s.name) LIKE ? ORDER BY s.name, a.hostname', ['%' . strtolower($q) . '%']);
    csv_out('logiciels', ['Poste', 'Logiciel', 'Version', 'Éditeur'], array_map('array_values', $lines));
}

$lines = [];
foreach (rows('SELECT * FROM agents ORDER BY hostname') as $a) {
    $inv = json_decode((string)$a['inventory'], true) ?: [];
    $lines[] = [
        $a['hostname'], PLATFORMS[$a['platform']] ?? $a['platform'], $a['os_name'], $a['os_version'], $a['arch'],
        $a['ip'], $a['mac'], $a['logged_user'],
        $inv['system']['manufacturer'] ?? '', $inv['system']['model'] ?? '', $inv['system']['serial'] ?? '',
        $inv['cpu']['name'] ?? '', isset($inv['memory']['total']) ? round($inv['memory']['total'] / 1073741824, 1) : '',
        implode(' | ', array_map(fn($d) => ($d['model'] ?? '') . ' ' . round(($d['size'] ?? 0) / 1e9) . ' Go', $inv['disks'] ?? [])),
        $a['ad_dn'], $a['rustdesk_id'], $a['agent_version'],
        $a['last_seen'] ? date('Y-m-d H:i', (int)$a['last_seen']) : '',
        $a['inventory_at'] ? date('Y-m-d H:i', (int)$a['inventory_at']) : '',
    ];
}
csv_out('postes', ['Poste', 'OS', 'Système', 'Version', 'Arch', 'IP', 'MAC', 'Utilisateur', 'Fabricant', 'Modèle',
    'N° série', 'Processeur', 'RAM (Go)', 'Disques', 'DN AD', 'ID RustDesk', 'Agent', 'Dernier contact', 'Inventaire'], $lines);
