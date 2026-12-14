<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Processus d'un poste (JSON) : dernier relevé + demande de relevés pendant la consultation.
// Le poste n'envoie sa liste que tant que quelqu'un la regarde (« proc_until »), toutes les 5 s.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$id = (int)($_GET['id'] ?? 0);
$a = row('SELECT id, mem_total, live_until, proc_until, last_seen FROM agents WHERE id = ?', [$id]);
if (!$a) { http_response_code(404); echo '{"error":"poste inconnu"}'; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!can('tech')) { http_response_code(403); echo '{"error":"droits insuffisants"}'; exit; }
    if (post('act') === 'stop') {
        db_update('agents', ['proc_until' => 0], 'id = ?', [$id]);
    } else {
        // 2 min, prolongées par la page tant qu'elle reste ouverte ; contacts toutes les 5 s pendant ce temps
        $until = time() + 120;
        db_update('agents', ['proc_until' => $until, 'live_until' => max((int)$a['live_until'], $until)], 'id = ?', [$id]);
    }
    echo '{"ok":true}';
    exit;
}

$p = row('SELECT ts, data FROM agent_processes WHERE agent_id = ?', [$id]);
echo json_encode([
    'at' => $p ? (int)$p['ts'] : null,
    'age' => $p ? time() - (int)$p['ts'] : null,
    'watching' => (int)$a['proc_until'] > time(),
    'online' => is_online($a),
    'mem_total' => (int)$a['mem_total'],
    'list' => $p ? (json_decode((string)$p['data'], true) ?: []) : [],
], JSON_UNESCAPED_UNICODE);
exit;
