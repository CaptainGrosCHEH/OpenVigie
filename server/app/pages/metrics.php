<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 CaptainGrosCHEH et les contributeurs d'OpenVigie
// Données de supervision d'un poste (JSON ou CSV) + activation du mode temps réel
// Source : mesures brutes (≤ 8 jours) ou agrégats horaires (jusqu'à 13 mois)
$id = (int)($_GET['id'] ?? 0);
$a = row('SELECT id, hostname, last_seen, enrolled_at, cpu_pct, mem_pct, disk_pct, mem_used, mem_total, net_rx, net_tx, uptime, volumes, live_until
          FROM agents WHERE id = ?', [$id]);
header('Cache-Control: no-store');
if (!$a) { http_response_code(404); header('Content-Type: application/json'); echo '{"error":"poste inconnu"}'; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('act') === 'live') {
    header('Content-Type: application/json; charset=utf-8');
    if (!can('tech')) { http_response_code(403); echo '{"error":"droits insuffisants"}'; exit; }
    $until = post('stop') === '1' ? 0 : time() + 300;
    db_update('agents', ['live_until' => $until], 'id = ?', [$id]);
    echo json_encode(['live_until' => $until]);
    exit;
}

$ranges = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7j' => 604800, '30j' => 2592000, '90j' => 7776000, '1an' => 31536000];
$to = time();
if (isset($_GET['from'], $_GET['to']) && ctype_digit((string)$_GET['from']) && ctype_digit((string)$_GET['to'])) {
    $from = (int)$_GET['from'];
    $to = min(time(), max($from + 300, (int)$_GET['to']));
} else {
    $from = $to - ($ranges[$_GET['range'] ?? '24h'] ?? 86400);
}
$span = $to - $from;

/** Plus petite période « ronde » donnant au plus ~500 points */
function nice_bucket(int $span, array $choices): int
{
    foreach ($choices as $c) if ($span / $c <= 500) return $c;
    return end($choices);
}
$rawLimit = time() - 8 * 86400 + 3600;
$useRaw = $from >= $rawLimit;
$interval = max(15, (int)setting('heartbeat_interval', 60));

if ($useRaw) {
    $bucket = $span <= 3 * 3600 ? 1 : nice_bucket($span, [60, 120, 300, 600, 900, 1800, 3600]);
    $rows = rows("SELECT (ts - (ts % $bucket)) t, COUNT(*) n, AVG(cpu) cpu, MAX(cpu) cpu_max, AVG(mem) mem, MAX(mem) mem_max, MAX(disk) disk,
                  AVG(net_rx) rx, MAX(net_rx) rx_max, AVG(net_tx) tx, MAX(net_tx) tx_max
                  FROM metrics WHERE agent_id = ? AND ts >= ? AND ts <= ? GROUP BY t ORDER BY t", [$id, $from, $to]);
    // disponibilité : tranches de 5 min où le poste a été vu (indépendant de la fréquence des mesures)
    $slot = max(300, $interval);
    $present = (int)val("SELECT COUNT(DISTINCT ts - (ts % $slot)) FROM metrics WHERE agent_id = ? AND ts >= ? AND ts <= ?", [$id, $from, $to]);
    $gap = max(3 * $interval, 3 * $bucket);
} else {
    $bucket = nice_bucket($span, [3600, 7200, 10800, 21600, 43200, 86400, 172800, 604800]);
    $rows = rows("SELECT (ts - (ts % $bucket)) t, SUM(samples) n, AVG(cpu_avg) cpu, MAX(cpu_max) cpu_max, AVG(mem_avg) mem, MAX(mem_max) mem_max,
                  MAX(disk_max) disk, AVG(rx_avg) rx, MAX(rx_max) rx_max, AVG(tx_avg) tx, MAX(tx_max) tx_max
                  FROM metrics_hourly WHERE agent_id = ? AND ts >= ? AND ts <= ? GROUP BY t ORDER BY t", [$id, $from, $to]);
    $slot = 3600;
    $present = (int)val('SELECT COUNT(*) FROM metrics_hourly WHERE agent_id = ? AND ts >= ? AND ts <= ?', [$id, $from, $to]);
    $gap = max(3 * 3600, 2 * $bucket);
}
// disponibilité : seulement depuis l'enrôlement
$since = max($from, (int)$a['enrolled_at']);
$expected = max(1, ceil(($to - $since) / $slot));
$availability = min(100, round($present * 100 / $expected, 1));

$col = fn($k) => array_map(fn($r) => [(int)$r['t'], $r[$k] === null ? null : round((float)$r[$k], 2)], $rows);
$avg = fn($k) => $rows ? round(array_sum(array_map(fn($r) => (float)$r[$k], $rows)) / count($rows), 1) : null;
$max = fn($k) => $rows ? round(max(array_map(fn($r) => (float)$r[$k], $rows)), 1) : null;
$rxBytes = $txBytes = 0;
foreach ($rows as $r) { $rxBytes += (float)$r['rx'] * $bucket; $txBytes += (float)$r['tx'] * $bucket; }

// export CSV
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="supervision-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $a['hostname']) . '-' . date('Ymd', $from) . '-' . date('Ymd', $to) . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date', 'CPU moyen %', 'CPU max %', 'RAM moyenne %', 'RAM max %', 'Disque %', 'Réception moy. (o/s)', 'Émission moy. (o/s)'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [date('Y-m-d H:i', (int)$r['t']), round((float)$r['cpu'], 1), round((float)$r['cpu_max'], 1), round((float)$r['mem'], 1),
            round((float)$r['mem_max'], 1), round((float)$r['disk'], 1), (int)$r['rx'], (int)$r['tx']], ';');
    }
    exit;
}

// alertes survenues pendant la période (bandes sur les graphiques)
$alerts = [];
foreach (rows('SELECT type, message, created_at, resolved_at FROM alerts WHERE agent_id = ? AND created_at <= ? AND (resolved_at IS NULL OR resolved_at >= ?) ORDER BY created_at',
    [$id, $to, $from]) as $al) {
    $alerts[] = ['type' => $al['type'], 'label' => $al['message'], 'from' => max($from, (int)$al['created_at']), 'to' => $al['resolved_at'] ? min($to, (int)$al['resolved_at']) : $to];
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'from' => $from, 'to' => $to, 'bucket' => $bucket, 'source' => $useRaw ? 'raw' : 'hourly', 'gap' => $gap,
    'online' => is_online($a), 'live_until' => (int)$a['live_until'],
    'now' => [
        'cpu' => $a['cpu_pct'], 'mem' => $a['mem_pct'], 'disk' => $a['disk_pct'],
        'mem_used' => $a['mem_used'], 'mem_total' => $a['mem_total'],
        'rx' => $a['net_rx'], 'tx' => $a['net_tx'], 'uptime' => $a['uptime'], 'last_seen' => (int)$a['last_seen'],
        'volumes' => json_decode((string)$a['volumes'], true) ?: [],
    ],
    'stats' => [
        'availability' => $availability, 'cpu_avg' => $avg('cpu'), 'cpu_max' => $max('cpu_max'), 'mem_avg' => $avg('mem'), 'mem_max' => $max('mem_max'),
        'disk_max' => $max('disk'), 'rx_total' => (int)$rxBytes, 'tx_total' => (int)$txBytes, 'points' => count($rows),
    ],
    'alerts' => $alerts,
    'cpu' => $col('cpu'), 'cpu_max' => $col('cpu_max'), 'mem' => $col('mem'), 'mem_max' => $col('mem_max'), 'disk' => $col('disk'),
    'rx' => $col('rx'), 'tx' => $col('tx'), 'rx_max' => $col('rx_max'), 'tx_max' => $col('tx_max'),
]);
